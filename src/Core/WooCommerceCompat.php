<?php

namespace Spliteezy\Core;

use Spliteezy\Api\Manifest;
use Spliteezy\PostTypes\VariantPostType;

defined('ABSPATH') || exit;

/**
 * WooCommerce price integration for product tests. A visitor assigned to a
 * variant must see — and be charged — the variant's price everywhere:
 * product page, cart, checkout, and the resulting order. Price getters are
 * filtered on every front-end request from the visitor's sticky assignment,
 * so totals stay consistent after the visitor leaves the tested page.
 * Visitors without an assignment cookie always get control pricing.
 */
class WooCommerceCompat
{
    /**
     * What the store itself keeps up to date on a product. It belongs to the
     * original alone: a variant's copy is frozen at the moment it was cloned,
     * so serving or applying it would show a sold-out product as in stock and
     * wind the sales count back.
     */
    private const LIVE_STATE_META = [
        '_stock',
        '_stock_status',
        'total_sales',
        '_wc_average_rating',
        '_wc_review_count',
        '_wc_rating_count',
    ];

    public static function is_live_state_meta(string $meta_key): bool
    {
        return in_array($meta_key, self::LIVE_STATE_META, true);
    }

    /**
     * On a variant's variation: the original variation it was copied from.
     */
    private const SOURCE_VARIATION_KEY = '_spliteezy_source_variation_id';

    /** @var array<int, array{price: string, regular: string, sale: string}> */
    private array $overrides = [];

    public function register(): void
    {
        if (! class_exists('WooCommerce')) {
            return;
        }

        add_action('wp_loaded', [$this, 'setup_price_overrides']);
    }

    public function setup_price_overrides(): void
    {
        if (is_admin() && ! wp_doing_ajax()) {
            return;
        }

        if (! Options::is_configured()) {
            return;
        }

        $manifest = Manifest::get();

        foreach (is_array($manifest) ? ($manifest['tests'] ?? []) : [] as $test) {
            if (($test['status'] ?? '') !== 'active' || empty($test['id'])) {
                continue;
            }

            $target = (int) ($test['target_post_id'] ?? 0);

            if (! $target || get_post_type($target) !== 'product') {
                continue;
            }

            $variants = is_array($test['variants'] ?? null) ? $test['variants'] : [];
            $index = $this->index_from_url($target, count($variants))
                ?? $this->assigned_index((string) $test['id'], $variants);

            if (! $index) {
                continue;
            }

            $variant_pid = (int) ($variants[$index]['post_id'] ?? 0);

            // Prices follow the page: only the test the product page itself
            // runs, and only a variant it would actually serve. Otherwise a
            // visitor could read the control's page at a variant's price.
            if (! $variant_pid || ! $this->is_served($test, $target, $variant_pid)) {
                continue;
            }

            // A variable product is priced on its variations: each of the
            // variant's variations stands in for the one it was copied from.
            foreach (self::variation_map($variant_pid) as $source_id => $variation_id) {
                $prices = $this->prices_of($variation_id);

                if ($prices !== null) {
                    $this->overrides[$source_id] = $prices;
                }
            }

            $prices = $this->prices_of($variant_pid);

            if ($prices !== null) {
                $this->overrides[$target] = $prices;
            }
        }

        if (empty($this->overrides)) {
            return;
        }

        add_filter('woocommerce_product_variation_get_price', [$this, 'filter_price'], 20, 2);
        add_filter('woocommerce_product_variation_get_regular_price', [$this, 'filter_regular_price'], 20, 2);
        add_filter('woocommerce_product_variation_get_sale_price', [$this, 'filter_sale_price'], 20, 2);
        // The "from – to" range of a variable product is built from these,
        // and cached under a hash that has to tell the two arms apart.
        add_filter('woocommerce_variation_prices_price', [$this, 'filter_price'], 20, 2);
        add_filter('woocommerce_variation_prices_regular_price', [$this, 'filter_regular_price'], 20, 2);
        add_filter('woocommerce_variation_prices_sale_price', [$this, 'filter_sale_price'], 20, 2);
        add_filter('woocommerce_get_variation_prices_hash', [$this, 'filter_prices_hash']);

        add_filter('woocommerce_product_get_price', [$this, 'filter_price'], 20, 2);
        add_filter('woocommerce_product_get_regular_price', [$this, 'filter_regular_price'], 20, 2);
        add_filter('woocommerce_product_get_sale_price', [$this, 'filter_sale_price'], 20, 2);
    }

    /**
     * @param  mixed  $price
     * @param  \WC_Product  $product
     * @return mixed
     */
    public function filter_price($price, $product)
    {
        $override = $this->overrides[$product->get_id()] ?? null;

        return $override && $override['price'] !== '' ? $override['price'] : $price;
    }

    /**
     * @param  mixed  $price
     * @param  \WC_Product  $product
     * @return mixed
     */
    public function filter_regular_price($price, $product)
    {
        $override = $this->overrides[$product->get_id()] ?? null;

        return $override && $override['regular'] !== '' ? $override['regular'] : $price;
    }

    /**
     * The sale price is overridden even when empty — an empty value means
     * the variant deliberately runs without a sale.
     *
     * @param  mixed  $price
     * @param  \WC_Product  $product
     * @return mixed
     */
    public function filter_sale_price($price, $product)
    {
        $override = $this->overrides[$product->get_id()] ?? null;

        return $override !== null ? $override['sale'] : $price;
    }

    /**
     * @param  mixed  $hash
     * @return mixed
     */
    public function filter_prices_hash($hash)
    {
        if (is_array($hash)) {
            $hash[] = 'spliteezy:'.md5((string) wp_json_encode($this->overrides));
        }

        return $hash;
    }

    /**
     * @return array{price: string, regular: string, sale: string}|null
     */
    private function prices_of(int $post_id): ?array
    {
        $prices = [
            'price' => (string) get_post_meta($post_id, '_price', true),
            'regular' => (string) get_post_meta($post_id, '_regular_price', true),
            'sale' => (string) get_post_meta($post_id, '_sale_price', true),
        ];

        return $prices['price'] === '' && $prices['regular'] === '' ? null : $prices;
    }

    /**
     * The variations of a variant product, keyed by the original variation
     * each one was copied from.
     *
     * @return array<int, int>
     */
    public static function variation_map(int $variant_product_id): array
    {
        $variation_ids = get_posts([
            'post_type' => 'product_variation',
            'post_parent' => $variant_product_id,
            'post_status' => 'any',
            'numberposts' => -1,
            'fields' => 'ids',
            'suppress_filters' => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- variations of a hidden variant must be found regardless of catalog filters.
        ]);

        $map = [];

        foreach ($variation_ids as $variation_id) {
            $source_id = (int) get_post_meta($variation_id, self::SOURCE_VARIATION_KEY, true);

            if ($source_id) {
                $map[$source_id] = (int) $variation_id;
            }
        }

        return $map;
    }

    /**
     * Gives a cloned product what the post copy leaves out: its product
     * type, and for a variable product a copy of every variation.
     *
     * Without them the variant opened in the editor as a simple product
     * with no variations, so nothing about its prices could be tested, and
     * saving it there wrote simple-product prices over the copied ones.
     */
    public static function clone_product_structure(int $original_id, int $clone_id): void
    {
        if (! function_exists('wc_get_product') || ! taxonomy_exists('product_type')) {
            return;
        }

        $types = wp_get_object_terms($original_id, 'product_type', ['fields' => 'slugs']);

        if (is_array($types) && $types) {
            wp_set_object_terms($clone_id, $types, 'product_type', false);
        }

        $original = wc_get_product($original_id);

        if (! $original || ! $original->is_type('variable')) {
            return;
        }

        foreach ($original->get_children() as $variation_id) {
            $variation = wc_get_product($variation_id);

            if (! $variation) {
                continue;
            }

            $copy = clone $variation;
            $copy->set_id(0);
            $copy->set_parent_id($clone_id);
            // SKUs are unique across the store, and orders are always placed
            // against the original variation, which keeps its own.
            $copy->set_sku('');
            $copy->set_date_created(null);
            $copy->save();

            update_post_meta($copy->get_id(), self::SOURCE_VARIATION_KEY, $variation_id);
        }

        \WC_Product_Variable::sync($clone_id);
    }

    /**
     * Carries a winning variant's variation prices over to the original's
     * variations. Prices are the one thing about a variation its visitors
     * were shown, so they are the one thing applied.
     */
    public static function apply_variation_prices(int $variant_product_id, int $original_id): void
    {
        if (! function_exists('wc_get_product')) {
            return;
        }

        $map = self::variation_map($variant_product_id);

        if (! $map) {
            return;
        }

        foreach ($map as $source_id => $variation_id) {
            $source = wc_get_product($source_id);
            $variation = wc_get_product($variation_id);

            if (! $source || ! $variation || (int) $source->get_parent_id() !== $original_id) {
                continue;
            }

            $source->set_regular_price($variation->get_regular_price('edit'));
            $source->set_sale_price($variation->get_sale_price('edit'));
            $source->save();
        }

        \WC_Product_Variable::sync($original_id);
        wc_delete_product_transients($original_id);
    }

    /**
     * @param  array<string, mixed>  $test
     */
    private function is_served(array $test, int $target, int $variant_pid): bool
    {
        $page_test = Manifest::find_test_for_post($target, 'product');

        if ($page_test === null || ($page_test['id'] ?? null) !== $test['id']) {
            return false;
        }

        return in_array(get_post_status($variant_pid), VariantPostType::SERVEABLE_STATUSES, true);
    }

    /**
     * In cache-per-variant delivery the product's own URL says which variant
     * it renders (`?eezy_v=N`), and that copy is cached for everyone sent to
     * it. Its prices have to follow the URL too: priced from the cookie of
     * whoever happened to request it first, the cached variant copy could
     * carry the control's price.
     */
    private function index_from_url(int $target, int $variant_count): ?int
    {
        if (CacheCompat::mode() !== CacheCompat::MODE_VARY) {
            return null;
        }

        $index = VaryRenderer::bucket_from_param($variant_count);

        if ($index === null) {
            return null;
        }

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared as a path only, never stored or output.
        $request_path = (string) wp_parse_url(wp_unslash($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        $target_path = (string) wp_parse_url((string) get_permalink($target), PHP_URL_PATH);

        return untrailingslashit($request_path) === untrailingslashit($target_path) ? $index : null;
    }

    /**
     * The visitor's assigned variant index for a test, or null without a
     * usable assignment. The vary-mode cookie is authoritative; otherwise
     * the index derives from the visitor cookie, and a visitor who has
     * never been assigned keeps control pricing.
     */
    private function assigned_index(string $test_id, array $variants): ?int
    {
        if (count($variants) < 2) {
            return null;
        }

        $vary = VaryRenderer::bucket_from_cookie($test_id, count($variants));

        if ($vary !== null) {
            return $vary;
        }

        if (! isset($_COOKIE['spliteezy_vid'])) {
            return null;
        }

        $vid = sanitize_text_field(wp_unslash($_COOKIE['spliteezy_vid']));

        if (! preg_match('/^eezy_[a-f0-9]{32}$/', $vid)) {
            return null;
        }

        return Visitor::assign_variant($test_id, array_column($variants, 'weight'));
    }
}
