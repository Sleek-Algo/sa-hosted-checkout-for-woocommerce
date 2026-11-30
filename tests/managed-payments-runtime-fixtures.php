<?php
/** In-memory Stripe transport for the guarded, transaction-only MP runtime suite. */
if ( ! defined( 'SAHCFWC_MP_RUNTIME_TEST' ) || true !== SAHCFWC_MP_RUNTIME_TEST ) {
	throw new RuntimeException( 'Load only from the guarded Managed Payments runtime suite.' );
}

/** Fault injection may invoke Woo's logger. Keep those synthetic logs off disk. */
final class SAHCFWC_MP_Runtime_Log_Handler implements WC_Log_Handler_Interface {
	public $counts = array();
	public function handle( $timestamp, $level, $message, $context ) {
		$this->counts[$level] = ( $this->counts[$level] ?? 0 ) + 1;
		return true;
	}
}

final class SAHCFWC_MP_Runtime_HTTP extends \SAHCFWC\Libraries\Stripe\HttpClient\CurlClient {
	private static $session_sequence = 0, $refund_sequence = 0;
	public $sessions = array(), $lines = array(), $intents = array(), $charges = array(), $cache = array(), $requests = array();
	public $lose_response = false, $lose_request = false, $truncated_lines = false;
	public $allow_standard = false;
	public $refunds = array(), $refund_status = 'succeeded', $lose_refund_response = false;
	public function request( $method, $url, $headers, $params, $has_file, $api_mode = 'v1', $max_network_retries = null ) {
		$method = strtolower( $method ); $path = parse_url( $url, PHP_URL_PATH ); $key = '';
		if ( 'https' !== parse_url( $url, PHP_URL_SCHEME ) || 'api.stripe.com' !== parse_url( $url, PHP_URL_HOST ) || $has_file ) {
			throw new RuntimeException( 'Unexpected offline request target.' );
		}
		foreach ( $headers as $name => $value ) {
			$header = is_string( $name ) ? $name . ': ' . $value : $value;
			if ( 0 === stripos( $header, 'Idempotency-Key: ' ) ) { $key = substr( $header, 17 ); }
		}
		// Never retain Authorization headers, keys, customer fields or full response logs.
		$this->requests[] = array( 'method' => $method, 'path' => $path, 'params' => $params, 'key' => $key );
		if ( 'post' === $method && '/v1/checkout/sessions' === $path ) {
			if ( ! $key ) { throw new RuntimeException( 'Session creation lacked idempotency.' ); }
			if ( isset( $this->cache[$key] ) ) {
				if ( $params !== $this->cache[$key]['params'] ) { throw new RuntimeException( 'Immutable request changed.' ); }
				$data = $this->sessions[$this->cache[$key]['id']];
			} else {
				if ( $this->lose_request ) { $this->lose_request = false; throw \SAHCFWC\Libraries\Stripe\Exception\ApiConnectionException::factory( 'Offline request loss.' ); }
				if ( $params['expires_at'] < time() + 1800 ) {
					throw \SAHCFWC\Libraries\Stripe\Exception\InvalidRequestException::factory( 'Expired request.', 400, null, array(), array(), null, 'expires_at' );
				}
				$managed = isset( $params['managed_payments']['enabled'] ) && in_array( $params['managed_payments']['enabled'], array( true, 'true' ), true );
				if ( ! $managed && ! $this->allow_standard ) {
					throw new RuntimeException( 'Unexpected ordinary checkout request in MP transport.' );
				}
				$id = 'cs_test_mprt' . ++self::$session_sequence; $subtotal = 0; $rows = array();
				foreach ( $params['line_items'] as $index => $line ) {
					$p = $line['price_data']; $amount = $p['unit_amount'] * $line['quantity']; $subtotal += $amount;
					$rows[] = array( 'id' => 'li_' . $id . '_' . $index, 'object' => 'item', 'quantity' => (int) $line['quantity'],
						'currency' => $p['currency'], 'amount_subtotal' => $amount, 'amount_tax' => 0, 'amount_total' => $amount, 'amount_discount' => 0,
						'price' => array( 'id' => 'price_' . $id . '_' . $index, 'object' => 'price', 'type' => 'one_time', 'livemode' => false,
							'unit_amount' => (int) $p['unit_amount'], 'currency' => $p['currency'], 'tax_behavior' => $p['tax_behavior'] ?? 'exclusive',
							'product' => array( 'id' => 'prod_' . $id . '_' . $index, 'object' => 'product', 'tax_code' => $p['product_data']['tax_code'] ?? null,
								'name' => $p['product_data']['name'], 'metadata' => $p['product_data']['metadata'] ?? array() ) ) );
				}
				$shipping = (int) ( $params['shipping_options'][0]['shipping_rate_data']['fixed_amount']['amount'] ?? 0 );
				if ( $managed && $shipping ) { throw new RuntimeException( 'Managed request must not contain shipping.' ); }
				$data = array( 'id' => $id, 'object' => 'checkout.session', 'mode' => 'payment', 'status' => 'open', 'payment_status' => 'unpaid',
					'livemode' => false, 'currency' => $params['line_items'][0]['price_data']['currency'], 'amount_subtotal' => $subtotal, 'amount_total' => $subtotal + $shipping,
					'managed_payments' => array( 'enabled' => $managed ), 'automatic_tax' => array( 'enabled' => $managed, 'status' => $managed ? 'requires_location_inputs' : null ),
					'total_details' => array( 'amount_discount' => 0, 'amount_shipping' => $shipping, 'amount_tax' => 0 ), 'metadata' => $params['metadata'],
					'expires_at' => (int) $params['expires_at'], 'payment_intent' => null, 'ui_mode' => $params['ui_mode'] ?? 'hosted',
					'url' => isset( $params['ui_mode'] ) ? null : 'https://checkout.stripe.com/offline-only',
					'client_secret' => isset( $params['ui_mode'] ) ? $id . '_secret_offline_not_a_credential' : null );
				$this->sessions[$id] = $data; $this->lines[$id] = $rows; $this->cache[$key] = array( 'id' => $id, 'params' => $params );
				if ( $this->lose_response ) { $this->lose_response = false; throw \SAHCFWC\Libraries\Stripe\Exception\ApiConnectionException::factory( 'Offline response loss.' ); }
			}
		} elseif ( 'get' === $method && preg_match( '#^/v1/checkout/sessions/([^/]+)/line_items$#D', $path, $m ) && isset( $this->sessions[$m[1]] ) ) {
			if ( (int) ( $params['limit'] ?? 0 ) !== 100 || ( $params['expand'] ?? array() ) !== array( 'data.price.product' ) ) {
				throw new RuntimeException( 'Unexpected line-item expansion or request bound.' );
			}
			$data = array( 'object' => 'list', 'data' => $this->lines[$m[1]], 'has_more' => $this->truncated_lines, 'url' => $path );
		} elseif ( 'get' === $method && preg_match( '#^/v1/checkout/sessions/([^/]+)$#D', $path, $m ) && isset( $this->sessions[$m[1]] ) ) {
			$data = $this->sessions[$m[1]];
		} elseif ( 'post' === $method && preg_match( '#^/v1/checkout/sessions/([^/]+)/expire$#D', $path, $m ) && isset( $this->sessions[$m[1]] ) ) {
			if ( 'open' !== $this->sessions[$m[1]]['status'] ) { throw new RuntimeException( 'Attempted to expire non-open fixture.' ); }
			$this->sessions[$m[1]]['status'] = 'expired'; $data = $this->sessions[$m[1]];
		} elseif ( 'get' === $method && preg_match( '#^/v1/payment_intents/([^/]+)$#D', $path, $m ) && isset( $this->intents[$m[1]] ) ) {
			$data = $this->intents[$m[1]];
		} elseif ( 'get' === $method && preg_match( '#^/v1/charges/([^/]+)$#D', $path, $m ) && isset( $this->charges[$m[1]] ) ) {
			$data = $this->charges[$m[1]];
		} elseif ( 'get' === $method && '/v1/refunds' === $path && isset( $this->intents[$params['payment_intent'] ?? ''] ) ) {
			$intent = $params['payment_intent'];
			$data = array( 'object' => 'list', 'data' => array_values( array_filter( $this->refunds, function ( $refund ) use ( $intent ) { return $refund['payment_intent'] === $intent; } ) ), 'has_more' => false, 'url' => $path );
		} elseif ( 'get' === $method && preg_match( '#^/v1/refunds/([^/]+)$#D', $path, $m ) && isset( $this->refunds[$m[1]] ) ) {
			$data = $this->refunds[$m[1]];
		} elseif ( 'post' === $method && '/v1/refunds' === $path && isset( $this->intents[$params['payment_intent'] ?? ''] ) ) {
			if ( ! $key || ! is_int( $params['amount'] ?? null ) || $params['amount'] <= 0 ) { throw new RuntimeException( 'Invalid mock refund request.' ); }
			$data = $this->add_refund( $params['payment_intent'], $params['amount'], $this->refund_status, $params['metadata'] ?? array() );
			if ( $this->lose_refund_response ) { $this->lose_refund_response = false; throw \SAHCFWC\Libraries\Stripe\Exception\ApiConnectionException::factory( 'Offline refund response loss.' ); }
		} else { throw new RuntimeException( 'Unexpected offline route: ' . $method . ' ' . $path ); }
		return array( wp_json_encode( $data ), 200, array() );
	}
	public function finish( $id, $paid = true, $tax_percent = 20, $presentment = null ) {
		$session =& $this->sessions[$id]; $subtotal = 0; $tax = 0; $gross = 0;
		foreach ( $this->lines[$id] as &$row ) {
			$base = $row['quantity'] * $row['price']['unit_amount'];
			$inclusive = 'inclusive' === $row['price']['tax_behavior'];
			$line_tax = $inclusive ? (int) round( $base * $tax_percent / ( 100 + $tax_percent ) ) : (int) round( $base * $tax_percent / 100 );
			// Genuine Stripe inclusive Checkout reports raw subtotal including tax.
			// Native Woo net is total minus tax, not this raw provider subtotal.
			$row['amount_subtotal'] = $base;
			$row['amount_tax'] = $line_tax; $row['amount_total'] = $inclusive ? $base : $base + $line_tax;
			$subtotal += $row['amount_subtotal']; $tax += $line_tax; $gross += $row['amount_total'];
		}
		unset( $row );
		$session['status'] = 'complete'; $session['payment_status'] = $paid ? 'paid' : 'unpaid';
		$session['amount_subtotal'] = $subtotal; $session['amount_total'] = $gross; $session['total_details']['amount_tax'] = $tax;
		$session['automatic_tax']['status'] = 'complete'; $session['payment_intent'] = 'pi_mprt' . substr( $id, strlen( 'cs_test_mprt' ) );
		$session['customer_details'] = array( 'name' => 'Offline Runtime Buyer', 'email' => 'mp-runtime@example.invalid', 'address' => array( 'country' => 'GB' ) );
		$intent = array( 'id' => $session['payment_intent'], 'object' => 'payment_intent', 'status' => $paid ? 'succeeded' : 'processing',
			'livemode' => false, 'currency' => $session['currency'], 'amount' => $gross, 'amount_received' => $paid ? $gross : 0,
			'metadata' => $session['metadata'], 'latest_charge' => 'ch_mprt' . substr( $id, strlen( 'cs_test_mprt' ) ) );
		if ( null !== $presentment ) { $session['presentment_details'] = $presentment; $intent['presentment_details'] = $presentment; }
		$this->intents[$intent['id']] = $intent;
		$this->charges[$intent['latest_charge']] = array( 'id' => $intent['latest_charge'], 'object' => 'charge', 'status' => $paid ? 'succeeded' : 'pending',
			'livemode' => false, 'paid' => $paid, 'captured' => $paid, 'currency' => $session['currency'], 'amount' => $gross,
			'amount_refunded' => 0, 'refunded' => false, 'payment_intent' => $intent['id'] );
		return $this->session( $id );
	}
	public function session( $id ) { return \SAHCFWC\Libraries\Stripe\Checkout\Session::constructFrom( $this->sessions[$id] ); }
	public function posts() { return array_values( array_filter( $this->requests, function ( $r ) { return 'post' === $r['method'] && '/v1/checkout/sessions' === $r['path']; } ) ); }
	public function refund_posts() { return array_values( array_filter( $this->requests, function ( $r ) { return 'post' === $r['method'] && '/v1/refunds' === $r['path']; } ) ); }
	public function add_refund( $intent, $amount, $status = 'succeeded', $metadata = array() ) {
		if ( ! isset( $this->intents[$intent] ) ) { throw new RuntimeException( 'Refund does not belong to fixture.' ); }
		$id = 're_mprt' . ++self::$refund_sequence;
		$this->refunds[$id] = array( 'id' => $id, 'object' => 'refund', 'livemode' => false, 'payment_intent' => $intent,
			'charge' => $this->intents[$intent]['latest_charge'], 'currency' => $this->intents[$intent]['currency'], 'amount' => $amount,
			'status' => $status, 'metadata' => $metadata );
		$this->refund_status( $id, $status ); return $this->refunds[$id];
	}
	public function refund_status( $id, $status ) {
		$this->refunds[$id]['status'] = $status; $charge = $this->refunds[$id]['charge']; $used = 0;
		foreach ( $this->refunds as $refund ) { if ( $charge === $refund['charge'] && 'succeeded' === $refund['status'] ) { $used += $refund['amount']; } }
		$this->charges[$charge]['amount_refunded'] = $used; $this->charges[$charge]['refunded'] = $used === $this->charges[$charge]['amount'];
	}
}
