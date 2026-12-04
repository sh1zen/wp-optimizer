<?php
/**
 * Object Cache Drop-in (single-file, bootstrap-safe)
 *
 * - Tries to use \WPS\core\Cache('wpopt', true) if available
 * - Uses WP_Object_Cache (in-memory) otherwise
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2024.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

// Register the API only when WordPress has no existing backend.
if (defined('ABSPATH') && !function_exists('wp_cache_init')) {
    /**
     * Load the WPS cache classes during WordPress's early cache bootstrap.
     */
    (function (): void {
        if (class_exists('\WPS\core\Cache', false)) {
            return;
        }

        // Preferred explicit source.
        if (defined('WPS_FRAMEWORK_SOURCE')) {
            $loader = rtrim((string)WPS_FRAMEWORK_SOURCE, "/\\") . DIRECTORY_SEPARATOR . 'cache-loader.php';
            if (is_file($loader)) {
                require_once $loader;
                return;
            }
        }

        $loader = dirname(__DIR__, 3) . '/vendors/wps-framework/cache-loader.php';
        if (is_file($loader)) {
            require_once $loader;
        }
    })();

    /**
     * Ensures global $wp_object_cache is always a valid object.
     * Prefers \WPS\core\Cache('wpopt', true); else uses WP_Object_Cache.
     */
    function wpopt_ensure_cache_object(): void
    {
        global $wp_object_cache;

        if (is_object($wp_object_cache)) {
            return;
        }

        // Prefer WPS cache if available and this request is allowed to use persistent cache.
        if (wpopt_should_use_persistent_object_cache() && class_exists('\WPS\core\Cache')) {
            try {
                // WordPress's zero expiry means durable data with no expiration deadline.
                // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- An object-cache.php drop-in is required to define $wp_object_cache.
                $wp_object_cache = new \WPS\core\Cache('wpopt', true, true, true, true);
                return;
            } catch (\Throwable $e) {
                error_log('object-cache.php: failed to init \\WPS\\core\\Cache: ' . $e->getMessage());
                // fall through.
            }
        }

        // Fallback to WordPress in-memory cache.
        if (!class_exists('WP_Object_Cache')) {
            require_once ABSPATH . WPINC . '/class-wp-object-cache.php';
        }

        // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- An object-cache.php drop-in is required to define $wp_object_cache.
        $wp_object_cache = new WP_Object_Cache();
    }

    /**
     * Wpopt is wps cache.
     *
     * @param mixed $cache Cache.
     * @return bool
     */
    function wpopt_is_wps_cache($cache): bool
    {
        return class_exists('\WPS\core\Cache') && $cache instanceof \WPS\core\Cache;
    }

    /**
     * Wpopt should use persistent object cache.
     *
     * @return bool
     */
    function wpopt_should_use_persistent_object_cache(): bool
    {
        if (!defined('WPOPT_ADMIN_CACHE_DISABLED') || !WPOPT_ADMIN_CACHE_DISABLED) {
            return true;
        }

        return !function_exists('is_admin') || !is_admin();
    }

    /**
     * Wpopt object cache runtime is suspended.
     *
     * @return bool
     */
    function wpopt_object_cache_runtime_is_suspended(): bool
    {
        return function_exists('wpopt_cache_runtime_is_suspended') && wpopt_cache_runtime_is_suspended('object_cache');
    }

    /**
     * Helper: safe debug dump.
     *
     * @param mixed $value Value.
     */
    function wpopt_dump($value): void
    {
        if (function_exists('wps_var_dump')) {
            wps_var_dump($value);
        }
        else {
            var_dump($value);
        }
    }

    /**
     * WordPress calls this from wp_start_object_cache()
     */
    function wp_cache_init(): void
    {
        wpopt_ensure_cache_object();
    }

    /**
     * Wp cache report.
     *
     * @return void
     */
    function wp_cache_report(): void
    {
        wpopt_ensure_cache_object();
        global $wp_object_cache;

        if (method_exists($wp_object_cache, 'report')) {
            $report = $wp_object_cache->report();
            // Some backends return report; WP core expects echo from some implementations.
            if (null !== $report) {
                wpopt_dump($report);
            }
            return;
        }

        error_log('wp_cache_report(): backend does not implement report()');
    }

    /**
     * Wp cache dump.
     *
     * @param string $group Group.
     * @param bool   $memcache Memcache.
     * @param bool   $echo Echo.
     * @return mixed
     */
    function wp_cache_dump($group = '', $memcache = false, $echo = false)
    {
        wpopt_ensure_cache_object();
        global $wp_object_cache;

        if (!method_exists($wp_object_cache, 'dump')) {
            $dump = [];
        }
        else {
            $dump = $wp_object_cache->dump($group, $memcache);
        }

        if ($echo) {
            wpopt_dump($dump);
        }

        return $dump;
    }

    /**
     * Wp cache close.
     *
     * @return mixed
     */
    function wp_cache_close()
    {
        wpopt_ensure_cache_object();
        global $wp_object_cache;

        return method_exists($wp_object_cache, 'close') ? $wp_object_cache->close() : true;
    }

    /**
     * Wp cache flush.
     *
     * @return mixed
     */
    function wp_cache_flush()
    {
        wpopt_ensure_cache_object();
        global $wp_object_cache;

        return method_exists($wp_object_cache, 'flush') ? $wp_object_cache->flush() : true;
    }

    /**
     * Wp cache flush group.
     *
     * @param mixed $group Group.
     * @return mixed
     */
    function wp_cache_flush_group($group)
    {
        wpopt_ensure_cache_object();
        global $wp_object_cache;

        return method_exists($wp_object_cache, 'flush_group') && $wp_object_cache->flush_group($group);
    }

    /**
     * Wp cache flush runtime.
     *
     * @return mixed
     */
    function wp_cache_flush_runtime()
    {
        wpopt_ensure_cache_object();
        global $wp_object_cache;

        if (wpopt_is_wps_cache($wp_object_cache)) {
            $wp_object_cache->flush_volatile();
            return true;
        }

        return $wp_object_cache instanceof WP_Object_Cache && $wp_object_cache->flush();
    }

    /**
     * Advertise the operations implemented by the selected WordPress cache backend.
     *
     * @param mixed $feature Feature.
     */
    function wp_cache_supports($feature): bool
    {
        switch ($feature) {
            case 'add_multiple':
            case 'set_multiple':
            case 'get_multiple':
            case 'delete_multiple':
                return true;
            case 'flush_runtime':
            case 'flush_group':
                wpopt_ensure_cache_object();
                global $wp_object_cache;

                return 'flush_group' === $feature
                    ? method_exists($wp_object_cache, 'flush_group')
                    : wpopt_is_wps_cache($wp_object_cache) || $wp_object_cache instanceof WP_Object_Cache;
            default:
                return false;
        }
    }

    /**
     * Wp cache add.
     *
     * @param mixed  $key Key.
     * @param mixed  $data Data.
     * @param string $group Group.
     * @param int    $expire Expire.
     * @return mixed
     */
    function wp_cache_add($key, $data, $group = '', $expire = 0)
    {
        wpopt_ensure_cache_object();
        global $wp_object_cache;

        // WP semantics: add fails if key exists.
        return $wp_object_cache->add($key, $data, $group, $expire);
    }

    /**
     * Wp cache set.
     *
     * @param mixed  $key Key.
     * @param mixed  $data Data.
     * @param string $group Group.
     * @param int    $expire Expire.
     * @return mixed
     */
    function wp_cache_set($key, $data, $group = '', $expire = 0)
    {
        wpopt_ensure_cache_object();
        global $wp_object_cache;

        if (wpopt_is_wps_cache($wp_object_cache)) {
            return $wp_object_cache->set($key, $data, $group, true, $expire);
        }

        return $wp_object_cache->set($key, $data, $group, $expire);
    }

    /**
     * Wp cache get.
     *
     * @param mixed  $key Key.
     * @param string $group Group.
     * @param bool   $force Force.
     * @param mixed  $found Found.
     * @return mixed
     */
    function wp_cache_get($key, $group = '', $force = false, &$found = null)
    {
        if (wpopt_object_cache_runtime_is_suspended()) {
            $found = false;
            return false;
        }

        wpopt_ensure_cache_object();
        global $wp_object_cache;

        /**
         * WP semantics:
         * - $found must be boolean, by-ref
         * - if value stored is false, $found must still be true
         */
        if (wpopt_is_wps_cache($wp_object_cache)) {
            return $wp_object_cache->get($key, $group, false, true, $found);
        }

        if (method_exists($wp_object_cache, 'get')) {
            return $wp_object_cache->get($key, $group, $force, $found);
        }

        // Very defensive fallback.
        $found = false;
        return false;
    }

    /**
     * Wp cache delete.
     *
     * @param mixed  $key Key.
     * @param string $group Group.
     * @return mixed
     */
    function wp_cache_delete($key, $group = '')
    {
        wpopt_ensure_cache_object();
        global $wp_object_cache;

        return $wp_object_cache->delete($key, $group);
    }

    /**
     * Wp cache replace.
     *
     * @param mixed  $key Key.
     * @param mixed  $data Data.
     * @param string $group Group.
     * @param int    $expire Expire.
     * @return mixed
     */
    function wp_cache_replace($key, $data, $group = '', $expire = 0)
    {
        wpopt_ensure_cache_object();
        global $wp_object_cache;

        return $wp_object_cache->replace($key, $data, $group, $expire);
    }

    /**
     * Wp cache add multiple.
     *
     * @param array  $data Data.
     * @param string $group Group.
     * @param int    $expire Expire.
     * @return mixed
     */
    function wp_cache_add_multiple(array $data, $group = '', $expire = 0)
    {
        wpopt_ensure_cache_object();
        global $wp_object_cache;

        if (method_exists($wp_object_cache, 'add_multiple')) {
            return $wp_object_cache->add_multiple($data, $group, $expire);
        }

        $values = [];
        foreach ($data as $key => $value) {
            $values[$key] = $wp_object_cache->add($key, $value, $group, $expire);
        }
        return $values;
    }

    /**
     * Wp cache set multiple.
     *
     * @param array  $data Data.
     * @param string $group Group.
     * @param int    $expire Expire.
     * @return mixed
     */
    function wp_cache_set_multiple(array $data, $group = '', $expire = 0)
    {
        wpopt_ensure_cache_object();
        global $wp_object_cache;

        if (method_exists($wp_object_cache, 'set_multiple')) {
            return $wp_object_cache->set_multiple($data, $group, $expire);
        }

        $values = [];
        foreach ($data as $key => $value) {
            $values[$key] = wp_cache_set($key, $value, $group, $expire);
        }
        return $values;
    }

    /**
     * Wp cache get multiple.
     *
     * @param array  $keys Keys.
     * @param string $group Group.
     * @return mixed
     */
    function wp_cache_get_multiple(array $keys, $group = '')
    {
        if (wpopt_object_cache_runtime_is_suspended()) {
            return array_fill_keys($keys, false);
        }

        wpopt_ensure_cache_object();
        global $wp_object_cache;

        if (method_exists($wp_object_cache, 'get_multiple')) {
            return $wp_object_cache->get_multiple($keys, $group);
        }

        $values = [];
        foreach ($keys as $key) {
            $found = null;
            $values[$key] = wp_cache_get($key, $group, false, $found);
        }
        return $values;
    }

    /**
     * Wp cache delete multiple.
     *
     * @param array  $keys Keys.
     * @param string $group Group.
     * @return mixed
     */
    function wp_cache_delete_multiple(array $keys, $group = '')
    {
        wpopt_ensure_cache_object();
        global $wp_object_cache;

        if (method_exists($wp_object_cache, 'delete_multiple')) {
            return $wp_object_cache->delete_multiple($keys, $group);
        }

        $values = array();
        foreach ($keys as $key) {
            $values[$key] = $wp_object_cache->delete($key, $group);
        }
        return $values;
    }

    /**
     * Wp cache switch to blog.
     *
     * @param mixed $blog_id Blog id.
     * @return mixed
     */
    function wp_cache_switch_to_blog($blog_id)
    {
        wpopt_ensure_cache_object();
        global $wp_object_cache;

        return $wp_object_cache->switch_to_blog($blog_id);
    }

    /**
     * Wp cache add global groups.
     *
     * @param mixed $groups Groups.
     * @return void
     */
    function wp_cache_add_global_groups($groups)
    {
        wpopt_ensure_cache_object();
        global $wp_object_cache;

        if (method_exists($wp_object_cache, 'add_global_groups')) {
            $wp_object_cache->add_global_groups($groups);
            return;
        }

        // Fallback for older/minimal WP_Object_Cache: store groups in property if present.
        if (property_exists($wp_object_cache, 'global_groups')) {
            $wp_object_cache->global_groups = array_unique(array_merge((array)$wp_object_cache->global_groups, (array)$groups));
        }
    }


    /**
     * Wp cache add non persistent groups.
     *
     * @param mixed $groups Groups.
     * @return void
     */
    function wp_cache_add_non_persistent_groups($groups)
    {
        wpopt_ensure_cache_object();
        global $wp_object_cache;

        if (method_exists($wp_object_cache, 'add_non_persistent_groups')) {
            $wp_object_cache->add_non_persistent_groups($groups);
            return;
        }

        // Fallback: treat them as "non persistent" by storing in a local property.
        if (property_exists($wp_object_cache, 'non_persistent_groups')) {
            $wp_object_cache->non_persistent_groups = array_unique(array_merge((array)$wp_object_cache->non_persistent_groups, (array)$groups));
        }
        elseif (property_exists($wp_object_cache, 'non_persistent_groups') === false) {
            // create property dynamically (works unless class uses typed properties).
            $wp_object_cache->non_persistent_groups = (array)$groups;
        }
    }

    /**
     * Wp cache incr.
     *
     * @param mixed  $key Key.
     * @param int    $n N.
     * @param string $group Group.
     * @return mixed
     */
    function wp_cache_incr($key, $n = 1, $group = '')
    {
        wpopt_ensure_cache_object();
        global $wp_object_cache;

        if (method_exists($wp_object_cache, 'incr')) {
            return $wp_object_cache->incr($key, $n, $group);
        }

        // Fallback: emulate incr via get/set.
        $found = null;
        $value = wp_cache_get($key, $group, false, $found);
        if (!$found) {
            $value = 0;
        }
        $value = (int)$value + (int)$n;
        wp_cache_set($key, $value, $group);
        return $value;
    }

    /**
     * Wp cache decr.
     *
     * @param mixed  $key Key.
     * @param int    $n N.
     * @param string $group Group.
     * @return mixed
     */
    function wp_cache_decr($key, $n = 1, $group = '')
    {
        wpopt_ensure_cache_object();
        global $wp_object_cache;

        if (method_exists($wp_object_cache, 'decr')) {
            return $wp_object_cache->decr($key, $n, $group);
        }

        // Fallback: emulate decr via get/set.
        $found = null;
        $value = wp_cache_get($key, $group, false, $found);
        if (!$found) {
            $value = 0;
        }
        $value = (int)$value - (int)$n;
        wp_cache_set($key, $value, $group);
        return $value;
    }
}
