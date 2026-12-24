<?php
/**
 * Is the shop set up to take orders? Reads WooCommerce's own settings only (payment methods,
 * shipping zones, its emails' on/off switches, the store address) and stores nothing. Each check
 * has a link to the WooCommerce settings page that fixes it.
 */

if (!defined('ABSPATH')) {
    exit;
}

class KREPM_Setup
{
    /** Our short keys → WooCommerce's email classes. */
    const EMAILS = [
        'new_order' => 'WC_Email_New_Order',
        'processing' => 'WC_Email_Customer_Processing_Order',
        'completed' => 'WC_Email_Customer_Completed_Order',
        'note' => 'WC_Email_Customer_Note',
    ];

    /** @var array<string,mixed> Results within one request. */
    private static $cache = [];

    /**
     * WooCommerce › Settings page for a check.
     *
     * @param string $key payments|shipping|address|emails|email_{new_order,processing,completed,note}
     * @return string
     */
    public static function url($key)
    {
        $args = ['page' => 'wc-settings', 'tab' => 'general'];
        if ('payments' === $key) {
            $args['tab'] = 'checkout';
        } elseif ('shipping' === $key) {
            $args['tab'] = 'shipping';
        } elseif ('emails' === $key) {
            $args['tab'] = 'email';
        } elseif (0 === strpos($key, 'email_') && isset(self::EMAILS[substr($key, 6)])) {
            $args['tab'] = 'email';
            $args['section'] = strtolower(self::EMAILS[substr($key, 6)]);
        }
        return add_query_arg($args, admin_url('admin.php'));
    }

    /**
     * Titles of the payment methods that are turned on.
     *
     * @return string[]
     */
    public static function payment_methods()
    {
        if (!isset(self::$cache['payments'])) {
            $names = [];
            $gateways = function_exists('WC') && WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : [];
            foreach ((array) $gateways as $gateway) {
                if (is_object($gateway) && isset($gateway->enabled) && 'yes' === $gateway->enabled) {
                    $names[] = wp_strip_all_tags((string) $gateway->get_title());
                }
            }
            self::$cache['payments'] = $names;
        }
        return self::$cache['payments'];
    }

    /**
     * 'off' when shipping is turned off in WooCommerce (fine for shops without physical
     * products), 'ok' when some zone (or "the rest of the world") has a method turned on,
     * 'missing' otherwise.
     *
     * @return string
     */
    public static function shipping_state()
    {
        if (!isset(self::$cache['shipping'])) {
            $state = 'missing';
            if (function_exists('wc_shipping_enabled') && !wc_shipping_enabled()) {
                $state = 'off';
            } elseif (class_exists('WC_Shipping_Zones')) {
                $zones = WC_Shipping_Zones::get_zones();
                $zones[] = ['shipping_methods' => (new WC_Shipping_Zone(0))->get_shipping_methods(true)];
                foreach ($zones as $zone) {
                    foreach ((array) $zone['shipping_methods'] as $method) {
                        if (is_object($method) && isset($method->enabled) && 'yes' === $method->enabled) {
                            $state = 'ok';
                            break 2;
                        }
                    }
                }
            }
            self::$cache['shipping'] = $state;
        }
        return self::$cache['shipping'];
    }

    /**
     * @param string $key A key of EMAILS.
     * @return bool True also when the email can't be found (nothing useful to say then).
     */
    public static function email_on($key)
    {
        if (!isset(self::$cache['emails'])) {
            $on = [];
            $emails = function_exists('WC') ? WC()->mailer()->get_emails() : [];
            foreach (self::EMAILS as $short => $class) {
                $on[$short] = isset($emails[$class]) && is_object($emails[$class]) ? (bool) $emails[$class]->is_enabled() : true;
            }
            self::$cache['emails'] = $on;
        }
        return !empty(self::$cache['emails'][$key]);
    }

    /**
     * @return bool
     */
    public static function address_ok()
    {
        return '' !== trim((string) get_option('woocommerce_store_address', '')) && '' !== trim((string) get_option('woocommerce_store_city', ''));
    }

    /**
     * Payments or shipping missing: the shop can't take (physical) orders yet.
     *
     * @return bool
     */
    public static function blocks_orders()
    {
        return !self::payment_methods() || 'missing' === self::shipping_state();
    }

    /**
     * The checklist on the Orders screen.
     *
     * @return array<int,array{key: string, ok: bool, icon: string, title: string, text: string, button: string}>
     */
    public static function checks()
    {
        $payments = self::payment_methods();
        $shipping = self::shipping_state();
        $off = [];
        $effects = [];
        $names = [
            'processing' => [__('Processing order', 'kreebi-product-manager-for-woocommerce'), __('customers won’t get a confirmation when they pay', 'kreebi-product-manager-for-woocommerce')],
            'completed' => [__('Completed order', 'kreebi-product-manager-for-woocommerce'), __('customers won’t hear when their order is sent', 'kreebi-product-manager-for-woocommerce')],
            'note' => [__('Customer note', 'kreebi-product-manager-for-woocommerce'), __('notes you send won’t reach the customer', 'kreebi-product-manager-for-woocommerce')],
        ];
        foreach ($names as $key => $name) {
            if (!self::email_on($key)) {
                $off[] = '“' . $name[0] . '”';
                $effects[] = $name[1];
            }
        }

        return [
            [
                'key' => 'payments',
                'ok' => (bool) $payments,
                'icon' => 'card',
                'title' => __('Payment methods', 'kreebi-product-manager-for-woocommerce'),
                'text' => $payments
                    /* translators: %s: list of payment methods, like "Credit card, PayPal" */
                    ? sprintf(__('Customers can pay by %s.', 'kreebi-product-manager-for-woocommerce'), implode(', ', $payments))
                    : __('No payment method is turned on, so customers can’t pay for an order.', 'kreebi-product-manager-for-woocommerce'),
                'button' => __('Set up payments', 'kreebi-product-manager-for-woocommerce'),
            ],
            [
                'key' => 'shipping',
                'ok' => 'missing' !== $shipping,
                'icon' => 'truck',
                'title' => __('Shipping methods', 'kreebi-product-manager-for-woocommerce'),
                'text' => 'ok' === $shipping
                    ? __('Customers can choose how their order is sent.', 'kreebi-product-manager-for-woocommerce')
                    : ('off' === $shipping
                        ? __('Shipping is turned off in WooCommerce. That’s fine if you only sell things that aren’t sent.', 'kreebi-product-manager-for-woocommerce')
                        : __('No shipping method is set up, so customers can’t choose how their order is sent.', 'kreebi-product-manager-for-woocommerce')),
                'button' => __('Set up shipping', 'kreebi-product-manager-for-woocommerce'),
            ],
            [
                'key' => 'emails',
                'ok' => !$off,
                'icon' => 'mail',
                'title' => __('Emails to customers', 'kreebi-product-manager-for-woocommerce'),
                'text' => !$off
                    ? __('Customers get an email when their order is paid, when it’s sent, and when you send them a note.', 'kreebi-product-manager-for-woocommerce')
                    /* translators: 1: names of emails that are off, 2: what that means */
                    : sprintf(__('Turned off: %1$s. So %2$s.', 'kreebi-product-manager-for-woocommerce'), KREPM_Text::and_list($off, __('and', 'kreebi-product-manager-for-woocommerce')), KREPM_Text::and_list($effects, __('and', 'kreebi-product-manager-for-woocommerce'))),
                'button' => __('Turn on emails', 'kreebi-product-manager-for-woocommerce'),
            ],
            [
                'key' => 'email_new_order',
                'ok' => self::email_on('new_order'),
                'icon' => 'cart',
                'title' => __('New order alerts to you', 'kreebi-product-manager-for-woocommerce'),
                'text' => self::email_on('new_order')
                    ? __('You get an email for every new order.', 'kreebi-product-manager-for-woocommerce')
                    : __('You won’t get an email when a new order comes in.', 'kreebi-product-manager-for-woocommerce'),
                'button' => __('Turn on alerts', 'kreebi-product-manager-for-woocommerce'),
            ],
            [
                'key' => 'address',
                'ok' => self::address_ok(),
                'icon' => 'pin',
                'title' => __('Store address', 'kreebi-product-manager-for-woocommerce'),
                'text' => self::address_ok()
                    ? __('Used for shipping rates and taxes.', 'kreebi-product-manager-for-woocommerce')
                    : __('No store address yet. WooCommerce uses it for shipping rates and taxes.', 'kreebi-product-manager-for-woocommerce'),
                'button' => __('Add address', 'kreebi-product-manager-for-woocommerce'),
            ],
        ];
    }
}
