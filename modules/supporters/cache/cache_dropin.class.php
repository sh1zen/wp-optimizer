<?php
/**
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 */

namespace WPOptimizer\modules\supporters;

/** Owns installation and removal of WP Optimizer's shared WordPress drop-ins. */
final class CacheDropIn
{
    public const OBJECT_CACHE = 'object-cache.php';
    public const DATABASE = 'db.php';

    private const MARKER = '// WP-Optimizer cache drop-in';
    /** An upgrade can replace an older loader by supplying its exact contents. */
    public static function install(string $name, string $configuration, ?string $previous_contents = null): bool
    {
        $path = self::path($name);
        $replacing = self::exists($path);
        if ($replacing && !self::can_replace($name, $previous_contents)) {
            return false;
        }
        if (!$replacing && $previous_contents !== null) {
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

            if (!$replacing && !self::exists($path)) {
                // Publishing with a hard link fails if another owner has just created the file.
                return @link($staged, $path);
            }

            return self::can_replace($name, $previous_contents) && @rename($staged, $path);
        } finally {
            if (is_file($staged)) {
                @unlink($staged);
            }
        }
    }

    public static function remove(string $name): bool
    {
        $path = self::path($name);

        if (self::owns($name, self::read($name)) && !@unlink($path)) {
            error_log('WP Optimizer could not remove its cache drop-in: ' . $path);
            return false;
        }

        return true;
    }

    /** @return string|false|null File contents, false on read failure, or null without a regular file. */
    public static function read(string $name)
    {
        $path = self::path($name);
        clearstatcache(true, $path);
        return is_link($path) || !is_file($path) ? null : @file_get_contents($path);
    }

    private static function exists(string $path): bool
    {
        clearstatcache(true, $path);

        return is_link($path) || file_exists($path);
    }

    private static function path(string $name): string
    {
        if ($name !== self::OBJECT_CACHE && $name !== self::DATABASE) {
            throw new \InvalidArgumentException('Unknown cache drop-in: ' . $name);
        }

        return WP_CONTENT_DIR . DIRECTORY_SEPARATOR . $name;
    }

    private static function can_replace(string $name, ?string $previous_contents): bool
    {
        $contents = self::read($name);
        return $previous_contents === null ? self::owns($name, $contents) : $contents === $previous_contents;
    }

    /** Match the generated loader and the current header. */
    private static function owns(string $name, $contents): bool
    {
        if (!is_string($contents)) {
            return false;
        }

        $contents = rtrim(str_replace("\r\n", "\n", $contents));
        $include = self::include_line($name);
        return substr($contents, -strlen($include)) === $include
            && strpos($contents, "<?php\n\n" . self::MARKER . "\n") === 0;
    }

    private static function include_line(string $name): string
    {
        return 'include_once(' . var_export(WPOPT_SUPPORTERS . 'cache/' . $name, true) . ');';
    }
}
