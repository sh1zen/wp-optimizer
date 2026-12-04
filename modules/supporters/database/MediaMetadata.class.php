<?php
/**
 * Reversible storage for the two WordPress media metadata keys.
 *
 * @package WPOptimizer
 */

namespace WPOptimizer\modules\supporters;

/**
 * Media metadata class.
 */
class MediaMetadata
{
    const STATE_OPTION = 'wpopt_media_metadata_enabled';
    const META_TYPE = 'wpopt_media';
    const KEYS = ['_wp_attached_file', '_wp_attachment_metadata'];
    const MIGRATION_OPTION = 'wpopt_media_metadata_migration';
    const MIGRATION_HOOK = 'wpopt_migrate_media_metadata';
    private const BATCH_SIZE = 128;
    private const BATCHES_PER_RUN = 8;
    private const MEDIA_KEYS_SQL = "('_wp_attached_file', '_wp_attachment_metadata')";
    private const PROJECTION_CACHE = 'wpopt_media_row';

    /**
     * Instance.
     *
     * @var self|null
     */
    private static ?self $instance = null;
    /**
     * Writing.
     *
     * @var bool
     */
    private bool $writing = false;
    /**
     * Write ids.
     *
     * @var array
     */
    private array $write_ids = [];
    /**
     * Passthrough.
     *
     * @var bool
     */
    private bool $passthrough = false;

    /**
     * Bootstrap.
     *
     * @return self
     */
    public static function bootstrap(): self
    {
        if (self::$instance) {
            return self::$instance;
        }
        $self = self::$instance = new self();
        // Register independently of the Database module: stored media must remain
        // available in REST, cron, AJAX and when that module is hidden/disabled.
        add_filter('get_post_metadata', [$self, 'get'], 1, 5);
        add_filter('update_post_metadata_cache', [$self, 'prime_projection'], 100, 2);
        add_filter('add_post_metadata', [$self, 'add'], 1, 5);
        add_filter('update_post_metadata', [$self, 'update'], 1, 5);
        add_filter('delete_post_metadata', [$self, 'delete'], 1, 5);
        add_filter('get_post_metadata_by_mid', [$self, 'get_by_mid'], 1, 2);
        add_filter('update_post_metadata_by_mid', [$self, 'update_by_mid'], 1, 4);
        add_filter('delete_post_metadata_by_mid', [$self, 'delete_by_mid'], 1, 2);
        add_filter('xmli_fast_add_postmeta', [$self, 'import'], 1, 2);
        add_filter('pre_attachment_url_to_postid', [$self, 'attachment_url'], 20, 2);
        add_filter('attachment_url_to_postid', [$self, 'attachment_url'], 20, 2);
        add_filter('attachment_path_to_postid', [$self, 'attachment_path'], 20, 2);
        add_action('before_delete_post', [$self, 'delete_object']);
        // Core captures the attachment's file paths before this action.
        add_action('delete_attachment', [$self, 'delete_object'], 100);
        add_action('switch_blog', [$self, 'register_table']);
        add_action('init', [$self, 'ensure_migration_scheduled']);
        add_action(self::MIGRATION_HOOK, [$self, 'run_migration']);
        add_filter('add_wpopt_media_metadata', [$self, 'allocate_id'], 10, 5);
        foreach (['add', 'added', 'update', 'updated', 'delete', 'deleted'] as $event) {
            add_action("{$event}_wpopt_media_meta", function (...$args) use ($event) {
                do_action("{$event}_post_meta", ...$args);
                if ('update' === $event || 'updated' === $event) {
                    $args[3] = maybe_serialize($args[3]);
                    do_action("{$event}_postmeta", ...$args);
                }
                if ('delete' === $event || 'deleted' === $event) {
                    do_action("{$event}_postmeta", $args[0]);
                }
            }, 10, 4);
        }
        $self->register_table();
        return $self;
    }

    /**
     * Table.
     *
     * @param string $suffix Suffix.
     * @return string
     */
    private function table(string $suffix): string
    {
        global $wpdb;
        $name = $wpdb->prefix . $suffix;
        // MySQL identifiers are limited to 64 characters. Keep journal names
        // distinct even when a valid site prefix leaves little room for a suffix.
        if ('wpopt_media_postmeta' === $suffix && strlen($name) > 64) {
            return substr($wpdb->prefix, 0, 64 - 17 - strlen($suffix)) . substr(md5($wpdb->prefix), 0, 16) . '_' . $suffix;
        }
        return $name;
    }

    /**
     * Quote.
     *
     * @param string $name Name.
     * @return string
     */
    private function quote(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }

    /**
     * Register table.
     *
     * @return void
     */
    public function register_table(): void
    {
        global $wpdb;
        $wpdb->wpopt_mediameta = $this->table('wpopt_media_postmeta');
    }

    /**
     * Enabled.
     *
     * @return bool
     */
    public function enabled(): bool
    {
        return (bool)get_option(self::STATE_OPTION, false);
    }

    /**
     * Managed.
     *
     * @return bool
     */
    public function managed(): bool
    {
        // Storage routing starts after a mode has been explicitly saved.
        return get_option(self::STATE_OPTION, null) !== null;
    }

    /**
     * Migrating.
     *
     * @return bool
     */
    public function migrating(): bool
    {
        return (bool)get_option(self::MIGRATION_OPTION, false);
    }

    /**
     * Routes optimized metadata.
     *
     * @return bool
     */
    private function routes_optimized_metadata(): bool
    {
        return $this->enabled() || $this->migrating();
    }

    /**
     * Read routing directly, optionally holding its mode row for the transaction.
     *
     * @param string $lock Lock.
     * @throws \RuntimeException If the operation cannot be completed.
     */
    private function database_enabled(string $lock = ''): ?bool
    {
        global $wpdb;
        $mode = $wpdb->get_var($wpdb->prepare(
            'SELECT option_value FROM ' . $this->quote($wpdb->options) . ' WHERE option_name = %s' . ($lock ?: ' LOCK IN SHARE MODE'),
            self::STATE_OPTION
        ));
        if ($wpdb->last_error || ('' !== $lock && null === $mode)) {
            throw new \RuntimeException('Could not read the media metadata storage mode.');
        }
        return null === $mode ? null : '1' === $mode;
    }

    /**
     * Query.
     *
     * @param string $sql Sql.
     * @return int
     * @throws \RuntimeException If the operation cannot be completed.
     */
    private function query(string $sql): int
    {
        global $wpdb;
        $result = $wpdb->query($sql);
        if (false === $result) {
            throw new \RuntimeException(__('The media metadata transaction could not be completed.', 'wp-optimizer'));
        }
        return (int)$result;
    }

    /**
     * Uncached.
     *
     * @param callable $callback Callback.
     * @return mixed
     */
    private function uncached(callable $callback)
    {
        global $wpdb;
        return $wpdb instanceof \WPOPT_DB ? $wpdb->without_cached_reads($callback) : $callback();
    }

    /**
     * Keep reads on this connection and prevent reconnects from replaying a write after rollback.
     *
     * @param callable $callback Callback.
     */
    private function transaction(callable $callback)
    {
        global $wpdb;
        return $this->uncached(function () use ($wpdb, $callback) {
            $retries = $wpdb->reconnect_retries;
            $wpdb->reconnect_retries = 0;
            try {
                $this->query('START TRANSACTION');
                $result = $callback();
                $this->query('COMMIT');
                return $result;
            }
            catch (\Throwable $error) {
                $wpdb->query('ROLLBACK');
                throw $error;
            }
            finally {
                $wpdb->reconnect_retries = $retries;
            }
        });
    }

    /**
     * Serialize schema preparation and mode changes. Ordinary writes use row locks.
     *
     * @param callable $callback Callback.
     * @throws \RuntimeException If the operation cannot be completed.
     */
    private function lock_migration(callable $callback)
    {
        global $wpdb;
        if ($this->writing) {
            throw new \RuntimeException('Cannot switch media storage during a metadata write.');
        }
        $name = 'wpopt_media_' . md5(DB_NAME . ':' . $wpdb->prefix);
        if ((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 2)', $name)) !== 1) {
            throw new \RuntimeException(__('Another media migration is running. Please try again when it finishes.', 'wp-optimizer'));
        }
        try {
            return $callback();
        }
        finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
        }
    }

    /**
     * Exists.
     *
     * @param string $table Table.
     * @return bool
     */
    private function exists(string $table): bool
    {
        global $wpdb;
        return (bool)$wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = %s', $table
        ));
    }

    /**
     * Prepare tables.
     *
     * @return void
     * @throws \RuntimeException If the operation cannot be completed.
     */
    private function prepare_tables(): void
    {
        global $wpdb;
        $media = $this->quote($this->table('media_metadata'));
        // Do not use dbDelta: it can alter an existing table's columns/indexes.
        if (!$this->exists($this->table('media_metadata'))) {
            $this->query("CREATE TABLE $media (
                meta_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                object_id BIGINT UNSIGNED NOT NULL,
                _wp_attached_file VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                _wp_attachment_metadata LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                PRIMARY KEY (meta_id), UNIQUE KEY idx_meta (object_id) USING BTREE
            ) ENGINE=InnoDB " . $wpdb->get_charset_collate());
        }
        $columns = $wpdb->get_results("SHOW COLUMNS FROM $media", OBJECT_K);
        $indexes = $wpdb->get_results("SHOW INDEX FROM $media", ARRAY_A);
        $unique = [];
        foreach ($indexes as $index) {
            if (!(int)$index['Non_unique']) {
                $unique[$index['Key_name']][] = $index['Column_name'];
            }
        }
        if (!isset($columns['meta_id'], $columns['object_id'], $columns[self::KEYS[0]], $columns[self::KEYS[1]]) ||
            !in_array(['object_id'], $unique, true)) {
            throw new \RuntimeException(__('The existing media metadata table has an incompatible schema. Its structure was left unchanged.', 'wp-optimizer'));
        }
        $journal = $this->quote($this->table('wpopt_media_postmeta'));
        // A separate journal preserves duplicate keys and original postmeta IDs;
        // those cannot be represented by the existing wide media table alone.
        $this->query("CREATE TABLE IF NOT EXISTS $journal (
            meta_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            wpopt_media_id BIGINT UNSIGNED NOT NULL,
            meta_key VARCHAR(255) DEFAULT NULL,
            meta_value LONGTEXT DEFAULT NULL,
            PRIMARY KEY (meta_id), KEY object_key (wpopt_media_id, meta_key(191))
        ) ENGINE=InnoDB " . $wpdb->get_charset_collate());
        foreach ([$wpdb->postmeta, $wpdb->options, $this->table('media_metadata'), $this->table('wpopt_media_postmeta')] as $table) {
            $engine = $wpdb->get_var($wpdb->prepare(
                'SELECT ENGINE FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = %s', $table
            ));
            if (strcasecmp((string)$engine, 'InnoDB') !== 0) {
                throw new \RuntimeException(__('Media optimization requires InnoDB tables for safe rollback. No existing table was changed.', 'wp-optimizer'));
            }
        }
    }

    /**
     * Save the requested direction and queue a worker without moving library rows.
     *
     * @param bool $enabled Enabled.
     */
    public function set_enabled(bool $enabled): void
    {
        $this->lock_migration(function () use ($enabled) { $this->request_migration($enabled, true); });
    }

    /**
     * Request migration.
     *
     * @param bool $enabled Enabled.
     * @param bool $schedule Schedule.
     * @return void
     * @throws \RuntimeException If the media optimization state cannot be saved.
     * @throws \Throwable Re-thrown after the migration state is rolled back.
     */
    private function request_migration(bool $enabled, bool $schedule): void
    {
        global $wpdb;
        $was_enabled = $this->database_enabled();
        if ($was_enabled === $enabled) {
            return;
        }
        $has_media = $enabled || $was_enabled || $this->exists($this->table('media_metadata'));
        $this->check_read();
        if (!$has_media) {
            update_option(self::STATE_OPTION, '0', false);
            if (!$this->managed()) {
                throw new \RuntimeException(__('Could not save the media optimization state.', 'wp-optimizer'));
            }
        } else {
            $this->register_table();
            $this->prepare_tables();
            if ($schedule) { $this->schedule_migration(); }
            $initialized = !$this->managed() && add_option(self::STATE_OPTION, '0', '', false);
            try {
                $this->transaction(function () use ($wpdb, $enabled) {
                    $this->database_enabled(' FOR UPDATE');
                    $job = 'pending';
                    if ($enabled) {
                        // Walk existing projections once to adopt any legacy values that have no journal row.
                        $media = $this->quote($this->table('media_metadata'));
                        $last = (int)$wpdb->get_var("SELECT MAX(object_id) FROM $media");
                        $this->check_read();
                        if ($last > 0) { $job = "legacy:0:$last"; }
                    }
                    $this->save_option(self::MIGRATION_OPTION, $job);
                    $this->save_option(self::STATE_OPTION, $enabled ? '1' : '0');
                });
            }
            catch (\Throwable $error) {
                if ($initialized) { delete_option(self::STATE_OPTION); }
                throw $error;
            }
            finally {
                $this->invalidate_options();
            }
            if ($wpdb instanceof \WPOPT_DB) {
                $wpdb->invalidate_committed_tables([$wpdb->options]);
                $this->invalidate_options();
            }
        }
        do_action('wpopt_media_metadata_state_changed', $enabled);
    }

    /** A pending option also recovers a job if WordPress loses its scheduled event. */
    public function ensure_migration_scheduled(): void
    {
        if ($this->migrating()) {
            try {
                $this->schedule_migration();
            }
            catch (\Throwable $error) {
                wps_log($error->getMessage(), 'cron', 'error');
            }
        }
    }

    /**
     * Schedule migration.
     *
     * @return void
     * @throws \RuntimeException If the operation cannot be completed.
     */
    private function schedule_migration(): void
    {
        if (!wp_next_scheduled(self::MIGRATION_HOOK) &&
            !wp_schedule_single_event(time() + 10, self::MIGRATION_HOOK) &&
            !wp_next_scheduled(self::MIGRATION_HOOK)) {
            throw new \RuntimeException(__('Could not schedule media metadata migration.', 'wp-optimizer'));
        }
    }

    /** Schedule the retry before starting, so process termination can leave the job runnable. */
    public function run_migration(): void
    {
        try {
            if ($this->database_job() === '') { return; }
            $this->schedule_migration();
            $deadline = microtime(true) + 5;
            for ($batch = 0; $batch < self::BATCHES_PER_RUN; $batch++) {
                $more = $this->lock_migration(function (): bool { return $this->migration_batch(); });
                if (!$more || microtime(true) >= $deadline) { break; }
            }
        }
        catch (\Throwable $error) {
            wps_log($error->getMessage(), 'cron', 'error');
        }
    }

    /** WordPress needs native metadata before it stops loading the plugin. */
    public function restore_before_deactivation(): void
    {
        $this->lock_migration(function () {
            $this->request_migration(false, false);
            // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedWhile -- The loop condition does the work: it runs batches until none is left.
            while ($this->migration_batch()) {
                // Each successful batch survives interruptions of the deactivation request.
            }
            wp_clear_scheduled_hook(self::MIGRATION_HOOK);
        });
    }

    /**
     * Check read.
     *
     * @return void
     * @throws \RuntimeException If the operation cannot be completed.
     */
    private function check_read(): void
    {
        global $wpdb;
        if ($wpdb->last_error) {
            throw new \RuntimeException(__('Could not read media metadata migration data.', 'wp-optimizer'));
        }
    }

    /**
     * Database job.
     *
     * @return string
     */
    private function database_job(): string
    {
        global $wpdb;
        $job = $wpdb->get_var($wpdb->prepare('SELECT option_value FROM ' . $this->quote($wpdb->options) .
            ' WHERE option_name = %s LOCK IN SHARE MODE', self::MIGRATION_OPTION));
        $this->check_read();
        return (string)$job;
    }

    /**
     * Save option.
     *
     * @param string $name Name.
     * @param string $value Value.
     * @return void
     */
    private function save_option(string $name, string $value): void
    {
        global $wpdb;
        $this->query($wpdb->prepare('INSERT INTO ' . $this->quote($wpdb->options) .
            ' (option_name, option_value, autoload) VALUES (%s, %s, %s)
             ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)', $name, $value, 'no'));
    }

    /**
     * Invalidate options.
     *
     * @return void
     */
    private function invalidate_options(): void
    {
        foreach ([self::STATE_OPTION, self::MIGRATION_OPTION, 'notoptions', 'alloptions'] as $name) {
            wp_cache_delete($name, 'options');
        }
    }

    /** Copy and remove each source in one transaction while metadata writers wait on the mode row. */
    private function migration_batch(): bool
    {
        global $wpdb;
        $ids = [];
        try {
            $more = $this->transaction(function () use ($wpdb, &$ids): bool {
                $enabled = $this->database_enabled(' FOR UPDATE');
                // A queued callback has no saved direction or payload of its own.
                $job = $this->database_job();
                if ('' === $job) {
                    return false;
                }
                $this->register_table();
                $media = $this->quote($this->table('media_metadata'));
                $journal = $this->quote($wpdb->wpopt_mediameta);
                $postmeta = $this->quote($wpdb->postmeta);
                $limit = self::BATCH_SIZE;
                $next = $job;
                if (!$enabled) {
                    $ids = $wpdb->get_col("SELECT object_id FROM $media ORDER BY object_id LIMIT $limit");
                    $this->check_read();
                    if (!$ids) {
                        $ids = $wpdb->get_col("SELECT wpopt_media_id FROM $journal ORDER BY wpopt_media_id LIMIT $limit");
                        $this->check_read();
                    }
                    if ($ids) {
                        $this->restore_objects($ids);
                    }
                } elseif ('pending' === $job) {
                    // The native source rows are the queue. Use WordPress's meta_key index.
                    $keys = self::MEDIA_KEYS_SQL;
                    $ids = $wpdb->get_col("SELECT post_id FROM $postmeta
                        WHERE meta_key IN $keys AND BINARY meta_key IN $keys LIMIT $limit");
                    $this->check_read();
                    if ($ids) {
                        $this->optimize_objects($ids);
                    }
                } elseif (preg_match('/^legacy:(\d+):(\d+)$/D', $job, $range)) {
                    $ids = $wpdb->get_col($wpdb->prepare("SELECT object_id FROM $media
                        WHERE object_id > %d AND object_id <= %d ORDER BY object_id LIMIT $limit", $range[1], $range[2]));
                    $this->check_read();
                    if ($ids) {
                        $this->optimize_objects($this->legacy_objects($ids));
                    }
                    $next = count($ids) === $limit ? 'legacy:' . end($ids) . ':' . $range[2] : 'pending';
                } else {
                    throw new \RuntimeException(__('Invalid media metadata migration checkpoint.', 'wp-optimizer'));
                }
                $complete = !$ids && $next === $job;
                if ($complete) {
                    $this->query($wpdb->prepare('DELETE FROM ' . $this->quote($wpdb->options) .
                        ' WHERE option_name = %s', self::MIGRATION_OPTION));
                } elseif ($job !== $next) {
                    $this->save_option(self::MIGRATION_OPTION, $next);
                }
                return !$complete;
            });
            if ($wpdb instanceof \WPOPT_DB) {
                $tables = $ids ? [$wpdb->postmeta, $wpdb->wpopt_mediameta, $this->table('media_metadata')] : [];
                if (!$more) { $tables[] = $wpdb->options; }
                $wpdb->invalidate_committed_tables($tables);
            }
            return $more;
        }
        finally {
            $this->invalidate_options();
            foreach (array_unique($ids) as $id) {
                $this->invalidate((int)$id);
            }
        }
    }

    /**
     * Legacy objects.
     *
     * @param array $ids Ids.
     * @return array
     */
    private function legacy_objects(array $ids): array
    {
        global $wpdb;
        $media = $this->quote($this->table('media_metadata'));
        $journal = $this->quote($wpdb->wpopt_mediameta);
        $objects = implode(', ', array_map('intval', $ids));
        $legacy = $wpdb->get_col("SELECT m.object_id FROM $media m WHERE m.object_id IN ($objects)
            AND (m._wp_attached_file IS NOT NULL OR m._wp_attachment_metadata IS NOT NULL)
            AND NOT EXISTS (SELECT 1 FROM $journal j WHERE j.wpopt_media_id = m.object_id)");
        $this->check_read();
        return $legacy;
    }

    /**
     * Adopt exact native rows and any compatible projection-only values.
     *
     * @param array $ids Ids.
     * @throws \RuntimeException If the operation cannot be completed.
     */
    private function optimize_objects(array $ids): void
    {
        if (!$ids) { return; }
        global $wpdb;
        $postmeta = $this->quote($wpdb->postmeta);
        $journal = $this->quote($wpdb->wpopt_mediameta);
        $media = $this->quote($this->table('media_metadata'));
        $objects = implode(', ', array_unique(array_map('intval', $ids)));
        $keys = self::MEDIA_KEYS_SQL;

        $this->query("INSERT INTO $journal (meta_id, wpopt_media_id, meta_key, meta_value)
            SELECT meta_id, post_id, meta_key, meta_value FROM $postmeta
            WHERE post_id IN ($objects) AND BINARY meta_key IN $keys ORDER BY meta_id FOR UPDATE");
        foreach (self::KEYS as $key) {
            $conflict = $wpdb->get_var("SELECT m.object_id FROM $media m INNER JOIN $journal j
                ON j.meta_id = (SELECT MIN(existing.meta_id) FROM $journal existing
                    WHERE existing.wpopt_media_id = m.object_id AND existing.meta_key = '$key')
                WHERE m.object_id IN ($objects) AND m.`$key` IS NOT NULL
                AND NOT (BINARY m.`$key` <=> BINARY j.meta_value) LIMIT 1");
            $this->check_read();
            if (null !== $conflict) {
                throw new \RuntimeException(__('Conflicting media metadata exists in both tables. Migration stopped without overwriting either copy.', 'wp-optimizer'));
            }
            // Use WordPress's sequence for IDs of legacy projection values.
            $this->query("INSERT INTO $postmeta (post_id, meta_key, meta_value)
                SELECT m.object_id, '$key', m.`$key` FROM $media m
                WHERE m.object_id IN ($objects) AND m.`$key` IS NOT NULL AND NOT EXISTS (SELECT 1 FROM $journal j
                    WHERE j.wpopt_media_id = m.object_id AND j.meta_key = '$key') FOR UPDATE");
            $this->query("INSERT INTO $journal (meta_id, wpopt_media_id, meta_key, meta_value)
                SELECT p.meta_id, p.post_id, p.meta_key, p.meta_value FROM $postmeta p
                WHERE p.post_id IN ($objects) AND BINARY p.meta_key = '$key' AND NOT EXISTS
                    (SELECT 1 FROM $journal j WHERE j.meta_id = p.meta_id)");
        }
        $long_filename = $wpdb->get_var("SELECT meta_id FROM $journal WHERE wpopt_media_id IN ($objects)
            AND meta_key = '_wp_attached_file' AND CHAR_LENGTH(meta_value) > 255 LIMIT 1");
        $this->check_read();
        if (null !== $long_filename) {
            throw new \RuntimeException(__('A media filename exceeds the existing table limit of 255 characters. No data was moved.', 'wp-optimizer'));
        }
        $this->query("INSERT INTO $media (object_id, _wp_attached_file, _wp_attachment_metadata)
            SELECT objects.wpopt_media_id, files.meta_value, metadata.meta_value
            FROM (SELECT DISTINCT wpopt_media_id FROM $journal WHERE wpopt_media_id IN ($objects)) objects
            LEFT JOIN $journal files ON files.meta_id = (SELECT MIN(f.meta_id) FROM $journal f
                WHERE f.wpopt_media_id = objects.wpopt_media_id AND f.meta_key = '_wp_attached_file')
            LEFT JOIN $journal metadata ON metadata.meta_id = (SELECT MIN(a.meta_id) FROM $journal a
                WHERE a.wpopt_media_id = objects.wpopt_media_id AND a.meta_key = '_wp_attachment_metadata')
            ON DUPLICATE KEY UPDATE _wp_attached_file = VALUES(_wp_attached_file),
                _wp_attachment_metadata = VALUES(_wp_attachment_metadata)");
        $this->query("DELETE p FROM $postmeta p INNER JOIN $journal j ON p.meta_id = j.meta_id
            AND p.post_id = j.wpopt_media_id AND BINARY p.meta_key = BINARY j.meta_key
            AND BINARY p.meta_value <=> BINARY j.meta_value WHERE j.wpopt_media_id IN ($objects)");
    }

    /**
     * Restore objects.
     *
     * @param array $ids Ids.
     * @return void
     */
    private function restore_objects(array $ids): void
    {
        global $wpdb;
        $postmeta = $this->quote($wpdb->postmeta);
        $journal = $this->quote($wpdb->wpopt_mediameta);
        $media = $this->quote($this->table('media_metadata'));
        $objects = implode(', ', array_unique(array_map('intval', $ids)));
        $this->optimize_objects($this->legacy_objects($ids));
        // A duplicate ID aborts the batch instead of overwriting a native row.
        $this->query("INSERT INTO $postmeta (meta_id, post_id, meta_key, meta_value)
            SELECT meta_id, wpopt_media_id, meta_key, meta_value FROM $journal
            WHERE wpopt_media_id IN ($objects) ORDER BY meta_id");
        $this->query("DELETE FROM $journal WHERE wpopt_media_id IN ($objects)");
        $this->query("DELETE FROM $media WHERE object_id IN ($objects)");
    }

    /**
     * Invalidate.
     *
     * @param int $id Id.
     * @return void
     */
    private function invalidate(int $id): void
    {
        wp_cache_delete($id, self::META_TYPE . '_meta');
        wp_cache_delete($id, 'post_meta');
        wp_cache_delete($id, self::PROJECTION_CACHE);
        do_action('wpopt_media_metadata_invalidated', $id);
    }

    /**
     * Project.
     *
     * @param int $id Id.
     * @return void
     * @throws \RuntimeException If the operation cannot be completed.
     */
    private function project(int $id): void
    {
        global $wpdb;
        wp_cache_delete($id, self::META_TYPE . '_meta');
        $values = get_metadata_raw(self::META_TYPE, $id) ?: [];
        if (!$values) {
            if ($wpdb->delete($this->table('media_metadata'), ['object_id' => $id]) === false) {
                throw new \RuntimeException(__('Could not remove media metadata. The operation was rolled back.', 'wp-optimizer'));
            }
            $this->invalidate($id);
            return;
        }
        $fields = [];
        foreach (self::KEYS as $key) {
            $fields[$key] = $values[$key][0] ?? null;
        }
        if (null !== $fields['_wp_attached_file'] && preg_match_all('/./us', $fields['_wp_attached_file']) > 255) {
            // Preserve the media projection's filename length contract.
            throw new \RuntimeException(__('A media filename exceeds the existing table limit of 255 characters. No data was moved.', 'wp-optimizer'));
        }
        $media = $this->table('media_metadata');
        if ($wpdb->get_var($wpdb->prepare('SELECT meta_id FROM ' . $this->quote($media) . ' WHERE object_id = %d', $id))) {
            $result = $wpdb->update($media, $fields, ['object_id' => $id]);
        }
        else {
            $result = $wpdb->insert($media, ['object_id' => $id] + $fields);
        }
        if (false === $result) {
            throw new \RuntimeException(__('Could not store media metadata. The operation was rolled back.', 'wp-optimizer'));
        }
        $this->invalidate($id);
    }

    /**
     * Fetch both projected values and cache absent rows as empty arrays.
     *
     * @param array $ids Ids.
     */
    private function projection_rows(array $ids): ?array
    {
        global $wpdb;
        $placeholders = implode(', ', array_fill(0, count($ids), '%d'));
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT object_id, _wp_attached_file, _wp_attachment_metadata FROM ' .
            $this->quote($this->table('media_metadata')) . " WHERE object_id IN ($placeholders)", $ids
        ), ARRAY_A);
        if ($wpdb->last_error) { return null; }
        return array_column($rows, null, 'object_id') + array_fill_keys($ids, []);
    }

    /**
     * Prime the projection alongside WordPress's ordinary multi-post cache warming.
     *
     * @param mixed $check Check.
     *
     * @param array $ids Ids.
     */
    public function prime_projection($check, array $ids)
    {
        if (null !== $check || $this->writing || count($ids) < 2 || !$this->enabled() || $this->migrating()) { return $check; }
        foreach (array_chunk(array_unique($ids), 128) as $batch) {
            $posts = $this->cached_values($batch, 'posts');
            $candidates = array_keys(array_filter($posts, static function ($post) {
                return false === $post || 'attachment' === ($post->post_type ?? '');
            }));
            if (!$candidates) { continue; }
            $missing = array_keys($this->cached_values($candidates, self::PROJECTION_CACHE), false, true);
            if (!$missing) { continue; }
            foreach ($this->projection_rows($missing) ?? [] as $id => $row) {
                wp_cache_add($id, $row, self::PROJECTION_CACHE);
            }
        }
        return $check;
    }

    /**
     * WordPress versions before 5.5 expose only single-key cache reads.
     *
     * @param array  $ids Ids.
     *
     * @param string $group Group.
     */
    private function cached_values(array $ids, string $group): array
    {
        if (function_exists('wp_cache_get_multiple')) { return wp_cache_get_multiple($ids, $group); }
        $values = [];
        foreach ($ids as $id) { $values[$id] = wp_cache_get($id, $group); }
        return $values;
    }

    /**
     * Get the value.
     *
     * @param mixed  $raw Raw.
     * @param mixed  $id Id.
     * @param mixed  $key Key.
     * @param mixed  $single Single.
     * @param string $type Type.
     * @return mixed
     */
    public function get($raw, $id, $key, $single, $type = 'post')
    {
        if (null !== $raw || $this->passthrough || !$this->routes_optimized_metadata() ||
            ('' !== $key && !in_array($key, self::KEYS, true))) {
            return $raw;
        }
        $this->register_table();
        if ($this->migrating()) {
            return $this->get_during_migration((int)$id, $key, $single);
        }
        if ('' !== $key && $single) {
            $row = $this->writing ? false : wp_cache_get($id, self::PROJECTION_CACHE);
            if (false === $row) {
                $row = $this->projection_rows([$id])[$id] ?? null;
                if (!$this->writing && null !== $row) { wp_cache_add($id, $row, self::PROJECTION_CACHE); }
            }
            // Core unwraps index zero, including arrays, false and empty strings.
            return isset($row[$key]) ? [maybe_unserialize($row[$key])] : null;
        }
        $values = get_metadata_raw(self::META_TYPE, $id, $key, false);
        if ('' !== $key) {
            return $values;
        }
        $original = $this->native(static function () use ($id) { return get_metadata_raw('post', $id) ?: []; });
        return array_merge($original, $values ?: []);
    }

    /**
     * Read both locations in one snapshot while ownership can change between requests.
     *
     * @param int    $id Id.
     *
     * @param string $key Key.
     *
     * @param bool   $single Single.
     */
    private function get_during_migration(int $id, string $key, bool $single)
    {
        global $wpdb;
        $postmeta = $this->quote($wpdb->postmeta);
        $journal = $this->quote($wpdb->wpopt_mediameta);
        $media = $this->quote($this->table('media_metadata'));
        $keys = '' === $key ? self::MEDIA_KEYS_SQL : "('$key')";
        $fields = 'meta_id, CAST(meta_key AS BINARY) AS meta_key, CAST(meta_value AS BINARY) AS meta_value';
        $sources = ["SELECT $fields FROM $postmeta WHERE post_id = $id AND BINARY meta_key IN $keys",
            "SELECT $fields FROM $journal WHERE wpopt_media_id = $id AND BINARY meta_key IN $keys"];
        foreach ('' === $key ? self::KEYS : [$key] as $field) {
            $sources[] = "SELECT 0, '$field', CAST(m.`$field` AS BINARY) FROM $media m WHERE m.object_id = $id AND m.`$field` IS NOT NULL
                AND NOT EXISTS (SELECT 1 FROM $journal j WHERE j.wpopt_media_id = $id)
                AND NOT EXISTS (SELECT 1 FROM $postmeta p WHERE p.post_id = $id AND BINARY p.meta_key = '$field')";
        }
        $sql = implode(' UNION ALL ', $sources) . ' ORDER BY meta_id' . ('' !== $key && $single ? ' LIMIT 1' : '');
        $rows = $this->uncached(static function () use ($wpdb, $sql) { return $wpdb->get_results($sql, ARRAY_A); });
        $this->check_read();
        if ('' !== $key) {
            return $rows ? array_map('maybe_unserialize', array_column($rows, 'meta_value')) : null;
        }
        $values = $this->native(static function () use ($id) { return get_metadata_raw('post', $id) ?: []; });
        foreach (self::KEYS as $field) { unset($values[$field]); }
        foreach ($rows as $row) { $values[$row['meta_key']][] = $row['meta_value']; }
        return $values;
    }

    /**
     * Native.
     *
     * @param callable $callback Callback.
     * @return mixed
     */
    private function native(callable $callback)
    {
        $passthrough = $this->passthrough;
        $this->passthrough = true;
        try { return $callback(); }
        finally { $this->passthrough = $passthrough; }
    }

    /**
     * Lock the unique projection row, creating it with empty values if needed.
     *
     * @param int $id Id.
     */
    private function lock_object(int $id): void
    {
        global $wpdb;
        $this->query($wpdb->prepare('INSERT INTO ' . $this->quote($this->table('media_metadata')) .
            ' (object_id) VALUES (%d) ON DUPLICATE KEY UPDATE object_id = VALUES(object_id)', $id));
        wp_cache_delete($id, self::META_TYPE . '_meta');
    }

    /**
     * Write.
     *
     * @param mixed    $raw Raw.
     * @param string   $key Key.
     * @param int|null $object_id Object id.
     * @param callable $callback Callback.
     * @param callable $fallback Fallback.
     * @return mixed
     */
    private function write($raw, string $key, ?int $object_id, callable $callback, callable $fallback)
    {
        if (null !== $raw || $this->passthrough || !$this->managed() || !in_array($key, self::KEYS, true)) {
            return $raw;
        }
        return $this->write_transaction($key, $object_id, function (bool $enabled, string $job) use ($object_id, $callback, $fallback) {
            if (null !== $object_id && !$enabled && ('' === $job || !$this->lock_restoring_object($object_id))) {
                $this->write_ids[$object_id] = true;
                return $this->native($fallback);
            }
            if (null === $object_id && !$enabled && '' === $job) {
                return $this->native($fallback);
            }
            $this->register_table();
            if (null !== $object_id) {
                $this->write_ids[$object_id] = true;
                if ($enabled) { $this->lock_object($object_id); }
                if ('' !== $job) { $this->optimize_objects($this->legacy_or_native_object($object_id, $enabled)); }
            }
            [$result, $ids] = $callback($job);
            foreach ($ids as $id) {
                $this->write_ids[$id] = true;
                $this->project((int)$id);
            }
            if (null === $object_id && '' !== $job) {
                $result = $this->native($fallback) || $result;
            }
            return $result;
        });
    }

    /**
     * A returned object stays native. A remaining object keeps its journal until its batch commits.
     *
     * @param int $id Id.
     */
    private function lock_restoring_object(int $id): bool
    {
        global $wpdb;
        $media = $this->quote($this->table('media_metadata'));
        $found = $wpdb->get_var($wpdb->prepare("SELECT object_id FROM $media WHERE object_id = %d FOR UPDATE", $id));
        $this->check_read();
        if (null !== $found) { return true; }
        $this->register_table();
        $journal = $this->quote($wpdb->wpopt_mediameta);
        $found = $wpdb->get_var($wpdb->prepare("SELECT meta_id FROM $journal WHERE wpopt_media_id = %d LIMIT 1 FOR UPDATE", $id));
        $this->check_read();
        return null !== $found;
    }

    /**
     * Legacy or native object.
     *
     * @param int  $id Id.
     * @param bool $enabled Enabled.
     * @return array
     */
    private function legacy_or_native_object(int $id, bool $enabled): array
    {
        global $wpdb;
        if ($enabled) {
            $postmeta = $this->quote($wpdb->postmeta);
            $keys = self::MEDIA_KEYS_SQL;
            $native = $wpdb->get_var($wpdb->prepare("SELECT meta_id FROM $postmeta WHERE post_id = %d AND BINARY meta_key IN $keys LIMIT 1 FOR UPDATE", $id));
            $this->check_read();
            if (null !== $native) { return [$id]; }
        }
        return $this->legacy_objects([$id]);
    }

    /**
     * Write transaction.
     *
     * @param string   $key Key.
     * @param int|null $object_id Object id.
     * @param callable $callback Callback.
     * @return mixed
     */
    private function write_transaction(string $key, ?int $object_id, callable $callback)
    {
        $write = function () use ($object_id, $callback) {
            $enabled = $this->database_enabled(null === $object_id ? ' FOR UPDATE' : ' LOCK IN SHARE MODE');
            return $callback($enabled, $this->database_job());
        };
        if ($this->writing) { return $write(); }
        $this->writing = true;
        try {
            return $this->transaction($write);
        }
        catch (\Throwable $error) {
            $failure = $error;
        }
        finally {
            $this->writing = false;
            $ids = array_keys($this->write_ids);
            $this->write_ids = [];
            foreach ($ids as $id) { $this->invalidate((int)$id); }
        }
        do_action('wpopt_media_metadata_write_failed', $object_id, $key, $failure);
        // False short-circuits Core and protects the selected storage mode.
        return false;
    }

    /**
     * Allocate id.
     *
     * @param mixed $raw Raw.
     * @param mixed $id Id.
     * @param mixed $key Key.
     * @param mixed $value Value.
     * @param mixed $unique Unique.
     * @return mixed
     */
    public function allocate_id($raw, $id, $key, $value, $unique)
    {
        if (null !== $raw) { return $raw; }
        if ($unique && metadata_exists(self::META_TYPE, $id, $key)) { return false; }
        do_action('add_wpopt_media_meta', $id, $key, $value);
        $mid = $this->store_raw((int)$id, $key, maybe_serialize($value));
        do_action('added_wpopt_media_meta', $mid, $id, $key, $value);
        return $mid;
    }

    /**
     * Store raw.
     *
     * @param int    $id Id.
     * @param string $key Key.
     * @param mixed  $value Value.
     * @return int
     * @throws \RuntimeException If the operation cannot be completed.
     */
    private function store_raw(int $id, string $key, $value): int
    {
        global $wpdb;
        // Reserve IDs from postmeta's sequence, so unrelated new post metadata
        // cannot collide with IDs retained in the reversible journal.
        if ($wpdb->insert($wpdb->postmeta, ['post_id' => $id, 'meta_key' => $key, 'meta_value' => $value]) === false) {
            throw new \RuntimeException('Could not reserve a metadata ID.');
        }
        $mid = (int)$wpdb->insert_id;
        if ($wpdb->insert($wpdb->wpopt_mediameta, ['meta_id' => $mid, 'wpopt_media_id' => $id, 'meta_key' => $key, 'meta_value' => $value]) === false ||
            $wpdb->delete($wpdb->postmeta, ['meta_id' => $mid]) === false) {
            throw new \RuntimeException('Could not preserve a metadata ID.');
        }
        $this->invalidate((int)$id);
        return $mid;
    }

    /**
     * Add an item.
     *
     * @param mixed $raw Raw.
     * @param mixed $id Id.
     * @param mixed $key Key.
     * @param mixed $value Value.
     * @param bool  $unique Unique.
     * @return mixed
     */
    public function add($raw, $id, $key, $value, $unique = false)
    {
        return $this->write($raw, $key, (int)$id, function () use ($id, $key, $value, $unique) {
            return [add_metadata(self::META_TYPE, $id, $key, wp_slash($value), $unique), [$id]];
        }, function () use ($id, $key, $value, $unique) {
            return add_metadata('post', $id, $key, wp_slash($value), $unique);
        });
    }

    /**
     * Update.
     *
     * @param mixed  $raw Raw.
     * @param mixed  $id Id.
     * @param mixed  $key Key.
     * @param mixed  $value Value.
     * @param string $previous Previous.
     * @return mixed
     */
    public function update($raw, $id, $key, $value, $previous = '')
    {
        return $this->write($raw, $key, (int)$id, function () use ($id, $key, $value, $previous) {
            return [update_metadata(self::META_TYPE, $id, $key, wp_slash($value), $previous), [$id]];
        }, function () use ($id, $key, $value, $previous) {
            return update_metadata('post', $id, $key, wp_slash($value), $previous);
        });
    }

    /**
     * Delete.
     *
     * @param mixed  $raw Raw.
     * @param mixed  $id Id.
     * @param mixed  $key Key.
     * @param string $value Value.
     * @param bool   $all All.
     * @return mixed
     */
    public function delete($raw, $id, $key, $value = '', $all = false)
    {
        return $this->write($raw, $key, $all ? null : (int)$id, function (string $job) use ($id, $key, $value, $all) {
            global $wpdb;
            if ($all && '' !== $job) { $this->adopt_legacy_for_deletion($key, $value); }
            $ids = $all ? $wpdb->get_col($wpdb->prepare('SELECT DISTINCT wpopt_media_id FROM ' . $this->quote($wpdb->wpopt_mediameta) . ' WHERE meta_key = %s', $key)) : [$id];
            return [delete_metadata(self::META_TYPE, $id, $key, wp_slash($value), $all), $ids];
        }, function () use ($id, $key, $value, $all) {
            return delete_metadata('post', $id, $key, wp_slash($value), $all);
        });
    }

    /**
     * Give matching legacy values WordPress metadata IDs before Core deletes them in bulk.
     *
     * @param string $key Key.
     *
     * @param mixed  $value Value.
     */
    private function adopt_legacy_for_deletion(string $key, $value): void
    {
        global $wpdb;
        $media = $this->quote($this->table('media_metadata'));
        $journal = $this->quote($wpdb->wpopt_mediameta);
        $value = maybe_serialize($value);
        $match = '' === $value || null === $value || false === $value ? '' : $wpdb->prepare(" AND m.`$key` = %s", $value);
        do {
            $ids = $wpdb->get_col("SELECT m.object_id FROM $media m WHERE m.`$key` IS NOT NULL $match
                AND NOT EXISTS (SELECT 1 FROM $journal j WHERE j.wpopt_media_id = m.object_id) LIMIT " . self::BATCH_SIZE);
            $this->check_read();
            $this->optimize_objects($ids);
        } while ($ids);
    }

    /**
     * Get by mid.
     *
     * @param mixed $raw Raw.
     * @param mixed $mid Mid.
     * @return mixed
     */
    public function get_by_mid($raw, $mid)
    {
        if (null !== $raw || $this->passthrough || !$this->routes_optimized_metadata()) { return $raw; }
        $this->register_table();
        if ($this->migrating()) {
            global $wpdb;
            $postmeta = $this->quote($wpdb->postmeta);
            $journal = $this->quote($wpdb->wpopt_mediameta);
            $keys = self::MEDIA_KEYS_SQL;
            $fields = 'CAST(meta_key AS BINARY) AS meta_key, CAST(meta_value AS BINARY) AS meta_value';
            $sql = $wpdb->prepare("SELECT meta_id, wpopt_media_id AS post_id, $fields FROM $journal WHERE meta_id = %d
                UNION ALL SELECT meta_id, post_id, $fields FROM $postmeta WHERE meta_id = %d AND BINARY meta_key IN $keys", $mid, $mid);
            $meta = $this->uncached(static function () use ($wpdb, $sql) { return $wpdb->get_row($sql); });
            $this->check_read();
            if ($meta) { $meta->meta_value = maybe_unserialize($meta->meta_value); }
            return $meta ?: $raw;
        }
        $meta = get_metadata_by_mid(self::META_TYPE, $mid);
        if (!$meta) { return $raw; }
        $meta->post_id = $meta->wpopt_media_id;
        unset($meta->wpopt_media_id);
        return $meta;
    }

    /**
     * Update by mid.
     *
     * @param mixed $raw Raw.
     * @param mixed $mid Mid.
     * @param mixed $value Value.
     * @param bool  $key Key.
     * @return mixed
     */
    public function update_by_mid($raw, $mid, $value, $key = false)
    {
        // Renaming out of the optimized keys must return that row to postmeta.
        return $this->write_by_mid($raw, $mid, function ($meta) use ($mid, $value, $key) {
            global $wpdb;
            $new_key = false === $key ? $meta->meta_key : $key;
            if (!is_string($new_key)) { return [false, []]; }
            $value = sanitize_meta($new_key, $value, 'post', get_object_subtype('post', $meta->post_id));
            $result = update_metadata_by_mid(self::META_TYPE, $mid, $value, $key);
            if ($result && !in_array($new_key, self::KEYS, true)) {
                $this->query($wpdb->prepare('INSERT INTO ' . $this->quote($wpdb->postmeta) .
                    ' (meta_id, post_id, meta_key, meta_value) VALUES (%d, %d, %s, %s)', $mid, $meta->post_id, $new_key, maybe_serialize($value)));
                $this->query($wpdb->prepare('DELETE FROM ' . $this->quote($wpdb->wpopt_mediameta) . ' WHERE meta_id = %d', $mid));
            }
            return [$result, [$meta->post_id]];
        }, static function () use ($mid, $value, $key) { return update_metadata_by_mid('post', $mid, $value, $key); });
    }

    /**
     * Delete by mid.
     *
     * @param mixed $raw Raw.
     * @param mixed $mid Mid.
     * @return mixed
     */
    public function delete_by_mid($raw, $mid)
    {
        return $this->write_by_mid($raw, $mid, static function ($meta) use ($mid) {
            return [delete_metadata_by_mid(self::META_TYPE, $mid), [$meta->post_id]];
        }, static function () use ($mid) { return delete_metadata_by_mid('post', $mid); });
    }

    /**
     * Resolve the metadata ID under the mode lock, then use its current owner.
     *
     * @param mixed    $raw Raw.
     *
     * @param mixed    $mid Mid.
     *
     * @param callable $callback Callback.
     *
     * @param callable $fallback Fallback.
     */
    private function write_by_mid($raw, $mid, callable $callback, callable $fallback)
    {
        if (null !== $raw || $this->passthrough || !$this->managed()) { return $raw; }
        return $this->write_transaction('', null, function (bool $enabled, string $job) use ($mid, $callback, $fallback) {
            if (!$enabled && '' === $job) { return null; }
            $this->register_table();
            $meta = get_metadata_by_mid(self::META_TYPE, $mid);
            if (!$meta) {
                $native = $this->native(static function () use ($mid) { return get_metadata_by_mid('post', $mid); });
                if (!$native || !in_array($native->meta_key, self::KEYS, true)) { return null; }
                $this->write_ids[$native->post_id] = true;
                return $this->native($fallback);
            }
            $meta->post_id = (int)$meta->wpopt_media_id;
            return $this->write(null, $meta->meta_key, $meta->post_id, static function () use ($meta, $callback) {
                return $callback($meta);
            }, $fallback);
        });
    }

    /**
     * Import.
     *
     * @param mixed $metadata Metadata.
     * @param mixed $id Id.
     * @return mixed
     * @throws \RuntimeException If the operation cannot be completed.
     */
    public function import($metadata, $id)
    {
        if (!$this->routes_optimized_metadata()) { return $metadata; }
        foreach (self::KEYS as $key) {
            if (array_key_exists($key, $metadata)) {
                if ($this->update(null, $id, $key, $metadata[$key]) === false &&
                    get_metadata('post', $id, $key, true) !== $metadata[$key]) {
                    throw new \RuntimeException('Could not import media metadata.');
                }
                unset($metadata[$key]);
            }
        }
        return $metadata;
    }

    /**
     * Attachment url.
     *
     * @param mixed $raw Raw.
     * @param mixed $url Url.
     * @return mixed
     */
    public function attachment_url($raw, $url)
    {
        if ($raw || !$this->routes_optimized_metadata()) { return $raw; }
        $uploads = wp_get_upload_dir();
        $base = wp_parse_url($uploads['baseurl']);
        $target = wp_parse_url($url);
        if (!$base || !$target || ($base['host'] ?? '') !== ($target['host'] ?? '')) { return $raw; }
        $base_path = rtrim($base['path'] ?? '', '/') . '/';
        $path = $target['path'] ?? '';
        if (strpos($path, $base_path) !== 0) { return $raw; }
        return $this->find_file(substr($path, strlen($base_path))) ?: $raw;
    }

    /**
     * Attachment path.
     *
     * @param mixed $raw Raw.
     * @param mixed $path Path.
     * @return mixed
     */
    public function attachment_path($raw, $path)
    {
        if ($raw || !$this->routes_optimized_metadata()) { return $raw; }
        $uploads = wp_get_upload_dir();
        $base = rtrim(wp_normalize_path($uploads['basedir']), '/') . '/';
        $path = wp_normalize_path($path);
        if (strpos($path, $base) !== 0) { return $raw; }
        return $this->find_file(substr($path, strlen($base))) ?: $raw;
    }

    /**
     * Find file.
     *
     * @param string $path Path.
     * @return int
     */
    private function find_file(string $path): int
    {
        if ($this->migrating()) { return $this->find_migrating_file($path); }
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare('SELECT object_id, _wp_attached_file FROM ' .
            $this->quote($this->table('media_metadata')) . ' WHERE _wp_attached_file = %s', $path), ARRAY_A);
        foreach ($rows as $row) {
            if ($row['_wp_attached_file'] === $path) { return (int)$row['object_id']; }
        }
        return (int)($rows[0]['object_id'] ?? 0);
    }

    /**
     * Resolve file lookups from both stores in a single database snapshot.
     *
     * @param string $path Path.
     *
     * @param bool   $like Like.
     */
    public function find_migrating_file(string $path, bool $like = false): int
    {
        global $wpdb;
        $postmeta = $this->quote($wpdb->postmeta);
        $media = $this->quote($this->table('media_metadata'));
        $compare = $like ? 'LIKE' : '=';
        $sql = $wpdb->prepare("SELECT attachment_id FROM (
            SELECT post_id AS attachment_id, BINARY meta_value = BINARY %s AS exact_path, 0 AS source_order
            FROM $postmeta WHERE meta_key = '_wp_attached_file' AND meta_value $compare %s
            UNION ALL
            SELECT object_id, BINARY _wp_attached_file = BINARY %s, 1
            FROM $media WHERE _wp_attached_file $compare %s
        ) AS matches ORDER BY exact_path DESC, source_order LIMIT 1", $path, $path, $path, $path);
        return $this->uncached(static function () use ($wpdb, $sql): int { return (int)$wpdb->get_var($sql); });
    }

    /**
     * Batch the core attached-file lookup while retaining the path filter for every file.
     *
     * @param array $paths Paths.
     */
    public function directly_attached_paths(array $paths): ?array
    {
        global $wpdb;

        $found = $lookup = [];
        foreach ($paths as $relative => $absolute) {
            $id = apply_filters('attachment_path_to_postid', null, $absolute);
            if ($wpdb->last_error) {
                return null;
            }
            if ($id) {
                $found[$relative] = true;
            }
            elseif (null === $id) {
                $lookup[$relative] = wps_attachment_path_lookup_key($absolute);
            }
        }
        if (!$lookup) {
            return $found;
        }

        $matches = $arguments = [];
        $relative_paths = array_keys($lookup);
        foreach (array_values($lookup) as $index => $key) {
            $matches[] = "IF(meta_value = %s, $index, NULL)";
            $arguments[] = $key;
        }
        $flags = implode(', ', $matches);
        $placeholders = implode(', ', array_fill(0, count($arguments), '%s'));
        $rows = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT CONCAT_WS(',', $flags) AS matched_paths FROM $wpdb->postmeta
            WHERE meta_key = '_wp_attached_file' AND meta_value IN ($placeholders)",
            array_merge($arguments, $arguments)
        ));
        if ($wpdb->last_error) {
            return null;
        }
        foreach ($rows as $row) {
            foreach (explode(',', $row) as $index) {
                $found[$relative_paths[(int)$index]] = true;
            }
        }
        return $found;
    }

    /**
     * Find possible owners of a path stored as an attachment, derivative or backup.
     *
     * @param string $path Path.
     *
     * @param string $absolute_path Absolute path.
     */
    public function attachment_reference_candidates(string $path, string $absolute_path): ?array
    {
        $candidates = $this->attachment_reference_candidates_for_paths([$path => $absolute_path]);
        return null === $candidates ? null : $candidates[$path];
    }

    /**
     * Test all paths in the current batch during one pass over each metadata source.
     *
     * @param array $paths Paths.
     */
    public function attachment_reference_candidates_for_paths(array $paths): ?array
    {
        global $wpdb;

        $candidates = array_fill_keys(array_keys($paths), []);
        if (!$paths) {
            return $candidates;
        }

        $projection = $this->table('media_metadata');
        $has_projection = $this->routes_optimized_metadata() || (!$this->managed() && $this->exists($projection));
        if ($wpdb->last_error) {
            return null;
        }

        $keys = array_keys($paths);
        $arguments = [];
        foreach ($paths as $path => $absolute) {
            array_push($arguments, $path, $absolute);
            foreach ([basename($path), $path, $absolute] as $value) {
                $arguments[] = '%' . $wpdb->esc_like(serialize($value)) . '%';
            }
        }

        $sources = [[
            $wpdb->postmeta, 'post_id', "m.meta_key = '_wp_attached_file' AND m.meta_value",
            "m.meta_key IN ('_wp_attachment_metadata', '_wp_attachment_backup_sizes') AND",
            'm.meta_value',
            " AND m.meta_key IN ('_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes')",
        ]];
        if ($has_projection) {
            $sources[] = [$this->quote($projection), 'object_id', 'm._wp_attached_file', '', 'm._wp_attachment_metadata', ''];
        }

        $queries = [];
        foreach ($sources as [$table, $id, $attached, $serialized_key, $serialized, $where]) {
            $matches = [];
            foreach ($keys as $index => $path) {
                $matches[] = "IF(($attached IN (%s, %s)) OR ($serialized_key
                    ($serialized LIKE %s OR $serialized LIKE %s OR $serialized LIKE %s)), $index, NULL)";
            }
            $flags = implode(', ', $matches);
            $queries[] = $wpdb->prepare(
                "SELECT m.$id AS id, CONCAT_WS(',', $flags) AS matched_paths FROM $table m
                INNER JOIN $wpdb->posts p ON p.ID = m.$id WHERE p.post_type = 'attachment'$where
                HAVING matched_paths <> ''",
                $arguments
            );
        }
        // A restoration commit between separate reads could hide a referenced file from both scans.
        $migrating = $this->migrating();
        if ($migrating) { $queries = [implode(' UNION ALL ', $queries)]; }
        foreach ($queries as $query) {
            $rows = $migrating ? $this->uncached(static function () use ($wpdb, $query) { return $wpdb->get_results($query, ARRAY_A); })
                : $wpdb->get_results($query, ARRAY_A);
            if ($wpdb->last_error) {
                return null;
            }
            foreach ($rows as $row) {
                foreach (explode(',', $row['matched_paths']) as $index) {
                    $id = (int)$row['id'];
                    $candidates[$keys[(int)$index]][$id] = $id;
                }
            }
        }
        return array_map('array_values', $candidates);
    }

    /**
     * Delete object.
     *
     * @param mixed $id Id.
     * @return void
     * @throws \RuntimeException If the operation cannot be completed.
     */
    public function delete_object($id): void
    {
        if (!$this->routes_optimized_metadata()) { return; }
        $result = $this->write(null, self::KEYS[0], (int)$id, function () use ($id) {
            foreach (self::KEYS as $key) {
                if (metadata_exists(self::META_TYPE, $id, $key) && !delete_metadata(self::META_TYPE, $id, $key)) {
                    throw new \RuntimeException('Could not delete media metadata.');
                }
            }
            return [true, [$id]];
        }, static function () { return true; });
        if (false === $result) {
            throw new \RuntimeException(__('Post deletion stopped because its media metadata could not be removed.', 'wp-optimizer'));
        }
    }
}
