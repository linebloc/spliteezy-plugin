<?php

namespace Spliteezy\Core;

defined('ABSPATH') || exit;

/**
 * Visitor consent, read through the WP Consent API — the shared interface
 * consent plugins (Complianz, CookieYes, Cookiebot and others) report into.
 * Without that API on the site nothing here changes behavior: the site
 * owner has not installed a consent tool this plugin can ask.
 *
 * A visitor who has not consented is never assigned: they see the original
 * page, get no cookie, and send no events. Assignment starts on the first
 * page load after they accept.
 */
class Consent
{
    /**
     * Declares this plugin as consent-aware, which is what stops the WP
     * Consent API listing it as non-compliant under Site Health.
     */
    public static function register(): void
    {
        add_filter('wp_consent_api_registered_'.plugin_basename(SPLITEEZY_FILE), '__return_true');
    }

    /**
     * Whether a consent tool is reporting through the WP Consent API.
     */
    public static function is_managed(): bool
    {
        return function_exists('wp_has_consent');
    }

    /**
     * A/B testing measures how a page performs, which the WP Consent API
     * files under "statistics". Filterable for sites whose consent tool
     * groups it differently.
     */
    public static function category(): string
    {
        $category = apply_filters('spliteezy_consent_category', 'statistics');

        return is_string($category) && $category !== '' ? sanitize_key($category) : 'statistics';
    }

    /**
     * Server-side answer for the current request. Only meaningful on
     * responses that are not shared between visitors — cached delivery
     * modes ask again in the browser using js_config().
     */
    public static function allowed(): bool
    {
        $config = self::js_config();

        if ($config === null) {
            return true;
        }

        // The API being installed is not the same as a consent tool using
        // it. With no consent type declared and no choice recorded, nothing
        // is managing consent here — and wp_has_consent() answers false in
        // that state, which would quietly switch every test off.
        if ($config['type'] === '' && ! isset($_COOKIE[$config['prefix'].'_'.$config['category']])) {
            return true;
        }

        return (bool) wp_has_consent($config['category']);
    }

    /**
     * What the front-end scripts need to repeat the check without waiting
     * for the WP Consent API's own script, which optimizers may delay.
     * Null when no consent tool is present.
     *
     * @return array{category: string, prefix: string, type: string}|null
     */
    public static function js_config(): ?array
    {
        if (! self::is_managed()) {
            return null;
        }

        $prefix = apply_filters('wp_consent_cookie_prefix', 'wp_consent'); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- reads the WP Consent API's own documented filter so the cookie name matches what that API writes.
        $type = function_exists('wp_get_consent_type') ? wp_get_consent_type() : '';

        return [
            'category' => self::category(),
            'prefix' => is_string($prefix) && $prefix !== '' ? $prefix : 'wp_consent',
            'type' => is_string($type) ? $type : '',
        ];
    }

    /**
     * The browser-side check, shared by every inline script that assigns
     * or tracks. A recorded choice always wins; with none recorded, an
     * opt-out region is allowed, an opt-in region is refused, and a site
     * where no consent tool has declared a type is treated as unmanaged
     * (see allowed()). Reads the cookie itself rather than calling the
     * API's script, which optimizers may not have loaded yet. Defines
     * eezyConsent(config).
     */
    public static function js_function(): string
    {
        return <<<'JS'
function eezyConsent(c) {
  if (!c) return true;
  try {
    var m = document.cookie.match(new RegExp('(?:^|; )' + c.prefix + '_' + c.category + '=([^;]*)'));
    if (m) return decodeURIComponent(m[1]) === 'allow';
    var type = window.wp_consent_type || c.type || '';
    return !type || type.indexOf('optout') !== -1;
  } catch (e) {
    return false;
  }
}
JS;
    }
}
