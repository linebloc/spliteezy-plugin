<?php

namespace Spliteezy\Core;

use Spliteezy\Api\Manifest;

defined('ABSPATH') || exit;

/**
 * Confirms that visitors are getting the current version of a tested page.
 *
 * Every tested page carries a small marker naming the test state it was
 * rendered with. After a test starts, changes or ends, the page is fetched
 * the way a visitor would get it and the marker is compared: a missing or
 * older one means a cache Spliteezy cannot clear is still serving the copy
 * from before the change, and the admin is told instead of the test
 * silently collecting nothing.
 */
class DeliveryCheck
{
    public const HOOK = 'spliteezy_delivery_check';

    private const META_NAME = 'spliteezy-test';

    private const STATE_OPTION = 'spliteezy_delivery_check';

    /** Seconds after a change before the first look, past short stale windows. */
    private const FIRST_DELAY = 60;

    private const RETRY_DELAY = HOUR_IN_SECONDS;

    /** Hourly looks before giving up, so a false alarm cannot nag forever. */
    private const MAX_ATTEMPTS = 48;

    public static function register(): void
    {
        add_action(self::HOOK, [self::class, 'run']);
    }

    /**
     * The marker value for a test: changes with anything that changes what
     * the page should serve.
     *
     * @param  array<string, mixed>  $test  Manifest test entry.
     */
    public static function fingerprint(array $test): string
    {
        $variants = [];

        foreach (is_array($test['variants'] ?? null) ? $test['variants'] : [] as $variant) {
            $variants[] = [$variant['id'] ?? null, $variant['post_id'] ?? null, $variant['weight'] ?? null];
        }

        return substr(md5((string) wp_json_encode([CacheCompat::mode(), $test['id'] ?? null, $variants])), 0, 12);
    }

    /**
     * Print the marker on a tested page. Identical for every visitor, so it
     * is safe inside a cached copy.
     *
     * @param  array<string, mixed>  $test  Manifest test entry.
     */
    public static function mark(array $test): void
    {
        $fingerprint = self::fingerprint($test);

        add_action('wp_head', static function () use ($fingerprint): void {
            echo '<meta name="'.esc_attr(self::META_NAME).'" content="'.esc_attr($fingerprint).'">'."\n";
        }, 1);
    }

    /**
     * Queue a check of the given pages shortly after a test change.
     *
     * @param  array<int, int>  $post_ids
     */
    public static function schedule(array $post_ids): void
    {
        $post_ids = array_values(array_unique(array_filter(array_map('intval', $post_ids))));

        if (empty($post_ids)) {
            return;
        }

        update_option(self::STATE_OPTION, ['pending' => $post_ids, 'stale' => [], 'attempts' => 0], false);

        wp_clear_scheduled_hook(self::HOOK);
        wp_schedule_single_event(time() + self::FIRST_DELAY, self::HOOK);
    }

    /**
     * Fetch each pending page and compare its marker with the current test
     * state. Pages that cannot be fetched are left unjudged.
     */
    public static function run(): void
    {
        $state = get_option(self::STATE_OPTION, []);
        $pending = array_map('intval', (array) ($state['pending'] ?? []));

        if (empty($pending) || ! Options::is_configured()) {
            return;
        }

        $stale = [];

        foreach ($pending as $post_id) {
            if (self::is_stale($post_id)) {
                $stale[] = $post_id;
            }
        }

        $attempts = (int) ($state['attempts'] ?? 0) + 1;

        if (empty($stale) || $attempts >= self::MAX_ATTEMPTS) {
            delete_option(self::STATE_OPTION);

            return;
        }

        update_option(self::STATE_OPTION, ['pending' => $stale, 'stale' => $stale, 'attempts' => $attempts], false);
        wp_schedule_single_event(time() + self::RETRY_DELAY, self::HOOK);
    }

    /**
     * Pages whose last check found an older copy being served.
     *
     * @return array<int, int>
     */
    public static function stale_post_ids(): array
    {
        $state = get_option(self::STATE_OPTION, []);

        return array_map('intval', (array) ($state['stale'] ?? []));
    }

    private static function is_stale(int $post_id): bool
    {
        $post = get_post($post_id);

        if (! ($post instanceof \WP_Post) || $post->post_status !== 'publish') {
            return false;
        }

        $url = get_permalink($post);

        if (! $url) {
            return false;
        }

        $response = wp_remote_get($url, [
            'timeout' => 10,
            'redirection' => 3,
            'headers' => ['Accept' => 'text/html'],
        ]);

        if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
            return false;
        }

        $body = (string) wp_remote_retrieve_body($response);

        // Not a full page (a firewall challenge, a bare maintenance screen):
        // nothing can be concluded from it.
        if (stripos($body, '</head>') === false) {
            return false;
        }

        $served = '';

        if (preg_match('/<meta\s+name=["\']?'.preg_quote(self::META_NAME, '/').'["\']?\s+content=["\']?([a-f0-9]{12})/i', $body, $match)) {
            $served = strtolower($match[1]);
        }

        $test = Manifest::find_test_for_post($post_id, $post->post_type);
        $expected = $test !== null ? self::fingerprint($test) : '';

        return $served !== $expected;
    }
}
