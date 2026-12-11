<?php
/**
 * Cache dropin.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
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
    /**
     * An upgrade can replace an older loader by supplying its exact contents.
     *
     * @param string      $name              Drop-in file name.
     * @param string      $configuration     Loader configuration.
     * @param string|null $previous_contents Exact contents of the loader being replaced.
     * @return bool
     */
    public static function install(string $name, string $configuration, ?string $previous_contents = null): bool
    {
        $path = self::path($name);
        $replacing = self::exists($path);
        if ($replacing && !self::can_replace($name, $path, $previous_contents)) {
            return false;
        }
        if (!$replacing && null !== $previous_contents) {
            return false;
        }

        $staged = @tempnam(WP_CONTENT_DIR, '.wpopt-dropin-');
        if (false === $staged) {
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

            if (!$replacing && !self::exists($path)) {
                // Publishing with a hard link fails if another owner has just created the file.
                return @link($staged, $path);
            }

            return self::can_replace($name, $path, $previous_contents) && @rename($staged, $path);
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
        if (self::OBJECT_CACHE !== $name && self::DATABASE !== $name) {
            throw new \InvalidArgumentException('Unknown cache drop-in: ' . $name);
        }

        return WP_CONTENT_DIR . DIRECTORY_SEPARATOR . $name;
    }

    /**
     * Whether the file at the path may be overwritten.
     *
     * @param string      $name              Drop-in file name.
     * @param string      $path              Drop-in path.
     * @param string|null $previous_contents Exact contents of the loader being replaced.
     * @return bool
     */
    private static function can_replace(string $name, string $path, ?string $previous_contents): bool
    {
        if (null === $previous_contents) {
            return self::owns($name, $path);
        }

        clearstatcache(true, $path);
        return !is_link($path) && is_file($path) && @file_get_contents($path) === $previous_contents;
    }

    /**
     * Match the generated loader and the current header.
     *
     * @param string $name Drop-in file name.
     * @param string $path Drop-in path.
     * @return bool
     */
    private static function owns(string $name, string $path): bool
    {
        clearstatcache(true, $path);
        if (is_link($path) || !is_file($path)) {
            return false;
        }

        $contents = @file_get_contents($path);
        if (false === $contents) {
            return false;
        }

        $contents = rtrim(str_replace("\r\n", "\n", $contents));
        $include = self::include_line($name);
        return substr($contents, -strlen($include)) === $include
            && strpos($contents, "<?php\n\n" . self::MARKER . "\n") === 0;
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
