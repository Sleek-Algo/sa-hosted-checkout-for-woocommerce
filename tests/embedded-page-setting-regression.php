<?php
/**
 * Saving the embedded payment page setting outside wp-admin. No WordPress, database or HTTP.
 *
 * The dashboard saves settings through the REST API, where WordPress does not load
 * add_settings_error(). WP-CLI does load it, so the WordPress-integrated suite cannot
 * detect an unguarded call. Run this file directly with PHP CLI.
 */
namespace {
	if ( defined( 'ABSPATH' ) || 'cli' !== PHP_SAPI ) {
		throw new \RuntimeException( 'Run this isolated test directly with PHP CLI, not inside WordPress.' );
	}
	error_reporting( E_ALL );
	set_error_handler( static function ( $severity, $message, $file, $line ) { throw new \ErrorException( $message, 0, $severity, $file, $line ); } );

	$pages = array();
	foreach ( array(
		10 => array( 'page', 'publish', '', '[sahcfwc_checkout]' ),
		11 => array( 'page', 'trash', '', '[sahcfwc_checkout]' ),
		12 => array( 'page', 'draft', '', '[sahcfwc_checkout]' ),
		13 => array( 'page', 'publish', '', 'No shortcode' ),
		14 => array( 'page', 'publish', 'secret', '[sahcfwc_checkout]' ),
		15 => array( 'post', 'publish', '', '[sahcfwc_checkout]' ),
		16 => array( 'page', 'publish', '', '[sahcfwc_checkout]' ),
	) as $id => $page ) {
		$pages[ $id ] = (object) array( 'post_type' => $page[0], 'post_status' => $page[1], 'post_password' => $page[2], 'post_content' => $page[3] );
	}
	function absint( $value ) { return abs( (int) $value ); }
	function get_post( $id ) { global $pages; return $pages[ $id ] ?? null; }
	function has_shortcode( $content, $tag ) { return false !== strpos( $content, '[' . $tag . ']' ); }
	function wc_get_page_id( $name ) { return 'checkout' === $name ? 16 : -1; }
	function get_permalink( $id ) { return 'https://store.example/?page_id=' . $id; }
	function home_url( $path = '' ) { return 'https://store.example' . $path; }
	function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
	function __( $text ) { return $text; }

	require_once dirname( __DIR__ ) . '/includes/classes/class-sahcfwc-checkout-experience.php';

	$assertions = 0;
	$expect = static function ( $condition, $message ) use ( &$assertions ) {
		$assertions++;
		if ( ! $condition ) { throw new \RuntimeException( $message ); }
	};
	$invalid = array(
		'missing' => 999, 'trashed' => 11, 'draft' => 12, 'without shortcode' => 13,
		'password protected' => 14, 'not a page' => 15, 'store checkout page' => 16,
	);
	$sanitize = array( 'SAHCFWC\Classes\SAHCFWC_Checkout_Experience', 'sanitize_page_id' );

	$expect( ! function_exists( 'add_settings_error' ), 'This test must start without the wp-admin settings API.' );
	foreach ( $invalid as $label => $id ) {
		$expect( 0 === $sanitize( $id ), "REST save: page that is $label must fall back to the automatic page." );
	}
	$expect( 10 === $sanitize( '10' ), 'REST save: valid payment page must be kept.' );
	$expect( 0 === $sanitize( 0 ) && 0 === $sanitize( array( 10 ) ), 'REST save: automatic page and malformed input must resolve to 0.' );

	// In wp-admin the same rejection still explains itself.
	$notices = array();
	eval( 'function add_settings_error( $setting, $code, $message ) { global $notices; $notices[] = array( $setting, $code ); }' );
	foreach ( $invalid as $label => $id ) {
		$expect( 0 === $sanitize( $id ), "Admin save: page that is $label must fall back to the automatic page." );
	}
	$expect( count( $invalid ) === count( $notices ) && array( 'sahcfwc_stripe_embedded_page_id', 'sahcfwc_invalid_embedded_page' ) === $notices[0], 'Admin save: rejected page must register one notice.' );
	$expect( 10 === $sanitize( 10 ) && count( $invalid ) === count( $notices ), 'Admin save: valid page must not register a notice.' );

	echo json_encode( array( 'suite' => 'embedded-page-setting', 'assertions' => $assertions, 'status' => 'PASS', 'network_calls' => 0, 'database_calls' => 0 ), JSON_PRETTY_PRINT ) . PHP_EOL;
}
