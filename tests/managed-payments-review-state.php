<?php
/** Read-only check of the explicitly identified local browser-review fixtures. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! class_exists( 'SAHCFWC_MP_Offline_Transport' )
	|| 'http://127.0.0.1:8888' !== rtrim( home_url(), '/' ) || function_exists( 'sahcfwc_fs' ) ) {
	throw new RuntimeException( 'Local free offline CLI only.' );
}
use SAHCFWC\Classes\SAHCFWC_Managed_Payments_Settings as Review_State_Settings;
use SAHCFWC\Classes\SAHCFWC_Managed_Payments_Guard as Review_State_Guard;
$review_state_baseline = SAHCFWC_MP_Offline_Transport::$attempts;
$review_state_settings = Review_State_Settings::policy_settings();
if ( false !== $review_state_settings['enabled'] ) {
	throw new RuntimeException( 'Managed Payments must remain disabled after this configuration review.' );
}
$review_state_products = array();
foreach ( array( 7166 => 'simple', 7167 => 'variable', 7168 => 'variable-single', 7169 => 'variable-team' ) as $id => $kind ) {
	$product = wc_get_product( $id );
	if ( ! $product || 'managed-payments-admin-20261106-' . $kind !== $product->get_meta( '_sahcfwc_mp_review_fixture', true, 'edit' ) ) {
		throw new RuntimeException( 'Review fixture identity mismatch.' );
	}
	if ( ! $product->is_type( 'variation' ) && 'draft' !== $product->get_status( 'edit' ) ) {
		throw new RuntimeException( 'Review parent must remain a draft.' );
	}
	$review_state_products[] = array( 'id' => $id, 'type' => $product->get_type(), 'status' => $product->get_status( 'edit' ),
		'parent_id' => $product->get_parent_id( 'edit' ), 'virtual' => $product->get_virtual( 'edit' ),
		'mode' => $product->get_meta( '_sahcfwc_mp_mode', true, 'edit' ),
		'tax_code' => $product->get_meta( '_sahcfwc_mp_tax_code', true, 'edit' ),
		'attested' => $product->get_meta( '_sahcfwc_mp_eligibility_attested', true, 'edit' ) );
}
echo wp_json_encode( array( 'read_only' => true, 'global_settings' => $review_state_settings,
	'processing_available' => Review_State_Guard::processing_available(), 'products' => $review_state_products,
	'provider_attempts_from_check' => SAHCFWC_MP_Offline_Transport::$attempts - $review_state_baseline ), JSON_PRETTY_PRINT ) . PHP_EOL;
