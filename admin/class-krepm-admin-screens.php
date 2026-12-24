<?php
/**
 * The product screens: products list and the add/edit form. Saving happens earlier, in
 * KREPM_Admin::handle(). Screens work without JavaScript; admin.js adds the photo picker, tabs,
 * value chips, live previews and the unsaved-changes bar.
 *
 * Every echo is escaped late: text with esc_html()/esc_attr(), HTML with wp_kses() and
 * KREPM_UI::allowed_html().
 */

if (!defined('ABSPATH')) {
    exit;
}

class KREPM_Admin_Screens
{
    public static function render()
    {
        if (!current_user_can(KREPM_Admin::CAP)) {
            wp_die(esc_html__('You are not allowed to manage products.', 'kreebi-product-manager-for-woocommerce'));
        }
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only screen routing.
        $id = isset($_GET['id']) ? absint(wp_unslash($_GET['id'])) : 0;
        $new = isset($_GET['new']);
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        echo '<div class="wrap krepm">';
        if ($id) {
            $product = KREPM_Products::get($id);
            if (!$product || !current_user_can('edit_product', $id)) {
                echo wp_kses(KREPM_UI::header(__('Product not found', 'kreebi-product-manager-for-woocommerce'), ['back' => [KREPM_Admin::url(), __('Products', 'kreebi-product-manager-for-woocommerce')]]), KREPM_UI::allowed_html());
                echo wp_kses('<div class="krepm-card krepm-empty">' . KREPM_UI::icon('alert') . '<h2>' . esc_html__('This product isn’t here', 'kreebi-product-manager-for-woocommerce') . '</h2>', KREPM_UI::allowed_html());
                echo '<p>' . esc_html__('It doesn’t exist, it’s in the trash, or you can’t edit it.', 'kreebi-product-manager-for-woocommerce') . '</p>';
                echo wp_kses(KREPM_UI::button(KREPM_Admin::url(), __('Back to products', 'kreebi-product-manager-for-woocommerce')) . '</div>', KREPM_UI::allowed_html());
            } else {
                self::edit($product);
            }
        } elseif ($new) {
            self::edit(null);
        } else {
            self::products_list();
        }
        echo '<div class="krepm-toasts" aria-live="polite"></div></div>';
    }

    /* Shared pieces ------------------------------------------------------------------------- */

    /**
     * The product's page (published) or its preview (others); [] when the user can't see it.
     *
     * @param WC_Product $product
     * @return array{url?: string, published?: bool}
     */
    private static function view_target($product)
    {
        $id = $product->get_id();
        if ('publish' === $product->get_status()) {
            $url = (string) get_permalink($id);
            return '' !== $url ? ['url' => $url, 'published' => true] : [];
        }
        $url = current_user_can('edit_product', $id) ? (string) get_preview_post_link($id) : '';
        return '' !== $url ? ['url' => $url, 'published' => false] : [];
    }

    /**
     * The message after a redirect (?krepm_notice=…), as a toast. Only fixed texts.
     */
    private static function notice()
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- picks one of the fixed messages below.
        $key = isset($_GET['krepm_notice']) ? sanitize_key(wp_unslash($_GET['krepm_notice'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        $messages = [
            'added' => ['success', __('Product added.', 'kreebi-product-manager-for-woocommerce')],
            'saved' => ['success', __('Product saved.', 'kreebi-product-manager-for-woocommerce')],
            'trashed' => ['success', __('Product moved to the trash. You can restore it from WooCommerce › Products › Trash.', 'kreebi-product-manager-for-woocommerce')],
            'trash_failed' => ['error', __('The product could not be moved to the trash. Please try again.', 'kreebi-product-manager-for-woocommerce')],
        ];
        if (isset($messages[$key])) {
            echo wp_kses(KREPM_UI::toast($messages[$key][0], $messages[$key][1]), KREPM_UI::allowed_html());
        }
    }

    /**
     * @param WC_Product $product
     * @return string
     */
    private static function type_label($product)
    {
        $types = function_exists('wc_get_product_types') ? wc_get_product_types() : [];
        $type = $product->get_type();
        return isset($types[$type]) ? (string) $types[$type] : $type;
    }

    /**
     * Stock as a coloured dot: "In stock · 12", "Only 3 left", "Out of stock", "On backorder".
     *
     * @param WC_Product $product
     * @return string
     */
    private static function stock_cell($product)
    {
        $status = (string) $product->get_stock_status();
        $quantity = $product->managing_stock() ? $product->get_stock_quantity() : null;
        if ('outofstock' === $status) {
            return '<span class="krepm-stock is-bad"><i></i>' . esc_html__('Out of stock', 'kreebi-product-manager-for-woocommerce') . '</span>';
        }
        if ('onbackorder' === $status) {
            return '<span class="krepm-stock is-warn"><i></i>' . esc_html__('On backorder', 'kreebi-product-manager-for-woocommerce') . '</span>';
        }
        if (null !== $quantity) {
            $low = function_exists('wc_get_low_stock_amount') ? (int) wc_get_low_stock_amount($product) : (int) get_option('woocommerce_notify_low_stock_amount', 2);
            if ($quantity <= max(0, $low)) {
                /* translators: %s: how many are left */
                return '<span class="krepm-stock is-warn"><i></i>' . esc_html(sprintf(__('Only %s left', 'kreebi-product-manager-for-woocommerce'), wc_stock_amount($quantity))) . '</span>';
            }
            return '<span class="krepm-stock is-good"><i></i>' . esc_html__('In stock', 'kreebi-product-manager-for-woocommerce') . ' <small>· ' . esc_html((string) wc_stock_amount($quantity)) . '</small></span>';
        }
        return '<span class="krepm-stock is-good"><i></i>' . esc_html__('In stock', 'kreebi-product-manager-for-woocommerce') . '</span>';
    }

    /**
     * @param WC_Product $product
     * @return string
     */
    private static function price_cell($product)
    {
        $price = $product->get_price_html();
        return '' !== $price
            ? '<span class="krepm-price">' . wp_kses_post($price) . '</span>'
            : '<span class="krepm-price is-none">' . esc_html__('No price', 'kreebi-product-manager-for-woocommerce') . '</span>';
    }

    /**
     * @param int $image_id
     * @param string $size
     * @return string An <img>, or a placeholder icon.
     */
    private static function photo($image_id, $size = 'thumbnail')
    {
        $url = $image_id ? wp_get_attachment_image_url((int) $image_id, $size) : '';
        return $url ? '<img src="' . esc_url($url) . '" alt="" loading="lazy" />' : KREPM_UI::icon('image');
    }

    /* Products list ------------------------------------------------------------------------- */

    private static function products_list()
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only search, tabs and paging.
        $search = isset($_GET['s']) ? sanitize_text_field(wp_unslash($_GET['s'])) : '';
        $page = isset($_GET['paged']) ? max(1, absint(wp_unslash($_GET['paged']))) : 1;
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'all';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        if (!in_array($tab, KREPM_Products::TABS, true)) {
            $tab = 'all';
        }
        $result = KREPM_Products::query($search, $page, $tab);
        $counts = KREPM_Products::tab_counts();

        $add = KREPM_UI::button(KREPM_Admin::url(['new' => '1']), __('Add product', 'kreebi-product-manager-for-woocommerce'), 'plus', 'is-primary');
        echo wp_kses(KREPM_UI::header(__('Products', 'kreebi-product-manager-for-woocommerce'), [
            'sub' => __('Add and edit your WooCommerce products: name, prices, photos and description.', 'kreebi-product-manager-for-woocommerce'),
            'actions' => $counts['all'] ? $add : '',
        ]), KREPM_UI::allowed_html());
        echo wp_kses(KREPM_UI::nav('products'), KREPM_UI::allowed_html());
        self::notice();

        // No products at all yet: one friendly card instead of an empty table.
        if (0 === $counts['all']) {
            echo wp_kses('<div class="krepm-card krepm-empty krepm-welcome"><span class="krepm-welcome-icon">' . KREPM_UI::icon('box') . '</span>', KREPM_UI::allowed_html());
            echo '<h2>' . esc_html__('Add your first product', 'kreebi-product-manager-for-woocommerce') . '</h2>';
            echo '<p>' . esc_html__('A name, a price and a photo are all it takes. You can add stock, attributes and more whenever you like.', 'kreebi-product-manager-for-woocommerce') . '</p>';
            echo wp_kses($add, KREPM_UI::allowed_html());
            echo '<ol class="krepm-steps"><li>' . esc_html__('Name and price', 'kreebi-product-manager-for-woocommerce') . '</li><li>' . esc_html__('Add photos', 'kreebi-product-manager-for-woocommerce') . '</li><li>' . esc_html__('Publish to your shop', 'kreebi-product-manager-for-woocommerce') . '</li></ol>';
            echo '</div>';
            KREPM_Promo::render();
            return;
        }

        // The shop can't take orders yet: say so where shop managers look first.
        if (current_user_can('manage_woocommerce') && KREPM_Setup::blocks_orders()) {
            $missing = [];
            if (!KREPM_Setup::payment_methods()) {
                $missing['payments'] = __('payment methods', 'kreebi-product-manager-for-woocommerce');
            }
            if ('missing' === KREPM_Setup::shipping_state()) {
                $missing['shipping'] = __('shipping methods', 'kreebi-product-manager-for-woocommerce');
            }
            $link = current_user_can(KREPM_Admin::ORDERS_CAP)
                ? KREPM_UI::button(KREPM_Admin::orders_url(), __('See what’s missing', 'kreebi-product-manager-for-woocommerce'), '', 'is-sm')
                : KREPM_UI::button(KREPM_Setup::url((string) key($missing)), __('Set it up', 'kreebi-product-manager-for-woocommerce'), '', 'is-sm');
            echo wp_kses('<div class="krepm-banner">' . KREPM_UI::icon('alert') . '<span><b>' . esc_html__('Your shop can’t take orders yet.', 'kreebi-product-manager-for-woocommerce') . '</b> ', KREPM_UI::allowed_html());
            /* translators: %s: what is missing, like "payment methods and shipping methods" */
            echo esc_html(sprintf(__('No %s set up in WooCommerce.', 'kreebi-product-manager-for-woocommerce'), KREPM_Text::and_list(array_values($missing), __('or', 'kreebi-product-manager-for-woocommerce'))));
            echo wp_kses('</span>' . $link . '</div>', KREPM_UI::allowed_html());
        }

        // The four counts double as the filter.
        $stats = [
            'all' => [__('All products', 'kreebi-product-manager-for-woocommerce'), 'box'],
            'publish' => [__('Published', 'kreebi-product-manager-for-woocommerce'), 'eye'],
            'draft' => [__('Drafts', 'kreebi-product-manager-for-woocommerce'), 'pencil'],
            'outofstock' => [__('Out of stock', 'kreebi-product-manager-for-woocommerce'), 'alert'],
        ];
        echo '<nav class="krepm-stats" aria-label="' . esc_attr__('Filter products', 'kreebi-product-manager-for-woocommerce') . '">';
        foreach ($stats as $key => $stat) {
            $args = 'all' === $key ? [] : ['tab' => $key];
            if ('' !== $search) {
                $args['s'] = rawurlencode($search);
            }
            echo wp_kses(sprintf(
                '<a class="krepm-stat%1$s" href="%2$s"%3$s><span class="krepm-stat-icon is-%4$s">%5$s</span><span><b>%6$s</b><small>%7$s</small></span></a>',
                $key === $tab ? ' is-on' : '',
                esc_url(KREPM_Admin::url($args)),
                $key === $tab ? ' aria-current="page"' : '',
                esc_attr($key),
                KREPM_UI::icon($stat[1]),
                esc_html(number_format_i18n($counts[$key])),
                esc_html($stat[0])
            ), KREPM_UI::allowed_html());
        }
        echo '</nav>';

        echo '<div class="krepm-card krepm-list">';
        echo '<div class="krepm-toolbar">';
        echo '<form method="get" class="krepm-search" role="search" action="' . esc_url(admin_url('admin.php')) . '">';
        echo '<input type="hidden" name="page" value="' . esc_attr(KREPM_Admin::SLUG) . '" />';
        if ('all' !== $tab) {
            echo '<input type="hidden" name="tab" value="' . esc_attr($tab) . '" />';
        }
        echo '<label class="screen-reader-text" for="krepm-search">' . esc_html__('Search products', 'kreebi-product-manager-for-woocommerce') . '</label>';
        echo wp_kses(KREPM_UI::icon('search'), KREPM_UI::allowed_html());
        echo '<input type="search" id="krepm-search" name="s" value="' . esc_attr($search) . '" placeholder="' . esc_attr__('Search products…', 'kreebi-product-manager-for-woocommerce') . '" data-krepm-slash />';
        echo '<kbd aria-hidden="true">/</kbd></form>';
        if ('' !== $search) {
            echo '<span class="krepm-result-note">';
            /* translators: %s: number of products found */
            echo esc_html(sprintf(_n('%s match', '%s matches', $result['total'], 'kreebi-product-manager-for-woocommerce'), number_format_i18n($result['total'])));
            echo ' · <a href="' . esc_url(KREPM_Admin::url('all' === $tab ? [] : ['tab' => $tab])) . '">' . esc_html__('Clear', 'kreebi-product-manager-for-woocommerce') . '</a></span>';
        }
        echo '<span class="krepm-spacer"></span>';
        echo '<div class="krepm-seg" role="group" aria-label="' . esc_attr__('Layout', 'kreebi-product-manager-for-woocommerce') . '" data-krepm-layout hidden>';
        echo wp_kses('<button type="button" data-layout="table" title="' . esc_attr__('List', 'kreebi-product-manager-for-woocommerce') . '">' . KREPM_UI::icon('list', 'krepm-i-sm') . '<span class="screen-reader-text">' . esc_html__('List', 'kreebi-product-manager-for-woocommerce') . '</span></button>', KREPM_UI::allowed_html());
        echo wp_kses('<button type="button" data-layout="grid" title="' . esc_attr__('Grid', 'kreebi-product-manager-for-woocommerce') . '">' . KREPM_UI::icon('grid', 'krepm-i-sm') . '<span class="screen-reader-text">' . esc_html__('Grid', 'kreebi-product-manager-for-woocommerce') . '</span></button>', KREPM_UI::allowed_html());
        echo '</div></div>';

        if (!$result['products']) {
            echo wp_kses('<div class="krepm-no-results">' . KREPM_UI::icon('search') . '<b>' . esc_html__('No products here', 'kreebi-product-manager-for-woocommerce') . '</b>', KREPM_UI::allowed_html());
            echo '<p>' . esc_html('' !== $search ? __('Try another name or word.', 'kreebi-product-manager-for-woocommerce') : __('Nothing in this filter yet.', 'kreebi-product-manager-for-woocommerce')) . '</p></div>';
        } else {
            echo '<table class="krepm-table" data-krepm-view="table"><thead><tr>';
            echo '<th scope="col">' . esc_html__('Product', 'kreebi-product-manager-for-woocommerce') . '</th>';
            echo '<th scope="col">' . esc_html__('Price', 'kreebi-product-manager-for-woocommerce') . '</th>';
            echo '<th scope="col">' . esc_html__('Stock', 'kreebi-product-manager-for-woocommerce') . '</th>';
            echo '<th scope="col">' . esc_html__('Status', 'kreebi-product-manager-for-woocommerce') . '</th>';
            echo '<th scope="col" class="krepm-col-actions"><span class="screen-reader-text">' . esc_html__('Actions', 'kreebi-product-manager-for-woocommerce') . '</span></th>';
            echo '</tr></thead><tbody>';
            foreach ($result['products'] as $product) {
                self::row($product);
            }
            echo '</tbody></table>';

            echo '<div class="krepm-grid" data-krepm-view="grid" hidden>';
            foreach ($result['products'] as $product) {
                self::tile($product);
            }
            echo '</div>';
        }

        $first = $result['total'] ? ($page - 1) * KREPM_Products::PER_PAGE + 1 : 0;
        $last = min($result['total'], $page * KREPM_Products::PER_PAGE);
        echo '<div class="krepm-foot"><span>';
        /* translators: 1: first number shown, 2: last number shown, 3: total products */
        echo esc_html(sprintf(__('Showing %1$s–%2$s of %3$s', 'kreebi-product-manager-for-woocommerce'), number_format_i18n($first), number_format_i18n($last), number_format_i18n($result['total'])));
        echo '</span>';
        if ($result['pages'] > 1) {
            $args = 'all' === $tab ? [] : ['tab' => $tab];
            if ('' !== $search) {
                $args['s'] = rawurlencode($search);
            }
            echo '<span class="krepm-pages">' . wp_kses_post((string) paginate_links([
                'base' => add_query_arg('paged', '%#%', KREPM_Admin::url($args)),
                'format' => '',
                'current' => $page,
                'total' => $result['pages'],
                'prev_text' => '‹',
                'next_text' => '›',
            ])) . '</span>';
        } else {
            echo '<span>' . esc_html__('Newest first', 'kreebi-product-manager-for-woocommerce') . '</span>';
        }
        echo '</div></div>';
        KREPM_Promo::render();
    }

    /**
     * @param WC_Product $product
     */
    private static function row($product)
    {
        $id = $product->get_id();
        $can_edit = current_user_can('edit_product', $id);
        $edit_url = KREPM_Admin::url(['id' => (string) $id]);
        $name = '' !== $product->get_name() ? $product->get_name() : __('(no name)', 'kreebi-product-manager-for-woocommerce');

        echo '<tr' . ($can_edit ? ' data-href="' . esc_url($edit_url) . '"' : '') . '><td><div class="krepm-item">';
        echo wp_kses('<span class="krepm-thumb">' . self::photo((int) $product->get_image_id()) . '</span>', KREPM_UI::allowed_html());
        echo '<span class="krepm-item-text"><span class="krepm-item-name">';
        echo $can_edit ? '<a href="' . esc_url($edit_url) . '">' . esc_html($name) . '</a>' : '<strong>' . esc_html($name) . '</strong>';
        if (!KREPM_Products::has_own_price($product)) {
            echo '<span class="krepm-tag">' . esc_html(self::type_label($product)) . '</span>';
        }
        if ($product->is_on_sale('edit')) {
            echo '<span class="krepm-tag is-sale">' . esc_html__('On sale', 'kreebi-product-manager-for-woocommerce') . '</span>';
        }
        echo '</span>';
        // One quiet line under the name: categories and SKU.
        $meta = [];
        $categories = [];
        foreach (array_slice($product->get_category_ids(), 0, 2) as $cat_id) {
            $cat = get_term((int) $cat_id, 'product_cat');
            if ($cat instanceof WP_Term) {
                $categories[] = $cat->name;
            }
        }
        if ($categories) {
            $meta[] = esc_html(implode(', ', $categories) . (count($product->get_category_ids()) > 2 ? '…' : ''));
        }
        if ('' !== $product->get_sku()) {
            /* translators: %s: the product's SKU */
            $meta[] = esc_html(sprintf(__('SKU %s', 'kreebi-product-manager-for-woocommerce'), $product->get_sku()));
        }
        if ($meta) {
            echo wp_kses('<span class="krepm-item-meta">' . implode('<span class="krepm-sep" aria-hidden="true">•</span>', $meta) . '</span>', KREPM_UI::allowed_html());
        }
        echo '</span></div></td>';

        echo wp_kses('<td>' . self::price_cell($product) . '</td>', KREPM_UI::allowed_html());
        echo wp_kses('<td>' . self::stock_cell($product) . '</td>', KREPM_UI::allowed_html());
        echo wp_kses('<td>' . KREPM_UI::product_badge($product->get_status()) . '</td>', KREPM_UI::allowed_html());

        echo '<td class="krepm-col-actions"><div class="krepm-row-actions">';
        if ($can_edit) {
            echo wp_kses(KREPM_UI::button($edit_url, __('Edit', 'kreebi-product-manager-for-woocommerce'), 'pencil', 'is-sm'), KREPM_UI::allowed_html());
        }
        self::row_menu($product, $name);
        echo '</div></td></tr>';
    }

    /**
     * The "…" menu of a product: view, WooCommerce's editor, trash.
     *
     * @param WC_Product $product
     * @param string $name
     */
    private static function row_menu($product, $name)
    {
        $id = $product->get_id();
        $items = '';
        $view = self::view_target($product);
        if ($view) {
            $items .= '<a href="' . esc_url($view['url']) . '" target="_blank" rel="noopener" role="menuitem">' . KREPM_UI::icon('eye', 'krepm-i-sm')
                . esc_html($view['published'] ? __('View in shop', 'kreebi-product-manager-for-woocommerce') : __('Preview', 'kreebi-product-manager-for-woocommerce'))
                . '<span class="screen-reader-text"> ' . esc_html__('(opens in a new tab)', 'kreebi-product-manager-for-woocommerce') . '</span></a>';
        }
        $wc_url = current_user_can('edit_product', $id) ? get_edit_post_link($id, 'raw') : '';
        if ($wc_url) {
            $items .= '<a href="' . esc_url($wc_url) . '" role="menuitem">' . KREPM_UI::icon('gear', 'krepm-i-sm') . esc_html__('Edit in WooCommerce', 'kreebi-product-manager-for-woocommerce') . '</a>';
        }
        if (current_user_can('delete_product', $id)) {
            $items .= '<hr />' . self::trash_link($id, $name, 'role="menuitem"');
        }
        if ('' === $items) {
            return;
        }
        /* translators: %s: product name */
        echo wp_kses('<details class="krepm-menu"><summary class="krepm-icon-btn" aria-label="' . esc_attr(sprintf(__('More actions for “%s”', 'kreebi-product-manager-for-woocommerce'), $name)) . '">' . KREPM_UI::icon('more') . '</summary>', KREPM_UI::allowed_html());
        echo wp_kses('<div class="krepm-menu-list" role="menu">' . $items . '</div></details>', KREPM_UI::allowed_html());
    }

    /**
     * A trash link; admin.js asks first (in a dialog), the browser's confirm() without it.
     *
     * @param int $id
     * @param string $name
     * @param string $attrs Extra attributes (fixed text).
     * @return string
     */
    private static function trash_link($id, $name, $attrs = '')
    {
        return '<a class="krepm-danger" href="' . esc_url(KREPM_Admin::trash_url($id)) . '" ' . $attrs
            /* translators: %s: product name */
            . ' data-krepm-confirm="' . esc_attr(sprintf(__('Move “%s” to the trash?', 'kreebi-product-manager-for-woocommerce'), $name)) . '"'
            . ' data-krepm-confirm-text="' . esc_attr__('It disappears from your shop right away. You can restore it from WooCommerce › Products › Trash.', 'kreebi-product-manager-for-woocommerce') . '"'
            . ' data-krepm-confirm-yes="' . esc_attr__('Move to trash', 'kreebi-product-manager-for-woocommerce') . '">'
            . KREPM_UI::icon('trash', 'krepm-i-sm') . esc_html__('Move to trash', 'kreebi-product-manager-for-woocommerce') . '</a>';
    }

    /**
     * A product in the grid layout.
     *
     * @param WC_Product $product
     */
    private static function tile($product)
    {
        $id = $product->get_id();
        $name = '' !== $product->get_name() ? $product->get_name() : __('(no name)', 'kreebi-product-manager-for-woocommerce');
        $can_edit = current_user_can('edit_product', $id);
        $tag = $can_edit ? 'a href="' . esc_url(KREPM_Admin::url(['id' => (string) $id])) . '"' : 'div';
        echo wp_kses('<' . $tag . ' class="krepm-tile">', KREPM_UI::allowed_html());
        echo wp_kses('<span class="krepm-tile-photo">' . self::photo((int) $product->get_image_id(), 'medium') . KREPM_UI::product_badge($product->get_status()) . '</span>', KREPM_UI::allowed_html());
        echo wp_kses('<span class="krepm-tile-body"><span class="krepm-tile-name">' . esc_html($name) . '</span>' . self::price_cell($product), KREPM_UI::allowed_html());
        echo wp_kses('<span class="krepm-tile-row">' . self::stock_cell($product) . (!KREPM_Products::has_own_price($product) ? '<span class="krepm-tag">' . esc_html(self::type_label($product)) . '</span>' : '') . '</span>', KREPM_UI::allowed_html());
        echo '</span></' . ($can_edit ? 'a' : 'div') . '>';
    }

    /* Add / edit ---------------------------------------------------------------------------- */

    /**
     * @param WC_Product|null $product Null to add a product.
     */
    private static function edit($product)
    {
        $id = $product ? $product->get_id() : 0;
        // What the product has now, overridden by what was typed when the form came back with a mistake.
        $values = array_merge(self::product_values($product), (array) KREPM_Admin::$values);
        $error = KREPM_Admin::$error;
        $field = '' !== $error ? KREPM_Admin::$error_field : '';
        $status = $product ? $product->get_status() : 'new';

        $actions = '';
        $badges = KREPM_UI::product_badge($status);
        if ($product) {
            $view = self::view_target($product);
            if ($view) {
                $actions .= KREPM_UI::button($view['url'], $view['published'] ? __('View product', 'kreebi-product-manager-for-woocommerce') : __('Preview', 'kreebi-product-manager-for-woocommerce'), 'ext', '', true);
            }
            if (!KREPM_Products::has_own_price($product)) {
                $badges .= '<span class="krepm-tag">' . esc_html(self::type_label($product)) . '</span>';
            }
        }
        $title = $product ? ('' !== $product->get_name() ? $product->get_name() : __('(no name)', 'kreebi-product-manager-for-woocommerce')) : __('New product', 'kreebi-product-manager-for-woocommerce');
        echo wp_kses(KREPM_UI::header($title, ['badges' => $badges, 'actions' => $actions, 'back' => [KREPM_Admin::url(), __('Products', 'kreebi-product-manager-for-woocommerce')]]), KREPM_UI::allowed_html());
        self::notice();

        if ('' !== $error) {
            $anchors = ['name' => 'krepm-name', 'regular_price' => 'krepm-regular-price', 'sale_price' => 'krepm-sale-price', 'inventory' => 'krepm-panel-inventory', 'attributes' => 'krepm-panel-attributes', 'terms' => 'krepm-organize'];
            echo wp_kses('<div class="krepm-alert" role="alert">' . KREPM_UI::icon('alert') . '<div><b>' . esc_html__('One thing needs fixing before saving', 'kreebi-product-manager-for-woocommerce') . '</b><p>', KREPM_UI::allowed_html());
            echo isset($anchors[$field]) ? '<a href="#' . esc_attr($anchors[$field]) . '" data-krepm-jump>' . esc_html($error) . '</a>' : esc_html($error);
            echo '</p></div></div>';
        }

        $action = $id ? KREPM_Admin::url(['id' => (string) $id]) : KREPM_Admin::url(['new' => '1']);
        echo '<form method="post" action="' . esc_url($action) . '" class="krepm-form" data-krepm-form' . ($id ? '' : ' data-krepm-new') . '>';
        wp_nonce_field('krepm_save_' . $id);
        echo '<input type="hidden" name="krepm_action" value="save" />';
        echo '<input type="hidden" name="id" value="' . esc_attr((string) $id) . '" />';
        // The sections this form shows; the save handler reads only these.
        $sections = ['short_description', 'sku', 'stock', 'linked', 'attributes'];
        if (current_user_can('assign_product_terms')) {
            $sections[] = 'terms';
        }
        echo '<input type="hidden" name="krepm_sections" value="' . esc_attr(implode(',', $sections)) . '" />';

        echo '<div class="krepm-edit"><div class="krepm-main">';

        // Details.
        echo '<section class="krepm-card krepm-card-pad">';
        echo '<div class="krepm-field"><label class="krepm-label" for="krepm-name">' . esc_html__('Product name', 'kreebi-product-manager-for-woocommerce') . '</label>';
        echo '<input type="text" id="krepm-name" name="name" class="krepm-input is-name' . ('name' === $field ? ' is-error' : '') . '" required value="' . esc_attr((string) $values['name']) . '" placeholder="' . esc_attr__('e.g. Handmade ceramic mug', 'kreebi-product-manager-for-woocommerce') . '" autocomplete="off" data-krepm-name />';
        if ('name' === $field) {
            echo wp_kses('<p class="krepm-err">' . KREPM_UI::icon('alert', 'krepm-i-sm') . esc_html($error) . '</p>', KREPM_UI::allowed_html());
        }
        echo '</div><div class="krepm-field"><label class="krepm-label" for="krepm_description">' . esc_html__('Description', 'kreebi-product-manager-for-woocommerce') . '</label>';
        wp_editor((string) $values['description'], 'krepm_description', [
            'textarea_name' => 'description',
            'media_buttons' => false,
            'textarea_rows' => 12,
        ]);
        echo '</div></section>';

        // Photos.
        echo '<section class="krepm-card krepm-card-pad">';
        echo '<div class="krepm-card-title"><div><h2>' . esc_html__('Photos', 'kreebi-product-manager-for-woocommerce') . '</h2><p>' . esc_html__('The first photo is the main one, shown in your shop. Drag to change the order.', 'kreebi-product-manager-for-woocommerce') . '</p></div></div>';
        self::photos_field((int) $values['image_id'], (array) $values['gallery_ids']);
        echo '</section>';

        // Price.
        echo '<section class="krepm-card krepm-card-pad">';
        echo '<div class="krepm-card-title"><div><h2>' . esc_html__('Price', 'kreebi-product-manager-for-woocommerce') . '</h2>';
        if (!$product || KREPM_Products::has_own_price($product)) {
            echo '<p>' . esc_html__('Leave the sale price empty when the product isn’t on sale.', 'kreebi-product-manager-for-woocommerce') . '</p>';
        }
        echo '</div></div>';
        self::price_fields($product, $values, $field, $error);
        echo '</section>';

        self::more($product, $values, $field, $error);

        echo '</div><aside class="krepm-side">';
        self::status_card($product, $status);
        self::preview_card($product, $values);
        if (in_array('terms', $sections, true)) {
            echo '<section class="krepm-card krepm-card-pad" id="krepm-organize">';
            echo '<div class="krepm-card-title"><div><h2>' . esc_html__('Organize', 'kreebi-product-manager-for-woocommerce') . '</h2><p>' . esc_html__('Help shoppers find it in your shop.', 'kreebi-product-manager-for-woocommerce') . '</p></div></div>';
            if ('terms' === $field) {
                echo wp_kses('<p class="krepm-err">' . KREPM_UI::icon('alert', 'krepm-i-sm') . esc_html($error) . '</p>', KREPM_UI::allowed_html());
            }
            self::terms_fields($values);
            echo '</section>';
        }
        echo '</aside></div>';

        self::savebar($product);
        echo '</form>';
    }

    /**
     * The form's values from the product as saved (or empty, for a new product).
     *
     * @param WC_Product|null $product
     * @return array<string,mixed>
     */
    private static function product_values($product)
    {
        $values = [
            'name' => '',
            'description' => '',
            'regular_price' => '',
            'sale_price' => '',
            'image_id' => 0,
            'gallery_ids' => [],
            'short_description' => '',
            'sku' => '',
            'stock' => ['manage' => false, 'quantity' => '', 'status' => 'instock', 'backorders' => 'no'],
            'upsell_ids' => [],
            'cross_sell_ids' => [],
            'attributes' => [],
            'category_ids' => [],
            'new_category' => '',
            'tags' => [],
        ];
        if (!$product) {
            return $values;
        }
        $values['name'] = $product->get_name('edit');
        $values['description'] = $product->get_description('edit');
        $values['regular_price'] = wc_format_localized_price($product->get_regular_price('edit'));
        $values['sale_price'] = wc_format_localized_price($product->get_sale_price('edit'));
        $values['image_id'] = (int) $product->get_image_id('edit');
        $values['gallery_ids'] = array_map('intval', $product->get_gallery_image_ids('edit'));
        $values['short_description'] = $product->get_short_description('edit');
        $values['sku'] = $product->get_sku('edit');
        $quantity = $product->get_stock_quantity('edit');
        $values['stock'] = [
            'manage' => (bool) $product->get_manage_stock('edit'),
            'quantity' => null === $quantity ? '' : (string) wc_stock_amount($quantity),
            'status' => (string) $product->get_stock_status('edit'),
            'backorders' => (string) $product->get_backorders('edit'),
        ];
        $values['upsell_ids'] = array_map('intval', $product->get_upsell_ids('edit'));
        $values['cross_sell_ids'] = array_map('intval', $product->get_cross_sell_ids('edit'));
        $values['category_ids'] = array_map('intval', $product->get_category_ids('edit'));
        $values['tags'] = [];
        foreach ($product->get_tag_ids('edit') as $tag_id) {
            $tag = get_term((int) $tag_id, 'product_tag');
            if ($tag instanceof WP_Term) {
                $values['tags'][] = $tag->name;
            }
        }
        foreach ($product->get_attributes('edit') as $attribute) {
            if (!$attribute instanceof WC_Product_Attribute) {
                continue;
            }
            if ($attribute->is_taxonomy()) {
                $names = [];
                foreach ($attribute->get_terms() ?: [] as $term) {
                    $names[] = $term->name;
                }
                $values['attributes'][] = ['taxonomy' => $attribute->get_name(), 'name' => '', 'values' => KREPM_Text::join_list($names), 'visible' => $attribute->get_visible()];
            } else {
                $values['attributes'][] = ['taxonomy' => '', 'name' => $attribute->get_name(), 'values' => KREPM_Text::join_list($attribute->get_options()), 'visible' => $attribute->get_visible()];
            }
        }
        return $values;
    }

    /**
     * One photo list: the first is the product photo, the others its gallery. admin.js writes
     * image_id and gallery_ids from the order; without changes they're sent back as they were.
     *
     * @param int $image_id
     * @param int[] $gallery_ids
     */
    private static function photos_field($image_id, array $gallery_ids)
    {
        $photos = [];
        if ($image_id && wp_get_attachment_image_url($image_id, 'thumbnail')) {
            $photos[] = $image_id;
        } else {
            $image_id = 0;
        }
        $kept = [];
        foreach ($gallery_ids as $gid) {
            if (wp_get_attachment_image_url((int) $gid, 'thumbnail')) {
                $photos[] = (int) $gid;
                $kept[] = (int) $gid;
            }
        }
        echo '<div class="krepm-photos" data-krepm-photos data-max="' . esc_attr((string) (KREPM_Text::MAX_GALLERY + 1)) . '">';
        echo '<input type="hidden" name="image_id" value="' . esc_attr($image_id ? (string) $image_id : '') . '" />';
        echo '<input type="hidden" name="gallery_ids" value="' . esc_attr(implode(',', $kept)) . '" />';
        echo '<ul class="krepm-photo-list' . ($image_id ? ' has-main' : '') . ($photos ? '' : ' is-empty') . '">';
        foreach ($photos as $i => $pid) {
            echo wp_kses(self::photo_item($pid, (string) wp_get_attachment_image_url($pid, 0 === $i ? 'medium_large' : 'medium')), KREPM_UI::allowed_html());
        }
        echo wp_kses('<li class="krepm-photo-add-item"><button type="button" class="krepm-photo-add">' . KREPM_UI::icon('upload') . '<span>' . esc_html__('Add photos', 'kreebi-product-manager-for-woocommerce') . '</span><small>' . esc_html__('From your Media Library, or upload new ones', 'kreebi-product-manager-for-woocommerce') . '</small></button></li>', KREPM_UI::allowed_html());
        echo '</ul>';
        echo wp_kses('<template class="krepm-photo-template">' . self::photo_item(0, '') . '</template>', KREPM_UI::allowed_html());
        echo '</div>';
    }

    /**
     * @param int $id
     * @param string $url
     * @return string
     */
    private static function photo_item($id, $url)
    {
        return '<li class="krepm-photo" data-id="' . esc_attr((string) $id) . '" tabindex="0" aria-label="' . esc_attr__('Photo. Use the arrow keys to move it, Delete to remove it.', 'kreebi-product-manager-for-woocommerce') . '">'
            . '<img src="' . esc_url($url) . '" alt="" />'
            . '<span class="krepm-photo-main">' . KREPM_UI::icon('star', 'krepm-i-sm') . esc_html__('Main photo', 'kreebi-product-manager-for-woocommerce') . '</span>'
            . '<span class="krepm-photo-tools">'
            . '<button type="button" class="krepm-photo-make-main" title="' . esc_attr__('Make main photo', 'kreebi-product-manager-for-woocommerce') . '" aria-label="' . esc_attr__('Make main photo', 'kreebi-product-manager-for-woocommerce') . '">' . KREPM_UI::icon('star', 'krepm-i-sm') . '</button>'
            . '<button type="button" class="krepm-photo-remove" title="' . esc_attr__('Remove', 'kreebi-product-manager-for-woocommerce') . '" aria-label="' . esc_attr__('Remove photo', 'kreebi-product-manager-for-woocommerce') . '">' . KREPM_UI::icon('x', 'krepm-i-sm') . '</button>'
            . '</span></li>';
    }

    /**
     * @param WC_Product|null $product
     * @param array<string,mixed> $values
     * @param string $field The field with the mistake.
     * @param string $error
     */
    private static function price_fields($product, array $values, $field, $error)
    {
        if ($product && !KREPM_Products::has_own_price($product)) {
            $price = $product->get_price_html();
            echo wp_kses('<div class="krepm-readonly">' . KREPM_UI::icon('info') . '<div><b class="krepm-price">' . ('' !== $price ? wp_kses_post($price) : '—') . '</b><p>', KREPM_UI::allowed_html());
            /* translators: %s: product type, like "Variable product" */
            echo esc_html(sprintf(__('This is a %s: its prices are set on each option in WooCommerce.', 'kreebi-product-manager-for-woocommerce'), strtolower(self::type_label($product))));
            echo '</p>';
            $wc_url = get_edit_post_link($product->get_id(), 'raw');
            if ($wc_url) {
                echo wp_kses(KREPM_UI::button($wc_url, __('Edit prices in WooCommerce', 'kreebi-product-manager-for-woocommerce'), 'gear', 'is-sm'), KREPM_UI::allowed_html());
            }
            echo '</div></div>';
            return;
        }

        $symbol = html_entity_decode(get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8');
        // WooCommerce › Settings › Currency position: left, right, left_space or right_space.
        $symbol_right = 0 === strpos((string) get_option('woocommerce_currency_pos', 'left'), 'right');
        $example = '19' . wc_get_price_decimal_separator() . '99';
        echo '<div class="krepm-row">';
        foreach (['regular_price' => __('Regular price', 'kreebi-product-manager-for-woocommerce'), 'sale_price' => __('Sale price', 'kreebi-product-manager-for-woocommerce')] as $key => $label) {
            $id = 'krepm-' . str_replace('_', '-', $key);
            echo '<div class="krepm-field"><label class="krepm-label" for="' . esc_attr($id) . '">' . esc_html($label);
            if ('sale_price' === $key) {
                echo ' <span class="krepm-opt">' . esc_html__('optional', 'kreebi-product-manager-for-woocommerce') . '</span>';
            }
            echo '</label>';
            $symbol_html = '<span class="krepm-symbol" aria-hidden="true">' . esc_html($symbol) . '</span>';
            echo '<div class="krepm-money' . ($symbol_right ? ' is-right' : '') . ($key === $field ? ' is-error' : '') . '">';
            echo wp_kses($symbol_right ? '' : $symbol_html, KREPM_UI::allowed_html());
            echo '<input type="text" inputmode="decimal" id="' . esc_attr($id) . '" name="' . esc_attr($key) . '" value="' . esc_attr((string) $values[$key]) . '" placeholder="' . esc_attr('regular_price' === $key ? $example : '') . '" autocomplete="off" data-krepm-' . esc_attr('regular_price' === $key ? 'regular' : 'sale') . ' />';
            echo wp_kses($symbol_right ? $symbol_html : '', KREPM_UI::allowed_html());
            echo '</div>';
            if ($key === $field) {
                echo wp_kses('<p class="krepm-err" data-krepm-server-error>' . KREPM_UI::icon('alert', 'krepm-i-sm') . esc_html($error) . '</p>', KREPM_UI::allowed_html());
            } elseif ('sale_price' === $key) {
                echo wp_kses('<p class="krepm-err" data-krepm-sale-error hidden>' . KREPM_UI::icon('alert', 'krepm-i-sm') . '<span></span></p>', KREPM_UI::allowed_html());
            }
            echo '</div>';
        }
        echo '</div>';
        echo '<div class="krepm-price-preview" data-krepm-price-preview hidden></div>';

        if ($product && ($product->get_date_on_sale_from('edit') || $product->get_date_on_sale_to('edit'))) {
            echo wp_kses('<p class="krepm-note">' . KREPM_UI::icon('info', 'krepm-i-sm') . esc_html__('This product has sale dates set in WooCommerce; the sale price only applies between them.', 'kreebi-product-manager-for-woocommerce') . '</p>', KREPM_UI::allowed_html());
        }
    }

    /**
     * "More details": short description, inventory, attributes, linked products, as tabs.
     * Without JavaScript the four panels show one under the other.
     *
     * @param WC_Product|null $product
     * @param array<string,mixed> $values
     * @param string $field The field with the mistake.
     * @param string $error
     */
    private static function more($product, array $values, $field, $error)
    {
        $tabs = [
            'short' => ['text', __('Short description', 'kreebi-product-manager-for-woocommerce')],
            'inventory' => ['warehouse', __('Inventory', 'kreebi-product-manager-for-woocommerce')],
            'attributes' => ['layers', __('Attributes', 'kreebi-product-manager-for-woocommerce')],
            'linked' => ['link', __('Linked products', 'kreebi-product-manager-for-woocommerce')],
        ];
        // The tab with the mistake opens; otherwise admin.js opens the one used last.
        $active = isset($tabs[$field]) ? $field : 'short';
        echo '<section class="krepm-card krepm-more" data-krepm-tabs' . (isset($tabs[$field]) ? ' data-forced="1"' : '') . '>';
        echo '<div class="krepm-tabs" role="tablist" aria-label="' . esc_attr__('More details', 'kreebi-product-manager-for-woocommerce') . '">';
        foreach ($tabs as $key => $tab) {
            echo wp_kses(sprintf(
                '<button type="button" role="tab" class="krepm-tab%1$s%2$s" id="krepm-tab-%3$s" data-tab="%3$s" aria-controls="krepm-panel-%3$s" aria-selected="%4$s">%5$s%6$s<span class="krepm-tab-dot"></span></button>',
                $key === $active ? ' is-on' : '',
                $key === $field ? ' is-bad' : '',
                esc_attr($key),
                $key === $active ? 'true' : 'false',
                KREPM_UI::icon($tab[0], 'krepm-i-sm'),
                esc_html($tab[1])
            ), KREPM_UI::allowed_html());
        }
        echo '</div>';
        foreach ($tabs as $key => $tab) {
            echo '<div class="krepm-panel' . ($key === $active ? ' is-on' : '') . '" id="krepm-panel-' . esc_attr($key) . '" role="tabpanel" aria-labelledby="krepm-tab-' . esc_attr($key) . '" data-panel="' . esc_attr($key) . '">';
            echo '<h3 class="krepm-panel-title">' . esc_html($tab[1]) . '</h3>';
            if ($key === $field) {
                echo wp_kses('<p class="krepm-err">' . KREPM_UI::icon('alert', 'krepm-i-sm') . esc_html($error) . '</p>', KREPM_UI::allowed_html());
            }
            if ('short' === $key) {
                echo '<p class="krepm-help is-top">' . esc_html__('A sentence or two shown next to the price on the product page.', 'kreebi-product-manager-for-woocommerce') . '</p>';
                echo '<label class="screen-reader-text" for="krepm_short_description">' . esc_html__('Short description', 'kreebi-product-manager-for-woocommerce') . '</label>';
                wp_editor((string) $values['short_description'], 'krepm_short_description', [
                    'textarea_name' => 'short_description',
                    'media_buttons' => false,
                    'textarea_rows' => 5,
                    'teeny' => true,
                ]);
            } elseif ('inventory' === $key) {
                self::inventory_fields($product, $values);
            } elseif ('attributes' === $key) {
                self::attribute_fields($product, $values);
            } else {
                self::linked_fields($product, $values);
            }
            echo '</div>';
        }
        echo '</section>';
    }

    /**
     * @param WC_Product|null $product
     * @param array<string,mixed> $values
     */
    private static function inventory_fields($product, array $values)
    {
        $stock = (array) $values['stock'];
        echo '<div class="krepm-field"><label class="krepm-label" for="krepm-sku">' . esc_html__('SKU', 'kreebi-product-manager-for-woocommerce') . ' <span class="krepm-opt">' . esc_html__('optional', 'kreebi-product-manager-for-woocommerce') . '</span></label>';
        echo '<input type="text" id="krepm-sku" name="sku" class="krepm-input is-short" value="' . esc_attr((string) $values['sku']) . '" autocomplete="off" placeholder="' . esc_attr__('e.g. MUG-001', 'kreebi-product-manager-for-woocommerce') . '" data-krepm-sku />';
        echo '<p class="krepm-help">' . esc_html__('Your own product code. Each product needs a different one.', 'kreebi-product-manager-for-woocommerce') . '</p></div>';

        if ($product && !KREPM_Products::has_own_stock($product)) {
            echo wp_kses('<div class="krepm-readonly">' . KREPM_UI::icon('info') . '<div><p>' . esc_html__('Stock for this type of product is managed in WooCommerce.', 'kreebi-product-manager-for-woocommerce') . '</p></div></div>', KREPM_UI::allowed_html());
            return;
        }

        $manage = !empty($stock['manage']);
        echo '<label class="krepm-switch"><input type="checkbox" name="manage_stock" value="1" data-krepm-manage-stock' . checked($manage, true, false) . ' /><span class="krepm-track"></span>';
        echo '<span><b>' . esc_html__('Track stock quantity', 'kreebi-product-manager-for-woocommerce') . '</b><small>' . esc_html__('WooCommerce counts down with each order and marks the product out of stock at zero.', 'kreebi-product-manager-for-woocommerce') . '</small></span></label>';

        echo '<div data-krepm-stock="managed"' . ($manage ? '' : ' hidden') . '>';
        echo '<div class="krepm-field"><label class="krepm-label" for="krepm-stock-quantity">' . esc_html__('Quantity in stock', 'kreebi-product-manager-for-woocommerce') . '</label>';
        echo wp_kses('<div class="krepm-stepper"><button type="button" data-step="-1" aria-label="' . esc_attr__('One less', 'kreebi-product-manager-for-woocommerce') . '">' . KREPM_UI::icon('minus', 'krepm-i-sm') . '</button>', KREPM_UI::allowed_html());
        echo '<input type="number" step="1" id="krepm-stock-quantity" name="stock_quantity" value="' . esc_attr((string) $stock['quantity']) . '" />';
        echo wp_kses('<button type="button" data-step="1" aria-label="' . esc_attr__('One more', 'kreebi-product-manager-for-woocommerce') . '">' . KREPM_UI::icon('plus', 'krepm-i-sm') . '</button></div></div>', KREPM_UI::allowed_html());
        $backorder_labels = [
            'no' => __('Stop selling', 'kreebi-product-manager-for-woocommerce'),
            'notify' => __('Keep selling, tell the shopper', 'kreebi-product-manager-for-woocommerce'),
            'yes' => __('Keep selling', 'kreebi-product-manager-for-woocommerce'),
        ];
        $backorders = [];
        foreach (wc_get_product_backorder_options() as $key => $label) {
            $backorders[$key] = isset($backorder_labels[$key]) ? $backorder_labels[$key] : $label;
        }
        echo '<fieldset class="krepm-field"><legend class="krepm-label">' . esc_html__('When it runs out', 'kreebi-product-manager-for-woocommerce') . '</legend>';
        echo wp_kses(self::choices('backorders', $backorders, (string) $stock['backorders']) . '</fieldset></div>', KREPM_UI::allowed_html());

        echo '<fieldset class="krepm-field" data-krepm-stock="status"' . ($manage ? ' hidden' : '') . '><legend class="krepm-label">' . esc_html__('Stock status', 'kreebi-product-manager-for-woocommerce') . '</legend>';
        echo wp_kses(self::choices('stock_status', wc_get_product_stock_status_options(), (string) $stock['status']) . '</fieldset>', KREPM_UI::allowed_html());
    }

    /**
     * Radio buttons drawn as cards.
     *
     * @param string $name
     * @param array<string,string> $options
     * @param string $current
     * @return string
     */
    private static function choices($name, array $options, $current)
    {
        $html = '<div class="krepm-choices">';
        foreach ($options as $key => $label) {
            $html .= '<label class="krepm-choice"><input type="radio" name="' . esc_attr($name) . '" value="' . esc_attr((string) $key) . '"' . checked($current, (string) $key, false) . ' /><span class="krepm-ring"></span>' . esc_html($label) . '</label>';
        }
        return $html . '</div>';
    }

    /**
     * Attributes as cards: a store attribute (its name, a badge) or a custom one (a name field),
     * values (chips with admin.js), and "Show on product page".
     *
     * @param WC_Product|null $product
     * @param array<string,mixed> $values
     */
    private static function attribute_fields($product, array $values)
    {
        if ($product && !KREPM_Products::has_editable_attributes($product)) {
            // Variable products: attributes also make the variations, so they stay in WooCommerce.
            if ($values['attributes']) {
                echo '<ul class="krepm-attr-list">';
                foreach ((array) $values['attributes'] as $row) {
                    $label = '' !== $row['taxonomy'] ? wc_attribute_label($row['taxonomy']) : $row['name'];
                    echo '<li><b>' . esc_html($label) . '</b><span>' . esc_html($row['values']) . '</span></li>';
                }
                echo '</ul>';
            }
            echo wp_kses('<div class="krepm-readonly">' . KREPM_UI::icon('info') . '<div><p>' . esc_html__('This product’s attributes also make its variations, so they’re edited in WooCommerce.', 'kreebi-product-manager-for-woocommerce') . '</p></div></div>', KREPM_UI::allowed_html());
            return;
        }

        // The store's attributes, with up to 100 of their values each, for the "+ Color" buttons
        // and value suggestions.
        $store = [];
        $labels = [];
        foreach (function_exists('wc_get_attribute_taxonomies') ? wc_get_attribute_taxonomies() : [] as $tax) {
            $taxonomy = wc_attribute_taxonomy_name($tax->attribute_name);
            $label = $tax->attribute_label ? $tax->attribute_label : $tax->attribute_name;
            $labels[$taxonomy] = $label;
            $terms = taxonomy_exists($taxonomy) ? get_terms(['taxonomy' => $taxonomy, 'hide_empty' => false, 'fields' => 'names', 'number' => 100, 'orderby' => 'name']) : [];
            $store[] = ['tax' => $taxonomy, 'label' => html_entity_decode((string) $label, ENT_QUOTES, 'UTF-8'), 'values' => is_array($terms) ? array_values(array_map('strval', $terms)) : []];
        }

        $rows = (array) $values['attributes'];
        echo '<div class="krepm-attrs" data-krepm-attrs data-next="' . esc_attr((string) count($rows)) . '" data-store="' . esc_attr((string) wp_json_encode($store)) . '">';
        echo '<p class="krepm-help is-top">' . esc_html__('Details like material or size. Shoppers see them under “Additional information” on the product page.', 'kreebi-product-manager-for-woocommerce') . '</p>';
        echo wp_kses('<div class="krepm-attr-empty"' . ($rows ? ' hidden' : '') . '><span class="krepm-attr-empty-icon">' . KREPM_UI::icon('layers') . '</span>', KREPM_UI::allowed_html());
        echo '<h4>' . esc_html__('No attributes yet', 'kreebi-product-manager-for-woocommerce') . '</h4>';
        echo '<p>' . esc_html__('Add details like material, size or color.', 'kreebi-product-manager-for-woocommerce') . '</p><div class="krepm-pills" data-krepm-attr-pills></div></div>';
        echo '<div class="krepm-attr-cards">';
        $i = 0;
        foreach ($rows as $row) {
            self::attribute_card((string) $i++, $row, $labels);
        }
        echo '</div>';
        echo wp_kses('<div class="krepm-attr-add"' . ($rows ? '' : ' hidden') . '><span>' . KREPM_UI::icon('plus', 'krepm-i-sm') . esc_html__('Add', 'kreebi-product-manager-for-woocommerce') . '</span><div class="krepm-pills" data-krepm-attr-pills></div></div>', KREPM_UI::allowed_html());
        echo '<div class="krepm-attr-preview" data-krepm-attr-preview hidden></div>';
        echo '<template class="krepm-attr-template">';
        self::attribute_card('__i__', ['taxonomy' => '', 'name' => '', 'values' => '', 'visible' => true], $labels);
        echo '</template>';
        echo '</div>';
    }

    /**
     * @param string $i Row index in the posted array.
     * @param array<string,mixed> $row
     * @param array<string,string> $labels Store attribute taxonomy → label.
     */
    private static function attribute_card($i, array $row, array $labels)
    {
        $base = 'attributes[' . $i . ']';
        $taxonomy = isset($row['taxonomy']) && isset($labels[$row['taxonomy']]) ? (string) $row['taxonomy'] : '';
        $store = '' !== $taxonomy;
        $visible = !empty($row['visible']);
        echo '<div class="krepm-attr-card' . ($visible ? '' : ' is-off') . '" data-krepm-attr>';
        echo '<input type="hidden" class="krepm-attr-tax" name="' . esc_attr($base . '[taxonomy]') . '" value="' . esc_attr($taxonomy) . '" />';
        echo '<div class="krepm-attr-head"><div class="krepm-attr-name">';
        echo '<span class="krepm-attr-title"' . ($store ? '' : ' hidden') . '>' . esc_html($store ? $labels[$taxonomy] : '') . '</span>';
        echo '<span class="krepm-tag is-store"' . ($store ? '' : ' hidden') . ' title="' . esc_attr__('Shared by all products in your store', 'kreebi-product-manager-for-woocommerce') . '">' . esc_html__('Store attribute', 'kreebi-product-manager-for-woocommerce') . '</span>';
        echo '<input type="text" class="krepm-input krepm-attr-name-input" name="' . esc_attr($base . '[name]') . '" value="' . esc_attr(isset($row['name']) ? (string) $row['name'] : '') . '" placeholder="' . esc_attr__('Name, e.g. Capacity', 'kreebi-product-manager-for-woocommerce') . '" aria-label="' . esc_attr__('Attribute name', 'kreebi-product-manager-for-woocommerce') . '" autocomplete="off"' . ($store ? ' hidden' : '') . ' />';
        echo '</div>';
        echo '<label class="krepm-mini-switch"><input type="checkbox" name="' . esc_attr($base . '[visible]') . '" value="1"' . checked($visible, true, false) . ' /><span class="krepm-track"></span><span>' . esc_html__('Show on product page', 'kreebi-product-manager-for-woocommerce') . '</span></label>';
        echo wp_kses('<button type="button" class="krepm-icon-btn is-danger krepm-attr-remove" title="' . esc_attr__('Remove attribute', 'kreebi-product-manager-for-woocommerce') . '"><span class="screen-reader-text">' . esc_html__('Remove attribute', 'kreebi-product-manager-for-woocommerce') . '</span>' . KREPM_UI::icon('trash', 'krepm-i-sm') . '</button>', KREPM_UI::allowed_html());
        echo '</div><div class="krepm-attr-body">';
        echo '<div class="krepm-attr-hint" hidden></div>';
        echo '<label class="krepm-label is-sm" for="' . esc_attr('krepm-attr-values-' . $i) . '">' . esc_html__('Values', 'kreebi-product-manager-for-woocommerce') . '</label>';
        echo '<input type="text" id="' . esc_attr('krepm-attr-values-' . $i) . '" class="krepm-input krepm-attr-values" name="' . esc_attr($base . '[values]') . '" value="' . esc_attr(isset($row['values']) ? (string) $row['values'] : '') . '" placeholder="' . esc_attr__('Values, e.g. Small, Large', 'kreebi-product-manager-for-woocommerce') . '" autocomplete="off" />';
        echo '<div class="krepm-attr-sugg" hidden></div>';
        echo '<p class="krepm-help krepm-attr-help">' . esc_html__('Separate values with commas, like “Small, Medium, Large”.', 'kreebi-product-manager-for-woocommerce') . '</p>';
        echo '</div></div>';
    }

    /**
     * Upsells and cross-sells, with WooCommerce's own product search box.
     *
     * @param WC_Product|null $product
     * @param array<string,mixed> $values
     */
    private static function linked_fields($product, array $values)
    {
        $fields = [
            'upsell_ids' => [__('Upsells', 'kreebi-product-manager-for-woocommerce'), __('Shown on this product’s page as “You may also like…”.', 'kreebi-product-manager-for-woocommerce')],
        ];
        if (!$product || KREPM_Products::has_cross_sells($product)) {
            $fields['cross_sell_ids'] = [__('Cross-sells', 'kreebi-product-manager-for-woocommerce'), __('Suggested in the cart when this product is in it.', 'kreebi-product-manager-for-woocommerce')];
        }
        foreach ($fields as $key => $text) {
            $id = 'krepm-' . str_replace('_', '-', $key);
            echo '<div class="krepm-field" data-krepm-linked><label class="krepm-label" for="' . esc_attr($id) . '">' . esc_html($text[0]) . '</label>';
            echo '<select id="' . esc_attr($id) . '" class="wc-product-search" multiple="multiple" style="width:100%" name="' . esc_attr($key) . '[]" data-placeholder="' . esc_attr__('Search for a product…', 'kreebi-product-manager-for-woocommerce') . '" data-action="woocommerce_json_search_products_and_variations" data-exclude="' . esc_attr($product ? (string) $product->get_id() : '') . '">';
            foreach ((array) $values[$key] as $linked_id) {
                $linked = wc_get_product((int) $linked_id);
                if ($linked) {
                    echo '<option value="' . esc_attr((string) $linked->get_id()) . '" selected="selected">' . esc_html(wp_strip_all_tags(html_entity_decode($linked->get_formatted_name(), ENT_QUOTES, 'UTF-8'))) . '</option>';
                }
            }
            echo '</select>';
            echo '<p class="krepm-help">' . esc_html($text[1]) . '</p></div>';
        }
    }

    /**
     * Status, what it means, and links to the product's page, WooCommerce's editor and the trash.
     *
     * @param WC_Product|null $product
     * @param string $status
     */
    private static function status_card($product, $status)
    {
        $help = [
            'new' => __('Save it as a draft to finish later, or publish it to your shop.', 'kreebi-product-manager-for-woocommerce'),
            'draft' => __('Not in your shop yet. Publish it when it’s ready.', 'kreebi-product-manager-for-woocommerce'),
            'pending' => __('Waiting for a shop manager to publish it.', 'kreebi-product-manager-for-woocommerce'),
            'publish' => __('Live in your shop. Shoppers can find and buy it.', 'kreebi-product-manager-for-woocommerce'),
            'private' => __('Only shop staff who are logged in can see it.', 'kreebi-product-manager-for-woocommerce'),
            'future' => __('Scheduled to go live later.', 'kreebi-product-manager-for-woocommerce'),
        ];
        echo '<section class="krepm-card krepm-card-pad">';
        echo wp_kses('<div class="krepm-status-row"><h2>' . esc_html__('Status', 'kreebi-product-manager-for-woocommerce') . '</h2>' . KREPM_UI::product_badge($status) . '</div>', KREPM_UI::allowed_html());
        if (isset($help[$status])) {
            echo '<p class="krepm-help">' . esc_html($help[$status]) . '</p>';
        }
        if ($product) {
            $id = $product->get_id();
            echo '<div class="krepm-side-links">';
            $view = self::view_target($product);
            if ($view) {
                echo wp_kses('<a href="' . esc_url($view['url']) . '" target="_blank" rel="noopener">' . KREPM_UI::icon('eye', 'krepm-i-sm')
                    . esc_html($view['published'] ? __('View in your shop', 'kreebi-product-manager-for-woocommerce') : __('Preview', 'kreebi-product-manager-for-woocommerce'))
                    . '<span class="screen-reader-text"> ' . esc_html__('(opens in a new tab)', 'kreebi-product-manager-for-woocommerce') . '</span>' . KREPM_UI::icon('ext', 'krepm-i-sm krepm-ext') . '</a>', KREPM_UI::allowed_html());
            }
            $wc_url = get_edit_post_link($id, 'raw');
            if ($wc_url) {
                echo wp_kses('<a href="' . esc_url($wc_url) . '">' . KREPM_UI::icon('gear', 'krepm-i-sm') . esc_html__('More settings in WooCommerce', 'kreebi-product-manager-for-woocommerce') . '</a>', KREPM_UI::allowed_html());
            }
            if (current_user_can('delete_product', $id)) {
                echo wp_kses(self::trash_link($id, '' !== $product->get_name() ? $product->get_name() : __('(no name)', 'kreebi-product-manager-for-woocommerce')), KREPM_UI::allowed_html());
            }
            echo '</div>';
        }
        echo '</section>';
    }

    /**
     * How the product looks in the shop; admin.js keeps it in step with the form.
     *
     * @param WC_Product|null $product
     * @param array<string,mixed> $values
     */
    private static function preview_card($product, array $values)
    {
        $own = !$product || KREPM_Products::has_own_price($product);
        $image = (int) $values['image_id'];
        if (!$image && $values['gallery_ids']) {
            $image = (int) reset($values['gallery_ids']);
        }
        $name = trim((string) $values['name']);
        $button = $own ? __('Add to cart', 'kreebi-product-manager-for-woocommerce') : ($product->is_type('variable') ? __('Select options', 'kreebi-product-manager-for-woocommerce') : __('View products', 'kreebi-product-manager-for-woocommerce'));
        echo '<section class="krepm-card krepm-card-pad">';
        echo '<div class="krepm-card-title"><div><h2>' . esc_html__('Shop preview', 'kreebi-product-manager-for-woocommerce') . '</h2><p>' . esc_html__('How it looks in your shop.', 'kreebi-product-manager-for-woocommerce') . '</p></div></div>';
        echo '<div class="krepm-preview" data-krepm-preview data-own-price="' . ($own ? '1' : '0') . '">';
        echo wp_kses('<div class="krepm-preview-photo">' . self::photo($image, 'medium') . '<span class="krepm-preview-sale"' . ($product && $product->is_on_sale('edit') ? '' : ' hidden') . '>' . esc_html__('Sale!', 'kreebi-product-manager-for-woocommerce') . '</span></div>', KREPM_UI::allowed_html());
        echo '<div class="krepm-preview-body"><h3 class="krepm-preview-name' . ('' === $name ? ' is-empty' : '') . '" data-placeholder="' . esc_attr__('Product name', 'kreebi-product-manager-for-woocommerce') . '">' . esc_html('' !== $name ? $name : __('Product name', 'kreebi-product-manager-for-woocommerce')) . '</h3>';
        echo '<span class="krepm-price krepm-preview-price">' . ($product ? wp_kses_post($product->get_price_html()) : '') . '</span>';
        echo '<span class="krepm-preview-btn">' . esc_html($button) . '</span></div>';
        echo '</div></section>';
    }

    /**
     * Categories (a checklist, a filter box, one new category) and tags.
     *
     * @param array<string,mixed> $values
     */
    private static function terms_fields(array $values)
    {
        echo '<div class="krepm-field"><span class="krepm-label" id="krepm-categories-label">' . esc_html__('Categories', 'kreebi-product-manager-for-woocommerce') . '</span>';
        $count = (int) wp_count_terms(['taxonomy' => 'product_cat', 'hide_empty' => false]);
        if ($count > 0) {
            if ($count > 6) {
                echo wp_kses('<div class="krepm-cat-search"><label class="screen-reader-text" for="krepm-cat-filter">' . esc_html__('Find a category', 'kreebi-product-manager-for-woocommerce') . '</label>' . KREPM_UI::icon('search', 'krepm-i-sm'), KREPM_UI::allowed_html());
                echo '<input type="search" id="krepm-cat-filter" class="krepm-input" placeholder="' . esc_attr__('Find a category…', 'kreebi-product-manager-for-woocommerce') . '" data-krepm-cat-filter autocomplete="off" /></div>';
            }
            echo '<div class="krepm-cats" role="group" aria-labelledby="krepm-categories-label"><ul>';
            wp_terms_checklist(0, [
                'taxonomy' => 'product_cat',
                'selected_cats' => array_map('intval', (array) $values['category_ids']),
                'checked_ontop' => false,
            ]);
            echo '</ul><p class="krepm-help" data-krepm-cat-none hidden>' . esc_html__('No category matches.', 'kreebi-product-manager-for-woocommerce') . '</p></div>';
        }
        if (KREPM_Admin::can_create_terms('product_cat')) {
            $typed = (string) $values['new_category'];
            echo wp_kses('<button type="button" class="krepm-link-btn" data-krepm-new-cat-open hidden>' . KREPM_UI::icon('plus', 'krepm-i-sm') . esc_html__('New category', 'kreebi-product-manager-for-woocommerce') . '</button>', KREPM_UI::allowed_html());
            echo '<div class="krepm-new-cat" data-krepm-new-cat data-typed="' . ('' !== $typed ? '1' : '0') . '"><label class="screen-reader-text" for="krepm-new-category">' . esc_html__('New category', 'kreebi-product-manager-for-woocommerce') . '</label>';
            echo '<input type="text" id="krepm-new-category" name="new_category" class="krepm-input" value="' . esc_attr($typed) . '" placeholder="' . esc_attr__('New category name', 'kreebi-product-manager-for-woocommerce') . '" />';
            echo '<p class="krepm-help">' . esc_html__('Added to your store when you save.', 'kreebi-product-manager-for-woocommerce') . '</p></div>';
        } elseif (0 === $count) {
            echo '<p class="krepm-help">' . esc_html__('No categories yet.', 'kreebi-product-manager-for-woocommerce') . '</p>';
        }
        echo '</div>';

        // Tags: the product's tags and the store's others to pick from; new ones can be typed.
        $selected = array_map('strval', (array) $values['tags']);
        $all = get_terms(['taxonomy' => 'product_tag', 'hide_empty' => false, 'fields' => 'names', 'number' => 500, 'orderby' => 'name']);
        $options = array_values(array_unique(array_merge($selected, is_array($all) ? array_map('strval', $all) : [])));
        echo '<div class="krepm-field"><label class="krepm-label" for="krepm-tags">' . esc_html__('Tags', 'kreebi-product-manager-for-woocommerce') . '</label>';
        $new_tags = KREPM_Admin::can_create_terms('product_tag');
        echo '<select id="krepm-tags" name="tags[]" multiple="multiple" class="krepm-tags" style="width:100%" data-new-tags="' . ($new_tags ? '1' : '0') . '" data-placeholder="' . esc_attr($new_tags ? __('Add tags…', 'kreebi-product-manager-for-woocommerce') : __('Pick tags…', 'kreebi-product-manager-for-woocommerce')) . '">';
        foreach ($options as $tag) {
            echo '<option value="' . esc_attr($tag) . '"' . (in_array($tag, $selected, true) ? ' selected="selected"' : '') . '>' . esc_html($tag) . '</option>';
        }
        echo '</select>';
        if ($new_tags) {
            echo '<p class="krepm-help">' . esc_html__('Type a tag and press Enter. New tags are added to your store.', 'kreebi-product-manager-for-woocommerce') . '</p>';
        }
        echo '</div>';
    }

    /**
     * The bar at the bottom: whether there are unsaved changes, Discard, and the save buttons.
     *
     * @param WC_Product|null $product
     */
    private static function savebar($product)
    {
        $status = $product ? $product->get_status() : 'new';
        $publish_label = current_user_can('publish_products') ? __('Publish', 'kreebi-product-manager-for-woocommerce') : __('Submit for review', 'kreebi-product-manager-for-woocommerce');

        echo '<div class="krepm-savebar" data-krepm-savebar><div class="krepm-savebar-in">';
        echo '<div class="krepm-savebar-state" data-krepm-save-state data-saved="' . esc_attr__('All changes saved', 'kreebi-product-manager-for-woocommerce') . '" data-dirty="' . esc_attr__('Unsaved changes', 'kreebi-product-manager-for-woocommerce') . '">';
        if (!$product) {
            echo '<span>' . esc_html__('New products are added as simple products.', 'kreebi-product-manager-for-woocommerce') . '</span>';
        }
        echo '</div>';
        if ($product) {
            echo wp_kses('<button type="button" class="krepm-btn is-ghost" data-krepm-discard hidden>' . KREPM_UI::icon('undo', 'krepm-i-sm') . esc_html__('Discard', 'kreebi-product-manager-for-woocommerce') . '</button>', KREPM_UI::allowed_html());
        }
        if ('new' === $status || 'draft' === $status || 'pending' === $status) {
            echo '<button type="submit" name="krepm_status" value="draft" class="krepm-btn">' . esc_html__('Save draft', 'kreebi-product-manager-for-woocommerce') . '</button>';
            echo wp_kses('<button type="submit" name="krepm_status" value="publish" class="krepm-btn is-primary" data-krepm-primary>' . KREPM_UI::icon('check', 'krepm-i-sm') . esc_html($publish_label) . '</button>', KREPM_UI::allowed_html());
        } else {
            if ('publish' === $status) {
                echo '<button type="submit" name="krepm_status" value="draft" class="krepm-btn is-ghost">' . esc_html__('Switch to draft', 'kreebi-product-manager-for-woocommerce') . '</button>';
            }
            echo '<button type="submit" name="krepm_status" value="keep" class="krepm-btn is-primary" data-krepm-primary>' . esc_html__('Save changes', 'kreebi-product-manager-for-woocommerce') . '</button>';
        }
        echo '</div></div>';
    }
}
