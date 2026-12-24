<?php
/**
 * Kreebi AI Builder section on this plugin's own screen (never site-wide), for people who can
 * install or activate plugins. No outside calls and no remote images: it only checks which
 * plugins are installed.
 * - The free Kreebi AI Website Builder (WordPress.org) isn't active: offer it. Install opens
 *   Plugins › Add New on a search for it, with its details popup open; Activate activates it.
 * - It's active but the Essential Addons aren't: offer the Addons (Activate, or the free plugin's
 *   own "Get Essential Addons" screen).
 * - The Addons are active: nothing.
 * Shown on the Products screen, under the product list (or under the first-product card).
 * Its styles are in assets/admin.css (.krepm-kb-*).
 */

if (!defined('ABSPATH')) {
    exit;
}

class KREPM_Promo
{
    const FREE_SLUG = 'kreebi-ai-website-builder';
    const FREE_FILE = 'kreebi-ai-website-builder/kreebi-ai-website-builder.php';
    const ADDONS_FILE = 'kreebi-ai-website-builder-addons/kreebi-ai-website-builder.php';
    /** The free plugin's screen that explains and downloads the Essential Addons. */
    const ADDONS_PAGE = 'kreebi-ai-website-builder-installing-addons';
    /** Added to the Install link, so the Add Plugins screen opens the free plugin's details popup. */
    const OPEN_ARG = 'krepm_open';

    /**
     * What to offer, or null when nothing should show.
     *
     * @return array{title:string, text:string, points:array<int,array{0:string,1:string}>, button:string, url:string, more:string}|null
     */
    public static function offer()
    {
        if (!current_user_can('install_plugins') && !current_user_can('activate_plugins')) {
            return null;
        }
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        if (is_plugin_active(self::ADDONS_FILE)) {
            return null;
        }
        $plugins = get_plugins();

        if (!is_plugin_active(self::FREE_FILE)) {
            $installed = isset($plugins[self::FREE_FILE]);
            if ($installed && !current_user_can('activate_plugin', self::FREE_FILE)) {
                return null;
            }
            if (!$installed && !current_user_can('install_plugins')) {
                return null;
            }
            return [
                'title' => __('Build your whole website with AI', 'kreebi-product-manager-for-woocommerce'),
                'text' => __('Tell Kreebi about your business in a chat and it writes and designs your pages for you, from the same team as this plugin.', 'kreebi-product-manager-for-woocommerce'),
                'points' => [
                    ['chat', __('Pages built from a simple chat', 'kreebi-product-manager-for-woocommerce')],
                    ['eye', __('Live preview while Kreebi works', 'kreebi-product-manager-for-woocommerce')],
                    ['phone', __('Looks great on phones and tablets', 'kreebi-product-manager-for-woocommerce')],
                    ['layout', __('Fits in with your current theme', 'kreebi-product-manager-for-woocommerce')],
                    ['image', __('Use your own logo and photos', 'kreebi-product-manager-for-woocommerce')],
                    ['pencil', __('Change anything by just asking', 'kreebi-product-manager-for-woocommerce')],
                    ['rocket', __('A finished site in minutes, not weeks', 'kreebi-product-manager-for-woocommerce')],
                    ['gift', __('Free to start, with daily AI credits', 'kreebi-product-manager-for-woocommerce')],
                ],
                'button' => $installed ? __('Activate Kreebi AI Builder', 'kreebi-product-manager-for-woocommerce') : __('Install Kreebi AI Builder', 'kreebi-product-manager-for-woocommerce'),
                'url' => $installed
                    ? wp_nonce_url(admin_url('plugins.php?action=activate&plugin=' . rawurlencode(self::FREE_FILE)), 'activate-plugin_' . self::FREE_FILE)
                    : self::install_url(),
                'more' => 'https://wordpress.org/plugins/kreebi-ai-website-builder/',
            ];
        }

        $installed = isset($plugins[self::ADDONS_FILE]);
        if ($installed && !current_user_can('activate_plugin', self::ADDONS_FILE)) {
            return null;
        }
        return [
            'title' => __('Unlock the full Kreebi AI Builder', 'kreebi-product-manager-for-woocommerce'),
            'text' => __('Essential Addons bring the complete chat builder into WordPress and keep your pages, forms and SEO in step.', 'kreebi-product-manager-for-woocommerce'),
            'points' => [
                ['sparkle', __('The full chat builder inside WordPress', 'kreebi-product-manager-for-woocommerce')],
                ['bolt', __('Update your pages in one click', 'kreebi-product-manager-for-woocommerce')],
                ['inbox', __('Contact forms with a submissions inbox', 'kreebi-product-manager-for-woocommerce')],
                ['search', __('SEO, sitemap and llms.txt set up for you', 'kreebi-product-manager-for-woocommerce')],
                ['history', __('Undo any change from your history', 'kreebi-product-manager-for-woocommerce')],
                ['devices', __('Edit on the go from any phone or computer', 'kreebi-product-manager-for-woocommerce')],
                ['shield', __('Nothing goes live until you sync', 'kreebi-product-manager-for-woocommerce')],
                ['sliders', __('Logo, menu and brand in one place', 'kreebi-product-manager-for-woocommerce')],
            ],
            'button' => $installed ? __('Activate Essential Addons', 'kreebi-product-manager-for-woocommerce') : __('Get Essential Addons', 'kreebi-product-manager-for-woocommerce'),
            'url' => $installed
                ? wp_nonce_url(admin_url('plugins.php?action=activate&plugin=' . rawurlencode(self::ADDONS_FILE)), 'activate-plugin_' . self::ADDONS_FILE)
                : admin_url('admin.php?page=' . self::ADDONS_PAGE),
            'more' => 'https://builder.kreebi.com/',
        ];
    }


    public static function init()
    {
        add_action('admin_enqueue_scripts', [__CLASS__, 'open_details'], 20);
    }

    /**
     * Plugins › Add New, searching for the free plugin, with a flag to open its details popup.
     *
     * @return string
     */
    public static function install_url()
    {
        return self_admin_url('plugin-install.php?tab=search&type=term&s=' . rawurlencode(self::FREE_SLUG) . '&' . self::OPEN_ARG . '=1');
    }

    /**
     * On Plugins › Add New, after the Install button above: open the free plugin's details popup
     * (WordPress's own, with its Install Now button) by clicking its "More Details" link. Does
     * nothing without the flag, and takes the flag off the address afterwards.
     *
     * @param string $hook
     */
    public static function open_details($hook)
    {
        if ('plugin-install.php' !== $hook || !wp_script_is('plugin-install', 'enqueued')) {
            return;
        }
        wp_add_inline_script('plugin-install', '(function ($) {
    var arg = ' . wp_json_encode(self::OPEN_ARG) . ', slug = ' . wp_json_encode(self::FREE_SLUG) . ';
    var url = new URL(window.location.href);
    if (url.searchParams.get(arg) !== "1") {
        return;
    }
    $(function () {
        setTimeout(function () {
            var link = $(".plugin-card-" + slug + " a.open-plugin-details-modal").first();
            if (link.length) {
                link.trigger("click");
            }
            url.searchParams.delete(arg);
            window.history.replaceState(null, "", url.toString());
        }, 0);
    });
})(jQuery);');
    }

    /** Line icons (24×24, stroke) for the points. */
    const ICONS = [
        'chat' => '<path d="M21 12a8 8 0 0 1-11.6 7.1L4 20l1-4.6A8 8 0 1 1 21 12z"/><path d="M8.5 11h7M8.5 14h4"/>',
        'eye' => '<path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/>',
        'phone' => '<rect x="6.5" y="2.5" width="11" height="19" rx="2.5"/><path d="M11 18h2"/>',
        'layout' => '<rect x="3" y="3.5" width="18" height="17" rx="2.5"/><path d="M3 9h18M9 9v11.5"/>',
        'image' => '<rect x="3" y="4" width="18" height="16" rx="2.5"/><circle cx="9" cy="9.5" r="1.8"/><path d="M21 15.5l-5-5-9 9.5"/>',
        'pencil' => '<path d="M4 20h4L19 9a2.8 2.8 0 0 0-4-4L4 16z"/><path d="M13.5 6.5l4 4"/>',
        'rocket' => '<path d="M12 15l-3-3a13 13 0 0 1 9-8.5 13 13 0 0 1-6 11.5z"/><path d="M9 12H5.5l2.5-4h4M12 15v3.5l4-2.5v-4"/><path d="M6.5 16.5C5 17.5 4.5 19.5 4.5 19.5s2-.5 3-2"/>',
        'gift' => '<rect x="3.5" y="8" width="17" height="4" rx="1"/><path d="M5 12v8.5h14V12M12 8v12.5"/><path d="M12 8S10.5 3.5 8 4.2 8.5 8 12 8zM12 8s1.5-4.5 4-3.8S15.5 8 12 8z"/>',
        'sparkle' => '<path d="M12 3l1.9 5.1L19 10l-5.1 1.9L12 17l-1.9-5.1L5 10l5.1-1.9z"/><path d="M19 15.5l.8 1.7 1.7.8-1.7.8-.8 1.7-.8-1.7-1.7-.8 1.7-.8z"/>',
        'bolt' => '<path d="M13 2.5L4.5 13.5H12l-1 8 8.5-11H12z"/>',
        'inbox' => '<path d="M3 13.5l2.6-8a2 2 0 0 1 1.9-1.5h9a2 2 0 0 1 1.9 1.5l2.6 8V19a1.5 1.5 0 0 1-1.5 1.5h-15A1.5 1.5 0 0 1 3 19z"/><path d="M3 13.5h5l1.5 2.5h5l1.5-2.5h5"/>',
        'search' => '<circle cx="11" cy="11" r="6.5"/><path d="M20.5 20.5l-4.8-4.8"/>',
        'history' => '<path d="M3.5 12a8.5 8.5 0 1 0 2.5-6"/><path d="M3 3.5V8h4.5"/><path d="M12 7.5V12l3 2"/>',
        'devices' => '<rect x="2.5" y="4" width="14" height="10" rx="1.8"/><path d="M6 18h7"/><rect x="15.5" y="9" width="6" height="11" rx="1.5"/>',
        'shield' => '<path d="M12 21s7.5-3.5 7.5-9.5V5.5L12 3 4.5 5.5v6C4.5 17.5 12 21 12 21z"/><path d="M9 12l2.2 2.2L15.5 10"/>',
        'sliders' => '<path d="M4 6h10M18 6h2M4 12h4M12 12h8M4 18h12"/><circle cx="16" cy="6" r="2"/><circle cx="10" cy="12" r="2"/><circle cx="18" cy="18" r="2"/>',
    ];

    /** The Kreebi mark (inline: no remote image). */
    const LOGO = '<svg width="26" height="26" viewBox="-1.08 -0.03 16.8 15.75" aria-hidden="true" focusable="false"><path d="M0 3.28761C0 3.05035 0.121075 2.8295 0.321096 2.7019L3.48813 0.681551C3.9506 0.386528 4.55651 0.718699 4.55651 1.26726V8.83874C4.55651 9.07499 4.43645 9.29505 4.2378 9.42292L1.07076 11.4615C0.608425 11.7591 0 11.4271 0 10.8773V3.28761Z" fill="#7C28EE"/><path d="M9.87539 1.83126C9.94064 1.76536 10.0295 1.72827 10.1223 1.72827H14.4808C14.7903 1.72827 14.9453 2.10244 14.7265 2.32127L10.2362 6.81152C10.1711 6.87667 10.0827 6.91327 9.99058 6.91327H5.67737C5.36874 6.91327 5.21338 6.54085 5.43049 6.32152L9.87539 1.83126Z" fill="#7C28EE"/><path d="M5.05371 8.34987C5.05371 8.16228 5.20266 8.00857 5.39016 8.00268L9.06402 7.88715C9.16173 7.88408 9.25621 7.92231 9.32427 7.99248L15.4353 14.2922C15.6479 14.5115 15.4945 14.8787 15.189 14.8814L10.2959 14.9251C10.1932 14.9261 10.0954 14.8815 10.0287 14.8035L5.13701 9.07964C5.08325 9.01673 5.05371 8.93671 5.05371 8.85396V8.34987Z" fill="#5F1DB8"/><path d="M1.30908 12.9629C1.30908 12.7189 1.43712 12.4927 1.64638 12.3672L3.90865 11.0098C4.37481 10.7301 4.9671 11.07 4.96078 11.6136L4.93085 14.1873C4.92642 14.5679 4.6167 14.874 4.23616 14.874H2.00382C1.62013 14.874 1.30908 14.563 1.30908 14.1793V12.9629Z" fill="#C084FC"/></svg>';

    public static function render()
    {
        $offer = self::offer();
        if (!$offer) {
            return;
        }
        // phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- LOGO and ICONS are static inline SVG.
        ?>
        <div class="krepm-kb-wrap">
            <section class="krepm-kb" aria-labelledby="krepm-kb-title">
                <div class="krepm-kb-brand">
                    <span class="krepm-kb-logo"><?php echo self::LOGO; ?></span>
                    <span class="krepm-kb-name">Kreebi AI Builder</span>
                </div>
                <div class="krepm-kb-main">
                    <h2 id="krepm-kb-title"><?php echo esc_html($offer['title']); ?></h2>
                    <p><?php echo esc_html($offer['text']); ?></p>
                    <ul class="krepm-kb-points">
                        <?php foreach ($offer['points'] as $point) : ?>
                            <li>
                                <span class="krepm-kb-ico"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><?php echo isset(self::ICONS[$point[0]]) ? self::ICONS[$point[0]] : ''; ?></svg></span>
                                <span><?php echo esc_html($point[1]); ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
                <div class="krepm-kb-actions">
                    <a class="krepm-kb-cta" href="<?php echo esc_url($offer['url']); ?>"><?php echo esc_html($offer['button']); ?></a>
                    <a class="krepm-kb-more" href="<?php echo esc_url($offer['more']); ?>" target="_blank" rel="noopener"><?php esc_html_e('Learn more', 'kreebi-product-manager-for-woocommerce'); ?> <span aria-hidden="true">&rarr;</span><span class="screen-reader-text"> <?php esc_html_e('(opens in a new tab)', 'kreebi-product-manager-for-woocommerce'); ?></span></a>
                </div>
            </section>
        </div>
        <?php
        // phpcs:enable
    }
}
