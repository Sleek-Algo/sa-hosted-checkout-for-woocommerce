<?php
/**
 * Read-only setup diagnostics. Never return credentials or Stripe/customer data.
 *
 * @package sa-hosted-checkout-for-woocommerce
 */
namespace SAHCFWC\Classes;

require_once __DIR__ . '/class-sahcfwc-checkout-experience.php';

final class SAHCFWC_Setup_Health {

	const CONNECTION_OPTION = 'sahcfwc_setup_connection_health';
	const WEBHOOK_OPTION    = 'sahcfwc_setup_webhook_health';
	const LOCK_OPTION       = 'sahcfwc_setup_health_check_lock';
	const RATE_OPTION       = 'sahcfwc_setup_health_last_check';
	const CACHE_SECONDS     = 600;
	const RATE_SECONDS      = 60;

	/** Diagnostics describe the saved storefront mode, not an administrator override. */
	private static function configuration() {
		$mode       = 'live-mode' === get_option( 'sahcfwc_stripe_integration_mode', 'test-mode' ) ? 'live' : 'test';
		$restricted = 'restricted' === get_option( 'sahcfwc_api_key_type', 'standard' );
		$option     = $restricted ? 'sahcfwc_restricted_' . $mode . '_key' : 'sahcfwc_stripe_' . $mode . '_secret_key';
		$key        = self::string_option( $option );
		$public     = self::string_option( 'sahcfwc_stripe_' . $mode . '_public_key' );
		$webhook    = self::string_option( 'sahcfwc_stripe_webhook_key' );
		$country    = explode( ':', self::string_option( 'woocommerce_default_country' ) )[0];
		return array(
			'mode' => $mode,
			'key' => $key,
			'public' => $public,
			'webhook' => $webhook,
			'restricted' => $restricted,
			'country' => $country,
			'valid_key' => 1 === preg_match( '/^' . ( $restricted ? 'rk_' : 'sk_' ) . $mode . '_[A-Za-z0-9]{8,}$/D', $key ),
			'fingerprint' => hash( 'sha256', implode( '|', array( $mode, $key, $public, $webhook, $country, home_url( '/' ) ) ) ),
		);
	}

	private static function string_option( $name ) {
		$value = get_option( $name, '' );
		return is_string( $value ) ? trim( $value ) : '';
	}

	private static function check( $id, $label, $status, $message ) {
		return array( 'id' => $id, 'label' => $label, 'status' => $status, 'message' => $message );
	}

	/** The optional WooCommerce form gateway has its own saved switch. */
	private static function gateway_check( $checkout_enabled ) {
		$settings = get_option( 'woocommerce_sahcfwc_stripe_checkout_settings', array() );
		$enabled = is_array( $settings ) && isset( $settings['enabled'] ) && 'yes' === $settings['enabled'];
		$status = $enabled ? ( $checkout_enabled ? 'pass' : 'warning' ) : 'info';
		if ( ! $enabled ) {
			$message = __( 'The Stripe Checkout payment method on the WooCommerce checkout form is disabled. This separate setting does not disable direct-to-Stripe checkout from the cart.', 'sa-hosted-checkout-for-woocommerce' );
		} elseif ( ! $checkout_enabled ) {
			$message = __( 'The WooCommerce payment method is enabled, but the main Enable Stripe Checkout setting is off. The payment method will remain unavailable until the main setting is enabled in Stripe Settings.', 'sa-hosted-checkout-for-woocommerce' );
		} else {
			$message = __( 'The Stripe Checkout payment method is enabled for the WooCommerce checkout form. This saved setting does not verify payment readiness; review the other checks and complete a test order.', 'sa-hosted-checkout-for-woocommerce' );
		}
		$check = self::check( 'woocommerce_gateway', __( 'WooCommerce checkout payment method', 'sa-hosted-checkout-for-woocommerce' ), $status, $message );
		$check['action_url'] = wp_make_link_relative( admin_url( 'admin.php?page=wc-settings&tab=checkout&section=sahcfwc_stripe_checkout' ) );
		$check['action_label'] = __( 'Open WooCommerce payment settings', 'sa-hosted-checkout-for-woocommerce' );
		return $check;
	}

	/** Local checks only. Reading this screen must not make a Stripe request. */
	public static function report( $connection_override = '' ) {
		$config = self::configuration();
		$mode = SAHCFWC_Checkout_Experience::mode();
		$embedded = 'hosted' !== $mode;
		$checks = array();
		$checks[] = self::check( 'api_key', __( 'Stripe API key', 'sa-hosted-checkout-for-woocommerce' ), $config['valid_key'] ? 'pass' : 'error',
			$config['valid_key'] ? __( 'The key format matches the saved payment mode. Use Check Stripe connection to verify access.', 'sa-hosted-checkout-for-woocommerce' ) : __( 'Enter a valid secret or restricted API key for the saved payment mode in Stripe Settings.', 'sa-hosted-checkout-for-woocommerce' ) );
		$public_valid = '' !== SAHCFWC_Checkout_Experience::validate_public_key( $config['public'], $config['mode'] );
		$checks[] = self::check( 'publishable_key', __( 'Publishable key', 'sa-hosted-checkout-for-woocommerce' ), $public_valid ? 'pass' : ( $embedded ? 'error' : 'info' ),
			$public_valid ? __( 'The publishable key format matches the payment mode. Confirm both keys belong to the same Stripe account; this format check cannot verify that.', 'sa-hosted-checkout-for-woocommerce' ) : ( $embedded ? __( 'Embedded Checkout requires a publishable key from the same Stripe account and mode as the API key.', 'sa-hosted-checkout-for-woocommerce' ) : __( 'Hosted Checkout does not require a publishable key. Add one before enabling an Embedded experience.', 'sa-hosted-checkout-for-woocommerce' ) ) );
		$checks[] = self::connection_check( $config, $connection_override );
		$enabled = 'yes' === get_option( 'sahcfwc_stripe_checkout_status', 'no' );
		$checks[] = self::check( 'checkout_enabled', __( 'Checkout enabled', 'sa-hosted-checkout-for-woocommerce' ), $enabled ? 'pass' : 'warning',
			$enabled ? __( 'Stripe Checkout is enabled. Complete a sandbox order before accepting live payments.', 'sa-hosted-checkout-for-woocommerce' ) : __( 'Checkout is disabled. Complete setup, then enable it in Stripe Settings when you are ready to test.', 'sa-hosted-checkout-for-woocommerce' ) );
		$checks[] = self::gateway_check( $enabled );
		$url = home_url( '/' );
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$local = ! $host || 'localhost' === $host || false === strpos( $host, '.' ) || preg_match( '/\.(localhost|local|test|internal)$/D', $host )
			|| ( filter_var( trim( $host, '[]' ), FILTER_VALIDATE_IP ) && ! filter_var( trim( $host, '[]' ), FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) );
		$https = 'https' === strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		$checks[] = self::check( 'https', __( 'HTTPS and webhook reachability', 'sa-hosted-checkout-for-woocommerce' ), $local ? 'warning' : ( $https ? 'pass' : 'error' ),
			$local ? __( 'This appears to be a local or private site. Use Stripe CLI forwarding or a secure public test tunnel for webhook delivery. Live stores require public HTTPS.', 'sa-hosted-checkout-for-woocommerce' ) : ( $https ? __( 'The configured store URL uses HTTPS. Public reachability and firewall access still require a real Stripe delivery test.', 'sa-hosted-checkout-for-woocommerce' ) : __( 'Configure public HTTPS before accepting live payments or using a public Stripe webhook destination.', 'sa-hosted-checkout-for-woocommerce' ) ) );
		$page = ! $embedded || SAHCFWC_Checkout_Experience::page_id();
		$checks[] = self::check( 'payment_page', __( 'Embedded payment page', 'sa-hosted-checkout-for-woocommerce' ), $embedded ? ( $page ? 'pass' : 'error' ) : 'info',
			! $embedded ? __( 'A store payment page is not required for Hosted Checkout.', 'sa-hosted-checkout-for-woocommerce' ) : ( $page ? __( 'A valid published payment page is available. Exclude this page and its query-string URLs from page caching.', 'sa-hosted-checkout-for-woocommerce' ) : __( 'Save Stripe Settings to create the automatic payment page, or select a published page containing [sahcfwc_checkout]. Do not select Cart, Checkout or My Account.', 'sa-hosted-checkout-for-woocommerce' ) ) );
		$secret_valid = 1 === preg_match( '/^whsec_[A-Za-z0-9]{8,}$/D', $config['webhook'] );
		$checks[] = self::check( 'webhook_secret', __( 'Webhook signing secret', 'sa-hosted-checkout-for-woocommerce' ), $secret_valid ? 'pass' : 'warning',
			$secret_valid ? __( 'A signing secret is saved. Successful signature verification is checked separately below.', 'sa-hosted-checkout-for-woocommerce' ) : __( 'Configure a snapshot webhook destination for the selected mode and save its signing secret. Subscribe to checkout.session.completed, checkout.session.async_payment_succeeded and checkout.session.async_payment_failed.', 'sa-hosted-checkout-for-woocommerce' ) );
		$receipt = get_option( self::WEBHOOK_OPTION, array() );
		$verified = is_array( $receipt ) && isset( $receipt['fingerprint'], $receipt['received_at'] ) && is_string( $receipt['fingerprint'] )
			&& hash_equals( $config['fingerprint'], $receipt['fingerprint'] ) && is_int( $receipt['received_at'] ) && $receipt['received_at'] > 0 && $receipt['received_at'] <= time();
		$recent = $verified && time() - $receipt['received_at'] <= 30 * DAY_IN_SECONDS;
		$delivery_guidance = 'live' === $config['mode']
			? __( 'No signature-verified Checkout event has been recorded for these live settings yet. Check the live destination in Stripe and redeliver an existing matching live Checkout event if available, then refresh. Sandbox events do not verify live delivery. Saving a secret alone does not verify delivery.', 'sa-hosted-checkout-for-woocommerce' )
			: __( 'No signature-verified Checkout event has been recorded for these test settings yet. Send a Stripe test event or complete a sandbox checkout, then refresh. Saving a secret alone does not verify delivery.', 'sa-hosted-checkout-for-woocommerce' );
		$checks[] = self::check( 'webhook_delivery', __( 'Verified webhook delivery', 'sa-hosted-checkout-for-woocommerce' ), $recent ? 'pass' : 'warning',
			$verified ? sprintf(
				/* translators: %s: UTC date and time of the last signature-verified Checkout event. */
				__( 'Last signature-verified Checkout event received: %s UTC. This proves delivery only, not that an order was paid. Older activity does not establish current endpoint health.', 'sa-hosted-checkout-for-woocommerce' ), gmdate( 'Y-m-d H:i:s', $receipt['received_at'] ) ) : $delivery_guidance );
		$checks[] = self::check( 'wallet_setup', __( 'Apple Pay, Google Pay and wallet setup', 'sa-hosted-checkout-for-woocommerce' ), 'info',
			$embedded ? __( 'Verify this website domain is registered for payment methods in Stripe for the selected mode. Wallet availability also depends on Stripe eligibility, HTTPS, browser and device. Domain registration is not checked automatically.', 'sa-hosted-checkout-for-woocommerce' ) : __( 'Stripe controls wallet availability on Hosted Checkout. Verify eligible methods in Stripe and test on a supported browser and device. Wallet availability is not verified by this checklist.', 'sa-hosted-checkout-for-woocommerce' ) );
		$statuses = array_column( $checks, 'status' );
		$report = array(
			'generated_at' => gmdate( 'c' ), 'mode' => $config['mode'], 'checkout_mode' => $mode,
			'summary' => in_array( 'error', $statuses, true ) ? 'incomplete' : ( in_array( 'warning', $statuses, true ) ? 'attention' : 'ready' ),
			'checks' => $checks,
		);
		$report['support_report'] = self::support_report( $report );
		return $report;
	}

	private static function connection_check( $config, $override ) {
		$code = 'unchecked';
		$checked_at = null;
		$saved = get_option( self::CONNECTION_OPTION, array() );
		if ( is_array( $saved ) && isset( $saved['fingerprint'], $saved['checked_at'], $saved['result'] ) && is_string( $saved['fingerprint'] )
			&& hash_equals( $config['fingerprint'], $saved['fingerprint'] ) && is_int( $saved['checked_at'] ) && $saved['checked_at'] <= time() && time() - $saved['checked_at'] <= self::CACHE_SECONDS ) {
			$code = is_string( $saved['result'] ) ? $saved['result'] : 'unchecked';
			$checked_at = $saved['checked_at'];
		}
		// A throttled retry must never hide an existing failed (or successful) check.
		$waiting = 'wait' === $override;
		if ( $override && ( ! $waiting || 'unchecked' === $code ) ) { $code = $override; $checked_at = null; }
		$messages = array(
			'unchecked' => array( 'warning', __( 'Stripe access has not been checked recently for these settings. Check Stripe connection makes one read-only account request; it does not create a payment.', 'sa-hosted-checkout-for-woocommerce' ) ),
			'connected' => array( 'pass', __( 'Stripe accepted the API key and account country matches the store. This account read does not verify every restricted-key permission or a successful payment.', 'sa-hosted-checkout-for-woocommerce' ) ),
			'country_mismatch' => array( 'warning', __( 'Stripe accepted the key, but the Stripe account country differs from the WooCommerce store country. This difference does not disable checkout. Review the store location and Stripe account settings, and complete a test payment to verify your configuration.', 'sa-hosted-checkout-for-woocommerce' ) ),
			'charges_disabled' => array( 'warning', 'test' === $config['mode']
				? __( 'Stripe accepted the sandbox key, but this account reports charges disabled. This account check does not determine whether sandbox payments work; complete a test checkout to verify them. Review account requirements in Stripe before accepting live payments.', 'sa-hosted-checkout-for-woocommerce' )
				: __( 'Stripe accepted the key, but this account reports charges disabled. Review account requirements in Stripe before accepting live payments.', 'sa-hosted-checkout-for-woocommerce' ) ),
			'country_unknown' => array( 'warning', __( 'Stripe accepted the request, but the account country could not be compared with the store. Review Stripe and WooCommerce country settings.', 'sa-hosted-checkout-for-woocommerce' ) ),
			'permission' => array( 'warning', __( 'Stripe did not permit this account-read check. Review restricted-key permissions in Stripe; this result alone does not prove payment requests will fail.', 'sa-hosted-checkout-for-woocommerce' ) ),
			'authentication' => array( 'error', __( 'Stripe rejected the API key. Check the selected mode, key type and saved key in Stripe Settings.', 'sa-hosted-checkout-for-woocommerce' ) ),
			'unavailable' => array( 'warning', __( 'Stripe could not be reached or returned an unexpected response. Check outbound HTTPS access and try again later. No payment was created.', 'sa-hosted-checkout-for-woocommerce' ) ),
			'wait' => array( 'warning', __( 'A connection check was started recently. Wait one minute before trying again.', 'sa-hosted-checkout-for-woocommerce' ) ),
			'invalid_key' => array( 'error', __( 'Correct the API key and payment mode before checking the connection. No request was sent.', 'sa-hosted-checkout-for-woocommerce' ) ),
		);
		if ( ! isset( $messages[ $code ] ) ) { $code = 'unchecked'; $checked_at = null; }
		$message = $messages[ $code ][1];
		if ( $checked_at ) {
			/* translators: %s: UTC date and time of the last Stripe connection check. */
			$message .= ' ' . sprintf( __( 'Last checked: %s UTC. Connection results expire after ten minutes.', 'sa-hosted-checkout-for-woocommerce' ), gmdate( 'Y-m-d H:i:s', $checked_at ) );
		}
		if ( $waiting && 'wait' !== $code ) { $message .= ' ' . $messages['wait'][1]; }
		$check = self::check( 'connection', __( 'Stripe connection', 'sa-hosted-checkout-for-woocommerce' ), $messages[ $code ][0], $message );
		$check['code'] = $code;
		return $check;
	}

	/** Explicit administrator action only; cached results never contain raw account data. */
	public static function check_connection() {
		$config = self::configuration();
		if ( ! $config['valid_key'] ) { return self::report( 'invalid_key' ); }
		$now = time();
		$last = (int) get_option( self::RATE_OPTION, 0 );
		if ( $last > $now - self::RATE_SECONDS ) { return self::report( 'wait' ); }
		$locked_at = (int) get_option( self::LOCK_OPTION, 0 );
		if ( $locked_at && $locked_at < $now - 30 ) { delete_option( self::LOCK_OPTION ); }
		if ( ! add_option( self::LOCK_OPTION, $now, '', false ) ) { return self::report( 'wait' ); }
		try {
			// Recheck after the atomic lock to prevent concurrent administrators bypassing the limit.
			if ( (int) get_option( self::RATE_OPTION, 0 ) > $now - self::RATE_SECONDS ) { return self::report( 'wait' ); }
			update_option( self::RATE_OPTION, $now, false );
			$result = self::read_account( $config );
			// A simultaneous settings save must not label new credentials as checked.
			if ( hash_equals( $config['fingerprint'], self::configuration()['fingerprint'] ) ) {
				update_option( self::CONNECTION_OPTION, array( 'fingerprint' => $config['fingerprint'], 'checked_at' => time(), 'result' => $result ), false );
			}
		} finally {
			if ( $now === (int) get_option( self::LOCK_OPTION, 0 ) ) { delete_option( self::LOCK_OPTION ); }
		}
		return self::report();
	}

	private static function read_account( $config ) {
		$http = null;
		$timeouts = null;
		try {
			$http = \SAHCFWC\Libraries\Stripe\ApiRequestor::httpClient();
			if ( $http instanceof \SAHCFWC\Libraries\Stripe\HttpClient\CurlClient ) {
				$timeouts = array( $http->getTimeout(), $http->getConnectTimeout() );
				$http->setTimeout( 8 );
				$http->setConnectTimeout( 3 );
			}
			$client = new \SAHCFWC\Libraries\Stripe\StripeClient( array( 'api_key' => $config['key'], 'stripe_version' => \SAHCFWC\Libraries\Stripe\Util\ApiVersion::CURRENT, 'max_network_retries' => 0 ) );
			$account = $client->accounts->retrieve();
			if ( ! isset( $account->object ) || 'account' !== $account->object ) { return 'unavailable'; }
			if ( empty( $account->country ) || ! $config['country'] ) { return 'country_unknown'; }
			if ( strtoupper( (string) $account->country ) !== strtoupper( $config['country'] ) ) { return 'country_mismatch'; }
			if ( isset( $account->charges_enabled ) && false === $account->charges_enabled ) { return 'charges_disabled'; }
			return 'connected';
		} catch ( \SAHCFWC\Libraries\Stripe\Exception\PermissionException $e ) {
			return 'permission';
		} catch ( \SAHCFWC\Libraries\Stripe\Exception\AuthenticationException $e ) {
			return 'authentication';
		} catch ( \Throwable $e ) {
			return 'unavailable';
		} finally {
			if ( $timeouts ) { $http->setTimeout( $timeouts[0] ); $http->setConnectTimeout( $timeouts[1] ); }
		}
	}

	/** Called only after the webhook listener verifies a signature and a supported object. */
	public static function record_verified_webhook( $type, $livemode, $verified_secret ) {
		if ( ! is_bool( $livemode ) || ! in_array( $type, array( 'checkout.session.completed', 'checkout.session.async_payment_succeeded', 'checkout.session.async_payment_failed' ), true ) ) { return; }
		$config = self::configuration();
		if ( ( 'live' === $config['mode'] ) !== $livemode || ! $config['webhook'] || ! is_string( $verified_secret ) || ! hash_equals( $config['webhook'], $verified_secret ) ) { return; }
		update_option( self::WEBHOOK_OPTION, array( 'fingerprint' => $config['fingerprint'], 'received_at' => time() ), false );
	}

	/** Whitelist only: no hostname, paths, account/order IDs, customer data or raw exceptions. */
	private static function support_report( $report ) {
		global $wp_version;
		$version = function ( $value ) { return is_string( $value ) && preg_match( '/^[0-9A-Za-z.+_-]{1,40}$/D', $value ) ? $value : 'unknown'; };
		$lines = array(
			'SA Integration for Stripe Checkout and WooCommerce setup report',
			'Generated (UTC): ' . $report['generated_at'],
			'Plugin: ' . $version( defined( 'SAHCFWC_VERSION' ) ? SAHCFWC_VERSION : '' ),
			'WordPress: ' . $version( $wp_version ),
			'WooCommerce: ' . $version( defined( 'WC_VERSION' ) ? WC_VERSION : '' ),
			'PHP: ' . $version( PHP_VERSION ),
			'Payment mode: ' . $report['mode'],
			'Checkout experience: ' . $report['checkout_mode'],
			'Summary: ' . $report['summary'],
			'No keys, site URLs, Stripe identifiers or customer/order details are included.',
			'This checklist is not proof of a successful payment or a complete compatibility test.',
		);
		foreach ( $report['checks'] as $check ) { $lines[] = $check['id'] . ': ' . $check['status'] . ' | ' . $check['message']; }
		return implode( "\n", $lines );
	}
}
