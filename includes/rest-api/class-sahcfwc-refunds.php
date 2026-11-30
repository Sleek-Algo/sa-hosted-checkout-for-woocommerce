<?php
/** Privileged, order-bound refund administration endpoints. */
namespace SAHCFWC\RestApi;

if ( ! class_exists( '\SAHCFWC\Classes\SAHCFWC_Refunds' ) ) {
	require_once dirname( __DIR__ ) . '/classes/class-sahcfwc-refunds.php';
}

final class SAHCFWC_Refunds {
	private static $instance;
	public static function get_instance() {
		if ( ! self::$instance ) { self::$instance = new self(); }
		return self::$instance;
	}
	private function __construct() { add_action( 'rest_api_init', array( $this, 'register_routes' ) ); }

	public function register_routes() {
		$route = '/orders/(?P<id>\d+)/refunds';
		register_rest_route( 'sahcfwc/v1', $route, array(
			array( 'methods' => 'GET', 'callback' => array( $this, 'view' ), 'permission_callback' => array( $this, 'permissions' ) ),
			array( 'methods' => 'POST', 'callback' => array( $this, 'request' ), 'permission_callback' => array( $this, 'permissions' ) ),
		) );
		register_rest_route( 'sahcfwc/v1', $route . '/reconcile', array( 'methods' => 'POST', 'callback' => array( $this, 'reconcile' ), 'permission_callback' => array( $this, 'permissions' ) ) );
	}

	public function permissions( \WP_REST_Request $request ) {
		$id = $this->order_id( $request );
		if ( ! $id || ! current_user_can( 'manage_woocommerce' ) || ! current_user_can( 'edit_shop_order', $id )
			|| ! wp_verify_nonce( $request->get_header( 'X-WP-Nonce' ), 'wp_rest' ) ) { return false; }
		$order = wc_get_order( $id );
		return $order instanceof \WC_Order && 'shop_order' === $order->get_type()
			&& 'sahcfwc_stripe_checkout' === $order->get_payment_method() && ! $order->has_status( array( 'trash', 'auto-draft' ) );
	}

	private function order_id( \WP_REST_Request $request ) {
		$params = $request->get_url_params();
		return isset( $params['id'] ) ? absint( $params['id'] ) : 0;
	}

	private function response( $data, $status = 200 ) {
		$response = new \WP_REST_Response( $data, $status );
		$response->header( 'Cache-Control', 'no-store, private, max-age=0' );
		$response->header( 'Pragma', 'no-cache' );
		return $response;
	}

	private function failure( $status, $not_started = false ) {
		$messages = array(
			400 => __( 'The refund request could not be accepted. Check the amount and note, then refresh Stripe status before trying again.', 'sa-hosted-checkout-for-woocommerce' ),
			404 => __( 'This payment is not available for Stripe refund management.', 'sa-hosted-checkout-for-woocommerce' ),
			409 => __( 'The refund cannot proceed in its current state. Refresh Stripe status and review the request history before trying again.', 'sa-hosted-checkout-for-woocommerce' ),
			429 => __( 'Please wait before checking this refund again.', 'sa-hosted-checkout-for-woocommerce' ),
			503 => __( 'The refund outcome could not be confirmed. Do not create another refund. Refresh Stripe status to reconcile the existing request.', 'sa-hosted-checkout-for-woocommerce' ),
		);
		if ( ! isset( $messages[ $status ] ) ) { $status = 503; }
		$data = array( 'status' => $status );
		if ( $not_started ) { $data['request_started'] = false; }
		return $this->response( array( 'code' => 'sahcfwc_refund_request_error', 'message' => $messages[ $status ], 'data' => $data ), $status );
	}

	private function invoke( $method, $args ) {
		try {
			$result = call_user_func_array( array( '\SAHCFWC\Classes\SAHCFWC_Refunds', $method ), $args );
			if ( is_wp_error( $result ) ) {
				$data = $result->get_error_data();
				$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 503;
				return $this->failure( $status, is_array( $data ) && isset( $data['request_started'] ) && false === $data['request_started'] );
			}
			return $this->response( $result );
		} catch ( \Throwable $e ) {
			// The API might have accepted a refund before this failure. Never expose raw exceptions or imply a safe new attempt.
			return $this->failure( 503 );
		}
	}

	public function view( \WP_REST_Request $request ) { return $this->invoke( 'view', array( $this->order_id( $request ) ) ); }
	public function reconcile( \WP_REST_Request $request ) { return $this->invoke( 'reconcile', array( $this->order_id( $request ) ) ); }

	public function request( \WP_REST_Request $request ) {
		$body = $request->get_json_params();
		if ( ! is_array( $body ) || array_diff( array_keys( $body ), array( 'request_id', 'amount', 'note' ) )
			|| ! isset( $body['request_id'], $body['amount'] ) || ! is_string( $body['request_id'] ) || ! is_string( $body['amount'] )
			|| ! preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/iD', $body['request_id'] )
			|| ! preg_match( '/^(?:0|[1-9][0-9]{0,11})(?:\.[0-9]{1,3})?$/D', $body['amount'] )
			|| ! preg_match( '/[1-9]/', $body['amount'] )
			|| ( array_key_exists( 'note', $body ) && ! is_string( $body['note'] ) ) ) { return $this->failure( 400, true ); }
		$note = isset( $body['note'] ) ? $body['note'] : '';
		$length = function_exists( 'mb_strlen' ) ? mb_strlen( $note, 'UTF-8' ) : strlen( $note );
		if ( $length > 500 || sanitize_textarea_field( $note ) !== $note ) { return $this->failure( 400, true ); }
		return $this->invoke( 'request', array( $this->order_id( $request ), strtolower( $body['request_id'] ), $body['amount'], $note ) );
	}
}
