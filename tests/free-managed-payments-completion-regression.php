<?php
/** Pure mocked completion checks. No WordPress, database, keys or external IO. */
namespace {
	class WP_Error { private $code, $data; public function __construct( $c, $m = '', $d = array() ) { $this->code = $c; $this->data = $d; } public function get_error_code() { return $this->code; } public function get_error_data() { return $this->data; } }
	function is_wp_error( $v ) { return $v instanceof WP_Error; }
	function __( $s, $d = '' ) { return $s; }
	function wp_json_encode( $v ) { return json_encode( $v ); }
	function wp_cache_delete( $id, $group ) {}
	class WC_Data { public static function generate_meta_cache_key( $id, $group ) { return $group . $id; } }
	class WC_Data_Store { public static function load( $kind ) { return new self(); } public function get_current_class_name() { return __CLASS__; } public function clear_cached_data( $ids ) {} }
	class MP_Fake_DB { public $last_error = '', $prefix = 'mock_'; public function prepare( $sql, $id ) { return $id; } public function get_col( $id ) { $o = new WC_Order( $id ); return array_merge( array_keys( $o->items ), array_keys( $o->coupons ), array_keys( $o->taxes ) ); } }
	$wpdb = new MP_Fake_DB();
	class MP_Fake_Store { public function get_stock_reduced( $id ) { return true; } public function get_recorded_coupon_usage_counts( $order ) { return true; } }
	class WC_Order_Item_Product {
		public $data; public function __construct( $data ) { $this->data = $data; }
		public function __call( $method, $args ) {
			$key = substr( $method, 4 );
			if ( 'set_' === substr( $method, 0, 4 ) ) { $this->data[$key . '_minor'] = (int) round( (float) $args[0] * 100 ); return; }
			return $this->data[$key] ?? null;
		}
		public function set_taxes( $taxes ) { $this->data['taxes'] = $taxes; $this->data['subtotal_tax_minor'] = (int) round( array_sum( $taxes['subtotal'] ) * 100 ); $this->data['total_tax_minor'] = (int) round( array_sum( $taxes['total'] ) * 100 ); }
	}
	class MP_Fake_Coupon { public $data; public function __construct( $data ) { $this->data = $data; } public function set_discount( $v ) { $this->data['discount_minor'] = (int) round( (float) $v * 100 ); } public function set_discount_tax( $v ) { $this->data['discount_tax_minor'] = (int) round( (float) $v * 100 ); } }
	class WC_Order_Item_Tax {
		public $data = array( 'rate_id' => 0, 'name' => '', 'label' => '', 'compound' => false, 'tax_total_minor' => 0, 'shipping_tax_total_minor' => 0 );
		public function __call( $method, $args ) {
			$key = substr( $method, 4 ); $money = in_array( $key, array( 'tax_total', 'shipping_tax_total' ), true );
			if ( 'set_' === substr( $method, 0, 4 ) ) { $this->data[$key . ( $money ? '_minor' : '' )] = $money ? (int) round( (float) $args[0] * 100 ) : $args[0]; return; }
			return $money ? (string) ( $this->data[$key . '_minor'] / 100 ) : ( $this->data[$key] ?? null );
		}
	}
	class WC_Order {
		public static $saved = array(), $save_count = 0, $fail_at = 0, $drop_at = 0;
		public $id = 10, $meta = array(), $source = array(), $items = array(), $taxes = array(), $coupons = array(), $status = 'pending';
		public function __construct( $id = 0 ) { if ( $id && isset( self::$saved[$id] ) ) { foreach ( unserialize( self::$saved[$id] ) as $key => $value ) { $this->$key = $value; } } }
		public function get_id() { return $this->id; } public function get_currency() { return 'USD'; } public function get_order_key() { return 'local_order_binding_fixture'; }
		public function get_payment_method() { return 'sahcfwc_stripe_checkout'; } public function get_status() { return $this->status; }
		public function has_status( $statuses ) { return in_array( $this->status, (array) $statuses, true ); } public function is_paid() { return in_array( $this->status, array( 'processing', 'completed' ), true ); }
		public function get_data_store() { return new MP_Fake_Store(); }
		public function get_meta( $key, $single = true ) { return $this->meta[$key] ?? ''; } public function update_meta_data( $key, $v ) { $this->meta[$key] = $v; } public function delete_meta_data( $key ) { unset( $this->meta[$key] ); }
		public function get_items( $kind ) { if ( 'tax' === $kind ) { return $this->taxes; } if ( 'coupon' === $kind ) { return $this->coupons; } return $this->items; }
		public function get_item( $id, $db = true ) { return $this->items[$id] ?? $this->coupons[$id] ?? null; }
		public function remove_item( $id ) { unset( $this->taxes[$id] ); } public function add_item( $item ) { $this->taxes[900 + count( $this->taxes )] = $item; }
		public function read_meta_data( $force = false ) {}
		public function save() { ++self::$save_count; if ( self::$drop_at !== self::$save_count ) { self::$saved[$this->id] = serialize( get_object_vars( $this ) ); } if ( self::$fail_at === self::$save_count ) { throw new \RuntimeException( 'Simulated interrupted save.' ); } return $this->id; }
		public function __call( $method, $args ) {
			$map = array( 'set_discount_total' => 'discount_minor', 'set_discount_tax' => 'discount_tax_minor', 'set_cart_tax' => 'cart_tax_minor', 'set_shipping_tax' => 'shipping_tax_minor', 'set_shipping_total' => 'shipping_minor', 'set_total' => 'total_minor' );
			if ( isset( $map[$method] ) ) { $this->source[$map[$method]] = (int) round( (float) $args[0] * 100 ); return; }
			throw new \RuntimeException( 'Unexpected order method.' );
		}
	}
}
namespace SAHCFWC\Classes {
	class SAHCFWC_Money { public static function multiplier( $currency ) { return 100; } public static function to_minor( $amount, $currency ) { return (int) round( (float) $amount * 100 ); } }
	class SAHCFWC_Managed_Payments_Checkout {
		public static function order_binding( $o ) { return hash_hmac( 'sha256', 'sahcfwc-managed-order-' . $o->get_id(), $o->get_order_key() ); }
		public static function source_hash( $source ) { return hash( 'sha256', json_encode( self::sort( $source ) ) ); }
		private static function sort( $v ) { if ( ! is_array( $v ) ) { return $v; } ksort( $v, SORT_STRING ); foreach ( $v as $k => $x ) { $v[$k] = self::sort( $x ); } return $v; }
		public static function source( $o ) {
			$s = $o->source; $s['items'] = $s['coupons'] = $s['tax_items'] = array();
			foreach ( $o->items as $id => $item ) { $s['items'][$id] = $item->data; }
			foreach ( $o->coupons as $id => $coupon ) { $s['coupons'][$id] = $coupon->data; }
			foreach ( $o->taxes as $id => $tax ) { $s['tax_items'][$id] = $tax->data; unset( $s['tax_items'][$id]['name'] ); }
			return self::sort( $s );
		}
		public static function validate_source( $o, $c ) { return self::source_hash( self::source( $o ) ) === $c['snapshot']['source_snapshot_hash'] ? true : new \WP_Error( 'changed' ); }
	}
}
namespace {
	require_once dirname( __DIR__ ) . '/includes/classes/class-sahcfwc-managed-payments-completion.php';
	use SAHCFWC\Classes\SAHCFWC_Managed_Payments_Completion as MP;
	use SAHCFWC\Classes\SAHCFWC_Managed_Payments_Checkout as Checkout;
	use SAHCFWC\Classes\SAHCFWC_Managed_Payments_Contract as Contract;
	$assertions = 0; $cases = array();
	function mp_assert( $value, $label ) { global $assertions; ++$assertions; if ( ! $value ) { throw new RuntimeException( $label ); } }
	function mp_case( $name, $cb ) { global $cases; $cb(); $cases[] = $name; }
	class MP_Fake_Sessions { public $lines, $more = false, $throws = false; public function allLineItems( $id, $params ) { if ( $this->throws ) { throw new RuntimeException( 'Private provider failure.' ); } return array( 'data' => $this->lines, 'has_more' => $this->more ); } }
	class MP_Fake_Intents { public $intent; public function retrieve( $id, $params ) { return $this->intent; } }
	function mp_fixture( $inclusive = false, $quantity = 3 ) {
		WC_Order::$save_count = 0; WC_Order::$fail_at = 0; WC_Order::$drop_at = 0;
		$o = new WC_Order(); $net = $inclusive ? 1000 : 1001; $tax = $inclusive ? 200 : 0;
		$o->source = array( 'version' => 1, 'order_id' => 10, 'currency' => 'usd', 'prices_include_tax' => $inclusive,
			'total_minor' => $net + $tax, 'cart_tax_minor' => $tax, 'shipping_minor' => 0, 'shipping_tax_minor' => 0, 'discount_minor' => 250, 'discount_tax_minor' => $inclusive ? 50 : 0 );
		$o->items[11] = new WC_Order_Item_Product( array( 'order_item_id' => 11, 'product_id' => 100, 'variation_id' => 0, 'quantity' => $quantity, 'name' => 'Digital software',
			'subtotal_minor' => $net + 250, 'total_minor' => $net, 'subtotal_tax_minor' => $inclusive ? 250 : 0, 'total_tax_minor' => $tax,
			'taxes' => $inclusive ? array( 'subtotal' => array( 5 => '2.50' ), 'total' => array( 5 => '2.00' ) ) : array( 'subtotal' => array(), 'total' => array() ) ) );
		$o->coupons[12] = new MP_Fake_Coupon( array( 'code' => 'LOCALQA', 'discount_minor' => 250, 'discount_tax_minor' => $inclusive ? 50 : 0 ) );
		if ( $inclusive ) { $t = new WC_Order_Item_Tax(); $t->data = array( 'name' => 'LOCAL-TAX', 'rate_id' => 5, 'label' => 'Original Woo tax', 'compound' => false, 'tax_total_minor' => 200, 'shipping_tax_total_minor' => 0 ); $o->taxes[13] = $t; }
		$source = Checkout::source( $o );
		$s = array( 'order_id' => 10, 'order_binding' => Checkout::order_binding( $o ), 'source_snapshot_hash' => Checkout::source_hash( $source ), 'generation' => 0,
			'mode' => 'test', 'credential_scope' => str_repeat( 'd', 64 ), 'currency' => 'usd', 'experience' => 'hosted', 'tax_behavior' => $inclusive ? 'inclusive' : 'exclusive',
			'expires_at' => 1900000000, 'store_origin' => 'https://store.example', 'return_urls' => array( 'success_url' => 'https://store.example/?sessionid={CHECKOUT_SESSION_ID}', 'cancel_url' => 'https://store.example/cart/' ),
			'lines' => array( array( 'order_item_id' => 11, 'product_id' => 100, 'variation_id' => 0, 'quantity' => $quantity, 'name' => 'Digital software', 'tax_code' => 'txcd_10202003', 'amount_minor' => $net + $tax ) ) );
		$c = Contract::build( $s, array( 'usd' ) );
		$o->meta = array( 'sahcfwc_payment_model' => 'managed', MP::CONTRACT => $c, MP::SOURCE => $source, 'sahcfwc_checkout_mode' => 'test', 'sahcfwc_checkout_currency' => 'usd',
			'sahcfwc_checkout_expected_amount' => $c['amount_minor'], 'sahcfwc_stripe_checkout_session_id' => 'cs_test_mp_fixture',
			'sahcfwc_mp_coupon_holds' => array( 'version' => 1, 'global' => array(), 'users' => array(), 'identity_hash' => '' ) );
		$lines = array(); $gross = $net_total = $tax_total = 0;
		foreach ( $c['request_params']['line_items'] as $i => $row ) {
			$amount = $row['quantity'] * $row['price_data']['unit_amount']; $line_tax = $inclusive ? (int) round( $amount / 6 ) : (int) round( $amount / 5 ); $line_net = $inclusive ? $amount - $line_tax : $amount;
			$price = $row['price_data']; $price['product'] = $price['product_data']; unset( $price['product_data'] ); $price['product']['id'] = 'prod_fixture_' . $i; $price['type'] = 'one_time'; $price['livemode'] = false;
			$lines[] = array( 'id' => 'li_fixture_' . $i, 'currency' => 'usd', 'quantity' => $row['quantity'], 'price' => $price, 'amount_subtotal' => $amount, 'amount_tax' => $line_tax, 'amount_total' => $line_net + $line_tax, 'amount_discount' => 0 );
			$gross += $line_net + $line_tax; $net_total += $line_net; $tax_total += $line_tax;
		}
		$session = array( 'id' => 'cs_test_mp_fixture', 'mode' => 'payment', 'currency' => 'usd', 'livemode' => false, 'managed_payments' => array( 'enabled' => true ),
			'metadata' => $c['request_params']['metadata'], 'status' => 'complete', 'payment_status' => 'paid', 'payment_intent' => 'pi_fixture', 'automatic_tax' => array( 'enabled' => true, 'status' => 'complete' ),
			'amount_subtotal' => $inclusive ? $gross : $net_total, 'amount_total' => $gross, 'total_details' => array( 'amount_discount' => 0, 'amount_shipping' => 0, 'amount_tax' => $tax_total ) );
		$intents = new MP_Fake_Intents(); $intents->intent = array( 'id' => 'pi_fixture', 'livemode' => false, 'currency' => 'usd', 'amount' => $gross, 'amount_received' => $gross, 'status' => 'succeeded', 'metadata' => $c['request_params']['metadata'] );
		$sessions = new MP_Fake_Sessions(); $sessions->lines = $lines; $client = (object) array( 'checkout' => (object) array( 'sessions' => $sessions ), 'paymentIntents' => $intents ); $o->save();
		return array( $o, $session, $client );
	}
	mp_case( 'exclusive_and_inclusive_apply_and_idempotency', function () {
		foreach ( array( false, true ) as $inclusive ) {
			list( $o, $s, $client ) = mp_fixture( $inclusive ); $before = Checkout::source( $o );
			mp_assert( true === MP::validate( $o, $s, $client ), 'Read-only validation failed.' ); mp_assert( $before === Checkout::source( $o ), 'Validation changed order.' );
			mp_assert( true === MP::validate( $o, $s, $client, true ), 'Apply failed.' ); $ledger = $o->get_meta( MP::LEDGER );
			mp_assert( true === MP::validate_final_order( $o, $ledger ), 'Native final ledger failed.' ); mp_assert( 'unconfirmed' === $ledger['tax_responsibility'], 'Tax remittance inferred.' );
			mp_assert( $s['amount_total'] === $o->source['total_minor'] && $s['total_details']['amount_tax'] === $o->source['cart_tax_minor'], 'Wrong order tax or total.' );
			mp_assert( $ledger['subtotal_minor'] === $s['amount_total'] - $s['total_details']['amount_tax'], 'Stripe inclusive price subtotal was mistaken for Woo net.' );
			mp_assert( ( $inclusive ? 300 : 250 ) === $ledger['discount_minor'] && 0 === $o->source['discount_tax_minor'], 'Coupon saving changed.' );
			mp_assert( $ledger['items'][11]['net_minor'] + $ledger['discount_minor'] === $o->items[11]->data['subtotal_minor'], 'Derived subtotal wrong.' );
			$writes = WC_Order::$save_count; mp_assert( true === MP::validate( $o, $s, $client, true ) && $writes === WC_Order::$save_count, 'Duplicate finalization wrote again.' );
			$o->status = 'refunded'; mp_assert( true === MP::validate_final_order( $o, $ledger ), 'Amount-only refund invalidated original financial ledger.' );
		}
	} );
	mp_case( 'session_identity_and_financial_tampering', function () {
		$mutators = array(
			function ( &$s ) { $s['id'] = 'cs_wrong'; }, function ( &$s ) { $s['mode'] = 'subscription'; }, function ( &$s ) { $s['currency'] = 'eur'; },
			function ( &$s ) { $s['livemode'] = true; }, function ( &$s ) { $s['managed_payments']['enabled'] = 'true'; },
			function ( &$s ) { $s['metadata']['sahcfwc_order_binding'] = str_repeat( 'a', 64 ); }, function ( &$s ) { $s['amount_total']++; },
			function ( &$s ) { $s['amount_subtotal'] = (string) $s['amount_subtotal']; }, function ( &$s ) { $s['total_details']['amount_tax']++; },
			function ( &$s ) { $s['total_details']['amount_discount'] = 1; }, function ( &$s ) { $s['total_details']['amount_shipping'] = 1; },
			function ( &$s ) { $s['payment_status'] = 'no_payment_required'; }, function ( &$s ) { $s['payment_intent'] = ''; },
			function ( &$s ) { $s['automatic_tax']['enabled'] = false; }, function ( &$s ) { $s['automatic_tax']['status'] = 'requires_location_inputs'; }, function ( &$s ) { $s['automatic_tax']['status'] = 'failed'; },
			function ( &$s ) { $s['presentment_details'] = array( 'presentment_amount' => 1200.0, 'presentment_currency' => 'cad' ); }
		);
		foreach ( $mutators as $mutate ) { list( $o, $s, $client ) = mp_fixture(); $mutate( $s ); mp_assert( is_wp_error( MP::validate( $o, $s, $client, true ) ), 'Bad session accepted.' ); mp_assert( '' === $o->get_meta( MP::FINAL_SESSION ), 'Bad session finalized.' ); }
	} );
	mp_case( 'line_binding_and_amount_tampering', function () {
		$mutators = array(
			function ( &$l ) { $l['quantity']++; }, function ( &$l ) { $l['price']['unit_amount']++; }, function ( &$l ) { $l['price']['tax_behavior'] = 'inclusive'; },
			function ( &$l ) { $l['price']['type'] = 'recurring'; }, function ( &$l ) { $l['price']['livemode'] = true; }, function ( &$l ) { $l['price']['product']['tax_code'] = 'txcd_10103000'; },
			function ( &$l ) { $l['price']['product']['metadata']['sahcfwc_product_id'] = '101'; }, function ( &$l ) { $l['price']['product']['metadata']['sahcfwc_contract_hash'] = 'changed'; },
			function ( &$l ) { $l['amount_discount'] = 1; }, function ( &$l ) { $l['amount_tax']++; }, function ( &$l ) { $l['currency'] = 'eur'; },
			function ( &$l ) { $l['price']['recurring'] = array( 'interval' => 'month' ); }, function ( &$l ) { $l['price']['transform_quantity'] = array( 'divide_by' => 2 ); }
		);
		foreach ( $mutators as $mutate ) { list( $o, $s, $c ) = mp_fixture(); $mutate( $c->checkout->sessions->lines[0] ); mp_assert( is_wp_error( MP::validate( $o, $s, $c ) ), 'Bad line accepted.' ); }
		list( $o, $s, $c ) = mp_fixture(); $c->checkout->sessions->lines[] = $c->checkout->sessions->lines[0]; mp_assert( is_wp_error( MP::validate( $o, $s, $c ) ), 'Duplicate line accepted.' );
		list( $o, $s, $c ) = mp_fixture(); array_pop( $c->checkout->sessions->lines ); mp_assert( is_wp_error( MP::validate( $o, $s, $c ) ), 'Missing line accepted.' );
		list( $o, $s, $c ) = mp_fixture(); $c->checkout->sessions->more = true; mp_assert( is_wp_error( MP::validate( $o, $s, $c ) ), 'Unbounded pagination accepted.' );
		list( $o, $s, $c ) = mp_fixture(); $c->checkout->sessions->throws = true; mp_assert( 503 === MP::validate( $o, $s, $c )->get_error_data()['status'], 'Transport failure not retryable.' );
		list( $o, $s, $c ) = mp_fixture( true );
		foreach ( $c->checkout->sessions->lines as &$line ) { $line['amount_subtotal'] -= $line['amount_tax']; } unset( $line );
		$s['amount_subtotal'] -= $s['total_details']['amount_tax']; mp_assert( is_wp_error( MP::validate( $o, $s, $c ) ), 'Wrong inclusive net-subtotal API shape accepted.' );
	} );
	mp_case( 'intent_and_presentment_verification', function () {
		foreach ( array( 'id' => 'pi_other', 'livemode' => true, 'currency' => 'eur', 'amount' => 5, 'amount_received' => 0, 'status' => 'processing', 'metadata' => array() ) as $field => $value ) {
			list( $o, $s, $c ) = mp_fixture(); $c->paymentIntents->intent[$field] = $value; mp_assert( is_wp_error( MP::validate( $o, $s, $c ) ), 'Bad intent accepted.' );
		}
		list( $o, $s, $c ) = mp_fixture(); $p = array( 'presentment_currency' => 'cad', 'presentment_amount' => 1700 ); $s['presentment_details'] = $p; $c->paymentIntents->intent['presentment_details'] = $p;
		mp_assert( true === MP::validate( $o, $s, $c, true ), 'Presentment rejected.' ); mp_assert( 1700 === $o->get_meta( MP::LEDGER )['presentment']['amount_minor'], 'Presentment not retained.' );
		$c->paymentIntents->intent['presentment_details']['presentment_amount']++; mp_assert( is_wp_error( MP::validate( $o, $s, $c ) ), 'Different presentment accepted.' );
	} );
	mp_case( 'pending_then_paid_and_late_presentment', function () {
		list( $o, $s, $c ) = mp_fixture(); $s['payment_status'] = 'unpaid'; $c->paymentIntents->intent['status'] = 'processing'; $c->paymentIntents->intent['amount_received'] = 0;
		mp_assert( true === MP::validate( $o, $s, $c, true ), 'Pending accounting failed.' );
		$s['payment_status'] = 'paid'; $c->paymentIntents->intent['status'] = 'succeeded'; $c->paymentIntents->intent['amount_received'] = $s['amount_total'];
		$s['presentment_details'] = array( 'presentment_currency' => 'cad', 'presentment_amount' => 1700 );
		mp_assert( true === MP::validate( $o, $s, $c, true ), 'Delayed confirmation failed.' ); mp_assert( 1700 === $o->get_meta( MP::LEDGER )['presentment']['amount_minor'], 'Late presentment was lost.' );
	} );
	mp_case( 'local_order_contract_and_ledger_mutation', function () {
		list( $o, $s, $c ) = mp_fixture(); $o->items[11]->data['total_minor']++; mp_assert( is_wp_error( MP::validate( $o, $s, $c ) ), 'Edited source accepted.' );
		list( $o, $s, $c ) = mp_fixture(); $o->meta[MP::SOURCE]['total_minor']++; mp_assert( is_wp_error( MP::validate( $o, $s, $c ) ), 'Corrupt source accepted.' );
		list( $o, $s, $c ) = mp_fixture(); $o->meta[MP::CONTRACT]['request_params']['line_items'][0]['quantity']++; mp_assert( is_wp_error( MP::validate( $o, $s, $c ) ), 'Corrupt contract accepted.' );
		list( $o, $s, $c ) = mp_fixture(); mp_assert( true === MP::validate( $o, $s, $c, true ), 'Setup apply failed.' ); $ledger = $o->get_meta( MP::LEDGER );
		$expected = $o->meta['sahcfwc_checkout_expected_amount'];
		foreach ( array( $expected . '.5', $expected . 'e0', (float) $expected ) as $bad ) {
			$o->meta['sahcfwc_checkout_expected_amount'] = $bad; mp_assert( is_wp_error( MP::validate_final_order( $o, $ledger ) ), 'Malformed expected-amount metadata accepted.' );
		}
		$o->meta['sahcfwc_checkout_expected_amount'] = (string) $expected; mp_assert( true === MP::validate_final_order( $o, $ledger ), 'Database integer string rejected.' );
		$o->source['total_minor']++; mp_assert( is_wp_error( MP::validate_final_order( $o, $ledger ) ), 'Changed final gross accepted.' ); $o->source['total_minor']--;
		$o->items[11]->data['taxes']['total'][0] = '1.00'; mp_assert( is_wp_error( MP::validate_final_order( $o, $ledger ) ), 'Changed native tax allocation accepted.' );
	} );
	mp_case( 'interrupted_accounting_writes_resume_only_exact_target', function () {
		foreach ( array( 2, 3, 4, 5 ) as $fail_at ) {
			list( $o, $s, $c ) = mp_fixture( true ); WC_Order::$fail_at = $fail_at;
			mp_assert( is_wp_error( MP::validate( $o, $s, $c, true ) ), 'Interrupted save not reported.' );
			WC_Order::$fail_at = 0; $o = new WC_Order( 10 ); mp_assert( true === MP::validate( $o, $s, $c, true ), 'Exact interrupted save did not resume.' );
		}
		list( $o, $s, $c ) = mp_fixture(); WC_Order::$fail_at = 3; MP::validate( $o, $s, $c, true ); WC_Order::$fail_at = 0;
		$o = new WC_Order( 10 ); $o->items[11]->data['total_minor'] += 7; mp_assert( is_wp_error( MP::validate( $o, $s, $c, true ) ), 'Foreign partial edit accepted.' );
	} );
	 mp_case( 'silent_storage_failure_requires_durable_journal_and_markers', function () {
		foreach ( array( 2, 3, 4, 5 ) as $drop_at ) {
			list( $o, $s, $c ) = mp_fixture( true ); $original = Checkout::source( $o ); WC_Order::$drop_at = $drop_at;
			mp_assert( is_wp_error( MP::validate( $o, $s, $c, true ) ), 'Silent save loss passed finalization.' );
			if ( 2 === $drop_at ) {
				mp_assert( $original === Checkout::source( $o ) && $original === Checkout::source( new WC_Order( 10 ) ), 'Financial write happened without durable journal.' );
			}
			WC_Order::$drop_at = 0; $o = new WC_Order( 10 ); mp_assert( true === MP::validate( $o, $s, $c, true ), 'Silent interrupted save could not resume safely.' );
		}
	} );
	echo json_encode( array( 'pass' => true, 'cases' => count( $cases ), 'assertions' => $assertions, 'case_names' => $cases, 'scope' => 'Mocked customer accounting only; no real WordPress, Stripe provider, tax-liability or settlement certification.' ), JSON_PRETTY_PRINT ) . PHP_EOL;
}
