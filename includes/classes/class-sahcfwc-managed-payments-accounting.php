<?php
/**
 * Read-only Managed Payments order accounting and document disclosures.
 *
 * Customer tax is not evidence of Stripe withholding or merchant tax liability.
 * This class neither changes WooCommerce reports nor claims a settlement balance.
 * Amount-only refunds deliberately do not allocate item/tax reversals.
 *
 * @package sa-hosted-checkout-for-woocommerce
 */
namespace SAHCFWC\Classes;

final class SAHCFWC_Managed_Payments_Accounting {

	private static $registered = false;

	public static function register_hooks() {
		if ( self::$registered ) { return; }
		self::$registered = true;
		add_action( 'add_meta_boxes', array( __CLASS__, 'add_meta_box' ), 21, 2 );
		add_action( 'woocommerce_order_details_after_order_table', array( __CLASS__, 'customer_notice' ), 20, 1 );
		add_action( 'woocommerce_email_after_order_table', array( __CLASS__, 'email_notice' ), 20, 4 );
		add_filter( 'woocommerce_order_is_editable', array( __CLASS__, 'order_is_editable' ), 20, 2 );
		add_filter( 'woocommerce_get_order_item_totals', array( __CLASS__, 'customer_totals' ), 20, 3 );
	}

	/**
	 * Stripe customer tax remains visible even when WooCommerce tax calculation is
	 * disabled. This is a display-only change for a verified Managed Payments order.
	 */
	public static function customer_totals( $rows, $order, $tax_display = '' ) {
		$ledger = self::ledger( $order );
		if ( ! $ledger || ! is_array( $rows ) || ! isset( $rows['order_total'] ) || ! is_array( $rows['order_total'] ) || $ledger['tax_minor'] <= 0 ) { return $rows; }
		$tax_display = $tax_display ? $tax_display : get_option( 'woocommerce_tax_display_cart', 'excl' );
		$inclusive = 'incl' === $tax_display; $refunded = (float) $order->get_total_refunded() > 0;
		$tax = self::price( $ledger['tax_minor'], $ledger['currency'] );
		$tax_keys = array( 'tax', 'sahcfwc_customer_tax' );
		foreach ( $order->get_tax_totals() as $code => $unused ) { $tax_keys[] = sanitize_title( $code ); }
		$result = array();
		foreach ( $rows as $key => $row ) {
			// WooCommerce 8.6 lacks the later row type marker, hence the known keys.
			if ( in_array( $key, $tax_keys, true ) || ( is_array( $row ) && 'tax' === ( $row['type'] ?? null ) ) ) { continue; }
			if ( 'order_total' === $key ) {
				if ( ! $inclusive ) {
					$result['sahcfwc_customer_tax'] = array( 'type' => 'tax',
						'label' => $refunded ? __( 'Original customer tax (before refunds):', 'sa-hosted-checkout-for-woocommerce' ) : __( 'Customer tax:', 'sa-hosted-checkout-for-woocommerce' ),
						'value' => $tax );
				} else {
					// Native excl formatting preserves refund strike-throughs without
					// adding its tax annotation; append exactly one verified disclosure.
					$row['value'] = $order->get_formatted_order_total( 'excl' );
					/* translators: %s: formatted customer tax amount. */
					$label = $refunded ? __( '(original customer tax before refunds: %s)', 'sa-hosted-checkout-for-woocommerce' ) : __( '(includes %s customer tax)', 'sa-hosted-checkout-for-woocommerce' );
					$row['value'] .= ' <small class="includes_tax sahcfwc-customer-tax">' . sprintf( esc_html( $label ), $tax ) . '</small>';
				}
			}
			$result[$key] = $row;
		}
		return $result;
	}

	/** Prevent the normal admin editor from recalculating a frozen provider contract. */
	public static function order_is_editable( $editable, $order ) {
		if ( $order instanceof \WC_Order && 'sahcfwc_stripe_checkout' === $order->get_payment_method()
			&& ( 'managed' === $order->get_meta( 'sahcfwc_payment_model', true )
				|| '' !== $order->get_meta( 'sahcfwc_managed_payments_contract', true ) ) ) { return false; }
		return $editable;
	}

	private static function managed( $order ) {
		return $order instanceof \WC_Order && 'shop_order' === $order->get_type()
			&& 'sahcfwc_stripe_checkout' === $order->get_payment_method()
			&& 'managed' === $order->get_meta( 'sahcfwc_payment_model', true );
	}

	private static function allowed( $order ) {
		return self::managed( $order ) && ! $order->has_status( array( 'trash', 'auto-draft' ) )
			&& current_user_can( 'manage_woocommerce' ) && current_user_can( 'edit_shop_order', $order->get_id() );
	}

	private static function order( $object ) {
		return $object instanceof \WC_Order ? $object : ( $object instanceof \WP_Post ? wc_get_order( $object->ID ) : false );
	}

	public static function add_meta_box( $screen, $object ) {
		$screens = array_filter( array( 'shop_order', function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : '' ) );
		if ( ! in_array( $screen, $screens, true ) || ! self::allowed( self::order( $object ) ) ) { return; }
		add_meta_box( 'sahcfwc-managed-payments-accounting', __( 'Managed Payments accounting', 'sa-hosted-checkout-for-woocommerce' ), array( __CLASS__, 'render' ), $screen, 'normal', 'default' );
	}

	/** Expose only a verified local customer ledger; never infer settlement fields. */
	public static function ledger( $order ) {
		if ( ! self::managed( $order ) || ! class_exists( __NAMESPACE__ . '\\SAHCFWC_Managed_Payments_Completion' ) ) { return false; }
		$ledger = $order->get_meta( 'sahcfwc_mp_final_ledger', true );
		if ( ! is_array( $ledger ) || 1 !== ( $ledger['version'] ?? null )
			|| ! is_string( $ledger['currency'] ?? null ) || ! preg_match( '/^[a-z]{3}$/D', $ledger['currency'] )
			|| $order->get_meta( 'sahcfwc_mp_finalized_session_id', true ) !== ( $ledger['session_id'] ?? null ) ) { return false; }
		foreach ( array( 'subtotal_minor', 'tax_minor', 'total_minor' ) as $key ) {
			if ( ! is_int( $ledger[$key] ?? null ) || $ledger[$key] < 0 ) { return false; }
		}
		try {
			if ( true !== SAHCFWC_Managed_Payments_Completion::validate_final_order( $order, $ledger ) ) { return false; }
		} catch ( \Throwable $error ) { return false; }
		return $ledger;
	}

	private static function price( $minor, $currency ) {
		$scale = SAHCFWC_Money::multiplier( $currency );
		$places = 1000 === $scale ? 3 : ( 100 === $scale ? 2 : 0 );
		$decimal = (string) intdiv( $minor, $scale ) . ( $places ? '.' . str_pad( (string) ( $minor % $scale ), $places, '0', STR_PAD_LEFT ) : '' );
		return wc_price( $decimal, array( 'currency' => strtoupper( $currency ), 'decimals' => $places ) );
	}

	public static function render( $object ) {
		$order = self::order( $object );
		if ( ! self::allowed( $order ) ) { return; }
		$ledger = self::ledger( $order );
		echo '<div class="sahcfwc-managed-payments-accounting">';
		if ( $ledger ) {
			echo '<p><strong>' . esc_html__( 'Verified customer amounts in the order currency', 'sa-hosted-checkout-for-woocommerce' ) . '</strong></p><dl>';
			foreach ( array( 'subtotal_minor' => __( 'Products after discounts, excluding customer tax', 'sa-hosted-checkout-for-woocommerce' ),
				'tax_minor' => __( 'Customer tax', 'sa-hosted-checkout-for-woocommerce' ),
				'total_minor' => __( 'Customer order total', 'sa-hosted-checkout-for-woocommerce' ) ) as $key => $label ) {
				echo '<dt>' . esc_html( $label ) . '</dt><dd>' . wp_kses_post( self::price( $ledger[$key], $ledger['currency'] ) ) . '</dd>';
			}
			$presentment = $ledger['presentment'] ?? null;
			if ( is_array( $presentment ) && is_string( $presentment['currency'] ?? null )
				&& preg_match( '/^[a-z]{3}$/D', $presentment['currency'] ) && is_int( $presentment['amount_minor'] ?? null ) && $presentment['amount_minor'] > 0 ) {
				echo '<dt>' . esc_html__( 'Customer presentment amount (before refunds)', 'sa-hosted-checkout-for-woocommerce' ) . '</dt><dd>' . wp_kses_post( self::price( $presentment['amount_minor'], $presentment['currency'] ) ) . '</dd>';
			}
			echo '</dl>';
		} else {
			echo '<p>' . esc_html__( 'Final customer amounts have not been verified, or the saved order has changed. Review the payment before using this order for accounting.', 'sa-hosted-checkout-for-woocommerce' ) . '</p>';
		}
		echo '<p><strong>' . esc_html__( 'Tax responsibility and settlement: not reconciled', 'sa-hosted-checkout-for-woocommerce' ) . '</strong><br />'
			. esc_html__( 'Customer tax is not proof that Stripe withheld or remitted it. Managed Payments has tax-coverage exceptions. WooCommerce sales and tax reports record customer amounts, not Stripe settlement proceeds or your tax liability.', 'sa-hosted-checkout-for-woocommerce' ) . '</p>';
		echo '<p>' . esc_html__( 'Use Stripe reports and transaction documents to reconcile withheld_tax, fee_net_of_withheld_tax and net proceeds. Do not add the customer tax to a fee or assume that all tax is payable by your business.', 'sa-hosted-checkout-for-woocommerce' ) . '</p>';
		echo '<p>' . esc_html__( 'Any pre-discount subtotal displayed by WooCommerce is an order comparison amount, not a Stripe tax invoice. Stripe/Link provides the authoritative transaction documents.', 'sa-hosted-checkout-for-woocommerce' ) . '</p>';
		echo '<p>' . esc_html__( 'Refunds are amount-only. They do not change product or tax allocations, restock products, or revoke downloads. Stripe may issue refunds through Link independently. Refresh Stripe refund status before reconciling; refund tax allocation and withholding require separate review, even after a full refund.', 'sa-hosted-checkout-for-woocommerce' ) . '</p>';
		echo '<p>' . esc_html__( 'Stripe/Link sends payment receipts, tax invoices and refund documents. WooCommerce emails are order and fulfilment records. Review third-party invoicing and accounting integrations separately to avoid duplicate tax invoices or incorrect remittance reporting.', 'sa-hosted-checkout-for-woocommerce' ) . '</p>';
		echo '<p><a href="https://docs.stripe.com/payments/managed-payments/tax-compliance" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Review Stripe tax coverage', 'sa-hosted-checkout-for-woocommerce' ) . '</a> · <a href="https://docs.stripe.com/payments/managed-payments/how-it-works#reports" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Stripe reconciliation reports', 'sa-hosted-checkout-for-woocommerce' ) . '</a></p></div>';
	}

	private static function customer_text() {
		return __( 'For this Managed Payments order, Stripe/Link provides payment receipts and any tax invoices or refund documents separately. This store confirmation is an order and fulfilment record, not a tax invoice. Contact the store for product support.', 'sa-hosted-checkout-for-woocommerce' );
	}

	/** Original provider presentment, never an inferred FX rate or refund amount. */
	private static function presentment_text( $order ) {
		$ledger = self::ledger( $order ); $presentment = $ledger ? ( $ledger['presentment'] ?? null ) : null;
		if ( ! is_array( $presentment ) || ! is_string( $presentment['currency'] ?? null )
			|| ! preg_match( '/^[a-z]{3}$/D', $presentment['currency'] ) || $presentment['currency'] === $ledger['currency']
			|| ! is_int( $presentment['amount_minor'] ?? null ) || $presentment['amount_minor'] <= 0 ) { return ''; }
		$scale = SAHCFWC_Money::multiplier( $presentment['currency'] );
		$places = 1000 === $scale ? 3 : ( 100 === $scale ? 2 : 0 );
		$amount = (string) intdiv( $presentment['amount_minor'], $scale )
			. ( $places ? '.' . str_pad( (string) ( $presentment['amount_minor'] % $scale ), $places, '0', STR_PAD_LEFT ) : '' );
		/* translators: 1: original amount with currency code, 2: WooCommerce order currency code. */
		return ' ' . sprintf( __( 'The original payment was presented as %1$s. This order is recorded in %2$s.', 'sa-hosted-checkout-for-woocommerce' ),
			strtoupper( $presentment['currency'] ) . ' ' . $amount, strtoupper( $ledger['currency'] ) );
	}

	public static function customer_notice( $order ) {
		if ( ! self::managed( $order ) ) { return; }
		echo '<p class="sahcfwc-managed-payments-documents">' . esc_html( self::customer_text() . self::presentment_text( $order ) ) . '</p>';
	}

	public static function email_notice( $order, $sent_to_admin = false, $plain_text = false, $email = null ) {
		if ( ! self::managed( $order ) ) { return; }
		$text = self::customer_text() . self::presentment_text( $order );
		if ( $sent_to_admin ) {
			$text .= ' ' . __( 'Customer tax and amount-only refunds require separate tax/withholding reconciliation in Stripe; these amounts do not establish your tax liability or net settlement proceeds.', 'sa-hosted-checkout-for-woocommerce' );
		}
		if ( $plain_text ) { echo "\n" . $text . "\n"; }
		else { echo '<p class="sahcfwc-managed-payments-documents">' . esc_html( $text ) . '</p>'; }
	}
}
