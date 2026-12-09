<?php

if (! defined('ABSPATH')) {
    exit;
}

/**
 * WooCommerce settings section config for variant-global carrier credentials and tuning.
 */
class ZIPASGO_WC_Admin_Settings
{
    /**
     * @var bool
     */
    private static $hooks_registered = false;

    /**
     * @var string
     */
    public $id;

    /**
     * @var string
     */
    public $label;

    public function __construct()
    {
        $this->id    = ZIPASGO_WC_Variant_Config::settings_page_id();
        $this->label = sprintf(
            __('%s Carrier', 'zipasgo-woocommerce-shipping'),
            ZIPASGO_WC_Variant_Config::carrier_name()
        );

        if (! self::$hooks_registered) {
            add_action('woocommerce_admin_field_zipasgo_wc_text', array('ZIPASGO_WC_Form_Components', 'render_text'));
            add_action('woocommerce_admin_field_zipasgo_wc_password', array('ZIPASGO_WC_Form_Components', 'render_password'));
            add_action('woocommerce_admin_field_zipasgo_wc_number', array('ZIPASGO_WC_Form_Components', 'render_number'));
            add_action('woocommerce_admin_field_zipasgo_wc_price', array('ZIPASGO_WC_Form_Components', 'render_number'));
            add_action('woocommerce_admin_field_zipasgo_wc_checkbox', array('ZIPASGO_WC_Form_Components', 'render_checkbox'));
            add_action('woocommerce_admin_field_zipasgo_wc_select', array('ZIPASGO_WC_Form_Components', 'render_select'));
            add_action('woocommerce_admin_field_zipasgo_wc_service_rules', array($this, 'render_service_rules_field'));
            add_action('woocommerce_admin_field_zipasgo_wc_credentials_test', array($this, 'render_credentials_test_field'));
            add_action('woocommerce_admin_field_zipasgo_wc_terminals_status', array('ZIPASGO_WC_Terminals', 'render_status_field'));
            add_filter(
                'woocommerce_admin_settings_sanitize_option_' . ZIPASGO_WC_Variant_Config::option_key('service_rules'),
                array($this, 'sanitize_service_rules_option'),
                10,
                3
            );
            add_action(
                'woocommerce_update_options_shipping_' . ZIPASGO_WC_Variant_Config::settings_page_id(),
                array($this, 'persist_service_rules_option'),
                20
            );
            add_filter('woocommerce_admin_settings_sanitize_option', array($this, 'sanitize_field'), 10, 3);
            add_action(
                'wp_ajax_' . ZIPASGO_WC_Variant_Config::hook('test_credentials'),
                array($this, 'test_credentials')
            );

            self::$hooks_registered = true;
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function get_settings()
    {
        $carrier_name = ZIPASGO_WC_Variant_Config::carrier_name();

        $settings = array(
            array(
                'title' => sprintf(__('%s Settings', 'zipasgo-woocommerce-shipping'), $carrier_name),
                'type'  => 'title',
                'id'    => ZIPASGO_WC_Variant_Config::option_key('settings_section'),
                /* translators: %s: carrier name */
                'desc'  => sprintf(__('These settings apply to %s in every shipping zone.', 'zipasgo-woocommerce-shipping'), $carrier_name),
            ),
        );

        foreach ($this->get_defined_settings_fields() as $field) {
            if (ZIPASGO_WC_Variant_Config::supports_credentials_test() && ($field['id'] ?? '') === ZIPASGO_WC_Variant_Config::option_key('service_rules')) {
                $settings[] = array(
                    'title' => __('Credentials', 'zipasgo-woocommerce-shipping'),
                    'type'  => 'zipasgo_wc_credentials_test',
                    'id'    => ZIPASGO_WC_Variant_Config::option_key('credentials_test'),
                );
            }

            $settings[] = $field;

            // What has been downloaded for the parcel machine picker, under its setting.
            if (($field['id'] ?? '') === ZIPASGO_WC_Variant_Config::option_key('terminals') && class_exists('ZIPASGO_WC_Terminals') && ZIPASGO_WC_Terminals::supported()) {
                $settings[] = array(
                    'type' => 'zipasgo_wc_terminals_status',
                    'id'   => ZIPASGO_WC_Variant_Config::option_key('terminals_status'),
                );
            }
        }

        $settings[] = array(
            'type' => 'sectionend',
            'id'   => ZIPASGO_WC_Variant_Config::option_key('settings_section'),
        );

        if (class_exists('ZIPASGO_WC_Package_Defaults')) {
            $settings = array_merge($settings, ZIPASGO_WC_Package_Defaults::settings_fields());
        }

        return $settings;
    }

    /**
     * Custom settings field renderer for testing unsaved credentials.
     *
     * @param array<string, mixed> $field
     */
    public function render_credentials_test_field($field): void
    {
        ZIPASGO_WC_Form_Components::render_credentials_test(is_array($field) ? $field : array());
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function get_defined_settings_fields()
    {
        $type_map = array(
            'text'     => 'zipasgo_wc_text',
            'password' => 'zipasgo_wc_password',
            'number'   => 'zipasgo_wc_number',
            'price'    => 'zipasgo_wc_price',
            'checkbox' => 'zipasgo_wc_checkbox',
            'select'   => 'zipasgo_wc_select',
        );

        $normalized = array();
        $texts = ZIPASGO_WC_Variant_Config::settings_field_texts();

        foreach (ZIPASGO_WC_Variant_Config::defined_settings_fields() as $field) {
            if (! is_array($field) || empty($field['key']) || empty($field['title'])) {
                continue;
            }

            $key  = (string) $field['key'];
            $type = (string) ($field['type'] ?? 'text');
            if (isset($texts[$key]) && is_array($texts[$key])) {
                $field = array_merge($field, $texts[$key]);
            }

            $setting = array(
                'title'   => (string) $field['title'],
                'id'      => ZIPASGO_WC_Variant_Config::option_key($key),
                'type'    => $type_map[$type] ?? $type,
                'default' => $field['default'] ?? '',
            );

            foreach (array('description', 'desc_tip', 'label', 'options', 'custom_attributes') as $prop) {
                if (isset($field[$prop])) {
                    $setting[$prop] = $field[$prop];
                }
            }

            $normalized[] = $setting;
        }

        return $normalized;
    }

    /**
     * Custom settings field renderer for per-service country and pricing rules.
     *
     * @param array<string, mixed> $field
     */
    public function render_service_rules_field($field): void
    {
        $option_id = isset($field['id']) ? (string) $field['id'] : ZIPASGO_WC_Variant_Config::option_key('service_rules');
        $saved_raw = get_option($option_id, '[]');
        $saved_rules = $this->decode_rules($saved_raw);

        $countries = function_exists('WC') && WC()->countries
            ? WC()->countries->get_countries()
            : array();

        $services = $this->get_active_services_from_rules($saved_rules);

        ZIPASGO_WC_Form_Components::render_service_rules_table(
            is_array($field) ? $field : array(),
            $saved_rules,
            $services,
            $countries
        );
    }

    /**
     * Sanitizes this plugin's own settings fields on save.
     *
     * WooCommerce turns a missing (unticked) value into "no" only for its own checkbox type; for other
     * types a missing value is null and the option is skipped, so an on/off setting could never be
     * switched off. Also keeps numbers in range and checks the sender phone.
     *
     * @param mixed $value
     * @param mixed $option
     * @param mixed $raw_value
     * @return mixed
     */
    public function sanitize_field($value, $option, $raw_value)
    {
        if (! is_array($option) || ! isset($option['id'], $option['type'])) {
            return $value;
        }

        if ($option['type'] === 'zipasgo_wc_select' && isset($option['options']) && is_array($option['options'])) {
            return array_key_exists((string) $value, $option['options']) ? (string) $value : (string) ($option['default'] ?? '');
        }

        if ($option['type'] === 'zipasgo_wc_checkbox') {
            return in_array($raw_value, array('yes', '1', 1, true, 'on'), true) ? 'yes' : 'no';
        }

        if ($option['type'] === 'zipasgo_wc_number' && isset($option['custom_attributes']) && is_array($option['custom_attributes'])) {
            if ($value === null || $value === '') {
                return $option['default'] ?? '';
            }
            $number = (float) $value;
            if (isset($option['custom_attributes']['min']) && $number < (float) $option['custom_attributes']['min']) {
                $number = (float) $option['custom_attributes']['min'];
            }
            if (isset($option['custom_attributes']['max']) && $number > (float) $option['custom_attributes']['max']) {
                $number = (float) $option['custom_attributes']['max'];
            }
            if ((string) $number !== (string) (float) $value && class_exists('WC_Admin_Settings')) {
                $min = $option['custom_attributes']['min'] ?? null;
                $max = $option['custom_attributes']['max'] ?? null;
                if ($min !== null && $max !== null) {
                    /* translators: 1: field title, 2: lowest value, 3: highest value, 4: value saved */
                    $limits = sprintf(__('%1$s must be from %2$s to %3$s; %4$s was saved.', 'zipasgo-woocommerce-shipping'), (string) ($option['title'] ?? ''), (string) $min, (string) $max, (string) $number);
                } elseif ($min !== null) {
                    /* translators: 1: field title, 2: lowest value, 3: value saved */
                    $limits = sprintf(__('%1$s must be at least %2$s; %3$s was saved.', 'zipasgo-woocommerce-shipping'), (string) ($option['title'] ?? ''), (string) $min, (string) $number);
                } else {
                    /* translators: 1: field title, 2: highest value, 3: value saved */
                    $limits = sprintf(__('%1$s must be at most %2$s; %3$s was saved.', 'zipasgo-woocommerce-shipping'), (string) ($option['title'] ?? ''), (string) $max, (string) $number);
                }
                WC_Admin_Settings::add_error($limits);
            }

            return (string) (floor($number) == $number ? (int) $number : $number);
        }

        if ($option['id'] === ZIPASGO_WC_Variant_Config::option_key('sender_phone')) {
            $phone = trim((string) $value);
            if (class_exists('WC_Admin_Settings')) {
                if ($phone === '') {
                    WC_Admin_Settings::add_error(__('Sender Phone is empty. ZipasGo will not create shipments without it.', 'zipasgo-woocommerce-shipping'));
                } elseif (! preg_match('/^\+?[0-9][0-9 ()-]{5,19}$/', $phone)) {
                    WC_Admin_Settings::add_error(__('Sender Phone does not look like a phone number. Use digits with an optional leading +, for example +37060000000.', 'zipasgo-woocommerce-shipping'));
                }
            }

            return $phone;
        }

        return $value;
    }

    /**
     * Sanitizes service rules JSON before saving.
     *
     * @param mixed $value
     * @param mixed $option
     * @param mixed $raw_value
     * @return string
     */
    public function sanitize_service_rules_option($value, $option, $raw_value): string
    {
        $input = is_string($raw_value) ? wp_unslash($raw_value) : $value;

        return (string) wp_json_encode($this->decode_rules($input));
    }

    /**
     * Persists service rules explicitly during WooCommerce settings save.
     */
    public function persist_service_rules_option(): void
    {
        $option_id = ZIPASGO_WC_Variant_Config::option_key('service_rules');
        if (isset($_POST[$option_id])) {
            $raw_value = wp_unslash((string) $_POST[$option_id]);
            update_option($option_id, wp_json_encode($this->decode_rules($raw_value)));
        }
    }

    /**
     * Tests submitted settings and refreshes persisted service rules.
     */
    public function test_credentials(): void
    {
        $action = ZIPASGO_WC_Variant_Config::hook('test_credentials');
        if (! current_user_can('manage_woocommerce')) {
            wp_send_json_error(array('message' => __('You do not have permission to test credentials.', 'zipasgo-woocommerce-shipping')), 403);
        }

        check_ajax_referer($action, 'nonce');
        $settings = $this->submitted_settings();

        try {
            $services = $this->load_available_services($settings);
            $option_id = ZIPASGO_WC_Variant_Config::option_key('service_rules');
            // Start from the rules on the page, so unsaved changes in the table are kept.
            $base = isset($_POST[$option_id]) ? $this->decode_rules(wp_unslash((string) $_POST[$option_id])) : array();
            if ($base === array()) {
                $base = $this->decode_rules(get_option($option_id, '[]'));
            }
            $rules = $this->merge_services_into_rules($base, $services);
            update_option($option_id, wp_json_encode($rules));

            // The browser reloads the page after a successful test, so keep the
            // credentials that were just verified instead of the old saved ones.
            $this->persist_submitted_credentials();

            wp_send_json_success(array(
                'message' => $this->services_loaded_message($services, $rules),
                'rules' => $rules,
            ));
        } catch (Throwable $e) {
            if (function_exists('wc_get_logger')) {
                wc_get_logger()->error('Failed to test credentials: ' . $e->getMessage(), array('source' => ZIPASGO_WC_Variant_Config::logger_source()));
            }

            $message = trim(wp_strip_all_tags($e->getMessage()));
            if ($message === '') {
                $message = __('Unable to verify credentials. Check the values and try again.', 'zipasgo-woocommerce-shipping');
            }

            wp_send_json_error(array('message' => $message));
        }
    }

    /**
     * "100 services in 62 rows": services that share a code are one row in Service Rules.
     */
    private function services_loaded_message(array $services, array $rules): string
    {
        $count = count($services);
        $rows = count(array_filter($rules, static function ($rule) {
            return is_array($rule) && empty($rule['deleted']);
        }));
        if ($rows > 0 && $rows !== $count) {
            return sprintf(
                /* translators: 1: number of services, 2: number of rows in Service Rules */
                _n('%1$d service loaded, shown in %2$d rows: services that share a code are one row.', '%1$d services loaded, shown in %2$d rows: services that share a code are one row.', $count, 'zipasgo-woocommerce-shipping'),
                $count,
                $rows
            );
        }

        return sprintf(_n('%d service loaded.', '%d services loaded.', $count, 'zipasgo-woocommerce-shipping'), $count);
    }

    /**
     * @param mixed $raw
     * @return array<string, array<string, mixed>>
     */
    private function decode_rules($raw): array
    {
        $data = array();

        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $data = $decoded;
            }
        } elseif (is_array($raw)) {
            $data = $raw;
        }

        $normalized = array();
        foreach ($data as $service_code => $rule) {
            if (! is_array($rule)) {
                continue;
            }

            $code = sanitize_title((string) $service_code);
            if ($code === '') {
                continue;
            }

            $pricing_type = isset($rule['pricing_type']) ? (string) $rule['pricing_type'] : 'additional_fixed';
            if (! in_array($pricing_type, array('additional_fixed', 'additional_percent', 'fixed'), true)) {
                $pricing_type = 'additional_fixed';
            }

            $allowed_countries = array();
            if (isset($rule['allowed_countries']) && is_array($rule['allowed_countries'])) {
                foreach ($rule['allowed_countries'] as $country) {
                    $country_code = strtoupper(sanitize_text_field((string) $country));
                    if ($country_code === '*' || $country_code === 'ALL') {
                        $allowed_countries[] = '*';
                        continue;
                    }
                    if ($country_code !== '') {
                        $allowed_countries[] = $country_code;
                    }
                }
            }

            $normalized[$code] = array(
                'enabled' => ! empty($rule['enabled']),
                'allowed_countries' => array_values(array_unique($allowed_countries)),
                'pricing_type' => $pricing_type,
                'price' => isset($rule['price']) ? (float) $rule['price'] : 0.0,
                'deleted' => ! empty($rule['deleted']),
                'code' => isset($rule['code']) ? sanitize_text_field((string) $rule['code']) : $code,
                'name' => isset($rule['name']) ? sanitize_text_field((string) $rule['name']) : $code,
                'services' => isset($rule['services']) && is_array($rule['services'])
                    ? array_values(array_filter(array_map(static function ($name) {
                        return sanitize_text_field((string) $name);
                    }, $rule['services'])))
                    : array(),
            );
        }

        return $normalized;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function load_available_services(?array $settings = null): array
    {
        $provider_class = ZIPASGO_WC_Variant_Config::service_provider_class();
        $provider_class = apply_filters(ZIPASGO_WC_Variant_Config::hook('service_provider_class'), $provider_class, null);

        if (! is_string($provider_class) || $provider_class === '' || ! class_exists($provider_class)) {
            return array();
        }

        $provider = new $provider_class();
        if (! $provider instanceof ZIPASGO_WC_Service_Provider_Interface) {
            return array();
        }

        try {
            $services = $provider->get_available_services($settings ?? ZIPASGO_WC_Variant_Config::carrier_settings());
            if (! is_array($services)) {
                return array();
            }

            return array_values(array_filter($services, static function ($service) {
                return is_array($service);
            }));
        } catch (Throwable $e) {
            if (function_exists('wc_get_logger')) {
                wc_get_logger()->error(
                    'Failed to load available services: ' . $e->getMessage(),
                    array('source' => ZIPASGO_WC_Variant_Config::logger_source())
                );
            }

            throw $e;
        }
    }

    /**
     * Saves the submitted text-like settings (API key, prefix, ...) after a successful credentials test.
     * Checkboxes are left alone: an unchecked box is absent from the request, so absence says nothing.
     */
    private function persist_submitted_credentials(): void
    {
        foreach (ZIPASGO_WC_Variant_Config::defined_settings_fields() as $field) {
            if (! is_array($field) || empty($field['key'])) {
                continue;
            }

            $key = (string) $field['key'];
            $type = (string) ($field['type'] ?? 'text');
            $option_id = ZIPASGO_WC_Variant_Config::option_key($key);
            if ($key === 'service_rules' || $type === 'checkbox' || ! isset($_POST[$option_id])) {
                continue;
            }

            $value = wp_unslash($_POST[$option_id]);
            if (is_array($value)) {
                continue;
            }

            update_option($option_id, sanitize_text_field((string) $value));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function submitted_settings(): array
    {
        $settings = ZIPASGO_WC_Variant_Config::carrier_settings();

        foreach (ZIPASGO_WC_Variant_Config::defined_settings_fields() as $field) {
            if (! is_array($field) || empty($field['key'])) {
                continue;
            }

            $key = (string) $field['key'];
            $option_id = ZIPASGO_WC_Variant_Config::option_key($key);
            if (! isset($_POST[$option_id]) || $key === 'service_rules') {
                continue;
            }

            $value = wp_unslash($_POST[$option_id]);
            $settings[$key] = is_array($value) ? array_map('sanitize_text_field', $value) : sanitize_text_field((string) $value);
        }

        return $settings;
    }

    /**
     * @param array<string, array<string, mixed>> $rules
     * @return array<int, array<string, string>>
     */
    private function get_active_services_from_rules(array $rules): array
    {
        $services = array();
        foreach ($rules as $key => $rule) {
            if (! empty($rule['deleted'])) {
                continue;
            }
            $services[] = array(
                'key'      => (string) $key,
                'services' => isset($rule['services']) && is_array($rule['services']) ? $rule['services'] : array(),
                'code' => isset($rule['code']) && (string) $rule['code'] !== '' ? (string) $rule['code'] : (string) $key,
                'name' => isset($rule['name']) && (string) $rule['name'] !== '' ? (string) $rule['name'] : (string) $key,
            );
        }

        return $services;
    }

    /**
     * @param array<string, array<string, mixed>> $rules
     * @param array<int, array<string, mixed>> $services
     * @return array<string, array<string, mixed>>
     */
    private function merge_services_into_rules(array $rules, array $services): array
    {
        foreach ($rules as &$rule) {
            $rule['deleted'] = true;
        }
        unset($rule);

        // The API reuses codes for different services (S15 = DHL DE, DHL DE 2, DHL Connect, ...), and a shipment
        // can only name the code: ZipasGo decides which of those services is booked. So there is one rule per
        // code, listing every service that shares it.
        $groups = array();
        foreach ($services as $service) {
            $code = isset($service['code']) ? trim((string) $service['code']) : '';
            $name = isset($service['name']) ? trim((string) $service['name']) : '';
            $key  = sanitize_title($code !== '' ? $code : $name);
            if ($key === '') {
                continue;
            }

            if (! isset($groups[$key])) {
                $groups[$key] = array('code' => $code !== '' ? $code : $key, 'names' => array());
            }
            if ($name !== '' && ! in_array(strtolower($name), array_map('strtolower', $groups[$key]['names']), true)) {
                $groups[$key]['names'][] = $name;
            }
        }

        foreach ($groups as $key => $group) {
            $inherited = $rules[$key] ?? null;
            // Rules saved while shared codes were split per service ("s15-dhl-de") are folded into the code's
            // rule; without one, the first enabled split rule gives its settings.
            foreach ($rules as $rule_key => $rule) {
                if (strpos((string) $rule_key, $key . '-') !== 0 || strcasecmp((string) ($rule['code'] ?? ''), $group['code']) !== 0) {
                    continue;
                }
                if (! isset($rules[$key]) && ($inherited === null || (! empty($rule['enabled']) && empty($inherited['enabled'])))) {
                    $inherited = $rule;
                }
                unset($rules[$rule_key]);
            }

            $rules[$key] = array_merge(
                array(
                    'enabled'           => false,
                    'allowed_countries' => array(),
                    'pricing_type'      => 'additional_fixed',
                    'price'             => 0.0,
                ),
                $inherited ?? array(),
                array(
                    'deleted'  => false,
                    'code'     => $group['code'],
                    'name'     => $group['names'] !== array() ? $group['names'][0] : $group['code'],
                    'services' => $group['names'],
                )
            );
        }

        return $this->decode_rules($rules);
    }
}
