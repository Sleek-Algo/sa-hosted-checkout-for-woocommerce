<?php
/**
 * Isolated dependency-bootstrap regression. No WordPress, database or HTTP.
 * Run directly with PHP CLI; each case uses a separate process for WC_VERSION.
 */
namespace SAHCFWC\Bootstrap {
	class SAHCFWC_App {
		public static $calls = 0;
		public static function get_instance() { self::$calls++; }
	}
}

namespace {
	if ( defined( 'ABSPATH' ) || 'cli' !== PHP_SAPI ) {
		throw new \RuntimeException( 'Run this isolated test directly with PHP CLI, not inside WordPress.' );
	}

	$cases = array(
		'site_active' => array( true, '11.2.0', false, false, 'activate_plugins' ),
		'network_woocommerce_site_plugin' => array( true, '11.2.0', true, false, 'activate_plugins' ),
		'network_woocommerce_network_plugin' => array( true, '11.2.0', true, true, 'manage_network_plugins' ),
		'minimum_version' => array( true, '8.6', false, false, 'manage_woocommerce' ),
		'missing_woocommerce' => array( false, null, false, false, 'activate_plugins' ),
		'missing_woocommerce_network_admin' => array( false, null, true, true, 'manage_network_plugins' ),
		'outdated_woocommerce' => array( true, '8.5.2', false, false, 'manage_woocommerce' ),
		'outdated_woocommerce_network_admin' => array( true, '8.5.2', true, true, 'manage_network_plugins' ),
		'class_without_version' => array( true, null, false, false, 'activate_plugins' ),
		'version_without_class' => array( false, '11.2.0', false, false, 'activate_plugins' ),
		'notice_hidden_from_unauthorized_user' => array( false, null, false, false, '' ),
	);
	$assertions = 0;
	function bootstrap_expect( $condition, $message ) {
		global $assertions;
		$assertions++;
		if ( ! $condition ) { throw new \RuntimeException( $message ); }
	}

	/**
	 * Extract only the real initializer, avoiding Premium licensing and database
	 * startup code. Balanced PHP tokens keep the test independent of line numbers.
	 */
	function bootstrap_function_source( $source, $name ) {
		$tokens = token_get_all( $source );
		foreach ( $tokens as $index => $token ) {
			if ( ! is_array( $token ) || T_FUNCTION !== $token[0] ) { continue; }
			$next = $index + 1;
			while ( isset( $tokens[ $next ] ) && is_array( $tokens[ $next ] ) && T_WHITESPACE === $tokens[ $next ][0] ) { $next++; }
			if ( ! isset( $tokens[ $next ] ) || ! is_array( $tokens[ $next ] ) || T_STRING !== $tokens[ $next ][0] || $name !== $tokens[ $next ][1] ) { continue; }
			$code = ''; $depth = 0; $opened = false;
			for ( $position = $index; $position < count( $tokens ); $position++ ) {
				$part = $tokens[ $position ];
				$code .= is_array( $part ) ? $part[1] : $part;
				if ( '{' === $part ) { $depth++; $opened = true; }
				if ( '}' === $part && 0 === --$depth && $opened ) { return $code; }
			}
		}
		throw new \RuntimeException( 'Dependency initializer was not found.' );
	}

	function wp_get_active_and_valid_plugins() { throw new \RuntimeException( 'Do not infer loaded WooCommerce from the site-only active-plugin list.' ); }
	function deactivate_plugins() { throw new \RuntimeException( 'Dependency checks must never deactivate plugins.' ); }
	function get_option() { throw new \RuntimeException( 'Dependency initializer must not need stored plugin state.' ); }
	function get_site_option() { throw new \RuntimeException( 'Dependency initializer must not need stored network state.' ); }
	function update_option() { throw new \RuntimeException( 'Dependency initializer must not change options.' ); }
	function update_site_option() { throw new \RuntimeException( 'Dependency initializer must not change network options.' ); }
	function wp_remote_get() { throw new \RuntimeException( 'Dependency initializer must not make HTTP requests.' ); }
	function wp_remote_post() { throw new \RuntimeException( 'Dependency initializer must not make HTTP requests.' ); }
	function is_multisite() { global $fixture; return $fixture[2] || $fixture[3]; }
	function is_plugin_active_for_network( $plugin ) {
		global $fixture;
		return 'woocommerce/woocommerce.php' === $plugin ? $fixture[2] : $fixture[3];
	}
	function current_user_can( $capability ) { global $fixture; return $capability === $fixture[4]; }
	function esc_html__( $text, $domain = '' ) { return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' ); }
	function add_action( $hook, $callback, $priority = 10, $args = 1 ) { global $hooks; $hooks[ $hook ][] = $callback; }
	function do_action( $hook ) { global $actions; $actions[] = $hook; }

	if ( isset( $argv[1] ) && '--case' === $argv[1] ) {
		$name = $argv[2] ?? '';
		if ( ! isset( $cases[ $name ] ) ) { throw new \RuntimeException( 'Unknown test case.' ); }
		$fixture = $cases[ $name ]; $hooks = array(); $actions = array(); $autoloads = 0;
		if ( $fixture[0] ) { class WooCommerce {} }
		if ( null !== $fixture[1] ) { define( 'WC_VERSION', $fixture[1] ); }
		spl_autoload_register( function () use ( &$autoloads ) { $autoloads++; } );
		$source = file_get_contents( dirname( __DIR__ ) . '/sa-hosted-checkout-for-woocommerce.php' );
		$initializer = false !== strpos( $source, 'function sahcfwc_premium_plugin_init()' ) ? 'sahcfwc_premium_plugin_init' : 'sahcfwc_plugin_init';
		bootstrap_expect( 1 === preg_match( "/add_action\\(\\s*'plugins_loaded',\\s*'" . $initializer . "',\\s*30\\s*\\)/", $source ), 'Dependency initializer must run after plugins have loaded.' );
		eval( bootstrap_function_source( $source, $initializer ) );
		$initializer();
		$ready = $fixture[0] && null !== $fixture[1] && version_compare( $fixture[1], '8.6', '>=' );
		bootstrap_expect( ( $ready ? 1 : 0 ) === \SAHCFWC\Bootstrap\SAHCFWC_App::$calls, 'Wrong application initialization result.' );
		bootstrap_expect( ( $ready ? array( 'sahcfwc_plugin_loaded' ) : array() ) === $actions, 'Loaded event did not match dependency readiness.' );
		bootstrap_expect( 0 === $autoloads, 'Dependency detection must inspect the loaded class without triggering autoload.' );
		foreach ( array( 'admin_notices', 'network_admin_notices' ) as $hook ) {
			bootstrap_expect( ( $ready ? 0 : 1 ) === count( $hooks[ $hook ] ?? array() ), 'Missing or unexpected notice hook: ' . $hook );
			if ( $ready ) { continue; }
			ob_start();
			foreach ( $hooks[ $hook ] as $callback ) { $callback(); }
			$html = ob_get_clean();
			if ( '' === $fixture[4] ) {
				bootstrap_expect( '' === $html, 'Dependency notice leaked to an unauthorized user.' );
			} else {
				bootstrap_expect( false !== strpos( $html, 'notice-error' ) && false !== strpos( $html, 'WooCommerce 8.6 or later' ), 'Missing clear dependency notice.' );
				$action = $fixture[0] && null !== $fixture[1] ? 'Update WooCommerce' : 'Install and activate WooCommerce';
				bootstrap_expect( false !== strpos( $html, $action ), 'Dependency notice lacks an actionable instruction.' );
			}
		}
		echo json_encode( array( 'pass' => true, 'assertions' => $assertions ) );
		exit( 0 );
	}

	$results = array();
	foreach ( array_keys( $cases ) as $name ) {
		$pipes = array();
		$process = proc_open( array( PHP_BINARY, __FILE__, '--case', $name ), array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
		if ( ! is_resource( $process ) ) { throw new \RuntimeException( 'Could not start isolated PHP test case.' ); }
		fclose( $pipes[0] );
		$output = stream_get_contents( $pipes[1] ); fclose( $pipes[1] );
		$error = stream_get_contents( $pipes[2] ); fclose( $pipes[2] );
		$exit_code = proc_close( $process );
		$result = json_decode( $output, true );
		$passed = 0 === $exit_code && '' === $error && is_array( $result ) && true === ( $result['pass'] ?? false );
		$results[ $name ] = $passed ? true : trim( $error . "\n" . $output );
		$assertions += $passed ? $result['assertions'] : 0;
	}
	$pass = ! array_filter( $results, function ( $result ) { return true !== $result; } );
	echo json_encode( array( 'pass' => $pass, 'assertions' => $assertions, 'cases' => $results, 'real_http_requests' => 0, 'database_used' => false, 'real_deactivations' => 0 ), JSON_PRETTY_PRINT ) . PHP_EOL;
	exit( $pass ? 0 : 1 );
}

