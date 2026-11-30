<?php
/** WP-CLI --require guard. Installs deny-all transports before WordPress/plugins load. */
if ( 'cli' !== PHP_SAPI || ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	throw new RuntimeException( 'CLI tests only.' );
}
require_once dirname( __DIR__ ) . '/vendor/autoload.php';
final class SAHCFWC_MP_Offline_Transport implements \SAHCFWC\Libraries\Stripe\HttpClient\ClientInterface {
	public static $attempts = 0;
	public static $routes = array();
	public function request( $method, $url, $headers, $params, $has_file, $api_mode = 'v1', $max_network_retries = null ) {
		self::$attempts++;
		self::$routes[] = strtolower( $method ) . ' ' . parse_url( $url, PHP_URL_PATH );
		throw new RuntimeException( 'External Stripe traffic denied by offline test bootstrap.' );
	}
}
\SAHCFWC\Libraries\Stripe\ApiRequestor::setHttpClient( new SAHCFWC_MP_Offline_Transport() );
// WordPress imports preinitialized hooks at bootstrap; no outgoing HTTP/email.
$GLOBALS['wp_filter']['pre_http_request'][PHP_INT_MAX][] = array( 'function' => function () {
	return new WP_Error( 'sahcfwc_mp_offline', 'External HTTP denied by offline test bootstrap.' );
}, 'accepted_args' => 3 );
$GLOBALS['wp_filter']['pre_wp_mail'][PHP_INT_MAX][] = array( 'function' => function () { return true; }, 'accepted_args' => 2 );
