=== Kreebi Product Manager for WooCommerce ===
Contributors: imbipo
Tags: woocommerce, products, orders, product editor, simple
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Simple screens for your WooCommerce products and orders: prices, photos and description; see new orders, mark them sent, and email customers.

== Description ==

WooCommerce has a setting for everything. Most days you only need a few of them. Kreebi Product Manager gives you two clean screens, **Products** and **Orders**, with just the essentials.

= Products =

* **Product name** and **description**
* **Photos**: pick several at once from your Media Library, drag them into order, and star the main one
* **Regular price and sale price**, with a live line showing what shoppers will see and how much they save
* **Categories and tags**, with new ones added right there
* A live **shop preview** of the product as you type

And, in tabs below, for when you need them:

* **Short description**
* **Inventory**: SKU, stock tracking and quantity, or a simple in stock / out of stock status
* **Attributes** (like material or size): add your store's attributes with one click, type values as chips, and see how they'll look on the product page
* **Linked products**: upsells and cross-sells, found with WooCommerce's own product search

The products list shows every product with its photo, price, stock and status, as a table or a photo grid. Filter by Published, Drafts or Out of stock, search, add a product, edit one, or move it to the trash. A bar at the bottom shows when you have unsaved changes; press Ctrl+S (⌘S on a Mac) to save.

= Orders =

* See the orders you've received, newest first, with the customer, items, total and status
* **To send** shows paid orders waiting to be sent, with a count in the menu, just like WooCommerce's
* **Mark completed** in one click when an order is sent
* Open an order to see its items, totals, the customer's note, addresses, shipping and payment
* Add a private note, or send a note to the customer by email
* Sales today and this month at a glance

The statuses are WooCommerce's own (Processing, Completed, On hold and so on), and changing one sends WooCommerce's usual emails.

= Setup checks =

If something an order depends on isn't set up in WooCommerce, like a payment method, a shipping method or a customer email, Kreebi Product Manager says so where it matters, with a button to the right WooCommerce settings page.

Everything else (shipping, tax, variations, downloads, refunds and so on) stays where it is: every product and order has a link to its normal WooCommerce page.

= How it saves =

Products and orders are saved through WooCommerce's own functions, exactly as if you had used WooCommerce's screens, so your shop's prices, sale badges, emails, caches and other plugins stay in step.

= Variable and grouped products =

They're listed too, and you can edit their name, description, photos, categories, tags, SKU and linked products here. Their prices, stock and attributes belong to their variations or child products, so those are edited in WooCommerce.

= 100% free, forever =

Kreebi Product Manager is 100% free, forever. Every feature is included.

It's made by the team behind **[Kreebi AI Website Builder](https://wordpress.org/plugins/kreebi-ai-website-builder/)**. Describe the website you want in plain English, and Kreebi builds it on your WordPress site, with your theme. Then click any text or image to change it. It's free to start, with no card needed.

= Privacy =

Kreebi Product Manager doesn't contact any outside service, add tracking, or store anything of its own (it only remembers a few view choices, like list or grid, in your browser). It only reads and saves your WooCommerce products and orders.

== Installation ==

1. Install and activate WooCommerce, if your site doesn't have it yet.
2. Install Kreebi Product Manager for WooCommerce from Plugins › Add New, or upload the zip, and activate it.
3. Open **Kreebi Products** in the wp-admin menu: **Products** and **Orders** are under it.

== Frequently Asked Questions ==

= Is it free? =

Yes, 100% free, forever. Every feature is included.

= Does it need WooCommerce? =

Yes. It manages WooCommerce products and orders, so WordPress lets you activate it only once WooCommerce is installed and active.

= Who can use it? =

Anyone who can edit products in WooCommerce (Shop managers and Administrators by default). Users who can't publish products can still save drafts and submit products for review. The Orders page needs permission to edit orders, and the setup buttons need permission to manage WooCommerce.

= Where do removed products go? =

To the trash, like in WooCommerce. You can restore them from WooCommerce › Products › Trash.

= Can I set stock, categories or attributes here? =

Yes: categories and tags are in the side column, and stock and attributes are in the tabs below the price. Variations, shipping and tax stay on WooCommerce's product page, one click away from every product.

= Can I refund an order here? =

Refunds go through WooCommerce's refund screen, so the money is returned through your payment method. Each order has a **Refund in WooCommerce** link.

= Does it show a "new" mark on orders I haven't opened? =

No. It uses WooCommerce's own statuses: an order is **To send** (Processing) until you mark it completed, so nothing extra is stored.

= Is it compatible with High-Performance Order Storage (HPOS)? =

Yes. It reads and saves orders only through WooCommerce's own order functions, which work with both order storages.

== Changelog ==

= 1.1.0 =
* New: a public PHP API for other plugins. krepm_get_products() returns all your products, unpublished ones included, or only those matching filters: category, tag, attribute, status, type, stock, on sale, featured, visibility, price range, search and more, with sorting and pages. Each product comes with its prices, sale dates, photos, variations, categories, tags and attributes.
* Also krepm_get_product, krepm_get_terms, krepm_get_attributes, krepm_store_info and krepm_get_orders for reading, and krepm_save_product and krepm_save_variation, which save through WooCommerce's own functions (simple, variable and external products, with sale dates and a featured flag).
* The Products screen shows a short card about Kreebi AI Builder, only to people who can install or activate plugins, and only while Kreebi's Essential Addons aren't active. It makes no outside calls and loads no remote images.
* New actions krepm_product_saved and krepm_product_trashed.
* A new outline menu icon, in the style of WordPress's own icons.

= 1.0.1 =
* Requires WooCommerce to be active before activation (Requires Plugins header).
* New categories and tags can only be created by users allowed to edit product terms; others pick existing ones.

= 1.0.0 =
* First release.

== Upgrade Notice ==

= 1.1.0 =
Adds a public PHP API for other plugins, with a filterable product list. Your product and order screens work as before.

= 1.0.1 =
WooCommerce is now a required plugin, and creating categories and tags follows WooCommerce's permissions.
