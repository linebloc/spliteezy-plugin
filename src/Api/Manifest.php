<?php

namespace Spliteezy\Api;

use Spliteezy\Core\CacheCompat;
use Spliteezy\Core\DeliveryCheck;
use Spliteezy\Core\Options;
use Spliteezy\Core\VaryRenderer;
use Spliteezy\PostTypes\VariantPostType;

defined('ABSPATH') || exit;

/**
 * Local cache layer for the test manifest.
 *
 * The manifest is fetched from the Laravel API and stored in a transient
 * so that every page load does not hit the remote API. The cache is invalidated
 * automatically by TTL or explicitly when a test changes.
 */
class Manifest
{
    private const TRANSIENT_KEY = 'spliteezy_manifest';

    private const STATE_OPTION = 'spliteezy_manifest_state';

    private const LAST_GOOD_OPTION = 'spliteezy_manifest_last_good';

    private const TTL_SECONDS = 300; // 5 minutes

    /**
     * Held while one request refreshes the manifest, and left in place after
     * a failed refresh so the next attempt waits instead of following straight
     * behind it.
     */
    private const REFRESH_LOCK = 'spliteezy_manifest_refreshing';

    private const REFRESH_LOCK_SECONDS = 30;

    /** How long a failed refresh is left alone before the API is tried again. */
    private const FAILURE_BACKOFF_SECONDS = 60;

    /**
     * The manifest resolved for this request. Three subsystems ask for it on
     * a tested page, and a transient is two option reads on a site without a
     * persistent object cache.
     *
     * @var array{0: array<string, mixed>|null}|null
     */
    private static ?array $resolved = null;

    /**
     * Returns null only when the API has never been reachable. A transient
     * API failure falls back to the last successful fetch instead of
     * reporting "no active tests".
     *
     * Only one request at a time pays for the refresh, and a failed refresh
     * is not retried for a minute. The fetch runs inside a visitor's page
     * load, so without that an unreachable API would add its full timeout to
     * every page view on the site for as long as the outage lasted.
     *
     * @return array<string, mixed>|null
     */
    public static function get(): ?array
    {
        if (self::$resolved !== null) {
            return self::$resolved[0];
        }

        $manifest = self::resolve();
        self::$resolved = [$manifest];

        return $manifest;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function resolve(): ?array
    {
        $cached = get_transient(self::TRANSIENT_KEY);

        if (is_array($cached)) {
            return $cached;
        }

        if (get_transient(self::REFRESH_LOCK)) {
            return self::last_good();
        }

        set_transient(self::REFRESH_LOCK, 1, self::REFRESH_LOCK_SECONDS);

        $manifest = (new Client)->get_manifest();

        if (is_array($manifest)) {
            set_transient(self::TRANSIENT_KEY, $manifest, self::TTL_SECONDS);
            update_option(self::LAST_GOOD_OPTION, $manifest, false);
            delete_transient(self::REFRESH_LOCK);
            self::demote_variant_posts();
            self::purge_page_cache_if_changed($manifest);

            return $manifest;
        }

        set_transient(self::REFRESH_LOCK, 1, self::FAILURE_BACKOFF_SECONDS);

        return self::last_good();
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function last_good(): ?array
    {
        $last_good = get_option(self::LAST_GOOD_OPTION, null);

        return is_array($last_good) ? $last_good : null;
    }

    /**
     * Ongoing self-heal, alongside the one-off repair in
     * `VariantPostType::maintain()`: a variant published by hand from wp-admin
     * would otherwise stay addressable, since nothing else demotes it.
     */
    private static function demote_variant_posts(): void
    {
        VariantPostType::demote_addressable_variants();
    }

    /**
     * Purge affected pages from any full-page cache when the set of active
     * tests changes, so cached HTML never keeps serving a stale test.
     *
     * @param  array<string, mixed>  $manifest
     */
    private static function purge_page_cache_if_changed(array $manifest): void
    {
        $targets = [];
        $fingerprint = [];

        foreach ($manifest['tests'] ?? [] as $test) {
            $target_post_id = (int) ($test['target_post_id'] ?? 0);

            if ($target_post_id > 0) {
                $targets[] = $target_post_id;
            }

            $fingerprint[] = [
                'id' => $test['id'] ?? null,
                'status' => $test['status'] ?? null,
                'target' => $target_post_id,
                'variants' => array_map(
                    static function ($variant) {
                        return [
                            'id' => $variant['id'] ?? null,
                            'post_id' => $variant['post_id'] ?? null,
                            'weight' => $variant['weight'] ?? null,
                        ];
                    },
                    is_array($test['variants'] ?? null) ? $test['variants'] : []
                ),
            ];
        }

        // The delivery mode is part of the signature so a mode switch
        // triggers the same resync as a test change.
        $signature = md5((string) wp_json_encode(['mode' => CacheCompat::mode(), 'tests' => $fingerprint]));
        $previous = get_option(self::STATE_OPTION, []);
        $previous = is_array($previous) ? $previous : [];

        if (($previous['signature'] ?? null) === $signature) {
            return;
        }

        // Purge targets from before AND after the change.
        $previous_targets = array_map('intval', (array) ($previous['targets'] ?? []));

        foreach (array_unique(array_merge($previous_targets, $targets)) as $post_id) {
            CacheCompat::purge_post($post_id);
        }

        // Server mode excludes tested pages from NitroPack's cache; client
        // and vary modes need them cached, so their exclusion set is empty.
        $excluded_targets = CacheCompat::mode() === CacheCompat::MODE_SERVER ? $targets : [];
        $previous_excluded = array_map('intval', (array) ($previous['excluded_targets'] ?? $previous['targets'] ?? []));
        CacheCompat::sync_nitropack_excluded_urls($previous_excluded, $excluded_targets);

        // Vary mode keeps one variation-cookie registration per active test.
        $vary_cookies = [];

        if (CacheCompat::mode() === CacheCompat::MODE_VARY) {
            foreach ($manifest['tests'] ?? [] as $test) {
                if (($test['status'] ?? null) !== 'active' || empty($test['id'])) {
                    continue;
                }

                $variant_count = count(is_array($test['variants'] ?? null) ? $test['variants'] : []);

                if ($variant_count < 2) {
                    continue;
                }

                $vary_cookies[VaryRenderer::cookie_name((string) $test['id'])] = implode(',', range(0, $variant_count - 1));
            }
        }

        $previous_vary = array_map('strval', (array) ($previous['vary_cookies'] ?? []));
        CacheCompat::sync_nitropack_vary_cookies($previous_vary, $vary_cookies);

        if (! empty($vary_cookies) || ! empty($previous_vary)) {
            CacheCompat::refresh_wp_rocket_config();
            CacheCompat::refresh_wp_optimize_config();
        }

        update_option(self::STATE_OPTION, [
            'signature' => $signature,
            'targets' => $targets,
            'excluded_targets' => $excluded_targets,
            'vary_cookies' => array_keys($vary_cookies),
        ], false);

        DeliveryCheck::schedule(array_merge($previous_targets, $targets));
    }

    /**
     * Also clears the refresh lock, so an explicit flush — a test created or
     * changed, the app's push — is honoured at once rather than waiting out a
     * backoff.
     */
    public static function flush(): void
    {
        delete_transient(self::TRANSIENT_KEY);
        delete_transient(self::REFRESH_LOCK);
        self::$resolved = null;
    }

    /**
     * Flush and refetch in the same request, so the page-cache purge that a
     * changed manifest triggers happens now. A bare flush() leaves the purge
     * to the next request that reads the manifest — and on a site whose
     * pages are all served from cache, that request may not come for hours,
     * which leaves a started test not running or an ended one still live.
     */
    public static function refresh(): void
    {
        self::flush();
        self::get();
    }

    /**
     * Scheduled refresh. Tests also change without the plugin being told —
     * the app ends them automatically, starts scheduled ones, and pauses a
     * site over its plan limit — and only a request that reaches PHP reads
     * the manifest. With every tested page cached (cache-per-variant and
     * cache-safe delivery) nothing may reach it, so the cron asks instead.
     */
    public static function refresh_from_cron(): void
    {
        if (Options::is_configured()) {
            self::get();
        }
    }

    /**
     * IDs of active tests from the freshest locally-available manifest data.
     * Option/transient reads only — never an API call — so it is safe to
     * consult on every request (e.g. from cache-plugin filters).
     *
     * @return array<string>
     */
    public static function active_test_ids(): array
    {
        $manifest = get_transient(self::TRANSIENT_KEY);

        if (! is_array($manifest)) {
            $manifest = get_option(self::LAST_GOOD_OPTION, null);
        }

        $ids = [];

        foreach (is_array($manifest) ? ($manifest['tests'] ?? []) : [] as $test) {
            if (($test['status'] ?? null) === 'active' && ! empty($test['id'])) {
                $ids[] = (string) $test['id'];
            }
        }

        return $ids;
    }

    /**
     * The active test targeting a post, from locally-held manifest data
     * only. For admin surfaces that render on every list row or page load
     * and must never wait on, or trigger, an API call.
     *
     * @return array<string, mixed>|null
     */
    public static function local_active_test_for_post(int $post_id): ?array
    {
        $manifest = get_transient(self::TRANSIENT_KEY);

        if (! is_array($manifest)) {
            $manifest = get_option(self::LAST_GOOD_OPTION, null);
        }

        foreach (is_array($manifest) ? ($manifest['tests'] ?? []) : [] as $test) {
            if (($test['status'] ?? null) === 'active' && (int) ($test['target_post_id'] ?? 0) === $post_id) {
                return $test;
            }
        }

        return null;
    }

    /**
     * Register the REST endpoint that allows the Spliteezy app to push
     * an instant cache invalidation whenever plan overrides change.
     *
     * Secured with a per-site HMAC token derived from the stored API key.
     */
    public static function register_flush_endpoint(): void
    {
        add_action('rest_api_init', function (): void {
            register_rest_route('spliteezy/v1', '/flush', [
                'methods' => 'POST',
                'callback' => [self::class, 'handle_flush_request'],
                'permission_callback' => '__return_true',
            ]);
        });
    }

    /**
     * @param  \WP_REST_Request<array<string, mixed>>  $request
     * @return \WP_REST_Response|\WP_Error
     */
    public static function handle_flush_request(\WP_REST_Request $request)
    {
        $api_key = Options::api_key();

        if (! $api_key) {
            return new \WP_Error('not_configured', 'Plugin not configured.', ['status' => 400]);
        }

        $token = (string) $request->get_header('X-Spliteezy-Token');
        $expected = hash_hmac('sha256', 'manifest_flush', $api_key);

        if (! hash_equals($expected, $token)) {
            return new \WP_Error('unauthorized', 'Invalid token.', ['status' => 403]);
        }

        self::flush();

        // Refetch immediately so the page-cache purge also happens right away.
        self::get();

        return rest_ensure_response(['flushed' => true]);
    }

    /**
     * Find the first active test matching the given post ID or URL.
     *
     * @return array<string, mixed>|null
     */
    public static function find_test_for_post(int $post_id, string $post_type): ?array
    {
        $manifest = self::get();
        $tests = is_array($manifest) ? ($manifest['tests'] ?? []) : [];

        foreach ($tests as $test) {
            if (! isset($test['status']) || $test['status'] !== 'active') {
                continue;
            }

            if (isset($test['target_post_id']) && (int) $test['target_post_id'] === $post_id) {
                return $test;
            }
        }

        return null;
    }
}
