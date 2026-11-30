<?php
/**
 * Amount-only Stripe refunds with a durable, fail-closed operation journal.
 *
 * This deliberately does not implement WooCommerce's synchronous gateway refund
 * interface. A network timeout is not proof that Stripe did not move money.
 *
 * @package sa-hosted-checkout-for-woocommerce
 */
namespace SAHCFWC\Classes;

require_once __DIR__ . '/class-sahcfwc-payment-completion.php';
require_once __DIR__ . '/class-sahcfwc-managed-payments-contract.php';

final class SAHCFWC_Refunds {

	const META = '_sahcfwc_refunds_v1';
	const REFUND_ID_META = '_sahcfwc_stripe_refund_id';
	const OPERATION_META = '_sahcfwc_refund_operation';
	const CRON_HOOK = 'sahcfwc_reconcile_refunds';
	const LIMIT = 100;
	private static $registered = false;

	public static function register_hooks() {
		if ( self::$registered ) { return; }
		self::$registered = true;
		add_action( self::CRON_HOOK, array( __CLASS__, 'scheduled_reconcile' ), 10, 1 );
	}

	private static function error( $code, $status = 409, $not_started = false ) {
		$data = array( 'status' => $status );
		if ( $not_started ) { $data['request_started'] = false; }
		return new \WP_Error( 'sahcfwc_refund_' . $code, __( 'The refund could not be safely verified. Refresh its status or review the payment in Stripe before trying again.', 'sa-hosted-checkout-for-woocommerce' ), $data );
	}

	private static function value( $object, $key, $default = null ) {
		return SAHCFWC_Payment_Completion::value( $object, $key, $default );
	}

	private static function id( $object ) {
		return is_string( $object ) ? $object : (string) self::value( $object, 'id', '' );
	}

	/** Parse strings exactly. Never silently round a requested refund. */
	private static function minor( $amount, $currency ) {
		if ( ! is_string( $amount ) && ! is_int( $amount ) ) { return false; }
		$amount = (string) $amount;
		if ( strlen( $amount ) > 24 || ! preg_match( '/^(0|[1-9][0-9]*)(?:\.([0-9]+))?$/D', $amount, $matches ) ) { return false; }
		$scale = SAHCFWC_Money::multiplier( $currency );
		$places = 1000 === $scale ? 3 : ( 100 === $scale ? 2 : 0 );
		$fraction = isset( $matches[2] ) ? $matches[2] : '';
		if ( strlen( $fraction ) > $places && '' !== trim( substr( $fraction, $places ), '0' ) ) { return false; }
		$digits = ltrim( $matches[1] . str_pad( substr( $fraction, 0, $places ), $places, '0' ), '0' );
		// Bounded below PHP/JavaScript exact-integer limits and Woo's decimal store.
		if ( strlen( $digits ) > 12 ) { return false; }
		$minor = (int) $digits;
		$quantum = in_array( strtolower( $currency ), array( 'isk', 'ugx' ), true ) ? 100 : 1;
		$quantum = max( $quantum, (int) ( $scale / pow( 10, wc_get_price_decimals() ) ) );
		return 0 === $minor % max( 1, $quantum ) ? $minor : false;
	}

	private static function decimal( $minor, $currency ) {
		$scale = SAHCFWC_Money::multiplier( $currency );
		$places = 1000 === $scale ? 3 : ( 100 === $scale ? 2 : 0 );
		return (string) intdiv( max( 0, $minor ), $scale ) . ( $places ? '.' . str_pad( (string) ( max( 0, $minor ) % $scale ), $places, '0', STR_PAD_LEFT ) : '' );
	}

	/** Cache invalidation is needed again after HTTP: native Woo edits do not take our lock. */
	private static function fresh( $id ) {
		if ( class_exists( '\Automattic\WooCommerce\Caches\OrderCache' ) ) { wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class )->remove( $id ); }
		$store = \WC_Data_Store::load( 'order' );
		if ( method_exists( $store->get_current_class_name(), 'clear_cached_data' ) ) { $store->clear_cached_data( array( $id ) ); }
		wp_cache_delete( $id, 'posts' );
		wp_cache_delete( $id, 'post_meta' );
		$prefix = \WC_Cache_Helper::get_cache_prefix( 'orders' );
		wp_cache_delete( $prefix . 'refund_ids' . $id, 'orders' );
		wp_cache_delete( $prefix . 'total_refunded' . $id, 'orders' );
		$order = wc_get_order( $id );
		if ( $order ) { $order->read_meta_data( true ); }
		return $order;
	}

	/** Missing legacy identity is a manual-review case, never an inferred live payment. */
	private static function binding( $order ) {
		if ( ! $order instanceof \WC_Order || SAHCFWC_Payment_Completion::GATEWAY !== $order->get_payment_method() ) { return false; }
		$mode = $order->get_meta( 'sahcfwc_checkout_mode', true );
		$currency = strtolower( $order->get_currency() );
		$session = (string) $order->get_meta( 'sahcfwc_stripe_checkout_session_id', true );
		$intent = (string) $order->get_transaction_id();
		$total = self::minor( (string) $order->get_total(), $currency );
		$expected = $order->get_meta( 'sahcfwc_checkout_expected_amount', true );
		if ( ! in_array( $mode, array( 'test', 'live' ), true ) || ! preg_match( '/^[a-z]{3}$/D', $currency ) || ! preg_match( '/^cs_(test|live)_/', $session ) || 0 !== strpos( $session, 'cs_' . $mode . '_' ) || 0 !== strpos( $intent, 'pi_' ) || ! $order->get_order_key() || false === $total || $total <= 0 || ! is_numeric( $expected ) || (string) $total !== (string) $expected || $currency !== strtolower( (string) $order->get_meta( 'sahcfwc_checkout_currency', true ) ) ) { return false; }
		$binding = array( 'session' => $session, 'intent' => $intent, 'mode' => $mode, 'currency' => $currency, 'total' => $total, 'key_hash' => hash( 'sha256', $order->get_order_key() ) );
		$model = $order->get_meta( 'sahcfwc_payment_model', true );
		$contract = $order->get_meta( 'sahcfwc_managed_payments_contract', true );
		// A damaged Managed Payments marker must not fall back to legacy binding.
		if ( 'managed' === $model || '' !== $contract ) {
			$contract = self::managed_contract( $order );
			$ledger = $order->get_meta( 'sahcfwc_mp_final_ledger', true );
			if ( ! $contract || ! is_array( $ledger ) || 1 !== ( $ledger['version'] ?? null )
				|| $session !== ( $ledger['session_id'] ?? null ) || $contract['snapshot_hash'] !== ( $ledger['contract_hash'] ?? null )
				|| $currency !== ( $ledger['currency'] ?? null ) || $total !== ( $ledger['total_minor'] ?? null )
				|| $session !== $order->get_meta( 'sahcfwc_mp_finalized_session_id', true )
				|| $session !== $order->get_meta( 'sahcfwc_completed_session_id', true )
				|| ! class_exists( __NAMESPACE__ . '\\SAHCFWC_Managed_Payments_Completion' )
				|| true !== SAHCFWC_Managed_Payments_Completion::validate_final_order( $order, $ledger ) ) { return false; }
			$binding['payment_model'] = 'managed';
			$binding['contract_hash'] = $contract['snapshot_hash'];
		} elseif ( ! in_array( $model, array( '', 'standard' ), true ) ) { return false; }
		return $binding;
	}

	/** Validate the frozen request without consulting today's product/settings choices. */
	private static function managed_contract( $order ) {
		$contract = $order->get_meta( 'sahcfwc_managed_payments_contract', true );
		if ( 'managed' !== $order->get_meta( 'sahcfwc_payment_model', true ) || ! is_array( $contract )
			|| ! is_array( $contract['snapshot'] ?? null ) ) { return false; }
		$snapshot = $contract['snapshot'];
		if ( $order->get_id() !== ( $snapshot['order_id'] ?? null )
			|| strtolower( $order->get_currency() ) !== ( $snapshot['currency'] ?? null )
			|| $order->get_meta( 'sahcfwc_checkout_mode', true ) !== ( $snapshot['mode'] ?? null )
			|| ! SAHCFWC_Managed_Payments_Contract::verify( $contract, $snapshot, array( $snapshot['currency'] ?? '' ) ) ) { return false; }
		return $contract;
	}

	private static function journal( $order ) {
		$data = $order->get_meta( self::META, true );
		if ( '' === $data ) { return array( 'version' => 1, 'binding' => self::binding( $order ), 'verified_at' => 0, 'review' => '', 'operations' => array(), 'scheduled_attempts' => 0 ); }
		if ( ! is_array( $data ) || 1 !== ( $data['version'] ?? null ) || ! is_array( $data['binding'] ?? null ) || ! is_array( $data['operations'] ?? null ) || count( $data['operations'] ) > self::LIMIT ) { return false; }
		foreach ( $data['operations'] as $uuid => $op ) {
			if ( ! is_array( $op ) || ! is_int( $op['amount'] ?? null ) || $op['amount'] <= 0 || ! in_array( $op['status'] ?? '', array( 'submitting', 'unknown', 'pending', 'requires_action', 'succeeded', 'failed', 'canceled', 'needs_review' ), true ) || ! isset( $op['created_at'], $op['updated_at'], $op['finalization'], $op['stripe_id'], $op['woo_refund_id'] ) ) { return false; }
		}
		return $data;
	}

	/** Verify durable persistence before any irreversible operation. */
	private static function save( $order, $journal ) {
		$order->update_meta_data( self::META, $journal );
		$order->save_meta_data();
		$check = self::fresh( $order->get_id() );
		if ( ! $check || $check->get_meta( self::META, true ) !== $journal ) { throw new \RuntimeException( 'Refund journal persistence failed.' ); }
	}

	private static function unsettled( $journal ) {
		foreach ( $journal['operations'] as $op ) {
			if ( ! in_array( $op['status'], array( 'succeeded', 'failed', 'canceled' ), true ) || ( 'succeeded' === $op['status'] && 'done' !== $op['finalization'] ) ) { return true; }
		}
		return false;
	}

	/** Every existing Woo refund must be one of our completed, exact amount-only records. */
	private static function inventory( $order, $journal, $in_progress = '' ) {
		$refunds = wc_get_orders( array( 'type' => 'shop_order_refund', 'parent' => $order->get_id(), 'limit' => self::LIMIT + 1, 'return' => 'objects' ) );
		if ( count( $refunds ) > self::LIMIT ) { return false; }
		$seen = array();
		foreach ( $refunds as $refund ) {
			$refund = self::fresh( $refund->get_id() );
			$uuid = (string) $refund->get_meta( self::OPERATION_META, true );
			$op = $journal['operations'][ $uuid ] ?? null;
			if ( ! $op || isset( $seen[ $uuid ] ) || $op['stripe_id'] !== $refund->get_meta( self::REFUND_ID_META, true ) || $journal['binding']['currency'] !== strtolower( $refund->get_currency() ) || self::minor( (string) $refund->get_amount(), $refund->get_currency() ) !== $op['amount'] || ( 'done' !== $op['finalization'] && $uuid !== $in_progress ) || ( 'done' === $op['finalization'] && (int) $op['woo_refund_id'] !== $refund->get_id() ) || count( $refund->get_items( array( 'line_item', 'fee', 'shipping', 'tax' ) ) ) ) { return false; }
			$seen[ $uuid ] = $refund->get_id();
		}
		foreach ( $journal['operations'] as $uuid => $op ) {
			if ( 'done' === $op['finalization'] && ! isset( $seen[ $uuid ] ) ) { return false; }
		}
		return $seen;
	}

	private static function local_valid( $order, $journal ) {
		return self::binding( $order ) === $journal['binding'] && in_array( $order->get_status(), array( 'processing', 'completed', 'refunded' ), true ) && false !== self::inventory( $order, $journal );
	}

	private static function dto( $order, $journal ) {
		$currency = $journal['binding']['currency'];
		$remaining = $journal['binding']['total'];
		$operations = array();
		$review = ! empty( $journal['review'] ) || ! self::local_valid( $order, $journal );
		foreach ( $journal['operations'] as $uuid => $op ) {
			if ( ! in_array( $op['status'], array( 'failed', 'canceled' ), true ) ) { $remaining -= $op['amount']; }
			$review = $review || in_array( $op['status'], array( 'unknown', 'requires_action', 'needs_review' ), true ) || 'review' === $op['finalization'] || 'started' === $op['finalization'];
			$operations[] = array( 'request_id' => $uuid, 'amount' => self::decimal( $op['amount'], $currency ), 'status' => $op['status'], 'created_at' => gmdate( 'c', $op['created_at'] ), 'updated_at' => gmdate( 'c', $op['updated_at'] ), 'message' => self::message( $op['status'], $op['finalization'] ) );
		}
		$verified = (int) ( $journal['verified_at'] ?? 0 );
		$dto = array( 'order_id' => $order->get_id(), 'currency' => $currency, 'mode' => $journal['binding']['mode'], 'verified_at' => $verified ? gmdate( 'c', $verified ) : '', 'remaining_amount' => self::decimal( max( 0, $remaining ), $currency ), 'can_request' => ! $review && ! self::unsettled( $journal ) && $remaining > 0 && $verified >= time() - 600, 'needs_review' => $review, 'message' => $review ? __( 'Review this payment and its WooCommerce refund records before issuing another refund.', 'sa-hosted-checkout-for-woocommerce' ) : ( self::unsettled( $journal ) ? __( 'A refund is awaiting confirmation. Refresh its status; do not refund it again in Stripe.', 'sa-hosted-checkout-for-woocommerce' ) : __( 'Amount-only refunds do not allocate product, tax, shipping or fee amounts, restock products, or revoke downloads.', 'sa-hosted-checkout-for-woocommerce' ) ), 'operations' => $operations );
		if ( 'managed' === ( $journal['binding']['payment_model'] ?? '' ) ) {
			$dto['payment_model'] = 'managed';
			$dto['tax_reconciliation_required'] = true;
			$dto['message'] .= ' ' . __( 'Managed Payments refunds use the order currency. Reconcile Stripe refund documents and tax withholding separately; product and tax allocations in WooCommerce remain unchanged.', 'sa-hosted-checkout-for-woocommerce' );
		}
		return $dto;
	}

	private static function message( $status, $finalization ) {
		if ( in_array( $finalization, array( 'started', 'review' ), true ) ) { return __( 'Stripe and WooCommerce records need manual review. This operation will not be replayed.', 'sa-hosted-checkout-for-woocommerce' ); }
		$messages = array(
			'succeeded' => __( 'Stripe confirmed the refund.', 'sa-hosted-checkout-for-woocommerce' ),
			'failed' => __( 'Stripe reports that the refund failed.', 'sa-hosted-checkout-for-woocommerce' ),
			'canceled' => __( 'Stripe reports that the refund was canceled.', 'sa-hosted-checkout-for-woocommerce' ),
			'pending' => __( 'Stripe is processing this refund.', 'sa-hosted-checkout-for-woocommerce' ),
			'requires_action' => __( 'This refund requires attention in Stripe.', 'sa-hosted-checkout-for-woocommerce' ),
			'unknown' => __( 'The outcome is not yet known. Do not submit another refund.', 'sa-hosted-checkout-for-woocommerce' ),
			'submitting' => __( 'The refund request is being verified.', 'sa-hosted-checkout-for-woocommerce' ),
			'needs_review' => __( 'Review this refund in Stripe and WooCommerce.', 'sa-hosted-checkout-for-woocommerce' ),
		);
		return $messages[ $status ];
	}

	public static function view( $order_id ) {
		return SAHCFWC_Payment_Completion::with_order_lock( $order_id, function ( $order ) {
			if ( ! $order instanceof \WC_Order || SAHCFWC_Payment_Completion::GATEWAY !== $order->get_payment_method() ) { return self::error( 'identity', 409 ); }
			$journal = self::journal( $order );
			return $journal && $journal['binding'] ? self::dto( $order, $journal ) : self::error( 'identity', 409 );
		} );
	}

	public static function request( $order_id, $request_id, $amount, $note = '' ) {
		return self::run( $order_id, $request_id, $amount, $note );
	}

	public static function reconcile( $order_id ) {
		return self::run( $order_id );
	}

	/** A retry of a persisted operation is always GET-only, including after 24 hours. */
	private static function run( $order_id, $uuid = null, $amount = null, $note = '' ) {
		return SAHCFWC_Payment_Completion::with_order_lock( $order_id, function ( $order ) use ( $uuid, $amount, $note ) {
			$journal = $order instanceof \WC_Order ? self::journal( $order ) : false;
			$existing = $journal && null !== $uuid && is_string( $uuid ) && isset( $journal['operations'][ $uuid ] );
			$not_started = null !== $uuid && ! $existing;
			if ( ! $journal || ! self::binding( $order ) ) { return self::error( 'identity', 409, $not_started ); }
			$minor = null === $uuid ? null : self::minor( $amount, $journal['binding']['currency'] );
			if ( null !== $uuid && ( ! is_string( $uuid ) || ! preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $uuid ) || false === $minor || $minor <= 0 || ! is_string( $note ) || strlen( $note ) > 2000 || ( function_exists( 'mb_strlen' ) ? mb_strlen( $note, 'UTF-8' ) : strlen( $note ) ) > 500 || $note !== sanitize_textarea_field( $note ) ) ) { return self::error( 'input', 400, $not_started ); }
			if ( $existing && ( $journal['operations'][ $uuid ]['amount'] !== $minor || $journal['operations'][ $uuid ]['note'] !== $note ) ) { return self::error( 'operation_conflict', 409 ); }
			if ( ! self::local_valid( $order, $journal ) ) {
				$journal['review'] = 'local_conflict';
				self::save( $order, $journal );
				return null === $uuid || $existing ? self::dto( $order, $journal ) : self::error( 'local_conflict', 409, true );
			}
			$client = SAHCFWC_Payment_Completion::client_for_order( $order );
			if ( is_wp_error( $client ) ) { return self::error( 'configuration', 503, $not_started ); }
			$api_version = 'managed' === ( $journal['binding']['payment_model'] ?? '' )
				? SAHCFWC_Managed_Payments_Contract::API_VERSION : \SAHCFWC\Libraries\Stripe\Util\ApiVersion::CURRENT;
			$client = new \SAHCFWC\Libraries\Stripe\StripeClient( array( 'api_key' => $client->getApiKey(), 'stripe_version' => $api_version, 'max_network_retries' => 0 ) );
			$http = \SAHCFWC\Libraries\Stripe\ApiRequestor::httpClient();
			$timeouts = method_exists( $http, 'getTimeout' ) && method_exists( $http, 'getConnectTimeout' ) ? array( $http->getTimeout(), $http->getConnectTimeout() ) : null;
			if ( $timeouts ) { $http->setTimeout( 12 ); $http->setConnectTimeout( 4 ); }
			try {
				$remote = self::remote( $order, $journal, $client );
				if ( is_wp_error( $remote ) ) { return self::error( 'verification', 409, $not_started ); }
				$order = self::fresh( $order->get_id() );
				if ( ! self::local_valid( $order, $journal ) ) { $journal['review'] = 'concurrent_edit'; self::save( $order, $journal ); return self::dto( $order, $journal ); }
				self::sync( $order, $journal, $remote );
				$journal['verified_at'] = time();
				self::save( $order, $journal );
				self::finalize( $order, $journal );
				$order = self::fresh( $order->get_id() );
				if ( null === $uuid || $existing ) { self::schedule( $order, $journal ); return self::dto( $order, $journal ); }
				$dto = self::dto( $order, $journal );
				if ( ! $dto['can_request'] || $minor > self::minor( $dto['remaining_amount'], $dto['currency'] ) || count( $journal['operations'] ) >= self::LIMIT ) { return self::error( 'not_available', 409, true ); }
				$journal['operations'][ $uuid ] = self::operation( $minor, $note, 'plugin' );
				$journal['scheduled_attempts'] = 0;
				$not_started = false; // A failed verification read may follow a successful journal write.
				self::save( $order, $journal ); // MUST succeed before issuing the only POST for this UUID.
				try {
					$refund = $client->refunds->create( array( 'payment_intent' => $journal['binding']['intent'], 'amount' => $minor, 'reason' => 'requested_by_customer', 'metadata' => array( 'sahcfwc_order_id' => (string) $order->get_id(), 'sahcfwc_refund_operation' => $uuid ) ), array( 'idempotency_key' => 'sahcfwc-refund-' . $order->get_id() . '-' . $uuid ) );
					if ( ! self::valid_refund( $refund, $journal['binding'], $remote['charge'] ) || $minor !== self::value( $refund, 'amount' ) || $uuid !== self::value( self::value( $refund, 'metadata' ), 'sahcfwc_refund_operation' ) || (string) $order->get_id() !== self::value( self::value( $refund, 'metadata' ), 'sahcfwc_order_id' ) ) { throw new \RuntimeException( 'Unverified refund response.' ); }
					self::update_operation( $journal['operations'][ $uuid ], $refund );
				} catch ( \Throwable $e ) {
					$journal['operations'][ $uuid ]['status'] = 'unknown';
					$journal['operations'][ $uuid ]['updated_at'] = time();
				}
				self::save( $order, $journal );
				// Re-read persisted values after POST, not the pre-request WC object.
				$order = self::fresh( $order->get_id() );
				if ( ! self::local_valid( $order, $journal ) ) { $journal['review'] = 'concurrent_edit'; self::save( $order, $journal ); }
				else { self::finalize( $order, $journal ); }
				self::schedule( $order, $journal );
				return self::dto( self::fresh( $order->get_id() ), $journal );
			} catch ( \Throwable $e ) {
				return self::error( 'unavailable', 503, $not_started );
			} finally {
				if ( $timeouts ) { $http->setTimeout( $timeouts[0] ); $http->setConnectTimeout( $timeouts[1] ); }
			}
		} );
	}

	private static function metadata_matches( $metadata, $order ) {
		if ( 'managed' === $order->get_meta( 'sahcfwc_payment_model', true ) || '' !== $order->get_meta( 'sahcfwc_managed_payments_contract', true ) ) {
			$contract = self::managed_contract( $order );
			if ( ! $contract ) { return false; }
			foreach ( $contract['request_params']['metadata'] as $key => $value ) {
				if ( ! is_string( self::value( $metadata, $key ) ) || ! hash_equals( $value, self::value( $metadata, $key ) ) ) { return false; }
			}
			return true;
		}
		return (string) $order->get_id() === self::value( $metadata, 'sahcfwc_order_id' ) && hash_equals( $order->get_order_key(), (string) self::value( $metadata, 'sahcfwc_order_key', '' ) );
	}

	/** Authenticate the original session, PaymentIntent and captured charge in their integration currency. */
	private static function remote( $order, $journal, $client ) {
		$b = $journal['binding'];
		$session = $client->checkout->sessions->retrieve( $b['session'], array() );
		$intent = $client->paymentIntents->retrieve( $b['intent'], array() );
		if ( self::id( $session ) !== $b['session'] || 'checkout.session' !== self::value( $session, 'object' ) || 'complete' !== self::value( $session, 'status' ) || 'paid' !== self::value( $session, 'payment_status' ) || 'payment' !== self::value( $session, 'mode' ) || ( 'live' === $b['mode'] ) !== self::value( $session, 'livemode' ) || $b['currency'] !== self::value( $session, 'currency' ) || $b['total'] !== self::value( $session, 'amount_total' ) || $b['intent'] !== self::id( self::value( $session, 'payment_intent' ) ) || ! self::metadata_matches( self::value( $session, 'metadata' ), $order ) || self::id( $intent ) !== $b['intent'] || 'payment_intent' !== self::value( $intent, 'object' ) || 'succeeded' !== self::value( $intent, 'status' ) || $b['total'] !== self::value( $intent, 'amount_received' ) || $b['currency'] !== self::value( $intent, 'currency' ) || ( 'live' === $b['mode'] ) !== self::value( $intent, 'livemode' ) || ! self::metadata_matches( self::value( $intent, 'metadata' ), $order ) ) { return self::error( 'binding' ); }
		if ( 'managed' === ( $b['payment_model'] ?? '' ) ) {
			$ledger = $order->get_meta( 'sahcfwc_mp_final_ledger', true );
			$details = self::value( $session, 'total_details', array() );
			// Bind the verified gross/tax, not Session.amount_subtotal: inclusive
			// Stripe subtotals include tax while our ledger subtotal is customer net.
			if ( true !== self::value( self::value( $session, 'managed_payments' ), 'enabled' )
				|| ( $ledger['tax_minor'] ?? null ) !== self::value( $details, 'amount_tax' )
				|| 0 !== self::value( $details, 'amount_discount' ) || 0 !== self::value( $details, 'amount_shipping' ) ) { return self::error( 'managed_binding' ); }
		} elseif ( true === self::value( self::value( $session, 'managed_payments' ), 'enabled' ) ) { return self::error( 'unexpected_managed_payment' ); }
		$charge_id = self::id( self::value( $intent, 'latest_charge' ) );
		if ( ! $charge_id ) { return self::error( 'charge' ); }
		$charge = $client->charges->retrieve( $charge_id, array() );
		if ( self::id( $charge ) !== $charge_id || 'charge' !== self::value( $charge, 'object' ) || true !== self::value( $charge, 'paid' ) || true !== self::value( $charge, 'captured' ) || 'succeeded' !== self::value( $charge, 'status' ) || $b['currency'] !== self::value( $charge, 'currency' ) || $b['total'] !== self::value( $charge, 'amount' ) || $b['intent'] !== self::id( self::value( $charge, 'payment_intent' ) ) || ( 'live' === $b['mode'] ) !== self::value( $charge, 'livemode' ) || self::value( $charge, 'disputed', false ) ) { return self::error( 'charge' ); }
		$list = $client->refunds->all( array( 'payment_intent' => $b['intent'], 'limit' => self::LIMIT ) );
		$data = self::value( $list, 'data' );
		if ( 'list' !== self::value( $list, 'object' ) || ! is_array( $data ) || false !== self::value( $list, 'has_more' ) || count( $data ) > self::LIMIT ) { return self::error( 'list_limit' ); }
		$refunds = array();
		foreach ( $data as $refund ) {
			if ( ! self::valid_refund( $refund, $b, $charge_id ) || isset( $refunds[ self::id( $refund ) ] ) ) { return self::error( 'refund_binding' ); }
			$refunds[ self::id( $refund ) ] = $refund;
		}
		// Refresh at most one known unsettled ID. The complete authenticated list
		// above supplies every other status; Dashboard refunds must not turn one
		// reconciliation into an arbitrarily long series of individual HTTP calls.
		foreach ( $journal['operations'] as $op ) {
			if ( $op['stripe_id'] && ! in_array( $op['status'], array( 'succeeded', 'failed', 'canceled' ), true ) ) {
				$refund = $client->refunds->retrieve( $op['stripe_id'], array() );
				if ( ! self::valid_refund( $refund, $b, $charge_id ) || self::id( $refund ) !== $op['stripe_id'] ) { return self::error( 'refund_binding' ); }
				$refunds[ $op['stripe_id'] ] = $refund;
				break;
			}
		}
		$used = 0;
		foreach ( $refunds as $refund ) { if ( ! in_array( self::value( $refund, 'status' ), array( 'failed', 'canceled' ), true ) ) { $used += self::value( $refund, 'amount' ); } }
		$charge_refunded = self::value( $charge, 'amount_refunded' );
		if ( $used > $b['total'] || ! is_int( $charge_refunded ) || $charge_refunded < 0 || $charge_refunded > $used || ( true === self::value( $charge, 'refunded' ) && $b['total'] !== $charge_refunded ) ) { return self::error( 'amount' ); }
		return array( 'charge' => $charge_id, 'refunds' => $refunds );
	}

	private static function valid_refund( $refund, $binding, $charge ) {
		$amount = self::value( $refund, 'amount' );
		return 'refund' === self::value( $refund, 'object' ) && preg_match( '/^(re|pyr)_[A-Za-z0-9_]+$/D', self::id( $refund ) ) && $binding['intent'] === self::id( self::value( $refund, 'payment_intent' ) ) && $charge === self::id( self::value( $refund, 'charge' ) ) && is_int( $amount ) && $amount > 0 && $amount <= $binding['total'] && $binding['currency'] === self::value( $refund, 'currency' ) && self::minor( self::decimal( $amount, $binding['currency'] ), $binding['currency'] ) === $amount && ( null === self::value( $refund, 'livemode' ) || ( 'live' === $binding['mode'] ) === self::value( $refund, 'livemode' ) ) && in_array( self::value( $refund, 'status' ), array( 'succeeded', 'pending', 'requires_action', 'failed', 'canceled' ), true );
	}

	private static function operation( $amount, $note, $source ) {
		return array( 'amount' => $amount, 'note' => $note, 'source' => $source, 'status' => 'submitting', 'created_at' => time(), 'updated_at' => time(), 'stripe_id' => '', 'woo_refund_id' => 0, 'finalization' => 'none' );
	}

	private static function update_operation( &$op, $refund ) {
		$status = self::value( $refund, 'status' );
		if ( ( $op['stripe_id'] && $op['stripe_id'] !== self::id( $refund ) ) || $op['amount'] !== self::value( $refund, 'amount' ) || ( 'succeeded' === $op['status'] && 'succeeded' !== $status ) || ( in_array( $op['status'], array( 'failed', 'canceled' ), true ) && $op['status'] !== $status ) ) {
			$op['status'] = 'needs_review';
			$op['finalization'] = 'review';
		} elseif ( 'needs_review' !== $op['status'] ) { $op['stripe_id'] = self::id( $refund ); $op['status'] = $status; }
		$op['updated_at'] = time();
	}

	private static function sync( $order, &$journal, $remote ) {
		$seen = array();
		foreach ( $remote['refunds'] as $id => $refund ) {
			$uuid = '';
			foreach ( $journal['operations'] as $key => $op ) { if ( $id === $op['stripe_id'] ) { $uuid = $key; break; } }
			$metadata = self::value( $refund, 'metadata' );
			$claimed = (string) self::value( $metadata, 'sahcfwc_refund_operation', '' );
			if ( ! $uuid && isset( $journal['operations'][ $claimed ] ) && (string) $order->get_id() === self::value( $metadata, 'sahcfwc_order_id' ) ) { $uuid = $claimed; }
			if ( ! $uuid ) {
				$hash = hash( 'sha256', $id );
				$uuid = substr( $hash, 0, 8 ) . '-' . substr( $hash, 8, 4 ) . '-4' . substr( $hash, 13, 3 ) . '-8' . substr( $hash, 17, 3 ) . '-' . substr( $hash, 20, 12 );
				if ( isset( $journal['operations'][ $uuid ] ) || count( $journal['operations'] ) >= self::LIMIT ) { $journal['review'] = 'operation_limit'; continue; }
				$journal['operations'][ $uuid ] = self::operation( self::value( $refund, 'amount' ), '', 'stripe' );
			}
			if ( isset( $seen[ $uuid ] ) ) { $journal['review'] = 'duplicate_operation'; $journal['operations'][ $uuid ]['status'] = 'needs_review'; continue; }
			$seen[ $uuid ] = true;
			self::update_operation( $journal['operations'][ $uuid ], $refund );
		}
		foreach ( $journal['operations'] as $uuid => &$op ) {
			if ( $op['stripe_id'] && ! isset( $seen[ $uuid ] ) ) { $journal['review'] = 'missing_stripe_refund'; }
			if ( 'submitting' === $op['status'] && ! isset( $seen[ $uuid ] ) ) { $op['status'] = 'unknown'; }
		}
		unset( $op );
	}

	/** Never replay core refund/email actions after an ambiguous crash boundary. */
	private static function finalize( $order, &$journal ) {
		if ( ! empty( $journal['review'] ) ) { return; }
		foreach ( array_keys( $journal['operations'] ) as $uuid ) {
			$op = $journal['operations'][ $uuid ];
			if ( 'succeeded' !== $op['status'] || 'done' === $op['finalization'] ) { continue; }
			if ( 'none' !== $op['finalization'] ) { $journal['review'] = 'interrupted_finalization'; break; }
			$order = self::fresh( $order->get_id() );
			if ( ! self::local_valid( $order, $journal ) ) { $journal['review'] = 'local_conflict'; break; }
			$journal['operations'][ $uuid ]['finalization'] = 'started';
			self::save( $order, $journal );
			$refund_object = null;
			$attach = function ( $candidate ) use ( &$refund_object, $order, $op, $uuid, &$journal ) {
				if ( ! $candidate instanceof \WC_Order_Refund || $candidate->get_parent_id() !== $order->get_id() ) { return; }
				if ( null === $refund_object && ! $candidate->get_id() ) {
					$fresh = self::fresh( $order->get_id() );
					if ( self::binding( $fresh ) !== $journal['binding'] || false === self::inventory( $fresh, $journal ) || ! in_array( $fresh->get_status(), array( 'processing', 'completed', 'refunded' ), true ) ) { throw new \RuntimeException( 'Concurrent refund conflict.' ); }
					$refund_object = $candidate;
					$candidate->update_meta_data( self::REFUND_ID_META, $op['stripe_id'] );
					$candidate->update_meta_data( self::OPERATION_META, $uuid );
					$candidate->set_refunded_payment( true );
				}
			};
			add_action( 'woocommerce_before_order_refund_object_save', $attach, 1, 1 );
			try {
				$refund = wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => self::decimal( $op['amount'], $journal['binding']['currency'] ), 'reason' => $op['note'], 'refund_payment' => false, 'restock_items' => false, 'line_items' => array() ) );
				if ( is_wp_error( $refund ) || ! $refund instanceof \WC_Order_Refund || $refund !== $refund_object || $refund->get_meta( self::OPERATION_META, true ) !== $uuid ) { throw new \RuntimeException( 'Woo refund finalization interrupted.' ); }
				$journal['operations'][ $uuid ]['woo_refund_id'] = $refund->get_id();
				$journal['operations'][ $uuid ]['finalization'] = 'done';
				$journal['operations'][ $uuid ]['updated_at'] = time();
				$order = self::fresh( $order->get_id() );
				if ( ! self::local_valid( $order, $journal ) ) { $journal['review'] = 'concurrent_edit'; }
				self::save( $order, $journal );
			} catch ( \Throwable $e ) {
				$journal['operations'][ $uuid ]['finalization'] = 'review';
				$journal['review'] = 'interrupted_finalization';
				self::save( self::fresh( $order->get_id() ), $journal );
			} finally { remove_action( 'woocommerce_before_order_refund_object_save', $attach, 1 ); }
			if ( ! empty( $journal['review'] ) ) { break; }
		}
		if ( ! empty( $journal['review'] ) ) { self::save( self::fresh( $order->get_id() ), $journal ); }
	}

	/** Signed webhook dispatch is GET-only; never trust the event as settlement proof. */
	public static function handle_event( $type, $object, $livemode ) {
		if ( ! in_array( $type, array( 'refund.created', 'refund.updated', 'refund.failed' ), true ) || ! is_bool( $livemode ) || 'refund' !== self::value( $object, 'object' ) ) { return true; }
		$intent = self::id( self::value( $object, 'payment_intent' ) );
		if ( 0 !== strpos( $intent, 'pi_' ) ) { return true; }
		$orders = wc_get_orders( array( 'type' => 'shop_order', 'transaction_id' => $intent, 'limit' => 2, 'return' => 'objects' ) );
		if ( 1 !== count( $orders ) || SAHCFWC_Payment_Completion::GATEWAY !== $orders[0]->get_payment_method() || $orders[0]->get_transaction_id() !== $intent ) { return true; }
		if ( ( $livemode ? 'live' : 'test' ) !== $orders[0]->get_meta( 'sahcfwc_checkout_mode', true ) ) { return self::error( 'mode' ); }
		return self::reconcile( $orders[0]->get_id() );
	}

	private static function schedule( $order, &$journal ) {
		$args = array( $order->get_id() );
		if ( ! self::unsettled( $journal ) || ! empty( $journal['review'] ) ) { wp_clear_scheduled_hook( self::CRON_HOOK, $args ); return; }
		$delays = array( 300, 900, 3600, 21600, 86400 );
		$attempt = (int) ( $journal['scheduled_attempts'] ?? 0 );
		if ( $attempt >= count( $delays ) || wp_next_scheduled( self::CRON_HOOK, $args ) ) { return; }
		$journal['scheduled_attempts'] = $attempt + 1;
		self::save( $order, $journal );
		wp_schedule_single_event( time() + $delays[ $attempt ], self::CRON_HOOK, $args );
	}

	public static function scheduled_reconcile( $order_id ) {
		$result = self::reconcile( $order_id );
		if ( is_wp_error( $result ) ) {
			SAHCFWC_Payment_Completion::with_order_lock( $order_id, function ( $order ) {
				$journal = $order instanceof \WC_Order ? self::journal( $order ) : false;
				if ( $journal && $journal['binding'] ) { self::schedule( $order, $journal ); }
			} );
		}
	}
}
