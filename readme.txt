=== WP Optimizer – PageSpeed, Cache, Minify & Core Web Vitals ===
Contributors: sh1zen
Tags: cache, core web vitals, pagespeed, performance, image optimization
Donate link: https://www.paypal.com/donate/?hosted_button_id=8G8VR4APG9JRU
Requires at least: 5.0.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 3.0.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Free page speed plugin: page cache, WebP, minification, database cleanup, cron, lazy load, LCP preload and WebP/AVIF and built-in performance diagnostics.

== Description ==

**Speed up WordPress and see what made the difference.** WP Optimizer is a free WordPress cache and performance plugin with built-in tools to measure the changes on your own site. Serve cached pages, minify HTML, CSS and JavaScript, optimize images to WebP or AVIF, and clean up your database from the WordPress dashboard.

Start with the problem you want to solve. A slow homepage might benefit from page caching and a lighter header image. A busy shop might need a closer look at slow database queries. WP Optimizer lets you enable each module as you need it. The core performance tools run on your own server and are included in the free plugin. If your host or another plugin already handles caching, you can use WP Optimizer for diagnostics, image optimization or database maintenance.

= Measure page speed and find bottlenecks =

**Page Test** compares two requests to the same URL. The baseline bypasses WP Optimizer, and the second measurement uses your current configuration after a warm-up. The report shows time to first byte (TTFB), total response time, response size and peak memory. Warm-up diagnostics can also surface slow or repeated database queries and expensive WordPress hooks. Try it on your homepage, a product page or a template you use across the site.

**Performance Monitor** helps you investigate slow requests as they happen. See how much time is spent in WordPress core, your theme, plugins and SQL queries. Review slow callbacks, high memory usage and cache hits and misses. Configurable sampling and slow-request thresholds help you focus on the traffic you want to investigate. Use Page Test to check the effect of a change on a specific page and Performance Monitor to look for recurring bottlenecks across requests.

= Serve pages faster with WordPress caching =

* **Static page cache.** Serve saved HTML for eligible visits so WordPress can skip rebuilding the page. Choose how long entries last and set URL, query string and cookie rules for content that needs to stay dynamic. When content changes, automatic purging clears affected cached pages. Cache statistics help you see how often visitors receive a cached response and how much disk space it uses.
* **Browser caching and compression.** Let returning visitors reuse resources such as fonts, stylesheets and images. Configure GZIP or Brotli for supported servers to reduce the amount of data transferred for compatible responses.
* **Object and query caching.** Use Redis or Memcached to keep WordPress objects available across requests when your server has the required service and PHP extension. Separately, WP_Query and database query caching can reuse selected results that WordPress would otherwise fetch again. The page cache works independently of these options.

= Reduce CSS and JavaScript overhead =

* **HTML, CSS and JavaScript minification.** Reduce the size of rendered HTML and eligible local assets. Generated files are cached on disk and reused. You can also combine compatible stylesheets or scripts when that suits your site.
* **Used CSS.** Generate a smaller stylesheet in the background based on the styles a page uses. WP Optimizer keeps the original stylesheets while the new one is being built or if generation fails.
* **Defer and delay JavaScript.** On WordPress 6.3 and newer, defer eligible scripts with WordPress dependency checks. You can also choose background scripts that can wait until the browser is idle or a visitor has interacted with the page. The delay rules respect dependencies and protect known scripts used for menus, forms and checkout.
* **Font loading.** Apply font display swap so visitors can read the page while web fonts load. Optionally defer font stylesheets to reduce work during the initial load.

= Optimize images and improve Core Web Vitals =

**Compress and resize images locally.** Process Media Library images and their generated thumbnails with Imagick or GD. Choose WebP or AVIF conversion where your server supports the format. Successful conversions replace the selected files. You can optimize new uploads automatically and process an existing library in background batches.

**Load important images earlier.** WP Optimizer can learn which image is the Largest Contentful Paint (LCP) element on mobile and desktop, then preload the matching image on later visits. This is useful when the main banner or featured image is discovered late. Lazy loading defers offscreen images and iframes, and adding missing image dimensions helps browsers reserve space before images arrive.

If a **Google PageSpeed Insights** report flags a slow LCP, look at page caching, image size and LCP preloading. For layout shifts (CLS), check whether images have dimensions. If the page feels slow to respond to clicks or taps (INP), review which scripts run early. Use Page Test for server response and page size, then check Core Web Vitals in PageSpeed Insights to evaluate the experience in the browser.

= Clean up your database and media library =

* **Database cleanup.** Review and remove revisions, auto-drafts, spam, expired transients and orphaned metadata. You can also optimize selected tables and create or restore SQL backups.
* **Autoload health.** Find large options that WordPress loads automatically and see how much space they take up. Review what each option does before changing its autoload setting. Make a database backup before deleting options or changing data you may need to restore.
* **Media Cleaner.** Scan the Media Library or a selected uploads directory for potentially unused files. Review or ignore results before deleting anything, especially when themes or plugins refer to images outside the post editor.
* **Media metadata.** The optional database media optimization uses resumable WordPress Cron batches to move attachment metadata to dedicated storage and return it to WordPress's standard storage.

= Fit WP Optimizer into your existing setup =

**WooCommerce.** Cart, checkout and account pages are automatically excluded from page caching and incompatible HTML changes. Built-in rules also cover WooCommerce session cookies and relevant cart actions. For sites built with **Elementor, Beaver Builder, Divi, Gutenberg, Bricks, Oxygen or Breakdance**, supported editor and preview requests bypass incompatible transformations.

**Hosting and Cloudflare.** Apache and LiteSpeed Enterprise can use managed `.htaccess` rules. On Nginx, include the generated configuration in your site configuration and reload Nginx. OpenLiteSpeed uses compatible rewrites, with compression and response headers configured in WebAdmin where needed. The optional Cloudflare integration uses your API token and Zone ID to purge the edge cache alongside a local cache clear.

**WordPress Multisite.** Activate WP Optimizer across the network and configure individual sites for their own themes, content and traffic. Network administrators manage the shared object and database cache drop-ins.

= Maintain your site and restore settings when needed =

Use **Cron Manager** to inspect, run and reschedule WordPress tasks or automate recurring media and database maintenance. You can also adjust the admin Heartbeat interval to manage how often the dashboard sends background requests. Optional modules let you reduce WordPress output such as emoji scripts or embeds, log selected site activity, configure SMTP and inspect outgoing mail, manage WordPress updates and look up server information.

Use the **Settings** module to review and restore saved configurations. If WP Optimizer or a cache component it manages causes a fatal error, its recovery tools can help you restore a previous configuration or reset the plugin's settings. These tools are useful when an optimization behaves differently on a particular theme, host or plugin setup.

= Get started with one page =

Install **WP Optimizer**, open it in the WordPress dashboard and pick a page visitors use often. Start with page caching, browser caching or image optimization according to what that page needs. Enable one change at a time, check the page and any important forms or checkout steps, then run **Page Test** to see how the response changed. If a page is still slow, open **Performance Monitor** to see where WordPress spends its time.

== Screenshots ==

1. WP Optimizer dashboard – enable only the performance, maintenance and diagnostic modules your WordPress site needs.
2. Page Test – compare baseline and optimized requests using response time, TTFB, memory usage and response size.
3. Performance Monitor – find slow plugins, database queries, callbacks, cache misses and high-memory requests.
4. Static Page Cache – configure cache rules, exclusions, lifetimes, automatic purging and cache statistics.
5. HTML, CSS and JavaScript optimization – configure minification and generated asset caching.
6. Image Optimization and WebP – compress Media Library images locally, convert to WebP and process background jobs.
7. Database and Autoload Health – clean WordPress data, inspect large autoloaded options and manage database maintenance.
8. Cron Manager – inspect, run, edit and manage WordPress scheduled events.
9. WP Info and server configuration – inspect WordPress, PHP, database and web-server information.
10. Configuration Backups and Recovery – restore previous settings or recover from an incompatible optimization configuration.

== Installation ==

1. Open **Plugins → Add New** in your WordPress dashboard.
2. Search for **WP Optimizer**.
3. Click **Install Now**.
4. Activate WP Optimizer.
5. Review the welcome screen.
6. Open **WP Optimizer** from the WordPress admin menu.
7. Enable only the modules you need.
8. Start with lower-risk optimizations such as browser caching, compression and image optimization before enabling more aggressive cache or minification settings.

For manual installation, upload the WP Optimizer folder to `/wp-content/plugins/` and activate the plugin from **Plugins → Installed Plugins**.

For WordPress Multisite, install WP Optimizer from Network Admin and network activate it when you want the plugin available across the network.

== Frequently Asked Questions ==

= How are translations managed? =

Translations are managed at https://translate.wordpress.org/projects/wp-plugins/wp-optimizer/. WordPress automatically loads installed language packs for the active locale from its global language directory. Available translation updates can be installed through Dashboard > Updates.

= Is WP Optimizer free? =

Yes. WP Optimizer is free and the performance features described in this readme are not locked behind a premium subscription.

= What does WP Optimizer do? =

WP Optimizer is a modular WordPress performance plugin that combines page caching, minification, image optimization, WebP conversion, browser caching, compression, database optimization, Core Web Vitals tools and performance diagnostics.

It also includes optional maintenance, cron, security, mail and WordPress administration tools.

= Can WP Optimizer improve PageSpeed and Core Web Vitals? =

WP Optimizer can improve many technical factors measured by performance tools and Core Web Vitals, including caching, page weight, image delivery, compression, browser caching, layout stability and LCP resource priority.

A specific score cannot be guaranteed because performance also depends on your hosting, theme, plugins, content and third-party scripts.

Use Page Test and external performance tools to measure the result on your own website.

= Is WP Optimizer a cache plugin? =

Yes, but caching is only one part of WP Optimizer.

It includes static page cache, optional Redis/Memcached object cache, WP_Query cache and database query cache, together with minification, image optimization, database maintenance and performance diagnostics.

= How does the page cache work? =

WP Optimizer stores eligible rendered HTML pages on disk.

Depending on the server configuration, cached responses can be delivered using server-specific rules before a normal WordPress request finishes loading.

Cache lifetime, URL rules, exclusions, query strings, cookies, user agents and automatic purging can be configured independently.

= Do I need Redis or Memcached? =

No.

Redis or Memcached is only required if you choose to use the corresponding object-cache integration.

Static page cache, browser caching, compression, minification, WebP, image optimization, Page Test and the other core modules work without Redis or Memcached.

= Does WP Optimizer minify CSS and JavaScript? =

Yes.

WP Optimizer can minify HTML, CSS and JavaScript, including local CSS and JavaScript files. CSS and JavaScript combination is also optional.

Enable each optimization separately and verify important pages after changing asset optimization settings.

= Does WP Optimizer optimize images and create WebP files? =

Yes.

WP Optimizer can compress WordPress Media Library images and generated thumbnails locally using Imagick or GD and convert supported files to WebP.

Background processing can also be used for new uploads and larger media libraries.

= Does image optimization require an external API? =

No.

The built-in image optimization and WebP conversion run locally on your server using supported PHP image-processing libraries.

= What is Page Test? =

Page Test is a diagnostic tool that compares a request with WP Optimizer bypassed against the current active and warmed configuration.

It reports response time, TTFB, peak memory and response size and can provide diagnostic information about slow queries, repeated queries and expensive callbacks.

= What is Performance Monitor? =

Performance Monitor records configurable samples of WordPress requests and helps identify expensive plugins, theme code, database queries, callbacks and cache behavior.

It can measure load time, SQL time, query count and memory usage attributed to WordPress core, the active theme and installed plugins.

= Is WP Optimizer compatible with WooCommerce? =

Yes.

WooCommerce cart, checkout and account routes are automatically excluded from incompatible page caching and runtime HTML optimization.

Session cookies and relevant cart/API requests are also protected by built-in exclusions.

Always test your own checkout and account flows after changing performance settings.

= Is WP Optimizer compatible with Elementor and other page builders? =

WP Optimizer contains automatic safeguards for editing and preview requests from Elementor, Beaver Builder, Divi, Gutenberg, Bricks, Oxygen and Breakdance.

Page-builder editing requests bypass incompatible caching and transformations where required.

= Does WP Optimizer work with Apache, Nginx and LiteSpeed? =

Yes.

WP Optimizer supports Apache, Nginx, LiteSpeed Enterprise and OpenLiteSpeed.

Apache and LiteSpeed Enterprise can use managed `.htaccess` rules.

Nginx requires the generated configuration to be included in the website server block.

OpenLiteSpeed requires the corresponding rewrite and WebAdmin configuration where applicable.

= Can I use WP Optimizer with Cloudflare? =

Yes.

The optional Cloudflare integration can purge Cloudflare cache when WP Optimizer clears its local page cache.

A Cloudflare API token and Zone ID are required only when you use this integration.

= Can I use WP Optimizer with another cache or performance plugin? =

Yes, but do not enable the same optimization layer in multiple plugins.

For example, choose one plugin to manage page caching and one plugin to manage asset minification.

Duplicating page cache, object cache, database cache, minification or server-rule management can create conflicts or make performance worse.

= What should I enable first on a live website? =

Start with lower-risk optimizations such as browser caching, compression and image optimization.

Create a database backup before database cleanup.

Then enable page caching and HTML/CSS/JavaScript optimization one feature at a time, clear generated caches and test your site after each change.

= Can cache or minification break a website? =

Performance optimization changes how pages or assets are delivered, so incompatible theme or plugin behavior is possible.

WP Optimizer includes compatibility safeguards and configuration backups, but you should still enable aggressive options progressively and test important pages after each change.

If something goes wrong, disable the last option, clear the cache or restore an earlier WP Optimizer configuration.

= Are configuration backups automatic? =

WP Optimizer creates configuration snapshots before its main settings are changed.

Rapid consecutive saves can reuse a recent backup instead of producing unnecessary duplicates.

The newest configuration backups can be reviewed, restored or removed from the Settings module.

= What happens if an optimization causes a fatal error? =

If WP Optimizer itself or a WP Optimizer-managed cache drop-in causes a fatal error, the recovery service can try stored configurations or perform a controlled plugin reset.

The reset can remove plugin-managed cache files, generated rules, drop-ins, scheduled optimization tasks and generated optimization storage without resetting unrelated themes or plugins.

= Does WP Optimizer clean the WordPress database? =

Yes.

The Database module can remove unnecessary WordPress data, optimize selected tables, inspect autoloaded options and create or restore database backups.

= Does WP Optimizer support WordPress Multisite? =

Yes.

WP Optimizer supports Multisite and can be network activated.

Individual sites may still need different performance configurations depending on their theme, plugins and traffic.

= Is WP Optimizer privacy-friendly? =

Core optimization tasks such as page caching, image optimization, WebP conversion, minification and diagnostics can run on your own server.

Optional integrations or reporting functionality can communicate externally only when those features are configured or enabled.

WP Optimizer emails your reason to the developer only if you choose to send deactivation feedback. The report includes the installed versions and the number of days since activation, when available, by default. Open the information icon, clear any details you want to omit, then select Apply.

= How do I exclude a page from cache? =

Open the Static Page Cache configuration and create an exclusion rule for the required URL or path.

Sensitive WooCommerce routes such as cart, checkout and account pages are excluded automatically.

= What happens to the cache when I update a post or product? =

When automatic purge is enabled, WordPress content-change hooks invalidate related page and query cache entries when relevant posts, products, terms or comments change.

If Cloudflare integration is enabled, the configured edge cache can also be purged.

= Can I export or restore WP Optimizer settings? =

Yes.

The Settings module supports configuration import, export, restore and reset operations.

Individual modules can also be reset independently.

= Is there an API for developers to clear WP Optimizer cache? =

Yes.

Integration code can check for and call:

`wpopt_flush_cache('integration-name')`

Bulk processes can also use:

`wpopt_suspend_cache_auto_purge()`

and:

`wpopt_resume_cache_auto_purge()`

See `EXTERNAL-API.md` for supported integration functions and examples.

= How do I completely uninstall WP Optimizer? =

For the cleanest removal, reset active modules first so WP Optimizer can remove managed cache drop-ins, generated storage and local server rules.

Then deactivate and delete WP Optimizer from the WordPress Plugins screen.

The uninstall routine removes plugin options, scheduled media hooks and plugin database tables. In Multisite installations this cleanup applies across the network where appropriate.

== Upgrade Notice ==

= 3.0.3 =

Recommended update with compatibility improvements, Multisite enhancements, performance refinements and bug fixes.

== Changelog ==

= 3.0.3 =

* Serve cached HTML before WordPress loads for matching encoded URLs and path rules.
* Remove the obsolete WP Optimizer update event and restore missing WordPress plugin checks during the upgrade.
* Remove old folder-size snapshots and obsolete orphan scan fields during the upgrade.
* Convert saved media scan cursors and queued folder jobs. Rebuild outdated Used CSS jobs on later requests.
* Fixed performance monitor memory exhaustion.

= 3.0.1 =

* Improved ui.
* Improved core performances.
* Fixed some bugs on old WordPress platforms thanks to @miyanialkesh7.

= 2.9.7 =

* Require a valid nonce for shared WPS AJAX requests.
* Validate database sort fields and cache each sort order separately.
* Validate permissions, nonce and selected IDs before processing bulk media actions.
* Sanitize activity and mail export formats and preserve the return URL after saving settings.

= 2.9.6 =

* Added support for WordPress 7.2.
* Added support to disable AI features if not usefully for you.
* Improved caching performances and invalidation.
* Improved core plugin performances.
* Fixed schedule bug.
* Protect other plugins' object and database cache drop-ins.

= 2.9.2 =

* Use native WordPress language packs for translations.
* Align gettext calls with the wp-optimizer text domain.

= 2.9.0 =

* Added DB Media Optimization.
* Improved LCP image learning by page and viewport, early preloads and image exclusions.
* Added optional JavaScript defer with WordPress dependency checks and idle delay for selected background scripts.
* Improved the settings layout for multiline fields.
* Improved the admin UI and UX.

= 2.8.9 =

* fixed invalid directory-listing syntax that could make LiteSpeed reject the generated `.htaccess`
* refreshes the managed security-rule block during upgrade

= 2.8.8 =

* Added plugin compatibility headers.
* Improved WP Optimizer core performance.
* Improved WordPress Multisite behavior and administration.
* Updated documentation.
* Fixed reported bugs.

= 2.8.6 =

* Added automatic WooCommerce compatibility safeguards.
* Added automatic page-builder editing and preview safeguards.
* Hardened WooCommerce session, cart-action and database-cache exclusions.
* Made direct-cache migration fail-safe when runtime configuration is missing or invalid.
* Removed unused legacy implementations.

= 2.8.4 =

* Added dedicated database tables for Performance Monitor data and cache data.
* Improved internal performance.
* Removed legacy fallbacks.
* Fixed reported bugs.

= 2.8.2 =

* Added automatic configuration backups and restore tools.
* Added error handling and recovery functionality.
* Added the Page Test performance comparison tool.
* Added the welcome page.
* Improved cache configuration documentation and diagnostics.
* Improved the admin UI and UX.

= 2.8.1 =

* Fixed reported bugs.
* Improved translations.

= 2.8.0 =

* Added the PageSpeed module.
* Updated the WP Optimizer admin UI and UX.
* Improved plugin core performance.
* Fixed reported bugs.

= 2.7.1 =

* Added the Cron module for managing WordPress scheduled tasks.
* Added support for WordPress 7.0.
* Improved plugin and module initialization.
* Added lazy dependency loading to reduce unnecessary work during requests.
* Updated the admin UI and UX.

= 2.6.5 =

* Added SQL monitoring to Performance Monitor.
* Added cache hit and miss monitoring.
* Added plugin execution-time monitoring.
* Added plugin memory-footprint monitoring.
* Improved core security hardening.

= 2.6.0 =

* Fixed the Activity Log authenticated SQL injection vulnerability (CVE-2026-6295) and hardened equivalent WP Mail search handling.
* Added mandatory nonce validation and admin-only execution for sensitive request actions.
* Hardened settings import, database action arguments and `wpsargs` parsing against unsafe deserialization.
* Hardened excluded-table handling for database backups using `mysqldump`.
* Limited WP Mail message previews in the table and added a popup for viewing complete messages.

= 2.5.0 =

* Added Performance Monitor.
* Fixed Activity Log issues.
* Fixed an ImageProcessor issue when deleting images.
* Improved the admin UI and UX.
* Updated translations.
