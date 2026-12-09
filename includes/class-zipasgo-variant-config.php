<?php

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Variant configuration for single-carrier plugin builds.
 *
 * Each generated plugin variant should override these values so multiple
 * variants can run side-by-side without collisions.
 */
class ZIPASGO_WC_Variant_Config
{
    /**
     * Returns variant slug.
     */
    public static function slug(): string
    {
        return 'zipasgo';
    }

    /**
     * Returns WooCommerce shipping method ID for this variant.
     */
    public static function method_id(): string
    {
        return 'zipasgo_dynamic';
    }

    /**
     * Returns human-readable carrier name.
     */
    public static function carrier_name(): string
    {
        return 'ZipasGo';
    }

    /**
     * Returns provider class name for this variant.
     */
    public static function service_provider_class(): string
    {
        return 'ZIPASGO_WC_Service_Provider';
    }

    /**
     * Returns expected service provider interface class name for this variant.
     */
    public static function service_provider_interface_class(): string
    {
        return 'ZIPASGO_WC_Service_Provider_Interface';
    }

    /**
     * Returns service provider class file path relative to plugin root.
     */
    public static function service_provider_file(): string
    {
        return 'includes/class-zipasgo-service-provider.php';
    }

    /**
     * Returns base option prefix for variant-global settings.
     */
    public static function option_prefix(): string
    {
        return 'zipasgo';
    }

    /**
     * Returns WooCommerce settings page ID.
     */
    public static function settings_page_id(): string
    {
        return 'zipasgo_carrier_settings';
    }

    /**
     * Returns WooCommerce logger source.
     */
    public static function logger_source(): string
    {
        return 'zipasgo-shipping';
    }

    /**
     * Whether the variant exposes the credential-testing control.
     */
    public static function supports_credentials_test(): bool
    {
        return true;
    }

    /**
     * Whether the carrier accepts cash on delivery. When false, no shipment or label is created for COD orders.
     */
    public static function supports_cash_on_delivery(): bool
    {
        return true;
    }

    /**
     * Public tracking page for a carrier number; %s is replaced by the number. '' when there is none.
     */
    public static function tracking_url_template(): string
    {
        return 'https://my.zipasgo.com/tracking/%s';
    }

    /**
     * Returns variant-defined settings field definitions.
     *
     * Each entry supports keys such as:
     * - key (required)
     * - title, type, default, description, desc_tip, label, custom_attributes
     *
     * @return array<int, array<string, mixed>>
     */
    public static function defined_settings_fields(): array
    {
        return         array (
          0 => 
          array (
            'key' => 'api_key',
            'title' => 'API Key',
            'type' => 'password',
            'default' => '',
            'desc_tip' => true,
            'description' => 'The API key from your ZipasGo account. Ask ZipasGo if you do not have one.',
          ),
          1 => 
          array (
            'key' => 'api_prefix',
            'title' => 'API Prefix',
            'type' => 'text',
            'default' => '',
            'desc_tip' => true,
            'description' => 'Your ZipasGo client prefix, sent as the importer identifier. Leave empty unless ZipasGo gave you one.',
          ),
          2 => 
          array (
            'key' => 'sender_phone',
            'title' => 'Sender Phone',
            'type' => 'text',
            'default' => '',
            'description' => 'Phone number of the pickup (store) address, e.g. +37060000000. Required by ZipasGo to create shipments.',
          ),
          3 => 
          array (
            'key' => 'service_rules',
            'title' => 'Service Rules',
            'type' => 'zipasgo_wc_service_rules',
            'default' => '[]',
            'description' => 'Configure service availability by country and custom pricing per service.',
          ),
          4 => 
          array (
            'key' => 'price_with_vat',
            'title' => 'Prices With VAT',
            'type' => 'checkbox',
            'default' => 'no',
            'label' => 'Use the API price with VAT (total_price_with_vat).',
            'description' => 'Leave off when WooCommerce adds tax to shipping itself; the API price without VAT is used then.',
          ),
          5 => 
          array (
            'key' => 'insurance',
            'title' => 'Insurance',
            'type' => 'checkbox',
            'default' => 'no',
            'label' => 'Insure each parcel up to the value of the goods.',
            'description' => 'ZipasGo picks the cover tier that fits the value (for example up to 500 EUR) and adds its price to the offer, so checkout prices include it. Cover up to 50-200 EUR, depending on the service, is free and always applies.',
          ),
          6 => 
          array (
            'key' => 'cod_fee',
            'title' => 'Cash On Delivery Fee',
            'type' => 'select',
            'default' => 'customer',
            'options' => 
            array (
              'customer' => 'The customer pays it, as a fee at checkout',
              'shop' => 'The shop pays it',
            ),
            'description' => 'Cash on delivery is offered only with the services ZipasGo can collect cash for, at the address and order total. ZipasGo charges extra for it, for example 1 EUR. Switch on the WooCommerce "Cash on delivery" payment method to offer it.',
          ),
          7 => 
          array (
            'key' => 'terminals',
            'title' => 'Parcel Machines',
            'type' => 'checkbox',
            'default' => 'no',
            'label' => 'Let customers choose a parcel machine on a map at checkout.',
            'description' => 'For services that deliver to parcel machines (InPost, Omniva, LP Express, Venipak). The customer must choose one before ordering. ZipasGo has not yet confirmed how a shipment names the parcel machine, so these orders are not sent to ZipasGo: create their shipments in your ZipasGo account.',
          ),
          8 => 
          array (
            'key' => 'tracking_interval',
            'title' => 'Tracking Interval (hours)',
            'type' => 'number',
            'default' => 2,
            'description' => 'How often tracking is refreshed for shipments that are not delivered yet (1-24). Uses the WooCommerce scheduler; on quiet sites, run wp-cron from a server cron job.',
            'custom_attributes' => 
            array (
              'step' => '1',
              'min' => '1',
              'max' => '24',
            ),
          ),
          9 => 
          array (
            'key' => 'complete_on_delivery',
            'title' => 'Complete On Delivery',
            'type' => 'checkbox',
            'default' => 'no',
            'label' => 'Mark processing orders as Completed when every package is delivered.',
            'description' => '',
          ),
          10 => 
          array (
            'key' => 'debug',
            'title' => 'Debug Logging',
            'type' => 'checkbox',
            'default' => 'no',
            'label' => 'Log every API request and response to WooCommerce logs.',
            'description' => 'For troubleshooting only. Errors are always logged. Names, emails, phone numbers and street addresses are masked. Log source: zipasgo-shipping',
          ),
          11 => 
          array (
            'key' => 'auto_update',
            'title' => 'Automatic Updates',
            'type' => 'checkbox',
            'default' => 'yes',
            'label' => 'Install new versions of this plugin automatically.',
            'description' => 'WordPress looks for a new release twice a day and installs it in the background. Turn off to update by hand from the Plugins screen.',
          ),
        );
    }

    /**
     * Translated title, label and description of each settings field, keyed by field key.
     * Written by the generator with __() calls; used on the settings page only.
     *
     * @return array<string, array<string, string>>
     */
    public static function settings_field_texts(): array
    {
        return array(
            'api_key' => array(
                'title' => __('API Key', 'zipasgo-woocommerce-shipping'),
                'description' => __('The API key from your ZipasGo account. Ask ZipasGo if you do not have one.', 'zipasgo-woocommerce-shipping'),
            ),
            'api_prefix' => array(
                'title' => __('API Prefix', 'zipasgo-woocommerce-shipping'),
                'description' => __('Your ZipasGo client prefix, sent as the importer identifier. Leave empty unless ZipasGo gave you one.', 'zipasgo-woocommerce-shipping'),
            ),
            'sender_phone' => array(
                'title' => __('Sender Phone', 'zipasgo-woocommerce-shipping'),
                'description' => __('Phone number of the pickup (store) address, e.g. +37060000000. Required by ZipasGo to create shipments.', 'zipasgo-woocommerce-shipping'),
            ),
            'service_rules' => array(
                'title' => __('Service Rules', 'zipasgo-woocommerce-shipping'),
                'description' => __('Configure service availability by country and custom pricing per service.', 'zipasgo-woocommerce-shipping'),
            ),
            'price_with_vat' => array(
                'title' => __('Prices With VAT', 'zipasgo-woocommerce-shipping'),
                'label' => __('Use the API price with VAT (total_price_with_vat).', 'zipasgo-woocommerce-shipping'),
                'description' => __('Leave off when WooCommerce adds tax to shipping itself; the API price without VAT is used then.', 'zipasgo-woocommerce-shipping'),
            ),
            'insurance' => array(
                'title' => __('Insurance', 'zipasgo-woocommerce-shipping'),
                'label' => __('Insure each parcel up to the value of the goods.', 'zipasgo-woocommerce-shipping'),
                'description' => __('ZipasGo picks the cover tier that fits the value (for example up to 500 EUR) and adds its price to the offer, so checkout prices include it. Cover up to 50-200 EUR, depending on the service, is free and always applies.', 'zipasgo-woocommerce-shipping'),
            ),
            'cod_fee' => array(
                'title' => __('Cash On Delivery Fee', 'zipasgo-woocommerce-shipping'),
                'description' => __('Cash on delivery is offered only with the services ZipasGo can collect cash for, at the address and order total. ZipasGo charges extra for it, for example 1 EUR. Switch on the WooCommerce "Cash on delivery" payment method to offer it.', 'zipasgo-woocommerce-shipping'),
                'options' => array(
                    'customer' => __('The customer pays it, as a fee at checkout', 'zipasgo-woocommerce-shipping'),
                    'shop' => __('The shop pays it', 'zipasgo-woocommerce-shipping'),
                ),
            ),
            'terminals' => array(
                'title' => __('Parcel Machines', 'zipasgo-woocommerce-shipping'),
                'label' => __('Let customers choose a parcel machine on a map at checkout.', 'zipasgo-woocommerce-shipping'),
                'description' => __('For services that deliver to parcel machines (InPost, Omniva, LP Express, Venipak). The customer must choose one before ordering. ZipasGo has not yet confirmed how a shipment names the parcel machine, so these orders are not sent to ZipasGo: create their shipments in your ZipasGo account.', 'zipasgo-woocommerce-shipping'),
            ),
            'tracking_interval' => array(
                'title' => __('Tracking Interval (hours)', 'zipasgo-woocommerce-shipping'),
                'description' => __('How often tracking is refreshed for shipments that are not delivered yet (1-24). Uses the WooCommerce scheduler; on quiet sites, run wp-cron from a server cron job.', 'zipasgo-woocommerce-shipping'),
            ),
            'complete_on_delivery' => array(
                'title' => __('Complete On Delivery', 'zipasgo-woocommerce-shipping'),
                'label' => __('Mark processing orders as Completed when every package is delivered.', 'zipasgo-woocommerce-shipping'),
            ),
            'debug' => array(
                'title' => __('Debug Logging', 'zipasgo-woocommerce-shipping'),
                'label' => __('Log every API request and response to WooCommerce logs.', 'zipasgo-woocommerce-shipping'),
                'description' => __('For troubleshooting only. Errors are always logged. Names, emails, phone numbers and street addresses are masked. Log source: zipasgo-shipping', 'zipasgo-woocommerce-shipping'),
            ),
            'auto_update' => array(
                'title' => __('Automatic Updates', 'zipasgo-woocommerce-shipping'),
                'label' => __('Install new versions of this plugin automatically.', 'zipasgo-woocommerce-shipping'),
                'description' => __('WordPress looks for a new release twice a day and installs it in the background. Turn off to update by hand from the Plugins screen.', 'zipasgo-woocommerce-shipping'),
            ),
        );
    }

    /**
     * Returns variant-scoped hook name.
     */
    public static function hook(string $name): string
    {
        return sprintf('%s_wc_%s', self::slug(), $name);
    }

    /**
     * Builds option key from base prefix.
     */
    public static function option_key(string $key): string
    {
        return sprintf('%s_%s', self::option_prefix(), $key);
    }

    /**
     * Returns global carrier settings with defaults.
     *
     * @return array<string, mixed>
     */
    public static function carrier_settings(): array
    {
        $settings = array();

        foreach (self::defined_settings_fields() as $field) {
            if (! is_array($field) || ! isset($field['key'])) {
                continue;
            }

            $key = (string) $field['key'];
            if ($key === '') {
                continue;
            }

            $default = $field['default'] ?? '';
            $settings[$key] = get_option(self::option_key($key), $default);
        }

        return $settings;
    }
}
