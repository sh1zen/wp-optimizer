<?php
/**
 * Dbcache.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

namespace WPOptimizer\modules\supporters;

require_once __DIR__ . '/cache_dropin.class.php';
require_once __DIR__ . '/dbcache_storage.class.php';

/**
 * Dbcache class.
 */
class DBCache extends Cache_Dispatcher
{
    /**
     * Activate.
     *
     * @param array $options Options.
     * @return bool
     */
    public static function activate($options = []): bool
    {
        if (is_bool($options)) {
            $options = array('disable_admin_cache' => $options);
        }

        $options = is_array($options) ? $options : array();
        $disable_admin_cache = !empty($options['disable_admin_cache']);
        $config = var_export($options, true);

        return CacheDropIn::install(
            CacheDropIn::DATABASE,
            "defined('WPOPT_ADMIN_CACHE_DISABLED') || define('WPOPT_ADMIN_CACHE_DISABLED', " . ($disable_admin_cache ? 'true' : 'false') . ");\n" .
            "defined('WPOPT_DB_CACHE_CONFIG') || define('WPOPT_DB_CACHE_CONFIG', " . $config . ");"
        );
    }

    /**
     * Get cache group.
     *
     * @return string
     */
    protected static function get_cache_group(): string
    {
        return DBCacheStorage::GROUP;
    }

    /**
     * Invalidate.
     *
     * @param int $blog_id Blog id.
     * @return void
     */
    public static function invalidate(int $blog_id = 0): void
    {
        DBCacheStorage::invalidate(array(), $blog_id);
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
        if (!$lifetime) {
            self::invalidate((int)$blog_id);
        }
        parent::flush($lifetime, $blog_id);
    }

    /**
     * Deactivate.
     *
     * @return void
     */
    public static function deactivate(): void
    {
        CacheDropIn::remove(CacheDropIn::DATABASE);
        self::flush();
    }
}
