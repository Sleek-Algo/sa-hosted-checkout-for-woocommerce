<?php
/**
 * Offline Blocks contract tests: real plugin gateway, presentation, Managed guard.
 * Woo/WordPress boundaries are in-memory stubs. No DB, HTTP, email or payment.
 * Run directly with PHP CLI; independent QA also exercises the real Woo registry.
 */
namespace Automattic\WooCommerce\Blocks\Payments\Integrations {
	abstract class AbstractPaymentMethodType {
		protected $name = ''; protected $settings = array();
		public function get_name() { return $this->name; }
		protected function get_setting( $name, $default = '' ) { return $this->settings[$name] ?? $default; }
		public function get_payment_method_script_handles_for_admin() { return $this->get_payment_method_script_handles(); }
	}
}
namespace SAHCFWC\Classes {
	/** Simulates only the optional routing decision, not the experiments engine. */
	final class SAHCFWC_Checkout_Experiments {
		public static $native = false;
		public static function native_control() { return self::$native; }
	}
}
namespace {
	if ( 'cli' !== PHP_SAPI || defined( 'ABSPATH' ) ) { throw new \RuntimeException( 'Isolated PHP CLI only.' ); }
	define( 'SAHCFWC_DIR', dirname( __DIR__ ) . '/' );
	define( 'SAHCFWC_URL', 'https://store.example/wp-content/plugins/fixture' );
	define( 'SAHCFWC_VERSION', 'blocks-fixture' );
	$options = array(); $hooks = array(); $scripts = array(); $products = array();
	$admin = false; $parent_available = true; $network = 0; $writes = 0; $gateway_reads = 0; $cart_reads = 0;
	$assertions = 0; $cases = array();
	function __( $text, $domain = '' ) { return $text; }
	function esc_html__( $text, $domain = '' ) { return $text; }
	function sanitize_text_field( $value ) { return is_scalar( $value ) ? trim( (string) $value ) : ''; }
	function wp_strip_all_tags( $value ) { return strip_tags( $value ); }
	function is_admin() { return $GLOBALS['admin']; }
	function get_option( $key, $default = false ) { return $GLOBALS['options'][$key] ?? $default; }
	function update_option() { ++$GLOBALS['writes']; throw new \RuntimeException( 'Unexpected write.' ); }
	function add_option() { ++$GLOBALS['writes']; throw new \RuntimeException( 'Unexpected write.' ); }
	function delete_option() { ++$GLOBALS['writes']; throw new \RuntimeException( 'Unexpected write.' ); }
	function wp_remote_request() { ++$GLOBALS['network']; throw new \RuntimeException( 'Unexpected HTTP.' ); }
	function wp_mail() { throw new \RuntimeException( 'Unexpected email.' ); }
	function add_action( $name, $callback, $priority = 10, $count = 1 ) { $GLOBALS['hooks'][$name][] = $callback; }
	function add_filter( $name, $callback, $priority = 10, $count = 1 ) { add_action( $name, $callback, $priority, $count ); }
	function apply_filters( $name, $value ) { return $value; }
	function wp_get_current_user() { return (object) array( 'ID' => 0, 'roles' => array() ); }
	function current_user_can( $capability ) { return false; }
	function wp_register_script( $handle, $src, $deps, $version, $footer ) { $GLOBALS['scripts'][$handle] = compact( 'src', 'deps', 'version', 'footer' ); }
	function absint( $value ) { return abs( (int) $value ); }
	function home_url( $path = '' ) { return 'https://store.example/' . ltrim( $path, '/' ); }
	function get_permalink( $id ) { return home_url( 'page/' . $id ); }
	function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
	function sahcfwc_fs() { return new class { public function is__premium_only() { return false; } }; }
	function get_post( $id ) { return 10 === $id ? (object) array( 'post_type' => 'page', 'post_status' => 'publish', 'post_password' => '', 'post_content' => '[sahcfwc_checkout]' ) : null; }
	function has_shortcode( $content, $tag ) { return false !== strpos( $content, '[' . $tag . ']' ); }
	function wc_get_page_id( $name ) { return array( 'cart' => 1, 'checkout' => 2, 'myaccount' => 3 )[$name]; }
	function wc_get_product( $id ) { return $GLOBALS['products'][$id] ?? false; }
	function wc_get_order( $id ) { return false; }
	function is_wp_error( $value ) { return $value instanceof WP_Error; }
	function WC() { return $GLOBALS['wc']; }
	class WP_Error { public function __construct( $code, $message, $data = array() ) {} }
	class WC_Payment_Gateway {
		public $id; public $icon; public $method_title; public $method_description; public $has_fields;
		public $title; public $description; public $settings = array(); public $form_fields = array(); public $enabled = 'yes';
		public function init_settings() { $this->settings = get_option( 'woocommerce_' . $this->id . '_settings', array() ); }
		public function get_option( $name, $default = '' ) { return $this->settings[$name] ?? $this->form_fields[$name]['default'] ?? $default; }
		public function is_available() { return $GLOBALS['parent_available'] && 'yes' === $this->enabled; }
	}
	class WC_Cart {
		public $rows = array( 'item' => array( 'product_id' => 1, 'variation_id' => 0, 'quantity' => 1 ) );
		public $payable = true; public $fees = array(); public $shipping = '0';
		public function is_empty() { ++$GLOBALS['cart_reads']; return ! $this->rows; }
		public function needs_payment() { return $this->payable; }
		public function get_cart() { return $this->rows; }
		public function get_fees() { return $this->fees; }
		public function get_shipping_total() { return $this->shipping; }
		public function get_shipping_tax() { return '0'; }
	}
	class WC_Product {
		public $id; public $virtual = true; public $type = 'simple';
		public $meta = array( '_sahcfwc_mp_mode' => 'enabled', '_sahcfwc_mp_tax_code' => 'txcd_10202003', '_sahcfwc_mp_eligibility_attested' => 'yes' );
		public function __construct( $id ) { $this->id = $id; }
		public function get_id() { return $this->id; }
		public function get_type() { return $this->type; }
		public function get_virtual( $context = 'view' ) { return $this->virtual; }
		public function meta_exists( $key ) { return array_key_exists( $key, $this->meta ); }
		public function get_meta( $key, $single = true, $context = 'view' ) { return $this->meta[$key] ?? ''; }
	}
	class Blocks_Woo {
		public $cart; public $session = null; public $gateways = array();
		public function payment_gateways() { ++$GLOBALS['gateway_reads']; return new Blocks_Gateways( $this->gateways ); }
	}
	class Blocks_Gateways {
		private $gateways;
		public function __construct( $gateways ) { $this->gateways = $gateways; }
		public function payment_gateways() { return $this->gateways; }
	}
	class Blocks_Registry {
		public $items = array();
		public function is_registered( $id ) { return isset( $this->items[$id] ); }
		public function register( $type ) { $this->items[$type->get_name()] = $type; $type->initialize(); }
	}
	require SAHCFWC_DIR . 'vendor/autoload.php';
	require SAHCFWC_DIR . 'includes/classes/class-sahcfwc-checkout-experience.php';
	require SAHCFWC_DIR . 'includes/classes/class-sahcfwc-blocks-payment-method.php';
	use SAHCFWC\Classes\SAHCFWC_Blocks_Payment_Method as Blocks;
	use SAHCFWC\Classes\SAHCFWC_Payment_Gateway as Gateway;
	use SAHCFWC\Classes\SAHCFWC_Checkout_Experiments as Experiments;
	class Blocks_HTTP implements \SAHCFWC\Libraries\Stripe\HttpClient\ClientInterface {
		public function request( $method, $url, $headers, $params, $has_file, $api_mode = 'v1', $max_network_retries = null ) {
			++$GLOBALS['network']; throw new \RuntimeException( 'Unexpected Stripe HTTP.' );
		}
	}
	\SAHCFWC\Libraries\Stripe\ApiRequestor::setHttpClient( new Blocks_HTTP() );
	function blocks_key( $kind = 'sk', $mode = 'test' ) { return implode( '_', array( $kind, $mode, 'BlocksFixtureOnly' ) ); }
	function blocks_reset() {
		$GLOBALS['options'] = array(
			'woocommerce_sahcfwc_stripe_checkout_settings' => array( 'enabled' => 'yes', 'title' => 'Fixture Stripe' ),
			'sahcfwc_stripe_checkout_status' => 'yes', 'sahcfwc_stripe_checkout_type' => 'hosted',
			'sahcfwc_stripe_integration_mode' => 'test-mode', 'sahcfwc_api_key_type' => 'standard',
			'sahcfwc_stripe_test_secret_key' => blocks_key(), 'sahcfwc_restricted_test_key' => blocks_key( 'rk' ),
			'sahcfwc_stripe_live_secret_key' => blocks_key( 'sk', 'live' ), 'sahcfwc_stripe_live_public_key' => blocks_key( 'pk', 'live' ),
			'sahcfwc_stripe_test_public_key' => blocks_key( 'pk' ), 'sahcfwc_stripe_auto_embedded_page_id' => 10,
			'sahcfwc_managed_payments_enabled' => 'no', 'sahcfwc_managed_payments_merchant_attested' => 'yes',
			'sahcfwc_managed_payments_mixed_policy' => 'block', 'sahcfwc_managed_payments_standard_fallback_opt_in' => 'no',
		);
		$GLOBALS['admin'] = false; $GLOBALS['parent_available'] = true;
		$GLOBALS['gateway_reads'] = 0; $GLOBALS['cart_reads'] = 0;
		Experiments::$native = false;
		$GLOBALS['products'] = array( 1 => new WC_Product( 1 ), 2 => new WC_Product( 2 ) );
		$GLOBALS['wc'] = new Blocks_Woo(); $GLOBALS['wc']->cart = new WC_Cart();
	}
	function blocks_instance() {
		$GLOBALS['wc']->gateways = array( 'sahcfwc_stripe_checkout' => new Gateway() );
		$method = new Blocks(); $method->initialize(); return $method;
	}
	function blocks_assert( $condition, $message ) {
		++$GLOBALS['assertions']; if ( ! $condition ) { throw new \RuntimeException( $message ); }
	}
	function blocks_case( $name, $run ) {
		blocks_reset(); $run(); $GLOBALS['cases'][] = $name;
		blocks_assert( 0 === $GLOBALS['network'] && 0 === $GLOBALS['writes'], 'Network or mutation attempted.' );
	}
	blocks_case( 'registration_hook_and_exact_id_without_provider_calls', function () {
		$app = new \SAHCFWC\Bootstrap\SAHCFWC_App();
		blocks_assert( isset( $GLOBALS['hooks']['woocommerce_blocks_payment_method_type_registration'] ), 'Missing Blocks registration hook.' );
		$registry = new Blocks_Registry();
		$app->sahcfwc_register_blocks_payment_method( $registry );
		$app->sahcfwc_register_blocks_payment_method( $registry );
		blocks_assert( 1 === count( $registry->items ), 'Registration is not idempotent.' );
		blocks_assert( isset( $registry->items['sahcfwc_stripe_checkout'] ), 'Gateway ID differs.' );
		blocks_assert( 0 === $GLOBALS['gateway_reads'] && 0 === $GLOBALS['cart_reads'], 'Registration inspected customer context.' );
	} );
	blocks_case( 'editor_identity_scripts_and_explanation_without_cart', function () {
		$method = blocks_instance(); $GLOBALS['admin'] = true;
		$data = $method->get_payment_method_data();
		blocks_assert( $method->is_active() && false === $data['available'], 'Editor readiness differs from registered identity.' );
		blocks_assert( false !== strpos( $data['editorDescription'], 'do not complete two checkout forms' ), 'Editor lacks truthful replacement explanation.' );
		blocks_assert( 0 === $GLOBALS['gateway_reads'] && 0 === $GLOBALS['cart_reads'], 'Editor inspected customer context.' );
		$handles = $method->get_payment_method_script_handles_for_admin();
		blocks_assert( array( 'sahcfwc-blocks-payment-method' ) === $handles, 'Editor script missing.' );
		blocks_assert( array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities' ) === $GLOBALS['scripts'][$handles[0]]['deps'], 'Script dependencies wrong.' );
		blocks_assert( array( 'products' ) === $data['supports'], 'Unsupported capabilities advertised.' );
		blocks_assert( false === strpos( json_encode( $data ), 'BlocksFixtureOnly' ), 'Credential leaked in block data.' );
	} );
	foreach ( array( 'hosted', 'embedded_page', 'embedded_popup' ) as $mode ) {
		foreach ( array( false, true ) as $managed ) {
			blocks_case( $mode . ( $managed ? '_managed' : '_standard' ), function () use ( $mode, $managed ) {
				$GLOBALS['options']['sahcfwc_stripe_checkout_type'] = $mode;
				$GLOBALS['options']['sahcfwc_managed_payments_enabled'] = $managed ? 'yes' : 'no';
				blocks_assert( true === blocks_instance()->get_payment_method_data()['available'], 'Valid fallback unavailable.' );
			} );
		}
	}
	foreach ( array(
		'main_off' => function () { $GLOBALS['options']['sahcfwc_stripe_checkout_status'] = 'no'; },
		'gateway_off' => function () { $GLOBALS['options']['woocommerce_sahcfwc_stripe_checkout_settings']['enabled'] = 'no'; },
		'gateway_missing' => function () { unset( $GLOBALS['options']['woocommerce_sahcfwc_stripe_checkout_settings'] ); },
		'key_missing' => function () { $GLOBALS['options']['sahcfwc_stripe_test_secret_key'] = ''; },
		'key_wrong_mode' => function () { $GLOBALS['options']['sahcfwc_stripe_test_secret_key'] = blocks_key( 'sk', 'live' ); },
		'empty_cart' => function () { WC()->cart->rows = array(); },
		'zero_total' => function () { WC()->cart->payable = false; },
		'no_cart' => function () { WC()->cart = null; },
		'parent_unavailable' => function () { $GLOBALS['parent_available'] = false; },
		'native_comparison' => function () { Experiments::$native = true; },
		'embedded_key_missing' => function () { $GLOBALS['options']['sahcfwc_stripe_checkout_type'] = 'embedded_page'; $GLOBALS['options']['sahcfwc_stripe_test_public_key'] = ''; },
		'embedded_page_missing' => function () { $GLOBALS['options']['sahcfwc_stripe_checkout_type'] = 'embedded_popup'; $GLOBALS['options']['sahcfwc_stripe_auto_embedded_page_id'] = 0; },
		'managed_unattested' => function () { $GLOBALS['options']['sahcfwc_managed_payments_enabled'] = 'yes'; $GLOBALS['options']['sahcfwc_managed_payments_merchant_attested'] = 'no'; },
		'managed_physical' => function () { $GLOBALS['options']['sahcfwc_managed_payments_enabled'] = 'yes'; $GLOBALS['products'][1]->virtual = false; },
		'managed_mixed_block' => function () { $GLOBALS['options']['sahcfwc_managed_payments_enabled'] = 'yes'; $GLOBALS['products'][2]->virtual = false; WC()->cart->rows['physical'] = array( 'product_id' => 2, 'variation_id' => 0, 'quantity' => 1 ); },
		'managed_fee' => function () { $GLOBALS['options']['sahcfwc_managed_payments_enabled'] = 'yes'; WC()->cart->fees[] = (object) array(); },
		'managed_shipping' => function () { $GLOBALS['options']['sahcfwc_managed_payments_enabled'] = 'yes'; WC()->cart->shipping = '5'; },
		'managed_invalid_setting' => function () { $GLOBALS['options']['sahcfwc_managed_payments_enabled'] = 'malformed'; },
	) as $name => $configure ) {
		blocks_case( $name, function () use ( $configure ) {
			$configure(); blocks_assert( false === blocks_instance()->get_payment_method_data()['available'], 'Unsafe fallback advertised.' );
		} );
	}
	blocks_case( 'managed_explicit_whole_cart_standard_fallback', function () {
		$GLOBALS['options']['sahcfwc_managed_payments_enabled'] = 'yes';
		$GLOBALS['options']['sahcfwc_managed_payments_mixed_policy'] = 'standard';
		$GLOBALS['options']['sahcfwc_managed_payments_standard_fallback_opt_in'] = 'yes';
		$GLOBALS['products'][1]->virtual = false;
		blocks_assert( true === blocks_instance()->get_payment_method_data()['available'], 'Explicit standard fallback rejected.' );
	} );
	blocks_case( 'registered_but_disabled', function () {
		$GLOBALS['options']['woocommerce_sahcfwc_stripe_checkout_settings']['enabled'] = 'no';
		$registry = new Blocks_Registry(); ( new \SAHCFWC\Bootstrap\SAHCFWC_App() )->sahcfwc_register_blocks_payment_method( $registry );
		blocks_assert( isset( $registry->items['sahcfwc_stripe_checkout'] ), 'Disabled registration omitted from compatibility registry.' );
		blocks_assert( ! $registry->items['sahcfwc_stripe_checkout']->is_active(), 'Disabled method activated.' );
	} );
	echo json_encode( array( 'passed' => count( $cases ), 'assertions' => $assertions, 'http_attempts' => $network, 'writes' => $writes, 'cases' => $cases ), JSON_PRETTY_PRINT ) . PHP_EOL;
}
