<?php
/**
 * The public API's work (see includes/functions.php for the krepm_* functions other plugins call):
 * products, variations, categories, tags and attributes as plain arrays, and saving them from plain
 * arrays. Everything still goes through KREPM_Products and WooCommerce's own functions. This class
 * checks no permissions: callers do.
 */

if (!defined('ABSPATH')) {
    exit;
}

class KREPM_Api
{
    /** Bumped when the arrays or the functions change in a way callers must know about. */
    const VERSION = 1;

    /** Most products per page of krepm_get_products(). */
    const MAX_PER_PAGE = KREPM_Text::MAX_PER_PAGE;

    // ---- Reading --------------------------------------------------------------------------------

    /**
     * @return array<string,mixed>
     */
    public static function store_info()
    {
        $checks = [];
        foreach (KREPM_Setup::checks() as $check) {
            $checks[] = [
                'key' => $check['key'],
                'ok' => (bool) $check['ok'],
                'title' => (string) $check['title'],
                'text' => (string) $check['text'],
            ];
        }
        $pages = [];
        foreach (['shop', 'cart', 'checkout', 'myaccount'] as $page) {
            $url = function_exists('wc_get_page_permalink') && wc_get_page_id($page) > 0 ? wc_get_page_permalink($page) : '';
            $pages[$page] = (string) $url;
        }
        return [
            'api' => self::VERSION,
            'version' => KREPM_VERSION,
            'wc_version' => defined('WC_VERSION') ? WC_VERSION : '',
            'currency' => get_woocommerce_currency(),
            'currency_symbol' => html_entity_decode(get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8'),
            'currency_position' => (string) get_option('woocommerce_currency_pos', 'left'),
            'decimals' => wc_get_price_decimals(),
            'decimal_separator' => wc_get_price_decimal_separator(),
            'thousand_separator' => wc_get_price_thousand_separator(),
            'weight_unit' => (string) get_option('woocommerce_weight_unit', 'kg'),
            'dimension_unit' => (string) get_option('woocommerce_dimension_unit', 'cm'),
            'pages' => $pages,
            'counts' => KREPM_Products::tab_counts(),
            'checks' => $checks,
        ];
    }

    /**
     * One page of products, with their variations. See krepm_get_products() for the filters.
     *
     * @param array<string,mixed> $args
     * @return array{products: array<int,array<string,mixed>>, total: int, pages: int, page: int}
     */
    public static function products(array $args)
    {
        $clean = KREPM_Text::product_filters($args, KREPM_Products::LISTED_STATUSES, array_keys(wc_get_product_types()));
        foreach ($clean['problems'] as $problem) {
            _doing_it_wrong('krepm_get_products', esc_html($problem), '1.1.0');
        }
        $f = $clean['filters'];
        $nothing = ['products' => [], 'total' => 0, 'pages' => 0, 'page' => $f['page']];
        $query = $clean['none'] ? null : self::products_query($f);
        if (null === $query) {
            return $nothing;
        }
        add_filter('posts_clauses', [__CLASS__, 'lookup_clauses'], 10, 2);
        try {
            $result = wc_get_products($query);
        } finally {
            remove_filter('posts_clauses', [__CLASS__, 'lookup_clauses'], 10);
        }
        $products = [];
        foreach (is_object($result) ? (array) $result->products : [] as $product) {
            if ($product instanceof WC_Product) {
                $products[] = self::product($product);
            }
        }
        return [
            'products' => $products,
            'total' => is_object($result) ? (int) $result->total : 0,
            'pages' => is_object($result) ? (int) $result->max_num_pages : 0,
            'page' => $f['page'],
        ];
    }

    /**
     * Clean filters (KREPM_Text::product_filters()) → wc_get_products() arguments.
     *
     * @param array<string,mixed> $f
     * @return array<string,mixed>|null Null when no product can match (an unknown category…).
     */
    private static function products_query(array $f)
    {
        $query = [
            'status' => $f['status'],
            'type' => $f['type'],
            'limit' => $f['per_page'],
            'page' => $f['page'],
            'paginate' => true,
        ];
        // Categories, tags and attributes: any of the given values; categories include their
        // subcategories. Several of these filters together must all match.
        $tax = [];
        $terms = [];
        foreach (['category' => 'product_cat', 'tag' => 'product_tag'] as $key => $taxonomy) {
            if (null !== $f[$key]) {
                $terms[$taxonomy] = $f[$key];
            }
        }
        foreach (null !== $f['attributes'] ? $f['attributes'] : [] as $taxonomy => $values) {
            if (!taxonomy_exists($taxonomy)) {
                return null;
            }
            $terms[$taxonomy] = $values;
        }
        foreach ($terms as $taxonomy => $values) {
            $ids = self::term_ids($taxonomy, $values);
            if (!$ids) {
                return null;
            }
            $tax[] = ['taxonomy' => $taxonomy, 'field' => 'term_id', 'terms' => $ids, 'include_children' => 'product_cat' === $taxonomy];
        }
        // Featured and visibility read WooCommerce's product_visibility terms directly: its own
        // 'featured' filter also leaves out products hidden from the shop.
        if (null !== $f['featured']) {
            $tax[] = ['taxonomy' => 'product_visibility', 'field' => 'slug', 'terms' => ['featured'], 'operator' => $f['featured'] ? 'IN' : 'NOT IN'];
        }
        if (null !== $f['visibility']) {
            $groups = array_map([__CLASS__, 'visibility_query'], $f['visibility']);
            $tax[] = 1 === count($groups) ? $groups[0] : array_merge(['relation' => 'OR'], $groups);
        }
        if ($tax) {
            $query['tax_query'] = $tax; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
        }
        if (null !== $f['stock']) {
            $query['stock_status'] = $f['stock'];
        }
        if ('' !== $f['search']) {
            $query['s'] = $f['search'];
        }
        if ('' !== $f['sku']) {
            $query['sku'] = $f['sku'];
        }
        if (null !== $f['ids']) {
            $query['include'] = $f['ids'];
        } elseif ($f['exclude']) {
            $query['exclude'] = $f['exclude'];
        }
        if (null !== $f['modified_after']) {
            $query['date_modified'] = '>' . $f['modified_after'];
        }
        // On sale, price and the price and popularity sorts use WooCommerce's product lookup
        // table (lookup_clauses()), which has them for every product, unpublished ones too.
        $lookup = [];
        foreach (['on_sale', 'min_price', 'max_price'] as $key) {
            if (null !== $f[$key]) {
                $lookup[$key] = $f[$key];
            }
        }
        if (in_array($f['orderby'], ['price', 'popularity'], true)) {
            $lookup['sort'] = $f['orderby'];
            $lookup['order'] = $f['order'];
        } else {
            $columns = ['id' => 'ID', 'date' => 'date', 'modified' => 'modified', 'name' => 'title', 'menu_order' => 'menu_order'];
            $query['orderby'] = 'id' === $f['orderby'] ? ['ID' => $f['order']] : [$columns[$f['orderby']] => $f['order'], 'ID' => $f['order']];
        }
        if ($lookup) {
            $query['krepm_lookup'] = $lookup;
        }
        return $query;
    }

    /**
     * Term IDs and slugs → the IDs of those that exist in the taxonomy.
     *
     * @param string $taxonomy
     * @param array{ids: int[], slugs: string[]} $values
     * @return int[]
     */
    private static function term_ids($taxonomy, array $values)
    {
        $ids = [];
        foreach ($values['ids'] as $id) {
            $term = get_term($id, $taxonomy);
            if ($term instanceof WP_Term) {
                $ids[] = (int) $term->term_id;
            }
        }
        foreach ($values['slugs'] as $slug) {
            $term = get_term_by('slug', $slug, $taxonomy);
            if ($term instanceof WP_Term) {
                $ids[] = (int) $term->term_id;
            }
        }
        return array_values(array_unique($ids));
    }

    /**
     * One catalog visibility, as the product's setting is stored (exactly that setting).
     *
     * @param string $visibility visible, catalog (shop only), search (search only) or hidden.
     * @return array<string,mixed> A tax_query group.
     */
    private static function visibility_query($visibility)
    {
        $in = ['visible' => [], 'catalog' => ['exclude-from-search'], 'search' => ['exclude-from-catalog'], 'hidden' => ['exclude-from-catalog', 'exclude-from-search']];
        $out = array_values(array_diff(['exclude-from-catalog', 'exclude-from-search'], $in[$visibility]));
        $group = ['relation' => 'AND'];
        if ($in[$visibility]) {
            $group[] = ['taxonomy' => 'product_visibility', 'field' => 'slug', 'terms' => $in[$visibility], 'operator' => 'AND'];
        }
        if ($out) {
            $group[] = ['taxonomy' => 'product_visibility', 'field' => 'slug', 'terms' => $out, 'operator' => 'NOT IN'];
        }
        return $group;
    }

    /**
     * posts_clauses, only for queries from products() with 'krepm_lookup': joins WooCommerce's
     * product lookup table for on sale, price range and the price and popularity sorts. A
     * variable product's price is the range of its variations' prices, and it matches a price
     * filter when that range overlaps it. Products without a price come last in a price sort.
     *
     * @param array<string,string> $clauses
     * @param WP_Query $query
     * @return array<string,string>
     */
    public static function lookup_clauses($clauses, $query)
    {
        $lookup = $query instanceof WP_Query ? $query->get('krepm_lookup') : null;
        if (!is_array($lookup) || !$lookup) {
            return $clauses;
        }
        global $wpdb;
        $clauses['join'] .= " LEFT JOIN {$wpdb->prefix}wc_product_meta_lookup krepm_lookup ON {$wpdb->posts}.ID = krepm_lookup.product_id";
        if (isset($lookup['on_sale'])) {
            $clauses['where'] .= $lookup['on_sale'] ? ' AND krepm_lookup.onsale = 1' : ' AND (krepm_lookup.onsale IS NULL OR krepm_lookup.onsale = 0)';
        }
        if (isset($lookup['min_price'])) {
            $clauses['where'] .= $wpdb->prepare(' AND krepm_lookup.max_price >= %f', (float) $lookup['min_price']);
        }
        if (isset($lookup['max_price'])) {
            $clauses['where'] .= $wpdb->prepare(' AND krepm_lookup.min_price <= %f', (float) $lookup['max_price']);
        }
        if (isset($lookup['sort'])) {
            $desc = isset($lookup['order']) && 'DESC' === $lookup['order'];
            $dir = $desc ? 'DESC' : 'ASC';
            if ('price' === $lookup['sort']) {
                $column = $desc ? 'krepm_lookup.max_price' : 'krepm_lookup.min_price';
                $clauses['orderby'] = "{$column} IS NULL ASC, {$column} {$dir}, {$wpdb->posts}.ID {$dir}";
            } else {
                $clauses['orderby'] = "krepm_lookup.total_sales IS NULL ASC, krepm_lookup.total_sales {$dir}, {$wpdb->posts}.ID {$dir}";
            }
        }
        return $clauses;
    }

    /**
     * @param WC_Product $product
     * @return array<string,mixed>
     */
    public static function product($product)
    {
        $out = [
            'id' => (int) $product->get_id(),
            'type' => (string) $product->get_type(),
            'status' => (string) $product->get_status(),
            'name' => (string) $product->get_name('edit'),
            'slug' => (string) $product->get_slug('edit'),
            'permalink' => (string) get_permalink($product->get_id()),
            'sku' => (string) $product->get_sku('edit'),
            'description' => (string) $product->get_description('edit'),
            'short_description' => (string) $product->get_short_description('edit'),
            'regular_price' => (string) $product->get_regular_price('edit'),
            'sale_price' => (string) $product->get_sale_price('edit'),
            'price' => (string) $product->get_price('edit'),
            'sale_from' => KREPM_Products::date_text($product->get_date_on_sale_from('edit')),
            'sale_to' => KREPM_Products::date_text($product->get_date_on_sale_to('edit')),
            'featured' => (bool) $product->get_featured('edit'),
            'visibility' => (string) $product->get_catalog_visibility('edit'),
            'password_protected' => '' !== (string) $product->get_post_password('edit'),
            'stock' => self::stock($product),
            'image' => self::image((int) $product->get_image_id('edit')),
            'gallery' => array_values(array_filter(array_map([__CLASS__, 'image'], array_map('intval', $product->get_gallery_image_ids('edit'))))),
            'category_ids' => array_map('intval', $product->get_category_ids('edit')),
            'tag_ids' => array_map('intval', $product->get_tag_ids('edit')),
            'categories' => self::product_terms($product->get_category_ids('edit'), 'product_cat'),
            'tags' => self::product_terms($product->get_tag_ids('edit'), 'product_tag'),
            'attributes' => self::attributes($product),
            'upsell_ids' => array_map('intval', $product->get_upsell_ids('edit')),
            'cross_sell_ids' => array_map('intval', $product->get_cross_sell_ids('edit')),
            'modified' => $product->get_date_modified() ? (int) $product->get_date_modified()->getTimestamp() : 0,
            'meta' => self::meta($product),
        ];
        if ($product->is_type('external')) {
            $out['external_url'] = (string) $product->get_product_url('edit');
            $out['button_text'] = (string) $product->get_button_text('edit');
        }
        if ($product->is_type('variable')) {
            $out['variations'] = [];
            foreach ($product->get_children() as $child_id) {
                $variation = wc_get_product($child_id);
                if ($variation instanceof WC_Product_Variation) {
                    $out['variations'][] = self::variation($variation);
                }
            }
        }
        if ($product->is_type('grouped')) {
            $out['children'] = array_map('intval', $product->get_children('edit'));
        }
        return $out;
    }

    /**
     * @param int[] $ids
     * @param string $taxonomy
     * @return array<int,array{id: int, name: string, slug: string}>
     */
    private static function product_terms(array $ids, $taxonomy)
    {
        $out = [];
        foreach ($ids as $id) {
            $term = get_term((int) $id, $taxonomy);
            if ($term instanceof WP_Term) {
                $out[] = ['id' => (int) $term->term_id, 'name' => (string) $term->name, 'slug' => (string) $term->slug];
            }
        }
        return $out;
    }

    /**
     * @param WC_Product_Variation $variation
     * @return array<string,mixed>
     */
    public static function variation($variation)
    {
        $attributes = [];
        foreach ($variation->get_attributes('edit') as $key => $value) {
            $taxonomy = taxonomy_exists($key) ? $key : '';
            $label = $taxonomy ? $taxonomy : self::custom_attribute_name($variation->get_parent_id(), $key);
            $name = (string) $value;
            if ($taxonomy && '' !== $name) {
                $term = get_term_by('slug', $name, $taxonomy);
                $name = $term ? $term->name : $name;
            }
            $attributes[$label] = $name;
        }
        return [
            'id' => (int) $variation->get_id(),
            'attributes' => $attributes,
            'sku' => (string) $variation->get_sku('edit'),
            'description' => (string) $variation->get_description('edit'),
            'regular_price' => (string) $variation->get_regular_price('edit'),
            'sale_price' => (string) $variation->get_sale_price('edit'),
            'price' => (string) $variation->get_price('edit'),
            'sale_from' => KREPM_Products::date_text($variation->get_date_on_sale_from('edit')),
            'sale_to' => KREPM_Products::date_text($variation->get_date_on_sale_to('edit')),
            'stock' => self::stock($variation),
            'image' => self::image((int) $variation->get_image_id('edit')),
            'enabled' => 'private' !== $variation->get_status('edit'),
        ];
    }

    /**
     * A custom attribute's name as the product shows it ("Size"), from its stored key ("size").
     *
     * @param int $parent_id
     * @param string $key
     * @return string
     */
    private static function custom_attribute_name($parent_id, $key)
    {
        static $names = [];
        if (!isset($names[$parent_id])) {
            $names[$parent_id] = [];
            $parent = wc_get_product($parent_id);
            if ($parent instanceof WC_Product) {
                foreach ($parent->get_attributes() as $attribute) {
                    if ($attribute instanceof WC_Product_Attribute && !$attribute->is_taxonomy()) {
                        $names[$parent_id][sanitize_title($attribute->get_name())] = $attribute->get_name();
                    }
                }
            }
        }
        return isset($names[$parent_id][$key]) ? $names[$parent_id][$key] : (string) $key;
    }

    /**
     * @param WC_Product $product
     * @return array{manage: bool, quantity: int|null, status: string, backorders: string}
     */
    private static function stock($product)
    {
        $manage = (bool) $product->get_manage_stock('edit');
        $quantity = $product->get_stock_quantity('edit');
        return [
            'manage' => $manage,
            'quantity' => null === $quantity ? null : (int) $quantity,
            'status' => (string) $product->get_stock_status('edit'),
            'backorders' => (string) $product->get_backorders('edit'),
        ];
    }

    /**
     * @param int $id
     * @return array{id: int, url: string, thumb: string, alt: string}|null
     */
    public static function image($id)
    {
        if (!KREPM_Products::is_image($id)) {
            return null;
        }
        $full = wp_get_attachment_image_url($id, 'full');
        $thumb = wp_get_attachment_image_url($id, 'woocommerce_thumbnail');
        return [
            'id' => (int) $id,
            'url' => (string) $full,
            'thumb' => (string) ($thumb ? $thumb : $full),
            'alt' => (string) get_post_meta($id, '_wp_attachment_image_alt', true),
        ];
    }

    /**
     * @param WC_Product $product
     * @return array<int,array{name: string, taxonomy: string, options: string[], visible: bool, variation: bool}>
     */
    private static function attributes($product)
    {
        $out = [];
        foreach ($product->get_attributes('edit') as $attribute) {
            if (!$attribute instanceof WC_Product_Attribute) {
                continue;
            }
            $options = [];
            if ($attribute->is_taxonomy()) {
                foreach ($attribute->get_terms() ?: [] as $term) {
                    $options[] = (string) $term->name;
                }
            } else {
                $options = array_map('strval', $attribute->get_options());
            }
            $out[] = [
                'name' => $attribute->is_taxonomy() ? wc_attribute_label($attribute->get_name()) : (string) $attribute->get_name(),
                'taxonomy' => $attribute->is_taxonomy() ? (string) $attribute->get_name() : '',
                'options' => $options,
                'visible' => (bool) $attribute->get_visible(),
                'variation' => (bool) $attribute->get_variation(),
            ];
        }
        return $out;
    }

    /**
     * @param WC_Product $product
     * @return array<string,string|int|float|bool>
     */
    private static function meta($product)
    {
        $pairs = [];
        foreach ($product->get_meta_data() as $meta) {
            $data = $meta->get_data();
            $pairs[] = [isset($data['key']) ? $data['key'] : '', isset($data['value']) ? $data['value'] : null];
        }
        return KREPM_Text::public_meta($pairs);
    }

    /**
     * Product categories or tags.
     *
     * @param string $which 'category' or 'tag'.
     * @return array<int,array{id: int, name: string, slug: string, parent: int, count: int, description: string}>
     */
    public static function terms($which)
    {
        $terms = get_terms(['taxonomy' => self::taxonomy($which), 'hide_empty' => false]);
        $out = [];
        foreach (is_array($terms) ? $terms : [] as $term) {
            $out[] = self::term($term);
        }
        return $out;
    }

    /**
     * @param WP_Term $term
     * @return array{id: int, name: string, slug: string, parent: int, count: int, description: string}
     */
    private static function term($term)
    {
        return [
            'id' => (int) $term->term_id,
            'name' => (string) $term->name,
            'slug' => (string) $term->slug,
            'parent' => (int) $term->parent,
            'count' => (int) $term->count,
            'description' => (string) $term->description,
        ];
    }

    /**
     * The store's global attributes (Products › Attributes) and their values.
     *
     * @return array<int,array{id: int, name: string, taxonomy: string, values: string[]}>
     */
    public static function global_attributes()
    {
        $out = [];
        foreach (wc_get_attribute_taxonomies() as $tax) {
            $taxonomy = wc_attribute_taxonomy_name($tax->attribute_name);
            $terms = get_terms(['taxonomy' => $taxonomy, 'hide_empty' => false, 'fields' => 'names']);
            $out[] = [
                'id' => (int) $tax->attribute_id,
                'name' => (string) $tax->attribute_label,
                'taxonomy' => $taxonomy,
                'values' => is_array($terms) ? array_map('strval', $terms) : [],
            ];
        }
        return $out;
    }

    /**
     * A page of orders, newest first, for a list: no addresses, emails or phone numbers.
     *
     * @param array<string,mixed> $args page, tab (KREPM_Orders::TABS), search.
     * @return array{orders: array<int,array<string,mixed>>, total: int, pages: int, page: int}
     */
    public static function orders(array $args)
    {
        $page = isset($args['page']) ? max(1, (int) $args['page']) : 1;
        $tab = isset($args['tab']) && in_array($args['tab'], KREPM_Orders::TABS, true) ? $args['tab'] : 'all';
        $search = isset($args['search']) ? (string) $args['search'] : '';
        $result = KREPM_Orders::query($search, $page, $tab);
        $statuses = KREPM_Orders::statuses();
        $orders = [];
        foreach ($result['orders'] as $order) {
            $items = [];
            foreach ($order->get_items() as $item) {
                $items[] = [
                    'name' => (string) $item->get_name(),
                    'quantity' => (int) $item->get_quantity(),
                    'product_id' => (int) $item->get_product_id(),
                ];
            }
            $status = (string) $order->get_status();
            $orders[] = [
                'id' => (int) $order->get_id(),
                'number' => (string) $order->get_order_number(),
                'status' => $status,
                'status_name' => isset($statuses[$status]) ? $statuses[$status] : $status,
                'created' => KREPM_Orders::timestamp($order),
                'total' => (string) $order->get_total(),
                'currency' => (string) $order->get_currency(),
                'customer' => trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name()),
                'items' => $items,
            ];
        }
        return ['orders' => $orders, 'total' => $result['total'], 'pages' => $result['pages'], 'page' => $page];
    }

    /**
     * Order counts and sales, with no customer details.
     *
     * @return array{counts: array<string,int>, to_send: int, sales: array<string,array{count: int, total: float, capped: bool}>, currency: string}
     */
    public static function orders_summary()
    {
        $now = time();
        $today = (new DateTime('today', wp_timezone()))->getTimestamp();
        return [
            'counts' => KREPM_Orders::tab_counts(),
            'to_send' => KREPM_Orders::to_send_count(),
            'sales' => KREPM_Orders::sales([
                'today' => $today,
                'last_7_days' => $now - 7 * DAY_IN_SECONDS,
                'last_30_days' => $now - 30 * DAY_IN_SECONDS,
            ]),
            'currency' => get_woocommerce_currency(),
        ];
    }

    // ---- Saving ---------------------------------------------------------------------------------

    /**
     * Add or change a product from a plain array. Keys left out are left as they are.
     *
     * @param int|null $id Null (or 0) to add one.
     * @param array<string,mixed> $data See krepm_save_product().
     * @param string|null $status publish|draft|pending|private, or null to keep it (new: draft).
     * @param string $source
     * @return array<string,mixed>|WP_Error The product as product() gives it.
     */
    public static function save_product($id, array $data, $status, $source)
    {
        $product = null;
        if ($id) {
            $product = KREPM_Products::get((int) $id);
            if (!$product) {
                /* translators: %d: a product ID */
                return new WP_Error('not_found', sprintf(__('There is no product #%d (it may have been deleted).', 'kreebi-product-manager-for-woocommerce'), (int) $id));
            }
        }
        $clean = self::product_data($data, $product);
        if (is_wp_error($clean)) {
            return $clean;
        }
        if (null === $product && null === $status) {
            $status = 'draft';
        }
        $saved = KREPM_Products::save($product, $clean, $status, $source);
        if (is_wp_error($saved)) {
            return $saved;
        }
        return self::product(wc_get_product($saved->get_id()));
    }

    /**
     * Plain input → what KREPM_Products::save() takes: the main fields filled from the product when
     * missing (save() always sets them), prices and stock parsed, attributes resolved (new values
     * of global attributes are created).
     *
     * @param array<string,mixed> $data
     * @param WC_Product|null $product
     * @return array<string,mixed>|WP_Error
     */
    private static function product_data(array $data, $product)
    {
        $out = [];
        $out['name'] = array_key_exists('name', $data) ? sanitize_text_field((string) $data['name']) : ($product ? $product->get_name('edit') : '');
        $out['description'] = array_key_exists('description', $data) ? self::html((string) $data['description']) : ($product ? $product->get_description('edit') : '');
        foreach (['regular_price', 'sale_price'] as $key) {
            if (array_key_exists($key, $data)) {
                $price = KREPM_Text::parse_price($data[$key], '.', '');
                if (null === $price) {
                    return self::invalid($key, __('Prices must be numbers, like 19.99.', 'kreebi-product-manager-for-woocommerce'));
                }
                $out[$key] = $price;
            } else {
                $out[$key] = $product ? (string) ('regular_price' === $key ? $product->get_regular_price('edit') : $product->get_sale_price('edit')) : '';
            }
        }
        $out['image_id'] = array_key_exists('image_id', $data) ? (int) $data['image_id'] : ($product ? (int) $product->get_image_id('edit') : 0);
        $out['gallery_ids'] = array_key_exists('gallery_ids', $data) ? KREPM_Text::image_ids($data['gallery_ids']) : ($product ? array_map('intval', $product->get_gallery_image_ids('edit')) : []);

        if (array_key_exists('type', $data)) {
            $out['type'] = (string) $data['type'];
        }
        if (array_key_exists('short_description', $data)) {
            $out['short_description'] = self::html((string) $data['short_description']);
        }
        foreach (['sku', 'slug', 'external_url', 'button_text', 'sale_from', 'sale_to'] as $key) {
            if (array_key_exists($key, $data)) {
                $out[$key] = sanitize_text_field((string) $data[$key]);
            }
        }
        if (array_key_exists('featured', $data)) {
            $out['featured'] = (bool) $data['featured'];
        }
        foreach (['category_ids', 'tag_ids', 'upsell_ids', 'cross_sell_ids'] as $key) {
            if (array_key_exists($key, $data)) {
                $out[$key] = array_values(array_filter(array_map('intval', (array) $data[$key])));
            }
        }
        foreach (['category_ids' => 'product_cat', 'tag_ids' => 'product_tag'] as $key => $taxonomy) {
            foreach (isset($out[$key]) ? $out[$key] : [] as $term_id) {
                if (!term_exists((int) $term_id, $taxonomy)) {
                    /* translators: %d: a category or tag ID */
                    return self::invalid($key, sprintf(__('There is no category or tag #%d (it may have been deleted).', 'kreebi-product-manager-for-woocommerce'), $term_id));
                }
            }
        }
        if (array_key_exists('stock', $data)) {
            $stock = self::stock_data((array) $data['stock']);
            if (is_wp_error($stock)) {
                return $stock;
            }
            $out['stock'] = $stock;
        }
        if (array_key_exists('attributes', $data)) {
            $rows = self::attribute_rows((array) $data['attributes']);
            if (is_wp_error($rows)) {
                return $rows;
            }
            $out['attributes'] = $rows;
        }
        if (array_key_exists('meta', $data) && is_array($data['meta'])) {
            $out['meta'] = $data['meta'];
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $stock manage, quantity, status, backorders
     * @return array<string,mixed>|WP_Error
     */
    private static function stock_data(array $stock)
    {
        $manage = !empty($stock['manage']);
        $quantity = KREPM_Text::parse_stock(isset($stock['quantity']) ? $stock['quantity'] : '');
        if ($manage && null === $quantity) {
            return self::invalid('stock', __('The stock must be a whole number, like 12.', 'kreebi-product-manager-for-woocommerce'));
        }
        return [
            'manage' => $manage,
            'quantity' => (string) $quantity,
            'status' => isset($stock['status']) ? sanitize_key((string) $stock['status']) : 'instock',
            'backorders' => isset($stock['backorders']) ? sanitize_key((string) $stock['backorders']) : 'no',
        ];
    }

    /**
     * Attributes as named options → the rows KREPM_Products::save() takes. A row with a
     * 'taxonomy' (pa_color) is a global attribute: its options are value names, found or created.
     *
     * @param array<int,mixed> $given [{name, taxonomy?, options: string[], visible?, variation?}]
     * @return array<int,array<string,mixed>>|WP_Error
     */
    private static function attribute_rows(array $given)
    {
        $rows = [];
        foreach ($given as $row) {
            if (!is_array($row)) {
                continue;
            }
            $options = array_values(array_filter(array_map(function ($o) {
                return is_scalar($o) ? trim(sanitize_text_field((string) $o)) : '';
            }, isset($row['options']) ? (array) $row['options'] : [])));
            $visible = !array_key_exists('visible', $row) || !empty($row['visible']);
            $variation = !empty($row['variation']);
            $taxonomy = isset($row['taxonomy']) ? sanitize_title((string) $row['taxonomy']) : '';
            if ('' !== $taxonomy) {
                $attribute_id = wc_attribute_taxonomy_id_by_name($taxonomy);
                if (!$attribute_id || !taxonomy_exists($taxonomy)) {
                    /* translators: %s: an attribute, like pa_color */
                    return self::invalid('attributes', sprintf(__('The store has no attribute “%s”.', 'kreebi-product-manager-for-woocommerce'), $taxonomy));
                }
                $ids = [];
                foreach ($options as $name) {
                    $term = get_term_by('name', $name, $taxonomy);
                    if (!$term) {
                        $term = get_term_by('slug', sanitize_title($name), $taxonomy);
                    }
                    if (!$term) {
                        $made = wp_insert_term($name, $taxonomy);
                        if (is_wp_error($made)) {
                            return self::invalid('attributes', $made->get_error_message());
                        }
                        $ids[] = (int) $made['term_id'];
                    } else {
                        $ids[] = (int) $term->term_id;
                    }
                }
                $rows[] = ['taxonomy' => $taxonomy, 'id' => $attribute_id, 'options' => $ids, 'visible' => $visible, 'variation' => $variation];
                continue;
            }
            $name = isset($row['name']) ? trim(sanitize_text_field((string) $row['name'])) : '';
            if ('' === $name) {
                return self::invalid('attributes', __('Give each attribute a name, like “Material”.', 'kreebi-product-manager-for-woocommerce'));
            }
            $rows[] = ['name' => $name, 'options' => $options, 'visible' => $visible, 'variation' => $variation];
        }
        return $rows;
    }

    /**
     * @param int $product_id
     * @param int|null $variation_id Null (or 0) to add one.
     * @param array<string,mixed> $data See krepm_save_variation().
     * @param string $source
     * @return array<string,mixed>|WP_Error The variation as variation() gives it.
     */
    public static function save_variation($product_id, $variation_id, array $data, $source)
    {
        $parent = KREPM_Products::get((int) $product_id);
        if (!$parent) {
            /* translators: %d: a product ID */
            return new WP_Error('not_found', sprintf(__('There is no product #%d (it may have been deleted).', 'kreebi-product-manager-for-woocommerce'), (int) $product_id));
        }
        $variation = null;
        if ($variation_id) {
            $variation = wc_get_product((int) $variation_id);
            if (!$variation instanceof WC_Product_Variation) {
                /* translators: %d: a variation ID */
                return new WP_Error('not_found', sprintf(__('There is no variation #%d (it may have been deleted).', 'kreebi-product-manager-for-woocommerce'), (int) $variation_id));
            }
        }
        $clean = [];
        foreach (['regular_price', 'sale_price'] as $key) {
            if (array_key_exists($key, $data)) {
                $price = KREPM_Text::parse_price($data[$key], '.', '');
                if (null === $price) {
                    return self::invalid($key, __('Prices must be numbers, like 19.99.', 'kreebi-product-manager-for-woocommerce'));
                }
                $clean[$key] = $price;
            }
        }
        foreach (['sku', 'sale_from', 'sale_to'] as $key) {
            if (array_key_exists($key, $data)) {
                $clean[$key] = sanitize_text_field((string) $data[$key]);
            }
        }
        if (array_key_exists('description', $data)) {
            $clean['description'] = self::html((string) $data['description']);
        }
        if (array_key_exists('attributes', $data)) {
            $clean['attributes'] = (array) $data['attributes'];
        }
        if (array_key_exists('image_id', $data)) {
            $clean['image_id'] = (int) $data['image_id'];
        }
        if (array_key_exists('enabled', $data)) {
            $clean['enabled'] = (bool) $data['enabled'];
        }
        if (array_key_exists('stock', $data)) {
            $stock = self::stock_data((array) $data['stock']);
            if (is_wp_error($stock)) {
                return $stock;
            }
            $clean['stock'] = $stock;
        }
        $saved = KREPM_Products::save_variation($parent, $variation, $clean, $source);
        if (is_wp_error($saved)) {
            return $saved;
        }
        return self::variation(wc_get_product($saved->get_id()));
    }

    /**
     * @param string $which 'category' or 'tag'.
     * @param int|null $id Null (or 0) to add one.
     * @param array<string,mixed> $data name, slug, parent (categories), description.
     * @return array<string,mixed>|WP_Error
     */
    public static function save_term($which, $id, array $data)
    {
        $taxonomy = self::taxonomy($which);
        $args = [];
        if (array_key_exists('slug', $data)) {
            $args['slug'] = sanitize_title((string) $data['slug']);
        }
        if (array_key_exists('description', $data)) {
            $args['description'] = wp_kses_post((string) $data['description']);
        }
        if ('product_cat' === $taxonomy && array_key_exists('parent', $data)) {
            $parent = (int) $data['parent'];
            if ($parent && !term_exists($parent, $taxonomy)) {
                /* translators: %d: a category ID */
                return self::invalid('parent', sprintf(__('There is no category #%d (it may have been deleted).', 'kreebi-product-manager-for-woocommerce'), $parent));
            }
            $args['parent'] = $parent;
        }
        if ($id) {
            if (!term_exists((int) $id, $taxonomy)) {
                /* translators: %d: a category or tag ID */
                return new WP_Error('not_found', sprintf(__('There is no category or tag #%d (it may have been deleted).', 'kreebi-product-manager-for-woocommerce'), (int) $id));
            }
            if (array_key_exists('name', $data)) {
                $args['name'] = sanitize_text_field((string) $data['name']);
            }
            $result = wp_update_term((int) $id, $taxonomy, $args);
        } else {
            $name = isset($data['name']) ? trim(sanitize_text_field((string) $data['name'])) : '';
            if ('' === $name) {
                return self::invalid('name', __('Give it a name.', 'kreebi-product-manager-for-woocommerce'));
            }
            $result = wp_insert_term($name, $taxonomy, $args);
        }
        if (is_wp_error($result)) {
            return $result;
        }
        $term = get_term((int) $result['term_id'], $taxonomy);
        return $term instanceof WP_Term ? self::term($term) : new WP_Error('save_failed', __('It could not be saved. Please try again.', 'kreebi-product-manager-for-woocommerce'));
    }

    /**
     * @param string $which
     * @return string
     */
    public static function taxonomy($which)
    {
        return 'tag' === $which ? 'product_tag' : 'product_cat';
    }

    /**
     * Descriptions: as this plugin's screens and WordPress do, users with unfiltered_html keep any
     * markup; everyone else gets it cleaned.
     *
     * @param string $html
     * @return string
     */
    private static function html($html)
    {
        return current_user_can('unfiltered_html') ? $html : wp_kses_post($html);
    }

    /**
     * @param string $field
     * @param string $message
     * @return WP_Error With the field as its data, so callers can say which field it was.
     */
    private static function invalid($field, $message)
    {
        return new WP_Error('invalid_' . $field, $message, ['field' => $field]);
    }
}
