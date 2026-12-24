<?php
/**
 * Plugin Name:          Kreebi Product Manager for WooCommerce
 * Plugin URI:           https://kreebi.com
 * Description:          Simple screens for your WooCommerce products and orders: prices, photos and description; see new orders, mark them sent, and email customers.
 * Version:              1.1.0
 * Requires at least:    6.9
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * Author:               Bipin Khatri
 * License:              GPLv2 or later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          kreebi-product-manager-for-woocommerce
 * WC requires at least: 10.4
 * WC tested up to:      11.4
 */

if (!defined('ABSPATH')) {
    exit;
}

define('KREPM_VERSION', '1.1.0');
define('KREPM_FILE', __FILE__);
define('KREPM_DIR', plugin_dir_path(__FILE__));
define('KREPM_URL', plugin_dir_url(__FILE__));

// Tell WooCommerce this plugin works with its order tables (HPOS) and cart/checkout blocks: it
// reads and saves products and orders only through WooCommerce's own functions.
add_action('before_woocommerce_init', function () {
    if (class_exists('\Automattic\WooCommerce\Utilities\FeaturesUtil')) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', KREPM_FILE, true);
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', KREPM_FILE, true);
    }
});

add_action('plugins_loaded', function () {
    if (!class_exists('WooCommerce') || !function_exists('wc_get_product')) {
        add_action('admin_notices', function () {
            if (!current_user_can('activate_plugins')) {
                return;
            }
            $html = '<div class="notice notice-warning"><p>'
                . esc_html__('Kreebi Product Manager for WooCommerce needs WooCommerce. Install and activate WooCommerce to manage your products here.', 'kreebi-product-manager-for-woocommerce');
            if (current_user_can('install_plugins')) {
                $html .= ' <a class="button button-primary" href="'
                    . esc_url(admin_url('plugin-install.php?s=woocommerce&tab=search&type=term'))
                    . '">' . esc_html__('Install WooCommerce', 'kreebi-product-manager-for-woocommerce') . '</a>';
            }
            $html .= '</p></div>';
            echo wp_kses($html, [
                'div' => ['class' => true],
                'p'   => [],
                'a'   => ['class' => true, 'href' => true],
            ]);
        });
        return;
    }

    require_once KREPM_DIR . 'includes/class-krepm-text.php';
    require_once KREPM_DIR . 'includes/class-krepm-products.php';
    require_once KREPM_DIR . 'includes/class-krepm-orders.php';
    require_once KREPM_DIR . 'includes/class-krepm-setup.php';
    require_once KREPM_DIR . 'includes/class-krepm-api.php';
    require_once KREPM_DIR . 'includes/functions.php';

    if (is_admin()) {
        require_once KREPM_DIR . 'admin/class-krepm-admin.php';
        require_once KREPM_DIR . 'admin/class-krepm-ui.php';
        require_once KREPM_DIR . 'admin/class-krepm-admin-screens.php';
        require_once KREPM_DIR . 'admin/class-krepm-order-screens.php';
        require_once KREPM_DIR . 'admin/class-krepm-promo.php';
        new KREPM_Admin();
        KREPM_Promo::init();
    }
});
