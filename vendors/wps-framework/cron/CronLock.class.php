<?php
/**
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 */

namespace WPS\core;

/** Serialize a scheduled job and its checkpoint changes within the current site. */
final class CronLock
{
    public static function run(string $job, callable $operation, int $timeout = 0): bool
    {
        $path = self::path($job);
        $directory = dirname($path);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Creates a plugin-owned cache/lock directory with explicit permissions.
        if (!is_dir($directory) && !@mkdir($directory, 0750, true) && !is_dir($directory)) {
            wps_log("Could not create the cron lock directory: $directory", 'cron', 'error');
            return false;
        }

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streams a temporary/lock file; WP_Filesystem has no stream or flock API.
        $lock = @fopen($path, 'c+b');
        if ($lock === false) {
            wps_log("Could not open the $job cron lock: $path", 'cron', 'error');
            return false;
        }

        try {
            $deadline = hrtime(true) + $timeout * 1000000000;
            while (!flock($lock, LOCK_EX | LOCK_NB, $busy)) {
                if (!$busy) {
                    wps_log("Could not acquire the $job cron lock: $path", 'cron', 'error');
                    return false;
                }
                if (hrtime(true) >= $deadline) {
                    return false;
                }
                usleep(50000);
            }

            return $operation();
        }
        finally {
            // Keep the file so every worker continues to lock the same inode.
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes a stream opened with fopen(); WP_Filesystem has no stream API.
            fclose($lock);
        }
    }

    public static function is_held(string $job): bool
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streams a temporary/lock file; WP_Filesystem has no stream or flock API.
        $lock = @fopen(self::path($job), 'rb');
        if ($lock === false) {
            return false;
        }

        try {
            return !flock($lock, LOCK_SH | LOCK_NB, $busy) && (bool)$busy;
        }
        finally {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes a stream opened with fopen(); WP_Filesystem has no stream API.
            fclose($lock);
        }
    }

    private static function path(string $job): string
    {
        global $wpdb;

        return WP_CONTENT_DIR . '/.wps-cron-locks/' . md5(DB_NAME . ':' . $wpdb->prefix . ':' . $job) . '.lock';
    }
}
