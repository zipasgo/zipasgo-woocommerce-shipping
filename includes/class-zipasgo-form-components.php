<?php

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Custom form components builder for carrier admin settings.
 *
 * Provides reusable, nicely styled form elements (inputs, selects, toggles,
 * tables, test buttons) with modern CSS classes.
 */
class ZIPASGO_WC_Form_Components
{
    /**
     * @var bool
     */
    private static $styles_rendered = false;

    /**
     * Output inline styles for carrier form components.
     */
    public static function render_styles(): void
    {
        if (self::$styles_rendered) {
            return;
        }

        self::$styles_rendered = true;
        ?>
        <style>
            .carrier-form-group {
                margin-bottom: 16px;
            }
            .carrier-form-label {
                display: block;
                font-weight: 600;
                margin-bottom: 6px;
                color: #1e1e1e;
            }
            .carrier-form-control {
                width: 100%;
                max-width: 450px;
                padding: 7px 12px;
                border: 1px solid #8c8f94;
                border-radius: 4px;
                font-size: 14px;
                line-height: 1.5;
                background-color: #fff;
                color: #2c3338;
                box-shadow: 0 0 0 transparent;
                transition: border-color 0.15s ease-in-out, box-shadow 0.15s ease-in-out;
                box-sizing: border-box;
            }
            .carrier-form-control:focus {
                border-color: #2271b1;
                box-shadow: 0 0 0 1px #2271b1;
                outline: 2px solid transparent;
            }
            .carrier-form-control-sm {
                padding: 4px 8px;
                font-size: 13px;
            }
            .carrier-form-control-number {
                max-width: 160px;
            }
            .carrier-input-wrapper {
                position: relative;
                display: inline-flex;
                align-items: center;
                max-width: 450px;
                width: 100%;
            }
            .carrier-input-wrapper .carrier-form-control {
                max-width: 100%;
                padding-right: 36px;
            }
            .carrier-input-password-toggle {
                position: absolute;
                right: 4px;
                top: 50%;
                transform: translateY(-50%);
                background: none;
                border: none;
                cursor: pointer;
                color: #646970;
                padding: 4px 6px;
                line-height: 1;
                border-radius: 3px;
                display: inline-flex;
                align-items: center;
                justify-content: center;
            }
            .carrier-input-password-toggle .dashicons {
                font-size: 18px;
                width: 18px;
                height: 18px;
                color: #646970;
                transition: color 0.15s ease-in-out;
            }
            .carrier-input-password-toggle:hover .dashicons {
                color: #2271b1;
            }
            .carrier-form-description {
                margin-top: 6px;
                font-size: 13px;
                color: #646970;
                font-style: normal;
                line-height: 1.4;
            }
            .carrier-switch-wrapper {
                display: inline-flex;
                align-items: center;
                gap: 10px;
                cursor: pointer;
                user-select: none;
            }
            .carrier-switch {
                position: relative;
                display: inline-block;
                width: 40px;
                height: 22px;
            }
            .carrier-switch input {
                opacity: 0;
                width: 0;
                height: 0;
            }
            .carrier-switch-slider {
                position: absolute;
                cursor: pointer;
                top: 0;
                left: 0;
                right: 0;
                bottom: 0;
                background-color: #ccc;
                transition: .2s cubic-bezier(0.4, 0, 0.2, 1);
                border-radius: 22px;
            }
            .carrier-switch-slider:before {
                position: absolute;
                content: "";
                height: 16px;
                width: 16px;
                left: 3px;
                bottom: 3px;
                background-color: white;
                transition: .2s cubic-bezier(0.4, 0, 0.2, 1);
                border-radius: 50%;
                box-shadow: 0 1px 3px rgba(0,0,0,0.2);
            }
            .carrier-switch input:checked + .carrier-switch-slider {
                background-color: #2271b1;
            }
            .carrier-switch input:focus + .carrier-switch-slider {
                box-shadow: 0 0 0 2px rgba(34, 113, 177, 0.35);
            }
            .carrier-switch input:checked + .carrier-switch-slider:before {
                transform: translateX(18px);
            }
            .carrier-switch-label {
                font-size: 14px;
                color: #1e1e1e;
            }
            .carrier-btn {
                display: inline-flex;
                align-items: center;
                justify-content: center;
                gap: 6px;
                padding: 6px 14px;
                font-size: 13px;
                font-weight: 500;
                line-height: 1.4;
                border-radius: 4px;
                border: 1px solid #2271b1;
                background: #f6f7f7;
                color: #2271b1;
                cursor: pointer;
                transition: all 0.15s ease-in-out;
            }
            .carrier-btn:hover {
                background: #f0f0f1;
                border-color: #135e96;
                color: #135e96;
            }
            .carrier-btn:focus {
                outline: 2px solid #2271b1;
                outline-offset: 1px;
            }
            .carrier-btn:disabled {
                opacity: 0.6;
                cursor: not-allowed;
            }
            .carrier-btn-primary {
                background: #2271b1;
                color: #fff;
            }
            .carrier-btn-primary:hover {
                background: #135e96;
                border-color: #135e96;
                color: #fff;
            }
            .carrier-card-table {
                background: #fff;
                border: 1px solid #c3c4c7;
                border-radius: 6px;
                overflow: hidden;
                box-shadow: 0 1px 2px rgba(0,0,0,0.04);
                max-width: 1200px;
            }
            .carrier-card-table table {
                width: 100%;
                border-collapse: collapse;
                margin: 0;
            }
            .carrier-card-table th {
                background: #f8f9fa;
                padding: 12px 16px;
                font-size: 13px;
                font-weight: 600;
                color: #1e1e1e;
                border-bottom: 1px solid #c3c4c7;
                text-align: left;
            }
            .carrier-card-table td {
                padding: 12px 16px;
                border-bottom: 1px solid #f0f0f1;
                vertical-align: middle;
                font-size: 13px;
            }
            .carrier-card-table tr:last-child td {
                border-bottom: none;
            }
            .carrier-card-table tr:hover td {
                background-color: #fbfbfc;
            }
            .carrier-service-code {
                display: inline-block;
                padding: 2px 6px;
                background: #f0f0f1;
                border-radius: 3px;
                font-size: 12px;
                color: #50575e;
                margin-top: 4px;
            }
            .carrier-sr-shared{margin-top:4px;font-size:12px;line-height:1.4;color:#646970;max-width:34em}
            .carrier-sr {
                max-width: 1200px;
            }
            .carrier-sr-toolbar {
                display: flex;
                flex-wrap: wrap;
                align-items: center;
                gap: 10px 16px;
                margin-bottom: 12px;
            }
            .carrier-sr-toolbar .carrier-sr-search {
                max-width: 320px;
            }
            .carrier-sr-filter {
                display: inline-flex;
                border: 1px solid #8c8f94;
                border-radius: 4px;
                overflow: hidden;
            }
            .carrier-sr-filter button {
                border: 0;
                border-left: 1px solid #c3c4c7;
                background: #fff;
                color: #2c3338;
                padding: 6px 12px;
                font-size: 13px;
                cursor: pointer;
                min-height: 32px;
            }
            .carrier-sr-filter button:first-child {
                border-left: 0;
            }
            .carrier-sr-filter button.is-active {
                background: #2271b1;
                color: #fff;
            }
            .carrier-sr-filter button:focus-visible {
                outline: 2px solid #2271b1;
                outline-offset: -2px;
            }
            .carrier-sr-filter span {
                opacity: .75;
                margin-left: 2px;
            }
            .carrier-sr-summary {
                color: #646970;
                font-size: 13px;
            }
            .carrier-sr-card {
                max-height: 70vh;
                overflow: auto;
            }
            .carrier-sr-table {
                table-layout: fixed;
                min-width: 760px;
            }
            .carrier-sr-table thead th {
                position: sticky;
                top: 0;
                z-index: 2;
            }
            .carrier-sr-table td {
                vertical-align: top;
            }
            .carrier-sr-table td:first-child strong {
                display: inline-block;
                margin-top: 3px;
            }
            .carrier-sr-table .carrier-switch {
                margin-top: 2px;
            }
            .carrier-sr-row:not(.is-enabled) td {
                padding-top: 10px;
                padding-bottom: 10px;
            }
            .carrier-sr-row:not(.is-enabled) td:first-child strong {
                color: #646970;
                font-weight: 500;
            }
            .carrier-sr-row:not(.is-enabled) .carrier-sr-config,
            .carrier-sr-row.is-enabled .carrier-sr-off,
            .carrier-sr-row:not(.is-enabled) td:last-child > * {
                display: none;
            }
            .carrier-sr-off {
                color: #8c8f94;
                font-size: 13px;
                line-height: 26px;
            }
            .carrier-sr-row.is-enabled td {
                background: #f6fbff;
            }
            .carrier-sr-price-group {
                display: flex;
                flex-wrap: wrap;
                gap: 8px;
                align-items: center;
            }
            .carrier-sr-price-group .carrier-sr-pricing-type {
                flex: 1 1 150px;
                max-width: 220px;
                width: auto;
            }
            .carrier-sr-amount {
                position: relative;
                flex: 0 0 110px;
            }
            .carrier-sr-amount .carrier-sr-price {
                max-width: 100%;
                padding-right: 30px;
            }
            .carrier-sr-unit {
                position: absolute;
                right: 10px;
                top: 50%;
                transform: translateY(-50%);
                color: #646970;
                font-size: 13px;
                pointer-events: none;
            }
            .carrier-sr-hint {
                margin-top: 6px;
                color: #646970;
                font-size: 12px;
            }
            .carrier-sr select.carrier-sr-countries {
                width: 100%;
            }
            /* WooCommerce forces min-width:400px on select2 inside form tables. */
            .woocommerce table.form-table .carrier-sr .select2-container,
            .carrier-sr .select2-container {
                min-width: 0 !important;
                max-width: 100%;
            }
            .carrier-sr .select2-container .select2-selection--multiple {
                min-height: 32px;
                border-color: #8c8f94;
            }
            .carrier-sr-empty td {
                text-align: center;
                color: #646970;
                padding: 24px;
            }
            .carrier-status-badge {
                display: inline-flex;
                align-items: center;
                gap: 5px;
                padding: 4px 10px;
                border-radius: 12px;
                font-size: 12px;
                font-weight: 500;
                margin-left: 10px;
            }
            .carrier-status-badge.is-loading {
                background: #e5f5fa;
                color: #0073aa;
            }
            .carrier-status-badge.is-success {
                background: #ecf7ed;
                color: #2e7d32;
            }
            .carrier-status-badge.is-error {
                background: #fdf2f2;
                color: #d32f2f;
            }
            @media screen and (max-width: 782px) {
                .woocommerce table.form-table table.carrier-sr-table,
                .woocommerce table.form-table table.carrier-sr-table tbody {
                    display: block;
                    width: 100%;
                }
                .woocommerce table.form-table table.carrier-sr-table thead {
                    display: none;
                }
                .carrier-sr-card {
                    max-height: none;
                    overflow: visible;
                }
                .woocommerce table.form-table table.carrier-sr-table {
                    min-width: 0;
                    table-layout: auto;
                    border: 0;
                    background: transparent;
                }
                .woocommerce table.form-table table.carrier-sr-table tr.carrier-sr-row:not(.is-enabled) > td:last-child {
                    display: none;
                }
                .woocommerce table.form-table table.carrier-sr-table tr.carrier-sr-row {
                    display: grid;
                    grid-template-columns: minmax(0, 1fr) auto;
                    gap: 8px 12px;
                    padding: 12px;
                    border: 1px solid #dcdcde;
                    border-radius: 4px;
                    margin: 0 0 10px;
                    background: #fff;
                }
                .woocommerce table.form-table table.carrier-sr-table tr.carrier-sr-row[hidden],
                .woocommerce table.form-table table.carrier-sr-table tr.carrier-sr-empty[hidden] {
                    display: none;
                }
                .woocommerce table.form-table table.carrier-sr-table tr.carrier-sr-row > td {
                    display: block;
                    width: auto;
                    padding: 0;
                    border: 0;
                }
                .woocommerce table.form-table table.carrier-sr-table tr.carrier-sr-row > td:nth-child(n+3) {
                    grid-column: 1 / -1;
                }
                .woocommerce table.form-table table.carrier-sr-table tr.carrier-sr-row > td:nth-child(n+3)::before {
                    content: attr(data-label);
                    display: block;
                    font-size: 12px;
                    color: #50575e;
                    margin-bottom: 4px;
                }
                .woocommerce table.form-table table.carrier-sr-table tr.carrier-sr-row:not(.is-enabled) > td:nth-child(n+3)::before {
                    display: none;
                }
                .woocommerce table.form-table table.carrier-sr-table .carrier-sr-price-group {
                    flex-wrap: wrap;
                }
                .woocommerce table.form-table table.carrier-sr-table .select2-container {
                    width: 100% !important;
                }
            }
        </style>
        <script>
        (function() {
            if (window.carrierPasswordToggleInitialized) {
                return;
            }
            window.carrierPasswordToggleInitialized = true;
            document.addEventListener('click', function(e) {
                var btn = e.target.closest('.carrier-input-password-toggle');
                if (!btn) {
                    return;
                }
                e.preventDefault();
                var wrapper = btn.closest('.carrier-input-wrapper');
                if (!wrapper) {
                    return;
                }
                var input = wrapper.querySelector('input');
                if (!input) {
                    return;
                }
                var icon = btn.querySelector('.dashicons');
                if (input.type === 'password') {
                    input.type = 'text';
                    if (icon) {
                        icon.classList.remove('dashicons-visibility');
                        icon.classList.add('dashicons-hidden');
                    }
                } else {
                    input.type = 'password';
                    if (icon) {
                        icon.classList.remove('dashicons-hidden');
                        icon.classList.add('dashicons-visibility');
                    }
                }
            });
        })();
        </script>
        <?php
    }

    /**
     * Render a form row (table row) wrapping an input component.
     *
     * @param string $title
     * @param string $content
     * @param string $desc
     * @param bool   $desc_tip
     * @param string $for      Id of the input the title labels.
     */
    public static function render_row(string $title, string $content, string $desc = '', bool $desc_tip = false, string $for = ''): void
    {
        self::render_styles();

        echo '<tr valign="top">';
        echo '<th scope="row" class="titledesc">';
        echo '<label' . ($for !== '' ? ' for="' . esc_attr($for) . '"' : '') . '>' . esc_html($title) . '</label>';
        if ($desc_tip && $desc !== '') {
            echo wc_help_tip($desc);
        }
        echo '</th>';
        echo '<td class="forminp">';
        echo $content;
        if (! $desc_tip && $desc !== '') {
            echo '<p class="carrier-form-description">' . wp_kses_post($desc) . '</p>';
        }
        echo '</td>';
        echo '</tr>';
    }

    /**
     * Render a text input component.
     *
     * @param array<string, mixed> $field
     */
    public static function render_text(array $field): void
    {
        $a = self::extract_field_args($field);

        $html = sprintf(
            '<input type="text" name="%1$s" id="%2$s" value="%3$s" class="carrier-form-control carrier-form-input %4$s" placeholder="%5$s" %6$s />',
            esc_attr($a['name']),
            esc_attr($a['id']),
            esc_attr($a['value']),
            esc_attr($a['class']),
            esc_attr($a['placeholder']),
            $a['custom_attr']
        );

        self::render_row($a['title'], $html, $a['desc'], $a['desc_tip'], (string) $a['id']);
    }

    /**
     * Render a password input component with visibility toggle.
     *
     * @param array<string, mixed> $field
     */
    public static function render_password(array $field): void
    {
        $a = self::extract_field_args($field);

        $html = '<div class="carrier-input-wrapper">';
        $html .= sprintf(
            '<input type="password" name="%1$s" id="%2$s" value="%3$s" class="carrier-form-control carrier-form-input %4$s" placeholder="%5$s" %6$s autocomplete="new-password" />',
            esc_attr($a['name']),
            esc_attr($a['id']),
            esc_attr($a['value']),
            esc_attr($a['class']),
            esc_attr($a['placeholder']),
            $a['custom_attr']
        );
        $html .= '<button type="button" class="carrier-input-password-toggle" title="' . esc_attr__('Show password', 'zipasgo-woocommerce-shipping') . '" aria-label="' . esc_attr__('Show password', 'zipasgo-woocommerce-shipping') . '">';
        $html .= '<span class="dashicons dashicons-visibility"></span>';
        $html .= '</button>';
        $html .= '</div>';

        self::render_row($a['title'], $html, $a['desc'], $a['desc_tip'], (string) $a['id']);
    }

    /**
     * Render a number or price input component.
     *
     * @param array<string, mixed> $field
     */
    public static function render_number(array $field): void
    {
        $a    = self::extract_field_args($field);
        $step = in_array($field['type'] ?? '', array('zipasgo_wc_price', 'price'), true) ? '0.01' : '1';
        if (isset($field['custom_attributes']['step'])) {
            $step = (string) $field['custom_attributes']['step'];
        }

        $html = sprintf(
            '<input type="number" step="%1$s" name="%2$s" id="%3$s" value="%4$s" class="carrier-form-control carrier-form-control-number carrier-form-input %5$s" placeholder="%6$s" %7$s />',
            esc_attr($step),
            esc_attr($a['name']),
            esc_attr($a['id']),
            esc_attr($a['value']),
            esc_attr($a['class']),
            esc_attr($a['placeholder']),
            $a['custom_attr']
        );

        self::render_row($a['title'], $html, $a['desc'], $a['desc_tip'], (string) $a['id']);
    }

    /**
     * Render a checkbox or toggle switch component.
     *
     * @param array<string, mixed> $field
     */
    public static function render_checkbox(array $field): void
    {
        $a          = self::extract_field_args($field);
        $value      = get_option($a['id'], $field['default'] ?? 'no');
        $is_checked = in_array($value, array('yes', true, '1', 1), true);
        $label      = isset($field['label']) ? (string) $field['label'] : '';

        $html = '<label class="carrier-switch-wrapper" for="' . esc_attr($a['id']) . '">';
        $html .= '<span class="carrier-switch">';
        $html .= sprintf(
            '<input type="checkbox" name="%1$s" id="%2$s" value="yes" %3$s %4$s class="carrier-form-checkbox" />',
            esc_attr($a['name']),
            esc_attr($a['id']),
            checked($is_checked, true, false),
            $a['custom_attr']
        );
        $html .= '<span class="carrier-switch-slider"></span>';
        $html .= '</span>';
        if ($label !== '') {
            $html .= '<span class="carrier-switch-label">' . esc_html($label) . '</span>';
        }
        $html .= '</label>';

        self::render_row($a['title'], $html, $a['desc'], $a['desc_tip'], (string) $a['id']);
    }

    /**
     * Render a select dropdown component.
     *
     * @param array<string, mixed> $field
     */
    public static function render_select(array $field): void
    {
        $a       = self::extract_field_args($field);
        $options = isset($field['options']) && is_array($field['options']) ? $field['options'] : array();

        $html = sprintf(
            '<select name="%1$s" id="%2$s" class="carrier-form-control carrier-form-select %3$s" %4$s>',
            esc_attr($a['name']),
            esc_attr($a['id']),
            esc_attr($a['class']),
            $a['custom_attr']
        );

        foreach ($options as $opt_val => $opt_label) {
            $html .= sprintf(
                '<option value="%1$s" %2$s>%3$s</option>',
                esc_attr((string) $opt_val),
                selected($a['value'], $opt_val, false),
                esc_html((string) $opt_label)
            );
        }

        $html .= '</select>';

        self::render_row($a['title'], $html, $a['desc'], $a['desc_tip'], (string) $a['id']);
    }

    /**
     * Render credentials test action button with AJAX handler.
     *
     * @param array<string, mixed> $field
     */
    public static function render_credentials_test(array $field): void
    {
        self::render_styles();

        $action   = ZIPASGO_WC_Variant_Config::hook('test_credentials');
        $nonce    = wp_create_nonce($action);
        $title    = isset($field['title']) ? (string) $field['title'] : __('Credentials', 'zipasgo-woocommerce-shipping');
        $rule_key = ZIPASGO_WC_Variant_Config::option_key('service_rules');

        $html = sprintf(
            '<button type="button" class="carrier-btn carrier-btn-primary carrier-test-credentials" data-action="%1$s" data-nonce="%2$s">',
            esc_attr($action),
            esc_attr($nonce)
        );
        $html .= '<span class="dashicons dashicons-admin-network" style="font-size:16px;width:16px;height:16px;line-height:1"></span> ';
        $html .= esc_html__('Test credentials', 'zipasgo-woocommerce-shipping');
        $html .= '</button>';
        $html .= '<span class="carrier-status-badge carrier-test-credentials-result" role="status" aria-live="polite" style="display:none"></span>';
        $html .= '<script>
        (function(){
            var btn = document.currentScript.previousElementSibling.previousElementSibling;
            var result = btn.nextElementSibling;
            var storeKey = "carrier-test-credentials:" + btn.getAttribute("data-action");
            // A successful test reloads the page to show the services: keep its message across the reload.
            try {
                var kept = window.sessionStorage.getItem(storeKey);
                if (kept) {
                    window.sessionStorage.removeItem(storeKey);
                    result.style.display = "inline-flex";
                    result.className = "carrier-status-badge is-success carrier-test-credentials-result";
                    result.textContent = kept;
                }
            } catch(e) {}
            // The test saves the text fields; checkboxes and table fields would be lost by the reload.
            var unsaved = function(){
                var form = btn.closest("form");
                if(!form){return "";}
                var parts = [];
                Array.prototype.forEach.call(form.elements, function(el){
                    if(!el.name || el.id === ' . wp_json_encode($rule_key) . '){return;}
                    if(el.type === "checkbox" || el.type === "radio"){ parts.push(el.name + "=" + el.checked); }
                    else if(el.name.indexOf("[") !== -1){ parts.push(el.name + "=" + el.value); }
                });
                return parts.join("&");
            };
            var initial = null;
            var snapshot = function(){ if(initial === null){ initial = unsaved(); } };
            if(document.readyState === "complete"){ snapshot(); } else { window.addEventListener("load", snapshot); }
            btn.addEventListener("click", function(){
                snapshot();
                var form = btn.closest("form");
                if(!form){return;}
                var data = new FormData(form);
                data.append("action", btn.getAttribute("data-action"));
                data.append("nonce", btn.getAttribute("data-nonce"));
                btn.disabled = true;
                result.style.display = "inline-flex";
                result.className = "carrier-status-badge is-loading carrier-test-credentials-result";
                result.textContent = ' . wp_json_encode(__('Testing credentials...', 'zipasgo-woocommerce-shipping')) . ';
                fetch(ajaxurl, {
                    method: "POST",
                    credentials: "same-origin",
                    body: data
                }).then(function(res){
                    return res.text().then(function(text){
                        var parsed;
                        try {
                            parsed = JSON.parse(text);
                        } catch(e) {
                            parsed = { success: false, data: { message: text || ' . wp_json_encode(__('Credential test failed.', 'zipasgo-woocommerce-shipping')) . ' } };
                        }
                        return parsed;
                    });
                }).then(function(res){
                    if(!res.success){
                        throw new Error(res.data && res.data.message ? res.data.message : ' . wp_json_encode(__('Credential test failed.', 'zipasgo-woocommerce-shipping')) . ');
                    }
                    result.className = "carrier-status-badge is-success carrier-test-credentials-result";
                    result.textContent = res.data.message;
                    var rules = document.getElementById(' . wp_json_encode($rule_key) . ');
                    if(rules && res.data && res.data.rules){
                        rules.value = JSON.stringify(res.data.rules);
                        if(unsaved() !== initial){
                            result.textContent = res.data.message + " " + ' . wp_json_encode(__('Save changes to show the services in Service Rules.', 'zipasgo-woocommerce-shipping')) . ';
                            return;
                        }
                        try { window.sessionStorage.setItem(storeKey, res.data.message); } catch(e) {}
                        setTimeout(function(){ window.location.reload(); }, 1500);
                    }
                }).catch(function(err){
                    result.className = "carrier-status-badge is-error carrier-test-credentials-result";
                    result.textContent = err.message;
                }).finally(function(){
                    btn.disabled = false;
                });
            });
        })();
        </script>';

        self::render_row($title, $html, isset($field['description']) ? (string) $field['description'] : '');
    }

    /**
     * Render the service rules configuration table.
     *
     * @param array<string, mixed> $field
     * @param array<string, array<string, mixed>> $saved_rules
     * @param array<int, array<string, mixed>> $services
     * @param array<string, string> $countries
     */
    public static function render_service_rules_table(
        array $field,
        array $saved_rules,
        array $services,
        array $countries
    ): void {
        self::render_styles();

        $option_id = isset($field['id']) ? (string) $field['id'] : ZIPASGO_WC_Variant_Config::option_key('service_rules');
        $title     = isset($field['title']) ? (string) $field['title'] : __('Service Rules', 'zipasgo-woocommerce-shipping');
        $desc      = isset($field['description']) ? (string) $field['description'] : '';

        ob_start();

        $currency_symbol = function_exists('get_woocommerce_currency_symbol')
            ? html_entity_decode((string) get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8')
            : '';

        if ($services === array()) {
            echo '<div class="notice notice-info inline" style="margin:0;padding:10px 14px;border-radius:4px">';
            echo '<p>' . esc_html__('Test credentials to load available services.', 'zipasgo-woocommerce-shipping') . '</p>';
            echo '</div>';
        } else {
            $country_data = array();
            foreach ($countries as $country_code => $country_name) {
                $country_data[] = array(
                    'id'   => (string) $country_code,
                    'text' => html_entity_decode((string) $country_name, ENT_QUOTES, 'UTF-8') . ' (' . (string) $country_code . ')',
                );
            }

            echo '<div class="carrier-sr" data-currency="' . esc_attr($currency_symbol) . '">';
            echo '<script type="application/json" class="carrier-sr-country-data">' . wp_json_encode($country_data) . '</script>';

            echo '<div class="carrier-sr-toolbar">';
            echo '<input type="search" class="carrier-form-control carrier-sr-search" placeholder="' . esc_attr__('Search services by name or code', 'zipasgo-woocommerce-shipping') . '" aria-label="' . esc_attr__('Search services', 'zipasgo-woocommerce-shipping') . '">';
            echo '<div class="carrier-sr-filter" role="group" aria-label="' . esc_attr__('Show services', 'zipasgo-woocommerce-shipping') . '">';
            echo '<button type="button" class="is-active" data-filter="all" aria-pressed="true">' . esc_html__('All', 'zipasgo-woocommerce-shipping') . ' <span data-count="all"></span></button>';
            echo '<button type="button" data-filter="enabled" aria-pressed="false">' . esc_html__('Enabled', 'zipasgo-woocommerce-shipping') . ' <span data-count="enabled"></span></button>';
            echo '<button type="button" data-filter="disabled" aria-pressed="false">' . esc_html__('Disabled', 'zipasgo-woocommerce-shipping') . ' <span data-count="disabled"></span></button>';
            echo '</div>';
            echo '<span class="carrier-sr-summary" aria-live="polite"></span>';
            echo '</div>';

            echo '<div class="carrier-card-table carrier-sr-card">';
            echo '<table class="carrier-sr-table">';
            echo '<colgroup><col style="width:27%"><col style="width:84px"><col style="width:35%"><col></colgroup>';
            echo '<thead><tr>';
            echo '<th scope="col">' . esc_html__('Service', 'zipasgo-woocommerce-shipping') . '</th>';
            echo '<th scope="col" style="text-align:center">' . esc_html__('Enabled', 'zipasgo-woocommerce-shipping') . '</th>';
            echo '<th scope="col">' . esc_html__('Allowed countries', 'zipasgo-woocommerce-shipping') . '</th>';
            echo '<th scope="col">' . esc_html__('Price shown at checkout', 'zipasgo-woocommerce-shipping') . '</th>';
            echo '</tr></thead><tbody>';

            foreach ($services as $service) {
                $service_code = isset($service['code']) ? (string) $service['code'] : '';
                $service_name = isset($service['name']) ? (string) $service['name'] : '';
                $service_key  = isset($service['key']) && (string) $service['key'] !== ''
                    ? sanitize_title((string) $service['key'])
                    : sanitize_title($service_code !== '' ? $service_code : $service_name);

                if ($service_key === '') {
                    continue;
                }

                $service_name = $service_name !== '' ? $service_name : $service_key;
                $rule = isset($saved_rules[$service_key]) && is_array($saved_rules[$service_key])
                    ? $saved_rules[$service_key]
                    : array();

                $enabled = isset($rule['enabled']) && true === $rule['enabled'];
                $pricing_type = isset($rule['pricing_type']) ? (string) $rule['pricing_type'] : 'additional_fixed';
                if (! in_array($pricing_type, array('additional_fixed', 'additional_percent', 'fixed'), true)) {
                    $pricing_type = 'additional_fixed';
                }

                $price = isset($rule['price']) ? (float) $rule['price'] : 0;
                $allowed_countries = isset($rule['allowed_countries']) && is_array($rule['allowed_countries'])
                    ? array_values(array_filter(array_map('strval', $rule['allowed_countries']), static function ($code) {
                        return $code !== '' && $code !== '*';
                    }))
                    : array();

                $display_code = $service_code !== '' ? $service_code : $service_key;
                $row_id = 'carrier-sr-' . $service_key;
                $shared = isset($service['services']) && is_array($service['services']) ? array_values(array_filter(array_map('strval', $service['services']))) : array();
                $label = count($shared) > 1 ? implode(' / ', $shared) : $service_name;

                echo '<tr class="carrier-sr-row' . ($enabled ? ' is-enabled' : '') . '" data-service-code="' . esc_attr($service_key) . '" data-search="' . esc_attr(strtolower($label . ' ' . $display_code)) . '">';
                echo '<td><strong id="' . esc_attr($row_id) . '-name">' . esc_html($label) . '</strong> <span class="carrier-service-code">' . esc_html($display_code) . '</span>';
                if (count($shared) > 1) {
                    echo '<div class="carrier-sr-shared">' . esc_html(sprintf(
                        /* translators: 1: number of services, 2: service code */
                        __('%1$d services share code %2$s. A shipment can only name the code, so the carrier picks one of them; checkout shows the cheapest offer for the code under its own name.', 'zipasgo-woocommerce-shipping'),
                        count($shared),
                        $display_code
                    )) . '</div>';
                }
                echo '</td>';
                echo '<td class="carrier-sr-cell-enabled" style="text-align:center" data-label="' . esc_attr__('Enabled', 'zipasgo-woocommerce-shipping') . '">';
                echo '<label class="carrier-switch">';
                echo '<input type="checkbox" class="carrier-sr-enabled" aria-labelledby="' . esc_attr($row_id) . '-name" ' . checked($enabled, true, false) . ' />';
                echo '<span class="carrier-switch-slider"></span>';
                echo '</label>';
                echo '</td>';

                // Only the saved countries are printed; the full list is added in the browser when the row is enabled.
                echo '<td data-label="' . esc_attr__('Allowed countries', 'zipasgo-woocommerce-shipping') . '">';
                echo '<div class="carrier-sr-config">';
                echo '<select class="carrier-sr-countries" multiple aria-label="' . esc_attr(sprintf(__('Allowed countries for %s', 'zipasgo-woocommerce-shipping'), $service_name)) . '" data-placeholder="' . esc_attr__('All countries', 'zipasgo-woocommerce-shipping') . '">';
                foreach ($allowed_countries as $code) {
                    $label = isset($countries[$code]) ? html_entity_decode((string) $countries[$code], ENT_QUOTES, 'UTF-8') . ' (' . $code . ')' : $code;
                    echo '<option value="' . esc_attr($code) . '" selected>' . esc_html($label) . '</option>';
                }
                echo '</select>';
                echo '</div>';
                echo '<span class="carrier-sr-off">' . esc_html__('Hidden at checkout', 'zipasgo-woocommerce-shipping') . '</span>';
                echo '</td>';

                echo '<td data-label="' . esc_attr__('Price shown at checkout', 'zipasgo-woocommerce-shipping') . '">';
                echo '<div class="carrier-sr-config">';
                echo '<div class="carrier-sr-price-group">';
                echo '<select class="carrier-form-control carrier-form-control-sm carrier-sr-pricing-type" aria-label="' . esc_attr(sprintf(__('Pricing type for %s', 'zipasgo-woocommerce-shipping'), $service_name)) . '">';
                echo '<option value="additional_fixed"' . selected($pricing_type, 'additional_fixed', false) . '>' . esc_html__('Add fixed amount', 'zipasgo-woocommerce-shipping') . '</option>';
                echo '<option value="additional_percent"' . selected($pricing_type, 'additional_percent', false) . '>' . esc_html__('Add percentage', 'zipasgo-woocommerce-shipping') . '</option>';
                echo '<option value="fixed"' . selected($pricing_type, 'fixed', false) . '>' . esc_html__('Fixed price', 'zipasgo-woocommerce-shipping') . '</option>';
                echo '</select>';
                echo '<span class="carrier-sr-amount"><input type="number" class="carrier-form-control carrier-form-control-sm carrier-sr-price" step="0.01" min="0" value="' . esc_attr((string) $price) . '" aria-label="' . esc_attr(sprintf(__('Amount for %s', 'zipasgo-woocommerce-shipping'), $service_name)) . '"><span class="carrier-sr-unit" aria-hidden="true"></span></span>';
                echo '</div>';
                echo '<div class="carrier-sr-hint"></div>';
                echo '</div>';
                echo '</td>';
                echo '</tr>';
            }

            echo '<tr class="carrier-sr-empty" hidden><td colspan="4">' . esc_html__('No services match.', 'zipasgo-woocommerce-shipping') . '</td></tr>';
            echo '</tbody></table>';
            echo '</div>';
            echo '</div>';
        }

        echo '<input type="hidden" name="' . esc_attr($option_id) . '" id="' . esc_attr($option_id) . '" value="' . esc_attr(wp_json_encode($saved_rules)) . '">';
        echo '<script>
        (function(){
            var hidden = document.getElementById(' . wp_json_encode($option_id) . ');
            if(!hidden){return;}
            var container = hidden.closest("td");
            if(!container){return;}
            var root = container.querySelector(".carrier-sr");
            var i18n = ' . wp_json_encode(array(
                'plus'    => __('API price + %s', 'zipasgo-woocommerce-shipping'),
                'always'  => __('Always %s', 'zipasgo-woocommerce-shipping'),
                'same'    => __('API price, unchanged', 'zipasgo-woocommerce-shipping'),
                'summary' => __('%1$d of %2$d services enabled. Disabled services are hidden at checkout.', 'zipasgo-woocommerce-shipping'),
            )) . ';
            var currency = root ? (root.getAttribute("data-currency") || "") : "";
            var countryData = null;
            var filter = "all";

            function money(v){ return currency + (isFinite(v) ? v.toFixed(2) : "0.00"); }

            function updatePrice(row){
                var type = row.querySelector(".carrier-sr-pricing-type");
                var input = row.querySelector(".carrier-sr-price");
                var unit = row.querySelector(".carrier-sr-unit");
                var hint = row.querySelector(".carrier-sr-hint");
                if(!type || !input){return;}
                var v = parseFloat(input.value);
                if(!isFinite(v)){ v = 0; }
                var percent = type.value === "additional_percent";
                if(unit){ unit.textContent = percent ? "%" : currency; }
                if(!hint){return;}
                if(type.value === "fixed"){ hint.textContent = i18n.always.replace("%s", money(v)); }
                else if(v === 0){ hint.textContent = i18n.same; }
                else { hint.textContent = i18n.plus.replace("%s", percent ? v + "%" : money(v)); }
            }

            function enhanceCountries(row){
                var select = row.querySelector(".carrier-sr-countries");
                if(!select || select.getAttribute("data-ready")){return;}
                select.setAttribute("data-ready", "1");
                if(countryData === null){
                    var el = root ? root.querySelector(".carrier-sr-country-data") : null;
                    try { countryData = el ? JSON.parse(el.textContent) : []; } catch(e){ countryData = []; }
                }
                var chosen = {};
                Array.from(select.options).forEach(function(o){ chosen[o.value] = true; });
                var frag = document.createDocumentFragment();
                countryData.forEach(function(c){
                    if(chosen[c.id]){return;}
                    var o = document.createElement("option");
                    o.value = c.id; o.textContent = c.text;
                    frag.appendChild(o);
                });
                select.appendChild(frag);
                if(window.jQuery && window.jQuery.fn.selectWoo){
                    window.jQuery(select).selectWoo({
                        width: "100%",
                        placeholder: select.getAttribute("data-placeholder") || "",
                        allowClear: false,
                        closeOnSelect: false
                    }).on("change", collect);
                } else {
                    select.size = 6;
                    select.classList.add("carrier-form-control");
                }
            }

            function refreshRow(row){
                var on = !!(row.querySelector(".carrier-sr-enabled") || {}).checked;
                row.classList.toggle("is-enabled", on);
                if(on){ enhanceCountries(row); }
                updatePrice(row);
            }

            function applyFilter(){
                if(!root){return;}
                var q = (root.querySelector(".carrier-sr-search") || {}).value || "";
                q = q.trim().toLowerCase();
                var rows = root.querySelectorAll("tr.carrier-sr-row");
                var total = rows.length, enabled = 0, shown = 0;
                rows.forEach(function(row){
                    var on = row.classList.contains("is-enabled");
                    if(on){ enabled++; }
                    var match = (!q || (row.getAttribute("data-search") || "").indexOf(q) !== -1)
                        && (filter === "all" || (filter === "enabled") === on);
                    row.hidden = !match;
                    if(match){ shown++; }
                });
                var empty = root.querySelector(".carrier-sr-empty");
                if(empty){ empty.hidden = shown !== 0; }
                var counts = { all: total, enabled: enabled, disabled: total - enabled };
                root.querySelectorAll("[data-count]").forEach(function(el){ el.textContent = counts[el.getAttribute("data-count")]; });
                var summary = root.querySelector(".carrier-sr-summary");
                if(summary){ summary.textContent = i18n.summary.replace("%1$d", enabled).replace("%2$d", total); }
            }

            function collect(){
                var rows = container.querySelectorAll("tr[data-service-code]");
                var rules = {};
                try { rules = JSON.parse(hidden.value) || {}; } catch(e){}
                rows.forEach(function(row){
                    var code = row.getAttribute("data-service-code") || "";
                    if(!code){return;}
                    var enabledEl = row.querySelector(".carrier-sr-enabled");
                    var countriesEl = row.querySelector(".carrier-sr-countries");
                    var pricingTypeEl = row.querySelector(".carrier-sr-pricing-type");
                    var priceEl = row.querySelector(".carrier-sr-price");
                    var allowed = [];
                    if(countriesEl){
                        Array.from(countriesEl.selectedOptions || []).forEach(function(opt){
                            allowed.push(opt.value);
                        });
                    }
                    rules[code] = Object.assign({}, rules[code] || {}, {
                        enabled: !!(enabledEl && enabledEl.checked),
                        allowed_countries: allowed,
                        pricing_type: pricingTypeEl ? pricingTypeEl.value : "additional_fixed",
                        price: priceEl ? priceEl.value : "0",
                        deleted: false
                    });
                });
                hidden.value = JSON.stringify(rules);
            }

            container.addEventListener("change", function(e){
                var row = e.target.closest ? e.target.closest("tr.carrier-sr-row") : null;
                if(row){ refreshRow(row); }
                if(e.target.classList && e.target.classList.contains("carrier-sr-enabled")){ applyFilter(); }
                collect();
            });
            container.addEventListener("input", function(e){
                if(e.target.classList && e.target.classList.contains("carrier-sr-search")){ applyFilter(); return; }
                var row = e.target.closest ? e.target.closest("tr.carrier-sr-row") : null;
                if(row){ updatePrice(row); }
                collect();
            });
            if(root){
                root.querySelectorAll(".carrier-sr-filter button").forEach(function(btn){
                    btn.addEventListener("click", function(){
                        filter = btn.getAttribute("data-filter") || "all";
                        root.querySelectorAll(".carrier-sr-filter button").forEach(function(b){
                            var active = b === btn;
                            b.classList.toggle("is-active", active);
                            b.setAttribute("aria-pressed", active ? "true" : "false");
                        });
                        applyFilter();
                    });
                });
                // Enter in the search box, a price field or the country picker must not submit the whole settings form.
                root.addEventListener("keydown", function(e){
                    if(e.key === "Enter" && e.target && e.target.tagName === "INPUT"){ e.preventDefault(); }
                });
            }

            function init(){
                container.querySelectorAll("tr.carrier-sr-row").forEach(refreshRow);
                applyFilter();
                collect();
            }
            if(document.readyState === "loading"){ document.addEventListener("DOMContentLoaded", init); } else { init(); }
        })();
        </script>';

        $content = ob_get_clean();
        self::render_row($title, (string) $content, $desc);
    }

    /**
     * Helper to extract common field properties.
     *
     * @param array<string, mixed> $field
     * @return array{id: string, name: string, value: string, placeholder: string, class: string, custom_attr: string, title: string, desc: string, desc_tip: bool}
     */
    private static function extract_field_args(array $field): array
    {
        $id = isset($field['id']) ? (string) $field['id'] : '';
        return array(
            'id'          => $id,
            'name'        => isset($field['name']) ? (string) $field['name'] : $id,
            'value'       => isset($field['value']) ? (string) $field['value'] : (string) get_option($id, $field['default'] ?? ''),
            'placeholder' => isset($field['placeholder']) ? (string) $field['placeholder'] : '',
            'class'       => isset($field['class']) ? (string) $field['class'] : '',
            'custom_attr' => self::build_custom_attributes($field['custom_attributes'] ?? array()),
            'title'       => isset($field['title']) ? (string) $field['title'] : '',
            'desc'        => isset($field['description']) ? (string) $field['description'] : '',
            'desc_tip'    => ! empty($field['desc_tip']),
        );
    }

    /**
     * @param array<string, string> $attributes
     * @return string
     */
    private static function build_custom_attributes(array $attributes): string
    {
        $rendered = array();
        foreach ($attributes as $attr => $val) {
            $rendered[] = esc_attr($attr) . '="' . esc_attr((string) $val) . '"';
        }

        return implode(' ', $rendered);
    }
}
