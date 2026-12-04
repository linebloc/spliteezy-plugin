<?php

namespace Spliteezy\Tracking;

use Spliteezy\Api\Client;
use Spliteezy\Api\Manifest;
use Spliteezy\Core\Options;

defined('ABSPATH') || exit;

/**
 * Records WooCommerce orders as conversions for tests with a "purchase"
 * goal. The conversion is sent from PHP when the order is placed, so it
 * does not depend on a thank-you page loading, on the visitor's browser
 * running scripts, or on a payment gateway returning them to the site.
 *
 * Two moments matter and they are often different requests:
 *
 *  1. Checkout — the only point where the visitor's cookies are present.
 *     What they were served is copied onto the order.
 *  2. The order reaching a placed status — possibly minutes later, from a
 *     gateway webhook with no visitor attached. The conversion is sent
 *     then, from what the order remembered.
 */
class PurchaseTracker
{
    /** Order meta: the visitor and the variants they were served. */
    public const META_EXPOSURES = '_spliteezy_exposures';

    /** Order meta: set once the conversion has been handed off. */
    public const META_SENT = '_spliteezy_purchase_sent';

    /** Written by tracker.js — see eezyRememberExposure(). */
    private const EXPOSURE_COOKIE = 'spliteezy_exp';

    /**
     * Statuses that mean the customer completed checkout. "on-hold" is
     * included: an order awaiting a bank transfer is still a visitor who
     * chose to buy, which is what the test is measuring.
     */
    private const PLACED_STATUSES = ['processing', 'completed', 'on-hold'];

    public function register(): void
    {
        if (! class_exists('WooCommerce')) {
            return;
        }

        // Classic checkout and the Checkout block take different paths.
        add_action('woocommerce_checkout_order_created', [$this, 'remember_exposures']);
        add_action('woocommerce_store_api_checkout_order_processed', [$this, 'remember_exposures']);

        add_action('woocommerce_order_status_changed', [$this, 'on_status_changed'], 10, 4);
    }

    /**
     * Copy the visitor's exposures onto the order while their cookies are
     * still in reach.
     *
     * @param  \WC_Order|mixed  $order
     */
    public function remember_exposures($order): void
    {
        if (! is_object($order) || ! method_exists($order, 'update_meta_data') || ! Options::is_configured()) {
            return;
        }

        $visitor_id = $this->visitor_id_from_cookie();
        $exposures = $this->exposures_from_cookie();

        if ($visitor_id === null || empty($exposures)) {
            return;
        }

        $order->update_meta_data(self::META_EXPOSURES, [
            'visitor_id' => $visitor_id,
            'exposures' => $exposures,
        ]);
        $order->save();

        // Gateways that complete payment inside the checkout request have
        // already moved the status by the time some of these hooks run.
        $this->maybe_send($order);
    }

    /**
     * @param  int  $order_id
     * @param  string  $from
     * @param  string  $to
     * @param  \WC_Order|mixed  $order
     */
    public function on_status_changed($order_id, $from, $to, $order = null): void
    {
        if (! is_object($order) && function_exists('wc_get_order')) {
            $order = wc_get_order($order_id);
        }

        if (is_object($order)) {
            $this->maybe_send($order);
        }
    }

    /**
     * Send the order's conversions once it has been placed. Safe to call
     * repeatedly: the sent flag stops a second hand-off, and each event id
     * is derived from the order and goal, so even a duplicate that slipped
     * through would be recognised by the API rather than counted twice.
     *
     * @param  \WC_Order  $order
     */
    private function maybe_send($order): void
    {
        if (! method_exists($order, 'get_status') || ! in_array($order->get_status(), self::PLACED_STATUSES, true)) {
            return;
        }

        if ($order->get_meta(self::META_SENT)) {
            return;
        }

        $stored = $order->get_meta(self::META_EXPOSURES);

        if (! is_array($stored) || empty($stored['visitor_id']) || empty($stored['exposures']) || ! is_array($stored['exposures'])) {
            return;
        }

        $events = $this->build_events($order, (string) $stored['visitor_id'], $stored['exposures']);

        // Flag before sending: a slow API must not let a second status
        // change in the same moment send the order again.
        $order->update_meta_data(self::META_SENT, time());
        $order->save();

        if (empty($events)) {
            return;
        }

        $client = new Client;

        if (! $client->send_events($events) && $client->last_failure_was_retryable()) {
            EventBuffer::store($events);
        }
    }

    /**
     * One conversion per purchase goal of each test the visitor was served
     * and that is still running.
     *
     * @param  \WC_Order  $order
     * @param  array<int, array{test_id: string, variant_id: string}>  $exposures
     * @return array<int, array<string, mixed>>
     */
    private function build_events($order, string $visitor_id, array $exposures): array
    {
        $manifest = Manifest::get();
        $tests = [];

        foreach (is_array($manifest) ? ($manifest['tests'] ?? []) : [] as $test) {
            if (($test['status'] ?? '') === 'active' && ! empty($test['id'])) {
                $tests[(string) $test['id']] = $test;
            }
        }

        $events = [];
        $occurred_at = time();

        foreach ($exposures as $exposure) {
            $test = $tests[(string) ($exposure['test_id'] ?? '')] ?? null;

            if ($test === null) {
                continue;
            }

            $variant_id = (string) ($exposure['variant_id'] ?? '');

            if (! in_array($variant_id, array_map('strval', array_column($test['variants'] ?? [], 'id')), true)) {
                continue;
            }

            $value = $this->order_value_for_test($order, $test);

            if ($value === null) {
                continue;
            }

            foreach ($test['goals'] ?? [] as $goal) {
                if (($goal['type'] ?? '') !== 'purchase' || empty($goal['id'])) {
                    continue;
                }

                $events[] = [
                    'type' => 'goal_page',
                    'test_id' => (string) $test['id'],
                    'variant_id' => $variant_id,
                    'visitor_id' => $visitor_id,
                    'url' => (string) ($test['target_url'] ?? home_url('/')),
                    'goal_id' => (string) $goal['id'],
                    'meta' => [
                        'source' => 'woocommerce',
                        'value' => $value,
                        'currency' => (string) $order->get_currency(),
                    ],
                    'occurred_at' => $occurred_at,
                    'id' => self::event_id((string) $order->get_order_key(), (string) $goal['id']),
                ];
            }
        }

        return $events;
    }

    /**
     * What the order is worth to this test, or null when the order does not
     * count for it at all. A test on a product only counts orders containing
     * that product, valued at that product's lines — otherwise a price test
     * would be credited with every unrelated sale the visitor made. A test
     * on any other page counts the whole order.
     *
     * @param  \WC_Order  $order
     * @param  array<string, mixed>  $test
     */
    private function order_value_for_test($order, array $test): ?string
    {
        $target = (int) ($test['target_post_id'] ?? 0);

        if (! $target || get_post_type($target) !== 'product') {
            return self::format_amount((float) $order->get_total());
        }

        $total = 0.0;
        $found = false;

        foreach ($order->get_items() as $item) {
            if (is_object($item) && method_exists($item, 'get_product_id') && (int) $item->get_product_id() === $target) {
                $found = true;
                $total += (float) $item->get_total();
            }
        }

        return $found ? self::format_amount($total) : null;
    }

    private static function format_amount(float $amount): string
    {
        return number_format($amount, 2, '.', '');
    }

    private function visitor_id_from_cookie(): ?string
    {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- unslashed and sanitized inline; strictly pattern-validated before use.
        $visitor_id = isset($_COOKIE['spliteezy_vid']) ? sanitize_text_field(wp_unslash($_COOKIE['spliteezy_vid'])) : '';

        return preg_match('/^eezy_[a-f0-9]{32}$/', $visitor_id) ? $visitor_id : null;
    }

    /**
     * @return array<int, array{test_id: string, variant_id: string}>
     */
    private function exposures_from_cookie(): array
    {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- unslashed and sanitized inline; every entry is pattern-validated below.
        $raw = isset($_COOKIE[self::EXPOSURE_COOKIE]) ? sanitize_text_field(wp_unslash($_COOKIE[self::EXPOSURE_COOKIE])) : '';

        return self::parse_exposures($raw);
    }

    /**
     * Parse the exposure cookie: "testId.variantId" entries joined by "_".
     * Anything that is not a pair of UUIDs is dropped — the cookie is
     * visitor-controlled input.
     *
     * @return array<int, array{test_id: string, variant_id: string}>
     */
    public static function parse_exposures(string $raw): array
    {
        $uuid = '[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}';
        $exposures = [];

        foreach (array_slice(explode('_', strtolower($raw)), -8) as $entry) {
            if (preg_match('/^('.$uuid.')\.('.$uuid.')$/', $entry, $m)) {
                $exposures[$m[1]] = ['test_id' => $m[1], 'variant_id' => $m[2]];
            }
        }

        return array_values($exposures);
    }

    /**
     * A stable UUID for one order's conversion on one goal, so a resend is
     * recognised as the same event.
     */
    public static function event_id(string $order_key, string $goal_id): string
    {
        $hex = md5('spliteezy-purchase|'.$order_key.'|'.$goal_id);
        $hex[12] = '4';
        $hex[16] = dechex((hexdec($hex[16]) & 0x3) | 0x8);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split($hex, 4));
    }
}
