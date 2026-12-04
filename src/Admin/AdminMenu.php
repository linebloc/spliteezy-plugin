<?php

namespace Spliteezy\Admin;

use Spliteezy\Core\DeliveryCheck;
use Spliteezy\Core\Options;

defined('ABSPATH') || exit;

class AdminMenu
{
    public function register(): void
    {
        add_action('admin_menu', [$this, 'add_menu']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_assets']);
        add_action('admin_notices', [$this, 'render_update_notice']);
        add_action('admin_notices', [$this, 'render_stale_cache_notice']);
    }

    public function add_menu(): void
    {
        add_menu_page(
            __('Spliteezy', 'spliteezy'),
            __('Spliteezy', 'spliteezy'),
            'spliteezy_view',
            'spliteezy',
            [new TestListPage, 'render'],
            'data:image/svg+xml;base64,'.base64_encode($this->logo_svg()),
            76
        );

        add_submenu_page(
            'spliteezy',
            __('A/B Tests', 'spliteezy'),
            __('A/B Tests', 'spliteezy'),
            'spliteezy_view',
            'spliteezy'
        );

        // Only show the variant posts debug page in dev mode.
        if (Options::dev_mode()) {
            add_submenu_page(
                'spliteezy',
                __('Variant Posts', 'spliteezy'),
                __('Variant Posts', 'spliteezy'),
                'spliteezy_view',
                'spliteezy-variants',
                [new VariantsPage, 'render']
            );
        }

        add_submenu_page(
            'spliteezy',
            __('Settings', 'spliteezy'),
            __('Settings', 'spliteezy'),
            'manage_options',
            'spliteezy-settings',
            [new SettingsPage, 'render']
        );
    }

    public function enqueue_assets(string $hook): void
    {
        if (strpos($hook, 'spliteezy') === false) {
            return;
        }

        wp_register_style(
            'spliteezy-fonts',
            SPLITEEZY_URL.'assets/css/fonts.css',
            [],
            SPLITEEZY_VERSION
        );

        wp_enqueue_style(
            'spliteezy-admin',
            SPLITEEZY_URL.'assets/css/admin.css',
            ['spliteezy-fonts'],
            SPLITEEZY_VERSION
        );

        if (strpos($hook, 'toplevel_page_spliteezy') !== false || strpos($hook, 'spliteezy-variants') !== false) {
            wp_enqueue_style(
                'spliteezy-dashboard',
                SPLITEEZY_URL.'assets/css/dashboard.css',
                ['spliteezy-fonts'],
                SPLITEEZY_VERSION
            );
        }
    }

    /**
     * Shown on every Spliteezy admin page (never elsewhere in wp-admin) when
     * the connected API reports this plugin version as due for an update.
     * Recorded by Client::record_version_notice() on the plugin's last API
     * response — this never makes a request of its own.
     */
    public function render_update_notice(): void
    {
        $screen = get_current_screen();

        if (! $screen || strpos($screen->id, 'spliteezy') === false) {
            return;
        }

        $notice = Options::update_notice();

        if (empty($notice['recommended'])) {
            return;
        }

        echo '<div class="eezy-update-notice"><span class="eezy-update-notice__dot"></span><p>'
            .esc_html(sprintf(
                /* translators: %s: latest available Spliteezy plugin version. */
                __('A newer version of Spliteezy is available (v%s). Updating is recommended for the best tracking accuracy and performance.', 'spliteezy'),
                $notice['latest_version']
            ))
            .' <a href="'.esc_url(admin_url('plugins.php')).'">'.esc_html__('Update now', 'spliteezy').'</a>'
            .'</p></div>';
    }

    /**
     * Warns when a cache Spliteezy cannot clear is still serving a tested
     * page as it was before the last test change.
     */
    public function render_stale_cache_notice(): void
    {
        $screen = get_current_screen();

        if (! $screen || strpos($screen->id, 'spliteezy') === false) {
            return;
        }

        $titles = [];

        foreach (DeliveryCheck::stale_post_ids() as $post_id) {
            $title = get_the_title($post_id);
            $titles[] = $title !== '' ? $title : '#'.$post_id;
        }

        if (empty($titles)) {
            return;
        }

        echo '<div class="notice notice-warning"><p>'
            .esc_html(sprintf(
                /* translators: %s: comma-separated list of page titles. */
                __('Visitors are still getting an older cached copy of: %s. A cache Spliteezy cannot clear (a CDN or your host\'s page cache) is serving the page as it was before the last test change, so the test is not running correctly there. Clear that cache once; this message goes away within an hour after you do.', 'spliteezy'),
                implode(', ', $titles)
            ))
            .'</p></div>';
    }

    /**
     * The Spliteezy A/B-branch mark as a menu icon: two variant panels (A
     * faded, B solid) branching from a single visitor dot. Fill-only shapes —
     * wp-admin's svg-painter.js recolors fill attributes to match the admin
     * color scheme but ignores strokes, so the stroked logo paths from the
     * full logo cannot be used here.
     */
    private function logo_svg(): string
    {
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor">'
            .'<rect x="1.6" y="2.2" width="7" height="5.8" rx="1.6" fill-opacity="0.5"/>'
            .'<rect x="11.4" y="2.2" width="7" height="5.8" rx="1.6"/>'
            .'<rect x="6.65" y="7.4" width="1.8" height="6.4" rx="0.9" transform="rotate(-50.8 7.55 10.6)"/>'
            .'<rect x="11.55" y="7.4" width="1.8" height="6.4" rx="0.9" transform="rotate(50.8 12.45 10.6)"/>'
            .'<rect x="9.1" y="11.6" width="1.8" height="4.2" rx="0.9"/>'
            .'<circle cx="10" cy="16" r="1.9"/>'
            .'</svg>';
    }
}
