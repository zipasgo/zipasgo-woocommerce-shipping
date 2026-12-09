<?php

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Default implementation for retrieving checkout shipping offers.
 */
class ZIPASGO_WC_Service_Provider implements ZIPASGO_WC_Service_Provider_Interface
{
    /**
     * @var string
     */
    private const DEFAULT_BASE_URL = 'https://api.zipasgo.com';

    /**
     * @var string
     */
    private const DEFAULT_OFFERS_ENDPOINT = '/api/public/v1/offers';

    /**
     * @var string
     */
    private const DEFAULT_SERVICES_ENDPOINT = '/api/public/v1/services';

    /**
     * @param array $settings Carrier settings.
     * @return array<int, array<string, mixed>>
     */
    public function get_available_services(array $settings): array
    {
        $response = $this->request(
            'GET',
            self::DEFAULT_SERVICES_ENDPOINT,
            $settings
        );

        $items = isset($response['items']) && is_array($response['items'])
            ? $response['items']
            : array();

        $normalized = array();
        foreach ($items as $service) {
            if (! is_array($service)) {
                continue;
            }

            $code = isset($service['code']) ? trim((string) $service['code']) : '';
            $name = isset($service['name']) ? trim((string) $service['name']) : '';
            if ($code === '' && $name === '') {
                continue;
            }

            $normalized[] = array(
                'code' => $code,
                'name' => $name,
                'type' => isset($service['type']) ? (string) $service['type'] : '',
                'parcel_type' => isset($service['parcel_type']) ? (string) $service['parcel_type'] : '',
                'service_locations' => isset($service['service_locations']) && is_array($service['service_locations'])
                    ? $service['service_locations']
                    : array(),
                'raw' => $service,
            );
        }

        return $normalized;
    }

    /**
     * @param array $package WooCommerce package payload.
     * @param array $settings Shipping method settings.
     * @return array<int, array<string, mixed>>
     */
    public function get_offers(array $package, array $settings): array
    {
        $api_key = isset($settings['api_key']) ? trim((string) $settings['api_key']) : '';

        if ($api_key === '') {
            throw new RuntimeException(__('ZipasGo API key is missing.', 'zipasgo-woocommerce-shipping'));
        }

        $payload = $this->build_offer_request_payload($package, $settings);

        /**
         * Allows request payload customization without changing the provider class.
         */
        $payload = apply_filters(
            ZIPASGO_WC_Variant_Config::hook('offers_request_payload'),
            $payload,
            $package,
            $settings
        );

        $decoded = $this->request(
            'POST',
            isset($settings['offers_endpoint']) ? (string) $settings['offers_endpoint'] : self::DEFAULT_OFFERS_ENDPOINT,
            $settings,
            $payload
        );

        $raw_offers = $this->extract_offers_from_response($decoded);
        $use_liability = ! empty($payload['use_liability']);

        // Some services cannot be insured (or not for this value): ZipasGo then returns no offers at all.
        // Ask again without insurance so checkout still has options, and mark those offers uninsured.
        if ($raw_offers === array() && $use_liability) {
            $payload['use_liability'] = false;
            $use_liability = false;
            $this->log('warning', 'No offers with insurance; asking again without insurance.', array(
                'destination' => isset($payload['delivery_address']['address']['country_code']) ? (string) $payload['delivery_address']['address']['country_code'] : '',
                'value'       => $payload['value'] ?? null,
            ));
            $decoded = $this->request(
                'POST',
                isset($settings['offers_endpoint']) ? (string) $settings['offers_endpoint'] : self::DEFAULT_OFFERS_ENDPOINT,
                $settings,
                $payload
            );
            $raw_offers = $this->extract_offers_from_response($decoded);
        }

        $offers = $this->normalize_offers($raw_offers, $settings);
        foreach ($offers as &$offer) {
            $offer['use_liability'] = $use_liability;
            if (! $use_liability) {
                // Uninsured offers can still list the free base cover tier; it is not insurance the customer pays for.
                $offer['insurance'] = array();
            }
        }
        unset($offer);

        /**
         * Allows final offer normalization overrides.
         */
        $offers = apply_filters(
            ZIPASGO_WC_Variant_Config::hook('offers_normalized'),
            $offers,
            $decoded,
            $package,
            $settings
        );

        return array_values(array_filter($offers, static function ($offer) {
            return isset($offer['label'], $offer['cost']) && $offer['label'] !== '';
        }));
    }

    /**
     * @param array $shipment Shipment data.
     * @param array $settings Carrier settings.
     * @return array<string, mixed>
     */
    public function create_shipment(array $shipment, array $settings): array
    {
        $payload = $this->build_shipment_request_payload($shipment, $settings);

        $response = $this->request(
            'POST',
            '/api/public/v1/shipments',
            $settings,
            $payload
        );

        // The response names the offer ZipasGo booked: the service actually used (codes like S15 cover several
        // services) and what ZipasGo charges for it.
        $booked = $this->booked_from_offer($response['offer'] ?? null);
        if ($booked !== array()) {
            $response['booked'] = $booked;
            $response['booked_service'] = $booked['service'];
            if (isset($booked['net'])) {
                $response['booked_price'] = $booked['net'];
            }
        }

        return $response;
    }

    /**
     * One page of the account's shipments, newest first, with the booked offer of each.
     *
     * @return array<int, array{number: string, reference: string, status: string, booked: array<string, mixed>}>
     */
    public function list_shipments(int $page, int $per_page, array $settings): array
    {
        $response = $this->request(
            'GET',
            '/api/public/v1/shipments?' . http_build_query(array('page' => max(1, $page), 'itemsPerPage' => max(1, min(100, $per_page)))),
            $settings
        );

        $items = isset($response['items']) && is_array($response['items']) ? $response['items'] : array();
        $shipments = array();
        foreach ($items as $item) {
            if (! is_array($item) || ! isset($item['number']) || (string) $item['number'] === '') {
                continue;
            }
            $shipments[] = array(
                'number'    => (string) $item['number'],
                'reference' => isset($item['reference']) ? (string) $item['reference'] : '',
                'status'    => isset($item['status']) ? (string) $item['status'] : '',
                'booked'    => $this->booked_from_offer($item['offer'] ?? null),
            );
        }

        return $shipments;
    }

    /**
     * Service and price (without and with VAT) of a booked offer.
     *
     * @param mixed $offer
     * @return array<string, mixed>
     */
    private function booked_from_offer($offer): array
    {
        if (! is_array($offer)) {
            return array();
        }

        $booked = array(
            'service'  => isset($offer['service']['name']) ? trim((string) $offer['service']['name']) : '',
            'code'     => isset($offer['service']['code']) ? trim((string) $offer['service']['code']) : '',
            'currency' => isset($offer['currency']) ? strtoupper((string) $offer['currency']) : '',
        );
        $net = $this->extract_offer_cost($offer, false);
        if ($net !== null) {
            $booked['net'] = $net;
        }
        if (isset($offer['total_price_with_vat']) && is_numeric($offer['total_price_with_vat'])) {
            $booked['gross'] = (float) $offer['total_price_with_vat'];
        }
        if (isset($offer['vat']) && is_numeric($offer['vat'])) {
            $booked['vat_rate'] = (float) $offer['vat'];
        }
        $insurance = $this->selected_liability($offer);
        if ($insurance !== array()) {
            $booked['insurance'] = $insurance;
        }

        return $booked;
    }

    /**
     * The cover tier ZipasGo applied to an offer: {name, max, price, currency}; empty when the offer has none.
     *
     * @param mixed $offer
     * @return array<string, mixed>
     */
    private function selected_liability($offer): array
    {
        if (! is_array($offer) || empty($offer['liabilities']) || ! is_array($offer['liabilities'])) {
            return array();
        }

        foreach ($offer['liabilities'] as $tier) {
            if (is_array($tier) && ! empty($tier['selected'])) {
                return array(
                    'name'     => isset($tier['name']) ? (string) $tier['name'] : '',
                    'max'      => isset($tier['max_covered_value']) ? (float) $tier['max_covered_value'] : 0.0,
                    'price'    => isset($tier['price']) ? (float) $tier['price'] : 0.0,
                    'currency' => isset($tier['currency']) ? strtoupper((string) $tier['currency']) : '',
                );
            }
        }

        return array();
    }

    /**
     * Services that deliver to another service's parcel machines, by service code. A service whose own name has
     * terminals (e.g. "Inpost Locker") needs no entry. Not confirmed by ZipasGo: see shipment_terminal_payload().
     */
    private const TERMINAL_SERVICES = array(
        'S17' => 'Inpost Locker',
    );

    /**
     * Name of the terminal list (as /terminals calls it) that a service delivers to; '' when none is mapped.
     * Whether that list has terminals is known only after they are downloaded.
     */
    public function terminal_service(string $service_code, string $service_name): string
    {
        $code = strtoupper(trim($service_code));
        $mapped = self::TERMINAL_SERVICES[$code] ?? trim($service_name);

        return (string) apply_filters(ZIPASGO_WC_Variant_Config::hook('terminal_service'), $mapped, $service_code, $service_name);
    }

    /**
     * One page of a service's parcel machines. ZipasGo filters only by service name (no country or distance
     * filter) and returns at most 1000 per page, without a total.
     *
     * @return array<int, array<string, mixed>>
     */
    public function get_terminals(string $service_name, int $page, int $per_page, array $settings): array
    {
        $response = $this->request(
            'GET',
            '/api/public/v1/terminals?' . http_build_query(array(
                'service_name' => $service_name,
                'page'         => max(1, $page),
                'itemsPerPage' => max(1, min(1000, $per_page)),
            )),
            $settings
        );

        $terminals = array();
        foreach ((isset($response['items']) && is_array($response['items']) ? $response['items'] : array()) as $item) {
            if (! is_array($item) || ! isset($item['id'], $item['latitude'], $item['longitude']) || ! is_numeric($item['latitude']) || ! is_numeric($item['longitude'])) {
                continue;
            }
            if (isset($item['status']) && (int) $item['status'] !== 1) {
                continue;
            }
            if (isset($item['service_name']) && strcasecmp((string) $item['service_name'], $service_name) !== 0) {
                continue;
            }

            $terminals[] = array(
                'id'          => (int) $item['id'],
                'name'        => trim((string) ($item['name'] ?? '')),
                'description' => trim((string) ($item['description'] ?? '')),
                'country'     => strtoupper(trim((string) ($item['country_code'] ?? ''))),
                'city'        => trim((string) ($item['city'] ?? '')),
                'postcode'    => trim((string) ($item['postal_code'] ?? '')),
                'address'     => trim((string) ($item['address'] ?? '')),
                'lat'         => (float) $item['latitude'],
                'lng'         => (float) $item['longitude'],
            );
        }

        return $terminals;
    }

    /**
     * Fields that tell ZipasGo which parcel machine a shipment goes to.
     *
     * ZipasGo has not said how a shipment names a parcel machine: no field tried so far changed the offer or the
     * shipment (2026-12-09). Until it is known this returns nothing and shipments to parcel machines are refused,
     * so no parcel goes to the customer's door by mistake. Once confirmed, return the field here, for example
     * array('service_location_code' => (string) $terminal['id']), or use the {slug}_wc_terminal_payload filter.
     *
     * @param array<string, mixed> $terminal Parcel machine stored on the order: id, name, address, city, postcode, country.
     * @return array<string, mixed>
     */
    public function shipment_terminal_payload(array $terminal): array
    {
        return (array) apply_filters(ZIPASGO_WC_Variant_Config::hook('terminal_payload'), array(), $terminal);
    }

    /**
     * @param string $package_number Carrier package number.
     * @param array $settings Carrier settings.
     * @return array<int, array<string, mixed>>
     */
    public function get_labels(string $package_number, array $settings): array
    {
        $package_number = trim($package_number);
        if ($package_number === '') {
            throw new RuntimeException(__('ZipasGo package number is required to fetch labels.', 'zipasgo-woocommerce-shipping'));
        }

        $response = $this->request(
            'GET',
            '/api/public/v1/packages/' . rawurlencode($package_number) . '/labels',
            $settings
        );

        $labels = isset($response['labels']) && is_array($response['labels'])
            ? $response['labels']
            : array();

        // The carrier's own tracking number (e.g. Venipak's) is returned next to the labels.
        $external_number = isset($response['external_number']) ? trim((string) $response['external_number']) : '';
        $package_status = isset($response['status']) ? (string) $response['status'] : '';

        return array_values(array_filter(array_map(static function ($label) use ($external_number, $package_status) {
            if (! is_array($label)) {
                return null;
            }

            $raw = $label;
            unset($raw['content']);

            return array(
                'content'         => isset($label['content']) ? (string) $label['content'] : '',
                'type'            => isset($label['type']) ? (string) $label['type'] : '',
                'format'          => isset($label['format']) ? (string) $label['format'] : 'pdf',
                'external_number' => $external_number,
                'package_status'  => $package_status,
                'raw'             => $raw,
            );
        }, $labels)));
    }

    /**
     * @param string $shipment_number Carrier shipment number.
     * @param array $settings Carrier settings.
     * @return array<int, array<string, mixed>>
     */
    public function get_tracking_events(string $shipment_number, array $settings): array
    {
        $events = array();
        foreach ($this->get_shipment_tracking($shipment_number, $settings) as $package) {
            foreach ($package['events'] as $event) {
                $events[] = $event;
            }
        }

        return $events;
    }

    /**
     * @param string $shipment_number Carrier shipment number.
     * @param array $settings Carrier settings.
     * @return array<int, array<string, mixed>>
     */
    public function get_shipment_tracking(string $shipment_number, array $settings): array
    {
        $shipment_number = trim($shipment_number);
        if ($shipment_number === '') {
            throw new RuntimeException(__('ZipasGo shipment number is required to fetch tracking events.', 'zipasgo-woocommerce-shipping'));
        }

        $response = $this->request(
            'GET',
            '/api/public/v1/shipments/' . rawurlencode($shipment_number) . '/events',
            $settings
        );

        $items = isset($response['items']) && is_array($response['items'])
            ? $response['items']
            : array();

        // Live shape: {"items": [{"number": "ZP...", "external_number": "V2...", "status": "init", "events": []}]}
        $packages = array();
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            $events = array();
            $raw_events = isset($item['events']) && is_array($item['events']) ? $item['events'] : array();
            foreach ($raw_events as $event) {
                if (! is_array($event)) {
                    continue;
                }

                $events[] = array(
                    'status'   => (string) $this->first_non_empty($event, array('status', 'name', 'code')),
                    // Live shape: {"external_status": "...", "name": "registered", "country_code": "LT", "location": "", "date": "..."}
                    'description' => (string) $this->first_non_empty($event, array('description', 'message', 'details', 'external_status')),
                    'date'     => (string) $this->first_non_empty($event, array('date', 'datetime', 'created_at', 'time')),
                    'location' => (string) $this->first_non_empty($event, array('location', 'city', 'place', 'country_code')),
                    'raw'      => $event,
                );
            }

            $packages[] = array(
                'number'          => isset($item['number']) ? (string) $item['number'] : '',
                'external_number' => isset($item['external_number']) ? (string) $item['external_number'] : '',
                'status'          => isset($item['status']) ? (string) $item['status'] : '',
                'events'          => $events,
            );
        }

        return $packages;
    }

    /**
     * Build ZipasGo offer payload from WooCommerce package data.
     *
     * @param array $package
     * @param array $settings
     * @return array<string, mixed>
     */
    private function build_offer_request_payload(array $package, array $settings): array
    {
        $pickup = $this->build_pickup_address_payload($settings);
        $delivery = $this->build_delivery_address_payload($package);
        $items = $this->build_items_payload($package);
        $export_items = $this->build_export_items_payload($package);
        $value = $this->calculate_declared_value($package);

        return array(
            'option'                          => 1,
            // Cash on delivery: with an amount, ZipasGo offers only services that can collect it, priced with
            // their COD fee, and answers with an error when the country has no COD.
            'cod_amount'                      => isset($package['cod_amount']) ? round(max(0.0, (float) $package['cod_amount']), 2) : 0,
            'service_code_first_mile'         => null,
            'service_location_code_first_mile'=> null,
            // Insurance: with use_liability ZipasGo picks the cover tier for the declared value and prices it in.
            // A shipment repeats the decision made at checkout (the rate's use_liability), not today's setting.
            'use_liability'                   => isset($package['use_liability'])
                ? (bool) $package['use_liability']
                : isset($settings['insurance']) && 'yes' === $settings['insurance'],
            'importer_identifier'             => isset($settings['api_prefix']) ? (string) $settings['api_prefix'] : '',
            'pickup_address'                  => $pickup,
            'delivery_address'                => $delivery,
            'export_items'                    => $export_items,
            'reference'                       => $this->build_reference($package),
            'export_reason'                   => 'sell',
            'items'                           => $items,
            'value'                           => $value > 0 ? $value : 1,
            'value_currency'                  => get_woocommerce_currency(),
            'origin_country_code'             => (string) ($pickup['address']['country_code'] ?? 'LT'),
        );
    }

    /**
     * Build ZipasGo shipment payload from caller payload and settings.
     *
     * @param array $shipment
     * @param array $settings
     * @return array<string, mixed>
     */
    private function build_shipment_request_payload(array $shipment, array $settings): array
    {
        $package = isset($shipment['package']) && is_array($shipment['package']) ? $shipment['package'] : array();
        $payload = $this->build_offer_request_payload($package, $settings);

        $payload['service_code'] = isset($shipment['service_code']) ? trim((string) $shipment['service_code']) : '';

        if (isset($shipment['cod_amount'])) {
            $payload['cod_amount'] = round((float) $shipment['cod_amount'], 2);
        }

        if ($payload['service_code'] === '') {
            throw new RuntimeException(__('The order has no ZipasGo service code, so no shipment can be created. Choose a ZipasGo shipping method on the order.', 'zipasgo-woocommerce-shipping'));
        }

        // Delivery to a parcel machine: refuse rather than book a door delivery the customer did not choose.
        if (! empty($package['terminal']) && is_array($package['terminal'])) {
            $terminal_fields = $this->shipment_terminal_payload($package['terminal']);
            if ($terminal_fields === array()) {
                throw new RuntimeException(sprintf(
                    /* translators: %s: parcel machine name and address */
                    __('the customer chose parcel machine %s, and this plugin cannot send parcel machines to ZipasGo yet. Create this shipment in your ZipasGo account', 'zipasgo-woocommerce-shipping'),
                    ZIPASGO_WC_Terminals::format($package['terminal'])
                ));
            }
            $payload = array_merge($payload, $terminal_fields);
        }

        return $payload;
    }

    /**
     * @param array $package
     * @return array<string, mixed>
     */
    private function build_pickup_address_payload(array $settings = array()): array
    {
        $base = wc_get_base_location();
        $country = (string) ($base['country'] ?? '');

        return array(
            'address' => array(
                'country_code'       => $country,
                'country_state_code' => null,
                'postal_code'        => $this->normalize_postcode((string) WC()->countries->get_base_postcode(), $country),
                'company_name'       => (string) get_bloginfo('name'),
                'address'            => (string) WC()->countries->get_base_address(),
                'city'               => (string) WC()->countries->get_base_city(),
            ),
            'contact_name' => (string) get_bloginfo('name'),
            // Required by the API: shipments are rejected when the sender phone is blank.
            'phone_number' => isset($settings['sender_phone']) ? trim((string) $settings['sender_phone']) : '',
            'email'        => (string) get_option('admin_email', ''),
            'eori'         => '',
            'vat'          => null,
        );
    }

    /**
     * Removes a leading country prefix that WooCommerce adds to some postcodes
     * (LV-1050 -> 1050, LT-09308 -> 09308); the API expects the bare number.
     */
    private function normalize_postcode(string $postcode, string $country): string
    {
        $postcode = trim($postcode);
        $country = strtoupper(trim($country));

        if ($postcode === '' || $country === '') {
            return $postcode;
        }

        $stripped = preg_replace('/^' . preg_quote($country, '/') . '[\s\-]*(?=\d)/i', '', $postcode);

        return is_string($stripped) ? $stripped : $postcode;
    }

    /**
     * @param array $package
     * @return array<string, mixed>
     */
    private function build_delivery_address_payload(array $package): array
    {
        $destination = isset($package['destination']) && is_array($package['destination'])
            ? $package['destination']
            : array();

        $company = isset($destination['company']) ? (string) $destination['company'] : '';
        $first_name = isset($destination['first_name']) ? (string) $destination['first_name'] : '';
        $last_name = isset($destination['last_name']) ? (string) $destination['last_name'] : '';
        $full_name = trim($first_name . ' ' . $last_name);

        $country = (string) ($destination['country'] ?? '');

        return array(
            'address' => array(
                'country_code'       => $country,
                'country_state_code' => null,
                'postal_code'        => $this->normalize_postcode((string) ($destination['postcode'] ?? ''), $country),
                'company_name'       => $company,
                'address'            => trim(((string) ($destination['address'] ?? '')) . ' ' . ((string) ($destination['address_2'] ?? ''))),
                'city'               => (string) ($destination['city'] ?? ''),
            ),
            'contact_name' => $full_name !== '' ? $full_name : ($company !== '' ? $company : 'Contact'),
            'phone_number' => (string) ($destination['phone'] ?? ''),
            'email'        => (string) ($destination['email'] ?? ''),
            'eori'         => '',
            'vat'          => null,
        );
    }

    /**
     * @param array $package
     * @return array<int, array<string, mixed>>
     */
    private function build_export_items_payload(array $package): array
    {
        $base = wc_get_base_location();
        $items = isset($package['contents']) && is_array($package['contents']) ? $package['contents'] : array();
        $export_items = array();

        foreach ($items as $line_item) {
            if (! is_array($line_item) || empty($line_item['data']) || ! is_object($line_item['data'])) {
                continue;
            }

            $product = $line_item['data'];
            $qty = isset($line_item['quantity']) ? max(1, absint($line_item['quantity'])) : 1;
            $line_total = isset($line_item['line_total']) ? (float) $line_item['line_total'] : 0.0;
            $per_unit_value = $qty > 0 ? ($line_total / $qty) : $line_total;

            // WooCommerce's Customs fields on the product (11.3+); the HS code falls back to the category default.
            $customs = ZIPASGO_WC_Package_Defaults::customs_for_product($product);
            $export_items[] = array(
                'origin_country_code' => $customs['origin'] !== '' ? $customs['origin'] : (string) ($base['country'] ?? 'LT'),
                'description'         => $customs['description'] !== '' ? $customs['description'] : (method_exists($product, 'get_name') ? (string) $product->get_name() : 'Item'),
                'currency'            => get_woocommerce_currency(),
                'value'               => round(max(0.0, $per_unit_value), 2),
                'units'               => $qty,
                'hs_code'             => $customs['hs_code'],
            );
        }

        if ($export_items === array()) {
            $export_items[] = array(
                'origin_country_code' => (string) ($base['country'] ?? 'LT'),
                'description'         => 'An item',
                'currency'            => get_woocommerce_currency(),
                'value'               => 1,
                'units'               => 1,
                'hs_code'             => '',
            );
        }

        return $export_items;
    }

    /**
     * @param array $package
     * @return array<int, array<string, mixed>>
     */
    private function build_items_payload(array $package): array
    {
        $destination = isset($package['destination']) && is_array($package['destination']) ? $package['destination'] : array();
        $items = isset($package['contents']) && is_array($package['contents']) ? $package['contents'] : array();

        $normalized_items = array();

        foreach ($items as $line_item) {
            if (! is_array($line_item) || empty($line_item['data']) || ! is_object($line_item['data'])) {
                continue;
            }

            $product = $line_item['data'];
            if (! method_exists($product, 'get_weight')) {
                continue;
            }

            $qty = isset($line_item['quantity']) ? max(1, absint($line_item['quantity'])) : 1;
            // The API expects centimetres; WooCommerce stores dimensions in the shop's unit (cm, m, mm, in or yd).
            // Missing values come from the category defaults (Default parcel size by category).
            $size = ZIPASGO_WC_Package_Defaults::for_product($product);
            $length = (float) wc_get_dimension($size['length'], 'cm');
            $width = (float) wc_get_dimension($size['width'], 'cm');
            $height = (float) wc_get_dimension($size['height'], 'cm');
            $weight = (float) wc_get_weight($size['weight'], 'kg');

            for ($i = 0; $i < $qty; $i++) {
                $normalized_items[] = array(
                    'width'  => $width > 0 ? round($width, 2) : 10,
                    'length' => $length > 0 ? round($length, 2) : 10,
                    'height' => $height > 0 ? round($height, 2) : 10,
                    'weight' => max(0.001, round($weight > 0 ? $weight : 1, 3)),
                    'units'  => 1,
                );
            }
        }

        if ($normalized_items === array()) {
            $fallback_weight = isset($package['contents_weight']) ? (float) $package['contents_weight'] : 1;
            $normalized_items[] = array(
                'width'  => 10,
                'length' => 10,
                'height' => 10,
                'weight' => max(0.001, round($fallback_weight > 0 ? $fallback_weight : 1, 3)),
                'units'  => 1,
            );
        }

        return $normalized_items;
    }

    /**
     * @param array $package
     * @return float
     */
    private function calculate_declared_value(array $package): float
    {
        $items = isset($package['contents']) && is_array($package['contents']) ? $package['contents'] : array();
        $total = 0.0;

        foreach ($items as $line_item) {
            if (! is_array($line_item)) {
                continue;
            }

            $total += isset($line_item['line_total']) ? (float) $line_item['line_total'] : 0.0;
        }

        return round($total, 2);
    }

    /**
     * @param array $package
     * @return string
     */
    private function build_reference(array $package): string
    {
        if (isset($package['package_id']) && (string) $package['package_id'] !== '') {
            return (string) $package['package_id'];
        }

        return 'WC-PKG-' . gmdate('YmdHis');
    }

    /**
     * @param string $method
     * @param string $endpoint
     * @param array $settings
     * @param array<string, mixed>|null $payload
     * @return array<string, mixed>
     */
    private function request(string $method, string $endpoint, array $settings, ?array $payload = null): array
    {
        $api_key = isset($settings['api_key']) ? trim((string) $settings['api_key']) : '';
        if ($api_key === '') {
            throw new RuntimeException(__('ZipasGo API key is missing.', 'zipasgo-woocommerce-shipping'));
        }

        $base_url = isset($settings['api_base_url'])
            ? rtrim((string) $settings['api_base_url'], '/')
            : self::DEFAULT_BASE_URL;

        if (preg_match('#^https?://#i', $endpoint)) {
            $url = $endpoint;
        } else {
            $path = '/' . ltrim($endpoint, '/');
            $url = $base_url . $path;
        }
        $timeout = isset($settings['request_timeout']) ? max(3, absint($settings['request_timeout'])) : 15;

        $args = array(
            'method'  => strtoupper($method),
            'headers' => array(
                'Authorization' => 'Bearer ' . $api_key,
                'Content-Type'  => 'application/json',
                'Accept'        => 'application/json',
            ),
            'timeout' => $timeout,
        );

        if ($payload !== null) {
            $args['body'] = wp_json_encode($payload);
        }

        $this->log_debug_api_request($url, $args, $settings);

        $response = wp_remote_request($url, $args);
        if (is_wp_error($response)) {
            $this->log_debug_api_response(
                array(
                    'status' => null,
                    'body' => null,
                    'error' => $response->get_error_message(),
                ),
                $settings
            );
            $this->log_api_error($method, $url, null, $response->get_error_message(), $payload);
            /* translators: %s: error from the HTTP request, e.g. a timeout */
            throw new RuntimeException(sprintf(__('ZipasGo could not be reached: %s', 'zipasgo-woocommerce-shipping'), $response->get_error_message()));
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $this->log_debug_api_response(
            array(
                'status' => $status,
                'body' => $body,
                'error' => null,
            ),
            $settings
        );
        $decoded = json_decode($body, true);

        if (! is_array($decoded)) {
            /* translators: %d: HTTP status code */
            $message = sprintf(__('ZipasGo API returned an invalid response (HTTP %d).', 'zipasgo-woocommerce-shipping'), $status);
            $this->log_api_error($method, $url, $status, $message, $payload, $body);
            throw new RuntimeException($message);
        }

        if (isset($decoded['error_message']) && is_string($decoded['error_message']) && $decoded['error_message'] !== '') {
            $this->log_api_error($method, $url, $status, $decoded['error_message'], $payload, $body);
            throw new RuntimeException($decoded['error_message']);
        }

        if ($status < 200 || $status >= 300) {
            $message = $this->extract_error_message($decoded);
            if ($message === '') {
                /* translators: %d: HTTP status code */
                $message = sprintf(__('ZipasGo API error (HTTP %d).', 'zipasgo-woocommerce-shipping'), $status);
            }
            $this->log_api_error($method, $url, $status, $message, $payload, $body);

            throw new RuntimeException($message);
        }

        return $decoded;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<int, array<string, mixed>>
     */
    private function extract_offers_from_response(array $payload): array
    {
        if (isset($payload['offers']) && is_array($payload['offers'])) {
            return $payload['offers'];
        }

        if (isset($payload['data']['offers']) && is_array($payload['data']['offers'])) {
            return $payload['data']['offers'];
        }

        if (isset($payload['hydra:member']) && is_array($payload['hydra:member'])) {
            return $payload['hydra:member'];
        }

        if (array_values($payload) === $payload) {
            return $payload;
        }

        return array();
    }

    /**
     * @param array<int, array<string, mixed>> $offers
     * @return array<int, array<string, mixed>>
     */
    private function normalize_offers(array $offers, array $settings = array()): array
    {
        $normalized = array();
        $with_vat = isset($settings['price_with_vat']) && 'yes' === $settings['price_with_vat'];

        foreach ($offers as $offer) {
            if (! is_array($offer)) {
                continue;
            }

            // Live API: the service code is nested, e.g. {"service": {"code": "S21", "name": "Venipak"}}.
            $service_code = '';
            $service_name = '';
            if (isset($offer['service']) && is_array($offer['service']) && isset($offer['service']['code'])) {
                $service_code = trim((string) $offer['service']['code']);
            }
            if (isset($offer['service']) && is_array($offer['service']) && isset($offer['service']['name'])) {
                $service_name = trim((string) $offer['service']['name']);
            }
            if ($service_code === '' && isset($offer['service_code']) && is_scalar($offer['service_code'])) {
                $service_code = trim((string) $offer['service_code']);
            }

            $id = $service_code !== ''
                ? $service_code
                : (string) $this->first_non_empty(
                    $offer,
                    array('id', 'number', 'code', 'serviceCode', 'service_id', 'service_code')
                );

            $label = (string) $this->first_non_empty(
                $offer,
                array('name', 'label', 'serviceName', 'service_name', 'service', 'service_code')
            );

            $cost = $this->extract_offer_cost($offer, $with_vat);
            if ($cost === null) {
                continue;
            }

            $normalized[] = array(
                'id'       => $id !== '' ? $id : sanitize_title($label),
                'service_code' => $service_code,
                'service_name' => $service_name !== '' ? $service_name : $label,
                'label'    => $label !== '' ? $label : __('Shipping', 'zipasgo-woocommerce-shipping'),
                'cost'     => $cost,
                'currency' => (string) $this->first_non_empty($offer, array('currency', 'currencyCode')),
                'insurance' => $this->selected_liability($offer),
                'raw'      => $offer,
            );
        }

        return $normalized;
    }

    /**
     * @param array<string, mixed> $offer
     */
    private function extract_offer_cost(array $offer, bool $with_vat = false): ?float
    {
        $candidates = array(
            $with_vat ? ($offer['total_price_with_vat'] ?? null) : null,
            $offer['total_price'] ?? null,
            $offer['totalPrice'] ?? null,
            $offer['price'] ?? null,
            $offer['amount'] ?? null,
            $offer['cost'] ?? null,
            $offer['gross'] ?? null,
            $offer['total'] ?? null,
        );

        foreach ($candidates as $candidate) {
            if (is_numeric($candidate)) {
                return (float) $candidate;
            }

            if (is_array($candidate)) {
                foreach (array('amount', 'gross', 'value', 'total') as $price_key) {
                    if (isset($candidate[$price_key]) && is_numeric($candidate[$price_key])) {
                        return (float) $candidate[$price_key];
                    }
                }
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $array
     * @param array<int, string> $keys
     * @return mixed
     */
    private function first_non_empty(array $array, array $keys)
    {
        foreach ($keys as $key) {
            if (! isset($array[$key])) {
                continue;
            }

            $value = $array[$key];

            if (is_string($value)) {
                if (trim($value) !== '') {
                    return $value;
                }
                continue;
            }

            if (is_numeric($value) || is_bool($value)) {
                return $value;
            }

            if (is_array($value)) {
                foreach (array('name', 'label', 'code', 'id', 'service_code') as $nested_key) {
                    if (! isset($value[$nested_key])) {
                        continue;
                    }

                    $nested_value = $value[$nested_key];
                    if (is_string($nested_value) && trim($nested_value) !== '') {
                        return $nested_value;
                    }

                    if (is_numeric($nested_value) || is_bool($nested_value)) {
                        return $nested_value;
                    }
                }
            }
        }

        return '';
    }

    /**
     * @param mixed $decoded
     */
    private function extract_error_message($decoded): string
    {
        if (! is_array($decoded)) {
            return '';
        }

        foreach (array('message', 'error', 'detail', 'title') as $key) {
            if (isset($decoded[$key]) && is_string($decoded[$key])) {
                return $decoded[$key];
            }
        }

        return '';
    }

    /**
     * Logs outbound API request details when debug mode is enabled.
     */
    private function log_debug_api_request(string $url, array $request_args, array $settings): void
    {
        if (! $this->is_debug_enabled($settings) || ! function_exists('wc_get_logger')) {
            return;
        }

        $safe_request_args = $request_args;
        if (isset($safe_request_args['headers']['Authorization']) && is_string($safe_request_args['headers']['Authorization'])) {
            $safe_request_args['headers']['Authorization'] = 'Bearer ***';
        }
        if (isset($safe_request_args['body']) && is_string($safe_request_args['body'])) {
            $safe_request_args['body'] = $this->mask_json($safe_request_args['body']);
        }

        wc_get_logger()->debug(
            sprintf(
                '[DEBUG] Carrier API request: %s',
                wp_json_encode(
                    array(
                        'url' => $url,
                        'method' => isset($safe_request_args['method']) ? (string) $safe_request_args['method'] : 'GET',
                        'args' => $safe_request_args,
                    )
                )
            ),
            array('source' => ZIPASGO_WC_Variant_Config::logger_source())
        );
    }

    /**
     * Logs inbound API response details when debug mode is enabled.
     */
    private function log_debug_api_response(array $response_data, array $settings): void
    {
        if (! $this->is_debug_enabled($settings) || ! function_exists('wc_get_logger')) {
            return;
        }

        // Large bodies (label PDFs, terminal lists) are summarised: masking them would decode megabytes just to
        // keep their first 4000 characters.
        if (isset($response_data['body']) && is_string($response_data['body']) && strlen($response_data['body']) > 100000) {
            $response_data['body'] = sprintf('(%d bytes, not logged)', strlen($response_data['body']));
        } elseif (isset($response_data['body']) && is_string($response_data['body'])) {
            $response_data['body'] = $this->mask_json($response_data['body']);
        }

        // Label responses carry base64 PDFs; keep the log readable.
        if (isset($response_data['body']) && is_string($response_data['body']) && strlen($response_data['body']) > 4000) {
            $response_data['body'] = substr($response_data['body'], 0, 4000) . sprintf('... (%d bytes in total)', strlen($response_data['body']));
        }

        wc_get_logger()->debug(
            sprintf('[DEBUG] Carrier API response: %s', wp_json_encode($response_data)),
            array('source' => ZIPASGO_WC_Variant_Config::logger_source())
        );
    }

    /**
     * Logs a failed API call whether or not debug logging is on, with personal data masked.
     *
     * @param array<string, mixed>|null $payload
     */
    private function log_api_error(string $method, string $url, ?int $status, string $message, ?array $payload, ?string $body = null): void
    {
        $context = array(
            'method' => strtoupper($method),
            'url'    => $url,
            'status' => $status,
        );
        if ($payload !== null) {
            $context['request'] = $this->mask($payload);
        }
        if ($body !== null && $body !== '') {
            $masked = $this->mask_json($body);
            $context['response'] = strlen($masked) > 2000 ? substr($masked, 0, 2000) . '...' : $masked;
        }

        $this->log('error', 'API request failed: ' . $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function log(string $level, string $message, array $context = array()): void
    {
        if (! function_exists('wc_get_logger')) {
            return;
        }

        wc_get_logger()->log(
            $level,
            $context !== array() ? $message . ' ' . wp_json_encode($context) : $message,
            array('source' => ZIPASGO_WC_Variant_Config::logger_source())
        );
    }

    /**
     * Masks names, emails, phone numbers and street addresses in a JSON string; other text is returned as is.
     */
    private function mask_json(string $json): string
    {
        $decoded = json_decode($json, true);
        if (! is_array($decoded)) {
            return $json;
        }

        return (string) wp_json_encode($this->mask($decoded));
    }

    /**
     * @param array<mixed> $data
     * @return array<mixed>
     */
    private function mask(array $data): array
    {
        static $personal = array(
            'contact_name', 'company_name', 'first_name', 'last_name', 'full_name',
            'email', 'phone', 'phone_number', 'address', 'address_1', 'address_2', 'street', 'street_name',
        );

        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->mask($value);
            } elseif (is_string($key) && in_array(strtolower($key), $personal, true) && is_scalar($value) && (string) $value !== '') {
                $data[$key] = $this->mask_value((string) $value);
            }
        }

        return $data;
    }

    private function mask_value(string $value): string
    {
        if (strpos($value, '@') !== false) {
            $parts = explode('@', $value, 2);
            return mb_substr($parts[0], 0, 1) . '***@' . $parts[1];
        }

        return mb_substr($value, 0, 1) . '***';
    }

    /**
     * Returns true when shipping debug logging is enabled.
     */
    private function is_debug_enabled(array $settings): bool
    {
        if (! isset($settings['debug'])) {
            return false;
        }

        $value = is_string($settings['debug']) ? strtolower(trim($settings['debug'])) : $settings['debug'];

        return in_array($value, array('yes', '1', 1, true, 'true', 'on'), true);
    }
}
