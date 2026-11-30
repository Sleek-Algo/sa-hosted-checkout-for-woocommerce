<?php
/** Dedicated Managed Payments creation and immutable retry orchestration. */
namespace SAHCFWC\Classes;

require_once __DIR__ . '/class-sahcfwc-managed-payments-contract.php';
require_once __DIR__ . '/class-sahcfwc-managed-payments-guard.php';
require_once __DIR__ . '/class-sahcfwc-managed-payments-coupons.php';
require_once __DIR__ . '/class-sahcfwc-quantity-inventory.php';

final class SAHCFWC_Managed_Payments_Checkout {
	const CONTRACT = 'sahcfwc_managed_payments_contract';
	const SOURCE = 'sahcfwc_managed_payments_source';

	public static function register_hooks() {
		add_filter( 'woocommerce_cancel_unpaid_order', array( __CLASS__, 'should_cancel_unpaid_order' ), PHP_INT_MAX, 2 );
	}

	/** Unknown/corrupt nonstandard markers also enter the strict path, never ordinary fallback. */
	public static function is_managed( $order ) {
		if ( ! $order instanceof \WC_Order ) { return false; }
		$model = $order->get_meta( 'sahcfwc_payment_model', true );
		return ( '' !== $model && 'standard' !== $model ) || '' !== $order->get_meta( self::CONTRACT, true );
	}

	public static function credential_scope( $secret ) { return hash_hmac( 'sha256', 'sahcfwc-managed-payments-v1', $secret ); }
	public static function order_binding( $order ) { return hash_hmac( 'sha256', 'sahcfwc-managed-order-' . $order->get_id(), $order->get_order_key() ); }
	private static function error() {
		return new SAHCFWC_Managed_Payments_Exception( __( 'This Managed Payments checkout could not be verified. Please contact the store before paying again.', 'sa-hosted-checkout-for-woocommerce' ) );
	}

	private static function canonical( $value, $depth = 0 ) {
		if ( $depth > 12 ) { throw self::error(); }
		if ( is_array( $value ) ) {
			ksort( $value, SORT_STRING );
			foreach ( $value as $key => $entry ) { $value[$key] = self::canonical( $entry, $depth + 1 ); }
		} elseif ( ! is_int( $value ) && ! is_string( $value ) && ! is_bool( $value ) && null !== $value ) { throw self::error(); }
		return $value;
	}
	public static function source_hash( $source ) {
		$json = wp_json_encode( self::canonical( $source ) );
		if ( ! is_string( $json ) ) { throw self::error(); }
		return hash( 'sha256', $json );
	}

	/** Woo values are decimal strings. Bound conversion before floating arithmetic. */
	private static function minor( $value, $currency ) {
		if ( ! is_scalar( $value ) || is_bool( $value ) || ! preg_match( '/^(?:0|[1-9][0-9]*)(?:\.[0-9]+)?$/D', (string) $value )
			|| ! is_finite( (float) $value ) || (float) $value * SAHCFWC_Money::multiplier( $currency ) > 99999999 ) { throw self::error(); }
		if ( in_array( $currency, array( 'isk', 'ugx' ), true ) && (float) $value !== floor( (float) $value ) ) { throw self::error(); }
		return SAHCFWC_Money::to_minor( $value, $currency );
	}

	/** Financial data only: excludes addresses/status and never re-reads mutable catalog classification. */
	public static function source( $order ) {
		if ( ! $order instanceof \WC_Order || ! $order->get_id() || 'shop_order' !== $order->get_type()
			|| 'sahcfwc_stripe_checkout' !== $order->get_payment_method() || $order->get_items( 'fee' ) || $order->get_items( 'shipping' ) ) { throw self::error(); }
		$currency = strtolower( $order->get_currency() );
		$source = array( 'version' => 1, 'order_id' => $order->get_id(), 'currency' => $currency,
			'prices_include_tax' => $order->get_prices_include_tax( 'edit' ), 'items' => array(), 'coupons' => array(), 'tax_items' => array() );
		if ( ! is_bool( $source['prices_include_tax'] ) ) { throw self::error(); }
		foreach ( array( 'total' => 'total_minor', 'cart_tax' => 'cart_tax_minor', 'shipping_total' => 'shipping_minor',
			'shipping_tax' => 'shipping_tax_minor', 'discount_total' => 'discount_minor', 'discount_tax' => 'discount_tax_minor' ) as $getter => $key ) {
			$source[$key] = self::minor( $order->{'get_' . $getter}( 'edit' ), $currency );
		}
		if ( $source['shipping_minor'] || $source['shipping_tax_minor'] ) { throw self::error(); }
		foreach ( $order->get_items( 'line_item' ) as $id => $item ) {
			$q = $item->get_quantity( 'edit' );
			if ( ! $item instanceof \WC_Order_Item_Product || (int) $id !== $item->get_id() || $order->get_id() !== $item->get_order_id()
				|| ! is_numeric( $q ) || (float) $q !== floor( (float) $q ) || $q < 1 || $q > 999999 ) { throw self::error(); }
			$row = array( 'order_item_id' => (int) $id, 'product_id' => $item->get_product_id( 'edit' ), 'variation_id' => $item->get_variation_id( 'edit' ),
				'quantity' => (int) $q, 'name' => $item->get_name( 'edit' ), 'taxes' => $item->get_taxes( 'edit' ) );
			foreach ( array( 'subtotal', 'total', 'subtotal_tax', 'total_tax' ) as $field ) { $row[$field . '_minor'] = self::minor( $item->{'get_' . $field}( 'edit' ), $currency ); }
			$source['items'][(int) $id] = $row;
		}
		if ( ! $source['items'] ) { throw self::error(); }
		foreach ( $order->get_items( 'coupon' ) as $id => $item ) {
			$source['coupons'][(int) $id] = array( 'code' => $item->get_code( 'edit' ),
				'discount_minor' => self::minor( $item->get_discount( 'edit' ), $currency ), 'discount_tax_minor' => self::minor( $item->get_discount_tax( 'edit' ), $currency ) );
		}
		foreach ( $order->get_items( 'tax' ) as $id => $item ) {
			$source['tax_items'][(int) $id] = array( 'rate_id' => $item->get_rate_id( 'edit' ),
				'tax_total_minor' => self::minor( $item->get_tax_total( 'edit' ), $currency ), 'shipping_tax_total_minor' => self::minor( $item->get_shipping_tax_total( 'edit' ), $currency ),
				'label' => $item->get_label( 'edit' ), 'compound' => $item->get_compound( 'edit' ) );
		}
		return self::canonical( $source );
	}

	public static function validate_source( $order, $contract ) {
		try {
			$saved = $order->get_meta( self::SOURCE, true );
			$hash = $contract['snapshot']['source_snapshot_hash'] ?? '';
			if ( ! is_array( $saved ) || ! is_string( $hash ) || ! hash_equals( $hash, self::source_hash( $saved ) )
				|| ! hash_equals( $hash, self::source_hash( self::source( $order ) ) ) ) { throw self::error(); }
			return true;
		} catch ( \Throwable $e ) {
			return new \WP_Error( 'sahcfwc_mp_source_changed', __( 'This order changed after Managed Payments checkout was prepared. Verify the existing payment before retrying.', 'sa-hosted-checkout-for-woocommerce' ), array( 'status' => 409 ) );
		}
	}

	/** Reject inconsistent native totals before creating a new financial contract. */
	private static function consistent_source( $source ) {
		$net = 0; $discount = 0; $tax = 0; $discount_tax = 0;
		foreach ( $source['items'] as $row ) {
			if ( $row['subtotal_minor'] < $row['total_minor'] || $row['subtotal_tax_minor'] < $row['total_tax_minor'] ) { throw self::error(); }
			$net += $row['total_minor']; $discount += $row['subtotal_minor'] - $row['total_minor'];
			$tax += $row['total_tax_minor']; $discount_tax += $row['subtotal_tax_minor'] - $row['total_tax_minor'];
		}
		$coupon_discount = 0; $coupon_tax = 0; $tax_rows = 0;
		foreach ( $source['coupons'] as $row ) { $coupon_discount += $row['discount_minor']; $coupon_tax += $row['discount_tax_minor']; }
		foreach ( $source['tax_items'] as $row ) {
			if ( 0 !== $row['shipping_tax_total_minor'] ) { throw self::error(); }
			$tax_rows += $row['tax_total_minor'];
		}
		// Reject rather than silently shifting a rounding remainder into a customer's
		// agreed price. The original source remains intact for merchant review.
		if ( $source['total_minor'] !== $net + $source['cart_tax_minor'] || $source['discount_minor'] !== $discount
			|| $source['cart_tax_minor'] !== $tax || $source['cart_tax_minor'] !== $tax_rows
			|| $source['discount_tax_minor'] !== $discount_tax || $coupon_discount !== $discount || $coupon_tax !== $discount_tax ) {
			throw new SAHCFWC_Managed_Payments_Exception( __( 'The saved order totals, taxes or discounts do not reconcile for Managed Payments. Please contact the store before paying.', 'sa-hosted-checkout-for-woocommerce' ) );
		}
	}

	/** Confirm database durability, not just the mutable Woo object, before POST. */
	private static function durable( $order, $contract, $session_id = '' ) {
		$id = $order->get_id();
		if ( class_exists( '\\Automattic\\WooCommerce\\Caches\\OrderCache' ) ) { wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class )->remove( $id ); }
		$store = \WC_Data_Store::load( 'order' );
		if ( method_exists( $store->get_current_class_name(), 'clear_cached_data' ) ) { $store->clear_cached_data( array( $id ) ); }
		wp_cache_delete( $id, 'posts' ); wp_cache_delete( $id, 'post_meta' ); wp_cache_delete( 'order-items-' . $id, 'orders' );
		foreach ( $order->get_items( array( 'line_item', 'coupon', 'tax' ) ) as $item ) {
			wp_cache_delete( $item->get_id(), 'order_item_meta' );
			wp_cache_delete( \WC_Data::generate_meta_cache_key( $item->get_id(), 'order-items' ), 'order-items' );
		}
		$fresh = new \WC_Order( $id ); $fresh->read_meta_data( true );
		if ( ! $fresh->has_status( 'pending' ) || ! $fresh->needs_payment()
			|| $fresh->get_meta( self::CONTRACT, true ) !== $contract
			|| is_wp_error( self::validate_source( $fresh, $contract ) )
			|| $fresh->get_meta( SAHCFWC_Managed_Payments_Coupons::META, true ) !== $order->get_meta( SAHCFWC_Managed_Payments_Coupons::META, true )
			|| is_wp_error( SAHCFWC_Managed_Payments_Coupons::validate( $fresh ) ) ) { throw self::error(); }
		$expected = array( 'sahcfwc_payment_model' => 'managed', 'sahcfwc_checkout_payload_hash' => $contract['request_hash'],
			'sahcfwc_checkout_mode' => $contract['snapshot']['mode'], 'sahcfwc_checkout_currency' => $contract['snapshot']['currency'],
			'sahcfwc_checkout_expected_amount' => $contract['amount_minor'], 'sahcfwc_checkout_expires_at' => $contract['snapshot']['expires_at'],
			'sahcfwc_checkout_experience' => $contract['snapshot']['experience'], 'sahcfwc_stripe_checkout_session_id' => $session_id,
			'sahcfwc_mp_request_started_at' => $order->get_meta( 'sahcfwc_mp_request_started_at', true ) );
		foreach ( $expected as $key => $value ) {
			$saved = $fresh->get_meta( $key, true );
			if ( ! is_scalar( $saved ) || (string) $saved !== (string) $value ) { throw self::error(); }
		}
		return $fresh;
	}

	/** Invoked ONLY under the shared order lock, before any ordinary construction. */
	public static function maybe_create( $order, $secret ) {
		if ( ! $order instanceof \WC_Order ) { throw self::error(); }
		$owned = self::is_managed( $order );
		if ( ! $owned && ( $order->get_meta( 'sahcfwc_stripe_checkout_session_id', true ) || $order->get_meta( 'sahcfwc_checkout_payload_hash', true ) ) ) { return false; }
		if ( ! $owned ) {
			$decision = SAHCFWC_Managed_Payments_Catalog::evaluate_order( $order );
			SAHCFWC_Managed_Payments_Guard::assert_decision( $decision );
			if ( 'standard' === $decision['route'] ) { return false; }
		}
		if ( ! $order->needs_payment() || ! $order->has_status( 'pending' ) ) { throw self::error(); }
		if ( ! SAHCFWC_Managed_Payments_Guard::processing_available() || ! is_string( $secret )
			|| ! preg_match( '/^(sk|rk)_(test|live)_[A-Za-z0-9]{8,}$/D', $secret, $key_parts ) ) { throw self::error(); }
		$client = new \SAHCFWC\Libraries\Stripe\StripeClient( array( 'api_key' => $secret, 'stripe_version' => SAHCFWC_Managed_Payments_Contract::API_VERSION ) );
		if ( $owned ) {
			$contract = $order->get_meta( self::CONTRACT, true );
			if ( 'managed' !== $order->get_meta( 'sahcfwc_payment_model', true ) || ! is_array( $contract )
				|| ! SAHCFWC_Managed_Payments_Contract::verify( $contract, $contract['snapshot'] ?? array(), array( $contract['snapshot']['currency'] ?? '' ) )
				|| ! hash_equals( $contract['snapshot']['credential_scope'], self::credential_scope( $secret ) )
				|| $contract['snapshot']['mode'] !== $key_parts[2] || ! hash_equals( $contract['snapshot']['order_binding'], self::order_binding( $order ) )
				|| (string) $order->get_meta( 'sahcfwc_checkout_payload_hash', true ) !== $contract['request_hash'] ) { throw self::error(); }
			$id = (string) $order->get_meta( 'sahcfwc_stripe_checkout_session_id', true );
			if ( $id ) {
				$session = $client->checkout->sessions->retrieve( $id, array() );
				$valid = SAHCFWC_Managed_Payments_Completion::validate( $order, $session, $client );
				if ( is_wp_error( $valid ) ) { throw self::error(); }
				if ( 'open' === $session->status && (int) $session->expires_at > time() + 30 ) { return $session; }
				if ( 'expired' !== $session->status || 'unpaid' !== $session->payment_status ) { throw self::error(); }
				self::retire( $order, $contract, $id );
				return self::maybe_create( $order, $secret );
			}
			$started = $order->get_meta( 'sahcfwc_mp_request_started_at', true );
			if ( is_wp_error( self::validate_source( $order, $contract ) ) || is_wp_error( SAHCFWC_Managed_Payments_Coupons::validate( $order ) ) || ! is_numeric( $started ) || (int) $started <= 0
				|| time() - (int) $started >= 82800 ) {
				// Stripe may prune idempotency after 24h. Never reuse an old key to make a new payment.
				throw self::error();
			}
		} else {
			if ( 0 !== strpos( (string) get_option( 'sahcfwc_stripe_webhook_key', '' ), 'whsec_' ) ) {
				throw new SAHCFWC_Managed_Payments_Exception( __( 'Managed Payments requires a configured Stripe webhook. Please contact the store.', 'sa-hosted-checkout-for-woocommerce' ) );
			}
			$source = self::source( $order );
			self::consistent_source( $source );
			$mode = $key_parts[2]; $experience = SAHCFWC_Checkout_Experience::mode();
			if ( 'hosted' !== $experience ) {
				if ( ! SAHCFWC_Checkout_Experience::public_key( $mode ) ) { throw self::error(); }
				SAHCFWC_Checkout_Experience::payment_page_url( $order );
			}
			$urls = array();
			foreach ( 'hosted' === $experience ? array( 'success_url', 'cancel_url' ) : array( 'return_url' ) as $key ) {
				$action = 'cancel_url' === $key ? 'sahcfwc_stripe_cancel_order' : ( 'return_url' === $key ? 'sahcfwc_stripe_embedded_checkout_return' : 'sahcfwc_stripe_checkout_order' );
				$urls[$key] = add_query_arg( array( 'wc-ajax' => $action, 'order_id' => $order->get_id(), 'order_key' => $order->get_order_key() ), home_url( '/' ) );
				if ( 'cancel_url' !== $key ) { $urls[$key] .= '&sessionid={CHECKOUT_SESSION_ID}'; }
			}
			$home = wp_parse_url( home_url( '/' ) );
			$origin = $home['scheme'] . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );
			$lines = array(); $maxima = array();
			foreach ( $decision['items'] as $classified ) {
				$id = (int) substr( $classified['key'], strlen( 'order_item_' ) );
				if ( ! isset( $source['items'][$id] ) || true !== $classified['eligible'] ) { throw self::error(); }
				$row = $source['items'][$id];
				$lines[] = array( 'order_item_id' => $id, 'product_id' => $row['product_id'], 'variation_id' => $row['variation_id'],
					'quantity' => $row['quantity'], 'name' => $row['name'], 'tax_code' => $classified['tax_code'],
					'amount_minor' => $row['total_minor'] + ( $source['prices_include_tax'] ? $row['total_tax_minor'] : 0 ) );
				$maxima[$id] = $row['quantity'];
			}
			$snapshot = array( 'order_id' => $order->get_id(), 'order_binding' => self::order_binding( $order ),
				'source_snapshot_hash' => self::source_hash( $source ), 'generation' => (int) $order->get_meta( 'sahcfwc_checkout_generation', true ),
				'mode' => $mode, 'credential_scope' => self::credential_scope( $secret ), 'currency' => $source['currency'],
				'experience' => $experience, 'tax_behavior' => $source['prices_include_tax'] ? 'inclusive' : 'exclusive',
				'expires_at' => time() + 3600, 'store_origin' => $origin, 'return_urls' => $urls, 'lines' => $lines );
			$contract = SAHCFWC_Managed_Payments_Contract::build( $snapshot, array_map( 'strtolower', array_keys( get_woocommerce_currencies() ) ) );
			SAHCFWC_Quantity_Inventory::limits( $order, $maxima );
			SAHCFWC_Quantity_Inventory::reserve( $order, $maxima, $snapshot['expires_at'] );
			SAHCFWC_Managed_Payments_Coupons::reserve( $order, $snapshot['expires_at'] );
			$order->update_meta_data( 'sahcfwc_payment_model', 'managed' );
			$order->update_meta_data( self::CONTRACT, $contract ); $order->update_meta_data( self::SOURCE, $source );
			$order->update_meta_data( 'sahcfwc_checkout_mode', $mode );
			$order->update_meta_data( 'sahcfwc_checkout_currency', $source['currency'] );
			$order->update_meta_data( 'sahcfwc_checkout_expected_amount', $contract['amount_minor'] );
			$order->update_meta_data( 'sahcfwc_checkout_experience', $experience );
			$order->update_meta_data( 'sahcfwc_checkout_payload_hash', $contract['request_hash'] );
			$order->update_meta_data( 'sahcfwc_checkout_expires_at', $snapshot['expires_at'] );
			$order->update_meta_data( 'sahcfwc_mp_request_started_at', time() );
			$order->save();
		}
		// Never fall back to ordinary checkout on Stripe rejection or a lost response.
		$order = self::durable( $order, $contract );
		try {
			$session = $client->checkout->sessions->create( $contract['request_params'], array( 'idempotency_key' => $contract['idempotency_key'] ) );
		} catch ( \SAHCFWC\Libraries\Stripe\Exception\InvalidRequestException $error ) {
			if ( 400 === $error->getHttpStatus() && 'expires_at' === $error->getStripeParam() && $contract['snapshot']['expires_at'] < time() + 1800 ) {
				// Positive expiry rejection proves this exact request cannot be payable.
				self::retire( $order, $contract, '' );
			}
			throw $error;
		}
		$id = SAHCFWC_Payment_Completion::value( $session, 'id', '' );
		if ( ! is_string( $id ) || ! preg_match( '/^cs_(?:test_|live_)?[A-Za-z0-9]+$/D', $id ) ) { throw self::error(); }
		// Persist ownership even if later verification fails; never lose a possibly payable Session.
		$order->update_meta_data( 'sahcfwc_stripe_checkout_session_id', $id ); $order->save();
		$order = self::durable( $order, $contract, $id );
		$valid = SAHCFWC_Managed_Payments_Completion::validate( $order, $session, $client );
		if ( is_wp_error( $valid ) ) { throw self::error(); }
		if ( 'open' !== SAHCFWC_Payment_Completion::value( $session, 'status' ) ) { throw self::error(); }
		return $session;
	}

	private static function retire( $order, $contract, $id ) {
		if ( $order->get_meta( 'sahcfwc_mp_finalized_session_id', true ) || $order->get_meta( 'sahcfwc_mp_finalizing_ledger', true ) ) { throw self::error(); }
		$history = $order->get_meta( 'sahcfwc_mp_retired_attempts', true ); $history = is_array( $history ) ? $history : array();
		$history[] = array( 'session_id' => $id, 'contract_hash' => $contract['snapshot_hash'], 'generation' => $contract['snapshot']['generation'] );
		$order->update_meta_data( 'sahcfwc_mp_retired_attempts', array_slice( $history, -20 ) );
		foreach ( array( 'sahcfwc_payment_model', self::CONTRACT, self::SOURCE, 'sahcfwc_stripe_checkout_session_id', 'sahcfwc_checkout_payload_hash',
			'sahcfwc_checkout_expires_at', 'sahcfwc_checkout_expected_amount', 'sahcfwc_mp_request_started_at', SAHCFWC_Managed_Payments_Coupons::META ) as $key ) { $order->delete_meta_data( $key ); }
		$order->update_meta_data( 'sahcfwc_checkout_generation', (int) $contract['snapshot']['generation'] + 1 );
		$order->save();
	}

	public static function should_cancel_unpaid_order( $cancel, $order ) {
		if ( ! $cancel || ! self::is_managed( $order ) || ! $order->has_status( 'pending' ) ) { return $cancel; }
		$c = $order->get_meta( self::CONTRACT, true );
		if ( ! is_array( $c ) || ! SAHCFWC_Managed_Payments_Contract::verify( $c, $c['snapshot'] ?? array(), array( $c['snapshot']['currency'] ?? '' ) ) ) { return $cancel; }
		return time() < $c['snapshot']['expires_at'] + SAHCFWC_Quantity_Inventory::GRACE_SECONDS ? false : $cancel;
	}
}
