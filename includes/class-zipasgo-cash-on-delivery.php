<?php

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Cash on delivery (COD) with the carrier.
 *
 * The carrier says per order which services can collect cash: asked for offers with a COD amount, it returns only
 * those services, priced with its COD fee (or an error when the country has no COD at all). Each checkout rate is
 * marked with the result, the WooCommerce "Cash on delivery" payment method is offered only with marked rates, and
 * the carrier's fee is added at checkout when the shop lets the customer pay it.
 */
final class ZIPASGO_WC_Cash_On_Delivery
{
    /** WooCommerce's cash on delivery gateway. */
    public const GATEWAY = 'cod';

    /** Rate (and order shipping item) meta: "yes" when the service can collect cash for this order. */
    public const RATE_COD = 'carrier_cod';

    /** Rate (and order shipping item) meta: the carrier's extra charge for COD with this service. */
    public const RATE_COD_FEE = 'carrier_cod_fee';

    /** Order fee item meta marking the plugin's COD fee. */
    public const ITEM_FEE = '_zipasgo_wc_cod_fee';

    public static function init(): void
    {
        if (! ZIPASGO_WC_Variant_Config::supports_cash_on_delivery()) {
            return;
        }

        add_action('woocommerce_cart_calculate_fees', array(__CLASS__, 'add_cart_fee'));
        add_action('woocommerce_checkout_create_order_fee_item', array(__CLASS__, 'tag_fee_item'), 10, 4);
        add_action('woocommerce_store_api_checkout_update_order_from_request', array(__CLASS__, 'reconcile_order_fee'), 10, 1);
        add_action('wp_enqueue_scripts', array(__CLASS__, 'enqueue_checkout_script'));
        add_action('woocommerce_blocks_loaded', array(__CLASS__, 'register_store_api_callback'));
    }

    /**
     * Whether the WooCommerce "Cash on delivery" payment method is switched on.
     */
    public static function gateway_enabled(): bool
    {
        if (! function_exists('WC') || ! WC()->payment_gateways()) {
            return false;
        }

        $gateways = WC()->payment_gateways()->payment_gateways();

        return isset($gateways[self::GATEWAY]) && 'yes' === $gateways[self::GATEWAY]->enabled;
    }

    /**
     * Whether the customer pays the carrier's COD fee (setting "Cash On Delivery Fee"), rather than the shop.
     */
    public static function customer_pays(): bool
    {
        $settings = ZIPASGO_WC_Variant_Config::carrier_settings();

        return ! isset($settings['cod_fee']) || 'shop' !== (string) $settings['cod_fee'];
    }

    /**
     * The amount the courier collects for an order: its total less refunds.
     *
     * @param WC_Order $order
     */
    public static function order_amount($order): float
    {
        return round(max(0.0, (float) $order->get_total() - (float) $order->get_total_refunded()), 2);
    }

    /**
     * Whether the order is paid by cash on delivery.
     *
     * @param WC_Order $order
     */
    public static function is_cod_order($order): bool
    {
        return ZIPASGO_WC_Variant_Config::supports_cash_on_delivery()
            && $order instanceof WC_Order
            && self::GATEWAY === $order->get_payment_method();
    }

    /**
     * The carrier's COD offers for a checkout package, by lowercase service code: array{cost: float}.
     * Empty when the COD payment method is off, the country has no COD, or no service can collect this amount.
     *
     * @param array<string, mixed> $package
     * @param array<string, mixed> $settings
     * @param array<int, array<string, mixed>> $offers The package's ordinary offers.
     * @return array<string, array{cost: float}>
     */
    public static function checkout_offers(ZIPASGO_WC_Service_Provider_Interface $provider, array $package, array $settings, array $offers): array
    {
        if ($offers === array() || ! self::gateway_enabled()) {
            return array();
        }

        // What the customer would pay: goods with tax, plus shipping. The service is not chosen yet, so count the
        // dearest one: a service near its COD limit may be left out, but none is offered that cannot collect.
        $goods = 0.0;
        $contents = array();
        foreach ((isset($package['contents']) && is_array($package['contents']) ? $package['contents'] : array()) as $item) {
            if (! is_array($item)) {
                continue;
            }
            $goods += (float) ($item['line_total'] ?? 0) + (float) ($item['line_tax'] ?? 0);
            $product = isset($item['data']) && is_object($item['data']) && method_exists($item['data'], 'get_id') ? $item['data'] : null;
            $contents[] = array($product ? $product->get_id() : (int) ($item['product_id'] ?? 0), (int) ($item['quantity'] ?? 1), round((float) ($item['line_total'] ?? 0), 2));
        }
        $shipping = 0.0;
        foreach ($offers as $offer) {
            $shipping = max($shipping, isset($offer['cost']) ? (float) $offer['cost'] : 0.0);
        }
        $package['cod_amount'] = round($goods + $shipping, 2);

        // Same insurance as the ordinary offers, so the price difference is the COD fee alone.
        $insured = isset($offers[0]['use_liability']) ? (bool) $offers[0]['use_liability'] : null;
        if ($insured !== null) {
            $package['use_liability'] = $insured;
        }

        $settings_for_key = $settings;
        unset($settings_for_key['service_rules'], $settings_for_key['debug']);
        $key = ZIPASGO_WC_Variant_Config::slug() . '_cod_offers_' . md5((string) wp_json_encode(array(
            1,
            $package['destination'] ?? array(),
            $contents,
            $package['cod_amount'],
            $insured,
            $settings_for_key,
            function_exists('get_woocommerce_currency') ? get_woocommerce_currency() : '',
            function_exists('wc_get_base_location') ? wc_get_base_location() : array(),
        )));
        $cached = get_transient($key);
        if (is_array($cached)) {
            return $cached;
        }

        try {
            $cod_offers = $provider->get_offers($package, $settings);
        } catch (Throwable $e) {
            // "This country does not support cash on delivery" is an answer, worth remembering; other errors are not.
            if (stripos($e->getMessage(), 'cash on delivery') === false) {
                self::log('warning', 'Could not check cash on delivery: ' . $e->getMessage());
                return array();
            }
            $cod_offers = array();
        }

        $by_code = array();
        foreach ($cod_offers as $offer) {
            if (! is_array($offer) || ! isset($offer['cost'])) {
                continue;
            }
            // Asked again without insurance: the prices are not comparable, so leave COD out for those.
            if ($insured !== null && isset($offer['use_liability']) && (bool) $offer['use_liability'] !== $insured) {
                continue;
            }
            $code = strtolower(isset($offer['service_code']) && (string) $offer['service_code'] !== '' ? (string) $offer['service_code'] : (string) ($offer['id'] ?? ''));
            if ($code === '') {
                continue;
            }
            $cost = (float) $offer['cost'];
            if (! isset($by_code[$code]) || $cost < $by_code[$code]['cost']) {
                $by_code[$code] = array('cost' => $cost);
            }
        }

        $ttl = (int) apply_filters(ZIPASGO_WC_Variant_Config::hook('offers_cache_ttl'), 10 * MINUTE_IN_SECONDS, $package);
        if ($ttl > 0) {
            set_transient($key, $by_code, $ttl);
        }

        return $by_code;
    }

    /**
     * Rates of this carrier chosen in the cart, one per package (null where the rate is not known).
     *
     * @return array<int, WC_Shipping_Rate|null>
     */
    public static function chosen_rates(): array
    {
        if (! function_exists('WC') || ! WC()->session) {
            return array();
        }

        $method_id = ZIPASGO_WC_Variant_Config::method_id();
        $rates = array();
        foreach ((array) WC()->session->get('chosen_shipping_methods', array()) as $index => $chosen) {
            $chosen = (string) $chosen;
            if ($chosen !== $method_id && strpos($chosen, $method_id . ':') !== 0) {
                continue;
            }
            $package = WC()->session->get('shipping_for_package_' . $index);
            $rate = is_array($package) && isset($package['rates'][$chosen]) ? $package['rates'][$chosen] : null;
            $rates[] = $rate instanceof WC_Shipping_Rate ? $rate : null;
        }

        return $rates;
    }

    /**
     * Whether cash on delivery can be offered for the chosen shipping: true when no rate of this carrier is chosen,
     * or when every chosen one can collect cash.
     */
    public static function chosen_rates_allow_cod(): bool
    {
        foreach (self::chosen_rates() as $rate) {
            $meta = $rate ? $rate->get_meta_data() : array();
            if (! isset($meta[self::RATE_COD]) || 'yes' !== $meta[self::RATE_COD]) {
                return false;
            }
        }

        return true;
    }

    /**
     * Adds the carrier's COD fee to the cart while cash on delivery is the chosen payment method.
     *
     * @param WC_Cart $cart
     */
    public static function add_cart_fee($cart): void
    {
        if (! $cart instanceof WC_Cart || ! self::customer_pays() || ! WC()->session) {
            return;
        }
        if (self::GATEWAY !== (string) WC()->session->get('chosen_payment_method')) {
            return;
        }

        $fee = 0.0;
        foreach (self::chosen_rates() as $rate) {
            $meta = $rate ? $rate->get_meta_data() : array();
            if (isset($meta[self::RATE_COD]) && 'yes' === $meta[self::RATE_COD]) {
                $fee += (float) ($meta[self::RATE_COD_FEE] ?? 0);
            }
        }
        if ($fee <= 0) {
            return;
        }

        $cart->fees_api()->add_fee(array(
            'id'        => self::fee_id(),
            'name'      => self::fee_name(),
            'amount'    => round($fee, wc_get_price_decimals()),
            'taxable'   => self::fee_taxable(),
            'tax_class' => '',
        ));
    }

    /**
     * Marks the COD fee line of a new order, so it can be told apart from other fees.
     *
     * @param WC_Order_Item_Fee $item
     * @param string $fee_key
     * @param object $fee
     * @param WC_Order $order
     */
    public static function tag_fee_item($item, $fee_key, $fee, $order): void
    {
        if (is_object($fee) && isset($fee->id) && self::fee_id() === $fee->id) {
            $item->add_meta_data(self::ITEM_FEE, 'yes', true);
        }
    }

    /**
     * Block checkout: the order is built from the cart before the payment method is set. If the cart did not
     * know the final payment method (the checkout script did not run), correct the COD fee on the order.
     *
     * @param WC_Order $order
     */
    public static function reconcile_order_fee($order): void
    {
        if (! $order instanceof WC_Order) {
            return;
        }

        $expected = 0.0;
        if (self::GATEWAY === $order->get_payment_method() && self::customer_pays()) {
            foreach ($order->get_items('shipping') as $item) {
                if (ZIPASGO_WC_Shipments::is_own_item($item) && 'yes' === (string) $item->get_meta(self::RATE_COD, true)) {
                    $expected += (float) $item->get_meta(self::RATE_COD_FEE, true);
                }
            }
        }
        $expected = round($expected, wc_get_price_decimals());

        $current = 0.0;
        $own = array();
        foreach ($order->get_items('fee') as $item_id => $item) {
            if ('yes' === (string) $item->get_meta(self::ITEM_FEE, true)) {
                $own[] = $item_id;
                $current += (float) $item->get_total();
            }
        }
        if (abs($expected - $current) < 0.005) {
            return;
        }

        foreach ($own as $item_id) {
            $order->remove_item($item_id);
        }
        if ($expected > 0) {
            $fee = new WC_Order_Item_Fee();
            $fee->set_name(self::fee_name());
            $fee->set_amount((string) $expected);
            $fee->set_total((string) $expected);
            $fee->set_tax_class('');
            $fee->set_tax_status(self::fee_taxable() ? 'taxable' : 'none');
            $fee->add_meta_data(self::ITEM_FEE, 'yes', true);
            $order->add_item($fee);
        }
        $order->calculate_totals(wc_tax_enabled());
    }

    /**
     * The order's COD fee charged to the customer: array{net, tax}, zeros when there is none.
     *
     * @param WC_Order $order
     * @return array{net: float, tax: float}
     */
    public static function order_fee($order): array
    {
        $net = 0.0;
        $tax = 0.0;
        if ($order instanceof WC_Order) {
            foreach ($order->get_items('fee') as $item) {
                if ('yes' === (string) $item->get_meta(self::ITEM_FEE, true)) {
                    $net += (float) $item->get_total();
                    $tax += (float) $item->get_total_tax();
                }
            }
        }

        return array('net' => $net, 'tax' => $tax);
    }

    /**
     * Block checkout: lets the checkout script tell the cart which payment method is chosen, so the fee shows.
     */
    public static function register_store_api_callback(): void
    {
        if (! function_exists('woocommerce_store_api_register_update_callback')) {
            return;
        }

        woocommerce_store_api_register_update_callback(array(
            'namespace' => self::store_api_namespace(),
            'callback'  => static function ($data) {
                if (is_array($data) && isset($data['payment_method']) && function_exists('WC') && WC()->session) {
                    WC()->session->set('chosen_payment_method', sanitize_key((string) $data['payment_method']));
                }
            },
        ));
    }

    /**
     * Refreshes checkout totals when the payment method changes, so the COD fee appears and disappears.
     */
    public static function enqueue_checkout_script(): void
    {
        if (! function_exists('is_checkout') || ! is_checkout() || is_order_received_page() || ! self::customer_pays() || ! self::gateway_enabled()) {
            return;
        }

        $handle = ZIPASGO_WC_Variant_Config::slug() . '-cod-checkout';
        wp_register_script($handle, '', array(), false, true);
        wp_enqueue_script($handle);
        wp_add_inline_script($handle, self::checkout_script());
    }

    private static function checkout_script(): string
    {
        $namespace = wp_json_encode(self::store_api_namespace());
        $gateway = wp_json_encode(self::GATEWAY);

        return <<<JS
(function () {
    var ns = {$namespace}, cod = {$gateway};
    // Classic checkout: totals are recalculated with the posted payment method.
    if (window.jQuery) {
        jQuery(function ($) {
            $('form.checkout').on('change', 'input[name="payment_method"]', function () {
                $(document.body).trigger('update_checkout');
            });
        });
    }
    // Block checkout: tell the cart the chosen payment method when cash on delivery is picked or left.
    function watchBlocks() {
        var data = window.wp && window.wp.data, blocks = window.wc && window.wc.wcBlocksData;
        var update = window.wc && window.wc.blocksCheckout && window.wc.blocksCheckout.extensionCartUpdate;
        if (!data || !blocks || !blocks.PAYMENT_STORE_KEY || !update) {
            return;
        }
        var last = null;
        data.subscribe(function () {
            var store = data.select(blocks.PAYMENT_STORE_KEY);
            var method = store && store.getActivePaymentMethod ? store.getActivePaymentMethod() : '';
            if (!method || method === last) {
                return;
            }
            var previous = last;
            last = method;
            if (previous === null || method === cod || previous === cod) {
                update({ namespace: ns, data: { payment_method: method } });
            }
        });
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', watchBlocks);
    } else {
        watchBlocks();
    }
})();
JS;
    }

    private static function store_api_namespace(): string
    {
        return ZIPASGO_WC_Variant_Config::slug() . '-cod';
    }

    private static function fee_id(): string
    {
        return ZIPASGO_WC_Variant_Config::slug() . '-cod-fee';
    }

    private static function fee_name(): string
    {
        return __('Cash on delivery fee', 'zipasgo-woocommerce-shipping');
    }

    /**
     * The fee is the carrier's price: with VAT when the shop shows carrier prices with VAT, otherwise WooCommerce
     * adds tax to it like to shipping.
     */
    private static function fee_taxable(): bool
    {
        $settings = ZIPASGO_WC_Variant_Config::carrier_settings();

        return ! isset($settings['price_with_vat']) || 'yes' !== (string) $settings['price_with_vat'];
    }

    private static function log(string $level, string $message): void
    {
        if (function_exists('wc_get_logger')) {
            wc_get_logger()->log($level, $message, array('source' => ZIPASGO_WC_Variant_Config::logger_source()));
        }
    }
}
