<?php
/**
 * Plugin Name: ZipasGo WooCommerce Shipping
 * Description: Dynamic WooCommerce shipping rates powered by ZipasGo API offers.
 * Version: 1.0.5
 * Author: ZipasGo
 * Requires Plugins: woocommerce
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * License: GPL-2.0-or-later
 * Update URI: https://github.com/zipasgo/zipasgo-woocommerce-shipping
 * Text Domain: zipasgo-woocommerce-shipping
 */

if (! defined('ABSPATH')) {
    exit;
}

$zipasgo_wc_shipping_path = plugin_dir_path(__FILE__);

require_once $zipasgo_wc_shipping_path . 'includes/class-zipasgo-variant-config.php';
require_once $zipasgo_wc_shipping_path . 'includes/class-zipasgo-service-provider-interface.php';

$provider_file = $zipasgo_wc_shipping_path . ZIPASGO_WC_Variant_Config::service_provider_file();
if (is_readable($provider_file)) {
    require_once $provider_file;
}

/**
 * Registers the shipping method when WooCommerce shipping classes are loaded.
 */
add_action('woocommerce_shipping_init', static function () use ($zipasgo_wc_shipping_path) {
    if (! class_exists('WC_Shipping_Method')) {
        return;
    }

    require_once $zipasgo_wc_shipping_path . 'includes/class-zipasgo-shipping-method.php';
});

/**
 * Adds the shipping method to WooCommerce.
 *
 * @param array $methods Registered shipping methods.
 * @return array
 */
add_filter('woocommerce_shipping_methods', static function ($methods) {
    $methods[ZIPASGO_WC_Variant_Config::method_id()] = 'ZIPASGO_WC_Shipping_Method';

    return $methods;
});

require_once $zipasgo_wc_shipping_path . 'includes/class-zipasgo-package-defaults.php';
ZIPASGO_WC_Package_Defaults::init();
require_once $zipasgo_wc_shipping_path . 'includes/class-zipasgo-shipments.php';

/**
 * Shipments: created when an order is processing/completed, labels saved as files,
 * tracking refreshed by a recurring Action Scheduler job.
 */
ZIPASGO_WC_Shipments::init();

// Cash on delivery: offered only with services the carrier can collect cash for.
require_once $zipasgo_wc_shipping_path . 'includes/class-zipasgo-cash-on-delivery.php';
ZIPASGO_WC_Cash_On_Delivery::init();

// Parcel machines: the customer picks one on a map at checkout.
require_once $zipasgo_wc_shipping_path . 'includes/class-zipasgo-terminals.php';
ZIPASGO_WC_Terminals::init();

if (is_admin()) {
    require_once $zipasgo_wc_shipping_path . 'includes/class-zipasgo-shipments-admin.php';
    ZIPASGO_WC_Shipments_Admin::init();
}

register_deactivation_hook(__FILE__, array('ZIPASGO_WC_Shipments', 'unschedule'));
register_deactivation_hook(__FILE__, array('ZIPASGO_WC_Terminals', 'unschedule'));

/**
 * Updates from the public GitHub repository named in the Update URI header.
 */
require_once $zipasgo_wc_shipping_path . 'includes/class-zipasgo-updater.php';
ZIPASGO_WC_Updater::init(__FILE__);

/**
 * Ensures admin settings and form component classes are available when shipping settings are built or during AJAX requests.
 */
$zipasgo_wc_load_admin_settings = static function (): bool {
    $components_file = plugin_dir_path(__FILE__) . 'includes/class-zipasgo-form-components.php';
    if (! class_exists('ZIPASGO_WC_Form_Components') && is_readable($components_file)) {
        require_once $components_file;
    }

    if (! class_exists('ZIPASGO_WC_Admin_Settings')) {
        $settings_file = plugin_dir_path(__FILE__) . 'includes/class-zipasgo-admin-settings.php';
        if (is_readable($settings_file)) {
            require_once $settings_file;
        }
    }

    return class_exists('ZIPASGO_WC_Admin_Settings');
};

if (is_admin()) {
    $zipasgo_wc_init_admin = static function () use ($zipasgo_wc_load_admin_settings) {
        if ($zipasgo_wc_load_admin_settings()) {
            new ZIPASGO_WC_Admin_Settings();
        }
    };

    if (did_action('init')) {
        $zipasgo_wc_init_admin();
    } else {
        add_action('init', $zipasgo_wc_init_admin);
    }
}

/**
 * Adds a carrier-specific subsection under WooCommerce > Settings > Shipping.
 *
 * @param array<string, string> $sections Existing shipping sections.
 * @return array<string, string>
 */
add_filter('woocommerce_get_sections_shipping', static function ($sections) {
    $sections[ZIPASGO_WC_Variant_Config::settings_page_id()] = sprintf(
        __('%s Carrier', 'zipasgo-woocommerce-shipping'),
        ZIPASGO_WC_Variant_Config::carrier_name()
    );

    return $sections;
});

/**
 * Renders carrier global settings in the variant shipping subsection.
 *
 * @param array<int, array<string, mixed>> $settings Existing settings.
 * @param string $current_section Current shipping section slug.
 * @return array<int, array<string, mixed>>
 */
add_filter('woocommerce_get_settings_shipping', static function ($settings, $current_section) use ($zipasgo_wc_load_admin_settings) {
    if ($current_section !== ZIPASGO_WC_Variant_Config::settings_page_id()) {
        return $settings;
    }

    if (! $zipasgo_wc_load_admin_settings()) {
        return $settings;
    }

    $admin_settings = new ZIPASGO_WC_Admin_Settings();

    return $admin_settings->get_settings();
}, 10, 2);
