<?php
/** Local free WooCommerce runtime tests. Every database fixture rolls back; Stripe is mocked. */
use SAHCFWC\Classes\SAHCFWC_Managed_Payments_Checkout as MRT_Checkout;
use SAHCFWC\Classes\SAHCFWC_Managed_Payments_Completion as MRT_Managed_Completion;
use SAHCFWC\Classes\SAHCFWC_Managed_Payments_Settings as MRT_Settings;
use SAHCFWC\Classes\SAHCFWC_Payment_Completion as MRT_Completion;
use SAHCFWC\Classes\SAHCFWC_Refunds as MRT_Refunds;
use SAHCFWC\Libraries\Stripe\ApiRequestor as MRT_Api;
use SAHCFWC\Libraries\Stripe\StripeClient as MRT_Client;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! class_exists( 'SAHCFWC_MP_Offline_Transport' )
	|| ! defined( 'WP_HTTP_BLOCK_EXTERNAL' ) || ! WP_HTTP_BLOCK_EXTERNAL || function_exists( 'sahcfwc_fs' )
	|| 'http://127.0.0.1:8888' !== rtrim( home_url(), '/' )
	|| 'sa-hosted-checkout-for-woocommerce' !== basename( rtrim( realpath( SAHCFWC_DIR ), '/\\' ) ) ) {
	throw new RuntimeException( 'Requires local free WordPress and the preloaded Managed Payments deny-all bootstrap.' );
}
foreach ( array( 'managed-payments-checkout', 'managed-payments-completion', 'managed-payments-accounting', 'payment-completion' ) as $mrt_class_file ) {
	require_once SAHCFWC_DIR . '/includes/classes/class-sahcfwc-' . $mrt_class_file . '.php';
}
require_once SAHCFWC_DIR . '/includes/webhooks/class-sahcfwc-stripe-listener.php';
require_once SAHCFWC_DIR . '/includes/classes/class-sahcfwc-refunds.php';
SAHCFWC\Classes\SAHCFWC_Managed_Payments_Accounting::register_hooks();
define( 'SAHCFWC_MP_RUNTIME_TEST', true );
require_once __DIR__ . '/managed-payments-runtime-fixtures.php';

class SAHCFWC_MP_Runtime_Builder {
	use SAHCFWC\Traits\SAHCFWC_Order_Totals;
	use SAHCFWC\Traits\SAHCFWC_Helpers;
	public $sahcfwc_stripe_secret;
	public function __construct( $secret ) { $this->sahcfwc_stripe_secret = $secret; }
	public function create( $order ) { return $this->sahcfwc_create_order_checkout_session( $order, array( 'mode' => 'payment', 'success_url' => home_url(), 'cancel_url' => home_url() ) ); }
}

$mrt_requested_storage = getenv( 'SAHCFWC_TEST_STORAGE' );
if ( in_array( $mrt_requested_storage, array( 'cpt', 'hpos' ), true ) ) {
	add_filter( 'pre_option_woocommerce_custom_orders_table_enabled', function () use ( $mrt_requested_storage ) { return 'hpos' === $mrt_requested_storage ? 'yes' : 'no'; }, PHP_INT_MAX );
	add_filter( 'pre_option_woocommerce_custom_orders_table_data_sync_enabled', function () { return 'no'; }, PHP_INT_MAX );
}
$mrt_active_storage = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ? 'hpos' : 'cpt';
if ( $mrt_requested_storage && $mrt_requested_storage !== $mrt_active_storage ) { throw new RuntimeException( 'Requested storage was not selected.' ); }

global $wpdb, $mrt_options, $mrt_base, $mrt_http, $mrt_assertions, $mrt_results, $mrt_ids;
$mrt_assertions = 0; $mrt_results = array(); $mrt_ids = array();
$mrt_before_settings = MRT_Settings::policy_settings();
$mrt_bootstrap_attempts = SAHCFWC_MP_Offline_Transport::$attempts;
$mrt_base = array(
	'sahcfwc_managed_payments_enabled' => 'yes', 'sahcfwc_managed_payments_merchant_attested' => 'yes',
	'sahcfwc_managed_payments_mixed_policy' => 'block', 'sahcfwc_managed_payments_standard_fallback_opt_in' => 'no',
	'sahcfwc_stripe_webhook_key' => implode( '_', array( 'whsec', 'offlineRuntimeOnly' ) ),
	'sahcfwc_stripe_checkout_type' => 'hosted', 'sahcfwc_stripe_adjustment_quantity' => 'yes',
	'sahcfwc_stripe_quantity_maximum' => 10, 'sahcfwc_api_key_type' => 'standard',
	'sahcfwc_stripe_test_secret_key' => implode( '_', array( 'sk', 'test', 'offlineRuntimeOnly' ) ),
	'sahcfwc_stripe_test_public_key' => implode( '_', array( 'pk', 'test', 'offlineRuntimeOnly' ) ),
	'sahcfwc_stripe_branding_enabled' => 'no', 'woocommerce_calc_taxes' => 'yes',
	'woocommerce_prices_include_tax' => 'no', 'woocommerce_manage_stock' => 'yes',
	'woocommerce_hold_stock_minutes' => 1,
	'sahcfwc_stripe_embedded_page_id' => 0, 'sahcfwc_stripe_auto_embedded_page_id' => 0,
);
$mrt_options = $mrt_base; $mrt_filters = array();
foreach ( array_keys( $mrt_base ) as $name ) {
	$mrt_filters[$name] = function () use ( $name ) { global $mrt_options; return $mrt_options[$name]; };
	add_filter( 'pre_option_' . $name, $mrt_filters[$name], PHP_INT_MAX );
}

function mrt_expect( $condition, $message ) {
	global $mrt_assertions; ++$mrt_assertions;
	if ( ! $condition ) { throw new RuntimeException( $message ); }
}
function mrt_case( $name, $callback ) {
	global $mrt_options, $mrt_base, $mrt_http, $mrt_results;
	$mrt_options = $mrt_base; $mrt_http = new SAHCFWC_MP_Runtime_HTTP(); MRT_Api::setHttpClient( $mrt_http );
	try { $callback(); $mrt_results[$name] = array( 'pass' => true ); }
	catch ( Throwable $error ) { $mrt_results[$name] = array( 'pass' => false, 'error' => $error->getMessage() ); }
	$mrt_results[$name]['mock_requests'] = count( $mrt_http->requests );
}
function mrt_order( $id ) {
	return MRT_Completion::with_order_lock( $id, function ( $order ) { return $order; } );
}
function mrt_create( $order, $secret = null ) {
	global $mrt_options;
	$secret = null === $secret ? $mrt_options['sahcfwc_stripe_test_secret_key'] : $secret;
	return MRT_Completion::with_order_lock( $order->get_id(), function ( $fresh ) use ( $secret ) { return MRT_Checkout::maybe_create( $fresh, $secret ); } );
}
function mrt_client() { global $mrt_options; return new MRT_Client( $mrt_options['sahcfwc_stripe_test_secret_key'] ); }
function mrt_fixture( $quantity = 1, $discount = 0, $inclusive = false, $virtual = true ) {
	global $mrt_ids;
	$p = new WC_Product_Simple(); $p->set_name( 'MP runtime transaction fixture ' . wp_generate_uuid4() );
	$p->set_status( 'publish' ); $p->set_virtual( $virtual ); $p->set_regular_price( '10' ); $p->set_price( '10' );
	$p->set_tax_status( 'none' ); $p->set_manage_stock( true ); $p->set_stock_quantity( 100 ); $p->set_backorders( 'no' );
	$p->update_meta_data( '_sahcfwc_mp_mode', 'enabled' ); $p->update_meta_data( '_sahcfwc_mp_tax_code', 'txcd_10202003' );
	$p->update_meta_data( '_sahcfwc_mp_eligibility_attested', 'yes' ); $p->save(); $mrt_ids[] = $p->get_id();
	$o = new WC_Order(); $o->set_status( 'pending' ); $o->set_currency( 'USD' ); $o->set_prices_include_tax( $inclusive );
	$o->set_payment_method( MRT_Completion::GATEWAY ); $o->set_billing_email( 'mp-runtime@example.invalid' );
	$o->add_product( $p, $quantity, array( 'subtotal' => 10 * $quantity, 'total' => 10 * $quantity - $discount ) );
	if ( $discount ) {
		$coupon = new WC_Coupon(); $coupon->set_code( 'mp-runtime-' . wp_generate_uuid4() );
		$coupon->set_discount_type( 'fixed_cart' ); $coupon->set_amount( $discount ); $coupon->save(); $mrt_ids[] = $coupon->get_id();
		$line = new WC_Order_Item_Coupon(); $line->set_code( $coupon->get_code() ); $line->set_discount( $discount ); $line->set_discount_tax( 0 ); $o->add_item( $line );
	}
	$o->calculate_totals( false ); $o->save(); $mrt_ids[] = $o->get_id();
	return array( $o, $p );
}
function mrt_error( $callback, $message ) {
	try { $result = $callback(); } catch ( Throwable $error ) { mrt_expect( true, $message ); return; }
	mrt_expect( is_wp_error( $result ), $message );
}
function mrt_limited_coupon( $order ) {
	$codes = $order->get_coupon_codes(); $coupon = new WC_Coupon( reset( $codes ) );
	$coupon->set_usage_limit( 1 ); $coupon->set_usage_limit_per_user( 1 ); $coupon->save();
	return $coupon;
}
function mrt_coupon_holds( $order, $coupon ) {
	$store = $order->get_data_store();
	return array( $store->get_coupon_held_keys( $order, $coupon->get_id() ), $store->get_coupon_held_keys_for_users( $order, $coupon->get_id() ) );
}
function mrt_webhook( $type, $object, $valid = true, $livemode = false ) {
	global $mrt_options;
	$body = wp_json_encode( array( 'id' => 'evt_mprt_' . wp_generate_uuid4(), 'object' => 'event', 'type' => $type,
		'livemode' => $livemode, 'created' => time(), 'data' => array( 'object' => $object ) ) );
	$stamp = time(); $signature = hash_hmac( 'sha256', $stamp . '.' . $body, $valid ? $mrt_options['sahcfwc_stripe_webhook_key'] : 'wrong-signing-secret' );
	$request = new WP_REST_Request( 'POST', '/offline-webhook-callback' ); $request->set_body( $body );
	$request->set_header( 'stripe-signature', 't=' . $stamp . ',v1=' . $signature );
	$listener = new SAHCFWC\Webhooks\SAHCFWC_Stripe_Listener();
	return $listener->sahcfwc_application_webhook_callback( $request );
}
function mrt_native_totals( $order, $net, $tax, $gross ) {
	$currency = $order->get_currency(); $sum_net = 0; $sum_tax = 0;
	foreach ( $order->get_items() as $line ) {
		$sum_net += SAHCFWC\Classes\SAHCFWC_Money::to_minor( $line->get_total(), $currency );
		$sum_tax += SAHCFWC\Classes\SAHCFWC_Money::to_minor( $line->get_total_tax(), $currency );
	}
	mrt_expect( $net === $sum_net && $tax === $sum_tax, 'Native product net/tax totals differ from verified Stripe totals.' );
	mrt_expect( $tax === SAHCFWC\Classes\SAHCFWC_Money::to_minor( $order->get_total_tax(), $currency ), 'Native order tax differs.' );
	mrt_expect( $gross === SAHCFWC\Classes\SAHCFWC_Money::to_minor( $order->get_total(), $currency ), 'Native order gross differs.' );
	mrt_expect( 0 === count( $order->get_items( 'fee' ) ), 'Tax was represented as a fee.' );
}

$mrt_transaction = false; $mrt_warnings = array();
$mrt_log_handler = new SAHCFWC_MP_Runtime_Log_Handler(); $mrt_logger = new WC_Logger( array( $mrt_log_handler ) );
$mrt_log_filter = function () use ( $mrt_logger ) { return $mrt_logger; };
add_filter( 'woocommerce_logging_class', $mrt_log_filter, PHP_INT_MAX );
$mrt_tables = array( $wpdb->posts, $wpdb->postmeta, $wpdb->options, $wpdb->prefix . 'wc_orders', $wpdb->prefix . 'wc_orders_meta',
	$wpdb->prefix . 'wc_order_addresses', $wpdb->prefix . 'wc_order_operational_data', $wpdb->prefix . 'woocommerce_order_items',
	$wpdb->prefix . 'woocommerce_order_itemmeta', $wpdb->prefix . 'wc_reserved_stock' );
$mrt_counts = function () use ( $wpdb, $mrt_tables ) { $r = array(); foreach ( $mrt_tables as $table ) { $r[$table] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `$table`" ); } return $r; };
$mrt_before_counts = $mrt_counts();
set_error_handler( function ( $severity, $message ) use ( &$mrt_warnings ) { if ( error_reporting() & $severity ) { $mrt_warnings[] = $message; } return false; } );
register_shutdown_function( function () use ( &$mrt_transaction, $wpdb ) { if ( $mrt_transaction ) { $wpdb->query( 'ROLLBACK' ); } } );
try {
	foreach ( $wpdb->get_results( 'SHOW TABLE STATUS', ARRAY_A ) as $table ) {
		if ( 0 === strpos( $table['Name'], $wpdb->prefix ) && in_array( $table['Engine'], array( 'MyISAM', 'MEMORY' ), true ) ) { throw new RuntimeException( 'Transactional database required.' ); }
	}
	$wpdb->query( 'START TRANSACTION' ); $mrt_transaction = true;
	mrt_case( 'three_experiences_create_frozen_fixed_quantity_requests', function () {
		global $mrt_options, $mrt_http, $mrt_ids;
		$page = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'MP runtime payment fixture', 'post_content' => '[sahcfwc_checkout]' ) ); $mrt_ids[] = $page;
		$mrt_options['sahcfwc_stripe_auto_embedded_page_id'] = $page;
		foreach ( array( 'hosted', 'embedded_page', 'embedded_popup' ) as $experience ) {
			$mrt_options['sahcfwc_stripe_checkout_type'] = $experience; list( $order ) = mrt_fixture( 3, 3 );
			$session = mrt_create( $order ); mrt_expect( is_object( $session ) && ! is_wp_error( $session ), 'Managed Session creation failed.' );
			$saved = mrt_order( $order->get_id() ); $contract = $saved->get_meta( 'sahcfwc_managed_payments_contract', true );
			mrt_expect( 'managed' === $saved->get_meta( 'sahcfwc_payment_model', true ) && $contract['snapshot']['experience'] === $experience, 'Payment model or presentation not bound.' );
			mrt_expect( $contract['amount_minor'] === 2700 && 'exclusive' === $contract['snapshot']['tax_behavior'], 'Woo discount or tax behavior changed.' );
			mrt_expect( 'no' !== $mrt_options['sahcfwc_stripe_adjustment_quantity'] && ! isset( $contract['request_params']['line_items'][0]['adjustable_quantity'] ), 'MP inherited ordinary quantity adjustment.' );
			mrt_expect( ! array_intersect_key( $contract['request_params'], array_flip( array( 'automatic_tax', 'shipping_options', 'discounts', 'payment_method_types', 'payment_method_options', 'payment_method_configuration' ) ) ), 'Unsupported ordinary parameters leaked.' );
			mrt_expect( ( 'hosted' === $experience ? 'hosted' : 'embedded' ) === $session->ui_mode, 'Wrong provider UI mode.' );
			mrt_expect( true === MRT_Checkout::validate_source( $saved, $contract ), 'Initial saved source failed integrity.' );
		}
		mrt_expect( 3 === count( $mrt_http->sessions ) && 3 === count( $mrt_http->posts() ), 'Creation made unexpected extra sessions.' );
	} );
	mrt_case( 'disabled_standard_and_mixed_routing_never_call_provider', function () {
		global $mrt_options, $mrt_http; list( $order ) = mrt_fixture();
		$mrt_options['sahcfwc_managed_payments_enabled'] = 'no'; mrt_expect( false === mrt_create( $order ), 'Disabled MP did not defer to standard.' );
		$mrt_options['sahcfwc_managed_payments_enabled'] = 'yes'; list( $physical ) = mrt_fixture( 1, 0, false, false );
		$eligible_items = $order->get_items(); $eligible_item = reset( $eligible_items );
		$physical->add_product( wc_get_product( $eligible_item->get_product_id() ), 1 ); $physical->calculate_totals( false ); $physical->save();
		mrt_error( function () use ( $physical ) { return mrt_create( $physical ); }, 'Ineligible product did not block.' );
		$mrt_options['sahcfwc_managed_payments_mixed_policy'] = 'standard'; $mrt_options['sahcfwc_managed_payments_standard_fallback_opt_in'] = 'yes';
		mrt_expect( false === mrt_create( $physical ), 'Explicit whole-order standard fallback failed.' );
		mrt_expect( ! $mrt_http->requests, 'Routing-only decisions called Stripe.' );
	} );
	mrt_case( 'shared_builder_dispatches_managed_without_ordinary_parameters', function () {
		global $mrt_options, $mrt_http; list( $order ) = mrt_fixture( 2, 1 ); $builder = new SAHCFWC_MP_Runtime_Builder( $mrt_options['sahcfwc_stripe_test_secret_key'] );
		$session = $builder->create( $order ); $saved = mrt_order( $order->get_id() ); $params = $mrt_http->posts()[0]['params'];
		mrt_expect( is_object( $session ) && 'managed' === $saved->get_meta( 'sahcfwc_payment_model', true ) && 1 === count( $mrt_http->posts() ), 'Shared checkout builder did not dispatch to one Managed Payments request.' );
		mrt_expect( isset( $params['managed_payments']['enabled'] ) && ! array_intersect_key( $params, array_flip( array( 'payment_method_types', 'discounts', 'shipping_options' ) ) ), 'Shared builder leaked ordinary checkout options.' );
	} );
	mrt_case( 'ordinary_open_is_preserved_and_confirmed_expired_reroutes_to_managed', function () {
		global $mrt_options, $mrt_http; list( $order ) = mrt_fixture(); $mrt_http->allow_standard = true;
		$mrt_options['sahcfwc_managed_payments_enabled'] = 'no'; $mrt_options['sahcfwc_stripe_adjustment_quantity'] = 'no';
		$builder = new SAHCFWC_MP_Runtime_Builder( $mrt_options['sahcfwc_stripe_test_secret_key'] ); $ordinary = $builder->create( $order );
		mrt_expect( ! isset( $mrt_http->posts()[0]['params']['managed_payments'] ), 'Ordinary fixture unexpectedly used Managed Payments.' );
		$mrt_options['sahcfwc_managed_payments_enabled'] = 'yes'; $open = $builder->create( mrt_order( $order->get_id() ) );
		mrt_expect( $open->id === $ordinary->id && 1 === count( $mrt_http->posts() ), 'Enabling MP replaced an already payable ordinary Session.' );
		$mrt_http->sessions[$ordinary->id]['status'] = 'expired'; $managed = $builder->create( mrt_order( $order->get_id() ) );
		mrt_expect( $managed->id !== $ordinary->id && 'managed' === mrt_order( $order->get_id() )->get_meta( 'sahcfwc_payment_model', true ) && 2 === count( $mrt_http->posts() ), 'Proven ordinary expiry did not route a new attempt through current MP policy.' );
		mrt_expect( isset( $mrt_http->posts()[1]['params']['managed_payments']['enabled'] ), 'Replacement Session remained ordinary after MP was enabled.' );
	} );
	mrt_case( 'missing_durable_contract_prevents_first_provider_post', function () {
		global $mrt_http; list( $order ) = mrt_fixture(); $fired = false;
		$drop = function ( $saved ) use ( $order, &$fired ) {
			if ( ! $fired && $saved instanceof WC_Order && $saved->get_id() === $order->get_id() && $saved->get_meta( 'sahcfwc_managed_payments_contract', true ) ) {
				$fired = true; $copy = new WC_Order( $saved->get_id() ); $copy->read_meta_data( true ); $copy->delete_meta_data( 'sahcfwc_managed_payments_contract' ); $copy->save_meta_data();
			}
		};
		add_action( 'woocommerce_after_order_object_save', $drop, PHP_INT_MAX );
		try { mrt_error( function () use ( $order ) { return mrt_create( $order ); }, 'Non-durable contract was used for a provider request.' ); }
		finally { remove_action( 'woocommerce_after_order_object_save', $drop, PHP_INT_MAX ); }
		mrt_expect( $fired && ! $mrt_http->posts() && ! mrt_order( $order->get_id() )->get_meta( 'sahcfwc_managed_payments_contract', true ), 'Creation failed to verify the persisted contract before first POST.' );
	} );
	mrt_case( 'lost_session_id_persistence_replays_original_idempotency_not_new_payment', function () {
		global $mrt_http; list( $order ) = mrt_fixture(); $fired = false;
		$drop = function ( $saved ) use ( $order, &$fired ) {
			if ( ! $fired && $saved instanceof WC_Order && $saved->get_id() === $order->get_id() && $saved->get_meta( 'sahcfwc_stripe_checkout_session_id', true ) ) {
				$fired = true; $copy = new WC_Order( $saved->get_id() ); $copy->read_meta_data( true ); $copy->delete_meta_data( 'sahcfwc_stripe_checkout_session_id' ); $copy->save_meta_data();
			}
		};
		add_action( 'woocommerce_after_order_object_save', $drop, PHP_INT_MAX );
		try { mrt_error( function () use ( $order ) { return mrt_create( $order ); }, 'Lost Session ID persistence was not detected.' ); }
		finally { remove_action( 'woocommerce_after_order_object_save', $drop, PHP_INT_MAX ); }
		mrt_expect( $fired && 1 === count( $mrt_http->sessions ) && 1 === count( $mrt_http->posts() ), 'Session persistence-loss fixture did not create exactly one uncertain payment.' );
		$recovered = mrt_create( $order ); $posts = $mrt_http->posts();
		mrt_expect( 1 === count( $mrt_http->sessions ) && 2 === count( $posts ) && $posts[0]['key'] === $posts[1]['key'] && $posts[0]['params'] === $posts[1]['params'], 'Lost Session ID led to a second payable attempt.' );
		mrt_expect( $recovered->id === mrt_order( $order->get_id() )->get_meta( 'sahcfwc_stripe_checkout_session_id', true ), 'Recovered Session ID was not durably saved.' );
	} );
	mrt_case( 'ordinary_existing_attempt_cannot_switch_payment_models', function () {
		global $mrt_http; list( $order ) = mrt_fixture();
		$order->update_meta_data( 'sahcfwc_checkout_payload_hash', str_repeat( 'a', 64 ) ); $order->save();
		mrt_expect( false === mrt_create( $order ), 'Uncertain ordinary attempt switched to MP.' );
		mrt_expect( ! $mrt_http->requests && ! mrt_order( $order->get_id() )->get_meta( 'sahcfwc_managed_payments_contract', true ), 'Ordinary attempt changed.' );
	} );
	mrt_case( 'saved_open_session_survives_settings_changes', function () {
		global $mrt_http, $mrt_options; list( $order ) = mrt_fixture(); $first = mrt_create( $order );
		$mrt_options['sahcfwc_managed_payments_enabled'] = 'no'; $mrt_options['sahcfwc_stripe_checkout_type'] = 'embedded_popup';
		$again = mrt_create( $order ); mrt_expect( $first->id === $again->id && 1 === count( $mrt_http->posts() ), 'Saved open Session was replaced after settings changed.' );
	} );
	mrt_case( 'lost_response_replays_exact_contract_once', function () {
		global $mrt_http, $mrt_options; list( $order ) = mrt_fixture( 3, 2.99 ); $mrt_http->lose_response = true;
		mrt_error( function () use ( $order ) { return mrt_create( $order ); }, 'Lost response was not surfaced.' );
		mrt_expect( 1 === count( $mrt_http->sessions ) && ! mrt_order( $order->get_id() )->get_meta( 'sahcfwc_stripe_checkout_session_id', true ), 'Lost response fixture was not uncertain.' );
		$mrt_options['sahcfwc_managed_payments_enabled'] = 'no'; $mrt_options['sahcfwc_stripe_checkout_type'] = 'embedded_page';
		$recovered = mrt_create( $order ); $posts = $mrt_http->posts();
		mrt_expect( 1 === count( $mrt_http->sessions ) && 2 === count( $posts ) && $posts[0]['key'] === $posts[1]['key'] && $posts[0]['params'] === $posts[1]['params'], 'Uncertain retry changed request or created another Session.' );
		mrt_expect( $recovered->id === array_keys( $mrt_http->sessions )[0], 'Wrong recovered Session.' );
	} );
	mrt_case( 'changed_credentials_and_source_block_uncertain_retry', function () {
		global $mrt_http; list( $order ) = mrt_fixture(); $mrt_http->lose_response = true;
		mrt_error( function () use ( $order ) { return mrt_create( $order ); }, 'Expected lost response.' );
		$count = count( $mrt_http->requests );
		mrt_error( function () use ( $order ) { return mrt_create( $order, implode( '_', array( 'sk', 'test', 'differentOfflineKey' ) ) ); }, 'Changed credentials were accepted.' );
		$fresh = mrt_order( $order->get_id() ); $items = $fresh->get_items(); $item = reset( $items ); $item->set_total( 9 ); $item->save();
		mrt_error( function () use ( $fresh ) { return mrt_create( $fresh ); }, 'Edited source was accepted.' );
		mrt_expect( $count === count( $mrt_http->requests ) && 1 === count( $mrt_http->sessions ), 'Unsafe retry contacted provider.' );
	} );
	mrt_case( 'limited_coupon_reservation_covers_session_and_is_not_renewed_on_replay', function () {
		global $mrt_http; list( $order ) = mrt_fixture( 1, 1 ); $coupon = mrt_limited_coupon( $order ); $mrt_http->lose_response = true;
		mrt_error( function () use ( $order ) { return mrt_create( $order ); }, 'Expected uncertain Managed Payments creation.' );
		$fresh = mrt_order( $order->get_id() ); $contract = $fresh->get_meta( 'sahcfwc_managed_payments_contract', true ); $holds = mrt_coupon_holds( $fresh, $coupon );
		mrt_expect( is_array( $contract ) && 1 === count( $mrt_http->sessions ), 'Limited coupon prevented valid creation.' );
		foreach ( $holds as $key ) {
			mrt_expect( is_string( $key ) && 1 === preg_match( '/^_(?:coupon_held|maybe_used_by)_([0-9]+)_/', $key, $match ), 'Limited coupon reservation is missing.' );
			mrt_expect( (int) $match[1] >= $contract['snapshot']['expires_at'] + 300 && metadata_exists( 'post', $coupon->get_id(), $key ), 'Coupon reservation expires before payable Session plus grace.' );
		}
		$recovered = mrt_create( $order );
		mrt_expect( $holds === mrt_coupon_holds( mrt_order( $order->get_id() ), $coupon ), 'Uncertain retry renewed coupon reservations.' );
		$paid = $mrt_http->finish( $recovered->id ); MRT_Completion::complete( $order->get_id(), $paid, mrt_client() ); MRT_Completion::complete( $order->get_id(), $paid, mrt_client() );
		$used = new WC_Coupon( $coupon->get_id() );
		mrt_expect( 1 === $used->get_usage_count(), 'Duplicate completion consumed limited coupon more than once.' );
		foreach ( $holds as $key ) { mrt_expect( ! metadata_exists( 'post', $coupon->get_id(), $key ), 'Payment left tentative coupon reservations.' ); }
	} );
	mrt_case( 'per_customer_coupon_without_identity_is_blocked_before_provider', function () {
		global $mrt_http; list( $order ) = mrt_fixture( 1, 1 ); mrt_limited_coupon( $order );
		$order->set_customer_id( 0 ); $order->set_billing_email( '' ); $order->save();
		mrt_error( function () use ( $order ) { return mrt_create( $order ); }, 'Unidentified customer used a per-customer-limited coupon.' );
		mrt_expect( ! $mrt_http->requests, 'Unidentified limited coupon reached the provider.' );
	} );
	mrt_case( 'coupon_identity_preserves_known_email_and_rejects_saved_identity_changes', function () {
		global $mrt_http; list( $order ) = mrt_fixture( 1, 1 ); $coupon = mrt_limited_coupon( $order ); $s = mrt_create( $order ); $mrt_http->finish( $s->id );
		$mrt_http->sessions[$s->id]['customer_details']['email'] = 'changed-receipt@example.invalid';
		$done = MRT_Completion::complete( $order->get_id(), $mrt_http->session( $s->id ), mrt_client() ); $used = new WC_Coupon( $coupon->get_id() );
		mrt_expect( $done instanceof WC_Order && $done->is_paid() && 'mp-runtime@example.invalid' === $done->get_billing_email(), 'Stripe receipt email replaced the reserved coupon identity.' );
		mrt_expect( 1 === $used->get_usage_count() && in_array( 'mp-runtime@example.invalid', $used->get_used_by(), true ) && ! in_array( 'changed-receipt@example.invalid', $used->get_used_by(), true ), 'Coupon usage was recorded against an unreserved alias.' );
		list( $other, $product ) = mrt_fixture( 1, 1 ); mrt_limited_coupon( $other ); $s = mrt_create( $other ); $paid = $mrt_http->finish( $s->id );
		$edited = mrt_order( $other->get_id() ); $edited->set_billing_email( 'manually-changed@example.invalid' ); $edited->save();
		$result = MRT_Completion::complete( $other->get_id(), $paid, mrt_client() );
		mrt_expect( is_wp_error( $result ) && ! mrt_order( $other->get_id() )->is_paid() && 100 === wc_get_product( $product->get_id() )->get_stock_quantity(), 'Saved coupon identity change was silently accepted.' );
	} );
	mrt_case( 'limited_coupon_cannot_be_reserved_by_two_payable_orders', function () {
		global $mrt_http; list( $first ) = mrt_fixture( 1, 1 ); $coupon = mrt_limited_coupon( $first ); mrt_create( $first );
		$held = mrt_coupon_holds( mrt_order( $first->get_id() ), $coupon );
		mrt_expect( is_string( $held[0] ) && metadata_exists( 'post', $coupon->get_id(), $held[0] ) && 1 === ( new WC_Coupon( $coupon->get_id() ) )->get_usage_limit(), 'First order did not reserve the sole available coupon use.' );
		list( $second ) = mrt_fixture( 1, 1 ); foreach ( $second->get_items( 'coupon' ) as $line ) { $second->remove_item( $line->get_id() ); }
		$shared_line = new WC_Order_Item_Coupon(); $shared_line->set_code( $coupon->get_code() ); $shared_line->set_discount( 1 ); $shared_line->set_discount_tax( 0 ); $second->add_item( $shared_line );
		$second->save(); $before = count( $mrt_http->posts() );
		$second = mrt_order( $second->get_id() ); mrt_expect( array( $coupon->get_code() ) === $second->get_coupon_codes(), 'Competing fixture did not retain the shared coupon code.' );
		mrt_expect( ! $second->get_data_store()->get_recorded_coupon_usage_counts( $second ), 'Competing fixture already recorded its coupon use.' );
		mrt_error( function () use ( $second ) { return mrt_create( $second ); }, 'Two payable orders reserved the final available coupon use.' );
		mrt_expect( $before === count( $mrt_http->posts() ) && 1 === count( $mrt_http->sessions ), 'Competing coupon order reached the provider.' );
	} );
	mrt_case( 'missing_or_expired_coupon_holds_block_uncertain_replay_and_completion', function () {
		global $mrt_http;
		foreach ( array( 'missing', 'expired' ) as $failure ) {
			list( $order ) = mrt_fixture( 1, 1 ); $coupon = mrt_limited_coupon( $order ); $mrt_http->lose_response = true;
			mrt_error( function () use ( $order ) { return mrt_create( $order ); }, 'Expected uncertain request before hold corruption.' );
			$fresh = mrt_order( $order->get_id() ); $holds = mrt_coupon_holds( $fresh, $coupon );
			mrt_expect( is_string( $holds[0] ) && metadata_exists( 'post', $coupon->get_id(), $holds[0] ), 'Fixture lacks global coupon hold.' );
			delete_post_meta( $coupon->get_id(), $holds[0] );
			if ( 'expired' === $failure ) {
				$expired = '_coupon_held_' . ( time() - 10 ) . '_xxyyzz'; add_post_meta( $coupon->get_id(), $expired, '' );
				$registry = $fresh->get_meta( 'sahcfwc_mp_coupon_holds', true ); $registry['global'][$coupon->get_id()] = $expired;
				$fresh->update_meta_data( 'sahcfwc_mp_coupon_holds', $registry );
				$fresh->get_data_store()->set_coupon_held_keys( $fresh, array( $coupon->get_id() => $expired ), array( $coupon->get_id() => $holds[1] ) ); $fresh->save();
			}
			$before = count( $mrt_http->posts() ); mrt_error( function () use ( $fresh ) { return mrt_create( $fresh ); }, 'Unsafe coupon reservation replayed an uncertain payment.' );
			mrt_expect( $before === count( $mrt_http->posts() ), 'Broken coupon reservation was detected after a replay POST.' );
			$ids = array_keys( $mrt_http->sessions ); $id = end( $ids ); $fresh = mrt_order( $order->get_id() ); $fresh->update_meta_data( 'sahcfwc_stripe_checkout_session_id', $id ); $fresh->save();
			$paid = $mrt_http->finish( $id ); $result = MRT_Completion::complete( $order->get_id(), $paid, mrt_client() );
			mrt_expect( is_wp_error( $result ) && ! mrt_order( $order->get_id() )->is_paid(), 'Paid response bypassed a broken coupon reservation.' );
		}
	} );
	mrt_case( 'confirmed_expiry_requires_new_generation_not_parallel_payment', function () {
		global $mrt_http; list( $order ) = mrt_fixture(); $first = mrt_create( $order );
		$mrt_http->sessions[$first->id]['status'] = 'expired'; $second = mrt_create( $order ); $posts = $mrt_http->posts();
		mrt_expect( $first->id !== $second->id && 2 === count( $posts ) && $posts[0]['key'] !== $posts[1]['key'], 'Terminal Session did not get a distinct generation.' );
		mrt_expect( 1 === count( array_filter( $mrt_http->sessions, function ( $s ) { return 'open' === $s['status']; } ) ), 'Parallel payable sessions were created.' );
	} );
	mrt_case( 'old_uncertain_request_cannot_replay_after_provider_idempotency_retention', function () {
		global $mrt_http; list( $order ) = mrt_fixture(); $mrt_http->lose_response = true;
		mrt_error( function () use ( $order ) { return mrt_create( $order ); }, 'Expected lost response.' );
		$fresh = mrt_order( $order->get_id() ); $fresh->update_meta_data( 'sahcfwc_mp_request_started_at', time() - 86401 ); $fresh->save();
		$count = count( $mrt_http->requests ); mrt_error( function () use ( $fresh ) { return mrt_create( $fresh ); }, 'A prunable idempotency key was replayed.' );
		mrt_expect( $count === count( $mrt_http->requests ), 'Old uncertain request reached provider.' );
	} );
	mrt_case( 'inconsistent_saved_order_arithmetic_blocks_before_creation', function () {
		global $mrt_http; list( $order ) = mrt_fixture(); $order->set_total( 99 ); $order->save();
		mrt_error( function () use ( $order ) { return mrt_create( $order ); }, 'Inconsistent saved grand total was silently changed.' );
		mrt_expect( ! $mrt_http->requests, 'Inconsistent saved order reached provider.' );
	} );
	mrt_case( 'inconsistent_coupon_item_tax_and_tax_rows_block_before_creation', function () {
		global $mrt_http;
		$mutations = array(
			'coupon_discount_sum' => function ( $order ) { foreach ( $order->get_items( 'coupon' ) as $line ) { $line->set_discount( 2 ); $line->save(); } },
			'item_tax_sum' => function ( $order ) { foreach ( $order->get_items() as $line ) { $line->set_taxes( array( 'subtotal' => array( 0 => '1.00' ), 'total' => array( 0 => '1.00' ) ) ); $line->save(); } },
			'tax_row_sum' => function ( $order ) { $tax = new WC_Order_Item_Tax(); $tax->set_rate_id( 0 ); $tax->set_name( 'Original tax fixture' ); $tax->set_tax_total( 1 ); $order->add_item( $tax ); $order->save(); },
		);
		foreach ( $mutations as $name => $mutation ) {
			list( $order ) = mrt_fixture( 1, 1 ); $mutation( $order );
			mrt_error( function () use ( $order ) { return mrt_create( $order ); }, 'Inconsistent original financial source accepted: ' . $name );
			mrt_expect( ! $mrt_http->requests, 'Corrupt original financial source reached provider: ' . $name );
		}
	} );
	mrt_case( 'exclusive_discounted_payment_native_taxes_duplicate_stock', function () {
		global $mrt_http; list( $order, $product ) = mrt_fixture( 3, 3 ); $s = mrt_create( $order ); $paid = $mrt_http->finish( $s->id );
		$done = MRT_Completion::complete( $order->get_id(), $paid, mrt_client() );
		mrt_expect( $done instanceof WC_Order && $done->is_paid(), 'Verified paid Session did not complete Woo order.' );
		mrt_native_totals( $done, 2700, 540, 3240 ); mrt_expect( 3.0 === (float) $done->get_discount_total(), 'Woo coupon discount was lost.' );
		mrt_expect( 97 === wc_get_product( $product->get_id() )->get_stock_quantity(), 'Paid quantity stock reduction was incorrect.' );
		$again = MRT_Completion::complete( $order->get_id(), $paid, mrt_client() );
		mrt_expect( $again instanceof WC_Order && 97 === wc_get_product( $product->get_id() )->get_stock_quantity() && 1 === count( $again->get_items( 'tax' ) ), 'Duplicate completion duplicated tax or stock.' );
		$ledger = $again->get_meta( 'sahcfwc_mp_final_ledger', true );
		mrt_expect( is_array( $ledger ) && 'unconfirmed' === $ledger['tax_responsibility'], 'Tax liability inferred without remittance evidence.' );
	} );
	mrt_case( 'inclusive_payment_preserves_gross_and_native_revenue', function () {
		global $mrt_http; list( $order ) = mrt_fixture( 1, 0, true ); $s = mrt_create( $order ); $paid = $mrt_http->finish( $s->id );
		$done = MRT_Completion::complete( $order->get_id(), $paid, mrt_client() );
		mrt_expect( $done instanceof WC_Order && $done->is_paid(), 'Inclusive payment failed.' ); mrt_native_totals( $done, 833, 167, 1000 );
	} );
	mrt_case( 'original_woo_tax_is_replaced_and_inclusive_coupon_gross_is_preserved', function () {
		global $mrt_http;
		foreach ( array( false, true ) as $inclusive ) {
			list( $order ) = mrt_fixture( 1, $inclusive ? 3.33 : 0, $inclusive );
			foreach ( $order->get_items() as $line ) {
				$line->set_subtotal( $inclusive ? '11.11' : '10.00' ); $line->set_total( $inclusive ? '8.33' : '10.00' );
				$line->set_taxes( array( 'subtotal' => array( 0 => $inclusive ? '2.22' : '1.50' ), 'total' => array( 0 => $inclusive ? '1.67' : '1.50' ) ) );
			}
			foreach ( $order->get_items( 'coupon' ) as $line ) { $line->set_discount( '2.78' ); $line->set_discount_tax( '0.55' ); }
			$tax = new WC_Order_Item_Tax(); $tax->set_rate_id( 0 ); $tax->set_name( 'Original Woo tax fixture' ); $tax->set_tax_total( $inclusive ? '1.67' : '1.50' ); $order->add_item( $tax );
			$order->set_cart_tax( $inclusive ? '1.67' : '1.50' ); $order->set_discount_total( $inclusive ? '2.78' : 0 ); $order->set_discount_tax( $inclusive ? '0.55' : 0 );
			$order->set_total( $inclusive ? '10.00' : '11.50' ); $order->save();
			$s = mrt_create( $order ); $paid = $mrt_http->finish( $s->id ); $done = MRT_Completion::complete( $order->get_id(), $paid, mrt_client() );
			mrt_expect( $done instanceof WC_Order && $done->is_paid(), 'Coherent original Woo tax/coupon source did not complete.' );
			mrt_native_totals( $done, $inclusive ? 833 : 1000, $inclusive ? 167 : 200, $inclusive ? 1000 : 1200 );
			mrt_expect( 1 === count( $done->get_items( 'tax' ) ), 'Original Woo tax was stacked with the verified Stripe customer tax.' );
			if ( $inclusive ) { mrt_expect( 3.33 === (float) $done->get_discount_total() && 0.0 === (float) $done->get_discount_tax(), 'Inclusive coupon gross reduction was not preserved exactly once.' ); }
		}
	} );
	mrt_case( 'split_rounding_lines_recombine_into_one_woo_product', function () {
		global $mrt_http; list( $order, $product ) = mrt_fixture( 3, 2.99 ); $s = mrt_create( $order );
		mrt_expect( 2 === count( $mrt_http->lines[$s->id] ), 'Non-divisible coupon allocation was not split.' );
		$paid = $mrt_http->finish( $s->id ); $done = MRT_Completion::complete( $order->get_id(), $paid, mrt_client() );
		mrt_expect( $done instanceof WC_Order && $done->is_paid() && 1 === count( $done->get_items() ), 'Split provider rows did not recombine.' );
		mrt_native_totals( $done, 2701, 540, 3241 );
		mrt_expect( 97 === wc_get_product( $product->get_id() )->get_stock_quantity() && 2.99 === (float) $done->get_discount_total(), 'Split amount changed quantity or coupon discount.' );
	} );
	mrt_case( 'zero_customer_tax_never_invents_remittance_or_tax_rows', function () {
		global $mrt_http; list( $order ) = mrt_fixture(); $s = mrt_create( $order ); $paid = $mrt_http->finish( $s->id, true, 0 );
		$done = MRT_Completion::complete( $order->get_id(), $paid, mrt_client() );
		mrt_expect( $done instanceof WC_Order && $done->is_paid(), 'Zero customer-tax payment failed.' ); mrt_native_totals( $done, 1000, 0, 1000 );
		mrt_expect( 0 === count( $done->get_items( 'tax' ) ) && 'unconfirmed' === $done->get_meta( 'sahcfwc_mp_final_ledger', true )['tax_responsibility'], 'Zero customer tax was interpreted as remittance evidence.' );
	} );
	mrt_case( 'presentment_currency_does_not_replace_order_currency', function () {
		global $mrt_http; list( $order ) = mrt_fixture(); $s = mrt_create( $order );
		$paid = $mrt_http->finish( $s->id, true, 20, array( 'presentment_currency' => 'eur', 'presentment_amount' => 1099 ) );
		$done = MRT_Completion::complete( $order->get_id(), $paid, mrt_client() );
		mrt_expect( $done instanceof WC_Order && 'USD' === $done->get_currency(), 'Order currency overwritten by presentment currency.' ); mrt_native_totals( $done, 1000, 200, 1200 );
		ob_start(); SAHCFWC\Classes\SAHCFWC_Managed_Payments_Accounting::customer_notice( $done ); $notice = ob_get_clean();
		mrt_expect( false !== strpos( $notice, 'EUR 10.99' ) && false !== strpos( $notice, 'recorded in USD' ), 'Customer receipt omitted verified original presentment or order-currency context.' );
	} );
	mrt_case( 'signed_webhooks_reject_invalid_signature_and_deduplicate', function () {
		global $mrt_http; list( $order, $product ) = mrt_fixture(); $s = mrt_create( $order ); $mrt_http->finish( $s->id );
		$bad = mrt_webhook( 'checkout.session.completed', $mrt_http->sessions[$s->id], false );
		mrt_expect( 400 === $bad->get_status() && ! mrt_order( $order->get_id() )->is_paid(), 'Invalid signature changed order.' );
		$first = mrt_webhook( 'checkout.session.completed', $mrt_http->sessions[$s->id] );
		$duplicate = mrt_webhook( 'checkout.session.completed', $mrt_http->sessions[$s->id] );
		mrt_expect( 200 === $first->get_status() && 200 === $duplicate->get_status() && mrt_order( $order->get_id() )->is_paid(), 'Valid signed delivery failed.' );
		mrt_expect( 99 === wc_get_product( $product->get_id() )->get_stock_quantity(), 'Duplicate webhook changed stock twice.' );
	} );
	mrt_case( 'delayed_submission_then_success_preserves_finalization', function () {
		global $mrt_http; list( $order, $product ) = mrt_fixture(); $s = mrt_create( $order ); $mrt_http->finish( $s->id, false );
		$pending = mrt_webhook( 'checkout.session.completed', $mrt_http->sessions[$s->id] ); $held = mrt_order( $order->get_id() );
		mrt_expect( 200 === $pending->get_status() && $held->has_status( 'on-hold' ) && ! $held->is_paid(), 'Delayed payment was fulfilled or not held.' );
		mrt_native_totals( $held, 1000, 200, 1200 );
		$mrt_http->finish( $s->id, true ); $success = mrt_webhook( 'checkout.session.async_payment_succeeded', $mrt_http->sessions[$s->id] );
		mrt_expect( 200 === $success->get_status() && mrt_order( $order->get_id() )->is_paid(), 'Delayed success failed.' );
		mrt_expect( 99 === wc_get_product( $product->get_id() )->get_stock_quantity(), 'Delayed success reduced stock twice.' );
	} );
	mrt_case( 'delayed_failure_restores_stock_and_late_submit_does_not_resurrect', function () {
		global $mrt_http; list( $order, $product ) = mrt_fixture(); $s = mrt_create( $order ); $mrt_http->finish( $s->id, false );
		mrt_webhook( 'checkout.session.completed', $mrt_http->sessions[$s->id] );
		$mrt_http->intents[$mrt_http->sessions[$s->id]['payment_intent']]['status'] = 'requires_payment_method';
		$failed = mrt_webhook( 'checkout.session.async_payment_failed', $mrt_http->sessions[$s->id] );
		$duplicate = mrt_webhook( 'checkout.session.async_payment_failed', $mrt_http->sessions[$s->id] );
		mrt_expect( 200 === $duplicate->get_status(), 'Duplicate delayed failure was not idempotently acknowledged.' );
		$late = mrt_webhook( 'checkout.session.completed', $mrt_http->sessions[$s->id] ); $fresh = mrt_order( $order->get_id() );
		mrt_expect( 200 === $failed->get_status() && 200 === $late->get_status() && $fresh->has_status( 'failed' ) && ! $fresh->is_paid(), 'Late submit resurrected failed payment.' );
		mrt_expect( 100 === wc_get_product( $product->get_id() )->get_stock_quantity(), 'Failed delayed payment did not restore stock.' );
	} );
	mrt_case( 'provider_binding_line_and_total_tampering_fail_closed', function () {
		global $mrt_http; list( $order ) = mrt_fixture(); $s = mrt_create( $order ); $mrt_http->finish( $s->id );
		$original_session = $mrt_http->sessions[$s->id]; $original_lines = $mrt_http->lines[$s->id];
		$pi = $original_session['payment_intent']; $original_intent = $mrt_http->intents[$pi];
		$mutations = array(
			function () use ( $s ) { global $mrt_http; $mrt_http->sessions[$s->id]['metadata']['sahcfwc_order_binding'] = str_repeat( '0', 64 ); },
			function () use ( $s ) { global $mrt_http; $mrt_http->sessions[$s->id]['currency'] = 'eur'; },
			function () use ( $s ) { global $mrt_http; $mrt_http->sessions[$s->id]['amount_total']++; },
			function () use ( $s ) { global $mrt_http; $mrt_http->sessions[$s->id]['total_details']['amount_shipping'] = 1; },
			function () use ( $s ) { global $mrt_http; $mrt_http->sessions[$s->id]['automatic_tax']['status'] = 'requires_location_inputs'; },
			function () use ( $s ) { global $mrt_http; $mrt_http->sessions[$s->id]['automatic_tax']['status'] = 'failed'; },
			function () use ( $s ) { global $mrt_http; $mrt_http->lines[$s->id][0]['quantity']++; },
			function () use ( $s ) { global $mrt_http; $mrt_http->lines[$s->id][0]['price']['product']['tax_code'] = 'txcd_10000000'; },
			function () use ( $s ) { global $mrt_http; $mrt_http->lines[$s->id][0]['price']['product']['metadata']['sahcfwc_contract_hash'] = str_repeat( '0', 64 ); },
			function () use ( $pi ) { global $mrt_http; $mrt_http->intents[$pi]['amount_received']--; },
			function () use ( $pi ) { global $mrt_http; $mrt_http->intents[$pi]['metadata']['sahcfwc_order_id'] = '999999'; },
			function () { global $mrt_http; $mrt_http->truncated_lines = true; },
		);
		foreach ( $mutations as $mutate ) {
			$mrt_http->sessions[$s->id] = $original_session; $mrt_http->lines[$s->id] = $original_lines; $mrt_http->intents[$pi] = $original_intent; $mrt_http->truncated_lines = false; $mutate();
			$result = MRT_Completion::complete( $order->get_id(), $mrt_http->session( $s->id ), mrt_client() );
			mrt_expect( is_wp_error( $result ) && ! mrt_order( $order->get_id() )->is_paid(), 'Tampered provider data completed order.' );
		}
		mrt_native_totals( mrt_order( $order->get_id() ), 1000, 0, 1000 );
	} );
	mrt_case( 'edited_final_order_rejects_repeated_payment', function () {
		global $mrt_http; list( $order ) = mrt_fixture(); $s = mrt_create( $order ); $paid = $mrt_http->finish( $s->id );
		$done = MRT_Completion::complete( $order->get_id(), $paid, mrt_client() ); mrt_expect( $done instanceof WC_Order, 'Initial completion failed.' );
		$done->set_total( 11 ); $done->save(); $again = MRT_Completion::complete( $order->get_id(), $paid, mrt_client() );
		mrt_expect( is_wp_error( $again ), 'Repeated completion concealed changed final native total.' );
	} );
	mrt_case( 'interrupted_native_write_recovers_journal_without_duplicate_tax_or_stock', function () {
		global $mrt_http; list( $order, $product ) = mrt_fixture(); $s = mrt_create( $order ); $paid = $mrt_http->finish( $s->id ); $fired = false;
		$interrupt = function ( $item ) use ( $order, &$fired ) {
			if ( ! $fired && $item instanceof WC_Order_Item_Product && $item->get_order_id() === $order->get_id() && (float) $item->get_total_tax() > 0 ) {
				$fired = true; throw new RuntimeException( 'Injected interruption after one persisted native item.' );
			}
		};
		add_action( 'woocommerce_after_order_item_object_save', $interrupt, PHP_INT_MAX );
		try { $interrupted = MRT_Completion::complete( $order->get_id(), $paid, mrt_client() ); }
		finally { remove_action( 'woocommerce_after_order_item_object_save', $interrupt, PHP_INT_MAX ); }
		$fresh = mrt_order( $order->get_id() );
		mrt_expect( $fired && is_wp_error( $interrupted ) && ! $fresh->is_paid() && is_array( $fresh->get_meta( 'sahcfwc_mp_finalizing_ledger', true ) ), 'Native-write interruption did not retain a recoverable unpaid journal.' );
		mrt_expect( 100 === wc_get_product( $product->get_id() )->get_stock_quantity(), 'Interrupted financial finalization reduced stock.' );
		$done = MRT_Completion::complete( $order->get_id(), $paid, mrt_client() );
		mrt_expect( $done instanceof WC_Order && $done->is_paid() && ! $done->get_meta( 'sahcfwc_mp_finalizing_ledger', true ), 'Retry did not complete the partial native write.' );
		mrt_native_totals( $done, 1000, 200, 1200 );
		mrt_expect( 1 === count( $done->get_items( 'tax' ) ) && 99 === wc_get_product( $product->get_id() )->get_stock_quantity(), 'Recovery duplicated tax rows or stock reduction.' );
	} );
	mrt_case( 'managed_partial_full_refunds_preserve_native_item_tax_and_stock', function () {
		global $mrt_http; list( $order, $product ) = mrt_fixture(); $s = mrt_create( $order ); $paid = $mrt_http->finish( $s->id );
		$done = MRT_Completion::complete( $order->get_id(), $paid, mrt_client() ); mrt_expect( $done instanceof WC_Order, 'Refund fixture failed completion.' );
		$one = wp_generate_uuid4(); $first = MRT_Refunds::request( $order->get_id(), $one, '3.00' );
		$retry = MRT_Refunds::request( $order->get_id(), $one, '3.00' );
		mrt_expect( is_array( $first ) && ! $first['needs_review'] && '9.00' === $first['remaining_amount'] && is_array( $retry ) && 1 === count( $mrt_http->refund_posts() ), 'Managed partial refund or exact retry failed.' );
		$full = MRT_Refunds::request( $order->get_id(), wp_generate_uuid4(), '9.00' ); $fresh = mrt_order( $order->get_id() );
		mrt_expect( is_array( $full ) && ! $full['needs_review'] && '0.00' === $full['remaining_amount'] && $fresh->has_status( 'refunded' ) && 2 === count( $fresh->get_refunds() ), 'Managed full refund did not reconcile.' );
		mrt_native_totals( $fresh, 1000, 200, 1200 ); mrt_expect( 99 === wc_get_product( $product->get_id() )->get_stock_quantity(), 'Amount-only refund restocked products.' );
		foreach ( $fresh->get_refunds() as $refund ) { mrt_expect( 0 === count( $refund->get_items( array( 'line_item', 'tax', 'shipping', 'fee' ) ) ), 'Amount-only refund invented item/tax allocation.' ); }
		mrt_expect( true === $full['tax_reconciliation_required'], 'Managed refund omitted reconciliation disclosure.' );
	} );
	mrt_case( 'external_managed_refund_signed_event_is_get_only_and_idempotent', function () {
		global $mrt_http; list( $order ) = mrt_fixture(); $s = mrt_create( $order ); $paid = $mrt_http->finish( $s->id );
		MRT_Completion::complete( $order->get_id(), $paid, mrt_client() );
		$refund = $mrt_http->add_refund( $mrt_http->sessions[$s->id]['payment_intent'], 250 );
		$first = mrt_webhook( 'refund.created', $refund ); $second = mrt_webhook( 'refund.updated', $refund ); $fresh = mrt_order( $order->get_id() );
		mrt_expect( 200 === $first->get_status() && 200 === $second->get_status() && 1 === count( $fresh->get_refunds() ), 'External refund delivery failed or duplicated Woo refund.' );
		mrt_expect( 0 === count( $mrt_http->refund_posts() ) && 2.5 === (float) $fresh->get_total_refunded(), 'External refund caused a new financial request or wrong amount.' ); mrt_native_totals( $fresh, 1000, 200, 1200 );
	} );
	mrt_case( 'managed_pending_and_later_failed_refund_never_manufacture_accounting', function () {
		global $mrt_http; list( $order ) = mrt_fixture(); $s = mrt_create( $order ); $paid = $mrt_http->finish( $s->id );
		MRT_Completion::complete( $order->get_id(), $paid, mrt_client() ); $mrt_http->refund_status = 'pending';
		$pending = MRT_Refunds::request( $order->get_id(), wp_generate_uuid4(), '2.00' );
		mrt_expect( is_array( $pending ) && ! $pending['can_request'] && 0 === count( mrt_order( $order->get_id() )->get_refunds() ), 'Pending refund altered Woo accounting.' );
		$id = array_keys( $mrt_http->refunds )[0]; $mrt_http->refund_status( $id, 'succeeded' );
		$success = mrt_webhook( 'refund.updated', $mrt_http->refunds[$id] );
		mrt_expect( 200 === $success->get_status() && 1 === count( mrt_order( $order->get_id() )->get_refunds() ), 'Pending-to-success refund did not finalize.' );
		$mrt_http->refund_status( $id, 'failed' ); $failed = mrt_webhook( 'refund.failed', $mrt_http->refunds[$id] );
		$view = MRT_Refunds::view( $order->get_id() );
		mrt_expect( 200 === $failed->get_status() && is_array( $view ) && $view['needs_review'] && ! $view['can_request'] && 1 === count( mrt_order( $order->get_id() )->get_refunds() ), 'Late refund reversal silently rewrote accounting.' );
		mrt_native_totals( mrt_order( $order->get_id() ), 1000, 200, 1200 );
	} );
	mrt_case( 'native_customer_receipt_displays_tax_once_with_tax_calculation_on_or_off', function () {
		global $mrt_http, $mrt_options; list( $order ) = mrt_fixture(); $s = mrt_create( $order ); $paid = $mrt_http->finish( $s->id );
		$done = MRT_Completion::complete( $order->get_id(), $paid, mrt_client() ); $original = MRT_Checkout::source_hash( MRT_Checkout::source( $done ) );
		foreach ( array( 'yes', 'no' ) as $taxes_enabled ) {
			$mrt_options['woocommerce_calc_taxes'] = $taxes_enabled;
			foreach ( array( 'excl', 'incl' ) as $display ) {
				$rows = $done->get_order_item_totals( $display ); $tax_rows = array_filter( $rows, function ( $row ) { return 'tax' === ( $row['type'] ?? null ); } );
				if ( 'excl' === $display ) {
					mrt_expect( isset( $rows['sahcfwc_customer_tax'] ) && 1 === count( $tax_rows ) && false !== strpos( $rows['sahcfwc_customer_tax']['value'], '2.00' ), 'Exclusive receipt does not show exactly one correct customer-tax row.' );
				} else {
					mrt_expect( ! $tax_rows && ! isset( $rows['sahcfwc_customer_tax'] ) && 1 === substr_count( $rows['order_total']['value'], 'sahcfwc-customer-tax' ) && false !== strpos( $rows['order_total']['value'], '2.00' ), 'Inclusive receipt omitted or duplicated its included-tax annotation.' );
				}
				mrt_expect( false !== strpos( $rows['order_total']['value'], '12.00' ), 'Receipt changed the verified grand total.' );
			}
		}
		foreach ( array( '3.00', '9.00' ) as $amount ) {
			$result = MRT_Refunds::request( $order->get_id(), wp_generate_uuid4(), $amount ); mrt_expect( is_array( $result ), 'Receipt refund fixture failed.' ); $done = mrt_order( $order->get_id() );
			foreach ( array( 'excl', 'incl' ) as $display ) {
				$rows = $done->get_order_item_totals( $display ); $tax_row = 'excl' === $display ? $rows['sahcfwc_customer_tax']['label'] : $rows['order_total']['value'];
				mrt_expect( false !== strpos( strtolower( $tax_row ), 'before refunds' ) && false !== strpos( $rows['order_total']['value'], '<del' ) && false !== strpos( $rows['order_total']['value'], '<ins' ), 'Refund receipt lost native refund formatting or mislabeled original tax.' );
			}
		}
		mrt_expect( $original === MRT_Checkout::source_hash( MRT_Checkout::source( mrt_order( $order->get_id() ) ) ), 'Receipt display or amount-only refunds modified native original accounting.' );
		list( $zero ) = mrt_fixture(); $s = mrt_create( $zero ); $paid = $mrt_http->finish( $s->id, true, 0 ); $zero = MRT_Completion::complete( $zero->get_id(), $paid, mrt_client() );
		foreach ( array( 'excl', 'incl' ) as $display ) {
			$rows = $zero->get_order_item_totals( $display ); mrt_expect( ! isset( $rows['sahcfwc_customer_tax'] ) && false === strpos( $rows['order_total']['value'], 'sahcfwc-customer-tax' ), 'Zero-tax receipt invented a customer-tax disclosure.' );
		}
		list( $standard ) = mrt_fixture(); $rows = $standard->get_order_item_totals( 'excl' );
		mrt_expect( $rows === SAHCFWC\Classes\SAHCFWC_Managed_Payments_Accounting::customer_totals( $rows, $standard, 'excl' ), 'Managed Payments receipt filter changed an ordinary order.' );
	} );
	mrt_case( 'lost_managed_refund_response_reconciles_without_reposting', function () {
		global $mrt_http; list( $order ) = mrt_fixture(); $s = mrt_create( $order ); $paid = $mrt_http->finish( $s->id );
		MRT_Completion::complete( $order->get_id(), $paid, mrt_client() ); $mrt_http->lose_refund_response = true; $request = wp_generate_uuid4();
		$lost = MRT_Refunds::request( $order->get_id(), $request, '1.00' );
		mrt_expect( is_array( $lost ) && 'unknown' === $lost['operations'][0]['status'] && ! $lost['can_request'], 'Uncertain refund did not retain reservation.' );
		$recovered = MRT_Refunds::request( $order->get_id(), $request, '1.00' );
		mrt_expect( is_array( $recovered ) && ! $recovered['needs_review'] && '11.00' === $recovered['remaining_amount'] && 1 === count( $mrt_http->refund_posts() ) && 1 === count( mrt_order( $order->get_id() )->get_refunds() ), 'Lost refund response duplicated payment or Woo record.' );
	} );
} catch ( Throwable $error ) { $mrt_results['suite_error'] = array( 'pass' => false, 'error' => $error->getMessage() ); }
finally {
	if ( $mrt_transaction ) { $wpdb->query( 'ROLLBACK' ); $mrt_transaction = false; }
	foreach ( $mrt_filters as $name => $filter ) { remove_filter( 'pre_option_' . $name, $filter, PHP_INT_MAX ); }
	remove_filter( 'woocommerce_logging_class', $mrt_log_filter, PHP_INT_MAX );
	MRT_Api::setHttpClient( new SAHCFWC_MP_Offline_Transport() ); wp_cache_flush(); restore_error_handler();
}
$mrt_after_counts = $mrt_counts();
$mrt_count_changes = array();
foreach ( $mrt_before_counts as $table => $count ) { if ( $mrt_after_counts[$table] !== $count ) { $mrt_count_changes[$table] = array( 'before' => $count, 'after' => $mrt_after_counts[$table] ); } }
$mrt_results['transaction_rollback'] = array( 'pass' => ! $mrt_count_changes, 'count_changes' => $mrt_count_changes );
$mrt_results['saved_settings_preserved'] = array( 'pass' => $mrt_before_settings === MRT_Settings::policy_settings() );
$mrt_results['no_real_provider_attempts_during_tests'] = array( 'pass' => $mrt_bootstrap_attempts === SAHCFWC_MP_Offline_Transport::$attempts );
$mrt_results['no_php_warnings'] = array( 'pass' => ! $mrt_warnings, 'warnings' => array_values( array_unique( $mrt_warnings ) ) );
$mrt_pass = ! in_array( false, array_column( $mrt_results, 'pass' ), true );
echo wp_json_encode( array( 'suite' => 'free-managed-payments-runtime', 'pass' => $mrt_pass, 'storage' => $mrt_active_storage,
	'cases' => count( $mrt_results ), 'assertions' => $mrt_assertions, 'denied_bootstrap_provider_attempts' => $mrt_bootstrap_attempts,
	'results' => $mrt_results, 'scope' => 'Real local WooCommerce persistence and callbacks with strict in-memory Stripe transport; no provider/payment certification.' ), JSON_PRETTY_PRINT ) . PHP_EOL;
if ( ! $mrt_pass ) { WP_CLI::halt( 1 ); }
