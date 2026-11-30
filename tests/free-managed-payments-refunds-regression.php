<?php
/**
 * Standalone MP refund binding/remote validation/state-transition/disclosure tests.
 * No WordPress bootstrap, database, SDK transport, network, keys or emails.
 * Existing real-Woo refund lifecycle suites cover the unchanged journal machinery.
 */
function __( $text, $domain = '' ) { return $text; }
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function esc_html__( $text, $domain = '' ) { return esc_html( $text ); }
function wp_kses_post( $text ) { return $text; }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function wc_get_price_decimals() { return 2; }
function wc_price( $value, $args = array() ) { return esc_html( $args['currency'] . ' ' . $value ); }
function add_action( $hook, $callback, $priority = 10, $args = 1 ) { $GLOBALS['mpr_hooks'][] = array( $hook, $callback, $priority, $args ); }
function add_filter( $hook, $callback, $priority = 10, $args = 1 ) { add_action( $hook, $callback, $priority, $args ); }
function current_user_can( $cap, $id = 0 ) { return ! empty( $GLOBALS['mpr_caps'][$cap] ) && ( 'edit_shop_order' !== $cap || 123 === $id ); }
function wc_get_page_screen_id( $type ) { return 'woocommerce_page_wc-orders'; }
function add_meta_box( $id, $title, $callback, $screen, $context, $priority ) { $GLOBALS['mpr_boxes'][] = compact( 'id', 'screen' ); }
function wc_get_order( $id ) { return $GLOBALS['mpr_orders'][$id] ?? false; }
class WP_Error {
	public $code, $message, $data;
	public function __construct( $code, $message, $data = array() ) { $this->code = $code; $this->message = $message; $this->data = $data; }
	public function get_error_code() { return $this->code; }
}
class WP_Post { public $ID; public function __construct( $id ) { $this->ID = $id; } }
class WC_Order {
	public $meta = array(), $currency = 'USD', $total = '12.00', $status = 'processing', $gateway = 'sahcfwc_stripe_checkout', $type = 'shop_order';
	public function get_id() { return 123; }
	public function get_type() { return $this->type; }
	public function get_meta( $key, $single = true, $context = 'view' ) { return $this->meta[$key] ?? ''; }
	public function get_currency() { return $this->currency; }
	public function get_total() { return $this->total; }
	public function get_order_key() { return 'local-private-order-key'; }
	public function get_payment_method() { return $this->gateway; }
	public function get_transaction_id() { return 'pi_mpr_fixture'; }
	public function get_status() { return $this->status; }
	public function has_status( $statuses ) { return in_array( $this->status, (array) $statuses, true ); }
}
require_once dirname( __DIR__ ) . '/includes/classes/class-sahcfwc-refunds.php';
require_once dirname( __DIR__ ) . '/includes/classes/class-sahcfwc-managed-payments-accounting.php';
use SAHCFWC\Classes\SAHCFWC_Refunds as Refunds;
use SAHCFWC\Classes\SAHCFWC_Managed_Payments_Contract as Contract;
use SAHCFWC\Classes\SAHCFWC_Managed_Payments_Accounting as Accounting;

$mpr_assertions = 0; $mpr_cases = array(); $mpr_hooks = array(); $mpr_boxes = array();
$mpr_caps = array( 'manage_woocommerce' => true, 'edit_shop_order' => true );
function mpr_expect( $condition, $message ) { ++$GLOBALS['mpr_assertions']; if ( ! $condition ) { throw new RuntimeException( $message ); } }
function mpr_case( $name, $fn ) { $fn(); $GLOBALS['mpr_cases'][] = $name; }
function mpr_call( $method, ...$args ) {
	$r = new ReflectionMethod( Refunds::class, $method ); $r->setAccessible( true ); return $r->invokeArgs( null, $args );
}
function mpr_capture( $fn ) { ob_start(); try { $fn(); return ob_get_contents(); } finally { ob_end_clean(); } }
class MPR_Service {
	public $data, $calls = array();
	public function __construct( $data ) { $this->data = $data; }
	public function retrieve( $id, $params ) { $this->calls[] = array( 'retrieve', $id ); return $this->data; }
	public function all( $params ) { $this->calls[] = array( 'all', $params ); return $this->data; }
}
function mpr_fixture( $inclusive = false ) {
	$o = new WC_Order();
	$net = $inclusive ? 833 : 1000; $tax = $inclusive ? 167 : 200; $gross = $inclusive ? 1000 : 1200;
	$o->total = $inclusive ? '10.00' : '12.00';
	$c = Contract::build( array( 'order_id' => 123, 'order_binding' => str_repeat( 'a', 64 ), 'source_snapshot_hash' => str_repeat( 'b', 64 ),
		'generation' => 0, 'mode' => 'test', 'credential_scope' => str_repeat( 'c', 64 ), 'currency' => 'usd', 'experience' => 'hosted',
		'tax_behavior' => $inclusive ? 'inclusive' : 'exclusive', 'expires_at' => 1794000000, 'store_origin' => 'https://store.example',
		'return_urls' => array( 'success_url' => 'https://store.example/?sessionid={CHECKOUT_SESSION_ID}', 'cancel_url' => 'https://store.example/cart' ),
		'lines' => array( array( 'order_item_id' => 11, 'product_id' => 55, 'variation_id' => 0, 'quantity' => 1,
			'name' => 'Digital software', 'tax_code' => 'txcd_10202003', 'amount_minor' => 1000 ) ) ), array( 'usd' ) );
	$o->meta = array( 'sahcfwc_payment_model' => 'managed', 'sahcfwc_managed_payments_contract' => $c,
		'sahcfwc_checkout_mode' => 'test', 'sahcfwc_checkout_currency' => 'usd', 'sahcfwc_checkout_expected_amount' => $gross,
		'sahcfwc_stripe_checkout_session_id' => 'cs_test_mpr_fixture', 'sahcfwc_completed_session_id' => 'cs_test_mpr_fixture',
		'sahcfwc_mp_finalized_session_id' => 'cs_test_mpr_fixture',
		'sahcfwc_mp_final_ledger' => array( 'version' => 1, 'session_id' => 'cs_test_mpr_fixture', 'contract_hash' => $c['snapshot_hash'],
			'currency' => 'usd', 'subtotal_minor' => $net, 'tax_minor' => $tax, 'total_minor' => $gross, 'items' => array(),
			'presentment' => array( 'currency' => 'eur', 'amount_minor' => 1125 ), 'tax_responsibility' => 'unconfirmed' ) );
	$b = array( 'session' => 'cs_test_mpr_fixture', 'intent' => 'pi_mpr_fixture', 'mode' => 'test', 'currency' => 'usd',
		'total' => $gross, 'key_hash' => hash( 'sha256', $o->get_order_key() ), 'payment_model' => 'managed', 'contract_hash' => $c['snapshot_hash'] );
	$metadata = $c['request_params']['metadata'];
	$session = array( 'id' => $b['session'], 'object' => 'checkout.session', 'mode' => 'payment', 'status' => 'complete', 'payment_status' => 'paid',
		'livemode' => false, 'currency' => 'usd', 'amount_subtotal' => 1000, 'amount_total' => $gross, 'payment_intent' => $b['intent'], 'metadata' => $metadata,
		'managed_payments' => array( 'enabled' => true ), 'total_details' => array( 'amount_tax' => $tax, 'amount_discount' => 0, 'amount_shipping' => 0 ),
		'presentment_details' => array( 'presentment_currency' => 'eur', 'presentment_amount' => 1125 ) );
	$intent = array( 'id' => $b['intent'], 'object' => 'payment_intent', 'status' => 'succeeded', 'livemode' => false,
		'currency' => 'usd', 'amount_received' => $gross, 'amount' => $gross, 'latest_charge' => 'ch_mpr_fixture', 'metadata' => $metadata );
	$charge = array( 'id' => 'ch_mpr_fixture', 'object' => 'charge', 'status' => 'succeeded', 'paid' => true, 'captured' => true, 'livemode' => false,
		'currency' => 'usd', 'amount' => $gross, 'amount_refunded' => 0, 'refunded' => false, 'payment_intent' => $b['intent'] );
	$client = (object) array( 'checkout' => (object) array( 'sessions' => new MPR_Service( $session ) ),
		'paymentIntents' => new MPR_Service( $intent ), 'charges' => new MPR_Service( $charge ),
		'refunds' => new MPR_Service( array( 'object' => 'list', 'has_more' => false, 'data' => array() ) ) );
	$j = array( 'version' => 1, 'binding' => $b, 'verified_at' => 0, 'review' => '', 'operations' => array(), 'scheduled_attempts' => 0 );
	return array( $o, $c, $j, $client );
}
function mpr_refund( $status = 'succeeded' ) {
	return array( 'id' => 're_mpr_fixture', 'object' => 'refund', 'payment_intent' => 'pi_mpr_fixture', 'charge' => 'ch_mpr_fixture',
		'amount' => 600, 'currency' => 'usd', 'status' => $status, 'metadata' => array() );
}

mpr_case( 'managed_metadata_uses_full_opaque_binding', function () {
	list( $o, $c ) = mpr_fixture(); $metadata = $c['request_params']['metadata'];
	mpr_expect( true === mpr_call( 'metadata_matches', $metadata, $o ), 'Valid opaque MP binding rejected.' );
	mpr_expect( ! isset( $metadata['sahcfwc_order_key'] ), 'Raw order key emitted.' );
	foreach ( array_keys( $metadata ) as $key ) {
		foreach ( array( null, 123, false, array(), 'wrong' ) as $bad ) {
			$changed = $metadata; $changed[$key] = $bad;
			mpr_expect( false === mpr_call( 'metadata_matches', $changed, $o ), 'MP metadata mismatch accepted: ' . $key );
		}
	}
	$legacy = array( 'sahcfwc_order_id' => '123', 'sahcfwc_order_key' => $o->get_order_key() );
	mpr_expect( false === mpr_call( 'metadata_matches', $legacy, $o ), 'Managed order accepted ordinary binding.' );
	$o->meta['sahcfwc_payment_model'] = '';
	mpr_expect( false === mpr_call( 'metadata_matches', $legacy, $o ), 'Missing model fell back to ordinary binding.' );
	unset( $o->meta['sahcfwc_managed_payments_contract'] );
	mpr_expect( true === mpr_call( 'metadata_matches', $legacy, $o ), 'Legacy standard binding changed.' );
} );
mpr_case( 'contract_and_final_marker_corruption_fail_before_network', function () {
	foreach ( array( 'model', 'hash', 'line', 'currency', 'mode', 'final_marker', 'completed_marker', 'ledger_total', 'ledger_hash' ) as $key ) {
		list( $o, $c ) = mpr_fixture();
		if ( 'model' === $key ) { $o->meta['sahcfwc_payment_model'] = 'standard'; }
		if ( 'hash' === $key ) { $o->meta['sahcfwc_managed_payments_contract']['request_hash'] = str_repeat( 'd', 64 ); }
		if ( 'line' === $key ) { $o->meta['sahcfwc_managed_payments_contract']['request_params']['line_items'][0]['quantity'] = 2; }
		if ( 'currency' === $key ) { $o->currency = 'EUR'; }
		if ( 'mode' === $key ) { $o->meta['sahcfwc_checkout_mode'] = 'live'; }
		if ( 'final_marker' === $key ) { unset( $o->meta['sahcfwc_mp_finalized_session_id'] ); }
		if ( 'completed_marker' === $key ) { unset( $o->meta['sahcfwc_completed_session_id'] ); }
		if ( 'ledger_total' === $key ) { $o->meta['sahcfwc_mp_final_ledger']['total_minor'] = 1201; }
		if ( 'ledger_hash' === $key ) { $o->meta['sahcfwc_mp_final_ledger']['contract_hash'] = str_repeat( 'd', 64 ); }
		mpr_expect( false === mpr_call( 'binding', $o ), 'Corrupt payment state bound for refunds: ' . $key );
	}
} );
mpr_case( 'remote_integration_currency_not_customer_presentment', function () {
	list( $o, $c, $j, $client ) = mpr_fixture();
	$r = mpr_call( 'remote', $o, $j, $client );
	mpr_expect( is_array( $r ) && 'ch_mpr_fixture' === $r['charge'] && array() === $r['refunds'], 'MP remote verification failed.' );
	mpr_expect( 1 === count( $client->refunds->calls ) && 'all' === $client->refunds->calls[0][0], 'Remote verification was not read-only.' );
	$client->paymentIntents->data['currency'] = 'eur'; $client->paymentIntents->data['amount_received'] = 1125;
	mpr_expect( is_wp_error( mpr_call( 'remote', $o, $j, $client ) ), 'Presentment accepted as integration currency.' );
} );
mpr_case( 'real_inclusive_subtotal_shape_refunds_gross_without_tax_reallocation', function () {
	foreach ( array( false, true ) as $inclusive ) {
		list( $o, $c, $j, $client ) = mpr_fixture( $inclusive );
		$ledger_before = $o->meta['sahcfwc_mp_final_ledger'];
		mpr_expect( is_array( mpr_call( 'remote', $o, $j, $client ) ), 'Actual exclusive/inclusive Stripe Session shape rejected.' );
		if ( $inclusive ) {
			mpr_expect( 1000 === $client->checkout->sessions->data['amount_subtotal'] && 833 === $ledger_before['subtotal_minor']
				&& 167 === $ledger_before['tax_minor'] && 1000 === $j['binding']['total'], 'Inclusive gross-price/net-ledger fixture is incorrect.' );
		}
		$refund = mpr_refund(); $refund['amount'] = $j['binding']['total']; $client->refunds->data['data'] = array( $refund );
		$client->charges->data['amount_refunded'] = $j['binding']['total']; $client->charges->data['refunded'] = true;
		$remote = mpr_call( 'remote', $o, $j, $client ); mpr_expect( is_array( $remote ), 'Full gross refund rejected by inclusive/net distinction.' );
		$method = new ReflectionMethod( Refunds::class, 'sync' ); $method->setAccessible( true ); $method->invokeArgs( null, array( $o, &$j, $remote ) );
		$operation = reset( $j['operations'] );
		mpr_expect( $j['binding']['total'] === $operation['amount'] && ! isset( $operation['tax_minor'], $operation['line_items'] )
			&& $ledger_before === $o->meta['sahcfwc_mp_final_ledger'], 'Refund invented an allocation or changed original customer tax ledger.' );
		$client->checkout->sessions->data['total_details']['amount_tax']++;
		mpr_expect( is_wp_error( mpr_call( 'remote', $o, $j, $client ) ), 'Inclusive/exclusive tax mismatch accepted.' );
	}
} );
mpr_case( 'remote_identity_tax_and_payment_model_tampering_rejected', function () {
	foreach ( array( 'enabled', 'tax', 'discount', 'shipping', 'session_meta', 'intent_meta', 'charge_total', 'charge_currency', 'charge_mode', 'more_refunds' ) as $mutation ) {
		list( $o, $c, $j, $client ) = mpr_fixture();
		if ( 'enabled' === $mutation ) { $client->checkout->sessions->data['managed_payments']['enabled'] = false; }
		if ( 'tax' === $mutation ) { $client->checkout->sessions->data['total_details']['amount_tax'] = 201; }
		if ( 'discount' === $mutation ) { $client->checkout->sessions->data['total_details']['amount_discount'] = 1; }
		if ( 'shipping' === $mutation ) { $client->checkout->sessions->data['total_details']['amount_shipping'] = 1; }
		if ( 'session_meta' === $mutation ) { $client->checkout->sessions->data['metadata']['sahcfwc_order_binding'] = 'wrong'; }
		if ( 'intent_meta' === $mutation ) { $client->paymentIntents->data['metadata']['sahcfwc_contract_hash'] = 'wrong'; }
		if ( 'charge_total' === $mutation ) { $client->charges->data['amount'] = 1201; }
		if ( 'charge_currency' === $mutation ) { $client->charges->data['currency'] = 'eur'; }
		if ( 'charge_mode' === $mutation ) { $client->charges->data['livemode'] = true; }
		if ( 'more_refunds' === $mutation ) { $client->refunds->data['has_more'] = true; }
		mpr_expect( is_wp_error( mpr_call( 'remote', $o, $j, $client ) ), 'Remote corruption accepted: ' . $mutation );
	}
} );
mpr_case( 'external_link_refund_inventory_is_amount_only', function () {
	list( $o, $c, $j, $client ) = mpr_fixture(); $refund = mpr_refund();
	$client->refunds->data['data'] = array( $refund ); $client->charges->data['amount_refunded'] = 600;
	$r = mpr_call( 'remote', $o, $j, $client ); mpr_expect( is_array( $r ) && 1 === count( $r['refunds'] ), 'External Link refund rejected.' );
	$m = new ReflectionMethod( Refunds::class, 'sync' ); $m->setAccessible( true ); $m->invokeArgs( null, array( $o, &$j, $r ) );
	mpr_expect( 1 === count( $j['operations'] ), 'External refund not journaled.' ); $op = reset( $j['operations'] );
	mpr_expect( 600 === $op['amount'] && 'stripe' === $op['source'] && 'succeeded' === $op['status'] && 'none' === $op['finalization'], 'External refund allocation/identity changed.' );
	$m->invokeArgs( null, array( $o, &$j, $r ) ); mpr_expect( 1 === count( $j['operations'] ), 'Duplicate external event duplicated refund.' );
	mpr_expect( ! isset( $op['tax_minor'], $op['line_items'], $op['restock_items'] ), 'Invented proportional tax/stock allocation.' );
	$refund['currency'] = 'eur'; mpr_expect( false === mpr_call( 'valid_refund', $refund, $j['binding'], 'ch_mpr_fixture' ), 'Cross-currency refund accepted.' );
	$refund = mpr_refund(); $refund['payment_intent'] = 'pi_other'; mpr_expect( false === mpr_call( 'valid_refund', $refund, $j['binding'], 'ch_mpr_fixture' ), 'Cross-payment refund accepted.' );
} );
mpr_case( 'pending_success_failure_transitions_preserve_fail_closed_journal', function () {
	$m = new ReflectionMethod( Refunds::class, 'update_operation' ); $m->setAccessible( true );
	$op = mpr_call( 'operation', 600, '', 'plugin' );
	$m->invokeArgs( null, array( &$op, mpr_refund( 'pending' ) ) ); mpr_expect( 'pending' === $op['status'] && 'none' === $op['finalization'], 'Pending refund finalized.' );
	$m->invokeArgs( null, array( &$op, mpr_refund() ) ); mpr_expect( 'succeeded' === $op['status'] && 'none' === $op['finalization'], 'Success journal transition failed.' );
	$op['finalization'] = 'done'; $m->invokeArgs( null, array( &$op, mpr_refund() ) ); mpr_expect( 'done' === $op['finalization'], 'Duplicate success reset finalization.' );
	$m->invokeArgs( null, array( &$op, mpr_refund( 'failed' ) ) ); mpr_expect( 'needs_review' === $op['status'] && 'review' === $op['finalization'], 'Late failure silently rewrote amount/tax.' );
	foreach ( array( 'failed', 'canceled', 'requires_action' ) as $status ) {
		$op = mpr_call( 'operation', 600, '', 'plugin' ); $m->invokeArgs( null, array( &$op, mpr_refund( $status ) ) );
		mpr_expect( $status === $op['status'] && 'none' === $op['finalization'], 'Unsettled/failed refund finalized.' );
	}
} );
mpr_case( 'disclosure_hooks_permissions_and_no_claimed_settlement', function () {
	list( $o ) = mpr_fixture(); $GLOBALS['mpr_orders'][123] = $o;
	Accounting::register_hooks(); Accounting::register_hooks(); mpr_expect( 5 === count( $GLOBALS['mpr_hooks'] ), 'Hooks registered twice.' );
	mpr_expect( false === Accounting::order_is_editable( true, $o ), 'Managed order is editable.' );
	$plain_order = new WC_Order(); mpr_expect( true === Accounting::order_is_editable( true, $plain_order ) && false === Accounting::order_is_editable( false, $plain_order ), 'Ordinary editability changed.' );
	$damaged_order = clone $o; $damaged_order->meta['sahcfwc_payment_model'] = ''; mpr_expect( false === Accounting::order_is_editable( true, $damaged_order ), 'Damaged managed marker unlocked a bound contract.' );
	Accounting::add_meta_box( 'shop_order', new WP_Post( 123 ) ); Accounting::add_meta_box( 'woocommerce_page_wc-orders', $o );
	mpr_expect( 2 === count( $GLOBALS['mpr_boxes'] ), 'CPT/HPOS order view not registered.' );
	$GLOBALS['mpr_caps']['edit_shop_order'] = false; Accounting::add_meta_box( 'shop_order', $o );
	mpr_expect( 2 === count( $GLOBALS['mpr_boxes'] ) && '' === mpr_capture( function () use ( $o ) { Accounting::render( $o ); } ), 'Order access was not checked.' );
	$GLOBALS['mpr_caps']['edit_shop_order'] = true;
	// This intentionally incomplete ledger has no native item proof; render must not claim verified figures.
	$html = mpr_capture( function () use ( $o ) { Accounting::render( $o ); } );
	foreach ( array( 'not reconciled', 'not proof that Stripe withheld', 'withheld_tax', 'fee_net_of_withheld_tax', 'amount-only', 'not a tax invoice', 'pre-discount subtotal', 'order comparison amount' ) as $text ) {
		$haystack = 'not a tax invoice' === $text ? mpr_capture( function () use ( $o ) { Accounting::customer_notice( $o ); } ) : $html;
		mpr_expect( false !== strpos( $haystack, $text ), 'Missing disclosure: ' . $text );
	}
	mpr_expect( false === strpos( $html, 'Verified customer amounts' ), 'Invalid ledger displayed verified figures.' );
	$plain = mpr_capture( function () use ( $o ) { Accounting::email_notice( $o, true, true ); } );
	mpr_expect( false !== strpos( $plain, 'separate tax/withholding reconciliation' ) && false === strpos( $plain, '<p' ), 'Plain admin email disclosure invalid.' );
	$customer = mpr_capture( function () use ( $o ) { Accounting::email_notice( $o, false, false ); } );
	mpr_expect( false === strpos( $customer, 'withholding' ) && false !== strpos( $customer, 'not a tax invoice' ), 'Customer email leaked merchant accounting or misrepresented invoice.' );
	$o->meta['sahcfwc_payment_model'] = 'standard';
	mpr_expect( '' === mpr_capture( function () use ( $o ) { Accounting::customer_notice( $o ); Accounting::email_notice( $o, true, true ); Accounting::render( $o ); } ), 'Standard order was changed.' );
} );
echo json_encode( array( 'pass' => true, 'cases' => count( $mpr_cases ), 'assertions' => $mpr_assertions, 'case_names' => $mpr_cases,
	'scope' => 'Standalone mocked contract/remote refund binding, journal transitions and disclosures only. No WordPress, real refund finalization, database or provider calls.' ), JSON_PRETTY_PRINT ) . PHP_EOL;
