<?php

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Admin screens for shipments: order box, Shipments page, label downloads and bulk actions.
 */
class ZIPASGO_WC_Shipments_Admin
{
    /**
     * @var string
     */
    private static $page_hook = '';

    public static function init(): void
    {
        add_action('add_meta_boxes', array(__CLASS__, 'add_meta_box'), 30, 2);
        add_action('admin_menu', array(__CLASS__, 'add_menu'), 60);
        add_filter('set-screen-option', array(__CLASS__, 'save_screen_option'), 10, 3);
        add_filter('set_screen_option_' . self::per_page_option(), array(__CLASS__, 'save_screen_option'), 10, 3);
        add_action('wp_ajax_' . ZIPASGO_WC_Variant_Config::hook('order_box'), array(__CLASS__, 'ajax_order_box'));
        add_action('admin_post_' . ZIPASGO_WC_Variant_Config::hook('labels'), array(__CLASS__, 'download_labels_request'));
        add_action('admin_notices', array(__CLASS__, 'render_result_notice'));
        add_filter('woocommerce_hidden_order_itemmeta', array(__CLASS__, 'hide_internal_item_meta'));
        add_filter('woocommerce_order_item_display_meta_key', array(__CLASS__, 'item_meta_label'), 10, 3);
        add_action('woocommerce_after_order_itemmeta', array(__CLASS__, 'render_item_pricing'), 10, 2);

        foreach (array('woocommerce_page_wc-orders', 'edit-shop_order') as $screen) {
            add_filter('bulk_actions-' . $screen, array(__CLASS__, 'register_order_bulk_actions'));
            add_filter('handle_bulk_actions-' . $screen, array(__CLASS__, 'handle_order_bulk_actions'), 10, 3);
        }
    }

    public static function capability(): string
    {
        return (string) apply_filters(ZIPASGO_WC_Variant_Config::hook('shipments_capability'), 'edit_shop_orders');
    }

    /**
     * User option holding the Shipments page's rows per page (Screen Options).
     */
    public static function per_page_option(): string
    {
        return ZIPASGO_WC_Variant_Config::slug() . '_shipments_per_page';
    }

    /**
     * @param mixed  $keep
     * @param string $option
     * @param mixed  $value
     * @return mixed
     */
    public static function save_screen_option($keep, $option, $value)
    {
        if ($option !== self::per_page_option()) {
            return $keep;
        }

        return max(1, min(200, absint($value)));
    }

    public static function page_slug(): string
    {
        return ZIPASGO_WC_Variant_Config::slug() . '-shipments';
    }

    public static function page_url(array $args = array()): string
    {
        return add_query_arg(array_merge(array('page' => self::page_slug()), $args), admin_url('admin.php'));
    }

    /**
     * URL that downloads the labels of the given orders (one PDF, or a ZIP for several files).
     *
     * @param array<int, int> $order_ids
     */
    public static function labels_url(array $order_ids): string
    {
        $action = ZIPASGO_WC_Variant_Config::hook('labels');

        return add_query_arg(
            array(
                'action'    => $action,
                'order_ids' => implode(',', array_map('intval', $order_ids)),
                '_wpnonce'  => wp_create_nonce($action),
            ),
            admin_url('admin-post.php')
        );
    }

    /**
     * URL of a single-order action on the Shipments page (track or create).
     */
    public static function row_action_url(string $op, int $order_id): string
    {
        return wp_nonce_url(self::page_url(array('op' => $op, 'order_id' => $order_id)), ZIPASGO_WC_Variant_Config::hook('row_' . $op));
    }

    /* ------------------------------------------------------------------ */
    /* Order page box                                                      */
    /* ------------------------------------------------------------------ */

    /**
     * @param string $screen_id
     * @param WP_Post|WC_Order|mixed $post_or_order
     */
    public static function add_meta_box($screen_id, $post_or_order = null): void
    {
        $order = $post_or_order instanceof WC_Order
            ? $post_or_order
            : ($post_or_order instanceof WP_Post ? wc_get_order($post_or_order->ID) : null);

        if (! $order instanceof WC_Order || ! ZIPASGO_WC_Shipments::uses_carrier($order)) {
            return;
        }

        add_meta_box(
            ZIPASGO_WC_Variant_Config::slug() . '-shipment',
            ZIPASGO_WC_Variant_Config::carrier_name(),
            array(__CLASS__, 'render_meta_box'),
            $screen_id,
            'side',
            'high'
        );
    }

    /**
     * @param WP_Post|WC_Order $post_or_order
     */
    public static function render_meta_box($post_or_order): void
    {
        $order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order($post_or_order->ID);
        if (! $order instanceof WC_Order) {
            return;
        }
        ZIPASGO_WC_Shipments::migrate_cancelled($order);

        $action = ZIPASGO_WC_Variant_Config::hook('order_box');
        echo '<div class="carrier-ship-box" data-order="' . esc_attr((string) $order->get_id()) . '" data-action="' . esc_attr($action) . '" data-nonce="' . esc_attr(wp_create_nonce($action)) . '">';
        echo self::box_html($order); // phpcs:ignore WordPress.Security.EscapeOutput -- built with escaping below.
        echo '</div>';
        self::render_box_assets();
    }

    /**
     * Inner HTML of the order box (also returned by the AJAX handler).
     *
     * @param WC_Order $order
     */
    public static function box_html($order, string $notice = '', bool $notice_ok = true): string
    {
        $item = ZIPASGO_WC_Shipments::shipping_item($order);
        $shipment = (string) $order->get_meta(ZIPASGO_WC_Shipments::META_SHIPMENT, true);
        $error = $order->get_meta(ZIPASGO_WC_Shipments::META_ERROR, true);
        $out = '';

        if ($notice !== '') {
            $out .= '<p class="carrier-ship-notice ' . ($notice_ok ? 'is-ok' : 'is-error') . '" role="status">' . esc_html($notice) . '</p>';
        }

        $out .= '<dl class="carrier-ship-dl">';
        if ($item) {
            $out .= '<dt>' . esc_html__('Service', 'zipasgo-woocommerce-shipping') . '</dt><dd>' . esc_html(ZIPASGO_WC_Shipments::service_name($item));
            if (ZIPASGO_WC_Shipments::service_changed($item)) {
                /* translators: %s: service the customer chose at checkout */
                $out .= '<br><span class="carrier-ship-muted">' . esc_html(sprintf(__('Customer chose %s', 'zipasgo-woocommerce-shipping'), ZIPASGO_WC_Shipments::checkout_service_name($item))) . '</span>';
            }
            if ($shipment === '') {
                $out .= '<br><button type="button" class="button-link" data-op="offers">' . esc_html__('Change service', 'zipasgo-woocommerce-shipping') . '</button>';
            }
            $out .= '</dd>';
        }
        $terminal = ZIPASGO_WC_Terminals::for_order($order);
        if ($terminal !== null) {
            $out .= '<dt>' . esc_html__('Parcel machine', 'zipasgo-woocommerce-shipping') . '</dt><dd>' . esc_html(ZIPASGO_WC_Terminals::format($terminal))
                /* translators: %s: parcel machine ID */
                . '<br><span class="carrier-ship-muted">' . esc_html(sprintf(__('ID: %s', 'zipasgo-woocommerce-shipping'), (string) $terminal['id'])) . '</span></dd>';
        }
        if (ZIPASGO_WC_Cash_On_Delivery::is_cod_order($order)) {
            $out .= '<dt>' . esc_html__('Cash on delivery', 'zipasgo-woocommerce-shipping') . '</dt><dd>'
                . esc_html(ZIPASGO_WC_Shipments::format_money(ZIPASGO_WC_Cash_On_Delivery::order_amount($order), $order->get_currency()))
                . '<br><span class="carrier-ship-muted">' . esc_html__('Collected by the courier', 'zipasgo-woocommerce-shipping') . '</span></dd>';
        }

        $cancelled_html = self::cancelled_shipments_html($order);

        if ($shipment === '') {
            $out .= '<dt>' . esc_html__('Shipment', 'zipasgo-woocommerce-shipping') . '</dt><dd>' . esc_html__('Not created', 'zipasgo-woocommerce-shipping') . '</dd>' . $cancelled_html . '</dl>';
            if (is_array($error) && ! empty($error['message'])) {
                $out .= '<p class="carrier-ship-error"><strong>' . esc_html__('Last attempt failed:', 'zipasgo-woocommerce-shipping') . '</strong> ' . esc_html((string) $error['message']);
                if (! empty($error['time'])) {
                    $out .= '<br><span class="carrier-ship-muted">' . esc_html(self::format_time((int) $error['time'])) . '</span>';
                }
                $out .= '</p>';
            }
            $out .= '<p class="carrier-ship-actions"><button type="button" class="button button-primary" data-op="create">' . esc_html__('Create shipment', 'zipasgo-woocommerce-shipping') . '</button></p>';

            return $out;
        }

        $cancel_needed = (string) $order->get_meta(ZIPASGO_WC_Shipments::META_CANCEL_NEEDED, true) !== '';
        $out .= '<dt>' . esc_html__('Shipment', 'zipasgo-woocommerce-shipping') . '</dt><dd><code>' . esc_html($shipment) . '</code></dd>';
        $buy = ZIPASGO_WC_Shipments::buy_price($order);
        $sell = ZIPASGO_WC_Shipments::sell_price($order);
        if ($buy !== null && $buy['service'] !== '') {
            $out .= '<dt>' . esc_html__('Booked', 'zipasgo-woocommerce-shipping') . '</dt><dd>' . esc_html($buy['service']);
            if (! $buy['matches']) {
                $out .= '<br><span class="carrier-ship-warn">' . esc_html__('Differs from the service shown at checkout', 'zipasgo-woocommerce-shipping') . '</span>';
            }
            $out .= '</dd>';
        }
        $out .= self::price_rows($buy, $sell);
        $out .= $cancelled_html;
        $out .= '</dl>';

        if ($cancel_needed) {
            $carrier = ZIPASGO_WC_Variant_Config::carrier_name();
            $out .= '<div class="carrier-ship-error" role="alert"><strong>' . esc_html(sprintf(
                /* translators: %s: carrier name */
                __('Order cancelled, shipment still booked with %s.', 'zipasgo-woocommerce-shipping'),
                $carrier
            )) . '</strong><br>' . esc_html(sprintf(
                /* translators: %s: carrier name */
                __('Cancel it in your %s account so it is not picked up or charged, then mark it here.', 'zipasgo-woocommerce-shipping'),
                $carrier
            )) . '<p class="carrier-ship-actions"><button type="button" class="button" data-op="cancelled">' . esc_html__('Mark as cancelled', 'zipasgo-woocommerce-shipping') . '</button></p></div>';
        }

        $out .= '<table class="carrier-ship-packages"><thead><tr><th>' . esc_html__('Package', 'zipasgo-woocommerce-shipping') . '</th><th>' . esc_html__('Carrier no.', 'zipasgo-woocommerce-shipping') . '</th></tr></thead><tbody>';
        foreach (ZIPASGO_WC_Shipments::packages($order) as $package) {
            $out .= '<tr><td><code>' . esc_html((string) $package['number']) . '</code>';
            if (! empty($package['status'])) {
                $out .= '<br><span class="carrier-ship-status">' . esc_html(ZIPASGO_WC_Shipments::readable_status((string) $package['status'])) . '</span>';
            }
            $out .= '</td><td>' . (! empty($package['external_number']) ? '<code>' . esc_html((string) $package['external_number']) . '</code>' : '<span class="carrier-ship-muted">' . esc_html__('Not yet', 'zipasgo-woocommerce-shipping') . '</span>') . '</td></tr>';
        }
        $out .= '</tbody></table>';

        $checked = (int) $order->get_meta(ZIPASGO_WC_Shipments::META_TRACKING_CHECKED, true);
        $out .= '<p class="carrier-ship-muted">' . ($checked > 0
            /* translators: %s: date and time */
            ? esc_html(sprintf(__('Tracking checked %s', 'zipasgo-woocommerce-shipping'), self::format_time($checked)))
            : esc_html__('Tracking not checked yet', 'zipasgo-woocommerce-shipping'));
        if ((string) $order->get_meta(ZIPASGO_WC_Shipments::META_TRACKING_FINAL, true) === '') {
            /* translators: %d: hours */
            $out .= '<br>' . esc_html(sprintf(_n('Checked automatically every %d hour.', 'Checked automatically every %d hours.', ZIPASGO_WC_Shipments::tracking_interval_hours(), 'zipasgo-woocommerce-shipping'), ZIPASGO_WC_Shipments::tracking_interval_hours()));
        } else {
            $out .= '<br>' . esc_html__('Finished; no longer checked automatically.', 'zipasgo-woocommerce-shipping');
        }
        $out .= '</p>';

        $events = ZIPASGO_WC_Shipments::events($order);
        if ($events !== array()) {
            $out .= '<ol class="carrier-ship-events">';
            foreach (array_slice($events, 0, 6) as $event) {
                $out .= '<li><strong>' . esc_html(ZIPASGO_WC_Shipments::readable_status((string) ($event['status'] ?? ''))) . '</strong>';
                $details = array_filter(array((string) ($event['description'] ?? ''), (string) ($event['location'] ?? '')), static function ($detail) use ($event) {
                    // Live events often repeat the status as the description ("Registered · registered").
                    return $detail !== '' && strcasecmp(ZIPASGO_WC_Shipments::readable_status($detail), ZIPASGO_WC_Shipments::readable_status((string) ($event['status'] ?? ''))) !== 0;
                });
                if ($details !== array()) {
                    $out .= ' · ' . esc_html(implode(', ', array_unique($details)));
                }
                if (! empty($event['date'])) {
                    $out .= '<br><span class="carrier-ship-muted">' . esc_html(self::format_event_date((string) $event['date'])) . '</span>';
                }
                $out .= '</li>';
            }
            $out .= '</ol>';
            if (count($events) > 6) {
                /* translators: %d: number of older events */
                $out .= '<p class="carrier-ship-muted">' . esc_html(sprintf(__('%d older events not shown.', 'zipasgo-woocommerce-shipping'), count($events) - 6)) . '</p>';
            }
        }

        $out .= '<p class="carrier-ship-actions">';
        $out .= '<a class="button button-primary" href="' . esc_url(self::labels_url(array($order->get_id()))) . '">' . esc_html__('Download label', 'zipasgo-woocommerce-shipping') . '</a> ';
        $out .= '<button type="button" class="button" data-op="track">' . esc_html__('Get tracking', 'zipasgo-woocommerce-shipping') . '</button>';
        $out .= '</p>';

        return $out;
    }

    /**
     * Order box content for choosing another service before the shipment is created.
     *
     * @param WC_Order $order
     * @param array<int, array{code: string, name: string, cost: float, currency: string, use_liability: string}> $offers
     */
    public static function service_picker_html($order, array $offers): string
    {
        $item = ZIPASGO_WC_Shipments::shipping_item($order);
        $current = $item ? ZIPASGO_WC_Shipments::service_code($item) : '';
        $field = ZIPASGO_WC_Variant_Config::slug() . '-service-' . $order->get_id();
        $listed = false;

        $options = '';
        foreach ($offers as $offer) {
            $is_current = strcasecmp($offer['code'], $current) === 0;
            $listed = $listed || $is_current;
            $text = sprintf('%s (%s) · %s', $offer['name'], $offer['code'], ZIPASGO_WC_Shipments::format_money($offer['cost'], $offer['currency']));
            if ($is_current) {
                /* translators: %s: service, code and price */
                $text = sprintf(__('%s · current', 'zipasgo-woocommerce-shipping'), $text);
            }
            $options .= '<option value="' . esc_attr($offer['code']) . '"' . selected($is_current, true, false) . '>' . esc_html($text) . '</option>';
        }

        $out = '<p><label for="' . esc_attr($field) . '"><strong>' . esc_html__('Service for the shipment', 'zipasgo-woocommerce-shipping') . '</strong></label></p>';
        $out .= '<select id="' . esc_attr($field) . '" data-field="service" style="width:100%;max-width:100%">' . $options . '</select>';
        if (! $listed && $item) {
            $out .= '<p class="carrier-ship-warn">' . esc_html(sprintf(
                /* translators: %s: service name */
                __('%s is not offered for this order now.', 'zipasgo-woocommerce-shipping'),
                ZIPASGO_WC_Shipments::service_name($item)
            )) . '</p>';
        }
        $out .= '<p class="carrier-ship-muted">' . esc_html(sprintf(
            /* translators: %s: carrier name */
            __('Prices are what %s charges for this order. The shipping price the customer paid does not change.', 'zipasgo-woocommerce-shipping'),
            ZIPASGO_WC_Variant_Config::carrier_name()
        ));
        if (ZIPASGO_WC_Cash_On_Delivery::is_cod_order($order)) {
            $out .= ' ' . esc_html__('The order is paid by cash on delivery, so only services that can collect it are listed, with their COD fee included.', 'zipasgo-woocommerce-shipping');
        }
        $out .= '</p>';
        $out .= '<p class="carrier-ship-actions"><button type="button" class="button button-primary" data-op="set_service">' . esc_html__('Use this service', 'zipasgo-woocommerce-shipping') . '</button>'
            . '<button type="button" class="button" data-op="box">' . esc_html__('Cancel', 'zipasgo-woocommerce-shipping') . '</button></p>';

        return $out;
    }

    /**
     * "Cancelled" row of the order box: shipments marked as cancelled, with the date.
     *
     * @param WC_Order $order
     */
    private static function cancelled_shipments_html($order): string
    {
        $cancelled = ZIPASGO_WC_Shipments::cancelled_shipments($order);
        if ($cancelled === array()) {
            return '';
        }

        $items = array();
        foreach ($cancelled as $entry) {
            $items[] = '<code>' . esc_html((string) $entry['number']) . '</code>'
                . (! empty($entry['time']) ? '<br><span class="carrier-ship-muted">' . esc_html(self::format_time((int) $entry['time'])) . '</span>' : '');
        }

        return '<dt>' . esc_html__('Cancelled', 'zipasgo-woocommerce-shipping') . '</dt><dd>' . implode('<br>', $items) . '</dd>';
    }

    private static function render_box_assets(): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        ?>
        <style>
            .carrier-ship-dl{display:grid;grid-template-columns:auto 1fr;gap:4px 10px;margin:0 0 10px}
            .carrier-ship-dl dt{color:#646970}
            .carrier-ship-dl dd{margin:0}
            .carrier-ship-packages{width:100%;border-collapse:collapse;margin:0 0 8px}
            .carrier-ship-packages th{text-align:left;font-weight:600;color:#646970;font-size:12px;border-bottom:1px solid #dcdcde;padding:2px 4px 4px 0}
            .carrier-ship-packages td{vertical-align:top;padding:4px 4px 4px 0;border-bottom:1px solid #f0f0f1}
            .carrier-ship-packages code,.carrier-ship-dl code{font-size:12px;padding:1px 3px;word-break:break-all}
            .carrier-ship-status{display:inline-block;margin-top:2px;padding:0 6px;border-radius:9px;background:#f0f6fc;color:#0a4b78;font-size:12px}
            .carrier-ship-muted{color:#646970;font-size:12px}
            .carrier-ship-margin{font-weight:600}
            .carrier-ship-margin.is-gain{color:#008a20}
            .carrier-ship-margin.is-loss{color:#b32d2e}
            .carrier-ship-warn{display:inline-block;margin-top:2px;padding:0 6px;border-radius:9px;background:#fcf9e8;color:#8a6100;font-size:12px}
            .carrier-ship-events{margin:6px 0 8px 1.2em;font-size:12px}
            .carrier-ship-events li{margin-bottom:4px}
            .carrier-ship-error{color:#b32d2e;background:#fcf0f1;border-left:3px solid #d63638;padding:6px 8px;margin:0 0 10px}
            .carrier-ship-notice{padding:6px 8px;margin:0 0 10px;border-left:3px solid}
            .carrier-ship-notice.is-ok{background:#edfaef;border-color:#00a32a}
            .carrier-ship-notice.is-error{background:#fcf0f1;border-color:#d63638}
            .carrier-ship-actions{display:flex;flex-wrap:wrap;gap:6px;margin:10px 0 0}
            .carrier-ship-box.is-busy{opacity:.6;pointer-events:none}
            .carrier-ship-dl .button-link{font-size:12px}
        </style>
        <script>
        document.addEventListener('click', function (e) {
            var btn = e.target.closest ? e.target.closest('.carrier-ship-box button[data-op]') : null;
            if (!btn) { return; }
            e.preventDefault();
            var box = btn.closest('.carrier-ship-box');
            var body = new URLSearchParams({action: box.dataset.action, nonce: box.dataset.nonce, order_id: box.dataset.order, op: btn.dataset.op});
            var service = box.querySelector('select[data-field="service"]');
            if (service) { body.append('service', service.value); }
            box.classList.add('is-busy');
            btn.setAttribute('aria-busy', 'true');
            fetch(window.ajaxurl || '<?php echo esc_url_raw(admin_url('admin-ajax.php')); ?>', {method: 'POST', credentials: 'same-origin', body: body})
                .then(function (r) { return r.json(); })
                .then(function (res) {
                    if (res && res.data && res.data.html) { box.innerHTML = res.data.html; }
                    else { alert((res && res.data && res.data.message) || <?php echo wp_json_encode(__('Request failed.', 'zipasgo-woocommerce-shipping')); ?>); }
                })
                .catch(function () { alert(<?php echo wp_json_encode(__('Request failed. Reload the page and try again.', 'zipasgo-woocommerce-shipping')); ?>); })
                .finally(function () { box.classList.remove('is-busy'); });
        });
        </script>
        <?php
    }

    public static function ajax_order_box(): void
    {
        check_ajax_referer(ZIPASGO_WC_Variant_Config::hook('order_box'), 'nonce');
        if (! current_user_can(self::capability())) {
            wp_send_json_error(array('message' => __('You are not allowed to manage shipments.', 'zipasgo-woocommerce-shipping')), 403);
        }

        $order = wc_get_order(absint($_POST['order_id'] ?? 0));
        if (! $order instanceof WC_Order) {
            wp_send_json_error(array('message' => __('Order not found.', 'zipasgo-woocommerce-shipping')), 404);
        }

        $op = sanitize_key((string) ($_POST['op'] ?? ''));
        if ($op === 'box') {
            wp_send_json_success(array('html' => self::box_html($order), 'message' => ''));
        }
        if ($op === 'offers') {
            try {
                $html = self::service_picker_html($order, ZIPASGO_WC_Shipments::service_offers($order, true));
            } catch (Throwable $e) {
                $message = sprintf(
                    /* translators: %s: error message */
                    __('Could not load the services: %s', 'zipasgo-woocommerce-shipping'),
                    rtrim(trim(wp_strip_all_tags($e->getMessage())), '.') . '.'
                );
                wp_send_json_success(array('html' => self::box_html($order, $message, false), 'message' => $message));
            }
            wp_send_json_success(array('html' => $html, 'message' => ''));
        }

        if ($op === 'set_service') {
            $result = ZIPASGO_WC_Shipments::change_service($order, sanitize_text_field(wp_unslash((string) ($_POST['service'] ?? ''))));
        } elseif ($op === 'create') {
            $result = ZIPASGO_WC_Shipments::create_shipment($order, true);
        } elseif ($op === 'track') {
            $result = ZIPASGO_WC_Shipments::sync_tracking($order);
        } elseif ($op === 'cancelled') {
            $result = ZIPASGO_WC_Shipments::mark_cancelled($order);
        } else {
            wp_send_json_error(array('message' => __('Unknown action.', 'zipasgo-woocommerce-shipping')), 400);
        }

        $order = wc_get_order($order->get_id());
        wp_send_json_success(array(
            'html'    => self::box_html($order, $result['message'], $result['ok']),
            'message' => $result['message'],
        ));
    }

    /* ------------------------------------------------------------------ */
    /* Label downloads                                                     */
    /* ------------------------------------------------------------------ */

    public static function download_labels_request(): void
    {
        check_admin_referer(ZIPASGO_WC_Variant_Config::hook('labels'));
        if (! current_user_can(self::capability())) {
            wp_die(esc_html__('You are not allowed to download labels.', 'zipasgo-woocommerce-shipping'), '', array('response' => 403));
        }

        $ids = array_filter(array_map('absint', explode(',', (string) ($_GET['order_ids'] ?? ''))));
        $error = self::send_labels($ids);

        wp_die(esc_html($error), esc_html__('Labels', 'zipasgo-woocommerce-shipping'), array('response' => 404, 'back_link' => true));
    }

    /**
     * Streams the labels of the given orders and exits; returns an error message when there is nothing to send.
     *
     * @param array<int, int> $order_ids
     */
    public static function send_labels(array $order_ids): string
    {
        $files = array();
        $skipped = array();

        foreach ($order_ids as $order_id) {
            $order = wc_get_order($order_id);
            if (! $order instanceof WC_Order) {
                continue;
            }

            $paths = ZIPASGO_WC_Shipments::label_paths($order);
            if ($paths === array()) {
                $skipped[] = '#' . $order->get_order_number();
                continue;
            }

            foreach ($paths as $index => $path) {
                $extension = pathinfo($path, PATHINFO_EXTENSION) ?: 'pdf';
                $files[] = array(
                    'path' => $path,
                    'name' => sprintf('%s-label-order-%s%s.%s', ZIPASGO_WC_Variant_Config::slug(), $order->get_order_number(), count($paths) > 1 ? '-' . ($index + 1) : '', $extension),
                );
            }
        }

        if ($files === array()) {
            return $skipped !== array()
                /* translators: %s: order numbers */
                ? sprintf(__('No labels are available for orders %s. Create the shipment first.', 'zipasgo-woocommerce-shipping'), implode(', ', $skipped))
                : __('No labels to download.', 'zipasgo-woocommerce-shipping');
        }

        nocache_headers();

        if (count($files) === 1) {
            self::stream_file($files[0]['path'], $files[0]['name'], 'application/pdf');
        }

        $all_pdf = count(array_filter($files, static function ($file) {
            return strtolower(pathinfo($file['path'], PATHINFO_EXTENSION)) === 'pdf';
        })) === count($files);

        // One printable PDF, merged with the bundled FPDI (lib/fpdi). Falls back to a ZIP if a label cannot be parsed.
        if ($all_pdf && self::load_pdf_merger()) {
            $merged_path = '';
            try {
                $pdf = new \setasign\Fpdi\Fpdi();
                foreach ($files as $file) {
                    $pages = $pdf->setSourceFile($file['path']);
                    for ($page = 1; $page <= $pages; $page++) {
                        $template = $pdf->importPage($page);
                        $size = $pdf->getTemplateSize($template);
                        $pdf->AddPage($size['orientation'], array($size['width'], $size['height']));
                        $pdf->useTemplate($template);
                    }
                }
                $merged_path = wp_tempnam('labels.pdf');
                file_put_contents($merged_path, $pdf->Output('S'));
            } catch (Throwable $e) {
                if ($merged_path !== '' && is_file($merged_path)) {
                    wp_delete_file($merged_path);
                }
                $merged_path = '';
                if (function_exists('wc_get_logger')) {
                    wc_get_logger()->warning('Could not merge labels into one PDF, sending a ZIP: ' . $e->getMessage(), array('source' => ZIPASGO_WC_Variant_Config::logger_source()));
                }
            }

            if ($merged_path !== '') {
                register_shutdown_function(static function () use ($merged_path) {
                    if (is_file($merged_path)) {
                        wp_delete_file($merged_path);
                    }
                });
                self::stream_file($merged_path, sprintf('%s-labels-%s.pdf', ZIPASGO_WC_Variant_Config::slug(), gmdate('Ymd-His')), 'application/pdf');
            }
        }

        if (! class_exists('ZipArchive')) {
            return __('Several labels were selected, but they could not be merged and this server has no PHP zip extension to bundle them. Download them one order at a time.', 'zipasgo-woocommerce-shipping');
        }

        $zip_path = wp_tempnam('labels.zip');
        $zip = new ZipArchive();
        if (true !== $zip->open($zip_path, ZipArchive::OVERWRITE)) {
            return __('Could not create the ZIP file.', 'zipasgo-woocommerce-shipping');
        }
        foreach ($files as $file) {
            $zip->addFile($file['path'], $file['name']);
        }
        $zip->close();

        $name = sprintf('%s-labels-%s.zip', ZIPASGO_WC_Variant_Config::slug(), gmdate('Ymd-His'));
        register_shutdown_function(static function () use ($zip_path) {
            if (is_file($zip_path)) {
                wp_delete_file($zip_path);
            }
        });
        self::stream_file($zip_path, $name, 'application/zip');

        return '';
    }

    /**
     * Loads the bundled FPDF and FPDI unless another plugin already has.
     */
    private static function load_pdf_merger(): bool
    {
        if (class_exists('setasign\\Fpdi\\Fpdi')) {
            return true;
        }

        $lib = dirname(__DIR__) . '/lib';
        if (! class_exists('FPDF') && is_readable($lib . '/fpdf/fpdf.php')) {
            require_once $lib . '/fpdf/fpdf.php';
        }
        if (is_readable($lib . '/fpdi/autoload.php')) {
            require_once $lib . '/fpdi/autoload.php';
        }

        return class_exists('FPDF') && class_exists('setasign\\Fpdi\\Fpdi');
    }

    /**
     * Sends a file as a download (never shown inline), so the admin page the link was clicked on stays open.
     */
    private static function stream_file(string $path, string $name, string $type): void
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: ' . $type);
        header('Content-Disposition: attachment; filename="' . sanitize_file_name($name) . '"');
        header('Content-Length: ' . (string) filesize($path));
        header('X-Content-Type-Options: nosniff');
        readfile($path);
        exit;
    }

    /* ------------------------------------------------------------------ */
    /* Shipments page                                                      */
    /* ------------------------------------------------------------------ */

    public static function add_menu(): void
    {
        /* translators: %s: carrier name */
        $title = sprintf(__('%s shipments', 'zipasgo-woocommerce-shipping'), ZIPASGO_WC_Variant_Config::carrier_name());
        self::$page_hook = (string) add_submenu_page('woocommerce', $title, $title, self::capability(), self::page_slug(), array(__CLASS__, 'render_page'));
        if (self::$page_hook !== '') {
            add_action('load-' . self::$page_hook, array(__CLASS__, 'handle_page_actions'));
        }
    }

    private static function list_table(): ZIPASGO_WC_Shipments_List_Table
    {
        static $table = null;
        if ($table === null) {
            require_once __DIR__ . '/class-zipasgo-shipments-list-table.php';
            $table = new ZIPASGO_WC_Shipments_List_Table();
        }

        return $table;
    }

    /**
     * Runs row and bulk actions before any output, so label downloads can stream.
     */
    public static function handle_page_actions(): void
    {
        if (! current_user_can(self::capability())) {
            return;
        }

        $op = sanitize_key((string) ($_GET['op'] ?? ''));
        add_screen_option('per_page', array(
            'label'   => __('Orders per page', 'zipasgo-woocommerce-shipping'),
            'default' => 20,
            'option'  => self::per_page_option(),
        ));

        if ($op !== '' && in_array($op, array('track', 'create', 'cancelled'), true)) {
            check_admin_referer(ZIPASGO_WC_Variant_Config::hook('row_' . $op));
            $ids = array(absint($_GET['order_id'] ?? 0));
            self::redirect_with_results(self::run_bulk($op, $ids), remove_query_arg(array('op', 'order_id', '_wpnonce')));
        }

        $table = self::list_table();
        $action = $table->current_action();
        if (! $action) {
            return;
        }

        check_admin_referer('bulk-' . $table->_args['plural']);
        $ids = array_filter(array_map('absint', (array) ($_REQUEST['order_ids'] ?? array())));
        $back = remove_query_arg(array('action', 'action2', 'order_ids', '_wpnonce', '_wp_http_referer'), wp_unslash((string) ($_SERVER['REQUEST_URI'] ?? '')));

        if ($ids === array()) {
            self::redirect_with_results(array(array('ok' => false, 'message' => __('Select at least one order.', 'zipasgo-woocommerce-shipping'))), $back);
        }

        if ($action === 'labels') {
            $error = self::send_labels($ids);
            self::redirect_with_results(array(array('ok' => false, 'message' => $error)), $back);
        }

        if ($action === 'create_labels') {
            list($results, $label_ids) = self::create_with_labels($ids);
            self::redirect_with_results($results, $back, $label_ids);
        }

        self::redirect_with_results(self::run_bulk($action, $ids), $back);
    }

    /**
     * Creates the missing shipments and lists the orders whose labels are ready to download,
     * including orders that already had a shipment.
     *
     * @param array<int, int> $ids
     * @return array{0: array<int, array{ok: bool, message: string}>, 1: array<int, int>}
     */
    public static function create_with_labels(array $ids): array
    {
        $results = array();
        $label_ids = array();
        foreach ($ids as $id) {
            $order = wc_get_order($id);
            if (! $order instanceof WC_Order) {
                continue;
            }

            ZIPASGO_WC_Shipments::migrate_cancelled($order);
            $shipment = (string) $order->get_meta(ZIPASGO_WC_Shipments::META_SHIPMENT, true);
            if ($shipment === '') {
                $result = ZIPASGO_WC_Shipments::create_shipment($order, true);
                $results[] = $result;
                if (empty($result['ok'])) {
                    continue;
                }
                $order = wc_get_order($id);
                if (! $order instanceof WC_Order) {
                    continue;
                }
                // Creating already tried to save the label and says so in its message when it could not.
                $has_label = ZIPASGO_WC_Shipments::has_labels($order);
            } else {
                // Fetches the label again if its file is missing.
                $has_label = ZIPASGO_WC_Shipments::label_paths($order) !== array();
                $results[] = $has_label
                    ? array(
                        'ok'      => true,
                        /* translators: 1: order number, 2: shipment number */
                        'message' => sprintf(__('Order #%1$s already has shipment %2$s; its label is included.', 'zipasgo-woocommerce-shipping'), $order->get_order_number(), $shipment),
                    )
                    : array(
                        'ok'      => false,
                        /* translators: 1: order number, 2: shipment number */
                        'message' => sprintf(__('Order #%1$s already has shipment %2$s, but its label could not be fetched. Try again later.', 'zipasgo-woocommerce-shipping'), $order->get_order_number(), $shipment),
                    );
            }

            if ($has_label) {
                $label_ids[] = (int) $order->get_id();
            }
        }

        return array($results, $label_ids);
    }

    /**
     * @param array<int, int> $ids
     * @return array<int, array{ok: bool, message: string}>
     */
    public static function run_bulk(string $action, array $ids): array
    {
        $results = array();
        foreach ($ids as $id) {
            $order = wc_get_order($id);
            if (! $order instanceof WC_Order) {
                continue;
            }

            if ($action === 'create') {
                $results[] = ZIPASGO_WC_Shipments::create_shipment($order, true);
            } elseif ($action === 'track') {
                $results[] = ZIPASGO_WC_Shipments::sync_tracking($order);
            } elseif ($action === 'cancelled') {
                $results[] = ZIPASGO_WC_Shipments::mark_cancelled($order);
            }
        }

        return $results;
    }

    /**
     * @param array<int, array{ok: bool, message: string}> $results
     * @param array<int, int> $label_ids Orders whose labels the next page downloads automatically.
     */
    private static function redirect_with_results(array $results, string $url, array $label_ids = array()): void
    {
        $key = ZIPASGO_WC_Variant_Config::slug() . '_ship_' . wp_generate_password(8, false, false);
        set_transient($key, array('results' => $results, 'labels' => $label_ids, 'downloaded' => false), 5 * MINUTE_IN_SECONDS);
        wp_safe_redirect(add_query_arg(ZIPASGO_WC_Variant_Config::slug() . '_results', $key, $url));
        exit;
    }

    public static function render_result_notice(): void
    {
        $param = ZIPASGO_WC_Variant_Config::slug() . '_results';
        if (empty($_GET[$param]) || ! current_user_can(self::capability())) {
            return;
        }

        $key = sanitize_key((string) $_GET[$param]);
        if (strpos($key, ZIPASGO_WC_Variant_Config::slug() . '_ship_') !== 0) {
            return;
        }

        $payload = get_transient($key);
        if (! is_array($payload)) {
            return;
        }
        $results = isset($payload['results']) && is_array($payload['results']) ? $payload['results'] : array();
        $label_ids = isset($payload['labels']) && is_array($payload['labels']) ? array_map('intval', $payload['labels']) : array();

        if ($label_ids !== array()) {
            self::render_labels_notice($label_ids, empty($payload['downloaded']));
            if (empty($payload['downloaded'])) {
                // Start the download only once, not again when the page is reloaded.
                $payload['downloaded'] = true;
                set_transient($key, $payload, 5 * MINUTE_IN_SECONDS);
            }
        }

        $ok = array_filter($results, static function ($r) {
            return ! empty($r['ok']);
        });
        $failed = array_filter($results, static function ($r) {
            return empty($r['ok']);
        });

        foreach (array('success' => $ok, 'error' => $failed) as $type => $group) {
            if ($group === array()) {
                continue;
            }
            echo '<div class="notice notice-' . esc_attr($type) . ' is-dismissible"><ul style="margin:.5em 0">';
            foreach ($group as $result) {
                echo '<li>' . esc_html((string) $result['message']) . '</li>';
            }
            echo '</ul></div>';
        }
    }

    /**
     * Notice with a link to the labels of the given orders; with $start, the download begins by itself.
     *
     * @param array<int, int> $label_ids
     */
    private static function render_labels_notice(array $label_ids, bool $start): void
    {
        $url = self::labels_url($label_ids);
        $count = count($label_ids);
        $text = $start
            /* translators: %d: number of orders */
            ? _n('The label of %d order is downloading. If the download does not start, use the link.', 'The labels of %d orders are downloading as one file. If the download does not start, use the link.', $count, 'zipasgo-woocommerce-shipping')
            /* translators: %d: number of orders */
            : _n('The label of %d order is ready.', 'The labels of %d orders are ready as one file.', $count, 'zipasgo-woocommerce-shipping');

        echo '<div class="notice notice-info is-dismissible"><p>' . esc_html(sprintf($text, $count))
            . ' <a class="button button-small" href="' . esc_url($url) . '">' . esc_html(_n('Download label', 'Download labels', $count, 'zipasgo-woocommerce-shipping')) . '</a></p></div>';

        if ($start) {
            // The response is an attachment, so the browser stays on this page.
            echo '<script>window.addEventListener("load", function () { window.location.assign(' . wp_json_encode(esc_url_raw($url)) . '); });</script>';
        }
    }

    public static function render_page(): void
    {
        $table = self::list_table();
        $table->prepare_items();
        $carrier = ZIPASGO_WC_Variant_Config::carrier_name();
        ?>
        <div class="wrap">
            <h1 class="wp-heading-inline"><?php echo esc_html(sprintf(__('%s shipments', 'zipasgo-woocommerce-shipping'), $carrier)); ?></h1>
            <p class="description" style="max-width:780px">
                <?php
                echo esc_html(sprintf(
                    /* translators: 1: carrier name, 2: hours */
                    _n('Orders shipped with %1$s. Tracking is refreshed automatically every %2$d hour until a package is delivered or returned.', 'Orders shipped with %1$s. Tracking is refreshed automatically every %2$d hours until a package is delivered or returned.', ZIPASGO_WC_Shipments::tracking_interval_hours(), 'zipasgo-woocommerce-shipping'),
                    $carrier,
                    ZIPASGO_WC_Shipments::tracking_interval_hours()
                ));
                ?>
            </p>
            <?php $table->views(); ?>
            <form method="get">
                <input type="hidden" name="page" value="<?php echo esc_attr(self::page_slug()); ?>">
                <?php if (! empty($_GET['state'])) : ?>
                    <input type="hidden" name="state" value="<?php echo esc_attr(sanitize_key((string) $_GET['state'])); ?>">
                <?php endif; ?>
                <?php $table->search_box(__('Search orders', 'zipasgo-woocommerce-shipping'), ZIPASGO_WC_Variant_Config::slug() . '-ship-search'); ?>
                <?php $table->display(); ?>
            </form>
        </div>
        <style>
            .carrier-ship-table .column-order{width:18%}
            .carrier-ship-table .column-date{width:10%}
            .carrier-ship-table .column-label{width:120px}
            .carrier-ship-table code{font-size:12px;padding:1px 3px}
            .carrier-ship-table .carrier-ship-muted{color:#646970;font-size:12px}
            .carrier-ship-order-status{display:inline-block;margin-top:4px;padding:0 6px;border-radius:3px;background:#f0f0f1;color:#3c434a;font-size:12px}
            .carrier-ship-state{display:inline-block;padding:1px 8px;border-radius:10px;font-size:12px;font-weight:600;line-height:1.7}
            .carrier-ship-state.is-active{background:#f0f6fc;color:#0a4b78}
            .carrier-ship-state.is-finished{background:#edfaef;color:#00631c}
            .carrier-ship-state.is-failed{background:#fcf0f1;color:#b32d2e}
            .carrier-ship-state.is-none{background:#f0f0f1;color:#50575e}
            .carrier-ship-state.is-cancel{background:#fcf9e8;color:#8a6100}
            .carrier-ship-table .column-buy,.carrier-ship-table .column-sell{width:9%;text-align:right}
            .carrier-ship-margin{font-weight:600;font-size:12px}
            .carrier-ship-margin.is-gain{color:#008a20}
            .carrier-ship-margin.is-loss{color:#b32d2e}
            .carrier-ship-totals{line-height:30px;color:#50575e}
        </style>
        <?php
    }

    /* ------------------------------------------------------------------ */
    /* WooCommerce Orders list bulk actions                                */
    /* ------------------------------------------------------------------ */

    /**
     * @param array<string, string|array<string, string>> $actions
     * @return array<string, string|array<string, string>>
     */
    public static function register_order_bulk_actions($actions)
    {
        if (! current_user_can(self::capability())) {
            return $actions;
        }

        // A nested array is shown as an <optgroup> named after the carrier (WordPress 5.6+).
        $group = ZIPASGO_WC_Variant_Config::carrier_name();
        $prefix = ZIPASGO_WC_Variant_Config::slug() . '_';
        $existing = isset($actions[$group]) && is_array($actions[$group]) ? $actions[$group] : array();
        $actions[$group] = array_merge($existing, array(
            $prefix . 'create_labels' => __('Create shipments and download labels', 'zipasgo-woocommerce-shipping'),
            $prefix . 'create'        => __('Create shipments', 'zipasgo-woocommerce-shipping'),
            $prefix . 'labels'        => __('Download labels', 'zipasgo-woocommerce-shipping'),
            $prefix . 'track'         => __('Update tracking', 'zipasgo-woocommerce-shipping'),
        ));

        return $actions;
    }

    /**
     * @param string $redirect
     * @param string $action
     * @param array<int, int|string> $ids
     */
    public static function handle_order_bulk_actions($redirect, $action, $ids)
    {
        $prefix = ZIPASGO_WC_Variant_Config::slug() . '_';
        if (strpos((string) $action, $prefix) !== 0 || ! current_user_can(self::capability())) {
            return $redirect;
        }

        $op = substr((string) $action, strlen($prefix));
        $ids = array_filter(array_map('absint', (array) $ids));

        if ($op === 'labels') {
            $error = self::send_labels($ids);
            self::redirect_with_results(array(array('ok' => false, 'message' => $error)), (string) $redirect);
        }

        if ($op === 'create_labels') {
            list($results, $label_ids) = self::create_with_labels($ids);
            self::redirect_with_results($results, (string) $redirect, $label_ids);
        }

        if (in_array($op, array('track', 'create'), true)) {
            self::redirect_with_results(self::run_bulk($op, $ids), (string) $redirect);
        }

        return $redirect;
    }

    /* ------------------------------------------------------------------ */
    /* Formatting                                                          */
    /* ------------------------------------------------------------------ */

    public static function format_time(int $timestamp): string
    {
        $diff = time() - $timestamp;
        if ($diff >= 0 && $diff < DAY_IN_SECONDS) {
            /* translators: %s: human time difference */
            return sprintf(__('%s ago', 'zipasgo-woocommerce-shipping'), human_time_diff($timestamp));
        }

        return wp_date(get_option('date_format') . ' ' . get_option('time_format'), $timestamp);
    }

    public static function format_event_date(string $date): string
    {
        $timestamp = strtotime($date);

        return $timestamp ? wp_date(get_option('date_format') . ' ' . get_option('time_format'), $timestamp) : $date;
    }
    /**
     * Rate details kept on the shipping line for the plugin's own use. They stay saved (and survive
     * "Edit items"); the order page shows them as one readable line instead, see render_item_pricing().
     *
     * @param string[] $hidden
     * @return string[]
     */
    public static function hide_internal_item_meta($hidden): array
    {
        return array_merge((array) $hidden, array(
            'carrier_offer_id',
            'carrier_service_name',
            'carrier_base_cost',
            'carrier_rule_key',
            'carrier_pricing_type',
            'carrier_pricing_value',
            'carrier_insurance',
            'carrier_insurance_price',
            'carrier_use_liability',
            ZIPASGO_WC_Shipments::ITEM_SHIPMENT_SERVICE_CODE,
            ZIPASGO_WC_Shipments::ITEM_SHIPMENT_SERVICE_NAME,
            ZIPASGO_WC_Shipments::ITEM_SHIPMENT_USE_LIABILITY,
            'carrier_cod',
            'carrier_cod_fee',
            ZIPASGO_WC_Terminals::RATE_META,
            ZIPASGO_WC_Terminals::ITEM_ID,
        ));
    }

    /**
     * @param string $display_key
     * @param WC_Meta_Data $meta
     * @param WC_Order_Item $item
     */
    public static function item_meta_label($display_key, $meta, $item): string
    {
        if (isset($meta->key) && $meta->key === 'carrier_service_code' && ZIPASGO_WC_Shipments::is_own_item($item)) {
            return __('Service code', 'zipasgo-woocommerce-shipping');
        }
        if (isset($meta->key) && $meta->key === ZIPASGO_WC_Terminals::ITEM_TERMINAL && ZIPASGO_WC_Shipments::is_own_item($item)) {
            return __('Parcel machine', 'zipasgo-woocommerce-shipping');
        }

        return (string) $display_key;
    }

    /**
     * "API price €5.25 · Rule: API price + €1.00" under the shipping line on the order page.
     *
     * @param int $item_id
     * @param WC_Order_Item $item
     */
    public static function render_item_pricing($item_id, $item): void
    {
        if (! ZIPASGO_WC_Shipments::is_own_item($item)) {
            return;
        }

        $base = $item->get_meta('carrier_base_cost', true);
        if ($base === '' || $base === null) {
            return;
        }

        $order = $item->get_order();
        $currency = $order instanceof WC_Order ? array('currency' => $order->get_currency()) : array();
        $price = static function ($amount) use ($currency): string {
            return wp_strip_all_tags(wc_price((float) $amount, $currency));
        };

        $type = (string) $item->get_meta('carrier_pricing_type', true);
        $value = (float) $item->get_meta('carrier_pricing_value', true);

        // Same wording as the hints in the Service Rules table.
        if ($type === 'fixed') {
            /* translators: %s: fixed price */
            $rule = sprintf(__('Always %s', 'zipasgo-woocommerce-shipping'), $price($value));
        } elseif ($value == 0.0) {
            $rule = __('API price, unchanged', 'zipasgo-woocommerce-shipping');
        } elseif ($type === 'additional_percent') {
            /* translators: %s: percentage added to the API price, e.g. "10%" */
            $rule = sprintf(__('API price + %s', 'zipasgo-woocommerce-shipping'), wc_format_localized_decimal(round($value, 2)) . '%');
        } else {
            /* translators: %s: amount added to the API price */
            $rule = $value > 0
                ? sprintf(__('API price + %s', 'zipasgo-woocommerce-shipping'), $price($value))
                /* translators: %s: amount taken off the API price */
                : sprintf(__('API price − %s', 'zipasgo-woocommerce-shipping'), $price(abs($value)));
        }

        $line = sprintf(
            /* translators: 1: price from the carrier API, 2: price rule, e.g. "API price + €1.00" */
            __('API price %1$s · Rule: %2$s', 'zipasgo-woocommerce-shipping'),
            $price($base),
            $rule
        );
        $insurance_price = (float) $item->get_meta('carrier_insurance_price', true);
        if ($insurance_price > 0) {
            /* translators: 1: insurance cost included in the API price, 2: cover tier name from the carrier */
            $line .= ' · ' . sprintf(__('includes insurance %1$s (%2$s)', 'zipasgo-woocommerce-shipping'), $price($insurance_price), (string) $item->get_meta('carrier_insurance', true));
        }

        echo '<div class="carrier-item-pricing" style="margin-top:4px;color:#646970;font-size:12px">' . esc_html($line) . '</div>';
    }
    /**
     * Buy price, sell price and margin rows for the order box.
     *
     * @param array<string, mixed>|null $buy
     * @param array<string, mixed>|null $sell
     */
    private static function price_rows(?array $buy, ?array $sell): string
    {
        $money = array('ZIPASGO_WC_Shipments', 'format_money');
        $out = '<dt>' . esc_html__('Buy price', 'zipasgo-woocommerce-shipping') . '</dt><dd>';
        if ($buy !== null) {
            $out .= esc_html(call_user_func($money, $buy['net'], $buy['currency']));
            if ($buy['gross'] !== null) {
                /* translators: %s: price including VAT */
                $out .= ' <span class="carrier-ship-muted">' . esc_html(sprintf(__('%s with VAT', 'zipasgo-woocommerce-shipping'), call_user_func($money, $buy['gross'], $buy['currency']))) . '</span>';
            }
        } else {
            $out .= '<span class="carrier-ship-muted">' . esc_html__('Not known yet; filled in at the next tracking update', 'zipasgo-woocommerce-shipping') . '</span>';
        }
        $out .= '</dd>';

        if ($buy !== null && ! empty($buy['insurance']['max'])) {
            $tier = $buy['insurance'];
            $currency = ! empty($tier['currency']) ? (string) $tier['currency'] : (string) $buy['currency'];
            $out .= '<dt>' . esc_html__('Insured', 'zipasgo-woocommerce-shipping') . '</dt><dd>' . esc_html(sprintf(
                /* translators: %s: maximum covered value */
                __('up to %s', 'zipasgo-woocommerce-shipping'),
                call_user_func($money, (float) $tier['max'], $currency)
            )) . ' <span class="carrier-ship-muted">' . esc_html(
                (float) $tier['price'] > 0
                    /* translators: %s: insurance cost, included in the buy price */
                    ? sprintf(__('%s, in the buy price', 'zipasgo-woocommerce-shipping'), call_user_func($money, (float) $tier['price'], $currency))
                    : __('included free', 'zipasgo-woocommerce-shipping')
            ) . '</span></dd>';
        }

        if ($sell !== null) {
            $out .= '<dt>' . esc_html__('Sell price', 'zipasgo-woocommerce-shipping') . '</dt><dd>' . esc_html(call_user_func($money, $sell['net'], $sell['currency']));
            if (abs($sell['gross'] - $sell['net']) > 0.004) {
                /* translators: %s: shipping price including tax */
                $out .= ' <span class="carrier-ship-muted">' . esc_html(sprintf(__('%s with tax', 'zipasgo-woocommerce-shipping'), call_user_func($money, $sell['gross'], $sell['currency']))) . '</span>';
            }
            $out .= '</dd>';
        }

        $margin = ZIPASGO_WC_Shipments::margin($buy, $sell);
        if ($margin !== null) {
            $out .= '<dt>' . esc_html__('Margin', 'zipasgo-woocommerce-shipping') . '</dt><dd>' . self::margin_html($margin, (string) $sell['currency']) . '</dd>';
        }

        return $out;
    }

    public static function margin_html(float $margin, string $currency): string
    {
        $text = ($margin > 0 ? '+' : ($margin < 0 ? '−' : '')) . ZIPASGO_WC_Shipments::format_money(abs($margin), $currency);

        return '<span class="carrier-ship-margin ' . ($margin < 0 ? 'is-loss' : 'is-gain') . '">' . esc_html($text) . '</span>';
    }
}
