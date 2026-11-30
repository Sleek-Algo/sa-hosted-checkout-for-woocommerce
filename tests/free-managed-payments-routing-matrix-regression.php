<?php
/**
 * Broader OFFLINE cart/order routing matrix, reusing the catalog suite's mocks.
 * Extension product type strings are simulated, not extension compatibility tests.
 * No WordPress database, Stripe transport, credentials, or real payments are used.
 */
if ( PHP_SAPI !== 'cli' ) { exit( 'CLI only.' ); }
ob_start();
try { require __DIR__ . '/free-managed-payments-catalog-regression.php'; $baseline = json_decode( ob_get_contents(), true ); }
finally { ob_end_clean(); }
require_once dirname( __DIR__ ) . '/includes/classes/class-sahcfwc-managed-payments-checkout.php';
use SAHCFWC\Classes\SAHCFWC_Managed_Payments_Catalog as Matrix_Catalog;
use SAHCFWC\Classes\SAHCFWC_Managed_Payments_Checkout as Matrix_Checkout;
use SAHCFWC\Classes\SAHCFWC_Managed_Payments_Exception as Matrix_Exception;

class MPC_Matrix_Product extends WC_Product {
	public $downloadable = false;
	public function get_downloadable( $context = 'view' ) { mpc_edit( $context ); return $this->downloadable; }
}
class MPC_Matrix_Order extends WC_Order {
	public $amount = 0, $needs_payment_calls = 0;
	public function get_meta( $key, $single = true ) { return ''; }
	public function needs_payment() { $this->needs_payment_calls++; return $this->amount > 0; }
	public function has_status( $status ) { return 'pending' === $status; }
}
$matrix = array(); $before_assertions = $mpc_assertions;
function matrix_routes( $name, $cart, $order, $expected, $reason = null ) {
	$before = serialize( array( $cart, $order, $GLOBALS['mpc_products'], $GLOBALS['mpc_options'] ) );
	foreach ( array( 'cart' => Matrix_Catalog::evaluate_cart( $cart ), 'order' => Matrix_Catalog::evaluate_order( $order ) ) as $source => $result ) {
		mpc_route( $result, $expected, $reason );
		mpc_assert( serialize( array( $cart, $order, $GLOBALS['mpc_products'], $GLOBALS['mpc_options'] ) ) === $before, 'Read-only matrix changed ' . $source . ' data.' );
	}
	$GLOBALS['matrix'][] = array( 'case' => $name, 'route' => $expected );
}
function matrix_product( $virtual, $downloadable, $meta, $type = 'simple' ) {
	$p = new MPC_Matrix_Product( 1, $type, $virtual, $meta ); $p->downloadable = $downloadable; $GLOBALS['mpc_products'][1] = $p;
}
foreach ( array( 'simple', 'variable', 'grouped', 'external', 'subscription', 'variable-subscription', 'bundle', 'composite' ) as $type ) {
	mpc_reset(); $GLOBALS['mpc_options']['sahcfwc_managed_payments_enabled'] = 'no';
	matrix_product( false, true, mpc_bundle(), $type );
	matrix_routes( 'global_off_' . $type, mpc_cart(), mpc_order(), 'standard', 'managed_payments_disabled' );
	mpc_assert( 0 === $GLOBALS['mpc_product_reads'], 'Disabled MP inspected product type.' );
}
foreach ( array( false, true ) as $downloadable ) {
	mpc_reset(); matrix_product( false, $downloadable, mpc_bundle() );
	matrix_routes( 'physical_' . ( $downloadable ? 'downloadable' : 'non_downloadable' ), mpc_cart(), mpc_order(), 'blocked', 'cart_not_fully_eligible' );
	mpc_fallback(); matrix_routes( 'physical_explicit_fallback_' . (int) $downloadable, mpc_cart(), mpc_order(), 'standard', 'whole_cart_standard_fallback' );
	foreach ( array( 'missing_opt_in' => array(), 'opted_out' => mpc_bundle( 'disabled' ),
		'unattested' => mpc_bundle( 'enabled', 'txcd_10202003', 'no' ), 'unsupported_category' => mpc_bundle( 'enabled', 'txcd_00000000' ) ) as $name => $meta ) {
		mpc_reset(); matrix_product( true, $downloadable, $meta );
		matrix_routes( 'virtual_' . (int) $downloadable . '_' . $name, mpc_cart(), mpc_order(), 'blocked', 'cart_not_fully_eligible' );
	}
	mpc_reset(); matrix_product( true, $downloadable, mpc_bundle( 'enabled', $downloadable ? 'txcd_10202003' : 'txcd_10103001' ) );
	matrix_routes( 'attested_eligible_virtual_' . ( $downloadable ? 'downloadable_software' : 'non_downloadable_saas' ), mpc_cart(), mpc_order(), 'managed', 'all_items_eligible' );
}
foreach ( array( 'variable', 'grouped', 'external', 'subscription', 'variable-subscription', 'bundle', 'composite' ) as $type ) {
	mpc_reset(); matrix_product( true, true, mpc_bundle(), $type );
	matrix_routes( 'unsupported_type_' . $type, mpc_cart(), mpc_order(), 'blocked', 'unsupported_cart_features' );
	$GLOBALS['mpc_options']['sahcfwc_managed_payments_mixed_policy'] = 'standard';
	matrix_routes( 'unsupported_type_without_fallback_ack_' . $type, mpc_cart(), mpc_order(), 'blocked', 'unsupported_cart_features' );
	mpc_fallback(); matrix_routes( 'unsupported_type_explicit_standard_route_' . $type, mpc_cart(), mpc_order(), 'standard', 'whole_cart_standard_fallback' );
}
mpc_reset(); matrix_routes( 'virtual_variation_inherits_physical_parent_classification_not_virtual_flag', mpc_cart( 3, 4 ), mpc_order( 3, 4 ), 'managed' );
mpc_reset(); $GLOBALS['mpc_products'][3]->meta = mpc_bundle( 'disabled' );
matrix_routes( 'variation_inherits_disabled_parent', mpc_cart( 3, 4 ), mpc_order( 3, 4 ), 'blocked' );
$GLOBALS['mpc_products'][4]->meta = mpc_bundle( 'override' );
matrix_routes( 'variation_own_complete_override_works_under_disabled_parent', mpc_cart( 3, 4 ), mpc_order( 3, 4 ), 'managed' );
mpc_reset(); $GLOBALS['mpc_products'][4]->meta = mpc_bundle( 'disabled' );
matrix_routes( 'variation_optout_stops_inheritance', mpc_cart( 3, 4 ), mpc_order( 3, 4 ), 'blocked' );
mpc_fallback(); matrix_routes( 'variation_optout_requires_whole_order_standard_ack', mpc_cart( 3, 4 ), mpc_order( 3, 4 ), 'standard' );
mpc_reset(); $GLOBALS['mpc_products'][5]->meta = mpc_bundle( 'override' );
matrix_routes( 'physical_variation_cannot_be_enabled_by_override', mpc_cart( 3, 5 ), mpc_order( 3, 5 ), 'blocked' );
mpc_reset(); $GLOBALS['mpc_products'][4]->meta = mpc_bundle( 'override', '', 'yes' );
matrix_routes( 'variation_partial_override_does_not_borrow_parent_tax_code', mpc_cart( 3, 4 ), mpc_order( 3, 4 ), 'blocked' );
mpc_reset(); mpc_fallback(); $GLOBALS['mpc_products'][4]->type = 'subscription_variation';
foreach ( array( Matrix_Catalog::evaluate_cart( mpc_cart( 3, 4 ) ), Matrix_Catalog::evaluate_order( mpc_order( 3, 4 ) ) ) as $decision ) {
	mpc_error( $decision, 'product_type_identity_mismatch' );
}
$matrix[] = array( 'case' => 'simulated_subscription_variation_is_structural_error_even_with_fallback', 'route' => 'error' );

foreach ( array( false, true ) as $all_ineligible ) {
	mpc_reset(); $cart = mpc_cart( $all_ineligible ? 2 : 1 ); $order = mpc_order( $all_ineligible ? 2 : 1 );
	$cart->rows['second'] = array( 'product_id' => 2, 'variation_id' => 0, 'quantity' => 2 ); $order->items[12] = new WC_Order_Item_Product( 12, 91, 2, 0, 2 );
	$prefix = $all_ineligible ? 'fully_ineligible_cart' : 'mixed_cart';
	matrix_routes( $prefix . '_default_block', $cart, $order, 'blocked', 'cart_not_fully_eligible' );
	$GLOBALS['mpc_options']['sahcfwc_managed_payments_mixed_policy'] = 'standard';
	matrix_routes( $prefix . '_unacknowledged_fallback_blocks', $cart, $order, 'blocked', 'cart_not_fully_eligible' );
	mpc_fallback(); matrix_routes( $prefix . '_acknowledged_fallback_is_whole_order', $cart, $order, 'standard', 'whole_cart_standard_fallback' );
}
foreach ( array( 'positive_fee', 'zero_fee', 'negative_fee', 'shipping', 'shipping_tax' ) as $charge ) {
	mpc_reset(); $cart = mpc_cart(); $order = mpc_order();
	if ( false !== strpos( $charge, 'fee' ) ) {
		$fee = (object) array( 'amount' => 'positive_fee' === $charge ? 2 : ( 'negative_fee' === $charge ? -2 : 0 ) ); $cart->fees = array( $fee ); $order->fees = array( $fee );
	} elseif ( 'shipping' === $charge ) { $cart->shipping = $order->shipping = '2'; }
	else { $cart->shipping_tax = $order->shipping_tax = '0.20'; }
	matrix_routes( $charge . '_blocks_managed', $cart, $order, 'blocked', 'unsupported_cart_features' );
	mpc_fallback(); matrix_routes( $charge . '_explicit_standard', $cart, $order, 'standard', 'whole_cart_standard_fallback' );
}
mpc_reset(); $order = mpc_order(); $order->shipping_items[8] = (object) array( 'total' => 0 );
mpc_route( Matrix_Catalog::evaluate_order( $order ), 'blocked', 'unsupported_cart_features' );
mpc_fallback(); mpc_route( Matrix_Catalog::evaluate_order( $order ), 'standard', 'whole_cart_standard_fallback' );
$matrix[] = array( 'case' => 'zero_shipping_order_item_requires_explicit_standard', 'route' => 'blocked_or_explicit_standard' );
foreach ( array( 0, -1, '0', '-0.01', true, '1e2' ) as $quantity ) {
	mpc_reset(); mpc_fallback();
	mpc_error( Matrix_Catalog::evaluate_cart( mpc_cart( 1, 0, $quantity ) ), 'invalid_quantity' );
	mpc_error( Matrix_Catalog::evaluate_order( mpc_order( 1, 0, $quantity ) ), 'invalid_quantity' );
}
$matrix[] = array( 'case' => 'nonpositive_or_malformed_quantities_never_fallback', 'route' => 'error' );
foreach ( array( 0, -100 ) as $amount ) {
	mpc_reset(); $order = new MPC_Matrix_Order(); $order->amount = $amount; $order->items[11] = new WC_Order_Item_Product( 11, 91, 1 );
	$failed = false; try { Matrix_Checkout::maybe_create( $order, '' ); } catch ( Matrix_Exception $error ) { $failed = true; }
	mpc_assert( $failed && 1 === $order->needs_payment_calls, 'Nonpayable saved order reached Managed creation.' );
	$GLOBALS['mpc_options']['sahcfwc_managed_payments_enabled'] = 'no';
	mpc_assert( false === Matrix_Checkout::maybe_create( $order, '' ), 'Globally disabled MP altered ordinary nonpayable routing.' );
}
$matrix[] = array( 'case' => 'nonpositive_saved_orders_never_enter_managed_provider_creation', 'route' => 'error' );
mpc_assert( ! class_exists( '\\SAHCFWC\\Libraries\\Stripe\\StripeClient', false ), 'Test accidentally loaded a Stripe transport.' );
echo json_encode( array( 'pass' => true, 'matrix_rows' => count( $matrix ), 'additional_assertions' => $mpc_assertions - $before_assertions,
	'baseline_catalog_assertions' => $baseline['assertions'] ?? null,
	'scope' => 'Offline cart/order adapter routing and nonpayable guard only. Extension type strings are simulated; standard routing does not certify extension checkout support or Stripe eligibility.',
	'matrix' => $matrix ), JSON_PRETTY_PRINT ) . PHP_EOL;
