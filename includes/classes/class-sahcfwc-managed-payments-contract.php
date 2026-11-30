<?php
/**
 * Pure, disconnected Managed Payments request contract. No hooks, persistence or IO.
 *
 * build($snapshot, $supported_currencies) returns an immutable array containing
 * the normalized snapshot, exact request parameters, digests, idempotency key,
 * and the fixed-quantity Stripe-to-Woo line map. verify() rebuilds and compares
 * the entire contract; request() returns parameters only after that comparison.
 *
 * Caller supplies authoritative, pre-normalized saved-order data, NOT HTTP input.
 * amount_minor is each line's total AFTER Woo coupon allocation: before Stripe
 * tax for exclusive pricing, or the tax-inclusive price for inclusive pricing.
 * source_snapshot_hash covers the fuller Woo financial snapshot (including
 * original subtotals, coupon allocations/identities and tax-inclusion semantics).
 * Product_id is the parent product ID when variation_id is nonzero. Eligibility
 * must already have passed the separate catalog policy; a tax code is not approval.
 *
 * There is no existing general currency allowlist in SAHCFWC_Money: it only
 * supplies decimal multipliers. The mandatory supported_currencies argument is
 * a trusted, explicit currency-policy context, not proof of Stripe/account access.
 * It is NOT sealed wholesale: adding another allowed currency cannot change an
 * existing attempt. Replay callers use the stored approved currency context,
 * never today's UI/catalog settings. Values are already integer minor units.
 *
 * No time-dependent expiry replacement occurs here. Orchestration must validate
 * Stripe's creation window before a FIRST request and preserve it on uncertain
 * replay. No account/payment eligibility, tax liability, settlement or refunds
 * are certified by this contract. Digests are consistency checks, not signatures.
 * Stripe amount minimums/maximums are not asserted by integer-overflow safety.
 * Future policy/request/API changes must preserve versioned replay of existing
 * contracts; never regenerate an uncertain attempt under a changed contract.
 * Never load this class to bypass the separate disabled processing gate.
 *
 * @package sa-hosted-checkout-for-woocommerce
 */
namespace SAHCFWC\Classes;

require_once __DIR__ . '/class-sahcfwc-managed-payments-policy.php';

final class SAHCFWC_Managed_Payments_Contract {

	const VERSION = 1;
	const API_VERSION = '2025-09-30.clover';
	const MAX_LINES = 100;
	const MAX_QUANTITY = 999999;

	/**
	 * Required snapshot keys (no extra parameters are accepted):
	 * order_id, order_binding, source_snapshot_hash, generation, mode,
	 * credential_scope, currency, experience, tax_behavior, expires_at,
	 * store_origin, return_urls, lines.
	 *
	 * Bindings/hashes/scopes are opaque lowercase 64-hex strings, never raw keys.
	 * Hosted return_urls has success_url and cancel_url; embedded has return_url.
	 * Success/return URL query contains exactly one {CHECKOUT_SESSION_ID} value.
	 * Every line has order_item_id, product_id, variation_id, quantity, name,
	 * tax_code, amount_minor. IDs/quantities/amounts are native integers only.
	 */
	public static function build( $snapshot, $supported_currencies ) {
		self::shape( $snapshot, array( 'order_id', 'order_binding', 'source_snapshot_hash', 'generation', 'mode',
			'credential_scope', 'currency', 'experience', 'tax_behavior', 'expires_at', 'store_origin', 'return_urls', 'lines' ), 'snapshot' );
		self::integer( $snapshot['order_id'], 1, PHP_INT_MAX, 'order_identity' );
		self::integer( $snapshot['generation'], 0, PHP_INT_MAX, 'generation' );
		self::integer( $snapshot['expires_at'], 1, PHP_INT_MAX, 'expiry' );
		foreach ( array( 'order_binding', 'source_snapshot_hash', 'credential_scope' ) as $key ) {
			if ( ! is_string( $snapshot[$key] ) || ! preg_match( '/^[a-f0-9]{64}$/D', $snapshot[$key] ) ) { self::reject( 'binding' ); }
		}
		self::choice( $snapshot['mode'], array( 'test', 'live' ), 'mode' );
		self::choice( $snapshot['experience'], array( 'hosted', 'embedded_page', 'embedded_popup' ), 'experience' );
		self::choice( $snapshot['tax_behavior'], array( 'exclusive', 'inclusive' ), 'tax_behavior' );
		self::currency( $snapshot['currency'], $supported_currencies );
		$origin = self::url_parts( $snapshot['store_origin'] );
		if ( isset( $origin['query'] ) || ( isset( $origin['path'] ) && ! in_array( $origin['path'], array( '', '/' ), true ) ) ) { self::reject( 'store_origin' ); }
		if ( 'live' === $snapshot['mode'] && 'https' !== $origin['scheme'] ) { self::reject( 'live_origin' ); }
		$hosted = 'hosted' === $snapshot['experience'];
		$url_keys = $hosted ? array( 'success_url', 'cancel_url' ) : array( 'return_url' );
		self::shape( $snapshot['return_urls'], $url_keys, 'return_urls' );
		foreach ( $url_keys as $key ) {
			self::return_url( $snapshot['return_urls'][$key], $origin, 'cancel_url' !== $key );
		}
		if ( ! self::is_list( $snapshot['lines'] ) || ! $snapshot['lines'] || count( $snapshot['lines'] ) > self::MAX_LINES ) { self::reject( 'line_count' ); }
		$lines = array(); $seen = array(); $variation_parents = array(); $total = 0;
		$quantum = in_array( $snapshot['currency'], array( 'isk', 'ugx' ), true ) ? 100 : 1;
		foreach ( $snapshot['lines'] as $row ) {
			self::shape( $row, array( 'order_item_id', 'product_id', 'variation_id', 'quantity', 'name', 'tax_code', 'amount_minor' ), 'line' );
			self::integer( $row['order_item_id'], 1, PHP_INT_MAX, 'item_identity' );
			self::integer( $row['product_id'], 1, PHP_INT_MAX, 'product_identity' );
			self::integer( $row['variation_id'], 0, PHP_INT_MAX, 'variation_identity' );
			self::integer( $row['quantity'], 1, self::MAX_QUANTITY, 'quantity' );
			self::integer( $row['amount_minor'], 0, PHP_INT_MAX, 'line_amount' );
			if ( isset( $seen[$row['order_item_id']] ) ) { self::reject( 'duplicate_item' ); }
			$seen[$row['order_item_id']] = true;
			if ( $row['variation_id'] ) {
				if ( $row['variation_id'] === $row['product_id'] || ( isset( $variation_parents[$row['variation_id']] )
					&& $variation_parents[$row['variation_id']] !== $row['product_id'] ) ) { self::reject( 'variation_parent' ); }
				$variation_parents[$row['variation_id']] = $row['product_id'];
			}
			if ( ! is_string( $row['name'] ) || '' === trim( $row['name'] ) || strlen( $row['name'] ) > 255
				|| ! preg_match( '//u', $row['name'] ) || preg_match( '/[\x00-\x1f\x7f]/', $row['name'] ) ) { self::reject( 'name' ); }
			if ( ! SAHCFWC_Managed_Payments_Policy::is_supported_tax_code( $row['tax_code'] ) ) { self::reject( 'tax_code' ); }
			if ( 0 !== $row['amount_minor'] % $quantum ) { self::reject( 'currency_quantum' ); }
			$total = self::add( $total, $row['amount_minor'] );
			$lines[] = $row;
		}
		if ( $total <= 0 ) { self::reject( 'zero_payment' ); }
		foreach ( $lines as $row ) {
			if ( isset( $variation_parents[$row['product_id']] ) ) { self::reject( 'variation_parent_identity' ); }
		}
		// Woo order item identities, not incoming array order, define stable lines.
		usort( $lines, function ( $a, $b ) { return $a['order_item_id'] <=> $b['order_item_id']; } );
		$snapshot['lines'] = $lines;
		$snapshot = self::canonical( $snapshot );
		$digest = hash( 'sha256', self::encode( $snapshot ) );
		$binding = array( 'sahcfwc_payment_model' => 'managed', 'sahcfwc_contract_version' => (string) self::VERSION,
			'sahcfwc_order_id' => (string) $snapshot['order_id'], 'sahcfwc_order_binding' => $snapshot['order_binding'],
			'sahcfwc_checkout_generation' => (string) $snapshot['generation'], 'sahcfwc_contract_hash' => $digest );
		$params = array( 'mode' => 'payment', 'managed_payments' => array( 'enabled' => true ),
			'line_items' => array(), 'metadata' => $binding, 'payment_intent_data' => array( 'metadata' => $binding ),
			'expires_at' => $snapshot['expires_at'] );
		$map = array(); $emitted_total = 0;
		foreach ( $lines as $row ) {
			// Split in the currency's smallest CHARGE quantum, not floating decimals.
			$units = intdiv( $row['amount_minor'], $quantum );
			$base = self::multiply( intdiv( $units, $row['quantity'] ), $quantum );
			$remainder = $units % $row['quantity'];
			$parts = array( array( 'quantity' => $row['quantity'] - $remainder, 'unit_amount' => $base ) );
			if ( $remainder ) { $parts[] = array( 'quantity' => $remainder, 'unit_amount' => self::add( $base, $quantum ) ); }
			foreach ( $parts as $part => $price ) {
				if ( count( $params['line_items'] ) >= self::MAX_LINES ) { self::reject( 'emitted_line_count' ); }
				$key = 'item_' . $row['order_item_id'] . '_part_' . $part;
				$metadata = array( 'sahcfwc_line_key' => $key, 'sahcfwc_order_item_id' => (string) $row['order_item_id'],
					'sahcfwc_product_id' => (string) $row['product_id'], 'sahcfwc_variation_id' => (string) $row['variation_id'],
					'sahcfwc_contract_hash' => $digest );
				$params['line_items'][] = array( 'quantity' => $price['quantity'], 'price_data' => array(
					'currency' => $snapshot['currency'], 'unit_amount' => $price['unit_amount'], 'tax_behavior' => $snapshot['tax_behavior'],
					'product_data' => array( 'name' => $row['name'], 'tax_code' => $row['tax_code'], 'metadata' => $metadata ) ) );
				$amount = self::multiply( $price['quantity'], $price['unit_amount'] );
				$emitted_total = self::add( $emitted_total, $amount );
				$map[$key] = array( 'order_item_id' => $row['order_item_id'], 'product_id' => $row['product_id'],
					'variation_id' => $row['variation_id'], 'quantity' => $price['quantity'], 'unit_amount' => $price['unit_amount'],
					'amount_minor' => $amount, 'tax_code' => $row['tax_code'] );
			}
		}
		if ( $emitted_total !== $total ) { self::reject( 'total_invariant' ); }
		foreach ( $url_keys as $key ) { $params[$key] = $snapshot['return_urls'][$key]; }
		if ( ! $hosted ) { $params['ui_mode'] = 'embedded'; $params['redirect_on_completion'] = 'always'; }
		return array( 'version' => self::VERSION, 'model' => 'managed', 'api_version' => self::API_VERSION,
			'snapshot' => $snapshot, 'snapshot_hash' => $digest, 'amount_minor' => $total, 'line_map' => $map,
			'request_params' => $params, 'request_hash' => hash( 'sha256', self::encode( $params ) ),
			'idempotency_key' => 'sahcfwc-mp-' . hash( 'sha256', self::encode( array( self::VERSION, self::API_VERSION, $digest ) ) ) );
	}

	/** Return false for any corrupted contract, changed snapshot or invalid context. */
	public static function verify( $contract, $current_snapshot, $supported_currencies ) {
		try {
			if ( ! is_array( $contract ) ) { return false; }
			return hash_equals( self::encode( self::build( $current_snapshot, $supported_currencies ) ), self::encode( $contract ) );
		} catch ( \Throwable $error ) { return false; }
	}

	/** Return exact stored parameters only after immutable consistency validation. */
	public static function request( $contract, $current_snapshot, $supported_currencies ) {
		if ( ! self::verify( $contract, $current_snapshot, $supported_currencies ) ) { self::reject( 'immutable_contract' ); }
		return $contract['request_params'];
	}

	private static function reject( $reason ) {
		throw new \InvalidArgumentException( 'Invalid Managed Payments contract: ' . $reason . '.' );
	}
	private static function integer( $value, $minimum, $maximum, $reason ) {
		if ( ! is_int( $value ) || $value < $minimum || $value > $maximum ) { self::reject( $reason ); }
	}
	private static function choice( $value, $allowed, $reason ) {
		if ( ! is_string( $value ) || ! in_array( $value, $allowed, true ) ) { self::reject( $reason ); }
	}
	private static function shape( $value, $keys, $reason ) {
		if ( ! is_array( $value ) || count( $value ) !== count( $keys ) || array_diff( array_keys( $value ), $keys ) || array_diff( $keys, array_keys( $value ) ) ) { self::reject( $reason ); }
	}
	private static function is_list( $value ) {
		return is_array( $value ) && ( ! $value || array_keys( $value ) === range( 0, count( $value ) - 1 ) );
	}
	private static function currency( $currency, $supported ) {
		if ( ! self::is_list( $supported ) || ! $supported ) { self::reject( 'currency_context' ); }
		$seen = array();
		foreach ( $supported as $code ) {
			if ( ! is_string( $code ) || ! preg_match( '/^[a-z]{3}$/D', $code ) || isset( $seen[$code] ) ) { self::reject( 'currency_context' ); }
			$seen[$code] = true;
		}
		if ( ! is_string( $currency ) || ! preg_match( '/^[a-z]{3}$/D', $currency ) || ! isset( $seen[$currency] ) ) { self::reject( 'currency' ); }
	}
	private static function add( $a, $b ) {
		if ( $a > PHP_INT_MAX - $b ) { self::reject( 'integer_overflow' ); }
		return $a + $b;
	}
	private static function multiply( $a, $b ) {
		if ( $a > 0 && $b > intdiv( PHP_INT_MAX, $a ) ) { self::reject( 'integer_overflow' ); }
		return $a * $b;
	}
	private static function canonical( $value, $depth = 0 ) {
		// Contracts contain only these native scalar types, never objects/floats.
		// Bound depth also makes corrupt recursive arrays fail closed on replay.
		if ( $depth > 32 ) { self::reject( 'contract_depth' ); }
		if ( ! is_array( $value ) ) {
			if ( ! is_string( $value ) && ! is_int( $value ) && ! is_bool( $value ) ) { self::reject( 'contract_type' ); }
			return $value;
		}
		if ( ! self::is_list( $value ) ) { ksort( $value, SORT_STRING ); }
		foreach ( $value as $key => $entry ) { $value[$key] = self::canonical( $entry, $depth + 1 ); }
		return $value;
	}
	private static function encode( $value ) {
		$result = json_encode( self::canonical( $value ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( false === $result ) { self::reject( 'encoding' ); }
		return $result;
	}
	private static function url_parts( $url ) {
		if ( ! is_string( $url ) || strlen( $url ) > 4096 || preg_match( '/[\x00-\x20\x7f\\\\]/', $url )
			|| preg_match( '/%(?:0[ad]|5c)/i', $url ) ) { self::reject( 'url' ); }
		$check = str_replace( '{CHECKOUT_SESSION_ID}', 'cs_placeholder', $url );
		if ( false !== strpos( $check, '{' ) || false !== strpos( $check, '}' ) ) { self::reject( 'url' ); }
		$parts = parse_url( $check );
		if ( false === $parts || ! isset( $parts['scheme'], $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] )
			|| isset( $parts['fragment'] ) || ! in_array( $parts['scheme'], array( 'http', 'https' ), true )
			|| false === filter_var( $check, FILTER_VALIDATE_URL ) ) { self::reject( 'url' ); }
		$parts['host'] = strtolower( $parts['host'] );
		if ( 'http' === $parts['scheme'] && ! in_array( $parts['host'], array( 'localhost', '127.0.0.1', '[::1]' ), true ) ) { self::reject( 'insecure_origin' ); }
		if ( isset( $parts['port'] ) && ( $parts['port'] < 1 || $parts['port'] > 65535 ) ) { self::reject( 'port' ); }
		return $parts;
	}
	private static function return_url( $url, $origin, $needs_session ) {
		$parts = self::url_parts( $url );
		$port = function ( $p ) { return $p['port'] ?? ( 'https' === $p['scheme'] ? 443 : 80 ); };
		if ( $parts['scheme'] !== $origin['scheme'] || $parts['host'] !== $origin['host'] || $port( $parts ) !== $port( $origin ) ) { self::reject( 'return_origin' ); }
		$count = substr_count( $url, '{CHECKOUT_SESSION_ID}' );
		if ( ( $needs_session ? 1 : 0 ) !== $count ) { self::reject( 'session_placeholder' ); }
		$raw = parse_url( $url );
		$query = $raw['query'] ?? '';
		if ( false !== strpos( $query, ';' ) ) { self::reject( 'return_query' ); }
		$names = array();
		foreach ( '' === $query ? array() : explode( '&', $query ) as $pair ) {
			$name = rawurldecode( explode( '=', $pair, 2 )[0] );
			if ( ! preg_match( '/^[A-Za-z0-9_-]+$/D', $name ) || isset( $names[$name] ) ) { self::reject( 'return_query' ); }
			$names[$name] = true;
		}
		if ( isset( $names['sessionid'], $names['session_id'] ) ) { self::reject( 'session_alias' ); }
		if ( $needs_session ) {
			// Require an entire query VALUE, not a hostname/path/name fragment.
			if ( ! preg_match( '/(?:^|&)(?:sessionid|session_id)=\{CHECKOUT_SESSION_ID\}(?:&|$)/D', $query ) ) { self::reject( 'session_placeholder' ); }
		}
	}
}
