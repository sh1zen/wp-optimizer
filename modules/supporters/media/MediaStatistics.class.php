<?php
/**
 * Media statistics.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

namespace WPOptimizer\modules\supporters;

use WPS\core\CronLock;

/** Share library counts and saved-byte totals between the two admin reports. */
final class MediaStatistics
{
    private const COUNTS = 'wpopt_media_library_counts';
    private const REVISION = 'wpopt_media_library_revision';
    private const MIME_PATTERN = '%image%';
    private const BATCH_SIZE = 500;
    private const COUNT_TTL = 300;

    /**
     * Register the hooks.
     *
     * @return void
     */
    public static function register(): void
    {
        add_action('add_attachment', [self::class, 'invalidate_counts']);
        add_action('attachment_updated', [self::class, 'post_changed'], 10, 3);
        add_action('post_updated', [self::class, 'post_changed'], 10, 3);
        $old_deletions = [];
        add_action('delete_attachment', static function ($id, $post = null) use (&$old_deletions): void {
            global $wpdb;
            if (null === $post) {
                $old_deletions[$wpdb->posts][$id] = true;
            }
        }, 10, 2);
        add_action('deleted_post', static function ($id, $post = null) use (&$old_deletions): void {
            global $wpdb;
            if (($post && 'attachment' === $post->post_type) || isset($old_deletions[$wpdb->posts][$id])) {
                unset($old_deletions[$wpdb->posts][$id]);
                self::invalidate_counts();
            }
        }, 10, 2);
    }

    /**
     * Invalidate only fields that can affect the library predicate.
     *
     * @param mixed $id Id.
     *
     * @param mixed $after After.
     *
     * @param mixed $before Before.
     */
    public static function post_changed($id, $after, $before): void
    {
        if (('attachment' === $before->post_type || 'attachment' === $after->post_type)
            && ($before->post_type !== $after->post_type || $before->post_mime_type !== $after->post_mime_type)) {
            self::invalidate_counts();
        }
    }

    /** Publish a revision so an in-flight refresh cannot make an old count current. */
    public static function invalidate_counts(): void
    {
        update_option(self::REVISION, wp_generate_uuid4(), false);
        delete_transient(self::COUNTS);
    }

    /** Remove the site's report cache with the plugin's other stored data. */
    public static function uninstall(): void
    {
        delete_option(self::REVISION);
        delete_transient(self::COUNTS);
    }

    /**
     * Library counts.
     *
     * @return array
     */
    public static function library_counts(): array
    {
        global $wpdb;

        $cursor = absint(wps('wpopt')->options->get('last_scanned_postID', 'scan_media', 'media', 0));
        $revision = get_option(self::REVISION, '');
        $cached = get_transient(self::COUNTS);
        $predicate = "FROM $wpdb->posts WHERE post_type = 'attachment' AND post_mime_type LIKE %s";

        if (is_array($cached) && $cached['revision'] === $revision && $cached['expires'] > time()) {
            $expires = $cached['expires'];
            $total = $cached['total'];
            if ($cursor === $cached['cursor']) {
                return [$total, $cached['processed']];
            }
            $lower = min($cursor, $cached['cursor']);
            $upper = max($cursor, $cached['cursor']);
            $processed = 0;
            if ($cursor) {
                $difference = (int)$wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) $predicate AND ID > %d AND ID <= %d", self::MIME_PATTERN, $lower, $upper
                ));
                $processed = max(0, $cached['processed'] + ($cursor > $cached['cursor'] ? $difference : -$difference));
            }
        }
        else {
            $expires = time() + self::COUNT_TTL;
            $row = $wpdb->get_row($wpdb->prepare(
                "SELECT COUNT(*) AS total, COUNT(CASE WHEN ID <= %d THEN 1 END) AS processed $predicate",
                $cursor, self::MIME_PATTERN
            ), ARRAY_A);
            $total = (int)($row['total'] ?? 0);
            $processed = (int)($row['processed'] ?? 0);
        }

        $ttl = $expires - time();
        if (!$wpdb->last_error && $ttl > 0) {
            set_transient(self::COUNTS, compact('revision', 'cursor', 'total', 'processed', 'expires'), $ttl);
        }
        return [$total, $processed];
    }

    /**
     * Read the report or roll the Media panel's pending rows into its existing checkpoint.
     *
     * @param bool $consolidate Consolidate.
     */
    public static function sizes(bool $consolidate = false): array
    {
        $totals = [0, 0, 0];
        $read = static function (bool $write) use (&$totals): bool {
            global $wpdb;

            $options = wps('wpopt')->options;
            $totals = $options->get('size_prevsize', 'stats', 'media', [0, 0, 0], false);
            [$size, $previous, $last_id] = $totals;
            $last_id = absint($last_id);
            $where = "FROM " . $options->table_name() . " WHERE item = 'optimized_images' AND context = 'media'";
            $upper = (int)$wpdb->get_var("SELECT MAX(id) $where");
            if ($wpdb->last_error) {
                return false;
            }

            $limit = $write ? PHP_INT_MAX : 10000;
            $id = $last_id;
            while ($id < $upper && $limit > 0) {
                $batch = min($limit, self::BATCH_SIZE);
                $rows = $wpdb->get_results($wpdb->prepare(
                    "SELECT id, value $where AND id > %d AND id <= %d ORDER BY id LIMIT %d", $id, $upper, $batch
                ), ARRAY_A);
                if ($wpdb->last_error) {
                    return false;
                }
                if (!$rows) {
                    break;
                }
                foreach ($rows as $row) {
                    $value = maybe_unserialize($row['value']);
                    if (is_array($value)) {
                        $size += absint($value['size'] ?? 0);
                        $previous += absint($value['prev_size'] ?? 0);
                    }
                    $id = (int)$row['id'];
                }
                $limit -= count($rows);
            }

            $totals = [$size, $previous, $id];
            if (!$write || !$upper) {
                return true;
            }
            if ($id !== $last_id && !$options->upsert('size_prevsize', 'stats', $totals, 'media')) {
                return false;
            }
            $options->remove_through_id('media', 'optimized_images', $id);
            return !$wpdb->last_error;
        };

        // A dashboard read cannot race a consolidation deleting the rows it needs.
        $ran = false;
        CronLock::run('wpopt:media-stats', static function () use ($read, $consolidate, &$ran): bool {
            $ran = true;
            return $read($consolidate);
        }, 1);
        if (!$ran) {
            $read(false);
        }
        return $totals;
    }

    /**
     * Reset sizes.
     *
     * @return bool
     */
    public static function reset_sizes(): bool
    {
        return CronLock::run('wpopt:media-stats', static function (): bool {
            global $wpdb;
            wps('wpopt')->options->remove_all('media', 'stats');
            return !$wpdb->last_error;
        }, 10);
    }
}
