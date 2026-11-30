<?php
/**
 * WooCommerce Checkout block registration for the existing redirect gateway.
 *
 * Payment submission uses WooCommerce's Store API legacy gateway bridge and the
 * same saved-order/session validation as classic checkout. This does not replace
 * the plugin's direct-to-Stripe checkout launcher or add a second checkout form.
 *
 * @package sa-hosted-checkout-for-woocommerce
 */
namespace SAHCFWC\Classes;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

final class SAHCFWC_Blocks_Payment_Method extends AbstractPaymentMethodType {
	/** Must match the classic gateway ID, including in the block editor. */
	protected $name = 'sahcfwc_stripe_checkout';

	/** Registration is local and does not instantiate Stripe or inspect a cart. */
	public function initialize() {
		$settings = get_option( 'woocommerce_' . $this->name . '_settings', array() );
		$this->settings = is_array( $settings ) ? $settings : array();
	}

	/** Keep enabled gateways registered in the editor even before setup is ready. */
	public function is_active() {
		return 'yes' === $this->get_setting( 'enabled', 'no' );
	}

	public function get_payment_method_script_handles() {
		$handle = 'sahcfwc-blocks-payment-method';
		$relative = 'assets/frontend/js/sahcfwc-blocks-payment-method.js';
		$version = file_exists( SAHCFWC_DIR . $relative ) ? (string) filemtime( SAHCFWC_DIR . $relative ) : SAHCFWC_VERSION;
		wp_register_script(
			$handle,
			SAHCFWC_URL . '/' . $relative,
			array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities' ),
			$version,
			true
		);
		return array( $handle );
	}

	public function get_payment_method_data() {
		return array(
			'title' => wp_strip_all_tags( $this->get_setting( 'title', __( 'Stripe Checkout', 'sa-hosted-checkout-for-woocommerce' ) ) ),
			'description' => __( 'Continue to Stripe Checkout to complete your payment securely.', 'sa-hosted-checkout-for-woocommerce' ),
			'editorDescription' => __( 'SA Integration normally replaces this checkout with Stripe Hosted Checkout, Embedded Page or Embedded Popup. Customers do not complete two checkout forms. This payment method also supports the WooCommerce checkout fallback when enabled. A WooCommerce comparison in a Premium checkout experiment uses another payment gateway.', 'sa-hosted-checkout-for-woocommerce' ),
			'available' => $this->frontend_available(),
			'supports' => $this->get_supported_features(),
		);
	}

	/** No subscription, tokenization or saved-card capability is advertised. */
	public function get_supported_features() {
		return array( 'products' );
	}

	/**
	 * Local readiness only; the gateway/shared builder revalidate on submission.
	 * Never evaluate customer context, create an order or call Stripe in the editor.
	 */
	private function frontend_available() {
		if ( is_admin() || ! $this->is_active()
			|| 'yes' !== get_option( 'sahcfwc_stripe_checkout_status', 'no' )
			|| ! function_exists( 'WC' ) || ! WC()->cart ) {
			return false;
		}
		try {
			$cart = WC()->cart;
			if ( $cart->is_empty() || ! $cart->needs_payment() ) { return false; }
			if ( class_exists( __NAMESPACE__ . '\\SAHCFWC_Checkout_Experiments' )
				&& SAHCFWC_Checkout_Experiments::native_control() ) { return false; }

			$gateways = WC()->payment_gateways()->payment_gateways();
			$gateway = $gateways[ $this->name ] ?? null;
			if ( ! $gateway instanceof SAHCFWC_Payment_Gateway || ! $gateway->is_available() ) { return false; }

			if ( 'hosted' !== SAHCFWC_Checkout_Experience::mode() ) {
				$mode = 'live-mode' === $gateway->sahcfwc_get_stripe_integration_mode() ? 'live' : 'test';
				if ( ! SAHCFWC_Checkout_Experience::public_key( $mode ) || ! SAHCFWC_Checkout_Experience::page_id() ) { return false; }
			}
			require_once __DIR__ . '/class-sahcfwc-managed-payments-guard.php';
			SAHCFWC_Managed_Payments_Guard::assert_cart_can_start( $cart );
			return true;
		} catch ( \Throwable $error ) {
			// Fail closed without exposing settings, keys, product data or exceptions.
			return false;
		}
	}
}
