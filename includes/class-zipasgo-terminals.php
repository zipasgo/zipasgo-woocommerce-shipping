<?php

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Parcel machines (terminals): the customer picks one at checkout, on a map.
 *
 * The carrier lists terminals per service, with no distance filter, so they are downloaded into a table once a day
 * and the nearest ones (within RADIUS_KM of the customer's address) are found here. The address is placed using
 * the postcodes of the downloaded terminals, so it is not sent to any outside service.
 */
final class ZIPASGO_WC_Terminals
{
    /** Rate meta: the terminal list the rate delivers to. */
    public const RATE_META = 'carrier_terminals';

    /** Shipping item meta of the chosen parcel machine. */
    public const ITEM_ID = 'carrier_terminal_id';
    public const ITEM_TERMINAL = 'carrier_terminal';

    public const RADIUS_KM = 50;

    /** At most this many terminals are sent to the browser (central Warsaw has 3000+ within 50 km). */
    public const MAX_RESULTS = 1000;

    private const SESSION = 'zipasgo_wc_terminal';
    private const SYNC_HOOK = 'zipasgo_wc_terminals_sync';
    private const SYNC_SET_HOOK = 'zipasgo_wc_terminals_sync_set';
    private const DB_VERSION = '1';
    private const PER_PAGE = 1000;

    /** Bundled in assets/vendor/, with their licences. */
    private const LEAFLET_VERSION = '1.9.4';
    private const CLUSTER_VERSION = '1.5.3';
    private const TILES = 'https://www.terminalmappingjs.com/tile/{z}/{x}/{y}.png';
    private const GEOCODER = 'https://geocode.arcgis.com/arcgis/rest/services/World/GeocodeServer/findAddressCandidates';

    public static function init(): void
    {
        if (! self::supported()) {
            return;
        }

        add_action(self::SYNC_HOOK, array(__CLASS__, 'run_sync'));
        add_action(self::SYNC_SET_HOOK, array(__CLASS__, 'sync_set'), 10, 1);
        add_action('admin_init', array(__CLASS__, 'ensure_schedule'));
        add_action('woocommerce_update_options_shipping_' . ZIPASGO_WC_Variant_Config::settings_page_id(), array(__CLASS__, 'settings_saved'), 40);
        add_action('admin_post_' . ZIPASGO_WC_Variant_Config::hook('terminals_update'), array(__CLASS__, 'handle_update_request'));

        // The chosen parcel machine stays visible on orders even if the feature is switched off later.
        add_action('woocommerce_email_order_meta', array(__CLASS__, 'render_email'), 15, 3);
        add_action('woocommerce_order_details_after_order_table', array(__CLASS__, 'render_order_details'), 5);

        if (! self::enabled()) {
            return;
        }

        add_action('woocommerce_after_shipping_rate', array(__CLASS__, 'render_classic_row'), 10, 2);
        add_action('wp_enqueue_scripts', array(__CLASS__, 'enqueue'));
        add_action('wc_ajax_' . ZIPASGO_WC_Variant_Config::hook('terminals'), array(__CLASS__, 'ajax_terminals'));
        add_action('wc_ajax_' . ZIPASGO_WC_Variant_Config::hook('terminal_select'), array(__CLASS__, 'ajax_select'));
        add_action('woocommerce_after_checkout_validation', array(__CLASS__, 'validate_classic'), 10, 2);
        add_action('woocommerce_checkout_create_order_shipping_item', array(__CLASS__, 'save_item'), 10, 4);
        add_action('woocommerce_store_api_checkout_update_order_from_request', array(__CLASS__, 'validate_blocks'), 20, 1);
    }

    /**
     * The carrier can list terminals.
     */
    public static function supported(): bool
    {
        return method_exists(ZIPASGO_WC_Variant_Config::service_provider_class(), 'get_terminals');
    }

    /**
     * The shop lets customers choose a parcel machine (Parcel Machines setting).
     */
    public static function enabled(): bool
    {
        $settings = ZIPASGO_WC_Variant_Config::carrier_settings();

        return self::supported() && isset($settings['terminals']) && 'yes' === $settings['terminals'];
    }

    public static function table(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'zipasgo_wc_terminals';
    }

    // ---------------------------------------------------------------------------------------------------------
    // Download
    // ---------------------------------------------------------------------------------------------------------

    private static function install_table(): void
    {
        if (get_option(ZIPASGO_WC_Variant_Config::option_key('terminals_db')) === self::DB_VERSION) {
            return;
        }

        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::table();
        $collate = $wpdb->get_charset_collate();
        dbDelta("CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL,
  service varchar(100) NOT NULL,
  name varchar(255) NOT NULL DEFAULT '',
  description text NOT NULL,
  country char(2) NOT NULL DEFAULT '',
  city varchar(100) NOT NULL DEFAULT '',
  postcode varchar(20) NOT NULL DEFAULT '',
  address varchar(255) NOT NULL DEFAULT '',
  lat decimal(10,7) NOT NULL,
  lng decimal(10,7) NOT NULL,
  synced int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (service,id),
  KEY service_geo (service,country,lat,lng)
) {$collate};");
        update_option(ZIPASGO_WC_Variant_Config::option_key('terminals_db'), self::DB_VERSION, false);
    }

    /**
     * Daily download while the feature is on.
     */
    public static function ensure_schedule(): void
    {
        if (! function_exists('as_has_scheduled_action')) {
            return;
        }

        $group = ZIPASGO_WC_Variant_Config::slug() . '-shipping';
        if (! self::enabled()) {
            if (as_has_scheduled_action(self::SYNC_HOOK, array(), $group)) {
                as_unschedule_all_actions(self::SYNC_HOOK, array(), $group);
            }
            return;
        }

        if (! as_has_scheduled_action(self::SYNC_HOOK, array(), $group)) {
            as_schedule_recurring_action(time() + MINUTE_IN_SECONDS, DAY_IN_SECONDS, self::SYNC_HOOK, array(), $group);
        }
    }

    /**
     * Removes the daily download (plugin deactivation). The downloaded list stays.
     */
    public static function unschedule(): void
    {
        if (function_exists('as_unschedule_all_actions')) {
            $group = ZIPASGO_WC_Variant_Config::slug() . '-shipping';
            as_unschedule_all_actions(self::SYNC_HOOK, array(), $group);
            as_unschedule_all_actions(self::SYNC_SET_HOOK, array(), $group);
        }
    }

    public static function settings_saved(): void
    {
        self::ensure_schedule();
        if (self::enabled() && self::sets() === array()) {
            self::queue_sync();
        }
    }

    /**
     * Starts a download in the background.
     */
    public static function queue_sync(): void
    {
        if (function_exists('as_enqueue_async_action')) {
            as_enqueue_async_action(self::SYNC_HOOK, array(), ZIPASGO_WC_Variant_Config::slug() . '-shipping');
        }
    }

    /**
     * "Update parcel machines now" on the settings page.
     */
    public static function handle_update_request(): void
    {
        if (! current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('You do not have permission to do this.', 'zipasgo-woocommerce-shipping'), 403);
        }
        check_admin_referer(ZIPASGO_WC_Variant_Config::hook('terminals_update'));

        self::queue_sync();
        update_option(ZIPASGO_WC_Variant_Config::option_key('terminals_queued'), time(), false);

        wp_safe_redirect(add_query_arg(array(
            'page'    => 'wc-settings',
            'tab'     => 'shipping',
            'section' => ZIPASGO_WC_Variant_Config::settings_page_id(),
        ), admin_url('admin.php')));
        exit;
    }

    /**
     * Finds which services have terminals and queues a download for each.
     */
    public static function run_sync(): void
    {
        $provider = ZIPASGO_WC_Shipments::provider();
        if (! $provider || ! method_exists($provider, 'get_terminals') || ! method_exists($provider, 'get_available_services')) {
            return;
        }

        $settings = ZIPASGO_WC_Variant_Config::carrier_settings();
        try {
            $services = $provider->get_available_services($settings);
        } catch (Throwable $e) {
            self::log('error', 'Parcel machines not updated: the service list could not be loaded: ' . $e->getMessage());
            return;
        }

        $names = array();
        foreach ($services as $service) {
            $code = (string) ($service['code'] ?? '');
            $name = (string) ($service['name'] ?? '');
            foreach (array($name, method_exists($provider, 'terminal_service') ? $provider->terminal_service($code, $name) : '') as $candidate) {
                if ($candidate !== '') {
                    $names[strtolower($candidate)] = $candidate;
                }
            }
        }

        $found = array();
        foreach ($names as $name) {
            try {
                if ($provider->get_terminals($name, 1, 1, $settings) !== array()) {
                    $found[] = $name;
                }
            } catch (Throwable $e) {
                self::log('warning', sprintf('Could not check parcel machines of %s: %s', $name, $e->getMessage()));
            }
        }

        // Lists that no longer have terminals are removed.
        $sets = self::sets();
        foreach (array_keys($sets) as $known) {
            if (! in_array($known, $found, true)) {
                self::delete_set($known);
                unset($sets[$known]);
            }
        }
        update_option(ZIPASGO_WC_Variant_Config::option_key('terminal_sets'), $sets, false);

        $group = ZIPASGO_WC_Variant_Config::slug() . '-shipping';
        foreach ($found as $name) {
            if (function_exists('as_enqueue_async_action')) {
                if (! as_has_scheduled_action(self::SYNC_SET_HOOK, array($name), $group)) {
                    as_enqueue_async_action(self::SYNC_SET_HOOK, array($name), $group);
                }
            } else {
                self::sync_set($name);
            }
        }
        delete_option(ZIPASGO_WC_Variant_Config::option_key('terminals_queued'));
    }

    /**
     * Downloads every terminal of one service and replaces the stored ones.
     */
    public static function sync_set($name): void
    {
        $name = (string) $name;
        $provider = ZIPASGO_WC_Shipments::provider();
        if ($name === '' || ! $provider || ! method_exists($provider, 'get_terminals')) {
            return;
        }

        self::install_table();
        $settings = ZIPASGO_WC_Variant_Config::carrier_settings();
        $stamp = time();
        $total = 0;
        $countries = array();

        for ($page = 1; $page <= 200; $page++) {
            try {
                $terminals = $provider->get_terminals($name, $page, self::PER_PAGE, $settings);
            } catch (Throwable $e) {
                // Keep the previous download rather than a half one.
                self::log('error', sprintf('Parcel machines of %s not updated (page %d): %s', $name, $page, $e->getMessage()));
                return;
            }

            self::store($name, $terminals, $stamp);
            $total += count($terminals);
            foreach ($terminals as $terminal) {
                $countries[$terminal['country']] = true;
            }
            if (count($terminals) < self::PER_PAGE) {
                break;
            }
        }

        if ($total === 0) {
            return;
        }

        global $wpdb;
        $wpdb->query($wpdb->prepare('DELETE FROM ' . self::table() . ' WHERE service = %s AND synced < %d', $name, $stamp)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

        $sets = self::sets();
        ksort($countries);
        $sets[$name] = array('count' => $total, 'countries' => array_keys($countries), 'updated' => $stamp);
        update_option(ZIPASGO_WC_Variant_Config::option_key('terminal_sets'), $sets, false);
        self::log('info', sprintf('Parcel machines of %s updated: %d.', $name, $total));
    }

    /**
     * @param array<int, array<string, mixed>> $terminals
     */
    private static function store(string $service, array $terminals, int $stamp): void
    {
        global $wpdb;

        foreach (array_chunk($terminals, 500) as $chunk) {
            $rows = array();
            $values = array();
            foreach ($chunk as $t) {
                $rows[] = '(%d, %s, %s, %s, %s, %s, %s, %s, %f, %f, %d)';
                array_push(
                    $values,
                    (int) $t['id'],
                    $service,
                    mb_substr((string) $t['name'], 0, 255),
                    (string) $t['description'],
                    mb_substr((string) $t['country'], 0, 2),
                    mb_substr((string) $t['city'], 0, 100),
                    mb_substr((string) $t['postcode'], 0, 20),
                    mb_substr((string) $t['address'], 0, 255),
                    (float) $t['lat'],
                    (float) $t['lng'],
                    $stamp
                );
            }
            $sql = 'INSERT INTO ' . self::table() . ' (id, service, name, description, country, city, postcode, address, lat, lng, synced) VALUES '
                . implode(', ', $rows)
                . ' ON DUPLICATE KEY UPDATE name = VALUES(name), description = VALUES(description), country = VALUES(country), city = VALUES(city),'
                . ' postcode = VALUES(postcode), address = VALUES(address), lat = VALUES(lat), lng = VALUES(lng), synced = VALUES(synced)';
            $wpdb->query($wpdb->prepare($sql, $values)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        }
    }

    private static function delete_set(string $name): void
    {
        global $wpdb;
        if (get_option(ZIPASGO_WC_Variant_Config::option_key('terminals_db')) === self::DB_VERSION) {
            $wpdb->query($wpdb->prepare('DELETE FROM ' . self::table() . ' WHERE service = %s', $name)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        }
    }

    /**
     * Downloaded terminal lists: name => {count, countries, updated}.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function sets(): array
    {
        $sets = get_option(ZIPASGO_WC_Variant_Config::option_key('terminal_sets'), array());

        return is_array($sets) ? $sets : array();
    }

    /**
     * Terminal list a rate delivers to, '' when none (or not downloaded yet).
     */
    public static function set_for_service(string $code, string $name): string
    {
        if (! self::enabled()) {
            return '';
        }

        $provider = ZIPASGO_WC_Shipments::provider();
        $set = $provider && method_exists($provider, 'terminal_service') ? (string) $provider->terminal_service($code, $name) : $name;

        return $set !== '' && isset(self::sets()[$set]) ? $set : '';
    }

    /**
     * Settings page: what has been downloaded, and a button to download again.
     */
    public static function render_status_field(): void
    {
        $sets = self::sets();
        $queued = (int) get_option(ZIPASGO_WC_Variant_Config::option_key('terminals_queued'), 0);
        $url = wp_nonce_url(admin_url('admin-post.php?action=' . ZIPASGO_WC_Variant_Config::hook('terminals_update')), ZIPASGO_WC_Variant_Config::hook('terminals_update'));

        echo '<tr valign="top"><th scope="row" class="titledesc">' . esc_html__('Parcel machine list', 'zipasgo-woocommerce-shipping') . '</th><td class="forminp">';
        if ($sets === array()) {
            echo '<p>' . esc_html__('Not downloaded yet.', 'zipasgo-woocommerce-shipping') . ' ';
            echo esc_html(self::enabled()
                ? __('The list is downloaded in the background within a few minutes of saving.', 'zipasgo-woocommerce-shipping')
                : __('It is downloaded once Parcel Machines is switched on and saved.', 'zipasgo-woocommerce-shipping'));
            echo '</p>';
        } else {
            echo '<ul style="margin:0">';
            foreach ($sets as $name => $set) {
                echo '<li>' . esc_html(sprintf(
                    /* translators: 1: service name, 2: number of parcel machines, 3: country codes, 4: date and time */
                    __('%1$s: %2$s parcel machines (%3$s), updated %4$s', 'zipasgo-woocommerce-shipping'),
                    $name,
                    number_format_i18n((int) ($set['count'] ?? 0)),
                    implode(', ', (array) ($set['countries'] ?? array())),
                    wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int) ($set['updated'] ?? 0))
                )) . '</li>';
            }
            echo '</ul>';
        }
        if ($queued > 0) {
            echo '<p><em>' . esc_html__('An update is running in the background. Reload this page in a minute.', 'zipasgo-woocommerce-shipping') . '</em></p>';
        }
        if (self::enabled()) {
            echo '<p><a class="button" href="' . esc_url($url) . '">' . esc_html__('Update parcel machines now', 'zipasgo-woocommerce-shipping') . '</a></p>';
        }
        echo '<p class="description">' . esc_html__('The list is updated once a day.', 'zipasgo-woocommerce-shipping') . '</p>';
        echo '</td></tr>';
    }

    // ---------------------------------------------------------------------------------------------------------
    // Lookup
    // ---------------------------------------------------------------------------------------------------------

    /**
     * @return array<string, mixed>|null
     */
    public static function find(string $set, int $id): ?array
    {
        global $wpdb;
        if ($set === '' || $id <= 0 || get_option(ZIPASGO_WC_Variant_Config::option_key('terminals_db')) !== self::DB_VERSION) {
            return null;
        }

        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE service = %s AND id = %d', $set, $id), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

        return is_array($row) ? self::row($row) : null;
    }

    /**
     * Point of a postcode, city or place typed by the customer, from the ArcGIS World geocoder (no key needed).
     * Only the country, postcode and city (or the search text) are sent, never the street or name. Answers are
     * kept in the customer's session only. Return '' from the {slug}_wc_terminal_geocoder filter to turn it off.
     *
     * @return array{lat: float, lng: float, label: string}|null
     */
    public static function geocode(string $country, string $text): ?array
    {
        $text = trim($text);
        $url = (string) apply_filters(ZIPASGO_WC_Variant_Config::hook('terminal_geocoder'), self::GEOCODER);
        if ($text === '' || $url === '' || strlen($country) !== 2) {
            return null;
        }

        $key = strtoupper($country) . '|' . mb_strtolower($text);
        $cache = WC()->session ? WC()->session->get(self::SESSION . '_geo', array()) : array();
        $cache = is_array($cache) ? $cache : array();
        if (array_key_exists($key, $cache)) {
            return $cache[$key];
        }

        $point = null;
        $response = wp_remote_get(add_query_arg(array(
            'singleLine'    => rawurlencode($text),
            'sourceCountry' => strtoupper($country),
            'maxLocations'  => 1,
            'outFields'     => 'Match_addr',
            'langCode'      => substr(get_locale(), 0, 2),
            'f'             => 'json',
        ), $url), array('timeout' => 5));
        if (! is_wp_error($response) && (int) wp_remote_retrieve_response_code($response) === 200) {
            $body = json_decode((string) wp_remote_retrieve_body($response), true);
            $best = is_array($body) && ! empty($body['candidates'][0]) ? $body['candidates'][0] : null;
            if (is_array($best) && (float) ($best['score'] ?? 0) >= 75 && isset($best['location']['x'], $best['location']['y'])) {
                $point = array(
                    'lat'   => (float) $best['location']['y'],
                    'lng'   => (float) $best['location']['x'],
                    'label' => (string) ($best['address'] ?? $text),
                );
            }
        } else {
            self::log('warning', 'Geocoding for the parcel machine map failed: ' . (is_wp_error($response) ? $response->get_error_message() : 'HTTP ' . wp_remote_retrieve_response_code($response)));
            return null; // not cached: try again next time
        }

        if (WC()->session) {
            $cache[$key] = $point;
            WC()->session->set(self::SESSION . '_geo', array_slice($cache, -20, null, true));
        }

        return $point;
    }

    /**
     * Approximate point of a postcode or city, from the terminals that share it; null when nothing matches.
     * Works where the list has real postcodes (InPost); Omniva's Baltic lists use their own codes.
     *
     * @return array{lat: float, lng: float, precision: string}|null
     */
    public static function locate(string $set, string $country, string $postcode, string $city): ?array
    {
        global $wpdb;
        $table = self::table();
        $country = strtoupper($country);

        $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) preg_replace('/^' . preg_quote($country, '/') . '[\s\-]*(?=\d)/i', '', trim($postcode))) ?? '');
        for ($length = strlen($code); $length >= 2; $length--) {
            $row = $wpdb->get_row($wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                "SELECT AVG(lat) AS lat, AVG(lng) AS lng, COUNT(*) AS n FROM {$table} WHERE service = %s AND country = %s AND REPLACE(REPLACE(UPPER(postcode), '-', ''), ' ', '') LIKE %s",
                $set,
                $country,
                $wpdb->esc_like(substr($code, 0, $length)) . '%'
            ), ARRAY_A);
            if (is_array($row) && (int) $row['n'] > 0) {
                return array('lat' => (float) $row['lat'], 'lng' => (float) $row['lng'], 'precision' => $length === strlen($code) ? 'postcode' : 'area');
            }
        }

        $city = trim($city);
        if ($city !== '') {
            $row = $wpdb->get_row($wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                "SELECT AVG(lat) AS lat, AVG(lng) AS lng, COUNT(*) AS n FROM {$table} WHERE service = %s AND country = %s AND city LIKE %s",
                $set,
                $country,
                '%' . $wpdb->esc_like($city) . '%'
            ), ARRAY_A);
            if (is_array($row) && (int) $row['n'] > 0) {
                return array('lat' => (float) $row['lat'], 'lng' => (float) $row['lng'], 'precision' => 'city');
            }
        }

        return null;
    }

    /**
     * Terminals within $radius km of a point, nearest first. With none in range, the nearest few in the country.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function nearest(string $set, string $country, float $lat, float $lng, float $radius = self::RADIUS_KM): array
    {
        global $wpdb;
        $table = self::table();
        $dlat = $radius / 111.0;
        $dlng = $radius / max(1.0, 111.0 * cos(deg2rad($lat)));

        $rows = $wpdb->get_results($wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            "SELECT * FROM {$table} WHERE service = %s AND country = %s AND lat BETWEEN %f AND %f AND lng BETWEEN %f AND %f",
            $set,
            strtoupper($country),
            $lat - $dlat,
            $lat + $dlat,
            $lng - $dlng,
            $lng + $dlng
        ), ARRAY_A);

        $found = array();
        foreach ((array) $rows as $row) {
            $terminal = self::row($row);
            $terminal['distance'] = self::distance($lat, $lng, $terminal['lat'], $terminal['lng']);
            if ($terminal['distance'] <= $radius) {
                $found[] = $terminal;
            }
        }

        if ($found === array()) {
            $rows = $wpdb->get_results($wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                "SELECT * FROM {$table} WHERE service = %s AND country = %s ORDER BY POW(lat - %f, 2) + POW((lng - %f) * %f, 2) LIMIT 10",
                $set,
                strtoupper($country),
                $lat,
                $lng,
                cos(deg2rad($lat))
            ), ARRAY_A);
            foreach ((array) $rows as $row) {
                $terminal = self::row($row);
                $terminal['distance'] = self::distance($lat, $lng, $terminal['lat'], $terminal['lng']);
                $found[] = $terminal;
            }
        }

        usort($found, static function ($a, $b) {
            return $a['distance'] <=> $b['distance'];
        });

        return array_slice($found, 0, (int) apply_filters(ZIPASGO_WC_Variant_Config::hook('terminal_max_results'), self::MAX_RESULTS));
    }

    /**
     * Terminals whose name, address, city or postcode contain the text.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function search(string $set, string $country, string $text): array
    {
        global $wpdb;
        $text = trim($text);
        if ($text === '') {
            return array();
        }

        $like = '%' . $wpdb->esc_like($text) . '%';
        $rows = $wpdb->get_results($wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            'SELECT * FROM ' . self::table() . ' WHERE service = %s AND country = %s AND (name LIKE %s OR address LIKE %s) ORDER BY (name LIKE %s) DESC, city, name LIMIT 20',
            $set,
            strtoupper($country),
            $like,
            $like,
            $like
        ), ARRAY_A);

        return array_map(array(__CLASS__, 'row'), (array) $rows);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function row(array $row): array
    {
        return array(
            'id'          => (int) $row['id'],
            'name'        => (string) $row['name'],
            'description' => (string) $row['description'],
            'country'     => (string) $row['country'],
            'city'        => (string) $row['city'],
            'postcode'    => (string) $row['postcode'],
            'address'     => (string) $row['address'],
            'lat'         => (float) $row['lat'],
            'lng'         => (float) $row['lng'],
        );
    }

    private static function distance(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $dlat = deg2rad($lat2 - $lat1);
        $dlng = deg2rad($lng2 - $lng1);
        $a = sin($dlat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dlng / 2) ** 2;

        return 6371.0 * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    /**
     * "Name, address, postcode city".
     *
     * @param array<string, mixed> $terminal
     */
    public static function format(array $terminal): string
    {
        $place = trim(((string) ($terminal['postcode'] ?? '')) . ' ' . ((string) ($terminal['city'] ?? '')));
        $address = (string) ($terminal['address'] ?? '');
        $parts = array((string) ($terminal['name'] ?? ''), $address);
        // Some lists already put the city in the address.
        if ($place !== '' && stripos($address, (string) ($terminal['city'] ?? '')) === false) {
            $parts[] = $place;
        }

        return implode(', ', array_filter($parts, static function ($part) {
            return $part !== '';
        }));
    }

    // ---------------------------------------------------------------------------------------------------------
    // Checkout
    // ---------------------------------------------------------------------------------------------------------

    /**
     * Terminal lists of the carrier rates chosen in the cart, by package index.
     *
     * @return array<int, string>
     */
    private static function chosen_sets(): array
    {
        $sets = array();
        foreach (ZIPASGO_WC_Cash_On_Delivery::chosen_rates() as $index => $rate) {
            if ($rate instanceof WC_Shipping_Rate) {
                $meta = $rate->get_meta_data();
                if (! empty($meta[self::RATE_META])) {
                    $sets[$index] = (string) $meta[self::RATE_META];
                }
            }
        }

        return $sets;
    }

    /**
     * The parcel machine the customer chose for a list, if it is in the delivery country.
     *
     * @return array<string, mixed>|null
     */
    public static function chosen(string $set): ?array
    {
        if (! function_exists('WC') || ! WC()->session) {
            return null;
        }

        $choices = WC()->session->get(self::SESSION, array());
        $id = is_array($choices) && isset($choices[$set]) ? (int) $choices[$set] : 0;
        $terminal = self::find($set, $id);
        $country = WC()->customer ? strtoupper((string) WC()->customer->get_shipping_country()) : '';

        return $terminal !== null && ($country === '' || $terminal['country'] === $country) ? $terminal : null;
    }

    /**
     * Data for the picker script.
     *
     * @return array<string, mixed>
     */
    private static function script_config(): array
    {
        $chosen = array();
        foreach (array_keys(self::sets()) as $set) {
            $terminal = self::chosen($set);
            if ($terminal !== null) {
                $chosen[$set] = $terminal;
            }
        }

        // __DIR__ is includes/, so this is the plugin folder's URL.
        $vendor = plugin_dir_url(__DIR__) . 'assets/vendor/';
        $leaflet = static function (string $file) use ($vendor): string {
            return $vendor . 'leaflet/' . $file . '?ver=' . self::LEAFLET_VERSION;
        };
        $cluster = static function (string $file) use ($vendor): string {
            return $vendor . 'leaflet.markercluster/' . $file . '?ver=' . self::CLUSTER_VERSION;
        };

        return array(
            'terminalsUrl' => WC_AJAX::get_endpoint(ZIPASGO_WC_Variant_Config::hook('terminals')),
            'selectUrl'    => WC_AJAX::get_endpoint(ZIPASGO_WC_Variant_Config::hook('terminal_select')),
            'nonce'        => wp_create_nonce(ZIPASGO_WC_Variant_Config::hook('terminal_select')),
            'rateMeta'     => self::RATE_META,
            'methodId'     => ZIPASGO_WC_Variant_Config::method_id(),
            'chosen'       => (object) $chosen,
            'radius'       => self::RADIUS_KM,
            'tiles'        => self::TILES,
            'leaflet'      => array(
                // The plugin draws its own clusters, so MarkerCluster.Default.css is not needed.
                'css' => array($leaflet('leaflet.css'), $cluster('MarkerCluster.css')),
                'js'  => array($leaflet('leaflet.js'), $cluster('leaflet.markercluster.js')),
            ),
            'i18n'         => array(
                'choose'      => __('Choose a parcel machine', 'zipasgo-woocommerce-shipping'),
                'select'      => __('Select parcel machine', 'zipasgo-woocommerce-shipping'),
                'change'      => __('Change', 'zipasgo-woocommerce-shipping'),
                'title'       => __('Choose a parcel machine', 'zipasgo-woocommerce-shipping'),
                'close'       => __('Close', 'zipasgo-woocommerce-shipping'),
                'search'      => __('City, address or parcel machine', 'zipasgo-woocommerce-shipping'),
                'searchBtn'   => __('Search', 'zipasgo-woocommerce-shipping'),
                'locate'      => __('Use my location', 'zipasgo-woocommerce-shipping'),
                'locating'    => __('Finding your location…', 'zipasgo-woocommerce-shipping'),
                'noLocation'  => __('Your location is not available. Search by city or address instead.', 'zipasgo-woocommerce-shipping'),
                /* translators: %d: distance in kilometres */
                'within'      => __('Parcel machines within %d km, nearest first', 'zipasgo-woocommerce-shipping'),
                /* translators: %d: distance in kilometres */
                'nearestOnly' => __('None within %d km. The nearest parcel machines:', 'zipasgo-woocommerce-shipping'),
                /* translators: 1: number of parcel machines, 2: distance in kilometres */
                'capped'      => __('The nearest %1$s parcel machines within %2$s km', 'zipasgo-woocommerce-shipping'),
                'none'        => __('No parcel machines found. Check the delivery country, or search by city.', 'zipasgo-woocommerce-shipping'),
                'noMatch'     => __('Nothing matches your search.', 'zipasgo-woocommerce-shipping'),
                'loading'     => __('Loading parcel machines…', 'zipasgo-woocommerce-shipping'),
                'failed'      => __('Parcel machines could not be loaded. Try again.', 'zipasgo-woocommerce-shipping'),
                'mapFailed'   => __('The map could not be loaded. You can still choose from the list.', 'zipasgo-woocommerce-shipping'),
                'confirm'     => __('Confirm parcel machine', 'zipasgo-woocommerce-shipping'),
                'more'        => __('Show more', 'zipasgo-woocommerce-shipping'),
                'km'          => __('%s km', 'zipasgo-woocommerce-shipping'),
                'id'          => __('ID: %s', 'zipasgo-woocommerce-shipping'),
                'yourAddress' => __('Your address', 'zipasgo-woocommerce-shipping'),
                'yourPlace'   => __('Your location', 'zipasgo-woocommerce-shipping'),
            ),
        );
    }

    public static function enqueue(): void
    {
        if (! function_exists('is_checkout') || ! is_checkout() || is_order_received_page() || self::sets() === array()) {
            return;
        }

        // __DIR__ is includes/, so this is the plugin folder's URL.
        $base = plugin_dir_url(__DIR__) . 'assets/';
        $version = (string) filemtime(dirname(__DIR__) . '/assets/terminal-picker.js');
        $handle = ZIPASGO_WC_Variant_Config::slug() . '-terminal-picker';
        wp_enqueue_style($handle, $base . 'terminal-picker.css', array(), $version);
        wp_enqueue_script($handle, $base . 'terminal-picker.js', array(), $version, true);
        wp_add_inline_script($handle, 'window.carrierTerminalPicker = ' . wp_json_encode(self::script_config()) . ';', 'before');
    }

    /**
     * Classic checkout: the parcel machine row under the chosen rate.
     *
     * @param WC_Shipping_Rate $method
     * @param int|string $index
     */
    public static function render_classic_row($method, $index): void
    {
        if (! $method instanceof WC_Shipping_Rate || $method->get_method_id() !== ZIPASGO_WC_Variant_Config::method_id() || ! is_checkout()) {
            return;
        }

        $meta = $method->get_meta_data();
        $set = isset($meta[self::RATE_META]) ? (string) $meta[self::RATE_META] : '';
        $chosen = WC()->session ? (array) WC()->session->get('chosen_shipping_methods', array()) : array();
        if ($set === '' || ($chosen[$index] ?? '') !== $method->get_id()) {
            return;
        }

        $terminal = self::chosen($set);
        printf(
            '<div class="ctp-row" data-ctp-set="%s" data-ctp-terminal="%s"></div>',
            esc_attr($set),
            esc_attr($terminal !== null ? (string) wp_json_encode($terminal) : '')
        );
    }

    /**
     * Terminals near the customer's address, their location, or a search.
     */
    public static function ajax_terminals(): void
    {
        $set = isset($_GET['set']) ? sanitize_text_field(wp_unslash((string) $_GET['set'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if ($set === '' || ! isset(self::sets()[$set])) {
            wp_send_json_error(array('message' => __('This delivery has no parcel machines.', 'zipasgo-woocommerce-shipping')), 400);
        }

        $customer = WC()->customer;
        $country = $customer ? strtoupper((string) $customer->get_shipping_country()) : '';
        if ($country === '') {
            wp_send_json_error(array('message' => __('Enter the delivery country first.', 'zipasgo-woocommerce-shipping')), 400);
        }

        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only lookup.
        $query = isset($_GET['q']) ? sanitize_text_field(wp_unslash((string) $_GET['q'])) : '';
        $lat = isset($_GET['lat']) && is_numeric($_GET['lat']) ? (float) $_GET['lat'] : null;
        $lng = isset($_GET['lng']) && is_numeric($_GET['lng']) ? (float) $_GET['lng'] : null;
        // phpcs:enable

        $origin = null;
        $label = '';
        $source = 'address';
        if ($query !== '') {
            // A parcel machine's name or street first, then a place anywhere in the country.
            $source = 'search';
            $label = $query;
            $matches = self::search($set, $country, $query);
            if ($matches !== array()) {
                $origin = array('lat' => $matches[0]['lat'], 'lng' => $matches[0]['lng']);
            } else {
                $origin = self::geocode($country, $query) ?? self::locate($set, $country, $query, $query);
                if ($origin === null) {
                    wp_send_json_success(array('terminals' => array(), 'source' => $source, 'matched' => false));
                }
                $label = (string) ($origin['label'] ?? $query);
            }
        } elseif ($lat !== null && $lng !== null && abs($lat) <= 90 && abs($lng) <= 180) {
            $source = 'location';
            $origin = array('lat' => $lat, 'lng' => $lng);
        } else {
            $postcode = $customer ? trim((string) $customer->get_shipping_postcode()) : '';
            $city = $customer ? trim((string) $customer->get_shipping_city()) : '';
            $label = implode(', ', array_filter(array($postcode, $city)));
            $origin = $label !== '' ? self::geocode($country, $label) : null;
            if ($origin !== null) {
                $label = $origin['label'];
            } else {
                $origin = self::locate($set, $country, $postcode, $city);
            }
            if ($origin === null) {
                // Nothing known about the address: the middle of the country's terminals.
                global $wpdb;
                $row = $wpdb->get_row($wpdb->prepare('SELECT AVG(lat) AS lat, AVG(lng) AS lng, COUNT(*) AS n FROM ' . self::table() . ' WHERE service = %s AND country = %s', $set, $country), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                if (! is_array($row) || (int) $row['n'] === 0) {
                    wp_send_json_success(array('terminals' => array(), 'source' => $source, 'matched' => true));
                }
                $origin = array('lat' => (float) $row['lat'], 'lng' => (float) $row['lng']);
                $source = 'country';
            }
        }

        $terminals = self::nearest($set, $country, (float) $origin['lat'], (float) $origin['lng']);
        $within = $terminals !== array() && $terminals[count($terminals) - 1]['distance'] <= self::RADIUS_KM;
        $capped = count($terminals) >= (int) apply_filters(ZIPASGO_WC_Variant_Config::hook('terminal_max_results'), self::MAX_RESULTS);

        // Compact rows: [id, name, address, city, postcode, lat, lng, distance km, description].
        $rows = array();
        foreach ($terminals as $t) {
            $rows[] = array($t['id'], $t['name'], $t['address'], $t['city'], $t['postcode'], round($t['lat'], 6), round($t['lng'], 6), round($t['distance'], 2), $t['description']);
        }

        wp_send_json_success(array(
            'origin'    => array(round((float) $origin['lat'], 6), round((float) $origin['lng'], 6)),
            'label'     => $label,
            'source'    => $source,
            'within'    => $within,
            'capped'    => $capped,
            'matched'   => true,
            'country'   => $country,
            'terminals' => $rows,
        ));
    }

    /**
     * Stores the customer's choice in the session.
     */
    public static function ajax_select(): void
    {
        check_ajax_referer(ZIPASGO_WC_Variant_Config::hook('terminal_select'), 'nonce');

        $set = isset($_POST['set']) ? sanitize_text_field(wp_unslash((string) $_POST['set'])) : '';
        $id = isset($_POST['id']) ? absint($_POST['id']) : 0;
        $terminal = isset(self::sets()[$set]) ? self::find($set, $id) : null;
        if ($terminal === null || ! WC()->session) {
            wp_send_json_error(array('message' => __('This parcel machine is not available. Choose another one.', 'zipasgo-woocommerce-shipping')), 400);
        }

        $choices = WC()->session->get(self::SESSION, array());
        $choices = is_array($choices) ? $choices : array();
        $choices[$set] = $terminal['id'];
        WC()->session->set(self::SESSION, $choices);

        wp_send_json_success(array('terminal' => $terminal));
    }

    private static function missing_message(): string
    {
        return __('Choose a parcel machine for delivery.', 'zipasgo-woocommerce-shipping');
    }

    /**
     * Classic checkout: a parcel machine must be chosen.
     *
     * @param array<string, mixed> $data
     * @param WP_Error $errors
     */
    public static function validate_classic($data, $errors): void
    {
        foreach (self::chosen_sets() as $set) {
            if (self::chosen($set) === null) {
                $errors->add('shipping', self::missing_message());
                return;
            }
        }
    }

    /**
     * Classic checkout: saves the chosen parcel machine on the new order's shipping line.
     *
     * @param WC_Order_Item_Shipping $item
     */
    public static function save_item($item, $package_key, $package, $order): void
    {
        $set = (string) $item->get_meta(self::RATE_META, true);
        if ($set !== '') {
            self::apply_to_item($item, self::chosen($set));
        }
    }

    /**
     * @param WC_Order_Item_Shipping $item
     * @param array<string, mixed>|null $terminal
     */
    private static function apply_to_item($item, ?array $terminal): void
    {
        if ($terminal === null) {
            $item->delete_meta_data(self::ITEM_ID);
            $item->delete_meta_data(self::ITEM_TERMINAL);
            $item->delete_meta_data('_' . self::ITEM_TERMINAL . '_data');
            return;
        }

        $item->update_meta_data(self::ITEM_ID, (string) $terminal['id']);
        $item->update_meta_data(self::ITEM_TERMINAL, self::format($terminal));
        $item->update_meta_data('_' . self::ITEM_TERMINAL . '_data', array(
            'id'       => $terminal['id'],
            'service'  => (string) $item->get_meta(self::RATE_META, true),
            'name'     => $terminal['name'],
            'address'  => $terminal['address'],
            'city'     => $terminal['city'],
            'postcode' => $terminal['postcode'],
            'country'  => $terminal['country'],
        ));
    }

    /**
     * Block checkout: copies the chosen parcel machine onto the order, or stops the order without one. The draft
     * order keeps its shipping lines while the cart is unchanged, so choosing a machine alone does not rebuild them.
     *
     * @param WC_Order $order
     */
    public static function validate_blocks($order): void
    {
        if (! $order instanceof WC_Order) {
            return;
        }

        foreach ($order->get_items('shipping') as $item) {
            $set = (string) $item->get_meta(self::RATE_META, true);
            if ($set === '') {
                continue;
            }

            $terminal = self::chosen($set);
            self::apply_to_item($item, $terminal);
            $item->save();
            if ($terminal === null) {
                if (class_exists('\Automattic\WooCommerce\StoreApi\Exceptions\RouteException')) {
                    throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException(ZIPASGO_WC_Variant_Config::hook('terminal_missing'), self::missing_message(), 400);
                }
                throw new Exception(self::missing_message());
            }
        }
    }

    // ---------------------------------------------------------------------------------------------------------
    // Orders
    // ---------------------------------------------------------------------------------------------------------

    /**
     * The parcel machine chosen for an order: id, service, name, address, city, postcode, country; null if none.
     *
     * @param WC_Order $order
     * @return array<string, mixed>|null
     */
    public static function for_order($order): ?array
    {
        if (! $order instanceof WC_Order) {
            return null;
        }

        $item = ZIPASGO_WC_Shipments::shipping_item($order);
        if (! $item || (string) $item->get_meta(self::ITEM_ID, true) === '') {
            return null;
        }

        $data = $item->get_meta('_' . self::ITEM_TERMINAL . '_data', true);
        if (is_array($data) && ! empty($data['id'])) {
            return $data;
        }

        return array('id' => (int) $item->get_meta(self::ITEM_ID, true), 'name' => (string) $item->get_meta(self::ITEM_TERMINAL, true));
    }

    public static function render_email($order, $sent_to_admin = false, $plain_text = false): void
    {
        $terminal = self::for_order($order);
        if ($terminal === null) {
            return;
        }

        if ($plain_text) {
            echo "\n" . esc_html__('Parcel machine', 'zipasgo-woocommerce-shipping') . ': ' . esc_html(self::format($terminal)) . "\n";
            return;
        }

        echo '<h2>' . esc_html__('Parcel machine', 'zipasgo-woocommerce-shipping') . '</h2><p>' . esc_html(self::format($terminal)) . '</p>';
    }

    public static function render_order_details($order): void
    {
        $terminal = self::for_order($order);
        if ($terminal === null) {
            return;
        }

        echo '<section class="woocommerce-carrier-terminal"><h2>' . esc_html__('Parcel machine', 'zipasgo-woocommerce-shipping') . '</h2><p>' . esc_html(self::format($terminal)) . '</p></section>';
    }

    private static function log(string $level, string $message): void
    {
        if (function_exists('wc_get_logger')) {
            wc_get_logger()->log($level, $message, array('source' => ZIPASGO_WC_Variant_Config::logger_source()));
        }
    }
}
