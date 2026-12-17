# Performance processing

## Admin registration

PageSpeed, Activity Log and Widget use WPS text lists for exclusions, rules
and paths. The cache configuration forms submit user-agent and cookie lists
for normalization by the Cache module. Stored values remain ordered arrays.

Existing hidden module and FAQ URLs open in the WPS workspace. WordPress
checks the registered capability for each URL.

The plugin bootstrap registers the menu slug, settings header text, activation
module and scheduling settings path. The module catalog declares scopes,
sidebar icons and reset policy. The admin page handler supplies the settings
AJAX configuration. Shared WPS helpers use these registrations to build links,
run activation changes and update the sidebar.

WP Optimizer, WP Customizer and WP Security define their settings tabs in their
module classes. The admin handler opens their settings routes in the WPS
workspace. WPS renders all tabs in one form per module. A save submits the
form and validates the settings from every tab together.
WP Optimizer and WP Security declare their group switches as parent fields. WPS
shows tab-wide switches in Activation and displays the group options in their
original tabs. The switch determines whether the module applies saved options.

The bootstrap configures WPS with `wps_register()` and stores the result
under the `wpopt` context.

The page handler loads [module styles](assets/style.css) on WP Optimizer
screens. The [site-wide admin stylesheet](assets/admin-menu.css) also
styles the Dashboard widgets and the category filter on post screens.

## Module helpers

The plugin entry point loads the Cache, Media and Minify APIs from
`modules/supporters/` on every request. It also loads cache metrics, the
shared log chart functions and Activity Log password encryption there.
The uninstall entry point loads the Media API for its Cron cleanup helper.
The shared Cron cleanup function is in `inc/functions.php`.

## Server rule settings

Call `ServerRules::register()` in the module's class file. Add the
`server-rules` scope to its entry in [the module catalog](inc/module-catalog.php).
Saving or activating the module applies its registered group. Deactivation
clears the group even when settings are empty. `ServerRules` loads the server
writer on demand. The writer saves the configuration when it detects changes.

When the module lifecycle is unavailable, recovery uses the WPS class loader
to load modules in the `server-rules` scope without creating instances. It
restores regular groups, the cache direct access rule, then the groups that
require file modifications. Pass `true` as the third argument to `register()`
for groups whose restore must respect `DISALLOW_FILE_MODS`. The fallback
factory reset clears the registered groups and the built-in MIME and cache
direct access rules.

## WordPress AI

WP Customizer reads its saved checkbox during module autoload, before WordPress initializes connectors on `init`. When selected, it marks the built-in AI API unavailable through `wp_supports_ai` and skips the AI provider credential handoff. WordPress still initializes its non-AI connectors.

## Internationalization

WordPress owns translation discovery, locale selection and language-pack loading.
Plugin gettext calls use the literal `wp-optimizer` domain, matching the plugin
header and WordPress.org slug. WordPress's native just-in-time loader finds
the installed pack in the global plugins language directory. An unavailable
pack leaves source text visible. Translations are managed through
translate.wordpress.org.

During startup, `inc/wps-translations.php` registers shared messages under
the `wp-optimizer` domain. WPS keeps the first domain registered for each
message. Translate WordPress extracts the messages from the bundled WPS
framework.

Plugin schema upgrades run during startup. The same request normalizes module
settings at `init`, when translated field labels can be resolved.

The [2.8.3 upgrade](admin/upgrades/2.8.3.php) reads old dependency entries and
uses the cache index writer to publish them with their original timestamps.
An index write failure keeps the source rows for retry. The
[2.8.9 upgrade](admin/upgrades/2.8.9.php) applies the saved security settings
through the shared server rule writer.

The [3.0.2 upgrade](admin/upgrades/3.0.2.php) removes the obsolete WP Optimizer
update event and restores the standard WordPress plugin check when it is
missing. The upgrade runs before module setup and also applies when Update
Control is disabled. Deactivating Update Control restores the core and theme
checks that the module can remove.

The same upgrade removes stored folder-size snapshots. Dashboard folder size
widgets calculate current sizes from disk each time they render.

## Deactivation feedback

The Plugins screen shows an optional feedback form. The information panel
displays the installed WP Optimizer, WordPress and PHP versions and whole days
since the recorded activation date, when available. Available details are
selected by default. **Apply** keeps changes in the open form.

On submission, the AJAX handler checks the capability and nonce. It validates
the reason and stores the reason and sharing choices in a short-lived
transient for the current user. The response supplies a token for the
deactivation request.

Deactivation clears the transient before site cleanup. On an online
installation, the matching token permits one email with the reason and only the
optional details selected in the form. Skipping feedback uses the original
deactivation link and sends no email.

## Storage publication

Immediate writes, shutdown autosave and Cache's disk fallback all publish through
WPS `Storage::save()`. It serializes the existing record format and exclusively
creates a uniquely named `.wps-*.tmp` file in the entry's directory. Only a complete
write followed by a successful flush and close is eligible for publication.

Publication, single-entry deletion, request-only replacement cleanup, age/group
purges and group detachment share one filesystem mutation lock per storage namespace.
The persistent lock lives under `WP_CONTENT_DIR/.wps-storage-locks`, outside groups
that can be deleted or detached, and is never unlinked by those operations.
Serialization and staging happen before acquiring the lock; the final existence
check and rename happen together under it. Exactly one competing unforced save can
publish an absent entry. Forced publications can replace one another with complete
records. Age purges walk the directory without the mutation lock, then recheck
the current file ages and delete in batches of at most 128 while holding it.
WP Optimizer's trash detachment and recovery cache purge use these Storage
operations.

Ordinary reads consume complete published snapshots without a lock. A missing or
failed read is a cache miss. Expired/invalid snapshot cleanup compares the current
file bytes to the bytes actually read while holding the mutation lock before unlinking.
A decoded valid snapshot can satisfy its in-flight read, but memory hydration occurs
under the same lock only if that snapshot is still current and unexpired. This
prevents stale readers from deleting or caching replacements, including after group
detachment and recreation. Cache's remaining-TTL check returns a miss at expiry;
Storage owns the conditional filesystem cleanup. Selected-blog deletion and
detachment invalidate the corresponding in-memory group.

Open, short-write, flush, close or rename failures return false; the prior published
file remains intact. Each save closes its handle and removes any remaining staging
file on normal return or exception. Exceptions retain their existing propagation.
Abrupt process termination can leave a staging file for the ordinary group/age
purges. A purge can remove an in-progress staging file; its later publication then
fails. A write staged after that purge can publish a new entry. Lock setup or
acquisition failure raises a contextual exception and mutation is not attempted.
Existing cache entries, lifetimes and paths retain their format and policy.

## Object cache

The shared drop-in loads WPS before WordPress initializes the selected backend.
Runtime flush clears WPS request memory or the local WordPress fallback. Group
flush is advertised when the selected backend implements it. Installation and
cleanup recognize the current generated WP Optimizer loaders. The
[3.0.1 update](admin/upgrades/3.0.1.php) replaces recognized older object and
database loaders in place, keeping their configuration. It leaves other
plugins' loaders and symbolic links in place.
The upgrade uses `CacheDropIn` to read and replace the files. The upgrade
script recognizes the older loader format and extracts its configuration.
Recovery uses the same installation and ownership checks as normal cache setup.

The drop-in opts into durable zero expiry when constructing WPS Cache. Default
WordPress `set`, `add`, `replace` and bulk writes persist without a deadline in
the remote driver, or disk when the driver is absent or its write fails.
Replacing a timed entry with zero expiry
clears its TTL. Nonpersistent groups remain request-local. The same explicit
policy reaches Storage; ordinary WPS Cache/Storage instances retain their
request-local zero-expiry default.

WPS `add()` checks request memory before the remote driver and disk, stopping
on the first existing key. Successful remote `set()` and `replace()` writes
remove previous fallback files without reading or serializing their contents.
Failed remote writes retain the request-memory value and persist it to disk
when fallback is enabled. A remote-only entry is rebuilt on a miss during an
outage; it has no disk mirror. Direct Storage caches keep their disk records.

The object-cache drop-in delegates bulk reads to WPS `Cache::get_multiple()`.
Cache applies its context/blog group prefix once and serves request-memory hits.
It sends the remaining distinct keys in one Redis `MGET` or Memcached `getMulti`
call. Results remain keyed in input order, including `false`, `null`, zero and
empty values; misses use the caller's default. Remaining misses follow the same
Storage lookup and remote warming path as single reads. Hits/misses, object
cloning, expiry and nonpersistent/global-group rules are shared across both paths.
Successful remote warming preserves the remaining TTL and removes the fallback
file; failed warming leaves that file available for another request.
The existing runtime suspension guard returns misses before accessing the cache.
Single reads obtain both the value and `$found` from `Cache::get()` in the same
lookup. Cached false/null values report hits; misses report false without a
separate existence check or duplicate Storage read.

Bulk writes and deletes return one result per key. Cache resolves group scope
once, checks existing keys for adds with a bulk read, and shares the single-key
disk fallback. Redis writes and deletes use bounded Lua batches with one group
index maintenance pass per batch. Memcached uses `setMulti` and `deleteMulti`.
Its conditional adds use native atomic `add` for the remaining keys after
`getMulti` because the extension exposes conditional writes per key.

Forced driver writes skip existence reads. Redis uses conditional `SET NX` for
adds and `SET XX` for replacements inside the same script that updates its group
index. The index tracks data expiry using the Redis clock, prunes up to 128 expired
names per operation, and expires when its last expiring member does. Permanent
members keep the index persistent. Existing group sets migrate up to 128 members
per maintenance operation; missing legacy data is discarded. Group inspection
and flushing understand both formats.

Redis group flush reads the initial member count and removes at most that many
names in batches of 128. Each batch deletes data and membership in one server-side
operation; it does not return the full index to PHP. Concurrent writes do not
extend the flush indefinitely. Backend failures retain the cache's existing
Storage fallback and return conventions. See the framework's
[cache ownership](../../themes/flex-and-go/core/vendors/wps-framework/ARCHITECTURE.md).

## Database query cache

The four wpdb read accessors share successful SELECT snapshots in the `cache/db`
WPS Storage group. Keys use SQL with only WordPress's percent placeholder
normalized and include the request query string when configured. Disk-only
Storage serializes native rows and column metadata once per write and decodes
an independent result on each hit. WordPress restores the query state and
projects the result into the requested format, column or offset, including empty
results. Scalar and row reads publish new snapshots up to 32 rows. Larger
projected results retain their native wpdb state.

SQL that depends on connection state for pagination or can be rewritten by
another SQL filter goes through wpdb. Entries use the configured lifetime and
timing threshold. A successful mutation advances durable revisions for its
affected tables when automatic purging is enabled. Joined DELETEs use the
physical table references. A SELECT publishes under the revisions it read
before executing. An explicit full purge advances the site-wide revision.
Scheduled age cleanup removes superseded snapshots.

## Database maintenance

The backup settings submit excluded table names as a list. WPS drops empty
rows and stores the list at `backup.excluded_tables`. Both backup writers use
this setting to omit the selected tables.

The admin table list accepts the sortable columns shown in the header and the
two SQL sort directions. It caches results by page, page size, column and
direction. A table maintenance action invalidates the table list cache.

Both backup writers stage output in the backup directory and publish a nonempty
file by rename. A failed write preserves any previously published file. The
`mysqldump` writer uses WordPress's parsed host, port and socket, and requires a
zero exit status. The PHP writer exports rows in batches with SQL `NULL` and
literal percent characters. Tables with a complete, non-null unique B-tree
index advance by the last exported key, including all columns of a composite
key. Tables without a usable key use positional batches.

Restore scans the SQL dump for complete statements and matching table definitions
before executing it. For a PHP dump, it drops each table immediately before its
definition. A native dump supplies its own drops. Restore stops on the first
failed statement. MySQL can commit schema changes as they execute.

Transient and oEmbed counts, details and deletions use literal WordPress key
prefixes. The relationship sweep tests post existence only for taxonomies
registered exclusively to post types. Scheduled relationship cleanup checks
eligible category relationships and relationships with missing taxonomy rows.
Manual post, comment, term and relationship cleanup selects bounded sets of IDs
and keeps the WordPress deletion APIs. Unused terms are selected before deletion
can affect their eligibility. Metadata cleanup bounds deletes by primary-key
windows. Deduplication checks an owner's metadata using the database collation
and keeps the newest matching record. Manual cleanup reports duplicate groups
and can reuse its completed result in the AJAX response. Scheduled cleanup
reports deleted rows.

### Media metadata migration

The [3.0.1 update](admin/upgrades/3.0.1.php) atomically renames an existing
projection to the blog-prefixed `wpopt_media_metadata` table. It uses the media
mode lock and preserves any pending data migration. If both tables exist, the
upgrade stops and preserves both. It then adopts projection rows that predate
the journal. It preserves compatible postmeta IDs, allocates WordPress IDs
for projection-only values, and stops on conflicting values before changing
the affected batch. A pending job resumes in the saved storage mode.

Saving the Database module's media metadata setting records the requested mode
and queues a site-specific WordPress Cron event. The worker rereads the pending
direction under the mode lock before each transaction. It processes up to 128
attachment IDs per transaction and up to eight batches per invocation, checking
its five-second time budget between batches. It schedules a continuation before
processing. Plugin initialization can requeue a missing event.

The source rows that remain identify the next batch. Each transaction copies current raw values
and metadata IDs, then removes the corresponding source rows. A failed batch
rolls back and can be retried. Changing direction updates the same job, so the
next batch uses the latest setting. WordPress metadata writes and batch moves
share the mode row lock. Transaction and mixed-storage reads bypass the plugin's
database query cache. Committed moves advance the relevant query-cache table
revisions according to the cache configuration and invalidate the affected
attachments' metadata caches. See the [media metadata guide](docs/media-metadata.md).

## Recurring optimizations

The Cron dashboard displays and parses event dates in the active site's time
zone through WPS Framework. It rejects a local time skipped by a clock change.
When the submitted local minute matches the event, it keeps the original Unix
timestamp, including its seconds and offset during a repeated hour.

When enhanced Cron is enabled, WP Optimizer replaces the default WordPress Cron
hook. On `shutdown` it reads the last attempt and calls `spawn_cron()` when the
configured interval has elapsed (300 seconds by default). It records the attempt
even when `spawn_cron()` returns false.

WordPress Cron dispatches enabled tasks through the WP Optimizer recurring
event. A nonblocking file lock scoped to the site and scheduler prevents
concurrent runs on the WordPress content filesystem. Closing the handle releases
the lock when the batch returns or throws, and process exit releases it after an
interruption. On a cron request, an enabled schedule with a missing event is
restored from its settings after custom recurrences are registered. An overdue
event remains eligible for execution. The dashboard reads the current lock state.

The schedule uses the site's time zone to interpret the saved execution time.
Cron Manager converts each submitted local date and time to Unix seconds before
it schedules the event. It rejects nonexistent local times. Saving an event
with its displayed minute preserves its original timestamp. The dashboard and
Cron Manager format the stored occurrence with `wps_time()`.

## Daily mail and activity charts

The charts use the active WordPress time zone to calculate the start and end of
each local day. The database groups activity Unix timestamps and mail UTC
dates against those boundaries. The [3.0.1 update](admin/upgrades/3.0.1.php)
fills missing mail UTC dates from their stored local dates using the site's
configured time zone. Each chart uses a range from the start of the day up to
the start of the next day.

## Media processing

The library optimizer and orphan scanner persist active state and queue a retry
before processing a batch. A time-limited library batch continues after 30
seconds, and an orphan batch after five seconds. A failed or interrupted batch
keeps its five-minute retry. Cron and
admin requests rebuild a missing event for an active scan. Site- and job-specific
locks serialize workers and resets. Pause keeps the checkpoint and cancels the
continuation. Reset also clears the checkpoint. An enabled automatic optimization
can start a scan at its next configured run.

The [3.0.1 update](admin/upgrades/3.0.1.php) converts older library jobs to the
current state and continuation arguments. It keeps the attachment cursor and
preserves the next event time when a callback is registered. Normal recovery
requeues active scans whose callback or event is missing.

The orphan scanner walks the uploads tree in sorted sibling order and examines
up to 128 writable image files per batch. It checks direct paths and serialized
reference candidates for groups of up to 32 files, then checks each candidate
against the attachment's current paths. Directory listings are captured when
opened. The checkpoint stores the next root-relative path and offsets into the
active listings under the WordPress content directory. Pause keeps progress.
Reset clears progress and results, and completion clears the checkpoint. The
[3.0.2 upgrade](admin/upgrades/3.0.2.php) converts path-only checkpoints and
removes the obsolete `file` and `path` fields. It preserves the next path and
collected results. Bulk actions verify the
administrator capability and form nonce, then validate all selected IDs before
processing the batch. Ignore removes the result from the list and keeps the file.
Bulk deletion revalidates the selected result, its image extension, its location
in uploads and current
attachment references, including derivatives and backups.

Folder optimization keeps the filesystem's sibling order. Its Cron event
carries the next path and directory offsets, so the resumed batch starts at
the file where processing stopped. The 3.0.2 upgrade converts queued folder
jobs to the current argument format and preserves their scheduled time.

The Dashboard and Media reports share a five-minute snapshot of the total and
processed image counts. Attachment changes invalidate the snapshot. Cursor
advances update the processed count over the new ID interval. The Media
report decodes pending size records in pages of 500 and publishes the totals
before clearing the rows covered by its checkpoint. The Dashboard reads the
same totals and includes pending records in its report.

The optimizer checkpoints the last completed attachment ID. If an attachment
hits the time limit, the worker can save work already completed within that
attachment and resumes the same ID on its next invocation. Converted files and
oversized derivatives keep their sources until the attachment writes succeed
and the stored references permit cleanup. A failed write stops the batch and
preserves the source files. GD metadata reports the dimensions of the saved
image.

## WP_Query cache

`QueryCacheTypes` owns the query-type catalog and normalization. Configuration
preserves input order; runtime selection uses catalog order. Explicit empty
selections stay empty and invalid nonempty selections use the full catalog.
The lightweight owner can also be loaded by configuration screens independently
of the query-cache engine.

Keys combine the WordPress query arguments hash, filtered SQL and a set of
site-specific revisions read before executing SQL. The query instance retains
that key through publication, including when WordPress first queries IDs.
Queries whose SQL can be rewritten after lookup go through WordPress. Empty
results are evaluated again on subsequent requests.

With automatic purging enabled, entries contain snapshots of the original posts
and pagination. Hits supply independent post objects to WordPress, which applies
its normal filters and prepares term and metadata caches according to the query.
With automatic purging disabled, entries retain post IDs and the hit reads the
current posts. Query entries are published to Storage without a SQL index.

Post changes replace durable revisions for the affected type, the post ID bucket
and queries that may depend on multiple types. Bounded, explicit ID lists use ID
buckets, and known-type queries use the relevant types. Changes to taxonomy
definitions also invalidate queries that depend on them. SQL filters that can
alter query scope use a shared revision. A result already in flight publishes
under the revisions it originally read. Scheduled age cleanup removes obsolete
files. An explicit full purge changes the site's shared revision and purges its
query files.

Indexed cache layers reconcile their age-eligible metadata after Storage cleanup
in batches of 250. Only absent files lose their index rows, and the timestamp
cutoff protects concurrent rewrites. A Multisite network purge enumerates the
sites in the network and uses each site's storage and index.

## Used CSS cleanup

The frontend reuses selector analysis for identical rendered markup. The output
key includes that analysis, the page, settings, revision and source file
signatures. Warm responses validate file metadata without opening source sheets.
The frontend keeps the original stylesheets while a reduction is pending. It
saves the job before scheduling Cron so a later request can retry an orphaned
payload. Diagnostics report scheduling failures and queued work separately.

The worker prepares its exact static-selector set and literal keep patterns once
per job and shares them across source stylesheets and nested CSS blocks. The
public reducer prepares the same inputs once per call. Literal pattern matching
uses WPS `StringHelper::contains_any()` with the prepared strings.

The worker reads each source once and checks its signature before and after the
read. Outputs live in daily directories. Each day shares a Cron expiry event
after its newest possible output reaches 30 days. Each run inspects at most 100
entries in that expired directory and schedules a continuation when needed.
The [3.0.2 upgrade](admin/upgrades/3.0.2.php) schedules a separate Cron event
to expire files from the earlier flat layout. It removes queued reductions
that still use content hashes. A later eligible request queues a fresh job
with file signatures. See [minification](#minification)
for related background asset processing.

## Component profiling and history

With component profiling enabled, an `all` action inspects the hook about to run.
The monitor marks live registrations and rebuilds only changed priorities.
It keeps no separate callback lists that could retain removed closures.
On the next dispatch it removes timing callbacks for deleted registrations.
Ordinary callbacks retain their registration IDs. Their timing callback keeps
measurements in local variables and restores SQL attribution in `finally`.
Callbacks that take references retain native dispatch between timing callbacks.
Consecutive nested reference calls in one component share a frame. The monitor
sums their inclusive times and counts every call. It measures memory growth
and peak usage once for the group. When an exception skips a trailing timing
callback, the enclosing ordinary callback closes outstanding reference frames.
Recursively active hooks keep their current callback array.

The request catalog reads active
plugin headers and active theme metadata. Hooks and queries triggered by those
lookups run with instrumentation and SQL attribution paused until the lookups
finish. Catalog and history readers sanitize component metadata. Metric rows
copy those values directly so URL and text filters cannot re-enter row creation.
The component report reads the installed catalog. SQL attribution lives
in the native WordPress query log.
Slow-query collection can record a shutdown cutoff using the log's entry count.
The [2.6.5 upgrade](admin/upgrades/2.6.5.php) creates or updates the performance
tables while preserving existing rows. The [2.9.4 upgrade](admin/upgrades/2.9.4.php)
adds the component profile column to the request log after checking it through
the Performance Monitor. Runtime requests use an hourly transient to avoid
repeating the schema check.

History retention checkpoints count actual rows and delete excess oldest rows
using a bounded ascending-ID delete. Underfull tables keep an hourly transient
describing available headroom and the latest ID. Full checkpoints also retain
the oldest 128 row IDs (or the table limit if smaller). A batch under the limit
checks for rows beyond the available ID range using the primary key. When the
table is full, inserts count at most 129 recent primary-key entries and delete
through the corresponding oldest ID. The cutoff makes repeated deletes
idempotent and ID gaps do not count as rows. Exhausted windows, changed limits
and reset IDs require a fresh checkpoint. Age cleanup refreshes it, and a
history reset clears it. Failed counts or deletes preserve the prior checkpoint.

Cumulative cache metrics read their shared WPS option once, merge the request
counters, and write one `INSERT ... ON DUPLICATE KEY UPDATE` through
`Options::upsert()`. No comparison read or `REPLACE` is needed. Empty metric
requests do not access this option; the existing reset and report formats remain.

## Static cache hits

The Cache module loads the active page and WP_Query runtimes on ordinary requests.
The object and database drop-ins load independently. Administrative and
maintenance actions load support classes through PHP's normal OPcache handling.

The static cache captures generated HTML after PageSpeed and Minify in the shared
buffer. A PHP hit serves the stored status, headers and body through the buffer
with its HTML stages disabled. FastCGI and LiteSpeed finish the response before
shutdown maintenance. Other SAPIs flush output. Shutdown records the hit and
repairs a missing or changed direct index.

With Direct access enabled, server rules send eligible GET requests to the
standalone PHP reader before WordPress loads. A single-site reader opens its
configured route directly. Multisite selects the longest matching site path.
Both check the host. The reader uses decoded paths for site selection and
automatic exclusions. It keeps URL escapes for path rules and index lookups,
as the page writer does. The [3.0.2 upgrade](admin/upgrades/3.0.2.php) removes
the old shared configuration and index paths. It refreshes installed readers
and compiles active path rules when it writes the site configuration.
Exclusions take precedence. If a network site's rules still
need compilation, the reader sends the request to WordPress.

The reader reads protected index files as Storage data and falls back to
WordPress for missing, expired or invalid entries. Index entries share the page
snapshot's expiry and filesystem age. Storage publishes each index entry under
the same lock as its target and verifies that the target exists. URL and rule
purges clear the direct variants for the affected paths. Scheduled age cleanup
removes old snapshots and indexes, and PHP misses remove expired or orphaned
references after checking for a concurrent replacement. The
[2.9.5 upgrade](admin/upgrades/2.9.5.php) refreshes installed readers and clears
their obsolete index files.

## Minification

The Minify module processes HTML after PageSpeed in the shared HTML output buffer.
HTML and configured inline minification run in that callback. External CSS/JS
with subresource integrity uses its original URL and integrity attribute.
Other eligible tags use ready files from `WPOPT_STORAGE/minify/{css,js}`.
The optional combine settings group adjacent compatible stylesheets or classic
scripts with the same media or execution strategy. Bundles use ordered source
lists for their filenames and retain the first tag's attributes.

Missing outputs enqueue one `wpopt_minify_asset_build($source, $type)` event for
ten seconds later when every source maps to a readable local file of the expected
type. The source is a URL for a single asset or an ordered URL
list for a bundle. The response retains the original tags while work is
pending. The HTML stage uses file metadata and leaves source reads and writes
to Cron.

WordPress Cron invokes the module's worker, which checks current settings and
asset exclusions and resolves the source through `FrontendAssets::local()`. Only
local files with the matching CSS/JS extension are accepted. The worker obtains
a nonblocking per-output file lock, rechecks for ready output, then reads and
minifies each source in order. CSS resolves relative `url()` references and
quoted imports against each source URL. Imports, CSS namespace and charset
directives, and scripts with file-specific behavior such as strict directives
qualify for individual processing. The worker writes a temporary file beside
the output and renames it into place, so HTML
processing can see only complete assets. Lock files remain until cache cleanup;
OS locks are released when the worker exits, including on failure.

Duplicate workers reuse ready output or return when another worker holds the
lock. Scheduling, source and publication failures emit
`wpopt_minify_asset_failed($original_url, $type, $message)`. Worker failures
back off for one hour for both single assets and bundles. Cleanup cancels
pending asset events and purges the minification cache. WordPress Cron must run
for generated files to become available. Cached HTML retaining original URLs
continues to use them until that HTML is processed again.

## Script timing

Script timing prepares allowlists and exclusions when its configuration is
constructed. Each head/footer plan calculates manual exclusions once per active
script and reuses them for delay and defer decisions. The footer rebuilds the
active dependency graph and recalculates exclusions from current script sources.
When delay starts, independent external scripts preload together with matching
fetch attributes. Execution remains in document order and respects dependencies,
inline blocks and load failures.

## Cloudflare purges

Local cache clears and the Cloudflare settings action queue one pending WordPress
Cron purge per site. The worker reads the current settings and makes the edge
request. A failed tag purge uses the configured global fallback in the same
worker. The settings action confirms queueing. The connection test checks the API
directly.

## Log searches

Activity Log and WP Mail apply search terms as prepared SQL substring filters.
List views count matching rows and fetch only the requested page. Exports
retrieve matching rows through the same SQL filters.

## Request rules and database summaries

Static-page, WP_Query and database-cache settings use one ordered validator.
Common boolean defaults and pattern normalization have one owner; layer-specific
fields, field order, lifetimes and invalidation decisions are preserved. Static
user-agent list edits retain their existing invalidation policy, while dynamic
layers invalidate on submitted changes. Filtering calls do not trigger purges.

Static request-rule evaluation normalizes and separates active rules once per
call. Exclusions take precedence over the first matching include. Reports retain
their public arguments and read entry/byte totals from the SQL index namespace.
Each candidate rule is compiled once and checked against the request path with
and without its leading slash. Cookie exclusion lists are filtered once before
matching cookie names.

The options autoload summary reads autoload count/bytes and total count/bytes
with one conditional aggregate over the options table. Empty tables yield four
integer zeros.

WP Info and the Server Info dashboard widget load `modules/supporters/database/mysql-usage.php`
independently. Each report reads `SHOW TABLE STATUS` once and sums data and
index bytes in the same pass. The report formats the resulting totals for display.

## Page Test

The admin route delegates to `PageTest`. The class renders the view in
`admin/page-test.php` and loads `assets/page-test.js` on that route. The
prepare AJAX action checks permissions and the nonce, then signs test URLs
for the selected site page. Each URL expires after five minutes.

The browser measures the baseline, loads the ordinary URL once, runs the
diagnostic warmup, reads the report, and measures the active configuration.
During plugin initialization, `PageTest` verifies the signed request before
it can bypass module setup or register diagnostics. Warmup collects hooks
and database queries. The shutdown action stores the report in a transient
for ten minutes. The diagnostics AJAX action returns the report by run ID.

The PHP page cache uses the baseline request marker for cache bypass.
The standalone direct reader embeds the same list of test arguments during
generation. It reads the baseline marker before WordPress loads.

Signed Page Test warmup and active requests use the ordinary page identity
for Used CSS, script timing and LCP. The frontend eligibility check ignores
the verified test arguments and still applies the ordinary request rules,
including the exclusion for any other query arguments.

## Frontend diagnostics

`FrontendAssets::diagnostic()` emits the live diagnostic action for every call.
It stores only changed details, sampling at most once per minute per feature.
The sampled record includes its page and time and expires after one day;
unchanged calls leave its expiry intact. See
[frontend performance](docs/frontend-performance.md) for engine and integration
contracts.

## LCP fingerprints and content invalidation

LCP stores discovery results by page, exclusions and revision in a WordPress
transient. For matching markup it loads the learned candidates and validates
source signatures from file metadata. Each local stylesheet below 1 MiB has a
separate cache of extracted background URLs, shared across pages for the same
file signature and revision. Transients also work with WordPress's default
database-backed storage. Deployments that preserve file size, timestamps and
identity can invalidate the frontend revision explicitly.

Ordinary post saves use the cache module's existing targeted content purges.
LCP markup and Used CSS token fingerprints select the result for the rendered
content. Shared content, attachment, term, theme and upgrade events notify
the HTML cache. They update the global frontend revision when PageSpeed has
Used CSS or LCP learning enabled. Completed attachment deletions use WordPress's
post deletion event. Watched settings changes update the revision and notify
the HTML cache.
