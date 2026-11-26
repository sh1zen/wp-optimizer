# Cron events

`CronActions` stores events in WordPress's `cron` option. Event signatures use
`Cache::generate_key(...$args)`, matching WordPress lookup and unscheduling.
The helper's variadic arguments receive the event arguments individually.

`schedule_function()` records the callback in `wps#cron-events` and queues a
single event. Its variadic array arguments remain separate callback arguments.
The helper checks for the matching WordPress event even when its callback record
is already stored, so a retry can repair a missing event.
WordPress removes the due event before invoking the callback; a callback may
queue its next batch. `run_event()` queues an immediate single event while
preserving the existing recurring event.

During initialization, registered callback events use WordPress's
`md5(serialize($args))` signature. Signature correction preserves timestamps,
event payloads and unrelated hooks; an already canonical entry takes precedence
over a duplicate. The cron option is written only when a signature changes,
and a failed write is reported in the cron error log.

`CronForModules` restores an enabled recurrence that is missing during cron
bootstrap. WordPress dispatches overdue events from its stored schedule.
`CronLock` serializes each job with a filesystem lock keyed by database, site
table prefix and job name. Files live in `WP_CONTENT_DIR/.wps-cron-locks`.
Closing the handle in `finally` releases the lock. Process exit also releases
it. `CronForModules::is_running()` reads that lock for admin status displays.

## Regression check

From the CMS root, run `php -n tests/wp-optimizer-cron.php` with PHP 7.4 or newer.
The check loads the adjacent installation's WordPress Cron API and launches
isolated workers. `php tests/wp-optimizer-media.php` checks media continuation
and recovery using GD with JPEG and WebP support.
