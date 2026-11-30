<?php
/**
 * Independent adversarial refund tests. Real local WooCommerce, mocked Stripe,
 * intercepted mail and transaction rollback. Never run concurrently with other DB tests.
 */
use SAHCFWC\Classes\SAHCFWC_Refunds as Refunds;
use SAHCFWC\Classes\SAHCFWC_Payment_Completion as Completion;
use SAHCFWC\Libraries\Stripe\ApiRequestor;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! defined( 'WP_HTTP_BLOCK_EXTERNAL' ) || ! WP_HTTP_BLOCK_EXTERNAL
	|| 'http://127.0.0.1:8888' !== untrailingslashit( home_url() ) || function_exists( 'sahcfwc_fs' ) ) {
	throw new RuntimeException( 'Offline local free WordPress site required.' );
}
require_once SAHCFWC_DIR . '/includes/classes/class-sahcfwc-refunds.php';
require_once SAHCFWC_DIR . '/includes/classes/class-sahcfwc-payment-completion.php';
require_once SAHCFWC_DIR . '/includes/webhooks/class-sahcfwc-stripe-listener.php';
require_once SAHCFWC_DIR . '/includes/rest-api/class-sahcfwc-refunds.php';
add_filter( 'pre_http_request', function () { return new WP_Error( 'offline_refunds', 'Network blocked by refund test.' ); }, PHP_INT_MAX );
add_filter( 'pre_wp_mail', '__return_true', PHP_INT_MAX );
add_filter( 'pre_option_sahcfwc_api_key_type', function () { return 'standard'; }, PHP_INT_MAX );
add_filter( 'pre_option_sahcfwc_stripe_test_secret_key', function () { return implode( '_', array( 'sk', 'test', 'fixture' ) ); }, PHP_INT_MAX );
add_filter( 'pre_option_sahcfwc_stripe_webhook_key', function () { return implode( '_', array( 'whsec', 'adversarial', 'fixture' ) ); }, PHP_INT_MAX );

class SA_Refund_Adversarial_HTTP implements SAHCFWC\Libraries\Stripe\HttpClient\ClientInterface {
	public $sessions = array(), $intents = array(), $charges = array(), $refunds = array(), $calls = array();
	public $behavior = 'succeeded', $after_create = null;
	private $sequence = 0;
	public function request( $method, $url, $headers, $params, $has_file, $api_mode = 'v1', $max_network_retries = null ) {
		$method = strtolower( $method ); $route = wp_parse_url( $url, PHP_URL_PATH );
		$this->calls[] = array( 'method' => $method, 'route' => $route );
		if ( 'get' === $method && preg_match( '#^/v1/checkout/sessions/(.+)$#', $route, $m ) && isset( $this->sessions[ $m[1] ] ) ) { $data = $this->sessions[ $m[1] ]; }
		elseif ( 'get' === $method && preg_match( '#^/v1/payment_intents/(.+)$#', $route, $m ) && isset( $this->intents[ $m[1] ] ) ) { $data = $this->intents[ $m[1] ]; }
		elseif ( 'get' === $method && preg_match( '#^/v1/charges/(.+)$#', $route, $m ) && isset( $this->charges[ $m[1] ] ) ) { $data = $this->charges[ $m[1] ]; }
		elseif ( 'get' === $method && '/v1/refunds' === $route ) {
			$list = array_values( array_filter( $this->refunds, function ( $r ) use ( $params ) {
				return ( empty( $params['payment_intent'] ) || $r['payment_intent'] === $params['payment_intent'] ) && ( empty( $params['charge'] ) || $r['charge'] === $params['charge'] );
			} ) );
			$data = array( 'object' => 'list', 'url' => '/v1/refunds', 'data' => $list, 'has_more' => false );
		} elseif ( 'get' === $method && preg_match( '#^/v1/refunds/(.+)$#', $route, $m ) && isset( $this->refunds[ $m[1] ] ) ) { $data = $this->refunds[ $m[1] ]; }
		elseif ( 'post' === $method && '/v1/refunds' === $route ) {
			if ( 'timeout_before_acceptance' === $this->behavior ) { throw SAHCFWC\Libraries\Stripe\Exception\ApiConnectionException::factory( 'Simulated unknown transport outcome.' ); }
			$pi = $params['payment_intent'] ?? '';
			if ( ! isset( $this->intents[ $pi ] ) ) { throw new RuntimeException( 'Unbound mock payment intent.' ); }
			$id = 're_adversarial_' . ++$this->sequence;
			$data = array(
				'id' => $id, 'object' => 'refund', 'payment_intent' => $pi, 'charge' => $this->intents[ $pi ]['latest_charge'],
				'amount' => (int) $params['amount'], 'currency' => $this->intents[ $pi ]['currency'], 'livemode' => false,
				'status' => in_array( $this->behavior, array( 'pending', 'requires_action', 'failed', 'canceled' ), true ) ? $this->behavior : 'succeeded',
				'metadata' => $params['metadata'] ?? array(), 'created' => time(), 'reason' => null,
			);
			$this->refunds[ $id ] = $data; $this->refresh_charge( $data['charge'] );
			if ( $this->after_create ) { call_user_func( $this->after_create, $data ); }
			if ( 'timeout_after_acceptance' === $this->behavior ) { throw SAHCFWC\Libraries\Stripe\Exception\ApiConnectionException::factory( 'Simulated lost successful response.' ); }
		} else { throw new RuntimeException( 'Unexpected Stripe mock request.' ); }
		return array( wp_json_encode( $data ), 200, array() );
	}
	public function refresh_charge( $charge ) {
		$total = 0;
		foreach ( $this->refunds as $r ) { if ( $charge === $r['charge'] && ! in_array( $r['status'], array( 'failed', 'canceled' ), true ) ) { $total += $r['amount']; } }
		$this->charges[ $charge ]['amount_refunded'] = $total;
		$this->charges[ $charge ]['refunded'] = $total === $this->charges[ $charge ]['amount'];
	}
	public function posts() { return count( array_filter( $this->calls, function ( $c ) { return 'post' === $c['method']; } ) ); }
}

function sar_expect( $condition, $message ) { global $sar_assertions; ++$sar_assertions; if ( ! $condition ) { throw new RuntimeException( $message ); } }
function sar_fresh( $id ) { return Completion::with_order_lock( $id, function ( $o ) { return $o; } ); }
function sar_ledger( $id ) { return sar_fresh( $id )->get_meta( '_sahcfwc_refunds_v1', true ); }
function sar_refunds( $id ) { return sar_fresh( $id )->get_refunds(); }
function sar_operation( $id, $uuid ) { $l = sar_ledger( $id ); return $l['operations'][ $uuid ] ?? array(); }
function sar_webhook( $type, $object, $mode = false, $signature_valid = true, $include_mode = true ) {
	$event = array( 'id' => 'evt_adversarial_fixture', 'object' => 'event', 'type' => $type, 'data' => array( 'object' => $object ) );
	if ( $include_mode ) { $event['livemode'] = $mode; }
	$payload = wp_json_encode( $event ); $stamp = time();
	$secret = $signature_valid ? implode( '_', array( 'whsec', 'adversarial', 'fixture' ) ) : 'invalid-fixture-signing-material';
	$r = new WP_REST_Request( 'POST', '/sahcfwc/v1/webhooks/stripe-listener' ); $r->set_body( $payload );
	$r->set_header( 'stripe-signature', 't=' . $stamp . ',v1=' . hash_hmac( 'sha256', $stamp . '.' . $payload, $secret ) );
	return SAHCFWC\Webhooks\SAHCFWC_Stripe_Listener::get_instance()->sahcfwc_application_webhook_callback( $r );
}
function sar_snapshot( $id, $product_id ) {
	$o = sar_fresh( $id ); $items = array();
	foreach ( $o->get_items( array( 'line_item', 'shipping', 'fee', 'tax' ) ) as $item ) { $items[] = $item->get_data(); }
	return hash( 'sha256', wp_json_encode( array( $o->get_total(), $o->get_currency(), $o->get_total_tax(), $items, wc_get_product( $product_id )->get_stock_quantity() ) ) );
}
function sar_fixture() {
	global $sar_http;
	$p = new WC_Product_Simple(); $p->set_name( 'Offline refund adversarial fixture' ); $p->set_regular_price( '50' ); $p->set_manage_stock( true ); $p->set_stock_quantity( 10 ); $p->save();
	$o = wc_create_order(); $o->set_payment_method( Completion::GATEWAY ); $o->set_currency( 'USD' ); $o->set_billing_email( 'refund-fixture@example.invalid' );
	$item_id = $o->add_product( $p, 2 ); $item = $o->get_item( $item_id ); $item->set_taxes( array( 'total' => array( 987654 => 10 ), 'subtotal' => array( 987654 => 10 ) ) ); $item->update_meta_data( '_reduced_stock', 2 ); $item->save();
	$shipping = new WC_Order_Item_Shipping(); $shipping->set_method_title( 'Fixture shipping' ); $shipping->set_method_id( 'flat_rate' ); $shipping->set_total( '10' ); $o->add_item( $shipping );
	$o->calculate_totals( false ); $o->set_status( 'processing' ); $o->set_date_paid( time() ); $o->update_meta_data( '_order_stock_reduced', true );
	$id = $o->get_id(); $session = 'cs_test_adversarial_' . $id; $intent = 'pi_adversarial_' . $id; $charge = 'ch_adversarial_' . $id;
	$total = SAHCFWC\Classes\SAHCFWC_Money::to_minor( $o->get_total(), 'USD' );
	$o->set_transaction_id( $intent );
	foreach ( array( 'sahcfwc_checkout_mode' => 'test', 'sahcfwc_checkout_currency' => 'usd', 'sahcfwc_checkout_expected_amount' => $total, 'sahcfwc_stripe_checkout_session_id' => $session, 'sahcfwc_completed_session_id' => $session ) as $key => $value ) { $o->update_meta_data( $key, $value ); }
	$o->save(); $metadata = array( 'sahcfwc_order_id' => (string) $id, 'sahcfwc_order_key' => $o->get_order_key() );
	$sar_http->sessions[ $session ] = array( 'id' => $session, 'object' => 'checkout.session', 'mode' => 'payment', 'status' => 'complete', 'payment_status' => 'paid', 'livemode' => false, 'currency' => 'usd', 'amount_total' => $total, 'payment_intent' => $intent, 'metadata' => $metadata );
	$sar_http->intents[ $intent ] = array( 'id' => $intent, 'object' => 'payment_intent', 'status' => 'succeeded', 'livemode' => false, 'currency' => 'usd', 'amount' => $total, 'amount_received' => $total, 'latest_charge' => $charge, 'metadata' => $metadata );
	$sar_http->charges[ $charge ] = array( 'id' => $charge, 'object' => 'charge', 'status' => 'succeeded', 'livemode' => false, 'currency' => 'usd', 'amount' => $total, 'amount_captured' => $total, 'amount_refunded' => 0, 'captured' => true, 'paid' => true, 'refunded' => false, 'payment_intent' => $intent );
	return array( $id, $p->get_id(), $intent, $charge );
}

// WP-CLI eval-file runs inside a method scope; explicitly share counters with helpers.
global $sar_results, $sar_assertions, $sar_events, $sar_http;
$sar_results = array(); $sar_assertions = 0; $sar_events = 0;
add_action( 'woocommerce_order_refunded', function () { global $sar_events; ++$sar_events; }, PHP_INT_MAX );
function sar_case( $name, $callback ) {
	global $sar_results, $sar_http;
	$sar_http = new SA_Refund_Adversarial_HTTP(); ApiRequestor::setHttpClient( $sar_http );
	try { $callback(); $sar_results[ $name ] = true; } catch ( Throwable $e ) { $sar_results[ $name ] = $e->getMessage(); }
}

global $wpdb;
$tables = array( $wpdb->posts, $wpdb->postmeta, $wpdb->prefix . 'wc_orders', $wpdb->prefix . 'wc_orders_meta', $wpdb->prefix . 'woocommerce_order_items', $wpdb->prefix . 'woocommerce_order_itemmeta' );
$counts = function () use ( $wpdb, $tables ) { $r = array(); foreach ( $tables as $table ) { $r[ $table ] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `$table`" ); } return $r; };
$before = $counts();
$wpdb->query( 'START TRANSACTION' );
try {
	sar_case( 'distinct_equal_refunds_and_exact_retry_preserve_items_stock_and_notifications', function () {
		global $sar_http, $sar_events; list( $id, $p ) = sar_fixture(); $snapshot = sar_snapshot( $id, $p ); $events = $sar_events;
		$one = wp_generate_uuid4(); $two = wp_generate_uuid4();
		Refunds::request( $id, $one, '10.00', 'First refund' );
		sar_expect( 1 === count( sar_refunds( $id ) ), 'Verified first refund was not recorded exactly once.' );
		Refunds::request( $id, $one, '10.00', 'First refund' );
		sar_expect( 1 === $sar_http->posts() && 1 === count( sar_refunds( $id ) ), 'Exact retry created duplicate money movement or Woo refund.' );
		Refunds::request( $id, $two, '10.00', 'Second refund' );
		sar_expect( 2 === $sar_http->posts() && 2 === count( sar_refunds( $id ) ), 'Distinct equal partial refunds were incorrectly merged.' );
		sar_expect( 2 === $sar_events - $events, 'Native Woo refund completion event was duplicated or omitted.' );
		sar_expect( $snapshot === sar_snapshot( $id, $p ), 'Amount-only refund changed stock or original item/tax/shipping allocations.' );
		foreach ( sar_refunds( $id ) as $refund ) { sar_expect( 0 === count( $refund->get_items( array( 'line_item', 'fee', 'shipping', 'tax' ) ) ), 'Amount-only refund invented item/tax allocations.' ); }
		$result = Refunds::request( $id, $one, '11.00', 'First refund' );
		sar_expect( is_wp_error( $result ) && 2 === $sar_http->posts(), 'Changed parameters reused an operation UUID.' );
	} );
	sar_case( 'unknown_accepted_response_reconciles_without_second_post', function () {
		global $sar_http, $sar_events; list( $id ) = sar_fixture(); $uuid = wp_generate_uuid4(); $events = $sar_events;
		$sar_http->behavior = 'timeout_after_acceptance'; Refunds::request( $id, $uuid, '10.00', '' );
		sar_expect( 1 === $sar_http->posts(), 'Unknown outcome unexpectedly repeated POST.' );
		$sar_http->behavior = 'succeeded'; Refunds::request( $id, $uuid, '10.00', '' ); Refunds::reconcile( $id );
		sar_expect( 1 === $sar_http->posts() && 1 === count( sar_refunds( $id ) ), 'Accepted unknown refund was duplicated or not recovered.' );
		sar_expect( 1 === $sar_events - $events, 'Reconciliation repeated completion notifications.' );
	} );
	sar_case( 'full_amount_refund_preserves_original_stock_and_allocations', function () {
		global $sar_http, $sar_events; list( $id, $p ) = sar_fixture(); $snapshot = sar_snapshot( $id, $p ); $events = $sar_events;
		$o = sar_fresh( $id ); $amount = (string) $o->get_total(); $uuid = wp_generate_uuid4();
		Refunds::request( $id, $uuid, $amount, 'Full amount-only fixture' );
		sar_expect( 1 === count( sar_refunds( $id ) ) && 'refunded' === sar_fresh( $id )->get_status(), 'Full amount refund did not use native Woo completion.' );
		sar_expect( $snapshot === sar_snapshot( $id, $p ), 'Full amount-only refund changed stock or original allocations.' );
		Refunds::reconcile( $id ); Refunds::request( $id, wp_generate_uuid4(), '0.01', '' );
		sar_expect( 1 === $sar_http->posts() && 1 === $sar_events - $events, 'Fully refunded order allowed additional refund or repeated completion.' );
	} );
	sar_case( 'unknown_absent_result_never_blindly_reposts_even_after_two_days', function () {
		global $sar_http; list( $id ) = sar_fixture(); $uuid = wp_generate_uuid4(); $sar_http->behavior = 'timeout_before_acceptance';
		Refunds::request( $id, $uuid, '10.00', '' );
		$o = sar_fresh( $id ); $ledger = sar_ledger( $id ); $ledger['operations'][ $uuid ]['created_at'] = time() - 2 * DAY_IN_SECONDS; $o->update_meta_data( '_sahcfwc_refunds_v1', $ledger ); $o->save();
		$sar_http->behavior = 'succeeded'; Refunds::request( $id, $uuid, '10.00', '' ); Refunds::request( $id, wp_generate_uuid4(), '5.00', '' ); Refunds::reconcile( $id );
		sar_expect( 1 === $sar_http->posts() && 0 === count( sar_refunds( $id ) ), 'Unresolved unknown result allowed another POST or a false Woo refund.' );
	} );
	sar_case( 'manual_refund_conflict_before_request_blocks_money_movement', function () {
		global $sar_http; list( $id ) = sar_fixture(); $manual = wc_create_refund( array( 'order_id' => $id, 'amount' => '5.00', 'refund_payment' => false, 'restock_items' => false ) );
		sar_expect( ! is_wp_error( $manual ), 'Manual refund fixture failed.' );
		Refunds::request( $id, wp_generate_uuid4(), '10.00', '' );
		sar_expect( 0 === $sar_http->posts() && 1 === count( sar_refunds( $id ) ), 'Unmatched manual refund was ignored before creating Stripe refund.' );
	} );
	sar_case( 'manual_refund_race_during_stripe_request_requires_review_not_duplicate_bookkeeping', function () {
		global $sar_http; list( $id ) = sar_fixture();
		$sar_http->after_create = function () use ( $id ) { wc_create_refund( array( 'order_id' => $id, 'amount' => '5.00', 'refund_payment' => false, 'restock_items' => false ) ); };
		Refunds::request( $id, wp_generate_uuid4(), '10.00', '' ); $sar_http->after_create = null; Refunds::reconcile( $id );
		sar_expect( 1 === $sar_http->posts() && 1 === count( sar_refunds( $id ) ), 'Concurrent manual refund was double-counted in WooCommerce.' );
		$ledger = sar_ledger( $id ); sar_expect( ! empty( $ledger['review'] ), 'Concurrent manual conflict did not require review.' );
	} );
	sar_case( 'order_edit_during_stripe_request_does_not_finalize_stale_financial_snapshot', function () {
		global $sar_http; list( $id ) = sar_fixture();
		$sar_http->after_create = function () use ( $id ) { $o = wc_get_order( $id ); $o->set_total( '130.00' ); $o->save(); };
		Refunds::request( $id, wp_generate_uuid4(), '10.00', '' ); $sar_http->after_create = null; Refunds::reconcile( $id );
		sar_expect( 1 === $sar_http->posts() && 0 === count( sar_refunds( $id ) ), 'Stale order snapshot created a Woo refund after concurrent total edit.' );
	} );
	sar_case( 'pending_then_success_then_later_failure_preserves_auditable_history', function () {
		global $sar_http; list( $id, $p ) = sar_fixture(); $snapshot = sar_snapshot( $id, $p ); $uuid = wp_generate_uuid4();
		$sar_http->behavior = 'pending'; Refunds::request( $id, $uuid, '10.00', '' );
		sar_expect( 0 === count( sar_refunds( $id ) ) && $snapshot === sar_snapshot( $id, $p ), 'Pending refund finalized financial or stock effects.' );
		$key = array_key_first( $sar_http->refunds ); $sar_http->refunds[ $key ]['status'] = 'succeeded'; $sar_http->refresh_charge( $sar_http->refunds[ $key ]['charge'] ); Refunds::reconcile( $id );
		sar_expect( 1 === count( sar_refunds( $id ) ), 'Confirmed pending refund did not finalize once.' );
		$sar_http->refunds[ $key ]['status'] = 'failed'; $sar_http->refresh_charge( $sar_http->refunds[ $key ]['charge'] ); Refunds::reconcile( $id );
		$view = Refunds::view( $id ); sar_expect( 1 === count( sar_refunds( $id ) ) && ! empty( $view['needs_review'] ), 'Later refund failure deleted history or did not require review.' );
	} );
	sar_case( 'crash_after_woo_refund_save_does_not_replay_core_completion', function () {
		global $sar_events; list( $id ) = sar_fixture(); $uuid = wp_generate_uuid4(); $events = $sar_events;
		$crash = function ( $refund ) use ( $id ) { if ( $refund instanceof WC_Order_Refund && $id === $refund->get_parent_id() ) { throw new Error( 'Simulated crash after refund object persistence.' ); } };
		add_action( 'woocommerce_after_order_refund_object_save', $crash, PHP_INT_MAX );
		try { Refunds::request( $id, $uuid, '10.00', '' ); } catch ( Throwable $e ) {} finally { remove_action( 'woocommerce_after_order_refund_object_save', $crash, PHP_INT_MAX ); }
		$before = count( sar_refunds( $id ) ); Refunds::reconcile( $id ); Refunds::request( $id, $uuid, '10.00', '' );
		$ledger = sar_ledger( $id ); $op = sar_operation( $id, $uuid );
		sar_expect( 1 === $before && 1 === count( sar_refunds( $id ) ), 'Crashed saved refund was duplicated or deleted.' );
		sar_expect( $events === $sar_events, 'Uncertain core completion was replayed after a crash.' );
		sar_expect( ! empty( $ledger['review'] ) || 'review' === ( $op['finalization'] ?? '' ), 'Crashed finalization was silently considered complete.' );
	} );
	sar_case( 'signed_webhook_validation_rejects_forgery_and_malformed_envelopes_without_stripe_work', function () {
		global $sar_http; $receipt = get_option( SAHCFWC\Classes\SAHCFWC_Setup_Health::WEBHOOK_OPTION );
		$r = array( 'id' => 're_unrelated_fixture', 'object' => 'refund', 'payment_intent' => 'pi_unrelated_fixture', 'metadata' => array() );
		sar_expect( 400 === sar_webhook( 'refund.created', $r, false, false )->get_status(), 'Forged refund event was not rejected.' );
		$wrong = $r; $wrong['object'] = 'charge';
		sar_expect( 400 === sar_webhook( 'refund.updated', $wrong )->get_status(), 'Wrong refund object type was not rejected.' );
		sar_expect( 400 === sar_webhook( 'refund.created', $r, false, true, false )->get_status(), 'Missing webhook mode was accepted.' );
		sar_expect( 400 === sar_webhook( 'refund.failed', $r, 'false' )->get_status(), 'String webhook mode was accepted.' );
		sar_expect( 0 === count( $sar_http->calls ), 'Invalid refund events reached Stripe transport.' );
		sar_expect( 200 === sar_webhook( 'refund.updated', $r )->get_status(), 'Unrelated account refund was not safely ignored.' );
		sar_expect( 0 === count( $sar_http->calls ), 'Unrelated refund created unnecessary Stripe work.' );
		sar_expect( $receipt === get_option( SAHCFWC\Classes\SAHCFWC_Setup_Health::WEBHOOK_OPTION ), 'Refund event changed Checkout delivery health evidence.' );
	} );
	sar_case( 'signed_refund_events_use_authoritative_state_and_duplicates_do_not_refinalize', function () {
		global $sar_http, $sar_events; list( $id ) = sar_fixture(); $uuid = wp_generate_uuid4(); $events = $sar_events;
		$receipt = get_option( SAHCFWC\Classes\SAHCFWC_Setup_Health::WEBHOOK_OPTION );
		$sar_http->behavior = 'pending'; Refunds::request( $id, $uuid, '10.00', '' );
		$key = array_key_first( $sar_http->refunds ); $event_object = $sar_http->refunds[ $key ]; $event_object['status'] = 'succeeded';
		$count = count( $sar_http->calls );
		sar_expect( 200 === sar_webhook( 'refund.created', $event_object )->get_status(), 'Valid signed refund.created was not dispatched.' );
		sar_expect( count( $sar_http->calls ) > $count && 0 === count( sar_refunds( $id ) ), 'Webhook trusted event success instead of pending authoritative Stripe state.' );
		$sar_http->refunds[ $key ]['status'] = 'succeeded'; $sar_http->refresh_charge( $event_object['charge'] );
		$event_object['status'] = 'pending';
		sar_expect( 200 === sar_webhook( 'refund.updated', $event_object )->get_status(), 'Valid refund.updated did not reconcile.' );
		sar_expect( 1 === count( sar_refunds( $id ) ) && 1 === $sar_events - $events, 'Authoritative success was not finalized exactly once.' );
		sar_webhook( 'refund.updated', $event_object ); sar_webhook( 'refund.created', $event_object );
		sar_expect( 1 === $sar_http->posts() && 1 === count( sar_refunds( $id ) ) && 1 === $sar_events - $events, 'Duplicate refund events moved money or replayed Woo completion.' );
		$sar_http->refunds[ $key ]['status'] = 'failed'; $sar_http->refresh_charge( $event_object['charge'] );
		$response = sar_webhook( 'refund.failed', $event_object ); $view = Refunds::view( $id );
		sar_expect( in_array( $response->get_status(), array( 200, 503 ), true ) && 1 === count( sar_refunds( $id ) ) && ! empty( $view['needs_review'] ), 'Later authoritative failure erased history or failed to require review.' );
		sar_expect( $receipt === get_option( SAHCFWC\Classes\SAHCFWC_Setup_Health::WEBHOOK_OPTION ), 'Refund events established false Checkout webhook health.' );
	} );
	sar_case( 'rest_permissions_nonce_and_parameter_guards_prevent_unauthorized_refunds', function () {
		global $sar_http; list( $id ) = sar_fixture(); $old_user = get_current_user_id();
		$admin_ids = get_users( array( 'role' => 'administrator', 'fields' => 'ID', 'number' => 1 ) ); sar_expect( ! empty( $admin_ids ), 'Local administrator fixture missing.' );
		$api = SAHCFWC\RestApi\SAHCFWC_Refunds::get_instance();
		try {
			$r = new WP_REST_Request( 'POST', '/sahcfwc/v1/orders/' . $id . '/refunds' ); $r->set_url_params( array( 'id' => $id ) );
			wp_set_current_user( 0 ); sar_expect( false === $api->permissions( $r ), 'Anonymous refund permission was accepted.' );
			wp_set_current_user( $admin_ids[0] ); sar_expect( false === $api->permissions( $r ), 'Missing REST nonce was accepted.' );
			$r->set_header( 'X-WP-Nonce', 'invalid-fixture' ); sar_expect( false === $api->permissions( $r ), 'Invalid REST nonce was accepted.' );
			$r->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) ); sar_expect( true === $api->permissions( $r ), 'Authorized order manager rejected: ' . wp_json_encode( array( 'manage' => current_user_can( 'manage_woocommerce' ), 'edit' => current_user_can( 'edit_shop_order', $id ), 'nonce' => (bool) wp_verify_nonce( $r->get_header( 'X-WP-Nonce' ), 'wp_rest' ), 'id_match' => $id === absint( $r['id'] ), 'type' => wc_get_order( $id )->get_type(), 'gateway_match' => Completion::GATEWAY === wc_get_order( $id )->get_payment_method() ) ) );
			$deny = function ( $allcaps ) { $allcaps['manage_woocommerce'] = false; return $allcaps; }; add_filter( 'user_has_cap', $deny, PHP_INT_MAX );
			try { sar_expect( false === $api->permissions( $r ), 'User without WooCommerce management permission was accepted.' ); } finally { remove_filter( 'user_has_cap', $deny, PHP_INT_MAX ); }
			$deny_order = function ( $allcaps, $required, $args ) { if ( in_array( $args[0], array( 'edit_shop_order', 'edit_post' ), true ) ) { foreach ( $required as $cap ) { $allcaps[ $cap ] = false; } } return $allcaps; }; add_filter( 'user_has_cap', $deny_order, PHP_INT_MAX, 3 );
			try { sar_expect( false === $api->permissions( $r ), 'User without order-specific edit permission was accepted.' ); } finally { remove_filter( 'user_has_cap', $deny_order, PHP_INT_MAX ); }
			$o = sar_fresh( $id ); $o->set_payment_method( 'bacs' ); $o->save(); sar_expect( false === $api->permissions( $r ), 'Unrelated gateway order was exposed to Stripe refunds.' );
			$o->set_payment_method( Completion::GATEWAY ); $o->save();
			$r->set_header( 'Content-Type', 'application/json' );
			foreach ( array( array( 'request_id' => wp_generate_uuid4(), 'amount' => 10 ), array( 'request_id' => wp_generate_uuid4(), 'amount' => '10.00', 'order_id' => $id + 1 ), array( 'request_id' => wp_generate_uuid4(), 'amount' => '0' ), array( 'request_id' => wp_generate_uuid4(), 'amount' => '1e2' ), array( 'request_id' => wp_generate_uuid4(), 'amount' => '10.00', 'note' => '<script>fixture</script>' ) ) as $body ) {
				$invalid = clone $r; $invalid->set_body( wp_json_encode( $body ) ); sar_expect( 400 === $api->request( $invalid )->get_status(), 'Invalid or injectable REST refund parameters were accepted.' );
			}
			$saved = sar_ledger( $id ); $result = $api->view( $r );
			sar_expect( 200 === $result->get_status() && $saved === sar_ledger( $id ), 'Read-only refund panel mutated ledger.' );
			sar_expect( 0 === count( $sar_http->calls ), 'Denied or read-only REST checks reached Stripe.' );
			$headers = $result->get_headers(); sar_expect( isset( $headers['Cache-Control'] ) && false !== strpos( $headers['Cache-Control'], 'no-store' ), 'Refund status response is cacheable.' );
		} finally { wp_set_current_user( $old_user ); }
	} );
} finally { $wpdb->query( 'ROLLBACK' ); wp_cache_flush(); }
$after = $counts(); $rollback = $before === $after;
$pass = $rollback && count( $sar_results ) >= 12 && $sar_assertions >= 40 && ! array_filter( $sar_results, function ( $r ) { return true !== $r; } );
echo wp_json_encode( array( 'suite' => 'free-refunds-adversarial', 'pass' => $pass, 'assertions' => $sar_assertions, 'results' => $sar_results, 'rollback_clean' => $rollback, 'real_http' => 0, 'mail_intercepted' => true ), JSON_PRETTY_PRINT ) . PHP_EOL;
if ( ! $pass ) { WP_CLI::halt( 1 ); }
