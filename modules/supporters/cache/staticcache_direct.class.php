<?php
/**
 * Staticcache direct.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

namespace WPOptimizer\modules\supporters;

use WPS\core\Disk;
use WPS\core\Settings;
use WPS\core\Storage;
use WPS\core\UtilEnv;
use WPOptimizer\core\Compatibility;
use WPOptimizer\core\PageTest;

require_once dirname(__DIR__, 3) . '/inc/PageTest.class.php';

/**
 * Static cache direct access class.
 */
class StaticCacheDirectAccess
{
    private const STORAGE_DIR = 'wpopt/direct-static';
    private const BOOTSTRAP_FILE = 'wpopt-static-direct.php';
    private const CONFIG_FILE = 'config.php';
    private const INDEX_DIR = 'index';
    private const SITES_DIR = 'sites';
    private const DEFAULT_USER_SCOPE = 'not_logged_in';
    private const DEFAULT_STATUS_CACHE_POLICY = array('2xx', '4xx', '5xx');

    /**
     * Activate.
     *
     * @param array $options Options.
     * @return bool
     */
    public static function activate(array $options): bool
    {
        return self::write_runtime_files($options);
    }

    /**
     * Deactivate.
     *
     * @return bool
     */
    public static function deactivate(): bool
    {
        self::clear_index();

        if (self::is_multisite_runtime()) {
            if (!self::write_route_config(self::current_site_identity())) {
                return false;
            }

            if (self::has_enabled_sites()) {
                return self::write_bootstrap();
            }

            self::delete_bootstrap();

            return !is_file(self::bootstrap_path());
        }

        self::delete_bootstrap();
        self::delete_runtime_storage();

        return !is_file(self::bootstrap_path()) && !is_file(self::config_path());
    }

    /**
     * Write runtime files.
     *
     * @param array $options Options.
     * @return bool
     */
    public static function write_runtime_files(array $options): bool
    {
        if (!self::is_supported()) {
            return false;
        }

        if (
            !Disk::make_path(self::base_dir(), true)
            || !Disk::make_path(self::sites_dir(), true)
            || !self::ensure_multisite_routes()
            || !Disk::make_path(self::index_dir(), true)
        ) {
            return false;
        }

        return self::write_config(self::build_config($options)) && self::write_bootstrap();
    }

    /**
     * Refresh installed runtime.
     *
     * @return bool
     */
    public static function refresh_installed_runtime(): bool
    {
        if (!is_file(self::bootstrap_path()) && !is_file(self::config_path()) && !self::has_site_configs()) {
            return true;
        }

        if (!is_file(self::config_path())) {
            if (self::has_site_configs()) {
                return self::write_bootstrap();
            }

            return self::write_disabled_runtime();
        }

        $options = include self::config_path();

        if (!is_array($options) || empty($options['enabled'])) {
            return self::write_disabled_runtime();
        }

        return self::write_runtime_files($options);
    }

    /**
     * Status.
     *
     * @return array
     */
    public static function status(): array
    {
        $config = array();
        if (is_file(self::config_path())) {
            $loaded_config = include self::config_path();
            $config = is_array($loaded_config) ? $loaded_config : array();
        }

        return array(
            'supported'         => self::is_supported(),
            'root_writable'     => is_writable(ABSPATH),
            'storage_writable'  => is_dir(self::base_dir()) ? is_writable(self::base_dir()) : is_writable(dirname(self::base_dir())),
            'config_enabled'    => !empty($config['enabled']),
            'config_path'       => self::config_path(),
            'bootstrap_exists'  => is_file(self::bootstrap_path()),
            'bootstrap_path'    => self::bootstrap_path(),
            'index_dir_writable' => is_dir(self::index_dir()) ? is_writable(self::index_dir()) : is_writable(dirname(self::index_dir())),
        );
    }

    /**
     * Record.
     *
     * @param string   $request_path Request path.
     * @param string   $query_string Query string.
     * @param string   $cache_key Cache key.
     * @param string   $cache_group Cache group.
     * @param array    $options Options.
     * @param int|null $expires_at Expires at.
     * @return bool
     */
    public static function record(string $request_path, string $query_string, string $cache_key, string $cache_group, array $options, ?int $expires_at = null): bool
    {
        if (empty($options['direct_access_enabled']) || !self::is_supported()) {
            return false;
        }

        if (self::is_admin_request_path($request_path) || Compatibility::path_is_woocommerce_sensitive($request_path)) {
            return false;
        }

        $user_scope = Settings::get_option($options, 'user_scope', self::DEFAULT_USER_SCOPE);
        $is_logged_in = function_exists('is_user_logged_in') && is_user_logged_in();

        if ($is_logged_in && !self::logged_in_direct_access_allowed($options)) {
            return false;
        }

        if ($is_logged_in && 'not_logged_in' === $user_scope) {
            return false;
        }

        if (!$is_logged_in && 'logged_in' === $user_scope) {
            return false;
        }

        $page_storage = wps('wpopt')->storage;
        if (null === $expires_at) {
            $page_storage->load($cache_key, $cache_group, false, 0, $expires_at);
        }
        $cache_file = $page_storage->get_path($cache_group, $cache_key);
        clearstatcache(true, $cache_file);
        $ttl = (int)$expires_at - time();
        if ($ttl <= 0 || !is_file($cache_file)) {
            return false;
        }

        $storage = self::index_storage();
        $group = self::index_group(0, $request_path);
        $key = self::index_key($request_path, $query_string, $options);
        $entry = array('cache_file' => self::relative_path(ABSPATH, $cache_file), 'cache_key' => $cache_key);
        $current = $storage->load($key, $group, false, 0, $current_expiry);
        if ($current === $entry && $current_expiry === $expires_at) {
            return true;
        }

        return $storage->set($entry, $key, $group, $ttl, true, 0, $cache_file);
    }

    /**
     * Remove an expired or orphaned route before a PHP cache miss renders.
     *
     * @param string $request_path Request path.
     *
     * @param string $query_string Query string.
     *
     * @param string $cache_group Cache group.
     *
     * @param array  $options Options.
     */
    public static function prune_request_index(string $request_path, string $query_string, string $cache_group, array $options): void
    {
        self::index_storage()->load(
            self::index_key($request_path, $query_string, $options),
            self::index_group(0, $request_path),
            false,
            0,
            $expires_at,
            static function ($entry) use ($cache_group): bool {
                $key = $entry['cache_key'] ?? '';
                if (!is_string($key) || !preg_match('/^[a-zA-Z0-9_-]+$/D', $key)) {
                    return false;
                }
                $path = wps('wpopt')->storage->get_path($cache_group, $key);
                clearstatcache(true, $path);
                return is_file($path);
            }
        );
    }

    /**
     * Direct variants of the same path share one directory.
     *
     * @param array $paths Paths.
     */
    public static function clear_paths(array $paths): void
    {
        foreach (array_unique($paths) as $path) {
            self::index_storage()->delete(self::index_group(0, $path));
        }
    }

    /**
     * Clear expired index.
     *
     * @param int $blog_id Blog id.
     * @param int $lifetime Lifetime.
     * @return void
     */
    public static function clear_expired_index(int $blog_id, int $lifetime): void
    {
        if ($lifetime > 0) {
            self::index_storage()->delete_old(self::index_group($blog_id), $lifetime);
        }
    }

    /** Age out the previous PHP index layout when refreshing the standalone reader. */
    public static function clear_legacy_indexes(): void
    {
        foreach (self::site_config_paths() as $config_path) {
            foreach (glob(dirname($config_path) . '/index/[0-9a-f][0-9a-f]', GLOB_ONLYDIR) ?: array() as $legacy_dir) {
                self::delete_directory($legacy_dir);
            }
        }
    }

    /**
     * Clear index.
     *
     * @param int $blog_id Blog id.
     * @return void
     */
    public static function clear_index(int $blog_id = 0): void
    {
        self::index_storage()->delete(self::index_group($blog_id));
    }

    /**
     * Get index size.
     *
     * @return int
     */
    public static function get_index_size(): int
    {
        return Disk::calc_size(self::index_dir());
    }

    /**
     * Get index file count.
     *
     * @return int
     */
    public static function get_index_file_count(): int
    {
        return Disk::count_files(self::index_dir());
    }

    /**
     * Get rewrite target.
     *
     * @return string
     */
    public static function get_rewrite_target(): string
    {
        return self::BOOTSTRAP_FILE;
    }

    /**
     * Get script uri path.
     *
     * @return string
     */
    public static function get_script_uri_path(): string
    {
        $target = self::get_rewrite_target();
        if ('' === $target) {
            return '';
        }

        $site_path = parse_url(home_url('/'), PHP_URL_PATH) ?: '/';

        return '/' . trim(trailingslashit($site_path) . $target, '/');
    }

    /**
     * Apache cookie rewrite condition.
     *
     * @param array $options Options.
     * @return string
     */
    public static function apache_cookie_rewrite_condition(array $options): string
    {
        $automatic_patterns = Compatibility::woocommerce_cache_cookie_patterns();

        if ((bool)Settings::get_option($options, 'no_cache_cookies_enabled', true)) {
            $patterns = array_merge($automatic_patterns, self::no_cache_cookie_patterns($options));

            if (empty($patterns)) {
                return '.+';
            }

            if (!self::logged_in_direct_access_allowed($options)) {
                $patterns = array_merge($patterns, self::logged_in_cookie_patterns());
            }

            return self::apache_cookie_pattern_condition($patterns);
        }

        if (self::logged_in_direct_access_allowed($options)) {
            return self::apache_cookie_pattern_condition($automatic_patterns);
        }

        return self::apache_cookie_pattern_condition(array_merge($automatic_patterns, self::logged_in_cookie_patterns()));
    }

    /**
     * Check whether supported.
     *
     * @return bool
     */
    public static function is_supported(): bool
    {
        $storage_is_writable = is_dir(self::base_dir())
            ? is_writable(self::base_dir())
            : is_writable(WP_CONTENT_DIR);

        return is_writable(ABSPATH) && $storage_is_writable;
    }

    /**
     * Check whether it has enabled sites.
     *
     * @return bool
     */
    public static function has_enabled_sites(): bool
    {
        foreach (self::site_config_paths() as $config_path) {
            $config = include $config_path;
            if (is_array($config) && !empty($config['enabled'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Register multisite hooks.
     *
     * @return void
     */
    public static function register_multisite_hooks(): void
    {
        if (!self::is_multisite_runtime() || !function_exists('add_action')) {
            return;
        }

        add_action('wp_initialize_site', array(self::class, 'register_site_route'), 200, 1);
        add_action('wp_uninitialize_site', array(self::class, 'unregister_site_route'), 10, 1);
    }

    /**
     * Register site route.
     *
     * @param mixed $site Site.
     * @return void
     */
    public static function register_site_route($site): void
    {
        $blog_id = self::site_blog_id($site);
        if ($blog_id <= 0) {
            return;
        }

        $identity = self::site_identity($blog_id, self::site_url($site, $blog_id));
        if (!is_file(self::config_path($identity))) {
            self::write_route_config($identity);
        }
    }

    /**
     * Unregister site route.
     *
     * @param mixed $site Site.
     * @return void
     */
    public static function unregister_site_route($site): void
    {
        $blog_id = self::site_blog_id($site);
        if ($blog_id <= 0) {
            return;
        }

        $identity = self::site_identity($blog_id, self::site_url($site, $blog_id));
        self::delete_directory(self::site_dir($identity));

        if (!self::has_enabled_sites()) {
            self::delete_bootstrap();
        }
    }

    /**
     * Remove legacy runtime.
     *
     * @return void
     */
    public static function remove_legacy_runtime(): void
    {
        $legacy_config = trailingslashit(self::base_dir()) . self::CONFIG_FILE;
        if (is_file($legacy_config)) {
            @unlink($legacy_config);
        }

        $legacy_index = trailingslashit(self::base_dir()) . self::INDEX_DIR;
        if (is_dir($legacy_index)) {
            self::delete_directory($legacy_index);
        }
    }

    /**
     * Write config.
     *
     * @param array $config Config.
     * @return bool
     */
    private static function write_config(array $config): bool
    {
        self::remove_stale_site_routes((int)($config['blog_id'] ?? 0), (string)($config['tenant'] ?? ''));

        if (!Disk::make_path(self::site_dir(), true)) {
            return false;
        }

        return Disk::write(self::config_path(), "<?php\nreturn " . var_export($config, true) . ";\n", 0);
    }

    /**
     * Build config.
     *
     * @param array $options Options.
     * @return array
     */
    private static function build_config(array $options): array
    {
        $identity = self::current_site_identity();
        $rules = (array)Settings::get_option($options, 'rules', array());
        $patterns = array();
        if ($rules) {
            require_once __DIR__ . '/staticcache_rules.class.php';
            foreach (StaticCacheRules::get_active_rules($rules) as $rule) {
                $patterns[$rule['mode']][] = StaticCacheRules::compile_pattern($rule['pattern']);
            }
        }

        return array(
            'enabled'                       => !empty($options['direct_access_enabled']) || !empty($options['enabled']),
            'abspath'                       => '',
            'blog_id'                       => $identity['blog_id'],
            'tenant'                        => $identity['tenant'],
            'site_host'                     => $identity['host'],
            'site_path'                     => $identity['path'],
            'index_dir'                     => self::relative_path(ABSPATH, self::index_dir()),
            'cache_query_args'              => !empty($options['cache_query_args']),
            'disable_admin_cache'           => (bool)Settings::get_option($options, 'disable_admin_cache', true),
            'cache_include_rules_only'      => !empty($options['cache_include_rules_only']),
            'rules'                         => $rules,
            'path_patterns'                 => $patterns,
            'user_scope'                    => Settings::get_option($options, 'user_scope', self::DEFAULT_USER_SCOPE),
            'user_agent_exclusions_enabled' => !empty($options['user_agent_exclusions_enabled']),
            'user_agent_exclusions'         => array_values((array)Settings::get_option($options, 'user_agent_exclusions', array())),
            'no_cache_cookies_enabled'      => (bool)Settings::get_option($options, 'no_cache_cookies_enabled', true),
            'no_cache_cookies'              => self::no_cache_cookie_patterns($options),
            'status_cache_policy'           => self::normalize_status_cache_policy(Settings::get_option($options, 'status_cache_policy', self::DEFAULT_STATUS_CACHE_POLICY)),
            'woocommerce_sensitive_paths'   => Compatibility::woocommerce_sensitive_paths(),
            'woocommerce_cache_query_keys'  => Compatibility::woocommerce_cache_query_keys(),
            'woocommerce_cookie_patterns'   => Compatibility::woocommerce_cache_cookie_patterns(),
            'page_builder_query_keys'       => Compatibility::page_builder_query_keys(),
        );
    }

    /**
     * Write disabled runtime.
     *
     * @return bool
     */
    private static function write_disabled_runtime(): bool
    {
        if (
            !self::is_supported()
            || !Disk::make_path(self::base_dir(), true)
            || !Disk::make_path(self::sites_dir(), true)
            || !self::ensure_multisite_routes()
        ) {
            return false;
        }

        return self::write_route_config(self::current_site_identity()) && self::write_bootstrap();
    }

    /**
     * Write bootstrap.
     *
     * @return bool
     */
    private static function write_bootstrap(): bool
    {
        return Disk::write(
            self::bootstrap_path(),
            self::script_source(self::relative_path(ABSPATH, self::sites_dir())),
            0
        );
    }

    /**
     * Base dir.
     *
     * @return string
     */
    private static function base_dir(): string
    {
        return trailingslashit(WP_CONTENT_DIR) . self::STORAGE_DIR;
    }

    /**
     * Sites dir.
     *
     * @return string
     */
    private static function sites_dir(): string
    {
        return trailingslashit(self::base_dir()) . self::SITES_DIR;
    }

    /**
     * Site dir.
     *
     * @param array|null $identity Identity.
     * @return string
     */
    private static function site_dir(?array $identity = null): string
    {
        $identity = $identity ?: self::current_site_identity();

        return trailingslashit(self::sites_dir()) . $identity['tenant'];
    }

    /**
     * Index dir.
     *
     * @param array|null $identity Identity.
     * @return string
     */
    private static function index_dir(?array $identity = null): string
    {
        return trailingslashit(self::site_dir($identity)) . self::INDEX_DIR;
    }

    /**
     * Bootstrap path.
     *
     * @return string
     */
    private static function bootstrap_path(): string
    {
        return trailingslashit(ABSPATH) . self::BOOTSTRAP_FILE;
    }

    /**
     * Delete bootstrap.
     *
     * @return void
     */
    private static function delete_bootstrap(): void
    {
        $path = self::bootstrap_path();

        if (is_file($path)) {
            @unlink($path);
        }
    }

    /**
     * Delete runtime storage.
     *
     * @return void
     */
    private static function delete_runtime_storage(): void
    {
        if (is_dir(self::base_dir())) {
            self::delete_directory(self::base_dir());
        }
    }

    /**
     * Delete directory.
     *
     * @param string $path Path.
     * @return void
     */
    private static function delete_directory(string $path): void
    {
        $path = realpath($path);
        $base = realpath(WP_CONTENT_DIR);

        if (!$path || !$base || strpos(wp_normalize_path($path), wp_normalize_path(trailingslashit($base))) !== 0) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            }
            else {
                @unlink($item->getPathname());
            }
        }

        @rmdir($path);
    }

    /**
     * Config path.
     *
     * @param array|null $identity Identity.
     * @return string
     */
    private static function config_path(?array $identity = null): string
    {
        return trailingslashit(self::site_dir($identity)) . self::CONFIG_FILE;
    }

    /**
     * Ensure multisite routes.
     *
     * @return bool
     */
    private static function ensure_multisite_routes(): bool
    {
        if (!self::is_multisite_runtime() || !function_exists('get_sites')) {
            return true;
        }

        $sites = get_sites(array('number' => 0));
        if (!is_array($sites)) {
            return false;
        }

        foreach ($sites as $site) {
            $blog_id = self::site_blog_id($site);
            if ($blog_id <= 0) {
                continue;
            }

            $identity = self::site_identity($blog_id, self::site_url($site, $blog_id));
            if (!is_file(self::config_path($identity)) && !self::write_route_config($identity)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Write route config.
     *
     * @param array $identity Identity.
     * @return bool
     */
    private static function write_route_config(array $identity): bool
    {
        self::remove_stale_site_routes((int)$identity['blog_id'], (string)$identity['tenant']);

        $config = array(
            'enabled'   => false,
            'abspath'   => '',
            'blog_id'   => $identity['blog_id'],
            'tenant'    => $identity['tenant'],
            'site_host' => $identity['host'],
            'site_path' => $identity['path'],
            'index_dir' => self::relative_path(ABSPATH, self::index_dir($identity)),
        );

        return Disk::write(
            self::config_path($identity),
            "<?php\nreturn " . var_export($config, true) . ";\n",
            0
        );
    }

    /**
     * Current site identity.
     *
     * @return array
     */
    private static function current_site_identity(): array
    {
        $blog_id = function_exists('get_current_blog_id') ? (int)get_current_blog_id() : 0;

        return self::site_identity($blog_id, home_url('/'));
    }

    /**
     * Site identity.
     *
     * @param int    $blog_id Blog id.
     * @param string $site_url Site url.
     * @return array
     */
    private static function site_identity(int $blog_id, string $site_url = ''): array
    {
        if ('' === $site_url) {
            $site_url = self::site_url(null, $blog_id);
        }

        $host = strtolower(rtrim((string)(parse_url($site_url, PHP_URL_HOST) ?: ''), '.'));
        $path = '/' . trim((string)(parse_url($site_url, PHP_URL_PATH) ?: '/'), '/');
        if ('/' !== $path) {
            $path = rtrim($path, '/');
        }

        return array(
            'blog_id' => $blog_id,
            'host'    => $host,
            'path'    => $path,
            'tenant'  => hash('sha256', $blog_id . "\n" . $host . "\n" . $path),
        );
    }

    /**
     * Site url.
     *
     * @param mixed $site Site.
     * @param int   $blog_id Blog id.
     * @return string
     */
    private static function site_url($site, int $blog_id): string
    {
        if (function_exists('get_home_url')) {
            $url = get_home_url($blog_id, '/');
            if (is_string($url) && '' !== $url) {
                return $url;
            }
        }

        if (is_object($site) && !empty($site->domain)) {
            return 'http://' . $site->domain . '/' . ltrim((string)($site->path ?? '/'), '/');
        }

        return home_url('/');
    }

    /**
     * Site blog id.
     *
     * @param mixed $site Site.
     * @return int
     */
    private static function site_blog_id($site): int
    {
        if (is_numeric($site)) {
            return (int)$site;
        }

        if (is_object($site)) {
            return (int)($site->blog_id ?? $site->id ?? 0);
        }

        return 0;
    }

    /**
     * Site config paths.
     *
     * @return array
     */
    private static function site_config_paths(): array
    {
        $paths = glob(trailingslashit(self::sites_dir()) . '*/' . self::CONFIG_FILE);

        return is_array($paths) ? $paths : array();
    }

    /**
     * Check whether it has site configs.
     *
     * @return bool
     */
    private static function has_site_configs(): bool
    {
        return !empty(self::site_config_paths());
    }

    /**
     * Remove stale site routes.
     *
     * @param int    $blog_id Blog id.
     * @param string $current_tenant Current tenant.
     * @return void
     */
    private static function remove_stale_site_routes(int $blog_id, string $current_tenant): void
    {
        foreach (self::site_config_paths() as $config_path) {
            $config = include $config_path;
            if (
                !is_array($config)
                || (int)($config['blog_id'] ?? -1) !== $blog_id
                || (string)($config['tenant'] ?? '') === $current_tenant
            ) {
                continue;
            }

            self::delete_directory(dirname($config_path));
        }
    }

    /**
     * Check whether multisite runtime.
     *
     * @return bool
     */
    private static function is_multisite_runtime(): bool
    {
        return function_exists('is_multisite') && is_multisite();
    }

    /**
     * Index storage.
     *
     * @return Storage
     */
    private static function index_storage(): Storage
    {
        static $storage;
        return $storage ?? ($storage = new Storage('wpopt', true, false, false, false, true));
    }

    /**
     * Index group.
     *
     * @param int         $blog_id Blog id.
     * @param string|null $path Path.
     * @return string
     */
    private static function index_group(int $blog_id = 0, ?string $path = null): string
    {
        $identity = $blog_id ? self::site_identity($blog_id) : self::current_site_identity();
        $group = 'direct-static/sites/' . $identity['tenant'] . '/' . self::INDEX_DIR;
        return null === $path ? $group : $group . '/' . hash('sha256', trim($path, '/'));
    }

    /**
     * Index key.
     *
     * @param string $path Path.
     * @param string $query Query.
     * @param array  $options Options.
     * @return string
     */
    private static function index_key(string $path, string $query, array $options): string
    {
        return self::signature($path, $query, self::cookie_vary_fragment($options)) . '.php';
    }

    /**
     * Signature.
     *
     * @param string $request_path Request path.
     * @param string $query_string Query string.
     * @param string $cookie_vary Cookie vary.
     * @return string
     */
    private static function signature(string $request_path, string $query_string, string $cookie_vary = ''): string
    {
        return hash(
            'sha256',
            self::current_site_identity()['tenant'] . "\n" . trim($request_path, '/') . "\n" . $query_string
            . ('' !== $cookie_vary ? "\n" . $cookie_vary : '')
        );
    }

    /**
     * Logged in direct access allowed.
     *
     * @param array $options Options.
     * @return bool
     */
    private static function logged_in_direct_access_allowed(array $options): bool
    {
        $scope = Settings::get_option($options, 'user_scope', self::DEFAULT_USER_SCOPE);

        return empty($options['disable_admin_cache']) && in_array($scope, array('both', 'logged_in'), true);
    }

    /**
     * Check whether admin request path.
     *
     * @param string $request_path Request path.
     * @return bool
     */
    private static function is_admin_request_path(string $request_path): bool
    {
        $request_path = trim($request_path, '/');

        return 'wp-admin' === $request_path || 0 === strpos($request_path, 'wp-admin/');
    }

    /**
     * Cookie vary fragment.
     *
     * @param array $options Options.
     * @return string
     */
    private static function cookie_vary_fragment(array $options): string
    {
        if (!self::logged_in_direct_access_allowed($options) || empty($_COOKIE) || !is_array($_COOKIE)) {
            return '';
        }

        $cookies = array();
        foreach ($_COOKIE as $name => $value) {
            $name = (string)$name;
            if (strpos($name, 'wordpress_logged_in_') === 0 || strpos($name, 'wordpress_sec_') === 0) {
                $cookies[$name] = (string)$value;
            }
        }

        if (empty($cookies)) {
            return '';
        }

        ksort($cookies);

        return hash('sha256', http_build_query($cookies, '', '&', PHP_QUERY_RFC3986));
    }

    /**
     * Relative path.
     *
     * @param string $base_path Base path.
     * @param string $target_path Target path.
     * @return string
     */
    private static function relative_path(string $base_path, string $target_path): string
    {
        $base_path = wp_normalize_path(trailingslashit($base_path));
        $target_path = wp_normalize_path($target_path);

        if (strpos($target_path, $base_path) === 0) {
            return ltrim(substr($target_path, strlen($base_path)), '/');
        }

        return $target_path;
    }

    /**
     * Logged in cookie patterns.
     *
     * @return array
     */
    private static function logged_in_cookie_patterns(): array
    {
        return array(
            'wordpress_logged_in_',
            'wordpress_sec_',
        );
    }

    /**
     * No cache cookie patterns.
     *
     * @param array $options Options.
     * @return array
     */
    private static function no_cache_cookie_patterns(array $options): array
    {
        $patterns = Settings::get_option($options, 'no_cache_cookies', array());

        if (is_string($patterns)) {
            $patterns = preg_split("#[\r\n]+#", $patterns);
        }

        if (!is_array($patterns)) {
            return array();
        }

        return array_values(array_unique(array_filter(array_map(static function ($pattern): string {
            return trim((string)$pattern);
        }, $patterns))));
    }

    /**
     * Normalize status cache policy.
     *
     * @param mixed $policy Policy.
     * @return array
     */
    private static function normalize_status_cache_policy($policy): array
    {
        if (is_string($policy)) {
            $policy = '' === $policy ? array() : preg_split("#[\s,]+#", $policy);
        }

        if (!is_array($policy)) {
            return self::DEFAULT_STATUS_CACHE_POLICY;
        }

        $allowed = array('2xx', '3xx', '4xx', '5xx');
        $normalized = array();

        foreach ($policy as $status_group) {
            $status_group = strtolower(trim((string)$status_group));
            if (in_array($status_group, $allowed, true)) {
                $normalized[] = $status_group;
            }
        }

        return array_values(array_unique($normalized));
    }

    /**
     * Apache cookie pattern condition.
     *
     * @param array $patterns Patterns.
     * @return string
     */
    private static function apache_cookie_pattern_condition(array $patterns): string
    {
        $patterns = array_values(array_unique(array_filter(array_map(static function ($pattern): string {
            return preg_quote(trim((string)$pattern), '#');
        }, $patterns))));

        return implode('|', $patterns);
    }

    /**
     * Script source.
     *
     * @param string $sites_path Sites path.
     * @return string
     */
    private static function script_source(string $sites_path): string
    {
        $single_config = self::is_multisite_runtime() ? '' : self::relative_path(ABSPATH, self::config_path());
        return "<?php\n\nconst WPOPT_STATIC_DIRECT_SITES_PATH = " . var_export($sites_path, true) . ";\n"
            . 'const WPOPT_STATIC_DIRECT_CONFIG = ' . var_export($single_config, true) . ";\n"
            . 'const WPOPT_STATIC_DIRECT_INDEX_PREFIX = ' . var_export(Storage::PHP_RECORD_PREFIX, true) . ";\n"
            . 'const WPOPT_STATIC_DIRECT_PAGE_TEST_ARGS = ' . var_export(PageTest::QUERY_ARGS, true) . ";\n" . <<<'PHP'

const WPOPT_STATIC_DIRECT_DEFAULT_USER_SCOPE = 'not_logged_in';
const WPOPT_STATIC_DIRECT_DEFAULT_STATUS_POLICY = array('2xx', '4xx', '5xx');

function wpopt_static_direct_is_absolute_path(string $path): bool
{
    return $path !== '' && ($path[0] === '/' || $path[0] === '\\' || preg_match('#^[A-Za-z]:[\\\\/]#', $path) === 1);
}

function wpopt_static_direct_resolve_path(string $path, ?string $base_path = null): string
{
    $path = str_replace(array('/', '\\'), DIRECTORY_SEPARATOR, $path);
    if (wpopt_static_direct_is_absolute_path($path)) {
        return $path;
    }

    return rtrim($base_path ?: __DIR__, '/\\') . DIRECTORY_SEPARATOR . ltrim($path, '/\\');
}

function wpopt_static_direct_load_config(string $request_path): array
{
    if (WPOPT_STATIC_DIRECT_CONFIG !== '') {
        $file = wpopt_static_direct_resolve_path(WPOPT_STATIC_DIRECT_CONFIG);
        $config_files = is_file($file) ? array($file) : array();
    }
    else {
        $sites_dir = wpopt_static_direct_resolve_path(WPOPT_STATIC_DIRECT_SITES_PATH);
        $config_files = glob(rtrim($sites_dir, '/\\') . DIRECTORY_SEPARATOR . '*' . DIRECTORY_SEPARATOR . 'config.php') ?: array();
    }

    $authority = trim((string)($_SERVER['HTTP_HOST'] ?? ''));
    $request_host = $authority !== '' ? parse_url('http://' . $authority, PHP_URL_HOST) : '';
    $request_host = strtolower(rtrim((string)$request_host, '.'));

    $matched = null;
    $matched_path_length = -1;
    $ambiguous = false;

    foreach ($config_files as $config_file) {
        $config = require $config_file;
        if (!is_array($config) || empty($config['tenant'])) {
            continue;
        }

        $site_host = strtolower(rtrim((string)($config['site_host'] ?? ''), '.'));
        $site_path = '/' . trim((string)($config['site_path'] ?? '/'), '/');
        if ($site_path !== '/') {
            $site_path = rtrim($site_path, '/');
        }

        $path_matches = $site_path === '/'
            || strcasecmp($request_path, $site_path) === 0
            || (strlen($request_path) > strlen($site_path)
                && strncasecmp($request_path, $site_path . '/', strlen($site_path) + 1) === 0);

        if ($site_host === '' || $request_host === '' || $site_host !== $request_host || !$path_matches) {
            continue;
        }

        $path_length = strlen($site_path);
        if ($path_length > $matched_path_length) {
            $matched = $config;
            $matched_path_length = $path_length;
            $ambiguous = false;
        }
        elseif ($path_length === $matched_path_length && ($matched['tenant'] ?? '') !== $config['tenant']) {
            $ambiguous = true;
        }
    }

    if ($ambiguous || !is_array($matched)) {
        return array('enabled' => false, 'abspath' => '', 'site_path' => '/');
    }

    return $matched;
}

function wpopt_static_direct_fallback(array $config): void
{
    $abspath = (string)($config['abspath'] ?? '');
    $abspath = $abspath === '' ? __DIR__ : wpopt_static_direct_resolve_path($abspath);
    $abspath = rtrim($abspath, '/\\') . DIRECTORY_SEPARATOR;
    if ($abspath === DIRECTORY_SEPARATOR || !is_file($abspath . 'index.php')) {
        http_response_code(404);
        exit;
    }

    chdir($abspath);
    require $abspath . 'index.php';
    exit;
}

function wpopt_static_direct_pattern_matches(string $pattern, string $value): bool
{
    $pattern = trim($pattern);
    if ($pattern === '') {
        return false;
    }

    set_error_handler(static function () {
    }, E_WARNING);
    $is_regex = @preg_match($pattern, '') !== false;
    $matched = $is_regex ? preg_match($pattern, $value) === 1 : stripos($value, $pattern) !== false;
    restore_error_handler();

    return $matched;
}

function wpopt_static_direct_request_path(array $config, string $path): string
{
    $site_path = '/' . trim((string)($config['site_path'] ?? '/'), '/');
    if ($site_path !== '/' && (stripos($path, $site_path . '/') === 0 || strcasecmp($path, $site_path) === 0)) {
        $path = substr($path, strlen($site_path));
    }

    return trim($path, '/');
}

function wpopt_static_direct_query_string(array $config, array $args): ?string
{
    if (isset($args['s']) || isset($args['preview'])) {
        return null;
    }
    if (empty($config['cache_query_args'])) {
        return '';
    }

    $args = array_diff_key($args, WPOPT_STATIC_DIRECT_PAGE_TEST_ARGS);
    ksort($args);

    return http_build_query($args, '', '&', PHP_QUERY_RFC3986);
}

function wpopt_static_direct_logged_in_allowed(array $config): bool
{
    $scope = (string)($config['user_scope'] ?? WPOPT_STATIC_DIRECT_DEFAULT_USER_SCOPE);

    return empty($config['disable_admin_cache']) && in_array($scope, array('both', 'logged_in'), true);
}

function wpopt_static_direct_has_logged_in_cookie(): bool
{
    if (empty($_COOKIE) || !is_array($_COOKIE)) {
        return false;
    }

    foreach (array_keys($_COOKIE) as $name) {
        $name = (string)$name;
        if (strpos($name, 'wordpress_logged_in_') === 0 || strpos($name, 'wordpress_sec_') === 0) {
            return true;
        }
    }

    return false;
}

function wpopt_static_direct_cookie_vary_fragment(array $config): string
{
    if (!wpopt_static_direct_logged_in_allowed($config) || empty($_COOKIE) || !is_array($_COOKIE)) {
        return '';
    }

    $cookies = array();
    foreach ($_COOKIE as $name => $value) {
        $name = (string)$name;
        if (strpos($name, 'wordpress_logged_in_') === 0 || strpos($name, 'wordpress_sec_') === 0) {
            $cookies[$name] = (string)$value;
        }
    }

    if (empty($cookies)) {
        return '';
    }

    ksort($cookies);

    return hash('sha256', http_build_query($cookies, '', '&', PHP_QUERY_RFC3986));
}

function wpopt_static_direct_cookie_is_blocked(array $config): bool
{
    if (empty($_COOKIE) || !is_array($_COOKIE)) {
        return false;
    }

    $automatic_patterns = (array)($config['woocommerce_cookie_patterns'] ?? array(
        'woocommerce_cart_hash',
        'woocommerce_items_in_cart',
        'wp_woocommerce_session_',
        'woocommerce_recently_viewed',
        'store_notice',
    ));

    foreach (array_keys($_COOKIE) as $cookie_name) {
        foreach ($automatic_patterns as $pattern) {
            if (wpopt_static_direct_pattern_matches((string)$pattern, (string)$cookie_name)) {
                return true;
            }
        }
    }

    if (!empty($config['no_cache_cookies_enabled'])) {
        $patterns = (array)($config['no_cache_cookies'] ?? array());
        if (empty($patterns)) {
            return true;
        }

        if (!wpopt_static_direct_logged_in_allowed($config)) {
            $patterns = array_values(array_unique(array_merge($patterns, array('wordpress_logged_in_', 'wordpress_sec_'))));
        }
    }
    else {
        if (wpopt_static_direct_logged_in_allowed($config)) {
            return false;
        }

        $patterns = array('wordpress_logged_in_', 'wordpress_sec_');
    }

    foreach (array_keys($_COOKIE) as $cookie_name) {
        foreach ($patterns as $pattern) {
            if (wpopt_static_direct_pattern_matches((string)$pattern, (string)$cookie_name)) {
                return true;
            }
        }
    }

    return false;
}

function wpopt_static_direct_user_agent_is_blocked(array $config): bool
{
    if (empty($config['user_agent_exclusions_enabled'])) {
        return false;
    }

    $user_agent = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
    if ($user_agent === '') {
        return false;
    }

    foreach ((array)($config['user_agent_exclusions'] ?? array()) as $pattern) {
        if (wpopt_static_direct_pattern_matches((string)$pattern, $user_agent)) {
            return true;
        }
    }

    return false;
}

function wpopt_static_direct_is_automatically_excluded(array $config, string $path): bool
{
    $path = trim(str_replace('\\', '/', $path), '/');
    foreach ((array)($config['woocommerce_sensitive_paths'] ?? array('cart', 'checkout', 'my-account')) as $sensitive_path) {
        $sensitive_path = trim(str_replace('\\', '/', (string)$sensitive_path), '/');
        if ($sensitive_path !== '' && ($path === $sensitive_path || strpos($path, $sensitive_path . '/') === 0)) {
            return true;
        }
    }

    foreach ((array)($config['woocommerce_cache_query_keys'] ?? array('add-to-cart', 'wc-api', 'wc-ajax')) as $query_key) {
        if (is_string($query_key) && array_key_exists($query_key, $_GET)) {
            return true;
        }
    }

    foreach ((array)($config['page_builder_query_keys'] ?? array()) as $query_key) {
        if (is_string($query_key) && array_key_exists($query_key, $_GET)) {
            return true;
        }
    }

    return false;
}

function wpopt_static_direct_rules_allow(array $config, string $path): bool
{
    // A shared reader can run before another site has upgraded its rules.
    if (!isset($config['path_patterns']) && !empty($config['rules'])) {
        return false;
    }

    $patterns = $config['path_patterns'] ?? array();
    if (!$patterns) {
        return true;
    }

    foreach (array('exclude', 'include') as $mode) {
        if ($mode === 'include' && empty($config['cache_include_rules_only'])) {
            return true;
        }
        foreach ($patterns[$mode] ?? array() as $pattern) {
            if ($pattern !== '' && (preg_match($pattern, $path) || preg_match($pattern, '/' . $path))) {
                return $mode === 'include';
            }
        }
    }

    return false;
}

function wpopt_static_direct_index_file(array $config, string $path, string $query_string): string
{
    $cookie_vary = wpopt_static_direct_cookie_vary_fragment($config);
    $signature = hash(
        'sha256',
        (string)($config['tenant'] ?? '') . "\n" . trim($path, '/') . "\n" . $query_string
        . ($cookie_vary !== '' ? "\n" . $cookie_vary : '')
    );

    return rtrim(wpopt_static_direct_resolve_path((string)($config['index_dir'] ?? '')), '/\\')
        . DIRECTORY_SEPARATOR . hash('sha256', trim($path, '/')) . DIRECTORY_SEPARATOR . $signature . '.php';
}

function wpopt_static_direct_status_is_allowed(array $config, int $status): bool
{
    $group = (int)floor($status / 100) . 'xx';

    return in_array($group, (array)($config['status_cache_policy'] ?? WPOPT_STATIC_DIRECT_DEFAULT_STATUS_POLICY), true);
}

function wpopt_static_direct_header_is_allowed(string $header): bool
{
    $name = strtolower(trim(strtok($header, ':') ?: ''));

    return in_array($name, array('content-type', 'location', 'x-robots-tag'), true);
}

// Rewriter indexes the original URL path. Site selection and automatic exclusions use the decoded path.
$url_path = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$decoded_path = preg_replace('#/+#', '/', rawurldecode($url_path));
$config = wpopt_static_direct_load_config($decoded_path);

if (empty($config['enabled']) || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    wpopt_static_direct_fallback($config);
}

parse_str((string)($_SERVER['QUERY_STRING'] ?? ''), $query_args);
if (($query_args['wpopt_page_test'] ?? '') === 'disabled') {
    wpopt_static_direct_fallback($config);
}

$accept = (string)($_SERVER['HTTP_ACCEPT'] ?? '');
if ($accept !== '' && stripos($accept, 'text/html') === false) {
    wpopt_static_direct_fallback($config);
}

$has_logged_in_cookie = wpopt_static_direct_has_logged_in_cookie();
$user_scope = (string)($config['user_scope'] ?? WPOPT_STATIC_DIRECT_DEFAULT_USER_SCOPE);
if (
    ($has_logged_in_cookie && !wpopt_static_direct_logged_in_allowed($config))
    || (!$has_logged_in_cookie && $user_scope === 'logged_in')
    || ($has_logged_in_cookie && $user_scope === 'not_logged_in')
    || wpopt_static_direct_cookie_is_blocked($config)
    || wpopt_static_direct_user_agent_is_blocked($config)
) {
    wpopt_static_direct_fallback($config);
}

$request_path = wpopt_static_direct_request_path($config, $url_path);
$policy_path = $url_path === $decoded_path ? $request_path : wpopt_static_direct_request_path($config, $decoded_path);
if (wpopt_static_direct_is_automatically_excluded($config, $policy_path)) {
    wpopt_static_direct_fallback($config);
}

$query_string = wpopt_static_direct_query_string($config, $query_args);
if ($query_string === null || !wpopt_static_direct_rules_allow($config, $request_path)) {
    wpopt_static_direct_fallback($config);
}

$index_file = wpopt_static_direct_index_file($config, $request_path, $query_string);
if (!is_file($index_file)) {
    wpopt_static_direct_fallback($config);
}

$index_contents = (string)@file_get_contents($index_file);
$index_prefix_length = strlen(WPOPT_STATIC_DIRECT_INDEX_PREFIX);
$index = strncmp($index_contents, WPOPT_STATIC_DIRECT_INDEX_PREFIX, $index_prefix_length) === 0
    ? @unserialize(substr($index_contents, $index_prefix_length), array('allowed_classes' => false))
    : null;
$entry = is_array($index) && (int)($index['expire'] ?? 0) >= time() ? ($index['data'] ?? null) : null;
$cache_file = is_array($entry) && !empty($entry['cache_file'])
    ? wpopt_static_direct_resolve_path((string)$entry['cache_file'])
    : '';
if (!is_array($entry) || $cache_file === '' || !is_file($cache_file)) {
    wpopt_static_direct_fallback($config);
}

$stored = @unserialize((string)@file_get_contents($cache_file), array('allowed_classes' => false));
if (!is_array($stored) || empty($stored['data']) || (!empty($stored['expire']) && (int)$stored['expire'] < time())) {
    // WordPress Storage owns cleanup and compares snapshots under its publication lock.
    wpopt_static_direct_fallback($config);
}

$payload = $stored['data'];
$status = 200;
$body = '';
$headers = array();

if (is_array($payload)) {
    $status = isset($payload['status']) ? (int)$payload['status'] : 200;
    $body = (string)($payload['body'] ?? '');
    $headers = (array)($payload['headers'] ?? array());
}
else {
    $body = (string)$payload;
}

if ($status < 100 || $status > 599 || !wpopt_static_direct_status_is_allowed($config, $status)) {
    wpopt_static_direct_fallback($config);
}

http_response_code($status);
foreach ($headers as $header) {
    if (is_string($header) && wpopt_static_direct_header_is_allowed($header)) {
        header($header, true);
    }
}

header('X-WPOpt-Static-Direct: HIT');
echo $body;
exit;
PHP;
    }
}
