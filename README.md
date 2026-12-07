# ZipasGo WooCommerce Shipping

Live ZipasGo shipping prices at your WooCommerce checkout. Shipments are created in ZipasGo when an order is paid, and labels and tracking are available in your WordPress admin.

## Requirements

- WordPress 6.0 or later
- WooCommerce. With version 11.3 or later, the plugin uses WooCommerce's own customs fields; on older versions it adds its own HS code field.
- PHP 7.4 or later
- A ZipasGo account and its API key

## Installation

1. Download `zipasgo-woocommerce-shipping.zip` from the latest release on the [Releases page](../../releases/latest).
   Use the file attached to the release, not the green **Code > Download ZIP** button.
2. In WordPress, go to **Plugins > Add New Plugin > Upload Plugin**, choose the ZIP and click **Install Now**.
3. Click **Activate**.

## Setup

### 1. Connect your ZipasGo account

Go to **WooCommerce > Settings > Shipping > ZipasGo Carrier** and fill in:

- **API Key**: your ZipasGo API key.
- **API Prefix**: your ZipasGo client prefix, if ZipasGo gave you one.
- **Sender Phone**: the phone number for parcel pickups, for example `+37060000000`. ZipasGo will not create a shipment without it.

Click **Test credentials**. When the key works, the ZipasGo services available to your account are loaded into **Service Rules**.

Parcels are picked up from your store address. Check it under **WooCommerce > Settings > General**.

### 2. Choose services and prices

Each service in **Service Rules** is offered at checkout only once you enable it. For each service you can set:

- **Countries**: where it is offered. Leave empty for every country the service covers.
- **Price**:
  - **Add fixed amount**: the ZipasGo price plus an amount.
  - **Add percentage**: the ZipasGo price plus a percentage.
  - **Fixed price**: always the same price, whatever ZipasGo charges.

Some ZipasGo services share one service code. They appear as one row and as one shipping option at checkout, priced from the cheapest of them, because ZipasGo picks the service when the shipment is created.

New services that ZipasGo adds later stay hidden until you enable them.

### 3. Add ZipasGo to your shipping zones

Go to **WooCommerce > Settings > Shipping > Shipping zones**, open a zone and add the **ZipasGo Dynamic Shipping** method. Do this for each zone where ZipasGo should be offered.

### 4. Give your products a weight and size

Prices depend on the weight and size of the parcel:

- **On the product**: set weight and dimensions on the product's **Shipping** tab. Variations can have their own.
- **By category**: under **Default parcel size and HS code by category**, on the ZipasGo settings page, you can set weight, length, width, height and HS code for whole categories.
  - A value set on a category also applies to its subcategories, unless a subcategory sets its own.
  - The **All products** row applies to every category and to products without one.
  - Defaults are used only where the product itself leaves a field empty. A product in several categories gets the largest size.
- **Hints**: the product's Shipping tab shows which defaults apply to it, and warns when it has no weight or size at all.
- **Nothing set**: a product with no weight is sent as 1 kg, and each missing side as 10 cm. ZipasGo's price can then be wrong, so the order gets a note naming those products.

### 5. Customs data for shipments outside the EU

For each product, open the **Shipping** tab, then **Customs**, and fill in the **Commodity code** (the HS code, 6 to 14 digits), **Country of origin** and **Customs description**.

If the product has none of these, the plugin falls back as follows:

- the HS code comes from the product's category;
- the country of origin is your store's country;
- the description is the product name.

If a shipment outside the EU has products without any HS code, the order gets a note naming them.

### 6. Other settings

- **Prices With VAT**: show ZipasGo prices including VAT. Leave this off if WooCommerce adds tax to shipping itself.
- **Insurance**: insure each parcel up to the value of the goods. ZipasGo picks the cover level and adds its cost to the shipping price shown at checkout. Basic cover of 50 to 200 EUR, depending on the service, is always included for free.
  - The shipment is insured only if the price the customer paid included insurance, even if you change this setting later.
  - If ZipasGo cannot insure a parcel, checkout shows prices without insurance.
- **Tracking Interval (hours)**: how often tracking is refreshed, from 1 to 24 hours.
- **Complete On Delivery**: mark orders as Completed when every parcel has been delivered.
- **Debug Logging**: failed API requests are always written to **WooCommerce > Status > Logs** (source `zipasgo-shipping`). Turn this on to log every request and response as well, for troubleshooting.
  - Names, emails, phone numbers and street addresses are masked in the log.
  - The API key is never written to it.
- **Automatic Updates**: install new versions of the plugin automatically (on by default). See [Updates](#updates).

## Using it

- **Checkout**: once the customer has entered a country and postcode, the enabled ZipasGo services are shown with your prices. The same address is not looked up again for 10 minutes.
- **Cash on delivery**: ZipasGo does not offer it. The cash on delivery payment method is hidden while a ZipasGo option is selected.
- **Shipments**: a shipment is created in ZipasGo when the order becomes **Processing** or **Completed**. If ZipasGo refuses it, the order gets a note with the reason, and you can fix the problem and click **Create shipment** on the order.
- **Cancelled or refunded orders**: the plugin cannot cancel a ZipasGo shipment. If the order already has one, it gets a note and a warning in the ZipasGo box.
  - Cancel the shipment in your ZipasGo account, then click **Mark as cancelled** in the box.
  - Until you do, the order is listed under **Cancel in ZipasGo** on the shipments page.
  - Marking it stops tracking and deletes its label. The box keeps the cancelled shipment number, and the order can be shipped again: click **Create shipment**, or set the order back to Processing.
- **The ZipasGo box on each order** shows:
  - the shipment and parcel numbers and the carrier's tracking number;
  - the tracking history;
  - what ZipasGo charges you, what the customer paid for shipping, and the difference;
  - the **Download label**, **Get tracking** and **Create shipment** buttons.
- **WooCommerce > ZipasGo shipments** lists every order shipped with ZipasGo:
  - shipment and tracking numbers, tracking status, and your cost and price;
  - filters for failed, finished and not created shipments, and for shipments still to cancel in ZipasGo, plus search;
  - **Not created** lists only Processing and Completed orders;
  - the number of orders per page is set under **Screen Options**;
  - bulk actions to download labels as one PDF, update tracking or create shipments.

  The same bulk actions are added to the WooCommerce Orders list.
- **Labels** are stored in `wp-content/uploads/zipasgo-labels/`. Direct web access to this folder is blocked on Apache. On nginx, the random file names are the only protection.
- **Tracking** is refreshed automatically until a parcel is delivered, returned or cancelled. Customers see the tracking number and status in their order emails and on their account's order page. The number links to the ZipasGo tracking page.
  - The refresh runs on WordPress's scheduler, which only runs when the site has visitors. On a quiet site, run `wp-cron.php` from a server cron job.

## Updates

The plugin checks this repository for new releases and shows updates in **Dashboard > Updates** and on the **Plugins** screen, like any other plugin.

- **Automatic updates** are on by default: WordPress looks for a new release twice a day and installs it in the background. Since WordPress 6.6, an update that breaks the site is rolled back. Turn this off under **Automatic Updates** in the ZipasGo settings; the Plugins screen links there. Automatic updates need WordPress to be able to write to the plugins folder, and they are skipped if WordPress's automatic updates are turned off for the whole site.
- **Check right away**: use the plugin's **Check for updates** link, or **Check again** on the Updates screen.

## For developers

Filters and actions, all prefixed `zipasgo_wc_`:

| Hook | What it changes |
|---|---|
| `zipasgo_wc_offers_request_payload` | Request sent to ZipasGo for prices |
| `zipasgo_wc_offers_normalized` | Offers after they are read from the response |
| `zipasgo_wc_offers_per_code` | Offers shown at checkout, after keeping the cheapest offer per service code |
| `zipasgo_wc_destination_complete` | Whether the address is complete enough to ask for prices |
| `zipasgo_wc_offers_cache_ttl` | Seconds a price lookup is reused (default 600, 0 turns caching off) |
| `zipasgo_wc_product_parcel_size` | Weight and dimensions used for a product, after category defaults (shop units) |
| `zipasgo_wc_product_hs_code` | HS code sent for a product, after category defaults |
| `zipasgo_wc_tracking_final_statuses`, `zipasgo_wc_tracking_delivered_statuses` | Tracking statuses that end tracking |
| `zipasgo_wc_tracking_batch_size`, `zipasgo_wc_tracking_max_age_days` | Limits of the scheduled tracking job |
| `zipasgo_wc_booked_lookup_pages` | How many pages of the ZipasGo shipments list are searched for older shipments' prices (default 10) |
| `zipasgo_wc_shipments_capability` | Capability for the Shipments page and label downloads (default `edit_shop_orders`) |
| `zipasgo_wc_service_provider_class` | Class that talks to the ZipasGo API |
| `zipasgo_wc_auto_update` | Whether new releases are installed automatically (default: the Automatic Updates setting) |
| `zipasgo_wc_update_repository` | GitHub repository checked for updates (`owner/name`; an empty string turns update checks off) |

## Changes

See [CHANGELOG.md](CHANGELOG.md).

## License

GPL-2.0-or-later; see [LICENSE](LICENSE). The bundled PDF libraries in `lib/` (FPDF and FPDI) are MIT-licensed.
