<?php
/**
 * Plugin Name: Zoho Payments for WooCommerce
 * Plugin URI: https://github.com/vistavisuals/zohopayments-for-woocommerce
 * Description: Production-grade Zoho Payments gateway for WooCommerce (India & US editions) with on-demand OAuth token caching, embedded checkout, HPOS & Block Checkout support.
 * Author: Zoho Payments
 * Author URI: https://www.zoho.com/payments/
 * Version: 1.0
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * WC requires at least: 7.0
 * WC tested up to: 11.4
 * Requires Plugins: woocommerce
 * License: GPLv3 or later
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain: zoho-payments-for-woocommerce
 */

if (!defined('ABSPATH')) exit;

defined('ZPWC_VER') || define('ZPWC_VER', '1.0');
defined('ZPWC_DIR') || define('ZPWC_DIR', plugin_dir_path(__FILE__));
defined('ZPWC_URL') || define('ZPWC_URL', plugin_dir_url(__FILE__));

// Declare HPOS & Cart/Checkout Blocks compatibility
add_action('before_woocommerce_init', static function () {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__, true);
    }
});

// Zero background crons — clean up any legacy hooks or stale locks
function zpwc_clear_legacy_crons(): void {
    if (!function_exists('wp_clear_scheduled_hook')) return;
    foreach (['zpwc_refresh_token', 'zpwc_hourly_token_refresh'] as $hook) {
        wp_clear_scheduled_hook($hook);
    }
}

register_activation_hook(__FILE__, 'zpwc_clear_legacy_crons');
register_deactivation_hook(__FILE__, static function () {
    zpwc_clear_legacy_crons();
    foreach (['in_live', 'in_test', 'com_live', 'com_test'] as $ctx) {
        delete_option('zpwc_tlock_' . $ctx);
    }
});

// Idempotent class loader (safe to call from plugins_loaded or woocommerce_blocks_loaded in any order)
function zpwc_load_gateway_classes(): bool {
    static $loaded = false;
    if ($loaded) return true;
    if (!class_exists('WC_Payment_Gateway')) return false;
    require_once ZPWC_DIR . 'includes/API.php';
    require_once ZPWC_DIR . 'includes/Gateway.php';
    $loaded = true;
    return true;
}

add_action('plugins_loaded', 'zpwc_load_gateway_classes', 11);

// Register gateway with WooCommerce
add_filter('woocommerce_payment_gateways', static function (array $gateways): array {
    if (zpwc_load_gateway_classes()) {
        $gateways[] = \ZohoPaymentsWC\Gateway::class;
    }
    return $gateways;
});

// Register WooCommerce Cart & Checkout Blocks payment method integration
add_action('woocommerce_blocks_loaded', static function () {
    if (!class_exists(\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType::class)) return;
    if (!zpwc_load_gateway_classes()) return;

    require_once ZPWC_DIR . 'includes/Blocks.php';

    add_action('woocommerce_blocks_payment_method_type_registration', static function ($registry) {
        $registry->register(new \ZohoPaymentsWC\Blocks());
    });
});

// OAuth admin-post routes (reuse WC's registered gateway instance when available)
function zpwc_gateway_instance(): \ZohoPaymentsWC\Gateway {
    if (!zpwc_load_gateway_classes()) {
        wp_die(esc_html__('WooCommerce must be installed and active.', 'zoho-payments-for-woocommerce'));
    }
    if (function_exists('WC') && WC()->payment_gateways()) {
        $gateways = WC()->payment_gateways()->payment_gateways();
        if (isset($gateways['zoho_payments']) && $gateways['zoho_payments'] instanceof \ZohoPaymentsWC\Gateway) {
            return $gateways['zoho_payments'];
        }
    }
    return new \ZohoPaymentsWC\Gateway();
}

$zpwcOAuthCb = static function () { zpwc_gateway_instance()->oauth_callback(); };
add_action('admin_post_zpwc_zoho_oauth_callback', $zpwcOAuthCb);
add_action('admin_post_nopriv_zpwc_zoho_oauth_callback', $zpwcOAuthCb);
add_action('admin_post_zpwc_zoho_start_oauth', static function () { zpwc_gateway_instance()->start_oauth(); });
add_action('admin_post_zpwc_zoho_disconnect_oauth', static function () { zpwc_gateway_instance()->disconnect_oauth(); });

// AJAX payment verification & status endpoints
$zpwcAjaxConfirm = static function () { zpwc_gateway_instance()->ajax_confirm_payment(); };
$zpwcAjaxStatus  = static function () { zpwc_gateway_instance()->ajax_payment_status(); };
add_action('wp_ajax_zpwc_confirm_payment', $zpwcAjaxConfirm);
add_action('wp_ajax_nopriv_zpwc_confirm_payment', $zpwcAjaxConfirm);
add_action('wp_ajax_zpwc_payment_status', $zpwcAjaxStatus);
add_action('wp_ajax_nopriv_zpwc_payment_status', $zpwcAjaxStatus);

// Admin notice if WooCommerce is missing
add_action('admin_notices', static function () {
    if (class_exists('WooCommerce') || !current_user_can('activate_plugins')) return;
    echo '<div class="notice notice-warning is-dismissible"><p>'
        . sprintf(
            /* translators: 1: opening strong tag, 2: closing strong tag */
            esc_html__('%1$sZoho Payments for WooCommerce%2$s requires WooCommerce to be installed and active.', 'zoho-payments-for-woocommerce'),
            '<strong>',
            '</strong>'
        )
        . '</p></div>';
});

// Enqueue admin styles & scripts only on the Zoho Payments WooCommerce settings page
add_action('admin_enqueue_scripts', static function (string $hook): void {
    if ($hook !== 'woocommerce_page_wc-settings') return;
    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only routing check to conditionally enqueue admin assets.
    $tab     = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : '';
    $section = isset($_GET['section']) ? sanitize_key(wp_unslash($_GET['section'])) : '';
    // phpcs:enable WordPress.Security.NonceVerification.Recommended
    if ($tab !== 'checkout' || $section !== 'zoho_payments') return;

    wp_enqueue_style('zpwc-admin', ZPWC_URL . 'assets/admin.min.css', [], ZPWC_VER);
    wp_enqueue_script('zpwc-admin', ZPWC_URL . 'assets/admin.min.js', [], ZPWC_VER, true);
});

// Settings link on Plugins page
add_filter('plugin_action_links_' . plugin_basename(__FILE__), static function (array $links): array {
    $url = admin_url('admin.php?page=wc-settings&tab=checkout&section=zoho_payments');
    array_unshift($links, '<a href="' . esc_url($url) . '">' . esc_html__('Settings', 'zoho-payments-for-woocommerce') . '</a>');
    return $links;
});
