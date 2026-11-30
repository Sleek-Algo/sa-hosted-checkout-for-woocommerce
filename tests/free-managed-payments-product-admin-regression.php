<?php
/** Standalone mocked admin regression: no WordPress bootstrap, database, or provider. */
use SAHCFWC\Classes\SAHCFWC_Managed_Payments_Product_Admin as Admin;
use SAHCFWC\Classes\SAHCFWC_Managed_Payments_Policy as Policy;
use SAHCFWC\Classes\SAHCFWC_Managed_Payments_Tax_Categories as Categories;

if ( PHP_SAPI !== 'cli' || defined( 'ABSPATH' ) || defined( 'WP_CLI' ) ) { throw new RuntimeException( 'Run directly with PHP, outside WordPress.' ); }
set_error_handler( function( $severity, $message, $file, $line ) { throw new ErrorException( $message, 0, $severity, $file, $line ); } );
$mpa_assertions = 0;
$mpa_hooks = array();
$mpa_assets = array();
$mpa_admin = true;
$mpa_manage = true;
$mpa_denied = array();
$mpa_revisions = array();
$mpa_products = array();
$mpa_screen = (object) array( 'id' => 'product' );
function mpa_expect( $condition, $label ) { global $mpa_assertions; ++$mpa_assertions; if ( ! $condition ) { throw new RuntimeException( 'Admin regression failed: ' . $label ); } }
function add_action( $hook, $callback, $priority = 10, $args = 1 ) { $GLOBALS['mpa_hooks'][] = array( $hook, $callback, $priority, $args ); }
function add_filter( $hook, $callback, $priority = 10, $args = 1 ) { add_action( $hook, $callback, $priority, $args ); }
function current_user_can( $capability, $id = null ) { return 'manage_woocommerce' === $capability ? $GLOBALS['mpa_manage'] : ( 'edit_post' === $capability && ! in_array( $id, $GLOBALS['mpa_denied'], true ) ); }
function is_admin() { return $GLOBALS['mpa_admin']; }
function wp_is_post_revision( $id ) { return in_array( $id, $GLOBALS['mpa_revisions'], true ); }
function wp_unslash( $value ) { return is_array( $value ) ? array_map( 'wp_unslash', $value ) : ( is_string( $value ) ? stripslashes( $value ) : $value ); }
function wp_create_nonce( $action ) { return 'test-valid:' . $action; }
function wp_verify_nonce( $nonce, $action ) { return $nonce === wp_create_nonce( $action ); }
function __( $text, $domain = '' ) { return $text; }
function esc_attr( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function esc_html( $text ) { return esc_attr( $text ); }
function esc_html_e( $text, $domain = '' ) { echo esc_html( $text ); }
function get_current_screen() { return $GLOBALS['mpa_screen']; }
function wp_enqueue_script( $handle, $src, $dependencies, $version, $footer ) { $GLOBALS['mpa_assets'][] = array( 'script', $handle, $src ); }
function wp_enqueue_style( $handle, $src, $dependencies, $version ) { $GLOBALS['mpa_assets'][] = array( 'style', $handle, $src ); }
function wc_get_product( $id ) { return $GLOBALS['mpa_products'][$id] ?? false; }
class WC_Product {
	public $id;
	public $type;
	public $virtual;
	public $parent;
	public $meta = array();
	public $writes = array();
	public $contexts = array();
	public $save_calls = 0;
	public function __construct( $id = 1, $type = 'simple', $virtual = true, $parent = 0 ) { $this->id = $id; $this->type = $type; $this->virtual = $virtual; $this->parent = $parent; }
	public function get_id() { return $this->id; }
	public function get_type() { return $this->type; }
	public function get_virtual( $context = 'view' ) { $this->contexts[] = $context; return $this->virtual; }
	public function get_parent_id( $context = 'view' ) { $this->contexts[] = $context; return $this->parent; }
	public function meta_exists( $key ) { return array_key_exists( $key, $this->meta ); }
	public function get_meta( $key, $single = true, $context = 'view' ) { $this->contexts[] = $context; return $this->meta[$key] ?? ''; }
	public function update_meta_data( $key, $value ) { $this->writes[] = array( $key, $value ); $this->meta[$key] = $value; }
	public function save() { ++$this->save_calls; throw new RuntimeException( 'Admin helper must not independently persist products.' ); }
}
class WC_Admin_Meta_Boxes { public static $errors = array(); public static function add_error( $error ) { self::$errors[] = $error; } }

require_once dirname( __DIR__ ) . '/includes/classes/class-sahcfwc-managed-payments-product-admin.php';
mpa_expect( count( $mpa_hooks ) === 0, 'including class registers no hooks' );
new Admin();
mpa_expect( count( $mpa_hooks ) === 0, 'constructor registers no hooks' );
Admin::register_hooks(); Admin::register_hooks();
mpa_expect( count( $mpa_hooks ) === 6, 'explicit hook registration is idempotent' );
mpa_expect( in_array( 'woocommerce_admin_process_variation_object', array_column( $mpa_hooks, 0 ), true ), 'variation save happens on unsaved Woo object' );
$labels = Categories::labels(); $codes = array_keys( $labels ); sort( $codes ); $policy_codes = Policy::supported_tax_codes(); sort( $policy_codes );
mpa_expect( $codes === $policy_codes && count( $labels ) === 76, 'one shared label per policy code' );
mpa_expect( Categories::VERIFIED_ON === Policy::TAX_CODE_VERIFIED_ON && Categories::SOURCE === Policy::TAX_CODE_SOURCE, 'catalog provenance matches policy snapshot' );
foreach ( $labels as $code => $label ) { mpa_expect( is_string( $label ) && strlen( $label ) > 5 && Categories::label( $code ) === $label, 'readable category ' . $code ); }
mpa_expect( Categories::label( array() ) === '' && Categories::label( 'unknown' ) === '', 'unknown labels fail closed' );

function mpa_payload( $variation = false ) {
	$payload = array( 'present' => '1', 'classification_present' => '1', 'tax_code' => 'txcd_10103001', 'eligibility_attested' => 'yes' );
	$payload[$variation ? 'mode' : 'use_managed_payments'] = $variation ? 'override' : 'yes';
	return $payload;
}
function mpa_parse( $type, $virtual, $payload, $apply, $reason, $label ) {
	$before = serialize( $payload ); $result = Admin::prepare_changes( $type, $virtual, $payload );
	mpa_expect( $result['apply'] === $apply && $result['reason'] === $reason, $label );
	mpa_expect( $before === serialize( $payload ), $label . ' leaves input unchanged' );
	if ( ! $apply ) { mpa_expect( $result['updates'] === array(), $label . ' changes nothing' ); }
	return $result;
}
$active = mpa_parse( 'simple', true, mpa_payload(), true, 'classification_saved', 'parent explicit active bundle' );
mpa_expect( $active['updates'] === array( Admin::META_MODE => 'enabled', Admin::META_TAX_CODE => 'txcd_10103001', Admin::META_ATTESTATION => 'yes' ), 'exact agreed parent metadata contract' );
mpa_parse( 'variable', false, mpa_payload(), true, 'classification_saved', 'variable parent can supply virtual child classification' );
$override = mpa_parse( 'variation', true, mpa_payload( true ), true, 'classification_saved', 'explicit variation override bundle' );
mpa_expect( $override['updates'][Admin::META_MODE] === 'override', 'override mode is explicit variation opt-in' );
foreach ( array( 'simple', 'variation' ) as $type ) {
	foreach ( array( false, 'yes', 1, null ) as $virtual ) { mpa_parse( $type, $virtual, mpa_payload( 'variation' === $type ), false, 'non_virtual_product', 'actual virtual bool required' ); }
}
foreach ( array( 'grouped', 'external', 'subscription', 'variable-subscription', 'subscription_variation', null, array() ) as $type ) {
	mpa_parse( $type, true, mpa_payload(), false, 'unsupported_product_type', 'unsupported product type' );
}
foreach ( array( null, false, array(), array( 'present' => 1 ), array( 'present' => 'yes' ) ) as $payload ) { mpa_parse( 'simple', true, $payload, false, 'fields_not_present', 'presence marker required' ); }
$bad = mpa_payload(); unset( $bad['use_managed_payments'] ); mpa_parse( 'simple', true, $bad, false, 'partial_fields', 'missing checkbox does not disable' );
foreach ( array( true, false, 1, 'enabled', 'YES', array() ) as $value ) { $bad = mpa_payload(); $bad['use_managed_payments'] = $value; mpa_parse( 'simple', true, $bad, false, 'invalid_mode', 'strict parent yes/no' ); }
foreach ( array( 'enabled', '', 'INHERIT', true, array() ) as $mode ) { $bad = mpa_payload( true ); $bad['mode'] = $mode; mpa_parse( 'variation', true, $bad, false, 'invalid_mode', 'strict variation modes' ); }
foreach ( array( 'classification_present', 'tax_code', 'eligibility_attested' ) as $field ) { $bad = mpa_payload(); unset( $bad[$field] ); mpa_parse( 'simple', true, $bad, false, 'partial_classification', 'missing bundle field ' . $field ); }
foreach ( array( 'txcd_99999999', 'TXCD_10103001', ' txcd_10103001', '<script>', true, null, array() ) as $code ) { $bad = mpa_payload(); $bad['tax_code'] = $code; mpa_parse( 'simple', true, $bad, false, 'invalid_tax_code', 'strict supported tax code' ); }
foreach ( array( true, 1, 'YES', '', null, array() ) as $attestation ) { $bad = mpa_payload(); $bad['eligibility_attested'] = $attestation; mpa_parse( 'simple', true, $bad, false, 'invalid_attestation', 'strict attestation yes/no' ); }
$revoked = mpa_payload(); $revoked['eligibility_attested'] = 'no'; $revoked['tax_code'] = '';
$changes = mpa_parse( 'simple', true, $revoked, true, 'classification_saved', 'explicitly remove category and revoke attestation' );
mpa_expect( $changes['updates'][Admin::META_ATTESTATION] === 'no' && $changes['updates'][Admin::META_TAX_CODE] === '', 'revocation is never silently restored' );
foreach ( array( 'inherit', 'disabled' ) as $mode ) {
	$payload = array( 'present' => '1', 'mode' => $mode, 'tax_code' => 'invalid-hidden-value' );
	$changes = mpa_parse( 'variation', false, $payload, true, 'mode_only', 'inactive variation keeps stored bundle' );
	mpa_expect( $changes['updates'] === array( Admin::META_MODE => $mode ), 'inactive variation does not erase category or attestation' );
}
$changes = mpa_parse( 'simple', false, array( 'present' => '1', 'use_managed_payments' => 'no' ), true, 'mode_only', 'parent can be disabled without posting hidden bundle' );
mpa_expect( $changes['updates'] === array( Admin::META_MODE => 'disabled' ), 'disabled parent retains category and attestation' );

$product = new WC_Product();
$variation = new WC_Product( 201, 'variation', true, 20 );
mpa_expect( Admin::saved_values( $product ) === array( 'mode' => 'disabled', 'tax_code' => '', 'eligibility_attested' => 'no' ), 'absent parent configuration is disabled' );
mpa_expect( Admin::saved_values( $variation )['mode'] === 'inherit', 'absent variation safely inherits only explicit parent' );
$product->meta[Admin::META_MODE] = ''; mpa_expect( Admin::saved_values( $product )['mode'] === '', 'invalid stored mode is not normalized into eligibility' ); $product->meta = array();
$status_product = new WC_Product( 101 );
mpa_expect( ! Admin::saved_configuration_status( $status_product )['configured'], 'unconfigured virtual product is not shown as configured' );
$status_product->meta = $active['updates'];
mpa_expect( Admin::saved_configuration_status( $status_product ) === array( 'configured' => true, 'template' => false, 'source' => 'self' ), 'complete saved simple product is configured' );
foreach ( array( Admin::META_MODE => array( '', 'disabled', true ), Admin::META_TAX_CODE => array( '', 'txcd_99999999', array() ), Admin::META_ATTESTATION => array( 'no', true, '' ) ) as $key => $bad_values ) {
	foreach ( $bad_values as $bad_value ) { $status_product->meta = $active['updates']; $status_product->meta[$key] = $bad_value; mpa_expect( ! Admin::saved_configuration_status( $status_product )['configured'], 'status requires the full strictly valid saved bundle' ); }
}
$status_product->meta = $active['updates']; $status_product->virtual = false;
mpa_expect( ! Admin::saved_configuration_status( $status_product )['configured'], 'physical simple product is never shown as configured' );
$status_parent = new WC_Product( 102, 'variable', false ); $status_parent->meta = $active['updates'];
mpa_expect( Admin::saved_configuration_status( $status_parent ) === array( 'configured' => true, 'template' => true, 'source' => 'self' ), 'variable parent is explicitly a classification template only' );
$status_variation = new WC_Product( 103, 'variation', true, 102 );
mpa_expect( Admin::saved_configuration_status( $status_variation, $status_parent ) === array( 'configured' => true, 'template' => false, 'source' => 'parent' ), 'absent variation mode inherits a complete explicitly opted-in parent' );
$status_variation->meta[Admin::META_TAX_CODE] = array( 'unused-own-invalid' );
mpa_expect( Admin::saved_configuration_status( $status_variation, $status_parent )['configured'], 'inherit ignores unused own fields rather than blending bundles' );
$status_variation->virtual = false;
mpa_expect( ! Admin::saved_configuration_status( $status_variation, $status_parent )['configured'], 'inherited saved status checks actual purchased variation virtual status' ); $status_variation->virtual = true;
foreach ( array( null, new WC_Product( 999, 'variable' ), new WC_Product( 102, 'simple' ), $status_variation ) as $bad_parent ) { mpa_expect( ! Admin::saved_configuration_status( $status_variation, $bad_parent )['configured'], 'missing or unrelated parent cannot configure inherited variation' ); }
foreach ( array( Admin::META_MODE => 'disabled', Admin::META_TAX_CODE => '', Admin::META_ATTESTATION => 'no' ) as $key => $bad_value ) { $status_parent->meta = $active['updates']; $status_parent->meta[$key] = $bad_value; mpa_expect( ! Admin::saved_configuration_status( $status_variation, $status_parent )['configured'], 'inherited status requires complete parent bundle' ); }
$status_parent->meta = $active['updates']; $status_variation->meta = $override['updates'];
mpa_expect( Admin::saved_configuration_status( $status_variation, null ) === array( 'configured' => true, 'template' => false, 'source' => 'self' ), 'complete override uses own bundle only' );
$status_variation->meta[Admin::META_TAX_CODE] = '';
mpa_expect( ! Admin::saved_configuration_status( $status_variation, $status_parent )['configured'], 'incomplete override cannot borrow parent code for status' );
$status_variation->meta = $override['updates']; $status_variation->meta[Admin::META_MODE] = 'disabled';
mpa_expect( ! Admin::saved_configuration_status( $status_variation, $status_parent )['configured'], 'disabled variation remains not configured despite retained full bundle' );
mpa_expect( ! Admin::saved_configuration_status( new WC_Product( 104, 'subscription', true ) )['configured'] && ! Admin::saved_configuration_status( null )['configured'], 'unsupported or missing products fail closed in status' );
function mpa_post_parent( $product, $payload = null ) {
	if ( null === $payload ) { $payload = mpa_payload(); }
	$payload['nonce'] = wp_create_nonce( 'sahcfwc_mp_product_' . $product->get_id() );
	$_POST = array( Admin::PRODUCT_FIELD => $payload );
}
function mpa_post_variation( $product, $payload = null ) {
	if ( null === $payload ) { $payload = mpa_payload( true ); }
	$payload['nonce'] = wp_create_nonce( 'sahcfwc_mp_variation_' . $product->get_id() );
	$_POST = array( Admin::VARIATIONS_FIELD => array( $product->get_id() => $payload ) );
}
$_POST = array(); Admin::save_product( $product ); mpa_expect( $product->writes === array(), 'quick/bulk/ordinary partial save untouched' );
foreach ( array( 'wrong', wp_create_nonce( 'sahcfwc_mp_product_999' ), array(), null ) as $nonce ) {
	mpa_post_parent( $product ); $_POST[Admin::PRODUCT_FIELD]['nonce'] = $nonce; Admin::save_product( $product ); mpa_expect( $product->writes === array(), 'missing/wrong/cross-product nonce cannot write' );
}
mpa_post_parent( $product ); $mpa_manage = false; Admin::save_product( $product ); $mpa_manage = true; mpa_expect( $product->writes === array(), 'manage Woo capability required' );
$mpa_denied = array( 1 ); Admin::save_product( $product ); $mpa_denied = array(); mpa_expect( $product->writes === array(), 'specific product edit capability required' );
$mpa_admin = false; Admin::save_product( $product ); $mpa_admin = true; mpa_expect( $product->writes === array(), 'frontend save context ignored' );
$mpa_revisions = array( 1 ); Admin::save_product( $product ); $mpa_revisions = array(); mpa_expect( $product->writes === array(), 'revision saves ignored' );
Admin::save_product( $product ); mpa_expect( count( $product->writes ) === 3 && $product->meta === $active['updates'], 'valid save changes only agreed product metadata' );
mpa_expect( $product->save_calls === 0, 'Woo owns persistence' );
$saved = $product->meta; $product->writes = array(); $partial = mpa_payload(); unset( $partial['tax_code'] ); mpa_post_parent( $product, $partial ); Admin::save_product( $product );
mpa_expect( $product->meta === $saved && $product->writes === array() && count( WC_Admin_Meta_Boxes::$errors ) === 1, 'partial bundle retained and clear validation notice queued' );
mpa_post_parent( $product, array( 'present' => '1', 'use_managed_payments' => 'no' ) ); Admin::save_product( $product );
mpa_expect( $product->meta[Admin::META_MODE] === 'disabled' && $product->meta[Admin::META_TAX_CODE] === $saved[Admin::META_TAX_CODE] && $product->meta[Admin::META_ATTESTATION] === 'yes', 'disabling never wipes saved bundle' );
$product->virtual = false; $before = $product->meta; mpa_post_parent( $product ); Admin::save_product( $product ); mpa_expect( $product->meta === $before, 'physical product cannot be newly enabled' ); $product->virtual = true;
$parent = new WC_Product( 20, 'variable', false ); mpa_post_parent( $parent ); Admin::save_product( $parent ); mpa_expect( $parent->meta[Admin::META_MODE] === 'enabled', 'variable parent classification saved for eligible children' );
mpa_post_variation( $variation ); $mpa_denied = array( 20 ); Admin::save_variation( $variation, 0 ); $mpa_denied = array(); mpa_expect( $variation->writes === array(), 'parent edit permission required for variation' );
$mpa_denied = array( 201 ); Admin::save_variation( $variation, 0 ); $mpa_denied = array(); mpa_expect( $variation->writes === array(), 'variation edit permission required' );
Admin::save_variation( $variation, 99 ); mpa_expect( $variation->meta === $override['updates'], 'variation uses actual product ID not loop index' );
$saved = $variation->meta; $variation->writes = array(); $_POST[Admin::VARIATIONS_FIELD][202] = $_POST[Admin::VARIATIONS_FIELD][201]; unset( $_POST[Admin::VARIATIONS_FIELD][201] ); Admin::save_variation( $variation ); mpa_expect( $variation->writes === array(), 'partial batch does not clear omitted variation' );
mpa_post_variation( $variation, array( 'present' => '1', 'mode' => 'inherit' ) ); Admin::save_variation( $variation );
mpa_expect( $variation->meta[Admin::META_MODE] === 'inherit' && $variation->meta[Admin::META_TAX_CODE] === $saved[Admin::META_TAX_CODE] && $variation->meta[Admin::META_ATTESTATION] === 'yes', 'inherit mode retains complete own override for later' );
$unsupported = new WC_Product( 30, 'external', true ); mpa_post_parent( $unsupported ); Admin::save_product( $unsupported ); mpa_expect( $unsupported->writes === array(), 'unsupported product type cannot save fields' );
$corrupt = new WC_Product( 31 ); $corrupt->meta = array( Admin::META_MODE => 'invalid-mode', Admin::META_TAX_CODE => array( 'invalid' ), Admin::META_ATTESTATION => true );
$corrupt_before = $corrupt->meta; mpa_post_parent( $corrupt ); Admin::save_product( $corrupt );
mpa_expect( $corrupt->meta === $corrupt_before && $corrupt->writes === array(), 'unrelated product save cannot silently repair invalid stored fields' );
$_POST[Admin::PRODUCT_FIELD]['repair_invalid'] = 'yes'; Admin::save_product( $corrupt );
mpa_expect( $corrupt->meta === $active['updates'], 'explicit repair consent replaces invalid fields with validated inputs' );
$corrupt->meta[Admin::META_TAX_CODE] = array( 'invalid' ); mpa_post_parent( $corrupt, array( 'present' => '1', 'use_managed_payments' => 'no' ) ); Admin::save_product( $corrupt );
mpa_expect( $corrupt->meta[Admin::META_MODE] === 'disabled' && $corrupt->meta[Admin::META_TAX_CODE] === array( 'invalid' ), 'disabling does not normalize an unused corrupt bundle' );
Admin::saved_values( $variation ); mpa_expect( ! in_array( 'view', $variation->contexts, true ), 'metadata and identity always use edit context' );

$product_object = new WC_Product( 40 ); ob_start(); Admin::render_product(); $html = ob_get_clean();
mpa_expect( strpos( $html, 'Use Managed Payments' ) !== false && strpos( $html, 'Digital product tax category' ) !== false, 'compact readable product controls render' );
mpa_expect( strpos( $html, 'Eligibility configuration' ) !== false && strpos( $html, 'Saving these fields is not Stripe approval.' ) !== false, 'product editor states account activation and approval boundaries' );
mpa_expect( strpos( $html, 'Saved configuration:' ) !== false && strpos( $html, 'Not configured for Managed Payments' ) !== false, 'unconfigured saved status is visible near product heading' );
mpa_expect( strpos( $html, Admin::PRODUCT_FIELD . '[present]' ) !== false && strpos( $html, '[classification_present]' ) !== false && strpos( $html, '[nonce]' ) !== false, 'presence and product-bound nonce fields render' );
mpa_expect( substr_count( $html, '<option ' ) === 77, 'placeholder plus all eligible categories render' );
mpa_expect( stripos( $html, 'Stripe approved' ) === false && strpos( $html, 'prod_' ) === false, 'no approval claim or Stripe product mapping field' );
$product_object->meta[Admin::META_TAX_CODE] = '\"><script>alert(1)</script>'; ob_start(); Admin::render_product(); $escaped = ob_get_clean(); mpa_expect( strpos( $escaped, '<script>' ) === false && strpos( $escaped, '&lt;script&gt;' ) !== false, 'corrupt stored category safely escaped' );
mpa_expect( strpos( $escaped, '[repair_invalid]' ) !== false, 'explicit repair consent is available for malformed stored values' );
$mpa_products[201] = $variation; ob_start(); Admin::render_variation( 7, array(), (object) array( 'ID' => 201 ) ); $html = ob_get_clean();
mpa_expect( strpos( $html, 'sahcfwc_mp_variations[201][mode]' ) !== false && strpos( $html, 'Inherit product settings' ) !== false, 'variation rows keyed by ID with explicit inheritance mode' );
$mpa_products[20] = $parent; ob_start(); Admin::render_variation( 7, array(), $variation ); $html = ob_get_clean();
mpa_expect( strpos( $html, 'Configured for Managed Payments' ) !== false && strpos( $html, 'entire saved parent classification' ) !== false, 'rendered inherited status resolves saved parent bundle' );
$product_object = $parent; ob_start(); Admin::render_product(); $html = ob_get_clean();
mpa_expect( strpos( $html, 'Parent classification template configured' ) !== false && strpos( $html, 'Each purchased variation must be virtual' ) !== false, 'parent status makes its template-only role explicit' );
$mpa_manage = false; ob_start(); Admin::render_variation( 0, array(), $variation ); Admin::render_product(); $html = ob_get_clean(); $mpa_manage = true; mpa_expect( $html === '', 'unauthorized editors receive no fields/nonces' );
$tabs = Admin::tabs( array() ); mpa_expect( $tabs['sahcfwc_managed_payments']['class'] === array( 'show_if_simple', 'show_if_variable' ), 'tab limited to supported parent types' );
define( 'SAHCFWC_URL', 'https://example.invalid/plugin' ); Admin::enqueue(); mpa_expect( count( $mpa_assets ) === 2, 'assets enqueued on product editor only' );
$mpa_screen = (object) array( 'id' => 'dashboard' ); Admin::enqueue(); mpa_expect( count( $mpa_assets ) === 2, 'other admin pages untouched' );
define( 'DOING_AUTOSAVE', true ); $variation->writes = array(); mpa_post_variation( $variation ); Admin::save_variation( $variation ); mpa_expect( $variation->writes === array(), 'autosaves preserve metadata' );
restore_error_handler();
echo json_encode( array( 'pass' => true, 'assertions' => $mpa_assertions, 'category_labels' => count( $labels ),
	'scope' => 'Standalone pure parser and mocked admin hooks only; no WordPress database, browser, provider, or live eligibility verification.' ), JSON_PRETTY_PRINT ) . PHP_EOL;
