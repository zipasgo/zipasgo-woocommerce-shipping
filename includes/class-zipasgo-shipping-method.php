<?php

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Dynamic shipping method that displays live API offers on checkout.
 */
class ZIPASGO_WC_Shipping_Method extends WC_Shipping_Method
{
    /**
    * @var ZIPASGO_WC_Service_Provider_Interface|null
     */
    protected $service_provider = null;

    /**
     * Constructor.
     *
     * @param int $instance_id Shipping zone instance ID.
     */
    public function __construct($instance_id = 0)
    {
        $this->id = ZIPASGO_WC_Variant_Config::method_id();
        $this->instance_id = absint($instance_id);
        $this->method_title = sprintf(
            __('%s Dynamic Shipping', 'zipasgo-woocommerce-shipping'),
            ZIPASGO_WC_Variant_Config::carrier_name()
        );
        $this->method_description = __('Fetches carrier offers from external API and shows them at checkout.', 'zipasgo-woocommerce-shipping');
        $this->supports = array(
            'shipping-zones',
            'instance-settings',
        );

        $this->init();
    }

    /**
     * Initialize settings and hooks.
     */
    public function init()
    {
        $this->init_form_fields();
        $this->init_settings();

        $this->enabled = $this->get_option('enabled', 'yes');
        $this->title = $this->get_option('title', __('Shipping', 'zipasgo-woocommerce-shipping'));

        add_action('woocommerce_update_options_shipping_' . $this->id, array($this, 'process_admin_options'));
    }

    /**
     * Admin settings fields.
     */
    public function init_form_fields()
    {
        $this->instance_form_fields = array(
            'enabled' => array(
                'title'   => __('Enable/Disable', 'zipasgo-woocommerce-shipping'),
                'type'    => 'checkbox',
                'label'   => __('Enable this shipping method', 'zipasgo-woocommerce-shipping'),
                'default' => 'yes',
            ),
            'title' => array(
                'title'       => __('Method Title', 'zipasgo-woocommerce-shipping'),
                'type'        => 'text',
                'description' => __('Name of this method in the shipping zone list. Checkout shows each ZipasGo service under its own name.', 'zipasgo-woocommerce-shipping'),
                'default'     => __('Shipping', 'zipasgo-woocommerce-shipping'),
                'desc_tip'    => true,
            ),
            'class_rule' => array(
                'title'       => __('Shipping classes', 'zipasgo-woocommerce-shipping'),
                'type'        => 'select',
                'default'     => 'any',
                'options'     => array(
                    'any'      => __('Show for all products', 'zipasgo-woocommerce-shipping'),
                    'all'      => __('Show only if every product has one of the classes below', 'zipasgo-woocommerce-shipping'),
                    'some'     => __('Show if at least one product has one of the classes below', 'zipasgo-woocommerce-shipping'),
                    'excluded' => __('Hide if any product has one of the classes below', 'zipasgo-woocommerce-shipping'),
                ),
                'description' => __('Products are checked by their shipping class (variations use their own class, or the parent product\'s).', 'zipasgo-woocommerce-shipping'),
                'desc_tip'    => true,
            ),
            'shipping_classes' => array(
                'title'             => __('Classes', 'zipasgo-woocommerce-shipping'),
                'type'              => 'multiselect',
                'class'             => 'wc-enhanced-select',
                'default'           => array(),
                'options'           => $this->shipping_class_options(),
                'description'       => __('Used by the Shipping classes rule above.', 'zipasgo-woocommerce-shipping'),
                'desc_tip'          => true,
                'custom_attributes' => array(
                    'data-placeholder' => __('Choose shipping classes', 'zipasgo-woocommerce-shipping'),
                ),
            ),
        );
    }

    /**
     * Shipping classes for the settings field, plus "No shipping class".
     *
     * @return array<string, string>
     */
    protected function shipping_class_options(): array
    {
        $options = array();
        if (function_exists('WC') && WC()->shipping()) {
            foreach (WC()->shipping()->get_shipping_classes() as $class) {
                if (is_object($class) && isset($class->term_id, $class->name)) {
                    $options[(string) $class->term_id] = (string) $class->name;
                }
            }
        }
        $options['0'] = __('No shipping class', 'zipasgo-woocommerce-shipping');

        return $options;
    }

    /**
     * Hides the method when the cart does not meet the Shipping classes rule.
     *
     * @param array $package WooCommerce package data.
     */
    public function is_available($package)
    {
        if (! $this->matches_shipping_classes(is_array($package) ? $package : array())) {
            return false;
        }

        return parent::is_available($package);
    }

    /**
     * @param array<string, mixed> $package
     */
    protected function matches_shipping_classes(array $package): bool
    {
        $rule = (string) $this->get_option('class_rule', 'any');
        $selected = array_map('strval', (array) $this->get_option('shipping_classes', array()));
        if ($rule === 'any' || ! in_array($rule, array('all', 'some', 'excluded'), true) || $selected === array()) {
            return true;
        }

        $matched = 0;
        $total = 0;
        $contents = isset($package['contents']) && is_array($package['contents']) ? $package['contents'] : array();
        foreach ($contents as $line) {
            $product = is_array($line) && isset($line['data']) ? $line['data'] : null;
            if (! $product instanceof WC_Product || ! $product->needs_shipping()) {
                continue;
            }
            $total++;
            if (in_array((string) (int) $product->get_shipping_class_id(), $selected, true)) {
                $matched++;
            }
        }

        if ($rule === 'excluded') {
            return $matched === 0;
        }
        if ($rule === 'all') {
            return $total > 0 && $matched === $total;
        }

        return $matched > 0;
    }

    /**
     * Calculate and register rates for checkout.
     *
     * @param array $package WooCommerce package data.
     */
    public function calculate_shipping($package = array())
    {
        if ('yes' !== $this->enabled) {
            return;
        }

        $carrier_settings = ZIPASGO_WC_Variant_Config::carrier_settings();
        $api_key = isset($carrier_settings['api_key']) ? (string) $carrier_settings['api_key'] : '';

        if ($api_key === '') {
            $this->log_error('API key is missing.');
            return;
        }

        // Wait until the shopper has entered enough of the address; asking earlier only produces API errors.
        if (! $this->is_destination_complete($package)) {
            return;
        }

        try {
            $offers = $this->get_cached_offers($package, $carrier_settings);
            $markup = isset($carrier_settings['additional_price']) ? (float) $carrier_settings['additional_price'] : 0.0;
            $service_rules = $this->get_service_rules($carrier_settings);
            $destination_country = isset($package['destination']['country'])
                ? strtoupper((string) $package['destination']['country'])
                : '';

            $hide_unruled = $this->has_configured_rules($service_rules);
            // Services that can collect cash for this cart (empty when the COD payment method is off).
            $cod_offers = ZIPASGO_WC_Variant_Config::supports_cash_on_delivery()
                ? ZIPASGO_WC_Cash_On_Delivery::checkout_offers($this->get_service_provider(), $package, $carrier_settings, $offers)
                : array();
            $check_cod = ZIPASGO_WC_Variant_Config::supports_cash_on_delivery() && ZIPASGO_WC_Cash_On_Delivery::gateway_enabled();
            $used_rate_ids = array();
            foreach ($this->one_offer_per_service_code($offers) as $index => $offer) {
                $label = isset($offer['label']) ? (string) $offer['label'] : '';
                $base_cost = isset($offer['cost']) ? (float) $offer['cost'] : null;

                if ($label === '' || $base_cost === null) {
                    continue;
                }

                $service_name = isset($offer['service_name']) ? (string) $offer['service_name'] : $label;
                $offer_key = $this->get_offer_rule_key($offer, $index);
                $rule = $this->resolve_service_rule($offer_key, $service_rules);

                // A service the admin has not reviewed yet (added by the API after the last credentials test) stays hidden.
                if ($rule === null && $hide_unruled) {
                    continue;
                }

                if ($rule !== null) {
                    if (! $this->is_rule_enabled($rule)) {
                        continue;
                    }

                    if (! $this->is_country_allowed_for_rule($destination_country, $rule)) {
                        continue;
                    }
                }

                $final_cost = $this->calculate_final_cost($base_cost, $markup, $rule);
                $offer_id = isset($offer['id']) && (string) $offer['id'] !== ''
                    ? sanitize_title((string) $offer['id'])
                    : 'offer-' . (int) $index;

                $rate_id = $offer_id;
                if (isset($used_rate_ids[$rate_id])) {
                    $rate_id .= '-' . (int) $index;
                }
                $used_rate_ids[$rate_id] = true;

                // Original-case API code, sent back as service_code when the shipment is created.
                $service_code = isset($offer['service_code']) && (string) $offer['service_code'] !== ''
                    ? (string) $offer['service_code']
                    : (isset($offer['id']) ? (string) $offer['id'] : '');

                $rate = array(
                    'id'        => $this->id . ':' . $rate_id,
                    'label'     => $label,
                    'cost'      => $final_cost,
                    'meta_data' => array(
                        'carrier_offer_id' => $offer_id,
                        'carrier_service_code' => $service_code,
                        'carrier_service_name' => $service_name,
                        'carrier_base_cost' => $base_cost,
                        'carrier_rule_key' => $offer_key,
                        'carrier_pricing_type' => $rule['pricing_type'] ?? 'additional_fixed',
                        'carrier_pricing_value' => isset($rule['price']) ? (float) $rule['price'] : $markup,
                    ),
                );
                // Whether this price includes insurance: the shipment is created the same way, whatever the
                // Insurance setting is by then.
                if (isset($offer['use_liability'])) {
                    $rate['meta_data']['carrier_use_liability'] = $offer['use_liability'] ? 'yes' : 'no';
                }
                // Cover tier the carrier priced in (Insurance setting); kept for the order page.
                if (! empty($offer['insurance']['name'])) {
                    $rate['meta_data']['carrier_insurance'] = (string) $offer['insurance']['name'];
                    $rate['meta_data']['carrier_insurance_price'] = (float) ($offer['insurance']['price'] ?? 0);
                }

                // Delivery to a parcel machine: the list the customer picks from at checkout.
                if (class_exists('ZIPASGO_WC_Terminals')) {
                    $terminal_set = ZIPASGO_WC_Terminals::set_for_service($service_code, $service_name);
                    if ($terminal_set !== '') {
                        $rate['meta_data'][ZIPASGO_WC_Terminals::RATE_META] = $terminal_set;
                    }
                }

                // Whether cash on delivery can be paid with this service, and the carrier's extra charge for it.
                if ($check_cod) {
                    $cod = $cod_offers[strtolower($service_code)] ?? null;
                    $rate['meta_data'][ZIPASGO_WC_Cash_On_Delivery::RATE_COD] = $cod !== null ? 'yes' : 'no';
                    if ($cod !== null) {
                        $rate['meta_data'][ZIPASGO_WC_Cash_On_Delivery::RATE_COD_FEE] = round(max(0.0, $cod['cost'] - $base_cost), 2);
                    }
                }

                $this->add_rate($rate);
            }
        } catch (Throwable $e) {
            $this->log_error('Failed to fetch offers: ' . $e->getMessage());
        }
    }

    /**
     * Keeps one offer per service code: the cheapest.
     *
     * The API reuses codes for different services (S15 = DHL DE, DHL DE 2, DHL Connect, ...) and a shipment
     * can only name the code, so the shopper must not choose between them: the carrier decides which one is
     * booked. The cheapest offer is shown under its own name; after booking, the service the carrier actually
     * used is compared with it (see the shipments class).
     *
     * @param array<int, array<string, mixed>> $offers
     * @return array<int, array<string, mixed>>
     */
    protected function one_offer_per_service_code(array $offers): array
    {
        $kept = array();
        $position = array();

        foreach (array_values($offers) as $index => $offer) {
            if (! is_array($offer)) {
                continue;
            }

            $code = isset($offer['service_code']) && (string) $offer['service_code'] !== ''
                ? strtolower((string) $offer['service_code'])
                : 'offer-' . $index;
            $cost = isset($offer['cost']) ? (float) $offer['cost'] : INF;

            if (! isset($position[$code])) {
                $position[$code] = count($kept);
                $kept[] = $offer;
                continue;
            }

            $current = $kept[$position[$code]];
            if ($cost < (isset($current['cost']) ? (float) $current['cost'] : INF)) {
                $kept[$position[$code]] = $offer;
            }
        }

        return (array) apply_filters(ZIPASGO_WC_Variant_Config::hook('offers_per_code'), $kept, $offers);
    }

    /**
     * True when the destination has a country and, where the country uses one, a postcode.
     *
     * @param array<string, mixed> $package
     */
    protected function is_destination_complete(array $package): bool
    {
        $destination = isset($package['destination']) && is_array($package['destination']) ? $package['destination'] : array();
        $country = strtoupper(trim((string) ($destination['country'] ?? '')));
        $complete = $country !== '';

        if ($complete) {
            $locale = function_exists('WC') && WC()->countries ? WC()->countries->get_country_locale() : array();
            $postcode = isset($locale[$country]['postcode']) && is_array($locale[$country]['postcode']) ? $locale[$country]['postcode'] : array();
            $needs_postcode = empty($postcode['hidden']) && (! isset($postcode['required']) || false !== $postcode['required']);

            $postcode_value = trim((string) ($destination['postcode'] ?? ''));
            if ($needs_postcode && $postcode_value === '') {
                $complete = false;
            } elseif ($postcode_value !== '' && ! self::is_valid_postcode($postcode_value, $country)) {
                $complete = false; // Half-typed or mistyped postcode: no point asking for prices yet.
            }
        }

        return (bool) apply_filters(ZIPASGO_WC_Variant_Config::hook('destination_complete'), $complete, $package);
    }

    /**
     * WooCommerce's postcode check, plus the Baltic formats it does not know (LT 5, LV 4, EE 5 digits,
     * with an optional country prefix such as LT-09308).
     */
    protected static function is_valid_postcode(string $postcode, string $country): bool
    {
        $digits = array('LT' => 5, 'LV' => 4, 'EE' => 5);
        if (isset($digits[$country])) {
            return (bool) preg_match('/^(?:' . $country . '[\s-]?)?\d{' . $digits[$country] . '}$/i', trim($postcode));
        }

        return ! class_exists('WC_Validation') || WC_Validation::is_postcode($postcode, $country);
    }

    /**
     * Returns offers, reusing an identical request's answer for a few minutes.
     *
     * @param array<string, mixed> $package
     * @param array<string, mixed> $carrier_settings
     * @return array<int, array<string, mixed>>
     */
    protected function get_cached_offers(array $package, array $carrier_settings): array
    {
        $provider = $this->get_service_provider();
        $ttl = (int) apply_filters(ZIPASGO_WC_Variant_Config::hook('offers_cache_ttl'), 10 * MINUTE_IN_SECONDS, $package);
        if ($ttl <= 0) {
            return $provider->get_offers($package, $carrier_settings);
        }

        $contents = array();
        $items = isset($package['contents']) && is_array($package['contents']) ? $package['contents'] : array();
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            $product = isset($item['data']) && is_object($item['data']) && method_exists($item['data'], 'get_id') ? $item['data'] : null;
            $contents[] = array(
                $product ? $product->get_id() : (int) ($item['product_id'] ?? 0),
                (int) ($item['quantity'] ?? 1),
                round((float) ($item['line_total'] ?? 0), 2),
                $product && method_exists($product, 'get_date_modified') && $product->get_date_modified() ? $product->get_date_modified()->getTimestamp() : 0,
            );
        }

        $settings_for_key = $carrier_settings;
        unset($settings_for_key['service_rules'], $settings_for_key['debug']);

        $key = 'zipasgo_wc_offers_' . md5((string) wp_json_encode(array(
            2, // Cache format: offers carry use_liability.
            $package['destination'] ?? array(),
            $contents,
            $settings_for_key,
            function_exists('wc_get_base_location') ? wc_get_base_location() : array(),
            function_exists('WC') && WC()->countries ? array(WC()->countries->get_base_postcode(), WC()->countries->get_base_city(), WC()->countries->get_base_address()) : array(),
            function_exists('get_woocommerce_currency') ? get_woocommerce_currency() : '',
        )));

        $cached = get_transient($key);
        if (is_array($cached)) {
            return $cached;
        }

        $offers = $provider->get_offers($package, $carrier_settings);
        if ($offers !== array()) {
            set_transient($key, $offers, $ttl);
        }

        return $offers;
    }

    /**
     * True once the admin has saved at least one service rule (after a credentials test).
     *
     * @param array<string, array<string, mixed>> $service_rules
     */
    protected function has_configured_rules(array $service_rules): bool
    {
        foreach ($service_rules as $rule) {
            if (is_array($rule) && empty($rule['deleted'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $carrier_settings
     * @return array<string, array<string, mixed>>
     */
    protected function get_service_rules(array $carrier_settings): array
    {
        if (! isset($carrier_settings['service_rules'])) {
            return array();
        }

        $raw = $carrier_settings['service_rules'];
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return $decoded;
            }

            return array();
        }

        return is_array($raw) ? $raw : array();
    }

    /**
     * @param array<string, mixed> $offer
     */
    protected function get_offer_rule_key(array $offer, int $index): string
    {
        if (isset($offer['id']) && (string) $offer['id'] !== '') {
            return sanitize_title((string) $offer['id']);
        }

        if (isset($offer['code']) && (string) $offer['code'] !== '') {
            return sanitize_title((string) $offer['code']);
        }

        if (isset($offer['label']) && (string) $offer['label'] !== '') {
            return sanitize_title((string) $offer['label']);
        }

        return 'offer-' . (int) $index;
    }

    /**
     * @param array<string, array<string, mixed>> $service_rules
     * @return array<string, mixed>|null
     */
    protected function resolve_service_rule(string $offer_key, array $service_rules): ?array
    {
        if ($offer_key === '') {
            return null;
        }

        if (isset($service_rules[$offer_key]) && is_array($service_rules[$offer_key])) {
            return $service_rules[$offer_key];
        }

        foreach ($service_rules as $rule_key => $rule_value) {
            if (is_array($rule_value) && sanitize_title((string) $rule_key) === $offer_key) {
                return $rule_value;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $rule
     */
    protected function is_rule_enabled(array $rule): bool
    {
        return empty($rule['deleted']) && isset($rule['enabled']) && true === (bool) $rule['enabled'];
    }

    /**
     * @param array<string, mixed> $rule
     */
    protected function is_country_allowed_for_rule(string $destination_country, array $rule): bool
    {
        if (! isset($rule['allowed_countries']) || ! is_array($rule['allowed_countries'])) {
            return true;
        }

        if ($destination_country === '') {
            return true;
        }

        $allowed = array_values(array_filter(array_map(static function ($country) {
            return strtoupper((string) $country);
        }, $rule['allowed_countries'])));

        if ($allowed === array()) {
            return true;
        }

        if (in_array('*', $allowed, true)) {
            return true;
        }

        return in_array($destination_country, $allowed, true);
    }

    /**
     * @param array<string, mixed>|null $rule
     */
    protected function calculate_final_cost(float $base_cost, float $fallback_markup, ?array $rule): float
    {
        if ($rule === null) {
            return max(0, $base_cost + $fallback_markup);
        }

        $pricing_type = isset($rule['pricing_type']) ? (string) $rule['pricing_type'] : 'additional_fixed';
        $price_value = isset($rule['price']) ? (float) $rule['price'] : 0.0;

        if ($pricing_type === 'fixed') {
            return max(0, $price_value);
        }

        if ($pricing_type === 'additional_percent') {
            return max(0, $base_cost + (($base_cost * $price_value) / 100));
        }

        return max(0, $base_cost + $price_value);
    }

    /**
     * Creates the configured service provider.
     */
    protected function get_service_provider(): ZIPASGO_WC_Service_Provider_Interface
    {
        if ($this->service_provider instanceof ZIPASGO_WC_Service_Provider_Interface) {
            return $this->service_provider;
        }

        $provider_class = apply_filters(
            ZIPASGO_WC_Variant_Config::hook('service_provider_class'),
            ZIPASGO_WC_Variant_Config::service_provider_class(),
            $this
        );

        if (! is_string($provider_class) || $provider_class === '' || ! class_exists($provider_class)) {
            throw new RuntimeException(sprintf('Service provider class does not exist: %s', (string) $provider_class));
        }

        $provider = new $provider_class();
        if (! $provider instanceof ZIPASGO_WC_Service_Provider_Interface) {
            throw new RuntimeException(sprintf('Service provider class %s must implement %s.', $provider_class, 'ZIPASGO_WC_Service_Provider_Interface'));
        }

        $this->service_provider = $provider;

        return $this->service_provider;
    }

    /**
     * Writes debug logs only when enabled.
     */
    protected function log_error(string $message): void
    {
        $settings = ZIPASGO_WC_Variant_Config::carrier_settings();
        if (! isset($settings['debug']) || 'yes' !== $settings['debug']) {
            return;
        }

        if (function_exists('wc_get_logger')) {
            wc_get_logger()->error($message, array('source' => ZIPASGO_WC_Variant_Config::logger_source()));
        }
    }
}
