<?php
/**
 * Isolated dashboard webhook URL regression using real WordPress URL functions.
 * Run: php tests/webhook-url-regression.php [path-to-wordpress]
 * Defaults to the workspace's .local-sites/free copy. Never bootstraps WordPress,
 * its database, Freemius, or a provider connection.
 */
namespace SAHCFWC\RestApi {
	class SAHCFWC_License_Manager {
		public static function get_license_status() {
			return array( 'license_active' => false, 'license_expired' => false, 'can_use_premium_code' => false );
		}
	}
}
namespace {
	if ( defined( 'ABSPATH' ) || 'cli' !== PHP_SAPI ) {
		throw new \RuntimeException( 'Run this isolated test directly with PHP CLI, not inside WordPress.' );
	}
	$plugin_root = dirname( __DIR__ );
	$wordpress_root = $argv[1] ?? dirname( $plugin_root ) . '/.local-sites/free';
	$assertions = 0; $results = array(); $localized = array(); $core_calls = array();
	$fixture = array(); $premium_bundle = false;
	$route = 'sahcfwc/v1/webhooks/stripe-listener';

	/** Load selected actual core functions without executing WordPress startup. */
	function webhook_load_core_functions( $path, $names ) {
		if ( ! is_file( $path ) ) { throw new \RuntimeException( 'Provide an installed WordPress directory as the first test argument.' ); }
		$tokens = token_get_all( file_get_contents( $path ) );
		$found = array();
		foreach ( $tokens as $index => $token ) {
			if ( ! is_array( $token ) || T_FUNCTION !== $token[0] ) { continue; }
			$next = $index + 1;
			while ( isset( $tokens[ $next ] ) && is_array( $tokens[ $next ] ) && T_WHITESPACE === $tokens[ $next ][0] ) { $next++; }
			if ( ! isset( $tokens[ $next ] ) || ! is_array( $tokens[ $next ] ) || T_STRING !== $tokens[ $next ][0] ) { continue; }
			$name = $tokens[ $next ][1];
			if ( ! in_array( $name, $names, true ) ) { continue; }
			$code = ''; $depth = 0; $opened = false;
			for ( $position = $index; $position < count( $tokens ); $position++ ) {
				$part = $tokens[ $position ];
				$code .= is_array( $part ) ? $part[1] : $part;
				if ( '{' === $part ) { $depth++; $opened = true; }
				if ( '}' === $part && $opened ) {
					$depth--;
					if ( 0 === $depth ) { break; }
				}
			}
			if ( ! $opened || 0 !== $depth ) { throw new \RuntimeException( 'Unable to extract core function: ' . $name ); }
			if ( ! function_exists( $name ) ) { eval( $code ); }
			$found[] = $name;
		}
		if ( array_diff( $names, $found ) ) { throw new \RuntimeException( 'A required WordPress core URL function is missing.' ); }
	}

	// These are the actual installed WordPress implementations, including query
	// encoding. Only environment access, script output and licensing are stubbed.
	webhook_load_core_functions( $wordpress_root . '/wp-includes/compat.php', array( 'str_contains', 'str_starts_with', 'str_ends_with' ) );
	webhook_load_core_functions( $wordpress_root . '/wp-includes/formatting.php', array( 'trailingslashit', 'untrailingslashit', 'map_deep', 'wp_parse_str', 'urlencode_deep' ) );
	webhook_load_core_functions( $wordpress_root . '/wp-includes/functions.php', array( 'add_query_arg', 'build_query', '_http_build_query' ) );
	webhook_load_core_functions( $wordpress_root . '/wp-includes/link-template.php', array( 'set_url_scheme' ) );
	webhook_load_core_functions( $wordpress_root . '/wp-includes/rest-api.php', array( 'rest_get_url_prefix', 'get_rest_url', 'rest_url' ) );

	function __( $text, $domain = '' ) { return $text; }
	function add_action() {}
	function get_option( $name, $default = false ) {
		global $fixture;
		return 'permalink_structure' === $name ? $fixture['permalinks'] : $default;
	}
	function get_blog_option( $blog_id, $name, $default = false ) {
		global $fixture, $core_calls;
		$core_calls[] = array( 'get_blog_option', $blog_id );
		return 'permalink_structure' === $name ? $fixture['permalinks'] : $default;
	}
	function get_home_url( $blog_id = null, $path = '', $scheme = null ) {
		global $fixture, $core_calls;
		$core_calls[] = array( 'get_home_url', $blog_id );
		return rtrim( $fixture['home'], '/' ) . ( '' === $path ? '' : '/' . ltrim( $path, '/' ) );
	}
	function get_site_url( $blog_id = null, $path = '', $scheme = null ) {
		global $fixture;
		return rtrim( $fixture['site'], '/' ) . ( '' === $path ? '' : '/' . ltrim( $path, '/' ) );
	}
	function is_multisite() { global $fixture; return $fixture['multisite']; }
	function is_ssl() { global $fixture; return $fixture['ssl']; }
	function is_admin() { return true; }
	function force_ssl_admin() { global $fixture; return $fixture['force_admin_ssl']; }
	function apply_filters( $name, $value, ...$args ) {
		global $fixture;
		if ( 'rest_url_prefix' === $name ) { return $fixture['prefix']; }
		if ( 'rest_url' === $name && $fixture['filter_url'] ) { return $fixture['filter_url']; }
		return $value;
	}
	function get_user_locale() { return 'en_US'; }
	function is_rtl() { return false; }
	function wp_register_script() {}
	function wp_enqueue_script() {}
	function wp_enqueue_style() {}
	function wp_set_script_translations() {}
	function wp_localize_script( $handle, $name, $data ) {
		global $localized;
		$localized[ $name ] = $data;
	}
	function update_option() { throw new \RuntimeException( 'Dashboard URL generation must not write options.' ); }
	function wp_remote_request() { throw new \RuntimeException( 'Dashboard URL generation must not make HTTP requests.' ); }
	function wp_remote_get() { throw new \RuntimeException( 'Dashboard URL generation must not make HTTP requests.' ); }
	function wp_remote_post() { throw new \RuntimeException( 'Dashboard URL generation must not make HTTP requests.' ); }
	function sahcfwc_fs() {
		return new class {
			public function is__premium_only() { global $premium_bundle; return $premium_bundle; }
		};
	}
	$wp_rewrite = new class {
		public $index = 'index.php';
		public function using_index_permalinks() { global $fixture; return $fixture['index']; }
	};
	define( 'SAHCFWC_VERSION', 'webhook-url-fixture' );
	define( 'SAHCFWC_PATH', $plugin_root );
	define( 'SAHCFWC_DIR', $plugin_root . '/' );
	define( 'SAHCFWC_URL_ASSETS_BACKEND', 'https://store.example/plugin/assets/backend' );
	define( 'SAHCFWC_PATH_ASSEST_BACKEND_PREMIUM_APP', $plugin_root . '/assets/backend/premium-app' );
	define( 'SAHCFWC_PATH_ASSEST_BACKEND_FREE_APP', $plugin_root . '/assets/backend/free-app' );
	define( 'SAHCFWC_URL_ASSETS_BACKEND_PREMIUM_APP', SAHCFWC_URL_ASSETS_BACKEND . '/premium-app' );
	define( 'SAHCFWC_URL_ASSETS_BACKEND_FREE_APP', SAHCFWC_URL_ASSETS_BACKEND . '/free-app' );
	require $plugin_root . '/vendor/autoload.php';
	$dashboard = new \SAHCFWC\Pages\SAHCFWC_Dashboard();
	$is_premium_repo = is_file( SAHCFWC_PATH_ASSEST_BACKEND_PREMIUM_APP . '/sahcfwc-premium-app.asset.php' );

	function webhook_expect( $condition, $message ) {
		global $assertions; $assertions++;
		if ( ! $condition ) { throw new \RuntimeException( $message ); }
	}
	$defaults = array(
		'home' => 'https://store.example', 'site' => 'https://store.example',
		'permalinks' => '/%postname%/', 'multisite' => false, 'index' => false,
		'prefix' => 'wp-json', 'ssl' => false, 'force_admin_ssl' => false, 'filter_url' => '',
	);
	$cases = array(
		'pretty_root' => array( array(), 'https://store.example/wp-json/' . $route ),
		'plain_root' => array( array( 'permalinks' => '' ), 'https://store.example/index.php?rest_route=/' . $route ),
		'index_root' => array( array( 'permalinks' => '/index.php/%postname%/', 'index' => true ), 'https://store.example/index.php/wp-json/' . $route ),
		'pretty_subdirectory' => array( array( 'home' => 'https://store.example/shop/', 'site' => 'https://store.example/shop/' ), 'https://store.example/shop/wp-json/' . $route ),
		'plain_subdirectory' => array( array( 'home' => 'https://store.example/shop/', 'site' => 'https://store.example/shop/', 'permalinks' => '' ), 'https://store.example/shop/index.php?rest_route=/' . $route ),
		'index_subdirectory' => array( array( 'home' => 'https://store.example/shop/', 'site' => 'https://store.example/shop/', 'permalinks' => '/index.php/%postname%/', 'index' => true ), 'https://store.example/shop/index.php/wp-json/' . $route ),
		'pretty_separate_wordpress_install' => array( array( 'site' => 'https://store.example/wordpress/' ), 'https://store.example/wp-json/' . $route ),
		'plain_separate_wordpress_install' => array( array( 'site' => 'https://store.example/wordpress/', 'permalinks' => '' ), 'https://store.example/index.php?rest_route=/' . $route ),
		'custom_rest_prefix' => array( array( 'prefix' => 'store-api' ), 'https://store.example/store-api/' . $route ),
		'custom_prefix_with_index' => array( array( 'prefix' => 'store-api', 'index' => true, 'permalinks' => '/index.php/%postname%/' ), 'https://store.example/index.php/store-api/' . $route ),
		'plain_ignores_pretty_rest_prefix' => array( array( 'prefix' => 'store-api', 'permalinks' => '' ), 'https://store.example/index.php?rest_route=/' . $route ),
		'multisite_main_site' => array( array( 'multisite' => true ), 'https://store.example/wp-json/' . $route ),
		'multisite_subsite_plain' => array( array( 'multisite' => true, 'home' => 'https://network.example/shop-two', 'site' => 'https://network.example/shop-two', 'permalinks' => '' ), 'https://network.example/shop-two/index.php?rest_route=/' . $route ),
		'multisite_mapped_domain' => array( array( 'multisite' => true, 'home' => 'https://shop-three.example', 'site' => 'https://network.example/shop-three' ), 'https://shop-three.example/wp-json/' . $route ),
		'rest_url_filter_preserved' => array( array( 'filter_url' => 'https://api.store.example/custom/' . $route ), 'https://api.store.example/custom/' . $route ),
		'https_current_host_upgrade' => array( array( 'home' => 'http://store.example', 'site' => 'http://store.example', 'ssl' => true ), 'https://store.example/wp-json/' . $route ),
		'https_admin_upgrade' => array( array( 'home' => 'http://store.example', 'site' => 'http://store.example', 'force_admin_ssl' => true, 'permalinks' => '' ), 'https://store.example/index.php?rest_route=/' . $route ),
	);
	foreach ( $cases as $name => $case ) {
		foreach ( $is_premium_repo ? array( false, true ) : array( false ) as $premium_bundle ) {
			$fixture = array_merge( $defaults, $case[0] ); $localized = array(); $core_calls = array();
			$_SERVER['SERVER_NAME'] = 'store.example';
			$case_name = $name . ( $is_premium_repo ? ( $premium_bundle ? '_premium_bundle' : '_free_bundle' ) : '' );
			try {
				$dashboard->sahcfwc_dashboard_scripts( 'woocommerce_page_sahcfwc-dashboard' );
				webhook_expect( isset( $localized['sahcfwc_customizations_localized_objects']['webhook_URL'] ), 'Dashboard did not localize its webhook URL.' );
				$url = $localized['sahcfwc_customizations_localized_objects']['webhook_URL'];
				webhook_expect( $case[1] === $url, 'Wrong webhook URL: ' . $url );
				webhook_expect( rest_url( $route ) === $url, 'Dashboard bypassed the WordPress REST URL.' );
				if ( '' === $fixture['permalinks'] && ! $fixture['filter_url'] ) {
					parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $query );
					webhook_expect( '/' . $route === ( $query['rest_route'] ?? null ), 'Plain endpoint lost its REST route query value.' );
				}
				if ( $fixture['multisite'] ) {
					webhook_expect( in_array( array( 'get_blog_option', null ), $core_calls, true ), 'URL lookup did not use the current multisite context.' );
				}
				$results[ $case_name ] = true;
			} catch ( \Throwable $error ) { $results[ $case_name ] = $error->getMessage(); }
		}
	}
	$localized = array();
	$dashboard->sahcfwc_dashboard_scripts( 'unrelated_admin_page' );
	webhook_expect( array() === $localized, 'Webhook config was exposed on an unrelated admin screen.' );
	$passed = ! array_filter( $results, function ( $result ) { return true !== $result; } );
	echo json_encode( array(
		'pass' => $passed, 'assertions' => $assertions, 'cases' => $results,
		'actual_wordpress_url_functions' => true, 'database_used' => false,
		'real_http_requests' => 0, 'freemius_used' => false,
	), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . PHP_EOL;
	exit( $passed ? 0 : 1 );
}

