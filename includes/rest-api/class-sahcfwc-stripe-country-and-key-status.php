<?php
/**
 * SAHCFWC_Stripe_Country_And_Key_Status class.
 *
 * @package sa-hosted-checkout-for-woocommerce
 */

namespace SAHCFWC\RestApi;

if ( ! class_exists( '\SAHCFWC\RestApi\SAHCFWC_Stripe_Country_And_Key_Status' ) ) {

	/**
	 * Api for checking country
	 *
	 * This class use for api
	 *
	 * @copyright  sleekalgo
	 * @version    Release: 1.0.0
	 * @link       https://www.sleekalgo.com
	 * @package    SA Hosted Checkout for WooCommerce
	 * @since      Class available since Release 1.0.0
	 */
	class SAHCFWC_Stripe_Country_And_Key_Status {

		/**
		 * Traits used inside class
		 */
		use \SAHCFWC\Traits\SAHCFWC_Singleton;
		use \SAHCFWC\Traits\SAHCFWC_Helpers;
		use \SAHCFWC\Traits\SAHCFWC_RestAPI;

		/**
		 * Api url.
		 *
		 * @since 1.0.0
		 *
		 * @var string
		 */
		private static $sahcfwc_api_route_base_url = '/stripe-check-data-exist';

		/**
		 * A constructor to prevent this class from being loaded more than once.
		 *
		 * @see Hooks
		 *
		 * @since 1.0.0
		 * @access public
		 */
		public function __construct() {
			add_action( 'rest_api_init', array( $this, 'sahcfwc_register_routes_country' ) );
		}

		/**
		 * Register routes.
		 *
		 * @since 1.0.0
		 *
		 * @return void
		 */
		public function sahcfwc_register_routes_country() {
			register_rest_route(
				$this->sahcfwc_get_api_base_url(),
				self::$sahcfwc_api_route_base_url,
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'sahcfwc_get_stripe_session' ),
					'permission_callback' => array( $this, 'sahcfwc_permissions' ),
				)
			);
		}

		/**
		 * Get session data.
		 *
		 * @since 1.0.0
		 *
		 * @return void
		 */
		public function sahcfwc_get_stripe_session() {
			require_once dirname( __DIR__ ) . '/classes/class-sahcfwc-setup-health.php';
			$stripe_key       = false;
			$checkout_enabled = 'yes' === sanitize_text_field( get_option( 'sahcfwc_stripe_checkout_status', 'no' ) );
			// Tab navigation reads local state only; fresh account checks require an
			// explicit administrator action through Setup & health.
			$connection_code = 'unchecked';
			$report = \SAHCFWC\Classes\SAHCFWC_Setup_Health::report();
			foreach ( $report['checks'] as $check ) {
				if ( 'api_key' === $check['id'] ) {
					$stripe_key = 'pass' === $check['status'];
				}
				if ( 'connection' === $check['id'] ) {
					$connection_code = isset( $check['code'] ) ? $check['code'] : 'unchecked';
				}
			}
			$check_country = null;
			if ( 'country_mismatch' === $connection_code ) { $check_country = false; }
			elseif ( in_array( $connection_code, array( 'connected', 'charges_disabled' ), true ) ) { $check_country = true; }
			$data             = array(
				'is_stripe_wc_country_match' => is_bool( $check_country ) ? $check_country : null,
				'stripe_key'                 => $stripe_key,
				'checkout_enabled'            => $checkout_enabled,
				'stripe_connection_error'     => $stripe_key && in_array( $connection_code, array( 'permission', 'authentication', 'unavailable' ), true ),
				'connection_check'            => $connection_code,
				'diagnostic_scope'            => 'saved_storefront_settings',
			);
			$data         = ( is_array( $data ) && count( $data ) > 0 ) ? $data : '';
			return rest_ensure_response( $data );
		}

	}
}
