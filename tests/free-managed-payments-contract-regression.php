<?php
/**
 * Offline regression checks for the disconnected Managed Payments contract.
 * Run: php tests/free-managed-payments-contract-regression.php
 * No WordPress, database, SDK, credential, network or provider access.
 */
require_once dirname( __DIR__ ) . '/includes/classes/class-sahcfwc-managed-payments-contract.php';

use SAHCFWC\Classes\SAHCFWC_Managed_Payments_Contract as Contract;
use SAHCFWC\Classes\SAHCFWC_Managed_Payments_Policy as Policy;

$smpc_assertions = 0;
$smpc_cases = array();
function smpc_expect( $condition, $message ) {
	global $smpc_assertions;
	++$smpc_assertions;
	if ( ! $condition ) { throw new RuntimeException( $message ); }
}
function smpc_case( $name, $callback ) {
	global $smpc_cases;
	$callback();
	$smpc_cases[] = $name;
}
function smpc_reject( $callback, $message ) {
	try { $callback(); } catch ( InvalidArgumentException $error ) {
		smpc_expect( 0 === strpos( $error->getMessage(), 'Invalid Managed Payments contract:' ), 'Non-generic error.' );
		return;
	}
	throw new RuntimeException( 'Expected rejection: ' . $message );
}
function smpc_row( $id = 11, $amount = 1000, $quantity = 1 ) {
	return array( 'order_item_id' => $id, 'product_id' => 100 + $id, 'variation_id' => 0,
		'quantity' => $quantity, 'name' => 'Digital license ' . $id, 'tax_code' => 'txcd_10103001', 'amount_minor' => $amount );
}
function smpc_snapshot( $experience = 'hosted', $tax = 'exclusive', $currency = 'usd' ) {
	return array(
		'order_id' => 101, 'order_binding' => str_repeat( 'a', 64 ), 'source_snapshot_hash' => str_repeat( 'b', 64 ),
		'generation' => 0, 'mode' => 'test', 'credential_scope' => str_repeat( 'c', 64 ), 'currency' => $currency,
		'experience' => $experience, 'tax_behavior' => $tax, 'expires_at' => 1762456000,
		'store_origin' => 'https://store.example',
		'return_urls' => 'hosted' === $experience
			? array( 'success_url' => 'https://store.example/?wc-ajax=sahcfwc_return&sessionid={CHECKOUT_SESSION_ID}',
				'cancel_url' => 'https://store.example/?wc-ajax=sahcfwc_cancel' )
			: array( 'return_url' => 'https://store.example/?wc-ajax=sahcfwc_embedded_return&sessionid={CHECKOUT_SESSION_ID}' ),
		'lines' => array( smpc_row() ),
	);
}
function smpc_context() { return array( 'usd', 'eur', 'jpy', 'kwd', 'isk', 'ugx' ); }
function smpc_build( $snapshot ) { return Contract::build( $snapshot, smpc_context() ); }

smpc_case( 'six_experience_tax_contracts_and_allowlisted_parameters', function () {
	foreach ( array( 'hosted', 'embedded_page', 'embedded_popup' ) as $experience ) {
		foreach ( array( 'inclusive', 'exclusive' ) as $tax ) {
			$s = smpc_snapshot( $experience, $tax ); $c = smpc_build( $s ); $p = $c['request_params'];
			smpc_expect( Contract::verify( $c, $s, smpc_context() ), 'Valid contract did not verify.' );
			smpc_expect( $p === Contract::request( $c, $s, smpc_context() ), 'Stored request changed.' );
			smpc_expect( 1 === $c['version'] && 'managed' === $c['model'] && '2025-09-30.clover' === $c['api_version'], 'Contract version.' );
			smpc_expect( 'payment' === $p['mode'] && true === $p['managed_payments']['enabled'], 'Payment model.' );
			smpc_expect( $tax === $p['line_items'][0]['price_data']['tax_behavior'] && 1000 === $c['amount_minor'], 'Tax semantics changed.' );
			smpc_expect( $p['metadata'] === $p['payment_intent_data']['metadata'], 'Binding metadata mismatch.' );
			smpc_expect( $s['order_binding'] === $p['metadata']['sahcfwc_order_binding'], 'Opaque order binding missing.' );
			smpc_expect( false === strpos( json_encode( $p ), 'order_key' ) && false === strpos( json_encode( $p ), $s['credential_scope'] ), 'Private credential scope leaked.' );
			if ( 'hosted' === $experience ) {
				smpc_expect( isset( $p['success_url'], $p['cancel_url'] ) && ! isset( $p['return_url'], $p['ui_mode'] ), 'Hosted URL shape.' );
			} else {
				smpc_expect( isset( $p['return_url'] ) && 'embedded' === $p['ui_mode'] && 'always' === $p['redirect_on_completion'] && ! isset( $p['success_url'], $p['cancel_url'] ), 'Embedded URL shape.' );
			}
			foreach ( array( 'automatic_tax', 'tax_id_collection', 'discounts', 'allow_promotion_codes', 'shipping_address_collection',
				'shipping_options', 'payment_method_types', 'payment_method_options', 'payment_method_configuration',
				'excluded_payment_method_types', 'adaptive_pricing', 'invoice_creation', 'customer', 'customer_update', 'customer_email' ) as $forbidden ) {
				smpc_expect( ! array_key_exists( $forbidden, $p ), 'Forbidden parameter: ' . $forbidden );
			}
			smpc_expect( ! isset( $p['line_items'][0]['adjustable_quantity'] ), 'Adjustable quantity emitted.' );
		}
	}
} );

smpc_case( 'canonical_stability_and_currency_policy_context', function () {
	$s = smpc_snapshot(); $s['lines'][] = smpc_row( 12, 999, 2 ); $c = smpc_build( $s );
	$r = array_reverse( $s, true );
	$r['lines'] = array_reverse( array_map( function ( $row ) { return array_reverse( $row, true ); }, $s['lines'] ) );
	smpc_expect( $c === smpc_build( $r ), 'Key/row ordering changed contract.' );
	$context = array_reverse( smpc_context() ); $context[] = 'gbp';
	smpc_expect( $c === Contract::build( $s, $context ), 'Unrelated currency policy rotated attempt.' );
	smpc_expect( ! Contract::verify( $c, $s, array( 'eur' ) ), 'Currency approval context ignored.' );
} );

smpc_case( 'split_conservation_and_identity', function () {
	foreach ( array( 0, 1, 2, 3, 7, 99, 100, 101, 1000, 1001, 999999 ) as $amount ) {
		foreach ( array( 1, 2, 3, 7, 11, 999999 ) as $quantity ) {
			$s = smpc_snapshot(); $row = smpc_row( 11, $amount, $quantity ); $row['variation_id'] = 999;
			$s['lines'] = array( $row, smpc_row( 12, 1 ) ); $c = smpc_build( $s );
			$sum = 0; $qty = 0; $parts = 0;
			foreach ( $c['request_params']['line_items'] as $line ) {
				$data = $line['price_data']; $meta = $data['product_data']['metadata'];
				if ( '11' !== $meta['sahcfwc_order_item_id'] ) { continue; }
				++$parts; $qty += $line['quantity']; $sum += $line['quantity'] * $data['unit_amount'];
				smpc_expect( is_int( $data['unit_amount'] ) && $data['unit_amount'] >= 0 && $line['quantity'] > 0, 'Invalid emitted unit/quantity.' );
				smpc_expect( '111' === $meta['sahcfwc_product_id'] && '999' === $meta['sahcfwc_variation_id'], 'Split identity changed.' );
				smpc_expect( $row['tax_code'] === $data['product_data']['tax_code'] && $c['snapshot_hash'] === $meta['sahcfwc_contract_hash'], 'Split tax/digest changed.' );
				smpc_expect( $line['quantity'] === $c['line_map'][$meta['sahcfwc_line_key']]['quantity'], 'Line map quantity mismatch.' );
			}
			smpc_expect( $parts >= 1 && $parts <= 2 && $quantity === $qty && $amount === $sum, 'Split failed conservation.' );
			smpc_expect( $amount + 1 === $c['amount_minor'], 'Aggregate changed.' );
		}
	}
} );

smpc_case( 'zero_price_and_currency_quantum', function () {
	$s = smpc_snapshot(); $s['lines'] = array( smpc_row( 11, 0 ), smpc_row( 12, 1 ) ); $c = smpc_build( $s );
	smpc_expect( 0 === $c['request_params']['line_items'][0]['price_data']['unit_amount'], 'Zero eligible row lost.' );
	$s['lines'] = array( smpc_row( 11, 0 ) );
	smpc_reject( function () use ( $s ) { smpc_build( $s ); }, 'Zero aggregate.' );
	foreach ( array( 'isk', 'ugx' ) as $currency ) {
		$s = smpc_snapshot( 'hosted', 'exclusive', $currency ); $s['lines'] = array( smpc_row( 11, 1000, 3 ) );
		$c = smpc_build( $s ); $sum = 0;
		foreach ( $c['request_params']['line_items'] as $line ) {
			smpc_expect( 0 === $line['price_data']['unit_amount'] % 100, 'Charge quantum split.' );
			$sum += $line['quantity'] * $line['price_data']['unit_amount'];
		}
		smpc_expect( 1000 === $sum, 'Quantum total changed.' );
		$s['lines'][0]['amount_minor'] = 1001;
		smpc_reject( function () use ( $s ) { smpc_build( $s ); }, 'Incompatible quantum.' );
	}
	foreach ( array( 'usd', 'eur', 'jpy', 'kwd' ) as $currency ) {
		$s = smpc_snapshot( 'hosted', 'exclusive', $currency ); $s['lines'][0]['amount_minor'] = 123;
		smpc_expect( 123 === smpc_build( $s )['request_params']['line_items'][0]['price_data']['unit_amount'], 'Pre-normalized minor units rescaled.' );
	}
} );

smpc_case( 'eligible_tax_codes_survive_all_splits', function () {
	$codes = Policy::supported_tax_codes(); smpc_expect( 76 === count( $codes ), 'Review tax-code fixture when policy changes.' );
	foreach ( $codes as $code ) {
		$s = smpc_snapshot(); $s['lines'][0]['tax_code'] = $code; $s['lines'][0]['quantity'] = 3;
		$c = smpc_build( $s ); smpc_expect( 2 === count( $c['request_params']['line_items'] ), 'Expected split.' );
		foreach ( $c['request_params']['line_items'] as $line ) {
			smpc_expect( $code === $line['price_data']['product_data']['tax_code'], 'Tax code lost.' );
		}
	}
	foreach ( array( '', 'txcd_00000000', 'TXCD_10103001', 123, true, null, array() ) as $value ) {
		$s = smpc_snapshot(); $s['lines'][0]['tax_code'] = $value;
		smpc_reject( function () use ( $s ) { smpc_build( $s ); }, 'Invalid tax code.' );
	}
} );

smpc_case( 'strict_snapshot_types_enums_and_no_passthrough', function () {
	foreach ( array_keys( smpc_snapshot() ) as $key ) {
		$s = smpc_snapshot(); unset( $s[$key] );
		smpc_reject( function () use ( $s ) { smpc_build( $s ); }, 'Missing snapshot key.' );
	}
	foreach ( array( 'order_id', 'generation', 'expires_at' ) as $key ) {
		foreach ( array( '1', 1.0, true, false, null, array(), -1, INF, NAN ) as $value ) {
			$s = smpc_snapshot(); $s[$key] = $value;
			smpc_reject( function () use ( $s ) { smpc_build( $s ); }, 'Non-integer snapshot field.' );
		}
	}
	foreach ( array( 'order_id', 'expires_at' ) as $key ) {
		$s = smpc_snapshot(); $s[$key] = 0;
		smpc_reject( function () use ( $s ) { smpc_build( $s ); }, 'Zero positive field.' );
	}
	foreach ( array( 'order_binding', 'source_snapshot_hash', 'credential_scope' ) as $key ) {
		foreach ( array( '', str_repeat( 'A', 64 ), str_repeat( 'a', 63 ), str_repeat( 'z', 64 ), null, true, array() ) as $value ) {
			$s = smpc_snapshot(); $s[$key] = $value;
			smpc_reject( function () use ( $s ) { smpc_build( $s ); }, 'Invalid binding.' );
		}
	}
	foreach ( array( 'mode', 'experience', 'tax_behavior' ) as $key ) {
		foreach ( array( '', 'automatic', true, 1, array(), null ) as $value ) {
			$s = smpc_snapshot(); $s[$key] = $value;
			smpc_reject( function () use ( $s ) { smpc_build( $s ); }, 'Invalid enum.' );
		}
	}
	foreach ( array( 'managed_payments', 'automatic_tax', 'api_version', 'discounts', 'order_key', 'payment_method_types', 'request_params' ) as $key ) {
		$s = smpc_snapshot(); $s[$key] = 'injection';
		smpc_reject( function () use ( $s ) { smpc_build( $s ); }, 'Extra snapshot field.' );
	}
	foreach ( array( null, false, 'snapshot', new stdClass() ) as $s ) {
		smpc_reject( function () use ( $s ) { smpc_build( $s ); }, 'Non-array snapshot.' );
	}
} );

smpc_case( 'strict_rows_identity_and_variation_parent_binding', function () {
	foreach ( array_keys( smpc_row() ) as $key ) {
		$s = smpc_snapshot(); unset( $s['lines'][0][$key] );
		smpc_reject( function () use ( $s ) { smpc_build( $s ); }, 'Missing row key.' );
	}
	foreach ( array( 'order_item_id', 'product_id', 'variation_id', 'quantity', 'amount_minor' ) as $key ) {
		foreach ( array( '1', 1.0, true, null, array(), -1, NAN, INF ) as $value ) {
			$s = smpc_snapshot(); $s['lines'][0][$key] = $value;
			smpc_reject( function () use ( $s ) { smpc_build( $s ); }, 'Invalid row integer.' );
		}
	}
	foreach ( array( 'order_item_id', 'product_id', 'quantity' ) as $key ) {
		$s = smpc_snapshot(); $s['lines'][0][$key] = 0;
		smpc_reject( function () use ( $s ) { smpc_build( $s ); }, 'Zero row identity/quantity.' );
	}
	$s = smpc_snapshot(); $s['lines'][0]['quantity'] = 1000000;
	smpc_reject( function () use ( $s ) { smpc_build( $s ); }, 'Quantity maximum.' );
	foreach ( array( '', ' ', str_repeat( 'a', 256 ), "bad\nname", "bad\x7fname", "\xff", null, array(), true ) as $value ) {
		$s = smpc_snapshot(); $s['lines'][0]['name'] = $value;
		smpc_reject( function () use ( $s ) { smpc_build( $s ); }, 'Invalid name.' );
	}
	$s = smpc_snapshot(); $s['lines'][0]['adjustable_quantity'] = true;
	smpc_reject( function () use ( $s ) { smpc_build( $s ); }, 'Extra row key.' );
	$s = smpc_snapshot(); $s['lines'][] = smpc_row();
	smpc_reject( function () use ( $s ) { smpc_build( $s ); }, 'Duplicate order item.' );
	$s = smpc_snapshot(); $s['lines'][0]['variation_id'] = $s['lines'][0]['product_id'];
	smpc_reject( function () use ( $s ) { smpc_build( $s ); }, 'Parent is variation.' );
	$s = smpc_snapshot(); $s['lines'][0]['variation_id'] = 999; $s['lines'][] = smpc_row( 12 ); $s['lines'][1]['variation_id'] = 999;
	smpc_reject( function () use ( $s ) { smpc_build( $s ); }, 'Variation has multiple parents.' );
	$s['lines'][1]['variation_id'] = 0; $s['lines'][1]['product_id'] = 999;
	smpc_reject( function () use ( $s ) { smpc_build( $s ); }, 'Variation reused as product.' );
	$s['lines'][1]['product_id'] = 111; $s['lines'][1]['variation_id'] = 998;
	smpc_expect( Contract::verify( smpc_build( $s ), $s, smpc_context() ), 'Distinct variations of one parent rejected.' );
	foreach ( array( array(), null, false, array( 'row' => smpc_row() ), array( 2 => smpc_row() ) ) as $lines ) {
		$s = smpc_snapshot(); $s['lines'] = $lines;
		smpc_reject( function () use ( $s ) { smpc_build( $s ); }, 'Invalid lines shape.' );
	}
} );

smpc_case( 'strict_currency_context', function () {
	foreach ( array( array(), array( 'usd', 'usd' ), array( 'USD' ), array( 123 ), array( 'us' ), null, array( 'currency' => 'usd' ), 'usd' ) as $context ) {
		smpc_reject( function () use ( $context ) { Contract::build( smpc_snapshot(), $context ); }, 'Invalid currency policy.' );
	}
	foreach ( array( 'USD', 'zzz', 'usd ', '', 1, true, array(), null ) as $currency ) {
		$s = smpc_snapshot(); $s['currency'] = $currency;
		smpc_reject( function () use ( $s ) { smpc_build( $s ); }, 'Invalid selected currency.' );
	}
} );

smpc_case( 'integer_overflow_and_emitted_line_limits', function () {
	$s = smpc_snapshot(); $s['lines'] = array( smpc_row( 11, PHP_INT_MAX, 3 ) ); $c = smpc_build( $s );
	smpc_expect( PHP_INT_MAX === $c['amount_minor'] && Contract::verify( $c, $s, smpc_context() ), 'Maximum integer rejected/corrupted.' );
	$s['lines'][] = smpc_row( 12, 1 );
	smpc_reject( function () use ( $s ) { smpc_build( $s ); }, 'Aggregate overflow.' );
	$s = smpc_snapshot(); $s['lines'] = array();
	for ( $i = 1; $i <= 100; ++$i ) { $s['lines'][] = smpc_row( $i, 1 ); }
	smpc_expect( 100 === count( smpc_build( $s )['request_params']['line_items'] ), '100 lines rejected.' );
	$s['lines'][] = smpc_row( 101, 1 );
	smpc_reject( function () use ( $s ) { smpc_build( $s ); }, '101 source rows.' );
	$s['lines'] = array();
	for ( $i = 1; $i <= 51; ++$i ) { $s['lines'][] = smpc_row( $i, 3, 2 ); }
	smpc_reject( function () use ( $s ) { smpc_build( $s ); }, '102 emitted rows.' );
	array_pop( $s['lines'] );
	smpc_expect( 100 === count( smpc_build( $s )['request_params']['line_items'] ), '100 split lines rejected.' );
} );

smpc_case( 'strict_same_origin_session_urls', function () {
	foreach ( array( 'http://localhost:8888', 'http://127.0.0.1:8888', 'http://[::1]:8888', 'https://store.example', 'https://store.example:8443' ) as $origin ) {
		$s = smpc_snapshot(); $s['store_origin'] = $origin;
		$s['return_urls'] = array( 'success_url' => $origin . '/return?session_id={CHECKOUT_SESSION_ID}', 'cancel_url' => $origin . '/cancel' );
		smpc_expect( Contract::verify( smpc_build( $s ), $s, smpc_context() ), 'Valid same-origin URL rejected.' );
	}
	foreach ( array( 'http://store.example', 'http://127.0.0.1.evil', 'ftp://store.example', '//store.example',
		'https://user:pass@store.example', 'https://store.example/#fragment', 'https://store.example/path', 'https://store.example/?q=1',
		'https://store.example:0', 'https://store.example:65536', "https://store.example\n", 'https://store.example/%0d',
		'https://store.example\\evil', '', null, array() ) as $origin ) {
		$s = smpc_snapshot(); $s['store_origin'] = $origin;
		smpc_reject( function () use ( $s ) { smpc_build( $s ); }, 'Invalid store origin.' );
	}
	foreach ( array(
		'https://evil.example/?sessionid={CHECKOUT_SESSION_ID}',
		'https://store.example:8443/?sessionid={CHECKOUT_SESSION_ID}',
		'http://store.example/?sessionid={CHECKOUT_SESSION_ID}',
		'https://user:pass@store.example/?sessionid={CHECKOUT_SESSION_ID}',
		'https://store.example/?sessionid={CHECKOUT_SESSION_ID}#fragment',
		'https://store.example/?sessionid=cs_fixed',
		'https://store.example/{CHECKOUT_SESSION_ID}',
		'https://store.example/?sessionid=%7BCHECKOUT_SESSION_ID%7D',
		'https://store.example/?sessionid=prefix{CHECKOUT_SESSION_ID}',
		'https://store.example/?wrong={CHECKOUT_SESSION_ID}',
		'https://store.example/?sessionid={CHECKOUT_SESSION_ID}&second={CHECKOUT_SESSION_ID}',
		'https://store.example/?sessionid={CHECKOUT_SESSION_ID}&sessionid=cs_fixed',
		'https://store.example/?sessionid={CHECKOUT_SESSION_ID}&session_id=cs_fixed',
		'https://store.example/?session_id={CHECKOUT_SESSION_ID}&sessionid=cs_fixed',
		'https://store.example/?sessionid={CHECKOUT_SESSION_ID}&%73essionid=cs_fixed',
		'https://store.example/?sessionid={CHECKOUT_SESSION_ID}&sessionid[]=cs_fixed',
		'https://store.example/?sessionid={CHECKOUT_SESSION_ID};sessionid=cs_fixed',
		'https://store.example/?sessionid={CHECKOUT_SESSION_ID}&extra=%0d%0a',
		'https://store.example/{unknown}?sessionid={CHECKOUT_SESSION_ID}', null, array(),
	) as $url ) {
		$s = smpc_snapshot(); $s['return_urls']['success_url'] = $url;
		smpc_reject( function () use ( $s ) { smpc_build( $s ); }, 'Invalid success URL.' );
	}
	$s = smpc_snapshot(); $s['return_urls']['cancel_url'] .= '&sessionid={CHECKOUT_SESSION_ID}';
	smpc_reject( function () use ( $s ) { smpc_build( $s ); }, 'Cancel has session placeholder.' );
	$s = smpc_snapshot(); $s['return_urls']['return_url'] = $s['return_urls']['success_url'];
	smpc_reject( function () use ( $s ) { smpc_build( $s ); }, 'Hosted has embedded URL.' );
	$s = smpc_snapshot( 'embedded_page' ); $s['return_urls']['cancel_url'] = 'https://store.example/';
	smpc_reject( function () use ( $s ) { smpc_build( $s ); }, 'Embedded has hosted URL.' );
	$s = smpc_snapshot(); $s['mode'] = 'live'; $s['store_origin'] = 'http://localhost:8888';
	$s['return_urls'] = array( 'success_url' => 'http://localhost:8888/?sessionid={CHECKOUT_SESSION_ID}', 'cancel_url' => 'http://localhost:8888/' );
	smpc_reject( function () use ( $s ) { smpc_build( $s ); }, 'Live HTTP loopback.' );
	$s = smpc_snapshot(); $s['mode'] = 'live';
	smpc_expect( Contract::verify( smpc_build( $s ), $s, smpc_context() ), 'Live HTTPS rejected.' );
} );

smpc_case( 'immutable_replay_rejects_snapshot_request_and_binding_tampering', function () {
	$s = smpc_snapshot(); $c = smpc_build( $s );
	$changes = array( 'order_id' => 102, 'order_binding' => str_repeat( 'd', 64 ), 'source_snapshot_hash' => str_repeat( 'e', 64 ),
		'credential_scope' => str_repeat( 'f', 64 ), 'generation' => 1, 'mode' => 'live', 'currency' => 'eur',
		'tax_behavior' => 'inclusive', 'expires_at' => $s['expires_at'] + 1 );
	foreach ( $changes as $key => $value ) {
		$changed = $s; $changed[$key] = $value; $new = smpc_build( $changed );
		smpc_expect( $c['snapshot_hash'] !== $new['snapshot_hash'] && $c['idempotency_key'] !== $new['idempotency_key'], 'Changed source reused idempotency.' );
		smpc_expect( ! Contract::verify( $c, $changed, smpc_context() ), 'Changed source verified.' );
		smpc_reject( function () use ( $c, $changed ) { Contract::request( $c, $changed, smpc_context() ); }, 'Changed source request.' );
	}
	foreach ( array( 'order_item_id' => 12, 'product_id' => 222, 'variation_id' => 999, 'quantity' => 3, 'name' => 'Changed license',
		'tax_code' => Policy::supported_tax_codes()[1], 'amount_minor' => 999 ) as $key => $value ) {
		$changed = $s; $changed['lines'][0][$key] = $value;
		smpc_expect( ! Contract::verify( $c, $changed, smpc_context() ), 'Changed line verified.' );
	}
	foreach ( array_keys( $c ) as $key ) {
		$changed = $c; unset( $changed[$key] );
		smpc_expect( ! Contract::verify( $changed, $s, smpc_context() ), 'Missing contract field verified.' );
	}
	foreach ( array( 'version' => 2, 'model' => 'standard', 'api_version' => '2023-10-16', 'snapshot_hash' => str_repeat( '0', 64 ),
		'request_hash' => str_repeat( '0', 64 ), 'idempotency_key' => 'changed', 'amount_minor' => 1 ) as $key => $value ) {
		$changed = $c; $changed[$key] = $value;
		smpc_expect( ! Contract::verify( $changed, $s, smpc_context() ), 'Tampered contract field verified.' );
	}
	$mutations = array(
		function ( &$copy ) { $copy['version'] = 1.0; },
		function ( &$copy ) { $copy['request_params'] = (object) $copy['request_params']; },
		function ( &$copy ) { $copy['request_params']['line_items'][0]['quantity'] = 1.0; },
		function ( &$copy ) { $copy['request_params']['automatic_tax'] = array( 'enabled' => true ); },
		function ( &$copy ) { $copy['request_params']['line_items'][0]['price_data']['unit_amount'] = 1; },
		function ( &$copy ) { $copy['line_map']['item_11_part_0']['quantity'] = 2; },
		function ( &$copy ) { $copy['snapshot']['credential_scope'] = str_repeat( 'f', 64 ); },
		function ( &$copy ) { $copy['extra'] = true; },
	);
	foreach ( $mutations as $mutate ) {
		$changed = $c; $mutate( $changed );
		smpc_expect( ! Contract::verify( $changed, $s, smpc_context() ), 'Tampered envelope verified.' );
		smpc_reject( function () use ( $changed, $s ) { Contract::request( $changed, $s, smpc_context() ); }, 'Tampered request.' );
	}
	smpc_expect( ! Contract::verify( null, $s, smpc_context() ), 'Null contract verified.' );
	$recursive = $c; $recursive['recursive'] = &$recursive;
	smpc_expect( ! Contract::verify( $recursive, $s, smpc_context() ), 'Recursive contract did not fail closed.' );
	unset( $recursive );
	$s['expires_at'] = 1; $c = smpc_build( $s );
	smpc_expect( Contract::verify( $c, $s, smpc_context() ) && 1 === Contract::request( $c, $s, smpc_context() )['expires_at'], 'Expiry auto-replacement changed replay.' );
} );

echo json_encode( array(
	'pass' => true, 'cases' => count( $smpc_cases ), 'assertions' => $smpc_assertions, 'case_names' => $smpc_cases,
	'scope' => 'Pure disconnected request contracts only; no WordPress, SDK, provider, payment, tax attribution, settlement or refund tests.',
), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . PHP_EOL;

