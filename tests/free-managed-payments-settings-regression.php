<?php
/** Standalone settings contract tests: no WordPress, database, provider or network. */
use SAHCFWC\Classes\SAHCFWC_Managed_Payments_Settings as Settings;
use SAHCFWC\Classes\SAHCFWC_Managed_Payments_Policy as Policy;

if ( PHP_SAPI !== 'cli' || defined( 'ABSPATH' ) || defined( 'WP_CLI' ) ) {
	throw new RuntimeException( 'Run this isolated test directly with PHP, outside WordPress.' );
}
require_once dirname( __DIR__ ) . '/includes/classes/class-sahcfwc-managed-payments-settings.php';
require_once dirname( __DIR__ ) . '/includes/classes/class-sahcfwc-managed-payments-policy.php';
set_error_handler( function ( $severity, $message ) { throw new RuntimeException( $message ); } );
$samp_registered = array();
$samp_options = array();
$samp_count = 0;
$samp_filters = array();
$samp_can_manage = true;
$samp_writes = 0;
function add_filter( $hook, $callback, $priority, $accepted_args ) {
	global $samp_filters;
	$samp_filters[$hook] = array( $callback, $priority, $accepted_args );
}
function current_user_can( $capability ) {
	global $samp_can_manage;
	if ( 'manage_options' !== $capability ) { throw new RuntimeException( 'Unexpected permission check.' ); }
	return $samp_can_manage;
}
function __( $text, $domain ) { return $text; }
class WP_REST_Request {
	private $method;
	private $route;
	private $params;
	public function __construct( $method, $route, $params = array() ) {
		$this->method = strtoupper( $method ); $this->route = $route; $this->params = $params;
	}
	public function get_method() { return $this->method; }
	public function get_route() { return $this->route; }
	public function get_params() { return $this->params; }
}
class WP_Error {
	public $code;
	public $message;
	public $data;
	public function __construct( $code, $message, $data ) {
		$this->code = $code; $this->message = $message; $this->data = $data;
	}
}
function register_setting( $group, $option, $args ) {
	global $samp_registered;
	$samp_registered[$option] = array( 'group' => $group, 'args' => $args );
}
function get_option( $option, $default = false ) {
	global $samp_options;
	return array_key_exists( $option, $samp_options ) ? $samp_options[$option] : $default;
}
function samp_setting_expect( $ok, $label ) {
	global $samp_count;
	++$samp_count;
	if ( ! $ok ) { throw new RuntimeException( 'Settings regression failed: ' . $label ); }
}
/** Simulate dispatch order only, not the real WordPress controller or auth stack. */
function samp_mock_settings_dispatch( $request ) {
	global $samp_filters, $samp_can_manage, $samp_options, $samp_writes;
	$result = call_user_func( $samp_filters['rest_pre_dispatch'][0], null, null, $request );
	if ( null !== $result ) { return $result; }
	// Core's native endpoint still owns the permission decision.
	if ( ! $samp_can_manage ) { return new WP_Error( 'rest_forbidden', 'Forbidden', array( 'status' => 403 ) ); }
	foreach ( $request->get_params() as $name => $value ) {
		++$samp_writes;
		if ( null === $value ) { unset( $samp_options[$name] ); }
		else { $samp_options[$name] = $value; }
	}
	return true;
}

Settings::register_settings();
samp_setting_expect( count( $samp_registered ) === 4, 'exactly four global options' );
samp_setting_expect( count( $samp_filters ) === 1 && isset( $samp_filters['rest_pre_dispatch'] ), 'only pre-dispatch validation hook registered' );
samp_setting_expect( $samp_filters['rest_pre_dispatch'] === array( array( Settings::class, 'validate_rest_update' ), 10, 3 ), 'early validator receives native request' );
foreach ( $samp_registered as $option => $registration ) {
	$args = $registration['args'];
	$policy = 'sahcfwc_managed_payments_mixed_policy' === $option;
	samp_setting_expect( $registration['group'] === 'sahcfwc_stripe_checkout_settings', 'existing native settings group' );
	samp_setting_expect( $args['type'] === 'string' && $args['show_in_rest']['schema']['type'] === 'string', 'string settings and REST schema' );
	samp_setting_expect( $args['default'] === ( $policy ? 'block' : 'no' ), 'safe absent-option default' );
	samp_setting_expect( $args['show_in_rest']['schema']['enum'] === ( $policy ? array( 'block', 'standard' ) : array( 'yes', 'no' ) ), 'strict REST enum' );
	samp_setting_expect( is_callable( $args['sanitize_callback'] ), 'callable sanitizer' );
}
samp_setting_expect( Settings::sanitize_yes_no( 'yes' ) === 'yes', 'explicit enabled accepted' );
samp_setting_expect( Settings::sanitize_mixed_policy( 'standard' ) === 'standard', 'explicit standard accepted' );
foreach ( array( null, true, false, 0, 1, 1.0, '', 'YES', 'true', 'false', 'on', array(), new stdClass() ) as $bad ) {
	samp_setting_expect( Settings::sanitize_yes_no( $bad ) === 'no', 'invalid flag sanitized off' );
	samp_setting_expect( Settings::sanitize_mixed_policy( $bad ) === 'block', 'invalid mixed policy sanitized blocked' );
}
samp_setting_expect( Settings::policy_settings() === array(
	'enabled' => false, 'merchant_eligibility_attested' => false,
	'mixed_policy' => 'block', 'standard_fallback_opt_in' => false,
), 'absent settings normalize to strict safe defaults' );
samp_setting_expect( Policy::evaluate( Settings::policy_settings(), null )['route'] === 'standard', 'default-off preserves ordinary checkout' );

$samp_options = array(
	'sahcfwc_managed_payments_enabled' => 'yes',
	'sahcfwc_managed_payments_merchant_attested' => 'yes',
	'sahcfwc_managed_payments_mixed_policy' => 'standard',
	'sahcfwc_managed_payments_standard_fallback_opt_in' => 'yes',
);
$item = array( 'id' => 1, 'is_virtual' => false, 'is_variation' => false, 'settings_source' => 'self' );
samp_setting_expect( Settings::policy_settings() === array(
	'enabled' => true, 'merchant_eligibility_attested' => true,
	'mixed_policy' => 'standard', 'standard_fallback_opt_in' => true,
), 'explicit stored values map exactly' );
samp_setting_expect( Policy::evaluate( Settings::policy_settings(), array( $item ) )['route'] === 'standard', 'both explicit fallback choices permit ordinary checkout' );
$valid_options = $samp_options;
foreach ( array( 'sahcfwc_managed_payments_enabled', 'sahcfwc_managed_payments_merchant_attested', 'sahcfwc_managed_payments_standard_fallback_opt_in' ) as $option ) {
	foreach ( array( null, true, false, 0, 1, '', 'true', 'false', 'YES', array(), new stdClass() ) as $bad ) {
		$samp_options = $valid_options;
		$samp_options[$option] = $bad;
		samp_setting_expect( Policy::evaluate( Settings::policy_settings(), array( $item ) )['route'] === 'blocked', 'malformed stored flag fails closed, never silently standard' );
	}
}
foreach ( array( null, false, 0, '', 'STANDARD', 'split', array(), new stdClass() ) as $bad ) {
	$samp_options = $valid_options;
	$samp_options['sahcfwc_managed_payments_mixed_policy'] = $bad;
	samp_setting_expect( Policy::evaluate( Settings::policy_settings(), array( $item ) )['route'] === 'blocked', 'malformed stored policy fails closed' );
}
$samp_options = $valid_options;
$samp_options['sahcfwc_managed_payments_standard_fallback_opt_in'] = 'no';
samp_setting_expect( Policy::evaluate( Settings::policy_settings(), array( $item ) )['route'] === 'blocked', 'policy choice alone cannot authorize fallback' );
$samp_options = $valid_options;
$samp_options['sahcfwc_managed_payments_merchant_attested'] = 'no';
samp_setting_expect( Policy::evaluate( Settings::policy_settings(), array( $item ) )['route'] === 'blocked', 'global enable alone cannot authorize processing' );
$samp_options['sahcfwc_managed_payments_enabled'] = 'no';
$samp_options['sahcfwc_managed_payments_mixed_policy'] = array();
samp_setting_expect( Policy::evaluate( Settings::policy_settings(), null )['route'] === 'standard', 'disabled mode ignores inactive configuration' );

// Reject raw values before native settings can delete a null option or write
// unrelated fields appearing earlier in the same payload.
$samp_options = $valid_options;
$samp_options['blogname'] = 'Original store';
$before_options = $samp_options;
$bad_rest_values = array( null, true, false, 0, 1, 1.0, '', 'YES', 'true', 'no ', array(), new stdClass() );
foreach ( array_keys( $valid_options ) as $option ) {
	foreach ( array( 'POST', 'PUT', 'PATCH' ) as $method ) {
		foreach ( array( '/wp/v2/settings', '/wp/v2/settings/', '/WP/v2/SETTINGS' ) as $route ) {
			foreach ( $bad_rest_values as $bad ) {
				$request = new WP_REST_Request( $method, $route, array( 'blogname' => 'Must not save', $option => $bad ) );
				$result = samp_mock_settings_dispatch( $request );
				samp_setting_expect( $result instanceof WP_Error && $result->data['status'] === 400 && $result->data['param'] === $option, 'strict raw REST setting rejected before writes' );
			}
		}
	}
}
samp_setting_expect( $samp_writes === 0 && $samp_options === $before_options, 'invalid requests do not write or delete any field, including unrelated fields' );
$request = new WP_REST_Request( 'POST', '/wp/v2/settings', array( 'sahcfwc_managed_payments_enabled' => null ) );
foreach ( array( false, true, array( 'preempted' => true ), new WP_Error( 'existing', 'Existing error', array( 'status' => 418 ) ) ) as $prior ) {
	samp_setting_expect( Settings::validate_rest_update( $prior, null, $request ) === $prior, 'existing filter result is preserved' );
}
foreach ( array( 'GET', 'HEAD', 'DELETE', 'OPTIONS' ) as $method ) {
	samp_setting_expect( Settings::validate_rest_update( null, null, new WP_REST_Request( $method, '/wp/v2/settings', $request->get_params() ) ) === null, 'non-update method unaffected' );
}
foreach ( array( '/wp/v2/settings/other', '/wp/v2/posts', '/wc/v3/settings', '/custom/v1/settings', '/batch/v1' ) as $route ) {
	samp_setting_expect( Settings::validate_rest_update( null, null, new WP_REST_Request( 'POST', $route, $request->get_params() ) ) === null, 'unrelated route unaffected' );
}
samp_setting_expect( Settings::validate_rest_update( null, null, new stdClass() ) === null, 'non-native request unaffected' );
foreach ( array_keys( $valid_options ) as $option ) {
	$values = 'sahcfwc_managed_payments_mixed_policy' === $option ? array( 'block', 'standard' ) : array( 'yes', 'no' );
	foreach ( $values as $value ) {
		samp_setting_expect( Settings::validate_rest_update( null, null, new WP_REST_Request( 'POST', '/wp/v2/settings', array( $option => $value ) ) ) === null, 'explicit supported scalar passes to native controller' );
	}
}
samp_setting_expect( Settings::validate_rest_update( null, null, new WP_REST_Request( 'POST', '/wp/v2/settings', array( 'blogname' => 'Unrelated setting' ) ) ) === null, 'omitted payment choices do not become default writes' );
$samp_can_manage = false;
foreach ( array( null, 'yes', 'no' ) as $value ) {
	$unauthorized = new WP_REST_Request( 'POST', '/wp/v2/settings', array( 'sahcfwc_managed_payments_enabled' => $value ) );
	samp_setting_expect( Settings::validate_rest_update( null, null, $unauthorized ) === null, 'unauthorized request remains under core permissions' );
	$result = samp_mock_settings_dispatch( $unauthorized );
	samp_setting_expect( $result instanceof WP_Error && $result->data['status'] === 403, 'validator cannot authorize a native settings write' );
}
samp_setting_expect( $samp_writes === 0 && $samp_options === $before_options, 'permission failure preserves all settings' );
$samp_can_manage = true;
// Native batch dispatch applies the same pre-dispatch filter to each child.
// Atomic rejection is per settings request, not a transaction across siblings.
$batch = array(
	new WP_REST_Request( 'POST', '/wp/v2/settings', array( 'blogname' => 'Must not save', 'sahcfwc_managed_payments_enabled' => null ) ),
	new WP_REST_Request( 'PATCH', '/wp/v2/settings/', array( 'sahcfwc_managed_payments_enabled' => 'no' ) ),
);
$batch_results = array_map( 'samp_mock_settings_dispatch', $batch );
samp_setting_expect( $batch_results[0] instanceof WP_Error && $batch_results[0]->data['status'] === 400, 'batch child cannot bypass strict value validation' );
samp_setting_expect( true === $batch_results[1] && $samp_writes === 1 && $samp_options['sahcfwc_managed_payments_enabled'] === 'no', 'separate explicit disable request remains allowed' );
samp_setting_expect( $samp_options['blogname'] === 'Original store', 'invalid batch child cannot partially write unrelated field' );
restore_error_handler();
echo json_encode( array( 'pass' => true, 'assertions' => $samp_count,
	'scope' => 'Pure registration, sanitization, policy mapping and mocked REST route/batch/permission checks; no actual WordPress REST or payment tests.' ), JSON_PRETTY_PRINT ) . PHP_EOL;
