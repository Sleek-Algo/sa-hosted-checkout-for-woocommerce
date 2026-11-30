<?php
/** Standalone coupon-hold checks; no WordPress, database or provider connection. */
use SAHCFWC\Classes\SAHCFWC_Managed_Payments_Coupons as Coupons;
class WP_Error { public $code; public function __construct( $code, $message = '', $data = array() ) { $this->code = $code; } }
function is_wp_error( $v ) { return $v instanceof WP_Error; }
function __( $v, $domain = '' ) { return $v; }
function is_email( $v ) { return filter_var( $v, FILTER_VALIDATE_EMAIL ); }
function metadata_exists( $type, $id, $key ) { return array_key_exists( $key, $GLOBALS['posts'][$id] ?? array() ); }
function get_post_meta( $id, $key, $single = true ) { return $GLOBALS['posts'][$id][$key] ?? ''; }
function get_userdata( $id ) { return (object) array( 'user_email' => 'member@example.test' ); }
function add_filter( $tag, $callback, $priority = 10 ) { $GLOBALS['filters'][$tag][$priority][] = $callback; }
function remove_filter( $tag, $callback, $priority = 10 ) { foreach ( $GLOBALS['filters'][$tag][$priority] as $i => $c ) { if ( $c === $callback ) { unset( $GLOBALS['filters'][$tag][$priority][$i] ); } } }
function apply_filters( $tag, $v ) { $fs = $GLOBALS['filters'][$tag] ?? array(); ksort( $fs ); foreach ( $fs as $callbacks ) { foreach ( $callbacks as $callback ) { $v = $callback( $v ); } } return $v; }
function wc_get_container() { return new Coupon_Container(); }
class Coupon_Container { public function get( $class ) { return $this; } public function find_user_ids_by_billing_email_for_coupons_usage_lookup( $emails ) { return array(); } }
class WC_Data_Store { public static function load( $type ) { $GLOBALS['legacy_lookups']++; return new self(); } public function get_user_ids_for_billing_email( $emails ) { return array(); } }
class WC_Coupon {
	public $row; public function __construct( $code ) { $this->row = $GLOBALS['catalog'][$code] ?? array( 'id' => 0, 'global' => 0, 'users' => 0 ); }
	public function get_id() { return $this->row['id']; } public function get_data_store() { return new Coupon_Store(); }
	public function get_usage_limit() { return $this->row['global']; } public function get_usage_limit_per_user() { return $this->row['users']; }
}
class Coupon_Store {
	public function check_and_hold_coupon( $c ) { return $this->hold( $c, 'global', array(), '' ); }
	public function check_and_hold_coupon_for_user( $c, $aliases, $alias ) { return $this->hold( $c, 'users', $aliases, $alias ); }
	private function hold( $c, $scope, $aliases, $alias ) {
		$prefix = 'global' === $scope ? '_coupon_held_' : '_maybe_used_by_'; $used = 0;
		foreach ( $GLOBALS['posts'][$c->get_id()] ?? array() as $key => $value ) {
			if ( preg_match( '/^' . $prefix . '([0-9]+)_/', $key, $m ) && $m[1] > time() && ( 'global' === $scope || in_array( $value, $aliases ) ) ) { $used++; }
		}
		$limit = 'global' === $scope ? $c->get_usage_limit() : $c->get_usage_limit_per_user(); if ( $used >= $limit ) { return 0; }
		$expires = time() + apply_filters( 'woocommerce_coupon_hold_minutes', 1 ) * 60;
		$token = $prefix . $expires . '_' . str_pad( (string) ++$GLOBALS['counter'], 6, 'a', STR_PAD_LEFT );
		$GLOBALS['posts'][$c->get_id()][$token] = $alias;
		return $token;
	}
}
class Order_Store {
	public function get_recorded_coupon_usage_counts( $o ) { return $o->recorded; }
	public function get_coupon_held_keys( $o ) { return $o->get_meta( '_coupon_held_keys' ); }
	public function get_coupon_held_keys_for_users( $o ) { return $o->get_meta( '_coupon_held_keys_for_users' ); }
	public function set_coupon_held_keys( $o, $global, $users ) { if ( $global ) { $o->meta['_coupon_held_keys'] = $global; } if ( $users ) { $o->meta['_coupon_held_keys_for_users'] = $users; } }
	public function release_held_coupons( $o, $save = true ) {
		$o->releases++; foreach ( array( '_coupon_held_keys', '_coupon_held_keys_for_users' ) as $key ) { foreach ( (array) ( $o->meta[$key] ?? array() ) as $id => $token ) { unset( $GLOBALS['posts'][$id][$token] ); } unset( $o->meta[$key] ); }
	}
}
class WC_Order {
	public $meta = array(), $codes = array(), $email = '', $customer = 0, $paid = false, $recorded = false, $releases = 0;
	public function get_meta( $key, $single = true ) { return $this->meta[$key] ?? ''; }
	public function update_meta_data( $key, $v ) { $this->meta[$key] = $v; } public function delete_meta_data( $key ) { unset( $this->meta[$key] ); }
	public function get_coupon_codes() { return $this->codes; } public function get_customer_id() { return $this->customer; } public function get_billing_email( $context = 'view' ) { return $this->email; }
	public function is_paid() { return $this->paid; } public function get_data_store() { return new Order_Store(); } public function save_meta_data() {}
}
require_once dirname( __DIR__ ) . '/includes/classes/class-sahcfwc-managed-payments-coupons.php';
$checks = 0;
function check( $ok, $message ) { global $checks; $checks++; if ( ! $ok ) { throw new RuntimeException( $message ); } }
function rejects( $callback, $message ) { $failed = false; try { $callback(); } catch ( Throwable $e ) { $failed = true; } check( $failed, $message ); }
function fixture( $global = 1, $users = 0 ) {
	$GLOBALS['posts'] = array(); $GLOBALS['filters'] = array(); $GLOBALS['counter'] = 0;
	$GLOBALS['legacy_lookups'] = 0;
	$GLOBALS['catalog'] = array( 'SAVE' => array( 'id' => 15, 'global' => $global, 'users' => $users ) );
	$o = new WC_Order(); $o->codes = array( 'SAVE' ); return $o;
}
$o = fixture(); $expires = time() + 3600; Coupons::reserve( $o, $expires ); $saved = $o->get_meta( Coupons::META );
check( true === Coupons::validate( $o ), 'Valid global reservation rejected.' );
check( 1 === $o->releases && 1 === count( $saved['global'] ) && ! $saved['users'], 'Wrong core hold ownership.' );
check( apply_filters( 'woocommerce_coupon_hold_minutes', 1 ) === 1, 'Scoped filter leaked.' );
preg_match( '/_held_([0-9]+)_/', reset( $saved['global'] ), $m ); check( (int) $m[1] > $expires + 300, 'Hold shorter than Session.' );
$other = new WC_Order(); $other->codes = array( 'SAVE' ); rejects( function () use ( $other, $expires ) { Coupons::reserve( $other, $expires ); }, 'Competing order exceeded global limit.' );
check( true === Coupons::validate( $o ), 'Competing failure removed first order hold.' );
unset( $GLOBALS['posts'][15][reset( $saved['global'] )] ); check( is_wp_error( Coupons::validate( $o ) ), 'Missing token accepted.' );
$o = fixture( 0, 1 ); rejects( function () use ( $o, $expires ) { Coupons::reserve( $o, $expires ); }, 'Anonymous per-user coupon accepted.' );
check( 0 === $o->releases, 'Anonymous failure changed holds.' );
$o->email = 'BUYER@example.test'; Coupons::reserve( $o, $expires ); check( true === Coupons::validate( $o ), 'Known guest rejected.' );
check( 1 === $GLOBALS['legacy_lookups'], 'WooCommerce8.6 alias fallback not used.' );
check( hash( 'sha256', 'buyer@example.test' ) === $o->get_meta( Coupons::META )['identity_hash'], 'Identity not normalized.' );
$other = new WC_Order(); $other->codes = array( 'SAVE' ); $other->email = 'buyer@example.test'; rejects( function () use ( $other, $expires ) { Coupons::reserve( $other, $expires ); }, 'Per-user limit exceeded.' );
$o->email = 'another@example.test'; check( is_wp_error( Coupons::validate( $o ) ), 'Changed coupon identity accepted.' );
$o = fixture( 1, 1 ); $o->customer = 91; Coupons::reserve( $o, $expires ); check( true === Coupons::validate( $o ), 'Registered customer with no billing email rejected.' );
$o->email = 'fromstripe@example.test'; check( true === Coupons::validate( $o ), 'Later receipt email changed account identity.' );
$saved = $o->get_meta( Coupons::META ); $GLOBALS['posts'][15][reset( $saved['users'] )] = 'another'; check( is_wp_error( Coupons::validate( $o ) ), 'Tampered held identity accepted.' );
$o = fixture( 0, 0 ); Coupons::reserve( $o, $expires ); check( true === Coupons::validate( $o ) && array() === $o->get_meta( Coupons::META )['global'], 'Unlimited coupon rejected.' );
$o->meta[Coupons::META]['global'] = 'bad'; check( is_wp_error( Coupons::validate( $o ) ), 'Malformed registry accepted.' );
$o = fixture(); $o->codes = array(); Coupons::reserve( $o, $expires ); check( true === Coupons::validate( $o ), 'No-coupon order rejected.' );
foreach ( array( 'sahcfwc_stripe_checkout_session_id', 'sahcfwc_checkout_payload_hash', 'sahcfwc_mp_request_started_at', 'sahcfwc_managed_payments_contract' ) as $key ) {
	$o = fixture(); $o->meta[$key] = 'existing'; rejects( function () use ( $o, $expires ) { Coupons::reserve( $o, $expires ); }, 'Existing provider attempt recreated holds.' ); check( 0 === $o->releases, 'Existing provider attempt released holds.' );
}
$o = fixture(); Coupons::reserve( $o, $expires ); $saved = $o->get_meta( Coupons::META ); $old = reset( $saved['global'] ); $expired = '_coupon_held_' . ( time() - 1 ) . '_abcdef';
$GLOBALS['posts'][15][$expired] = ''; $o->meta[Coupons::META]['global'][15] = $expired; $o->meta['_coupon_held_keys'][15] = $expired;
check( is_wp_error( Coupons::validate( $o ) ), 'Expired token accepted.' );
$o->recorded = true; check( true === Coupons::validate( $o ), 'Converted usage still required expired hold.' );
$o->recorded = false; $o->paid = true; check( true === Coupons::validate( $o ), 'Paid replay required a hold.' );
$o = fixture( 1, 1 ); $o->email = 'buyer@example.test'; $GLOBALS['posts'][15]['_maybe_used_by_' . ( time() + 10000 ) . '_abcdef'] = 'buyer@example.test';
rejects( function () use ( $o, $expires ) { Coupons::reserve( $o, $expires ); }, 'Partial acquisition unexpectedly passed.' );
check( 1 === count( $GLOBALS['posts'][15] ) && '' === $o->get_meta( Coupons::META ), 'Partial failure orphaned acquired token.' );
check( apply_filters( 'woocommerce_coupon_hold_minutes', 1 ) === 1, 'Filter leaked on exception.' );
class_alias( 'Coupon_Container', 'Automattic\\WooCommerce\\Internal\\Customers\\SearchService' );
$o = fixture( 0, 1 ); $o->email = 'buyer@example.test'; Coupons::reserve( $o, $expires );
check( true === Coupons::validate( $o ) && 0 === $GLOBALS['legacy_lookups'], 'Modern Woo alias service not used.' );
echo json_encode( array( 'assertions' => $checks, 'result' => 'passed', 'scope' => 'mocked-no-provider-no-database' ), JSON_PRETTY_PRINT ) . PHP_EOL;
