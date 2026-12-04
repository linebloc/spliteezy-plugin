<?php

namespace Spliteezy\Tracking;

use Spliteezy\Api\Client;
use Spliteezy\Api\Manifest;
use Spliteezy\Core\Consent;
use Spliteezy\Core\Options;

defined('ABSPATH') || exit;

/**
 * Injects the front-end tracker script and proxies its events to the
 * Spliteezy API — the API key never reaches the browser.
 */
class Tracker
{
    /**
     * Opt-out attributes recognized by JS optimizers: NitroPack (nitro-exclude),
     * WP Rocket delay-JS (nowprocket), Cloudflare Rocket Loader (data-cfasync),
     * LiteSpeed Cache defer/delay (data-no-defer, data-no-optimize).
     * Assignment/tracking scripts must never be delayed until user interaction —
     * a delayed tracker silently drops every visitor who doesn't interact.
     */
    public const OPTIMIZER_OPT_OUT_ATTRS = [
        'nitro-exclude' => true,
        'nowprocket' => true,
        'data-cfasync' => 'false',
        'data-no-defer' => '1',
        'data-no-optimize' => '1',
    ];

    /** Set after a failed send; while it lasts, events go straight to the buffer. */
    private const API_DOWN_TRANSIENT = 'spliteezy_api_down';

    private const API_DOWN_SECONDS = 60;

    /** The API accepts 50 events per call. */
    private const API_BATCH_SIZE = 50;

    /** The tracker flushes at 20; anything far beyond that is not a real page view. */
    private const MAX_EVENTS_PER_REQUEST = 200;

    public function register(): void
    {
        add_action('wp_enqueue_scripts', [$this, 'enqueue']);
        add_action('wp_head', [$this, 'print_goal_watcher'], 5);
        add_filter('script_loader_tag', [$this, 'exclude_from_js_optimizers'], 10, 2);
        add_filter('rocket_delay_js_exclusions', [$this, 'rocket_delay_js_exclusions']);
        add_action('wp_ajax_nopriv_spliteezy_event', [$this, 'handle_ajax_event']);
        add_action('wp_ajax_spliteezy_event', [$this, 'handle_ajax_event']);
    }

    public function enqueue(): void
    {
        if (! Options::is_configured()) {
            return;
        }

        // Context is set by Assignor only when a test is active on this page.
        $context = apply_filters('spliteezy_tracker_context', null);

        if ($context === null) {
            return;
        }

        wp_enqueue_script(
            'spliteezy-tracker',
            SPLITEEZY_URL.'assets/js/tracker.js',
            [],
            self::tracker_version(),
            ['strategy' => 'defer']
        );

        $config = [
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('spliteezy_event'),
            'context' => $context,
            'goals' => $this->get_goals($context['test_id']),
            'consent' => Consent::js_config(),
        ];

        // Printed manually instead of wp_localize_script so the tag carries
        // the optimizer opt-out attributes — a delayed config script would
        // strand the excluded tracker without its configuration.
        add_action('wp_head', static function () use ($config): void {
            wp_print_inline_script_tag(
                'window.SpliteezyConfig = '.wp_json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT).';',
                array_merge(['id' => 'spliteezy-config'], self::OPTIMIZER_OPT_OUT_ATTRS)
            );
        }, 4);
    }

    /**
     * "Page reached" goals usually point somewhere other than the tested
     * page — a thank-you page, a pricing page — and the tracker only loads
     * where a test is running, so those goals could never convert. This
     * prints a small watcher on every other front-end page while such a
     * goal is live: if the visitor was served the test (the exposure cookie
     * says which variant) and this URL matches, it reports the conversion.
     *
     * Inline and visitor-neutral on purpose: the full tracker is not loaded
     * site-wide for it, and the markup is identical for everyone, so it is
     * safe inside a cached page.
     */
    public function print_goal_watcher(): void
    {
        if (is_admin() || ! Options::is_configured()) {
            return;
        }

        $goals = $this->remote_page_goals();

        if (empty($goals)) {
            return;
        }

        $config = wp_json_encode([
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('spliteezy_event'),
            'goals' => $goals,
            'consent' => Consent::js_config(),
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        wp_print_inline_script_tag(
            str_replace(['__EEZY_CONSENT_FN__', '__EEZY_CFG__'], [Consent::js_function(), (string) $config], self::goal_watcher_js()),
            array_merge(['id' => 'spliteezy-goal-watcher'], self::OPTIMIZER_OPT_OUT_ATTRS)
        );
    }

    /**
     * Page-reached goals of every active test, as the watcher needs them.
     *
     * @return array<int, array{test_id: string, goal_id: string, url: string}>
     */
    private function remote_page_goals(): array
    {
        $manifest = Manifest::get();
        $goals = [];

        foreach (is_array($manifest) ? ($manifest['tests'] ?? []) : [] as $test) {
            if (($test['status'] ?? '') !== 'active' || empty($test['id'])) {
                continue;
            }

            foreach ($test['goals'] ?? [] as $goal) {
                if (($goal['type'] ?? '') !== 'page_reached' || empty($goal['id']) || empty($goal['url'])) {
                    continue;
                }

                $goals[] = [
                    'test_id' => (string) $test['id'],
                    'goal_id' => (string) $goal['id'],
                    'url' => (string) $goal['url'],
                ];
            }
        }

        return $goals;
    }

    /**
     * URL matching is the same rule tracker.js applies on the tested page:
     * the whole address, with * as a wildcard. A test whose own tracker is
     * running on this page is skipped — it reports its goals itself.
     */
    private static function goal_watcher_js(): string
    {
        return <<<'JS'
(function (cfg) {
  'use strict';

  __EEZY_CONSENT_FN__

  function getCookie(name) {
    var m = document.cookie.match(new RegExp('(?:^|; )' + name + '=([^;]*)'));
    return m ? decodeURIComponent(m[1]) : null;
  }

  try {
    if (!eezyConsent(cfg.consent)) return;

    var visitor = getCookie('spliteezy_vid');
    if (!visitor || !/^eezy_[a-f0-9]{32}$/.test(visitor)) return;

    var served = {};
    (getCookie('spliteezy_exp') || '').split('_').forEach(function (entry) {
      var pair = entry.split('.');
      if (pair.length === 2) served[pair[0]] = pair[1];
    });

    var live = window.SpliteezyConfig && window.SpliteezyConfig.context;
    var events = [];

    cfg.goals.forEach(function (goal) {
      var variant = served[goal.test_id];
      if (!variant || (live && live.test_id === goal.test_id)) return;

      var pattern = goal.url.replace(/[-[\]{}()*+?.,\\^$|#\s]/g, '\\$&').replace(/\\\*/g, '.*');
      if (!new RegExp('^' + pattern + '$').test(window.location.href)) return;

      events.push({
        type: 'goal_page',
        test_id: goal.test_id,
        variant_id: variant,
        visitor_id: visitor,
        // The goal's own pattern, not the address bar: a thank-you URL can
        // carry an order number and key that have no business leaving the site.
        url: goal.url,
        meta: { goal_id: goal.goal_id },
        occurred_at: Math.floor(Date.now() / 1000)
      });
    });

    if (!events.length) return;

    var body = new FormData();
    body.append('action', 'spliteezy_event');
    body.append('nonce', cfg.nonce);
    body.append('events', JSON.stringify(events));
    fetch(cfg.ajax_url, { method: 'POST', body: body, credentials: 'same-origin', keepalive: true });
  } catch (e) {}
})(__EEZY_CFG__);
JS;
    }

    /**
     * Cache-busting version for tracker.js. The plugin version only changes
     * at releases, so browsers and asset CDNs would keep serving a stale
     * tracker across mid-release updates — and a stale tracker can send
     * events in a shape the API no longer accepts.
     */
    private static function tracker_version(): string
    {
        $path = SPLITEEZY_DIR.'assets/js/tracker.js';
        $mtime = file_exists($path) ? (int) filemtime($path) : 0;

        return $mtime ? SPLITEEZY_VERSION.'.'.$mtime : SPLITEEZY_VERSION;
    }

    /**
     * Mark the tracker script tag so JS delayers leave it alone.
     */
    public function exclude_from_js_optimizers(string $tag, string $handle): string
    {
        if ($handle !== 'spliteezy-tracker') {
            return $tag;
        }

        return str_replace('<script ', '<script nitro-exclude nowprocket data-cfasync="false" data-no-defer="1" data-no-optimize="1" ', $tag);
    }

    /**
     * WP Rocket's Delay JS honors the nowprocket attribute only through its
     * remotely-updated exclusion list; registering the patterns on this
     * filter does not depend on that list. Patterns are regex fragments
     * matched anywhere in the script tag.
     *
     * @param  array<string>  $excluded
     * @return array<string>
     */
    public function rocket_delay_js_exclusions(array $excluded): array
    {
        $excluded[] = 'spliteezy';
        $excluded[] = 'SpliteezyConfig';
        $excluded[] = 'eezy-resolver';

        return $excluded;
    }

    /**
     * AJAX handler: receives events from the tracker JS, validates the nonce,
     * and forwards the batch to the Laravel API.
     */
    public function handle_ajax_event(): void
    {
        // Cached pages can outlive the nonce lifetime; the same-origin
        // fallback provides equivalent protection for this anonymous endpoint.
        if (! check_ajax_referer('spliteezy_event', 'nonce', false) && ! $this->is_same_origin_request()) {
            wp_send_json_error(['message' => 'Invalid request origin'], 403);

            return;
        }

        if ($this->is_bot_request()) {
            wp_send_json_success(); // Accept silently; never store bot events.

            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON string; individual event fields are sanitized in sanitize_event().
        $raw = isset($_POST['events']) ? wp_unslash($_POST['events']) : null;

        if (! is_string($raw)) {
            wp_send_json_error(['message' => 'Invalid payload'], 400);

            return;
        }

        $events = json_decode($raw, true);

        if (! is_array($events)) {
            wp_send_json_error(['message' => 'Invalid JSON'], 400);

            return;
        }

        // Sanitise each event — only allow expected fields through.
        $clean_events = array_map([$this, 'sanitize_event'], $events);
        $clean_events = array_filter($clean_events);

        if (empty($clean_events)) {
            wp_send_json_error(['message' => 'No valid events'], 400);

            return;
        }

        $clean_events = array_slice(array_values($clean_events), 0, self::MAX_EVENTS_PER_REQUEST);

        // The API was unreachable moments ago. Each attempt holds a PHP
        // worker for the length of the timeout, so on a busy site an outage
        // would otherwise tie up the workers the site needs to serve pages.
        if (get_transient(self::API_DOWN_TRANSIENT)) {
            EventBuffer::store($clean_events);
            wp_send_json_success(['buffered' => true]);

            return;
        }

        $client = new Client;

        // The API takes at most this many per call.
        foreach (array_chunk($clean_events, self::API_BATCH_SIZE) as $index => $batch) {
            if ($client->send_events($batch)) {
                continue;
            }

            // A refusal the API meant — a rejected key, a malformed batch —
            // is not queued, since retrying it forever would grow the queue
            // without ever succeeding. Answered with a 200 so the tracker
            // does not resend what will only be refused again.
            if (! $client->last_failure_was_retryable()) {
                wp_send_json_error(['message' => 'API error']);

                return;
            }

            // Kept rather than dropped: the visitor is already gone, and this
            // is the only copy of what they did. Reported as a success,
            // because it is one — the tracker resends anything it is told
            // failed, and a resent batch is given new ids here, so it would
            // be queued and counted a second time.
            set_transient(self::API_DOWN_TRANSIENT, 1, self::API_DOWN_SECONDS);
            EventBuffer::store(array_slice($clean_events, $index * self::API_BATCH_SIZE));
            wp_send_json_success(['buffered' => true]);

            return;
        }

        // The API is answering again, so anything held back can go now.
        if (EventBuffer::count() > 0) {
            EventBuffer::flush();
        }

        wp_send_json_success();
    }

    /**
     * True when the Origin (or Referer) header matches this site's host.
     */
    private function is_same_origin_request(): bool
    {
        $origin = get_http_origin();

        if (! $origin && isset($_SERVER['HTTP_REFERER'])) {
            $origin = esc_url_raw(wp_unslash($_SERVER['HTTP_REFERER']));
        }

        if (! $origin) {
            return false;
        }

        $origin_host = wp_parse_url($origin, PHP_URL_HOST);
        $site_host = wp_parse_url(home_url(), PHP_URL_HOST);

        return is_string($origin_host) && is_string($site_host)
            && strtolower($origin_host) === strtolower($site_host);
    }

    /**
     * Crawler check at the event proxy — in cache-safe delivery mode bots
     * receive the same HTML as everyone, so they must be filtered here
     * instead of at assignment time.
     */
    private function is_bot_request(): bool
    {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- User-Agent read for bot detection only; unslashed, sanitized and lowercased inline, matched against fixed substrings, never stored or output.
        $ua = isset($_SERVER['HTTP_USER_AGENT']) ? strtolower(sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT']))) : '';

        foreach (['bot', 'crawler', 'spider', 'slurp', 'googlebot', 'bingbot', 'facebookexternalhit', 'headlesschrome', 'prerender'] as $fragment) {
            if (strpos($ua, $fragment) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  mixed  $event
     * @return array<string, mixed>|null
     */
    private function sanitize_event($event): ?array
    {
        if (! is_array($event)) {
            return null;
        }

        $allowed_types = ['page_view', 'goal_page', 'click', 'scroll', 'time_on_page', 'element_view', 'video_play', 'external_event', 'form_submission'];

        $type = sanitize_key($event['type'] ?? '');

        if (! in_array($type, $allowed_types, true)) {
            return null;
        }

        $visitor_id = sanitize_text_field($event['visitor_id'] ?? '');

        if (! preg_match('/^eezy_[a-f0-9]{32}$/', $visitor_id)) {
            // Events can arrive without a visitor_id: vary-mode HTML carries
            // none, and a stale cached tracker won't fill it in. The events
            // request is same-origin, so recover the ID from the same
            // first-party cookie the tracker reads.
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- unslashed and sanitized inline; strictly pattern-validated below before use.
            $visitor_id = isset($_COOKIE['spliteezy_vid']) ? sanitize_text_field(wp_unslash($_COOKIE['spliteezy_vid'])) : '';

            if (! preg_match('/^eezy_[a-f0-9]{32}$/', $visitor_id)) {
                return null;
            }
        }

        // goal_id arrives inside meta; hoist it to the top level for the API.
        // Variant and goal IDs are UUIDs — sanitize as strings, never ints.
        $meta_raw = is_array($event['meta'] ?? null) ? $event['meta'] : [];
        $goal_id = isset($meta_raw['goal_id']) ? sanitize_text_field((string) $meta_raw['goal_id']) : null;
        unset($meta_raw['goal_id']);

        return [
            'type' => $type,
            'test_id' => sanitize_text_field($event['test_id'] ?? ''),
            'variant_id' => sanitize_text_field($event['variant_id'] ?? ''),
            'visitor_id' => $visitor_id,
            'url' => esc_url_raw($event['url'] ?? ''),
            'goal_id' => $goal_id ?: null,
            'meta' => array_map(
                static function ($val) {
                    // is_scalar(null) is false, so this must be checked first.
                    if ($val === null) {
                        return null;
                    }

                    return is_scalar($val) ? sanitize_text_field((string) $val) : wp_json_encode($val);
                },
                $meta_raw
            ),
            'occurred_at' => absint($event['occurred_at'] ?? time()),
            // Assigned here, not by the API, so a resent batch is recognised
            // as the same events rather than counted twice.
            'id' => self::uuid4(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function get_goals(string $test_id): array
    {
        $manifest = Manifest::get();
        $tests = $manifest['tests'] ?? [];

        foreach ($tests as $test) {
            if (isset($test['id']) && (string) $test['id'] === $test_id) {
                return $test['goals'] ?? [];
            }
        }

        return [];
    }

    /**
     * A v4 UUID without relying on any PHP extension.
     */
    private static function uuid4(): string
    {
        $bytes = function_exists('random_bytes') ? random_bytes(16) : '';

        if (strlen($bytes) !== 16) {
            $bytes = '';
            for ($i = 0; $i < 16; $i++) {
                $bytes .= chr(wp_rand(0, 255));
            }
        }

        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
