<?php
/**
 * Orders: list, read, change status, add notes. Everything goes through WooCommerce's own order
 * functions (wc_get_orders(), wc_order_search(), WC_Order::update_status(), add_order_note()), so
 * it works with both of WooCommerce's order storages (HPOS and posts), and WooCommerce sends its
 * usual emails and keeps stock in step. This class checks no permissions: callers do.
 */

if (!defined('ABSPATH')) {
    exit;
}

class KREPM_Orders
{
    const PER_PAGE = 20;

    /** The list's tabs; "closed" is cancelled, refunded and failed. */
    const TABS = ['all', 'processing', 'on-hold', 'pending', 'completed', 'closed'];

    /** Orders that count as sales (as in WooCommerce's reports). */
    const SALES = ['processing', 'completed', 'on-hold'];

    /** At most this many orders are added up for the sales cards. */
    const SALES_LIMIT = 1000;

    /**
     * Order statuses shown here, without "wc-": WooCommerce's and other plugins', minus the hidden
     * checkout draft.
     *
     * @return array<string,string> status → name
     */
    public static function statuses()
    {
        $out = [];
        foreach (wc_get_order_statuses() as $key => $name) {
            $status = 0 === strpos($key, 'wc-') ? substr($key, 3) : $key;
            if ('checkout-draft' !== $status) {
                $out[$status] = (string) $name;
            }
        }
        return $out;
    }

    /**
     * @param string $tab One of TABS.
     * @return string[]
     */
    public static function tab_statuses($tab)
    {
        if ('closed' === $tab) {
            return ['cancelled', 'refunded', 'failed'];
        }
        if ('all' === $tab) {
            return array_keys(self::statuses());
        }
        return [$tab];
    }

    /**
     * How many orders each tab holds.
     *
     * @return array<string,int>
     */
    public static function tab_counts()
    {
        $per_status = [];
        foreach (array_keys(self::statuses()) as $status) {
            $per_status[$status] = (int) wc_orders_count($status);
        }
        $counts = [];
        foreach (self::TABS as $tab) {
            $counts[$tab] = 0;
            foreach (self::tab_statuses($tab) as $status) {
                $counts[$tab] += isset($per_status[$status]) ? $per_status[$status] : 0;
            }
        }
        return $counts;
    }

    /**
     * Paid orders waiting to be sent: the same number WooCommerce shows on its Orders menu.
     *
     * @return int
     */
    public static function to_send_count()
    {
        static $count = null;
        if (null === $count) {
            $count = function_exists('wc_orders_count') ? (int) wc_orders_count('processing') : 0;
        }
        return $count;
    }

    /**
     * One page of orders, newest first.
     *
     * @param string $search An order number, name, email…; '' for all.
     * @param int $page 1-based.
     * @param string $tab One of TABS.
     * @return array{orders: WC_Order[], total: int, pages: int}
     */
    public static function query($search = '', $page = 1, $tab = 'all')
    {
        $statuses = self::tab_statuses($tab);
        $page = max(1, (int) $page);
        if ('' === $search) {
            $result = wc_get_orders([
                'type' => 'shop_order',
                // Without "wc-": WooCommerce adds it where the status has it (other plugins' may not).
                'status' => $statuses,
                'limit' => self::PER_PAGE,
                'page' => $page,
                'paginate' => true,
                'orderby' => 'date',
                'order' => 'DESC',
            ]);
            return [
                'orders' => is_object($result) ? (array) $result->orders : [],
                'total' => is_object($result) ? (int) $result->total : 0,
                'pages' => is_object($result) ? (int) $result->max_num_pages : 0,
            ];
        }

        // WooCommerce's own order search (number, names, emails, addresses, items), in both storages.
        $term = ltrim(trim($search), '#');
        $ids = array_map('intval', (array) wc_order_search($term));
        if (ctype_digit($term)) {
            array_unshift($ids, (int) $term);
        }
        $orders = [];
        foreach (array_slice(array_values(array_unique($ids)), 0, 200) as $id) {
            $order = wc_get_order($id);
            if ($order instanceof WC_Order && 'shop_order' === $order->get_type() && in_array($order->get_status(), $statuses, true)) {
                $orders[] = $order;
            }
        }
        usort($orders, function ($a, $b) {
            return self::timestamp($b) <=> self::timestamp($a);
        });
        $total = count($orders);
        return [
            'orders' => array_slice($orders, ($page - 1) * self::PER_PAGE, self::PER_PAGE),
            'total' => $total,
            'pages' => (int) ceil($total / self::PER_PAGE),
        ];
    }

    /**
     * @param int $id
     * @return WC_Order|null
     */
    public static function get($id)
    {
        $order = $id > 0 ? wc_get_order($id) : null;
        return $order instanceof WC_Order && 'shop_order' === $order->get_type() && 'trash' !== $order->get_status() ? $order : null;
    }

    /**
     * May the current user open and change this order? The same test as WooCommerce's own order
     * screen: the order's edit capability, or manage_woocommerce.
     *
     * @param WC_Order $order
     * @return bool
     */
    public static function can_edit($order)
    {
        $type = get_post_type_object('shop_order');
        $cap = $type && isset($type->cap->edit_post) ? $type->cap->edit_post : 'edit_shop_order';
        return current_user_can($cap, $order->get_id()) || current_user_can('manage_woocommerce');
    }

    /**
     * @param WC_Order $order
     * @return int When it was placed (UTC timestamp), 0 if unknown.
     */
    public static function timestamp($order)
    {
        $date = $order->get_date_created();
        return $date ? (int) $date->getTimestamp() : 0;
    }

    /**
     * Sales since some moments (e.g. today and this month): how many orders and their total, less
     * the refunds made in that time (as WooCommerce's Analytics counts net sales). Two queries,
     * from the earliest moment, with WooCommerce loading the orders in batches.
     *
     * @param array<string,int> $since name → UTC timestamp.
     * @return array<string,array{count: int, total: float, capped: bool}>
     */
    public static function sales(array $since)
    {
        $out = [];
        foreach ($since as $name => $time) {
            $out[$name] = ['count' => 0, 'total' => 0.0, 'capped' => false];
        }
        if (!$since) {
            return $out;
        }
        $from = '>=' . (int) min($since);
        $orders = wc_get_orders([
            'type' => 'shop_order',
            'status' => self::SALES,
            'date_created' => $from,
            'limit' => self::SALES_LIMIT,
            'orderby' => 'date',
            'order' => 'DESC',
        ]);
        $orders = is_array($orders) ? $orders : [];
        foreach ($orders as $order) {
            if (!$order instanceof WC_Order) {
                continue;
            }
            $time = self::timestamp($order);
            foreach ($since as $name => $start) {
                if ($time >= $start) {
                    $out[$name]['count']++;
                    $out[$name]['total'] += (float) $order->get_total();
                }
            }
        }
        // Newest first: when the limit is hit, a moment's figures are short if even the oldest
        // order loaded is after it.
        $last = end($orders);
        if (count($orders) >= self::SALES_LIMIT && $last instanceof WC_Order) {
            $oldest = self::timestamp($last);
            foreach ($since as $name => $start) {
                $out[$name]['capped'] = $oldest >= $start;
            }
        }

        $refunds = wc_get_orders([
            'type' => 'shop_order_refund',
            'date_created' => $from,
            'limit' => self::SALES_LIMIT,
        ]);
        foreach (is_array($refunds) ? $refunds : [] as $refund) {
            if (!$refund instanceof WC_Order_Refund) {
                continue;
            }
            $time = self::timestamp($refund);
            foreach ($since as $name => $start) {
                if ($time >= $start) {
                    $out[$name]['total'] -= (float) $refund->get_amount();
                }
            }
        }
        return $out;
    }

    /**
     * Change an order's status, as a person did it (WooCommerce adds the "status changed" note,
     * sends its emails and adjusts stock).
     *
     * @param WC_Order $order
     * @param string $status Without "wc-".
     * @return bool
     */
    public static function set_status($order, $status)
    {
        if (!array_key_exists($status, self::statuses()) || $status === $order->get_status()) {
            return false;
        }
        return (bool) $order->update_status($status, '', true);
    }

    /**
     * @param WC_Order $order
     * @param string $text Already sanitized.
     * @param bool $to_customer True: WooCommerce emails it to the customer ("Customer note" email).
     * @return int The note's ID, 0 on failure.
     */
    public static function add_note($order, $text, $to_customer)
    {
        return (int) $order->add_order_note($text, $to_customer ? 1 : 0, true);
    }

    /**
     * How many orders a customer has placed (registered: by account; guests: by email, up to 100).
     *
     * @param WC_Order $order
     * @return int
     */
    public static function customer_order_count($order)
    {
        $customer = (int) $order->get_customer_id();
        if ($customer > 0 && function_exists('wc_get_customer_order_count')) {
            return (int) wc_get_customer_order_count($customer);
        }
        $email = (string) $order->get_billing_email();
        if ('' === $email) {
            return 1;
        }
        $ids = wc_get_orders(['type' => 'shop_order', 'billing_email' => $email, 'limit' => 100, 'return' => 'ids']);
        return max(1, count((array) $ids));
    }
}
