<?php

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Shipment lifecycle for orders that use this carrier: creation, label files and tracking.
 */
class ZIPASGO_WC_Shipments
{
    public const META_SHIPMENT = '_zipasgo_wc_shipment_number';
    public const META_PACKAGE_NUMBERS = '_zipasgo_wc_package_numbers';
    public const META_PACKAGES = '_zipasgo_wc_packages';
    public const META_LABEL_FILES = '_zipasgo_wc_label_files';
    public const META_ERROR = '_zipasgo_wc_shipment_error';
    public const META_COD_SKIPPED = '_zipasgo_wc_cod_skipped';
    public const META_TERMINAL_SKIPPED = '_zipasgo_wc_terminal_skipped';
    public const META_EVENTS = '_zipasgo_wc_tracking_events';
    public const META_TRACKING_STATUS = '_zipasgo_wc_tracking_status';
    public const META_TRACKING_CHECKED = '_zipasgo_wc_tracking_checked';
    public const META_TRACKING_FINAL = '_zipasgo_wc_tracking_final';
    public const META_SEARCH = '_zipasgo_wc_tracking_numbers';
    public const META_BOOKED = '_zipasgo_wc_booked_service';
    public const META_BOOKED_LOOKUP = '_zipasgo_wc_booked_lookup';
    /** Set when the order was cancelled or refunded while its shipment was still booked with the carrier. */
    public const META_CANCEL_NEEDED = '_zipasgo_wc_cancel_needed';
    /** Shipments the admin marked as cancelled with the carrier: number, package and carrier numbers, time. */
    public const META_CANCELLED = '_zipasgo_wc_cancelled_shipments';
    /** Shipping line meta: service the admin picked for the shipment instead of the checkout one. */
    public const ITEM_SHIPMENT_SERVICE_CODE = 'carrier_shipment_service_code';
    public const ITEM_SHIPMENT_SERVICE_NAME = 'carrier_shipment_service_name';
    public const ITEM_SHIPMENT_USE_LIABILITY = 'carrier_shipment_use_liability';

    /** Recurring Action Scheduler hook that refreshes tracking. */
    public const TRACKING_HOOK = 'zipasgo_wc_tracking_cron';

    /** One-off hook (wp-cron) used for the first check after a shipment is created. */
    public const TRACKING_SINGLE_HOOK = 'zipasgo_wc_sync_tracking_events';

    /**
     * @var ZIPASGO_WC_Service_Provider_Interface|null|false
     */
    private static $provider = false;

    /**
     * Registers runtime hooks.
     */
    public static function init(): void
    {
        add_action('woocommerce_order_status_processing', array(__CLASS__, 'maybe_create_shipment'), 20, 1);
        add_action('woocommerce_order_status_completed', array(__CLASS__, 'maybe_create_shipment'), 20, 1);
        add_action('woocommerce_order_status_cancelled', array(__CLASS__, 'flag_cancelled_order'), 20, 1);
        add_action('woocommerce_order_status_refunded', array(__CLASS__, 'flag_cancelled_order'), 20, 1);
        add_action(self::TRACKING_SINGLE_HOOK, array(__CLASS__, 'sync_tracking_by_id'), 10, 1);
        add_action(self::TRACKING_HOOK, array(__CLASS__, 'run_tracking_batch'));
        add_action('admin_init', array(__CLASS__, 'ensure_tracking_schedule'));
        add_action('woocommerce_update_options_shipping_' . ZIPASGO_WC_Variant_Config::settings_page_id(), array(__CLASS__, 'ensure_tracking_schedule'), 30);
        add_filter('woocommerce_available_payment_gateways', array(__CLASS__, 'filter_payment_gateways'));
        add_action('woocommerce_email_order_meta', array(__CLASS__, 'render_email_tracking'), 20, 3);
        add_action('woocommerce_order_details_after_order_table', array(__CLASS__, 'render_customer_tracking'));
    }

    /**
     * Returns the configured service provider, or null when none is usable.
     */
    public static function provider(): ?ZIPASGO_WC_Service_Provider_Interface
    {
        if (self::$provider !== false) {
            return self::$provider;
        }

        $provider_class = ZIPASGO_WC_Variant_Config::service_provider_class();
        $provider_class = apply_filters(ZIPASGO_WC_Variant_Config::hook('service_provider_class'), $provider_class, null);

        self::$provider = null;
        if (is_string($provider_class) && $provider_class !== '' && class_exists($provider_class)) {
            $provider = new $provider_class();
            if ($provider instanceof ZIPASGO_WC_Service_Provider_Interface) {
                self::$provider = $provider;
            }
        }

        return self::$provider;
    }

    /**
     * Returns the order's shipping line that uses this carrier, if any.
     *
     * @param WC_Order $order
     */
    public static function shipping_item($order): ?WC_Order_Item_Shipping
    {
        if (! $order instanceof WC_Order) {
            return null;
        }

        foreach ($order->get_items('shipping') as $item) {
            if (self::is_own_item($item)) {
                return $item;
            }
        }

        return null;
    }

    /**
     * Whether a shipping line was made by this variant (other variants use the same meta keys).
     *
     * @param mixed $item
     */
    public static function is_own_item($item): bool
    {
        if (! $item instanceof WC_Order_Item_Shipping) {
            return false;
        }

        $method_id = ZIPASGO_WC_Variant_Config::method_id();
        $item_method = (string) $item->get_method_id();

        return $item_method === $method_id || strpos($item_method, $method_id . ':') === 0;
    }

    /**
     * Saves what the carrier booked (service and price) on the order, without saving the order.
     *
     * @param array<string, mixed> $booked service, code, currency, net, gross, vat_rate
     * @return string Booked service name, '' when the carrier did not say.
     */
    public static function store_booked(WC_Order $order, array $booked): string
    {
        $service = isset($booked['service']) ? trim((string) $booked['service']) : '';
        $net = isset($booked['net']) && is_numeric($booked['net']) ? (float) $booked['net'] : null;
        if ($service === '' && $net === null) {
            return '';
        }

        $item = self::shipping_item($order);
        $chosen = $item ? self::service_name($item) : '';
        $order->update_meta_data(self::META_BOOKED, array(
            'service'  => $service,
            'code'     => isset($booked['code']) ? (string) $booked['code'] : '',
            'net'      => $net,
            'gross'    => isset($booked['gross']) && is_numeric($booked['gross']) ? (float) $booked['gross'] : null,
            'vat_rate' => isset($booked['vat_rate']) && is_numeric($booked['vat_rate']) ? (float) $booked['vat_rate'] : null,
            'currency' => ! empty($booked['currency']) ? strtoupper((string) $booked['currency']) : $order->get_currency(),
            'matches'  => $service === '' || $chosen === '' || strcasecmp($service, $chosen) === 0,
            'price'    => $net,
            'insurance' => isset($booked['insurance']) && is_array($booked['insurance']) ? $booked['insurance'] : null,
        ));
        $order->delete_meta_data(self::META_BOOKED_LOOKUP);

        return $service;
    }

    /**
     * What the carrier charges for the shipment ("buy price"), or null when it is not known yet.
     *
     * @param WC_Order $order
     * @return array{net: float, gross: float|null, currency: string, service: string, matches: bool}|null
     */
    public static function buy_price($order): ?array
    {
        $booked = $order instanceof WC_Order ? $order->get_meta(self::META_BOOKED, true) : null;
        if (! is_array($booked)) {
            return null;
        }

        // Bookings saved before the net/gross split kept one "price".
        $net = $booked['net'] ?? ($booked['price'] ?? null);
        if (! is_numeric($net)) {
            return null;
        }

        return array(
            'net'      => (float) $net,
            'gross'    => isset($booked['gross']) && is_numeric($booked['gross']) ? (float) $booked['gross'] : null,
            'currency' => ! empty($booked['currency']) ? (string) $booked['currency'] : $order->get_currency(),
            'service'  => isset($booked['service']) ? (string) $booked['service'] : '',
            'matches'  => ! isset($booked['matches']) || (bool) $booked['matches'],
            'insurance' => isset($booked['insurance']) && is_array($booked['insurance']) ? $booked['insurance'] : null,
        );
    }

    /**
     * What the customer paid for shipping ("sell price").
     *
     * @param WC_Order $order
     * @return array{net: float, gross: float, currency: string}|null
     */
    public static function sell_price($order): ?array
    {
        $item = self::shipping_item($order);
        if (! $item) {
            return null;
        }

        // The COD fee the customer paid is part of what they paid for delivery.
        $cod_fee = ZIPASGO_WC_Variant_Config::supports_cash_on_delivery() ? ZIPASGO_WC_Cash_On_Delivery::order_fee($order) : array('net' => 0.0, 'tax' => 0.0);
        $net = (float) $item->get_total() + $cod_fee['net'];

        return array(
            'net'      => $net,
            'gross'    => $net + (float) $item->get_total_tax() + $cod_fee['tax'],
            'currency' => $order->get_currency(),
        );
    }

    /**
     * Sell minus buy, both without VAT; null when either is unknown or the currencies differ.
     *
     * @param array<string, mixed>|null $buy
     * @param array<string, mixed>|null $sell
     */
    public static function margin(?array $buy, ?array $sell): ?float
    {
        if ($buy === null || $sell === null || strcasecmp((string) $buy['currency'], (string) $sell['currency']) !== 0) {
            return null;
        }

        return round((float) $sell['net'] - (float) $buy['net'], 2);
    }

    public static function format_money(float $amount, string $currency): string
    {
        return html_entity_decode(wp_strip_all_tags(wc_price($amount, array('currency' => $currency))), ENT_QUOTES, 'UTF-8');
    }

    /**
     * Fills in the buy price of shipments booked before it was saved, from the carrier's shipments list
     * (newest first). Stops when all are found or after a few pages; an order not found is tried again a day later.
     *
     * @param WC_Order[] $orders
     * @return int Orders updated.
     */
    public static function backfill_booked(array $orders): int
    {
        static $pages = array();

        $wanted = array();
        foreach ($orders as $order) {
            if (! $order instanceof WC_Order || self::buy_price($order) !== null) {
                continue;
            }
            $number = (string) $order->get_meta(self::META_SHIPMENT, true);
            $tried = (int) $order->get_meta(self::META_BOOKED_LOOKUP, true);
            if ($number !== '' && ($tried === 0 || $tried < time() - DAY_IN_SECONDS)) {
                $wanted[$number] = $order;
            }
        }

        $provider = self::provider();
        if ($wanted === array() || ! $provider) {
            return 0;
        }

        $per_page = 50;
        $max_pages = max(1, (int) apply_filters(ZIPASGO_WC_Variant_Config::hook('booked_lookup_pages'), 10));
        $updated = 0;

        for ($page = 1; $page <= $max_pages && $wanted !== array(); $page++) {
            if (! isset($pages[$page])) {
                try {
                    $pages[$page] = $provider->list_shipments($page, $per_page, ZIPASGO_WC_Variant_Config::carrier_settings());
                } catch (Throwable $e) {
                    self::log('warning', 'Could not read the shipments list for buy prices: ' . $e->getMessage());
                    break;
                }
            }

            foreach ($pages[$page] as $listed) {
                $number = (string) ($listed['number'] ?? '');
                if (isset($wanted[$number]) && ! empty($listed['booked'])) {
                    if (self::store_booked($wanted[$number], (array) $listed['booked']) !== '' || self::buy_price($wanted[$number]) !== null) {
                        $wanted[$number]->save();
                        $updated++;
                    }
                    unset($wanted[$number]);
                }
            }

            if (count($pages[$page]) < $per_page) {
                break;
            }
        }

        foreach ($wanted as $order) {
            $order->update_meta_data(self::META_BOOKED_LOOKUP, time());
            $order->save();
        }

        return $updated;
    }

    /**
     * @param WC_Order $order
     */
    public static function uses_carrier($order): bool
    {
        return self::shipping_item($order) !== null;
    }

    /**
     * API service code saved on the shipping line.
     */
    public static function service_code(WC_Order_Item_Shipping $item): string
    {
        // A service the admin picked for the shipment (kept apart from the checkout meta, which the order form can save over).
        $chosen = (string) $item->get_meta(self::ITEM_SHIPMENT_SERVICE_CODE, true);

        return $chosen !== '' ? $chosen : self::checkout_service_code($item);
    }

    /**
     * API service code of the rate the customer chose at checkout.
     */
    public static function checkout_service_code(WC_Order_Item_Shipping $item): string
    {
        // Prefer the API's own code (e.g. "S21"); carrier_offer_id is a lowercased slug kept for older orders.
        $code = (string) $item->get_meta('carrier_service_code', true);
        if ($code === '') {
            $code = (string) $item->get_meta('carrier_offer_id', true);
        }

        $method_id = (string) $item->get_method_id();
        if ($code === '' && strpos($method_id, ':') !== false) {
            $parts = explode(':', $method_id, 2);
            $code = (string) $parts[1];
        }

        return $code;
    }

    /**
     * Service name shown for the order (falls back to the shipping line title).
     */
    public static function service_name(WC_Order_Item_Shipping $item): string
    {
        $chosen = (string) $item->get_meta(self::ITEM_SHIPMENT_SERVICE_NAME, true);
        if ($chosen !== '' && (string) $item->get_meta(self::ITEM_SHIPMENT_SERVICE_CODE, true) !== '') {
            return $chosen;
        }

        return self::checkout_service_name($item);
    }

    /**
     * Service the customer chose at checkout.
     */
    public static function checkout_service_name(WC_Order_Item_Shipping $item): string
    {
        $name = (string) $item->get_meta('carrier_service_name', true);

        return $name !== '' ? $name : (string) $item->get_name();
    }

    /**
     * Whether the admin picked another service for the shipment than the customer chose.
     */
    public static function service_changed(WC_Order_Item_Shipping $item): bool
    {
        return (string) $item->get_meta(self::ITEM_SHIPMENT_SERVICE_CODE, true) !== '';
    }

    /**
     * Services the carrier offers for this order now, one per service code, cheapest first.
     * Prices are what the carrier charges, as the API returns them.
     *
     * @param WC_Order $order
     * @return array<int, array{code: string, name: string, cost: float, currency: string, use_liability: string}>
     * @throws RuntimeException When the carrier cannot be asked.
     */
    public static function service_offers($order, bool $fresh = false): array
    {
        // COD orders get other offers (only services that collect cash, with their fee).
        $cache_key = ZIPASGO_WC_Variant_Config::slug() . '_order_offers_' . $order->get_id()
            . (ZIPASGO_WC_Cash_On_Delivery::is_cod_order($order) ? '_cod_' . md5((string) ZIPASGO_WC_Cash_On_Delivery::order_amount($order)) : '');
        if (! $fresh) {
            $cached = get_transient($cache_key);
            if (is_array($cached)) {
                return $cached;
            }
        }

        $provider = self::provider();
        if (! $provider) {
            throw new RuntimeException(__('The carrier service provider is not available.', 'zipasgo-woocommerce-shipping'));
        }

        // Ask as at checkout (insured or not), whatever service was picked since.
        $package = self::package_from_order($order);
        $item = self::shipping_item($order);
        $insured = $item ? (string) $item->get_meta('carrier_use_liability', true) : '';
        if ($insured === 'yes' || $insured === 'no') {
            $package['use_liability'] = $insured === 'yes';
        }
        $offers = $provider->get_offers($package, ZIPASGO_WC_Variant_Config::carrier_settings());

        $by_code = array();
        foreach ($offers as $offer) {
            if (! is_array($offer) || ! isset($offer['cost'])) {
                continue;
            }
            $code = isset($offer['service_code']) && (string) $offer['service_code'] !== ''
                ? (string) $offer['service_code']
                : (string) ($offer['id'] ?? '');
            if ($code === '') {
                continue;
            }

            $key = strtolower($code);
            $cost = (float) $offer['cost'];
            if (isset($by_code[$key]) && $by_code[$key]['cost'] <= $cost) {
                continue;
            }
            $by_code[$key] = array(
                'code'          => $code,
                'name'          => (string) ($offer['service_name'] ?? $offer['label'] ?? $code),
                'cost'          => $cost,
                'currency'      => ! empty($offer['currency']) ? strtoupper((string) $offer['currency']) : $order->get_currency(),
                'use_liability' => isset($offer['use_liability']) ? ($offer['use_liability'] ? 'yes' : 'no') : '',
            );
        }

        $list = array_values($by_code);
        usort($list, static function ($a, $b) {
            return $a['cost'] <=> $b['cost'];
        });
        set_transient($cache_key, $list, 15 * MINUTE_IN_SECONDS);

        return $list;
    }

    /**
     * Makes the order's next shipment use another service. The customer's shipping line (name and price) stays.
     *
     * @param WC_Order $order
     * @return array{ok: bool, message: string}
     */
    public static function change_service($order, string $code): array
    {
        $item = self::shipping_item($order);
        if (! $item) {
            /* translators: 1: order number, 2: carrier name */
            return self::result(false, sprintf(__('Order #%1$s is not shipped with %2$s.', 'zipasgo-woocommerce-shipping'), $order->get_order_number(), ZIPASGO_WC_Variant_Config::carrier_name()));
        }

        self::migrate_cancelled($order);
        $existing = (string) $order->get_meta(self::META_SHIPMENT, true);
        if ($existing !== '') {
            /* translators: 1: order number, 2: shipment number */
            return self::result(false, sprintf(__('Order #%1$s already has shipment %2$s; its service can no longer be changed.', 'zipasgo-woocommerce-shipping'), $order->get_order_number(), $existing));
        }

        $find = static function (array $offers) use ($code): ?array {
            foreach ($offers as $offer) {
                if (strcasecmp($offer['code'], $code) === 0) {
                    return $offer;
                }
            }

            return null;
        };

        try {
            $offer = $find(self::service_offers($order));
            if ($offer === null) {
                $offer = $find(self::service_offers($order, true));
            }
        } catch (Throwable $e) {
            return self::result(false, rtrim(trim(wp_strip_all_tags($e->getMessage())), '.') . '.');
        }

        if ($offer === null) {
            return self::result(false, __('This service is not available for the order any more. Choose another one.', 'zipasgo-woocommerce-shipping'));
        }

        $old_name = self::service_name($item);
        if (strcasecmp(self::service_code($item), $offer['code']) === 0) {
            return self::result(true, sprintf(
                /* translators: %s: service name */
                __('The order already uses %s.', 'zipasgo-woocommerce-shipping'),
                $old_name
            ));
        }

        if (strcasecmp(self::checkout_service_code($item), $offer['code']) === 0) {
            // Back to the customer's choice.
            $item->delete_meta_data(self::ITEM_SHIPMENT_SERVICE_CODE);
            $item->delete_meta_data(self::ITEM_SHIPMENT_SERVICE_NAME);
            $item->delete_meta_data(self::ITEM_SHIPMENT_USE_LIABILITY);
        } else {
            $item->update_meta_data(self::ITEM_SHIPMENT_SERVICE_CODE, $offer['code']);
            $item->update_meta_data(self::ITEM_SHIPMENT_SERVICE_NAME, $offer['name']);
            // Insure as the offer was priced: the carrier may not insure every service.
            $item->update_meta_data(self::ITEM_SHIPMENT_USE_LIABILITY, $offer['use_liability']);
        }
        $item->save();

        // An earlier failure was about the old service.
        $order->delete_meta_data(self::META_ERROR);
        $order->add_order_note(sprintf(
            /* translators: 1: carrier name, 2: old service, 3: new service, 4: carrier price */
            __('%1$s service changed from %2$s to %3$s (%4$s) for the shipment. The shipping price the customer paid is unchanged.', 'zipasgo-woocommerce-shipping'),
            ZIPASGO_WC_Variant_Config::carrier_name(),
            $old_name,
            $offer['name'],
            self::format_money($offer['cost'], $offer['currency'])
        ), 0, true);
        $order->save();

        return self::result(true, sprintf(
            /* translators: %s: service name */
            __('Service changed to %s. Create the shipment when ready.', 'zipasgo-woocommerce-shipping'),
            $offer['name']
        ));
    }

    /**
     * Status hook callback: creates the shipment automatically.
     *
     * @param int $order_id
     */
    public static function maybe_create_shipment($order_id): void
    {
        $order = wc_get_order((int) $order_id);
        if ($order instanceof WC_Order && (string) $order->get_meta(self::META_CANCEL_NEEDED, true) !== '') {
            // Back from Cancelled: the booked shipment is wanted again.
            $order->delete_meta_data(self::META_CANCEL_NEEDED);
            $order->save();
        }

        self::create_shipment((int) $order_id, false);
    }

    /**
     * Status hook callback: a cancelled or refunded order whose shipment is still booked.
     * The API offers no way to cancel a shipment, so the admin is told to cancel it with the carrier.
     *
     * @param int $order_id
     */
    public static function flag_cancelled_order($order_id): void
    {
        $order = wc_get_order((int) $order_id);
        if (! $order instanceof WC_Order) {
            return;
        }

        $shipment = (string) $order->get_meta(self::META_SHIPMENT, true);
        if ($shipment === '' || (string) $order->get_meta(self::META_TRACKING_FINAL, true) !== '' || (string) $order->get_meta(self::META_CANCEL_NEEDED, true) !== '') {
            return;
        }

        $carrier_name = ZIPASGO_WC_Variant_Config::carrier_name();
        $order->update_meta_data(self::META_CANCEL_NEEDED, time());
        $order->add_order_note(sprintf(
            /* translators: 1: carrier name, 2: shipment number */
            __('%1$s shipment %2$s is still booked: changing the order status does not cancel it. Cancel it in your %1$s account so it is not picked up or charged, then click "Mark as cancelled" in the %1$s box.', 'zipasgo-woocommerce-shipping'),
            $carrier_name,
            $shipment
        ));
        $order->save();
    }

    /**
     * Records that the admin cancelled the shipment with the carrier. The shipment moves to the order's
     * cancelled shipments, tracking stops and its labels are deleted, so the order can be shipped again.
     *
     * @param WC_Order $order
     * @return array{ok: bool, message: string}
     */
    public static function mark_cancelled($order): array
    {
        $shipment = (string) $order->get_meta(self::META_SHIPMENT, true);
        if ($shipment === '') {
            /* translators: %s: order number */
            return self::result(false, sprintf(__('Order #%s has no shipment.', 'zipasgo-woocommerce-shipping'), $order->get_order_number()));
        }

        self::archive_cancelled_shipment($order);
        $order->add_order_note(sprintf(
            /* translators: 1: carrier name, 2: shipment number */
            __('%1$s shipment %2$s marked as cancelled. Tracking stopped and its label was deleted. Use "Create shipment" in the %1$s box, or set the order to Processing, to ship it again.', 'zipasgo-woocommerce-shipping'),
            ZIPASGO_WC_Variant_Config::carrier_name(),
            $shipment
        ));
        $order->save();

        /* translators: 1: order number, 2: shipment number */
        return self::result(true, sprintf(__('Order #%1$s: shipment %2$s marked as cancelled.', 'zipasgo-woocommerce-shipping'), $order->get_order_number(), $shipment));
    }

    /**
     * Moves the current shipment to the cancelled list and clears it from the order, without saving the order.
     *
     * @param WC_Order $order
     */
    private static function archive_cancelled_shipment($order): void
    {
        $shipment = (string) $order->get_meta(self::META_SHIPMENT, true);
        if ($shipment === '') {
            return;
        }

        $cancelled = self::cancelled_shipments($order);
        $cancelled[] = array(
            'number'          => $shipment,
            'packages'        => self::package_numbers($order),
            'carrier_numbers' => self::carrier_numbers($order),
            'time'            => time(),
        );
        $order->update_meta_data(self::META_CANCELLED, $cancelled);

        foreach (self::label_file_map($order) as $files) {
            foreach ((array) $files as $file) {
                $path = self::labels_dir() . '/' . $file;
                if (is_file($path)) {
                    wp_delete_file($path);
                }
            }
        }

        foreach (array(
            self::META_SHIPMENT,
            self::META_PACKAGE_NUMBERS,
            self::META_PACKAGES,
            self::META_LABEL_FILES,
            self::META_ERROR,
            self::META_EVENTS,
            self::META_TRACKING_STATUS,
            self::META_TRACKING_CHECKED,
            self::META_TRACKING_FINAL,
            self::META_BOOKED,
            self::META_BOOKED_LOOKUP,
            self::META_CANCEL_NEEDED,
        ) as $key) {
            $order->delete_meta_data($key);
        }
        self::update_search_meta($order);

        wp_clear_scheduled_hook(self::TRACKING_SINGLE_HOOK, array((int) $order->get_id()));
    }

    /**
     * Shipments of the order that were marked as cancelled, oldest first.
     *
     * @param WC_Order $order
     * @return array<int, array{number: string, packages: array<int, string>, carrier_numbers: array<int, string>, time: int}>
     */
    public static function cancelled_shipments($order): array
    {
        $cancelled = $order->get_meta(self::META_CANCELLED, true);

        return is_array($cancelled) ? array_values(array_filter($cancelled, static function ($entry) {
            return is_array($entry) && ! empty($entry['number']);
        })) : array();
    }

    /**
     * Version 1.0.0 kept a shipment marked as cancelled on the order: move it to the cancelled list.
     *
     * @param WC_Order $order
     */
    public static function migrate_cancelled($order): bool
    {
        if ((string) $order->get_meta(self::META_SHIPMENT, true) === '' || (string) $order->get_meta(self::META_TRACKING_FINAL, true) !== 'cancelled') {
            return false;
        }

        self::archive_cancelled_shipment($order);
        $order->save();

        return true;
    }

    /**
     * Problems in the data sent for a shipment that the carrier accepts but that can cost money or delay
     * customs: products without weight or size (a 1 kg, 10 × 10 × 10 cm parcel is assumed) and, outside the EU,
     * products without an HS code.
     *
     * @param WC_Order $order
     * @return array<int, string>
     */
    public static function shipment_warnings($order): array
    {
        $no_weight = array();
        $no_size = array();
        $no_hs = array();
        $country = strtoupper((string) $order->get_shipping_country());
        $outside_eu = $country !== '' && function_exists('WC') && WC()->countries
            && ! in_array($country, WC()->countries->get_european_union_countries(), true);

        foreach ($order->get_items('line_item') as $item) {
            $product = $item instanceof WC_Order_Item_Product ? $item->get_product() : null;
            if (! $product instanceof WC_Product || $product->is_virtual()) {
                continue;
            }
            $size = ZIPASGO_WC_Package_Defaults::for_product($product);
            $name = $product->get_name();
            if ((float) ($size['weight'] ?? 0) <= 0) {
                $no_weight[] = $name;
            }
            if ((float) ($size['length'] ?? 0) <= 0 || (float) ($size['width'] ?? 0) <= 0 || (float) ($size['height'] ?? 0) <= 0) {
                $no_size[] = $name;
            }
            if ($outside_eu && ZIPASGO_WC_Package_Defaults::hs_code_for_product($product) === '') {
                $no_hs[] = $name;
            }
        }

        $warnings = array();
        if ($no_weight !== array()) {
            /* translators: %s: product names */
            $warnings[] = sprintf(__('No weight for %s: 1 kg was sent for each.', 'zipasgo-woocommerce-shipping'), implode(', ', array_unique($no_weight)));
        }
        if ($no_size !== array()) {
            /* translators: %s: product names */
            $warnings[] = sprintf(__('No full size for %s: 10 cm was sent for each missing side.', 'zipasgo-woocommerce-shipping'), implode(', ', array_unique($no_size)));
        }
        if ($no_hs !== array()) {
            /* translators: %s: product names */
            $warnings[] = sprintf(__('No HS code for %s; customs may hold the parcel.', 'zipasgo-woocommerce-shipping'), implode(', ', array_unique($no_hs)));
        }

        return $warnings;
    }

    /**
     * Creates the remote shipment, saves its numbers and labels, and records failures on the order.
     *
     * @param int|WC_Order $order_or_id
     * @param bool $manual True when an admin asked for it (shows messages instead of staying quiet).
     * @return array{ok: bool, message: string}
     */
    public static function create_shipment($order_or_id, bool $manual = true): array
    {
        $order = $order_or_id instanceof WC_Order ? $order_or_id : wc_get_order($order_or_id);
        $carrier_name = ZIPASGO_WC_Variant_Config::carrier_name();

        if (! $order instanceof WC_Order) {
            return self::result(false, __('Order not found.', 'zipasgo-woocommerce-shipping'));
        }

        self::migrate_cancelled($order);
        $existing = (string) $order->get_meta(self::META_SHIPMENT, true);
        if ($existing !== '') {
            /* translators: %s: shipment number */
            return self::result(false, sprintf(__('Order #%1$s already has shipment %2$s.', 'zipasgo-woocommerce-shipping'), $order->get_order_number(), $existing));
        }

        $item = self::shipping_item($order);
        if (! $item) {
            /* translators: 1: order number, 2: carrier name */
            return self::result(false, sprintf(__('Order #%1$s is not shipped with %2$s.', 'zipasgo-woocommerce-shipping'), $order->get_order_number(), $carrier_name));
        }

        // Carriers without cash on delivery must not get a shipment (or label) the courier cannot collect for.
        if (! ZIPASGO_WC_Variant_Config::supports_cash_on_delivery() && $order->get_payment_method() === 'cod') {
            /* translators: 1: carrier name, 2: carrier name */
            $message = sprintf(__('%1$s shipment and label were not created: %2$s does not support cash on delivery. Change the payment method or ship this order another way.', 'zipasgo-woocommerce-shipping'), $carrier_name, $carrier_name);

            if ((string) $order->get_meta(self::META_COD_SKIPPED, true) === '') {
                $order->add_order_note($message);
                $order->update_meta_data(self::META_COD_SKIPPED, 'yes');
                $order->update_meta_data(self::META_ERROR, array('message' => $message, 'time' => time()));
                $order->save();
            }

            return self::result(false, $message);
        }

        $provider = self::provider();
        if (! $provider) {
            return self::result(false, __('The carrier service provider is not available.', 'zipasgo-woocommerce-shipping'));
        }

        // Parcel machine orders wait until the carrier's API can be told which machine to deliver to.
        $terminal = ZIPASGO_WC_Terminals::for_order($order);
        if ($terminal !== null && (! method_exists($provider, 'shipment_terminal_payload') || $provider->shipment_terminal_payload($terminal) === array())) {
            $message = sprintf(
                /* translators: 1: carrier name, 2: parcel machine name and address, 3: carrier name */
                __('%1$s shipment was not created: the customer chose parcel machine %2$s, and this plugin cannot yet tell %3$s which parcel machine to deliver to. Create this shipment in your %3$s account.', 'zipasgo-woocommerce-shipping'),
                $carrier_name,
                ZIPASGO_WC_Terminals::format($terminal),
                $carrier_name
            );
            if ((string) $order->get_meta(self::META_TERMINAL_SKIPPED, true) === '') {
                $order->add_order_note($message);
                $order->update_meta_data(self::META_TERMINAL_SKIPPED, 'yes');
                $order->update_meta_data(self::META_ERROR, array('message' => $message, 'time' => time()));
                $order->save();
            }

            return self::result(false, $message);
        }

        $settings = ZIPASGO_WC_Variant_Config::carrier_settings();

        try {
            $shipment = $provider->create_shipment(
                array(
                    'service_code' => self::service_code($item),
                    'service_name' => self::service_name($item),
                    'package'      => self::package_from_order($order, $item),
                ),
                $settings
            );

            $shipment_number = isset($shipment['number']) ? (string) $shipment['number'] : '';
            if ($shipment_number === '') {
                throw new RuntimeException(__('the carrier did not return a shipment number', 'zipasgo-woocommerce-shipping'));
            }
        } catch (Throwable $e) {
            $message = rtrim(trim(wp_strip_all_tags($e->getMessage())), '.');
            $order->update_meta_data(self::META_ERROR, array('message' => $message, 'time' => time()));
            $order->add_order_note(sprintf(
                /* translators: 1: carrier name, 2: API error message */
                __('%1$s shipment was not created: %2$s. Fix the problem and use "Create shipment" in the %1$s box to try again.', 'zipasgo-woocommerce-shipping'),
                $carrier_name,
                $message !== '' ? $message : __('unknown error', 'zipasgo-woocommerce-shipping')
            ));
            $order->save();
            self::log('error', sprintf('Failed to create carrier shipment for order %d: %s', $order->get_id(), $message));

            /* translators: 1: order number, 2: API error message */
            return self::result(false, sprintf(__('Order #%1$s: shipment not created: %2$s', 'zipasgo-woocommerce-shipping'), $order->get_order_number(), $message));
        }

        $packages = array();
        $package_numbers = array();
        $raw_packages = isset($shipment['packages']) && is_array($shipment['packages']) ? $shipment['packages'] : array();
        foreach ($raw_packages as $package_data) {
            if (! is_array($package_data) || ! isset($package_data['number']) || (string) $package_data['number'] === '') {
                continue;
            }

            $number = (string) $package_data['number'];
            $package_numbers[] = $number;
            $packages[$number] = array(
                'number'          => $number,
                'external_number' => isset($package_data['external_number']) ? (string) $package_data['external_number'] : '',
                'status'          => isset($package_data['status']) ? (string) $package_data['status'] : '',
            );
        }

        $order->update_meta_data(self::META_SHIPMENT, $shipment_number);
        $order->update_meta_data(self::META_PACKAGE_NUMBERS, $package_numbers);
        $order->update_meta_data(self::META_PACKAGES, $packages);
        $order->delete_meta_data(self::META_ERROR);

        $chosen_service = self::service_name($item);
        $booked = isset($shipment['booked']) && is_array($shipment['booked']) ? $shipment['booked'] : array();
        if ($booked === array() && ! empty($shipment['booked_service'])) {
            $booked = array('service' => (string) $shipment['booked_service'], 'net' => $shipment['booked_price'] ?? null);
        }
        $booked_service = self::store_booked($order, $booked);
        $buy = self::buy_price($order);

        $order->add_order_note(sprintf(
            /* translators: 1: carrier name, 2: shipment number, 3: booked service, 4: package numbers */
            __('%1$s shipment %2$s created (%3$s). Packages: %4$s.', 'zipasgo-woocommerce-shipping'),
            $carrier_name,
            $shipment_number,
            $booked_service !== '' ? $booked_service : $chosen_service,
            $package_numbers !== array() ? implode(', ', $package_numbers) : '-'
        ));

        // Services sharing a code: the carrier picks one. Say so when it is not the one shown at checkout.
        if ($booked_service !== '' && strcasecmp($booked_service, $chosen_service) !== 0) {
            $order->add_order_note(sprintf(
                /* translators: 1: carrier name, 2: booked service, 3: price, 4: service shown at checkout, 5: service code */
                __('%1$s booked %2$s%3$s, not %4$s as shown at checkout. Both use code %5$s, and the carrier chooses between services that share a code.', 'zipasgo-woocommerce-shipping'),
                $carrier_name,
                $booked_service,
                $buy !== null ? ' (' . self::format_money($buy['net'], $buy['currency']) . ')' : '',
                $chosen_service,
                self::service_code($item)
            ));
        }
        $warnings = self::shipment_warnings($order);
        if ($warnings !== array()) {
            $order->add_order_note(sprintf(
                /* translators: 1: carrier name, 2: list of problems */
                __('%1$s shipment created with assumed values. %2$s Set them on the product, or as category defaults on the %1$s settings page, to get correct prices.', 'zipasgo-woocommerce-shipping'),
                $carrier_name,
                implode(' ', $warnings)
            ));
            self::log('warning', sprintf('Order %d shipment created with assumed values: %s', $order->get_id(), implode(' ', $warnings)));
        }
        self::update_search_meta($order);
        $order->save();

        $labels = self::fetch_labels($order);
        if (! $labels['ok']) {
            $order->add_order_note(sprintf(
                /* translators: 1: carrier name, 2: error */
                __('%1$s label not saved yet: %2$s Click "Download label" in the %1$s box to try again.', 'zipasgo-woocommerce-shipping'),
                $carrier_name,
                $labels['message']
            ));
        }

        if (! wp_next_scheduled(self::TRACKING_SINGLE_HOOK, array((int) $order->get_id()))) {
            wp_schedule_single_event(time() + 300, self::TRACKING_SINGLE_HOOK, array((int) $order->get_id()));
        }

        $message = sprintf(
            /* translators: 1: order number, 2: shipment number */
            __('Order #%1$s: shipment %2$s created.', 'zipasgo-woocommerce-shipping'),
            $order->get_order_number(),
            $shipment_number
        );
        if (! $labels['ok']) {
            $message .= ' ' . $labels['message'];
        }

        return self::result(true, $message);
    }

    /**
     * Downloads the labels of every package and saves them as files. Also stores carrier tracking numbers.
     *
     * @param WC_Order $order
     * @return array{ok: bool, message: string}
     */
    public static function fetch_labels($order): array
    {
        $provider = self::provider();
        $package_numbers = self::package_numbers($order);
        if (! $provider || $package_numbers === array()) {
            return self::result(false, __('The shipment has no packages to fetch labels for.', 'zipasgo-woocommerce-shipping'));
        }

        $settings = ZIPASGO_WC_Variant_Config::carrier_settings();
        $files = self::label_file_map($order);
        $packages = self::packages($order);
        $errors = array();

        foreach ($package_numbers as $number) {
            try {
                $labels = $provider->get_labels($number, $settings);
            } catch (Throwable $e) {
                $errors[] = $number . ': ' . $e->getMessage();
                continue;
            }

            $saved = array();
            foreach (array_values($labels) as $index => $label) {
                if (! is_array($label)) {
                    continue;
                }

                if (! empty($label['external_number'])) {
                    $packages[$number]['number'] = $number;
                    $packages[$number]['external_number'] = (string) $label['external_number'];
                }
                if (! empty($label['package_status'])) {
                    $packages[$number]['status'] = (string) $label['package_status'];
                }

                $content = isset($label['content']) ? base64_decode((string) $label['content'], true) : false;
                if (! is_string($content) || $content === '') {
                    continue;
                }

                $file = self::write_label_file($order, $number, $index, $content, (string) ($label['format'] ?? 'pdf'));
                if ($file !== '') {
                    $saved[] = $file;
                }
            }

            if ($saved !== array()) {
                foreach ($files[$number] ?? array() as $old) {
                    $old_path = self::labels_dir() . '/' . $old;
                    if (! in_array($old, $saved, true) && is_file($old_path)) {
                        wp_delete_file($old_path);
                    }
                }
                $files[$number] = $saved;
            } elseif (! isset($files[$number])) {
                $errors[] = $number . ': ' . __('the API returned no label', 'zipasgo-woocommerce-shipping');
            }
        }

        $order->update_meta_data(self::META_LABEL_FILES, $files);
        $order->update_meta_data(self::META_PACKAGES, $packages);
        self::update_search_meta($order);
        $order->save();

        if ($errors !== array()) {
            self::log('error', sprintf('Failed to fetch labels for order %d: %s', $order->get_id(), implode('; ', $errors)));

            /* translators: %s: error list */
            return self::result(false, sprintf(__('Labels could not be fetched: %s', 'zipasgo-woocommerce-shipping'), implode('; ', $errors)));
        }

        return self::result(true, __('Labels saved.', 'zipasgo-woocommerce-shipping'));
    }

    /**
     * Absolute paths of the order's label files; missing files are fetched again from the API.
     *
     * @param WC_Order $order
     * @return array<int, string>
     */
    public static function label_paths($order, bool $refetch_missing = true): array
    {
        if ((string) $order->get_meta(self::META_SHIPMENT, true) === '') {
            return array();
        }

        $collect = static function () use ($order): array {
            $paths = array();
            $missing = false;
            $files = self::label_file_map($order);
            foreach (self::package_numbers($order) as $number) {
                if (empty($files[$number])) {
                    $missing = true;
                    continue;
                }
                foreach ($files[$number] as $file) {
                    $path = self::labels_dir() . '/' . $file;
                    if (is_file($path)) {
                        $paths[] = $path;
                    } else {
                        $missing = true;
                    }
                }
            }

            return array($paths, $missing);
        };

        list($paths, $missing) = $collect();
        if ($missing && $refetch_missing) {
            self::fetch_labels($order);
            list($paths) = $collect();
        }

        return $paths;
    }

    /**
     * @param WC_Order $order
     */
    public static function has_labels($order): bool
    {
        return self::label_paths($order, false) !== array();
    }

    /**
     * Folder for label files, protected from direct web access.
     */
    public static function labels_dir(): string
    {
        $upload = wp_upload_dir(null, false);
        $dir = trailingslashit((string) $upload['basedir']) . ZIPASGO_WC_Variant_Config::slug() . '-labels';

        if (! is_dir($dir)) {
            wp_mkdir_p($dir);
        }

        if (is_dir($dir) && ! is_file($dir . '/.htaccess')) {
            // Apache; on nginx the random file names keep labels unguessable.
            file_put_contents($dir . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
            file_put_contents($dir . '/index.php', "<?php\n// Silence is golden.\n");
        }

        return $dir;
    }

    /**
     * Refreshes tracking for one order and records status changes.
     *
     * @param WC_Order $order
     * @return array{ok: bool, message: string}
     */
    public static function sync_tracking($order): array
    {
        self::migrate_cancelled($order);
        $shipment_number = (string) $order->get_meta(self::META_SHIPMENT, true);
        $provider = self::provider();
        if ($shipment_number === '' || ! $provider) {
            /* translators: %s: order number */
            return self::result(false, sprintf(__('Order #%s has no shipment to track.', 'zipasgo-woocommerce-shipping'), $order->get_order_number()));
        }

        try {
            $tracked = $provider->get_shipment_tracking($shipment_number, ZIPASGO_WC_Variant_Config::carrier_settings());
        } catch (Throwable $e) {
            $order->update_meta_data(self::META_TRACKING_CHECKED, time());
            $order->save();
            self::log('error', sprintf('Failed to sync tracking for order %d: %s', $order->get_id(), $e->getMessage()));

            /* translators: 1: order number, 2: error */
            return self::result(false, sprintf(__('Order #%1$s: tracking not updated: %2$s', 'zipasgo-woocommerce-shipping'), $order->get_order_number(), $e->getMessage()));
        }

        if (self::buy_price($order) === null) {
            self::backfill_booked(array($order));
        }

        $packages = self::packages($order);
        $events = $order->get_meta(self::META_EVENTS, true);
        $events = is_array($events) ? $events : array();
        $known = array();
        foreach ($events as $event) {
            $known[self::event_key($event)] = true;
        }

        $new_events = 0;
        $status_changes = array();
        foreach ($tracked as $package) {
            if (! is_array($package)) {
                continue;
            }

            $number = (string) ($package['number'] ?? '');
            if ($number === '') {
                $numbers = self::package_numbers($order);
                $number = (string) ($numbers[0] ?? $shipment_number);
            }

            $old_status = (string) ($packages[$number]['status'] ?? '');
            $new_status = (string) ($package['status'] ?? '');

            // The package status can lag behind its events (live: "init" with a "registered" event),
            // so a final event (e.g. delivered) also counts.
            $latest_event = null;
            foreach ((array) ($package['events'] ?? array()) as $event) {
                if (is_array($event) && ($latest_event === null || strcmp((string) ($event['date'] ?? ''), (string) ($latest_event['date'] ?? '')) > 0)) {
                    $latest_event = $event;
                }
            }
            if ($latest_event !== null && self::is_final_status((string) ($latest_event['status'] ?? '')) && ! self::is_final_status($new_status)) {
                $new_status = (string) $latest_event['status'];
            }
            $packages[$number]['number'] = $number;
            if (! empty($package['external_number'])) {
                $packages[$number]['external_number'] = (string) $package['external_number'];
            }
            if ($new_status !== '') {
                $packages[$number]['status'] = $new_status;
                if ($new_status !== $old_status) {
                    $status_changes[] = sprintf('%s: %s', $number, self::readable_status($new_status));
                }
            }

            foreach ((array) ($package['events'] ?? array()) as $event) {
                if (! is_array($event)) {
                    continue;
                }
                $event['package'] = $number;
                unset($event['raw']);
                $key = self::event_key($event);
                if (isset($known[$key])) {
                    continue;
                }
                $known[$key] = true;
                $events[] = $event;
                $new_events++;
            }
        }

        $statuses = array_filter(array_map(static function ($package) {
            return (string) ($package['status'] ?? '');
        }, $packages));
        $summary = $statuses !== array() ? implode(', ', array_unique($statuses)) : '';
        $final = $statuses !== array() && count(array_filter($statuses, array(__CLASS__, 'is_final_status'))) === count($statuses);
        $delivered = $final && count(array_filter($statuses, array(__CLASS__, 'is_delivered_status'))) === count($statuses);

        $order->update_meta_data(self::META_PACKAGES, $packages);
        $order->update_meta_data(self::META_EVENTS, $events);
        $order->update_meta_data(self::META_TRACKING_STATUS, $summary);
        $order->update_meta_data(self::META_TRACKING_CHECKED, time());
        if ($final) {
            $order->update_meta_data(self::META_TRACKING_FINAL, $delivered ? 'delivered' : 'closed');
        }
        self::update_search_meta($order);

        if ($status_changes !== array()) {
            $order->add_order_note(sprintf(
                /* translators: 1: carrier name, 2: list of package statuses */
                __('%1$s tracking: %2$s', 'zipasgo-woocommerce-shipping'),
                ZIPASGO_WC_Variant_Config::carrier_name(),
                implode('; ', $status_changes)
            ));
        }
        $order->save();

        $settings = ZIPASGO_WC_Variant_Config::carrier_settings();
        if ($delivered && isset($settings['complete_on_delivery']) && 'yes' === $settings['complete_on_delivery'] && $order->has_status(array('processing', 'on-hold'))) {
            $order->update_status('completed', sprintf(
                /* translators: %s: carrier name */
                __('%s reports the order as delivered.', 'zipasgo-woocommerce-shipping'),
                ZIPASGO_WC_Variant_Config::carrier_name()
            ));
        }

        $message = sprintf(
            /* translators: 1: order number, 2: status, 3: number of new events */
            _n('Order #%1$s: %2$s, %3$d new event.', 'Order #%1$s: %2$s, %3$d new events.', $new_events, 'zipasgo-woocommerce-shipping'),
            $order->get_order_number(),
            $summary !== '' ? implode(', ', array_map(array(__CLASS__, 'readable_status'), explode(', ', $summary))) : __('no status yet', 'zipasgo-woocommerce-shipping'),
            $new_events
        );

        return self::result(true, $message);
    }

    /**
     * Hook callback for the one-off tracking check.
     *
     * @param int $order_id
     */
    public static function sync_tracking_by_id($order_id): void
    {
        $order = wc_get_order((int) $order_id);
        if ($order instanceof WC_Order) {
            self::sync_tracking($order);
        }
    }

    /**
     * Recurring job: refreshes a batch of shipments that are not finished yet.
     */
    public static function run_tracking_batch(): void
    {
        $interval = self::tracking_interval_hours() * HOUR_IN_SECONDS;
        $statuses = array_diff(array_keys(wc_get_order_statuses()), array('wc-cancelled', 'wc-refunded', 'wc-failed', 'wc-checkout-draft'));

        $order_ids = wc_get_orders(array(
            'limit'        => (int) apply_filters(ZIPASGO_WC_Variant_Config::hook('tracking_batch_size'), 20),
            'return'       => 'ids',
            'status'       => $statuses,
            'orderby'      => 'date',
            'order'        => 'ASC',
            'date_created' => '>' . (time() - (int) apply_filters(ZIPASGO_WC_Variant_Config::hook('tracking_max_age_days'), 30) * DAY_IN_SECONDS),
            'meta_query'   => array(
                'relation' => 'AND',
                array('key' => self::META_SHIPMENT, 'compare' => 'EXISTS'),
                array('key' => self::META_TRACKING_FINAL, 'compare' => 'NOT EXISTS'),
                array(
                    'relation' => 'OR',
                    array('key' => self::META_TRACKING_CHECKED, 'compare' => 'NOT EXISTS'),
                    array('key' => self::META_TRACKING_CHECKED, 'value' => time() - $interval + 5 * MINUTE_IN_SECONDS, 'compare' => '<', 'type' => 'NUMERIC'),
                ),
            ),
        ));

        foreach ((array) $order_ids as $order_id) {
            self::sync_tracking_by_id((int) $order_id);
        }
    }

    /**
     * Makes sure the recurring tracking job exists with the configured interval.
     */
    public static function ensure_tracking_schedule(): void
    {
        if (! function_exists('as_has_scheduled_action') || ! function_exists('as_schedule_recurring_action')) {
            return;
        }

        $interval = self::tracking_interval_hours() * HOUR_IN_SECONDS;
        $option = ZIPASGO_WC_Variant_Config::option_key('tracking_schedule');
        $group = ZIPASGO_WC_Variant_Config::slug() . '-shipping';

        if ((int) get_option($option, 0) !== $interval) {
            as_unschedule_all_actions(self::TRACKING_HOOK, array(), $group);
            update_option($option, $interval, false);
        }

        if (! as_has_scheduled_action(self::TRACKING_HOOK, array(), $group)) {
            as_schedule_recurring_action(time() + MINUTE_IN_SECONDS, $interval, self::TRACKING_HOOK, array(), $group);
        }
    }

    /**
     * Removes the recurring job (plugin deactivation).
     */
    public static function unschedule(): void
    {
        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions(self::TRACKING_HOOK, array(), ZIPASGO_WC_Variant_Config::slug() . '-shipping');
        }
        delete_option(ZIPASGO_WC_Variant_Config::option_key('tracking_schedule'));
    }

    public static function tracking_interval_hours(): int
    {
        $settings = ZIPASGO_WC_Variant_Config::carrier_settings();
        $hours = isset($settings['tracking_interval']) ? (int) $settings['tracking_interval'] : 2;

        return max(1, min(24, $hours > 0 ? $hours : 2));
    }

    /**
     * Status after which a package is no longer followed. Adjust with the {slug}_wc_tracking_final_statuses filter.
     */
    public static function is_final_status(string $status): bool
    {
        $status = strtolower(trim($status));
        $final = (array) apply_filters(
            ZIPASGO_WC_Variant_Config::hook('tracking_final_statuses'),
            array('delivered', 'returned', 'returned_to_sender', 'cancelled', 'canceled', 'lost', 'destroyed')
        );

        return $status !== '' && (in_array($status, $final, true) || self::is_delivered_status($status));
    }

    public static function is_delivered_status(string $status): bool
    {
        $status = strtolower(trim($status));
        $delivered = (array) apply_filters(ZIPASGO_WC_Variant_Config::hook('tracking_delivered_statuses'), array('delivered'));

        return in_array($status, $delivered, true);
    }

    /**
     * Shipment state used by the admin list: none, failed, active or finished.
     *
     * @param WC_Order $order
     */
    public static function state($order): string
    {
        if ((string) $order->get_meta(self::META_SHIPMENT, true) === '') {
            return $order->get_meta(self::META_ERROR, true) ? 'failed' : 'none';
        }
        if ((string) $order->get_meta(self::META_CANCEL_NEEDED, true) !== '') {
            return 'cancel';
        }

        return (string) $order->get_meta(self::META_TRACKING_FINAL, true) !== '' ? 'finished' : 'active';
    }

    /**
     * @param WC_Order $order
     * @return array<int, string>
     */
    public static function package_numbers($order): array
    {
        $numbers = $order->get_meta(self::META_PACKAGE_NUMBERS, true);

        return is_array($numbers) ? array_values(array_filter(array_map('strval', $numbers))) : array();
    }

    /**
     * @param WC_Order $order
     * @return array<string, array<string, string>>
     */
    public static function packages($order): array
    {
        $packages = $order->get_meta(self::META_PACKAGES, true);
        $packages = is_array($packages) ? $packages : array();

        foreach (self::package_numbers($order) as $number) {
            if (! isset($packages[$number])) {
                $packages[$number] = array('number' => $number, 'external_number' => '', 'status' => '');
            }
        }

        return $packages;
    }

    /**
     * Carrier tracking numbers (e.g. Venipak's), one per package where known.
     *
     * @param WC_Order $order
     * @return array<int, string>
     */
    public static function carrier_numbers($order): array
    {
        $numbers = array();
        foreach (self::packages($order) as $package) {
            if (! empty($package['external_number'])) {
                $numbers[] = (string) $package['external_number'];
            }
        }

        return array_values(array_unique($numbers));
    }

    /**
     * @param WC_Order $order
     * @return array<int, array<string, string>>
     */
    public static function events($order): array
    {
        $events = $order->get_meta(self::META_EVENTS, true);
        $events = is_array($events) ? array_values(array_filter($events, 'is_array')) : array();
        usort($events, static function ($a, $b) {
            return strcmp((string) ($b['date'] ?? ''), (string) ($a['date'] ?? ''));
        });

        return $events;
    }

    /**
     * IDs of all orders whose shipping line uses this carrier, newest first.
     *
     * @return array<int, int>
     */
    public static function carrier_order_ids(): array
    {
        global $wpdb;

        $method_id = ZIPASGO_WC_Variant_Config::method_id();
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT oi.order_id FROM {$wpdb->prefix}woocommerce_order_items oi
             INNER JOIN {$wpdb->prefix}woocommerce_order_itemmeta im ON im.order_item_id = oi.order_item_id AND im.meta_key = 'method_id'
             WHERE oi.order_item_type = 'shipping' AND (im.meta_value = %s OR im.meta_value LIKE %s)
             ORDER BY oi.order_id DESC",
            $method_id,
            $wpdb->esc_like($method_id . ':') . '%'
        ));

        return array_map('intval', (array) $ids);
    }

    /**
     * Hides cash on delivery at checkout while a rate of this carrier that cannot collect cash is chosen
     * (every rate, for carriers without COD).
     *
     * @param array<string, WC_Payment_Gateway> $gateways
     * @return array<string, WC_Payment_Gateway>
     */
    public static function filter_payment_gateways($gateways)
    {
        if (! is_array($gateways) || ! isset($gateways['cod'])) {
            return $gateways;
        }

        if (is_admin() && ! wp_doing_ajax()) {
            return $gateways;
        }

        if (! function_exists('WC') || ! WC()->session) {
            return $gateways;
        }

        // With COD support, only services the carrier can collect cash for keep it (marked on the rate).
        if (ZIPASGO_WC_Variant_Config::supports_cash_on_delivery()) {
            if (! ZIPASGO_WC_Cash_On_Delivery::chosen_rates_allow_cod()) {
                unset($gateways['cod']);
            }

            return $gateways;
        }

        $method_id = ZIPASGO_WC_Variant_Config::method_id();
        foreach ((array) WC()->session->get('chosen_shipping_methods', array()) as $chosen) {
            $chosen = (string) $chosen;
            if ($chosen === $method_id || strpos($chosen, $method_id . ':') === 0) {
                unset($gateways['cod']);
                break;
            }
        }

        return $gateways;
    }

    /**
     * Adds carrier tracking numbers to customer emails.
     *
     * @param WC_Order $order
     * @param bool $sent_to_admin
     * @param bool $plain_text
     */
    public static function render_email_tracking($order, $sent_to_admin = false, $plain_text = false): void
    {
        if (! $order instanceof WC_Order || ! self::uses_carrier($order)) {
            return;
        }

        $numbers = self::carrier_numbers($order);
        if ($numbers === array()) {
            return;
        }

        $label = self::tracking_label($order);
        if ($plain_text) {
            $lines = array();
            foreach ($numbers as $number) {
                $url = self::tracking_url($number);
                $lines[] = $number . ($url !== '' ? ' (' . $url . ')' : '');
            }
            echo "\n" . esc_html($label) . ': ' . esc_html(implode(', ', $lines)) . "\n";
            return;
        }

        echo '<h2>' . esc_html__('Tracking', 'zipasgo-woocommerce-shipping') . '</h2>';
        echo '<p>' . esc_html($label) . ': ' . self::tracking_links_html($numbers) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in tracking_links_html().
    }

    /**
     * Shows tracking numbers and the latest status on the customer's order page.
     *
     * @param WC_Order $order
     */
    public static function render_customer_tracking($order): void
    {
        if (! $order instanceof WC_Order || ! self::uses_carrier($order)) {
            return;
        }

        $numbers = self::carrier_numbers($order);
        if ($numbers === array()) {
            return;
        }

        $status = (string) $order->get_meta(self::META_TRACKING_STATUS, true);
        echo '<section class="woocommerce-carrier-tracking">';
        echo '<h2>' . esc_html__('Tracking', 'zipasgo-woocommerce-shipping') . '</h2>';
        echo '<p>' . esc_html(self::tracking_label($order)) . ': ' . self::tracking_links_html($numbers); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in tracking_links_html().
        if ($status !== '') {
            echo '<br>' . esc_html__('Status:', 'zipasgo-woocommerce-shipping') . ' ' . esc_html(self::readable_status($status));
        }
        echo '</p></section>';
    }

    /**
     * Public tracking page of a carrier number, '' when the carrier has none.
     */
    public static function tracking_url(string $number): string
    {
        $template = ZIPASGO_WC_Variant_Config::tracking_url_template();

        return $template !== '' && $number !== '' ? str_replace('%s', rawurlencode($number), $template) : '';
    }

    /**
     * @param array<int, string> $numbers
     */
    private static function tracking_links_html(array $numbers): string
    {
        $links = array();
        foreach ($numbers as $number) {
            $url = self::tracking_url($number);
            $links[] = $url !== ''
                ? '<a href="' . esc_url($url) . '"><strong>' . esc_html($number) . '</strong></a>'
                : '<strong>' . esc_html($number) . '</strong>';
        }

        return implode(', ', $links);
    }

    /**
     * Translated name of a tracking status ("in_transit" -> "In transit"); unknown statuses are turned into words.
     * A shipment not yet handed over ("init", or no status yet) is "Waiting for pickup".
     */
    public static function readable_status(string $status): string
    {
        $key = str_replace(array(' ', '-'), '_', strtolower(trim($status)));
        $known = array(
            ''                   => __('Waiting for pickup', 'zipasgo-woocommerce-shipping'),
            'init'               => __('Waiting for pickup', 'zipasgo-woocommerce-shipping'),
            'registered'         => __('Registered', 'zipasgo-woocommerce-shipping'),
            'accepted'           => __('Accepted', 'zipasgo-woocommerce-shipping'),
            'picked_up'          => __('Picked up', 'zipasgo-woocommerce-shipping'),
            'in_transit'         => __('In transit', 'zipasgo-woocommerce-shipping'),
            'at_terminal'        => __('At terminal', 'zipasgo-woocommerce-shipping'),
            'out_for_delivery'   => __('Out for delivery', 'zipasgo-woocommerce-shipping'),
            'delivered'          => __('Delivered', 'zipasgo-woocommerce-shipping'),
            'returned'           => __('Returned', 'zipasgo-woocommerce-shipping'),
            'returned_to_sender' => __('Returned to sender', 'zipasgo-woocommerce-shipping'),
            'cancelled'          => __('Cancelled', 'zipasgo-woocommerce-shipping'),
            'canceled'           => __('Cancelled', 'zipasgo-woocommerce-shipping'),
            'lost'               => __('Lost', 'zipasgo-woocommerce-shipping'),
            'destroyed'          => __('Destroyed', 'zipasgo-woocommerce-shipping'),
        );
        if (isset($known[$key])) {
            return $known[$key];
        }
        $status = trim(str_replace(array('_', '-'), ' ', $status));

        return $status === '' ? '' : ucfirst(strtolower($status));
    }

    /**
     * @param WC_Order $order
     */
    private static function tracking_label($order): string
    {
        // The service the carrier booked can differ from the one chosen at checkout (services sharing a code).
        $booked = $order->get_meta(self::META_BOOKED, true);
        $service = is_array($booked) && ! empty($booked['service']) ? (string) $booked['service'] : '';
        if ($service === '') {
            $item = self::shipping_item($order);
            $service = $item ? self::service_name($item) : ZIPASGO_WC_Variant_Config::carrier_name();
        }

        /* translators: %s: shipping service name */
        return sprintf(__('%s tracking number', 'zipasgo-woocommerce-shipping'), $service);
    }

    /**
     * Builds a WooCommerce-like package from order data, used for the shipment request.
     *
     * @param WC_Order $order
     * @return array<string, mixed>
     */
    public static function package_from_order($order, ?WC_Order_Item_Shipping $shipping_item = null): array
    {
        $destination = array(
            'country'    => (string) $order->get_shipping_country(),
            'state'      => (string) $order->get_shipping_state(),
            'postcode'   => (string) $order->get_shipping_postcode(),
            'city'       => (string) $order->get_shipping_city(),
            'address'    => (string) $order->get_shipping_address_1(),
            'address_2'  => (string) $order->get_shipping_address_2(),
            'company'    => (string) $order->get_shipping_company(),
            'first_name' => (string) $order->get_shipping_first_name(),
            'last_name'  => (string) $order->get_shipping_last_name(),
            'phone'      => (string) ($order->get_shipping_phone() ?: $order->get_billing_phone()),
            'email'      => (string) $order->get_billing_email(),
        );

        $contents = array();
        $contents_weight = 0.0;
        foreach ($order->get_items('line_item') as $item_id => $item) {
            if (! $item instanceof WC_Order_Item_Product) {
                continue;
            }

            $product = $item->get_product();
            if (! $product instanceof WC_Product) {
                continue;
            }

            $qty = max(1, (int) $item->get_quantity());
            $size = ZIPASGO_WC_Package_Defaults::for_product($product);
            $contents_weight += (float) wc_get_weight($size['weight'], 'kg') * $qty;
            $contents[(string) $item_id] = array(
                'data'       => $product,
                'quantity'   => $qty,
                'line_total' => (float) $item->get_total(),
            );
        }

        $package = array(
            'package_id'      => 'order-' . $order->get_id(),
            'destination'     => $destination,
            'contents'        => $contents,
            'contents_weight' => $contents_weight,
        );

        // Insure the shipment only if the price the customer paid included insurance.
        $shipping_item = $shipping_item ?: self::shipping_item($order);
        $insured = '';
        if ($shipping_item && self::service_changed($shipping_item)) {
            $insured = (string) $shipping_item->get_meta(self::ITEM_SHIPMENT_USE_LIABILITY, true);
        }
        if ($insured === '' && $shipping_item) {
            $insured = (string) $shipping_item->get_meta('carrier_use_liability', true);
        }
        if ($insured === 'yes' || $insured === 'no') {
            $package['use_liability'] = $insured === 'yes';
        }

        // Cash on delivery: the courier collects the order total.
        if (ZIPASGO_WC_Cash_On_Delivery::is_cod_order($order)) {
            $package['cod_amount'] = ZIPASGO_WC_Cash_On_Delivery::order_amount($order);
        }

        // Delivery to the parcel machine the customer chose.
        $terminal = ZIPASGO_WC_Terminals::for_order($order);
        if ($terminal !== null) {
            $package['terminal'] = $terminal;
        }

        return $package;
    }

    /**
     * @param WC_Order $order
     * @return array<string, array<int, string>>
     */
    private static function label_file_map($order): array
    {
        $files = $order->get_meta(self::META_LABEL_FILES, true);

        return is_array($files) ? $files : array();
    }

    /**
     * Writes one label file and returns its file name ('' on failure).
     *
     * @param WC_Order $order
     */
    private static function write_label_file($order, string $package_number, int $index, string $content, string $format): string
    {
        $extension = strtolower(preg_replace('/[^a-z0-9]/i', '', $format) ?: 'pdf');
        $name = sprintf(
            '%d-%s-%d-%s.%s',
            $order->get_id(),
            sanitize_file_name($package_number),
            $index + 1,
            wp_generate_password(20, false, false),
            $extension
        );

        $written = file_put_contents(self::labels_dir() . '/' . $name, $content);
        if ($written === false) {
            self::log('error', sprintf('Could not write label file for order %d package %s.', $order->get_id(), $package_number));
            return '';
        }

        return $name;
    }

    /**
     * Keeps one searchable meta value with every shipment, package and carrier number.
     *
     * @param WC_Order $order
     */
    private static function update_search_meta($order): void
    {
        $values = array((string) $order->get_meta(self::META_SHIPMENT, true));
        foreach (self::cancelled_shipments($order) as $cancelled) {
            $values = array_merge($values, array((string) $cancelled['number']), (array) ($cancelled['packages'] ?? array()), (array) ($cancelled['carrier_numbers'] ?? array()));
        }
        foreach (self::packages($order) as $package) {
            $values[] = (string) ($package['number'] ?? '');
            $values[] = (string) ($package['external_number'] ?? '');
        }

        $order->update_meta_data(self::META_SEARCH, trim(implode(' ', array_unique(array_filter($values)))));
    }

    /**
     * @param array<string, mixed> $event
     */
    private static function event_key(array $event): string
    {
        return sprintf(
            '%s|%s|%s|%s',
            (string) ($event['package'] ?? ''),
            (string) ($event['status'] ?? ''),
            (string) ($event['date'] ?? ''),
            (string) ($event['location'] ?? '')
        );
    }

    /**
     * @return array{ok: bool, message: string}
     */
    private static function result(bool $ok, string $message): array
    {
        return array('ok' => $ok, 'message' => $message);
    }

    private static function log(string $level, string $message): void
    {
        if (function_exists('wc_get_logger')) {
            wc_get_logger()->log($level, $message, array('source' => ZIPASGO_WC_Variant_Config::logger_source()));
        }
    }
}
