<?php
/**
 * wp-admin: the menu, assets, and saving/trashing products (handled before the screen prints, so
 * a form with a mistake comes back with what was typed).
 *
 * Screens:
 *   admin.php?page=kreebi-product-manager            products list (?tab=, ?s= search, ?paged= page)
 *   admin.php?page=kreebi-product-manager&new=1      add a product
 *   admin.php?page=kreebi-product-manager&id=N       edit product N
 *   admin.php?page=kreebi-product-orders             orders list (?tab=, ?s=, ?paged=)
 *   admin.php?page=kreebi-product-orders&id=N        order N: status, notes
 */

if (!defined('ABSPATH')) {
    exit;
}

class KREPM_Admin
{
    const SLUG = 'kreebi-product-manager';
    const ORDERS_SLUG = 'kreebi-product-orders';
    /** Capability to open the products screens (each product is still checked with edit_product). */
    const CAP = 'edit_products';
    /** Capability to see and change orders (WooCommerce's own, for Shop managers and Administrators). */
    const ORDERS_CAP = 'edit_shop_orders';

    /** @var string */
    private $hook = '';

    /** @var string */
    private $orders_hook = '';

    /** @var string A mistake in the submitted form, shown above it. */
    public static $error = '';

    /** @var array<string,mixed>|null What was submitted, to fill the form again after a mistake. */
    public static $values = null;

    /** @var string Which field the mistake is in (name, regular_price, sale_price, inventory, attributes, terms), or ''. */
    public static $error_field = '';

    /** The form's sections the save handler reads (each listed in the form's krepm_sections). */
    const SECTIONS = ['short_description', 'terms', 'sku', 'stock', 'linked', 'attributes'];

    public function __construct()
    {
        add_action('admin_menu', [$this, 'menu']);
        // After WooCommerce registers its admin scripts (its product search box is reused here).
        add_action('admin_enqueue_scripts', [$this, 'assets'], 20);
        add_filter('plugin_action_links_' . plugin_basename(KREPM_FILE), [$this, 'plugin_links']);
    }

    public function menu()
    {
        // Orders get WooCommerce's own count: paid orders waiting to be sent.
        $count = current_user_can(self::ORDERS_CAP) ? KREPM_Orders::to_send_count() : 0;
        $bubble = $count ? ' <span class="awaiting-mod count-' . $count . '"><span class="pending-count">' . esc_html(number_format_i18n($count)) . '</span></span>' : '';

        // All Kreebi plugins sit together in the WordPress menu, just above Appearance:
        // Kreebi AI (58.5), Kreebi Forms (58.6), Kreebi SEO (58.7), Kreebi Products (58.8).
        $this->hook = (string) add_menu_page(
            __('Kreebi Products', 'kreebi-product-manager-for-woocommerce'),
            __('Kreebi Products', 'kreebi-product-manager-for-woocommerce') . $bubble,
            self::CAP,
            self::SLUG,
            ['KREPM_Admin_Screens', 'render'],
            self::menu_icon(),
            58.8
        );
        if ('' === $this->hook) {
            return;
        }
        add_action('load-' . $this->hook, [$this, 'handle']);
        add_submenu_page(self::SLUG, __('Products', 'kreebi-product-manager-for-woocommerce'), __('Products', 'kreebi-product-manager-for-woocommerce'), self::CAP, self::SLUG, ['KREPM_Admin_Screens', 'render']);

        $this->orders_hook = (string) add_submenu_page(
            self::SLUG,
            __('Orders', 'kreebi-product-manager-for-woocommerce'),
            __('Orders', 'kreebi-product-manager-for-woocommerce') . $bubble,
            self::ORDERS_CAP,
            self::ORDERS_SLUG,
            ['KREPM_Order_Screens', 'render']
        );
        if ('' !== $this->orders_hook) {
            add_action('load-' . $this->orders_hook, [$this, 'handle_orders']);
        }
    }

    /**
     * The menu icon, a cart holding the Kreebi "K" in a circle, in WordPress's outline style (24px grid, 1.5px line).
     * wp-admin recolours a data: URI icon by rewriting its fill="" values, so the outline is a mask
     * over one filled square. The 2 2 20 20 view shows it at 20px, at the scale of WordPress's own
     * 24px icons.
     *
     * @return string
     */
    private static function menu_icon()
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="2 2 20 20"><mask id="k" maskUnits="userSpaceOnUse" x="0" y="0" width="24" height="24"><g stroke="#fff" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M3.25 4.25H5.2L8 17H18.5L20.25 12H6.9"/><path d="M9.25 20H9.26M17.25 20H17.26" stroke-width="2.25"/><path d="M9.63 12A4.75 4.75 0 1 1 17.37 12"/><path d="M12 5.1V12M16.89 6.36L14 9.25L16.75 12"/></g></mask><rect x="0" y="0" width="24" height="24" fill="#a7aaad" mask="url(#k)"/></svg>';
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Data URI for the admin menu icon, as core recommends.
        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }

    /**
     * @param string $hook
     */
    public function assets($hook)
    {
        if ('' === $this->hook || !in_array($hook, [$this->hook, $this->orders_hook], true)) {
            return;
        }
        if ($hook === $this->hook) {
            wp_enqueue_media();
        }
        $ver = function ($file) {
            $path = KREPM_DIR . $file;
            return KREPM_VERSION . (file_exists($path) ? '.' . filemtime($path) : '');
        };
        // WooCommerce's own searchable selects (linked products, tags), with its styles for them.
        $style_deps = ['dashicons'];
        if (wp_style_is('woocommerce_admin_styles', 'registered')) {
            $style_deps[] = 'woocommerce_admin_styles';
        }
        $script_deps = ['jquery', 'jquery-ui-sortable', 'wp-i18n'];
        if (wp_script_is('wc-enhanced-select', 'registered')) {
            $script_deps[] = 'wc-enhanced-select';
        }
        wp_enqueue_style('krepm-admin', KREPM_URL . 'assets/admin.css', $style_deps, $ver('assets/admin.css'));
        wp_enqueue_script('krepm-admin', KREPM_URL . 'assets/admin.js', $script_deps, $ver('assets/admin.js'), true);
        wp_set_script_translations('krepm-admin', 'kreebi-product-manager-for-woocommerce');
        // How the store shows prices, for the live price preview.
        wp_add_inline_script('krepm-admin', 'window.krepmPrice = ' . wp_json_encode([
            'symbol' => html_entity_decode(get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8'),
            'position' => (string) get_option('woocommerce_currency_pos', 'left'),
            'decimals' => wc_get_price_decimals(),
            'decimal' => wc_get_price_decimal_separator(),
            'thousand' => wc_get_price_thousand_separator(),
        ]) . ';', 'before');
    }

    /**
     * @param array<string,string> $args
     * @return string
     */
    public static function url(array $args = [])
    {
        return add_query_arg(array_merge(['page' => self::SLUG], $args), admin_url('admin.php'));
    }

    /**
     * @param array<string,string> $args
     * @return string
     */
    public static function orders_url(array $args = [])
    {
        return add_query_arg(array_merge(['page' => self::ORDERS_SLUG], $args), admin_url('admin.php'));
    }

    /**
     * @param int $id
     * @return string
     */
    public static function trash_url($id)
    {
        return wp_nonce_url(self::url(['krepm_action' => 'trash', 'id' => (string) $id]), 'krepm_trash_' . $id);
    }

    /**
     * Save or trash, before anything is printed. Runs on load-{hook}, so only on this screen.
     */
    public function handle()
    {
        if (!current_user_can(self::CAP)) {
            return;
        }
        // phpcs:disable WordPress.Security.NonceVerification -- these only route the request; each action checks its own nonce below.
        if (isset($_POST['krepm_action']) && 'save' === sanitize_key(wp_unslash($_POST['krepm_action']))) {
            $this->save();
        } elseif (isset($_GET['krepm_action']) && 'trash' === sanitize_key(wp_unslash($_GET['krepm_action']))) {
            $this->trash();
        }
        // phpcs:enable WordPress.Security.NonceVerification
    }

    private function save()
    {
        $id = isset($_POST['id']) ? absint(wp_unslash($_POST['id'])) : 0;
        check_admin_referer('krepm_save_' . $id);

        $product = null;
        if ($id) {
            $product = KREPM_Products::get($id);
            if (!$product) {
                wp_die(esc_html__('This product no longer exists.', 'kreebi-product-manager-for-woocommerce'), '', ['response' => 404, 'back_link' => true]);
            }
            if (!current_user_can('edit_product', $id)) {
                wp_die(esc_html__('You are not allowed to edit this product.', 'kreebi-product-manager-for-woocommerce'), '', ['response' => 403, 'back_link' => true]);
            }
        }

        $name = isset($_POST['name']) ? sanitize_text_field(wp_unslash($_POST['name'])) : '';
        // As WordPress itself does: users allowed unfiltered HTML (Administrators on single sites)
        // keep embeds and other markup the description already has; everyone else gets it cleaned.
        $description = '';
        if (isset($_POST['description'])) {
            $description = current_user_can('unfiltered_html')
                ? wp_unslash($_POST['description']) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- unfiltered_html users may save any HTML, as in the WordPress and WooCommerce editors.
                : wp_kses_post(wp_unslash($_POST['description']));
            $description = (string) $description;
        }
        $regular_raw = isset($_POST['regular_price']) ? sanitize_text_field(wp_unslash($_POST['regular_price'])) : '';
        $sale_raw = isset($_POST['sale_price']) ? sanitize_text_field(wp_unslash($_POST['sale_price'])) : '';
        $image_id = isset($_POST['image_id']) ? absint(wp_unslash($_POST['image_id'])) : 0;
        $gallery_ids = KREPM_Text::image_ids(isset($_POST['gallery_ids']) ? sanitize_text_field(wp_unslash($_POST['gallery_ids'])) : '');
        $wanted = isset($_POST['krepm_status']) ? sanitize_key(wp_unslash($_POST['krepm_status'])) : 'keep';

        self::$values = [
            'name' => $name,
            'description' => $description,
            'regular_price' => $regular_raw,
            'sale_price' => $sale_raw,
            'image_id' => $image_id,
            'gallery_ids' => $gallery_ids,
        ];

        $decimal = wc_get_price_decimal_separator();
        $thousand = wc_get_price_thousand_separator();
        $regular = KREPM_Text::parse_price($regular_raw, $decimal, $thousand);
        $sale = KREPM_Text::parse_price($sale_raw, $decimal, $thousand);
        // Mistakes in the main fields are found before anything new (a category, a tag) is created.
        $problem = '';
        if ('' === trim($name)) {
            $problem = __('Give the product a name.', 'kreebi-product-manager-for-woocommerce');
            self::$error_field = 'name';
        } elseif (null === $regular || null === $sale) {
            $problem = sprintf(
                /* translators: %s: an example price, like 19.99 */
                __('Enter prices as numbers, like %s.', 'kreebi-product-manager-for-woocommerce'),
                '19' . $decimal . '99'
            );
            self::$error_field = null === $regular ? 'regular_price' : 'sale_price';
        } elseif (null === $product || KREPM_Products::has_own_price($product)) {
            $problem = KREPM_Products::price_message($regular, $sale);
            self::$error_field = '' !== $problem ? 'sale_price' : '';
        }

        // Publishing needs publish_products; without it, "Publish" sends the product for review.
        $status = null;
        if ('publish' === $wanted) {
            $status = current_user_can('publish_products') ? 'publish' : 'pending';
        } elseif ('draft' === $wanted || null === $product) {
            $status = 'draft';
        }

        $advanced = $this->read_advanced($product, '' === $problem);
        self::$values = array_merge(self::$values, $advanced['raw']);
        if ('' !== $problem) {
            self::$error = $problem;
            return;
        }
        if (is_wp_error($advanced['data'])) {
            self::$error = $advanced['data']->get_error_message();
            self::$error_field = (string) $advanced['data']->get_error_data();
            return;
        }

        $saved = KREPM_Products::save($product, array_merge([
            'name' => $name,
            'description' => $description,
            'regular_price' => $regular,
            'sale_price' => $sale,
            'image_id' => $image_id,
            'gallery_ids' => $gallery_ids,
        ], $advanced['data']), $status);
        if (is_wp_error($saved)) {
            self::$error = $saved->get_error_message();
            self::$error_field = 'sku_invalid' === $saved->get_error_code() ? 'inventory' : '';
            return;
        }

        $notice = null === $product ? 'added' : 'saved';
        wp_safe_redirect(self::url(['id' => (string) $saved->get_id(), 'krepm_notice' => $notice]));
        exit;
    }

    /**
     * The sections beyond name, description, prices and photos: short description, categories and
     * tags, SKU, stock, linked products, attributes. Each is read only when the form had it.
     * Checks everything first; creates new categories, tags and attribute values last.
     *
     * phpcs:disable WordPress.Security.NonceVerification.Missing -- called from save(), after check_admin_referer().
     *
     * @param WC_Product|null $product Null for a new (simple) product.
     * @param bool $create False to only read what was typed (the form has another mistake).
     * @return array{data: array<string,mixed>|WP_Error, raw: array<string,mixed>}
     */
    private function read_advanced($product, $create = true)
    {
        $sections = isset($_POST['krepm_sections']) ? explode(',', sanitize_text_field(wp_unslash($_POST['krepm_sections']))) : [];
        $sections = array_intersect(self::SECTIONS, array_map('sanitize_key', $sections));
        $data = [];
        $raw = [];
        $fail = function ($message, $where) use (&$raw) {
            return ['data' => new WP_Error('invalid', $message, $where), 'raw' => $raw];
        };
        $simple = null === $product || KREPM_Products::has_own_stock($product);

        if (in_array('short_description', $sections, true)) {
            $short = isset($_POST['short_description'])
                ? (current_user_can('unfiltered_html')
                    ? wp_unslash($_POST['short_description']) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- unfiltered_html users may save any HTML, as in the WordPress and WooCommerce editors.
                    : wp_kses_post(wp_unslash($_POST['short_description'])))
                : '';
            $data['short_description'] = $raw['short_description'] = (string) $short;
        }

        if (in_array('sku', $sections, true)) {
            $data['sku'] = $raw['sku'] = isset($_POST['sku']) ? sanitize_text_field(wp_unslash($_POST['sku'])) : '';
        }

        if (in_array('stock', $sections, true) && $simple) {
            $quantity_raw = isset($_POST['stock_quantity']) ? sanitize_text_field(wp_unslash($_POST['stock_quantity'])) : '';
            $stock = [
                'manage' => !empty($_POST['manage_stock']),
                'quantity' => $quantity_raw,
                'status' => isset($_POST['stock_status']) ? sanitize_key(wp_unslash($_POST['stock_status'])) : 'instock',
                'backorders' => isset($_POST['backorders']) ? sanitize_key(wp_unslash($_POST['backorders'])) : 'no',
            ];
            $raw['stock'] = $stock;
            $quantity = KREPM_Text::parse_stock($quantity_raw);
            if ($stock['manage'] && null === $quantity) {
                return $fail(__('Enter the stock quantity as a whole number, like 12.', 'kreebi-product-manager-for-woocommerce'), 'inventory');
            }
            $stock['quantity'] = (string) $quantity;
            $data['stock'] = $stock;
        }

        if (in_array('linked', $sections, true)) {
            foreach (['upsell_ids', 'cross_sell_ids'] as $key) {
                $ids = isset($_POST[$key]) ? array_map('absint', (array) wp_unslash($_POST[$key])) : [];
                $data[$key] = $raw[$key] = array_values(array_filter($ids));
            }
        }

        // Attribute rows: checked here, values that don't exist yet created at the end.
        $attribute_rows = [];
        if (in_array('attributes', $sections, true) && (null === $product || KREPM_Products::has_editable_attributes($product))) {
            $known = function_exists('wc_get_attribute_taxonomy_names') ? wc_get_attribute_taxonomy_names() : [];
            $posted = isset($_POST['attributes']) && is_array($_POST['attributes']) ? wp_unslash($_POST['attributes']) : []; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each field is sanitized below.
            $raw['attributes'] = [];
            foreach ($posted as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $taxonomy = isset($row['taxonomy']) ? sanitize_text_field((string) $row['taxonomy']) : '';
                $taxonomy = in_array($taxonomy, $known, true) ? $taxonomy : '';
                $name = isset($row['name']) ? sanitize_text_field((string) $row['name']) : '';
                $values_text = isset($row['values']) ? sanitize_text_field((string) $row['values']) : '';
                $visible = !empty($row['visible']);
                $raw['attributes'][] = ['taxonomy' => $taxonomy, 'name' => $name, 'values' => $values_text, 'visible' => $visible];
                $values = KREPM_Text::split_list($values_text);
                if (!$values && ('' !== $taxonomy || '' === $name)) {
                    continue; // An empty row.
                }
                if ('' === $taxonomy) {
                    if ('' === $name) {
                        return $fail(__('Give each attribute a name, like “Material”.', 'kreebi-product-manager-for-woocommerce'), 'attributes');
                    }
                    if (!$values) {
                        /* translators: %s: attribute name */
                        return $fail(sprintf(__('Add at least one value for “%s”, or remove it.', 'kreebi-product-manager-for-woocommerce'), $name), 'attributes');
                    }
                    $attribute_rows[] = ['name' => $name, 'options' => $values, 'visible' => $visible];
                    continue;
                }
                $options = [];
                foreach ($values as $value) {
                    $term = get_term_by('name', $value, $taxonomy);
                    if (!$term instanceof WP_Term) {
                        $term = get_term_by('slug', sanitize_title($value), $taxonomy);
                    }
                    if ($term instanceof WP_Term) {
                        $options[] = (int) $term->term_id;
                        continue;
                    }
                    if (!current_user_can('manage_product_terms')) {
                        return $fail(sprintf(
                            /* translators: 1: attribute value, 2: attribute name */
                            __('“%1$s” isn\'t a value of “%2$s” yet, and you can\'t add new ones. Pick an existing value, or ask a shop manager to add it.', 'kreebi-product-manager-for-woocommerce'),
                            $value,
                            wc_attribute_label($taxonomy)
                        ), 'attributes');
                    }
                    $options[] = ['new' => $value];
                }
                $attribute_rows[] = ['taxonomy' => $taxonomy, 'id' => wc_attribute_taxonomy_id_by_name($taxonomy), 'options' => $options, 'visible' => $visible];
            }
        }

        // Categories and tags (only for users who may assign them).
        $category_ids = null;
        $new_category = '';
        $tag_names = null;
        if (in_array('terms', $sections, true) && current_user_can('assign_product_terms')) {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- absint below.
            $posted_cats = isset($_POST['tax_input']['product_cat']) ? (array) wp_unslash($_POST['tax_input']['product_cat']) : [];
            $category_ids = [];
            foreach ($posted_cats as $cat) {
                $cat = absint($cat);
                if ($cat && get_term($cat, 'product_cat') instanceof WP_Term) {
                    $category_ids[] = $cat;
                }
            }
            $new_category = isset($_POST['new_category']) ? sanitize_text_field(wp_unslash($_POST['new_category'])) : '';
            if ('' !== $new_category && !term_exists($new_category, 'product_cat') && !self::can_create_terms('product_cat')) {
                return $fail(__('You can\'t add new categories. Pick an existing one.', 'kreebi-product-manager-for-woocommerce'), 'terms');
            }
            $tag_names = [];
            $posted_tags = isset($_POST['tags']) ? (array) wp_unslash($_POST['tags']) : []; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_text_field below.
            foreach ($posted_tags as $tag) {
                foreach (KREPM_Text::split_list(sanitize_text_field((string) $tag), false) as $tag_name) {
                    $tag_names[] = $tag_name;
                }
            }
            $tag_names = array_values(array_unique($tag_names));
            if (!self::can_create_terms('product_tag')) {
                foreach ($tag_names as $tag_name) {
                    if (!term_exists($tag_name, 'product_tag')) {
                        return $fail(sprintf(
                            /* translators: %s: tag name */
                            __('“%s” isn\'t a tag yet, and you can\'t add new ones. Pick an existing tag, or ask a shop manager to add it.', 'kreebi-product-manager-for-woocommerce'),
                            $tag_name
                        ), 'terms');
                    }
                }
            }
            $raw['category_ids'] = $category_ids;
            $raw['new_category'] = $new_category;
            $raw['tags'] = $tag_names;
        }

        if (!$create) {
            return ['data' => [], 'raw' => $raw];
        }

        // Everything checked: now create what's new.
        if (null !== $category_ids) {
            if ('' !== $new_category) {
                $term = self::find_or_create_term($new_category, 'product_cat');
                if (is_wp_error($term)) {
                    return $fail($term->get_error_message(), 'terms');
                }
                $category_ids[] = $term;
                $raw['category_ids'][] = $term;
                $raw['new_category'] = '';
            }
            $data['category_ids'] = array_values(array_unique($category_ids));
            $data['tag_ids'] = [];
            foreach ((array) $tag_names as $tag_name) {
                $term = self::find_or_create_term($tag_name, 'product_tag');
                if (is_wp_error($term)) {
                    return $fail($term->get_error_message(), 'terms');
                }
                $data['tag_ids'][] = $term;
            }
        }
        if (isset($raw['attributes'])) {
            foreach ($attribute_rows as &$row) {
                if (empty($row['taxonomy'])) {
                    continue;
                }
                foreach ($row['options'] as &$option) {
                    if (is_array($option)) {
                        $term = self::find_or_create_term($option['new'], $row['taxonomy']);
                        if (is_wp_error($term)) {
                            return $fail($term->get_error_message(), 'attributes');
                        }
                        $option = $term;
                    }
                }
                unset($option);
            }
            unset($row);
            $data['attributes'] = $attribute_rows;
        }

        return ['data' => $data, 'raw' => $raw];
    }
    // phpcs:enable WordPress.Security.NonceVerification.Missing

    /**
     * @param string $name
     * @param string $taxonomy
     * @return int|WP_Error The term ID.
     */
    /**
     * Whether the current user may add new terms to a taxonomy: the taxonomy's edit_terms
     * capability (edit_product_terms for WooCommerce's categories and tags), the same check
     * WooCommerce's REST API uses to create product terms. Assigning existing terms is not enough.
     *
     * @param string $taxonomy
     * @return bool
     */
    public static function can_create_terms($taxonomy)
    {
        $tax = get_taxonomy($taxonomy);
        return $tax instanceof WP_Taxonomy && current_user_can($tax->cap->edit_terms);
    }

        private static function find_or_create_term($name, $taxonomy)
    {
        $existing = term_exists($name, $taxonomy);
        if ($existing) {
            return (int) (is_array($existing) ? $existing['term_id'] : $existing);
        }
        $created = wp_insert_term($name, $taxonomy);
        if (is_wp_error($created)) {
            $id = $created->get_error_data('term_exists');
            return $id ? (int) $id : $created;
        }
        return (int) $created['term_id'];
    }

    private function trash()
    {
        $id = isset($_GET['id']) ? absint(wp_unslash($_GET['id'])) : 0;
        check_admin_referer('krepm_trash_' . $id);
        $product = KREPM_Products::get($id);
        if (!$product || !current_user_can('delete_product', $id)) {
            wp_die(esc_html__('You are not allowed to remove this product.', 'kreebi-product-manager-for-woocommerce'), '', ['response' => 403, 'back_link' => true]);
        }
        $notice = KREPM_Products::trash($product) ? 'trashed' : 'trash_failed';
        wp_safe_redirect(self::url(['krepm_notice' => $notice]));
        exit;
    }

    /**
     * Order actions, before anything is printed: change status, add a note. Runs on
     * load-{orders hook}, so only on the Orders screen.
     */
    public function handle_orders()
    {
        if (!current_user_can(self::ORDERS_CAP)) {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- only routes the request; each action checks its nonce.
        $action = isset($_POST['krepm_action']) ? sanitize_key(wp_unslash($_POST['krepm_action'])) : '';
        if ('order_status' !== $action && 'order_note' !== $action) {
            return;
        }
        $id = isset($_POST['id']) ? absint(wp_unslash($_POST['id'])) : 0;
        check_admin_referer('krepm_order_' . $id);
        $order = KREPM_Orders::get($id);
        if (!$order) {
            wp_die(esc_html__('This order no longer exists.', 'kreebi-product-manager-for-woocommerce'), '', ['response' => 404, 'back_link' => true]);
        }
        if (!KREPM_Orders::can_edit($order)) {
            wp_die(esc_html__('You are not allowed to edit this order.', 'kreebi-product-manager-for-woocommerce'), '', ['response' => 403, 'back_link' => true]);
        }

        // Back to where the action came from: the list (keeping its tab, search and page) or the order.
        $back = isset($_POST['back']) && 'list' === sanitize_key(wp_unslash($_POST['back']));
        $args = [];
        if ($back) {
            foreach (['tab', 's', 'paged'] as $key) {
                $value = isset($_POST['list_' . $key]) ? sanitize_text_field(wp_unslash($_POST['list_' . $key])) : '';
                if ('' !== $value) {
                    // add_query_arg() doesn't encode: a search like "#1234" or "Tom & Jerry" must be.
                    $args[$key] = rawurlencode($value);
                }
            }
        } else {
            $args['id'] = (string) $id;
        }

        if ('order_status' === $action) {
            $status = isset($_POST['status']) ? sanitize_key(wp_unslash($_POST['status'])) : '';
            // Refunds send money back, so they're made in WooCommerce, not by changing the status here.
            if ('refunded' === $status && 'refunded' !== $order->get_status()) {
                $status = '';
            }
            $before = $order->get_status();
            $ok = '' !== $status && KREPM_Orders::set_status($order, $status);
            // "set_{status}" on success; "failed" is also a status, so mistakes have their own keys.
            $args['krepm_notice'] = $ok ? 'set_' . $status : ($status === $before ? 'status_same' : 'status_error');
            $args['order'] = (string) $id;
        } else {
            $text = isset($_POST['note']) ? sanitize_textarea_field(wp_unslash($_POST['note'])) : '';
            $to_customer = isset($_POST['note_type']) && 'customer' === sanitize_key(wp_unslash($_POST['note_type']));
            if ('' === trim($text)) {
                $args['krepm_notice'] = 'note_empty';
            } else {
                KREPM_Orders::add_note($order, $text, $to_customer);
                $args['krepm_notice'] = $to_customer ? 'note_sent' : 'note_added';
            }
        }
        wp_safe_redirect(self::orders_url($args));
        exit;
    }

    /**
     * @param array<string,string> $links
     * @return array<string,string>
     */
    public function plugin_links($links)
    {
        array_unshift($links, '<a href="' . esc_url(self::url()) . '">' . esc_html__('Open', 'kreebi-product-manager-for-woocommerce') . '</a>');
        return $links;
    }
}
