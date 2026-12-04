<?php
/**
 * Cache dropin.
 *
 * @package WPOptimizer
 */

namespace WPOptimizer\modules\supporters;

/** Owns installation and removal of WP Optimizer's shared WordPress drop-ins. */
final class CacheDropIn
{
    public const OBJECT_CACHE = 'object-cache.php';
    public const DATABASE = 'db.php';

    private const MARKER = '// WP-Optimizer cache drop-in';
    private const LEGACY_OBJECT_MARKER = '// WP-Optimizer object cache drop-in';

    /**
     * Install.
     *
     * @param string $name Name.
     * @param string $configuration Configuration.
     * @return bool
     */
    public static function install(string $name, string $configuration): bool
    {
        $path = self::path($name);
        if (self::exists($path) && !self::owns($name, $path)) {
            return false;
        }

        $staged = @tempnam(WP_CONTENT_DIR, '.wpopt-dropin-');
        if ($staged === false) {
            return false;
        }

        $contents = "<?php\n\n" . self::MARKER . "\n" . $configuration . "\n" . self::include_line($name) . "\n";
        try {
            if (realpath(dirname($staged)) !== realpath(WP_CONTENT_DIR)
                || @file_put_contents($staged, $contents) !== strlen($contents)) {
                return false;
            }
            if (DIRECTORY_SEPARATOR !== '\\' && !@chmod($staged, 0666 & ~umask())) {
                return false;
            }

            if (!self::exists($path)) {
                // Publishing with a hard link fails if another owner has just created the file.
                return @link($staged, $path);
            }

            return self::owns($name, $path) && @rename($staged, $path);
        } finally {
            if (is_file($staged)) {
                @unlink($staged);
            }
        }
    }

    /**
     * Remove.
     *
     * @param string $name Name.
     * @return bool
     */
    public static function remove(string $name): bool
    {
        $path = self::path($name);

        if (self::owns($name, $path) && !@unlink($path)) {
            error_log('WP Optimizer could not remove its cache drop-in: ' . $path);
            return false;
        }

        return true;
    }

    /**
     * Exists.
     *
     * @param string $path Path.
     * @return bool
     */
    private static function exists(string $path): bool
    {
        clearstatcache(true, $path);

        return is_link($path) || file_exists($path);
    }

    /**
     * Path.
     *
     * @param string $name Name.
     * @return string
     * @throws \InvalidArgumentException If the operation cannot be completed.
     */
    private static function path(string $name): string
    {
        if ($name !== self::OBJECT_CACHE && $name !== self::DATABASE) {
            throw new \InvalidArgumentException('Unknown cache drop-in: ' . $name);
        }

        return WP_CONTENT_DIR . DIRECTORY_SEPARATOR . $name;
    }

    /**
     * Match the generated loader and the header of both current and legacy drop-ins.
     *
     * @param string $name Name.
     *
     * @param string $path Path.
     */
    private static function owns(string $name, string $path): bool
    {
        clearstatcache(true, $path);
        if (is_link($path) || !is_file($path)) {
            return false;
        }

        $contents = @file_get_contents($path);
        if ($contents === false) {
            return false;
        }

        $contents = rtrim(str_replace("\r\n", "\n", $contents));
        $include = self::include_line($name);
        if (substr($contents, -strlen($include)) === $include && strpos($contents, "<?php\n\n" . self::MARKER . "\n") === 0) {
            return true;
        }

        $legacy_include = "include_once('" . WPOPT_SUPPORTERS . 'cache/' . $name . "');";
        $legacy_header = $name === self::OBJECT_CACHE
            ? self::LEGACY_OBJECT_MARKER . "\n"
            : "defined('WPOPT_ADMIN_CACHE_DISABLED') || define('WPOPT_ADMIN_CACHE_DISABLED', ";

        return substr($contents, -strlen($legacy_include)) === $legacy_include
            && strpos($contents, "<?php\n\n" . $legacy_header) === 0
            && ($name === self::OBJECT_CACHE || strpos($contents, "\ndefined('WPOPT_DB_CACHE_CONFIG') || define('WPOPT_DB_CACHE_CONFIG', ") !== false);
    }

    /**
     * Include line.
     *
     * @param string $name Name.
     * @return string
     */
    private static function include_line(string $name): string
    {
        return 'include_once(' . var_export(WPOPT_SUPPORTERS . 'cache/' . $name, true) . ');';
    }
}
