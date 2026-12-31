<?php
/**
 * Plugin Name:          Tijaraq
 * Plugin URI:           https://tijaraq.com
 * Description:          Connects this WooCommerce store to Tijaraq - one place for your products, stock, orders and couriers across every channel. Events are delivered through Action Scheduler with retries.
 * Version:              0.6.0
 * Requires at least:    6.4
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * WC requires at least: 8.2
 * WC tested up to:      10.2
 * Author:               PlenarySoft
 * License:              MIT
 * Text Domain:          tijaraq
 * Domain Path:          /languages
 */

if (!defined('ABSPATH')) {
    exit;
}

define('ECOMM_CONNECTOR_VERSION', '0.6.0');
define('ECOMM_CONNECTOR_FILE', __FILE__);
define('ECOMM_CONNECTOR_PATH', plugin_dir_path(__FILE__));
// Action Scheduler group for every action this plugin schedules.
define('ECOMM_CONNECTOR_AS_GROUP', 'ecomm-connector');

spl_autoload_register(function ( $class_name ) {
    if (strpos($class_name, 'Ecomm_Connector_') !== 0) {
        return;
    }

    $file = ECOMM_CONNECTOR_PATH . 'includes/class-' . str_replace('_', '-', strtolower(substr($class_name, strlen('Ecomm_Connector_')))) . '.php';
    if (is_readable($file)) {
        require_once $file;
    }
});

// HPOS (custom order tables) and cart/checkout blocks: the plugin only
// uses the WC CRUD API (wc_get_order / wc_get_orders), never order postmeta.
add_action('before_woocommerce_init', function () {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__, true);
    }
});

register_activation_hook(__FILE__, [ 'Ecomm_Connector_Event_Log', 'create_table' ]);

// Stop pending deliveries; the connection itself is kept so reactivating
// resumes where it left off. uninstall.php removes everything.
register_deactivation_hook(__FILE__, function () {
    if (function_exists('as_unschedule_all_actions')) {
        as_unschedule_all_actions('', [], ECOMM_CONNECTOR_AS_GROUP);
    }
});

add_action('init', function () {
    load_plugin_textdomain('tijaraq', false, dirname(plugin_basename(__FILE__)) . '/languages');
});

add_action('plugins_loaded', function () {
    if (!class_exists('WooCommerce')) {
        add_action('admin_notices', function () {
            echo '<div class="notice notice-error"><p>' .
                esc_html__('Tijaraq requires WooCommerce to be installed and active.', 'tijaraq') .
                '</p></div>';
        });
        return;
    }

    // Action Scheduler ships with WooCommerce; check anyway rather than
    // fatal on first use if WooCommerce itself is broken.
    if (!function_exists('as_enqueue_async_action')) {
        add_action('admin_notices', function () {
            echo '<div class="notice notice-error"><p>' .
                esc_html__('Tijaraq requires Action Scheduler, which ships with WooCommerce - it appears unavailable.', 'tijaraq') .
                '</p></div>';
        });
        return;
    }

    Ecomm_Connector_Event_Log::init();
    Ecomm_Connector_Ajax_Handlers::init();
    Ecomm_Connector_Connect_Page::init();
    Ecomm_Connector_Dashboard_Page::init();
    Ecomm_Connector_Event_Hooks::init();
    Ecomm_Connector_Event_Sender::init();
    Ecomm_Connector_Product_Adder::init();
    Ecomm_Connector_Product_Mapping_Metabox::init();
    Ecomm_Connector_Order_Status::init();
    Ecomm_Connector_Rest_Endpoints::init();
});
