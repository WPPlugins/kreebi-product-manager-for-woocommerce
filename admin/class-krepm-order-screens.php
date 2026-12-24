<?php
/**
 * The order screens: orders list (with the shop setup checklist) and one order (items, activity,
 * status, customer, address). Status changes and notes are handled earlier, in
 * KREPM_Admin::handle_orders(). Refunds and everything else stay in WooCommerce's order editor.
 *
 * Every echo is escaped late: text with esc_html()/esc_attr(), HTML with wp_kses() and
 * KREPM_UI::allowed_html().
 */

if (!defined('ABSPATH')) {
    exit;
}

class KREPM_Order_Screens
{
    public static function render()
    {
        if (!current_user_can(KREPM_Admin::ORDERS_CAP)) {
            wp_die(esc_html__('You are not allowed to manage orders.', 'kreebi-product-manager-for-woocommerce'));
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen routing.
        $id = isset($_GET['id']) ? absint(wp_unslash($_GET['id'])) : 0;

        echo '<div class="wrap krepm">';
        if ($id) {
            $order = KREPM_Orders::get($id);
            if (!$order || !KREPM_Orders::can_edit($order)) {
                echo wp_kses(KREPM_UI::header(__('Order not found', 'kreebi-product-manager-for-woocommerce'), ['back' => [KREPM_Admin::orders_url(), __('Orders', 'kreebi-product-manager-for-woocommerce')]]), KREPM_UI::allowed_html());
                echo wp_kses('<div class="krepm-card krepm-empty">' . KREPM_UI::icon('alert') . '<h2>' . esc_html__('This order isn’t here', 'kreebi-product-manager-for-woocommerce') . '</h2>', KREPM_UI::allowed_html());
                echo '<p>' . esc_html__('It doesn’t exist, it’s in the trash, or you can’t edit it.', 'kreebi-product-manager-for-woocommerce') . '</p>';
                echo wp_kses(KREPM_UI::button(KREPM_Admin::orders_url(), __('Back to orders', 'kreebi-product-manager-for-woocommerce')) . '</div>', KREPM_UI::allowed_html());
            } else {
                self::order($order);
            }
        } else {
            self::orders_list();
        }
        echo '<div class="krepm-toasts" aria-live="polite"></div></div>';
    }

    /* Shared pieces ------------------------------------------------------------------------- */

    /**
     * The message after a redirect (?krepm_notice=…&order=N), as a toast. Only fixed texts.
     */
    private static function notice()
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- picks one of the fixed messages below.
        $key = isset($_GET['krepm_notice']) ? sanitize_key(wp_unslash($_GET['krepm_notice'])) : '';
        $order_id = isset($_GET['order']) ? absint(wp_unslash($_GET['order'])) : 0;
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        $order = $order_id ? KREPM_Orders::get($order_id) : null;
        $number = $order ? $order->get_order_number() : '';
        $text = '';
        $type = 'success';
        if ('status_same' === $key || 'status_error' === $key) {
            $type = 'error';
            $text = 'status_same' === $key
                ? __('The order already has that status.', 'kreebi-product-manager-for-woocommerce')
                : __('The status could not be changed. Please try again.', 'kreebi-product-manager-for-woocommerce');
        } elseif (0 === strpos($key, 'set_') && $order) {
            $status = substr($key, 4);
            if (array_key_exists($status, KREPM_Orders::statuses())) {
                /* translators: 1: order number, 2: status name, like "Completed" */
                $text = sprintf(__('Order #%1$s is now %2$s.', 'kreebi-product-manager-for-woocommerce'), $number, wc_get_order_status_name($status));
                $email = 'completed' === $status ? 'completed' : ('processing' === $status ? 'processing' : '');
                if ('' !== $email && KREPM_Setup::email_on($email)) {
                    $text .= ' ' . ('completed' === $status
                        ? __('The customer gets an email that it’s on the way.', 'kreebi-product-manager-for-woocommerce')
                        : __('The customer gets an order confirmation email.', 'kreebi-product-manager-for-woocommerce'));
                }
            }
        } elseif ('note_added' === $key) {
            $text = __('Note added.', 'kreebi-product-manager-for-woocommerce');
        } elseif ('note_sent' === $key) {
            $text = KREPM_Setup::email_on('note')
                ? __('Note added and emailed to the customer.', 'kreebi-product-manager-for-woocommerce')
                : __('Note added. It wasn’t emailed: the “Customer note” email is turned off.', 'kreebi-product-manager-for-woocommerce');
        } elseif ('note_empty' === $key) {
            $type = 'error';
            $text = __('Write a note first.', 'kreebi-product-manager-for-woocommerce');
        }
        if ('' !== $text) {
            echo wp_kses(KREPM_UI::toast($type, $text), KREPM_UI::allowed_html());
        }
    }

    /**
     * "12 min ago", "Today, 2:30 pm", "Yesterday, 9:10 am", "Dec 3".
     *
     * @param int $timestamp UTC.
     * @return string
     */
    private static function when($timestamp)
    {
        if (!$timestamp) {
            return '—';
        }
        $now = time();
        if ($now - $timestamp < HOUR_IN_SECONDS && $now >= $timestamp) {
            /* translators: %s: time difference, like "12 mins" */
            return sprintf(__('%s ago', 'kreebi-product-manager-for-woocommerce'), human_time_diff($timestamp, $now));
        }
        $time = wp_date((string) get_option('time_format'), $timestamp);
        $day = wp_date('Y-m-d', $timestamp);
        if (wp_date('Y-m-d', $now) === $day) {
            /* translators: %s: a time, like 2:30 pm */
            return sprintf(__('Today, %s', 'kreebi-product-manager-for-woocommerce'), $time);
        }
        if (wp_date('Y-m-d', $now - DAY_IN_SECONDS) === $day) {
            /* translators: %s: a time, like 2:30 pm */
            return sprintf(__('Yesterday, %s', 'kreebi-product-manager-for-woocommerce'), $time);
        }
        return wp_date(_x('M j', 'short date in the orders list', 'kreebi-product-manager-for-woocommerce'), $timestamp);
    }

    /**
     * @param int $timestamp UTC.
     * @return string
     */
    private static function full_date($timestamp)
    {
        /* translators: 1: date, 2: time */
        return $timestamp ? sprintf(__('%1$s at %2$s', 'kreebi-product-manager-for-woocommerce'), wp_date((string) get_option('date_format'), $timestamp), wp_date((string) get_option('time_format'), $timestamp)) : '';
    }

    /**
     * @param WC_Order $order
     * @return string The customer's name, or a fallback.
     */
    private static function customer_name($order)
    {
        $name = trim($order->get_formatted_billing_full_name());
        if ('' === $name) {
            $name = trim($order->get_formatted_shipping_full_name());
        }
        if ('' === $name) {
            $name = (string) $order->get_billing_email();
        }
        return '' !== $name ? $name : __('Guest', 'kreebi-product-manager-for-woocommerce');
    }

    /**
     * Initials in a coloured circle (the colour comes from the name).
     *
     * @param string $name
     * @param bool $large
     * @return string
     */
    private static function avatar($name, $large = false)
    {
        $colors = ['#7c28ee', '#0e9f6e', '#e8590c', '#2563eb', '#c2255c', '#0c8599', '#9c36b5', '#5c7cfa'];
        $words = preg_split('/\s+/u', trim($name)) ?: [];
        $initials = '';
        foreach (array_slice($words, 0, 2) as $word) {
            $initials .= function_exists('mb_substr') ? mb_strtoupper(mb_substr($word, 0, 1)) : strtoupper(substr($word, 0, 1));
        }
        $color = $colors[abs(crc32($name)) % count($colors)];
        return '<span class="krepm-avatar' . ($large ? ' is-lg' : '') . '" style="background:' . esc_attr($color) . '" aria-hidden="true">' . esc_html($initials) . '</span>';
    }

    /**
     * @param WC_Order_Item_Product $item
     * @return string
     */
    private static function item_photo($item)
    {
        $product = $item->get_product();
        $image = $product ? (int) $product->get_image_id() : 0;
        if (!$image && $product && $product->get_parent_id()) {
            $parent = wc_get_product($product->get_parent_id());
            $image = $parent ? (int) $parent->get_image_id() : 0;
        }
        $url = $image ? wp_get_attachment_image_url($image, 'thumbnail') : '';
        return '<span class="krepm-thumb">' . ($url ? '<img src="' . esc_url($url) . '" alt="" loading="lazy" />' : KREPM_UI::icon('image')) . '</span>';
    }

    /**
     * What an order note may contain when shown here.
     *
     * @return array<string,array<string,bool>>
     */
    private static function note_html()
    {
        return [
            'a' => ['href' => true, 'title' => true],
            'br' => [],
            'p' => [],
            'strong' => [],
            'b' => [],
            'em' => [],
            'i' => [],
            'code' => [],
            'ul' => [],
            'ol' => [],
            'li' => [],
        ];
    }

    /**
     * A small form that changes an order's status (the list's "Mark completed", the order's buttons).
     *
     * @param WC_Order $order
     * @param string $status
     * @param string $label
     * @param string $class
     * @param array<string,string> $back For the list: tab, s, paged to come back to.
     * @return string
     */
    private static function status_form($order, $status, $label, $class, array $back = [])
    {
        $html = '<form method="post" action="' . esc_url(KREPM_Admin::orders_url()) . '" class="krepm-inline-form">';
        $html .= wp_nonce_field('krepm_order_' . $order->get_id(), '_wpnonce', true, false);
        $html .= '<input type="hidden" name="krepm_action" value="order_status" /><input type="hidden" name="id" value="' . esc_attr((string) $order->get_id()) . '" /><input type="hidden" name="status" value="' . esc_attr($status) . '" />';
        if ($back) {
            $html .= '<input type="hidden" name="back" value="list" />';
            foreach ($back as $key => $value) {
                $html .= '<input type="hidden" name="' . esc_attr('list_' . $key) . '" value="' . esc_attr($value) . '" />';
            }
        }
        return $html . '<button type="submit" class="krepm-btn ' . esc_attr($class) . '">' . KREPM_UI::icon('check', 'krepm-i-sm') . esc_html($label) . '</button></form>';
    }

    /**
     * @param string $status Without "wc-".
     * @return string What the status means, for people.
     */
    private static function status_help($status)
    {
        $help = [
            'pending' => __('The customer hasn’t paid yet.', 'kreebi-product-manager-for-woocommerce'),
            'processing' => __('Paid. Pack it and send it, then mark it completed.', 'kreebi-product-manager-for-woocommerce'),
            'on-hold' => __('Waiting for the payment to arrive, like a bank transfer.', 'kreebi-product-manager-for-woocommerce'),
            'completed' => __('Sent. Nothing left to do.', 'kreebi-product-manager-for-woocommerce'),
            'cancelled' => __('Cancelled. Its items went back into stock.', 'kreebi-product-manager-for-woocommerce'),
            'refunded' => __('The money was given back.', 'kreebi-product-manager-for-woocommerce'),
            'failed' => __('The payment failed or was declined.', 'kreebi-product-manager-for-woocommerce'),
        ];
        return isset($help[$status]) ? $help[$status] : '';
    }

    /**
     * @param string $status The status an action moves to.
     * @param string $from The order's status now.
     * @return string The button's text.
     */
    private static function action_label($status, $from)
    {
        if ('completed' === $status) {
            return __('Mark as completed', 'kreebi-product-manager-for-woocommerce');
        }
        return 'on-hold' === $from ? __('Payment arrived', 'kreebi-product-manager-for-woocommerce') : __('Mark as paid', 'kreebi-product-manager-for-woocommerce');
    }

    /* Orders list --------------------------------------------------------------------------- */

    private static function orders_list()
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only search, tabs and paging.
        $search = isset($_GET['s']) ? sanitize_text_field(wp_unslash($_GET['s'])) : '';
        $page = isset($_GET['paged']) ? max(1, absint(wp_unslash($_GET['paged']))) : 1;
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'all';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        if (!in_array($tab, KREPM_Orders::TABS, true)) {
            $tab = 'all';
        }
        $result = KREPM_Orders::query($search, $page, $tab);
        $counts = KREPM_Orders::tab_counts();

        echo wp_kses(KREPM_UI::header(__('Orders', 'kreebi-product-manager-for-woocommerce'), [
            'sub' => __('Orders from your shop, newest first. Open one to see what to send and where.', 'kreebi-product-manager-for-woocommerce'),
            'actions' => KREPM_UI::button(self::wc_orders_url(), __('Orders in WooCommerce', 'kreebi-product-manager-for-woocommerce'), 'ext'),
        ]), KREPM_UI::allowed_html());
        echo wp_kses(KREPM_UI::nav('orders'), KREPM_UI::allowed_html());
        self::notice();
        if (current_user_can('manage_woocommerce')) {
            self::setup_card();
        }

        // Summary: two filters, two sales cards (today and this month, store time).
        $tz = wp_timezone();
        $today = (new DateTimeImmutable('today', $tz))->getTimestamp();
        $month = (new DateTimeImmutable('first day of this month midnight', $tz))->getTimestamp();
        $sales = KREPM_Orders::sales(['today' => $today, 'month' => $month]);
        $sales_today = $sales['today'];
        $sales_month = $sales['month'];
        echo '<div class="krepm-stats">';
        foreach (['processing' => ['box', 'is-ship', __('To send', 'kreebi-product-manager-for-woocommerce')], 'on-hold' => ['alert', 'is-hold', __('Waiting for payment', 'kreebi-product-manager-for-woocommerce')]] as $key => $stat) {
            $on = $key === $tab;
            echo wp_kses(sprintf(
                '<a class="krepm-stat%1$s" href="%2$s"%3$s><span class="krepm-stat-icon %4$s">%5$s</span><span><b>%6$s</b><small>%7$s</small></span></a>',
                $on ? ' is-on' : '',
                esc_url(KREPM_Admin::orders_url($on ? [] : ['tab' => $key])),
                $on ? ' aria-current="page"' : '',
                esc_attr($stat[1]),
                KREPM_UI::icon($stat[0]),
                esc_html(number_format_i18n($counts[$key])),
                esc_html($stat[2])
            ), KREPM_UI::allowed_html());
        }
        foreach ([[$sales_today, __('Sales today', 'kreebi-product-manager-for-woocommerce'), 'tag', 'is-money'], [$sales_month, __('This month', 'kreebi-product-manager-for-woocommerce'), 'chart', 'is-month']] as $card) {
            $sales = $card[0];
            /* translators: %s: number of orders */
            $orders = sprintf(_n('%s order', '%s orders', $sales['count'], 'kreebi-product-manager-for-woocommerce'), number_format_i18n($sales['count']) . ($sales['capped'] ? '+' : ''));
            echo wp_kses(sprintf(
                '<div class="krepm-stat is-static"><span class="krepm-stat-icon %1$s">%2$s</span><span><b>%3$s</b><small>%4$s <em>· %5$s</em></small></span></div>',
                esc_attr($card[3]),
                KREPM_UI::icon($card[2]),
                wp_kses_post(wc_price($sales['total'])),
                esc_html($card[1]),
                esc_html($orders)
            ), KREPM_UI::allowed_html());
        }
        echo '</div>';

        echo '<div class="krepm-card krepm-list">';
        echo '<div class="krepm-toolbar is-wrap">';
        echo '<form method="get" class="krepm-search" role="search" action="' . esc_url(admin_url('admin.php')) . '">';
        echo '<input type="hidden" name="page" value="' . esc_attr(KREPM_Admin::ORDERS_SLUG) . '" />';
        if ('all' !== $tab) {
            echo '<input type="hidden" name="tab" value="' . esc_attr($tab) . '" />';
        }
        echo wp_kses('<label class="screen-reader-text" for="krepm-search">' . esc_html__('Search orders', 'kreebi-product-manager-for-woocommerce') . '</label>' . KREPM_UI::icon('search'), KREPM_UI::allowed_html());
        echo '<input type="search" id="krepm-search" name="s" value="' . esc_attr($search) . '" placeholder="' . esc_attr__('Order number, name or email…', 'kreebi-product-manager-for-woocommerce') . '" data-krepm-slash />';
        echo '<kbd aria-hidden="true">/</kbd></form>';
        if ('' !== $search) {
            /* translators: %s: number of orders found */
            echo '<span class="krepm-result-note">' . esc_html(sprintf(_n('%s match', '%s matches', $result['total'], 'kreebi-product-manager-for-woocommerce'), number_format_i18n($result['total'])));
            echo ' · <a href="' . esc_url(KREPM_Admin::orders_url('all' === $tab ? [] : ['tab' => $tab])) . '">' . esc_html__('Clear', 'kreebi-product-manager-for-woocommerce') . '</a></span>';
        }
        echo '<span class="krepm-spacer"></span>';
        $tabs = [
            'all' => __('All', 'kreebi-product-manager-for-woocommerce'),
            'processing' => wc_get_order_status_name('processing'),
            'on-hold' => wc_get_order_status_name('on-hold'),
            'pending' => wc_get_order_status_name('pending'),
            'completed' => wc_get_order_status_name('completed'),
            'closed' => __('Cancelled', 'kreebi-product-manager-for-woocommerce'),
        ];
        echo '<nav class="krepm-seg is-wrap" aria-label="' . esc_attr__('Filter by status', 'kreebi-product-manager-for-woocommerce') . '">';
        foreach ($tabs as $key => $label) {
            $args = 'all' === $key ? [] : ['tab' => $key];
            if ('' !== $search) {
                $args['s'] = rawurlencode($search);
            }
            printf(
                '<a href="%1$s"%2$s>%3$s <span class="krepm-n">%4$s</span></a>',
                esc_url(KREPM_Admin::orders_url($args)),
                $key === $tab ? ' class="is-on" aria-current="page"' : '',
                esc_html($label),
                esc_html(number_format_i18n($counts[$key]))
            );
        }
        echo '</nav></div>';

        $back = array_filter(['tab' => 'all' === $tab ? '' : $tab, 's' => $search, 'paged' => $page > 1 ? (string) $page : '']);
        if (!$result['orders']) {
            echo wp_kses('<div class="krepm-no-results">' . KREPM_UI::icon('cart') . '<b>' . esc_html__('No orders here', 'kreebi-product-manager-for-woocommerce') . '</b>', KREPM_UI::allowed_html());
            echo '<p>' . esc_html('' !== $search ? __('Try another order number, name or email.', 'kreebi-product-manager-for-woocommerce') : __('Nothing with this status.', 'kreebi-product-manager-for-woocommerce')) . '</p></div>';
        } else {
            echo '<table class="krepm-table"><thead><tr>';
            echo '<th scope="col">' . esc_html__('Order', 'kreebi-product-manager-for-woocommerce') . '</th>';
            echo '<th scope="col" class="krepm-col-when">' . esc_html__('Date', 'kreebi-product-manager-for-woocommerce') . '</th>';
            echo '<th scope="col">' . esc_html__('Customer', 'kreebi-product-manager-for-woocommerce') . '</th>';
            echo '<th scope="col" class="krepm-col-items">' . esc_html__('Items', 'kreebi-product-manager-for-woocommerce') . '</th>';
            echo '<th scope="col">' . esc_html__('Total', 'kreebi-product-manager-for-woocommerce') . '</th>';
            echo '<th scope="col">' . esc_html__('Status', 'kreebi-product-manager-for-woocommerce') . '</th>';
            echo '<th scope="col" class="krepm-col-actions"><span class="screen-reader-text">' . esc_html__('Actions', 'kreebi-product-manager-for-woocommerce') . '</span></th>';
            echo '</tr></thead><tbody>';
            foreach ($result['orders'] as $order) {
                self::row($order, $back);
            }
            echo '</tbody></table>';
        }

        $first = $result['total'] ? ($page - 1) * KREPM_Orders::PER_PAGE + 1 : 0;
        $last = min($result['total'], $page * KREPM_Orders::PER_PAGE);
        echo '<div class="krepm-foot"><span>';
        /* translators: 1: first number shown, 2: last number shown, 3: total orders */
        echo esc_html(sprintf(__('Showing %1$s–%2$s of %3$s', 'kreebi-product-manager-for-woocommerce'), number_format_i18n($first), number_format_i18n($last), number_format_i18n($result['total'])));
        echo '</span>';
        if ($result['pages'] > 1) {
            $args = 'all' === $tab ? [] : ['tab' => $tab];
            if ('' !== $search) {
                $args['s'] = rawurlencode($search);
            }
            echo '<span class="krepm-pages">' . wp_kses_post((string) paginate_links([
                'base' => add_query_arg('paged', '%#%', KREPM_Admin::orders_url($args)),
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
    }

    /**
     * WooCommerce's own orders list (HPOS or posts).
     *
     * @return string
     */
    private static function wc_orders_url()
    {
        $hpos = class_exists('\Automattic\WooCommerce\Utilities\OrderUtil') && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
        return $hpos ? admin_url('admin.php?page=wc-orders') : admin_url('edit.php?post_type=shop_order');
    }

    /**
     * @param WC_Order $order
     * @param array<string,string> $back
     */
    private static function row($order, array $back)
    {
        $id = $order->get_id();
        $url = KREPM_Admin::orders_url(['id' => (string) $id]);
        $status = $order->get_status();
        $time = KREPM_Orders::timestamp($order);
        $name = self::customer_name($order);
        $countries = WC()->countries ? WC()->countries->get_countries() : [];
        $country = (string) $order->get_billing_country();
        $place = implode(', ', array_filter([(string) $order->get_billing_city(), isset($countries[$country]) ? html_entity_decode((string) $countries[$country], ENT_QUOTES, 'UTF-8') : $country]));
        $items = array_values($order->get_items());

        echo '<tr data-href="' . esc_url($url) . '"' . ('processing' === $status ? ' class="is-to-send"' : '') . '>';
        echo '<td><a class="krepm-order-no" href="' . esc_url($url) . '">#' . esc_html($order->get_order_number()) . '</a></td>';
        echo '<td class="krepm-col-when"><span class="krepm-when" title="' . esc_attr(self::full_date($time)) . '">' . esc_html(self::when($time)) . '</span></td>';
        echo wp_kses('<td><span class="krepm-cust">' . self::avatar($name) . '<span><b>' . esc_html($name) . '</b>' . ('' !== $place ? '<small>' . esc_html($place) . '</small>' : '') . '</span></span></td>', KREPM_UI::allowed_html());
        echo '<td class="krepm-col-items">';
        if ($items) {
            $count = (int) $order->get_item_count();
            echo '<span class="krepm-items-cell"><span class="krepm-stack">';
            foreach (array_slice($items, 0, 3) as $item) {
                if ($item instanceof WC_Order_Item_Product) {
                    echo wp_kses(self::item_photo($item), KREPM_UI::allowed_html());
                }
            }
            $firstname = $items[0]->get_name();
            $qty = (int) $items[0]->get_quantity();
            echo '</span><span><span class="krepm-items-name">' . esc_html(($qty > 1 ? $qty . '× ' : '') . $firstname) . '</span><small>';
            if (count($items) > 1) {
                /* translators: %s: number of other products in the order */
                echo esc_html(sprintf(__('+ %s more', 'kreebi-product-manager-for-woocommerce'), number_format_i18n(count($items) - 1))) . ' · ';
            }
            /* translators: %s: number of items */
            echo esc_html(sprintf(_n('%s item', '%s items', $count, 'kreebi-product-manager-for-woocommerce'), number_format_i18n($count))) . '</small></span></span>';
        }
        echo '</td>';
        echo '<td><span class="krepm-total">' . wp_kses_post($order->get_formatted_order_total()) . '</span></td>';
        echo wp_kses('<td>' . KREPM_UI::order_badge($status) . '</td>', KREPM_UI::allowed_html());
        echo '<td class="krepm-col-actions"><div class="krepm-row-actions">';
        if ('processing' === $status) {
            echo wp_kses(self::status_form($order, 'completed', __('Mark completed', 'kreebi-product-manager-for-woocommerce'), 'is-sm', $back), KREPM_UI::allowed_html());
        }
        echo wp_kses('<details class="krepm-menu"><summary class="krepm-icon-btn" aria-label="' . esc_attr(sprintf(
            /* translators: %s: order number */
            __('More actions for order %s', 'kreebi-product-manager-for-woocommerce'),
            $order->get_order_number()
        )) . '">' . KREPM_UI::icon('more') . '</summary><div class="krepm-menu-list" role="menu">', KREPM_UI::allowed_html());
        echo wp_kses('<a href="' . esc_url($url) . '" role="menuitem">' . KREPM_UI::icon('eye', 'krepm-i-sm') . esc_html__('View order', 'kreebi-product-manager-for-woocommerce') . '</a>', KREPM_UI::allowed_html());
        if ('' !== (string) $order->get_billing_email()) {
            echo wp_kses('<a href="' . esc_url('mailto:' . $order->get_billing_email()) . '" role="menuitem">' . KREPM_UI::icon('mail', 'krepm-i-sm') . esc_html__('Email the customer', 'kreebi-product-manager-for-woocommerce') . '</a>', KREPM_UI::allowed_html());
        }
        echo wp_kses('<a href="' . esc_url($order->get_edit_order_url()) . '" role="menuitem">' . KREPM_UI::icon('gear', 'krepm-i-sm') . esc_html__('Open in WooCommerce', 'kreebi-product-manager-for-woocommerce') . '</a>', KREPM_UI::allowed_html());
        echo '</div></details></div></td></tr>';
    }

    /**
     * "Get your shop ready for orders": what's set up in WooCommerce and what isn't, each with a
     * button to the settings page. Hidden when everything is done, or (in this browser) by ×.
     */
    private static function setup_card()
    {
        $checks = KREPM_Setup::checks();
        $done = count(array_filter(wp_list_pluck($checks, 'ok')));
        if ($done === count($checks)) {
            return;
        }
        echo '<section class="krepm-card krepm-ready" data-krepm-ready>';
        echo '<div class="krepm-ready-head"><div><h2>' . esc_html__('Get your shop ready for orders', 'kreebi-product-manager-for-woocommerce') . '</h2>';
        echo '<p>' . esc_html__('These are set in WooCommerce. Each button opens the right settings page.', 'kreebi-product-manager-for-woocommerce') . '</p></div>';
        echo '<div class="krepm-ready-progress"><span>';
        /* translators: 1: checks done, 2: all checks */
        echo esc_html(sprintf(__('%1$s of %2$s done', 'kreebi-product-manager-for-woocommerce'), number_format_i18n($done), number_format_i18n(count($checks))));
        echo '</span><i><b style="width:' . esc_attr((string) round($done / count($checks) * 100)) . '%"></b></i></div>';
        echo wp_kses('<button type="button" class="krepm-icon-btn" data-krepm-ready-hide title="' . esc_attr__('Hide for now', 'kreebi-product-manager-for-woocommerce') . '"><span class="screen-reader-text">' . esc_html__('Hide the setup checklist', 'kreebi-product-manager-for-woocommerce') . '</span>' . KREPM_UI::icon('x', 'krepm-i-sm') . '</button></div>', KREPM_UI::allowed_html());
        echo '<ul class="krepm-ready-list">';
        foreach ($checks as $check) {
            echo wp_kses('<li class="' . ($check['ok'] ? 'is-ok' : 'is-bad') . '"><span class="krepm-ready-icon">' . KREPM_UI::icon($check['ok'] ? 'check' : $check['icon']) . '</span>', KREPM_UI::allowed_html());
            echo '<div><b>' . esc_html($check['title']) . '</b><p>' . esc_html($check['text']) . '</p></div>';
            echo wp_kses($check['ok']
                ? '<span class="krepm-ready-done">' . esc_html__('Done', 'kreebi-product-manager-for-woocommerce') . '</span>'
                : KREPM_UI::button(KREPM_Setup::url($check['key']), $check['button'], '', in_array($check['key'], ['payments', 'shipping'], true) ? 'is-sm is-primary' : 'is-sm'), KREPM_UI::allowed_html());
            echo '</li>';
        }
        echo '</ul></section>';
    }

    /* One order ----------------------------------------------------------------------------- */

    /**
     * @param WC_Order $order
     */
    private static function order($order)
    {
        $status = $order->get_status();
        $time = KREPM_Orders::timestamp($order);
        $name = self::customer_name($order);
        $first = '' !== (string) $order->get_billing_first_name() ? (string) $order->get_billing_first_name() : $name;

        echo wp_kses(KREPM_UI::header(
            /* translators: %s: order number */
            sprintf(__('Order #%s', 'kreebi-product-manager-for-woocommerce'), $order->get_order_number()),
            [
                'badges' => KREPM_UI::order_badge($status) . '<span class="krepm-when">' . esc_html(self::full_date($time)) . '</span>',
                'actions' => KREPM_UI::button($order->get_edit_order_url(), __('Open in WooCommerce', 'kreebi-product-manager-for-woocommerce'), 'ext'),
                'back' => [KREPM_Admin::orders_url(), __('Orders', 'kreebi-product-manager-for-woocommerce')],
            ]
        ), KREPM_UI::allowed_html());
        self::notice();

        echo '<div class="krepm-edit"><div class="krepm-main">';

        $note = trim((string) $order->get_customer_note());
        if ('' !== $note) {
            /* translators: %s: customer's first name */
            echo wp_kses('<div class="krepm-cnote">' . KREPM_UI::icon('note') . '<div><b>' . esc_html(sprintf(__('Note from %s', 'kreebi-product-manager-for-woocommerce'), $first)) . '</b><p>' . nl2br(esc_html($note)) . '</p></div></div>', KREPM_UI::allowed_html());
        }

        self::items_card($order);
        self::activity_card($order, $first);

        echo '</div><aside class="krepm-side">';
        self::status_card($order, $first);
        self::customer_card($order, $name);
        self::address_card($order);
        echo '</aside></div>';
    }

    /**
     * @param WC_Order $order
     */
    private static function items_card($order)
    {
        $count = (int) $order->get_item_count();
        $method = (string) $order->get_shipping_method();
        echo '<section class="krepm-card krepm-card-pad"><div class="krepm-card-title"><div><h2>' . esc_html__('Items', 'kreebi-product-manager-for-woocommerce') . '</h2><p>';
        /* translators: %s: number of items */
        echo esc_html(sprintf(_n('%s item', '%s items', $count, 'kreebi-product-manager-for-woocommerce'), number_format_i18n($count)));
        if ('' !== $method) {
            /* translators: %s: shipping method, like "Flat rate" */
            echo esc_html(' · ' . sprintf(__('send by %s', 'kreebi-product-manager-for-woocommerce'), $method));
        }
        echo '</p></div></div>';

        echo '<table class="krepm-lines"><tbody>';
        foreach ($order->get_items() as $item) {
            if (!$item instanceof WC_Order_Item_Product) {
                continue;
            }
            $product = $item->get_product();
            $product_id = $product ? ($product->get_parent_id() ? $product->get_parent_id() : $product->get_id()) : 0;
            $link = $product_id && KREPM_Products::get($product_id) && current_user_can('edit_product', $product_id) ? KREPM_Admin::url(['id' => (string) $product_id]) : '';
            $meta = [];
            foreach ($item->get_formatted_meta_data() as $m) {
                $meta[] = wp_strip_all_tags((string) $m->display_key) . ': ' . trim(wp_strip_all_tags((string) $m->display_value));
            }
            if ($product && '' !== $product->get_sku()) {
                /* translators: %s: SKU */
                $meta[] = sprintf(__('SKU %s', 'kreebi-product-manager-for-woocommerce'), $product->get_sku());
            }
            echo wp_kses('<tr><td class="krepm-line-photo">' . self::item_photo($item) . '</td><td>', KREPM_UI::allowed_html());
            echo $link ? '<a class="krepm-line-name" href="' . esc_url($link) . '">' . esc_html($item->get_name()) . '</a>' : '<span class="krepm-line-name">' . esc_html($item->get_name()) . '</span>';
            if ($meta) {
                echo '<small>' . esc_html(implode(' · ', $meta)) . '</small>';
            }
            echo '</td><td class="krepm-line-qty">' . wp_kses_post(wc_price($order->get_item_subtotal($item, false, true), ['currency' => $order->get_currency()])) . ' × ' . esc_html((string) $item->get_quantity()) . '</td>';
            echo '<td class="krepm-line-sum">' . wp_kses_post($order->get_formatted_line_subtotal($item)) . '</td></tr>';
        }
        echo '</tbody></table>';

        // WooCommerce's own totals rows: subtotal, discount, shipping, fees, taxes, refunds, total.
        echo '<div class="krepm-totals">';
        foreach ($order->get_order_item_totals() as $key => $row) {
            if ('payment_method' === $key) {
                continue;
            }
            echo '<div' . ('order_total' === $key ? ' class="is-grand"' : '') . '><span>' . esc_html(rtrim(wp_strip_all_tags((string) $row['label']), ':')) . '</span><span>' . wp_kses_post((string) $row['value']) . '</span></div>';
        }
        echo '</div>';

        $status = $order->get_status();
        $refunded = (float) $order->get_total_refunded();
        $paid = $order->get_date_paid();
        if ('refunded' === $status || $refunded > 0) {
            /* translators: %s: amount refunded */
            echo wp_kses('<div class="krepm-paid is-no">' . KREPM_UI::icon('undo', 'krepm-i-sm') . esc_html(sprintf(__('Refunded %s to the customer.', 'kreebi-product-manager-for-woocommerce'), wp_strip_all_tags(wc_price($refunded, ['currency' => $order->get_currency()])))) . '</div>', KREPM_UI::allowed_html());
        } elseif ($order->is_paid()) {
            $method = (string) $order->get_payment_method_title();
            $text = $paid
                /* translators: 1: payment method, 2: date */
                ? sprintf(__('Paid by %1$s on %2$s.', 'kreebi-product-manager-for-woocommerce'), '' !== $method ? $method : __('an unknown method', 'kreebi-product-manager-for-woocommerce'), self::full_date((int) $paid->getTimestamp()))
                /* translators: %s: payment method */
                : sprintf(__('Paid by %s.', 'kreebi-product-manager-for-woocommerce'), '' !== $method ? $method : __('an unknown method', 'kreebi-product-manager-for-woocommerce'));
            echo wp_kses('<div class="krepm-paid is-yes">' . KREPM_UI::icon('check-circle', 'krepm-i-sm') . esc_html($text) . '</div>', KREPM_UI::allowed_html());
        } elseif ('cancelled' !== $status) {
            echo wp_kses('<div class="krepm-paid is-no">' . KREPM_UI::icon('alert', 'krepm-i-sm') . esc_html__('Not paid yet.', 'kreebi-product-manager-for-woocommerce') . '</div>', KREPM_UI::allowed_html());
        }
        echo '</section>';
    }

    /**
     * What happened (WooCommerce's order notes, newest first) and a box to add a note.
     *
     * @param WC_Order $order
     * @param string $first Customer's first name.
     */
    private static function activity_card($order, $first)
    {
        $note_email = KREPM_Setup::email_on('note');
        echo '<section class="krepm-card krepm-card-pad"><div class="krepm-card-title"><div><h2>' . esc_html__('Activity', 'kreebi-product-manager-for-woocommerce') . '</h2>';
        echo '<p>' . esc_html__('What happened with this order. Notes you add are saved on the order.', 'kreebi-product-manager-for-woocommerce') . '</p></div></div>';

        echo '<form method="post" action="' . esc_url(KREPM_Admin::orders_url()) . '" class="krepm-note-form" data-krepm-note-form>';
        wp_nonce_field('krepm_order_' . $order->get_id());
        echo '<input type="hidden" name="krepm_action" value="order_note" /><input type="hidden" name="id" value="' . esc_attr((string) $order->get_id()) . '" />';
        echo '<label class="screen-reader-text" for="krepm-note">' . esc_html__('Add a note', 'kreebi-product-manager-for-woocommerce') . '</label>';
        echo '<textarea id="krepm-note" name="note" rows="3" placeholder="' . esc_attr__('Add a note, e.g. “Sent with tracking number…”', 'kreebi-product-manager-for-woocommerce') . '"></textarea>';
        echo '<div class="krepm-note-row"><fieldset class="krepm-seg"><legend class="screen-reader-text">' . esc_html__('Who sees the note', 'kreebi-product-manager-for-woocommerce') . '</legend>';
        echo '<label><input type="radio" name="note_type" value="private" checked /><span>' . esc_html__('Private note', 'kreebi-product-manager-for-woocommerce') . '</span></label>';
        echo '<label><input type="radio" name="note_type" value="customer" /><span>' . esc_html__('Email to customer', 'kreebi-product-manager-for-woocommerce') . '</span></label></fieldset>';
        echo '<button type="submit" class="krepm-btn is-sm is-primary" data-krepm-note-submit data-private="' . esc_attr__('Add note', 'kreebi-product-manager-for-woocommerce') . '" data-customer="' . esc_attr__('Send to customer', 'kreebi-product-manager-for-woocommerce') . '"' . ($note_email ? '' : ' data-blocked="1"') . '>' . esc_html__('Add note', 'kreebi-product-manager-for-woocommerce') . '</button></div>';
        if (!$note_email) {
            echo wp_kses('<div data-krepm-note-warn>' . KREPM_UI::setup_notice(
                /* translators: %s: customer's first name */
                sprintf(__('The “Customer note” email is turned off in WooCommerce, so %s wouldn’t get this. Turn it on to send notes to customers.', 'kreebi-product-manager-for-woocommerce'), $first),
                'email_note',
                __('Turn on this email', 'kreebi-product-manager-for-woocommerce')
            ) . '</div>', KREPM_UI::allowed_html());
        }
        echo '</form>';

        echo '<ul class="krepm-timeline">';
        foreach (wc_get_order_notes(['order_id' => $order->get_id()]) as $note) {
            $customer = !empty($note->customer_note);
            $system = 'system' === $note->added_by || '' === (string) $note->added_by;
            $kind = $customer ? 'is-customer' : ($system ? 'is-system' : 'is-note');
            $icon = $customer ? 'mail' : ($system ? 'info' : 'pencil');
            $at = $note->date_created instanceof WC_DateTime ? (int) $note->date_created->getTimestamp() : 0;
            // Notes can hold text from customers and payment gateways: only plain formatting and
            // links (no data-* or style, which the screen's script and layout react to).
            $content = wpautop(wptexturize(wp_kses((string) $note->content, self::note_html())));
            echo wp_kses('<li><span class="krepm-tl-icon ' . esc_attr($kind) . '">' . KREPM_UI::icon($icon, 'krepm-i-sm') . '</span><div class="krepm-tl-body">', KREPM_UI::allowed_html());
            echo wp_kses($system ? '<div class="krepm-tl-text">' . $content . '</div>' : '<div class="krepm-tl-bubble ' . esc_attr($kind) . '">' . $content . '</div>', KREPM_UI::allowed_html());
            echo '<small title="' . esc_attr(self::full_date($at)) . '">' . esc_html(self::when($at));
            if (!$system) {
                echo ' · ' . esc_html((string) $note->added_by);
            }
            if ($customer) {
                echo ' · ' . esc_html__('Sent to the customer', 'kreebi-product-manager-for-woocommerce');
            } elseif (!$system) {
                echo ' · ' . esc_html__('Private', 'kreebi-product-manager-for-woocommerce');
            }
            echo '</small></div></li>';
        }
        $placed = KREPM_Orders::timestamp($order);
        echo wp_kses('<li><span class="krepm-tl-icon">' . KREPM_UI::icon('cart', 'krepm-i-sm') . '</span><div class="krepm-tl-body"><div class="krepm-tl-text"><p>' . esc_html__('Order placed.', 'kreebi-product-manager-for-woocommerce') . '</p></div>', KREPM_UI::allowed_html());
        echo '<small title="' . esc_attr(self::full_date($placed)) . '">' . esc_html(self::when($placed)) . '</small></div></li>';
        echo '</ul></section>';
    }

    /**
     * Status, what it means, the one-click next step, and a status picker.
     *
     * @param WC_Order $order
     * @param string $first
     */
    private static function status_card($order, $first)
    {
        $status = $order->get_status();
        $next = KREPM_Text::next_order_status($status);
        echo '<section class="krepm-card krepm-card-pad">';
        echo wp_kses('<div class="krepm-status-row"><h2>' . esc_html__('Status', 'kreebi-product-manager-for-woocommerce') . '</h2>' . KREPM_UI::order_badge($status) . '</div>', KREPM_UI::allowed_html());
        $help = self::status_help($status);
        if ('' !== $help) {
            echo '<p class="krepm-help">' . esc_html($help) . '</p>';
        }
        if ('' !== $next) {
            echo wp_kses(self::status_form($order, $next, self::action_label($next, $status), 'is-primary is-big'), KREPM_UI::allowed_html());
            $email = 'completed' === $next ? 'completed' : 'processing';
            if (!KREPM_Setup::email_on($email)) {
                $email_name = 'completed' === $email ? __('Completed order', 'kreebi-product-manager-for-woocommerce') : __('Processing order', 'kreebi-product-manager-for-woocommerce');
                echo wp_kses(KREPM_UI::setup_notice(
                    /* translators: 1: customer's first name, 2: email name, like "Completed order" */
                    sprintf(__('%1$s won’t get the “%2$s” email: it’s turned off in WooCommerce.', 'kreebi-product-manager-for-woocommerce'), $first, $email_name),
                    'email_' . $email,
                    __('Turn on this email', 'kreebi-product-manager-for-woocommerce')
                ), KREPM_UI::allowed_html());
            }
        }

        echo '<form method="post" action="' . esc_url(KREPM_Admin::orders_url()) . '" class="krepm-status-change">';
        wp_nonce_field('krepm_order_' . $order->get_id());
        echo '<input type="hidden" name="krepm_action" value="order_status" /><input type="hidden" name="id" value="' . esc_attr((string) $order->get_id()) . '" />';
        echo '<label class="krepm-label is-sm" for="krepm-order-status">' . esc_html__('Change status', 'kreebi-product-manager-for-woocommerce') . '</label><div class="krepm-status-change-row">';
        echo '<select id="krepm-order-status" name="status" class="krepm-select">';
        foreach (KREPM_Orders::statuses() as $key => $label) {
            if ('refunded' === $key && 'refunded' !== $status) {
                continue;
            }
            echo '<option value="' . esc_attr($key) . '"' . selected($status, $key, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select>';
        echo '<button type="submit" class="krepm-btn is-sm" data-krepm-cancel-check="cancelled"'
            /* translators: %s: order number */
            . ' data-krepm-confirm-title="' . esc_attr(sprintf(__('Cancel order #%s?', 'kreebi-product-manager-for-woocommerce'), $order->get_order_number())) . '"'
            . ' data-krepm-confirm-text="' . esc_attr__('Its items go back into stock. If the customer already paid, refund the money in WooCommerce.', 'kreebi-product-manager-for-woocommerce') . '"'
            . ' data-krepm-confirm-yes="' . esc_attr__('Cancel order', 'kreebi-product-manager-for-woocommerce') . '"'
            . ' data-krepm-confirm-no="' . esc_attr__('Keep order', 'kreebi-product-manager-for-woocommerce') . '">' . esc_html__('Update', 'kreebi-product-manager-for-woocommerce') . '</button></div></form>';
        echo '<p class="krepm-help">' . esc_html__('Refunds are made in WooCommerce, where the money is sent back.', 'kreebi-product-manager-for-woocommerce') . ' <a href="' . esc_url($order->get_edit_order_url()) . '">' . esc_html__('Refund in WooCommerce', 'kreebi-product-manager-for-woocommerce') . '</a></p>';
        echo '</section>';
    }

    /**
     * @param WC_Order $order
     * @param string $name
     */
    private static function customer_card($order, $name)
    {
        $email = (string) $order->get_billing_email();
        $phone = (string) $order->get_billing_phone();
        $count = KREPM_Orders::customer_order_count($order);
        echo '<section class="krepm-card krepm-card-pad"><div class="krepm-card-title"><div><h2>' . esc_html__('Customer', 'kreebi-product-manager-for-woocommerce') . '</h2></div></div>';
        echo wp_kses('<div class="krepm-person">' . self::avatar($name, true) . '<div><b>' . esc_html($name) . '</b><small>', KREPM_UI::allowed_html());
        /* translators: %s: number of orders */
        echo esc_html($count <= 1 ? __('First order', 'kreebi-product-manager-for-woocommerce') : sprintf(_n('%s order', '%s orders', $count, 'kreebi-product-manager-for-woocommerce'), number_format_i18n($count)));
        echo '</small></div></div><div class="krepm-contact">';
        if ('' !== $email) {
            echo wp_kses('<a href="' . esc_url('mailto:' . $email) . '">' . KREPM_UI::icon('mail', 'krepm-i-sm') . esc_html($email) . '</a>', KREPM_UI::allowed_html());
        }
        if ('' !== $phone) {
            echo wp_kses('<a href="' . esc_url('tel:' . preg_replace('/[^\d+]/', '', $phone)) . '">' . KREPM_UI::icon('phone', 'krepm-i-sm') . esc_html($phone) . '</a>', KREPM_UI::allowed_html());
        }
        echo '</div></section>';
    }

    /**
     * Where to send it, the billing address, shipping method and payment, and the store-level
     * "not set up" boxes for shipping and payments.
     *
     * @param WC_Order $order
     */
    private static function address_card($order)
    {
        $shipping = (string) $order->get_formatted_shipping_address();
        $billing = (string) $order->get_formatted_billing_address();
        echo '<section class="krepm-card krepm-card-pad"><div class="krepm-card-title"><div><h2>' . esc_html__('Ship to', 'kreebi-product-manager-for-woocommerce') . '</h2></div>';
        if ('' !== $shipping) {
            echo wp_kses('<button type="button" class="krepm-icon-btn" data-krepm-copy="#krepm-ship-address" data-copied="' . esc_attr__('Address copied.', 'kreebi-product-manager-for-woocommerce') . '" title="' . esc_attr__('Copy address', 'kreebi-product-manager-for-woocommerce') . '"><span class="screen-reader-text">' . esc_html__('Copy address', 'kreebi-product-manager-for-woocommerce') . '</span>' . KREPM_UI::icon('copy', 'krepm-i-sm') . '</button>', KREPM_UI::allowed_html());
        }
        echo '</div>';
        echo '' !== $shipping
            ? '<address class="krepm-address" id="krepm-ship-address">' . wp_kses_post($shipping) . '</address>'
            : '<p class="krepm-help">' . esc_html__('No shipping address on this order.', 'kreebi-product-manager-for-woocommerce') . '</p>';

        echo '<h3 class="krepm-side-sub">' . esc_html__('Billing address', 'kreebi-product-manager-for-woocommerce') . '</h3>';
        if ('' === $billing) {
            echo '<p class="krepm-help">—</p>';
        } elseif ($billing === $shipping) {
            echo '<p class="krepm-help">' . esc_html__('Same as the shipping address', 'kreebi-product-manager-for-woocommerce') . '</p>';
        } else {
            echo '<address class="krepm-address">' . wp_kses_post($billing) . '</address>';
        }

        $method = (string) $order->get_shipping_method();
        echo '<h3 class="krepm-side-sub">' . esc_html__('Shipping method', 'kreebi-product-manager-for-woocommerce') . '</h3><p class="krepm-help">' . esc_html('' !== $method ? $method : __('None', 'kreebi-product-manager-for-woocommerce')) . '</p>';
        if (current_user_can('manage_woocommerce') && 'missing' === KREPM_Setup::shipping_state()) {
            echo wp_kses(KREPM_UI::setup_notice(__('No shipping method is set up in your store, so new customers can’t choose how their order is sent.', 'kreebi-product-manager-for-woocommerce'), 'shipping', __('Set up shipping', 'kreebi-product-manager-for-woocommerce')), KREPM_UI::allowed_html());
        }
        $payment = (string) $order->get_payment_method_title();
        echo '<h3 class="krepm-side-sub">' . esc_html__('Payment', 'kreebi-product-manager-for-woocommerce') . '</h3><p class="krepm-help">' . esc_html('' !== $payment ? $payment : '—') . '</p>';
        if (current_user_can('manage_woocommerce') && !KREPM_Setup::payment_methods()) {
            echo wp_kses(KREPM_UI::setup_notice(__('No payment method is turned on, so new customers can’t pay.', 'kreebi-product-manager-for-woocommerce'), 'payments', __('Set up payments', 'kreebi-product-manager-for-woocommerce')), KREPM_UI::allowed_html());
        }
        echo '</section>';
    }
}
