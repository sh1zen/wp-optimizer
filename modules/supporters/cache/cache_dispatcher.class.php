<?php
/**
 * Cache dispatcher.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2024.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

namespace WPOptimizer\modules\supporters;

use WPS\core\Cache;

/**
 * Cache dispatcher class.
 */
class Cache_Dispatcher
{
    /**
     * Instance.
     *
     * @var Cache_Dispatcher|null
     */
    protected static ?Cache_Dispatcher $_Instance;

    /**
     * Cache key.
     *
     * @var string
     */
    protected string $cache_key = '';

    /**
     * Lifetime.
     *
     * @var int
     */
    protected int $lifetime = 0;

    /**
     * Options.
     *
     * @var array
     */
    protected array $options = array();

    /**
     * Is cacheable.
     *
     * @var bool
     */
    protected bool $is_cacheable;

    /**
     * Set up the instance.
     *
     * @param mixed $lifetime Lifetime.
     * @param array $options Options.
     */
    protected function __construct($lifetime, array $options = [])
    {
        $this->options = $options;

        $this->lifetime = self::parse_lifetime($lifetime);

        $disable_admin_cache = $this->options['disable_admin_cache'] ?? true;
        $this->is_cacheable = !((bool)$disable_admin_cache && is_admin()) && !wps_core()->doing_jobs();

        $this->reset();

        if ($this->is_cacheable) {
            $this->launcher();
        }
    }

    /**
     * Parse lifetime.
     *
     * @param mixed $lifetime Lifetime.
     * @return mixed
     */
    private static function parse_lifetime($lifetime)
    {
        return is_numeric($lifetime) ? $lifetime : wps_timestr2seconds($lifetime);
    }

    /**
     * Reset.
     *
     * @return void
     */
    protected function reset(): void
    {
        $this->cache_key = '';
    }

    /**
     * Launcher.
     *
     * @return void
     */
    protected function launcher()
    {
    }

    /**
     * Get instance.
     *
     * @param bool  $lifetime Lifetime.
     * @param array $options Options.
     * @return Cache_Dispatcher
     */
    public static function getInstance($lifetime = false, $options = []): Cache_Dispatcher
    {
        if (!isset(static::$_Instance)) {
            static::$_Instance = new static($lifetime, $options);
        }

        return static::$_Instance;
    }

    /**
     * Activate.
     *
     * @return void
     */
    public static function activate()
    {
    }

    /**
     * Deactivate.
     *
     * @return void
     */
    public static function deactivate(): void
    {
        static::flush();
    }

    /**
     * Flush.
     *
     * @param bool $lifetime Lifetime.
     * @param int  $blog_id Blog id.
     * @return void
     */
    public static function flush($lifetime = false, $blog_id = 0): void
    {
        if ($lifetime) {
            $retention = (int)self::parse_lifetime($lifetime);
            wps('wpopt')->storage->delete_old(static::get_cache_group(), $retention, $blog_id);
            $namespace = static::get_index_namespace();
            if ('' !== $namespace) {
                StaticCacheRules::clear_missing_entries(static::get_cache_group(), $namespace, $retention, (int)$blog_id);
            }
        }
        else {
            wps('wpopt')->storage->delete(static::get_cache_group(), '', $blog_id);
        }
    }

    /**
     * Get storage cache group.
     *
     * @return string
     */
    public static function get_storage_cache_group(): string
    {
        return static::get_cache_group();
    }

    /** Identify cache layers that persist dependency rows in the SQL index. */
    protected static function get_index_namespace(): string
    {
        return '';
    }

    /**
     * Get cache group.
     *
     * @return string
     */
    protected static function get_cache_group(): string
    {
        return "cache/" . wps('wpopt')->moduleHandler->module_slug(get_called_class(), true);
    }

    /**
     * Generate key.
     *
     * @param mixed  $query Query.
     * @param string $context Context.
     * @return string
     */
    protected function generate_key($query, $context = ''): string
    {
        if (!$this->cache_key) {
            $this->cache_key = Cache::generate_key($query, $context);
        }

        return $this->cache_key;
    }

    /**
     * Request scoped cache key.
     *
     * @param string $key Key.
     * @return string
     */
    protected function request_scoped_cache_key(string $key): string
    {
        if ('' === $key) {
            return '';
        }

        $fragment = $this->get_request_cache_fragment();

        return '' === $fragment ? $key : Cache::generate_key($key . '|' . $fragment);
    }

    /**
     * Get request cache fragment.
     *
     * @return string
     */
    private function get_request_cache_fragment(): string
    {
        if (empty($this->options['cache_query_args'])) {
            return '';
        }

        $query_string = CacheRequestPolicy::normalized_query_string();

        return '' === $query_string ? '' : 'query:' . $query_string;
    }

    /**
     * Restore legacy array payloads for dispatcher subclasses.
     *
     * @param mixed $cached_data Cached data.
     */
    protected function restore_cached_object($cached_data)
    {
        if (is_array($cached_data) and !empty($cached_data)) {
            $cached_data = json_decode(json_encode($cached_data));
        }
        else {
            $cached_data = null;
        }

        return $cached_data;
    }

    /**
     * Get value from cache
     *
     * @param string $key Key.
     */
    protected function cache_get(string $key)
    {
        return wps('wpopt')->storage->get($key, static::get_cache_group());
    }

    /**
     * Set cache value
     *
     * @param string $key Key.
     * @param mixed  $value Value.
     * @param int    $expires Expires.
     */
    protected function cache_set(string $key, $value, int $expires = 0)
    {
        if (empty($key) or empty($value)) {
            return;
        }

        $expires = $expires ?: $this->lifetime;

        wps('wpopt')->storage->set($value, $key, static::get_cache_group(), $expires, true);
    }
}
