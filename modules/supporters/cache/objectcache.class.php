<?php
/**
 * Objectcache.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

namespace WPOptimizer\modules\supporters;

require_once __DIR__ . '/cache_dropin.class.php';

/**
 * Object cache class.
 */
class ObjectCache extends Cache_Dispatcher
{
    /**
     * Activate.
     *
     * @param bool $disable_admin_cache Disable admin cache.
     * @return bool
     */
    public static function activate(bool $disable_admin_cache = true): bool
    {
        return CacheDropIn::install(
            CacheDropIn::OBJECT_CACHE,
            "defined('WPOPT_ADMIN_CACHE_DISABLED') || define('WPOPT_ADMIN_CACHE_DISABLED', " . ($disable_admin_cache ? 'true' : 'false') . ");"
        );
    }

    /**
     * Deactivate.
     *
     * @return void
     */
    public static function deactivate(): void
    {
        CacheDropIn::remove(CacheDropIn::OBJECT_CACHE);

        if (function_exists('wpopt_ensure_cache_object')) {
            wp_cache_flush();
            wp_cache_close();
        }
    }

    /**
     * Flush.
     *
     * @param bool   $lifetime Lifetime.
     * @param string $blog_id Blog id.
     * @return void
     */
    public static function flush($lifetime = false, $blog_id = ''): void
    {
        if ($lifetime || !function_exists('wpopt_ensure_cache_object')) {
            return;
        }

        if ($blog_id) {
            wp_cache_flush_group($blog_id);
        }

        wp_cache_flush();
    }
}

