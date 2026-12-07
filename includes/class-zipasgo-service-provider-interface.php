<?php

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Contract for fetching normalized shipping offers from external providers.
 */
interface ZIPASGO_WC_Service_Provider_Interface
{
    /**
     * Retrieves available services that can be configured in admin pricing rules.
     *
     * @param array $settings Carrier settings.
     * @return array<int, array<string, mixed>>
     */
    public function get_available_services(array $settings): array;

    /**
     * @param array $package WooCommerce package payload.
     * @param array $settings Shipping method settings.
     * @return array<int, array<string, mixed>>
     */
    public function get_offers(array $package, array $settings): array;

    /**
     * Creates a shipment in remote carrier API.
     *
     * @param array $shipment Shipment payload data.
     * @param array $settings Carrier settings.
     * @return array<string, mixed>
     */
    public function create_shipment(array $shipment, array $settings): array;

    /**
     * Retrieves labels for a package number.
     *
     * @param string $package_number Carrier package number.
     * @param array $settings Carrier settings.
     * @return array<int, array<string, mixed>>
     */
    public function get_labels(string $package_number, array $settings): array;

    /**
     * Retrieves tracking events for a shipment number.
     *
     * @param string $shipment_number Carrier shipment number.
     * @param array $settings Carrier settings.
     * @return array<int, array<string, mixed>>
     */
    public function get_tracking_events(string $shipment_number, array $settings): array;

    /**
     * Retrieves tracking per package of a shipment.
     *
     * Each entry: number, external_number (carrier tracking number), status and
     * events (each with status, date, location and raw).
     *
     * @param string $shipment_number Carrier shipment number.
     * @param array $settings Carrier settings.
     * @return array<int, array<string, mixed>>
     */
    public function get_shipment_tracking(string $shipment_number, array $settings): array;

    /**
     * One page of the account's shipments, newest first. Each entry: number, reference, status and booked
     * (service, code, currency, net, gross, vat_rate; empty when the carrier does not say).
     *
     * @param int $page
     * @param int $per_page
     * @param array<string, mixed> $settings
     * @return array<int, array<string, mixed>>
     */
    public function list_shipments(int $page, int $per_page, array $settings): array;
}
