=== Tijaraq ===
Tags: woocommerce, inventory, orders, stock sync, multichannel
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.6.0
License: MIT
License URI: https://opensource.org/license/mit

Connects your WooCommerce store to Tijaraq: products, stock, orders and couriers in one place.

== Description ==

Tijaraq brings the products, stock, orders and couriers of all your sales channels together. This plugin connects your WooCommerce store to your Tijaraq account.

* New orders, status changes and refunds are sent to Tijaraq.
* Stock changes in Tijaraq update your WooCommerce stock.
* Products you have in Tijaraq can be added to your store, one, several or all at once, with their variations, prices, stock and photos.
* Products and variations are matched to your Tijaraq catalog, and you can change a match on the product page.
* Order status and tracking details from Tijaraq appear on the WooCommerce order.
* Failed deliveries are retried automatically and listed in a log.

The plugin works with WooCommerce High-Performance Order Storage (HPOS).

A Tijaraq account is required.

== External services ==

This plugin connects to Tijaraq (app.tijaraq.com), the service that manages your products, stock and orders. The plugin needs it to work. Nothing is sent until an administrator or shop manager authorizes the connection.

**When you connect:** your site address, store currency, plugin version and a newly generated key that signs later requests.

**While connected:**

* When an order is created, changes status or is refunded: order number, items, totals, payment method, customer note, and the customer's name, email, phone, billing address and shipping address.
* When a product is created, changed or deleted, or its stock changes: product details such as name, SKU, barcode, description, price, cost, weight, image address, category, brand, variations and stock.
* When you open the Tijaraq overview: a request for the sales, latest orders, stock and plan it shows. Tijaraq's answer is kept on your site for one minute.
* When you use the other Tijaraq screens in WordPress: your catalog searches, product matches, settings and the ids of the orders shown. When you add products from Tijaraq: the ids, SKUs and prices of the products made in your store.
* When Tijaraq checks that both sides agree, it requests the same product, stock and order data from your store.

When you add products from Tijaraq, their photos are downloaded once into your media library, from the addresses saved with those products in Tijaraq. A photo that was entered as a link is downloaded from the website it is on, which then sees the address of your server.

Sending stops when you disconnect the store or deactivate the plugin.

This service is provided by Tijaraq: [terms of service](https://app.tijaraq.com/terms-of-service), [privacy policy](https://app.tijaraq.com/privacy-policy).

== Installation ==

1. Install and activate WooCommerce.
2. Install and activate this plugin.
3. In Tijaraq, open **Channels**, choose **WooCommerce** and enter the address of your store.
4. Your store opens and asks you to confirm. Choose **Authorize connection**.

Your store address must start with `https://`.

== Frequently Asked Questions ==

= Do I need a Tijaraq account? =

Yes. The plugin connects your store to an existing Tijaraq account.

= Which way does stock go? =

After products are matched, Tijaraq sets the stock in WooCommerce. If a matched product does not manage its own stock, "Manage stock" is switched on for it.

= How do I add products from Tijaraq to my store? =

Open **Tijaraq > Add products**, choose the products and select **Add selected**, or select **Add all**. They are added in the background as drafts, unless you choose to publish them at once. Bundles and services cannot be added.

= Does Tijaraq change products after they are added? =

Only their stock. Names, descriptions, photos and prices that you change in WooCommerce stay as you leave them.

= What happens when I delete the plugin? =

Deleting it removes its settings, connection key, event log and product matches from your WordPress database. Your WooCommerce products and orders stay. Data already sent to Tijaraq is covered by its privacy policy.

== Changelog ==

= 0.6.0 =
* New: an overview with sales, latest orders, stock and your Tijaraq plan.
* The Tijaraq pages have a new look.
* Fixed: sync log entries older than 30 days were not removed.
* Fixed: removing the match of a product failed on some servers.

= 0.5.0 =
* New: add products from Tijaraq to your store, with their variations, prices, stock and photos.

= 0.4.0 =
* Stock updates now work for products that did not have "Manage stock" switched on.
* Products without a SKU can be compared by product id.
* More product details are available for import, including options, cost, weight, category and brand.
* Orders include the payment date, payment method id and customer note.
* A deleted variation no longer removes the match of the whole product.
