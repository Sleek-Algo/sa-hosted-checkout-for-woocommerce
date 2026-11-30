<?php
/** Create/reuse only two identified LOCAL draft products for admin UI review. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! class_exists( 'SAHCFWC_MP_Offline_Transport' )
	|| 'http://127.0.0.1:8888' !== rtrim( home_url(), '/' ) || function_exists( 'sahcfwc_fs' ) ) {
	throw new RuntimeException( 'Local free offline CLI only.' );
}
use SAHCFWC\Classes\SAHCFWC_Managed_Payments_Settings as Review_Settings;
if ( false !== Review_Settings::policy_settings()['enabled'] ) {
	throw new RuntimeException( 'Keep Managed Payments disabled during this review.' );
}
$fixture_ids = array();
$fixture_transport_baseline = SAHCFWC_MP_Offline_Transport::$attempts;
foreach ( array( 'simple', 'variable' ) as $kind ) {
	$marker = 'managed-payments-admin-20261106-' . $kind;
	$existing = get_posts( array( 'post_type' => 'product', 'post_status' => 'any', 'posts_per_page' => 2,
		'meta_key' => '_sahcfwc_mp_review_fixture', 'meta_value' => $marker, 'fields' => 'ids' ) );
	if ( count( $existing ) > 1 ) { throw new RuntimeException( 'Review fixture is not unique.' ); }
	if ( $existing ) { $fixture_ids[$kind] = (int) $existing[0]; continue; }
	$class = 'WC_Product_' . ucfirst( $kind ); $product = new $class();
	$product->set_name( 'QA Managed Payments — ' . ( 'simple' === $kind ? 'Digital download' : 'Digital license variations' ) );
	$product->set_description( 'Local synthetic admin-review fixture only. Not offered for sale.' );
	$product->set_status( 'draft' ); $product->set_virtual( true ); $product->set_catalog_visibility( 'hidden' );
	$product->set_regular_price( '10' ); $product->set_price( '10' ); $product->set_tax_status( 'none' );
	$product->update_meta_data( '_sahcfwc_mp_review_fixture', $marker );
	if ( 'variable' === $kind ) {
		$attribute = new WC_Product_Attribute(); $attribute->set_name( 'License' ); $attribute->set_options( array( 'Single', 'Team' ) );
		$attribute->set_visible( true ); $attribute->set_variation( true ); $product->set_attributes( array( $attribute ) );
	}
	$product->save(); $fixture_ids[$kind] = $product->get_id();
	if ( 'variable' === $kind ) {
		foreach ( array( 'Single' => '10', 'Team' => '20' ) as $license => $price ) {
			$variation = new WC_Product_Variation(); $variation->set_parent_id( $product->get_id() );
			$variation->set_status( 'publish' ); $variation->set_virtual( true ); $variation->set_regular_price( $price ); $variation->set_price( $price );
			$variation->set_attributes( array( 'license' => $license ) ); $variation->set_tax_status( 'none' );
			$variation->update_meta_data( '_sahcfwc_mp_review_fixture', $marker . '-' . strtolower( $license ) ); $variation->save();
		}
	}
}
echo wp_json_encode( array( 'review_only' => true, 'parent_products_draft' => true, 'product_ids' => $fixture_ids,
	'managed_payments_enabled' => false,
	'no_provider_calls_from_fixture_script' => $fixture_transport_baseline === SAHCFWC_MP_Offline_Transport::$attempts ), JSON_PRETTY_PRINT ) . PHP_EOL;
