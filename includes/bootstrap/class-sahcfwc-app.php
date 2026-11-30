<?php
/**
 * SAHCFWC_App class.
 *
 * @package sa-hosted-checkout-for-woocommerce
 */

namespace SAHCFWC\Bootstrap;

if ( ! class_exists( '\SAHCFWC\Bootstrap\SAHCFWC_App' ) ) {
	/**
	 * Load Plugin functionality
	 *
	 * This class call all the core functionality
	 *
	 * @copyright  sleekalgo
	 * @version    Release: 1.0.0
	 * @link       https://www.sleekalgo.com
	 * @package    SA Hosted Checkout for WooCommerce
	 * @since      Class available since Release 1.0.0
	 */
	class SAHCFWC_App {
		/**
		 * Traits used inside class
		 */
		use \SAHCFWC\Traits\SAHCFWC_Singleton;
		use \SAHCFWC\Traits\SAHCFWC_Helpers;
		/**
		 * The Stripe status.
		 *
		 * @since 1.0.0
		 *
		 * @var string
		 */
		public $sahcfwc_stripe_checkout_status;

		/**
		 * A constructor to prevent this class from being loaded more than once.
		 *
		 * @see Plugin::instance()
		 *
		 * @since 1.0.0
		 * @access public
		 */
		public function __construct() {
			require_once dirname( __DIR__ ) . '/classes/class-sahcfwc-checkout-experience.php';
			require_once dirname( __DIR__ ) . '/classes/class-sahcfwc-quantity-inventory.php';
			\SAHCFWC\Classes\SAHCFWC_Quantity_Inventory::register_hooks();
			require_once dirname( __DIR__ ) . '/classes/class-sahcfwc-refunds.php';
			\SAHCFWC\Classes\SAHCFWC_Refunds::register_hooks();
			$this->sahcfwc_stripe_checkout_status = get_option( 'sahcfwc_stripe_checkout_status' );
			add_action( 'sahcfwc_plugin_loaded', array( $this, 'sahcfwc_init_webhooks' ), 9999 );
			add_action( 'init', array( $this, 'sahcfwc_init_localization' ), 10 );
			add_action( 'init', array( $this, 'sahcfwc_init_classes' ), 10 );
			add_action( 'init', array( $this, 'sahcfwc_init_rest_api_end_points' ), 10 );
			add_action( 'init', array( $this, 'sahcfwc_init_admin_pages' ), 10 );
			add_filter( 'woocommerce_payment_gateways', array( $this, 'sahcfwc_add_gateways' ), 9999 );
			add_action( 'woocommerce_blocks_payment_method_type_registration', array( $this, 'sahcfwc_register_blocks_payment_method' ) );
		}

		/**
		 * Manage activation plugin
		 *
		 * @return void
		 */
		public function sahcfwc_init_localization() {
			load_plugin_textdomain( SAHCFWC_TEXT_DOMAIN, false, SAHCFWC_TEXT_DOMAIN_PATH );
		}

		/** Register before WooCommerce initializes Blocks integrations at init priority 5. */
		public function sahcfwc_register_blocks_payment_method( $registry ) {
			if ( ! class_exists( '\\Automattic\\WooCommerce\\Blocks\\Payments\\Integrations\\AbstractPaymentMethodType' ) ) { return; }
			require_once dirname( __DIR__ ) . '/classes/class-sahcfwc-blocks-payment-method.php';
			if ( ! $registry->is_registered( 'sahcfwc_stripe_checkout' ) ) {
				$registry->register( new \SAHCFWC\Classes\SAHCFWC_Blocks_Payment_Method() );
			}
		}


		/**
		 * Inint webhooks.
		 *
		 * @since 1.0.0
		 * @return void.
		 */
		public function sahcfwc_init_webhooks() {
			\SAHCFWC\Webhooks\SAHCFWC_Stripe_Listener::get_instance();
		}

		/**
		 * Inint Stripe Intsance.
		 *
		 * @since 1.0.0
		 *
		 * @see Stripe::instance()
		 * @return void.
		 */
		public function sahcfwc_init_classes() {
			require_once dirname( __DIR__ ) . '/classes/class-sahcfwc-managed-payments-checkout.php';
			\SAHCFWC\Classes\SAHCFWC_Managed_Payments_Checkout::register_hooks();
			require_once dirname( __DIR__ ) . '/classes/class-sahcfwc-managed-payments-accounting.php';
			\SAHCFWC\Classes\SAHCFWC_Managed_Payments_Accounting::register_hooks();
			\SAHCFWC\Classes\SAHCFWC_Checkout_Experience::get_instance();
			\SAHCFWC\Classes\SAHCFWC_Checkout_Button_Url_Ajax::get_instance();
			\SAHCFWC\Classes\SAHCFWC_Pre_Checkout::get_instance();
			\SAHCFWC\Classes\SAHCFWC_Post_Checkout::get_instance();
			\SAHCFWC\Settings\SAHCFWC_Stripe_Checkout::get_instance();
		}

		/**
		 * Inint API Intsance.
		 *
		 * @since 1.0.0
		 *
		 * @see API::instance()
		 * @return void.
		 */
		public function sahcfwc_init_rest_api_end_points() {
			require_once dirname( __DIR__ ) . '/rest-api/class-sahcfwc-setup-health.php';
			\SAHCFWC\RestApi\SAHCFWC_Setup_Health::get_instance();
			require_once dirname( __DIR__ ) . '/rest-api/class-sahcfwc-refunds.php';
			\SAHCFWC\RestApi\SAHCFWC_Refunds::get_instance();
			\SAHCFWC\RestApi\SAHCFWC_Stripe_Country_And_Key_Status::get_instance();
			// This condition block will be auto removed from the Free version.
			\SAHCFWC\RestApi\SAHCFWC_Stripe_Local_Payment_Methods::get_instance();
		}

		/**
		 * Inint Dashboard Pages Intsance.
		 *
		 * @since 1.0.0
		 *
		 * @see Stripe Lister::instance()
		 * @return void.
		 */
		public function sahcfwc_init_admin_pages() {
			require_once dirname( __DIR__ ) . '/classes/class-sahcfwc-managed-payments-product-admin.php';
			\SAHCFWC\Classes\SAHCFWC_Managed_Payments_Product_Admin::register_hooks();
			require_once dirname( __DIR__ ) . '/classes/class-sahcfwc-refund-admin.php';
			\SAHCFWC\Classes\SAHCFWC_Refund_Admin::register_hooks();
			if ( current_user_can( 'manage_options' ) ) {
				\SAHCFWC\Pages\SAHCFWC_Dashboard::get_instance();
			}
		}

		/**
		 * Inint Payement Gateway Intsance.
		 *
		 * @since 1.0.0
		 *
		 * @see Stripe Lister::instance()
		 * @param  array $methods Payement Gateways, inlude stripe getway.
		 * @return array|methods The Payment Gateways.
		 */
		public function sahcfwc_add_gateways( $methods ) {
			if ( class_exists( 'WC_Payment_Gateway' ) ) {
				// Registration must stay local so Stripe outages cannot delay page rendering.
				// The gateway's availability/payment guards enforce saved settings and keys.
				$methods[] = \SAHCFWC\Classes\SAHCFWC_Payment_Gateway::get_instance();
			}
			return $methods;
		}

	}

}
