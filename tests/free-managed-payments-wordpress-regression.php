<?php
/** Local-only real WordPress/WooCommerce integration; all fixtures roll back. */
use SAHCFWC\Classes\SAHCFWC_Managed_Payments_Settings as MP_Settings;
use SAHCFWC\Classes\SAHCFWC_Managed_Payments_Product_Admin as MP_Admin;
use SAHCFWC\Classes\SAHCFWC_Managed_Payments_Catalog as MP_Catalog;
use SAHCFWC\Classes\SAHCFWC_Managed_Payments_Guard as MP_Guard;
use SAHCFWC\Classes\SAHCFWC_Managed_Payments_Exception as MP_Exception;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! class_exists( 'SAHCFWC_MP_Offline_Transport' )
	|| ! defined( 'WP_HTTP_BLOCK_EXTERNAL' ) || ! WP_HTTP_BLOCK_EXTERNAL
	|| function_exists( 'sahcfwc_fs' ) || 'http://127.0.0.1:8888' !== rtrim( home_url(), '/' )
	|| 'sa-hosted-checkout-for-woocommerce' !== basename( rtrim( realpath( SAHCFWC_DIR ), '/\\' ) ) ) {
	throw new RuntimeException( 'Requires local free WordPress and --require=tests/managed-payments-offline-bootstrap.php.' );
}
require_once SAHCFWC_DIR . '/includes/classes/class-sahcfwc-managed-payments-guard.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
require_once ABSPATH . 'wp-admin/includes/screen.php';
set_current_screen( 'product' );
$mpwp_requested_storage = getenv( 'SAHCFWC_TEST_STORAGE' );
if ( in_array( $mpwp_requested_storage, array( 'cpt', 'hpos' ), true ) ) {
	add_filter( 'pre_option_woocommerce_custom_orders_table_enabled', function () use ( $mpwp_requested_storage ) { return 'hpos' === $mpwp_requested_storage ? 'yes' : 'no'; }, PHP_INT_MAX );
	add_filter( 'pre_option_woocommerce_custom_orders_table_data_sync_enabled', function () { return 'no'; }, PHP_INT_MAX );
}
$mpwp_active_storage = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ? 'hpos' : 'cpt';
if ( $mpwp_requested_storage && $mpwp_requested_storage !== $mpwp_active_storage ) { throw new RuntimeException( 'Requested order storage not active.' ); }

global $wpdb, $mpwp_results, $mpwp_assertions, $mpwp_ids, $mpwp_original_user, $mpwp_admin_id;
$mpwp_results = array(); $mpwp_assertions = 0; $mpwp_ids = array();
$mpwp_original_user = get_current_user_id();
$mpwp_bootstrap_attempts = SAHCFWC_MP_Offline_Transport::$attempts;
$mpwp_original_settings = MP_Settings::policy_settings();
$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
if ( ! $admins ) { throw new RuntimeException( 'A local administrator is required.' ); }
$mpwp_admin_id = (int) $admins[0];
function mpwp_expect( $condition, $message ) {
	global $mpwp_assertions; $mpwp_assertions++;
	if ( ! $condition ) { throw new RuntimeException( $message ); }
}
function mpwp_case( $name, $callback ) {
	global $mpwp_results, $mpwp_admin_id;
	wp_set_current_user( $mpwp_admin_id ); $_POST = array();
	$before = SAHCFWC_MP_Offline_Transport::$attempts;
	try {
		$callback();
		mpwp_expect( $before === SAHCFWC_MP_Offline_Transport::$attempts, 'Configuration case attempted provider traffic.' );
		$mpwp_results[$name] = array( 'pass' => true );
	}
	catch ( Throwable $error ) { $mpwp_results[$name] = array( 'pass' => false, 'error' => $error->getMessage() ); }
	$mpwp_results[$name]['denied_provider_attempts'] = SAHCFWC_MP_Offline_Transport::$attempts - $before;
}
function mpwp_options( $enabled = 'yes', $policy = 'block', $fallback = 'no', $attested = 'yes' ) {
	foreach ( array( 'enabled' => $enabled, 'merchant_attested' => $attested, 'mixed_policy' => $policy,
		'standard_fallback_opt_in' => $fallback ) as $key => $value ) { update_option( 'sahcfwc_managed_payments_' . $key, $value ); }
}
function mpwp_product( $type = 'simple', $virtual = true, $parent = 0 ) {
	global $mpwp_ids;
	$class = 'WC_Product_' . ucfirst( $type ); $product = new $class();
	$product->set_name( 'MP offline integration ' . wp_generate_uuid4() ); $product->set_status( 'draft' );
	$product->set_virtual( $virtual ); $product->set_regular_price( '10' ); $product->set_price( '10' );
	$product->set_tax_status( 'none' );
	if ( $parent ) { $product->set_parent_id( $parent ); }
	$product->save(); $mpwp_ids[] = $product->get_id(); return $product;
}
function mpwp_payload( $product, $changes = array() ) {
	$variation = 'variation' === $product->get_type();
	return array_merge( array( 'present' => '1', 'classification_present' => '1',
		'nonce' => wp_create_nonce( 'sahcfwc_mp_' . ( $variation ? 'variation_' : 'product_' ) . $product->get_id() ),
		'use_managed_payments' => 'yes', 'mode' => 'override', 'tax_code' => 'txcd_10103001', 'eligibility_attested' => 'yes' ), $changes );
}
function mpwp_save( $product, $payload ) {
	if ( 'variation' === $product->get_type() ) {
		$_POST = array( MP_Admin::VARIATIONS_FIELD => array( $product->get_id() => $payload ) );
		do_action( 'woocommerce_admin_process_variation_object', $product, 0 );
	} else {
		$_POST = array( MP_Admin::PRODUCT_FIELD => $payload );
		do_action( 'woocommerce_admin_process_product_object', $product );
	}
	$product->save(); return wc_get_product( $product->get_id() );
}
function mpwp_order( $products ) {
	global $mpwp_ids;
	$order = new WC_Order(); $order->set_status( 'pending' ); $order->set_currency( 'USD' );
	$order->set_payment_method( 'sahcfwc_stripe_checkout' );
	foreach ( $products as $product ) { $order->add_product( $product, 1 ); }
	$order->calculate_totals( false ); $order->save(); $mpwp_ids[] = $order->get_id(); return $order;
}
function mpwp_blocked( $callback, $fragment ) {
	try { $callback(); } catch ( MP_Exception $error ) {
		mpwp_expect( false !== strpos( $error->getMessage(), $fragment ), 'Wrong customer-safe gate message.' ); return;
	}
	throw new RuntimeException( 'Expected Managed Payments gate to block.' );
}
function mpwp_rest( $values ) {
	$request = new WP_REST_Request( 'POST', '/wp/v2/settings' );
	$request->set_body_params( $values ); return rest_get_server()->dispatch( $request );
}
$mpwp_transaction = false; $mpwp_warnings = array();
set_error_handler( function ( $severity, $message ) use ( &$mpwp_warnings ) {
	if ( error_reporting() & $severity ) { $mpwp_warnings[] = $message; }
	return false;
} );
register_shutdown_function( function () use ( &$mpwp_transaction, $wpdb ) { if ( $mpwp_transaction ) { $wpdb->query( 'ROLLBACK' ); } } );
try {
	foreach ( $wpdb->get_results( 'SHOW TABLE STATUS', ARRAY_A ) as $table ) {
		if ( 0 === strpos( $table['Name'], $wpdb->prefix ) && in_array( $table['Engine'], array( 'MyISAM', 'MEMORY' ), true ) ) {
			throw new RuntimeException( 'Transactional InnoDB database required.' );
		}
	}
	$wpdb->query( 'START TRANSACTION' ); $mpwp_transaction = true;
	mpwp_case( 'default_off_and_bootstrap_hooks', function () {
		foreach ( array( 'enabled', 'merchant_attested', 'mixed_policy', 'standard_fallback_opt_in' ) as $key ) { delete_option( 'sahcfwc_managed_payments_' . $key ); }
		mpwp_expect( false === MP_Settings::policy_settings()['enabled'], 'Missing options not disabled.' );
		mpwp_expect( 'standard' === MP_Catalog::evaluate_cart( null )['route'], 'Disabled configuration inspected cart.' );
		mpwp_expect( false !== has_action( 'woocommerce_admin_process_product_object', array( MP_Admin::class, 'save_product' ) ), 'Product save not registered.' );
		mpwp_expect( false !== has_action( 'woocommerce_admin_process_variation_object', array( MP_Admin::class, 'save_variation' ) ), 'Variation save not registered.' );
		mpwp_expect( true === MP_Guard::processing_available(), 'Implemented payment path not registered as available.' );
	} );
	mpwp_case( 'native_rest_permissions_and_enums', function () {
		global $mpwp_admin_id;
		mpwp_options( 'no' );
		wp_set_current_user( 0 ); $denied = mpwp_rest( array( 'sahcfwc_managed_payments_enabled' => 'yes' ) );
		mpwp_expect( in_array( $denied->get_status(), array( 401, 403 ), true ), 'Anonymous REST write allowed.' );
		wp_set_current_user( $mpwp_admin_id );
		$ok = mpwp_rest( array( 'sahcfwc_managed_payments_enabled' => 'yes', 'sahcfwc_managed_payments_merchant_attested' => 'yes',
			'sahcfwc_managed_payments_mixed_policy' => 'standard', 'sahcfwc_managed_payments_standard_fallback_opt_in' => 'yes' ) );
		mpwp_expect( 200 === $ok->get_status(), 'Admin valid REST save failed.' );
		mpwp_expect( true === MP_Settings::policy_settings()['enabled'], 'REST setting did not persist.' );
		foreach ( array( true, 1, 'enabled', array( 'yes' ), null ) as $bad ) {
			$result = mpwp_rest( array( 'sahcfwc_managed_payments_enabled' => $bad ) );
			mpwp_expect( 400 === $result->get_status(), 'REST accepted invalid enable value of type ' . gettype( $bad ) . '.' );
			mpwp_expect( 'yes' === get_option( 'sahcfwc_managed_payments_enabled' ), 'Invalid REST write changed enable setting.' );
		}
		$result = mpwp_rest( array( 'sahcfwc_managed_payments_mixed_policy' => 'automatic' ) );
		mpwp_expect( 400 === $result->get_status(), 'Unknown fallback policy accepted.' );
		$result = mpwp_rest( array( 'sahcfwc_managed_payments_enabled' => 'no', 'sahcfwc_managed_payments_mixed_policy' => null ) );
		mpwp_expect( 400 === $result->get_status() && 'yes' === get_option( 'sahcfwc_managed_payments_enabled' )
			&& 'standard' === get_option( 'sahcfwc_managed_payments_mixed_policy' ), 'Rejected request partially saved payment-model settings.' );
	} );
	mpwp_case( 'product_save_reload_and_disable_preservation', function () {
		$product = mpwp_product(); $product = mpwp_save( $product, mpwp_payload( $product ) );
		mpwp_expect( 'enabled' === $product->get_meta( MP_Admin::META_MODE, true, 'edit' ), 'Opt-in not persisted.' );
		mpwp_expect( 'txcd_10103001' === $product->get_meta( MP_Admin::META_TAX_CODE ), 'Tax category not persisted.' );
		mpwp_expect( 'yes' === $product->get_meta( MP_Admin::META_ATTESTATION ), 'Attestation not persisted.' );
		$product = mpwp_save( $product, mpwp_payload( $product, array( 'use_managed_payments' => 'no', 'tax_code' => '', 'eligibility_attested' => 'no' ) ) );
		mpwp_expect( 'disabled' === $product->get_meta( MP_Admin::META_MODE ), 'Disable not persisted.' );
		mpwp_expect( 'txcd_10103001' === $product->get_meta( MP_Admin::META_TAX_CODE ) && 'yes' === $product->get_meta( MP_Admin::META_ATTESTATION ), 'Disabling erased hidden classification.' );
	} );
	mpwp_case( 'product_nonce_permissions_partial_and_invalid_saves', function () {
		global $mpwp_admin_id;
		$product = mpwp_product();
		foreach ( array( array( 'nonce' => 'invalid' ), array( 'present' => '0' ), array( 'classification_present' => '0' ), array( 'tax_code' => 'txcd_invalid' ) ) as $bad ) {
			$product = mpwp_save( $product, mpwp_payload( $product, $bad ) );
			mpwp_expect( ! $product->meta_exists( MP_Admin::META_MODE ), 'Invalid save altered product classification.' );
		}
		$valid = mpwp_payload( $product ); wp_set_current_user( 0 ); $product = mpwp_save( $product, $valid );
		mpwp_expect( ! $product->meta_exists( MP_Admin::META_MODE ), 'Unauthorized save altered product.' ); wp_set_current_user( $mpwp_admin_id );
		$product->set_virtual( false ); $product->save(); $product = mpwp_save( $product, mpwp_payload( $product ) );
		mpwp_expect( ! $product->meta_exists( MP_Admin::META_MODE ), 'Physical product opted in.' );
	} );
	mpwp_case( 'variations_inherit_override_disable_and_saved_order_routing', function () {
		mpwp_options();
		$parent = mpwp_product( 'variable' ); $parent = mpwp_save( $parent, mpwp_payload( $parent ) );
		$variation = mpwp_product( 'variation', true, $parent->get_id() );
		$order = mpwp_order( array( $variation ) );
		mpwp_expect( 'managed' === MP_Catalog::evaluate_order( $order )['route'], 'Variation did not inherit full parent bundle.' );
		$variation = mpwp_save( $variation, mpwp_payload( $variation, array( 'tax_code' => 'txcd_10302000' ) ) );
		$decision = MP_Catalog::evaluate_order( $order );
		mpwp_expect( 'managed' === $decision['route'] && 'txcd_10302000' === $decision['items'][0]['tax_code'], 'Variation override not authoritative.' );
		$variation = mpwp_save( $variation, mpwp_payload( $variation, array( 'mode' => 'disabled' ) ) );
		mpwp_expect( 'blocked' === MP_Catalog::evaluate_order( $order )['route'], 'Disabled variation inherited eligibility.' );
		mpwp_expect( 'txcd_10302000' === $variation->get_meta( MP_Admin::META_TAX_CODE ), 'Disable erased override category.' );
		$variation = mpwp_save( $variation, mpwp_payload( $variation, array( 'mode' => 'inherit' ) ) );
		$decision = MP_Catalog::evaluate_order( $order );
		mpwp_expect( 'managed' === $decision['route'] && 'txcd_10103001' === $decision['items'][0]['tax_code'], 'Inherit mixed override fields.' );
		$variation->set_virtual( false ); $variation->save();
		mpwp_expect( 'blocked' === MP_Catalog::evaluate_order( $order )['route'], 'Physical variation inherited digital eligibility.' );
	} );
	mpwp_case( 'mixed_policy_fees_and_configuration_guard', function () {
		mpwp_options(); $digital = mpwp_product(); $digital = mpwp_save( $digital, mpwp_payload( $digital ) );
		$eligible = mpwp_order( array( $digital ) );
		mpwp_expect( 'managed' === MP_Catalog::evaluate_order( $eligible )['route'], 'Eligible saved order not recognized.' );
		MP_Guard::assert_order_can_start( $eligible ); // Pure routing must not create a payment.
		$physical = mpwp_product( 'simple', false ); $mixed = mpwp_order( array( $digital, $physical ) );
		mpwp_expect( 'blocked' === MP_Catalog::evaluate_order( $mixed )['route'], 'Mixed cart silently fell back.' );
		mpwp_blocked( function () use ( $mixed ) { MP_Guard::assert_order_can_start( $mixed ); }, 'contains items or charges' );
		mpwp_options( 'yes', 'standard', 'no' );
		mpwp_expect( 'blocked' === MP_Catalog::evaluate_order( $mixed )['route'], 'Fallback lacked separate acknowledgement.' );
		mpwp_blocked( function () use ( $mixed ) { MP_Guard::assert_order_can_start( $mixed ); }, 'contains items or charges' );
		mpwp_options( 'yes', 'standard', 'yes' );
		mpwp_expect( 'standard' === MP_Catalog::evaluate_order( $mixed )['route'], 'Explicit whole-cart fallback not honored.' ); MP_Guard::assert_order_can_start( $mixed );
		$fee = new WC_Order_Item_Fee(); $fee->set_name( 'QA service charge' ); $fee->set_total( 1 ); $eligible->add_item( $fee ); $eligible->calculate_totals( false ); $eligible->save();
		mpwp_options(); mpwp_expect( 'blocked' === MP_Catalog::evaluate_order( $eligible )['route'], 'Unsupported fee reached Managed Payments.' );
		mpwp_options( 'yes', 'standard', 'yes' ); mpwp_expect( 'standard' === MP_Catalog::evaluate_order( $eligible )['route'], 'Explicit unsupported-fee fallback failed.' );
	} );
	mpwp_case( 'corrupt_settings_and_safe_messages', function () {
		mpwp_options();
		$filter = function () { return array( 'corrupt' ); }; add_filter( 'pre_option_sahcfwc_managed_payments_enabled', $filter );
		try { mpwp_blocked( function () { MP_Guard::assert_cart_can_start( null ); }, 'finish its Managed Payments configuration' ); }
		finally { remove_filter( 'pre_option_sahcfwc_managed_payments_enabled', $filter ); }
		$filter = function () { throw new RuntimeException( 'private-diagnostic-must-not-leak' ); }; add_filter( 'pre_option_sahcfwc_managed_payments_enabled', $filter );
		try { mpwp_blocked( function () { MP_Guard::assert_cart_can_start( null ); }, 'could not verify' ); }
		finally { remove_filter( 'pre_option_sahcfwc_managed_payments_enabled', $filter ); }
		mpwp_blocked( function () { MP_Guard::assert_decision( new WP_Error( 'private', 'private-diagnostic-must-not-leak' ) ); }, 'could not verify' );
	} );
	mpwp_case( 'product_markup_and_no_provider_requests', function () {
		global $product_object;
		$before = SAHCFWC_MP_Offline_Transport::$attempts;
		$product_object = mpwp_product(); ob_start(); MP_Admin::render_product(); $markup = ob_get_clean();
		mpwp_expect( false !== strpos( $markup, 'Managed Payments eligibility' ), 'Product panel missing.' );
		mpwp_expect( false !== strpos( $markup, 'Digital product tax category' ), 'Human readable category control missing.' );
		mpwp_expect( false !== strpos( $markup, 'sahcfwc_mp_product[nonce]' ), 'Per-product nonce missing.' );
		mpwp_expect( $before === SAHCFWC_MP_Offline_Transport::$attempts, 'Product setup attempted provider traffic.' );
	} );
} catch ( Throwable $error ) { $mpwp_results['suite_error'] = array( 'pass' => false, 'error' => $error->getMessage() ); }
finally {
	if ( $mpwp_transaction ) { $wpdb->query( 'ROLLBACK' ); $mpwp_transaction = false; }
	$_POST = array(); wp_set_current_user( $mpwp_original_user ); wp_cache_flush(); restore_error_handler();
}
$remaining = 0;
foreach ( $mpwp_ids as $id ) {
	$remaining += (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE ID=%d", $id ) );
	$remaining += (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_orders WHERE id=%d", $id ) );
}
$mpwp_results['fixture_rollback'] = array( 'pass' => 0 === $remaining, 'remaining_rows' => $remaining );
$mpwp_results['settings_restored'] = array( 'pass' => $mpwp_original_settings === MP_Settings::policy_settings() );
$mpwp_results['no_php_warnings'] = array( 'pass' => ! $mpwp_warnings, 'warnings' => $mpwp_warnings );
$pass = ! in_array( false, array_column( $mpwp_results, 'pass' ), true );
echo wp_json_encode( array( 'suite' => 'free-managed-payments-wordpress', 'pass' => $pass,
	'storage' => $mpwp_active_storage, 'assertions' => $mpwp_assertions, 'cases' => count( $mpwp_results ), 'denied_bootstrap_provider_attempts' => $mpwp_bootstrap_attempts,
	'results' => $mpwp_results ), JSON_PRETTY_PRINT ) . PHP_EOL;
if ( ! $pass ) { WP_CLI::halt( 1 ); }
