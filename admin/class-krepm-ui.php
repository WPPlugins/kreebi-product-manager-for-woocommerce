<?php
/**
 * Small pieces every screen uses: icons (inline SVG, shipped with the plugin), the page header,
 * the Products | Orders switcher, status badges, buttons and "not set up" boxes.
 * Everything returns HTML that is escaped here.
 */

if (!defined('ABSPATH')) {
    exit;
}

class KREPM_UI
{
    /** Stroke icons, 24×24. Fixed markup from this file only. */
    const ICONS = [
        'plus' => '<path d="M12 5v14M5 12h14"/>',
        'search' => '<circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/>',
        'box' => '<path d="M21 8 12 3 3 8v8l9 5 9-5V8Z"/><path d="m3 8 9 5 9-5M12 13v8"/>',
        'eye' => '<path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/>',
        'pencil' => '<path d="M4 20h4L19 9l-4-4L4 16v4Z"/><path d="m13.5 6.5 4 4"/>',
        'alert' => '<circle cx="12" cy="12" r="9"/><path d="M12 8v5M12 16.5v.01"/>',
        'list' => '<path d="M8 6h13M8 12h13M8 18h13M3.5 6h.01M3.5 12h.01M3.5 18h.01"/>',
        'grid' => '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/>',
        'more' => '<circle cx="5" cy="12" r="1.2"/><circle cx="12" cy="12" r="1.2"/><circle cx="19" cy="12" r="1.2"/>',
        'ext' => '<path d="M14 4h6v6M20 4l-9 9M18 14v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1h5"/>',
        'trash' => '<path d="M4 7h16M10 11v6M14 11v6M6 7l1 12a2 2 0 0 0 2 2h6a2 2 0 0 0 2-2l1-12M9 7V4h6v3"/>',
        'gear' => '<circle cx="12" cy="12" r="3"/><path d="M12 2v3M12 19v3M4.2 4.2l2.1 2.1M17.7 17.7l2.1 2.1M2 12h3M19 12h3M4.2 19.8l2.1-2.1M17.7 6.3l2.1-2.1"/>',
        'back' => '<path d="m15 18-6-6 6-6"/>',
        'x' => '<path d="M18 6 6 18M6 6l12 12"/>',
        'check' => '<path d="m5 12 5 5L20 7"/>',
        'check-circle' => '<circle cx="12" cy="12" r="9"/><path d="m8 12 3 3 5-6"/>',
        'star' => '<path d="m12 3 2.8 5.7 6.2.9-4.5 4.4 1 6.2L12 17.3 6.5 20.2l1-6.2L3 9.6l6.2-.9L12 3Z"/>',
        'image' => '<rect x="3" y="4" width="18" height="16" rx="2.5"/><circle cx="9" cy="10" r="2"/><path d="m21 16-5-5-9 9"/>',
        'minus' => '<path d="M5 12h14"/>',
        'info' => '<circle cx="12" cy="12" r="9"/><path d="M12 11v5M12 7.5v.01"/>',
        'upload' => '<path d="M12 16V4M7 9l5-5 5 5M4 16v3a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-3"/>',
        'tag' => '<path d="M3 12V4a1 1 0 0 1 1-1h8l9 9-9 9-9-9Z"/><circle cx="8" cy="8" r="1.5"/>',
        'folder' => '<path d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7Z"/>',
        'pin' => '<path d="M12 21s-7-6.2-7-12a7 7 0 0 1 14 0c0 5.8-7 12-7 12Z"/><circle cx="12" cy="9" r="2.5"/>',
        'cart' => '<circle cx="9" cy="20" r="1.5"/><circle cx="18" cy="20" r="1.5"/><path d="M2 3h3l2.6 12.4a1 1 0 0 0 1 .8h9.7a1 1 0 0 0 1-.8L21 7H6"/>',
        'mail' => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/>',
        'phone' => '<path d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 6a2 2 0 0 1 2-2Z"/>',
        'copy' => '<rect x="9" y="9" width="11" height="11" rx="2"/><path d="M5 15V5a1 1 0 0 1 1-1h10"/>',
        'note' => '<path d="M5 3h10l4 4v14H5V3Z"/><path d="M9 11h6M9 15h6"/>',
        'text' => '<path d="M4 6h16M4 12h10M4 18h13"/>',
        'layers' => '<path d="m12 3 9 5-9 5-9-5 9-5Z"/><path d="m3 13 9 5 9-5"/>',
        'link' => '<path d="M8 12h8"/><path d="M10 7H8a5 5 0 0 0 0 10h2M14 7h2a5 5 0 0 1 0 10h-2"/>',
        'warehouse' => '<path d="M3 21V8l9-5 9 5v13"/><path d="M7 21v-8h10v8M7 17h10"/>',
        'undo' => '<path d="M9 14 4 9l5-5"/><path d="M4 9h10a6 6 0 0 1 0 12h-3"/>',
        'card' => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 10h18M7 15h3"/>',
        'truck' => '<path d="M3 6h11v10H3zM14 9h4l3 3v4h-7"/><circle cx="7" cy="18" r="1.8"/><circle cx="17" cy="18" r="1.8"/>',
        'chart' => '<path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/>',
    ];

    /**
     * @param string $name A key of ICONS.
     * @param string $class Extra class (krepm-i-sm…).
     * @return string
     */
    public static function icon($name, $class = '')
    {
        $paths = isset(self::ICONS[$name]) ? self::ICONS[$name] : '';
        return '<svg class="krepm-i' . ('' !== $class ? ' ' . esc_attr($class) : '') . '" viewBox="0 0 24 24" aria-hidden="true" focusable="false">' . $paths . '</svg>';
    }

    /**
     * The page header: Kreebi mark, an optional back link, the title (with badges after it) or a
     * subtitle, and buttons on the right.
     *
     * @param string $title Plain text.
     * @param array{sub?: string, badges?: string, actions?: string, back?: array{0: string, 1: string}} $args
     *        sub: plain text; badges and actions: HTML escaped by the caller; back: [url, label].
     * @return string
     */
    public static function header($title, array $args = [])
    {
        $html = '<div class="krepm-head">';
        $html .= '<span class="krepm-mark" aria-hidden="true"><img src="' . esc_url(KREPM_URL . 'assets/images/kreebi-mark.svg') . '" width="30" height="30" alt="" /></span>';
        $html .= '<div class="krepm-head-text">';
        if (!empty($args['back'])) {
            $html .= '<a class="krepm-crumb" href="' . esc_url($args['back'][0]) . '">' . self::icon('back', 'krepm-i-sm') . esc_html($args['back'][1]) . '</a>';
        }
        $html .= '<div class="krepm-title-row"><h1>' . esc_html($title) . '</h1>' . (isset($args['badges']) ? $args['badges'] : '') . '</div>';
        if (!empty($args['sub'])) {
            $html .= '<p>' . esc_html($args['sub']) . '</p>';
        }
        $html .= '</div>';
        if (!empty($args['actions'])) {
            $html .= '<div class="krepm-head-actions">' . $args['actions'] . '</div>';
        }
        // WordPress moves admin notices to just after this element.
        return $html . '</div><hr class="wp-header-end" />';
    }

    /**
     * Products | Orders, on the two list screens. Orders only for users who can manage orders.
     *
     * @param string $active 'products' or 'orders'.
     * @return string
     */
    public static function nav($active)
    {
        if (!current_user_can(KREPM_Admin::ORDERS_CAP)) {
            return '';
        }
        $to_send = KREPM_Orders::to_send_count();
        $items = [
            'products' => [KREPM_Admin::url(), 'box', __('Products', 'kreebi-product-manager-for-woocommerce'), ''],
            'orders' => [
                KREPM_Admin::orders_url(),
                'cart',
                __('Orders', 'kreebi-product-manager-for-woocommerce'),
                /* translators: %s: number of orders that are paid and waiting to be sent */
                $to_send ? sprintf(_n('%s to send', '%s to send', $to_send, 'kreebi-product-manager-for-woocommerce'), number_format_i18n($to_send)) : '',
            ],
        ];
        $html = '<nav class="krepm-nav" aria-label="' . esc_attr__('Kreebi Products', 'kreebi-product-manager-for-woocommerce') . '">';
        foreach ($items as $key => $item) {
            $on = $key === $active;
            $html .= '<a href="' . esc_url($item[0]) . '"' . ($on ? ' class="is-on" aria-current="page"' : '') . '>' . self::icon($item[1], 'krepm-i-sm') . esc_html($item[2])
                . ('' !== $item[3] ? '<span class="krepm-nav-count">' . esc_html($item[3]) . '</span>' : '') . '</a>';
        }
        return $html . '</nav>';
    }

    /**
     * A button-styled link.
     *
     * @param string $url
     * @param string $text
     * @param string $icon Icon name, or ''.
     * @param string $class Extra classes (is-primary, is-sm, is-ghost…).
     * @param bool $new_tab
     * @return string
     */
    public static function button($url, $text, $icon = '', $class = '', $new_tab = false)
    {
        return '<a class="krepm-btn' . ('' !== $class ? ' ' . esc_attr($class) : '') . '" href="' . esc_url($url) . '"' . ($new_tab ? ' target="_blank" rel="noopener"' : '') . '>'
            . ('' !== $icon ? self::icon($icon, 'krepm-i-sm') : '')
            . esc_html($text)
            . ($new_tab ? '<span class="screen-reader-text"> ' . esc_html__('(opens in a new tab)', 'kreebi-product-manager-for-woocommerce') . '</span>' : '')
            . '</a>';
    }

    /**
     * @param string $status A product status.
     * @return string
     */
    public static function product_badge($status)
    {
        $labels = [
            'publish' => __('Published', 'kreebi-product-manager-for-woocommerce'),
            'draft' => __('Draft', 'kreebi-product-manager-for-woocommerce'),
            'pending' => __('Pending review', 'kreebi-product-manager-for-woocommerce'),
            'private' => __('Private', 'kreebi-product-manager-for-woocommerce'),
            'future' => __('Scheduled', 'kreebi-product-manager-for-woocommerce'),
            'new' => __('Not saved yet', 'kreebi-product-manager-for-woocommerce'),
        ];
        $label = isset($labels[$status]) ? $labels[$status] : $status;
        return '<span class="krepm-badge is-' . esc_attr($status) . '">' . esc_html($label) . '</span>';
    }

    /**
     * @param string $status An order status without "wc-".
     * @return string
     */
    public static function order_badge($status)
    {
        $colors = ['processing' => 'green', 'on-hold' => 'amber', 'completed' => 'blue', 'failed' => 'red'];
        $color = isset($colors[$status]) ? $colors[$status] : 'grey';
        return '<span class="krepm-badge is-' . esc_attr($color) . '">' . esc_html(wc_get_order_status_name($status)) . '</span>';
    }

    /**
     * A "this isn't set up in WooCommerce" box. The button shows only to users who can change
     * WooCommerce's settings.
     *
     * @param string $text Plain text.
     * @param string $setup_key A KREPM_Setup::url() key.
     * @param string $button Button text.
     * @return string
     */
    public static function setup_notice($text, $setup_key, $button)
    {
        $html = '<div class="krepm-setup">' . self::icon('alert', 'krepm-i-sm') . '<div><p>' . esc_html($text) . '</p>';
        if (current_user_can('manage_woocommerce')) {
            $html .= self::button(KREPM_Setup::url($setup_key), $button, '', 'is-sm', false);
        } else {
            $html .= '<p class="krepm-setup-ask">' . esc_html__('Ask a shop manager to set this up.', 'kreebi-product-manager-for-woocommerce') . '</p>';
        }
        return $html . '</div></div>';
    }

    /**
     * A message after a redirect, shown as a toast (or in place, without JavaScript).
     *
     * @param string $type success|error
     * @param string $text
     * @return string
     */
    public static function toast($type, $text)
    {
        return '<div class="krepm-toast is-' . esc_attr($type) . '" role="status">' . self::icon('success' === $type ? 'check-circle' : 'alert') . '<span>' . esc_html($text) . '</span>'
            . '<button type="button" class="krepm-toast-close" aria-label="' . esc_attr__('Dismiss', 'kreebi-product-manager-for-woocommerce') . '">' . self::icon('x', 'krepm-i-sm') . '</button></div>';
    }

    /**
     * What the screens may print, for wp_kses() at every echo (late escaping): WordPress's post
     * HTML (covers WooCommerce's prices and addresses) plus this plugin's forms, inline SVG icons
     * and templates, each with data-* and the ARIA attributes the screens use.
     *
     * @return array<string,array<string,bool>>
     */
    public static function allowed_html()
    {
        static $allowed = null;
        if (null !== $allowed) {
            return $allowed;
        }
        $global = array_fill_keys(['class', 'id', 'style', 'title', 'role', 'hidden', 'tabindex', 'data-*', 'aria-label', 'aria-labelledby', 'aria-describedby', 'aria-hidden', 'aria-current', 'aria-live', 'aria-controls', 'aria-selected', 'aria-pressed', 'aria-expanded'], true);
        $extra = [
            'svg' => ['viewbox', 'focusable', 'xmlns', 'width', 'height', 'fill', 'stroke'],
            'path' => ['d', 'fill', 'stroke'],
            'circle' => ['cx', 'cy', 'r', 'fill', 'stroke'],
            'rect' => ['x', 'y', 'width', 'height', 'rx', 'ry', 'fill', 'stroke'],
            'form' => ['method', 'action', 'novalidate'],
            'input' => ['type', 'name', 'value', 'checked', 'disabled', 'readonly', 'required', 'placeholder', 'autocomplete', 'inputmode', 'min', 'max', 'step', 'maxlength', 'size'],
            'select' => ['name', 'multiple', 'disabled', 'required'],
            'option' => ['value', 'selected', 'disabled'],
            'textarea' => ['name', 'rows', 'cols', 'placeholder', 'disabled', 'readonly', 'required', 'maxlength'],
            'button' => ['type', 'name', 'value', 'disabled', 'form'],
            'label' => ['for'],
            'fieldset' => ['disabled'],
            'legend' => [],
            'template' => [],
            'details' => ['open'],
            'summary' => [],
            'nav' => [],
            'section' => [],
            'aside' => [],
            'address' => [],
            'kbd' => [],
            'bdi' => [],
            'hr' => [],
            'img' => ['src', 'alt', 'width', 'height', 'loading', 'decoding', 'srcset', 'sizes'],
            'a' => ['href', 'target', 'rel'],
            'th' => ['scope', 'colspan', 'rowspan'],
            'td' => ['colspan', 'rowspan'],
        ];
        $allowed = wp_kses_allowed_html('post');
        foreach ($extra as $tag => $attributes) {
            $allowed[$tag] = array_merge(isset($allowed[$tag]) ? (array) $allowed[$tag] : [], $global, array_fill_keys($attributes, true));
        }
        foreach ($allowed as $tag => $attributes) {
            $allowed[$tag] = array_merge((array) $attributes, $global);
        }
        return $allowed;
    }
}
