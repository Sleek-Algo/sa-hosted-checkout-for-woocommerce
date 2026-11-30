<?php
/** Local WooCommerce integration tests. All Stripe/HTTP/mail are intercepted; DB writes roll back. */
use SAHCFWC\Classes\SAHCFWC_Refunds as Refunds;
use SAHCFWC\Classes\SAHCFWC_Payment_Completion as Completion;
use SAHCFWC\Libraries\Stripe\ApiRequestor;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! defined( 'WP_HTTP_BLOCK_EXTERNAL' ) || ! WP_HTTP_BLOCK_EXTERNAL || 'http://127.0.0.1:8888' !== untrailingslashit( home_url() ) || function_exists( 'sahcfwc_fs' ) ) { throw new RuntimeException( 'Only the offline local free test site is permitted.' ); }
$srf_storage = getenv( 'SAHCFWC_TEST_STORAGE' );
if ( in_array( $srf_storage, array( 'cpt', 'hpos' ), true ) ) {
	add_filter( 'pre_option_woocommerce_custom_orders_table_enabled', function () use ( $srf_storage ) { return 'hpos' === $srf_storage ? 'yes' : 'no'; }, PHP_INT_MAX );
	add_filter( 'pre_option_woocommerce_custom_orders_table_data_sync_enabled', function () { return 'no'; }, PHP_INT_MAX );
}
$srf_active_storage = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ? 'hpos' : 'cpt';
if ( $srf_storage && $srf_storage !== $srf_active_storage ) { throw new RuntimeException( 'Requested order storage did not become authoritative.' ); }
require_once SAHCFWC_DIR . '/includes/classes/class-sahcfwc-refunds.php';
add_filter( 'pre_http_request', function () { return new WP_Error( 'offline', 'No real HTTP in refund tests.' ); }, PHP_INT_MAX );
add_filter( 'pre_wp_mail', '__return_true', PHP_INT_MAX );
add_filter( 'pre_option_sahcfwc_api_key_type', function () { return 'standard'; }, PHP_INT_MAX );
add_filter( 'pre_option_sahcfwc_stripe_test_secret_key', function () { return implode( '_', array( 'sk', 'test', 'refundFixtureOnly' ) ); }, PHP_INT_MAX );
add_filter( 'pre_option_sahcfwc_stripe_live_secret_key', function () { return implode( '_', array( 'sk', 'live', 'refundFixtureOnly' ) ); }, PHP_INT_MAX );

class SA_Refund_Service_HTTP extends SAHCFWC\Libraries\Stripe\HttpClient\CurlClient {
	public $session, $intent, $charge, $refunds = array(), $calls = array(), $status = 'succeeded', $throw_get = false, $has_more = false;
	public $before_post;
	public function request( $method, $url, $headers, $params, $has_file, $api_mode = 'v1', $max_network_retries = null ) {
		$route = wp_parse_url( $url, PHP_URL_PATH ); $method = strtolower( $method );
		$this->calls[] = array( 'method' => $method, 'route' => $route, 'params' => $params, 'headers' => $headers, 'timeout' => $this->getTimeout(), 'connect_timeout' => $this->getConnectTimeout(), 'retries' => $max_network_retries );
		if ( 'api.stripe.com' !== wp_parse_url( $url, PHP_URL_HOST ) ) { throw new RuntimeException( 'Unexpected host.' ); }
		if ( 'get' === $method && $this->throw_get ) { throw new RuntimeException( 'PRIVATE simulated transport failure.' ); }
		if ( 'get' === $method && $route === '/v1/checkout/sessions/' . $this->session['id'] ) { $data = $this->session; }
		elseif ( 'get' === $method && $route === '/v1/payment_intents/' . $this->intent['id'] ) { $data = $this->intent; }
		elseif ( 'get' === $method && $route === '/v1/charges/' . $this->charge['id'] ) { $data = $this->charge; }
		elseif ( 'get' === $method && '/v1/refunds' === $route ) { $data = array( 'object' => 'list', 'url' => '/v1/refunds', 'data' => array_values( $this->refunds ), 'has_more' => $this->has_more ); }
		elseif ( 'get' === $method && preg_match( '#^/v1/refunds/(.+)$#', $route, $matches ) && isset( $this->refunds[ $matches[1] ] ) ) { $data = $this->refunds[ $matches[1] ]; }
		elseif ( 'post' === $method && '/v1/refunds' === $route ) {
			if ( $this->before_post ) { call_user_func( $this->before_post, $params ); }
			$data = $this->add_refund( (int) $params['amount'], $this->status, $params['metadata'] );
			if ( 'lost_response' === $this->status ) { throw new RuntimeException( 'PRIVATE response lost.' ); }
		} else { throw new RuntimeException( 'Unexpected mock route.' ); }
		return array( wp_json_encode( $data ), 200, array() );
	}
	public function add_refund( $amount, $status = 'succeeded', $metadata = array() ) {
		$id = 're_service_' . ( count( $this->refunds ) + 1 );
		$data = array( 'id' => $id, 'object' => 'refund', 'payment_intent' => $this->intent['id'], 'charge' => $this->charge['id'], 'amount' => $amount, 'currency' => $this->intent['currency'], 'status' => 'lost_response' === $status ? 'succeeded' : $status, 'metadata' => $metadata );
		$this->refunds[ $id ] = $data;
		if ( ! in_array( $status, array( 'failed', 'canceled' ), true ) ) { $this->charge['amount_refunded'] += $amount; }
		$this->charge['refunded'] = $this->charge['amount_refunded'] === $this->charge['amount'];
		return $data;
	}
	public function posts() { return count( array_filter( $this->calls, function ( $call ) { return 'post' === $call['method']; } ) ); }
}

global $srf_assertions, $srf_results, $srf_http;
$srf_assertions = 0; $srf_results = array();
function srf_assert( $condition, $message ) { global $srf_assertions; ++$srf_assertions; if ( ! $condition ) { throw new RuntimeException( $message ); } }
function srf_order( $id ) { return Completion::with_order_lock( $id, function ( $o ) { return $o; } ); }
function srf_ledger( $id ) { return srf_order( $id )->get_meta( Refunds::META, true ); }
function srf_case( $name, $callback ) {
	global $srf_results, $srf_http;
	$srf_http = new SA_Refund_Service_HTTP(); $srf_http->setTimeout( 43 ); $srf_http->setConnectTimeout( 17 ); ApiRequestor::setHttpClient( $srf_http );
	try { $callback(); $srf_results[ $name ] = true; } catch ( Throwable $e ) { $srf_results[ $name ] = $e->getMessage(); }
}
function srf_fixture( $currency = 'USD', $total = '100.00', $mode = 'test' ) {
	global $srf_http;
	$o = wc_create_order(); $o->set_currency( $currency ); $o->set_total( $total ); $o->set_payment_method( Completion::GATEWAY ); $o->set_status( 'processing' ); $o->set_date_paid( time() );
	$id = $o->get_id(); $session = 'cs_' . $mode . '_service_' . $id; $intent = 'pi_service_' . $id; $charge = 'ch_service_' . $id;
	$minor = SAHCFWC\Classes\SAHCFWC_Money::to_minor( $total, $currency );
	$o->set_transaction_id( $intent );
	foreach ( array( 'sahcfwc_checkout_mode' => $mode, 'sahcfwc_checkout_currency' => strtolower( $currency ), 'sahcfwc_checkout_expected_amount' => $minor, 'sahcfwc_stripe_checkout_session_id' => $session, 'sahcfwc_completed_session_id' => $session ) as $key => $value ) { $o->update_meta_data( $key, $value ); }
	$o->save();
	$metadata = array( 'sahcfwc_order_id' => (string) $id, 'sahcfwc_order_key' => $o->get_order_key() );
	$srf_http->session = array( 'id' => $session, 'object' => 'checkout.session', 'mode' => 'payment', 'status' => 'complete', 'payment_status' => 'paid', 'livemode' => 'live' === $mode, 'currency' => strtolower( $currency ), 'amount_total' => $minor, 'payment_intent' => $intent, 'metadata' => $metadata );
	$srf_http->intent = array( 'id' => $intent, 'object' => 'payment_intent', 'status' => 'succeeded', 'livemode' => 'live' === $mode, 'currency' => strtolower( $currency ), 'amount_received' => $minor, 'amount' => $minor, 'latest_charge' => $charge, 'metadata' => $metadata );
	$srf_http->charge = array( 'id' => $charge, 'object' => 'charge', 'status' => 'succeeded', 'paid' => true, 'captured' => true, 'livemode' => 'live' === $mode, 'currency' => strtolower( $currency ), 'amount' => $minor, 'amount_refunded' => 0, 'refunded' => false, 'payment_intent' => $intent );
	return $id;
}

global $wpdb;
$tables = array( $wpdb->posts, $wpdb->postmeta, $wpdb->prefix . 'wc_orders', $wpdb->prefix . 'wc_orders_meta', $wpdb->prefix . 'woocommerce_order_items', $wpdb->prefix . 'woocommerce_order_itemmeta' );
$counts = function () use ( $wpdb, $tables ) { $r = array(); foreach ( $tables as $table ) { $r[ $table ] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `$table`" ); } return $r; };
$before = $counts(); $wpdb->query( 'START TRANSACTION' );
try {
	Refunds::register_hooks();
	srf_case( 'local_view_never_contacts_stripe_or_writes_a_journal', function () {
		global $srf_http; $id = srf_fixture(); $dto = Refunds::view( $id );
		srf_assert( is_array( $dto ) && '100.00' === $dto['remaining_amount'] && false === $dto['can_request'] && false === $dto['needs_review'], 'Unexpected initial view.' );
		srf_assert( array() === $srf_http->calls && '' === srf_ledger( $id ), 'GET made an external request or wrote journal.' );
	} );
	srf_case( 'durable_request_precedes_post_and_metadata_precedes_first_woo_save', function () {
		global $srf_http; $id = srf_fixture(); $uuid = wp_generate_uuid4(); $first = false;
		$srf_http->before_post = function ( $params ) use ( $id, $uuid ) {
			$l = srf_ledger( $id ); srf_assert( isset( $l['operations'][ $uuid ] ) && 'submitting' === $l['operations'][ $uuid ]['status'], 'POST preceded durable operation.' );
			srf_assert( 'requested_by_customer' === $params['reason'] && ! isset( $params['metadata']['note'] ) && ! in_array( 'Local private note', $params['metadata'], true ), 'Note leaked to Stripe or unsafe refund reason.' );
		};
		$hook = function ( $refund ) use ( $id, $uuid, &$first ) {
			if ( $refund->get_parent_id() !== $id || $first ) { return; }
			$stored = wc_get_order( $refund->get_id() ); $stored->read_meta_data( true );
			srf_assert( $stored->get_meta( Refunds::OPERATION_META, true ) === $uuid && 0 === strpos( $stored->get_meta( Refunds::REFUND_ID_META, true ), 're_' ), 'First persisted row was unbound.' ); $first = true;
		};
		add_action( 'woocommerce_after_order_refund_object_save', $hook, 1 );
		try { $dto = Refunds::request( $id, $uuid, '10.00', 'Local private note' ); } finally { remove_action( 'woocommerce_after_order_refund_object_save', $hook, 1 ); }
		srf_assert( is_array( $dto ) && ! $dto['needs_review'] && '90.00' === $dto['remaining_amount'] && $first, 'Normal verified refund failed finalization.' );
		srf_assert( 'done' === srf_ledger( $id )['operations'][ $uuid ]['finalization'] && 1 === count( srf_order( $id )->get_refunds() ), 'Woo refund not durably finalized.' );
		foreach ( $srf_http->calls as $call ) { srf_assert( 12 === $call['timeout'] && 4 === $call['connect_timeout'] && 0 === $call['retries'], 'Unbounded transport settings.' ); }
		srf_assert( 43 === $srf_http->getTimeout() && 17 === $srf_http->getConnectTimeout(), 'Transport settings were not restored.' );
	} );
	srf_case( 'strict_amount_validation_and_uuid_parameter_conflict', function () {
		global $srf_http; $id = srf_fixture();
		foreach ( array( '0', '-1', '1.001', '1e1', '1,00', ' 1.00', '.50', '01.00', 1.2, '99999999999999999' ) as $amount ) {
			$r = Refunds::request( $id, wp_generate_uuid4(), $amount ); srf_assert( is_wp_error( $r ) && false === $r->get_error_data()['request_started'], 'Invalid amount was rounded, submitted, or left an ambiguous new request.' );
		}
		srf_assert( 0 === $srf_http->posts(), 'Invalid amounts moved money.' );
	} );
	srf_case( 'partial_equal_partial_full_and_exact_retry', function () {
		global $srf_http; $id = srf_fixture(); $one = wp_generate_uuid4();
		Refunds::request( $id, $one, '10.00' ); Refunds::request( $id, $one, '10.00' );
		srf_assert( 1 === $srf_http->posts(), 'Exact retry posted twice.' );
		$conflict = Refunds::request( $id, $one, '11.00' ); srf_assert( is_wp_error( $conflict ) && ! isset( $conflict->get_error_data()['request_started'] ), 'Existing UUID changed parameters or claimed not started.' );
		Refunds::request( $id, wp_generate_uuid4(), '10.00' ); $dto = Refunds::request( $id, wp_generate_uuid4(), '80.00' );
		srf_assert( is_array( $dto ) && ! $dto['needs_review'] && '0.00' === $dto['remaining_amount'] && ! $dto['can_request'] && 3 === $srf_http->posts() && 3 === count( srf_order( $id )->get_refunds() ) && 'refunded' === srf_order( $id )->get_status(), 'Partial/full bookkeeping failed.' );
	} );
	srf_case( 'pending_failed_canceled_and_requires_action_are_not_woo_refunds', function () {
		global $srf_http;
		foreach ( array( 'pending', 'failed', 'canceled', 'requires_action' ) as $status ) {
			$srf_http->refunds = array(); $id = srf_fixture(); $srf_http->status = $status; $dto = Refunds::request( $id, wp_generate_uuid4(), '10.00' );
			srf_assert( is_array( $dto ) && $status === $dto['operations'][0]['status'] && 0 === count( srf_order( $id )->get_refunds() ), 'Unconfirmed refund marked Woo complete.' );
			if ( in_array( $status, array( 'pending', 'requires_action' ), true ) ) { srf_assert( ! $dto['can_request'], 'Unsettled refund allowed another request.' ); }
		}
	} );
	srf_case( 'lost_response_recovers_by_metadata_not_a_second_post', function () {
		global $srf_http; $id = srf_fixture(); $uuid = wp_generate_uuid4(); $srf_http->status = 'lost_response'; $dto = Refunds::request( $id, $uuid, '10.00' );
		srf_assert( is_array( $dto ) && 'unknown' === $dto['operations'][0]['status'] && ! $dto['can_request'], 'Lost response did not reserve uncertain amount.' );
		$srf_http->status = 'succeeded'; $dto = Refunds::request( $id, $uuid, '10.00' );
		srf_assert( 1 === $srf_http->posts() && is_array( $dto ) && 'succeeded' === $dto['operations'][0]['status'] && 1 === count( srf_order( $id )->get_refunds() ), 'Reconciliation lost or duplicated refund.' );
	} );
	srf_case( 'dashboard_refund_sync_is_bound_amount_only_and_idempotent', function () {
		global $srf_http; $id = srf_fixture(); $refund = $srf_http->add_refund( 2500 );
		$r = Refunds::handle_event( 'refund.created', $refund, false ); Refunds::handle_event( 'refund.updated', $refund, false );
		srf_assert( is_array( $r ) && '75.00' === $r['remaining_amount'] && 0 === $srf_http->posts() && 1 === count( srf_order( $id )->get_refunds() ), 'Dashboard refund sync failed or created money movement.' );
	} );
	srf_case( 'original_live_mode_is_independent_of_current_test_settings', function () {
		global $srf_http; $id = srf_fixture( 'USD', '100.00', 'live' ); $r = Refunds::request( $id, wp_generate_uuid4(), '10.00' );
		srf_assert( is_array( $r ) && 'live' === $r['mode'] && 1 === $srf_http->posts(), 'Original mode was not preserved.' );
		$srf_http->session['livemode'] = false; $r = Refunds::request( $id, wp_generate_uuid4(), '10.00' );
		srf_assert( is_wp_error( $r ) && 1 === $srf_http->posts(), 'Cross-mode payment was accepted.' );
	} );
	srf_case( 'legacy_missing_binding_and_edited_order_fail_closed', function () {
		global $srf_http; $id = srf_fixture(); $o = srf_order( $id ); $o->delete_meta_data( 'sahcfwc_checkout_mode' ); $o->save();
		srf_assert( is_wp_error( Refunds::request( $id, wp_generate_uuid4(), '1.00' ) ) && 0 === $srf_http->posts(), 'Legacy payment mode was guessed.' );
		$id = srf_fixture(); $o = srf_order( $id ); $o->set_total( '90' ); $o->save();
		srf_assert( is_wp_error( Refunds::request( $id, wp_generate_uuid4(), '1.00' ) ) && 0 === $srf_http->posts(), 'Edited order total was accepted.' );
	} );
	srf_case( 'currency_and_metadata_mismatches_never_move_money', function () {
		global $srf_http; $id = srf_fixture(); $srf_http->intent['currency'] = 'eur';
		srf_assert( is_wp_error( Refunds::request( $id, wp_generate_uuid4(), '10.00' ) ) && 0 === $srf_http->posts(), 'Mismatched integration currency accepted.' );
		$srf_http->intent['currency'] = 'usd'; $srf_http->session['metadata']['sahcfwc_order_key'] = 'incorrect';
		srf_assert( is_wp_error( Refunds::request( $id, wp_generate_uuid4(), '10.00' ) ) && 0 === $srf_http->posts(), 'Mismatched order binding accepted.' );
	} );
	srf_case( 'bounded_listing_and_charge_inconsistency_fail_closed', function () {
		global $srf_http; $id = srf_fixture(); $srf_http->has_more = true;
		srf_assert( is_wp_error( Refunds::request( $id, wp_generate_uuid4(), '10.00' ) ) && 0 === $srf_http->posts(), 'Truncated refund list allowed a request.' );
		$srf_http->has_more = false; $srf_http->charge['amount_refunded'] = 1000;
		srf_assert( is_wp_error( Refunds::request( $id, wp_generate_uuid4(), '10.00' ) ) && 0 === $srf_http->posts(), 'Charge/list discrepancy allowed a request.' );
	} );
	srf_case( 'many_dashboard_pending_refunds_have_bounded_individual_gets', function () {
		global $srf_http; $id = srf_fixture();
		for ( $i = 0; $i < 20; ++$i ) { $srf_http->add_refund( 100, 'pending' ); }
		$r = Refunds::reconcile( $id );
		srf_assert( is_array( $r ) && 20 === count( $r['operations'] ) && ! $r['can_request'], 'Dashboard pending inventory was not safely synchronized.' );
		$srf_http->calls = array(); $r = Refunds::reconcile( $id );
		$individual = array_filter( $srf_http->calls, function ( $call ) { return 'get' === $call['method'] && 0 === strpos( $call['route'], '/v1/refunds/' ); } );
		srf_assert( is_array( $r ) && 20 === count( $r['operations'] ) && 5 === count( $srf_http->calls ) && 1 === count( $individual ) && 0 === $srf_http->posts(), 'Many pending refunds caused an unbounded request series or new money movement.' );
		srf_assert( 0 === count( srf_order( $id )->get_refunds() ), 'Pending Dashboard refunds finalized Woo records.' );
	} );
	srf_case( 'currency_precision_zero_three_and_special_decimal', function () {
		global $srf_http;
		foreach ( array( array( 'JPY', '100', '10', '90' ), array( 'KWD', '100.00', '10.010', '89.990' ), array( 'UGX', '100.00', '10.00', '90.00' ) ) as $case ) {
			$srf_http->refunds = array(); $id = srf_fixture( $case[0], $case[1] ); $r = Refunds::request( $id, wp_generate_uuid4(), $case[2] );
			srf_assert( is_array( $r ) && $case[3] === $r['remaining_amount'], 'Currency precision failed: ' . $case[0] );
		}
		$r = Refunds::request( $id, wp_generate_uuid4(), '0.50' ); srf_assert( is_wp_error( $r ), 'Fractional UGX was silently rounded.' );
	} );
	srf_case( 'adaptive_pricing_uses_integration_not_presentment_amount', function () {
		global $srf_http; $id = srf_fixture(); $srf_http->session['presentment_details'] = array( 'presentment_amount' => 9500, 'presentment_currency' => 'eur' ); $srf_http->intent['presentment_details'] = $srf_http->session['presentment_details'];
		$r = Refunds::request( $id, wp_generate_uuid4(), '10.00' ); srf_assert( is_array( $r ) && 'usd' === $r['currency'] && 1000 === reset( $srf_http->refunds )['amount'], 'Refund used presentment FX instead of integration currency.' );
	} );
	srf_case( 'read_errors_are_generic_and_leave_new_request_unstarted', function () {
		global $srf_http; $id = srf_fixture(); $srf_http->throw_get = true; $r = Refunds::request( $id, wp_generate_uuid4(), '10.00' );
		srf_assert( is_wp_error( $r ) && false === $r->get_error_data()['request_started'] && false === strpos( $r->get_error_message(), 'PRIVATE' ) && 0 === $srf_http->posts(), 'Error leaked private data or started money movement.' );
	} );
	srf_case( 'quantity_reconciled_snapshot_refunds_final_paid_amount', function () {
		global $srf_http; $id = srf_fixture( 'USD', '150.00' ); $o = srf_order( $id ); $o->update_meta_data( 'sahcfwc_quantity_adjustment_enabled', 'yes' ); $o->save();
		$r = Refunds::request( $id, wp_generate_uuid4(), '150.00' ); srf_assert( is_array( $r ) && '0.00' === $r['remaining_amount'] && ! $r['needs_review'], 'Final reconciled payment total was not refundable.' );
	} );
	srf_case( 'scheduled_reconciliation_is_bounded_and_never_posts', function () {
		global $srf_http; $id = srf_fixture(); $srf_http->status = 'pending'; Refunds::request( $id, wp_generate_uuid4(), '10.00' );
		for ( $i = 0; $i < 8; ++$i ) { wp_clear_scheduled_hook( Refunds::CRON_HOOK, array( $id ) ); Refunds::scheduled_reconcile( $id ); }
		srf_assert( 1 === $srf_http->posts() && 5 === srf_ledger( $id )['scheduled_attempts'] && ! wp_next_scheduled( Refunds::CRON_HOOK, array( $id ) ), 'Scheduler exceeded its budget or retried a POST.' );
	} );
} finally {
	$wpdb->query( 'ROLLBACK' ); wp_cache_flush();
}
$after = $counts();
$srf_results['database_rollback_preserved_counts'] = $before === $after;
echo wp_json_encode( array( 'storage' => $srf_active_storage, 'assertions' => $srf_assertions, 'cases' => $srf_results, 'passed' => ! count( array_filter( $srf_results, function ( $r ) { return true !== $r; } ) ) ), JSON_PRETTY_PRINT ) . PHP_EOL;
if ( count( array_filter( $srf_results, function ( $r ) { return true !== $r; } ) ) ) { WP_CLI::halt( 1 ); }
