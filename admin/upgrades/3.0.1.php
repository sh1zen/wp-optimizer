<?php
/**
 * Upgrade routine for 3.0.1.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

use WPS\core\CronActions;
use WPS\core\CronLock;
use WPOptimizer\modules\supporters\CacheDropIn;
use WPOptimizer\modules\supporters\MediaMetadata;

global $wpdb;

// Also repair a 3.0.0 installation that still uses the old projection table name.
$rename_projection = static function () use ($wpdb): void {
    $media = MediaMetadata::bootstrap();
    $source = $media->table('media_metadata');
    $target = $media->projection_table();
    $read_tables = static function () use ($wpdb, $source, $target): array {
        $tables = $wpdb->get_col($wpdb->prepare(
            'SELECT TABLE_NAME FROM information_schema.tables WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (%s, %s)',
            $source,
            $target
        ));
        if ($wpdb->last_error) {
            throw new RuntimeException('Could not inspect media projection tables before the WP Optimizer 3.0.1 upgrade.');
        }
        return $tables;
    };

    if (!in_array($source, $read_tables(), true)) {
        return;
    }

    $media->lock_migration(static function () use ($wpdb, $media, $read_tables, $source, $target): void {
        $tables = $read_tables();
        if (!in_array($source, $tables, true)) {
            return;
        }
        if (in_array($target, $tables, true)) {
            throw new RuntimeException('Both media projection tables exist. Resolve the duplicate tables before completing the WP Optimizer 3.0.1 upgrade.');
        }

        $media->validate_projection_schema($source);
        $old_table = '`' . str_replace('`', '``', $source) . '`';
        $new_table = '`' . str_replace('`', '``', $target) . '`';
        $timeout = $wpdb->get_var('SELECT @@SESSION.lock_wait_timeout');
        if ($wpdb->last_error || null === $timeout || false === $wpdb->query('SET SESSION lock_wait_timeout = 2')) {
            throw new RuntimeException('Could not set the lock timeout for the WP Optimizer 3.0.1 media projection rename.');
        }
        try {
            if ($wpdb->query("RENAME TABLE $old_table TO $new_table") === false) {
                throw new RuntimeException('Could not rename the media projection during the WP Optimizer 3.0.1 upgrade.');
            }
        }
        finally {
            $wpdb->query('SET SESSION lock_wait_timeout = ' . (int)$timeout);
        }

        if ($wpdb instanceof \WPOPT_DB) {
            $wpdb->invalidate_committed_tables([$source, $target]);
        }
    });
};

if ($wpdb instanceof \WPOPT_DB) {
    $wpdb->without_cached_reads($rename_projection);
}
else {
    $rename_projection();
}

// Backfill UTC mail dates.
$backfill_mail_dates = static function () use ($wpdb): void {
    $name = wpopt_db_table_name('log_mails');
    $exists = $wpdb->get_var($wpdb->prepare(
        'SELECT TABLE_NAME FROM information_schema.tables WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
        $name
    ));
    if ($wpdb->last_error) {
        throw new RuntimeException('Could not inspect the WP Optimizer mail log table.');
    }
    if (null === $exists) {
        return;
    }

    $table = '`' . str_replace('`', '``', $name) . '`';
    $missing = "(sent_date_gmt IS NULL OR sent_date_gmt < '1000-01-01 00:00:00')";
    $after_id = 0;
    do {
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, sent_date FROM $table WHERE id > %d AND $missing ORDER BY id LIMIT 250",
            $after_id
        ));
        if ($wpdb->last_error) {
            throw new RuntimeException('Could not read the WP Optimizer mail log for the UTC backfill.');
        }
        foreach ($rows as $row) {
            $local = $row->sent_date;
            $date = is_string($local) && $local >= '1000-01-01 00:00:00' ? wps_parse_datetime($local) : null;
            if (null === $date) {
                throw new RuntimeException("Correct the local date of WP Optimizer mail log row {$row->id} before retrying the upgrade.");
            }
            $gmt = wps_utc_time('mysql', $date->getTimestamp());
            if ($wpdb->query($wpdb->prepare(
                "UPDATE $table SET sent_date_gmt = %s WHERE id = %d AND $missing",
                $gmt,
                $row->id
            )) === false) {
                throw new RuntimeException("Could not save the UTC date of WP Optimizer mail log row {$row->id}.");
            }
            $after_id = $row->id;
        }
    } while (count($rows) === 250);
};

if ($wpdb instanceof WPOPT_DB) {
    $wpdb->without_cached_reads($backfill_mail_dates);
}
else {
    $backfill_mail_dates();
}

// Adopt projected media values into the journal.
$backfill_media_journal = static function () use ($wpdb): void {
    $media = MediaMetadata::bootstrap();
    $projection_name = $media->projection_table();
    $exists = $wpdb->get_var($wpdb->prepare(
        'SELECT TABLE_NAME FROM information_schema.tables WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
        $projection_name
    ));
    if ($wpdb->last_error) {
        throw new RuntimeException('Could not inspect the WP Optimizer media projection.');
    }
    if (null === $exists) {
        return;
    }

    $media->lock_migration(static function () use ($wpdb, $media, $projection_name): void {
        $media->prepare_tables();
        $quote = static function (string $name): string {
            return '`' . str_replace('`', '``', $name) . '`';
        };
        $projection = $quote($projection_name);
        $postmeta = $quote($wpdb->postmeta);
        $journal = $quote($wpdb->wpopt_mediameta);
        $options = $quote($wpdb->options);
        $has_projection = $wpdb->get_var("SELECT object_id FROM $projection LIMIT 1") !== null;
        if ($wpdb->last_error) {
            throw new RuntimeException('Could not read the WP Optimizer media projection.');
        }
        $has_journal = $wpdb->get_var("SELECT meta_id FROM $journal LIMIT 1") !== null;
        if ($wpdb->last_error) {
            throw new RuntimeException('Could not read the WP Optimizer media journal.');
        }

        if (!$media->managed() && ($has_projection || $has_journal)) {
            $enabled = wps('wpopt')->settings->get('database.media_optimization.enabled', false);
            if ($enabled && get_option(MediaMetadata::MIGRATION_OPTION) !== 'pending'
                && !update_option(MediaMetadata::MIGRATION_OPTION, 'pending', false)) {
                throw new RuntimeException('Could not queue the WP Optimizer media migration.');
            }
            if (!add_option(MediaMetadata::STATE_OPTION, $enabled ? '1' : '0', '', false)) {
                throw new RuntimeException('Could not initialize the WP Optimizer media storage mode.');
            }
        }
        if (!$media->managed()) {
            return;
        }

        $after_id = 0;
        do {
            $ids = $media->transaction(static function () use ($wpdb, $media, $projection, $postmeta, $journal, $options, $after_id): array {
                $mode = $wpdb->get_var($wpdb->prepare(
                    "SELECT option_value FROM $options WHERE option_name = %s FOR UPDATE",
                    MediaMetadata::STATE_OPTION
                ));
                if (null === $mode || $wpdb->last_error) {
                    throw new RuntimeException('Could not lock the WP Optimizer media storage mode.');
                }
                $ids = $wpdb->get_col($wpdb->prepare(
                    "SELECT m.object_id FROM $projection m WHERE m.object_id > %d
                        AND (m._wp_attached_file IS NOT NULL OR m._wp_attachment_metadata IS NOT NULL)
                        AND NOT EXISTS (SELECT 1 FROM $journal j WHERE j.wpopt_media_id = m.object_id)
                        ORDER BY m.object_id LIMIT 128",
                    $after_id
                ));
                if ($wpdb->last_error) {
                    throw new RuntimeException('Could not read media metadata that predates the WP Optimizer journal.');
                }
                if (!$ids) {
                    return [];
                }

                $objects = implode(', ', array_map('intval', $ids));
                foreach (MediaMetadata::KEYS as $key) {
                    $conflict = $wpdb->get_var("SELECT m.object_id FROM $projection m INNER JOIN $postmeta p
                        ON p.meta_id = (SELECT MIN(existing.meta_id) FROM $postmeta existing
                            WHERE existing.post_id = m.object_id AND BINARY existing.meta_key = '$key')
                        WHERE m.object_id IN ($objects) AND m.`$key` IS NOT NULL
                        AND NOT (BINARY m.`$key` <=> BINARY p.meta_value) LIMIT 1");
                    if ($wpdb->last_error) {
                        throw new RuntimeException('Could not compare projected media metadata with WordPress postmeta.');
                    }
                    if (null !== $conflict) {
                        throw new RuntimeException('Could not reconcile projected and native media metadata. Resolve any conflicting values before retrying.');
                    }
                    // Allocate postmeta IDs for values that never had journal rows.
                    if ($wpdb->query("INSERT INTO $postmeta (post_id, meta_key, meta_value)
                        SELECT m.object_id, '$key', m.`$key` FROM $projection m
                        WHERE m.object_id IN ($objects) AND m.`$key` IS NOT NULL AND NOT EXISTS
                            (SELECT 1 FROM $postmeta p WHERE p.post_id = m.object_id AND BINARY p.meta_key = '$key')
                        ORDER BY m.object_id FOR UPDATE") === false) {
                        throw new RuntimeException('Could not allocate WordPress IDs for projected media metadata.');
                    }
                }
                $media->optimize_objects($ids);
                return $ids;
            });

            if ($ids) {
                if ($wpdb instanceof WPOPT_DB) {
                    $wpdb->invalidate_committed_tables([$wpdb->postmeta, $wpdb->wpopt_mediameta, $projection_name]);
                }
                foreach ($ids as $id) {
                    $media->invalidate((int)$id);
                }
                $after_id = end($ids);
            }
        } while (count($ids) === 128);

        $checkpoint = get_option(MediaMetadata::MIGRATION_OPTION, '');
        if (preg_match('/^legacy:\d+:\d+$/D', (string)$checkpoint)
            || (!$media->enabled() && ($has_projection || $has_journal))) {
            if ('pending' !== $checkpoint && !update_option(MediaMetadata::MIGRATION_OPTION, 'pending', false)) {
                throw new RuntimeException('Could not save the WP Optimizer media migration checkpoint.');
            }
        }
    });
};

if ($wpdb instanceof WPOPT_DB) {
    $wpdb->without_cached_reads($backfill_media_journal);
}
else {
    $backfill_media_journal();
}

// Convert queued library scans.
$scan_hook = 'ipc_scanner_cron_handler';
$scan_options = wps('wpopt')->options;
$scan_status = $scan_options->get('status', 'optimization', 'media', '', false);
if ($wpdb->last_error) {
    throw new RuntimeException('Could not read the WP Optimizer media scan state.');
}
if ('running' === $scan_status || false !== wp_next_scheduled($scan_hook)) {
    $converted_scan = CronLock::run('wpopt:optimization', static function () use ($wpdb, $scan_hook, $scan_options): bool {
        $status = $scan_options->get('status', 'optimization', 'media', '', false);
        if ($wpdb->last_error) {
            return false;
        }
        $scheduled = wp_next_scheduled($scan_hook);
        $callback = CronActions::get_scheduled_function($scan_hook);
        // Directory optimization also uses "running", but has its own hook.
        if (false === $scheduled && ('running' !== $status || false === $callback)) {
            return true;
        }
        if ('library-running' !== $status && !$scan_options->upsert('status', 'optimization', 'library-running', 'media')) {
            return false;
        }
        if (false === $scheduled) {
            return true;
        }

        $args = [['resume' => true]];
        if (false !== $callback && false === wp_next_scheduled($scan_hook, $args)
            && !wp_schedule_single_event($scheduled, $scan_hook, $args)
            && wp_next_scheduled($scan_hook, $args) === false) {
            return false;
        }
        // Without a callback record, normal scan recovery will register and queue it.
        wp_clear_scheduled_hook($scan_hook);
        return wp_next_scheduled($scan_hook) === false;
    }, 10);
    if (!$converted_scan) {
        throw new RuntimeException('Could not migrate the WP Optimizer library scan. Check the media scan lock and WordPress Cron queue.');
    }
}

// Replace earlier cache loader files.
require_once WPOPT_SUPPORTERS . 'cache/cache_dropin.class.php';

foreach ([CacheDropIn::OBJECT_CACHE, CacheDropIn::DATABASE] as $dropin) {
    $path = WP_CONTENT_DIR . DIRECTORY_SEPARATOR . $dropin;
    clearstatcache(true, $path);
    if (is_link($path) || !is_file($path)) {
        continue;
    }
    $original = @file_get_contents($path);
    if (false === $original) {
        throw new RuntimeException("Could not read $dropin for the WP Optimizer upgrade.");
    }

    $contents = rtrim(str_replace("\r\n", "\n", $original));
    $include = "include_once('" . WPOPT_SUPPORTERS . 'cache/' . $dropin . "');";
    $header = "<?php\n\n";
    $object_marker = "// WP-Optimizer object cache drop-in\n";
    $is_object_cache = CacheDropIn::OBJECT_CACHE === $dropin;
    $legacy_header = $is_object_cache ? $object_marker
        : "defined('WPOPT_ADMIN_CACHE_DISABLED') || define('WPOPT_ADMIN_CACHE_DISABLED', ";

    if (!$is_object_cache && $contents === $header . $include) {
        // Recovery generated this database loader without settings constants.
        $configuration = '';
    }
    else {
        if (substr($contents, -strlen($include)) !== $include
            || strpos($contents, $header . $legacy_header) !== 0
            || (!$is_object_cache && strpos($contents, "\ndefined('WPOPT_DB_CACHE_CONFIG') || define('WPOPT_DB_CACHE_CONFIG', ") === false)) {
            continue;
        }

        $offset = strlen($header) + ($is_object_cache ? strlen($object_marker) : 0);
        $configuration = rtrim(substr($contents, $offset, strlen($contents) - strlen($include) - $offset));
    }

    if (!CacheDropIn::install($dropin, $configuration, $original)) {
        throw new RuntimeException("Could not replace the WP Optimizer $dropin loader. Check that the content directory is writable.");
    }
}
