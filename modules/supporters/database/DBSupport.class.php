<?php
/**
 * Dbsupport.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2024.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

namespace WPOptimizer\modules\supporters;

/**
 * Dbsupport class.
 */
class DBSupport
{
    /**
     * Instance.
     *
     * @var DBSupport
     */
    private static DBSupport $_Instance;
    private const COUNT_CACHE_TTL = 300;
    private const SWEEP_BATCH_SIZE = 500;
    private const AUTOLOAD_ENABLED_VALUES = array('yes', 'on', 'auto', 'auto-on');

    /**
     * Set up the instance.
     */
    private function __construct()
    {
    }

    /**
     * Count the number of total items
     *
     * @param string $name Name.
     * @return int
     */
    public static function total_count($name)
    {
        global $wpdb;

        $cache_key = self::count_cache_key('total', $name);
        $cached = get_transient($cache_key);

        if (false !== $cached) {
            return (int)$cached;
        }

        $count = 0;

        switch ($name) {
            case 'posts':
                $count = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts}");
                break;
            case 'postmeta':
                $count = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->postmeta}");
                break;
            case 'comments':
                $count = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->comments}");
                break;
            case 'commentmeta':
                $count = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->commentmeta}");
                break;
            case 'users':
                $count = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->users}");
                break;
            case 'usermeta':
                $count = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->usermeta}");
                break;
            case 'term_relationships':
                $count = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->term_relationships}");
                break;
            case 'term_taxonomy':
                $count = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->term_taxonomy}");
                break;
            case 'terms':
                $count = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->terms}");
                break;
            case 'termmeta':
                $count = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->termmeta}");
                break;
            case 'options':
                $count = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->options}");
                break;
        }

        set_transient($cache_key, (int)$count, self::COUNT_CACHE_TTL);

        return (int)$count;
    }

    /**
     * Count the number of items for each sweep
     *
     * @param string $name Name.
     * @param array  $args Args.
     * @return int
     */
    public static function count($name, $args = array())
    {
        global $wpdb;

        $cache_key = self::count_cache_key('sweep', $name);
        $cached = get_transient($cache_key);

        if (false !== $cached) {
            return (int)$cached;
        }

        $count = 0;

        switch ($name) {
            case 'revisions':
                $count = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $wpdb->posts WHERE post_type = %s", 'revision'));
                break;
            case 'auto_drafts':
                $count = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $wpdb->posts WHERE post_status = %s", 'auto-draft'));
                break;
            case 'deleted_posts':
                $count = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $wpdb->posts WHERE post_status = %s", 'trash'));
                break;
            case 'unapproved_comments':
                $count = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $wpdb->comments WHERE comment_approved = %s", '0'));
                break;
            case 'spam_comments':
                $count = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $wpdb->comments WHERE comment_approved = %s", 'spam'));
                break;
            case 'deleted_comments':
                $count = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $wpdb->comments WHERE (comment_approved = %s OR comment_approved = %s)", 'trash', 'post-trashed'));
                break;
            case 'transient_options':
                $count = $wpdb->get_var("SELECT COUNT(*) FROM $wpdb->options WHERE " . self::transient_condition());
                break;
            case 'orphan_postmeta':
                $count = $wpdb->get_var("SELECT COUNT(*) FROM $wpdb->postmeta WHERE post_id NOT IN (SELECT ID FROM $wpdb->posts)");
                break;
            case 'orphan_commentmeta':
                $count = $wpdb->get_var("SELECT COUNT(*) FROM $wpdb->commentmeta WHERE comment_id NOT IN (SELECT comment_ID FROM $wpdb->comments)");
                break;
            case 'orphan_usermeta':
                $count = $wpdb->get_var("SELECT COUNT(*) FROM $wpdb->usermeta WHERE user_id NOT IN (SELECT ID FROM $wpdb->users)");
                break;
            case 'orphan_termmeta':
                $count = $wpdb->get_var("SELECT COUNT(*) FROM $wpdb->termmeta WHERE term_id NOT IN (SELECT term_id FROM $wpdb->terms)");
                break;
            case 'orphan_term_relationships':
                $count = $wpdb->get_var('SELECT COUNT(*)' . self::orphan_relationships_query());
                break;
            case 'unused_terms':
                $count = $wpdb->get_var("SELECT COUNT(*) FROM $wpdb->term_taxonomy AS tt WHERE tt.count = 0 AND tt.parent <> 0 AND tt.parent NOT IN (SELECT term_id FROM $wpdb->term_taxonomy WHERE count = 0 )");
                break;
            case 'duplicated_postmeta':
            case 'duplicated_commentmeta':
            case 'duplicated_usermeta':
            case 'duplicated_termmeta':
                [$table, $id, $owner] = self::metadata_table(substr($name, strlen('duplicated_')));
                $match = self::duplicate_match($owner);
                $newer = self::duplicate_lookup($table, $id, $match, '>');
                $older = self::duplicate_lookup($table, $id, $match, '<');
                $count = $wpdb->get_var("SELECT COUNT(*) FROM $table m WHERE EXISTS (SELECT 1 $newer) OR EXISTS (SELECT 1 $older)");
                break;
            case 'oembed_postmeta':
                $count = $wpdb->get_var("SELECT COUNT(*) FROM $wpdb->postmeta WHERE " . self::oembed_condition());
                break;
        }

        set_transient($cache_key, (int)$count, self::COUNT_CACHE_TTL);

        return (int)$count;
    }

    /**
     * Clear count cache.
     *
     * @param array $sweep_names Sweep names.
     * @param array $total_names Total names.
     * @return void
     */
    public static function clear_count_cache(array $sweep_names = array(), array $total_names = array()): void
    {
        foreach ($sweep_names as $name) {
            delete_transient(self::count_cache_key('sweep', (string)$name));
        }

        foreach ($total_names as $name) {
            delete_transient(self::count_cache_key('total', (string)$name));
        }
    }

    /**
     * Count cache key.
     *
     * @param string $scope Scope.
     * @param string $name Name.
     * @return string
     */
    private static function count_cache_key(string $scope, string $name): string
    {
        return 'wpopt_db_' . $scope . '_' . md5(DB_NAME . ':' . $name);
    }

    /**
     * Sanitize option name.
     *
     * @param mixed $option_name Option name.
     * @return string
     */
    public static function sanitize_option_name($option_name): string
    {
        $option_name = trim((string)wp_unslash($option_name));
        $option_name = str_replace("\0", '', $option_name);

        if ('' === $option_name || preg_match('/[\x00-\x1F\x7F]/', $option_name)) {
            return '';
        }

        return substr($option_name, 0, 191);
    }

    /** Read autoload and table totals from one aggregate snapshot. */
    public static function get_options_autoload_summary(): array
    {
        global $wpdb;

        $autoload_placeholders = implode(', ', array_fill(0, count(self::AUTOLOAD_ENABLED_VALUES), '%s'));

        $summary = $wpdb->get_row(
                $wpdb->prepare(
                        "SELECT COUNT(CASE WHEN autoload IN ($autoload_placeholders) THEN 1 END) AS autoload_count,
                            COALESCE(SUM(CASE WHEN autoload IN ($autoload_placeholders) THEN LENGTH(option_value) ELSE 0 END), 0) AS autoload_size,
                            COALESCE(SUM(LENGTH(option_value)), 0) AS total_size, COUNT(*) AS total_count
                            FROM {$wpdb->options}",
                        array_merge(self::AUTOLOAD_ENABLED_VALUES, self::AUTOLOAD_ENABLED_VALUES)
                ),
                ARRAY_A
        );

        return array(
                'autoload_count' => (int)($summary['autoload_count'] ?? 0),
                'autoload_size'  => (int)($summary['autoload_size'] ?? 0),
                'total_size'     => (int)($summary['total_size'] ?? 0),
                'total_count'    => (int)($summary['total_count'] ?? 0),
        );
    }

    /**
     * Get autoload health.
     *
     * @param int $autoload_size Autoload size.
     * @return array
     */
    public static function get_autoload_health(int $autoload_size): array
    {
        if ($autoload_size >= 1048576) {
            return array(
                    'label' => __('Needs attention', 'wp-optimizer'),
                    'class' => 'is-danger',
            );
        }

        if ($autoload_size >= 819200) {
            return array(
                    'label' => __('Review', 'wp-optimizer'),
                    'class' => 'is-warning',
            );
        }

        return array(
                'label' => __('Good', 'wp-optimizer'),
                'class' => 'is-success',
        );
    }

    /**
     * Option autoloads.
     *
     * @param mixed $autoload Autoload.
     * @return bool
     */
    public static function option_autoloads($autoload): bool
    {
        return in_array((string)$autoload, self::AUTOLOAD_ENABLED_VALUES, true);
    }

    /**
     * Count options.
     *
     * @param array $args Args.
     * @return int
     */
    public static function count_options(array $args = array()): int
    {
        global $wpdb;

        list($where, $params) = self::build_options_where($args);
        $sql = "SELECT COUNT(*) FROM {$wpdb->options} WHERE {$where}";

        if ($params) {
            $sql = $wpdb->prepare($sql, $params);
        }

        return (int)$wpdb->get_var($sql);
    }

    /**
     * Get options data.
     *
     * @param array $args Args.
     * @param int   $per_page Per page.
     * @param int   $current_page Current page.
     * @return array
     */
    public static function get_options_data(array $args = array(), int $per_page = 25, int $current_page = 1): array
    {
        global $wpdb;

        list($where, $params) = self::build_options_where($args);

        $orderby = (string)($args['orderby'] ?? 'option_size');
        if (!in_array($orderby, array('option_name', 'option_size', 'autoload'), true)) {
            $orderby = 'option_size';
        }

        $order = strtoupper((string)($args['order'] ?? 'DESC'));
        if (!in_array($order, array('ASC', 'DESC'), true)) {
            $order = 'DESC';
        }

        $per_page = max(1, $per_page);
        $offset = max(0, ($current_page - 1) * $per_page);

        $params[] = $per_page;
        $params[] = $offset;

        $sql = "SELECT option_id, option_name, autoload, LENGTH(option_value) AS option_size FROM {$wpdb->options} WHERE {$where} ORDER BY {$orderby} {$order} LIMIT %d OFFSET %d";

        return (array)$wpdb->get_results($wpdb->prepare($sql, $params), ARRAY_A);
    }

    /**
     * Get option row summary.
     *
     * @param string $option_name Option name.
     * @return array
     */
    public static function get_option_row_summary(string $option_name): array
    {
        global $wpdb;

        $option_name = self::sanitize_option_name($option_name);

        if ('' === $option_name) {
            return array();
        }

        $row = $wpdb->get_row(
                $wpdb->prepare(
                        "SELECT option_name, autoload, LENGTH(option_value) AS option_size FROM {$wpdb->options} WHERE option_name = %s",
                        $option_name
                ),
                ARRAY_A
        );

        return is_array($row) ? $row : array();
    }

    /**
     * Get option preview.
     *
     * @param string $option_name Option name.
     * @param int    $limit Limit.
     * @return array
     */
    public static function get_option_preview(string $option_name, int $limit = 120000): array
    {
        global $wpdb;

        $option_name = self::sanitize_option_name($option_name);

        if ('' === $option_name) {
            return array();
        }

        $row = $wpdb->get_row(
                $wpdb->prepare(
                        "SELECT option_name, option_value, autoload, LENGTH(option_value) AS option_size FROM {$wpdb->options} WHERE option_name = %s",
                        $option_name
                ),
                ARRAY_A
        );

        if (!is_array($row)) {
            return array();
        }

        $raw_value = (string)($row['option_value'] ?? '');
        $display_value = $raw_value;
        $type = __('Raw value', 'wp-optimizer');

        if (function_exists('is_serialized') && is_serialized($raw_value)) {
            $decoded = @unserialize($raw_value, array('allowed_classes' => false));

            if (false !== $decoded || 'b:0;' === $raw_value) {
                $display_value = print_r($decoded, true);
                $type = __('Serialized value', 'wp-optimizer');
            }
        }
        else {
            $json = json_decode($raw_value, true);

            if (json_last_error() === JSON_ERROR_NONE && (is_array($json) || is_object($json))) {
                $encoded = wp_json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

                if (is_string($encoded)) {
                    $display_value = $encoded;
                    $type = __('JSON value', 'wp-optimizer');
                }
            }
        }

        $truncated = false;

        if ($limit > 0 && strlen($display_value) > $limit) {
            $display_value = substr($display_value, 0, $limit);
            $truncated = true;
        }

        return array(
                'option_name' => $option_name,
                'autoload'    => (string)($row['autoload'] ?? ''),
                'option_size' => (int)($row['option_size'] ?? strlen($raw_value)),
                'type'        => $type,
                'preview'     => $display_value,
                'truncated'   => $truncated,
        );
    }

    /**
     * Disable option autoload.
     *
     * @param string $option_name Option name.
     * @return array
     */
    public static function disable_option_autoload(string $option_name): array
    {
        global $wpdb;

        $option_name = self::sanitize_option_name($option_name);
        $row = self::get_option_row_summary($option_name);

        if (!$row) {
            return self::option_action_result(false, __('Option not found.', 'wp-optimizer'));
        }

        if (self::is_protected_option($option_name)) {
            return self::option_action_result(false, __('This WordPress core or plugin-critical option is protected.', 'wp-optimizer'));
        }

        if (!self::option_autoloads($row['autoload'] ?? '')) {
            return self::option_action_result(true, __('Autoload is already disabled for this option.', 'wp-optimizer'));
        }

        $updated = $wpdb->update(
                $wpdb->options,
                array('autoload' => self::get_disabled_autoload_value()),
                array('option_name' => $option_name),
                array('%s'),
                array('%s')
        );

        if (false === $updated) {
            return self::option_action_result(false, __('Unable to disable autoload for this option.', 'wp-optimizer'));
        }

        self::clear_option_cache($option_name);

        return self::option_action_result(true, sprintf(__('Autoload disabled for "%s".', 'wp-optimizer'), $option_name));
    }

    /**
     * Enable option autoload.
     *
     * @param string $option_name Option name.
     * @return array
     */
    public static function enable_option_autoload(string $option_name): array
    {
        global $wpdb;

        $option_name = self::sanitize_option_name($option_name);
        $row = self::get_option_row_summary($option_name);

        if (!$row) {
            return self::option_action_result(false, __('Option not found.', 'wp-optimizer'));
        }

        if (self::is_protected_option($option_name)) {
            return self::option_action_result(false, __('This WordPress core or plugin-critical option is protected.', 'wp-optimizer'));
        }

        if (self::option_autoloads($row['autoload'] ?? '')) {
            return self::option_action_result(true, __('Autoload is already enabled for this option.', 'wp-optimizer'));
        }

        $updated = $wpdb->update(
                $wpdb->options,
                array('autoload' => self::get_enabled_autoload_value()),
                array('option_name' => $option_name),
                array('%s'),
                array('%s')
        );

        if (false === $updated) {
            return self::option_action_result(false, __('Unable to enable autoload for this option.', 'wp-optimizer'));
        }

        self::clear_option_cache($option_name);

        return self::option_action_result(true, sprintf(__('Autoload enabled for "%s".', 'wp-optimizer'), $option_name));
    }

    /**
     * Toggle option autoload.
     *
     * @param string $option_name Option name.
     * @return array
     */
    public static function toggle_option_autoload(string $option_name): array
    {
        $row = self::get_option_row_summary($option_name);

        if (!$row) {
            return self::option_action_result(false, __('Option not found.', 'wp-optimizer'));
        }

        if (self::option_autoloads($row['autoload'] ?? '')) {
            return self::disable_option_autoload($option_name);
        }

        return self::enable_option_autoload($option_name);
    }

    /**
     * Delete option row.
     *
     * @param string $option_name Option name.
     * @return array
     */
    public static function delete_option_row(string $option_name): array
    {
        $option_name = self::sanitize_option_name($option_name);

        if (!self::get_option_row_summary($option_name)) {
            return self::option_action_result(false, __('Option not found.', 'wp-optimizer'));
        }

        if (self::is_protected_option($option_name)) {
            return self::option_action_result(false, __('This WordPress core or plugin-critical option is protected.', 'wp-optimizer'));
        }

        if (!delete_option($option_name)) {
            return self::option_action_result(false, __('Unable to delete this option.', 'wp-optimizer'));
        }

        self::clear_option_cache($option_name);

        return self::option_action_result(true, sprintf(__('Option "%s" deleted.', 'wp-optimizer'), $option_name));
    }

    /**
     * Check whether protected option.
     *
     * @param string $option_name Option name.
     * @return bool
     */
    public static function is_protected_option(string $option_name): bool
    {
        global $wpdb;

        $protected = array(
                'active_plugins',
                'admin_email',
                'allowedthemes',
                'blog_public',
                'blogdescription',
                'blogname',
                'cron',
                'current_theme',
                'db_version',
                'finished_splitting_shared_terms',
                'home',
                'initial_db_version',
                'permalink_structure',
                'recently_activated',
                'rewrite_rules',
                'sidebars_widgets',
                'siteurl',
                'stylesheet',
                'template',
                'uninstall_plugins',
                'upload_path',
                'users_can_register',
                $wpdb->prefix . 'user_roles',
        );

        if (in_array($option_name, $protected, true)) {
            return true;
        }

        foreach (array('theme_mods_', 'widget_', 'wpopt_', 'wps_') as $prefix) {
            if (0 === strpos($option_name, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Build options where.
     *
     * @param array $args Args.
     * @return array
     */
    private static function build_options_where(array $args): array
    {
        global $wpdb;

        $where = array('1 = 1');
        $params = array();

        if (($args['wpopt_autoload'] ?? '') === 'autoload') {
            $where[] = 'autoload IN (' . implode(', ', array_fill(0, count(self::AUTOLOAD_ENABLED_VALUES), '%s')) . ')';
            $params = array_merge($params, self::AUTOLOAD_ENABLED_VALUES);
        }

        $search = trim((string)($args['s'] ?? ''));

        if ('' !== $search) {
            $where[] = 'option_name LIKE %s';
            $params[] = '%' . $wpdb->esc_like($search) . '%';
        }

        return array(implode(' AND ', $where), $params);
    }

    /**
     * Get disabled autoload value.
     *
     * @return string
     */
    private static function get_disabled_autoload_value(): string
    {
        global $wpdb;

        $modern_value = $wpdb->get_var(
                $wpdb->prepare(
                        "SELECT autoload FROM {$wpdb->options} WHERE autoload IN (%s, %s, %s, %s) LIMIT 1",
                        'on',
                        'off',
                        'auto-on',
                        'auto-off'
                )
        );

        return $modern_value ? 'off' : 'no';
    }

    /**
     * Get enabled autoload value.
     *
     * @return string
     */
    private static function get_enabled_autoload_value(): string
    {
        global $wpdb;

        $modern_value = $wpdb->get_var(
                $wpdb->prepare(
                        "SELECT autoload FROM {$wpdb->options} WHERE autoload IN (%s, %s, %s, %s) LIMIT 1",
                        'on',
                        'off',
                        'auto-on',
                        'auto-off'
                )
        );

        return $modern_value ? 'on' : 'yes';
    }

    /**
     * Clear option cache.
     *
     * @param string $option_name Option name.
     * @return void
     */
    private static function clear_option_cache(string $option_name): void
    {
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('notoptions', 'options');
        wp_cache_delete($option_name, 'options');
    }

    /**
     * Option action result.
     *
     * @param bool   $success Success.
     * @param string $message Message.
     * @return array
     */
    private static function option_action_result(bool $success, string $message): array
    {
        return array(
                'success' => $success,
                'message' => $message,
        );
    }

    /**
     * Match the literal prefixes used for transient data and timeout options.
     */
    private static function transient_condition(): string
    {
        global $wpdb;

        return $wpdb->prepare(
            "option_name LIKE CAST(%s AS BINARY) ESCAPE '=' OR option_name LIKE CAST(%s AS BINARY) ESCAPE '='",
            '=_transient=_%',
            '=_site=_transient=_%'
        );
    }

    /** Match the literal prefix used for cached oEmbed values and timestamps. */
    private static function oembed_condition(): string
    {
        global $wpdb;

        return $wpdb->prepare("meta_key LIKE CAST(%s AS BINARY) ESCAPE '='", '=_oembed=_%');
    }

    /**
     * A missing post proves a relationship is orphaned only for post-only taxonomies.
     *
     * @param bool $scheduled Scheduled.
     */
    private static function orphan_relationships_query(bool $scheduled = false): string
    {
        global $wpdb;

        $post_types = get_post_types();
        // WordPress links use a separate table even if a post type named link is registered.
        unset($post_types['link']);
        $taxonomies = array();
        foreach (get_taxonomies(array(), 'objects') as $taxonomy) {
            if ($scheduled && 'category' !== $taxonomy->name) {
                continue;
            }
            if ($taxonomy->object_type && !array_diff($taxonomy->object_type, $post_types)) {
                $taxonomies[] = $taxonomy->name;
            }
        }

        $orphan = '1 = 0';
        if ($taxonomies) {
            $placeholders = implode(', ', array_fill(0, count($taxonomies), '%s'));
            $orphan = $wpdb->prepare("tt.taxonomy IN ($placeholders)", $taxonomies) . ' AND p.ID IS NULL';
        }
        if ($scheduled) {
            $orphan = "tt.term_taxonomy_id IS NULL OR ($orphan)";
        }

        return " FROM $wpdb->term_relationships AS tr
                 LEFT JOIN $wpdb->term_taxonomy AS tt ON tr.term_taxonomy_id = tt.term_taxonomy_id
                 LEFT JOIN $wpdb->posts AS p ON tr.object_id = p.ID
                 WHERE ($orphan)";
    }

    /**
     * Identify the owner and primary key of each supported metadata table.
     *
     * @param string $name Name.
     */
    private static function metadata_table(string $name): array
    {
        global $wpdb;

        return [
            'postmeta' => [$wpdb->postmeta, 'meta_id', 'post_id', $wpdb->posts, 'ID'],
            'commentmeta' => [$wpdb->commentmeta, 'meta_id', 'comment_id', $wpdb->comments, 'comment_ID'],
            'usermeta' => [$wpdb->usermeta, 'umeta_id', 'user_id', $wpdb->users, 'ID'],
            'termmeta' => [$wpdb->termmeta, 'meta_id', 'term_id', $wpdb->terms, 'term_id'],
        ][$name];
    }

    /**
     * Match metadata using the database collation and the sweep's NULL semantics.
     *
     * @param string $owner Owner.
     *
     * @param bool   $scheduled Scheduled.
     */
    private static function duplicate_match(string $owner, bool $scheduled = false): string
    {
        $equals = $scheduled ? '=' : '<=>';
        return "n.$owner = m.$owner AND n.meta_key $equals m.meta_key AND n.meta_value $equals m.meta_value";
    }

    /**
     * Find duplicates within an owner's indexed rows and stop after the first match.
     *
     * @param string $table Table.
     *
     * @param string $id Id.
     *
     * @param string $match Match.
     *
     * @param string $direction Direction.
     */
    private static function duplicate_lookup(string $table, string $id, string $match, string $direction): string
    {
        return "FROM $table n WHERE n.$id $direction m.$id AND $match";
    }

    /**
     * Window the current primary-key range, including sparse IDs and the initial lower bound.
     *
     * @param string $table Table.
     *
     * @param string $id Id.
     */
    private static function sweep_id_windows(string $table, string $id): \Generator
    {
        global $wpdb;

        $upper = $wpdb->get_var("SELECT MAX($id) FROM $table");
        if ($wpdb->last_error) {
            return false;
        }
        if (null === $upper) {
            return true;
        }

        $upper = $wpdb->prepare('%s', $upper);
        $last = null;
        $limit = self::SWEEP_BATCH_SIZE;
        do {
            $after = null === $last ? '' : " AND $id > $last";
            $ids = $wpdb->get_col("SELECT $id FROM $table WHERE $id <= $upper$after ORDER BY $id LIMIT $limit");
            if ($wpdb->last_error) {
                return false;
            }
            if (!$ids) {
                return true;
            }
            $first = $wpdb->prepare('%s', reset($ids));
            $last = $wpdb->prepare('%s', end($ids));
            yield [$first, $last];
        } while ($last !== $upper && count($ids) === $limit);
        return true;
    }

    /**
     * Bound the work and locks of each metadata delete to a primary-key window.
     *
     * @param string $table Table.
     *
     * @param string $id Id.
     *
     * @param string $condition Condition.
     */
    private static function delete_in_windows(string $table, string $id, string $condition): int
    {
        global $wpdb;

        $count = 0;
        foreach (self::sweep_id_windows($table, $id) as [$first, $last]) {
            $deleted = $wpdb->query("DELETE FROM $table WHERE $id BETWEEN $first AND $last AND ($condition)");
            if (false === $deleted) {
                break;
            }
            $count += $deleted;
        }
        return $count;
    }

    /**
     * Keep the newest row and count groups once, when their last redundant row is removed.
     *
     * @param string   $name Name.
     *
     * @param bool     $scheduled Scheduled.
     *
     * @param int|null $remaining Remaining.
     */
    private static function sweep_duplicates(string $name, bool $scheduled, ?int &$remaining = null): int
    {
        global $wpdb;

        [$table, $id, $owner] = self::metadata_table($name);
        $match = self::duplicate_match($owner, $scheduled);
        $newer = self::duplicate_lookup($table, $id, $match, '>');
        $windows = self::sweep_id_windows($table, $id);
        $count = 0;
        $exact = true;
        $last = null;
        foreach ($windows as [$first, $last]) {
            $another = $scheduled ? '' : ", (SELECT n.$id $newer LIMIT 1 OFFSET 1) AS another";
            $rows = $wpdb->get_results("SELECT m.$id AS id, (SELECT MAX(n.$id) $newer) AS keeper$another
                FROM $table m WHERE m.$id BETWEEN $first AND $last HAVING keeper IS NOT NULL", ARRAY_A);
            if ($wpdb->last_error) {
                return $count;
            }
            if (!$rows) {
                continue;
            }

            $ids = $keepers = [];
            $groups = 0;
            foreach ($rows as $row) {
                // WordPress metadata identifiers are unsigned integers.
                $target = (string)$row['id'];
                $keeper = (string)$row['keeper'];
                if (!ctype_digit($target) || !ctype_digit($keeper)) {
                    return $count;
                }
                $ids[] = $target;
                $keepers[] = "WHEN $target THEN $keeper";
                $groups += !$scheduled && null === $row['another'] ? 1 : 0;
            }
            $ids = implode(', ', $ids);
            $keepers = implode(' ', $keepers);
            $deleted = $wpdb->query("DELETE m FROM $table m JOIN $table n ON n.$id = CASE m.$id $keepers END
                AND $match WHERE m.$id IN ($ids)");
            if (false === $deleted) {
                return $count;
            }
            $exact = $exact && count($rows) === $deleted;
            $count += $scheduled ? $deleted : $groups;
        }
        if (!$scheduled && $exact && $windows->getReturn()) {
            $after = null === $last ? '' : "WHERE $id > $last";
            $new_row = $wpdb->get_var("SELECT $id FROM $table $after ORDER BY $id LIMIT 1");
            if (null === $new_row && !$wpdb->last_error) {
                $remaining = 0;
            }
        }
        return $count;
    }

    /**
     * Return details about a sweep
     *
     * @param string $name Name.
     * @param array  $excluded_taxonomies Excluded taxonomies.
     * @return array
     */
    public static function details($name, $excluded_taxonomies = array())
    {
        global $wpdb;

        $details = array();

        $ajax_limit = 100;

        switch ($name) {
            case 'revisions':
                $details = $wpdb->get_col($wpdb->prepare("SELECT post_title FROM $wpdb->posts WHERE post_type = %s LIMIT %d", 'revision', $ajax_limit));
                break;
            case 'auto_drafts':
                $details = $wpdb->get_col($wpdb->prepare("SELECT post_title FROM $wpdb->posts WHERE post_status = %s LIMIT %d", 'auto-draft', $ajax_limit));
                break;
            case 'deleted_posts':
                $details = $wpdb->get_col($wpdb->prepare("SELECT post_title FROM $wpdb->posts WHERE post_status = %s LIMIT %d", 'trash', $ajax_limit));
                break;
            case 'unapproved_comments':
                $details = $wpdb->get_col($wpdb->prepare("SELECT comment_author FROM $wpdb->comments WHERE comment_approved = %s LIMIT %d", '0', $ajax_limit));
                break;
            case 'spam_comments':
                $details = $wpdb->get_col($wpdb->prepare("SELECT comment_author FROM $wpdb->comments WHERE comment_approved = %s LIMIT %d", 'spam', $ajax_limit));
                break;
            case 'deleted_comments':
                $details = $wpdb->get_col($wpdb->prepare("SELECT comment_author FROM $wpdb->comments WHERE (comment_approved = %s OR comment_approved = %s) LIMIT %d", 'trash', 'post-trashed', $ajax_limit));
                break;
            case 'transient_options':
                $details = $wpdb->get_col("SELECT option_name FROM $wpdb->options WHERE " . self::transient_condition() . " LIMIT $ajax_limit");
                break;
            case 'orphan_postmeta':
                $details = $wpdb->get_col($wpdb->prepare("SELECT meta_key FROM $wpdb->postmeta WHERE post_id NOT IN (SELECT ID FROM $wpdb->posts) LIMIT %d", $ajax_limit));
                break;
            case 'orphan_commentmeta':
                $details = $wpdb->get_col($wpdb->prepare("SELECT meta_key FROM $wpdb->commentmeta WHERE comment_id NOT IN (SELECT comment_ID FROM $wpdb->comments) LIMIT %d", $ajax_limit));
                break;
            case 'orphan_usermeta':
                $details = $wpdb->get_col($wpdb->prepare("SELECT meta_key FROM $wpdb->usermeta WHERE user_id NOT IN (SELECT ID FROM $wpdb->users) LIMIT %d", $ajax_limit));
                break;
            case 'orphan_termmeta':
                $details = $wpdb->get_col($wpdb->prepare("SELECT meta_key FROM $wpdb->termmeta WHERE term_id NOT IN (SELECT term_id FROM $wpdb->terms) LIMIT %d", $ajax_limit));
                break;
            case 'orphan_term_relationships':
                $details = $wpdb->get_col('SELECT tt.taxonomy' . self::orphan_relationships_query() . " LIMIT $ajax_limit");
                break;
            case 'unused_terms':
                $ids = $wpdb->get_col($wpdb->prepare("SELECT tt.term_id FROM $wpdb->term_taxonomy AS tt WHERE tt.count = 0 AND tt.parent <> 0 AND tt.parent NOT IN (SELECT term_id FROM $wpdb->term_taxonomy WHERE count = 0 ) LIMIT %d", $ajax_limit));
                foreach ($ids as $term_id) {
                    $details[] = "<a target='_blank' href='" . get_edit_term_link($term_id) . "'>{$term_id}</a>";
                }
                break;
            case 'duplicated_postmeta':
            case 'duplicated_commentmeta':
            case 'duplicated_usermeta':
            case 'duplicated_termmeta':
                [$table, $id, $owner] = self::metadata_table(substr($name, strlen('duplicated_')));
                $match = self::duplicate_match($owner);
                $newer = self::duplicate_lookup($table, $id, $match, '>');
                $older = self::duplicate_lookup($table, $id, $match, '<');
                $details = $wpdb->get_col("SELECT m.meta_key FROM $table m WHERE NOT EXISTS (SELECT 1 $newer)
                    AND EXISTS (SELECT 1 $older) ORDER BY m.$owner, m.meta_key, m.$id LIMIT $ajax_limit");
                break;
            case 'oembed_postmeta':
                $details = $wpdb->get_col("SELECT meta_key FROM $wpdb->postmeta WHERE " . self::oembed_condition() . " LIMIT $ajax_limit");
                break;
        }

        return $details;
    }

    /**
     * Execute sql.
     *
     * @param mixed $sql_query Sql query.
     * @return mixed
     */
    public static function execute_sql($sql_query)
    {
        global $wpdb;

        if (preg_match("/LOAD_FILE/i", $sql_query))
            return false;

        if (preg_match("/^\\s*(select|drop|show|grant) /i", $sql_query))
            return false;

        if (preg_match("/^\\s*(insert|update|replace|delete|create|alter) /i", $sql_query)) {
            return $wpdb->query($sql_query);
        }

        return false;
    }

    /**
     * Retrieve successive bounded selections while preserving WordPress deletion hooks.
     *
     * @param string $sql Sql.
     *
     * @param array  $keys Keys.
     */
    private static function sweep_rows(string $sql, array $keys): \Generator
    {
        global $wpdb;

        $last = null;
        $order = implode(', ', $keys);
        $limit = self::SWEEP_BATCH_SIZE;
        do {
            $after = '';
            if (null !== $last) {
                $first = $keys[0];
                $value = $wpdb->prepare('%s', $last[substr(strrchr('.' . $first, '.'), 1)]);
                $after = " AND $first > $value";
                if (isset($keys[1])) {
                    $second = $keys[1];
                    $second_value = $wpdb->prepare('%s', $last[substr(strrchr('.' . $second, '.'), 1)]);
                    $after = " AND ($first > $value OR ($first = $value AND $second > $second_value))";
                }
            }
            $rows = $wpdb->get_results("$sql$after ORDER BY $order LIMIT $limit", ARRAY_A);
            if ($wpdb->last_error || !$rows) {
                break;
            }
            $last = end($rows);
            yield from $rows;
        } while (count($rows) === $limit);
    }

    /** Snapshot unused terms before deleting any, since deletions can change another term's eligibility. */
    private static function sweep_unused_terms(): int
    {
        global $wpdb;

        $snapshot = tmpfile();
        if (!$snapshot) {
            return 0;
        }

        try {
            $sql = "SELECT tt.term_id, tt.taxonomy, tt.term_taxonomy_id FROM $wpdb->term_taxonomy AS tt
                WHERE tt.count = 0 AND tt.parent <> 0
                AND tt.parent NOT IN (SELECT term_id FROM $wpdb->term_taxonomy WHERE count = 0)";
            foreach (self::sweep_rows($sql, ['tt.term_taxonomy_id']) as $row) {
                $line = base64_encode(serialize($row)) . "\n";
                if (fwrite($snapshot, $line) !== strlen($line)) {
                    return 0;
                }
            }
            if ($wpdb->last_error || !rewind($snapshot)) {
                return 0;
            }

            $count = 0;
            $check_terms = false;
            while (($line = fgets($snapshot)) !== false) {
                $term = unserialize(base64_decode($line), ['allowed_classes' => false]);
                if (taxonomy_exists($term['taxonomy'])) {
                    wp_delete_term((int)$term['term_id'], $term['taxonomy']);
                }
                else {
                    $wpdb->query($wpdb->prepare("DELETE FROM $wpdb->term_taxonomy WHERE term_taxonomy_id = %d", $term['term_taxonomy_id']));
                    $check_terms = true;
                }
                $count++;
            }
            if ($check_terms) {
                self::delete_in_windows($wpdb->terms, 'term_id', "term_id NOT IN (SELECT term_id FROM $wpdb->term_taxonomy)");
            }
            return $count;
        }
        finally {
            fclose($snapshot);
        }
    }

    /**
     * Return the sweep count. A completed duplicate sweep also knows its remaining count.
     *
     * @param string   $name Name.
     *
     * @param array    $args Args.
     *
     * @param int|null $remaining Remaining.
     */
    public static function sweep(string $name, array $args = array(), ?int &$remaining = null)
    {
        global $wpdb;

        set_time_limit(60);
        $remaining = null;
        $count = 0;

        switch ($name) {
            case 'revisions':
            case 'auto_drafts':
            case 'deleted_posts':
                $predicate = [
                    'revisions' => "post_type = 'revision'",
                    'auto_drafts' => "post_status = 'auto-draft'",
                    'deleted_posts' => "post_status = 'trash'",
                ][$name];
                foreach (self::sweep_rows("SELECT ID FROM $wpdb->posts WHERE $predicate", ['ID']) as $row) {
                    wp_delete_post((int)$row['ID'], true);
                    $count++;
                }
                break;

            case 'unapproved_comments':
            case 'spam_comments':
            case 'deleted_comments':
                $predicate = [
                    'unapproved_comments' => "comment_approved = '0'",
                    'spam_comments' => "comment_approved = 'spam'",
                    'deleted_comments' => "comment_approved IN ('trash', 'post-trashed')",
                ][$name];
                foreach (self::sweep_rows("SELECT comment_ID FROM $wpdb->comments WHERE $predicate", ['comment_ID']) as $row) {
                    wp_delete_comment((int)$row['comment_ID'], true);
                    $count++;
                }
                break;

            case 'transient_options':
                $count = $wpdb->query("DELETE FROM $wpdb->options WHERE " . self::transient_condition());
                break;

            case 'oembed_postmeta':
                $count = self::delete_in_windows($wpdb->postmeta, 'meta_id', self::oembed_condition());
                break;

            case 'orphan_postmeta':
            case 'orphan_commentmeta':
            case 'orphan_usermeta':
            case 'orphan_termmeta':
                [$table, $id, $owner, $parent_table, $parent_id] = self::metadata_table(substr($name, strlen('orphan_')));
                $count = self::delete_in_windows($table, $id, "$owner NOT IN (SELECT $parent_id FROM $parent_table)");
                break;

            case 'orphan_term_relationships':
                $sql = 'SELECT tr.object_id, tr.term_taxonomy_id, tt.term_id, tt.taxonomy' . self::orphan_relationships_query();
                foreach (self::sweep_rows($sql, ['tr.object_id', 'tr.term_taxonomy_id']) as $row) {
                    $object = (int)$row['object_id'];
                    if (true !== wp_remove_object_terms($object, (int)$row['term_id'], $row['taxonomy'])) {
                        $wpdb->query($wpdb->prepare("DELETE FROM $wpdb->term_relationships WHERE object_id = %d AND term_taxonomy_id = %d", $object, $row['term_taxonomy_id']));
                    }
                    $count++;
                }
                break;

            case 'unused_terms':
                $count = self::sweep_unused_terms();
                break;

            case 'duplicated_postmeta':
            case 'duplicated_commentmeta':
            case 'duplicated_usermeta':
            case 'duplicated_termmeta':
                $count = self::sweep_duplicates(substr($name, strlen('duplicated_')), false, $remaining);
                break;
        }

        return $count ? number_format_i18n($count) : 0;
    }

    /**
     * Cron job.
     *
     * @return mixed
     */
    public static function cron_job()
    {
        global $wpdb;

        $results = 0;

        /*
         * Clear wp transients
         */
        $results += $wpdb->query("DELETE FROM $wpdb->options WHERE " . self::transient_condition());

        /*
         * Delete posts and pages auto-draft
         */
        $results += $wpdb->query("DELETE FROM {$wpdb->posts} WHERE post_status = 'revision';");

        /*
        * Delete orphaned post attachments
        */
        $removed_attachments = $wpdb->query("DELETE p1 FROM wp_posts p1 LEFT JOIN wp_posts p2 ON p1.post_parent = p2.ID WHERE p1.post_parent > 0 AND p1.post_type = 'attachment' AND p2.ID IS NULL");
        $results += $removed_attachments;
        if ($removed_attachments) {
            MediaStatistics::invalidate_counts();
        }

        /*
         * Delete orphaned comments
         */
        $results += self::delete_in_windows($wpdb->commentmeta, 'meta_id', "comment_id NOT IN (SELECT comment_id FROM $wpdb->comments)");

        /*
         * Delete duplicated post meta
         */
        $results += self::sweep_duplicates('postmeta', true);

        /*
         * Delete useless post meta
         */
        $results += $wpdb->query("DELETE FROM {$wpdb->postmeta} WHERE meta_key = '_edit_lock';");
        $results += $wpdb->query("DELETE FROM {$wpdb->postmeta} WHERE meta_key = '_edit_last';");
        $results += $wpdb->query("DELETE FROM {$wpdb->postmeta} WHERE meta_key = '_gform-entry-id';");
        $results += $wpdb->query("DELETE FROM {$wpdb->postmeta} WHERE meta_key = '_gform-form-id';");
        $results += $wpdb->query("DELETE FROM {$wpdb->postmeta} WHERE meta_key = '_encloseme';");

        /*
         * Delete orphaned post meta
         */
        $results += self::delete_in_windows($wpdb->postmeta, 'meta_id', "NOT EXISTS (SELECT 1 FROM $wpdb->posts p WHERE p.ID = $wpdb->postmeta.post_id)");

        /*
        * Delete empty postmeta
        */
        $results += self::delete_in_windows($wpdb->postmeta, 'meta_id', "meta_value = ''");

        /*
        * Clear terms relationships
        */
        $results += $wpdb->query("DELETE tr FROM {$wpdb->term_taxonomy} AS tr LEFT JOIN {$wpdb->terms} ON tr.term_id = {$wpdb->terms}.term_id WHERE {$wpdb->terms}.term_id is NULL;");
        $results += $wpdb->query('DELETE tr' . self::orphan_relationships_query(true));

        return $results;
    }

    /**
     * Get instance.
     *
     * @return DBSupport
     */
    public static function getInstance(): DBSupport
    {
        if (!isset(self::$_Instance)) {
            self::$_Instance = new static();
        }

        return self::$_Instance;
    }

    /**
     * Manage database tables
     *
     * @param mixed $action Action.
     * @param array $tables Tables.
     * @return bool|int
     */
    public static function manage_tables($action, array $tables = array())
    {
        global $wpdb;

        if (empty($tables)) {
            return false;
            // $tables = $wpdb->get_col('SHOW TABLES');
        }

        $succeeded = 0;

        switch ($action) {

            case 'myisam':

                foreach ($tables as $table) {
                    if ($wpdb->query("ALTER TABLE {$table} ENGINE = MyISAM"))
                        $succeeded++;
                }
                break;

            case 'innodb':

                foreach ($tables as $table) {
                    if ($wpdb->query("ALTER TABLE {$table} ENGINE = InnoDB"))
                        $succeeded++;
                }
                break;

            case 'delete':

                foreach ($tables as $table) {
                    if ($wpdb->query("DROP TABLE {$table}"))
                        $succeeded++;
                }
                break;

            case 'optimize':

                foreach ($tables as $table) {
                    if ($wpdb->query("OPTIMIZE TABLE {$table}"))
                        $succeeded++;
                }
                break;

            case 'empty':

                foreach ($tables as $table) {
                    if ($wpdb->query("TRUNCATE TABLE {$table}"))
                        $succeeded++;
                }
                break;

            case 'repair':

                foreach ($tables as $table) {
                    $query_result = $wpdb->get_results('REPAIR TABLE ' . self::quote_table_name($table));
                    foreach ($query_result ?: array() as $result) {
                        if (strcasecmp($result->Msg_type ?? '', 'status') === 0 && strcasecmp($result->Msg_text ?? '', 'OK') === 0) {
                            $succeeded++;
                            break;
                        }
                    }
                }
                break;
        }

        return $succeeded;
    }

    /**
     * Read and check the whole dump before applying any of its statements.
     *
     * @param mixed $backup Backup.
     */
    public static function restore_db($backup)
    {
        global $wpdb;

        if (!is_file($backup) || !($file = @fopen($backup, 'rb'))) {
            return false;
        }

        $previous_suppression = $wpdb->suppress_errors();
        try {
            $identifier = '(`(?:``|[^`])+`|[a-z0-9_$]+)';
            $create_table = '/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?' . $identifier . '\s*\(/i';
            $drop_table = '/^DROP\s+TABLE\s+(?:IF\s+EXISTS\s+)?' . $identifier . '$/iD';
            $create_view = '/^\/\*!\d+\s+(?:CREATE\s+)?VIEW\s+' . $identifier . '\s/i';
            $creates = $drops = array();
            $statements = self::backup_statements($file);
            foreach ($statements as $sql) {
                if (preg_match($create_table, $sql, $match) || preg_match($create_view, $sql, $match)) {
                    $creates[self::dump_table_name($match[1])] = true;
                }
                elseif (preg_match('/^DROP\s+TABLE\b/i', $sql)) {
                    if (!preg_match($drop_table, $sql, $match)) {
                        return false;
                    }
                    $drops[self::dump_table_name($match[1])] = true;
                }
            }
            if (!$statements->getReturn() || !$creates || array_diff_key($drops, $creates) || !rewind($file)) {
                return false;
            }

            $statements = self::backup_statements($file);
            foreach ($statements as $sql) {
                // PHP dumps contain CREATE TABLE without the preceding mysqldump DROP.
                if (preg_match($create_table, $sql, $match)) {
                    $table = self::dump_table_name($match[1]);
                    if (!isset($drops[$table]) && $wpdb->query('DROP TABLE IF EXISTS ' . self::quote_table_name($table)) === false) {
                        return false;
                    }
                }
                if ($wpdb->query($sql) === false) {
                    return false;
                }
            }
            return $statements->getReturn();
        }
        finally {
            $wpdb->suppress_errors($previous_suppression);
            fclose($file);
        }
    }

    /**
     * Read the statement and delimiter layout emitted by the backup writers.
     *
     * @param mixed $file File.
     */
    private static function backup_statements($file): \Generator
    {
        $delimiter = ';';
        $statement = '';
        $native_dump = $native_footer = false;
        while (($line = fgets($file)) !== false) {
            $trimmed = trim($line);
            if ('' === $statement) {
                if (substr($trimmed, 0, 2) === '--') {
                    $native_dump = $native_dump || preg_match('/^-- (?:MySQL|MariaDB) dump\b/', $trimmed);
                    $native_footer = $native_footer || preg_match('/^-- Dump completed(?: on .+)?$/D', $trimmed);
                    continue;
                }
                if ('' === $trimmed || '#' === $trimmed[0]) {
                    continue;
                }
                if (preg_match('/^DELIMITER\s+(\S+)$/iD', $trimmed, $match)) {
                    $delimiter = $match[1];
                    continue;
                }
            }

            $length = strlen($delimiter);
            if (substr($trimmed, -$length) === $delimiter) {
                $sql = trim($statement . substr($trimmed, 0, -$length));
                if ('' !== $sql) {
                    set_time_limit(30);
                    yield $sql;
                }
                $statement = '';
            }
            else {
                $statement .= $line;
            }
        }
        return feof($file) && '' === trim($statement) && ';' === $delimiter && (!$native_dump || $native_footer);
    }

    /**
     * Decode a table name from a generated SQL statement.
     *
     * @param string $identifier Identifier.
     */
    private static function dump_table_name(string $identifier): string
    {
        return '`' === $identifier[0] ? str_replace('``', '`', substr($identifier, 1, -1)) : $identifier;
    }

    /**
     * Quote a table name as a single SQL identifier.
     *
     * @param string $table Table.
     */
    private static function quote_table_name(string $table): string
    {
        return '`' . str_replace('`', '``', $table) . '`';
    }

    /**
     * Find a complete, non-null unique index that can order every exported row.
     *
     * @param array $indexes Indexes.
     */
    private static function dump_cursor_columns(array $indexes): array
    {
        $keys = array();
        foreach ($indexes as $index) {
            if (0 === (int)$index['Non_unique']) {
                $keys[$index['Key_name']][(int)$index['Seq_in_index']] =
                    !empty($index['Column_name']) && empty($index['Null']) && null === $index['Sub_part']
                    && 'BTREE' === $index['Index_type'] && 'YES' === ($index['Visible'] ?? 'YES')
                    && ($index['Ignored'] ?? 'NO') === 'NO' ? $index['Column_name'] : null;
            }
        }
        if (isset($keys['PRIMARY'])) {
            $keys = array('PRIMARY' => $keys['PRIMARY']) + $keys;
        }
        foreach ($keys as $columns) {
            if (!in_array(null, $columns, true)) {
                ksort($columns);
                return array_values($columns);
            }
        }
        return array();
    }

    /**
     * Expand a composite cursor into indexable ranges, with equality on its preceding columns.
     *
     * @param array $columns Columns.
     *
     * @param array $last Last.
     */
    private static function dump_cursor_condition(array $columns, array $last): string
    {
        global $wpdb;

        $ranges = $prefix = array();
        foreach ($columns as $column) {
            $quoted = self::quote_table_name($column);
            $literal = $wpdb->prepare('%s', $last[$column]);
            $ranges[] = '(' . implode(' AND ', array_merge($prefix, array("$quoted > $literal"))) . ')';
            $prefix[] = "$quoted = $literal";
        }
        return ' WHERE ' . implode(' OR ', $ranges);
    }

    /**
     * Write a PHP-generated SQL backup in batches.
     *
     * @param mixed $SQLfilename Sqlfilename.
     *
     * @param array $_excluded_tables Excluded tables.
     *
     * @param int   $row_number Row number.
     */
    public static function queryDump_db($SQLfilename, $_excluded_tables = array(), $row_number = 500)
    {
        global $wpdb;

        $row_number = (int)$row_number;
        if ($row_number < 1) {
            return false;
        }

        return self::publish_backup($SQLfilename, static function (string $temporary) use ($wpdb, $_excluded_tables, $row_number): bool {
            $tables = $wpdb->get_col('SHOW TABLES');
            if ($wpdb->last_error || !($file = @fopen($temporary, 'wb'))) {
                return false;
            }

            $written = false;
            try {
                foreach (array_diff($tables, (array)$_excluded_tables) as $table) {
                    set_time_limit(60);
                    $table = self::quote_table_name($table);
                    $definition = $wpdb->get_row("SHOW CREATE TABLE $table", ARRAY_N);
                    if (empty($definition[1]) || $wpdb->last_error) {
                        return false;
                    }
                    $sql = $definition[1] . ";\n\n";
                    if (@fwrite($file, $sql) !== strlen($sql)) {
                        return false;
                    }

                    $indexes = stripos($definition[1], 'CREATE TABLE ') === 0
                        ? $wpdb->get_results("SHOW INDEX FROM $table", ARRAY_A) : array();
                    if ($wpdb->last_error) {
                        return false;
                    }
                    $columns = self::dump_cursor_columns($indexes);
                    $fields = array_fill_keys($columns, true);
                    $order = $columns ? ' ORDER BY ' . implode(', ', array_map([self::class, 'quote_table_name'], $columns)) : '';
                    $last = null;
                    for ($offset = 0; ; $offset += $row_number) {
                        $where = null === $last ? '' : self::dump_cursor_condition($columns, $last);
                        // Tables without a usable unique index still need positional pagination.
                        $limit = $columns ? "LIMIT $row_number" : "LIMIT $row_number OFFSET $offset";
                        $rows = $wpdb->get_results("SELECT * FROM $table$where$order $limit", ARRAY_A);
                        if ($wpdb->last_error) {
                            return false;
                        }
                        if (!$rows) {
                            break;
                        }

                        $tuples = array();
                        foreach ($rows as $row) {
                            $values = array();
                            foreach ($row as $value) {
                                $values[] = null === $value ? 'NULL' : "'" . $wpdb->remove_placeholder_escape($wpdb->_real_escape($value)) . "'";
                            }
                            $tuples[] = '(' . implode(', ', $values) . ')';
                        }
                        $sql = "INSERT INTO $table VALUES " . implode(', ', $tuples) . ";\n";
                        if (@fwrite($file, $sql) !== strlen($sql)) {
                            return false;
                        }
                        if (count($rows) < $row_number) {
                            break;
                        }
                        if ($columns) {
                            $cursor = array_intersect_key(end($rows), $fields);
                            if (count($cursor) !== count($columns)) {
                                // A key can refer to an invisible column omitted by SELECT *.
                                $columns = array();
                                $last = null;
                            }
                            elseif ($last === $cursor) {
                                return false;
                            }
                            else {
                                $last = $cursor;
                            }
                        }
                    }
                }
                $written = fflush($file);
            }
            finally {
                $closed = fclose($file);
                $wpdb->flush();
            }

            return $written && $closed;
        });
    }

    /**
     * Run mysqldump with WordPress's database connection parameters.
     *
     * @param mixed  $SQLfilename Sqlfilename.
     *
     * @param array  $_excluded_tables Excluded tables.
     *
     * @param string $mysqldump_locations Mysqldump locations.
     */
    public static function mysqlDump_db($SQLfilename, $_excluded_tables = array(), $mysqldump_locations = '')
    {
        global $wpdb;

        $executable = self::get_mysqlDump_cmd_path($mysqldump_locations);
        if (false === $executable) {
            return false;
        }
        $connection = $wpdb->parse_db_host(DB_HOST);
        if (false === $connection) {
            return false;
        }

        set_time_limit(120);
        list($host, $port, $socket) = $connection;
        $command = array($executable, '--single-transaction', '--no-create-db', '--hex-blob', '--user=' . DB_USER, '--host=' . $host);
        if (DB_PASSWORD !== '') {
            $command[] = '--password=' . DB_PASSWORD;
        }
        if (null !== $port) {
            $command[] = '--port=' . $port;
            if (null === $socket) {
                $command[] = '--protocol=TCP';
            }
        }
        if (null !== $socket) {
            $command[] = '--socket=' . $socket;
        }
        foreach ((array)$_excluded_tables as $table) {
            if (is_string($table) && '' !== $table) {
                $command[] = '--ignore-table=' . DB_NAME . '.' . $table;
            }
        }

        return self::publish_backup($SQLfilename, static function (string $temporary) use ($command): bool {
            $command[] = '--result-file=' . $temporary;
            $command[] = '--';
            $command[] = DB_NAME;
            $null = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
            $process = @proc_open($command, array(
                0 => array('file', $null, 'r'),
                1 => array('file', $null, 'w'),
                2 => array('file', $null, 'w'),
            ), $pipes, null, null, array('bypass_shell' => true));

            return is_resource($process) && proc_close($process) === 0;
        });
    }

    /**
     * Keep partial writes outside the backup list and publish only complete files.
     *
     * @param string   $filename Filename.
     *
     * @param callable $write Write.
     */
    private static function publish_backup(string $filename, callable $write): bool
    {
        $directory = realpath(dirname($filename));
        if (false === $directory || !is_dir($directory)) {
            return false;
        }
        $temporary = @tempnam($directory, '.wpopt-db-');
        if (false === $temporary) {
            return false;
        }

        try {
            if (realpath(dirname($temporary)) !== $directory || !$write($temporary)) {
                return false;
            }
            clearstatcache(true, $temporary);
            return is_file($temporary) && filesize($temporary) > 0 && @rename($temporary, $filename);
        }
        finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    /**
     * Resolve the configured executable, or search PATH and common install locations.
     *
     * @param string $mysqldump_path Mysqldump path.
     */
    public static function get_mysqlDump_cmd_path($mysqldump_path = '')
    {
        if (!function_exists('proc_open') || !function_exists('proc_close')) {
            return false;
        }

        $mysqldump_path = (string)$mysqldump_path;
        if ('' !== $mysqldump_path) {
            $path = realpath($mysqldump_path);
            return false !== $path && is_file($path) && is_executable($path) ? $path : false;
        }

        $suffix = DIRECTORY_SEPARATOR === '\\' ? '.exe' : '';
        foreach (explode(PATH_SEPARATOR, (string)getenv('PATH')) as $directory) {
            if ('' === $directory) {
                continue;
            }
            $path = realpath(trim($directory, '"') . DIRECTORY_SEPARATOR . 'mysqldump' . $suffix);
            if (false !== $path && is_file($path) && is_executable($path)) {
                return $path;
            }
        }

        $mysqldump_locations = array(
            '/usr/local/bin/mysqldump',
            '/usr/local/mysql/bin/mysqldump',
            '/usr/mysql/bin/mysqldump',
            '/usr/bin/mysqldump',
            '/opt/local/lib/mysql6/bin/mysqldump',
            '/opt/local/lib/mysql5/bin/mysqldump',
            '/opt/local/lib/mysql4/bin/mysqldump',
            '/xampp/mysql/bin/mysqldump',
            '/Program Files/xampp/mysql/bin/mysqldump',
            '/Program Files/MySQL/MySQL Server 8.0/bin/mysqldump',
            '/Program Files/MySQL/MySQL Server 6.0/bin/mysqldump',
            '/Program Files/MySQL/MySQL Server 5.5/bin/mysqldump',
            '/Program Files/MySQL/MySQL Server 5.4/bin/mysqldump',
            '/Program Files/MySQL/MySQL Server 5.1/bin/mysqldump',
            '/Program Files/MySQL/MySQL Server 5.0/bin/mysqldump',
            '/Program Files/MySQL/MySQL Server 4.1/bin/mysqldump'
        );

        foreach ($mysqldump_locations as $location) {
            $path = realpath($location . $suffix);
            if (false !== $path && is_file($path) && is_executable($path)) {
                return $path;
            }
        }

        return false;
    }

}
