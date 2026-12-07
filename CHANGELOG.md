# Changelog

Each release's notes are taken from its section below. Add the new version's section here before tagging a release.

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
