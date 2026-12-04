=== Spliteezy - A/B Split Tests Made Easy ===
Contributors: linebloc, rodrigomantoan
Tags: a/b testing, split testing, conversion optimization, cro, experiments
Requires at least: 6.3
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.11.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Backend A/B testing for WordPress. Variant assignment happens server-side — no flicker, no JavaScript redirects, no duplicate URLs.

== Description ==

**Spliteezy picks the variant on the server before the page loads** — so visitors never see a flash of the wrong content, and every variant lives at the same URL.

Most A/B testing tools swap content using JavaScript after the page has already started rendering. That causes a brief "flash" of the original before the variant snaps in. Others create separate URLs for each variant, which introduces duplicate content risks and leaves behind 404s when a test ends.

Spliteezy works differently:

* **Server-side assignment** — the variant is chosen in PHP, before `wp_head`, so the correct version is served from the very first byte.
* **Same URL for every variant** — no duplicate pages, no SEO risk, no broken links when a test ends.
* **No flicker** — visitors always see exactly one version of the page.
* **Any page builder** — variants are real WordPress posts, editable with Gutenberg, Elementor, Beaver Builder, SiteOrigin, Divi, Bricks, or the Classic Editor.
* **Built for caching** — choose how tests and your page cache work together: exclude tested pages from cache, keep one cached copy per variant, or embed variants in a single cacheable page. Affected pages are purged automatically when tests change.
* **Lightweight tracker** — a small vanilla JS file (no framework, no jQuery) tracks page views, clicks, scroll depth, time on page, form submissions, and video plays. Events are proxied through WordPress admin-ajax so the API key never touches the browser, and it's stored encrypted in your WordPress database.

= Goal types =

* **Page reached** — fire a conversion when a visitor lands on a specific URL pattern.
* **Click** — track clicks on any CSS selector or specific URLs on the page.
* **Scroll depth** — fire at 25%, 50%, 75%, or 100% scroll milestones.
* **Time on page** — fire at 10s, 30s, or 60s milestones.
* **Element view** — fire when a specific element scrolls into the viewport (IntersectionObserver).
* **Form submission** — track any form (Contact Form 7, WPForms, Gravity Forms, native HTML).
* **Purchase** — count a WooCommerce order as the conversion. Recorded on your server when the order is placed, so it works with any payment gateway and needs no thank-you page.
* **Video play** — track first play of YouTube, Vimeo, or HTML5 video.
* **External event** — fire a conversion from GA4, GTM, Meta Pixel, or any custom JavaScript via `window.Spliteezy.trackEvent()`.

= Plans =

Spliteezy is a hosted service. A free plan is available with no credit card required. See [spliteezy.com/pricing](https://spliteezy.com/pricing) for current plan details.

= Source code =

The plugin admin dashboard (`assets/js/dashboard.js`) is compiled from a React/Vite source project. The full source is available at [https://github.com/linebloc/spliteezy-plugin](https://github.com/linebloc/spliteezy-plugin) under the same GPL-2.0-or-later license.

== Installation ==

1. In your WordPress admin, go to **Plugins → Add New**, search for "Spliteezy", and click **Install Now**, then **Activate**.
2. Go to **Spliteezy → Settings** and click **Connect to Spliteezy**.
3. Log in to your Spliteezy account (or create a free one) and click **Connect** on the authorization screen. You'll be sent back to WordPress with everything set up.

To create your first test, go to **Spliteezy → A/B Tests → New Test**, select the page or post you want to test, and duplicate it as a variant. Edit the variant with any page builder, then activate the test.

== Frequently Asked Questions ==

= Does this require a paid subscription? =

No. The free plan includes 1 website, 1 concurrent active test, and 500 tracked visitors per month — no credit card required. Sign up at [spliteezy.com](https://spliteezy.com).

= How does "Connect to Spliteezy" work? =

Clicking Connect sends you to spliteezy.com to log in and authorize this website. Once you approve, the plugin receives a short-lived one-time code and exchanges it directly (server-to-server) for your website's API key — everything is configured automatically and the key never passes through your browser. You can disconnect (or reconnect with a fresh key) at any time from Spliteezy → Settings.

= Will it slow down my website? =

Minimal impact. The test manifest is cached in a WordPress transient and refreshed every 5 minutes, so no external API call is made on the vast majority of page loads. The front-end tracker script is deferred and only loaded on pages with an active test.

= Does it work with my page builder? =

Yes. Variants are real WordPress posts, so they work with any builder that edits standard posts or pages: Gutenberg, Elementor, Divi, Bricks, Oxygen, or the Classic Editor. Spliteezy creates a hidden clone of your original post for each variant and serves it at the same URL.

= Is it compatible with caching plugins? =

Yes — and you can choose how, under **Spliteezy → Settings → Delivery Mode**:

* **Server-side (default)** — pages with a running test are automatically excluded from full-page caching (WP Rocket, W3 Total Cache, WP Super Cache, LiteSpeed Cache, WP Fastest Cache, SiteGround Optimizer, Cache Enabler, Breeze, WP-Optimize, and host caches like WP Engine and Kinsta). Every visitor gets their variant with zero flicker; every other page stays cached as usual. On NitroPack, Spliteezy registers tested URLs with NitroPack's exclusion list automatically.
* **Cache per variant** — tested pages stay cached. Full variant coverage like server-side, and it works with any page cache or host. Each variant is served from its own URL parameter (`eezy_v`), so its copy is cached wherever the cache stores URLs with query strings (WP Super Cache, SiteGround Optimizer, and most CDN and host caches; WP Rocket and WP-Optimize are set up to cache it automatically). W3 Total Cache, Breeze, Cache Enabler and WP Fastest Cache skip query-string URLs by default: the test still runs correctly there, but visitors assigned to a variant get an uncached page. To cache it, add `eezy_v` to **Cache Query Strings** in Breeze, or turn on **Cache URIs with query string variables** in W3 Total Cache (Disk: Basic or a memory cache; not Disk: Enhanced). Do not add `eezy_v` to W3 Total Cache's *Accepted query strings*, which treats every value as the same page. Cache Enabler has no per-value copies, so variant visitors stay uncached there.
* **Cache-safe** — the cached page embeds every variant and a tiny script assigns the visitor instantly in the browser, using the same deterministic algorithm as the server. In this mode only content inside the post content can vary.

Whichever mode you choose, Spliteezy purges affected pages from the cache automatically when a test starts, ends, or a variant is edited.

Two things Spliteezy cannot do for you:

* **Caches it has no way to reach.** A CDN or reverse proxy that stores your HTML and offers WordPress no purge hook (Cloudflare "Cache Everything" without the Cloudflare plugin, a custom Varnish) keeps serving its stored copy until it expires. Purge the tested page there when you start or end a test. Spliteezy checks the page about a minute after every test change and shows a warning on its admin pages if visitors are still getting the older copy. Cloudflare's default setup does not cache HTML and needs nothing.
* **Proxies that strip cookies.** Server-side mode recognises a returning visitor by the `spliteezy_vid` cookie. If your proxy removes cookies before the request reaches WordPress, use Cache per variant or Cache-safe instead; both assign in the browser and are unaffected.

= Will running tests affect my SEO? =

No. All variants are served at the same URL — Google only ever crawls one version of the page. When a test ends, variant posts are cleaned up automatically. No duplicate content, no 404s.

= Does this work on WordPress Multisite? =

Not yet. Multisite support is planned for a future release.

= Where is visitor data stored? =

All event and visitor data is stored on Spliteezy servers (spliteezy.com). See the Privacy Policy section for details on what data is collected.

= Can I self-host the Spliteezy API? =

The Spliteezy API is currently a hosted-only service. If you are interested in self-hosted options please contact us at [spliteezy.com](https://spliteezy.com).

== External Services ==

This plugin connects to the **Spliteezy** hosted service at https://spliteezy.com to provide its core functionality. By using this plugin you are agreeing to the Spliteezy Terms of Service and Privacy Policy.

**When the plugin contacts spliteezy.com:**

* When you click "Connect to Spliteezy" in the plugin settings: your browser is sent to spliteezy.com to authorize the connection, and the plugin then exchanges a short-lived one-time code server-to-server for the website API key. The key itself never travels through your browser. Your website's domain and Site Title are sent so the website can be registered under a friendly name in your account.
* On the first frontend page load after the transient expires (every ~5 minutes per website), to fetch the active test manifest.
* When a visitor triggers a tracked event (page view, click, scroll, etc.), to record analytics. Events are batched and sent through WordPress admin-ajax — the API key never reaches the browser.
* When you click "Test connection" in the plugin settings.
* When you create, update, pause, or delete a test from the WordPress admin.
* When the Spliteezy app pushes a cache-invalidation signal (e.g. after a test change).

**Data transmitted to spliteezy.com:**

* An anonymous visitor ID (a random token stored in a first-party cookie — not linked to any personal identity).
* The current page URL.
* Test and variant identifiers.
* Behavioral events: page view, goal page reached, click, scroll depth, time on page, element view, form submission, video play.
* For tests with a Purchase goal on a WooCommerce store: that an order was placed, its value, and its currency. No order number, product names, customer details, or payment information.

No IP addresses, names, email addresses, or other personally identifying information are transmitted from the plugin to the Spliteezy API.

* [Terms of Service](https://spliteezy.com/terms)
* [Privacy Policy](https://spliteezy.com/privacy)

When a test includes a **Video Play** goal, the plugin also loads third-party scripts conditionally:

* YouTube IFrame API — `https://www.youtube.com/iframe_api` — loaded only when a YouTube iframe is present on the page and a video-play goal is active.
* Vimeo Player SDK — `https://player.vimeo.com/api/player.js` — loaded only when a Vimeo iframe is present on the page and a video-play goal is active.

These scripts are subject to YouTube's ([Terms](https://www.youtube.com/t/terms) / [Privacy Policy](https://policies.google.com/privacy)) and Vimeo's ([Terms](https://vimeo.com/terms) / [Privacy Policy](https://vimeo.com/privacy)) respectively.

== Privacy Policy ==

= Cookies =

When a visitor arrives on a page with an active A/B test, Spliteezy sets a first-party cookie named `spliteezy_vid` containing a random anonymous visitor ID. This cookie:

* Uses `SameSite=Lax` and is set as `Secure` on HTTPS websites.
* Is readable by the plugin's own front-end script, so cache-friendly delivery modes keep assignments stable.
* Expires after 1 year.
* Contains no personally identifying information.

The cookie is used solely to assign the same visitor to the same variant on repeat visits (stable assignment).

A second first-party cookie named `spliteezy_exp` remembers which tests the visitor has seen and which version of each they were shown (test and variant identifiers only). It is what lets a later WooCommerce order be credited to the right version. It follows the same `SameSite`/`Secure` rules and expires after 30 days.

In the "Cache per variant" delivery mode, one additional first-party cookie per active test (named `eezy_v_` followed by the test ID, scoped to the tested page's path) remembers the visitor's assigned variant. It contains only a variant number, follows the same `SameSite`/`Secure` rules, and expires after 1 year.

= Data sent to spliteezy.com =

The following data is sent to the Spliteezy API (https://spliteezy.com):

* The anonymous `spliteezy_vid` visitor ID.
* The URL of the current page.
* The active test ID and the assigned variant ID.
* Behavioral events: page view, goal-page reached, click, scroll depth, time on page, element in viewport, form submission, video play.
* For tests with a Purchase goal: that a WooCommerce order was placed, its value, and its currency.

No IP addresses, names, email addresses, or other personally identifying information are included in these transmissions.

= Temporary storage on your site =

If the Spliteezy API cannot be reached, the events listed above are held in a table in your WordPress database and sent again once the connection is restored, so an outage does not silently lose a day of results. Rows are removed as soon as they are delivered, nothing is kept beyond thirty days, and uninstalling the plugin drops the table.

= Responsibility of website owners =

If your visitors are located in the EU or other regions governed by privacy regulations (GDPR, ePrivacy, CCPA, LGPD, etc.) you are responsible for disclosing this data collection in your website's Privacy Policy and, where applicable, obtaining visitor consent before Spliteezy runs.
Spliteezy does not show a consent banner of its own, but it respects the one you already have. If your consent plugin supports the WP Consent API (Complianz, CookieYes, Cookiebot and others do), Spliteezy waits for the visitor to accept the "statistics" category: until then they see the original page, no Spliteezy cookie is set, and nothing is tracked. Developers can change the category with the `spliteezy_consent_category` filter. If your consent tool does not support the WP Consent API, use it to conditionally load the plugin instead.

== Screenshots ==

1. The A/B Tests dashboard — running tests, visitor/conversion totals against your plan limit, and confidence at a glance.
2. A test's detail view — daily visitor/conversion trend, per-variant conversion rate, and chance-to-win, updating live as data comes in.
3. Settings — connection status and delivery mode (server-side, cache-per-variant, or cache-safe) so tests work with whatever caching setup the site already has.

== Changelog ==

= 0.11.0 =
A big one. Mostly about trusting the number on the screen.

**New**

* Your results now survive our bad days. If Spliteezy is unreachable, events wait on your own site and go out once we're back.
* Decide up front how a test ends: you call it, we call it once the result is confident, or it finishes on a date you pick. And if there's simply no difference to find, we'll say so rather than let it run on.
* "95% confident" now means what you always assumed it meant — the chance this variant is genuinely ahead. Same number in the plugin, the test list and your dashboard.
* A test the original wins is now a real result, not a shrug. Knowing a change would have cost you conversions is worth as much as finding one that gains.
* The test page shows how far along a test is, and why we're sitting on a winner when one is close.
* WooCommerce orders can be the goal. A purchase is recorded on your server when the order is placed, with its value, and credited to the version that visitor actually saw.
* Variable products can be price-tested: each variation gets its own price per variant, in the shop, the cart and the order.
* Your consent banner is respected. With a plugin that supports the WP Consent API, visitors who haven't accepted statistics see the original page and aren't tracked.
* "A/B test this page" now sits where you already are: the pages list, the admin bar and the editor sidebar.

**Nicer**

* Charts follow your website's timezone instead of UTC, so "yesterday" means yesterday.
* Charts also got hover tooltips, because squinting is not a feature.
* Quiet pages now get told to test bolder changes — at low traffic, small tweaks never show up clearly.
* The dashboard loads in shape: the layout arrives first, then the numbers land in it.
* Tests start and stop promptly on cached sites, and you get a warning if a page cache keeps serving an old copy of a tested page.
* Picking a product (or any other post type) for a test switches that post type on for you.
* If Spliteezy is slow or down, your pages no longer wait on it.

**Fixed**

* Variant pages were published while a test ran, giving each one a public URL that search engines could index. They now stay unpublished for life — your test is unaffected, and existing variants convert automatically when you update.
* The progress notice could sail past its target and keep counting, like a progress bar reaching 118%.
* A crash on sites still running PHP 7.4.
* Elementor variants could lose their content or wear the other version's colours, and applying a winner could leave the old design live.
* Beaver Builder and SiteOrigin variants could render as an empty page.
* Scroll goals never converted on pages short enough to fit on the screen.
* "Page reached" goals pointing at another page never converted.
* Visitors in a product variant could be shown stock levels from the day the test was created.
* Tests on sites using Breeze never ran once the page had been cached.

= 0.10.2 =
* Initial release.

== Upgrade Notice ==

= 0.11.0 =
Results now survive our outages, confidence finally means one thing everywhere, WooCommerce orders can be the goal, and page-builder variants render as designed. Worth the click.
