<?php
/** Native cart -> nonce-protected AJAX controller -> saved order -> offline SDK transport. */
use SAHCFWC\Classes\SAHCFWC_Checkout_Button_Url_Ajax as MC_Controller;
use SAHCFWC\Classes\SAHCFWC_Payment_Completion as MC_Completion;
use SAHCFWC\Libraries\Stripe\ApiRequestor as MC_Api;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! class_exists( 'SAHCFWC_MP_Offline_Transport' )
	|| ! defined( 'WP_HTTP_BLOCK_EXTERNAL' ) || ! WP_HTTP_BLOCK_EXTERNAL || function_exists( 'sahcfwc_fs' )
	|| 'http://127.0.0.1:8888' !== rtrim( home_url(), '/' )
	|| 'sa-hosted-checkout-for-woocommerce' !== basename( rtrim( realpath( SAHCFWC_DIR ), '/\\' ) ) ) {
	throw new RuntimeException( 'Requires guarded offline local free WordPress.' );
}
require_once SAHCFWC_DIR . '/includes/classes/class-sahcfwc-checkout-button-url-ajax.php';
require_once SAHCFWC_DIR . '/includes/classes/class-sahcfwc-payment-completion.php';
define( 'SAHCFWC_MP_RUNTIME_TEST', true );
require_once __DIR__ . '/managed-payments-runtime-fixtures.php';

class MC_Memory_Session extends WC_Session {
	public function __construct() { $this->_customer_id = 'mp-native-cart-offline'; }
	public function save_data( $old_key = 0 ) {} public function has_session() { return true; }
	public function set_customer_session_cookie( $set ) {} public function get_session_cookie() { return false; }
	public function destroy_session() { $this->_data = array(); }
}
class MC_Ajax_Stop extends RuntimeException {}

global $wpdb, $mc_options, $mc_base, $mc_http, $mc_results, $mc_assertions, $mc_fee, $mc_shipping, $mc_tax_id;
$mc_results = array(); $mc_assertions = 0; $mc_transaction = false; $mc_warnings = array(); $mc_filters = array();
foreach ( $GLOBALS['wp_filter'] as $hook => $value ) { $mc_filters[$hook] = is_object( $value ) ? clone $value : $value; }
$mc_original = array( 'cart' => WC()->cart, 'session' => WC()->session, 'customer' => WC()->customer, 'user' => get_current_user_id(),
	'post' => $_POST, 'get' => $_GET, 'request' => $_REQUEST, 'server' => $_SERVER );
$mc_bootstrap_attempts = SAHCFWC_MP_Offline_Transport::$attempts;
$mc_storage_requested = getenv( 'SAHCFWC_TEST_STORAGE' );
if ( in_array( $mc_storage_requested, array( 'cpt', 'hpos' ), true ) ) {
	add_filter( 'pre_option_woocommerce_custom_orders_table_enabled', function () use ( $mc_storage_requested ) { return 'hpos' === $mc_storage_requested ? 'yes' : 'no'; }, PHP_INT_MAX );
	add_filter( 'pre_option_woocommerce_custom_orders_table_data_sync_enabled', function () { return 'no'; }, PHP_INT_MAX );
}
$mc_storage = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ? 'hpos' : 'cpt';
if ( $mc_storage_requested && $mc_storage !== $mc_storage_requested ) { throw new RuntimeException( 'Requested storage not selected.' ); }
$mc_base = array(
	'sahcfwc_stripe_checkout_status' => 'yes', 'sahcfwc_stripe_integration_mode' => 'test-mode', 'sahcfwc_api_key_type' => 'standard',
	'sahcfwc_stripe_admin_test_mode_status' => 'no', 'sahcfwc_stripe_test_secret_key' => implode( '_', array( 'sk', 'test', 'offlineCartOnly' ) ),
	'sahcfwc_stripe_test_public_key' => implode( '_', array( 'pk', 'test', 'offlineCartOnly' ) ),
	'sahcfwc_stripe_webhook_key' => implode( '_', array( 'whsec', 'offlineCartOnly' ) ),
	'sahcfwc_managed_payments_enabled' => 'yes', 'sahcfwc_managed_payments_merchant_attested' => 'yes',
	'sahcfwc_managed_payments_mixed_policy' => 'block', 'sahcfwc_managed_payments_standard_fallback_opt_in' => 'no',
	'sahcfwc_stripe_checkout_type' => 'hosted', 'sahcfwc_stripe_adjustment_quantity' => 'no',
	'sahcfwc_stripe_branding_enabled' => 'no', 'sahcfwc_stripe_embedded_page_id' => 0, 'sahcfwc_stripe_auto_embedded_page_id' => 0,
	'sahcfwc_stripe_shipping_address_status' => 'no', 'sahcfwc_stripe_phone_num_status' => 'no', 'sahcfwc_stripe_terms_condition_status' => 'no',
	'sahcfwc_stripe_payment_method_status' => 'automatic', 'sahcfwc_stripe_payment_methodes' => array(),
	'sahcfwc_stripe_locale_status' => 'default', 'sahcfwc_stripe_locale' => 'en',
	'woocommerce_currency' => 'USD', 'woocommerce_calc_taxes' => 'yes', 'woocommerce_prices_include_tax' => 'no',
	'woocommerce_enable_coupons' => 'yes', 'woocommerce_manage_stock' => 'yes', 'woocommerce_hold_stock_minutes' => 5,
	'woocommerce_default_country' => 'US:CA', 'woocommerce_tax_based_on' => 'billing', 'woocommerce_shipping_cost_requires_address' => 'no',
	'woocommerce_ship_to_countries' => '', 'woocommerce_ship_to_destination' => 'shipping', 'woocommerce_tax_display_cart' => 'excl',
);
$mc_options = $mc_base;
foreach ( array_keys( $mc_base ) as $name ) { add_filter( 'pre_option_' . $name, function () use ( $name ) { return $GLOBALS['mc_options'][$name]; }, PHP_INT_MAX ); }
add_filter( 'wp_doing_ajax', '__return_true', PHP_INT_MAX );
add_filter( 'wp_die_ajax_handler', function () { return function ( $message = '', $title = '', $args = array() ) { if ( '' !== $message ) { echo is_scalar( $message ) ? (string) $message : ''; } throw new MC_Ajax_Stop(); }; }, PHP_INT_MAX );
add_filter( 'wp_die_handler', function () { return function ( $message = '', $title = '', $args = array() ) { if ( '' !== $message ) { echo is_scalar( $message ) ? (string) $message : ''; } throw new MC_Ajax_Stop(); }; }, PHP_INT_MAX );
$mc_logger = new WC_Logger( array( new SAHCFWC_MP_Runtime_Log_Handler() ) );
add_filter( 'woocommerce_logging_class', function () use ( $mc_logger ) { return $mc_logger; }, PHP_INT_MAX );
add_action( 'woocommerce_cart_calculate_fees', function ( $cart ) { if ( null !== $GLOBALS['mc_fee'] ) { $cart->add_fee( 'Offline cart fee', $GLOBALS['mc_fee'], true ); } }, 20 );
add_filter( 'woocommerce_package_rates', function ( $rates ) {
	if ( null === $GLOBALS['mc_shipping'] ) { return $rates; }
	$taxes = $GLOBALS['mc_tax_id'] ? array( $GLOBALS['mc_tax_id'] => $GLOBALS['mc_shipping'] / 10 ) : array();
	return array( 'mc_offline_rate' => new WC_Shipping_Rate( 'mc_offline_rate', 'Offline cart shipping', $GLOBALS['mc_shipping'], $taxes, 'flat_rate', 0 ) );
}, PHP_INT_MAX );
function mc_expect( $yes, $message ) { ++$GLOBALS['mc_assertions']; if ( ! $yes ) { throw new RuntimeException( $message ); } }
function mc_reset() {
	global $mc_options, $mc_base, $mc_http, $mc_fee, $mc_shipping;
	$mc_options = $mc_base; $mc_fee = null; $mc_shipping = null;
	WC()->session = new MC_Memory_Session(); WC()->customer = new WC_Customer( 0, true );
	foreach ( array( 'billing', 'shipping' ) as $type ) {
		WC()->customer->{'set_' . $type . '_country'}( 'US' ); WC()->customer->{'set_' . $type . '_state'}( 'CA' );
		WC()->customer->{'set_' . $type . '_postcode'}( '94107' ); WC()->customer->{'set_' . $type . '_city'}( 'San Francisco' );
		WC()->customer->{'set_' . $type . '_address_1'}( '1 Offline Test Road' );
	}
	WC()->customer->set_billing_email( 'mp-cart-offline@example.invalid' ); WC()->customer->set_calculated_shipping( true );
	WC()->cart->empty_cart( false ); WC()->cart->set_applied_coupons( array() );
	WC()->shipping()->reset_shipping();
	WC()->session->set( 'chosen_shipping_methods', array( 'mc_offline_rate' ) );
	$mc_http = new SAHCFWC_MP_Runtime_HTTP(); $mc_http->allow_standard = true; MC_Api::setHttpClient( $mc_http );
}
function mc_case( $name, $fn ) {
	mc_reset();
	try { $fn(); $GLOBALS['mc_results'][$name] = array( 'pass' => true ); }
	catch ( Throwable $e ) { $GLOBALS['mc_results'][$name] = array( 'pass' => false, 'error' => $e->getMessage() ); }
	$GLOBALS['mc_results'][$name]['mock_requests'] = count( $GLOBALS['mc_http']->requests );
}
function mc_product( $virtual = true, $downloadable = false, $eligible = true, $taxable = false ) {
	$p = new WC_Product_Simple(); $p->set_name( 'Offline native cart ' . wp_generate_uuid4() ); $p->set_status( 'publish' );
	$p->set_virtual( $virtual ); $p->set_downloadable( $downloadable ); $p->set_regular_price( '10' ); $p->set_price( '10' );
	$p->set_manage_stock( true ); $p->set_stock_quantity( 100 ); $p->set_tax_status( $taxable ? 'taxable' : 'none' );
	if ( $eligible ) { $p->update_meta_data( '_sahcfwc_mp_mode', 'enabled' ); $p->update_meta_data( '_sahcfwc_mp_tax_code', $downloadable ? 'txcd_10202003' : 'txcd_10103001' ); $p->update_meta_data( '_sahcfwc_mp_eligibility_attested', 'yes' ); }
	$p->save(); return $p;
}
function mc_add( $product, $quantity = 1, $parent = 0, $attributes = array() ) {
	$key = $parent ? WC()->cart->add_to_cart( $parent, $quantity, $product->get_id(), $attributes ) : WC()->cart->add_to_cart( $product->get_id(), $quantity );
	mc_expect( is_string( $key ) && '' !== $key, 'Native add_to_cart rejected fixture.' ); return $key;
}
function mc_ajax( $valid_nonce = true, $method = 'POST' ) {
	$_SERVER['REQUEST_METHOD'] = $method;
	$_POST = $_REQUEST = array( 'action' => 'sahcfwc_get_stripe_checkout_url', 'security' => $valid_nonce ? wp_create_nonce( 'sahcfwc-get-stripe-checkout-url-ajax-nonce' ) : 'invalid-offline-nonce' );
	$_GET = array(); $controller = new MC_Controller(); $stopped = false; ob_start();
	try { $controller->sahcfwc_get_stripe_checkout_url_handler(); }
	catch ( MC_Ajax_Stop $e ) { $stopped = true; }
	finally { $body = ob_get_clean(); }
	mc_expect( $stopped, 'AJAX handler did not terminate through wp_die.' );
	return array( 'body' => $body, 'data' => json_decode( $body, true ) );
}
function mc_created( $response, $managed, $experience = 'hosted' ) {
	global $mc_http;
	$data = $response['data']; mc_expect( is_array( $data ) && 'success' === ( $data['status'] ?? '' ), 'Native AJAX creation failed: ' . ( $data['message'] ?? 'invalid JSON' ) );
	$id = (int) WC()->session->get( 'order_awaiting_payment', 0 );
	$order = MC_Completion::with_order_lock( $id, function ( $o ) { return $o; } );
	mc_expect( $order instanceof WC_Order && $order->has_status( 'pending' ) && ! $order->is_paid(), 'Native cart did not create a pending owned order.' );
	mc_expect( 1 === count( $mc_http->posts() ), 'More than one provider creation from one native cart.' );
	$params = $mc_http->posts()[0]['params'];
	mc_expect( $managed === isset( $params['managed_payments']['enabled'] ) && $managed === ( 'managed' === $order->get_meta( 'sahcfwc_payment_model', true ) ), 'Wrong saved order payment model.' );
	mc_expect( $experience === ( $data['checkout_mode'] ?? '' ) && '' !== ( $data['stripe_checkout_session_url'] ?? '' ), 'Frontend experience response incorrect.' );
	mc_expect( abs( (float) $order->get_total() - (float) WC()->cart->get_total( 'edit' ) ) < 0.000001, 'Saved native order differs from original cart total.' );
	mc_expect( count( $order->get_items() ) === count( WC()->cart->get_cart() ) && $order->get_cart_hash() === WC()->cart->get_cart_hash(), 'Cart identity or line count lost.' );
	if ( $managed ) { mc_expect( ! isset( $params['shipping_options'], $params['payment_method_types'] ) && $params['metadata']['sahcfwc_order_binding'], 'Ordinary options leaked into managed request.' ); }
	else { mc_expect( 0 === strpos( (string) $params['metadata']['sahcfwc_order_key'], 'wc_order_' ), 'Ordinary order binding missing.' ); }
	if ( 'embedded_popup' === $experience ) { mc_expect( ! empty( $data['client_secret'] ) && ! empty( $data['embedded_url'] ) && ! empty( $data['publishable_key'] ), 'Popup mount response missing fields.' ); }
	if ( 'embedded_page' === $experience ) { mc_expect( ! isset( $data['client_secret'] ) && ! empty( $data['embedded_url'] ), 'Embedded page response leaked secret or lost URL.' ); }
	return $order;
}
function mc_blocked( $response ) {
	mc_expect( 'failed' === ( $response['data']['status'] ?? '' ), 'Ineligible cart was not blocked.' );
	mc_expect( ! WC()->session->get( 'order_awaiting_payment', 0 ) && ! $GLOBALS['mc_http']->requests, 'Blocked cart created an order or contacted Stripe.' );
}

$mc_tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ) );
$mc_counts = function () use ( $wpdb, $mc_tables ) { $out = array(); foreach ( $mc_tables as $table ) { $out[$table] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `$table`" ); } return $out; };
$mc_option_hash = function () use ( $wpdb ) { return hash( 'sha256', serialize( $wpdb->get_results( "SELECT option_name,option_value FROM {$wpdb->options} ORDER BY option_name", ARRAY_A ) ) ); };
$mc_before_counts = $mc_counts(); $mc_before_options = $mc_option_hash();
$mc_source_files = array_merge( glob( SAHCFWC_DIR . '/includes/classes/*managed-payments*.php' ), glob( SAHCFWC_DIR . '/includes/traits/*.php' ), array(
	__FILE__, __DIR__ . '/managed-payments-runtime-fixtures.php', __DIR__ . '/managed-payments-offline-bootstrap.php',
	SAHCFWC_DIR . '/includes/classes/class-sahcfwc-checkout-button-url-ajax.php', SAHCFWC_DIR . '/includes/classes/class-sahcfwc-checkout-experience.php',
	SAHCFWC_DIR . '/includes/classes/class-sahcfwc-payment-completion.php', SAHCFWC_DIR . '/includes/classes/class-sahcfwc-quantity-adjustment.php',
	SAHCFWC_DIR . '/includes/classes/class-sahcfwc-quantity-inventory.php', SAHCFWC_DIR . '/includes/webhooks/class-sahcfwc-stripe-listener.php',
) );
$mc_source_hashes = function () use ( $mc_source_files ) { $out = array(); foreach ( $mc_source_files as $path ) { $out[str_replace( '\\', '/', substr( $path, strlen( rtrim( SAHCFWC_DIR, '/\\' ) ) + 1 ) )] = hash_file( 'sha256', $path ); } ksort( $out ); return $out; };
$mc_before_sources = $mc_source_hashes();
set_error_handler( function ( $severity, $message ) use ( &$mc_warnings ) { if ( error_reporting() & $severity ) { $mc_warnings[] = $message; } return true; } );
register_shutdown_function( function () use ( &$mc_transaction, $wpdb ) { if ( $mc_transaction ) { $wpdb->query( 'ROLLBACK' ); } } );
try {
	foreach ( $wpdb->get_results( 'SHOW TABLE STATUS', ARRAY_A ) as $table ) {
		if ( 0 === strpos( $table['Name'], $wpdb->prefix ) && in_array( $table['Engine'], array( 'MyISAM', 'MEMORY' ), true ) ) { throw new RuntimeException( 'Transactional tables required.' ); }
	}
	mc_expect( false !== $wpdb->query( 'START TRANSACTION' ), 'Could not start rollback transaction.' ); $mc_transaction = true;
	// The primary site may already have a cart. Its session callbacks must not
	// write the old empty cart over the isolated native test cart. Restore all
	// original hooks in finally; the new cart registers its normal hooks below.
	foreach ( $GLOBALS['wp_filter'] as $hook => $callbacks ) {
		foreach ( $callbacks->callbacks as $priority => $entries ) {
			foreach ( $entries as $entry ) {
				$callback = $entry['function'];
				if ( is_array( $callback ) && is_object( $callback[0] ) && ( $callback[0] instanceof WC_Cart || $callback[0] instanceof WC_Cart_Session ) ) { remove_filter( $hook, $callback, $priority ); }
			}
		}
	}
	wp_set_current_user( 0 ); WC()->session = new MC_Memory_Session(); WC()->customer = new WC_Customer( 0, true ); WC()->cart = new WC_Cart();
	$mc_zone = new WC_Shipping_Zone( 0 ); $mc_shipping_instance = $mc_zone->add_shipping_method( 'flat_rate' );
	mc_expect( $mc_shipping_instance > 0, 'Could not create transactional shipping method.' );
	WC_Cache_Helper::get_transient_version( 'shipping', true );
	$mc_tax_id = WC_Tax::_insert_tax_rate( array( 'tax_rate_country' => 'US', 'tax_rate_state' => 'CA', 'tax_rate' => '10.0000', 'tax_rate_name' => 'Offline cart tax',
		'tax_rate_priority' => 1, 'tax_rate_compound' => 0, 'tax_rate_shipping' => 1, 'tax_rate_order' => 0, 'tax_rate_class' => '' ) );
	mc_case( 'native_ajax_rejects_invalid_nonce_and_non_post_before_order_or_provider', function () {
		mc_add( mc_product() ); WC()->cart->calculate_totals();
		$bad = mc_ajax( false ); mc_expect( '-1' === trim( $bad['body'] ), 'Invalid nonce was not rejected.' );
		$get = mc_ajax( true, 'GET' ); mc_expect( 'failed' === ( $get['data']['status'] ?? '' ), 'GET was not rejected.' );
		mc_expect( ! $GLOBALS['mc_http']->requests && ! WC()->session->get( 'order_awaiting_payment', 0 ), 'Rejected AJAX changed payment state.' );
	} );
	foreach ( array( 'hosted', 'embedded_page', 'embedded_popup' ) as $experience ) {
		mc_case( 'native_managed_' . $experience . '_downloadable', function () use ( $experience ) {
			if ( 'hosted' !== $experience ) {
				$page = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Offline native cart payment', 'post_content' => '[sahcfwc_checkout]' ) );
				$GLOBALS['mc_options']['sahcfwc_stripe_auto_embedded_page_id'] = $page;
			}
			$GLOBALS['mc_options']['sahcfwc_stripe_checkout_type'] = $experience; mc_add( mc_product( true, true ), 2 ); WC()->cart->calculate_totals();
			$order = mc_created( mc_ajax(), true, $experience ); $same = mc_ajax();
			mc_expect( 'success' === ( $same['data']['status'] ?? '' ) && 1 === count( $GLOBALS['mc_http']->posts() ) && $order->get_id() === (int) WC()->session->get( 'order_awaiting_payment' ), 'Identical cart AJAX retry created a second payment.' );
		} );
	}
	mc_case( 'native_managed_non_downloadable_saas_and_variation_inheritance', function () {
		mc_add( mc_product( true, false ) );
		$parent = new WC_Product_Variable(); $parent->set_name( 'Offline variable parent' ); $parent->set_status( 'publish' );
		$attr = new WC_Product_Attribute(); $attr->set_name( 'format' ); $attr->set_options( array( 'digital' ) ); $attr->set_variation( true ); $parent->set_attributes( array( $attr ) );
		$parent->update_meta_data( '_sahcfwc_mp_mode', 'enabled' ); $parent->update_meta_data( '_sahcfwc_mp_tax_code', 'txcd_10302000' ); $parent->update_meta_data( '_sahcfwc_mp_eligibility_attested', 'yes' ); $parent->save();
		$v = new WC_Product_Variation(); $v->set_parent_id( $parent->get_id() ); $v->set_status( 'publish' ); $v->set_virtual( true ); $v->set_regular_price( '7' ); $v->set_price( '7' ); $v->set_tax_status( 'none' ); $v->set_attributes( array( 'format' => 'digital' ) ); $v->save();
		WC_Product_Variable::sync( $parent->get_id() ); mc_add( $v, 1, $parent->get_id(), array( 'attribute_format' => 'digital' ) ); WC()->cart->calculate_totals();
		$order = mc_created( mc_ajax(), true ); $codes = array_column( $order->get_meta( 'sahcfwc_managed_payments_contract', true )['snapshot']['lines'], 'tax_code' );
		mc_expect( in_array( 'txcd_10103001', $codes, true ) && in_array( 'txcd_10302000', $codes, true ), 'Native variation classification or SaaS category lost.' );
	} );
	foreach ( array( 'physical', 'unclassified_virtual', 'mixed' ) as $kind ) {
		mc_case( 'native_enabled_' . $kind . '_blocks_before_order', function () use ( $kind ) {
			mc_add( mc_product( 'physical' !== $kind, false, 'unclassified_virtual' !== $kind ) );
			if ( 'mixed' === $kind ) { mc_add( mc_product( false, false, false ) ); } WC()->cart->calculate_totals(); mc_blocked( mc_ajax() );
		} );
	}
	mc_case( 'native_explicit_whole_cart_fallback_for_mixed_products', function () {
		mc_add( mc_product() ); mc_add( mc_product( false, false, false ) ); WC()->cart->calculate_totals();
		$GLOBALS['mc_options']['sahcfwc_managed_payments_mixed_policy'] = 'standard'; mc_blocked( mc_ajax() );
		$GLOBALS['mc_options']['sahcfwc_managed_payments_standard_fallback_opt_in'] = 'yes'; $order = mc_created( mc_ajax(), false );
		mc_expect( 2 === count( $order->get_items() ), 'Fallback split the order.' );
	} );
	mc_case( 'native_enabled_fee_blocks_without_fallback_then_uses_standard', function () {
		$GLOBALS['mc_fee'] = 2; mc_add( mc_product() ); WC()->cart->calculate_totals(); mc_blocked( mc_ajax() );
		$GLOBALS['mc_options']['sahcfwc_managed_payments_mixed_policy'] = 'standard'; $GLOBALS['mc_options']['sahcfwc_managed_payments_standard_fallback_opt_in'] = 'yes';
		$order = mc_created( mc_ajax(), false ); mc_expect( 1 === count( $order->get_items( 'fee' ) ), 'Native fee lost on fallback.' );
	} );
	mc_case( 'native_disabled_physical_and_virtual_with_fees_tax_shipping_and_coupon', function () {
		$GLOBALS['mc_options']['sahcfwc_managed_payments_enabled'] = 'no'; $GLOBALS['mc_fee'] = 2; $GLOBALS['mc_shipping'] = 5;
		mc_add( mc_product( false, false, false, true ) ); mc_add( mc_product( true, true, true, true ) );
		$coupon = new WC_Coupon(); $coupon->set_code( 'mp-native-cart-' . wp_generate_uuid4() ); $coupon->set_discount_type( 'fixed_cart' ); $coupon->set_amount( '2' ); $coupon->save();
		mc_expect( WC()->cart->apply_coupon( $coupon->get_code() ), 'Native coupon rejected.' ); WC()->cart->calculate_totals();
		mc_expect( (float) WC()->cart->get_shipping_total() > 0 && (float) WC()->cart->get_total_tax() > 0, 'Native shipping/tax fixture did not calculate.' );
		mc_expect( array( 'mc_offline_rate' ) === WC()->session->get( 'chosen_shipping_methods' ), 'Native fixture shipping choice missing.' );
		$order = mc_created( mc_ajax(), false );
		mc_expect( 1 === count( $order->get_items( 'fee' ) ) && 1 === count( $order->get_items( 'shipping' ) ) && 1 === count( $order->get_items( 'coupon' ) ), 'Saved standard charge rows missing.' );
		$params = $GLOBALS['mc_http']->posts()[0]['params']; $session = end( $GLOBALS['mc_http']->sessions );
		mc_expect( (int) round( $order->get_total() * 100 ) === $session['amount_total'] && isset( $params['shipping_options'] ), 'Standard final Stripe amount or shipping mapping wrong.' );
	} );
	mc_case( 'native_zero_total_eligible_cart_returns_woocommerce_without_payment', function () {
		$p = mc_product(); $p->set_regular_price( '0' ); $p->set_price( '0' ); $p->save(); mc_add( $p ); WC()->cart->calculate_totals();
		$response = mc_ajax(); mc_expect( 'success' === ( $response['data']['status'] ?? '' ) && wc_get_checkout_url() === $response['data']['stripe_checkout_session_url'], 'Zero total did not return normal Woo checkout.' );
		mc_expect( ! $GLOBALS['mc_http']->requests && ! WC()->session->get( 'order_awaiting_payment', 0 ), 'Zero-total cart created a payment order.' );
	} );
} catch ( Throwable $e ) { $mc_results['harness'] = array( 'pass' => false, 'error' => $e->getMessage() ); }
finally {
	if ( $mc_transaction ) { $wpdb->query( 'ROLLBACK' ); $mc_transaction = false; }
	$GLOBALS['wp_filter'] = $mc_filters; WC()->cart = $mc_original['cart']; WC()->session = $mc_original['session']; WC()->customer = $mc_original['customer'];
	wp_set_current_user( $mc_original['user'] ); $_POST = $mc_original['post']; $_GET = $mc_original['get']; $_REQUEST = $mc_original['request']; $_SERVER = $mc_original['server'];
	MC_Api::setHttpClient( new SAHCFWC_MP_Offline_Transport() ); wp_cache_flush(); restore_error_handler();
}
$mc_after_counts = $mc_counts(); $mc_count_changes = array(); foreach ( $mc_before_counts as $table => $count ) { if ( $mc_after_counts[$table] !== $count ) { $mc_count_changes[$table] = array( $count, $mc_after_counts[$table] ); } }
$mc_results['transaction_rollback'] = array( 'pass' => ! $mc_count_changes, 'changed_table_counts' => $mc_count_changes );
$mc_results['saved_options_preserved'] = array( 'pass' => $mc_before_options === $mc_option_hash() );
$mc_results['no_provider_attempts'] = array( 'pass' => $mc_bootstrap_attempts === SAHCFWC_MP_Offline_Transport::$attempts );
$mc_results['no_php_warnings'] = array( 'pass' => ! $mc_warnings, 'warnings' => array_values( array_unique( $mc_warnings ) ) );
$mc_results['source_unchanged_during_run'] = array( 'pass' => $mc_before_sources === $mc_source_hashes() );
$mc_pass = ! in_array( false, array_column( $mc_results, 'pass' ), true );
echo wp_json_encode( array( 'suite' => 'free-managed-payments-native-cart', 'pass' => $mc_pass, 'storage' => $mc_storage, 'cases' => count( $mc_results ),
	'assertions' => $mc_assertions, 'environment' => array( 'wordpress' => get_bloginfo( 'version' ), 'woocommerce' => WC_VERSION, 'php' => PHP_VERSION, 'site_path' => str_replace( '\\', '/', rtrim( ABSPATH, '/\\' ) ) ),
	'generated_at_utc' => gmdate( 'c' ), 'source_sha256' => $mc_before_sources, 'results' => $mc_results, 'scope' => 'Real Woo cart/add-to-cart/coupon/tax/shipping/order creation and nonce AJAX wrapper, strict offline Stripe transport; all DB fixture writes rolled back.' ), JSON_PRETTY_PRINT ) . PHP_EOL;
if ( ! $mc_pass ) { WP_CLI::halt( 1 ); }
