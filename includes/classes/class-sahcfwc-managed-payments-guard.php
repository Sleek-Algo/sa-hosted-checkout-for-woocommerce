<?php
/** Conservative whole-cart routing for the dedicated Managed Payments path. */
namespace SAHCFWC\Classes;

require_once __DIR__ . '/class-sahcfwc-managed-payments-catalog.php';

/** Only this exception carries an intentionally customer-safe checkout message. */
class SAHCFWC_Managed_Payments_Exception extends \RuntimeException {}

final class SAHCFWC_Managed_Payments_Guard {

	/** Runtime implementation is present; the merchant setting remains default-off. */
	public static function processing_available() { return true; }

	/**
	 * Check before creating a cart order. A previously submitted attempt remains
	 * the shared builder's responsibility; never replace it because settings changed.
	 */
	public static function assert_cart_can_start( $cart ) {
		$settings = SAHCFWC_Managed_Payments_Catalog::get_settings();
		if ( is_wp_error( $settings ) ) { self::assert_decision( $settings ); }
		if ( false === $settings['enabled'] ) { return; }
		$session = function_exists( 'WC' ) ? WC()->session : null;
		$awaiting = $session ? wc_get_order( $session->get( 'order_awaiting_payment', 0 ) ) : null;
		if ( $awaiting instanceof \WC_Order && $cart instanceof \WC_Cart
			&& 'sahcfwc_stripe_checkout' === $awaiting->get_payment_method()
			&& (int) $awaiting->get_customer_id() === get_current_user_id()
			&& $awaiting->get_cart_hash() && hash_equals( $awaiting->get_cart_hash(), $cart->get_cart_hash() )
			&& self::has_existing_attempt( $awaiting ) ) { return; }
		self::assert_decision( SAHCFWC_Managed_Payments_Catalog::evaluate_cart( $cart ) );
	}

	/** Invoke under the shared order lock, after existing-Session recovery. */
	public static function assert_order_can_start( $order ) {
		// Preserve uncertain ordinary requests. Their stored payload/idempotency
		// identity is verified by the existing builder, never rewritten here.
		if ( $order instanceof \WC_Order && self::has_existing_attempt( $order ) ) { return; }
		self::assert_decision( SAHCFWC_Managed_Payments_Catalog::evaluate_order( $order ) );
	}

	private static function has_existing_attempt( $order ) {
		return '' !== (string) $order->get_meta( 'sahcfwc_stripe_checkout_session_id', true )
			|| '' !== (string) $order->get_meta( 'sahcfwc_checkout_payload_hash', true );
	}

	/** Whitelist public messages; never pass raw exceptions or product data through. */
	public static function assert_decision( $decision ) {
		if ( is_wp_error( $decision ) || ! is_array( $decision ) || ! isset( $decision['route'] ) ) {
			throw new SAHCFWC_Managed_Payments_Exception( __( 'The store could not verify this cart for Managed Payments. Please contact the store before paying.', 'sa-hosted-checkout-for-woocommerce' ) );
		}
		if ( 'standard' === $decision['route'] ) { return; }
		if ( 'managed' === $decision['route'] ) {
			if ( self::processing_available() ) { return; }
			throw new SAHCFWC_Managed_Payments_Exception( __( 'Managed Payments is temporarily unavailable. Please contact the store before paying.', 'sa-hosted-checkout-for-woocommerce' ) );
		}
		$reason = $decision['reason']['code'] ?? '';
		if ( 'blocked' === $decision['route'] && in_array( $reason, array( 'cart_not_fully_eligible', 'unsupported_cart_features' ), true ) ) {
			throw new SAHCFWC_Managed_Payments_Exception( __( 'This cart contains items or charges that are not configured for Managed Payments. Adjust your cart or contact the store.', 'sa-hosted-checkout-for-woocommerce' ) );
		}
		throw new SAHCFWC_Managed_Payments_Exception( __( 'The store must finish its Managed Payments configuration before this checkout can continue. Please contact the store.', 'sa-hosted-checkout-for-woocommerce' ) );
	}
}
