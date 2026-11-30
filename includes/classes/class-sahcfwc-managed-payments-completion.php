<?php
/** Stripe-authoritative customer accounting for explicitly bound Managed Payments. */
namespace SAHCFWC\Classes;

require_once __DIR__ . '/class-sahcfwc-managed-payments-contract.php';
require_once __DIR__ . '/class-sahcfwc-quantity-inventory.php';
require_once __DIR__ . '/class-sahcfwc-managed-payments-coupons.php';

final class SAHCFWC_Managed_Payments_Completion {
	const CONTRACT = 'sahcfwc_managed_payments_contract';
	const SOURCE = 'sahcfwc_managed_payments_source';
	const LEDGER = 'sahcfwc_mp_final_ledger';
	const FINAL_SESSION = 'sahcfwc_mp_finalized_session_id';
	const FINAL_HASH = 'sahcfwc_mp_final_hash';
	const PREPARING = 'sahcfwc_mp_finalizing_ledger';
	const TAX_CODE = 'SAHCFWC-MANAGED-PAYMENTS';

	public static function is_managed( $order ) {
		if ( ! $order instanceof \WC_Order ) { return false; }
		$model = $order->get_meta( 'sahcfwc_payment_model', true );
		return ( '' !== $model && 'standard' !== $model ) || '' !== $order->get_meta( self::CONTRACT, true );
	}
	private static function value( $object, $key, $default = null ) {
		if ( is_array( $object ) || $object instanceof \ArrayAccess ) { return isset( $object[$key] ) ? $object[$key] : $default; }
		return is_object( $object ) && isset( $object->$key ) ? $object->$key : $default;
	}
	private static function error( $status = 409 ) {
		return new \WP_Error( 'sahcfwc_managed_payment_mismatch', __( 'The Managed Payments order could not be verified. Please contact the store before retrying payment.', 'sa-hosted-checkout-for-woocommerce' ), array( 'status' => $status ) );
	}
	private static function nonnegative( $value ) { return is_int( $value ) && $value >= 0; }
	private static function sum( $a, $b ) {
		if ( ! self::nonnegative( $a ) || ! self::nonnegative( $b ) || $a > PHP_INT_MAX - $b ) { throw new \UnexpectedValueException( 'Invalid amount.' ); }
		return $a + $b;
	}
	private static function canonical( $value, $depth = 0 ) {
		if ( $depth > 12 ) { throw new \UnexpectedValueException( 'Invalid ledger.' ); }
		if ( ! is_array( $value ) ) {
			if ( ! is_int( $value ) && ! is_string( $value ) && ! is_bool( $value ) && null !== $value ) { throw new \UnexpectedValueException( 'Invalid ledger.' ); }
			return $value;
		}
		ksort( $value, SORT_STRING );
		foreach ( $value as $key => $entry ) { $value[$key] = self::canonical( $entry, $depth + 1 ); }
		return $value;
	}
	private static function same( $a, $b ) { return self::canonical( $a ) === self::canonical( $b ); }
	private static function digest( $value ) { return hash( 'sha256', wp_json_encode( self::canonical( $value ) ) ); }
	private static function contract( $order ) {
		$c = $order instanceof \WC_Order ? $order->get_meta( self::CONTRACT, true ) : null;
		if ( ! is_array( $c ) || 'managed' !== $order->get_meta( 'sahcfwc_payment_model', true ) || ! isset( $c['snapshot']['currency'], $c['snapshot']['order_id'] )
			|| $order->get_id() !== $c['snapshot']['order_id'] || strtolower( $order->get_currency() ) !== $c['snapshot']['currency']
			|| ! SAHCFWC_Managed_Payments_Contract::verify( $c, $c['snapshot'], array( $c['snapshot']['currency'] ) ) ) { return false; }
		$source = $order->get_meta( self::SOURCE, true );
		if ( ! is_array( $source ) || ! hash_equals( $c['snapshot']['source_snapshot_hash'], SAHCFWC_Managed_Payments_Checkout::source_hash( $source ) )
			|| ! hash_equals( $c['snapshot']['order_binding'], SAHCFWC_Managed_Payments_Checkout::order_binding( $order ) )
			|| $c['snapshot']['mode'] !== $order->get_meta( 'sahcfwc_checkout_mode', true )
			|| $c['snapshot']['currency'] !== $order->get_meta( 'sahcfwc_checkout_currency', true ) ) { return false; }
		return $c;
	}
	public static function metadata_matches( $order, $metadata ) {
		try {
			$c = self::contract( $order );
			if ( ! $c ) { return false; }
			foreach ( $c['request_params']['metadata'] as $key => $expected ) {
				$actual = self::value( $metadata, $key );
				if ( ! is_string( $actual ) || ! hash_equals( $expected, $actual ) ) { return false; }
			}
			return true;
		} catch ( \Throwable $error ) { return false; }
	}

	/** All provider data must come from authenticated reads. No writes unless called under the order lock. */
	public static function validate( $order, $session, $client, $apply = false ) {
		try {
			$c = self::contract( $order );
			if ( ! $c || 'sahcfwc_stripe_checkout' !== $order->get_payment_method() || 'trash' === $order->get_status() ) { return self::error(); }
			$s = $c['snapshot']; $id = self::value( $session, 'id' ); $saved = $order->get_meta( 'sahcfwc_stripe_checkout_session_id', true );
			if ( ! is_string( $id ) || '' === $id || ! is_string( $saved ) || ! hash_equals( $saved, $id )
				|| 'payment' !== self::value( $session, 'mode' ) || $s['currency'] !== self::value( $session, 'currency' )
				|| ( 'live' === $s['mode'] ) !== self::value( $session, 'livemode' )
				|| true !== self::value( self::value( $session, 'managed_payments' ), 'enabled' )
				|| ! self::metadata_matches( $order, self::value( $session, 'metadata' ) ) ) { return self::error(); }
			$status = self::value( $session, 'status' ); $paid = self::value( $session, 'payment_status' );
			if ( ! in_array( $status, array( 'open', 'complete', 'expired' ), true ) || ! in_array( $paid, array( 'paid', 'unpaid' ), true )
				|| ( 'paid' === $paid && 'complete' !== $status ) || ( $apply && 'complete' !== $status ) ) { return self::error(); }
			if ( 'complete' === $status && ( true !== self::value( self::value( $session, 'automatic_tax' ), 'enabled' )
				|| 'complete' !== self::value( self::value( $session, 'automatic_tax' ), 'status' ) ) ) { return self::error(); }
			if ( 'open' === $status && ( true !== self::value( self::value( $session, 'automatic_tax' ), 'enabled' )
				|| ! in_array( self::value( self::value( $session, 'automatic_tax' ), 'status' ), array( null, 'requires_location_inputs', 'complete' ), true ) ) ) { return self::error(); }
			$ledger = self::provider_ledger( $order, $session, $client, $c );
			if ( is_wp_error( $ledger ) ) { return $ledger; }
			if ( 'complete' === $status ) {
				$intent_id = self::value( $session, 'payment_intent' );
				if ( ! is_string( $intent_id ) ) { $intent_id = self::value( $intent_id, 'id' ); }
				if ( ! is_string( $intent_id ) || '' === $intent_id ) { return self::error(); }
				$intent = $client->paymentIntents->retrieve( $intent_id, array() );
				if ( $intent_id !== self::value( $intent, 'id' ) || ( 'live' === $s['mode'] ) !== self::value( $intent, 'livemode' )
					|| $s['currency'] !== self::value( $intent, 'currency' ) || $ledger['total_minor'] !== self::value( $intent, 'amount' )
					|| ! self::metadata_matches( $order, self::value( $intent, 'metadata' ) ) ) { return self::error(); }
				if ( 'paid' === $paid ) {
					if ( 'succeeded' !== self::value( $intent, 'status' ) || $ledger['total_minor'] !== self::value( $intent, 'amount_received' ) ) { return self::error(); }
				} elseif ( ! in_array( self::value( $intent, 'status' ), array( 'processing', 'requires_payment_method', 'requires_action', 'canceled' ), true )
					|| 0 !== self::value( $intent, 'amount_received' ) ) { return self::error(); }
				$presentment = self::presentment( self::value( $intent, 'presentment_details' ) );
				if ( false === $presentment || ( null !== $ledger['presentment'] && null !== $presentment && ! self::same( $ledger['presentment'], $presentment ) ) ) { return self::error(); }
				if ( null === $ledger['presentment'] ) { $ledger['presentment'] = $presentment; }
				$ledger['payment_intent'] = $intent_id;
			}
			$finalized = $order->get_meta( self::FINAL_SESSION, true );
			if ( $finalized ) {
				$stored = $order->get_meta( self::LEDGER, true ); $comparison = $ledger;
				$enrich = is_array( $stored ) && null === ( $stored['presentment'] ?? null ) && null !== $ledger['presentment'];
				if ( $enrich ) { $comparison['presentment'] = null; }
				if ( $id !== $finalized || ! self::same( $comparison, $stored ) ) { return self::error(); }
				$valid = self::validate_final_order( $order, $stored );
				if ( is_wp_error( $valid ) ) { return $valid; }
				if ( $apply && $enrich ) {
					$order->update_meta_data( self::LEDGER, $ledger ); $order->update_meta_data( self::FINAL_HASH, self::digest( $ledger ) );
					if ( ! $order->save() || is_wp_error( self::validate_final_order( self::fresh( $order ), $ledger ) ) ) { return self::error( 503 ); }
				}
				return $apply ? self::stock_ready( $order, $c ) : true;
			}
			$preparing = $order->get_meta( self::PREPARING, true );
			if ( $preparing ) {
				if ( 'complete' !== $status || ! self::same( $ledger, $preparing ) || ! self::native_matches( $order, $ledger, true ) ) { return self::error(); }
			} elseif ( is_wp_error( SAHCFWC_Managed_Payments_Checkout::validate_source( $order, $c ) ) ) { return self::error(); }
			if ( ! $apply ) { return 'open' === $status ? self::stock_ready( $order, $c ) : true; }
			if ( $order->is_paid() || $order->get_meta( 'sahcfwc_completed_session_id', true ) || $order->has_status( array( 'refunded', 'trash' ) ) ) { return self::error(); }
			$stock = self::stock_ready( $order, $c );
			if ( is_wp_error( $stock ) ) { return $stock; }
			return self::apply( $order, $ledger );
		} catch ( \Throwable $error ) { return self::error( 503 ); }
	}

	private static function presentment( $details ) {
		if ( null === $details ) { return null; }
		$amount = self::value( $details, 'presentment_amount' ); $currency = self::value( $details, 'presentment_currency' );
		return self::nonnegative( $amount ) && $amount > 0 && is_string( $currency ) && preg_match( '/^[a-z]{3}$/D', $currency )
			? array( 'currency' => $currency, 'amount_minor' => $amount ) : false;
	}

	private static function provider_ledger( $order, $session, $client, $c ) {
		$s = $c['snapshot']; $id = self::value( $session, 'id' ); $source = $order->get_meta( self::SOURCE, true );
		if ( ! is_array( $source ) || ! isset( $source['items'], $source['coupons'] ) ) { return self::error(); }
		$ledger = array( 'version' => 1, 'session_id' => $id, 'contract_hash' => $c['snapshot_hash'], 'currency' => $s['currency'],
			'subtotal_minor' => 0, 'tax_minor' => 0, 'total_minor' => 0, 'discount_minor' => 0, 'items' => array(), 'coupons' => array(),
			'payment_intent' => null, 'presentment' => self::presentment( self::value( $session, 'presentment_details' ) ), 'tax_responsibility' => 'unconfirmed' );
		if ( false === $ledger['presentment'] ) { return self::error(); }
		$seen = array(); $ids = array(); $cursor = ''; $stripe_subtotal = 0;
		do {
			$params = array( 'limit' => 100, 'expand' => array( 'data.price.product' ) );
			if ( $cursor ) { $params['starting_after'] = $cursor; }
			$page = $client->checkout->sessions->allLineItems( $id, $params );
			$data = self::value( $page, 'data' ); $more = self::value( $page, 'has_more' );
			if ( ! is_array( $data ) || ! $data || ! is_bool( $more ) || count( $data ) > 100 ) { return self::error(); }
			foreach ( $data as $line ) {
				$line_id = self::value( $line, 'id' ); $p = self::value( $line, 'price' ); $product = self::value( $p, 'product' );
				$m = self::value( $product, 'metadata' ); $key = self::value( $m, 'sahcfwc_line_key' );
				if ( ! is_string( $line_id ) || '' === $line_id || isset( $ids[$line_id] ) || ! is_string( $key ) || isset( $seen[$key] ) || ! isset( $c['line_map'][$key] ) ) { return self::error(); }
				$r = $c['line_map'][$key]; $tax_code = self::value( $product, 'tax_code' );
				if ( ! is_string( $tax_code ) ) { $tax_code = self::value( $tax_code, 'id' ); }
				if ( $r['quantity'] !== self::value( $line, 'quantity' ) || $r['unit_amount'] !== self::value( $p, 'unit_amount' )
					|| $s['currency'] !== self::value( $line, 'currency' ) || $s['currency'] !== self::value( $p, 'currency' )
					|| $s['tax_behavior'] !== self::value( $p, 'tax_behavior' ) || 'one_time' !== self::value( $p, 'type' )
					|| null !== self::value( $p, 'recurring' ) || null !== self::value( $p, 'transform_quantity' )
					|| ( 'live' === $s['mode'] ) !== self::value( $p, 'livemode' ) || $r['tax_code'] !== $tax_code ) { return self::error(); }
				foreach ( array( 'sahcfwc_order_item_id' => (string) $r['order_item_id'], 'sahcfwc_product_id' => (string) $r['product_id'],
					'sahcfwc_variation_id' => (string) $r['variation_id'], 'sahcfwc_contract_hash' => $c['snapshot_hash'] ) as $field => $expected ) {
					if ( $expected !== self::value( $m, $field ) ) { return self::error(); }
				}
				$subtotal = self::value( $line, 'amount_subtotal' ); $tax = self::value( $line, 'amount_tax' ); $gross = self::value( $line, 'amount_total' );
				// Stripe retains included tax in amount_subtotal. WooCommerce stores
				// item totals excluding tax, so derive net only after verifying gross.
				if ( ! self::nonnegative( $subtotal ) || ! self::nonnegative( $tax ) || ! self::nonnegative( $gross ) || $tax > $gross
					|| 0 !== self::value( $line, 'amount_discount' ) || $r['amount_minor'] !== $subtotal
					|| $gross !== ( 'inclusive' === $s['tax_behavior'] ? $subtotal : self::sum( $subtotal, $tax ) ) ) { return self::error(); }
				$net = $gross - $tax; $stripe_subtotal = self::sum( $stripe_subtotal, $subtotal );
				$oi = $r['order_item_id'];
				if ( ! isset( $ledger['items'][$oi] ) ) { $ledger['items'][$oi] = array( 'product_id' => $r['product_id'], 'variation_id' => $r['variation_id'],
					'quantity' => 0, 'net_minor' => 0, 'tax_minor' => 0, 'gross_minor' => 0, 'subtotal_minor' => 0, 'discount_minor' => 0 ); }
				foreach ( array( 'quantity' => $r['quantity'], 'net_minor' => $net, 'tax_minor' => $tax, 'gross_minor' => $gross ) as $field => $amount ) {
					$ledger['items'][$oi][$field] = self::sum( $ledger['items'][$oi][$field], $amount );
				}
				$ledger['subtotal_minor'] = self::sum( $ledger['subtotal_minor'], $net ); $ledger['tax_minor'] = self::sum( $ledger['tax_minor'], $tax );
				$ledger['total_minor'] = self::sum( $ledger['total_minor'], $gross ); $seen[$key] = true; $ids[$line_id] = true; $cursor = $line_id;
			}
			if ( count( $seen ) > count( $c['line_map'] ) || ( $more && count( $seen ) >= count( $c['line_map'] ) ) ) { return self::error(); }
		} while ( $more );
		$d = self::value( $session, 'total_details' );
		if ( count( $seen ) !== count( $c['line_map'] ) || $stripe_subtotal !== self::value( $session, 'amount_subtotal' )
			|| $ledger['total_minor'] !== self::value( $session, 'amount_total' ) || $ledger['tax_minor'] !== self::value( $d, 'amount_tax' )
			|| 0 !== self::value( $d, 'amount_discount' ) || 0 !== self::value( $d, 'amount_shipping' ) || $ledger['total_minor'] <= 0 ) { return self::error(); }
		foreach ( $ledger['items'] as $oi => &$item ) {
			if ( ! isset( $source['items'][$oi] ) ) { return self::error(); }
			$original = $source['items'][$oi];
			$before = $original['subtotal_minor']; $after = $original['total_minor'];
			if ( 'inclusive' === $s['tax_behavior'] ) { $before = self::sum( $before, $original['subtotal_tax_minor'] ); $after = self::sum( $after, $original['total_tax_minor'] ); }
			if ( $before < $after || $original['quantity'] !== $item['quantity'] ) { return self::error(); }
			$item['discount_minor'] = $before - $after; $item['subtotal_minor'] = self::sum( $item['net_minor'], $item['discount_minor'] );
			$ledger['discount_minor'] = self::sum( $ledger['discount_minor'], $item['discount_minor'] );
		}
		unset( $item );
		foreach ( $source['coupons'] as $ci => $coupon ) {
			$discount = $coupon['discount_minor'];
			if ( 'inclusive' === $s['tax_behavior'] ) { $discount = self::sum( $discount, $coupon['discount_tax_minor'] ); }
			$ledger['coupons'][$ci] = array( 'code' => $coupon['code'], 'discount_minor' => $discount );
		}
		return self::canonical( $ledger );
	}

	/** Read-only native accounting check used by refund synchronization. */
	public static function validate_final_order( $order, $ledger ) {
		try {
			$c = self::contract( $order );
			if ( ! $c || ! is_array( $ledger ) || 1 !== ( $ledger['version'] ?? null ) || $c['snapshot_hash'] !== ( $ledger['contract_hash'] ?? null )
				|| $c['snapshot']['currency'] !== ( $ledger['currency'] ?? null ) || ( $ledger['session_id'] ?? null ) !== $order->get_meta( self::FINAL_SESSION, true )
				|| ! hash_equals( (string) $order->get_meta( self::FINAL_HASH, true ), self::digest( $ledger ) ) || ! self::native_matches( $order, $ledger ) ) { return self::error(); }
			return true;
		} catch ( \Throwable $error ) { return self::error(); }
	}

	private static function allowed( $current, $target, $original, $partial ) { return $current === $target || ( $partial && $current === $original ); }
	private static function native_matches( $order, $ledger, $partial = false ) {
		$current = SAHCFWC_Managed_Payments_Checkout::source( $order ); $original = $order->get_meta( self::SOURCE, true );
		if ( ! is_array( $original ) || $current['order_id'] !== $original['order_id'] || $current['currency'] !== $ledger['currency']
			|| $current['prices_include_tax'] !== $original['prices_include_tax'] || array_keys( $current['items'] ) !== array_keys( $original['items'] )
			|| array_keys( $current['coupons'] ) !== array_keys( $original['coupons'] ) || count( $ledger['items'] ) !== count( $current['items'] ) ) { return false; }
		foreach ( array( 'total_minor' => $ledger['total_minor'], 'cart_tax_minor' => $ledger['tax_minor'], 'shipping_minor' => 0, 'shipping_tax_minor' => 0,
			'discount_minor' => $ledger['discount_minor'], 'discount_tax_minor' => 0 ) as $key => $target ) {
			if ( ! self::allowed( $current[$key], $target, $original[$key], $partial ) ) { return false; }
		}
		foreach ( $current['items'] as $id => $item ) {
			if ( ! isset( $ledger['items'][$id] ) ) { return false; }
			$r = $ledger['items'][$id]; $o = $original['items'][$id];
			foreach ( array( 'order_item_id', 'product_id', 'variation_id', 'quantity', 'name' ) as $key ) { if ( $item[$key] !== $o[$key] ) { return false; } }
			foreach ( array( 'subtotal_minor' => $r['subtotal_minor'], 'total_minor' => $r['net_minor'], 'subtotal_tax_minor' => $r['tax_minor'], 'total_tax_minor' => $r['tax_minor'] ) as $key => $target ) {
				if ( ! self::allowed( $item[$key], $target, $o[$key], $partial ) ) { return false; }
			}
			$target_taxes = self::item_taxes( $r['tax_minor'], $ledger['currency'] );
			if ( ! self::same_taxes( $item['taxes'], $target_taxes, $ledger['currency'] ) && ( ! $partial || ! self::same_taxes( $item['taxes'], $o['taxes'], $ledger['currency'] ) ) ) { return false; }
		}
		foreach ( $current['coupons'] as $id => $coupon ) {
			if ( ! isset( $ledger['coupons'][$id] ) || $coupon['code'] !== $ledger['coupons'][$id]['code']
				|| ! self::allowed( $coupon['discount_minor'], $ledger['coupons'][$id]['discount_minor'], $original['coupons'][$id]['discount_minor'], $partial )
				|| ! self::allowed( $coupon['discount_tax_minor'], 0, $original['coupons'][$id]['discount_tax_minor'], $partial ) ) { return false; }
		}
		$mp_taxes = 0;
		foreach ( $order->get_items( 'tax' ) as $id => $tax ) {
			if ( self::TAX_CODE === $tax->get_name() && 0 === (int) $tax->get_rate_id() && ! $tax->get_compound()
				&& self::minor( $tax->get_tax_total(), $ledger['currency'] ) === $ledger['tax_minor'] && 0 === self::minor( $tax->get_shipping_tax_total(), $ledger['currency'] ) ) { ++$mp_taxes; continue; }
			if ( ! $partial || ! isset( $original['tax_items'][$id] ) || ! self::same( $current['tax_items'][$id], $original['tax_items'][$id] ) ) { return false; }
		}
		if ( $mp_taxes > 1 || ( ! $partial && $mp_taxes !== ( $ledger['tax_minor'] > 0 ? 1 : 0 ) ) ) { return false; }
		$expected = $order->get_meta( 'sahcfwc_checkout_expected_amount', true );
		$c = $order->get_meta( self::CONTRACT, true );
		return ( is_int( $expected ) || ( is_string( $expected ) && preg_match( '/^(0|[1-9][0-9]*)$/D', $expected ) ) )
			&& self::allowed( (int) $expected, $ledger['total_minor'], $c['amount_minor'], $partial );
	}
	private static function minor( $value, $currency ) { return SAHCFWC_Money::to_minor( $value, $currency ); }
	private static function major( $minor, $currency ) {
		$multiplier = SAHCFWC_Money::multiplier( $currency );
		return (string) intdiv( $minor, $multiplier ) . ( 1 === $multiplier ? '' : '.' . str_pad( (string) ( $minor % $multiplier ), 1000 === $multiplier ? 3 : 2, '0', STR_PAD_LEFT ) );
	}
	private static function item_taxes( $minor, $currency ) {
		$amounts = $minor > 0 ? array( 0 => self::major( $minor, $currency ) ) : array();
		return array( 'total' => $amounts, 'subtotal' => $amounts );
	}
	private static function same_taxes( $a, $b, $currency ) {
		foreach ( array( &$a, &$b ) as &$set ) {
			if ( ! is_array( $set ) ) { return false; }
			foreach ( $set as &$values ) { if ( ! is_array( $values ) ) { return false; } foreach ( $values as &$value ) { $value = self::minor( $value, $currency ); } unset( $value ); } unset( $values );
		} unset( $set );
		return self::same( $a, $b );
	}
	private static function stock_ready( $order, $c ) {
		$coupons = SAHCFWC_Managed_Payments_Coupons::validate( $order );
		if ( is_wp_error( $coupons ) ) { return $coupons; }
		if ( $order->is_paid() || $order->get_meta( 'sahcfwc_completed_session_id', true ) || $order->get_data_store()->get_stock_reduced( $order->get_id() ) ) { return true; }
		$quantities = array(); foreach ( $c['snapshot']['lines'] as $line ) { $quantities[$line['order_item_id']] = $line['quantity']; }
		if ( SAHCFWC_Quantity_Inventory::has_current_reservation( $order, $quantities ) ) { return true; }
		return new \WP_Error( 'sahcfwc_managed_stock_review', __( 'This payment requires an inventory review before fulfillment. Please contact the store.', 'sa-hosted-checkout-for-woocommerce' ), array( 'status' => 503 ) );
	}
	private static function fresh( $order ) {
		global $wpdb;
		$id = $order->get_id();
		if ( class_exists( '\\Automattic\\WooCommerce\\Caches\\OrderCache' ) ) { wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class )->remove( $id ); }
		$store = \WC_Data_Store::load( 'order' );
		if ( method_exists( $store->get_current_class_name(), 'clear_cached_data' ) ) { $store->clear_cached_data( array( $id ) ); }
		wp_cache_delete( $id, 'posts' ); wp_cache_delete( $id, 'post_meta' ); wp_cache_delete( 'order-items-' . $id, 'orders' );
		$item_ids = $wpdb->get_col( $wpdb->prepare( "SELECT order_item_id FROM {$wpdb->prefix}woocommerce_order_items WHERE order_id = %d LIMIT 1001", $id ) );
		if ( $wpdb->last_error || ! is_array( $item_ids ) || count( $item_ids ) > 1000 ) { throw new \RuntimeException( 'Unable to verify saved order.' ); }
		foreach ( $item_ids as $item_id ) {
			wp_cache_delete( $item_id, 'order_item_meta' );
			wp_cache_delete( \WC_Data::generate_meta_cache_key( $item_id, 'order-items' ), 'order-items' );
		}
		$copy = new \WC_Order( $id ); $copy->read_meta_data( true ); return $copy;
	}
	private static function apply( $order, $ledger ) {
		$order->update_meta_data( self::PREPARING, $ledger );
		if ( ! $order->save() ) { return self::error( 503 ); }
		// Woo save() may return an ID after swallowing a storage error. Prove the
		// journal survived an uncached read before changing any financial field.
		$persisted = self::fresh( $order ); $contract = self::contract( $persisted );
		if ( ! $contract || $contract['snapshot_hash'] !== $ledger['contract_hash']
			|| $persisted->get_meta( 'sahcfwc_stripe_checkout_session_id', true ) !== $ledger['session_id']
			|| ! self::same( $ledger, $persisted->get_meta( self::PREPARING, true ) ) || ! self::native_matches( $persisted, $ledger, true ) ) { return self::error( 503 ); }
		foreach ( $ledger['items'] as $id => $row ) {
			$item = $order->get_item( $id, false ); if ( ! $item instanceof \WC_Order_Item_Product ) { return self::error(); }
			$item->set_subtotal( self::major( $row['subtotal_minor'], $ledger['currency'] ) ); $item->set_total( self::major( $row['net_minor'], $ledger['currency'] ) );
			$item->set_taxes( self::item_taxes( $row['tax_minor'], $ledger['currency'] ) );
		}
		foreach ( $ledger['coupons'] as $id => $row ) {
			$coupon = $order->get_item( $id, false ); $coupon->set_discount( self::major( $row['discount_minor'], $ledger['currency'] ) ); $coupon->set_discount_tax( 0 );
		}
		// Never calculate_taxes()/calculate_totals(): Stripe owns the final customer-tax calculation.
		foreach ( $order->get_items( 'tax' ) as $id => $tax ) { $order->remove_item( $id ); }
		if ( $ledger['tax_minor'] > 0 ) {
			$tax = new \WC_Order_Item_Tax(); $tax->set_rate_id( 0 ); $tax->set_name( self::TAX_CODE );
			$tax->set_label( __( 'Tax calculated by Stripe', 'sa-hosted-checkout-for-woocommerce' ) ); $tax->set_compound( false );
			$tax->set_tax_total( self::major( $ledger['tax_minor'], $ledger['currency'] ) ); $tax->set_shipping_tax_total( 0 ); $order->add_item( $tax );
		}
		$order->set_discount_total( self::major( $ledger['discount_minor'], $ledger['currency'] ) ); $order->set_discount_tax( 0 );
		$order->set_cart_tax( self::major( $ledger['tax_minor'], $ledger['currency'] ) ); $order->set_shipping_tax( 0 ); $order->set_shipping_total( 0 );
		$order->set_total( self::major( $ledger['total_minor'], $ledger['currency'] ) );
		$order->update_meta_data( 'sahcfwc_checkout_expected_amount', $ledger['total_minor'] );
		if ( ! $order->save() || ! self::native_matches( self::fresh( $order ), $ledger ) ) { return self::error( 503 ); }
		$order->update_meta_data( self::LEDGER, $ledger ); $order->update_meta_data( self::FINAL_HASH, self::digest( $ledger ) );
		if ( ! $order->save() ) { return self::error( 503 ); }
		$fresh = self::fresh( $order );
		if ( ! self::same( $ledger, $fresh->get_meta( self::LEDGER, true ) ) || self::digest( $ledger ) !== $fresh->get_meta( self::FINAL_HASH, true ) ) { return self::error( 503 ); }
		$order->update_meta_data( self::FINAL_SESSION, $ledger['session_id'] ); $order->delete_meta_data( self::PREPARING );
		if ( ! $order->save() ) { return self::error( 503 ); }
		return self::validate_final_order( self::fresh( $order ), $ledger );
	}
}
