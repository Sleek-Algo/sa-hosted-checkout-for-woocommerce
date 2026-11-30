<?php
/** Administrator-only setup health endpoints. */
namespace SAHCFWC\RestApi;

require_once dirname( __DIR__ ) . '/classes/class-sahcfwc-setup-health.php';

final class SAHCFWC_Setup_Health {
	private static $instance;

	public static function get_instance() {
		if ( ! self::$instance ) { self::$instance = new self(); }
		return self::$instance;
	}

	private function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes() {
		register_rest_route( 'sahcfwc/v1', '/setup-health', array(
			'methods' => 'GET', 'callback' => array( $this, 'get_report' ), 'permission_callback' => array( $this, 'permissions' ),
		) );
		register_rest_route( 'sahcfwc/v1', '/setup-health/check', array(
			'methods' => 'POST', 'callback' => array( $this, 'check_connection' ), 'permission_callback' => array( $this, 'permissions' ),
		) );
	}

	public function permissions( \WP_REST_Request $request ) {
		return current_user_can( 'manage_options' ) && (bool) wp_verify_nonce( $request->get_header( 'X-WP-Nonce' ), 'wp_rest' );
	}

	private function response( $data ) {
		$response = new \WP_REST_Response( $data, 200 );
		$response->header( 'Cache-Control', 'no-store, private, max-age=0' );
		$response->header( 'Pragma', 'no-cache' );
		return $response;
	}

	public function get_report() {
		return $this->response( \SAHCFWC\Classes\SAHCFWC_Setup_Health::report() );
	}

	public function check_connection() {
		return $this->response( \SAHCFWC\Classes\SAHCFWC_Setup_Health::check_connection() );
	}
}
