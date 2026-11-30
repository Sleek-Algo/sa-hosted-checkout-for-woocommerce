<?php
/**
 * Read-only WooCommerce catalog adapter for Managed Payments routing.
 *
 * This class does not create Stripe products, change an order, certify account
 * eligibility, or enable payment processing. Decisions describe configuration
 * only; the checkout caller must enforce the separate implementation/readiness
 * gate before creating any Managed Payments Session.
 *
 * @package sa-hosted-checkout-for-woocommerce
 */
namespace SAHCFWC\Classes;

require_once __DIR__ . '/class-sahcfwc-managed-payments-policy.php';
require_once __DIR__ . '/class-sahcfwc-managed-payments-settings.php';

final class SAHCFWC_Managed_Payments_Catalog {

	const PRODUCT_MODE = '_sahcfwc_mp_mode';
	const PRODUCT_TAX_CODE = '_sahcfwc_mp_tax_code';
	const PRODUCT_ATTESTATION = '_sahcfwc_mp_eligibility_attested';

	/** Read persisted global settings; never infer opt-in from truthy values. */
	public static function get_settings() {
		try {
			return SAHCFWC_Managed_Payments_Settings::policy_settings();
		} catch ( \Throwable $error ) {
			return self::error( 'settings_read_failed' );
		}
	}

	/**
	 * Read authoritative product records, not the cart's mutable `data` object.
	 * Returns the pure policy decision plus context, or WP_Error for structural
	 * corruption. Globally disabled processing preserves ordinary checkout without
	 * touching the cart. No caller-supplied classification/settings are accepted.
	 */
	public static function evaluate_cart( $cart ) {
		$settings = self::get_settings();
		$early = self::global_decision( $settings );
		if ( null !== $early ) { return $early; }
		if ( ! $cart instanceof \WC_Cart ) { return self::error( 'invalid_cart' ); }
		try {
			$contents = $cart->get_cart();
			if ( ! is_array( $contents ) ) { return self::error( 'invalid_cart_items' ); }
			$rows = array();
			$limitations = array();
			foreach ( $contents as $key => $item ) {
				if ( ! is_string( $key ) || '' === $key || ! is_array( $item )
					|| ! array_key_exists( 'product_id', $item ) || ! array_key_exists( 'variation_id', $item )
					|| ! array_key_exists( 'quantity', $item ) ) { return self::error( 'invalid_cart_item' ); }
				$row = self::product_row( $item['product_id'], $item['variation_id'], $item['quantity'] );
				if ( is_wp_error( $row ) ) { return $row; }
				$rows[$key] = $row['item'];
				foreach ( $row['limitations'] as $reason ) { $limitations[] = array( 'item_key' => $key, 'code' => $reason ); }
			}
			$fees = $cart->get_fees();
			if ( ! is_array( $fees ) ) { return self::error( 'invalid_fees' ); }
			if ( $fees ) { $limitations[] = array( 'code' => 'fees_not_supported' ); }
			$shipping = self::shipping_limitation( $cart->get_shipping_total(), $cart->get_shipping_tax() );
			if ( is_wp_error( $shipping ) ) { return $shipping; }
			if ( $shipping ) { $limitations[] = array( 'code' => 'shipping_not_supported' ); }
			return self::decide( $settings, $rows, $limitations, 'cart' );
		} catch ( \Throwable $error ) {
			return self::error( 'catalog_read_failed' );
		}
	}

	/** Evaluate saved order-owned items; no cart, request or current customer data. */
	public static function evaluate_order( $order ) {
		$settings = self::get_settings();
		$early = self::global_decision( $settings );
		if ( null !== $early ) { return $early; }
		if ( ! $order instanceof \WC_Order ) { return self::error( 'invalid_order' ); }
		try {
			if ( 'shop_order' !== $order->get_type() || ! self::positive_id( $order->get_id() ) ) { return self::error( 'invalid_order' ); }
			$items = $order->get_items( 'line_item' );
			if ( ! is_array( $items ) ) { return self::error( 'invalid_order_items' ); }
			$rows = array();
			$limitations = array();
			foreach ( $items as $item_id => $item ) {
				if ( ! $item instanceof \WC_Order_Item_Product || ! self::positive_id( $item_id )
					|| $item_id !== $item->get_id() || $order->get_id() !== $item->get_order_id( 'edit' ) ) {
					return self::error( 'invalid_order_item_identity' );
				}
				$row = self::product_row( $item->get_product_id( 'edit' ), $item->get_variation_id( 'edit' ), $item->get_quantity( 'edit' ) );
				if ( is_wp_error( $row ) ) { return $row; }
				$key = 'order_item_' . $item_id;
				$rows[$key] = $row['item'];
				foreach ( $row['limitations'] as $reason ) { $limitations[] = array( 'item_key' => $key, 'code' => $reason ); }
			}
			$fees = $order->get_items( 'fee' );
			$shipping_items = $order->get_items( 'shipping' );
			if ( ! is_array( $fees ) || ! is_array( $shipping_items ) ) { return self::error( 'invalid_order_charges' ); }
			if ( $fees ) { $limitations[] = array( 'code' => 'fees_not_supported' ); }
			$shipping = self::shipping_limitation( $order->get_shipping_total( 'edit' ), $order->get_shipping_tax( 'edit' ) );
			if ( is_wp_error( $shipping ) ) { return $shipping; }
			if ( $shipping || $shipping_items ) { $limitations[] = array( 'code' => 'shipping_not_supported' ); }
			return self::decide( $settings, $rows, $limitations, 'order' );
		} catch ( \Throwable $error ) {
			return self::error( 'catalog_read_failed' );
		}
	}

	/** Preserve the policy's strict global checks before any catalog lookup. */
	private static function global_decision( $settings ) {
		if ( is_wp_error( $settings ) ) { return $settings; }
		$result = SAHCFWC_Managed_Payments_Policy::evaluate( $settings, array() );
		return 'empty_cart' === $result['reason']['code'] ? null : $result;
	}

	private static function positive_id( $value ) {
		return is_int( $value ) && $value > 0;
	}

	private static function error( $reason ) {
		return new \WP_Error(
			'sahcfwc_managed_payments_catalog',
			__( 'The cart could not be verified for Managed Payments. Please refresh your cart or contact the store.', 'sa-hosted-checkout-for-woocommerce' ),
			array( 'status' => 409, 'reason' => $reason )
		);
	}

	/** Positive decimal values only; never accept booleans, exponents or NaN. */
	private static function decimal_number( $value ) {
		if ( is_int( $value ) || is_float( $value ) ) { return is_finite( (float) $value ) ? (float) $value : null; }
		if ( is_string( $value ) && preg_match( '/^-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?$/D', $value ) ) {
			$number = (float) $value;
			return is_finite( $number ) ? $number : null;
		}
		return null;
	}

	private static function shipping_limitation( $total, $tax ) {
		$total_number = self::decimal_number( $total );
		$tax_number = self::decimal_number( $tax );
		if ( null === $total_number || null === $tax_number ) { return self::error( 'invalid_shipping' ); }
		// Do not round very small decimal strings down to zero during eligibility.
		return 0.0 !== $total_number || 0.0 !== $tax_number
			|| ( is_string( $total ) && preg_match( '/[1-9]/', $total ) )
			|| ( is_string( $tax ) && preg_match( '/[1-9]/', $tax ) );
	}

	private static function product_row( $product_id, $variation_id, $quantity ) {
		if ( ! self::positive_id( $product_id ) || ! is_int( $variation_id ) || $variation_id < 0 ) {
			return self::error( 'invalid_product_identity' );
		}
		$number = self::decimal_number( $quantity );
		if ( null === $number || $number <= 0 ) { return self::error( 'invalid_quantity' ); }
		$purchased_id = $variation_id ?: $product_id;
		$product = wc_get_product( $purchased_id );
		if ( ! $product instanceof \WC_Product || $product->get_id() !== $purchased_id ) { return self::error( 'product_unavailable' ); }
		$type = $product->get_type();
		$is_variation = $variation_id > 0;
		if ( $is_variation !== ( 'variation' === $type ) ) { return self::error( 'product_type_identity_mismatch' ); }
		$virtual = $product->get_virtual( 'edit' );
		if ( ! is_bool( $virtual ) ) { return self::error( 'invalid_product_virtual_state' ); }
		$limitations = array();
		if ( ! in_array( $type, array( 'simple', 'variation' ), true ) ) { $limitations[] = 'product_type_not_supported'; }
		if ( floor( $number ) !== $number || $number > 999999
			|| ( is_string( $quantity ) && ! preg_match( '/^(?:0|[1-9][0-9]*)(?:\.0+)?$/D', $quantity ) ) ) {
			$limitations[] = 'quantity_not_supported';
		}
		$row = array(
			'id' => $purchased_id, 'is_virtual' => $virtual, 'is_variation' => $is_variation,
			'settings_source' => 'self', 'classification' => null,
		);
		$mode = self::stored_mode( $product, $is_variation );
		if ( $is_variation ) {
			if ( ! $product instanceof \WC_Product_Variation || $product->get_parent_id( 'edit' ) !== $product_id || $product_id === $variation_id ) {
				return self::error( 'variation_parent_mismatch' );
			}
			$parent = wc_get_product( $product_id );
			if ( ! $parent instanceof \WC_Product || $parent->get_id() !== $product_id || 'variable' !== $parent->get_type() ) {
				return self::error( 'variation_parent_unavailable' );
			}
			if ( 'inherit' === $mode ) {
				$row['settings_source'] = 'parent';
				$row['parent_id'] = $product_id;
				$row['parent_classification'] = self::classification( $parent, self::stored_mode( $parent, false ), false );
			} else {
				$row['classification'] = self::classification( $product, $mode, true );
			}
		} else {
			$row['classification'] = self::classification( $product, $mode, false );
		}
		return array( 'item' => $row, 'limitations' => $limitations );
	}

	private static function stored_mode( $product, $is_variation ) {
		if ( ! $product->meta_exists( self::PRODUCT_MODE ) ) { return $is_variation ? 'inherit' : 'disabled'; }
		return $product->get_meta( self::PRODUCT_MODE, true, 'edit' );
	}

	/** Inheritance selects this complete bundle; no individual value is borrowed. */
	private static function classification( $product, $mode, $is_variation ) {
		$enabled_mode = $is_variation ? 'override' : 'enabled';
		if ( 'disabled' === $mode ) { return array( 'managed_payments_opt_in' => false ); }
		if ( $enabled_mode !== $mode ) { return array( 'managed_payments_opt_in' => null ); }
		$attestation = $product->meta_exists( self::PRODUCT_ATTESTATION ) ? $product->get_meta( self::PRODUCT_ATTESTATION, true, 'edit' ) : 'no';
		return array(
			'managed_payments_opt_in' => true,
			'eligibility_attested' => 'yes' === $attestation ? true : ( 'no' === $attestation ? false : null ),
			'tax_code' => $product->get_meta( self::PRODUCT_TAX_CODE, true, 'edit' ),
		);
	}

	private static function decide( $settings, $rows, $limitations, $source ) {
		$result = SAHCFWC_Managed_Payments_Policy::evaluate( $settings, $rows );
		$result['context'] = array( 'source' => $source, 'limitations' => $limitations );
		// An empty/malformed cart remains blocked even when standard fallback is on.
		if ( ! $rows || 'invalid_cart_input' === $result['reason']['code'] ) { return $result; }
		if ( $limitations ) {
			$fallback = 'standard' === $settings['mixed_policy'] && true === $settings['standard_fallback_opt_in'];
			$result['route'] = $fallback ? 'standard' : 'blocked';
			$result['reason'] = array(
				'code' => $fallback ? 'whole_cart_standard_fallback' : 'unsupported_cart_features',
				'details' => array( 'limitations' => $limitations ),
			);
		}
		return $result;
	}
}
