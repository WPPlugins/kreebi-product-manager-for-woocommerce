<?php
/**
 * Kreebi Product Manager's public PHP API, for other plugins: read products, categories,
 * attributes and orders as plain arrays, and save products through WooCommerce's own functions.
 * Loaded only while WooCommerce is active: check function_exists('krepm_api_version') first.
 *
 * These functions check no permissions: the caller must (edit_products, manage_product_terms,
 * edit_shop_orders…), as for WooCommerce's own functions. Saving goes through WooCommerce's
 * product functions only. Errors are WP_Error objects with a message for people; for a mistake in
 * one field, the error data is ['field' => '…'].
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The API's version (KREPM_Api::VERSION), bumped when the arrays or functions change.
 *
 * @return int
 */
function krepm_api_version()
{
    return KREPM_Api::VERSION;
}

/**
 * The store: currency and price format, units, shop/cart/checkout URLs, product counts, and the
 * setup checklist (payments, shipping, emails, address).
 *
 * @return array<string,mixed>
 */
function krepm_store_info()
{
    return KREPM_Api::store_info();
}

/**
 * Products, all of them or those matching filters, one page at a time, variations included.
 * With no filters: every product but trashed ones (published, drafts, pending, private and
 * scheduled), oldest first.
 *
 *     krepm_get_products();
 *     krepm_get_products(['category' => 'breads', 'status' => 'publish']);
 *     krepm_get_products(['tag' => ['new', 'gift'], 'on_sale' => true, 'orderby' => 'price']);
 *
 * Filters (each optional; several together must all match; a list matches any of its values):
 * - status: publish, draft, pending, private, future; one or a list. Default: all of them.
 * - category, tag: slugs or IDs, one or a list. A category includes its subcategories.
 * - attributes: global attributes, like ['pa_color' => ['red', 'blue']] (value slugs or IDs).
 * - type: simple, variable, external, grouped. stock: instock, outofstock, onbackorder.
 * - visibility: the product's catalog visibility: visible, catalog (shop only), search (search
 *   results only) or hidden.
 * - on_sale, featured: true or false.
 * - min_price, max_price: numbers. A variable product matches when its variations' price range
 *   overlaps.
 * - search (name and descriptions), sku (part of it), ids, exclude, modified_after (a UTC
 *   timestamp or a date).
 * - orderby: id (default), date, modified, name, menu_order, price, popularity; order: asc or
 *   desc (date, modified and popularity default to desc). Products without a price come last
 *   in a price sort.
 * - page (from 1), per_page (default 50, at most 100).
 *
 * A filter left out or null doesn't filter. A filter that matches nothing (an unknown category,
 * an empty list) returns no products, never all of them. Unknown filters and bad values also
 * return none, with a _doing_it_wrong() notice. On sale, price and the price and popularity
 * sorts read WooCommerce's product lookup table (WooCommerce › Status › Tools can rebuild it).
 *
 * @param array<string,mixed> $args The filters above.
 * @return array{products: array<int,array<string,mixed>>, total: int, pages: int, page: int}
 *         total and pages count every matching product, not only this page.
 */
function krepm_get_products($args = [])
{
    return KREPM_Api::products((array) $args);
}

/**
 * @param int $id
 * @return array<string,mixed>|null Null when there's no such product (or it's in the trash).
 */
function krepm_get_product($id)
{
    $product = KREPM_Products::get((int) $id);
    return $product ? KREPM_Api::product($product) : null;
}

/**
 * Add or change a product. Keys left out stay as they are.
 *
 * @param int|null $id Null to add one.
 * @param array<string,mixed> $data name, description, short_description, regular_price and
 *        sale_price (numbers as text, '.' decimals, '' for none), sale_from / sale_to ('Y-m-d'),
 *        sku, slug, featured, stock {manage, quantity, status, backorders}, image_id,
 *        gallery_ids, category_ids, tag_ids, upsell_ids, cross_sell_ids, attributes
 *        [{name, taxonomy?, options: string[], visible?, variation?}], meta (public keys only),
 *        external_url and button_text (external products), type (new products only: simple,
 *        variable or external).
 * @param string|null $status publish, draft, pending or private; null keeps it (new products: draft).
 * @param string $source Who is saving, passed to the krepm_product_saved action.
 * @return array<string,mixed>|WP_Error The saved product, as krepm_get_product() gives it.
 */
function krepm_save_product($id, $data, $status = null, $source = 'api')
{
    return KREPM_Api::save_product($id, (array) $data, $status, (string) $source);
}

/**
 * Add or change a variation of a variable product.
 *
 * @param int $product_id
 * @param int|null $variation_id Null to add one.
 * @param array<string,mixed> $data attributes (attribute name or taxonomy → value name, '' for
 *        any), regular_price, sale_price, sale_from, sale_to, sku, stock, image_id, description,
 *        enabled. Keys left out stay as they are.
 * @param string $source
 * @return array<string,mixed>|WP_Error The saved variation.
 */
function krepm_save_variation($product_id, $variation_id, $data, $source = 'api')
{
    return KREPM_Api::save_variation($product_id, $variation_id, (array) $data, (string) $source);
}

/**
 * Delete a variation for good.
 *
 * @param int $product_id
 * @param int $variation_id
 * @param string $source
 * @return true|WP_Error
 */
function krepm_delete_variation($product_id, $variation_id, $source = 'api')
{
    $parent = KREPM_Products::get((int) $product_id);
    $variation = wc_get_product((int) $variation_id);
    if (!$parent || !$variation instanceof WC_Product_Variation) {
        return new WP_Error('not_found', __('This variation no longer exists.', 'kreebi-product-manager-for-woocommerce'));
    }
    return KREPM_Products::delete_variation($parent, $variation, (string) $source)
        ? true
        : new WP_Error('delete_failed', __('The variation could not be deleted. Please try again.', 'kreebi-product-manager-for-woocommerce'));
}

/**
 * Move a product to the trash (restorable from WooCommerce's Products › Trash).
 *
 * @param int $id
 * @param string $source
 * @return true|WP_Error
 */
function krepm_trash_product($id, $source = 'api')
{
    $product = KREPM_Products::get((int) $id);
    if (!$product) {
        /* translators: %d: a product ID */
        return new WP_Error('not_found', sprintf(__('There is no product #%d (it may have been deleted).', 'kreebi-product-manager-for-woocommerce'), (int) $id));
    }
    return KREPM_Products::trash($product, (string) $source)
        ? true
        : new WP_Error('trash_failed', __('The product could not be moved to the trash. Please try again.', 'kreebi-product-manager-for-woocommerce'));
}

/**
 * Product categories or tags.
 *
 * @param string $which 'category' or 'tag'.
 * @return array<int,array{id: int, name: string, slug: string, parent: int, count: int, description: string}>
 */
function krepm_get_terms($which)
{
    return KREPM_Api::terms((string) $which);
}

/**
 * Add or change a product category or tag.
 *
 * @param string $which 'category' or 'tag'.
 * @param int|null $id Null to add one.
 * @param array<string,mixed> $data name, slug, description, parent (categories).
 * @return array<string,mixed>|WP_Error
 */
function krepm_save_term($which, $id, $data)
{
    return KREPM_Api::save_term((string) $which, $id, (array) $data);
}

/**
 * The store's global attributes (Products › Attributes) with their values.
 *
 * @return array<int,array{id: int, name: string, taxonomy: string, values: string[]}>
 */
function krepm_get_attributes()
{
    return KREPM_Api::global_attributes();
}

/**
 * A page of orders, newest first: number, status, date, total, customer name and items. No
 * addresses, emails or phone numbers.
 *
 * @param array<string,mixed> $args page, tab (all, processing, on-hold, pending, completed,
 *        closed), search.
 * @return array{orders: array<int,array<string,mixed>>, total: int, pages: int, page: int}
 */
function krepm_get_orders($args = [])
{
    return KREPM_Api::orders((array) $args);
}

/**
 * Order counts per tab, orders waiting to be sent, and sales today / last 7 / last 30 days.
 * No customer details.
 *
 * @return array<string,mixed>
 */
function krepm_orders_summary()
{
    return KREPM_Api::orders_summary();
}
