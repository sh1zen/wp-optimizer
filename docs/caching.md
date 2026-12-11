# Caching and compression

![Cache settings showing WP_Query Cache, Database Query Cache, Object Cache and Static Pages Cache](images/cache.webp)

## Serve cached HTML

1. Open **WP Optimizer → Settings → Cache**.
2. Under **Static Pages Cache**, turn on **Active** and wait for the setting to save.
3. Open **Configure** for **Static Pages Cache**. Set a lifetime and review how the cache handles query parameters, cookies and visitor sessions. Use the rules to exclude personalized pages. WooCommerce cart, checkout and account requests already have built-in safeguards.
4. Visit an eligible page twice while signed out. Review the cache statistics in the configuration screen. Test any page you excluded and confirm that it still shows current content.

Eligible requests can reuse saved HTML and skip rebuilding the page. Content changes purge affected entries. Clear the page cache after changing frontend optimization rules so visitors receive the new output.

![Static Pages Cache configuration showing the cache lifetime and request rules](images/static-cache.webp)

## Choose the cache layer

| Layer | What it reuses | When to consider it |
| --- | --- | --- |
| **Static Pages Cache** | Complete HTML for eligible requests | Public pages that show the same content to multiple visitors |
| **WP_Query Cache** | Selected WordPress query results | Repeated post or taxonomy lookups |
| **Database Query Cache** | Selected database query results | Repeated database reads that match the configured rules |
| **Object Cache** | WordPress objects across requests | Sites with Redis or Memcached and the corresponding PHP extension |
| **Browser cache** | Static resources in the visitor’s browser | Repeat visits that request the same fonts, images, scripts or stylesheets |

Use **Configure** beside each supported engine to review its lifetime and exclusions. For a persistent object cache, check the server and PHP extension before enabling the backend. On Multisite, network administrators manage shared object and database cache drop-ins.

In the Static Pages, WP_Query and Database Query cache settings, use **Add row**
to enter a user-agent pattern or cookie name. Use the trash icon to remove an
entry.

## Configure delivery

- Open **Settings → Wp Optimizer** for browser caching and GZIP or Brotli. Review the generated server configuration. Apache and LiteSpeed Enterprise can use managed `.htaccess` rules. Nginx needs the generated configuration included and the server reloaded. On OpenLiteSpeed, configure compression and response headers in WebAdmin where needed.
- If you use Cloudflare, configure the optional **Cloudflare** integration to queue an edge purge when clearing the local cache.
- Use [Page test](diagnostics.md) to compare server response times. Recheck public and personalized pages when you change an exclusion rule.

See the [performance processing reference](../PIPELINE.md) for cache publication and drop-in behavior.
