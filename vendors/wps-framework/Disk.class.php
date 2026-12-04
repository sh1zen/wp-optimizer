<?php
/**
 * @author    sh1zen
 * @copyright Copyright (C) 2025.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 */

namespace WPS\core;

class Disk
{
    private static $wp_filesystem;

    public static function read($path)
    {
        if (empty($path)) {
            return '';
        }

        // writing to system rules file, may be potentially write-protected
        if ($data = @file_get_contents($path)) {
            return $data;
        }

        return self::wp_filesystem()->get_contents($path);
    }

    /**
     * @return \WP_Filesystem_Direct
     */
    private static function wp_filesystem()
    {
        if (!isset(self::$wp_filesystem)) {
            global $wp_filesystem;

            require_once(ABSPATH . '/wp-admin/includes/file.php');
            WP_Filesystem();

            self::$wp_filesystem = $wp_filesystem;
        }

        return self::$wp_filesystem;
    }

    public static function write($path, $data, $flag = FILE_APPEND): bool
    {
        if (empty($path)) {
            return false;
        }

        $container = dirname($path);

        if (self::is_suspended(UtilEnv::realpath($container, true, true))) {
            return false;
        }

        if (!file_exists($container)) {
            self::make_path($container);
        }

        // writing to system rules file, may be potentially write-protected
        if (@file_put_contents($path, $data, $flag)) {
            return true;
        }

        return self::wp_filesystem()->put_contents($path, $data);
    }

    private static function is_suspended($dir): bool
    {
        return file_exists($dir . md5($dir) . '.lock');
    }

    public static function update_path($target, $private = false, $dir_perms = false): bool
    {
        global $is_IIS;

        if (!$target = UtilEnv::realpath($target)) {
            return false;
        }

        if ($private and !$dir_perms) {
            $dir_perms = 0750;
        }

        if (!$dir_perms) {
            $dir_perms = 0777;
        }

        if (file_exists($target)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Sets explicit permissions on a plugin-owned file.
            $res = @is_dir($target) and @chmod($target, $dir_perms);
        }
        else {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Creates a plugin-owned cache/lock directory with explicit permissions.
            $res = @mkdir($target, $dir_perms, true);
        }

        if ($res) {

            /*
            * If an umask is set that modifies $dir_perms, we'll have to re-set
            * the $dir_perms correctly with chmod()
            */
            if (($dir_perms & ~umask()) != $dir_perms) {

                $target_parent = dirname($target);
                while ('.' !== $target_parent && !is_dir($target_parent) && dirname($target_parent) !== $target_parent) {
                    $target_parent = dirname($target_parent);
                }

                $folder_parts = explode('/', substr($target, strlen($target_parent) + 1));
                for ($i = 1, $c = count($folder_parts); $i <= $c; $i++) {
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Sets explicit permissions on a plugin-owned file.
                    chmod($target_parent . '/' . implode('/', array_slice($folder_parts, 0, $i)), $dir_perms);
                }
            }

            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Capability probe on a local path; WP_Filesystem would add credential prompts.
            if ($private and is_writable($target)) {

                $plugin_path = __DIR__ . "/utils/";

                if ($is_IIS) {
                    if (!file_exists($target . '/Web.config')) {
                        @copy($plugin_path . '/Web.config', $target . '/Web.config');
                    }
                }
                else {
                    if (!file_exists($target . '/.htaccess')) {
                        @copy($plugin_path . '/.htaccess', $target . '/.htaccess');
                    }
                }

                if (!file_exists($target . '/index.php')) {
                    @file_put_contents($target . '/index.php', '<?php');
                }
            }
        }

        return $res;
    }


    public static function make_path($target, $private = false, $dir_perms = false): bool
    {
        if (!$target = UtilEnv::realpath($target)) {
            return false;
        }

        if (!file_exists($target) or $private or $dir_perms) {
            return self::update_path($target, $private, $dir_perms);
        }

        return true;
    }

    /** Delete a file or purge a directory, allowing for concurrently removed targets. */
    public static function delete($target, $lifetime = 0, $identifier = ''): int
    {
        $target = UtilEnv::realpath($target, true);

        if (!$target) {
            return 0;
        }

        clearstatcache(true, $target);

        if (is_file($target)) {
            wp_delete_file($target);
            return 1;
        }

        // A cache entry may disappear after realpath() resolves it.
        if (!is_dir($target)) {
            return 0;
        }

        $target = trailingslashit($target);

        $lock_file = self::suspend_write($target);

        $deleted = self::deleter($target, $lifetime, true, $identifier, preg_quote($lock_file, '#'));

        self::resume_write($target);

        if (!$identifier and !$lifetime) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removes a plugin-owned cache/lock directory; WP_Filesystem credentials do not apply.
            @rmdir($target);
            $deleted++;
        }

        return $deleted;
    }

    /**
     * Expects that $dir is real and normalized
     */
    private static function suspend_write($dir): string
    {
        $lock_file = md5($dir) . '.lock';

        if (!@file_put_contents($dir . $lock_file, time(), 0)) {
            return '';
        }

        return $lock_file;
    }

    /**
     * @param string $exclude must be a regex
     * @param string $identifier must be a regex
     */
    private static function deleter(string $path, $lifetime = 0, $recursive = false, string $identifier = '', string $exclude = ''): int
    {
        // Recheck each directory after locking and before recursive traversal.
        clearstatcache(true, $path);
        if (!is_dir($path)) {
            return 0;
        }

        if (!$handle = @opendir($path)) {
            return 0;
        }

        UtilEnv::rise_time_limit(0);

        $deleted = 0;

        $excluded_file_quoted = empty($exclude) ? '' : "(?:^" . StringHelper::make_regex($exclude, '#') . "$)";
        $identifier_quoted = (empty($exclude) or $identifier == '*') ? '' : "(?:(?!" . StringHelper::make_regex($identifier, '#') . ")^.+$)";

        $file_matcher = trim($excluded_file_quoted . "|" . $identifier_quoted, " |");

        $time = time();

        while (false !== ($filename = readdir($handle))) {

            if ($filename == '.' or $filename == '..') {
                continue;
            }

            $file_path = $path . DIRECTORY_SEPARATOR . $filename;

            if (is_dir($file_path)) {
                if ($recursive) {
                    $deleted += self::deleter($file_path, $lifetime, $recursive, $identifier, $exclude);

                    if (!$identifier and !$lifetime) {
                        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removes a plugin-owned cache/lock directory; WP_Filesystem credentials do not apply.
                        @rmdir($path);
                        $deleted++;
                    }
                }
            }
            else {

                if ($file_matcher and preg_match("#$file_matcher#ui", $filename)) {
                    continue;
                }

                if ($lifetime) {
                    if (@filemtime($file_path) < $time - $lifetime) {
                        wp_delete_file($file_path);
                        $deleted++;
                    }
                }
                else {
                    wp_delete_file($file_path);
                    $deleted++;
                }
            }
        }

        closedir($handle);

        return $deleted;
    }

    private static function resume_write($dir): bool
    {
        $file = $dir . md5($dir) . '.lock';

        if (file_exists($file)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Return value is needed; wp_delete_file() returns nothing.
            return @unlink($dir . md5($dir) . '.lock');
        }

        return true;
    }

    public static function calc_size($directory): int
    {
        $bytesTotal = 0;
        $path = realpath($directory);

        if ($path === false || $path === '' || !file_exists($path)) {
            return 0;
        }

        clearstatcache(true, $path);

        if (is_file($path)) {
            return (int)(@filesize($path) ?: 0);
        }

        if (!is_dir($path)) {
            return 0;
        }

        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::LEAVES_ONLY,
                \RecursiveIteratorIterator::CATCH_GET_CHILD
            );

            foreach ($iterator as $object) {
                if (!$object->isFile()) {
                    continue;
                }

                $filePath = $object->getPathname();
                clearstatcache(true, $filePath);
                $bytesTotal += (int)($object->getSize() ?: 0);
            }
        } catch (\Throwable $exception) {
            return $bytesTotal;
        }

        return $bytesTotal;
    }

    public static function count_files($directory): int
    {
        $path = realpath($directory);

        if ($path === false || $path === '' || !file_exists($path)) {
            return 0;
        }

        if (is_file($path)) {
            return 1;
        }

        if (!is_dir($path)) {
            return 0;
        }

        $count = 0;

        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::LEAVES_ONLY,
                \RecursiveIteratorIterator::CATCH_GET_CHILD
            );

            foreach ($iterator as $object) {
                if ($object->isFile()) {
                    $count++;
                }
            }
        } catch (\Throwable $exception) {
            return $count;
        }

        return $count;
    }

    public static function remove_old_file($dir, $max_age = 60, $recursive = false): void
    {
        static $now_time;

        if (!$now_time) {
            $now_time = time();
        }

        $limit = $now_time - $max_age;

        $dir = realpath($dir);

        if (!is_dir($dir)) {
            return;
        }

        if (($dh = opendir($dir)) === false) {
            return;
        }

        while (($file = readdir($dh)) !== false) {

            $file = $dir . '/' . $file;

            UtilEnv::safe_time_limit(10, 240);

            if (!is_file($file)) {
                if ($recursive and is_dir($file)) {
                    self::remove_old_file($file, $max_age, $recursive);
                }
                continue;
            }

            if (filemtime($file) < $limit) {
                wp_delete_file($file);
            }
        }
        closedir($dh);
    }
}
