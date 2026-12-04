<?php

namespace Spliteezy\Core;

use Spliteezy\Admin\AdminMenu;
use Spliteezy\Admin\ConnectHandler;
use Spliteezy\Admin\CreateTestPage;
use Spliteezy\Admin\SettingsPage;
use Spliteezy\Admin\TestDetailPage;
use Spliteezy\Admin\TestListPage;
use Spliteezy\Admin\TestShortcuts;
use Spliteezy\Admin\VariantsPage;
use Spliteezy\Api\Manifest;
use Spliteezy\PostTypes\VariantPostType;
use Spliteezy\Tracking\EventBuffer;
use Spliteezy\Tracking\PurchaseTracker;
use Spliteezy\Tracking\Tracker;

defined('ABSPATH') || exit;

/**
 * Main plugin bootstrap. Initialises all subsystems on plugins_loaded.
 */
final class Plugin
{
    private static ?self $instance = null;

    private function __construct()
    {
        $this->init_subsystems();
    }

    public static function instance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self;
        }

        return self::$instance;
    }

    private function init_subsystems(): void
    {
        // Plugin-shipped translations (languages/). Translations delivered by
        // wordpress.org load automatically and take precedence when present.
        // A five-minute interval WordPress does not ship with.
        add_filter('cron_schedules', static function (array $schedules): array {
            $schedules['spliteezy_five_minutes'] = [
                'interval' => 300,
                'display' => __('Every five minutes (Spliteezy)', 'spliteezy'),
            ];

            return $schedules;
        });

        add_action('spliteezy_flush_event_buffer', [EventBuffer::class, 'flush']);
        add_action('spliteezy_refresh_manifest', [Manifest::class, 'refresh_from_cron']);

        // Self-heals installs that upgraded into this without reactivating.
        add_action('init', static function (): void {
            EventBuffer::install();

            if (! wp_next_scheduled('spliteezy_flush_event_buffer')) {
                wp_schedule_event(time() + 300, 'spliteezy_five_minutes', 'spliteezy_flush_event_buffer');
            }

            if (! wp_next_scheduled('spliteezy_refresh_manifest')) {
                wp_schedule_event(time() + 300, 'spliteezy_five_minutes', 'spliteezy_refresh_manifest');
            }
        });

        add_action('init', static function (): void {
            load_plugin_textdomain('spliteezy', false, dirname(plugin_basename(SPLITEEZY_FILE)).'/languages');
        });

        // Custom post types (must run early for rewrite rules).
        (new VariantPostType)->register();

        // REST endpoint for instant manifest invalidation from the Spliteezy app.
        Manifest::register_flush_endpoint();

        // Page-cache purge hooks (variant edits must purge the control's URL).
        CacheCompat::register_purge_hooks();

        // Vary-mode cache registrations (assignment cookies + variant URL
        // parameter).
        CacheCompat::register_vary_hooks();

        // Checks that tested pages are not being served from an older copy.
        DeliveryCheck::register();

        // Admin UI.
        if (is_admin()) {
            (new AdminMenu)->register();
            (new SettingsPage)->register();
            (new ConnectHandler)->register();
            (new TestListPage)->register();
            (new TestDetailPage)->register();
            (new CreateTestPage)->register();
            (new VariantsPage)->register();
        }

        // "Test this page" entry points — the admin bar one also shows on
        // the front end, so this is not admin-only.
        (new TestShortcuts)->register();

        // Front-end assignment — must run before template_redirect.
        (new Assignor)->register();
        BuilderCompat::register();

        // WooCommerce price overrides for visitors assigned to a variant.
        (new WooCommerceCompat)->register();

        // Tracker script injection.
        (new Tracker)->register();

        // WooCommerce orders as conversions for purchase goals.
        (new PurchaseTracker)->register();

        // Visitor consent via the WP Consent API.
        Consent::register();
    }
}
