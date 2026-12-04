<?php

namespace Spliteezy\Admin;

use Spliteezy\Api\Manifest;
use Spliteezy\Core\Options;

defined('ABSPATH') || exit;

/**
 * Ways into a test from the places a site owner already is: the Pages
 * list, the admin bar while viewing or editing a page, and the block
 * editor sidebar. Each one either opens the create wizard with the page
 * already chosen or, when a test is running there, opens that test.
 */
class TestShortcuts
{
    /** Query argument carrying the page to pre-select in the wizard. */
    public const NEW_TEST_ARG = 'spliteezy_new';

    public function register(): void
    {
        if (! Options::is_configured()) {
            return;
        }

        add_filter('post_row_actions', [$this, 'add_row_action'], 10, 2);
        add_filter('page_row_actions', [$this, 'add_row_action'], 10, 2);
        add_action('admin_bar_menu', [$this, 'add_admin_bar_node'], 90);
        add_action('enqueue_block_editor_assets', [$this, 'enqueue_editor_panel']);
    }

    /**
     * @param  array<string, string>  $actions
     * @param  \WP_Post  $post
     * @return array<string, string>
     */
    public function add_row_action($actions, $post)
    {
        if (! is_array($actions) || ! ($post instanceof \WP_Post)) {
            return $actions;
        }

        $link = self::link_for($post);

        if ($link !== null) {
            $actions['spliteezy_test'] = '<a href="'.esc_url($link['url']).'">'.esc_html($link['label']).'</a>';
        }

        return $actions;
    }

    /**
     * @param  \WP_Admin_Bar  $admin_bar
     */
    public function add_admin_bar_node($admin_bar): void
    {
        $post = $this->current_post();

        if ($post === null) {
            return;
        }

        $link = self::link_for($post);

        if ($link === null) {
            return;
        }

        $admin_bar->add_node([
            'id' => 'spliteezy-test',
            'title' => esc_html($link['label']),
            'href' => esc_url($link['url']),
        ]);
    }

    public function enqueue_editor_panel(): void
    {
        $post = get_post();

        if (! ($post instanceof \WP_Post)) {
            return;
        }

        $link = self::link_for($post);

        if ($link === null) {
            return;
        }

        wp_enqueue_script(
            'spliteezy-editor-panel',
            SPLITEEZY_URL.'assets/js/editor-panel.js',
            ['wp-plugins', 'wp-editor', 'wp-components', 'wp-element', 'wp-i18n'],
            SPLITEEZY_VERSION,
            true
        );

        wp_set_script_translations('spliteezy-editor-panel', 'spliteezy', SPLITEEZY_DIR.'languages');

        wp_localize_script('spliteezy-editor-panel', 'spliteezyEditorPanel', [
            'url' => $link['url'],
            'label' => $link['label'],
            'running' => $link['running'],
        ]);
    }

    /**
     * The post the wizard should open on, when the dashboard was reached
     * through one of these shortcuts. Shaped like a post-picker result.
     *
     * @return array{id: int, title: string, type: string, type_label: string, url: string}|null
     */
    public static function preselected_post(): ?array
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only: picks which page the wizard opens on. Nothing is created until the user submits the wizard, which is nonce-protected.
        $post_id = isset($_GET[self::NEW_TEST_ARG]) ? absint(wp_unslash($_GET[self::NEW_TEST_ARG])) : 0;
        $post = $post_id ? get_post($post_id) : null;

        if (! ($post instanceof \WP_Post) || ! self::is_testable($post) || Manifest::local_active_test_for_post($post->ID) !== null) {
            return null;
        }

        $type = get_post_type_object($post->post_type);

        return [
            'id' => $post->ID,
            'title' => $post->post_title,
            'type' => $post->post_type,
            'type_label' => $type ? $type->labels->singular_name : $post->post_type,
            'url' => (string) get_permalink($post->ID),
        ];
    }

    /**
     * Where the shortcut for a post leads, or null when it gets none.
     *
     * @return array{url: string, label: string, running: bool}|null
     */
    private static function link_for(\WP_Post $post): ?array
    {
        // Looked up before is_testable(): on the front end of a page whose
        // variant is being served, meta reads for the original are answered
        // from the variant, so the original would look like a variant itself.
        $test = Manifest::local_active_test_for_post($post->ID);

        if ($test !== null && ! empty($test['id'])) {
            if (! Options::user_can('view')) {
                return null;
            }

            return [
                'url' => add_query_arg(['page' => 'spliteezy', 'test' => rawurlencode((string) $test['id'])], admin_url('admin.php')),
                'label' => __('View A/B test', 'spliteezy'),
                'running' => true,
            ];
        }

        if (! self::is_testable($post) || ! Options::user_can('create')) {
            return null;
        }

        return [
            'url' => add_query_arg(['page' => 'spliteezy', self::NEW_TEST_ARG => $post->ID], admin_url('admin.php')),
            'label' => __('A/B test this page', 'spliteezy'),
            'running' => false,
        ];
    }

    /**
     * A page a test can target: published, of a post type tests are
     * enabled for, and not itself a variant.
     */
    private static function is_testable(\WP_Post $post): bool
    {
        if ($post->post_status !== 'publish') {
            return false;
        }

        if (! in_array($post->post_type, Options::enabled_post_types(), true)) {
            return false;
        }

        return ! get_post_meta($post->ID, '_spliteezy_variant', true);
    }

    /**
     * The post being viewed on the front end or edited in wp-admin.
     */
    private function current_post(): ?\WP_Post
    {
        if (is_admin()) {
            $screen = function_exists('get_current_screen') ? get_current_screen() : null;

            if (! $screen || $screen->base !== 'post') {
                return null;
            }

            $post = get_post();

            return $post instanceof \WP_Post ? $post : null;
        }

        if (! is_singular()) {
            return null;
        }

        $post = get_queried_object();

        return $post instanceof \WP_Post ? $post : null;
    }
}
