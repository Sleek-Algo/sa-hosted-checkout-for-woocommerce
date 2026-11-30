<?php
/**
 * Default-off Managed Payments configuration. This class does not enable processing.
 *
 * @package sa-hosted-checkout-for-woocommerce
 */
namespace SAHCFWC\Classes;

final class SAHCFWC_Managed_Payments_Settings {

	/**
	 * Use the native settings endpoint and its manage_options permission checks.
	 * No custom public REST route or direct option-write action is registered here.
	 */
	public static function register_settings() {
		// Native settings allow null to delete an option. For payment-model choices,
		// require explicit supported values before the controller writes any field.
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'validate_rest_update' ), 10, 3 );
		foreach ( array(
			'sahcfwc_managed_payments_enabled',
			'sahcfwc_managed_payments_merchant_attested',
			'sahcfwc_managed_payments_standard_fallback_opt_in',
		) as $option ) {
			register_setting( 'sahcfwc_stripe_checkout_settings', $option, array(
				'type' => 'string',
				'default' => 'no',
				'sanitize_callback' => array( __CLASS__, 'sanitize_yes_no' ),
				'show_in_rest' => array( 'schema' => array( 'type' => 'string', 'enum' => array( 'yes', 'no' ) ) ),
			) );
		}
		register_setting( 'sahcfwc_stripe_checkout_settings', 'sahcfwc_managed_payments_mixed_policy', array(
			'type' => 'string',
			'default' => 'block',
			'sanitize_callback' => array( __CLASS__, 'sanitize_mixed_policy' ),
			'show_in_rest' => array( 'schema' => array( 'type' => 'string', 'enum' => array( 'block', 'standard' ) ) ),
		) );
	}

	/**
	 * Reject malformed payment choices atomically for this settings request.
	 *
	 * Keep core authentication/authorization and unrelated routes unchanged. The
	 * pre-dispatch filter also runs for individual native REST batch requests.
	 * No option is changed here, and no alternate/public endpoint is registered.
	 */
	public static function validate_rest_update( $result, $server, $request ) {
		if ( null !== $result || ! ( $request instanceof \WP_REST_Request ) ) {
			return $result;
		}
		if ( ! in_array( $request->get_method(), array( 'POST', 'PUT', 'PATCH' ), true )
			|| 1 !== preg_match( '#^/wp/v2/settings/?$#i', $request->get_route() )
			|| ! current_user_can( 'manage_options' ) ) {
			return $result;
		}
		$params = $request->get_params();
		$allowed = array(
			'sahcfwc_managed_payments_enabled' => array( 'yes', 'no' ),
			'sahcfwc_managed_payments_merchant_attested' => array( 'yes', 'no' ),
			'sahcfwc_managed_payments_mixed_policy' => array( 'block', 'standard' ),
			'sahcfwc_managed_payments_standard_fallback_opt_in' => array( 'yes', 'no' ),
		);
		foreach ( $allowed as $option => $values ) {
			if ( array_key_exists( $option, $params ) && ! in_array( $params[ $option ], $values, true ) ) {
				return new \WP_Error(
					'sahcfwc_invalid_managed_payments_setting',
					__( 'Managed Payments settings must use an explicit supported choice. Null values and automatic resets are not supported. No settings were saved.', 'sa-hosted-checkout-for-woocommerce' ),
					array( 'status' => 400, 'param' => $option )
				);
			}
		}
		return $result;
	}

	public static function sanitize_yes_no( $value ) {
		return 'yes' === $value ? 'yes' : 'no';
	}

	public static function sanitize_mixed_policy( $value ) {
		return 'standard' === $value ? 'standard' : 'block';
	}

	/** A malformed stored flag must not silently disable an enabled payment model. */
	private static function read_boolean( $option ) {
		$value = get_option( $option, 'no' );
		if ( 'yes' === $value ) { return true; }
		if ( 'no' === $value ) { return false; }
		return null;
	}

	/**
	 * Exact normalized input for SAHCFWC_Managed_Payments_Policy::evaluate().
	 * Null/invalid values intentionally reach the policy's fail-closed validation.
	 * The caller must separately enforce processing readiness and Stripe validity.
	 */
	public static function policy_settings() {
		return array(
			'enabled' => self::read_boolean( 'sahcfwc_managed_payments_enabled' ),
			'merchant_eligibility_attested' => self::read_boolean( 'sahcfwc_managed_payments_merchant_attested' ),
			'mixed_policy' => get_option( 'sahcfwc_managed_payments_mixed_policy', 'block' ),
			'standard_fallback_opt_in' => self::read_boolean( 'sahcfwc_managed_payments_standard_fallback_opt_in' ),
		);
	}
}
