<?php

/**
 * Plugin Name: SA Integration for Stripe Checkout and WooCommerce
 * Plugin URI: https://www.sleekalgo.com/sa-hosted-checkout-for-woocommerce/
 * Description: Offer hosted, embedded page or popup Stripe Checkout with branding controls, WooCommerce coupons, payment-method selection and quantity options.
 * Version: 1.3.4
 * Requires at least: 6.3
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 8.6
 * WC tested up to: 11.2
 * Author: Sleek Algo
 * Author URI: https://www.sleekalgo.com/
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: sa-hosted-checkout-for-woocommerce
 * Domain Path: /languages
 * 
 */

/* Exit if accessed directly. */
if ( !defined( 'ABSPATH' ) ) {
    exit;
}

$wp_upload_dir = wp_get_upload_dir();
/* Define constants. */
!defined( 'SAHCFWC_VERSION' ) && define( 'SAHCFWC_VERSION', '1.3.4' );
!defined( 'SAHCFWC_BASE' ) && define( 'SAHCFWC_BASE', basename( dirname( __FILE__ ) ) . '/' . basename( __FILE__ ) );
!defined( 'SAHCFWC_TEXT_DOMAIN' ) && define( 'SAHCFWC_TEXT_DOMAIN', 'sa-hosted-checkout-for-woocommerce' );
!defined( 'SAHCFWC_TEXT_DOMAIN_PATH' ) && define( 'SAHCFWC_TEXT_DOMAIN_PATH', dirname( SAHCFWC_BASE ) . '/languages' );
!defined( 'SAHCFWC_FILE' ) && define( 'SAHCFWC_FILE', __FILE__ );
!defined( 'SAHCFWC_DIR' ) && define( 'SAHCFWC_DIR', plugin_dir_path( SAHCFWC_FILE ) );
!defined( 'SAHCFWC_URL' ) && define( 'SAHCFWC_URL', plugins_url( '', SAHCFWC_FILE ) );
!defined( 'SAHCFWC_URL_ASSETS_FRONTEND' ) && define( 'SAHCFWC_URL_ASSETS_FRONTEND', SAHCFWC_URL . '/assets/frontend' );
!defined( 'SAHCFWC_URL_ASSETS_FRONTEND_CSS' ) && define( 'SAHCFWC_URL_ASSETS_FRONTEND_CSS', SAHCFWC_URL_ASSETS_FRONTEND . '/css' );
!defined( 'SAHCFWC_URL_ASSETS_FRONTEND_JS' ) && define( 'SAHCFWC_URL_ASSETS_FRONTEND_JS', SAHCFWC_URL_ASSETS_FRONTEND . '/js' );
!defined( 'SAHCFWC_URL_ASSETS_FRONTEND_IMAGES' ) && define( 'SAHCFWC_URL_ASSETS_FRONTEND_IMAGES', SAHCFWC_URL_ASSETS_FRONTEND . '/images' );
!defined( 'SAHCFWC_URL_ASSETS_BACKEND' ) && define( 'SAHCFWC_URL_ASSETS_BACKEND', SAHCFWC_URL . '/assets/backend' );
!defined( 'SAHCFWC_URL_ASSETS_BACKEND_CSS' ) && define( 'SAHCFWC_URL_ASSETS_BACKEND_CSS', SAHCFWC_URL_ASSETS_BACKEND . '/css' );
!defined( 'SAHCFWC_URL_ASSETS_BACKEND_JS' ) && define( 'SAHCFWC_URL_ASSETS_BACKEND_JS', SAHCFWC_URL_ASSETS_BACKEND . '/js' );
!defined( 'SAHCFWC_URL_ASSETS_BACKEND_IMAGES' ) && define( 'SAHCFWC_URL_ASSETS_BACKEND_IMAGES', SAHCFWC_URL_ASSETS_BACKEND . '/images' );
!defined( 'SAHCFWC_URL_ASSETS_BACKEND_LOCAL_PAYMENT_METHODS_IMAGES' ) && define( 'SAHCFWC_URL_ASSETS_BACKEND_LOCAL_PAYMENT_METHODS_IMAGES', SAHCFWC_URL . '/assets/local-payment-methods' );
!defined( 'SAHCFWC_PATH' ) && define( 'SAHCFWC_PATH', dirname( SAHCFWC_FILE ) );

// Order reads, writes and stock reservations support both WooCommerce storage modes.
add_action( 'before_woocommerce_init', function () {
    if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', SAHCFWC_FILE, true );
    }
} );
    
/**
 * PSR-4 Composer Autoloader
 */
if ( file_exists( dirname( __FILE__ ) . '/vendor/autoload.php' ) ) {
    /**
     * load plugin  auotoload class.
     */
    $loader = (require_once SAHCFWC_DIR . '/vendor/autoload.php');
    // Log the class map for debugging
}

function sahcfwc_plugin_init() {
    // Network-active plugins are excluded from wp_get_active_and_valid_plugins().
    $woocommerce_loaded = class_exists( 'WooCommerce', false ) && defined( 'WC_VERSION' );
    if ( ! $woocommerce_loaded || version_compare( WC_VERSION, '8.6', '<' ) ) {
        $notice = static function () use ( $woocommerce_loaded ) {
            if ( ! current_user_can( 'activate_plugins' ) && ! current_user_can( 'manage_network_plugins' ) && ! current_user_can( 'manage_woocommerce' ) ) {
                return;
            }
            $message = $woocommerce_loaded
                ? esc_html__( 'SA Integration for Stripe Checkout and WooCommerce requires WooCommerce 8.6 or later. Update WooCommerce to enable Stripe Checkout.', 'sa-hosted-checkout-for-woocommerce' )
                : esc_html__( 'SA Integration for Stripe Checkout and WooCommerce requires WooCommerce 8.6 or later. Install and activate WooCommerce for this site or network, then reload this page.', 'sa-hosted-checkout-for-woocommerce' );
            echo '<div class="notice notice-error"><p>' . $message . '</p></div>';
        };
        add_action( 'admin_notices', $notice );
        add_action( 'network_admin_notices', $notice );
        return;
    }
    \SAHCFWC\Bootstrap\SAHCFWC_App::get_instance();
    do_action( 'sahcfwc_plugin_loaded' );
}
add_action( 'plugins_loaded', 'sahcfwc_plugin_init', 30 );

function sahcfwc_register_plugin_row_meta_links(
    $plugin_meta,
    $plugin_file,
    $plugin_data,
    $status
) {
    if ( plugin_basename( __FILE__ ) === $plugin_file ) {
        $setting_url = admin_url( 'admin.php' ) . '?page=sahcfwc-dashboard';
        $plugin_meta[] = '<a href="' . $setting_url . '" target="_blank">' . esc_html__( 'Settings', 'sa-hosted-checkout-for-woocommerce' ) . '</a>';
        $plugin_meta[] = '<a href="https://www.sleekalgo.com/sa-hosted-checkout-for-woocommerce/" target="_blank">' . esc_html__( 'Documentation', 'sa-hosted-checkout-for-woocommerce' ) . '</a>';
        $plugin_meta[] = '<a href="https://www.sleekalgo.com/contact-us/" target="_blank">' . esc_html__( 'Support', 'sa-hosted-checkout-for-woocommerce' ) . '</a>';
    }
    return $plugin_meta;
}

add_filter(
    'plugin_row_meta',
    'sahcfwc_register_plugin_row_meta_links',
    10,
    4
);

