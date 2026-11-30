<?php
/**
 * Standalone pure-policy regression. Run with PHP directly, never WP-CLI.
 * No WordPress bootstrap, settings, files, hooks, provider SDK, or network calls.
 */
use SAHCFWC\Classes\SAHCFWC_Managed_Payments_Policy as Policy;

if ( PHP_SAPI !== 'cli' || defined( 'ABSPATH' ) || defined( 'WP_CLI' ) ) {
	throw new RuntimeException( 'Run this isolated test with PHP directly, outside WordPress.' );
}
require_once dirname( __DIR__ ) . '/includes/classes/class-sahcfwc-managed-payments-policy.php';

set_error_handler( function ( $severity, $message, $file, $line ) {
	throw new ErrorException( $message, 0, $severity, $file, $line );
} );
$samp_assertions = 0;
function samp_expect( $condition, $label ) {
	global $samp_assertions;
	++$samp_assertions;
	if ( ! $condition ) { throw new RuntimeException( 'Policy regression failed: ' . $label ); }
}
function samp_settings( $fallback = false ) {
	return array( 'enabled' => true, 'merchant_eligibility_attested' => true,
		'mixed_policy' => $fallback ? 'standard' : 'block', 'standard_fallback_opt_in' => $fallback );
}
function samp_item( $id = 1, $code = 'txcd_10103001' ) {
	return array( 'id' => $id, 'is_virtual' => true, 'is_variation' => false, 'settings_source' => 'self',
		'classification' => array( 'managed_payments_opt_in' => true, 'eligibility_attested' => true, 'tax_code' => $code ) );
}
function samp_route( $settings, $items, $route, $reason, $label ) {
	$before = serialize( array( $settings, $items ) );
	$result = Policy::evaluate( $settings, $items );
	samp_expect( $route === $result['route'], $label . ' route' );
	samp_expect( $reason === $result['reason']['code'], $label . ' reason' );
	samp_expect( is_array( $result['reason']['details'] ) && is_array( $result['items'] ), $label . ' structured result' );
	samp_expect( $before === serialize( array( $settings, $items ) ), $label . ' does not mutate inputs' );
	return $result;
}

$settings = samp_settings();
$item = samp_item();
samp_route( array( 'enabled' => false ), array( $item ), 'standard', 'managed_payments_disabled', 'disabled keeps ordinary checkout' );
samp_route( array( 'enabled' => false, 'mixed_policy' => 'invalid' ), null, 'standard', 'managed_payments_disabled', 'disabled ignores inactive configuration/cart' );
$managed = samp_route( $settings, array( 'cart-row' => $item ), 'managed', 'all_items_eligible', 'eligible virtual opted-in product' );
samp_expect( $managed['items'][0]['key'] === 'cart-row' && $managed['items'][0]['id'] === 1, 'stable input row identity retained' );
samp_expect( $managed['items'][0]['eligible'] === true && $managed['items'][0]['tax_code'] === 'txcd_10103001', 'managed line exposes validated tax code' );
samp_expect( $managed['items'][0]['settings_source'] === 'self', 'self classification source retained' );
samp_route( samp_settings( true ), array( $item ), 'managed', 'all_items_eligible', 'fallback does not divert eligible cart' );
samp_route( $settings, array( $item, samp_item( 2, 'txcd_10302000' ), samp_item( 3, 'txcd_10701100' ) ), 'managed', 'all_items_eligible', 'different eligible digital categories' );

foreach ( array( null, false, 'yes', 1, array(), array( 'enabled' => 'no' ), array( 'enabled' => 0 ) ) as $index => $bad ) {
	samp_route( $bad, array( $item ), 'blocked', 'invalid_global_policy', 'invalid global envelope ' . $index );
}
foreach ( array( 'merchant_eligibility_attested', 'mixed_policy', 'standard_fallback_opt_in' ) as $field ) {
	$bad = $settings; unset( $bad[$field] );
	$result = samp_route( $bad, array( $item ), 'blocked', 'invalid_global_policy', 'missing global ' . $field );
	samp_expect( in_array( $field, $result['reason']['details']['invalid_fields'], true ), 'missing global field identified' );
}
foreach ( array( 'merchant_eligibility_attested', 'standard_fallback_opt_in' ) as $field ) {
	foreach ( array( 'yes', 'no', 'true', 'false', 1, 0, null, array() ) as $index => $value ) {
		$bad = $settings; $bad[$field] = $value;
		samp_route( $bad, array( $item ), 'blocked', 'invalid_global_policy', 'strict global bool ' . $field . '-' . $index );
	}
}
foreach ( array( '', 'split', 'STANDARD', true, null, array() ) as $index => $value ) {
	$bad = $settings; $bad['mixed_policy'] = $value;
	samp_route( $bad, array( $item ), 'blocked', 'invalid_global_policy', 'invalid mixed policy ' . $index );
}
$unattested = samp_settings( true ); $unattested['merchant_eligibility_attested'] = false;
samp_route( $unattested, array( $item ), 'blocked', 'merchant_attestation_required', 'no account attestation bypass via fallback' );
samp_route( $settings, array(), 'blocked', 'empty_cart', 'empty cart' );
samp_route( samp_settings( true ), array(), 'blocked', 'empty_cart', 'empty cart never fallback' );
foreach ( array( null, false, 'cart', 1, new stdClass() ) as $index => $value ) {
	samp_route( samp_settings( true ), $value, 'blocked', 'invalid_cart_input', 'invalid cart input ' . $index );
}

$ineligible = array();
$bad = samp_item( 2 ); $bad['is_virtual'] = false; $ineligible['physical'] = array( $bad, 'non_virtual_product' );
$bad = samp_item( 2 ); unset( $bad['classification'] ); $ineligible['unclassified'] = array( $bad, 'missing_classification' );
$bad = samp_item( 2 ); $bad['classification'] = null; $ineligible['null classification'] = array( $bad, 'missing_classification' );
$bad = samp_item( 2 ); $bad['classification'] = 'digital'; $ineligible['bad classification type'] = array( $bad, 'invalid_classification' );
$bad = samp_item( 2 ); $bad['classification']['managed_payments_opt_in'] = false; $ineligible['explicit opt-out'] = array( $bad, 'product_not_opted_in' );
$bad = samp_item( 2 ); $bad['classification'] = array( 'managed_payments_opt_in' => false ); $ineligible['opt-out without classification'] = array( $bad, 'product_not_opted_in' );
$bad = samp_item( 2 ); unset( $bad['classification']['managed_payments_opt_in'] ); $ineligible['missing opt-in'] = array( $bad, 'invalid_classification' );
$bad = samp_item( 2 ); $bad['classification']['managed_payments_opt_in'] = 'yes'; $ineligible['string opt-in'] = array( $bad, 'invalid_classification' );
$bad = samp_item( 2 ); $bad['classification']['eligibility_attested'] = false; $ineligible['unattested product'] = array( $bad, 'product_attestation_required' );
$bad = samp_item( 2 ); unset( $bad['classification']['eligibility_attested'] ); $ineligible['missing product attestation'] = array( $bad, 'invalid_classification' );
$bad = samp_item( 2 ); $bad['classification']['eligibility_attested'] = 1; $ineligible['coerced product attestation'] = array( $bad, 'invalid_classification' );
$bad = samp_item( 2 ); unset( $bad['classification']['tax_code'] ); $ineligible['missing code'] = array( $bad, 'missing_tax_code' );
foreach ( array( '' => 'missing_tax_code', 'txcd_99999999' => 'unsupported_tax_code', 'txcd_00000000' => 'unsupported_tax_code',
	'txcd_10202002' => 'unsupported_tax_code', 'TXCD_10103001' => 'invalid_tax_code',
	' txcd_10103001' => 'invalid_tax_code', "txcd_10103001\n" => 'invalid_tax_code', 'txcd_1010300' => 'invalid_tax_code' ) as $code => $reason ) {
	$ineligible['code ' . json_encode( $code )] = array( samp_item( 2, $code ), $reason );
}
foreach ( array( true, 10103001, array() ) as $index => $code ) {
	$ineligible['code type ' . $index] = array( samp_item( 2, $code ), 'invalid_tax_code' );
}
foreach ( $ineligible as $label => $case ) {
	list( $bad, $reason ) = $case;
	$result = samp_route( $settings, array( 'eligible' => $item, 'other' => $bad ), 'blocked', 'cart_not_fully_eligible', $label . ' blocks mixed cart' );
	samp_expect( $result['items'][1]['eligible'] === false && $result['items'][1]['reason'] === $reason, $label . ' item reason' );
	samp_expect( $result['reason']['details']['item_keys'] === array( 'other' ), $label . ' ineligible row identified' );
	$fallback = samp_route( samp_settings( true ), array( $item, $bad ), 'standard', 'whole_cart_standard_fallback', $label . ' explicit whole-cart fallback' );
	samp_expect( count( $fallback['items'] ) === 2 && $fallback['items'][0]['eligible'] === true, $label . ' does not split eligible row' );
}
$physical = $ineligible['physical'][0];
$one_opt_in = $settings; $one_opt_in['mixed_policy'] = 'standard';
samp_route( $one_opt_in, array( $item, $physical ), 'blocked', 'cart_not_fully_eligible', 'standard string without explicit fallback opt-in' );
$one_opt_in = $settings; $one_opt_in['standard_fallback_opt_in'] = true;
samp_route( $one_opt_in, array( $item, $physical ), 'blocked', 'cart_not_fully_eligible', 'fallback opt-in without standard policy' );
samp_route( samp_settings( true ), array( $physical ), 'standard', 'whole_cart_standard_fallback', 'fully ineligible cart also requires explicit fallback' );
$virtual_only = array( 'id' => 9, 'is_virtual' => true, 'is_variation' => false, 'settings_source' => 'self', 'stripe_approved' => true );
$result = samp_route( $settings, array( $virtual_only ), 'blocked', 'cart_not_fully_eligible', 'virtual or invented approval flag does not imply eligibility' );
samp_expect( $result['items'][0]['reason'] === 'missing_classification', 'unclassified virtual is unclassified' );

$invalid_rows = array( null, false, 'product', new stdClass() );
foreach ( array( 'id', 'is_virtual', 'is_variation', 'settings_source' ) as $field ) {
	$bad = $item; unset( $bad[$field] ); $invalid_rows[] = $bad;
}
foreach ( array( 0, -1, '1', 1.0, true ) as $id ) { $bad = $item; $bad['id'] = $id; $invalid_rows[] = $bad; }
foreach ( array( 'is_virtual', 'is_variation' ) as $field ) {
	foreach ( array( 'yes', 1, null ) as $value ) { $bad = $item; $bad[$field] = $value; $invalid_rows[] = $bad; }
}
$bad = $item; $bad['settings_source'] = 'automatic'; $invalid_rows[] = $bad;
foreach ( $invalid_rows as $index => $bad ) {
	$result = samp_route( samp_settings( true ), array( 'bad-row' => $bad ), 'blocked', 'invalid_cart_input', 'structural error cannot fallback ' . $index );
	samp_expect( $result['items'][0]['reason'] === 'invalid_item_input' && ! empty( $result['items'][0]['invalid_fields'] ), 'structural error details ' . $index );
}

$variation = samp_item( 20 );
$variation['is_variation'] = true;
$variation['settings_source'] = 'parent';
$variation['parent_id'] = 10;
$variation['parent_classification'] = samp_item( 10, 'txcd_10302000' )['classification'];
$variation['classification'] = array( 'managed_payments_opt_in' => false );
$result = samp_route( $settings, array( $variation ), 'managed', 'all_items_eligible', 'explicit whole-parent bundle inheritance' );
samp_expect( $result['items'][0]['settings_source'] === 'parent' && $result['items'][0]['tax_code'] === 'txcd_10302000', 'inherited source and code retained' );
$bad = $variation; $bad['is_virtual'] = false;
$result = samp_route( $settings, array( $bad ), 'blocked', 'cart_not_fully_eligible', 'inherited virtual parent cannot make physical variation eligible' );
samp_expect( $result['items'][0]['reason'] === 'non_virtual_product', 'variation own virtual status used' );
$bad = $variation; $bad['settings_source'] = 'self';
$result = samp_route( $settings, array( $bad ), 'blocked', 'cart_not_fully_eligible', 'self opt-out does not inherit parent' );
samp_expect( $result['items'][0]['reason'] === 'product_not_opted_in', 'self opt-out retained' );
$bad = $variation; $bad['settings_source'] = 'self'; $bad['classification'] = samp_item()['classification']; $bad['parent_classification'] = null;
samp_route( $settings, array( $bad ), 'managed', 'all_items_eligible', 'self settings do not inspect parent bundle' );
$bad = $variation; $bad['classification'] = samp_item()['classification']; unset( $bad['parent_classification']['tax_code'] );
$result = samp_route( $settings, array( $bad ), 'blocked', 'cart_not_fully_eligible', 'inheritance never borrows child tax code' );
samp_expect( $result['items'][0]['reason'] === 'missing_tax_code', 'missing inherited code diagnosed' );
$bad = $variation; unset( $bad['parent_classification'] );
$result = samp_route( samp_settings( true ), array( $bad ), 'standard', 'whole_cart_standard_fallback', 'missing parent classification explicit fallback only' );
samp_expect( $result['items'][0]['reason'] === 'missing_classification', 'missing parent bundle diagnosed' );
$bad = $variation; $bad['parent_classification']['managed_payments_opt_in'] = false; $bad['classification'] = samp_item()['classification'];
$result = samp_route( $settings, array( $bad ), 'blocked', 'cart_not_fully_eligible', 'parent opt-out never borrows child opt-in' );
samp_expect( $result['items'][0]['reason'] === 'product_not_opted_in', 'parent opt-out retained' );
foreach ( array( null, 0, -1, '10', 20 ) as $parent_id ) {
	$bad = $variation; $bad['parent_id'] = $parent_id;
	samp_route( samp_settings( true ), array( $bad ), 'blocked', 'invalid_cart_input', 'invalid inherited parent identity ' . json_encode( $parent_id ) );
}
$bad = $variation; $bad['is_variation'] = false;
samp_route( samp_settings( true ), array( $bad ), 'blocked', 'invalid_cart_input', 'simple product cannot inherit a parent' );
$bad = $variation; unset( $bad['settings_source'] );
samp_route( $settings, array( $bad ), 'blocked', 'invalid_cart_input', 'inheritance must be explicitly selected' );

$codes = Policy::supported_tax_codes();
samp_expect( count( $codes ) === 76 && count( array_unique( $codes ) ) === 76, 'verified 76-code snapshot without duplicates' );
samp_expect( Policy::TAX_CODE_VERIFIED_ON === '2026-11-06', 'official snapshot date' );
samp_expect( Policy::TAX_CODE_SOURCE === 'https://docs.stripe.com/payments/managed-payments/eligibility#eligible-tax-codes', 'primary allowlist source' );
$all_categories = array();
foreach ( $codes as $index => $code ) {
	samp_expect( (bool) preg_match( '/^txcd_[0-9]{8}$/D', $code ) && Policy::is_supported_tax_code( $code ), 'exact supported code ' . $code );
	$all_categories[] = samp_item( $index + 1, $code );
}
samp_route( $settings, $all_categories, 'managed', 'all_items_eligible', 'all supported categories can coexist' );
foreach ( array( null, false, 0, array(), new stdClass(), 'txcd_99999999', 'TXCD_10103001', ' txcd_10103001' ) as $index => $code ) {
	samp_expect( Policy::is_supported_tax_code( $code ) === false, 'unsupported code lookup fails closed ' . $index );
}
samp_expect( Policy::evaluate( $settings, array( $item ) ) === Policy::evaluate( $settings, array( $item ) ), 'deterministic evaluation' );
restore_error_handler();
echo json_encode( array(
	'pass' => true, 'assertions' => $samp_assertions, 'eligible_tax_code_count' => count( $codes ),
	'scope' => 'Pure routing policy only; no WordPress, provider, payment, or live eligibility verification.',
), JSON_PRETTY_PRINT ) . PHP_EOL;

