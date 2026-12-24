<?php
/**
 * Products: list, read, save and trash. Everything goes through WooCommerce's own product
 * functions (wc_get_products(), WC_Product setters and save()), so WooCommerce keeps its prices,
 * lookup tables and caches in step. This class checks no permissions: callers do.
 */

if (!defined('ABSPATH')) {
    exit;
}

class KREPM_Products
{
    const PER_PAGE = 20;

    /** Statuses listed (everything but trash and auto-drafts). */
    const LISTED_STATUSES = ['publish', 'draft', 'pending', 'private', 'future'];

    /** The list's tabs: all, published, drafts (incl. pending review), out of stock. */
    const TABS = ['all', 'publish', 'draft', 'outofstock'];

    /**
     * wc_get_products() filters for one tab.
     *
     * @param string $tab One of TABS.
     * @return array<string,mixed>
     */
    private static function tab_args($tab)
    {
        if ('publish' === $tab) {
            return ['status' => ['publish']];
        }
        if ('draft' === $tab) {
            return ['status' => ['draft', 'pending']];
        }
        if ('outofstock' === $tab) {
            return ['status' => self::LISTED_STATUSES, 'stock_status' => 'outofstock'];
        }
        return ['status' => self::LISTED_STATUSES];
    }

    /**
     * One page of products, newest first.
     *
     * @param string $search Words in the name or description; '' for all.
     * @param int $page 1-based.
     * @param string $tab One of TABS.
     * @return array{products: WC_Product[], total: int, pages: int}
     */
    public static function query($search = '', $page = 1, $tab = 'all')
    {
        $args = array_merge(self::tab_args($tab), [
            'limit' => self::PER_PAGE,
            'page' => max(1, (int) $page),
            'orderby' => 'date',
            'order' => 'DESC',
            'paginate' => true,
        ]);
        if ('' !== $search) {
            $args['s'] = $search;
        }
        $result = wc_get_products($args);
        return [
            'products' => is_object($result) ? (array) $result->products : [],
            'total' => is_object($result) ? (int) $result->total : 0,
            'pages' => is_object($result) ? (int) $result->max_num_pages : 0,
        ];
    }

    /**
     * How many products each tab holds (ignoring any search).
     *
     * @return array<string,int>
     */
    public static function tab_counts()
    {
        $posts = wp_count_posts('product');
        $n = function ($status) use ($posts) {
            return isset($posts->$status) ? (int) $posts->$status : 0;
        };
        $out = wc_get_products(array_merge(self::tab_args('outofstock'), ['limit' => 1, 'paginate' => true, 'return' => 'ids']));
        return [
            'all' => $n('publish') + $n('draft') + $n('pending') + $n('private') + $n('future'),
            'publish' => $n('publish'),
            'draft' => $n('draft') + $n('pending'),
            'outofstock' => is_object($out) ? (int) $out->total : 0,
        ];
    }

    /**
     * @param int $id
     * @return WC_Product|null Null when it isn't a product (variations included), or it's in the trash.
     */
    public static function get($id)
    {
        $product = $id > 0 ? wc_get_product($id) : null;
        if (!$product instanceof WC_Product || 'trash' === $product->get_status() || $product->is_type('variation')) {
            return null;
        }
        return $product;
    }

    /**
     * Only simple and external products have one price; variable and grouped products have theirs
     * on each variation or child, edited in WooCommerce.
     *
     * @param WC_Product $product
     * @return bool
     */
    public static function has_own_price($product)
    {
        return $product->is_type('simple') || $product->is_type('external');
    }

    /** Product types a new product can be (the public API; this plugin's screens add simple ones). */
    const NEW_TYPES = ['simple', 'variable', 'external'];

    /**
     * Save a product: a new product when $product is null (simple, unless $data['type'] says
     * variable or external).
     *
     * @param WC_Product|null $product
     * @param array<string,mixed> $data name, description, regular_price, sale_price, image_id,
     *        gallery_ids; and, each optional (left unchanged when missing): short_description,
     *        category_ids, tag_ids, sku, stock (see apply_stock()), upsell_ids, cross_sell_ids,
     *        attributes (see build_attributes()), and for the public API: type (new products
     *        only), slug, featured, sale_from / sale_to ('Y-m-d' or ''), external_url,
     *        button_text, meta (key → value, see KREPM_Text::writable_meta()).
     *        Prices already parsed by KREPM_Text::parse_price(); descriptions already sanitized;
     *        term IDs already resolved.
     * @param string|null $status New status (publish|draft|pending|private), or null to keep it.
     * @param string $source Who saves it, passed to the krepm_product_saved action ('krepm' for
     *        this plugin's screens, e.g. 'kreebi' for the Kreebi builder).
     * @return WC_Product|WP_Error
     */
    public static function save($product, array $data, $status = null, $source = 'krepm')
    {
        $name = isset($data['name']) ? trim((string) $data['name']) : '';
        if ('' === $name) {
            return new WP_Error('name_required', __('Give the product a name.', 'kreebi-product-manager-for-woocommerce'));
        }
        if (null === $product) {
            $type = isset($data['type']) && in_array($data['type'], self::NEW_TYPES, true) ? $data['type'] : 'simple';
            if ('variable' === $type) {
                $product = new WC_Product_Variable();
            } elseif ('external' === $type) {
                $product = new WC_Product_External();
            } else {
                $product = new WC_Product_Simple();
            }
        }

        if (self::has_own_price($product)) {
            $regular = isset($data['regular_price']) ? (string) $data['regular_price'] : '';
            $sale = isset($data['sale_price']) ? (string) $data['sale_price'] : '';
            $message = self::price_message($regular, $sale);
            if ('' !== $message) {
                return new WP_Error(KREPM_Text::price_error($regular, $sale), $message);
            }
            $product->set_regular_price($regular);
            $product->set_sale_price($sale);
            $dates = self::apply_sale_dates($product, $data);
            if (is_wp_error($dates)) {
                return $dates;
            }
        }
        if (array_key_exists('slug', $data) && '' !== (string) $data['slug']) {
            $product->set_slug(sanitize_title((string) $data['slug']));
        }
        if (array_key_exists('featured', $data)) {
            $product->set_featured((bool) $data['featured']);
        }
        if ($product->is_type('external')) {
            if (array_key_exists('external_url', $data)) {
                $product->set_product_url(esc_url_raw((string) $data['external_url']));
            }
            if (array_key_exists('button_text', $data)) {
                $product->set_button_text(sanitize_text_field((string) $data['button_text']));
            }
        }

        $product->set_name($name);
        $product->set_description(isset($data['description']) ? (string) $data['description'] : '');

        $image_id = isset($data['image_id']) ? (int) $data['image_id'] : 0;
        $product->set_image_id(self::is_image($image_id) ? $image_id : '');
        $gallery = isset($data['gallery_ids']) ? array_values(array_filter((array) $data['gallery_ids'], [__CLASS__, 'is_image'])) : [];
        $product->set_gallery_image_ids($gallery);

        // Advanced fields: each is changed only when the caller gives it.
        if (array_key_exists('short_description', $data)) {
            $product->set_short_description((string) $data['short_description']);
        }
        if (array_key_exists('category_ids', $data)) {
            $product->set_category_ids(array_map('intval', (array) $data['category_ids']));
        }
        if (array_key_exists('tag_ids', $data)) {
            $product->set_tag_ids(array_map('intval', (array) $data['tag_ids']));
        }
        if (array_key_exists('sku', $data)) {
            try {
                $product->set_sku((string) $data['sku']);
            } catch (WC_Data_Exception $e) {
                // WooCommerce's own message, e.g. the SKU is already used by another product.
                return new WP_Error('sku_invalid', $e->getMessage());
            }
        }
        if (array_key_exists('stock', $data) && self::has_own_stock($product)) {
            self::apply_stock($product, (array) $data['stock']);
        }
        if (array_key_exists('upsell_ids', $data)) {
            $product->set_upsell_ids(self::linked_ids((array) $data['upsell_ids'], $product->get_id()));
        }
        if (array_key_exists('cross_sell_ids', $data) && self::has_cross_sells($product)) {
            $product->set_cross_sell_ids(self::linked_ids((array) $data['cross_sell_ids'], $product->get_id()));
        }
        // This plugin's screens send attributes only for simple and external products; the public
        // API also sends them for variable products, where "variation" marks the ones that make
        // the variations (sizes, colours).
        if (array_key_exists('attributes', $data) && (self::has_editable_attributes($product) || $product->is_type('variable'))) {
            $product->set_attributes(self::build_attributes((array) $data['attributes'], $product->is_type('variable')));
        }
        if (array_key_exists('meta', $data) && is_array($data['meta'])) {
            foreach (KREPM_Text::writable_meta($data['meta']) as $key => $value) {
                $product->update_meta_data($key, $value);
            }
        }

        if (null !== $status && in_array($status, ['publish', 'draft', 'pending', 'private'], true)) {
            $product->set_status($status);
        }

        $id = $product->save();
        if (!$id) {
            return new WP_Error('save_failed', __('The product could not be saved. Please try again.', 'kreebi-product-manager-for-woocommerce'));
        }
        /**
         * A product was added or changed through Kreebi Product Manager (its screens or its API).
         *
         * @param int $id
         * @param string $source 'krepm' for this plugin's screens, or the API caller's name.
         */
        do_action('krepm_product_saved', (int) $id, (string) $source);
        return $product;
    }

    /**
     * Sale dates (own-price products): 'Y-m-d' in the store's time zone, '' for none. Left as they
     * are when the keys are missing.
     *
     * @param WC_Product $product
     * @param array<string,mixed> $data
     * @return true|WP_Error
     */
    private static function apply_sale_dates($product, array $data)
    {
        if (!array_key_exists('sale_from', $data) && !array_key_exists('sale_to', $data)) {
            return true;
        }
        $from = array_key_exists('sale_from', $data) ? (string) $data['sale_from'] : self::date_text($product->get_date_on_sale_from('edit'));
        $to = array_key_exists('sale_to', $data) ? (string) $data['sale_to'] : self::date_text($product->get_date_on_sale_to('edit'));
        $error = KREPM_Text::sale_dates_error($from, $to);
        if ('sale_dates_invalid' === $error) {
            return new WP_Error($error, __('Enter sale dates as year-month-day, like 2026-12-24.', 'kreebi-product-manager-for-woocommerce'));
        }
        if ('sale_dates_order' === $error) {
            return new WP_Error($error, __('The sale must end after it starts.', 'kreebi-product-manager-for-woocommerce'));
        }
        // WooCommerce reads a date without a time in the store's time zone; the sale ends at the
        // end of its last day, as WooCommerce's own product screen saves it.
        $product->set_date_on_sale_from('' === $from ? '' : $from . ' 00:00:00');
        $product->set_date_on_sale_to('' === $to ? '' : $to . ' 23:59:59');
        return true;
    }

    /**
     * @param WC_DateTime|null $date
     * @return string 'Y-m-d' in the store's time zone, '' for none.
     */
    public static function date_text($date)
    {
        return $date instanceof WC_DateTime ? $date->date_i18n('Y-m-d') : '';
    }

    /**
     * Add or change one variation of a variable product.
     *
     * @param WC_Product $parent A variable product.
     * @param WC_Product_Variation|null $variation Null to add one.
     * @param array<string,mixed> $data attributes (attribute key → value, see
     *        variation_attributes()); each optional (unchanged when missing): regular_price,
     *        sale_price, sale_from, sale_to, sku, stock, image_id, description, enabled.
     * @param string $source As for save().
     * @return WC_Product_Variation|WP_Error
     */
    public static function save_variation($parent, $variation, array $data, $source = 'krepm')
    {
        if (!$parent instanceof WC_Product || !$parent->is_type('variable')) {
            return new WP_Error('not_variable', __('Only variable products have variations.', 'kreebi-product-manager-for-woocommerce'));
        }
        if (null === $variation) {
            $variation = new WC_Product_Variation();
            $variation->set_parent_id($parent->get_id());
        } elseif ((int) $variation->get_parent_id() !== (int) $parent->get_id()) {
            return new WP_Error('wrong_parent', __('This variation belongs to another product.', 'kreebi-product-manager-for-woocommerce'));
        }

        if (array_key_exists('attributes', $data)) {
            $attributes = self::variation_attributes($parent, (array) $data['attributes']);
            if (is_wp_error($attributes)) {
                return $attributes;
            }
            $variation->set_attributes($attributes);
        }
        if (array_key_exists('regular_price', $data) || array_key_exists('sale_price', $data)) {
            $regular = array_key_exists('regular_price', $data) ? (string) $data['regular_price'] : (string) $variation->get_regular_price('edit');
            $sale = array_key_exists('sale_price', $data) ? (string) $data['sale_price'] : (string) $variation->get_sale_price('edit');
            $message = self::price_message($regular, $sale);
            if ('' !== $message) {
                return new WP_Error(KREPM_Text::price_error($regular, $sale), $message);
            }
            $variation->set_regular_price($regular);
            $variation->set_sale_price($sale);
        }
        $dates = self::apply_sale_dates($variation, $data);
        if (is_wp_error($dates)) {
            return $dates;
        }
        if (array_key_exists('sku', $data)) {
            try {
                $variation->set_sku((string) $data['sku']);
            } catch (WC_Data_Exception $e) {
                return new WP_Error('sku_invalid', $e->getMessage());
            }
        }
        if (array_key_exists('stock', $data)) {
            self::apply_stock($variation, (array) $data['stock']);
        }
        if (array_key_exists('image_id', $data)) {
            $variation->set_image_id(self::is_image($data['image_id']) ? (int) $data['image_id'] : '');
        }
        if (array_key_exists('description', $data)) {
            $variation->set_description((string) $data['description']);
        }
        if (array_key_exists('enabled', $data)) {
            $variation->set_status($data['enabled'] ? 'publish' : 'private');
        }

        $id = $variation->save();
        if (!$id) {
            return new WP_Error('save_failed', __('The variation could not be saved. Please try again.', 'kreebi-product-manager-for-woocommerce'));
        }
        // Keeps the parent's price range and stock status in step with its variations.
        WC_Product_Variable::sync($parent->get_id());
        do_action('krepm_product_saved', (int) $parent->get_id(), (string) $source);
        return $variation;
    }

    /**
     * Delete one variation for good (variations have no trash in WooCommerce).
     *
     * @param WC_Product $parent
     * @param WC_Product_Variation $variation
     * @param string $source As for save().
     * @return bool
     */
    public static function delete_variation($parent, $variation, $source = 'krepm')
    {
        if ((int) $variation->get_parent_id() !== (int) $parent->get_id()) {
            return false;
        }
        $done = (bool) $variation->delete(true);
        if ($done) {
            WC_Product_Variable::sync($parent->get_id());
            do_action('krepm_product_saved', (int) $parent->get_id(), (string) $source);
        }
        return $done;
    }

    /**
     * A variation's attribute values, checked against its parent's variation attributes.
     * Keys: the attribute's taxonomy (pa_color) or its name (custom attributes, any case);
     * values: a value's name or slug, or '' for "any".
     *
     * @param WC_Product $parent
     * @param array<string,mixed> $given
     * @return array<string,string>|WP_Error attribute key (as WooCommerce stores it) → value
     */
    public static function variation_attributes($parent, array $given)
    {
        $out = [];
        $by_key = [];
        foreach ($given as $key => $value) {
            $by_key[strtolower((string) $key)] = (string) $value;
            $by_key[sanitize_title((string) $key)] = (string) $value;
        }
        foreach ($parent->get_attributes() as $attribute) {
            if (!$attribute instanceof WC_Product_Attribute || !$attribute->get_variation()) {
                continue;
            }
            $name = $attribute->get_name();
            $key = sanitize_title($name);
            $value = null;
            foreach ([strtolower($name), $key, strtolower(wc_attribute_label($name))] as $try) {
                if (isset($by_key[$try])) {
                    $value = $by_key[$try];
                    break;
                }
            }
            if (null === $value || '' === $value) {
                $out[$key] = '';
                continue;
            }
            if ($attribute->is_taxonomy()) {
                $match = '';
                foreach ($attribute->get_terms() as $term) {
                    if (0 === strcasecmp($term->name, $value) || $term->slug === sanitize_title($value)) {
                        $match = $term->slug;
                        break;
                    }
                }
                if ('' === $match) {
                    /* translators: 1: a value, like "Red", 2: an attribute, like "Colour" */
                    return new WP_Error('variation_value', sprintf(__('“%1$s” isn’t one of the product’s values for %2$s.', 'kreebi-product-manager-for-woocommerce'), $value, wc_attribute_label($name)));
                }
                $out[$key] = $match;
            } else {
                $match = '';
                foreach ($attribute->get_options() as $option) {
                    if (0 === strcasecmp((string) $option, $value)) {
                        $match = (string) $option;
                        break;
                    }
                }
                if ('' === $match) {
                    /* translators: 1: a value, like "Red", 2: an attribute, like "Colour" */
                    return new WP_Error('variation_value', sprintf(__('“%1$s” isn’t one of the product’s values for %2$s.', 'kreebi-product-manager-for-woocommerce'), $value, $name));
                }
                $out[$key] = $match;
            }
        }
        return $out;
    }

    /**
     * Move a product to the trash (it can be restored from Products › Trash in WooCommerce).
     *
     * @param WC_Product $product
     * @param string $source As for save().
     * @return bool
     */
    public static function trash($product, $source = 'krepm')
    {
        $id = (int) $product->get_id();
        $done = (bool) $product->delete(false);
        if ($done) {
            /**
             * A product was moved to the trash through Kreebi Product Manager.
             *
             * @param int $id
             * @param string $source
             */
            do_action('krepm_product_trashed', $id, (string) $source);
        }
        return $done;
    }

    /**
     * What's wrong with a regular/sale price pair, for people.
     *
     * @param string $regular Parsed by KREPM_Text::parse_price().
     * @param string $sale
     * @return string '' when fine.
     */
    public static function price_message($regular, $sale)
    {
        $error = KREPM_Text::price_error($regular, $sale);
        if ('sale_without_regular' === $error) {
            return __('Add a regular price before a sale price.', 'kreebi-product-manager-for-woocommerce');
        }
        if ('sale_not_lower' === $error) {
            return __('The sale price must be lower than the regular price.', 'kreebi-product-manager-for-woocommerce');
        }
        return '';
    }

    /**
     * Stock is set per product only for simple products here; variable products keep it on each
     * variation, and external/grouped products have none.
     *
     * @param WC_Product $product
     * @return bool
     */
    public static function has_own_stock($product)
    {
        return $product->is_type('simple');
    }

    /**
     * WooCommerce doesn't use cross-sells for external and grouped products.
     *
     * @param WC_Product $product
     * @return bool
     */
    public static function has_cross_sells($product)
    {
        return !$product->is_type('external') && !$product->is_type('grouped');
    }

    /**
     * Attributes of variable products also drive their variations, so they're edited in
     * WooCommerce; here only simple and external products.
     *
     * @param WC_Product $product
     * @return bool
     */
    public static function has_editable_attributes($product)
    {
        return $product->is_type('simple') || $product->is_type('external');
    }

    /**
     * @param WC_Product $product
     * @param array{manage?: bool, quantity?: string, status?: string, backorders?: string} $stock
     *        Quantity already parsed by KREPM_Text::parse_stock().
     */
    private static function apply_stock($product, array $stock)
    {
        if (!empty($stock['manage'])) {
            $quantity = isset($stock['quantity']) ? (string) $stock['quantity'] : '';
            $product->set_manage_stock(true);
            $product->set_stock_quantity('' === $quantity ? 0 : (int) $quantity);
            $backorders = isset($stock['backorders']) ? (string) $stock['backorders'] : 'no';
            $product->set_backorders(array_key_exists($backorders, wc_get_product_backorder_options()) ? $backorders : 'no');
            return;
        }
        $product->set_manage_stock(false);
        $status = isset($stock['status']) ? (string) $stock['status'] : 'instock';
        $product->set_stock_status(array_key_exists($status, wc_get_product_stock_status_options()) ? $status : 'instock');
    }

    /**
     * Linked product IDs: existing products (or variations), never the product itself.
     *
     * @param array<int|string> $ids
     * @param int $self_id
     * @return int[]
     */
    private static function linked_ids(array $ids, $self_id)
    {
        $out = [];
        foreach ($ids as $id) {
            $id = (int) $id;
            if ($id > 0 && $id !== (int) $self_id && !in_array($id, $out, true) && wc_get_product($id)) {
                $out[] = $id;
            }
        }
        return $out;
    }

    /**
     * Rows → WC_Product_Attribute objects. A row is either a global attribute
     * (['taxonomy' => 'pa_color', 'id' => 3, 'options' => [term IDs], 'visible' => bool]) or a custom one
     * (['name' => 'Material', 'options' => ['Wood', 'Steel'], 'visible' => bool]). On variable
     * products a row's 'variation' => true makes it one the variations choose from.
     *
     * @param array<int,array<string,mixed>> $rows
     * @param bool $variable The product is variable.
     * @return WC_Product_Attribute[]
     */
    private static function build_attributes(array $rows, $variable = false)
    {
        $attributes = [];
        $position = 0;
        foreach ($rows as $row) {
            $options = isset($row['options']) ? array_values((array) $row['options']) : [];
            if (!$options) {
                continue;
            }
            $attribute = new WC_Product_Attribute();
            if (!empty($row['taxonomy'])) {
                $attribute->set_id((int) $row['id']);
                $attribute->set_name((string) $row['taxonomy']);
                $attribute->set_options(array_map('intval', $options));
            } else {
                $attribute->set_id(0);
                $attribute->set_name((string) $row['name']);
                $attribute->set_options(array_map('strval', $options));
            }
            $attribute->set_position($position++);
            $attribute->set_visible(!empty($row['visible']));
            $attribute->set_variation($variable && !empty($row['variation']));
            $attributes[sanitize_title($attribute->get_name())] = $attribute;
        }
        return array_values($attributes);
    }

    /**
     * @param mixed $id
     * @return bool
     */
    public static function is_image($id)
    {
        $id = (int) $id;
        return $id > 0 && wp_attachment_is_image($id);
    }
}
