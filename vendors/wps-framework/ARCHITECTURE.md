# Framework layout

Load [the framework](loader.php) to initialize shared services in WordPress.
The [cache loader](cache-loader.php) loads the cache, storage and their
dependencies before WordPress starts. Use these entry points from the theme
and plugins.

| Directory | Responsibility |
| --- | --- |
| `admin/` | AJAX dispatch, settings, shared translations, forms and tables |
| `content/` | Image processing and text helpers |
| `cron/` | Recurring events, module schedules and job locks |
| `diagnostics/` | Logging, performance measurement and error handler state |
| `environment/` | Environment helpers and PHP and WordPress compatibility |
| `http/` | Request actions, URL and server rewrite rules, and HTML buffering |
| `runtime/` | Context registration, service registration and module lifecycle |
| `storage/` | Cache, filesystem access, option persistence and database queries |

# Context configuration

Start a registration with `wps_register()` and set the context name and
components. Complete it with `configure()`.

```php
wps_register()
    ->set_name('example')
    ->set_table('example_options')
    ->configure();
```

`configure()` registers the context and initializes its components. Fetch
the configured instance with `wps('example')`. A table enables Options and
its cache dependency. Use `set_module_catalog()` for a file and
`set_module_catalog_data()` for an in-memory catalog. Set a catalog before
enabling cron with `set_cron_settings_path()`.

`wps_wrapper` owns the registration and component settings. Component setup
and multisite reinitialization read the same properties.

# Admin workspace

`Graphic::render_admin_app()` owns the workspace shell and navigation markup.
`assets/css/admin-ui.css` owns the layout, dashboard components and single-panel
forms. Plugins provide the palette values, page content, icons and actions.
Plugins register their admin menu slugs, settings copy and AJAX module names.
WPS uses the registered admin context to assign workspace body classes.
`Settings` selects and renders the registered page within the workspace content.
The module runtime passes the content renderer for hidden panel URLs to the
plugin workspace when the plugin registers a handler.
`Module` uses `Graphic` to render standard settings tabs. Module classes define
the tab order, labels and fields. The same field lists supply settings validation.
The renderer moves tab-wide switches into Activation and displays their direct
children in the original tab.
Module catalog entries own their sidebar icons and reset policy. Plugins choose
which module stores activation state. The settings and module handlers use that
module's slug for the option key, lifecycle changes and navigation updates.
See [shared admin UI](docs/admin-ui.md).

# Translations

WPS owns shared source messages in the `wps` gettext domain. Consuming
plugins register each source message with `Translations::register()`.
WPS stores one text domain per message. The first registration selects this
domain for shared PHP views and script labels.
See [translation and release workflow](docs/translations.md).

# Database queries

[`Query`](storage/Query.class.php) builds SQL for the theme and plugins. WordPress
`wpdb` prepares bound values and executes each statement. Query keeps the
compiled SQL until a builder method changes the statement. Pass one entry per
projection when requesting a single result from the builder. A wildcard or
multiple projections return a row.

Use a flat map for column names and values. Put each predicate descriptor in a
list when using its default comparison. In a join, use the regular table name
or declare an alias in the table expression. An explicit SQL statement keeps
its text when you call `recompile()`.

The compiler emits grouping, sort, and pagination clauses for `SELECT`.
Use `where_unquoted()` to add a group of trusted SQL expressions. Use
`placeholders()` to bind values in the most recent explicit SQL predicate.

An empty inclusion list matches no rows. An empty exclusion list adds no
filter. An explicit `update()` requires a condition. For bulk inserts, Query
orders values by the insert column list and emits `DEFAULT` for missing cells
in rows built with `insert()`.

# Error reporting

`wps_error_handler()` filters errors by component and deduplicates online email
reports. The caller supplies the report recipient in the `recipient` entry of
the tracking context. Omit it to use the handler without sending email.

# String matching

`StringHelper::contains_any()` provides case-insensitive literal substring
matching for prepared string lists. Callers own configuration normalization and
reuse the list across matching operations; WP Optimizer's frontend engines use
this utility for selector and asset policies.

# Settings lookup

`Settings::get_option()` traverses dot-separated paths directly, skipping empty
segments. Empty and leading-dot paths select the root. Missing or null nodes
return the caller's default; collections merge defaults at the selected node.
The same lookup serves WP Optimizer's shared layer-settings validator.

`Options` owns option-table writes and cache invalidation. Its cursor-based
group deletion keeps entries newer than the ID acknowledged by the caller.
WP Optimizer owns the checkpoint for its aggregated media statistics.

# Time

The full framework loader and the early cache loader both load
[the time functions](functions/time.php) before consumers. Use `wps_time()`
to format a date in the active site's time zone. The third argument sets the
base Unix timestamp. The site's time zone applies at the requested instant,
including daylight saving time and fractional offsets. The `timestamp` and
`U` formats return integers with the site's offset added. The formatter uses
UTC when the site options or time zone are unavailable.

Use `wps_utc_time()` when a stored field or output format requires UTC.
Use `time()` for current Unix seconds used by cache expiry and scheduling.
Both paths skip WordPress options.

Pass true as the fourth argument to `wps_time()` to apply WordPress locale names and the
WordPress date filter to display dates. Use the same zone through
`wps_timezone()` when parsing a site-local time.

Use `wps_str_to_time()` for stored date strings that must become Unix seconds.
Use `wps_format_datetime()` to display stored strings in the site time zone.
Select UTC input explicitly for UTC columns. A saved local time during a repeated
hour lacks the original offset unless the record also contains the UTC time.
Use `wps_timestr2seconds()` to convert a duration in hours and minutes to seconds.

# WordPress compatibility

The full framework loader includes [the WordPress polyfills](environment/wp_polyfill.php)
before it loads framework services. Each declaration checks whether WordPress
already provides the function. The fallbacks supply raw metadata reads before
WordPress 5.5, inline script tags and image size reads before 5.7, and login
screen detection before 6.1.

# Cron ownership

WordPress owns recurrence and event dispatch. `CronActions` owns WPS scheduling
and callback registration. `CronForModules` restores a missing recurrence from
its context's settings, and `CronLock` owns site-scoped filesystem locks for
recurring jobs and media batches. Media scan state and checkpoints belong to WP
Optimizer. See [cron events](docs/cron.md) for recovery and execution behavior.

# Cache ownership

The cache loader exposes Cache, Storage and their file helpers for WordPress's
early object-cache bootstrap. The full framework loader shares these classes and
initializes WPS services when the plugin or theme loads.

[`Cache`](storage/Cache.class.php) owns request memory, hit/miss counters, object cloning,
context and multisite group names, persistence exclusions and disk fallback.
[`Storage`](storage/Storage.class.php) owns durable entries under `WP_CONTENT_DIR`. Cache creates
a disk-only Storage instance on demand; Storage's internal Cache has its own
disk fallback disabled to keep the dependency acyclic.

Storage owns atomic publication for direct writes, deferred autosave and Cache's
disk fallback. Each save creates and completes its own temporary file beside the
target, then publishes it with a same-directory rename. A stable namespace lock
under `WP_CONTENT_DIR/.wps-storage-locks` orders publication, conditional snapshot
cleanup, memory hydration, deletion, age/group purges and safe group detachment.
The lock survives group removal and recreation. Ordinary disk reads remain lock-free;
snapshot-based cleanup and hydration recheck the current bytes under the lock.
Age purges scan outside the lock and revalidate each bounded batch of candidates
under it before unlinking.
The direct page index uses the same Storage namespace as the page snapshots.
Reference publication verifies the target and takes its filesystem age while
holding the mutation lock. Reference cleanup rechecks the record and target
under that lock before removing an orphan.
The serialized record format and expiry policy are independent of publication.
See [storage publication](../../../../../extensions/wp-optimizer/PIPELINE.md#storage-publication)
for ordering, cleanup and failure behavior.

Cache writes durable values to the remote driver first, using disk only when no
driver is available or the remote write fails. Successful writes and promotion
of disk hits remove any existing fallback file, preventing stale copies from
resurfacing during an outage. This requires only file metadata/deletion work,
without serializing or writing another payload. A remote-only entry becomes a
cache miss if that backend is unavailable; callers rebuild it. Direct Storage
users continue to own their durable disk records independently of Cache.
Unforced Cache writes check memory, then the remote driver, then disk, stopping
at the first existing entry, including false/null values.

Cache's optional fifth constructor argument, `persist_zero_expiry`, selects
durable zero-expiry writes. The WordPress drop-in enables it; other instances
default to request-local zero expiry. Cache passes this policy to its disk-only
Storage instance and initializes the driver to clear any previous TTL on a zero
overwrite. Storage uses the existing `expire = 0` record format for permanent
entries in this mode. Group exclusions apply to both remote and disk persistence.

The driver contract is `drivers/cache/CacheInterface.class.php`. The WordPress
object-cache drop-in consumes the WPS Cache bulk API. Cache owns group scope,
request memory and disk fallback for each key. The drivers receive batches of
remote reads, writes and deletes. Each conditional write reports whether it
stored the value, encountered an existing value or failed.
`Cache::get()` also supplies an optional by-reference hit flag from that same
lookup, so the drop-in can distinguish stored false/null values from misses
without querying the backend or loading a disk entry twice.

The Redis driver owns serialized value encoding and group indexes. Data keys
retain the `group#key` format. Each group has a sorted expiry index at
`wps-cache:group:v2:<sha256(group)>`; scores are absolute expiry milliseconds,
with positive infinity for persistent data. Server-side Lua owns atomic writes,
index maintenance, legacy set migration and bounded group deletion. Index
lifetimes follow the latest member expiry. Legacy sets at the group name are
consumed incrementally without changing the data keys or values.

See the plugin's [performance pipeline](../../../../../extensions/wp-optimizer/PIPELINE.md)
for read ordering, recovery and group-flush behavior.

`Options::upsert()` writes a computed option snapshot directly to its unique
object/context/item row with `INSERT ... ON DUPLICATE KEY UPDATE`, preserving
row identity and skipping comparison reads. It supports options without a
container. It shares serialization, expiry normalization, lock retries and cache
publication with the existing `add()` path. `add()` and `update()` retain their
existing replacement and comparison contracts. Performance Monitor and rule
statistics use upsert after computing their counters from one stored snapshot.
