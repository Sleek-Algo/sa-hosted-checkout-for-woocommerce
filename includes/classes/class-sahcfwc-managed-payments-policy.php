<?php
/**
 * Pure whole-cart Managed Payments eligibility/routing policy.
 *
 * No WordPress hooks, options, product lookups, Stripe SDK, or network calls.
 * A local allowlist and merchant attestations are NOT Stripe approval. They
 * cannot establish distribution rights, actual product classification, account,
 * customer, transaction, or continuing live eligibility.
 *
 * @package sa-hosted-checkout-for-woocommerce
 */
namespace SAHCFWC\Classes;

final class SAHCFWC_Managed_Payments_Policy {
	const TAX_CODE_SOURCE = 'https://docs.stripe.com/payments/managed-payments/eligibility#eligible-tax-codes';
	const TAX_CODE_VERIFIED_ON = '2026-11-06';

	/**
	 * Exact 76-code snapshot of Stripe's eligible tax-code table, verified above.
	 * Do not widen this to a prefix/range or treat generic virtual goods as eligible.
	 * Updating this list requires checking the official table and regression tests.
	 */
	public static function supported_tax_codes() {
		return array(
			'txcd_10000000', 'txcd_10010001', 'txcd_10101000', 'txcd_10102000',
			'txcd_10102001', 'txcd_10103000', 'txcd_10103001', 'txcd_10103100',
			'txcd_10103101', 'txcd_10105001', 'txcd_10105002', 'txcd_10105003',
			'txcd_10105004', 'txcd_10201000', 'txcd_10201001', 'txcd_10201002',
			'txcd_10201003', 'txcd_10201004', 'txcd_10202000', 'txcd_10202001',
			'txcd_10202003', 'txcd_10301000', 'txcd_10302000', 'txcd_10302001',
			'txcd_10302002', 'txcd_10302003', 'txcd_10303000', 'txcd_10303002',
			'txcd_10303100', 'txcd_10303101', 'txcd_10303102', 'txcd_10303104',
			'txcd_10304000', 'txcd_10304001', 'txcd_10304002', 'txcd_10304003',
			'txcd_10304100', 'txcd_10304102', 'txcd_10305000', 'txcd_10305001',
			'txcd_10401000', 'txcd_10401001', 'txcd_10401100', 'txcd_10401200',
			'txcd_10402000', 'txcd_10402100', 'txcd_10402110', 'txcd_10402200',
			'txcd_10501000', 'txcd_10503000', 'txcd_10503001', 'txcd_10503002',
			'txcd_10503003', 'txcd_10503004', 'txcd_10503005', 'txcd_10504003',
			'txcd_10505000', 'txcd_10505001', 'txcd_10505002', 'txcd_10506000',
			'txcd_10506001', 'txcd_10506002', 'txcd_10701100', 'txcd_10701400',
			'txcd_10701401', 'txcd_10701410', 'txcd_10701411', 'txcd_10804001',
			'txcd_10804002', 'txcd_10804003', 'txcd_10804010', 'txcd_20060058',
			'txcd_20060158', 'txcd_20060258', 'txcd_20060358', 'txcd_37071001',
		);
	}

	public static function is_supported_tax_code( $code ) {
		return is_string( $code ) && in_array( $code, self::supported_tax_codes(), true );
	}

	/**
	 * Normalized input contract (strict booleans; no "yes"/"no" coercion):
	 *
	 * $settings: enabled, merchant_eligibility_attested, mixed_policy ("block" or
	 * "standard"), standard_fallback_opt_in. When enabled is exactly false, the
	 * other inactive settings and cart are deliberately not inspected.
	 *
	 * $items: array of rows, keyed by the caller's stable cart-row identifier.
	 * Every row has id (positive product/variation integer), is_virtual (the
	 * actual purchased product's boolean), is_variation (boolean), settings_source
	 * ("self" or "parent"), and classification. A classification bundle contains
	 * managed_payments_opt_in, eligibility_attested, and tax_code. Opt-in and
	 * attestation must both be true to use Managed Payments; the merchant attests
	 * the real product fits that code and Stripe's additional digital-sale rules.
	 *
	 * For an explicitly inherited variation, settings_source="parent" requires
	 * parent_id (positive integer different from id) and parent_classification.
	 * The WHOLE parent bundle replaces the self bundle; no per-field blending or
	 * implicit inheritance occurs. A self-classified variation never borrows a
	 * parent value. Inheritance never changes the purchased variation's virtual
	 * status. The caller must resolve identity/parent relationships from trusted
	 * WooCommerce records; this pure function does not query or verify those records.
	 *
	 * Return: route ("managed", "standard", "blocked"), reason {code, details},
	 * and items [{key,id,eligible,settings_source,tax_code,reason,invalid_fields}].
	 * Reason codes are machine-readable; the caller owns display/localization.
	 * No split route exists. Malformed global/structural input always blocks.
	 * Missing/invalid classification is ineligible and can use standard Checkout
	 * only under the explicit whole-cart fallback policy.
	 */
	public static function evaluate( $settings, $items ) {
		if ( ! is_array( $settings ) || ! array_key_exists( 'enabled', $settings ) || ! is_bool( $settings['enabled'] ) ) {
			return self::decision( 'blocked', 'invalid_global_policy', array(), array( 'invalid_fields' => array( 'enabled' ) ) );
		}
		if ( false === $settings['enabled'] ) {
			return self::decision( 'standard', 'managed_payments_disabled' );
		}

		$invalid = array();
		foreach ( array( 'merchant_eligibility_attested', 'standard_fallback_opt_in' ) as $field ) {
			if ( ! array_key_exists( $field, $settings ) || ! is_bool( $settings[$field] ) ) { $invalid[] = $field; }
		}
		if ( ! isset( $settings['mixed_policy'] ) || ! in_array( $settings['mixed_policy'], array( 'block', 'standard' ), true ) ) {
			$invalid[] = 'mixed_policy';
		}
		if ( $invalid ) {
			return self::decision( 'blocked', 'invalid_global_policy', array(), array( 'invalid_fields' => $invalid ) );
		}
		if ( ! $settings['merchant_eligibility_attested'] ) {
			return self::decision( 'blocked', 'merchant_attestation_required' );
		}
		if ( ! is_array( $items ) ) {
			return self::decision( 'blocked', 'invalid_cart_input' );
		}
		if ( ! $items ) {
			return self::decision( 'blocked', 'empty_cart' );
		}

		$rows = array();
		$invalid_rows = array();
		$ineligible_rows = array();
		foreach ( $items as $key => $item ) {
			$row = self::classify_item( $key, $item );
			$rows[] = $row;
			if ( 'invalid_item_input' === $row['reason'] ) { $invalid_rows[] = $key; }
			if ( ! $row['eligible'] ) { $ineligible_rows[] = $key; }
		}
		if ( $invalid_rows ) {
			return self::decision( 'blocked', 'invalid_cart_input', $rows, array( 'item_keys' => $invalid_rows ) );
		}
		if ( ! $ineligible_rows ) {
			return self::decision( 'managed', 'all_items_eligible', $rows );
		}
		if ( 'standard' === $settings['mixed_policy'] && true === $settings['standard_fallback_opt_in'] ) {
			return self::decision( 'standard', 'whole_cart_standard_fallback', $rows, array( 'item_keys' => $ineligible_rows ) );
		}
		return self::decision( 'blocked', 'cart_not_fully_eligible', $rows, array( 'item_keys' => $ineligible_rows ) );
	}

	private static function decision( $route, $code, $items = array(), $details = array() ) {
		return array( 'route' => $route, 'reason' => array( 'code' => $code, 'details' => $details ), 'items' => $items );
	}

	private static function classify_item( $key, $item ) {
		$row = array( 'key' => $key, 'id' => null, 'eligible' => false, 'settings_source' => null,
			'tax_code' => null, 'reason' => 'invalid_item_input', 'invalid_fields' => array() );
		if ( ! is_array( $item ) ) { $row['invalid_fields'][] = 'item'; return $row; }
		if ( ! isset( $item['id'] ) || ! is_int( $item['id'] ) || $item['id'] <= 0 ) {
			$row['invalid_fields'][] = 'id';
		} else { $row['id'] = $item['id']; }
		foreach ( array( 'is_virtual', 'is_variation' ) as $field ) {
			if ( ! array_key_exists( $field, $item ) || ! is_bool( $item[$field] ) ) { $row['invalid_fields'][] = $field; }
		}
		if ( ! isset( $item['settings_source'] ) || ! in_array( $item['settings_source'], array( 'self', 'parent' ), true ) ) {
			$row['invalid_fields'][] = 'settings_source';
		} else { $row['settings_source'] = $item['settings_source']; }
		if ( 'parent' === $row['settings_source'] ) {
			if ( true !== ($item['is_variation'] ?? null) ) { $row['invalid_fields'][] = 'parent_requires_variation'; }
			if ( ! isset( $item['parent_id'] ) || ! is_int( $item['parent_id'] ) || $item['parent_id'] <= 0 || $item['parent_id'] === $row['id'] ) {
				$row['invalid_fields'][] = 'parent_id';
			}
		}
		if ( $row['invalid_fields'] ) { return $row; }
		if ( ! $item['is_virtual'] ) { $row['reason'] = 'non_virtual_product'; return $row; }

		$bundle_key = 'parent' === $item['settings_source'] ? 'parent_classification' : 'classification';
		if ( ! array_key_exists( $bundle_key, $item ) || null === $item[$bundle_key] ) {
			$row['reason'] = 'missing_classification'; return $row;
		}
		$bundle = $item[$bundle_key];
		if ( ! is_array( $bundle ) || ! array_key_exists( 'managed_payments_opt_in', $bundle ) || ! is_bool( $bundle['managed_payments_opt_in'] ) ) {
			$row['reason'] = 'invalid_classification'; return $row;
		}
		if ( ! $bundle['managed_payments_opt_in'] ) { $row['reason'] = 'product_not_opted_in'; return $row; }
		if ( ! array_key_exists( 'eligibility_attested', $bundle ) || ! is_bool( $bundle['eligibility_attested'] ) ) {
			$row['reason'] = 'invalid_classification'; return $row;
		}
		if ( ! $bundle['eligibility_attested'] ) { $row['reason'] = 'product_attestation_required'; return $row; }
		if ( ! array_key_exists( 'tax_code', $bundle ) || '' === $bundle['tax_code'] || null === $bundle['tax_code'] ) {
			$row['reason'] = 'missing_tax_code'; return $row;
		}
		if ( ! is_string( $bundle['tax_code'] ) || ! preg_match( '/^txcd_[0-9]{8}$/D', $bundle['tax_code'] ) ) {
			$row['reason'] = 'invalid_tax_code'; return $row;
		}
		if ( ! self::is_supported_tax_code( $bundle['tax_code'] ) ) {
			$row['reason'] = 'unsupported_tax_code'; return $row;
		}
		$row['tax_code'] = $bundle['tax_code'];
		$row['eligible'] = true;
		$row['reason'] = 'eligible';
		return $row;
	}
}

