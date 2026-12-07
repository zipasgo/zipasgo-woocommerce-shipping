<?php
/**
 * Default parcel weight and dimensions by product category.
 *
 * A value set on a category applies to every subcategory below it unless a subcategory sets its own value.
 * Only values typed into a row are saved; inherited values are worked out when they are needed. They are used
 * for offers and shipments only where the product (or, for a variation, its parent) has no value of its own.
 */

if (! defined('ABSPATH')) {
    exit;
}

class ZIPASGO_WC_Package_Defaults
{
    public const FIELDS = array('weight', 'length', 'width', 'height');

    /** Customs tariff code; text, inherited like the sizes. */
    public const HS = 'hs_code';

    /**
     * WooCommerce's own meta key for the product commodity (HS) code. From WooCommerce 11.3 it is the product's
     * Shipping tab > Customs > Commodity code; on older versions this plugin adds an HS code field that writes the
     * same key, so codes carry over after an update.
     */
    public const HS_META = '_customs_commodity_code';

    /** Key of the "All products" row: inherited by top-level categories and used for uncategorised products. */
    public const ALL = 'all';

    /** @var array<string, array<string, float>>|null */
    private static $saved = null;

    /** @var array<string, array<string, float|string>> */
    private static $resolved = array();

    public static function init(): void
    {
        add_action('woocommerce_admin_field_zipasgo_wc_category_defaults', array(__CLASS__, 'render_field'));
        add_filter('woocommerce_admin_settings_sanitize_option_' . self::option_key(), array(__CLASS__, 'sanitize'), 10, 3);
        add_action('update_option_' . self::option_key(), array(__CLASS__, 'flush'));
        add_action('woocommerce_product_options_dimensions', array(__CLASS__, 'render_product_fields'));
        add_action('woocommerce_admin_process_product_object', array(__CLASS__, 'save_product_fields'));
    }

    public static function option_key(): string
    {
        return ZIPASGO_WC_Variant_Config::option_key('category_defaults');
    }

    /**
     * Settings page fields for this section.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function settings_fields(): array
    {
        $section = ZIPASGO_WC_Variant_Config::option_key('category_defaults_section');

        return array(
            array(
                'title' => __('Default parcel size and HS code by category', 'zipasgo-woocommerce-shipping'),
                'type'  => 'title',
                'id'    => $section,
                'desc'  => __('Used for prices and shipments only when a product has no weight, dimensions or commodity (HS) code of its own (on the product\'s Shipping tab, under Dimensions and Customs). A value set on a category also applies to all its subcategories, unless a subcategory has its own value. Inherited values are shown in grey and are not saved. A product in several categories uses the largest size and the HS code of its most specific category. HS codes are sent with customs data for shipments outside the EU.', 'zipasgo-woocommerce-shipping'),
            ),
            array(
                'title' => __('Categories', 'zipasgo-woocommerce-shipping'),
                'type'  => 'zipasgo_wc_category_defaults',
                'id'    => self::option_key(),
            ),
            array(
                'type' => 'sectionend',
                'id'   => $section,
            ),
        );
    }

    public static function flush(): void
    {
        self::$saved = null;
        self::$resolved = array();
    }

    /**
     * Saved values only, in the shop's weight and dimension units.
     *
     * @return array<string, array<string, float>>
     */
    public static function saved(): array
    {
        if (self::$saved === null) {
            self::$saved = self::clean(get_option(self::option_key(), array()));
        }

        return self::$saved;
    }

    /**
     * Effective values for a category: its own, else the nearest parent's, else "All products". Each field
     * is inherited on its own, so a parent can give the weight while the category gives the dimensions.
     *
     * @return array<string, float> Only fields that have a value.
     */
    public static function for_category(int $term_id): array
    {
        $key = (string) $term_id;
        if (isset(self::$resolved[$key])) {
            return self::$resolved[$key];
        }

        $saved = self::saved();
        $chain = array_merge(array($term_id), array_map('intval', get_ancestors($term_id, 'product_cat', 'taxonomy')));
        $chain[] = self::ALL;

        $values = array();
        foreach (array_merge(self::FIELDS, array(self::HS)) as $field) {
            foreach ($chain as $link) {
                if (isset($saved[(string) $link][$field])) {
                    $values[$field] = $saved[(string) $link][$field];
                    break;
                }
            }
        }

        return self::$resolved[$key] = $values;
    }

    /**
     * Weight and dimensions for a product in the shop's units: the product's own value where it has one,
     * otherwise the category default (largest across its categories), otherwise 0.
     *
     * @return array{weight: float, length: float, width: float, height: float}
     */
    public static function for_product($product): array
    {
        $own = array(
            'weight' => method_exists($product, 'get_weight') ? (float) $product->get_weight() : 0.0,
            'length' => method_exists($product, 'get_length') ? (float) $product->get_length() : 0.0,
            'width'  => method_exists($product, 'get_width') ? (float) $product->get_width() : 0.0,
            'height' => method_exists($product, 'get_height') ? (float) $product->get_height() : 0.0,
        );

        $missing = array_keys(array_filter($own, static function ($value) {
            return $value <= 0;
        }));
        if ($missing === array() || self::saved() === array()) {
            return $own;
        }

        $defaults = self::defaults_for_product($product);
        foreach ($missing as $field) {
            if (isset($defaults[$field])) {
                $own[$field] = $defaults[$field];
            }
        }

        return (array) apply_filters(ZIPASGO_WC_Variant_Config::hook('product_parcel_size'), $own, $product, $defaults);
    }

    /**
     * @return array<string, float>
     */
    private static function defaults_for_product($product): array
    {
        $category_ids = array();
        if ($product instanceof WC_Product) {
            $category_ids = $product->get_category_ids();
            if ($category_ids === array() && $product->get_parent_id()) {
                $parent = wc_get_product($product->get_parent_id());
                $category_ids = $parent instanceof WC_Product ? $parent->get_category_ids() : array();
            }
        }

        if ($category_ids === array()) {
            $saved = self::saved();
            return $saved[self::ALL] ?? array();
        }

        $values = array();
        foreach ($category_ids as $term_id) {
            foreach (self::for_category((int) $term_id) as $field => $value) {
                if ($field !== self::HS) {
                    $values[$field] = max($values[$field] ?? 0.0, $value);
                }
            }
        }

        return $values;
    }

    /**
     * HS code for a product: its own (a variation falls back to its parent), else the category default from
     * its most specific category (deepest in the tree), else "All products", else ''.
     */
    public static function hs_code_for_product($product): string
    {
        $code = '';
        $parent = null;
        if ($product instanceof WC_Product) {
            $code = self::clean_hs(self::own_customs($product, 'commodity_code'));
            if ($code === '' && $product->get_parent_id() && ! self::core_customs()) {
                $parent = wc_get_product($product->get_parent_id());
                $code = $parent instanceof WC_Product ? self::clean_hs(self::own_customs($parent, 'commodity_code')) : '';
            }
        }

        if ($code === '') {
            $code = self::category_hs_code($product, $parent);
        }

        return (string) apply_filters(ZIPASGO_WC_Variant_Config::hook('product_hs_code'), $code, $product);
    }

    /**
     * @return array{code: string, from: string}
     */
    private static function category_hs($product, $parent = null): array
    {
        $category_ids = array();
        if ($product instanceof WC_Product) {
            $category_ids = $product->get_category_ids();
            if ($category_ids === array() && $product->get_parent_id()) {
                $parent = $parent ?: wc_get_product($product->get_parent_id());
                $category_ids = $parent instanceof WC_Product ? $parent->get_category_ids() : array();
            }
        }

        $best = array('code' => '', 'from' => '', 'depth' => -1);
        foreach ($category_ids as $term_id) {
            $values = self::for_category((int) $term_id);
            $depth = count(get_ancestors((int) $term_id, 'product_cat', 'taxonomy'));
            if (! empty($values[self::HS]) && $depth > $best['depth']) {
                $best = array('code' => (string) $values[self::HS], 'from' => self::hs_source_name((int) $term_id), 'depth' => $depth);
            }
        }

        if ($best['code'] === '') {
            $saved = self::saved();
            if (! empty($saved[self::ALL][self::HS])) {
                $best = array('code' => (string) $saved[self::ALL][self::HS], 'from' => __('All products', 'zipasgo-woocommerce-shipping'), 'depth' => 0);
            }
        }

        return array('code' => $best['code'], 'from' => $best['from']);
    }

    /**
     * Name of the category (this one or the nearest parent) whose HS code a category inherits.
     */
    private static function hs_source_name(int $term_id): string
    {
        $saved = self::saved();
        foreach (array_merge(array($term_id), array_map('intval', get_ancestors($term_id, 'product_cat', 'taxonomy'))) as $id) {
            if (! empty($saved[(string) $id][self::HS])) {
                $term = get_term($id, 'product_cat');
                return $term && ! is_wp_error($term) ? $term->name : '';
            }
        }

        return __('All products', 'zipasgo-woocommerce-shipping');
    }

    private static function category_hs_code($product, $parent = null): string
    {
        return self::category_hs($product, $parent)['code'];
    }

    /**
     * Digits only (dots and spaces are common: "9401.30.00" -> "94013000"); 6-14 digits like WooCommerce, or ''.
     * Letters make the whole value invalid ("ABC123456" is not "123456").
     */
    public static function clean_hs(string $value): string
    {
        $value = trim($value);
        if ($value === '' || ! preg_match('/^[0-9\p{P}\s]+$/u', $value)) {
            return '';
        }
        $digits = preg_replace('/\D+/', '', $value);

        return is_string($digits) && strlen($digits) >= 6 && strlen($digits) <= 14 ? $digits : '';
    }

    /**
     * Whether WooCommerce has its own customs fields (11.3+).
     */
    public static function core_customs(): bool
    {
        return method_exists('WC_Product', 'get_customs_commodity_code');
    }

    /**
     * A product's own customs value: commodity_code, country_of_origin or description. With WooCommerce 11.3+
     * a variation inherits its parent's value.
     */
    private static function own_customs(WC_Product $product, string $field): string
    {
        $getter = 'get_customs_' . $field;
        if (method_exists($product, $getter)) {
            return trim((string) $product->{$getter}());
        }

        return $field === 'commodity_code' ? trim((string) $product->get_meta(self::HS_META, true)) : '';
    }

    /**
     * Customs data for one product line: HS code (own or category default), country of origin and description.
     *
     * @return array{hs_code: string, origin: string, description: string}
     */
    public static function customs_for_product($product): array
    {
        $origin = '';
        $description = '';
        if ($product instanceof WC_Product) {
            $origin = strtoupper(self::own_customs($product, 'country_of_origin'));
            $description = self::own_customs($product, 'description');
        }

        return array(
            'hs_code'     => self::hs_code_for_product($product),
            'origin'      => $origin,
            'description' => $description,
        );
    }

    /**
     * Product edit page, Shipping tab: HS code field and the category defaults that fill empty size fields.
     * With several carrier plugins active, only the first one renders it (they share the meta key).
     */
    public static function render_product_fields(): void
    {
        if (did_action('customs_hs_code_product_field')) {
            return;
        }
        do_action('customs_hs_code_product_field');

        global $product_object;
        $product = $product_object instanceof WC_Product ? $product_object : null;

        $parts = array();
        // Only the defaults that apply: those for fields the product leaves empty.
        $defaults = $product ? self::defaults_for_product($product) : array();
        if ($product) {
            $own = array(
                'weight' => (float) $product->get_weight(),
                'length' => (float) $product->get_length(),
                'width'  => (float) $product->get_width(),
                'height' => (float) $product->get_height(),
            );
            foreach ($own as $field => $value) {
                if ($value > 0) {
                    unset($defaults[$field]);
                }
            }
        }
        if ($defaults !== array()) {
            $weight_unit = (string) get_option('woocommerce_weight_unit', 'kg');
            $dimension_unit = (string) get_option('woocommerce_dimension_unit', 'cm');
            if (isset($defaults['weight'])) {
                $parts[] = wc_format_localized_decimal($defaults['weight']) . ' ' . $weight_unit;
            }
            $dims = array();
            foreach (array('length', 'width', 'height') as $field) {
                $dims[] = isset($defaults[$field]) ? wc_format_localized_decimal($defaults[$field]) : '–';
            }
            if (array_filter($dims, static function ($d) { return $d !== '–'; }) !== array()) {
                $parts[] = implode(' × ', $dims) . ' ' . $dimension_unit;
            }
        }

        $inherited = $product ? self::category_hs($product) : array('code' => '', 'from' => '');
        $own_hs = $product ? self::clean_hs(self::own_customs($product, 'commodity_code')) : '';
        if ($inherited['code'] !== '' && $own_hs === '' && self::core_customs()) {
            /* translators: 1: HS code, 2: category name */
            $parts[] = sprintf(__('HS code %1$s (from %2$s)', 'zipasgo-woocommerce-shipping'), $inherited['code'], $inherited['from']);
        }

        if (! empty($parts)) {
            echo '<p class="form-field"><label>' . esc_html__('Category defaults', 'zipasgo-woocommerce-shipping') . '</label><span class="description">'
                . esc_html(sprintf(
                    /* translators: %s: default weight, dimensions and HS code, e.g. "22 lbs · 24 × 12 × 36 in" */
                    __('%s — used for shipping prices, labels and customs when the product leaves these empty.', 'zipasgo-woocommerce-shipping'),
                    implode(' · ', $parts)
                ))
                . '</span></p>';
        }

        if ($product && ! $product->is_virtual()) {
            $size = self::for_product($product);
            $missing = array();
            if ((float) $size['weight'] <= 0) {
                $missing[] = __('weight (1 kg is assumed)', 'zipasgo-woocommerce-shipping');
            }
            if ((float) $size['length'] <= 0 || (float) $size['width'] <= 0 || (float) $size['height'] <= 0) {
                $missing[] = __('size (10 cm is assumed for each missing side)', 'zipasgo-woocommerce-shipping');
            }
            if ($missing !== array() && ! $product->is_type('variable')) {
                echo '<p class="form-field"><label>' . esc_html(ZIPASGO_WC_Variant_Config::carrier_name()) . '</label><span class="description" style="color:#8a6100">'
                    . esc_html(sprintf(
                        /* translators: %s: missing values, e.g. "weight (1 kg is assumed)" */
                        __('No %s for shipping prices and labels. Set it here or as a category default.', 'zipasgo-woocommerce-shipping'),
                        implode(__(' and ', 'zipasgo-woocommerce-shipping'), $missing)
                    ))
                    . '</span></p>';
            }
        }

        if (self::core_customs()) {
            return; // WooCommerce 11.3+: Commodity code, Country of origin and Customs description are in its Customs section.
        }

        woocommerce_wp_text_input(array(
            'id'          => self::HS_META,
            'label'       => __('HS code', 'zipasgo-woocommerce-shipping'),
            'value'       => $product ? (string) $product->get_meta(self::HS_META, true) : '',
            'placeholder' => $inherited['code'] !== ''
                /* translators: 1: HS code, 2: category name */
                ? sprintf(__('%1$s (from %2$s)', 'zipasgo-woocommerce-shipping'), $inherited['code'], $inherited['from'])
                : __('e.g. 940130', 'zipasgo-woocommerce-shipping'),
            'desc_tip'    => true,
            'description' => __('Customs tariff code (6-14 digits) sent with shipments outside the EU. Leave empty to use the category default. Variations use this code too.', 'zipasgo-woocommerce-shipping'),
            'custom_attributes' => array('inputmode' => 'numeric', 'autocomplete' => 'off'),
        ));
    }

    public static function save_product_fields(WC_Product $product): void
    {
        if (self::core_customs() || ! isset($_POST[self::HS_META])) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce checks the product form nonce.
            return;
        }

        $raw = sanitize_text_field(wp_unslash((string) $_POST[self::HS_META])); // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $code = self::clean_hs($raw);
        if ($code === '') {
            $product->delete_meta_data(self::HS_META);
            if (trim($raw) !== '' && class_exists('WC_Admin_Meta_Boxes')) {
                WC_Admin_Meta_Boxes::add_error(__('HS code not saved: use 6 to 14 digits, for example 940130.', 'zipasgo-woocommerce-shipping'));
            }
            return;
        }

        $product->update_meta_data(self::HS_META, $code);
    }

    /**
     * @param mixed $value
     * @param mixed $option
     * @param mixed $raw_value
     * @return array<string, array<string, float>>
     */
    public static function sanitize($value, $option, $raw_value): array
    {
        $input = is_array($raw_value) ? $raw_value : $value;
        self::report_invalid_hs($input);

        return self::clean($input, self::saved());
    }

    /**
     * Names the categories whose HS code was not saved (the page also checks before saving; this covers the rest).
     *
     * @param mixed $input
     */
    private static function report_invalid_hs($input): void
    {
        if (! is_array($input) || ! class_exists('WC_Admin_Settings')) {
            return;
        }

        $names = array();
        foreach ($input as $key => $row) {
            $raw = is_array($row) && isset($row[self::HS]) && is_scalar($row[self::HS]) ? trim((string) $row[self::HS]) : '';
            if ($raw === '' || self::clean_hs($raw) !== '') {
                continue;
            }
            if ((string) $key === self::ALL) {
                $names[] = __('All products', 'zipasgo-woocommerce-shipping');
                continue;
            }
            $term = get_term((int) $key, 'product_cat');
            $names[] = $term && ! is_wp_error($term) ? $term->name : '#' . (int) $key;
        }

        if ($names !== array()) {
            WC_Admin_Settings::add_error(sprintf(
                /* translators: %s: category names */
                __('HS code not saved for %s; the previous code, if any, is kept. Use 6 to 14 digits; dots and spaces are allowed, for example 9401.30.', 'zipasgo-woocommerce-shipping'),
                implode(', ', $names)
            ));
        }
    }

    /**
     * Keeps positive numbers for known rows and fields; drops empty rows. An invalid HS code keeps the
     * row's previous valid code; an empty one clears it.
     *
     * @param mixed $input
     * @param array<string, array<string, mixed>> $previous
     * @return array<string, array<string, float>>
     */
    private static function clean($input, array $previous = array()): array
    {
        $clean = array();
        if (! is_array($input)) {
            return $clean;
        }

        foreach ($input as $key => $row) {
            $key = (string) $key;
            if (! is_array($row) || ($key !== self::ALL && ! ctype_digit($key))) {
                continue;
            }

            foreach (self::FIELDS as $field) {
                if (! isset($row[$field]) || ! is_scalar($row[$field])) {
                    continue;
                }
                $number = (float) wc_format_decimal((string) $row[$field]);
                if ($number > 0) {
                    $clean[$key][$field] = $number;
                }
            }
            if (isset($row[self::HS]) && is_scalar($row[self::HS])) {
                $raw = trim((string) $row[self::HS]);
                $hs = self::clean_hs($raw);
                if ($hs === '' && $raw !== '' && ! empty($previous[$key][self::HS])) {
                    $hs = (string) $previous[$key][self::HS];
                }
                if ($hs !== '') {
                    $clean[$key][self::HS] = $hs;
                }
            }
        }

        return $clean;
    }

    /**
     * Category tree table on the settings page.
     *
     * @param array<string, mixed> $field
     */
    public static function render_field($field): void
    {
        $name = self::option_key();
        $saved = self::saved();
        $terms = get_terms(array('taxonomy' => 'product_cat', 'hide_empty' => false, 'orderby' => 'name'));
        $terms = is_array($terms) ? $terms : array();

        $children = array();
        foreach ($terms as $term) {
            $children[(int) $term->parent][] = $term;
        }

        $rows = array();
        $walk = static function (int $parent, int $depth) use (&$walk, &$rows, $children): void {
            foreach ($children[$parent] ?? array() as $term) {
                $rows[] = array('term' => $term, 'depth' => $depth);
                $walk((int) $term->term_id, $depth + 1);
            }
        };
        $walk(0, 0);

        $weight_unit = (string) get_option('woocommerce_weight_unit', 'kg');
        $dimension_unit = (string) get_option('woocommerce_dimension_unit', 'cm');
        $columns = array(
            'weight' => sprintf(__('Weight (%s)', 'zipasgo-woocommerce-shipping'), $weight_unit),
            'length' => sprintf(__('Length (%s)', 'zipasgo-woocommerce-shipping'), $dimension_unit),
            'width'  => sprintf(__('Width (%s)', 'zipasgo-woocommerce-shipping'), $dimension_unit),
            'height' => sprintf(__('Height (%s)', 'zipasgo-woocommerce-shipping'), $dimension_unit),
            self::HS => __('HS code', 'zipasgo-woocommerce-shipping'),
        );

        $input = static function (string $key, string $field, string $row_label) use ($name, $saved, $columns): string {
            $value = isset($saved[$key][$field]) ? ($field === ZIPASGO_WC_Package_Defaults::HS ? (string) $saved[$key][$field] : wc_format_localized_decimal($saved[$key][$field])) : '';
            return sprintf(
                '<td data-label="%9$s"><input type="text" inputmode="%6$s" class="carrier-cd-input%7$s" size="%8$d" name="%1$s[%2$s][%3$s]" value="%4$s" data-field="%3$s" aria-label="%5$s" autocomplete="off"></td>',
                esc_attr($name),
                esc_attr($key),
                esc_attr($field),
                esc_attr($value),
                /* translators: 1: column, e.g. "Weight (kg)", 2: category name */
                esc_attr(sprintf(__('%1$s for %2$s', 'zipasgo-woocommerce-shipping'), $columns[$field], $row_label)),
                $field === ZIPASGO_WC_Package_Defaults::HS ? 'numeric' : 'decimal',
                $field === ZIPASGO_WC_Package_Defaults::HS ? ' is-hs' : '',
                $field === ZIPASGO_WC_Package_Defaults::HS ? 12 : 6, // WooCommerce sizes inputs with a size attribute by it
                esc_attr($columns[$field])
            );
        };

        echo '<tr valign="top"><td class="forminp" colspan="2" style="padding-left:0">';
        echo '<div class="carrier-cd">';
        echo '<div class="carrier-cd-tools"><input type="search" class="carrier-cd-search" placeholder="' . esc_attr__('Find a category', 'zipasgo-woocommerce-shipping') . '" aria-label="' . esc_attr__('Find a category', 'zipasgo-woocommerce-shipping') . '">';
        echo '<span class="carrier-cd-count" aria-live="polite"></span><span class="carrier-cd-summary" role="alert" hidden></span></div>';
        echo '<div class="carrier-cd-scroll"><table class="widefat carrier-cd-table"><thead><tr><th>' . esc_html__('Category', 'zipasgo-woocommerce-shipping') . '</th>';
        foreach ($columns as $label) {
            echo '<th>' . esc_html($label) . '</th>';
        }
        echo '</tr></thead><tbody>';

        echo '<tr class="carrier-cd-row carrier-cd-all" data-id="' . esc_attr(self::ALL) . '" data-parent="">';
        echo '<th scope="row"><strong>' . esc_html__('All products', 'zipasgo-woocommerce-shipping') . '</strong><span class="carrier-cd-note">' . esc_html__('Also used for products without a category', 'zipasgo-woocommerce-shipping') . '</span></th>';
        foreach (array_merge(self::FIELDS, array(self::HS)) as $f) {
            echo $input(self::ALL, $f, __('All products', 'zipasgo-woocommerce-shipping')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
        }
        echo '</tr>';

        foreach ($rows as $row) {
            $term = $row['term'];
            $parent = (int) $term->parent > 0 ? (string) $term->parent : self::ALL;
            printf(
                '<tr class="carrier-cd-row" data-id="%1$s" data-parent="%2$s" data-name="%3$s" data-label="%8$s"><th scope="row" style="padding-left:%4$dpx">%5$s%6$s <span class="carrier-cd-note">%7$s</span></th>',
                esc_attr((string) $term->term_id),
                esc_attr($parent),
                esc_attr(strtolower($term->name)),
                12 + 20 * (int) $row['depth'],
                $row['depth'] > 0 ? '<span class="carrier-cd-branch" aria-hidden="true">└</span>' : '',
                esc_html($term->name),
                (int) $term->count > 0 ? esc_html(sprintf(_n('%d product', '%d products', (int) $term->count, 'zipasgo-woocommerce-shipping'), (int) $term->count)) : '',
                esc_attr($term->name)
            );
            foreach (array_merge(self::FIELDS, array(self::HS)) as $f) {
                echo $input((string) $term->term_id, $f, (string) $term->name); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
            }
            echo '</tr>';
        }

        echo '</tbody></table></div></div>';
        ?>
        <style>
            .carrier-cd{max-width:980px}
            .carrier-cd-tools{display:flex;gap:12px;align-items:center;margin:0 0 10px}
            .carrier-cd-search{width:260px}
            .carrier-cd-count{color:#646970}
            .carrier-cd-scroll{max-height:560px;overflow:auto;border:1px solid #c3c4c7;border-radius:4px}
            .woocommerce table.form-table .carrier-cd .carrier-cd-table{border:0;border-collapse:separate;border-spacing:0;width:100%}
            .woocommerce table.form-table .carrier-cd .carrier-cd-table thead th{position:sticky;top:0;background:#f6f7f7;z-index:1;font-weight:600;border-bottom:1px solid #c3c4c7;padding:8px 10px;width:auto}
            .woocommerce table.form-table .carrier-cd .carrier-cd-table th[scope=row]{font-weight:400;white-space:nowrap;width:auto;padding:6px 10px;line-height:1.4}
            .woocommerce table.form-table .carrier-cd .carrier-cd-table td,.woocommerce table.form-table .carrier-cd .carrier-cd-table th{vertical-align:middle;border-bottom:1px solid #f0f0f1;margin:0}
            .woocommerce table.form-table .carrier-cd .carrier-cd-table td{width:104px;padding:6px 10px}
            .woocommerce table.form-table .carrier-cd .carrier-cd-table input.carrier-cd-input.is-hs{text-align:left;font-variant-numeric:tabular-nums}
            .woocommerce table.form-table .carrier-cd .carrier-cd-table input.carrier-cd-input.is-invalid{border-color:#d63638;box-shadow:0 0 0 1px #d63638}
            .carrier-cd-msg{display:block;max-width:150px;margin-top:3px;color:#d63638;font-size:12px;line-height:1.3;white-space:normal}
            .carrier-cd-summary{color:#d63638;font-weight:600}
            .woocommerce table.form-table .carrier-cd .carrier-cd-table input.carrier-cd-input{width:88px;min-width:0;max-width:100%;text-align:right;margin:0}
            .woocommerce table.form-table .carrier-cd .carrier-cd-table thead th:not(:first-child){text-align:right;padding-right:14px}
            .carrier-cd-input::placeholder{color:#a7aaad;font-style:italic}
            .carrier-cd-all{background:#f6f7f7}
            .carrier-cd-note{display:block;color:#8c8f94;font-size:12px}
            .carrier-cd-row:not(.carrier-cd-all) .carrier-cd-note{display:inline;margin-left:6px}
            .carrier-cd-branch{color:#c3c4c7;margin-right:6px}
            @media screen and (max-width:782px){
                .carrier-cd-tools{flex-wrap:wrap}
                .carrier-cd-search{width:100%}
                .carrier-cd-scroll{max-height:none;overflow:visible;border:0}
                .woocommerce table.form-table .carrier-cd .carrier-cd-table,.woocommerce table.form-table .carrier-cd .carrier-cd-table tbody{display:block}
                .woocommerce table.form-table .carrier-cd .carrier-cd-table thead{display:none}
                .woocommerce table.form-table .carrier-cd .carrier-cd-table tr.carrier-cd-row{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:8px 12px;padding:10px 12px;border:1px solid #c3c4c7;border-radius:4px;margin:0 0 10px;background:#fff}
                .woocommerce table.form-table .carrier-cd .carrier-cd-table tr.carrier-cd-all{background:#f6f7f7}
                .woocommerce table.form-table .carrier-cd .carrier-cd-table tr.carrier-cd-row th[scope=row]{grid-column:1/-1;display:block;padding:0!important;border:0;white-space:normal}
                .woocommerce table.form-table .carrier-cd .carrier-cd-table tr.carrier-cd-row td{display:block;width:auto;padding:0;border:0}
                .woocommerce table.form-table .carrier-cd .carrier-cd-table tr.carrier-cd-row td::before{content:attr(data-label);display:block;font-size:12px;color:#50575e;margin-bottom:2px}
                .woocommerce table.form-table .carrier-cd .carrier-cd-table input.carrier-cd-input{width:100%;text-align:left}
                .carrier-cd-branch{display:none}
                .woocommerce table.form-table .carrier-cd .carrier-cd-table tr.carrier-cd-row[hidden]{display:none}
            }
        </style>
        <script>
        (function () {
            var root = document.currentScript.previousElementSibling.previousElementSibling;
            if (!root || !root.classList.contains('carrier-cd')) { root = document.querySelector('.carrier-cd'); }
            if (!root) { return; }
            var rows = Array.prototype.slice.call(root.querySelectorAll('.carrier-cd-row'));
            var fields = <?php echo wp_json_encode(array_merge(self::FIELDS, array(self::HS))); ?>;
            var i18n = <?php echo wp_json_encode(array(
                'from'     => __('inherited from %s', 'zipasgo-woocommerce-shipping'),
                'count'    => __('%d with their own values', 'zipasgo-woocommerce-shipping'),
                'all'      => __('All products', 'zipasgo-woocommerce-shipping'),
                'hsChars'  => __('Digits only; dots and spaces are allowed.', 'zipasgo-woocommerce-shipping'),
                'hsShort'  => __('Too short: at least 6 digits.', 'zipasgo-woocommerce-shipping'),
                'hsLong'   => __('Too long: at most 14 digits.', 'zipasgo-woocommerce-shipping'),
                'fixOne'   => __('1 HS code needs fixing before saving.', 'zipasgo-woocommerce-shipping'),
                'fixMany'  => __('%d HS codes need fixing before saving.', 'zipasgo-woocommerce-shipping'),
            )); ?>;

            // Same rule as WooCommerce's commodity code: digits with optional punctuation or spaces, 6-14 digits.
            function hsProblem(v) {
                v = v.trim();
                if (v === '') { return ''; }
                if (!/^[0-9\p{P}\s]+$/u.test(v)) { return i18n.hsChars; }
                var digits = v.replace(/[\p{P}\s]+/gu, '');
                if (digits.length < 6) { return i18n.hsShort; }
                if (digits.length > 14) { return i18n.hsLong; }
                return '';
            }
            function hsValid(v) { return v.trim() !== '' && hsProblem(v) === ''; }

            // strict: also flag "too short" (on leaving the field and on save, not while typing).
            function markHs(input, strict) {
                var problem = hsProblem(input.value);
                if (problem === i18n.hsShort && !strict) { problem = ''; }
                var cell = input.parentNode, msg = cell.querySelector('.carrier-cd-msg');
                if (!msg) {
                    msg = document.createElement('span');
                    msg.className = 'carrier-cd-msg';
                    msg.id = input.name.replace(/[^\w-]/g, '_') + '_msg';
                    cell.appendChild(msg);
                }
                msg.textContent = problem;
                msg.hidden = problem === '';
                input.classList.toggle('is-invalid', problem !== '');
                if (problem) {
                    input.setAttribute('aria-invalid', 'true');
                    input.setAttribute('aria-describedby', msg.id);
                } else {
                    input.removeAttribute('aria-invalid');
                    input.removeAttribute('aria-describedby');
                }
                return problem === '';
            }
            var names = {};
            rows.forEach(function (r) { names[r.dataset.id] = r.dataset.id === 'all' ? i18n.all : (r.dataset.label || ''); });

            // Rows are in tree order, so a parent is always worked out before its children.
            function refresh() {
                var effective = {}, own = 0;
                rows.forEach(function (r) {
                    var mine = {}, parent = effective[r.dataset.parent] || {}, has = false;
                    fields.forEach(function (f) {
                        var input = r.querySelector('[data-field="' + f + '"]');
                        var v = input.value.trim();
                        var ok = f === 'hs_code' ? hsValid(v) : parseFloat(v.replace(',', '.')) > 0;
                        if (v !== '' && ok) {
                            mine[f] = { value: v, from: r.dataset.id };
                            has = true;
                            input.placeholder = '';
                            input.title = '';
                        } else if (parent[f]) {
                            mine[f] = parent[f];
                            input.placeholder = parent[f].value;
                            input.title = i18n.from.replace('%s', names[parent[f].from] || '');
                        } else {
                            input.placeholder = '';
                            input.title = '';
                        }
                    });
                    effective[r.dataset.id] = mine;
                    r.classList.toggle('is-own', has);
                    if (has) { own++; }
                });
                root.querySelector('.carrier-cd-count').textContent = i18n.count.replace('%d', own);
            }

            var summary = root.querySelector('.carrier-cd-summary');
            function hsInputs() { return Array.prototype.slice.call(root.querySelectorAll('.carrier-cd-input.is-hs')); }
            function updateSummary() {
                if (summary.hidden) { return; }
                var bad = hsInputs().filter(function (i) { return i.classList.contains('is-invalid'); }).length;
                summary.textContent = bad === 1 ? i18n.fixOne : i18n.fixMany.replace('%d', bad);
                summary.hidden = bad === 0;
            }

            root.addEventListener('focusout', function (e) {
                if (!e.target.classList.contains('is-hs')) { return; }
                if (markHs(e.target, true) && hsValid(e.target.value)) {
                    e.target.value = e.target.value.replace(/[\p{P}\s]+/gu, ''); // "9401.30" -> "940130"
                    refresh();
                }
                updateSummary();
            });

            var form = root.closest('form');
            if (form) {
                form.addEventListener('submit', function (e) {
                    var bad = hsInputs().filter(function (i) { return !markHs(i, true); });
                    if (bad.length === 0) { summary.hidden = true; return; }
                    e.preventDefault();
                    var search = root.querySelector('.carrier-cd-search');
                    if (search.value !== '') { search.value = ''; rows.forEach(function (r) { r.hidden = false; }); }
                    summary.hidden = false;
                    updateSummary();
                    bad[0].scrollIntoView({ block: 'center' });
                    bad[0].focus();
                    // WooCommerce greys out the Save button on submit; give it back.
                    var save = form.querySelector('button[name="save"]');
                    if (save) { setTimeout(function () { save.disabled = false; save.classList.remove('is-busy'); }, 0); }
                }, true);
            }

            root.addEventListener('input', function (e) {
                if (e.target.classList.contains('is-hs')) { markHs(e.target, false); updateSummary(); }
                if (e.target.classList.contains('carrier-cd-input')) { refresh(); }
                if (e.target.classList.contains('carrier-cd-search')) {
                    var q = e.target.value.trim().toLowerCase();
                    rows.forEach(function (r) {
                        r.hidden = q !== '' && r.dataset.id !== 'all' && (r.dataset.name || '').indexOf(q) === -1;
                    });
                }
            });
            refresh();
        })();
        </script>
        <?php
        echo '</td></tr>';
    }
}
