=== Shelfagree – Stock Check for Square and WooCommerce ===
Contributors: nankim
Tags: woocommerce, square, inventory, stock, pos
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Compare your Square and WooCommerce stock and see which products do not match. Read only: it never changes stock.

== Description ==

You sell in store with Square and online with WooCommerce. When the two stock counts drift apart, customers can buy something you no longer have, or cannot buy something that is sitting on your shelf.

Shelfagree compares both shops, product by product, and lists what does not agree, with the most urgent first.

**What it finds**

* Sold out in Square, but still for sale online
* In stock in Square, but sold out online
* Different stock counts
* The same SKU used on more than one product
* Products without a SKU
* Products that are not tracked, or have no count, in one of the shops
* Products that exist in only one shop

Each problem comes with a short explanation of what to do. You can search the list and export it as a CSV file for a stock count.

**It only reads**

Shelfagree asks Square for permission to view products, stock counts and locations. It cannot see payments or customers, and it cannot change anything in Square. It does not change your WooCommerce products either.

**What you need**

* WooCommerce
* A Square account with products
* The same SKU on a product in both shops, because that is how products are matched

It works whether or not you use another plugin to sync Square with WooCommerce.

Shelfagree is an independent plugin. It is not affiliated with or endorsed by Square or WooCommerce.

== Installation ==

1. Install and activate the plugin. WooCommerce must be active.
2. Go to WooCommerce > Shelfagree.
3. Choose "Connect to Square", sign in to Square and allow access.
4. Confirm the address of your shop.
5. Choose a location and select "Check stock".

To look around first, choose "See an example". It uses made-up products and does not contact Square.

== Frequently Asked Questions ==

= Will it change my stock? =

No. It only reads, and the permission it asks Square for does not allow changes.

= Does it fix the differences for me? =

No. It shows you what is different and what to do. You decide which shop is right.

= How are products matched? =

By SKU. Capital letters and spaces around the SKU are ignored.

= Why is a product that I never counted shown as sold out? =

Square reports a tracked product that was never counted as 0 and sold out. Enter a count in Square to correct it.

= I just restocked in Square. Why does it still say sold out? =

Square can take a few seconds to update. Check again.

= Can I check more than one Square location? =

Yes, one at a time. Choose the location before you check.

= How do I disconnect? =

Choose "Disconnect" at the bottom of the Shelfagree screen. This deletes the connection and the results from your site. To remove the permission in Square as well, open My Applications in your Square Dashboard.

= Who can use it? =

Administrators and shop managers.

== External services ==

This plugin needs Square to work. It contacts nothing until you choose "Connect to Square".

**Square (connect.squareup.com)**

Used to sign in, to list your locations, and to read your products and stock counts.

* When you connect, your browser goes to Square with this plugin's application ID, the permissions it needs, your shop's address and a one-time security code. Your site then exchanges Square's answer for access.
* When you open the Shelfagree screen, your site asks Square for your locations.
* When you check stock, your site asks Square for your products and their stock counts at the chosen location.
* About once a week, your site renews its access with Square.

No WooCommerce orders, customers or products are sent to Square.

[Square terms](https://squareup.com/us/en/legal/general/ua), [Square privacy notice](https://squareup.com/us/en/legal/general/privacy)

**Shelfagree connect page (tokenrunway.dev)**

Square can only send you back to one fixed address, so after you sign in your browser visits a small page run by the makers of this plugin. It shows your shop's address and, when you confirm, sends you back to your shop. The page receives your shop's address and a one-time code from Square. The code cannot be used without a second code that stays on your site. Your Square access and your products are never sent to this page.

[Privacy and terms](https://tokenrunway.dev/stock-check/privacy.html)

== Privacy ==

Your Square access is stored encrypted in your site's database. Results are kept for 15 minutes so that you can read and export them. Both are deleted when you disconnect or delete the plugin. The plugin does not track you and sends no usage data.

== Screenshots ==

1. The results, with the most urgent problems first.
2. Connect once with a view-only permission.
3. The same list on a phone.

== Changelog ==

= 0.1.0 =
* First version.
