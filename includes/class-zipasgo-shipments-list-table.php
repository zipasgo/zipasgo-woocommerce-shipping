<?php

if (! defined('ABSPATH')) {
    exit;
}

if (! class_exists('WP_List_Table')) {
    require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Orders shipped with this carrier, with shipment, tracking and label columns.
 */
class ZIPASGO_WC_Shipments_List_Table extends WP_List_Table
{
    /**
     * @var array<string, int>
     */
    private $state_counts = array();

    public function __construct()
    {
        parent::__construct(array(
            'singular' => 'carrier-shipment',
            'plural'   => 'carrier-shipments',
            'ajax'     => false,
        ));
    }

    /**
     * @return array<string, string>
     */
    public function get_columns()
    {
        return array(
            'cb'       => '<input type="checkbox" />',
            'order'    => __('Order', 'zipasgo-woocommerce-shipping'),
            'date'     => __('Date', 'zipasgo-woocommerce-shipping'),
            'service'  => __('Service', 'zipasgo-woocommerce-shipping'),
            'buy'      => '<span title="' . esc_attr__('What the carrier charges, without VAT', 'zipasgo-woocommerce-shipping') . '">' . esc_html__('Buy', 'zipasgo-woocommerce-shipping') . '</span>',
            'sell'     => '<span title="' . esc_attr__('What the customer paid for shipping, without tax; below it the margin', 'zipasgo-woocommerce-shipping') . '">' . esc_html__('Sell', 'zipasgo-woocommerce-shipping') . '</span>',
            'shipment' => __('Shipment', 'zipasgo-woocommerce-shipping'),
            'tracking' => __('Tracking', 'zipasgo-woocommerce-shipping'),
            'label'    => __('Label', 'zipasgo-woocommerce-shipping'),
        );
    }

    /**
     * @return array<string, string>
     */
    protected function get_bulk_actions()
    {
        return array(
            'create_labels' => __('Create shipments and download labels', 'zipasgo-woocommerce-shipping'),
            'create'        => __('Create shipment', 'zipasgo-woocommerce-shipping'),
            'labels'        => __('Download labels', 'zipasgo-woocommerce-shipping'),
            'track'         => __('Update tracking', 'zipasgo-woocommerce-shipping'),
        );
    }

    /**
     * @return array<string, string>
     */
    private static function states(): array
    {
        return array(
            'all'      => __('All', 'zipasgo-woocommerce-shipping'),
            'active'   => __('In transit', 'zipasgo-woocommerce-shipping'),
            'finished' => __('Finished', 'zipasgo-woocommerce-shipping'),
            'failed'   => __('Failed', 'zipasgo-woocommerce-shipping'),
            'none'     => __('Not created', 'zipasgo-woocommerce-shipping'),
            /* translators: %s: carrier name */
            'cancel'   => sprintf(__('Cancel in %s', 'zipasgo-woocommerce-shipping'), ZIPASGO_WC_Variant_Config::carrier_name()),
        );
    }

    private function current_state(): string
    {
        $state = sanitize_key((string) ($_GET['state'] ?? 'all'));

        return isset(self::states()[$state]) ? $state : 'all';
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function state_meta_query(string $state): array
    {
        $shipment = ZIPASGO_WC_Shipments::META_SHIPMENT;
        switch ($state) {
            case 'active':
                return array(
                    array('key' => $shipment, 'compare' => 'EXISTS'),
                    array('key' => ZIPASGO_WC_Shipments::META_TRACKING_FINAL, 'compare' => 'NOT EXISTS'),
                    array('key' => ZIPASGO_WC_Shipments::META_CANCEL_NEEDED, 'compare' => 'NOT EXISTS'),
                );
            case 'cancel':
                return array(
                    array('key' => $shipment, 'compare' => 'EXISTS'),
                    array('key' => ZIPASGO_WC_Shipments::META_CANCEL_NEEDED, 'compare' => 'EXISTS'),
                );
            case 'finished':
                return array(
                    array('key' => $shipment, 'compare' => 'EXISTS'),
                    array('key' => ZIPASGO_WC_Shipments::META_TRACKING_FINAL, 'compare' => 'EXISTS'),
                );
            case 'failed':
                return array(
                    array('key' => $shipment, 'compare' => 'NOT EXISTS'),
                    array('key' => ZIPASGO_WC_Shipments::META_ERROR, 'compare' => 'EXISTS'),
                );
            case 'none':
                return array(
                    array('key' => $shipment, 'compare' => 'NOT EXISTS'),
                    array('key' => ZIPASGO_WC_Shipments::META_ERROR, 'compare' => 'NOT EXISTS'),
                );
        }

        return array();
    }

    /**
     * @param array<int, int> $ids
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private static function query_args(array $ids, string $state, array $extra = array()): array
    {
        $args = array_merge(array(
            'post__in' => $ids !== array() ? $ids : array(0),
            'type'     => 'shop_order',
            'status'   => array_keys(wc_get_order_statuses()),
            'orderby'  => 'date',
            'order'    => 'DESC',
        ), $extra);

        // "Not created" lists orders that should have a shipment: paid ones, not on-hold, pending or cancelled.
        if ($state === 'none') {
            $args['status'] = array('wc-processing', 'wc-completed');
        }

        $meta = self::state_meta_query($state);
        if ($meta !== array()) {
            $args['meta_query'] = array_merge(array('relation' => 'AND'), $meta);
        }

        return $args;
    }

    public function prepare_items()
    {
        $this->_column_headers = array($this->get_columns(), array(), array(), 'order');

        $ids = ZIPASGO_WC_Shipments::carrier_order_ids();
        $search = trim(sanitize_text_field(wp_unslash((string) ($_GET['s'] ?? ''))));
        if ($search !== '' && $ids !== array()) {
            $matches = wc_get_orders(array(
                'post__in'   => $ids,
                'type'       => 'shop_order',
                'status'     => array_keys(wc_get_order_statuses()),
                'limit'      => -1,
                'return'     => 'ids',
                'meta_query' => array(
                    array('key' => ZIPASGO_WC_Shipments::META_SEARCH, 'value' => $search, 'compare' => 'LIKE'),
                ),
            ));
            $search_id = absint(ltrim($search, '#'));
            if ($search_id > 0 && in_array($search_id, $ids, true)) {
                $matches[] = $search_id;
            }
            $ids = array_values(array_unique(array_map('intval', (array) $matches)));
        }

        foreach (array_keys(self::states()) as $state) {
            $this->state_counts[$state] = $ids === array() ? 0 : (int) wc_get_orders(self::query_args($ids, $state, array(
                'limit'    => 1,
                'return'   => 'ids',
                'paginate' => true,
            )))->total;
        }

        $per_page = $this->get_items_per_page(ZIPASGO_WC_Shipments_Admin::per_page_option(), 20);
        $result = $ids === array()
            ? (object) array('orders' => array(), 'total' => 0)
            : wc_get_orders(self::query_args($ids, $this->current_state(), array(
                'limit'    => $per_page,
                'paged'    => $this->get_pagenum(),
                'paginate' => true,
            )));

        $this->items = $result->orders;
        $this->set_pagination_args(array(
            'total_items' => (int) $result->total,
            'per_page'    => $per_page,
        ));
    }

    /**
     * @return array<string, string>
     */
    protected function get_views()
    {
        $views = array();
        $current = $this->current_state();
        $search = isset($_GET['s']) ? sanitize_text_field(wp_unslash((string) $_GET['s'])) : '';

        foreach (self::states() as $state => $label) {
            $url = ZIPASGO_WC_Shipments_Admin::page_url(array_filter(array('state' => $state === 'all' ? '' : $state, 's' => $search)));
            $views[$state] = sprintf(
                '<a href="%s"%s>%s <span class="count">(%d)</span></a>',
                esc_url($url),
                $state === $current ? ' class="current" aria-current="page"' : '',
                esc_html($label),
                (int) ($this->state_counts[$state] ?? 0)
            );
        }

        return $views;
    }

    public function no_items()
    {
        if (! empty($_GET['s'])) {
            esc_html_e('No orders match this search.', 'zipasgo-woocommerce-shipping');
            return;
        }

        /* translators: %s: carrier name */
        echo esc_html(sprintf(__('No orders shipped with %s yet.', 'zipasgo-woocommerce-shipping'), ZIPASGO_WC_Variant_Config::carrier_name()));
    }

    /**
     * @param array<string, string> $args
     * @return array<string, string>
     */
    protected function get_table_classes()
    {
        return array_merge(parent::get_table_classes(), array('carrier-ship-table'));
    }

    /**
     * @param WC_Order $order
     */
    protected function column_cb($order)
    {
        return sprintf(
            '<label class="screen-reader-text" for="carrier-ship-%1$d">%2$s</label><input type="checkbox" id="carrier-ship-%1$d" name="order_ids[]" value="%1$d" />',
            $order->get_id(),
            /* translators: %s: order number */
            esc_html(sprintf(__('Select order #%s', 'zipasgo-woocommerce-shipping'), $order->get_order_number()))
        );
    }

    /**
     * @param WC_Order $order
     */
    protected function column_order($order)
    {
        $name = trim($order->get_formatted_shipping_full_name()) ?: trim($order->get_formatted_billing_full_name());
        $out = '<a class="row-title" href="' . esc_url($order->get_edit_order_url()) . '"><strong>#' . esc_html($order->get_order_number()) . ' ' . esc_html($name) . '</strong></a>';
        $out .= '<br><span class="carrier-ship-order-status">' . esc_html(wc_get_order_status_name($order->get_status())) . '</span>';
        $out .= ' <span class="carrier-ship-muted">' . esc_html(trim($order->get_shipping_city() . ', ' . $order->get_shipping_country(), ', ')) . '</span>';

        return $out;
    }

    /**
     * @param WC_Order $order
     * @param string $column_name
     * @return array<string, string>|string
     */
    protected function handle_row_actions($order, $column_name, $primary)
    {
        if ($column_name !== $primary) {
            return '';
        }

        $actions = array();
        $has_shipment = (string) $order->get_meta(ZIPASGO_WC_Shipments::META_SHIPMENT, true) !== '';
        if ($has_shipment) {
            $actions['label'] = '<a href="' . esc_url(ZIPASGO_WC_Shipments_Admin::labels_url(array($order->get_id()))) . '">' . esc_html__('Download label', 'zipasgo-woocommerce-shipping') . '</a>';
            $actions['track'] = '<a href="' . esc_url(ZIPASGO_WC_Shipments_Admin::row_action_url('track', $order->get_id())) . '">' . esc_html__('Update tracking', 'zipasgo-woocommerce-shipping') . '</a>';
            if ((string) $order->get_meta(ZIPASGO_WC_Shipments::META_CANCEL_NEEDED, true) !== '') {
                $actions['cancelled'] = '<a href="' . esc_url(ZIPASGO_WC_Shipments_Admin::row_action_url('cancelled', $order->get_id())) . '">' . esc_html__('Mark as cancelled', 'zipasgo-woocommerce-shipping') . '</a>';
            }
        } else {
            $actions['create'] = '<a href="' . esc_url(ZIPASGO_WC_Shipments_Admin::row_action_url('create', $order->get_id())) . '">' . esc_html__('Create shipment', 'zipasgo-woocommerce-shipping') . '</a>';
        }
        $actions['view'] = '<a href="' . esc_url($order->get_edit_order_url()) . '">' . esc_html__('Open order', 'zipasgo-woocommerce-shipping') . '</a>';

        return $this->row_actions($actions);
    }

    /**
     * @param WC_Order $order
     */
    protected function column_date($order)
    {
        $date = $order->get_date_created();

        return $date ? esc_html(wc_format_datetime($date)) : '';
    }

    /**
     * @param WC_Order $order
     */
    protected function column_buy($order)
    {
        $buy = ZIPASGO_WC_Shipments::buy_price($order);
        if ($buy === null) {
            $has_shipment = (string) $order->get_meta(ZIPASGO_WC_Shipments::META_SHIPMENT, true) !== '';
            return '<span class="carrier-ship-muted" title="' . esc_attr($has_shipment ? __('Not known yet; filled in at the next tracking update', 'zipasgo-woocommerce-shipping') : __('No shipment yet', 'zipasgo-woocommerce-shipping')) . '">—</span>';
        }

        $out = esc_html(ZIPASGO_WC_Shipments::format_money($buy['net'], $buy['currency']));
        if ($buy['gross'] !== null) {
            /* translators: %s: price including VAT */
            $out .= '<br><span class="carrier-ship-muted">' . esc_html(sprintf(__('%s with VAT', 'zipasgo-woocommerce-shipping'), ZIPASGO_WC_Shipments::format_money($buy['gross'], $buy['currency']))) . '</span>';
        }

        return $out;
    }

    /**
     * @param WC_Order $order
     */
    protected function column_sell($order)
    {
        $sell = ZIPASGO_WC_Shipments::sell_price($order);
        if ($sell === null) {
            return '';
        }

        $out = esc_html(ZIPASGO_WC_Shipments::format_money($sell['net'], $sell['currency']));
        $margin = ZIPASGO_WC_Shipments::margin(ZIPASGO_WC_Shipments::buy_price($order), $sell);
        if ($margin !== null) {
            $out .= '<br>' . ZIPASGO_WC_Shipments_Admin::margin_html($margin, $sell['currency']);
        }

        return $out;
    }

    /**
     * Totals for the rows shown, above the table.
     *
     * @param string $which
     */
    protected function extra_tablenav($which)
    {
        if ($which !== 'top' || empty($this->items)) {
            return;
        }

        $buy = 0.0;
        $sell = 0.0;
        $known = 0;
        $currency = '';
        foreach ($this->items as $order) {
            $b = ZIPASGO_WC_Shipments::buy_price($order);
            $s = ZIPASGO_WC_Shipments::sell_price($order);
            if ($b === null || $s === null || ZIPASGO_WC_Shipments::margin($b, $s) === null) {
                continue;
            }
            if ($currency !== '' && $currency !== $s['currency']) {
                return; // mixed currencies: no meaningful total
            }
            $currency = $s['currency'];
            $buy += $b['net'];
            $sell += $s['net'];
            $known++;
        }

        if ($known === 0) {
            return;
        }

        echo '<div class="alignleft actions carrier-ship-totals">';
        echo esc_html(sprintf(
            /* translators: 1: orders with a known buy price, 2: orders shown, 3: total buy price, 4: total sell price */
            __('%1$d of %2$d orders on this page with a buy price: buy %3$s · sell %4$s · margin', 'zipasgo-woocommerce-shipping'),
            $known,
            count($this->items),
            ZIPASGO_WC_Shipments::format_money($buy, $currency),
            ZIPASGO_WC_Shipments::format_money($sell, $currency)
        ));
        echo ' ' . ZIPASGO_WC_Shipments_Admin::margin_html(round($sell - $buy, 2), $currency); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in margin_html().
        echo '</div>';
    }

    /**
     * @param WC_Order $order
     */
    protected function column_service($order)
    {
        $item = ZIPASGO_WC_Shipments::shipping_item($order);
        if (! $item) {
            return '';
        }

        $code = ZIPASGO_WC_Shipments::service_code($item);

        return esc_html(ZIPASGO_WC_Shipments::service_name($item)) . ($code !== '' ? ' <span class="carrier-ship-muted">' . esc_html($code) . '</span>' : '');
    }

    /**
     * @param WC_Order $order
     */
    protected function column_shipment($order)
    {
        $state = ZIPASGO_WC_Shipments::state($order);
        $shipment = (string) $order->get_meta(ZIPASGO_WC_Shipments::META_SHIPMENT, true);

        if ($shipment === '') {
            $error = $order->get_meta(ZIPASGO_WC_Shipments::META_ERROR, true);
            $out = '<span class="carrier-ship-state is-' . esc_attr($state) . '">' . esc_html($state === 'failed' ? __('Failed', 'zipasgo-woocommerce-shipping') : __('Not created', 'zipasgo-woocommerce-shipping')) . '</span>';
            if (is_array($error) && ! empty($error['message'])) {
                $out .= '<br><span class="carrier-ship-muted">' . esc_html(wp_trim_words((string) $error['message'], 18)) . '</span>';
            }
            $cancelled = array_map(static function ($entry) {
                return (string) $entry['number'];
            }, ZIPASGO_WC_Shipments::cancelled_shipments($order));
            if ($cancelled !== array()) {
                /* translators: %s: shipment numbers */
                $out .= '<br><span class="carrier-ship-muted">' . esc_html(sprintf(__('Cancelled: %s', 'zipasgo-woocommerce-shipping'), implode(', ', $cancelled))) . '</span>';
            }

            return $out;
        }

        $out = '<code>' . esc_html($shipment) . '</code>';
        foreach (ZIPASGO_WC_Shipments::packages($order) as $package) {
            $out .= '<br><span class="carrier-ship-muted">' . esc_html((string) $package['number']) . '</span>';
            if (! empty($package['external_number'])) {
                $out .= ' → <code>' . esc_html((string) $package['external_number']) . '</code>';
            }
        }

        return $out;
    }

    /**
     * @param WC_Order $order
     */
    protected function column_tracking($order)
    {
        if ((string) $order->get_meta(ZIPASGO_WC_Shipments::META_SHIPMENT, true) === '') {
            return '<span class="carrier-ship-muted">—</span>';
        }

        $state = ZIPASGO_WC_Shipments::state($order);
        $status = (string) $order->get_meta(ZIPASGO_WC_Shipments::META_TRACKING_STATUS, true);
        $out = '<span class="carrier-ship-state is-' . esc_attr($state) . '">' . esc_html($state === 'cancel' ? __('Cancel with the carrier', 'zipasgo-woocommerce-shipping') : ZIPASGO_WC_Shipments::readable_status($status)) . '</span>';

        $events = ZIPASGO_WC_Shipments::events($order);
        if ($events !== array()) {
            $latest = $events[0];
            $details = array_filter(array((string) ($latest['location'] ?? ''), ZIPASGO_WC_Shipments_Admin::format_event_date((string) ($latest['date'] ?? ''))));
            $out .= '<br><span class="carrier-ship-muted">' . esc_html(ZIPASGO_WC_Shipments::readable_status((string) ($latest['status'] ?? ''))) . ($details ? ' · ' . esc_html(implode(', ', $details)) : '') . '</span>';
        }

        $checked = (int) $order->get_meta(ZIPASGO_WC_Shipments::META_TRACKING_CHECKED, true);
        /* translators: %s: time */
        $out .= '<br><span class="carrier-ship-muted">' . esc_html($checked ? sprintf(__('Checked %s', 'zipasgo-woocommerce-shipping'), ZIPASGO_WC_Shipments_Admin::format_time($checked)) : __('Not checked yet', 'zipasgo-woocommerce-shipping')) . '</span>';

        return $out;
    }

    /**
     * @param WC_Order $order
     */
    protected function column_label($order)
    {
        if ((string) $order->get_meta(ZIPASGO_WC_Shipments::META_SHIPMENT, true) === '') {
            return '<span class="carrier-ship-muted">—</span>';
        }

        return '<a class="button button-small" href="' . esc_url(ZIPASGO_WC_Shipments_Admin::labels_url(array($order->get_id()))) . '">' . esc_html__('PDF', 'zipasgo-woocommerce-shipping') . '</a>';
    }
}
