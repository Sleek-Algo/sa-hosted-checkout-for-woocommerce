<?php
/**
 * Standalone setup-health regression. No WordPress database or real HTTP is used.
 * Run: php tests/free-setup-health-regression.php
 */
if ( defined( 'ABSPATH' ) || 'cli' !== PHP_SAPI ) { throw new RuntimeException( 'Run this isolated test directly with PHP CLI, not inside WordPress.' ); }
define( 'DAY_IN_SECONDS', 86400 );
define( 'SAHCFWC_VERSION', '1.1.1' );
define( 'WC_VERSION', '11.2.0' );
$wp_version = '6.8.3';
$options = array(); $pages = array(); $routes = array(); $site = 'https://store.example/'; $admin = false;
$assertions = 0; $results = array(); $option_failure = false;

function __( $text, $domain = '' ) { return $text; }
function get_option( $name, $default = false ) { global $options; return array_key_exists( $name, $options ) ? $options[ $name ] : $default; }
function add_option( $name, $value, $deprecated = '', $autoload = true ) { global $options; if ( array_key_exists( $name, $options ) ) { return false; } $options[ $name ] = $value; return true; }
function update_option( $name, $value, $autoload = null ) { global $options, $option_failure; if ( $option_failure && 'sahcfwc_setup_webhook_health' === $name ) { throw new RuntimeException( 'Simulated optional diagnostic failure.' ); } $options[ $name ] = $value; return true; }
function delete_option( $name ) { global $options; unset( $options[ $name ] ); return true; }
function home_url( $path = '' ) { global $site; return rtrim( $site, '/' ) . '/' . ltrim( $path, '/' ); }
function admin_url( $path = '' ) { return home_url( 'wp-admin/' . ltrim( $path, '/' ) ); }
function wp_make_link_relative( $url ) { return preg_replace( '|^(https?:)?//[^/]+(/?.*)|i', '$2', $url ); }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function absint( $value ) { return abs( (int) $value ); }
function get_post( $id ) { global $pages; return $pages[ $id ] ?? null; }
function has_shortcode( $content, $tag ) { return false !== strpos( $content, '[' . $tag . ']' ); }
function wc_get_page_id( $name ) { return array( 'cart' => 1, 'checkout' => 2, 'myaccount' => 3 )[ $name ]; }
function get_permalink( $id ) { return home_url( 'page/' . $id ); }
function add_action( $name, $callback, $priority = 10, $args = 1 ) {}
function current_user_can( $cap ) { global $admin; return $admin && 'manage_options' === $cap; }
function wp_verify_nonce( $nonce, $action ) { return 'valid-rest-nonce' === $nonce && 'wp_rest' === $action ? 1 : false; }
function register_rest_route( $namespace, $route, $args ) { global $routes; $routes[ $namespace . $route ] = $args; }
function wc_get_orders( $args ) { return array(); }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
class WP_Error {}
class WP_REST_Request {
	private $body; private $headers;
	public function __construct( $body = '', $headers = array() ) { $this->body = $body; $this->headers = array_change_key_case( $headers, CASE_LOWER ); }
	public function get_header( $name ) { return $this->headers[ strtolower( $name ) ] ?? ''; }
	public function get_body() { return $this->body; }
}
class WP_REST_Response {
	public $data; public $status; public $headers = array();
	public function __construct( $data, $status = 200 ) { $this->data = $data; $this->status = $status; }
	public function header( $name, $value ) { $this->headers[ $name ] = $value; }
}
require dirname( __DIR__ ) . '/vendor/autoload.php';
require dirname( __DIR__ ) . '/includes/rest-api/class-sahcfwc-setup-health.php';
require dirname( __DIR__ ) . '/includes/webhooks/class-sahcfwc-stripe-listener.php';

use SAHCFWC\Classes\SAHCFWC_Setup_Health as Health;
use SAHCFWC\RestApi\SAHCFWC_Setup_Health as Endpoint;
use SAHCFWC\Libraries\Stripe\ApiRequestor;

class Health_HTTP extends SAHCFWC\Libraries\Stripe\HttpClient\CurlClient {
	public $calls = array(); public $code = 200; public $country = 'US'; public $charges_enabled = true; public $exception;
	public function request( $method, $url, $headers, $params, $has_file, $api_mode = 'v1', $max_network_retries = null ) {
		if ( 'get' !== strtolower( $method ) || 'https://api.stripe.com/v1/account' !== $url ) { throw new RuntimeException( 'Unexpected diagnostic HTTP route.' ); }
		$this->calls[] = array( 'method' => $method, 'url' => $url, 'headers' => $headers, 'params' => $params, 'timeout' => $this->getTimeout(), 'connect_timeout' => $this->getConnectTimeout(), 'retries' => $max_network_retries );
		if ( $this->exception ) { throw $this->exception; }
		$data = array( 'id' => 'acct_private_fixture', 'object' => 'account', 'country' => $this->country, 'charges_enabled' => $this->charges_enabled, 'email' => 'private@example.test' );
		if ( $this->code !== 200 ) { $data = array( 'error' => array( 'message' => 'PRIVATE failure ' . get_option( 'sahcfwc_stripe_test_secret_key' ) . ' private@example.test', 'type' => 'invalid_request_error' ) ); }
		return array( json_encode( $data ), $this->code, array() );
	}
}
function expect_health( $condition, $message ) { global $assertions; $assertions++; if ( ! $condition ) { throw new RuntimeException( $message ); } }
function health_check( $id, $report = null ) { foreach ( ( $report ?? Health::report() )['checks'] as $check ) { if ( $id === $check['id'] ) { return $check; } } throw new RuntimeException( 'Missing check ' . $id ); }
function health_fixture_key( $type = 'sk', $mode = 'test' ) { return implode( '_', array( $type, $mode, 'localHealthFixture' ) ); }
function health_reset() {
	global $options, $pages, $site, $admin, $http, $option_failure;
	$options = array(
		'sahcfwc_stripe_checkout_status' => 'yes', 'sahcfwc_stripe_checkout_type' => 'embedded_page', 'sahcfwc_stripe_integration_mode' => 'test-mode', 'sahcfwc_api_key_type' => 'standard',
		'sahcfwc_stripe_test_secret_key' => health_fixture_key(), 'sahcfwc_stripe_test_public_key' => health_fixture_key( 'pk' ),
		'sahcfwc_stripe_live_secret_key' => health_fixture_key( 'sk', 'live' ), 'sahcfwc_stripe_live_public_key' => health_fixture_key( 'pk', 'live' ),
		'sahcfwc_stripe_webhook_key' => implode( '_', array( 'whsec', 'localHealthFixture' ) ),
		'sahcfwc_stripe_auto_embedded_page_id' => 10, 'woocommerce_default_country' => 'US:CA',
	);
	$pages = array( 10 => (object) array( 'post_type' => 'page', 'post_status' => 'publish', 'post_password' => '', 'post_content' => '[sahcfwc_checkout]' ) );
	$site = 'https://store.example/'; $admin = false; $option_failure = false;
	$http = new Health_HTTP(); $http->setTimeout( 47 ); $http->setConnectTimeout( 13 ); ApiRequestor::setHttpClient( $http );
}
function health_case( $name, $callback ) { global $results; health_reset(); try { $callback(); $results[ $name ] = true; } catch ( Throwable $e ) { $results[ $name ] = $e->getMessage(); } }
function signed_health_request( $data, $secret = null, $signature_valid = true ) {
	$body = json_encode( $data ); $time = time(); $secret = $secret ?? get_option( 'sahcfwc_stripe_webhook_key' );
	$signature = hash_hmac( 'sha256', $time . '.' . $body, $secret );
	return new WP_REST_Request( $body, array( 'stripe-signature' => 't=' . $time . ',v1=' . ( $signature_valid ? $signature : str_repeat( '0', 64 ) ) ) );
}
function checkout_health_event( $livemode = false ) { return array( 'id' => 'evt_health_fixture', 'type' => 'checkout.session.completed', 'livemode' => $livemode, 'data' => array( 'object' => array( 'id' => 'cs_health_fixture', 'object' => 'checkout.session', 'metadata' => array() ) ) ); }

health_case( 'local_get_has_no_network_or_settings_mutation', function () {
	global $options, $http; $before = $options; $report = Health::report();
	expect_health( 10 === count( $report['checks'] ), 'Unexpected checklist.' );
	expect_health( 0 === count( $http->calls ) && $before === $options, 'GET must not contact Stripe or change options.' );
	expect_health( 'warning' === health_check( 'connection' )['status'], 'Saved key incorrectly proves a connection.' );
	expect_health( 'unchecked' === health_check( 'connection' )['code'], 'Unchecked connection code is missing.' );
	expect_health( 'warning' === health_check( 'webhook_delivery' )['status'], 'Saved secret incorrectly proves delivery.' );
} );
health_case( 'gateway_switch_is_separate_and_read_only', function () {
	global $options, $http;
	foreach ( array( 'no', 'yes' ) as $main ) {
		foreach ( array( 'no', 'yes' ) as $gateway ) {
			$options['sahcfwc_stripe_checkout_status'] = $main;
			$options['woocommerce_sahcfwc_stripe_checkout_settings'] = array( 'enabled' => $gateway );
			$before = $options; $report = Health::report(); $check = health_check( 'woocommerce_gateway', $report );
			$expected = 'yes' === $gateway ? ( 'yes' === $main ? 'pass' : 'warning' ) : 'info';
			expect_health( $expected === $check['status'], 'Gateway switch combination reported incorrectly.' );
			expect_health( ( 'yes' === $main ? 'pass' : 'warning' ) === health_check( 'checkout_enabled', $report )['status'], 'Secondary gateway switch changed main switch diagnosis.' );
			if ( 'no' === $gateway ) {
				expect_health( false !== strpos( $check['message'], 'does not disable direct-to-Stripe checkout' ), 'Disabled optional gateway incorrectly blocks direct checkout.' );
			} elseif ( 'no' === $main ) {
				expect_health( false !== strpos( $check['message'], 'remain unavailable until the main setting is enabled' ), 'Main-off dependency is unexplained.' );
			}
			expect_health( $before === $options && 0 === count( $http->calls ), 'Gateway diagnosis changed settings or contacted Stripe.' );
		}
	}
} );
health_case( 'gateway_default_and_malformed_settings_remain_disabled', function () {
	global $options, $http;
	unset( $options['woocommerce_sahcfwc_stripe_checkout_settings'] );
	$before = $options;
	expect_health( 'info' === health_check( 'woocommerce_gateway' )['status'], 'Missing gateway settings did not retain the disabled default.' );
	expect_health( $before === $options, 'Diagnostic initialized or enabled missing gateway settings.' );
	foreach ( array( '', 'yes', false, 1, array(), array( 'enabled' => true ), array( 'enabled' => array( 'yes' ) ), array( 'enabled' => 'YES' ) ) as $settings ) {
		$options['woocommerce_sahcfwc_stripe_checkout_settings'] = $settings; $before = $options;
		expect_health( 'info' === health_check( 'woocommerce_gateway' )['status'], 'Malformed gateway settings were treated as enabled.' );
		expect_health( $before === $options, 'Malformed gateway settings were rewritten.' );
	}
	expect_health( 0 === count( $http->calls ), 'Gateway default checks contacted Stripe.' );
} );
health_case( 'gateway_settings_action_is_local_and_excluded_from_support_export', function () {
	global $site;
	foreach ( array( 'https://store.example/', 'https://store.example/shop/' ) as $url ) {
		$site = $url; $report = Health::report(); $check = health_check( 'woocommerce_gateway', $report );
		$path = parse_url( $url, PHP_URL_PATH ) . 'wp-admin/admin.php?page=wc-settings&tab=checkout&section=sahcfwc_stripe_checkout';
		expect_health( $path === $check['action_url'], 'Gateway settings action lost the site path or selected the wrong gateway.' );
		expect_health( 'Open WooCommerce payment settings' === $check['action_label'], 'Gateway action lacks a clear label.' );
		expect_health( false === strpos( $report['support_report'], $check['action_url'] ) && false === strpos( $report['support_report'], 'store.example' ), 'Support export disclosed the admin URL.' );
	}
} );
health_case( 'missing_invalid_and_mode_mismatched_keys', function () {
	global $options, $http;
	foreach ( array( '', 'invalid', array(), health_fixture_key( 'sk', 'live' ), health_fixture_key( 'pk' ) ) as $key ) {
		$options['sahcfwc_stripe_test_secret_key'] = $key;
		expect_health( 'error' === health_check( 'api_key' )['status'], 'Invalid/mismatched secret accepted.' );
		Health::check_connection(); expect_health( 0 === count( $http->calls ), 'Invalid credentials sent to Stripe.' );
	}
	$options['sahcfwc_api_key_type'] = 'restricted'; $options['sahcfwc_restricted_test_key'] = health_fixture_key( 'rk' );
	expect_health( 'pass' === health_check( 'api_key' )['status'], 'Restricted key rejected.' );
} );
health_case( 'hosted_publishable_optional_embedded_required', function () {
	global $options; $options['sahcfwc_stripe_test_public_key'] = '';
	expect_health( 'error' === health_check( 'publishable_key' )['status'], 'Embedded accepted absent public key.' );
	$options['sahcfwc_stripe_test_public_key'] = health_fixture_key( 'pk', 'live' );
	expect_health( 'error' === health_check( 'publishable_key' )['status'], 'Embedded accepted other-mode public key.' );
	$options['sahcfwc_stripe_checkout_type'] = 'hosted';
	expect_health( 'info' === health_check( 'publishable_key' )['status'], 'Hosted requires unnecessary public key.' );
	$options['sahcfwc_stripe_integration_mode'] = 'live-mode'; $options['sahcfwc_stripe_admin_test_mode_status'] = 'yes';
	expect_health( 'live' === Health::report()['mode'], 'Health reports administrator override instead of storefront mode.' );
} );
health_case( 'invalid_or_missing_payment_page', function () {
	global $options, $pages;
	expect_health( 'pass' === health_check( 'payment_page' )['status'], 'Valid automatic page not recognized.' );
	foreach ( array( 'draft', 'private', 'trash' ) as $status ) {
		$pages[10]->post_status = $status; expect_health( 'error' === health_check( 'payment_page' )['status'], 'Nonpublic page accepted.' );
	}
	$pages[10]->post_status = 'publish'; $pages[10]->post_password = 'hidden';
	expect_health( 'error' === health_check( 'payment_page' )['status'], 'Protected page accepted.' );
	$pages[10]->post_password = ''; $pages[10]->post_content = 'missing shortcode';
	expect_health( 'error' === health_check( 'payment_page' )['status'], 'Page without shortcode accepted.' );
	$options['sahcfwc_stripe_auto_embedded_page_id'] = 0;
	expect_health( 'error' === health_check( 'payment_page' )['status'], 'Missing page accepted.' );
	$options['sahcfwc_stripe_checkout_type'] = 'hosted'; expect_health( 'info' === health_check( 'payment_page' )['status'], 'Hosted incorrectly requires embedded page.' );
} );
health_case( 'https_localhost_and_wallet_checks_are_truthful', function () {
	global $site;
	foreach ( array( 'http://127.0.0.1:8888/', 'http://localhost/', 'https://shop.local/', 'https://192.168.1.3/', 'http://[::1]/' ) as $url ) { $site = $url; expect_health( 'warning' === health_check( 'https' )['status'], 'Private site wrongly claimed publicly reachable.' ); }
	$site = 'http://store.example/'; expect_health( 'error' === health_check( 'https' )['status'], 'Public plain HTTP accepted.' );
	$site = 'https://store.example/'; expect_health( 'pass' === health_check( 'https' )['status'], 'HTTPS not recognized.' );
	expect_health( 'info' === health_check( 'wallet_setup' )['status'], 'Wallet readiness falsely verified.' );
} );
health_case( 'connection_read_only_bounded_cached_and_rate_limited', function () {
	global $http, $options; $report = Health::check_connection();
	expect_health( 'pass' === health_check( 'connection', $report )['status'], 'Successful account request not shown.' );
	expect_health( 'connected' === health_check( 'connection', $report )['code'], 'Connected result code is missing.' );
	expect_health( 1 === count( $http->calls ), 'Expected one account read.' );
	$call = $http->calls[0]; expect_health( 8 === $call['timeout'] && 3 === $call['connect_timeout'] && 0 === $call['retries'], 'Diagnostic transport not bounded.' );
	expect_health( false !== strpos( health_check( 'connection', $report )['message'], 'Last checked:' ), 'Connection evidence timestamp missing.' );
	expect_health( 47 === $http->getTimeout() && 13 === $http->getConnectTimeout(), 'Global transport settings not restored.' );
	expect_health( false !== strpos( implode( '\n', $call['headers'] ), '2025-09-30.clover' ), 'Stripe API version not pinned.' );
	Health::report(); $limited = Health::check_connection(); expect_health( 1 === count( $http->calls ), 'GET or repeated POST recontacted Stripe.' );
	expect_health( 'pass' === health_check( 'connection', $limited )['status'] && false !== strpos( health_check( 'connection', $limited )['message'], 'Wait one minute' ), 'Rate limit discarded cached connection result.' );
	$options[Health::CONNECTION_OPTION]['checked_at'] = time() - 601; expect_health( 'warning' === health_check( 'connection' )['status'], 'Expired cached check accepted.' );
	$options[Health::RATE_OPTION] = time() - 61; Health::check_connection(); expect_health( 2 === count( $http->calls ), 'Manual retry after limit blocked.' );
} );
health_case( 'connection_exceptions_are_redacted_and_classified', function () {
	global $http, $options;
	foreach ( array( 401 => 'error', 403 => 'warning', 500 => 'warning' ) as $code => $status ) {
		$http->code = $code; unset( $options[Health::RATE_OPTION] ); $report = Health::check_connection();
		expect_health( $status === health_check( 'connection', $report )['status'], 'Failure classification incorrect.' );
		$json = json_encode( $report ); expect_health( false === strpos( $json, 'PRIVATE' ) && false === strpos( $json, 'private@example.test' ) && false === strpos( $json, health_fixture_key() ), 'Exception disclosed private data.' );
		$limited = Health::check_connection(); expect_health( $status === health_check( 'connection', $limited )['status'], 'Rate limit hid cached connection failure.' );
		expect_health( 47 === $http->getTimeout() && 13 === $http->getConnectTimeout(), 'Timeouts not restored after failure.' );
	}
} );
health_case( 'account_country_and_charge_readiness', function () {
	global $http, $options; $http->country = 'CA'; $country_check = health_check( 'connection', Health::check_connection() );
	expect_health( 'warning' === $country_check['status'], 'Country mismatch was ignored or incorrectly blocks checkout.' );
	expect_health( 'country_mismatch' === $country_check['code'], 'Country warning code is missing.' );
	expect_health( false !== strpos( $country_check['message'], 'does not disable checkout' ), 'Country mismatch guidance incorrectly implies a checkout block.' );
	unset( $options[Health::RATE_OPTION] ); $http->country = 'US'; $http->charges_enabled = false;
	$check = health_check( 'connection', Health::check_connection() );
	expect_health( 'warning' === $check['status'], 'Disabled charges ignored.' );
	expect_health( false !== strpos( $check['message'], 'does not determine whether sandbox payments work' ), 'Account capability check conflated with sandbox payment eligibility.' );
} );
health_case( 'connection_result_code_is_whitelisted_and_cache_scoped', function () {
	global $options, $http; Health::check_connection(); $saved = $options[Health::CONNECTION_OPTION];
	foreach ( array( 'unchecked', 'connected', 'country_mismatch', 'charges_disabled', 'country_unknown', 'permission', 'authentication', 'unavailable' ) as $code ) {
		$options[Health::CONNECTION_OPTION]['result'] = $code;
		expect_health( $code === health_check( 'connection' )['code'], 'Valid cached connection code was lost.' );
	}
	foreach ( array( 'PRIVATE unknown result', array( 'connected' ), null, true ) as $result ) {
		$options[Health::CONNECTION_OPTION] = $saved; $options[Health::CONNECTION_OPTION]['result'] = $result;
		expect_health( 'unchecked' === health_check( 'connection' )['code'], 'Invalid cached result escaped the connection-code allowlist.' );
		expect_health( false === strpos( json_encode( Health::report() ), 'PRIVATE' ), 'Unknown result leaked into diagnostic output.' );
	}
	$options[Health::CONNECTION_OPTION] = $saved; $options[Health::CONNECTION_OPTION]['checked_at'] = time() - 601;
	expect_health( 'unchecked' === health_check( 'connection' )['code'], 'Expired result code was reused.' );
	$options[Health::CONNECTION_OPTION] = $saved; $options['sahcfwc_stripe_test_secret_key'] .= 'Changed';
	expect_health( 'unchecked' === health_check( 'connection' )['code'], 'Result for replaced credentials was reused.' );
	expect_health( 1 === count( $http->calls ), 'Reading cached result codes contacted Stripe.' );
} );
health_case( 'configuration_changes_invalidate_cached_health', function () {
	global $options; Health::check_connection(); Health::record_verified_webhook( 'checkout.session.completed', false, $options['sahcfwc_stripe_webhook_key'] );
	expect_health( 'pass' === health_check( 'webhook_delivery' )['status'], 'Signed receipt absent.' );
	foreach ( array( 'sahcfwc_stripe_test_secret_key', 'sahcfwc_stripe_test_public_key', 'sahcfwc_stripe_webhook_key' ) as $name ) {
		$saved = $options[ $name ]; $options[ $name ] .= 'Changed';
		expect_health( 'warning' === health_check( 'connection' )['status'] && 'warning' === health_check( 'webhook_delivery' )['status'], 'Changed settings inherited old green health.' ); $options[ $name ] = $saved;
	}
	$options['sahcfwc_stripe_integration_mode'] = 'live-mode'; expect_health( 'warning' === health_check( 'webhook_delivery' )['status'], 'Test receipt inherited by live mode.' );
} );
health_case( 'webhook_signature_mode_and_object_validation', function () {
	global $options; $listener = new SAHCFWC\Webhooks\SAHCFWC_Stripe_Listener(); $event = checkout_health_event();
	$response = $listener->sahcfwc_application_webhook_callback( signed_health_request( $event, null, false ) );
	expect_health( 400 === $response->status && ! isset( $options[Health::WEBHOOK_OPTION] ), 'Invalid signature counted as delivery.' );
	$event['data']['object'] = array(); $response = $listener->sahcfwc_application_webhook_callback( signed_health_request( $event ) );
	expect_health( 400 === $response->status && ! isset( $options[Health::WEBHOOK_OPTION] ), 'Invalid object counted as delivery.' );
	$event = checkout_health_event(); $event['data']['object']['object'] = 'customer'; $listener->sahcfwc_application_webhook_callback( signed_health_request( $event ) );
	expect_health( ! isset( $options[Health::WEBHOOK_OPTION] ), 'Wrong object type counted as Checkout delivery.' );
	$event = checkout_health_event( true ); $response = $listener->sahcfwc_application_webhook_callback( signed_health_request( $event ) );
	expect_health( ! isset( $options[Health::WEBHOOK_OPTION] ), 'Wrong-mode receipt counted.' );
	$event = checkout_health_event(); $event['type'] = 'customer.created'; $listener->sahcfwc_application_webhook_callback( signed_health_request( $event ) );
	expect_health( ! isset( $options[Health::WEBHOOK_OPTION] ), 'Unrelated event counted.' );
	$event = checkout_health_event(); $response = $listener->sahcfwc_application_webhook_callback( signed_health_request( $event ) );
	expect_health( 200 === $response->status && 'pass' === health_check( 'webhook_delivery' )['status'], 'Verified Checkout delivery not recorded.' );
	expect_health( array( 'fingerprint', 'received_at' ) === array_keys( $options[Health::WEBHOOK_OPTION] ), 'Receipt stores excess data.' );
	expect_health( false !== strpos( health_check( 'webhook_delivery' )['message'], 'not that an order was paid' ), 'Receipt conflated with payment success.' );
} );
health_case( 'optional_webhook_diagnostic_failure_preserves_payment_listener', function () {
	global $option_failure; $option_failure = true; $listener = new SAHCFWC\Webhooks\SAHCFWC_Stripe_Listener();
	$response = $listener->sahcfwc_application_webhook_callback( signed_health_request( checkout_health_event() ) );
	expect_health( 200 === $response->status, 'Diagnostic error interrupted listener.' );
} );
health_case( 'webhook_guidance_matches_selected_payment_mode', function () {
	global $options;
	expect_health( false !== strpos( health_check( 'webhook_delivery' )['message'], 'sandbox checkout' ), 'Test mode lacks sandbox guidance.' );
	$options['sahcfwc_stripe_integration_mode'] = 'live-mode';
	$message = health_check( 'webhook_delivery' )['message'];
	expect_health( false !== strpos( $message, 'existing matching live Checkout event' ), 'Live mode lacks live delivery guidance.' );
	expect_health( false !== strpos( $message, 'Sandbox events do not verify live delivery' ), 'Live guidance implies a test event verifies live.' );
} );
health_case( 'unsupported_and_stale_webhook_receipts', function () {
	global $options; $secret = $options['sahcfwc_stripe_webhook_key'];
	foreach ( array( array( true, $secret ), array( null, $secret ), array( false, 'wrong-secret' ) ) as $input ) { Health::record_verified_webhook( 'checkout.session.completed', $input[0], $input[1] ); expect_health( ! isset( $options[Health::WEBHOOK_OPTION] ), 'Unverified context recorded.' ); }
	Health::record_verified_webhook( 'checkout.session.completed', false, $secret ); $options[Health::WEBHOOK_OPTION]['received_at'] = time() - 31 * DAY_IN_SECONDS;
	expect_health( 'warning' === health_check( 'webhook_delivery' )['status'], 'Old receipt claimed current health.' );
} );
health_case( 'admin_nonce_permissions_routes_and_cache_headers', function () {
	global $admin, $routes, $http; $api = Endpoint::get_instance(); $api->register_routes();
	expect_health( 'GET' === $routes['sahcfwc/v1/setup-health']['methods'] && 'POST' === $routes['sahcfwc/v1/setup-health/check']['methods'], 'Routes incorrect.' );
	$request = new WP_REST_Request( '', array( 'X-WP-Nonce' => 'valid-rest-nonce' ) );
	expect_health( false === $api->permissions( $request ), 'Anonymous access allowed.' );
	$admin = true; expect_health( false === $api->permissions( new WP_REST_Request() ), 'Administrator without REST nonce accepted.' );
	expect_health( true === $api->permissions( $request ), 'Authorized administrator rejected.' );
	$response = $api->get_report(); expect_health( false !== strpos( $response->headers['Cache-Control'], 'no-store' ), 'Diagnostic response cacheable.' );
	expect_health( 0 === count( $http->calls ), 'GET endpoint calls Stripe.' );
} );
health_case( 'support_report_allowlist', function () {
	global $options; Health::check_connection(); Health::record_verified_webhook( 'checkout.session.completed', false, $options['sahcfwc_stripe_webhook_key'] );
	$report = Health::report(); $json = json_encode( $report );
	foreach ( array( health_fixture_key(), health_fixture_key( 'pk' ), $options['sahcfwc_stripe_webhook_key'], 'store.example', 'acct_private_fixture', 'private@example.test', $options[Health::WEBHOOK_OPTION]['fingerprint'] ) as $private ) { expect_health( false === strpos( $json, $private ), 'Private data in health export.' ); }
	expect_health( 'ready' === $report['summary'], 'Passing checks not summarized correctly.' );
	expect_health( false !== strpos( $report['support_report'], 'Plugin: 1.1.1' ), 'Version missing from support report.' );
} );
health_case( 'concurrent_or_stale_probe_lock', function () {
	global $options, $http; $options[Health::LOCK_OPTION] = time(); Health::check_connection(); expect_health( 0 === count( $http->calls ), 'Concurrent check not blocked.' );
	expect_health( 'attention' === Health::check_connection()['summary'], 'Rate-limited unchecked connection claimed ready.' );
	$options[Health::LOCK_OPTION] = time() - 31; Health::check_connection(); expect_health( 1 === count( $http->calls ) && ! isset( $options[Health::LOCK_OPTION] ), 'Stale lock did not recover.' );
} );
$pass = ! array_filter( $results, function ( $value ) { return true !== $value; } );
echo json_encode( array( 'pass' => $pass, 'assertions' => $assertions, 'cases' => $results, 'real_http_requests' => 0, 'database_used' => false ), JSON_PRETTY_PRINT ) . PHP_EOL;
exit( $pass ? 0 : 1 );
