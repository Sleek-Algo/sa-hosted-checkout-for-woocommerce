<?php
/**
 * Standalone gateway-registration/status regression.
 * Uses real plugin classes with in-memory WordPress/WooCommerce stubs.
 * No WordPress bootstrap, database, provider connection or payment is allowed.
 */
if ( defined( 'ABSPATH' ) || 'cli' !== PHP_SAPI ) {
	throw new RuntimeException( 'Run this isolated test directly with PHP CLI.' );
}
define( 'DAY_IN_SECONDS', 86400 );
define( 'SAHCFWC_VERSION', 'registration-fixture' );
define( 'WC_VERSION', '11.2.0' );
$wp_version = '6.8.3';
$options = array(); $hooks = array(); $notices = array(); $orders = array();
$user = (object) array( 'ID' => 0, 'roles' => array() );
$parent_available = true; $assertions = 0; $results = array(); $writes = 0;
function __( $value, $domain = '' ) { return $value; }
function esc_html__( $value, $domain = '' ) { return $value; }
function sanitize_text_field( $value ) { return is_scalar( $value ) ? trim( (string) $value ) : ''; }
function get_option( $name, $default = false ) { global $options; return array_key_exists( $name, $options ) ? $options[ $name ] : $default; }
function update_option( $name, $value, $autoload = null ) { global $writes; $writes++; throw new RuntimeException( 'Unexpected option write.' ); }
function add_option( $name, $value, $deprecated = '', $autoload = true ) { global $writes; $writes++; throw new RuntimeException( 'Unexpected option insertion.' ); }
function delete_option( $name ) { global $writes; $writes++; throw new RuntimeException( 'Unexpected option deletion.' ); }
function add_action( $name, $callback, $priority = 10, $args = 1 ) { add_filter( $name, $callback, $priority, $args ); }
function add_filter( $name, $callback, $priority = 10, $args = 1 ) { global $hooks; $hooks[ $name ][] = $callback; }
function apply_filters( $name, $value ) { global $hooks; foreach ( $hooks[ $name ] ?? array() as $callback ) { $value = call_user_func( $callback, $value ); } return $value; }
function wp_get_current_user() { global $user; return $user; }
function current_user_can( $capability ) { return false; }
function home_url( $path = '' ) { return 'https://store.example/' . ltrim( $path, '/' ); }
function admin_url( $path = '' ) { return home_url( 'wp-admin/' . ltrim( $path, '/' ) ); }
function wp_make_link_relative( $url ) { return preg_replace( '#^https?://[^/]+#', '', $url ); }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function absint( $value ) { return abs( (int) $value ); }
function get_post( $id ) { return 10 === (int) $id ? (object) array( 'post_type' => 'page', 'post_status' => 'publish', 'post_password' => '', 'post_content' => '[sahcfwc_checkout]' ) : null; }
function has_shortcode( $content, $shortcode ) { return false !== strpos( $content, '[' . $shortcode . ']' ); }
function wc_get_page_id( $name ) { return array( 'cart' => 1, 'checkout' => 2, 'myaccount' => 3 )[ $name ]; }
function get_permalink( $id ) { return home_url( 'page/' . $id ); }
function wc_get_order( $id ) { global $orders; return $orders[ $id ] ?? false; }
function wc_add_notice( $message, $type = '' ) { global $notices; $notices[] = array( $type, $message ); }
function rest_ensure_response( $data ) { return $data; }
function wp_remote_request( $url, $args = array() ) { throw new RuntimeException( 'Unexpected WordPress HTTP request.' ); }
function wp_mail() { throw new RuntimeException( 'Unexpected email.' ); }
class WC_Payment_Gateway {
	public $id; public $icon; public $method_title; public $method_description; public $has_fields;
	public $title; public $description; public $settings = array(); public $form_fields = array(); public $enabled = 'yes';
	public function init_settings() { $this->settings = get_option( 'woocommerce_' . $this->id . '_settings', array() ); }
	public function get_option( $name, $default = '' ) { return $this->settings[ $name ] ?? $this->form_fields[ $name ]['default'] ?? $default; }
	public function is_available() { global $parent_available; return $parent_available && 'yes' === $this->enabled; }
}
class Registration_Order {
	private $payable;
	public function __construct( $payable ) { $this->payable = $payable; }
	public function needs_payment() { return $this->payable; }
	public function get_currency() { throw new RuntimeException( 'A rejected payment reached charge-building logic.' ); }
}
require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once dirname( __DIR__ ) . '/includes/classes/class-sahcfwc-setup-health.php';
use SAHCFWC\Bootstrap\SAHCFWC_App as App;
use SAHCFWC\Classes\SAHCFWC_Payment_Gateway as Gateway;
use SAHCFWC\Classes\SAHCFWC_Setup_Health as Health;
use SAHCFWC\RestApi\SAHCFWC_Stripe_Country_And_Key_Status as Endpoint;
use SAHCFWC\Libraries\Stripe\ApiRequestor;
class Registration_HTTP implements SAHCFWC\Libraries\Stripe\HttpClient\ClientInterface {
	public $calls = 0;
	public $failure = 'blocked transport';
	public function request( $method, $url, $headers, $params, $has_file, $api_mode = 'v1', $max_network_retries = null ) {
		$this->calls++;
		throw new RuntimeException( $this->failure );
	}
}
$http = new Registration_HTTP();
ApiRequestor::setHttpClient( $http );
function fixture_key( $kind = 'sk', $mode = 'test' ) { return implode( '_', array( $kind, $mode, 'registrationFixtureOnly' ) ); }
function registration_reset() {
	global $options, $hooks, $orders, $notices, $user, $parent_available, $writes;
	$options = array(
		'sahcfwc_stripe_checkout_status' => 'yes', 'sahcfwc_stripe_checkout_type' => 'hosted',
		'sahcfwc_stripe_integration_mode' => 'test-mode', 'sahcfwc_stripe_admin_test_mode_status' => 'no',
		'sahcfwc_api_key_type' => 'standard',
		'sahcfwc_stripe_test_secret_key' => fixture_key(), 'sahcfwc_stripe_live_secret_key' => fixture_key( 'sk', 'live' ),
		'sahcfwc_restricted_test_key' => fixture_key( 'rk' ), 'sahcfwc_restricted_live_key' => fixture_key( 'rk', 'live' ),
		'sahcfwc_stripe_test_public_key' => fixture_key( 'pk' ), 'sahcfwc_stripe_live_public_key' => fixture_key( 'pk', 'live' ),
		'sahcfwc_stripe_webhook_key' => implode( '_', array( 'whsec', 'registrationFixtureOnly' ) ),
		'sahcfwc_stripe_auto_embedded_page_id' => 10, 'woocommerce_default_country' => 'US:CA',
		'woocommerce_sahcfwc_stripe_checkout_settings' => array( 'enabled' => 'yes', 'title' => 'Fixture Stripe Checkout' ),
	);
	$hooks = array(); $notices = array(); $writes = 0;
	$orders = array( 1 => new Registration_Order( true ), 2 => new Registration_Order( false ) );
	$user = (object) array( 'ID' => 0, 'roles' => array() ); $parent_available = true;
}
function registration_expect( $condition, $message ) {
	global $assertions; $assertions++;
	if ( ! $condition ) { throw new RuntimeException( $message ); }
}
function registration_case( $name, $callback ) {
	global $results, $http, $writes;
	registration_reset(); $before = $http->calls;
	try {
		$callback();
		registration_expect( $before === $http->calls, 'Registration/status attempted a provider HTTP request.' );
		registration_expect( 0 === $writes, 'Registration/status changed settings.' );
		$results[ $name ] = true;
	} catch ( Throwable $e ) { $results[ $name ] = $e->getMessage(); }
}
function registration_gateways() {
	$app = new App();
	$other = (object) array( 'id' => 'other_gateway' );
	$original = array( 'WC_Gateway_BACS', $other );
	$registered = apply_filters( 'woocommerce_payment_gateways', $original );
	registration_expect( 3 === count( $registered ), 'Expected one plugin gateway to be registered.' );
	registration_expect( $original[0] === $registered[0] && $other === $registered[1], 'Other gateways changed.' );
	registration_expect( $registered[2] instanceof Gateway, 'Registered object is not the actual plugin gateway.' );
	registration_expect( 'sahcfwc_stripe_checkout' === $registered[2]->id, 'Gateway identifier changed.' );
	return new Gateway();
}
function registration_rejected( $gateway, $order_id = 1 ) {
	global $notices;
	$before = count( $notices );
	registration_expect( array( 'result' => 'failure' ) === $gateway->process_payment( $order_id ), 'Disabled/invalid payment did not fail safely.' );
	registration_expect( count( $notices ) === $before + 1 && 'error' === $notices[ $before ][0], 'Rejection did not show a customer error.' );
}
function registration_cache( $result, $age = 0 ) {
	global $options;
	$mode = 'live-mode' === $options['sahcfwc_stripe_integration_mode'] ? 'live' : 'test';
	$restricted = 'restricted' === $options['sahcfwc_api_key_type'];
	$key_option = $restricted ? 'sahcfwc_restricted_' . $mode . '_key' : 'sahcfwc_stripe_' . $mode . '_secret_key';
	$fingerprint = hash( 'sha256', implode( '|', array(
		$mode, $options[ $key_option ], $options[ 'sahcfwc_stripe_' . $mode . '_public_key' ],
		$options['sahcfwc_stripe_webhook_key'], explode( ':', $options['woocommerce_default_country'] )[0], home_url( '/' ),
	) ) );
	$options[ Health::CONNECTION_OPTION ] = array( 'fingerprint' => $fingerprint, 'checked_at' => time() - $age, 'result' => $result );
}
function registration_status() {
	$before = get_option( Health::CONNECTION_OPTION );
	$data = ( new Endpoint() )->sahcfwc_get_stripe_session();
	registration_expect( is_array( $data ), 'Legacy status response is not an array.' );
	registration_expect( $before === get_option( Health::CONNECTION_OPTION ), 'GET changed the connection evidence.' );
	return $data;
}
foreach ( array( 'hosted', 'embedded_page', 'embedded_popup' ) as $experience ) {
	foreach ( array( 'test', 'live' ) as $mode ) {
		foreach ( array( 'standard', 'restricted' ) as $type ) {
			registration_case( $experience . '_' . $mode . '_' . $type, function () use ( $experience, $mode, $type ) {
				global $options;
				$options['sahcfwc_stripe_checkout_type'] = $experience;
				$options['sahcfwc_stripe_integration_mode'] = $mode . '-mode';
				$options['sahcfwc_api_key_type'] = $type;
				registration_expect( registration_gateways()->is_available(), 'Valid local configuration was unavailable.' );
				registration_expect( true === registration_status()['stripe_key'], 'Matching saved credentials were not recognized.' );
			} );
		}
	}
}
registration_case( 'globally_disabled_remains_registered_but_cannot_pay', function () {
	global $options; $options['sahcfwc_stripe_checkout_status'] = 'no';
	$gateway = registration_gateways();
	registration_expect( ! $gateway->is_available(), 'Global disable ignored.' ); registration_rejected( $gateway );
	registration_expect( false === registration_status()['checkout_enabled'], 'GET ignored global disable.' );
} );
registration_case( 'native_gateway_disabled_does_not_change_global_switch', function () {
	global $options; $options['woocommerce_sahcfwc_stripe_checkout_settings']['enabled'] = 'no';
	$gateway = registration_gateways();
	registration_expect( ! $gateway->is_available(), 'Native gateway disable ignored.' ); registration_rejected( $gateway );
	registration_expect( true === registration_status()['checkout_enabled'], 'Native disable changed the direct-checkout switch.' );
} );
registration_case( 'native_gateway_missing_defaults_off', function () {
	global $options; unset( $options['woocommerce_sahcfwc_stripe_checkout_settings'] );
	$gateway = registration_gateways();
	registration_expect( ! $gateway->is_available(), 'Missing native gateway settings enabled payment.' ); registration_rejected( $gateway );
} );
foreach ( array( '', 'not-a-key', 'other-mode' ) as $invalid ) {
	foreach ( array( 'standard', 'restricted' ) as $type ) {
		registration_case( 'invalid_key_' . $type . '_' . ( '' === $invalid ? 'empty' : $invalid ), function () use ( $invalid, $type ) {
			global $options;
			$options['sahcfwc_api_key_type'] = $type;
			$key = 'restricted' === $type ? 'sahcfwc_restricted_test_key' : 'sahcfwc_stripe_test_secret_key';
			$options[ $key ] = 'other-mode' === $invalid ? fixture_key( 'restricted' === $type ? 'rk' : 'sk', 'live' ) : $invalid;
			$gateway = registration_gateways();
			registration_expect( ! $gateway->is_available(), 'Absent/invalid/other-mode key enabled payment.' ); registration_rejected( $gateway );
			registration_expect( false === registration_status()['stripe_key'], 'GET accepted invalid saved credentials.' );
		} );
	}
}
registration_case( 'parent_availability_and_payable_order_guards', function () {
	global $parent_available;
	$gateway = registration_gateways(); $parent_available = false;
	registration_expect( ! $gateway->is_available(), 'Parent availability ignored.' ); registration_rejected( $gateway );
	$parent_available = true; registration_rejected( $gateway, 2 ); registration_rejected( $gateway, 999 );
} );
registration_case( 'unknown_mode_never_falls_through_to_live_credentials', function () {
	global $options;
	$options['sahcfwc_stripe_integration_mode'] = 'invalid-mode';
	$options['sahcfwc_stripe_test_secret_key'] = '';
	$gateway = registration_gateways();
	registration_expect( ! $gateway->is_available(), 'Invalid mode used saved live credentials.' );
	registration_rejected( $gateway );
	registration_expect( false === registration_status()['stripe_key'], 'Invalid mode validated live credentials.' );
} );
registration_case( 'existing_gateway_rechecks_global_enable_switch', function () {
	global $options; $gateway = registration_gateways();
	$options['sahcfwc_stripe_checkout_status'] = 'no'; registration_rejected( $gateway );
	$options['sahcfwc_stripe_checkout_status'] = 'yes';
	registration_expect( $gateway->is_available(), 'Local global-enable switch did not recover.' );
} );
registration_case( 'administrator_test_override_preserves_storefront_status_scope', function () {
	global $options, $user;
	$options['sahcfwc_stripe_integration_mode'] = 'live-mode';
	$options['sahcfwc_stripe_admin_test_mode_status'] = 'yes';
	$options['sahcfwc_stripe_live_secret_key'] = '';
	$user = (object) array( 'ID' => 7, 'roles' => array( 'administrator' ) );
	registration_expect( registration_gateways()->is_available(), 'Existing administrator test override stopped working.' );
	registration_expect( false === registration_status()['stripe_key'], 'Admin test key falsely validated missing storefront live key.' );
} );
foreach ( array( 'US:CA', 'CA:ON', 'GB', '' ) as $country ) {
	registration_case( 'country_does_not_gate_registration_' . str_replace( ':', '_', $country ), function () use ( $country ) {
		global $options; $options['woocommerce_default_country'] = $country;
		registration_expect( registration_gateways()->is_available(), 'Store country still controls gateway registration/availability.' );
	} );
}
foreach ( array( 'permission', 'unavailable', 'authentication', 'country_mismatch', 'connected', 'country_unknown', 'charges_disabled' ) as $code ) {
	registration_case( 'cached_' . $code . '_never_contacts_provider', function () use ( $code ) {
		global $options, $http;
		$options['sahcfwc_api_key_type'] = 'restricted'; $http->failure = 'Denied account read or unavailable Stripe';
		registration_cache( $code );
		registration_expect( registration_gateways()->is_available(), 'A diagnostic result suppressed local gateway registration.' );
		$data = registration_status();
		registration_expect( $code === $data['connection_check'], 'GET lost the cached diagnostic code.' );
		$country = 'country_mismatch' === $code ? false : ( in_array( $code, array( 'connected', 'charges_disabled' ), true ) ? true : null );
		registration_expect( $country === $data['is_stripe_wc_country_match'], 'GET misrepresented cached country evidence.' );
		registration_expect( in_array( $code, array( 'permission', 'authentication', 'unavailable' ), true ) === $data['stripe_connection_error'], 'GET misclassified cached connection evidence.' );
	} );
}
registration_case( 'unchecked_and_expired_do_not_claim_failed_connection', function () {
	$data = registration_status();
	registration_expect( 'unchecked' === $data['connection_check'] && false === $data['stripe_connection_error'] && null === $data['is_stripe_wc_country_match'], 'Unchecked account implied an error or match.' );
	registration_cache( 'country_mismatch', Health::CACHE_SECONDS + 1 );
	$data = registration_status();
	registration_expect( 'unchecked' === $data['connection_check'] && false === $data['stripe_connection_error'] && null === $data['is_stripe_wc_country_match'], 'Expired evidence remained active.' );
} );
foreach ( array( 'credentials', 'mode', 'country', 'key_type' ) as $change ) {
	registration_case( 'cached_diagnostics_invalidated_by_' . $change, function () use ( $change ) {
		global $options; registration_cache( 'connected' );
		if ( 'credentials' === $change ) { $options['sahcfwc_stripe_test_secret_key'] = fixture_key() . 'Rotated'; }
		if ( 'mode' === $change ) { $options['sahcfwc_stripe_integration_mode'] = 'live-mode'; }
		if ( 'country' === $change ) { $options['woocommerce_default_country'] = 'CA:ON'; }
		if ( 'key_type' === $change ) { $options['sahcfwc_api_key_type'] = 'restricted'; }
		$data = registration_status();
		registration_expect( 'unchecked' === $data['connection_check'] && null === $data['is_stripe_wc_country_match'], 'Stale cache validated changed settings.' );
	} );
}
$pass = ! array_filter( $results, function ( $value ) { return true !== $value; } );
echo json_encode( array(
	'pass' => $pass, 'assertions' => $assertions, 'cases' => $results,
	'provider_http_attempts' => $http->calls, 'database_used' => false, 'payment_created' => false,
), JSON_PRETTY_PRINT ) . PHP_EOL;
exit( $pass && 0 === $http->calls ? 0 : 1 );

