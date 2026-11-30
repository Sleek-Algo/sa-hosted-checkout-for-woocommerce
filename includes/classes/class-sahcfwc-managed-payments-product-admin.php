<?php
/**
 * Free product eligibility configuration. No provider calls or global settings.
 * Loading this file registers nothing; the bootstrap must call register_hooks().
 *
 * @package sa-hosted-checkout-for-woocommerce
 */
namespace SAHCFWC\Classes;

require_once __DIR__ . '/class-sahcfwc-managed-payments-policy.php';
require_once __DIR__ . '/class-sahcfwc-managed-payments-tax-categories.php';

final class SAHCFWC_Managed_Payments_Product_Admin {

	const META_MODE = '_sahcfwc_mp_mode';
	const META_TAX_CODE = '_sahcfwc_mp_tax_code';
	const META_ATTESTATION = '_sahcfwc_mp_eligibility_attested';
	const PRODUCT_FIELD = 'sahcfwc_mp_product';
	const VARIATIONS_FIELD = 'sahcfwc_mp_variations';
	private static $registered = false;

	public static function register_hooks() {
		if ( self::$registered ) { return; }
		self::$registered = true;
		add_filter( 'woocommerce_product_data_tabs', array( __CLASS__, 'tabs' ) );
		add_action( 'woocommerce_product_data_panels', array( __CLASS__, 'render_product' ) );
		add_action( 'woocommerce_product_after_variable_attributes', array( __CLASS__, 'render_variation' ), 10, 3 );
		add_action( 'woocommerce_admin_process_product_object', array( __CLASS__, 'save_product' ), 20 );
		add_action( 'woocommerce_admin_process_variation_object', array( __CLASS__, 'save_variation' ), 20, 2 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	private static function supported( $product, $variation ) {
		return $product instanceof \WC_Product && $product->get_id() > 0
			&& in_array( $product->get_type(), $variation ? array( 'variation' ) : array( 'simple', 'variable' ), true );
	}

	private static function allowed( $product, $variation ) {
		if ( ! self::supported( $product, $variation ) || ! current_user_can( 'manage_woocommerce' )
			|| ! current_user_can( 'edit_post', $product->get_id() ) ) { return false; }
		return ! $variation || ( $product->get_parent_id( 'edit' ) > 0 && current_user_can( 'edit_post', $product->get_parent_id( 'edit' ) ) );
	}

	public static function tabs( $tabs ) {
		if ( ! current_user_can( 'manage_woocommerce' ) ) { return $tabs; }
		$tabs['sahcfwc_managed_payments'] = array( 'label' => __( 'Managed Payments', 'sa-hosted-checkout-for-woocommerce' ),
			'target' => 'sahcfwc_managed_payments_data', 'class' => array( 'show_if_simple', 'show_if_variable' ), 'priority' => 75 );
		return $tabs;
	}

	public static function enqueue() {
		$screen = get_current_screen();
		if ( ! $screen || 'product' !== $screen->id || ! current_user_can( 'manage_woocommerce' ) || ! defined( 'SAHCFWC_URL' ) ) { return; }
		$directory = dirname( __DIR__, 2 ) . '/assets/managed-payments/';
		$url = SAHCFWC_URL . '/assets/managed-payments/';
		wp_enqueue_script( 'sahcfwc-mp-product-admin', $url . 'product-admin.js', array( 'jquery' ), (string) filemtime( $directory . 'product-admin.js' ), true );
		wp_enqueue_style( 'sahcfwc-mp-product-admin', $url . 'product-admin.css', array(), (string) filemtime( $directory . 'product-admin.css' ) );
	}

	/** Raw edit-context values. Absence is safe; malformed stored values are not made eligible. */
	public static function saved_values( $product ) {
		return array(
			'mode' => $product->meta_exists( self::META_MODE ) ? $product->get_meta( self::META_MODE, true, 'edit' ) : ( 'variation' === $product->get_type() ? 'inherit' : 'disabled' ),
			'tax_code' => $product->meta_exists( self::META_TAX_CODE ) ? $product->get_meta( self::META_TAX_CODE, true, 'edit' ) : '',
			'eligibility_attested' => $product->meta_exists( self::META_ATTESTATION ) ? $product->get_meta( self::META_ATTESTATION, true, 'edit' ) : 'no',
		);
	}

	/** Display-only saved classification status; no account/provider eligibility claim. */
	public static function saved_configuration_status( $product, $parent = null ) {
		$status = array( 'configured' => false, 'template' => false, 'source' => 'self' );
		if ( ! $product instanceof \WC_Product || ! self::supported( $product, 'variation' === $product->get_type() ) ) { return $status; }
		$type = $product->get_type();
		$status['template'] = 'variable' === $type;
		$values = self::saved_values( $product );
		if ( 'variation' === $type && 'inherit' === $values['mode'] ) {
			$status['source'] = 'parent';
			if ( ! $parent instanceof \WC_Product || 'variable' !== $parent->get_type()
				|| $parent->get_id() <= 0 || $parent->get_id() === $product->get_id()
				|| $parent->get_id() !== $product->get_parent_id( 'edit' ) ) { return $status; }
			$values = self::saved_values( $parent );
			$enabled = 'enabled' === $values['mode'];
		} else {
			$enabled = ( 'variation' === $type ? 'override' : 'enabled' ) === $values['mode'];
		}
		$status['configured'] = $enabled && ( $status['template'] || true === $product->get_virtual( 'edit' ) )
			&& SAHCFWC_Managed_Payments_Policy::is_supported_tax_code( $values['tax_code'] )
			&& 'yes' === $values['eligibility_attested'];
		return $status;
	}

	private static function invalid_saved_fields( $product ) {
		$values = self::saved_values( $product );
		$invalid = array();
		if ( ! in_array( $values['mode'], 'variation' === $product->get_type() ? array( 'inherit', 'override', 'disabled' ) : array( 'enabled', 'disabled' ), true ) ) { $invalid[] = self::META_MODE; }
		if ( ! is_string( $values['tax_code'] ) || ( '' !== $values['tax_code'] && ! SAHCFWC_Managed_Payments_Policy::is_supported_tax_code( $values['tax_code'] ) ) ) { $invalid[] = self::META_TAX_CODE; }
		if ( ! in_array( $values['eligibility_attested'], array( 'yes', 'no' ), true ) ) { $invalid[] = self::META_ATTESTATION; }
		return $invalid;
	}

	public static function render_product() {
		global $product_object;
		if ( ! self::allowed( $product_object, false ) ) { return; }
		echo '<div id="sahcfwc_managed_payments_data" class="panel woocommerce_options_panel hidden">';
		self::render_fields( $product_object, false );
		echo '</div>';
	}

	public static function render_variation( $loop, $variation_data, $variation ) {
		$product = $variation instanceof \WC_Product ? $variation : ( isset( $variation->ID ) ? wc_get_product( (int) $variation->ID ) : false );
		if ( ! self::allowed( $product, true ) ) { return; }
		self::render_fields( $product, true );
	}

	private static function render_fields( $product, $variation ) {
		$values = self::saved_values( $product );
		$id = $product->get_id();
		$prefix = $variation ? self::VARIATIONS_FIELD . '[' . $id . ']' : self::PRODUCT_FIELD;
		$mode = is_string( $values['mode'] ) ? $values['mode'] : '';
		$tax_code = is_string( $values['tax_code'] ) ? $values['tax_code'] : '';
		$active = $variation ? 'override' === $mode : 'enabled' === $mode;
		$valid_mode = in_array( $mode, $variation ? array( 'inherit', 'override', 'disabled' ) : array( 'enabled', 'disabled' ), true );
		$invalid_saved = self::invalid_saved_fields( $product );
		$virtual = true === $product->get_virtual( 'edit' );
		$status = self::saved_configuration_status( $product, $variation ? wc_get_product( $product->get_parent_id( 'edit' ) ) : null );
		$status_label = $status['template']
			? ( $status['configured'] ? __( 'Parent classification template configured', 'sa-hosted-checkout-for-woocommerce' ) : __( 'Parent classification template not configured', 'sa-hosted-checkout-for-woocommerce' ) )
			: ( $status['configured'] ? __( 'Configured for Managed Payments', 'sa-hosted-checkout-for-woocommerce' ) : __( 'Not configured for Managed Payments', 'sa-hosted-checkout-for-woocommerce' ) );
		$base_id = 'sahcfwc-mp-' . $id;
		?>
		<fieldset class="sahcfwc-mp-admin" data-mp-variation="<?php echo $variation ? 'yes' : 'no'; ?>" data-mp-product-type="<?php echo esc_attr( $product->get_type() ); ?>">
			<legend><?php esc_html_e( 'Managed Payments eligibility', 'sa-hosted-checkout-for-woocommerce' ); ?></legend>
			<p class="sahcfwc-mp-saved-status"><strong><?php esc_html_e( 'Saved configuration:', 'sa-hosted-checkout-for-woocommerce' ); ?> <?php echo esc_html( $status_label ); ?></strong><br /><span class="description"><?php
				if ( $status['template'] ) { esc_html_e( 'This is a classification template only. Each purchased variation must be virtual and inherit this complete saved classification or have its own complete override.', 'sa-hosted-checkout-for-woocommerce' ); }
				elseif ( 'parent' === $status['source'] ) { esc_html_e( 'Based on the entire saved parent classification and this variation\'s saved virtual status.', 'sa-hosted-checkout-for-woocommerce' ); }
				else { esc_html_e( 'Based on saved product fields. Unsaved changes are not reflected in this status.', 'sa-hosted-checkout-for-woocommerce' ); }
			?></span></p>
			<p class="sahcfwc-mp-warning" role="note"><strong><?php esc_html_e( 'Eligibility configuration', 'sa-hosted-checkout-for-woocommerce' ); ?></strong><br /><?php esc_html_e( 'Saving these fields is not Stripe approval. Managed Payments must also be enabled in the plugin and activated for your Stripe account. Test eligible one-time digital purchases in a sandbox first.', 'sa-hosted-checkout-for-woocommerce' ); ?></p>
			<input type="hidden" name="<?php echo esc_attr( $prefix . '[present]' ); ?>" value="1" />
			<input type="hidden" name="<?php echo esc_attr( $prefix . '[nonce]' ); ?>" value="<?php echo esc_attr( wp_create_nonce( self::nonce_action( $id, $variation ) ) ); ?>" />
			<?php if ( ! $valid_mode ) : ?>
				<p class="sahcfwc-mp-warning"><?php esc_html_e( 'The saved mode is not recognized. Choose a valid setting; the product is not eligible from that saved mode.', 'sa-hosted-checkout-for-woocommerce' ); ?></p>
			<?php endif; ?>
			<?php if ( $invalid_saved ) : ?>
				<div class="sahcfwc-mp-field sahcfwc-mp-checkbox"><input type="hidden" name="<?php echo esc_attr( $prefix . '[repair_invalid]' ); ?>" value="no" />
				<label for="<?php echo esc_attr( $base_id . '-repair' ); ?>"><input type="checkbox" id="<?php echo esc_attr( $base_id . '-repair' ); ?>" name="<?php echo esc_attr( $prefix . '[repair_invalid]' ); ?>" value="yes" /><?php esc_html_e( 'Replace invalid saved fields with my current selections.', 'sa-hosted-checkout-for-woocommerce' ); ?></label>
				<p class="description"><?php esc_html_e( 'Invalid saved values are retained until you explicitly confirm a correction. Unused category and attestation values remain stored when disabling or inheriting.', 'sa-hosted-checkout-for-woocommerce' ); ?></p></div>
			<?php endif; ?>
			<?php if ( $variation ) : ?>
				<div class="sahcfwc-mp-field"><label for="<?php echo esc_attr( $base_id . '-mode' ); ?>"><?php esc_html_e( 'Managed Payments mode', 'sa-hosted-checkout-for-woocommerce' ); ?></label>
				<select id="<?php echo esc_attr( $base_id . '-mode' ); ?>" class="sahcfwc-mp-mode" name="<?php echo esc_attr( $prefix . '[mode]' ); ?>">
					<?php if ( ! $valid_mode ) : ?><option value="" selected><?php esc_html_e( 'Choose a valid mode', 'sa-hosted-checkout-for-woocommerce' ); ?></option><?php endif; ?>
					<?php foreach ( array( 'inherit' => __( 'Inherit product settings', 'sa-hosted-checkout-for-woocommerce' ), 'override' => __( 'Use this variation\'s own settings', 'sa-hosted-checkout-for-woocommerce' ), 'disabled' => __( 'Do not use Managed Payments', 'sa-hosted-checkout-for-woocommerce' ) ) as $value => $label ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>" <?php echo $mode === $value ? 'selected' : ''; ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select></div>
				<p class="description sahcfwc-mp-inherit" <?php echo 'inherit' === $mode ? '' : 'hidden'; ?>><?php esc_html_e( 'Inherit uses the parent\'s entire saved classification only when the parent explicitly opts in. This variation must still be virtual. No individual fields are borrowed from the parent when overriding.', 'sa-hosted-checkout-for-woocommerce' ); ?></p>
			<?php else : ?>
				<div class="sahcfwc-mp-field sahcfwc-mp-checkbox"><input type="hidden" name="<?php echo esc_attr( $prefix . '[use_managed_payments]' ); ?>" value="no" />
				<label for="<?php echo esc_attr( $base_id . '-enabled' ); ?>"><input type="checkbox" id="<?php echo esc_attr( $base_id . '-enabled' ); ?>" class="sahcfwc-mp-enabled" name="<?php echo esc_attr( $prefix . '[use_managed_payments]' ); ?>" value="yes" <?php echo $active ? 'checked' : ''; ?> /><?php esc_html_e( 'Use Managed Payments', 'sa-hosted-checkout-for-woocommerce' ); ?></label></div>
			<?php endif; ?>
			<p class="sahcfwc-mp-warning sahcfwc-mp-virtual-warning" <?php echo $virtual || 'variable' === $product->get_type() ? 'hidden' : ''; ?>><?php esc_html_e( 'The purchased product or variation must be virtual. Virtual status alone does not establish eligibility.', 'sa-hosted-checkout-for-woocommerce' ); ?></p>
			<div class="sahcfwc-mp-details" <?php echo $active ? '' : 'hidden'; ?>>
				<input type="hidden" name="<?php echo esc_attr( $prefix . '[classification_present]' ); ?>" value="1" />
				<div class="sahcfwc-mp-field"><label for="<?php echo esc_attr( $base_id . '-tax' ); ?>"><?php esc_html_e( 'Digital product tax category', 'sa-hosted-checkout-for-woocommerce' ); ?></label>
				<select id="<?php echo esc_attr( $base_id . '-tax' ); ?>" name="<?php echo esc_attr( $prefix . '[tax_code]' ); ?>" aria-describedby="<?php echo esc_attr( $base_id . '-tax-help' ); ?>">
					<option value="" <?php echo '' === $tax_code ? 'selected' : ''; ?>><?php esc_html_e( 'Select the category that accurately describes this product', 'sa-hosted-checkout-for-woocommerce' ); ?></option>
					<?php if ( '' !== $tax_code && ! SAHCFWC_Managed_Payments_Policy::is_supported_tax_code( $tax_code ) ) : ?>
						<option value="<?php echo esc_attr( $tax_code ); ?>" selected><?php esc_html_e( 'Saved category is unsupported — choose an eligible category', 'sa-hosted-checkout-for-woocommerce' ); ?></option>
					<?php endif; ?>
					<?php foreach ( SAHCFWC_Managed_Payments_Tax_Categories::labels() as $code => $label ) : ?>
						<option value="<?php echo esc_attr( $code ); ?>" <?php echo $tax_code === $code ? 'selected' : ''; ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select><p id="<?php echo esc_attr( $base_id . '-tax-help' ); ?>" class="description"><?php esc_html_e( 'An eligible category and the attestation below are both required. Choose the actual product category, not merely a code that Stripe accepts. Physical goods, consulting, custom development and other human-delivered services are not supported.', 'sa-hosted-checkout-for-woocommerce' ); ?></p></div>
				<div class="sahcfwc-mp-field sahcfwc-mp-checkbox"><input type="hidden" name="<?php echo esc_attr( $prefix . '[eligibility_attested]' ); ?>" value="no" />
				<label for="<?php echo esc_attr( $base_id . '-attested' ); ?>"><input type="checkbox" id="<?php echo esc_attr( $base_id . '-attested' ); ?>" name="<?php echo esc_attr( $prefix . '[eligibility_attested]' ); ?>" value="yes" <?php echo 'yes' === $values['eligibility_attested'] ? 'checked' : ''; ?> /><?php esc_html_e( 'I confirm this is an eligible automated digital product, I hold the rights to distribute it, and the selected category accurately describes it.', 'sa-hosted-checkout-for-woocommerce' ); ?></label></div>
			</div>
			<p class="description"><?php esc_html_e( 'One-time eligible digital purchases only. The global Managed Payments setting must also be enabled. These settings do not confirm Stripe account access or product eligibility. Disabling or inheriting retains the saved category and attestation for later use.', 'sa-hosted-checkout-for-woocommerce' ); ?></p>
		</fieldset>
		<?php
	}

	private static function nonce_action( $id, $variation ) {
		return 'sahcfwc_mp_' . ( $variation ? 'variation_' : 'product_' ) . $id;
	}

	/** Pure parser. No implicit opt-in, partial bundle writes, or clearing hidden fields. */
	public static function prepare_changes( $type, $is_virtual, $payload ) {
		$reject = function( $reason ) { return array( 'apply' => false, 'reason' => $reason, 'updates' => array() ); };
		if ( ! in_array( $type, array( 'simple', 'variable', 'variation' ), true ) ) { return $reject( 'unsupported_product_type' ); }
		if ( ! is_array( $payload ) || ( $payload['present'] ?? null ) !== '1' ) { return $reject( 'fields_not_present' ); }
		$variation = 'variation' === $type;
		$field = $variation ? 'mode' : 'use_managed_payments';
		if ( ! array_key_exists( $field, $payload ) ) { return $reject( 'partial_fields' ); }
		if ( ! in_array( $payload[$field], $variation ? array( 'inherit', 'override', 'disabled' ) : array( 'yes', 'no' ), true ) ) { return $reject( 'invalid_mode' ); }
		$mode = $variation ? $payload['mode'] : ( 'yes' === $payload[$field] ? 'enabled' : 'disabled' );
		$updates = array( self::META_MODE => $mode );
		if ( in_array( $mode, array( 'disabled', 'inherit' ), true ) ) { return array( 'apply' => true, 'reason' => 'mode_only', 'updates' => $updates ); }
		if ( 'variable' !== $type && true !== $is_virtual ) { return $reject( 'non_virtual_product' ); }
		if ( ( $payload['classification_present'] ?? null ) !== '1' || ! array_key_exists( 'tax_code', $payload ) || ! array_key_exists( 'eligibility_attested', $payload ) ) { return $reject( 'partial_classification' ); }
		if ( ! is_string( $payload['tax_code'] ) || ( '' !== $payload['tax_code'] && ! SAHCFWC_Managed_Payments_Policy::is_supported_tax_code( $payload['tax_code'] ) ) ) { return $reject( 'invalid_tax_code' ); }
		if ( ! in_array( $payload['eligibility_attested'], array( 'yes', 'no' ), true ) ) { return $reject( 'invalid_attestation' ); }
		$updates[self::META_TAX_CODE] = $payload['tax_code'];
		$updates[self::META_ATTESTATION] = $payload['eligibility_attested'];
		return array( 'apply' => true, 'reason' => 'classification_saved', 'updates' => $updates );
	}

	public static function save_product( $product ) {
		self::save( $product, false );
	}

	public static function save_variation( $product, $index = 0 ) {
		self::save( $product, true );
	}

	private static function save( $product, $variation ) {
		if ( ! is_admin() || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || ! self::allowed( $product, $variation ) || wp_is_post_revision( $product->get_id() ) ) { return; }
		if ( $variation ) {
			$posted = isset( $_POST[self::VARIATIONS_FIELD] ) && is_array( $_POST[self::VARIATIONS_FIELD] ) ? $_POST[self::VARIATIONS_FIELD] : array();
			$payload = $posted[$product->get_id()] ?? null;
		} else { $payload = $_POST[self::PRODUCT_FIELD] ?? null; }
		if ( ! is_array( $payload ) || ( $payload['present'] ?? null ) !== '1' || ! is_string( $payload['nonce'] ?? null ) ) { return; }
		$payload = wp_unslash( $payload );
		if ( ! wp_verify_nonce( $payload['nonce'], self::nonce_action( $product->get_id(), $variation ) ) ) { return; }
		$changes = self::prepare_changes( $product->get_type(), $product->get_virtual( 'edit' ), $payload );
		if ( ! $changes['apply'] ) {
			if ( class_exists( '\WC_Admin_Meta_Boxes' ) ) {
				\WC_Admin_Meta_Boxes::add_error( __( 'Managed Payments fields were incomplete or invalid, or the product was not virtual. Its previous Managed Payments settings were retained. Check the category, attestation and mode before saving again.', 'sa-hosted-checkout-for-woocommerce' ) );
			}
			return;
		}
		if ( array_intersect( array_keys( $changes['updates'] ), self::invalid_saved_fields( $product ) ) && ( $payload['repair_invalid'] ?? null ) !== 'yes' ) {
			if ( class_exists( '\WC_Admin_Meta_Boxes' ) ) {
				\WC_Admin_Meta_Boxes::add_error( __( 'Invalid saved Managed Payments fields were retained. Correct the fields and confirm that you want to replace invalid saved values before saving again.', 'sa-hosted-checkout-for-woocommerce' ) );
			}
			return;
		}
		foreach ( $changes['updates'] as $key => $value ) { $product->update_meta_data( $key, $value ); }
		// WooCommerce owns persistence. Do not call save(), touch global options, or call Stripe here.
	}
}
