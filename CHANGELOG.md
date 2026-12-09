# Changelog

Each release's notes are taken from its section below. Add the new version's section here before tagging a release.

## 1.0.5

- Parcel machines: with the new **Parcel Machines** setting, customers choose a parcel machine on a map at checkout, in classic and block checkout. The map lists machines within 50 km of the customer's postcode, nearest first, groups nearby machines, and offers search and the device's location. ZipasGo's parcel machine lists (InPost, Omniva, LP Express, Venipak) are downloaded once a day.
- The chosen parcel machine is saved on the order and shown in the ZipasGo box, on the customer's order page and in order emails. Shipments of these orders are not created in ZipasGo until ZipasGo confirms how a shipment names the machine; the order note says so.
- Debug logging no longer decodes large API responses (labels, parcel machine lists); it logs their size.

## 1.0.4

- Cash on delivery: the WooCommerce Cash on delivery payment method is offered with the ZipasGo services that can collect the order total at the customer's address, as ZipasGo reports them. Shipments of these orders are created with the order total as the amount to collect.
- New setting **Cash On Delivery Fee**: the customer pays ZipasGo's COD fee as a fee line at checkout (default), or the shop pays it.
- For orders paid by cash on delivery, **Change service** lists only services that can collect it.

## 1.0.3

- Maintenance release: the plugin works as in 1.0.2. Releases are now published by the ZipasGo release app.

## 1.0.2

- New bulk action **Create shipments and download labels**: creates the missing shipments for the selected orders, then downloads all their labels as one PDF, so the orders do not have to be selected again. Orders that already have a shipment are not shipped again, but their labels are included.
- On the WooCommerce Orders list, the ZipasGo bulk actions are grouped under **ZipasGo**.
- The service can be changed before the shipment is created: click **Change service** in the order's ZipasGo box and choose from the services ZipasGo offers for that order, with their prices. The price the customer paid does not change.
- ZipasGo can be shown only for products with certain shipping classes, or hidden for them. Set this in the ZipasGo method of each shipping zone.
- The user manual has new sections on shipping orders and troubleshooting.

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
