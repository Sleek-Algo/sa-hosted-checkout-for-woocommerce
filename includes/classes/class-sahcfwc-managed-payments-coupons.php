<?php
/** Keep bounded coupon reservations alive for the complete Managed Payments Session. */
namespace SAHCFWC\Classes;

final class SAHCFWC_Managed_Payments_Coupons {
	const META = 'sahcfwc_mp_coupon_holds';

	/** Called under the order lock, only before the first outbound Session request. */
	public static function reserve( $order, $expires ) {
		if ( ! $order instanceof \WC_Order || ! is_int( $expires ) || $expires <= time() || $expires > time() + 86400 ) { throw self::error(); }
		foreach ( array( 'sahcfwc_stripe_checkout_session_id', 'sahcfwc_checkout_payload_hash', 'sahcfwc_mp_request_started_at', 'sahcfwc_managed_payments_contract' ) as $key ) {
			if ( '' !== $order->get_meta( $key, true ) ) { throw self::error(); }
		}
		$store = $order->get_data_store();
		$registry = array( 'version' => 1, 'global' => array(), 'users' => array(), 'identity_hash' => '' );
		if ( $order->is_paid() || $order->get_meta( 'sahcfwc_completed_session_id', true ) ) { throw self::error(); }
		if ( $store->get_recorded_coupon_usage_counts( $order ) ) {
			$order->update_meta_data( self::META, $registry ); $order->save_meta_data(); return;
		}
		$coupons = array(); $codes = $order->get_coupon_codes();
		if ( ! is_array( $codes ) || count( $codes ) > 100 ) { throw self::error(); }
		$user_alias = self::identity( $order ); $aliases = null;
		foreach ( $codes as $code ) {
			if ( ! is_string( $code ) || '' === trim( $code ) ) { throw self::error(); }
			$coupon = new \WC_Coupon( $code ); $id = $coupon->get_id();
			if ( $id < 1 || isset( $coupons[$id] ) || ! $coupon->get_data_store() ) { throw self::error(); }
			if ( $coupon->get_usage_limit_per_user() > 0 && '' === $user_alias ) {
				throw new \RuntimeException( __( 'This coupon requires a known customer. Please sign in before using it with Managed Payments.', 'sa-hosted-checkout-for-woocommerce' ) );
			}
			$coupons[$id] = $coupon;
		}
		// Core's order helper reads the live cart. Use its same atomic data-store
		// operations against the saved order instead; no cart substitution/mutation.
		$minimum = (int) ceil( ( $expires + 300 - time() ) / 60 ) + 1;
		$hold_filter = static function ( $minutes ) use ( $minimum ) { return max( $minimum, (int) $minutes ); };
		$store->release_held_coupons( $order, true );
		$order->delete_meta_data( self::META ); $order->save_meta_data();
		add_filter( 'woocommerce_coupon_hold_minutes', $hold_filter, PHP_INT_MAX );
		try {
			foreach ( $coupons as $id => $coupon ) {
				if ( $coupon->get_usage_limit() > 0 ) {
					$token = $coupon->get_data_store()->check_and_hold_coupon( $coupon );
					if ( is_string( $token ) ) { $registry['global'][$id] = $token; }
					if ( ! self::valid_token( $id, $token, 'global', $expires + 300 ) ) { throw self::error(); }
				}
				if ( $coupon->get_usage_limit_per_user() > 0 ) {
					if ( null === $aliases ) { $aliases = self::aliases( $order, $user_alias ); }
					$token = $coupon->get_data_store()->check_and_hold_coupon_for_user( $coupon, $aliases, $user_alias );
					if ( is_string( $token ) ) { $registry['users'][$id] = $token; }
					if ( ! self::valid_token( $id, $token, 'users', $expires + 300 ) ) { throw self::error(); }
					$registry['identity_hash'] = hash( 'sha256', $user_alias );
				}
			}
			$store->set_coupon_held_keys( $order, $registry['global'], $registry['users'] );
			$order->update_meta_data( self::META, $registry ); $order->save_meta_data();
			if ( is_wp_error( self::validate( $order ) ) ) { throw self::error(); }
		} catch ( \Throwable $e ) {
			// No provider request has happened. Release only this order's newly held
			// tokens, including a partial acquisition, and leave no success marker.
			$store->set_coupon_held_keys( $order, $registry['global'], $registry['users'] );
			$store->release_held_coupons( $order, true );
			$order->delete_meta_data( self::META ); $order->save_meta_data();
			throw self::error();
		} finally { remove_filter( 'woocommerce_coupon_hold_minutes', $hold_filter, PHP_INT_MAX ); }
	}

	/** Never recreate holds after a Session request might have reached Stripe. */
	public static function validate( $order ) {
		try {
			if ( ! $order instanceof \WC_Order ) { throw self::error(); }
			if ( $order->is_paid() || $order->get_meta( 'sahcfwc_completed_session_id', true ) ) { return true; }
			$saved = $order->get_meta( self::META, true ); $store = $order->get_data_store();
			if ( ! is_array( $saved ) || array_keys( $saved ) !== array( 'version', 'global', 'users', 'identity_hash' ) || 1 !== $saved['version']
				|| ! is_array( $saved['global'] ) || ! is_array( $saved['users'] ) || ! is_string( $saved['identity_hash'] )
				|| count( $saved['global'] ) > 100 || count( $saved['users'] ) > 100
				|| ( $saved['users'] ? ! preg_match( '/^[a-f0-9]{64}$/D', $saved['identity_hash'] ) : '' !== $saved['identity_hash'] ) ) { throw self::error(); }
			if ( $store->get_recorded_coupon_usage_counts( $order ) ) { return true; }
			foreach ( array( 'global' => 'get_coupon_held_keys', 'users' => 'get_coupon_held_keys_for_users' ) as $scope => $method ) {
				$current = $store->$method( $order ); $current = '' === $current || null === $current ? array() : $current;
				if ( ! is_array( $current ) || count( $current ) !== count( $saved[$scope] ) ) { throw self::error(); }
				foreach ( $saved[$scope] as $id => $token ) {
					if ( ! is_int( $id ) || $id < 1 || ! isset( $current[$id] ) || $current[$id] !== $token || ! self::valid_token( $id, $token, $scope, time() ) ) { throw self::error(); }
					if ( 'users' === $scope && ! hash_equals( $saved['identity_hash'], hash( 'sha256', (string) get_post_meta( $id, $token, true ) ) ) ) { throw self::error(); }
				}
			}
			if ( $saved['users'] && ! hash_equals( $saved['identity_hash'], hash( 'sha256', self::identity( $order ) ) ) ) { throw self::error(); }
			return true;
		} catch ( \Throwable $e ) {
			return new \WP_Error( 'sahcfwc_mp_coupon_review', __( 'The coupon reservation for this payment needs review. Please contact the store before retrying.', 'sa-hosted-checkout-for-woocommerce' ), array( 'status' => 503 ) );
		}
	}

	private static function identity( $order ) {
		$id = (int) $order->get_customer_id();
		if ( $id > 0 ) { return (string) $id; }
		$email = strtolower( (string) $order->get_billing_email( 'edit' ) );
		return is_email( $email ) ? $email : '';
	}
	private static function aliases( $order, $alias ) {
		$emails = array(); $email = strtolower( (string) $order->get_billing_email( 'edit' ) );
		if ( is_email( $email ) ) { $emails[] = $email; }
		if ( $order->get_customer_id() ) {
			$user = get_userdata( $order->get_customer_id() );
			if ( $user && is_email( $user->user_email ) ) { $emails[] = strtolower( $user->user_email ); }
		}
		$emails = array_unique( $emails ); $aliases = array( $alias );
		if ( $emails ) {
			$search_class = \Automattic\WooCommerce\Internal\Customers\SearchService::class;
			if ( class_exists( $search_class ) && method_exists( $search_class, 'find_user_ids_by_billing_email_for_coupons_usage_lookup' ) ) {
				$ids = wc_get_container()->get( $search_class )->find_user_ids_by_billing_email_for_coupons_usage_lookup( $emails );
			} else {
				// WooCommerce 8.6 uses this customer-store API for the same lookup.
				$ids = \WC_Data_Store::load( 'customer' )->get_user_ids_for_billing_email( $emails );
			}
			if ( ! is_array( $ids ) || count( $ids ) > 1000 ) { throw self::error(); }
			$aliases = array_merge( $aliases, $emails, $ids );
		}
		return array_values( array_unique( $aliases ) );
	}
	private static function valid_token( $id, $token, $scope, $after ) {
		$prefix = 'global' === $scope ? '_coupon_held_' : '_maybe_used_by_';
		return is_string( $token ) && preg_match( '/^' . $prefix . '([0-9]{10})_[A-Za-z0-9]{6}$/D', $token, $m )
			&& (int) $m[1] > $after && metadata_exists( 'post', $id, $token );
	}
	private static function error() { return new \RuntimeException( __( 'This coupon cannot be safely reserved for Managed Payments. Please review the coupon and try again.', 'sa-hosted-checkout-for-woocommerce' ) ); }
}
