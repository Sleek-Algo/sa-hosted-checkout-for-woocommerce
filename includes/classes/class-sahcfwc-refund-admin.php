<?php
/** Pending-aware amount-only refunds in WooCommerce order administration. */
namespace SAHCFWC\Classes;

final class SAHCFWC_Refund_Admin {

	public static function register_hooks() {
		add_action( 'add_meta_boxes', array( __CLASS__, 'add_meta_box' ), 20, 2 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	private static function allowed( $order ) {
		return $order instanceof \WC_Order && 'shop_order' === $order->get_type()
			&& 'sahcfwc_stripe_checkout' === $order->get_payment_method()
			&& ! $order->has_status( array( 'trash', 'auto-draft' ) )
			&& current_user_can( 'manage_woocommerce' ) && current_user_can( 'edit_shop_order', $order->get_id() );
	}

	private static function screens() {
		return array_unique( array_filter( array( 'shop_order', function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : '' ) ) );
	}

	public static function add_meta_box( $screen, $object ) {
		if ( ! in_array( $screen, self::screens(), true ) ) { return; }
		$order = $object instanceof \WC_Order ? $object : ( $object instanceof \WP_Post ? wc_get_order( $object->ID ) : false );
		if ( ! self::allowed( $order ) ) { return; }
		add_meta_box( 'sahcfwc-stripe-refunds', __( 'Stripe refunds', 'sa-hosted-checkout-for-woocommerce' ), array( __CLASS__, 'render' ), $screen, 'normal', 'default' );
	}

	public static function enqueue() {
		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->id, self::screens(), true ) ) { return; }
		$key = 'shop_order' === $screen->id ? 'post' : 'id';
		$id = isset( $_GET[ $key ] ) && is_scalar( $_GET[ $key ] ) ? absint( $_GET[ $key ] ) : 0; // Read-only order context; REST actions require their own nonce.
		if ( ! $id || ! self::allowed( wc_get_order( $id ) ) ) { return; }
		self::assets();
	}

	private static function assets() {
		$path = SAHCFWC_DIR . '/assets/refunds/';
		$url = SAHCFWC_URL . '/assets/refunds/';
		// These readable native assets are outside the generated admin build directory.
		wp_enqueue_script( 'sahcfwc-refunds', $url . 'refunds.js', array( 'wp-api-fetch', 'wp-i18n' ), (string) filemtime( $path . 'refunds.js' ), true );
		wp_set_script_translations( 'sahcfwc-refunds', 'sa-hosted-checkout-for-woocommerce', SAHCFWC_DIR . '/languages' );
		wp_enqueue_style( 'sahcfwc-refunds', $url . 'refunds.css', array(), (string) filemtime( $path . 'refunds.css' ) );
	}

	public static function render( $object ) {
		$order = $object instanceof \WC_Order ? $object : ( $object instanceof \WP_Post ? wc_get_order( $object->ID ) : false );
		if ( ! self::allowed( $order ) ) { return; }
		self::assets();
		?>
		<div class="sahcfwc-refunds" data-order-id="<?php echo esc_attr( $order->get_id() ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( 'wp_rest' ) ); ?>">
			<p class="sahcfwc-refunds-scope"><strong><?php esc_html_e( 'Amount-only refunds', 'sa-hosted-checkout-for-woocommerce' ); ?></strong><br /><?php esc_html_e( 'Refund all or part of the payment. This does not restock products or allocate the refund to product, fee, shipping or tax lines. Do not record another manual WooCommerce refund for the same Stripe refund.', 'sa-hosted-checkout-for-woocommerce' ); ?></p>
			<p class="sahcfwc-refunds-context"></p>
			<p class="sahcfwc-refunds-status" role="status" aria-live="polite" aria-atomic="true"><?php esc_html_e( 'Loading refund status...', 'sa-hosted-checkout-for-woocommerce' ); ?></p>
			<p class="sahcfwc-refunds-error" role="alert" hidden></p>
			<div class="sahcfwc-refunds-actions">
				<button type="button" class="button sahcfwc-refunds-refresh"><?php esc_html_e( 'Refresh Stripe status', 'sa-hosted-checkout-for-woocommerce' ); ?></button>
				<button type="button" class="button sahcfwc-refunds-reload"><?php esc_html_e( 'Reload saved status', 'sa-hosted-checkout-for-woocommerce' ); ?></button>
			</div>
			<p class="description"><?php esc_html_e( 'Opening this panel reads saved information only. Refresh Stripe status verifies the original payment and refund status without creating a refund. Only a confirmed refund request sends money back to the customer.', 'sa-hosted-checkout-for-woocommerce' ); ?></p>
			<fieldset class="sahcfwc-refunds-fields">
				<legend><?php esc_html_e( 'Request an amount-only refund', 'sa-hosted-checkout-for-woocommerce' ); ?></legend>
				<label for="sahcfwc-refund-amount"><?php esc_html_e( 'Refund amount', 'sa-hosted-checkout-for-woocommerce' ); ?> <span class="sahcfwc-refunds-currency"></span></label>
				<div class="sahcfwc-refunds-amount-row"><input id="sahcfwc-refund-amount" class="sahcfwc-refunds-amount" type="text" inputmode="decimal" autocomplete="off" maxlength="20" aria-describedby="sahcfwc-refund-amount-help" /><button type="button" class="button sahcfwc-refunds-full"><?php esc_html_e( 'Use remaining amount', 'sa-hosted-checkout-for-woocommerce' ); ?></button></div>
				<p id="sahcfwc-refund-amount-help" class="description"><?php esc_html_e( 'Use a positive amount with a decimal point where needed, without a currency symbol or thousands separators. The original payment currency is used.', 'sa-hosted-checkout-for-woocommerce' ); ?></p>
				<label for="sahcfwc-refund-note"><?php esc_html_e( 'Order note (optional)', 'sa-hosted-checkout-for-woocommerce' ); ?></label>
				<textarea id="sahcfwc-refund-note" class="sahcfwc-refunds-note" rows="2" maxlength="500" aria-describedby="sahcfwc-refund-note-help"></textarea>
				<p id="sahcfwc-refund-note-help" class="description"><?php esc_html_e( 'Saved with this refund request in WooCommerce, not sent to Stripe. Do not enter payment credentials.', 'sa-hosted-checkout-for-woocommerce' ); ?></p>
				<button type="button" class="button button-primary sahcfwc-refunds-submit" disabled><?php esc_html_e( 'Review refund request', 'sa-hosted-checkout-for-woocommerce' ); ?></button>
			</fieldset>
			<p class="sahcfwc-refunds-pending" hidden></p>
			<div class="sahcfwc-refunds-history-wrap" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Stripe refund request history', 'sa-hosted-checkout-for-woocommerce' ); ?>">
				<table class="widefat striped sahcfwc-refunds-history"><caption><?php esc_html_e( 'Refund requests', 'sa-hosted-checkout-for-woocommerce' ); ?></caption><thead><tr><th scope="col"><?php esc_html_e( 'Amount', 'sa-hosted-checkout-for-woocommerce' ); ?></th><th scope="col"><?php esc_html_e( 'Status', 'sa-hosted-checkout-for-woocommerce' ); ?></th><th scope="col"><?php esc_html_e( 'Updated', 'sa-hosted-checkout-for-woocommerce' ); ?></th><th scope="col"><?php esc_html_e( 'Details', 'sa-hosted-checkout-for-woocommerce' ); ?></th></tr></thead><tbody></tbody></table>
			</div>
			<noscript><p><?php esc_html_e( 'Enable JavaScript to use this refund panel. No refund is submitted automatically.', 'sa-hosted-checkout-for-woocommerce' ); ?></p></noscript>
		</div>
		<?php
	}
}
