<?php
/** Standalone mocked catalog adapter tests. No WordPress, database or network. */
if ( PHP_SAPI !== 'cli' ) { exit( 'CLI only.' ); }

class WP_Error {
	private $code; private $message; private $data;
	public function __construct( $code, $message, $data = array() ) { $this->code = $code; $this->message = $message; $this->data = $data; }
	public function get_error_code() { return $this->code; }
	public function get_error_data() { return $this->data; }
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function __( $text, $domain = '' ) { return $text; }
function get_option( $key, $default = false ) {
	if ( ! empty( $GLOBALS['mpc_option_error'] ) ) { throw new RuntimeException( 'PRIVATE options failure' ); }
	return array_key_exists( $key, $GLOBALS['mpc_options'] ) ? $GLOBALS['mpc_options'][$key] : $default;
}
function wc_get_product( $id ) {
	++$GLOBALS['mpc_product_reads'];
	return $GLOBALS['mpc_products'][$id] ?? false;
}
function update_option() { throw new RuntimeException( 'Unexpected write.' ); }
function wp_remote_request() { throw new RuntimeException( 'Unexpected network call.' ); }

class WC_Product {
	public $id; public $type; public $virtual; public $meta; public $parent;
	public function __construct( $id, $type = 'simple', $virtual = true, $meta = array(), $parent = 0 ) {
		$this->id = $id; $this->type = $type; $this->virtual = $virtual; $this->meta = $meta; $this->parent = $parent;
	}
	public function get_id() { return $this->id; }
	public function get_type() { return $this->type; }
	public function get_virtual( $context = 'view' ) { mpc_edit( $context ); return $this->virtual; }
	public function get_parent_id( $context = 'view' ) { mpc_edit( $context ); return $this->parent; }
	public function meta_exists( $key ) { return array_key_exists( $key, $this->meta ); }
	public function get_meta( $key, $single = true, $context = 'view' ) { mpc_edit( $context ); return $this->meta[$key] ?? ''; }
	public function save() { throw new RuntimeException( 'Unexpected product save.' ); }
}
class WC_Product_Variation extends WC_Product {}
class WC_Cart {
	public $rows = array(); public $fees = array(); public $shipping = '0'; public $shipping_tax = '0'; public $throw_read = false;
	public function get_cart() { if ( $this->throw_read ) { throw new RuntimeException( 'PRIVATE cart failure' ); } return $this->rows; }
	public function get_fees() { return $this->fees; }
	public function get_shipping_total() { return $this->shipping; }
	public function get_shipping_tax() { return $this->shipping_tax; }
}
class WC_Order_Item_Product {
	public $id; public $owner; public $product; public $variation; public $quantity;
	public function __construct( $id, $owner, $product, $variation = 0, $quantity = 1 ) {
		$this->id = $id; $this->owner = $owner; $this->product = $product; $this->variation = $variation; $this->quantity = $quantity;
	}
	public function get_id() { return $this->id; }
	public function get_order_id( $context = 'view' ) { mpc_edit( $context ); return $this->owner; }
	public function get_product_id( $context = 'view' ) { mpc_edit( $context ); return $this->product; }
	public function get_variation_id( $context = 'view' ) { mpc_edit( $context ); return $this->variation; }
	public function get_quantity( $context = 'view' ) { mpc_edit( $context ); return $this->quantity; }
	public function save() { throw new RuntimeException( 'Unexpected item save.' ); }
}
class WC_Order {
	public $id = 91; public $type = 'shop_order'; public $items = array(); public $fees = array(); public $shipping_items = array(); public $shipping = '0'; public $shipping_tax = '0';
	public function get_id() { return $this->id; }
	public function get_type() { return $this->type; }
	public function get_items( $type = 'line_item' ) { return 'fee' === $type ? $this->fees : ( 'shipping' === $type ? $this->shipping_items : $this->items ); }
	public function get_shipping_total( $context = 'view' ) { mpc_edit( $context ); return $this->shipping; }
	public function get_shipping_tax( $context = 'view' ) { mpc_edit( $context ); return $this->shipping_tax; }
	public function save() { throw new RuntimeException( 'Unexpected order save.' ); }
}

require_once dirname( __DIR__ ) . '/includes/classes/class-sahcfwc-managed-payments-catalog.php';
use SAHCFWC\Classes\SAHCFWC_Managed_Payments_Catalog as Catalog;

$mpc_assertions = 0; $mpc_cases = array();
function mpc_edit( $context ) { if ( 'edit' !== $context ) { throw new RuntimeException( 'Untrusted view-context getter used.' ); } }
function mpc_assert( $condition, $message ) {
	++$GLOBALS['mpc_assertions'];
	if ( ! $condition ) { throw new RuntimeException( $message ); }
}
function mpc_bundle( $mode = 'enabled', $code = 'txcd_10202003', $attested = 'yes' ) {
	return array( Catalog::PRODUCT_MODE => $mode, Catalog::PRODUCT_TAX_CODE => $code, Catalog::PRODUCT_ATTESTATION => $attested );
}
function mpc_reset() {
	$GLOBALS['mpc_option_error'] = false;
	$GLOBALS['mpc_product_reads'] = 0;
	$GLOBALS['mpc_options'] = array(
		'sahcfwc_managed_payments_enabled' => 'yes', 'sahcfwc_managed_payments_merchant_attested' => 'yes',
		'sahcfwc_managed_payments_mixed_policy' => 'block', 'sahcfwc_managed_payments_standard_fallback_opt_in' => 'no',
	);
	$GLOBALS['mpc_products'] = array(
		1 => new WC_Product( 1, 'simple', true, mpc_bundle() ),
		2 => new WC_Product( 2, 'simple', false, mpc_bundle() ),
		3 => new WC_Product( 3, 'variable', false, mpc_bundle( 'enabled', 'txcd_10302000' ) ),
		4 => new WC_Product_Variation( 4, 'variation', true, array(), 3 ),
		5 => new WC_Product_Variation( 5, 'variation', false, array(), 3 ),
		6 => new WC_Product( 6, 'subscription', true, mpc_bundle() ),
	);
}
function mpc_cart( $product = 1, $variation = 0, $quantity = 1 ) {
	$cart = new WC_Cart();
	$cart->rows['stable_cart_key'] = array( 'product_id' => $product, 'variation_id' => $variation, 'quantity' => $quantity );
	return $cart;
}
function mpc_order( $product = 1, $variation = 0, $quantity = 1 ) {
	$order = new WC_Order(); $order->items[11] = new WC_Order_Item_Product( 11, 91, $product, $variation, $quantity ); return $order;
}
function mpc_fallback() {
	$GLOBALS['mpc_options']['sahcfwc_managed_payments_mixed_policy'] = 'standard';
	$GLOBALS['mpc_options']['sahcfwc_managed_payments_standard_fallback_opt_in'] = 'yes';
}
function mpc_route( $result, $route, $reason = null ) {
	mpc_assert( is_array( $result ) && $route === $result['route'], 'Unexpected route, expected ' . $route );
	if ( null !== $reason ) { mpc_assert( $reason === $result['reason']['code'], 'Unexpected decision reason.' ); }
}
function mpc_error( $result, $reason ) {
	mpc_assert( is_wp_error( $result ), 'Expected structural WP_Error.' );
	mpc_assert( $reason === $result->get_error_data()['reason'], 'Unexpected structural error reason.' );
}
function mpc_case( $name, $callback ) {
	mpc_reset(); $callback(); $GLOBALS['mpc_cases'][] = $name;
}

mpc_case( 'missing_global_setting_preserves_standard_without_catalog_reads', function () {
	$GLOBALS['mpc_options'] = array();
	mpc_route( Catalog::evaluate_cart( null ), 'standard', 'managed_payments_disabled' );
	mpc_route( Catalog::evaluate_order( null ), 'standard', 'managed_payments_disabled' );
	mpc_assert( 0 === $GLOBALS['mpc_product_reads'], 'Disabled mode looked up products.' );
} );
mpc_case( 'malformed_global_values_never_coerce', function () {
	foreach ( array( true, 1, 'true', 'YES', '', array(), null ) as $bad ) {
		$GLOBALS['mpc_options']['sahcfwc_managed_payments_enabled'] = $bad;
		mpc_route( Catalog::evaluate_cart( mpc_cart() ), 'blocked', 'invalid_global_policy' );
	}
	mpc_assert( 0 === $GLOBALS['mpc_product_reads'], 'Invalid global settings looked up products.' );
} );
mpc_case( 'merchant_attestation_required_even_for_standard_fallback', function () {
	mpc_fallback(); $GLOBALS['mpc_options']['sahcfwc_managed_payments_merchant_attested'] = 'no';
	mpc_route( Catalog::evaluate_cart( mpc_cart( 2 ) ), 'blocked', 'merchant_attestation_required' );
} );
mpc_case( 'trusted_simple_product_and_stable_cart_key', function () {
	$result = Catalog::evaluate_cart( mpc_cart() ); mpc_route( $result, 'managed', 'all_items_eligible' );
	mpc_assert( 'stable_cart_key' === $result['items'][0]['key'] && 1 === $result['items'][0]['id'], 'Stable identity missing.' );
	mpc_assert( 'txcd_10202003' === $result['items'][0]['tax_code'], 'Wrong product tax code.' );
} );
mpc_case( 'cart_data_object_cannot_override_saved_catalog', function () {
	$cart = mpc_cart( 2 ); $cart->rows['stable_cart_key']['data'] = $GLOBALS['mpc_products'][1];
	mpc_route( Catalog::evaluate_cart( $cart ), 'blocked', 'cart_not_fully_eligible' );
} );
mpc_case( 'mixed_eligible_categories_supported', function () {
	$cart = mpc_cart(); $cart->rows['other_key'] = array( 'product_id' => 3, 'variation_id' => 4, 'quantity' => 2 );
	$result = Catalog::evaluate_cart( $cart ); mpc_route( $result, 'managed' );
	mpc_assert( 2 === count( $result['items'] ) && 'txcd_10302000' === $result['items'][1]['tax_code'], 'Inherited category missing.' );
} );
mpc_case( 'missing_simple_mode_is_disabled', function () {
	unset( $GLOBALS['mpc_products'][1]->meta[Catalog::PRODUCT_MODE] );
	$result = Catalog::evaluate_cart( mpc_cart() ); mpc_route( $result, 'blocked' );
	mpc_assert( 'product_not_opted_in' === $result['items'][0]['reason'], 'Missing mode silently enabled.' );
} );
mpc_case( 'absent_variation_mode_inherits_whole_parent_bundle', function () {
	$GLOBALS['mpc_products'][4]->meta = array( Catalog::PRODUCT_TAX_CODE => 'txcd_00000000', Catalog::PRODUCT_ATTESTATION => 'no' );
	$result = Catalog::evaluate_cart( mpc_cart( 3, 4 ) ); mpc_route( $result, 'managed' );
	mpc_assert( 'parent' === $result['items'][0]['settings_source'] && 'txcd_10302000' === $result['items'][0]['tax_code'], 'Inheritance blended self values.' );
} );
mpc_case( 'variation_override_does_not_borrow_parent_fields', function () {
	$GLOBALS['mpc_products'][4]->meta = array( Catalog::PRODUCT_MODE => 'override', Catalog::PRODUCT_ATTESTATION => 'yes' );
	$result = Catalog::evaluate_cart( mpc_cart( 3, 4 ) ); mpc_route( $result, 'blocked' );
	mpc_assert( 'missing_tax_code' === $result['items'][0]['reason'], 'Override borrowed parent tax code.' );
} );
mpc_case( 'variation_override_uses_own_complete_bundle', function () {
	$GLOBALS['mpc_products'][4]->meta = mpc_bundle( 'override' );
	$result = Catalog::evaluate_cart( mpc_cart( 3, 4 ) ); mpc_route( $result, 'managed' );
	mpc_assert( 'self' === $result['items'][0]['settings_source'] && 'txcd_10202003' === $result['items'][0]['tax_code'], 'Override ignored.' );
} );
mpc_case( 'disabled_variation_does_not_inherit', function () {
	$GLOBALS['mpc_products'][4]->meta = mpc_bundle( 'disabled' );
	mpc_route( Catalog::evaluate_cart( mpc_cart( 3, 4 ) ), 'blocked' );
} );
mpc_case( 'physical_variation_remains_ineligible_under_virtual_parent_settings', function () {
	mpc_route( Catalog::evaluate_cart( mpc_cart( 3, 5 ) ), 'blocked' );
} );
mpc_case( 'missing_parent_mode_does_not_inherit_old_tax_metadata_as_opt_in', function () {
	unset( $GLOBALS['mpc_products'][3]->meta[Catalog::PRODUCT_MODE] );
	mpc_route( Catalog::evaluate_cart( mpc_cart( 3, 4 ) ), 'blocked' );
} );
mpc_case( 'malformed_product_metadata_is_not_coerced', function () {
	foreach ( array( true, 'yes', '', array() ) as $mode ) {
		$GLOBALS['mpc_products'][1]->meta[Catalog::PRODUCT_MODE] = $mode;
		$result = Catalog::evaluate_cart( mpc_cart() ); mpc_route( $result, 'blocked' );
		mpc_assert( 'invalid_classification' === $result['items'][0]['reason'], 'Malformed mode normalized.' );
	}
} );
mpc_case( 'malformed_attestation_is_not_truthy_opt_in', function () {
	$GLOBALS['mpc_products'][1]->meta[Catalog::PRODUCT_ATTESTATION] = true;
	mpc_route( Catalog::evaluate_cart( mpc_cart() ), 'blocked' );
} );
mpc_case( 'unsupported_or_unclassified_products_require_explicit_standard_opt_in', function () {
	$GLOBALS['mpc_products'][1]->meta[Catalog::PRODUCT_TAX_CODE] = '';
	mpc_route( Catalog::evaluate_cart( mpc_cart() ), 'blocked' );
	$GLOBALS['mpc_options']['sahcfwc_managed_payments_mixed_policy'] = 'standard';
	mpc_route( Catalog::evaluate_cart( mpc_cart() ), 'blocked' );
	mpc_fallback(); mpc_route( Catalog::evaluate_cart( mpc_cart() ), 'standard', 'whole_cart_standard_fallback' );
} );
mpc_case( 'unsupported_product_type_never_enters_managed_route', function () {
	$result = Catalog::evaluate_cart( mpc_cart( 6 ) ); mpc_route( $result, 'blocked', 'unsupported_cart_features' );
	mpc_assert( 'product_type_not_supported' === $result['context']['limitations'][0]['code'], 'Wrong unsupported type reason.' );
	mpc_fallback(); mpc_route( Catalog::evaluate_cart( mpc_cart( 6 ) ), 'standard', 'whole_cart_standard_fallback' );
} );
mpc_case( 'variable_parent_is_not_a_purchasable_managed_row', function () {
	mpc_route( Catalog::evaluate_cart( mpc_cart( 3 ) ), 'blocked', 'unsupported_cart_features' );
} );
mpc_case( 'fixed_whole_quantities_supported', function () {
	foreach ( array( 1, 2.0, '3', '4.000', 999999 ) as $quantity ) { mpc_route( Catalog::evaluate_cart( mpc_cart( 1, 0, $quantity ) ), 'managed' ); }
} );
mpc_case( 'fractional_or_excess_quantities_require_standard_opt_in', function () {
	foreach ( array( 1.5, '2.5', '1.000000000000000001', 1000000 ) as $quantity ) {
		mpc_route( Catalog::evaluate_cart( mpc_cart( 1, 0, $quantity ) ), 'blocked', 'unsupported_cart_features' );
	}
	mpc_fallback(); mpc_route( Catalog::evaluate_cart( mpc_cart( 1, 0, 1.5 ) ), 'standard' );
} );
mpc_case( 'malformed_quantities_never_fall_back', function () {
	mpc_fallback();
	foreach ( array( 0, -1, true, null, '1e2', INF, NAN, array() ) as $quantity ) { mpc_error( Catalog::evaluate_cart( mpc_cart( 1, 0, $quantity ) ), 'invalid_quantity' ); }
} );
mpc_case( 'fees_including_zero_and_negative_are_not_managed', function () {
	$cart = mpc_cart(); $cart->fees = array( (object) array( 'amount' => 0 ) );
	mpc_route( Catalog::evaluate_cart( $cart ), 'blocked', 'unsupported_cart_features' );
	$cart->fees[0]->amount = -1; mpc_fallback(); mpc_route( Catalog::evaluate_cart( $cart ), 'standard' );
} );
mpc_case( 'shipping_and_shipping_tax_require_explicit_standard_policy', function () {
	$cart = mpc_cart(); $cart->shipping = '1.00'; mpc_route( Catalog::evaluate_cart( $cart ), 'blocked' );
	$cart->shipping = '0'; $cart->shipping_tax = '0.01'; mpc_route( Catalog::evaluate_cart( $cart ), 'blocked' );
	mpc_fallback(); mpc_route( Catalog::evaluate_cart( $cart ), 'standard' );
} );
mpc_case( 'decimal_underflow_does_not_hide_shipping', function () {
	$cart = mpc_cart(); $cart->shipping = '0.' . str_repeat( '0', 400 ) . '1';
	mpc_route( Catalog::evaluate_cart( $cart ), 'blocked', 'unsupported_cart_features' );
} );
mpc_case( 'malformed_shipping_and_fees_fail_closed', function () {
	mpc_fallback(); $cart = mpc_cart(); $cart->shipping = 'unknown'; mpc_error( Catalog::evaluate_cart( $cart ), 'invalid_shipping' );
	$cart->shipping = 0; $cart->fees = null; mpc_error( Catalog::evaluate_cart( $cart ), 'invalid_fees' );
} );
mpc_case( 'saved_order_uses_saved_row_identity_and_edit_context', function () {
	$result = Catalog::evaluate_order( mpc_order( 3, 4, 2 ) ); mpc_route( $result, 'managed' );
	mpc_assert( 'order_item_11' === $result['items'][0]['key'] && 'order' === $result['context']['source'], 'Wrong order identity.' );
} );
mpc_case( 'saved_order_fee_and_shipping_rows_restrict_routing', function () {
	$order = mpc_order(); $order->fees[8] = new stdClass(); mpc_route( Catalog::evaluate_order( $order ), 'blocked' );
	$order->fees = array(); $order->shipping_items[9] = new stdClass(); mpc_route( Catalog::evaluate_order( $order ), 'blocked' );
	mpc_fallback(); mpc_route( Catalog::evaluate_order( $order ), 'standard' );
} );
mpc_case( 'order_owner_and_item_ids_are_checked', function () {
	mpc_fallback(); $order = mpc_order(); $order->items[11]->owner = 92;
	mpc_error( Catalog::evaluate_order( $order ), 'invalid_order_item_identity' );
	$order->items[11]->owner = 91; $order->items[11]->id = 12;
	mpc_error( Catalog::evaluate_order( $order ), 'invalid_order_item_identity' );
} );
mpc_case( 'only_saved_shop_orders_are_allowed', function () {
	$order = mpc_order(); $order->id = 0; mpc_error( Catalog::evaluate_order( $order ), 'invalid_order' );
	$order->id = 91; $order->type = 'shop_order_refund'; mpc_error( Catalog::evaluate_order( $order ), 'invalid_order' );
} );
mpc_case( 'product_identity_and_variation_parent_must_match_saved_records', function () {
	mpc_fallback();
	mpc_error( Catalog::evaluate_cart( mpc_cart( '1' ) ), 'invalid_product_identity' );
	mpc_error( Catalog::evaluate_cart( mpc_cart( 1, 4 ) ), 'variation_parent_mismatch' );
	mpc_error( Catalog::evaluate_cart( mpc_cart( 4 ) ), 'product_type_identity_mismatch' );
	$GLOBALS['mpc_products'][3]->type = 'simple'; mpc_error( Catalog::evaluate_cart( mpc_cart( 3, 4 ) ), 'variation_parent_unavailable' );
} );
mpc_case( 'deleted_product_never_bypasses_to_standard', function () {
	mpc_fallback(); unset( $GLOBALS['mpc_products'][1] ); mpc_error( Catalog::evaluate_cart( mpc_cart() ), 'product_unavailable' );
} );
mpc_case( 'read_exceptions_are_generic_structural_errors', function () {
	$cart = mpc_cart(); $cart->throw_read = true; mpc_error( Catalog::evaluate_cart( $cart ), 'catalog_read_failed' );
	$GLOBALS['mpc_option_error'] = true; mpc_error( Catalog::evaluate_cart( $cart ), 'settings_read_failed' );
} );
mpc_case( 'empty_cart_or_order_cannot_use_fallback', function () {
	mpc_fallback(); mpc_route( Catalog::evaluate_cart( new WC_Cart() ), 'blocked', 'empty_cart' );
	mpc_route( Catalog::evaluate_order( new WC_Order() ), 'blocked', 'empty_cart' );
} );
mpc_case( 'malformed_row_structure_is_not_classification_failure', function () {
	mpc_fallback(); $cart = mpc_cart(); unset( $cart->rows['stable_cart_key']['variation_id'] );
	mpc_error( Catalog::evaluate_cart( $cart ), 'invalid_cart_item' );
	mpc_error( Catalog::evaluate_cart( new stdClass() ), 'invalid_cart' );
	mpc_error( Catalog::evaluate_order( new stdClass() ), 'invalid_order' );
} );

echo json_encode( array( 'pass' => true, 'cases' => count( $mpc_cases ), 'assertions' => $mpc_assertions,
	'scope' => 'Mocked read-only catalog normalization/routing only; no checkout, WordPress persistence, Stripe approval or payment tests',
	'case_names' => $mpc_cases ), JSON_PRETTY_PRINT ) . PHP_EOL;
