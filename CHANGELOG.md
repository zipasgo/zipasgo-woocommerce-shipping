# Changelog

Each release's notes are taken from its section below. Add the new version's section here before tagging a release.

## 1.0.1

- Automatic updates: new releases are installed in the background, on by default. Turn this off under Automatic Updates in the ZipasGo settings. Sites on 1.0.0 need to install 1.0.1 once by hand (or enable auto-updates for the plugin on the Plugins screen).
- Marking a shipment as cancelled now stops all tracking checks for it and deletes its label. The order shows the cancelled shipment number and can be shipped again with "Create shipment" or by setting it to Processing. Orders marked as cancelled in 1.0.0 are moved over when the order is opened.
- The Test credentials result stays on screen after the page reloads. If the page has unsaved changes, it no longer reloads; save to see the new services.
- Tracking statuses shown to customers and in the admin can be translated.
- The category search on the settings page has a label for screen readers.
- Clearer settings texts: the Tracking Interval error names the allowed range, and the API Key help and the settings intro are written for shop owners.
- Prices without insurance no longer carry ZipasGo's free base cover as insurance.

## 1.0.0

First public release.

- Live ZipasGo prices at checkout, with per-service rules: countries, and a price that adds a fixed amount, adds a percentage, or is fixed.
- Services that share a ZipasGo service code appear as one option at checkout. The order notes which service ZipasGo booked.
- Shipments are created automatically when an order becomes Processing or Completed. A failed shipment can be retried from the order.
- Labels can be downloaded from the order and from the ZipasGo shipments page; several orders' labels download as one PDF.
- Tracking is refreshed on a schedule and shown to customers in emails and on their order page. Orders can be completed automatically on delivery.
- What ZipasGo charges, what the customer paid for shipping, and the margin, on each order and on the shipments page.
- Default weight, size and HS code by product category.
- Customs data (HS code, country of origin, description) for shipments outside the EU.
- Optional insurance up to the value of the goods. The shipment follows what the customer paid for.
- A cancelled or refunded order with a booked shipment is flagged until the shipment is cancelled in ZipasGo.
- Updates from GitHub releases.
