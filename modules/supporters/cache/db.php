<?php
/**
 * Db.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2024.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

use WPOptimizer\core\Compatibility;
use WPOptimizer\modules\supporters\DBCacheStorage;

if (!defined('ABSPATH')) {
    return;
}

// WP 6.1+: wp-db.php è deprecato, usa class-wpdb.php.
if (file_exists(ABSPATH . WPINC . '/class-wpdb.php')) {
    require_once ABSPATH . WPINC . '/class-wpdb.php';
} else {
    // fallback legacy.
    require_once ABSPATH . WPINC . '/wp-db.php';
}

/**
 * IMPORTANT:
 * In db.php drop-in we are loaded during require_wp_db() very early.
 * DO NOT call WP functions like is_admin(), wp_doing_ajax(), wp_doing_cron(), get_option(), etc. here.
 *
 * Also wps('wpopt') framework may not be ready yet.
 */
$WPOPT_BOOTSTRAP_EARLY = true;

// We can consider "not early" only if pluggable set of functions is available.
// (is_admin is in wp-includes/load.php, but it relies on globals and constants that may not be stable here).
if (function_exists('did_action') && did_action('plugins_loaded')) {
    $WPOPT_BOOTSTRAP_EARLY = false;
}

require_once __DIR__ . '/dbcache_storage.class.php';

// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A db.php drop-in is required to replace $wpdb.
$GLOBALS['wpdb'] = new WPOPT_DB(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);

/*
 * If you REALLY must avoid caching in admin/activation, do it lazily inside cache_disabled()
 * when WP functions are available, never here at top-level.
 */

/**
 * Database layer that extends wpdb with transparent query caching.
 */
class WPOPT_DB extends wpdb
{
    private const PROJECTED_READ_MAX_ROWS = 32;

    /**
     * Cacheable read.
     *
     * @var mixed
     */
    private $cacheable_read = null;
    /**
     * Projected read.
     *
     * @var bool
     */
    private bool $projected_read = false;
    /**
     * Suspend cached reads.
     *
     * @var bool
     */
    private bool $suspend_cached_reads = false;

    /**
     * Cache config.
     *
     * @return array
     */
    private function cache_config(): array
    {
        return defined('WPOPT_DB_CACHE_CONFIG') && is_array(WPOPT_DB_CACHE_CONFIG) ? WPOPT_DB_CACHE_CONFIG : array();
    }

    /**
     * Cache config enabled.
     *
     * @param string $key Key.
     * @param bool   $default Default.
     * @return bool
     */
    private function cache_config_enabled(string $key, bool $default = false): bool
    {
        $config = $this->cache_config();

        return array_key_exists($key, $config) ? (bool)$config[$key] : $default;
    }

    /**
     * Cache lifetime.
     *
     * @return int
     */
    private function cache_lifetime(): int
    {
        if (defined('WPOPT_CACHE_DB_LIFETIME')) {
            return max(0, (int)WPOPT_CACHE_DB_LIFETIME);
        }

        return $this->parse_lifespan((string)($this->cache_config()['lifespan'] ?? '01:00'));
    }

    /**
     * Cache store threshold.
     *
     * @return float
     */
    private function cache_store_threshold(): float
    {
        return defined('WPOPT_CACHE_DB_THRESHOLD_STORE') ? (float)WPOPT_CACHE_DB_THRESHOLD_STORE : 0.0;
    }

    /**
     * Parse lifespan.
     *
     * @param string $lifespan Lifespan.
     * @return int
     */
    private function parse_lifespan(string $lifespan): int
    {
        if (is_numeric($lifespan)) {
            return max(0, (int)$lifespan);
        }

        if (preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', trim($lifespan), $matches)) {
            return ((int)$matches[1] * 3600) + ((int)$matches[2] * 60) + (int)($matches[3] ?? 0);
        }

        return 3600;
    }

    /**
     * Cache is only enabled when the WPS framework storage is available
     * AND WP is sufficiently initialized to evaluate context (admin/ajax/cron).
     */
    private function cache_ready(): bool
    {
        // WPOPT constants must exist.
        if (!defined('WPOPT_ABSPATH')) {
            return false;
        }

        // Framework function must exist.
        if (!function_exists('wps')) {
            return false;
        }

        // wps('wpopt') may throw if container not ready; guard hard.
        try {
            $wpopt = wps('wpopt');
        } catch (\Throwable $e) {
            return false;
        }

        // storage must exist and be usable.
        return isset($wpopt->storage) && $wpopt->storage;
    }

    /**
     * Cache disabled.
     *
     * @param string $query Query.
     * @param array  $tables Tables.
     * @return bool
     */
    private function cache_disabled(string $query, array $tables): bool
    {
        // No query => no cache.
        if (!$query) {
            return true;
        }

        if (function_exists('wpopt_cache_runtime_is_suspended') && wpopt_cache_runtime_is_suspended('wp_db')) {
            return true;
        }

        // If cache backend/framework not ready => disable caching (but still work).
        if (!$this->cache_ready()) {
            return true;
        }

        // Admin/AJAX/CRON checks are only safe when WP functions exist.
        // If they don't exist yet, assume early bootstrap => disable caching.
        if (!function_exists('is_admin') || !function_exists('wp_doing_cron') || !function_exists('wp_doing_ajax')) {
            return true;
        }

        // Disable cache in these contexts.
        if (wp_doing_cron() || wp_doing_ajax()) {
            return true;
        }

        if ((!defined('WPOPT_ADMIN_CACHE_DISABLED') || WPOPT_ADMIN_CACHE_DISABLED) && is_admin()) {
            return true;
        }

        if (
            $this->request_is_compatibility_excluded()
            || $this->query_uses_woocommerce_session_storage((string)$query)
            || $this->request_has_no_cache_cookie()
            || $this->user_agent_is_excluded()
            || !$this->query_matches_selected_tables($tables)
        ) {
            return true;
        }

        // Optional: don't cache options queries.
        if (defined('WPOPT_CACHE_DB_OPTIONS') && !WPOPT_CACHE_DB_OPTIONS) {
            // $this->options is wpdb property holding options table name
            if (is_string($this->options) && strpos($query, $this->options) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Request is compatibility excluded.
     *
     * @return bool
     */
    private function request_is_compatibility_excluded(): bool
    {
        if (class_exists(Compatibility::class, false)) {
            return Compatibility::cache_bypass_reason() !== '';
        }

        $query_keys = array(
            'add-to-cart', 'wc-api', 'wc-ajax', 'preview', 'preview_id', 'preview_nonce', 'elementor-preview', 'elementor_library', 'fl_builder', 'fl_builder_ui',
            'et_fb', 'et_bfb', 'et_pb_preview', 'bricks', 'bricks_preview', 'ct_builder',
            'oxygen_iframe', 'oxy_preview_revision', 'breakdance', 'breakdance_iframe', 'breakdance_builder',
        );
        foreach ($query_keys as $query_key) {
            if (array_key_exists($query_key, $_GET)) {
                return true;
            }
        }

        foreach (array_keys(is_array($_COOKIE ?? null) ? $_COOKIE : array()) as $cookie_name) {
            foreach (array('woocommerce_cart_hash', 'woocommerce_items_in_cart', 'wp_woocommerce_session_', 'woocommerce_recently_viewed', 'store_notice') as $pattern) {
                if (strpos((string)$cookie_name, $pattern) === 0) {
                    return true;
                }
            }
        }

        $path = parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        $path = trim((string)preg_replace('#/+#', '/', rawurldecode((string)$path)), '/');
        foreach (array('cart', 'checkout', 'my-account') as $sensitive_path) {
            if ($path === $sensitive_path || strpos($path, $sensitive_path . '/') === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Query uses woocommerce session storage.
     *
     * @param string $query Query.
     * @return bool
     */
    private function query_uses_woocommerce_session_storage(string $query): bool
    {
        $query = strtolower($query);

        return strpos($query, 'woocommerce_sessions') !== false || strpos($query, '_wc_session_') !== false;
    }

    /**
     * Request has no cache cookie.
     *
     * @return bool
     */
    private function request_has_no_cache_cookie(): bool
    {
        if (!$this->cache_config_enabled('no_cache_cookies_enabled', false)) {
            return false;
        }

        if (empty($_COOKIE) || !is_array($_COOKIE)) {
            return false;
        }

        $patterns = $this->cache_config()['no_cache_cookies'] ?? array();
        if (empty($patterns) || !is_array($patterns)) {
            return true;
        }

        foreach (array_keys($_COOKIE) as $cookie_name) {
            foreach (array_filter($patterns) as $pattern) {
                if ($this->pattern_matches((string)$pattern, (string)$cookie_name)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * User agent is excluded.
     *
     * @return bool
     */
    private function user_agent_is_excluded(): bool
    {
        if (!$this->cache_config_enabled('user_agent_exclusions_enabled', false)) {
            return false;
        }

        $patterns = $this->cache_config()['user_agent_exclusions'] ?? array();
        if (empty($patterns) || !is_array($patterns)) {
            return false;
        }

        $user_agent = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
        if ('' === $user_agent) {
            return false;
        }

        foreach (array_filter($patterns) as $pattern) {
            if ($this->pattern_matches((string)$pattern, $user_agent)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Query matches selected tables.
     *
     * @param array $query_tables Query tables.
     * @return bool
     */
    private function query_matches_selected_tables(array $query_tables): bool
    {
        $config = $this->cache_config();

        if (!array_key_exists('tables', $config)) {
            return true;
        }

        $tables = $config['tables'];

        if (!is_array($tables) || empty($tables)) {
            return false;
        }

        $selected = array_values(array_unique(array_map('strtolower', array_map('strval', $tables))));
        if (empty($query_tables)) {
            return false;
        }

        return !empty(array_intersect($selected, $query_tables));
    }

    /**
     * Extract query tables.
     *
     * @param string $query Query.
     * @return array
     */
    private function extract_query_tables(string $query): array
    {
        $query = $this->strip_sql_comments($query);

        if (!is_string($query) || trim($query) === '') {
            return array();
        }

        $tables = array();
        $pattern = '/\b(?:from|join|straight_join|update|into)\s+((?:`[^`]+`|[a-zA-Z0-9_$]+)(?:\.(?:`[^`]+`|[a-zA-Z0-9_$]+))?)/i';

        if (preg_match_all($pattern, $query, $matches)) {
            foreach ($matches[1] as $table) {
                $table = $this->normalize_sql_table_identifier((string)$table);

                if ('' !== $table) {
                    $tables[] = $table;
                }
            }
        }

        return array_values(array_unique($tables));
    }

    /**
     * Extract mutated query tables.
     *
     * @param string $query Query.
     * @return array
     */
    private function extract_mutated_query_tables(string $query): array
    {
        $query = $this->strip_sql_comments($query);

        if (!is_string($query) || trim($query) === '') {
            return array();
        }

        $identifier = '((?:`[^`]+`|[a-zA-Z0-9_$]+)(?:\.(?:`[^`]+`|[a-zA-Z0-9_$]+))?)';
        $delete_start = '^\s*delete\s+(?:(?:low_priority|quick|ignore)\s+)*';
        $target = '(?:' . $identifier . ')(?:\.\*)?';
        $targets = $target . '(?:\s*,\s*' . $target . ')*';
        if (preg_match('/' . $delete_start . '(?:' . $targets . '\s+from|from\s+' . $targets . '\s+using)\s+(.+)$/is', $query, $matches)) {
            // In a joined DELETE the targets can be aliases. Invalidate the referenced physical tables.
            $references = end($matches);
            $tables = $this->extract_query_tables('FROM ' . $references);
            $table_references = preg_split('/\bwhere\b/i', $references, 2)[0];
            if (preg_match_all('/(?:^|,|\b(?:straight_join|join)\b)\s*\(*\s*' . $identifier . '/i', $table_references, $matches)) {
                foreach ($matches[1] as $table) {
                    $tables[] = $this->normalize_sql_table_identifier($table);
                }
            }
            return array_values(array_unique($tables));
        }

        $patterns = array(
            '/\binsert\s+(?:low_priority\s+|delayed\s+|high_priority\s+|ignore\s+)*into\s+' . $identifier . '/i',
            '/\breplace\s+(?:low_priority\s+|delayed\s+)?(?:into\s+)?' . $identifier . '/i',
            '/\bupdate\s+(?:low_priority\s+|ignore\s+)*' . $identifier . '/i',
            '/' . $delete_start . 'from\s+' . $identifier . '/i',
            '/\btruncate\s+(?:table\s+)?' . $identifier . '/i',
            '/\balter\s+table\s+' . $identifier . '/i',
            '/\bdrop\s+table\s+(?:if\s+exists\s+)?' . $identifier . '/i',
            '/\bcreate\s+(?:temporary\s+)?table\s+(?:if\s+not\s+exists\s+)?' . $identifier . '/i',
            '/\brename\s+table\s+' . $identifier . '/i',
        );

        $tables = array();

        foreach ($patterns as $pattern) {
            if (!preg_match($pattern, $query, $matches)) {
                continue;
            }

            $table = $this->normalize_sql_table_identifier((string)$matches[1]);
            if ('' !== $table) {
                $tables[] = $table;
            }
        }

        return array_values(array_unique($tables));
    }

    /**
     * Strip sql comments.
     *
     * @param string $query Query.
     * @return string
     */
    private function strip_sql_comments(string $query): string
    {
        $query = preg_replace('/\/\*.*?\*\//s', ' ', $query);
        $query = preg_replace('/--[^\r\n]*/', ' ', (string)$query);

        return preg_replace('/#[^\r\n]*/', ' ', (string)$query);
    }

    /**
     * Normalize sql table identifier.
     *
     * @param string $table Table.
     * @return string
     */
    private function normalize_sql_table_identifier(string $table): string
    {
        $table = trim($table);
        $table = trim($table, '`');

        if (strpos($table, '.') !== false) {
            $parts = explode('.', $table);
            $table = end($parts);
            $table = trim((string)$table, '`');
        }

        return strtolower($table);
    }

    /**
     * Pattern matches.
     *
     * @param string $pattern Pattern.
     * @param string $value Value.
     * @return bool
     */
    private function pattern_matches(string $pattern, string $value): bool
    {
        $pattern = trim($pattern);
        if ('' === $pattern) {
            return false;
        }

        return stripos($value, $pattern) !== false;
    }

    /**
     * Get normalized query string.
     *
     * @return string
     */
    private function get_normalized_query_string(): string
    {
        if (empty($_GET) || !is_array($_GET)) {
            return '';
        }

        $args = function_exists('wp_unslash') ? wp_unslash($_GET) : $_GET;
        ksort($args);

        return http_build_query($args, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Check whether it can purge cached tables.
     *
     * @return bool
     */
    private function can_purge_cached_tables(): bool
    {
        return $this->cache_config_enabled('auto_purge_content', true) && $this->cache_ready()
            && (!function_exists('wpopt_cache_auto_purge_is_suspended') || !wpopt_cache_auto_purge_is_suspended('wp_db'));
    }

    /**
     * Purge cached tables.
     *
     * @param string $query Query.
     * @return void
     */
    private function purge_cached_tables(string $query): void
    {
        if ($this->can_purge_cached_tables() && ($tables = $this->extract_mutated_query_tables($query))) {
            DBCacheStorage::invalidate($tables);
        }
    }

    /**
     * Publish table revisions again after an explicit transaction commits.
     *
     * @param array $tables Tables.
     */
    public function invalidate_committed_tables(array $tables): void
    {
        if ($tables && $this->can_purge_cached_tables()) {
            DBCacheStorage::invalidate(array_map('strtolower', $tables));
        }
    }

    /**
     * Keep reads that determine transactional ownership out of shared SQL snapshots.
     *
     * @param callable $callback Callback.
     */
    public function without_cached_reads(callable $callback)
    {
        $previous = $this->suspend_cached_reads;
        $this->suspend_cached_reads = true;
        try { return $callback(); }
        finally { $this->suspend_cached_reads = $previous; }
    }

    /**
     * Limit caching to native SELECTs issued by wpdb read accessors.
     *
     * @param mixed    $query Query.
     *
     * @param callable $read Read.
     *
     * @param bool     $projected Projected.
     */
    private function read_with_cache($query, callable $read, bool $projected = false)
    {
        $previous_query = $this->cacheable_read;
        $previous_projection = $this->projected_read;
        $this->cacheable_read = $query;
        $this->projected_read = $projected;
        try {
            return $read();
        } finally {
            $this->cacheable_read = $previous_query;
            $this->projected_read = $previous_projection;
        }
    }

    /**
     * SQL modified by another query filter must execute through wpdb.
     *
     * @param string $query Query.
     */
    private function can_cache_read(string $query): bool
    {
        global $wp_filter;

        if (!preg_match('/^\s*SELECT\s/i', $query)
            || preg_match('/\b(?:SQL_CALC_FOUND_ROWS\b|FOUND_ROWS\s*\(|INTO\s+(?:OUTFILE\b|DUMPFILE\b|@)|FOR\s+(?:UPDATE|SHARE)\b|LOCK\s+IN\s+SHARE\s+MODE\b)/i', $query)) {
            return false;
        }

        foreach (($wp_filter['query']->callbacks ?? array()) as $callbacks) {
            foreach ($callbacks as $callback) {
                if (array($this, 'remove_placeholder_escape') !== $callback['function']) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Query.
     *
     * @param mixed $query Query.
     * @return mixed
     */
    public function query($query)
    {
        $cacheable = $this->ready && is_string($query) && $query === $this->cacheable_read;
        $this->cacheable_read = null;
        if ($cacheable && !$this->suspend_cached_reads && $this->can_cache_read($query)) {
            $sql = $this->remove_placeholder_escape($query);
            $tables = $this->extract_query_tables($sql);
            if (!$this->cache_disabled($sql, $tables)) {
                return $this->query_with_cache($query, $sql, $tables, $this->projected_read);
            }
        }

        $result = parent::query($query);
        if (false !== $result && !preg_match('/^\s*SELECT\s/i', (string)$this->last_query)) {
            $this->purge_cached_tables((string)$this->last_query);
        }

        return $result;
    }

    /**
     * Restore a successful native SELECT snapshot before wpdb projects the requested result.
     *
     * @param string $query Query.
     *
     * @param string $sql Sql.
     *
     * @param array  $tables Tables.
     *
     * @param bool   $projected Projected.
     */
    private function query_with_cache(string $query, string $sql, array $tables, bool $projected)
    {
        $request_args = $this->cache_config_enabled('cache_query_args', false) ? $this->get_normalized_query_string() : '';
        $key = DBCacheStorage::key($sql, $request_args, $this->cache_config_enabled('auto_purge_content', true) ? $tables : array());
        $storage = DBCacheStorage::snapshots();
        $snapshot = $storage->load($key, DBCacheStorage::GROUP, false, 0, $expires_at, static function ($data): bool {
            return is_array($data['rows'] ?? null) && is_array($data['columns'] ?? null);
        });

        if (is_array($snapshot)) {
            $this->flush();
            $this->check_current_query = true;
            $this->last_query = $sql;
            $this->func_call = "\$db->query(\"$sql\")";
            $this->last_result = $snapshot['rows'];
            $this->col_info = $snapshot['columns'];
            $this->num_rows = count($this->last_result);

            if (function_exists('wpopt_record_cache_metric')) {
                wpopt_record_cache_metric('db', 'hit');
            }

            return $this->num_rows;
        }

        if (function_exists('wpopt_record_cache_metric')) {
            wpopt_record_cache_metric('db', 'miss');
        }

        $start = microtime(true);
        $result = parent::query($query);
        $elapsed = microtime(true) - $start;
        $lifetime = $this->cache_lifetime();

        if (false !== $result && $this->result instanceof \mysqli_result && $this->last_query === $sql
            && $lifetime > 0 && $elapsed > $this->cache_store_threshold()
            && (!$projected || $this->num_rows <= self::PROJECTED_READ_MAX_ROWS)) {
            $this->load_col_info();
            // Disk-only Storage serializes before returning and decodes each hit independently.
            $storage->set(array(
                'rows'    => $this->last_result,
                'columns' => $this->col_info ?? array(),
            ), $key, DBCacheStorage::GROUP, $lifetime);
        }

        return $result;
    }

    /**
     * Get var.
     *
     * @param mixed $query Query.
     * @param int   $x X.
     * @param int   $y Y.
     * @return mixed
     */
    public function get_var($query = null, $x = 0, $y = 0)
    {
        return $this->read_with_cache($query, function () use ($query, $x, $y) {
            return parent::get_var($query, $x, $y);
        }, true);
    }

    /**
     * Get results.
     *
     * @param mixed $query Query.
     * @param mixed $output Output.
     * @return mixed
     */
    public function get_results($query = null, $output = OBJECT)
    {
        return $this->read_with_cache($query, function () use ($query, $output) {
            return parent::get_results($query, $output);
        });
    }

    /**
     * Get col.
     *
     * @param mixed $query Query.
     * @param int   $x X.
     * @return mixed
     */
    public function get_col($query = null, $x = 0)
    {
        return $this->read_with_cache($query, function () use ($query, $x) {
            return parent::get_col($query, $x);
        });
    }

    /**
     * Get row.
     *
     * @param mixed $query Query.
     * @param mixed $output Output.
     * @param int   $y Y.
     * @return mixed
     */
    public function get_row($query = null, $output = OBJECT, $y = 0)
    {
        return $this->read_with_cache($query, function () use ($query, $output, $y) {
            return parent::get_row($query, $output, $y);
        }, true);
    }
}
