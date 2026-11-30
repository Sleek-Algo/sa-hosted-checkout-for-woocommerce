<?php
/** Standalone REST/metabox contract checks. Fake service, no WordPress DB or network. */
namespace SAHCFWC\Classes {
	final class SAHCFWC_Refunds {
		public static $calls = array(); public static $response = array( 'order_id' => 123 ); public static $throws = false;
		private static function result( $method, $args ) { self::$calls[] = array( $method, $args ); if ( self::$throws ) { throw new \RuntimeException( 'PRIVATE exception fixture' ); } return self::$response; }
		public static function view( $id ) { return self::result( 'view', array( $id ) ); }
		public static function reconcile( $id ) { return self::result( 'reconcile', array( $id ) ); }
		public static function request( $id, $uuid, $amount, $note ) { return self::result( 'request', array( $id, $uuid, $amount, $note ) ); }
	}
}
namespace {
if ( defined( 'ABSPATH' ) || 'cli' !== PHP_SAPI ) { throw new \RuntimeException( 'Run directly with PHP CLI, not inside WordPress.' ); }
define( 'SAHCFWC_DIR', dirname( __DIR__ ) ); define( 'SAHCFWC_URL', 'https://store.example/plugin' );
$assertions = 0; $caps = array( 'manage_woocommerce' => true, 'edit_shop_order' => true ); $orders = array(); $routes = array(); $hooks = array(); $boxes = array(); $scripts = array(); $styles = array(); $screen = 'shop_order';
function __( $text, $domain = '' ) { return $text; }
function esc_attr( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function esc_html_e( $text, $domain ) { echo esc_attr( $text ); }
function esc_attr_e( $text, $domain ) { echo esc_attr( $text ); }
function absint( $value ) { return abs( (int) $value ); }
function current_user_can( $cap, $id = 0 ) { global $caps; return ! empty( $caps[ $cap ] ) && ( 'edit_shop_order' !== $cap || 123 === $id ); }
function wp_verify_nonce( $nonce, $action ) { return 'fixture-nonce' === $nonce && 'wp_rest' === $action; }
function wp_create_nonce( $action ) { return 'fixture-nonce'; }
function wc_get_order( $id ) { global $orders; return $orders[ $id ] ?? false; }
function sanitize_textarea_field( $value ) { return trim( strip_tags( $value ) ); }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function add_action( $hook, $callback, $priority = 10, $args = 1 ) { global $hooks; $hooks[] = array( $hook, $callback, $priority, $args ); }
function register_rest_route( $namespace, $route, $args ) { global $routes; $routes[ $namespace . $route ] = $args; }
function wc_get_page_screen_id( $type ) { return 'woocommerce_page_wc-orders'; }
function get_current_screen() { global $screen; return (object) array( 'id' => $screen ); }
function add_meta_box( $id, $title, $callback, $screen, $context, $priority ) { global $boxes; $boxes[] = compact( 'id', 'title', 'callback', 'screen', 'context' ); }
function wp_enqueue_script( $handle, $src, $deps, $version, $footer ) { global $scripts; $scripts[] = compact( 'handle', 'src', 'deps', 'footer' ); }
function wp_enqueue_style( $handle, $src, $deps, $version ) { global $styles; $styles[] = compact( 'handle', 'src' ); }
function wp_set_script_translations( $handle, $domain, $path ) {}
class WC_Order { public $gateway = 'sahcfwc_stripe_checkout'; public $type = 'shop_order'; public $status = 'processing'; public function get_id() { return 123; } public function get_type() { return $this->type; } public function get_payment_method() { return $this->gateway; } public function has_status( $statuses ) { return in_array( $this->status, $statuses, true ); } }
class WP_Post { public $ID = 123; }
class WP_Error { private $data; public function __construct( $code, $message, $data ) { $this->data = $data; } public function get_error_data() { return $this->data; } }
class WP_REST_Request {
	public $id = 123; public $nonce = 'fixture-nonce'; public $body = array();
	public function get_url_params() { return array( 'id' => $this->id ); }
	public function get_header( $name ) { return $this->nonce; }
	public function get_json_params() { return $this->body; }
}
class WP_REST_Response { public $data; public $status; public $headers = array(); public function __construct( $data, $status = 200 ) { $this->data = $data; $this->status = $status; } public function header( $name, $value ) { $this->headers[ $name ] = $value; } }
function expect_refund_admin( $condition, $label ) { global $assertions; $assertions++; if ( ! $condition ) { throw new RuntimeException( $label ); } }
require dirname( __DIR__ ) . '/includes/rest-api/class-sahcfwc-refunds.php';
require dirname( __DIR__ ) . '/includes/classes/class-sahcfwc-refund-admin.php';
use SAHCFWC\Classes\SAHCFWC_Refunds as Service;
use SAHCFWC\Classes\SAHCFWC_Refund_Admin as Admin;
$endpoint = SAHCFWC\RestApi\SAHCFWC_Refunds::get_instance(); $endpoint->register_routes(); Admin::register_hooks();
$request = new WP_REST_Request(); $order = new WC_Order(); $orders[123] = $order;
expect_refund_admin( 2 === count( $routes ), 'Only two order-scoped refund routes are registered.' );
foreach ( $routes as $route ) { foreach ( isset( $route['methods'] ) ? array( $route ) : $route as $handler ) { expect_refund_admin( is_callable( $handler['permission_callback'] ), 'Every handler requires permission check.' ); } }
expect_refund_admin( true === $endpoint->permissions( $request ), 'Permitted shop manager accepted.' );
foreach ( array( 'manage_woocommerce', 'edit_shop_order' ) as $cap ) { $caps[ $cap ] = false; expect_refund_admin( false === $endpoint->permissions( $request ), 'Missing capability denied: ' . $cap ); $caps[ $cap ] = true; }
$request->nonce = ''; expect_refund_admin( false === $endpoint->permissions( $request ), 'Missing nonce denied.' ); $request->nonce = 'bad'; expect_refund_admin( false === $endpoint->permissions( $request ), 'Invalid nonce denied.' ); $request->nonce = 'fixture-nonce';
$request->id = 124; expect_refund_admin( false === $endpoint->permissions( $request ), 'Another order without edit capability denied.' ); $request->id = 123;
$order->gateway = 'other'; expect_refund_admin( false === $endpoint->permissions( $request ), 'Other gateway denied.' ); $order->gateway = 'sahcfwc_stripe_checkout';
$order->type = 'shop_order_refund'; expect_refund_admin( false === $endpoint->permissions( $request ), 'Refund objects denied.' ); $order->type = 'shop_order';
foreach ( array( 'trash', 'auto-draft' ) as $status ) { $order->status = $status; expect_refund_admin( false === $endpoint->permissions( $request ), 'Invalid order status denied.' ); } $order->status = 'processing';
$good = array( 'request_id' => 'ABCDEF00-1234-4567-89AB-ABCDEF012345', 'amount' => '12.34', 'note' => 'Local note' );
$request->body = $good; $result = $endpoint->request( $request );
expect_refund_admin( 200 === $result->status && array( 123, strtolower( $good['request_id'] ), '12.34', 'Local note' ) === Service::$calls[0][1], 'Validated canonical arguments reach service once.' );
expect_refund_admin( 'no-store, private, max-age=0' === $result->headers['Cache-Control'], 'Refund responses are private and not stored.' );
expect_refund_admin( 'no-cache' === $result->headers['Pragma'], 'Legacy cache prevention header.' );
$invalid = array( null, array(), array_merge( $good, array( 'id' => 456 ) ), array_merge( $good, array( 'request_id' => array() ) ), array_merge( $good, array( 'request_id' => 'invalid' ) ), array_merge( $good, array( 'amount' => 12.34 ) ), array_merge( $good, array( 'note' => null ) ), array_merge( $good, array( 'note' => array() ) ), array_merge( $good, array( 'note' => str_repeat( 'a', 501 ) ) ), array_merge( $good, array( 'note' => '<script>bad()</script>' ) ) );
foreach ( array( '0', '0.000', '-1', '1,00', '1e2', ' 1', '1.2345', '01.00', '1000000000000.00' ) as $amount ) { $invalid[] = array_merge( $good, array( 'amount' => $amount ) ); }
foreach ( $invalid as $body ) { $request->body = $body; $count = count( Service::$calls ); $result = $endpoint->request( $request ); expect_refund_admin( 400 === $result->status && false === $result->data['data']['request_started'], 'Invalid request safely marked not started.' ); expect_refund_admin( $count === count( Service::$calls ), 'Invalid body never reaches refund service.' ); }
$request->body = $good; Service::$response = new WP_Error( 'private_code', 'PRIVATE API failure', array( 'status' => 409 ) ); $result = $endpoint->request( $request );
expect_refund_admin( 409 === $result->status && ! isset( $result->data['data']['request_started'] ), 'Ambiguous service error does not clear saved request.' );
expect_refund_admin( false === strpos( json_encode( $result->data ), 'PRIVATE' ), 'Raw service error is masked.' );
Service::$response = new WP_Error( 'private_code', 'PRIVATE', array( 'status' => 400, 'request_started' => false ) ); $result = $endpoint->request( $request ); expect_refund_admin( false === $result->data['data']['request_started'], 'Explicit non-started service marker preserved.' );
Service::$throws = true; $result = $endpoint->request( $request ); expect_refund_admin( 503 === $result->status && false === strpos( json_encode( $result->data ), 'PRIVATE' ) && ! isset( $result->data['data']['request_started'] ), 'Unexpected exception masked without claiming safe retry.' ); Service::$throws = false;
Service::$response = array( 'order_id' => 123 ); Service::$calls = array(); $request->body = array( 'id' => 456 ); $endpoint->view( $request ); $endpoint->reconcile( $request );
expect_refund_admin( array( array( 'view', array( 123 ) ), array( 'reconcile', array( 123 ) ) ) === Service::$calls, 'GET and reconciliation stay bound to route order ID and never call request.' );
Admin::add_meta_box( 'shop_order', new WP_Post() ); Admin::add_meta_box( 'woocommerce_page_wc-orders', $order ); expect_refund_admin( 2 === count( $boxes ), 'CPT and HPOS order screens receive metabox.' );
Admin::add_meta_box( 'post', new WP_Post() ); $order->gateway = 'other'; Admin::add_meta_box( 'shop_order', new WP_Post() ); expect_refund_admin( 2 === count( $boxes ), 'No metabox on other screens or payment methods.' ); $order->gateway = 'sahcfwc_stripe_checkout';
$caps['edit_shop_order'] = false; Admin::add_meta_box( 'shop_order', new WP_Post() ); expect_refund_admin( 2 === count( $boxes ), 'No metabox without per-order capability.' ); $caps['edit_shop_order'] = true;
ob_start(); Admin::render( $order ); $html = ob_get_clean(); expect_refund_admin( false === strpos( $html, '<form' ), 'No nested form inside WooCommerce order editor.' ); expect_refund_admin( false !== strpos( $html, 'product, fee, shipping or tax lines' ), 'Amount-only scope is explicit.' );
expect_refund_admin( false !== strpos( $html, 'role="status"' ) && false !== strpos( $html, 'role="alert"' ) && false !== strpos( $html, '<label for=' ), 'Screen-reader status/error and field labels provided.' );
expect_refund_admin( false !== strpos( $scripts[0]['src'], '/assets/refunds/refunds.js' ) && in_array( 'wp-api-fetch', $scripts[0]['deps'], true ), 'Canonical native assets outside cleaned Webpack directory.' );
expect_refund_admin( false === strpos( $html, 'sk_' ) && false === strpos( $html, 'pi_' ) && false === strpos( $html, 'customer@example' ), 'No Stripe identifiers or credentials in markup.' );
$scripts = array(); $_GET = array( 'post' => 123 ); $screen = 'shop_order'; Admin::enqueue(); $_GET = array( 'id' => 123 ); $screen = 'woocommerce_page_wc-orders'; Admin::enqueue(); expect_refund_admin( 2 === count( $scripts ), 'Assets enqueued on CPT and HPOS edit pages.' );
echo json_encode( array( 'result' => 'pass', 'assertions' => $assertions, 'network' => 'none', 'database' => 'none' ) ) . PHP_EOL;
}
