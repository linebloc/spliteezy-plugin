<?php

namespace Spliteezy\Core;

defined('ABSPATH') || exit;

/**
 * Page-builder specifics the content swap cannot cover on its own.
 *
 * Builders keep output they generated for a post — stylesheets, rendered
 * HTML — in caches keyed by that post's ID. The swap serves a variant under
 * the original's ID, so without this both arms of a test would share one
 * cache entry and each would at times be shown the other's.
 */
class BuilderCompat
{
    /**
     * Meta a builder generates from a post's content. Never copied between
     * a page and its variant: on the other post it describes the wrong
     * content, and the builder trusts it instead of rebuilding.
     */
    public const GENERATED_META_KEYS = [
        '_elementor_css',
        '_elementor_element_cache',
        '_elementor_page_assets',
    ];

    /**
     * Where a variant keeps the stylesheet Elementor built for it while it
     * was being served in place of its original.
     */
    private const ELEMENTOR_VARIANT_CSS_KEY = '_spliteezy_elementor_css';

    private const ELEMENTOR_CSS_KEY = '_elementor_css';

    /**
     * Elementor caches that must miss, and must not be written, while a
     * variant is served under the original's ID.
     */
    private const ELEMENTOR_VOLATILE_KEYS = [
        '_elementor_element_cache',
        '_elementor_page_assets',
    ];

    public static function register(): void
    {
        // A stored variant stylesheet is only good for the content it was
        // built from.
        add_action('updated_post_meta', [self::class, 'forget_variant_css_on_edit'], 10, 3);
        add_action('added_post_meta', [self::class, 'forget_variant_css_on_edit'], 10, 3);
        add_action('elementor/core/files/clear_cache', [self::class, 'forget_all_variant_css']);
    }

    /**
     * Whether a meta key belongs to a builder's generated output.
     */
    public static function is_generated_meta(string $meta_key): bool
    {
        return in_array($meta_key, self::GENERATED_META_KEYS, true);
    }

    /**
     * Drop a post's generated builder output so it is rebuilt from the
     * content the post holds now.
     */
    public static function forget_generated_output(int $post_id): void
    {
        foreach (self::GENERATED_META_KEYS as $meta_key) {
            delete_post_meta($post_id, $meta_key);
        }
    }

    /**
     * Called once the swap is in place for this request.
     */
    public static function during_swap(int $original_id, int $variant_id): void
    {
        if (did_action('elementor/loaded')) {
            self::isolate_elementor($original_id, $variant_id);
        }

        if (class_exists('FLBuilderModel')) {
            // Beaver Builder writes one stylesheet per post ID. Printed
            // inline, the variant's styles never reach the file the control
            // is served.
            add_filter('fl_builder_render_assets_inline', '__return_true');
        }
    }

    /**
     * Called around a variant rendered into the control's page (cache-safe
     * delivery). Returns the callback that undoes it.
     *
     * @return callable(): void
     */
    public static function during_embedded_render(int $variant_id): callable
    {
        // Beaver Builder refuses to render a layout whose post a visitor
        // could not open directly. A variant is never public on its own —
        // it is a draft served through its original — so the embed came out
        // empty.
        $allow = static function ($can_view, $post_id) use ($variant_id) {
            return (int) $post_id === $variant_id ? true : $can_view;
        };

        add_filter('fl_render_content_by_id_can_view', $allow, 10, 2);

        return static function () use ($allow): void {
            remove_filter('fl_render_content_by_id_can_view', $allow, 10);
        };
    }

    /**
     * A value for one of the original's Elementor caches while a variant is
     * being served, or null when the key is not one of them.
     *
     * @return array<int, mixed>|false|null
     */
    public static function swapped_meta(int $variant_id, string $meta_key)
    {
        if (in_array($meta_key, self::ELEMENTOR_VOLATILE_KEYS, true)) {
            return false;
        }

        if ($meta_key === self::ELEMENTOR_CSS_KEY) {
            $stored = get_post_meta($variant_id, self::ELEMENTOR_VARIANT_CSS_KEY, true);

            // An empty answer reads as "not built yet", which makes
            // Elementor build it from the swapped content.
            return [is_array($stored) ? $stored : []];
        }

        return null;
    }

    /**
     * Elementor's stylesheet for a post is a file named after the post ID,
     * built once and reused. Served under the original's ID, a variant
     * would either be styled by the control's file or overwrite it. Here the
     * variant's stylesheet is built inline instead and kept on the variant.
     */
    private static function isolate_elementor(int $original_id, int $variant_id): void
    {
        $inline = static function () {
            return 'internal';
        };

        // Only while the original's own stylesheet is being resolved, so
        // nothing else Elementor builds in this request changes how it is
        // stored.
        add_action('elementor/css-file/before_enqueue', static function ($css_file) use ($original_id, $inline): void {
            if (self::is_post_css($css_file, $original_id)) {
                add_filter('pre_option_elementor_css_print_method', $inline);
            }
        });

        add_action('elementor/css-file/after_enqueue', static function ($css_file) use ($original_id, $inline): void {
            if (self::is_post_css($css_file, $original_id)) {
                remove_filter('pre_option_elementor_css_print_method', $inline);
            }
        });

        $write_guard = static function ($check, $object_id, $meta_key, $meta_value = null) use ($original_id, $variant_id) {
            if ((int) $object_id !== $original_id) {
                return $check;
            }

            if (in_array($meta_key, self::ELEMENTOR_VOLATILE_KEYS, true)) {
                return false;
            }

            if ($meta_key !== self::ELEMENTOR_CSS_KEY) {
                return $check;
            }

            // A stylesheet that went to the file would have replaced the
            // control's; keep only what was built inline.
            if (is_array($meta_value) && ($meta_value['status'] ?? '') !== 'file') {
                update_post_meta($variant_id, self::ELEMENTOR_VARIANT_CSS_KEY, wp_slash($meta_value));
            }

            return true;
        };

        add_filter('update_post_metadata', $write_guard, 10, 4);
        add_filter('add_post_metadata', $write_guard, 10, 4);
    }

    /**
     * @param  mixed  $css_file
     */
    private static function is_post_css($css_file, int $post_id): bool
    {
        return is_object($css_file)
            && is_a($css_file, '\Elementor\Core\Files\CSS\Post')
            && method_exists($css_file, 'get_post_id')
            && (int) $css_file->get_post_id() === $post_id;
    }

    /**
     * @param  mixed  $meta_id
     * @param  mixed  $post_id
     * @param  mixed  $meta_key
     */
    public static function forget_variant_css_on_edit($meta_id, $post_id, $meta_key): void
    {
        if ($meta_key === '_elementor_data') {
            delete_post_meta((int) $post_id, self::ELEMENTOR_VARIANT_CSS_KEY);
        }
    }

    public static function forget_all_variant_css(): void
    {
        delete_post_meta_by_key(self::ELEMENTOR_VARIANT_CSS_KEY);
    }
}
