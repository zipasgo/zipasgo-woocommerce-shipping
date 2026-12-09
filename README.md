# ZipasGo WooCommerce Shipping

Live ZipasGo shipping prices at your WooCommerce checkout. Shipments are created in ZipasGo when an order is paid, and labels and tracking are available in your WordPress admin.

**What the plugin does**

- Shows ZipasGo services at checkout with live prices and your own price rules.
- Offers cash on delivery with the services that can collect it, with ZipasGo's COD fee.
- Lets customers choose a parcel machine on a map (InPost, Omniva, LP Express, Venipak).
- Creates the ZipasGo shipment when an order becomes Processing or Completed, or when you click a button.
- Downloads labels, for one order or many at once as one PDF.
- Refreshes tracking and shows it to you and to your customers.
- Shows what ZipasGo charges you, what the customer paid for shipping, and your margin.

**Contents**

1. [Requirements](#requirements)
2. [Installation](#installation)
3. [Setup](#setup)
4. [Shipping orders](#shipping-orders)
5. [Tracking](#tracking)
6. [Cancelled or refunded orders](#cancelled-or-refunded-orders)
7. [Troubleshooting](#troubleshooting)
8. [Updates](#updates)
9. [For developers](#for-developers)

## Requirements

- WordPress 6.0 or later
- WooCommerce. With version 11.3 or later, the plugin uses WooCommerce's own customs fields; on older versions it adds its own HS code field.
- PHP 7.4 or later
- A ZipasGo account and its API key

## Installation

1. Download `zipasgo-woocommerce-shipping.zip` from the latest release on the [Releases page](https://github.com/mijora/zipasgo-woocommerce/releases/latest).
   Use the file attached to the release, not the green **Code > Download ZIP** button.
2. In WordPress, go to **Plugins > Add New Plugin > Upload Plugin**, choose the ZIP and click **Install Now**.
3. Click **Activate**.

## Setup

Setup takes five steps. Steps 1 to 4 are needed before ZipasGo appears at checkout.

### 1. Connect your ZipasGo account

Go to **WooCommerce > Settings > Shipping > ZipasGo Carrier** and fill in:

- **API Key**: your ZipasGo API key.
- **API Prefix**: your ZipasGo client prefix, if ZipasGo gave you one.
- **Sender Phone**: the phone number for parcel pickups, for example `+37060000000`. ZipasGo will not create a shipment without it.

Click **Test credentials**. When the key works, the ZipasGo services available to your account are loaded into **Service Rules**.

Parcels are picked up from your store address. Check it under **WooCommerce > Settings > General**.

### 2. Choose services and prices

A service in **Service Rules** is offered at checkout only once you enable it. For each service you can set:

- **Countries**: where it is offered. Leave empty for every country the service covers.
- **Price**:
  - **Add fixed amount**: the ZipasGo price plus an amount.
  - **Add percentage**: the ZipasGo price plus a percentage.
  - **Fixed price**: always the same price, whatever ZipasGo charges.

Some ZipasGo services share one service code. They appear as one row and as one shipping option at checkout, priced from the cheapest of them, because ZipasGo picks the service when the shipment is created.

New services that ZipasGo adds later stay hidden until you enable them.

### 3. Add ZipasGo to your shipping zones

Go to **WooCommerce > Settings > Shipping > Shipping zones**, open a zone and add the **ZipasGo Dynamic Shipping** method. Do this for each zone where ZipasGo should be offered.

**Only for some products.** To offer ZipasGo only for products with certain shipping classes, or to hide it for them, edit the method in the zone:

- **Shipping classes** sets the rule:
  - **Show for all products**: no restriction (the default).
  - **Show only if every product has one of the classes below**: every product in the cart must have one of the classes.
  - **Show if at least one product has one of the classes below**: one such product is enough.
  - **Hide if any product has one of the classes below**: for example, to hide ZipasGo when the cart has a bulky item.
- **Classes**: the shipping classes the rule uses. **No shipping class** stands for products without a class.

Variations use their own shipping class, or the parent product's when set to "Same as parent". Products that are not shipped (virtual products) are ignored. If no class is chosen, the rule has no effect.

Shipping classes are created under **WooCommerce > Settings > Shipping > Classes** and set on the product's **Shipping** tab.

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

### Other settings

- **Prices With VAT**: show ZipasGo prices including VAT. Leave this off if WooCommerce adds tax to shipping itself.
- **Insurance**: insure each parcel up to the value of the goods. ZipasGo picks the cover level and adds its cost to the shipping price shown at checkout. Basic cover of 50 to 200 EUR, depending on the service, is always included for free.
  - The shipment is insured only if the price the customer paid included insurance, even if you change this setting later.
  - If ZipasGo cannot insure a parcel, checkout shows prices without insurance.
- **Cash On Delivery Fee**: who pays ZipasGo's extra charge for cash on delivery: the customer, as a fee at checkout (the default), or the shop. See [Cash on delivery](#cash-on-delivery).
- **Parcel Machines**: let customers choose a parcel machine on a map at checkout (off by default). See [Parcel machines](#parcel-machines).
- **Tracking Interval (hours)**: how often tracking is refreshed, from 1 to 24 hours.
- **Complete On Delivery**: mark orders as Completed when every parcel has been delivered.
- **Debug Logging**: failed API requests are always written to **WooCommerce > Status > Logs** (source `zipasgo-shipping`). Turn this on to log every request and response as well, for troubleshooting.
  - Names, emails, phone numbers and street addresses are masked in the log.
  - The API key is never written to it.
- **Automatic Updates**: install new versions of the plugin automatically (on by default). See [Updates](#updates).

## Shipping orders

### At checkout

Once the customer has entered a country and postcode, the enabled ZipasGo services are shown with your prices. The same address is not looked up again for 10 minutes.

### Cash on delivery

To offer it, switch on the WooCommerce **Cash on delivery** payment method (**WooCommerce > Settings > Payments**).

Not every ZipasGo service can collect cash, and each has its own limits. The plugin asks ZipasGo which services can collect the order total at the customer's address:

- **Cash on delivery** is shown as a payment method only while the customer has chosen one of those services. With any other ZipasGo service it is hidden.
- In some countries, for example Germany, no service collects cash, so it is never shown there.
- ZipasGo charges extra for cash on delivery, for example 1 EUR. With **Cash On Delivery Fee** set to the customer (the default), checkout adds a **Cash on delivery fee** line with that amount when the customer picks cash on delivery. Set it to the shop to pay the fee yourself; the customer then pays only the shipping price.
- The shipment is created with the order total as the amount the courier collects. The ZipasGo box shows that amount.
- The margin in the ZipasGo box counts the COD fee: what ZipasGo charges includes it, and what the customer paid includes the fee line.

Asking ZipasGo about cash on delivery takes one more request per address and cart, remembered for 10 minutes. It is skipped while the Cash on delivery payment method is off.

### Parcel machines

With **Parcel Machines** switched on, a service that delivers to parcel machines shows a **Choose a parcel machine** row under it at checkout. The customer must choose a machine before the order can be placed.

**Which services.** A service shows the map when ZipasGo has a list of parcel machines under its name, for example **Omniva Locker**, **LP Express Locker**, **Venipak Locker** and **Inpost Locker**. The **Inpost** service (S17) uses the **Inpost Locker** list.

**The parcel machine list.** It is downloaded from ZipasGo once a day, in the background, and kept in the site's database (about 35,000 machines; 31,000 of them are InPost machines in Poland). The settings page shows what was downloaded and when. **Update parcel machines now** downloads it again.

**The map.**

- It opens at the customer's postcode and city and lists the parcel machines within 50 km, nearest first. At most the 1,000 nearest are shown.
- Nearby machines are grouped on the map until you zoom in.
- The customer can search by city, address or machine name, or use their device's location.
- The chosen machine is shown under the service and saved on the order. It appears on the order page, in the ZipasGo box, on the customer's order page and in order emails.

**Shipments.** ZipasGo has not yet confirmed how a shipment names the parcel machine. Until it does, an order with a parcel machine is not sent to ZipasGo. **Create shipment**, automatic or by hand, stops with a note naming the machine, so no parcel goes to the customer's door by mistake. Create these shipments in your ZipasGo account.

**Outside services.** The map is drawn from tiles at `terminalmappingjs.com`, loaded only when the customer opens the map. The map library (Leaflet 1.9.4 with Leaflet.markercluster 1.5.3) is included in the plugin, under `assets/vendor/` with its licences. To place the address on the map, the site sends the country, postcode and city, never the street or name, to the ArcGIS geocoder (`geocode.arcgis.com`). The answer is kept only in the customer's session.

### Creating shipments

A shipment is created in ZipasGo automatically when the order becomes **Processing** or **Completed**, and its label is saved right away. You can also create shipments by hand:

- **One order**: click **Create shipment** in the ZipasGo box on the order page.
- **Several orders**: use the bulk actions (see [Bulk actions](#bulk-actions)).

If ZipasGo refuses a shipment, the order gets a note with the reason and the ZipasGo box shows it. Fix the problem (for example the phone number or the address) and click **Create shipment** again.

### Changing the service before shipping

Until the shipment is created, you can send an order with a different ZipasGo service than the customer chose, for example a courier instead of a parcel locker.

1. In the ZipasGo box on the order page, click **Change service** under the service name.
2. The box lists the services ZipasGo offers for this order's address and parcel, with what ZipasGo charges for each, cheapest first. The current service is marked **current**.
3. Choose a service and click **Use this service**. Click **Cancel** to keep the current one.

The shipment is then created with the new service, whether you create it by hand or it is created automatically. The order gets a note about the change, and the box shows which service the customer chose.

The shipping line on the order, and the price the customer paid, do not change. The margin is worked out from what ZipasGo charges for the new service. To go back, choose the customer's service again.

For an order paid by cash on delivery, only the services that can collect it are listed, and their prices include the COD fee.

Once a shipment exists, its service can no longer be changed.

### The ZipasGo box on each order

The box on the order page shows:

- the service, with **Change service** while no shipment exists;
- the shipment and parcel numbers and the carrier's tracking number;
- the tracking history;
- what ZipasGo charges you, what the customer paid for shipping, and the margin;
- the **Create shipment**, **Download label** and **Get tracking** buttons.

### Bulk actions

On the **WooCommerce > Orders** list, the ZipasGo actions are grouped under **ZipasGo** in the **Bulk actions** menu. Select the orders, choose an action and click **Apply**.

| Action | What it does |
|---|---|
| **Create shipments and download labels** | Creates the missing shipments, then downloads the labels of all selected orders as one PDF. Orders that already have a shipment are not shipped again, but their labels are included. |
| **Create shipments** | Creates the missing shipments. |
| **Download labels** | Downloads the labels of the selected orders as one PDF. |
| **Update tracking** | Refreshes tracking for the selected orders now. |

With **Create shipments and download labels**, the page reloads with the result for each order, and the label download starts by itself. If it does not start, click **Download labels** in the notice. Orders whose shipment failed are listed with the reason and left out of the PDF.

### The ZipasGo shipments page

**WooCommerce > ZipasGo shipments** lists every order shipped with ZipasGo:

- shipment and tracking numbers, tracking status, and your cost and price;
- filters for shipments in transit, finished, failed and not created, and for shipments still to cancel in ZipasGo, plus search;
- **Not created** lists only Processing and Completed orders;
- the number of orders per page is set under **Screen Options**;
- the same bulk actions as the Orders list.

### Labels

Labels of several orders are merged into one PDF, ready to print. If a label cannot be merged, they are downloaded as a ZIP file instead.

Labels are stored in `wp-content/uploads/zipasgo-labels/`. Direct web access to this folder is blocked on Apache. On nginx, the random file names are the only protection.

## Tracking

Tracking is refreshed automatically until a parcel is delivered, returned or cancelled. Click **Get tracking** on the order, or use the **Update tracking** bulk action, to refresh it right away.

Customers see the tracking number and status in their order emails and on their account's order page. The number links to the ZipasGo tracking page.

With **Complete On Delivery** on, the order is marked Completed when every parcel has been delivered.

The refresh runs on WordPress's scheduler, which only runs when the site has visitors. On a quiet site, run `wp-cron.php` from a server cron job.

## Cancelled or refunded orders

The plugin cannot cancel a ZipasGo shipment. If a cancelled or refunded order already has one, the order gets a note and a warning in the ZipasGo box.

1. Cancel the shipment in your ZipasGo account.
2. Click **Mark as cancelled** in the box.

Until you do, the order is listed under **Cancel in ZipasGo** on the shipments page.

Marking it stops tracking and deletes its label. The box keeps the cancelled shipment number, and the order can be shipped again: click **Create shipment**, or set the order back to Processing.

## Troubleshooting

**ZipasGo does not appear at checkout**

- Click **Test credentials** on the ZipasGo settings page to check the API key.
- Check that at least one service is enabled in **Service Rules**, and that its **Countries** include the customer's country.
- Check that the **ZipasGo Dynamic Shipping** method is added to the shipping zone of the customer's address, and is enabled.
- If the method uses a **Shipping classes** rule, check the shipping classes of the products in the cart.
- Prices are asked for only once the customer has entered a country and a valid postcode.
- Look for errors under **WooCommerce > Status > Logs**, source `zipasgo-shipping`.

**Prices look wrong**

- Check the weight and size of the products. Products without them are sent as 1 kg and 10 cm per side; the order gets a note naming them.
- Check **Prices With VAT** and the price rule of the service.

**A shipment was not created**

The order note and the ZipasGo box show ZipasGo's reason. Common causes are a missing **Sender Phone** and an incomplete customer address or phone number. Fix it and click **Create shipment**.

**Cash on delivery is not offered**

- Check that the WooCommerce **Cash on delivery** payment method is on.
- Choose another service at checkout: cash on delivery is shown only with services that can collect it for that address and amount.
- The order total may be above what the service can collect.

**No parcel machine choice at checkout**

- Check that **Parcel Machines** is on, and that the settings page lists downloaded parcel machines. The first download runs in the background within a few minutes of saving.
- Only services with a parcel machine list show the map; see [Parcel machines](#parcel-machines).
- Parcel machines are listed only in the delivery country.

**A label does not download**

The label is fetched from ZipasGo again when its file is missing. If that also fails, wait a few minutes and try again; the order note says what went wrong.

**Tracking is not updated**

Tracking is refreshed every **Tracking Interval** hours, and only when the site has visitors (see [Tracking](#tracking)). Click **Get tracking** to refresh it right away.

## Updates

The plugin checks its GitHub repository for new releases and shows updates in **Dashboard > Updates** and on the **Plugins** screen, like any other plugin.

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
| `zipasgo_wc_terminal_service` | Name of the parcel machine list a service delivers to (default: the service's own name; S17 uses `Inpost Locker`) |
| `zipasgo_wc_terminal_payload` | Fields that name the chosen parcel machine in a shipment request. Return them, for example `array('service_location_code' => (string) $terminal['id'])`, to send parcel machine orders to ZipasGo |
| `zipasgo_wc_terminal_geocoder` | URL of the geocoder that places the customer's address on the map (an empty string turns geocoding off) |
| `zipasgo_wc_terminal_max_results` | Most parcel machines sent to the map (default 1000) |
| `zipasgo_wc_service_provider_class` | Class that talks to the ZipasGo API |
| `zipasgo_wc_auto_update` | Whether new releases are installed automatically (default: the Automatic Updates setting) |
| `zipasgo_wc_update_repository` | GitHub repository checked for updates (`owner/name`; an empty string turns update checks off) |

Whether the shipping method is offered can also be changed with WooCommerce's `woocommerce_shipping_zipasgo_dynamic_is_available` filter.

## Changes

See [CHANGELOG.md](CHANGELOG.md).

## License

GPL-2.0-or-later; see [LICENSE](LICENSE). The bundled PDF libraries in `lib/` (FPDF and FPDI) are MIT-licensed.
