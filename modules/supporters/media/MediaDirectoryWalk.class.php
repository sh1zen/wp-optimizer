<?php

namespace WPOptimizer\modules\supporters;

/** Keep sorted sibling lists on disk so a continuation can seek to its next entry. */
final class MediaDirectoryWalk
{
    public const ORPHAN_JOB = 'orphan-media-scanner';
    public const FOLDER_JOB = 'optimize-media-path';
    private const HEADER = "<?php exit; ?>\n";
    private string $root;
    private string $work;
    private string $workspace_directory;
    private bool $sorted;

    public function __construct(string $root, string $job, bool $sorted = true)
    {
        $this->root = $root;
        $this->work = self::workspace($job);
        $content = realpath(WP_CONTENT_DIR) ?: WP_CONTENT_DIR;
        $this->workspace_directory = rtrim(str_replace('\\', '/', $content), '/') . '/.wpopt-media-walks';
        $this->sorted = $sorted;
    }

    private static function workspace(string $job): string
    {
        global $wpdb;

        return WP_CONTENT_DIR . '/.wpopt-media-walks/' . hash('sha256', DB_NAME . ':' . $wpdb->prefix . ':' . $job);
    }

    /** Clear only the files owned by this site's walk. The job lock protects the workspace. */
    public static function clear(string $job): bool
    {
        $work = self::workspace($job);
        if (!is_dir($work)) {
            return true;
        }
        if (is_link($work) || is_link(dirname($work))) {
            return false;
        }
        foreach (new \FilesystemIterator($work, \FilesystemIterator::SKIP_DOTS) as $file) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Return value is needed; wp_delete_file() returns nothing.
            if (preg_match('/^[a-f0-9]{64}\.(?:php|tmp)$/D', $file->getFilename()) && !@unlink($file->getPathname())) {
                return false;
            }
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removes a plugin-owned cache/lock directory; WP_Filesystem credentials do not apply.
        return @rmdir($work);
    }

    /** Walk from an existing checkpoint, accepting the old root-relative path as well. */
    public function entries($checkpoint): \Generator
    {
        $next = is_array($checkpoint) ? $checkpoint['next'] : $checkpoint;
        $offsets = is_array($checkpoint) && $checkpoint['root'] === $this->root ? $checkpoint['offsets'] : [];
        if (is_link(dirname($this->work)) || is_link($this->work)
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Creates a plugin-owned cache/lock directory with explicit permissions.
            || (!is_dir($this->work) && !@mkdir($this->work, 0750, true) && !is_dir($this->work))) {
            throw new \RuntimeException('Could not open the media scan workspace.');
        }
        yield from $this->walk('', $next, $offsets, []);
    }

    private function walk(string $parent, string $next, array $offsets, array $position): \Generator
    {
        $directory = $this->root . $parent;
        $file = $this->work . '/' . hash('sha256', $directory);
        $manifest = $file . '.php';
        [$next_entry, $next_child] = array_pad(explode('/', $next, 2), 2, '');
        if (is_link($manifest)) {
            throw new \RuntimeException('Invalid media scan workspace entry.');
        }
        if (!is_file($manifest)) {
            $entries = @scandir($directory, SCANDIR_SORT_NONE);
            if ($entries === false) {
                if ($parent === '') {
                    throw new \RuntimeException('Could not read the root media directory.');
                }
                return;
            }
            if ($this->sorted) {
                sort($entries, SORT_STRING);
            }
            elseif ($next_entry !== '' && !in_array($next_entry, $entries, true)) {
                // A missing native-order manifest cannot supply an offset for a removed file.
                $next_entry = $next_child = '';
            }
            $this->write_entries($file, $manifest, $entries);
            unset($offsets[$parent], $entries);
        }

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streams a temporary/lock file; WP_Filesystem has no stream or flock API.
        $stream = @fopen($manifest, 'rb');
        if (!$stream) {
            throw new \RuntimeException('Could not read a media directory checkpoint.');
        }
        try {
            $offset = $offsets[$parent] ?? strlen(self::HEADER);
            if (!is_int($offset) || $offset < strlen(self::HEADER) || fseek($stream, $offset) !== 0) {
                throw new \RuntimeException('Could not seek to the next media file.');
            }
            $started = $this->sorted || $next_entry === '';
            while (!feof($stream)) {
                $position[$parent] = ftell($stream);
                $line = fgets($stream);
                if ($line === false) {
                    if (!feof($stream)) {
                        throw new \RuntimeException('Could not read a saved media path.');
                    }
                    break;
                }
                $entry = base64_decode(rtrim($line, "\r\n"), true);
                if ($entry === false || $entry === '' || $entry === '.' || $entry === '..'
                    || strpos($entry, '/') !== false || strpos($entry, "\0") !== false
                    || (DIRECTORY_SEPARATOR === '\\' && strpos($entry, '\\') !== false)) {
                    throw new \RuntimeException('Invalid entry in a media directory checkpoint.');
                }
                $started = $started || $entry === $next_entry;
                if (!$started || ($this->sorted && strcmp($entry, $next_entry) < 0)) {
                    continue;
                }
                $relative = $parent . $entry;
                $info = new \SplFileInfo($this->root . $relative);
                if ($entry !== $next_entry || $next_child === '') {
                    yield $relative => [$info, ['root' => $this->root, 'next' => $relative, 'offsets' => $position]];
                }
                if (!$info->isLink() && $info->isDir() && $this->root . $relative !== $this->workspace_directory) {
                    yield from $this->walk($relative . '/', $entry === $next_entry ? $next_child : '', $offsets, $position);
                }
            }
        }
        finally {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes a stream opened with fopen(); WP_Filesystem has no stream API.
            fclose($stream);
        }
        // The next checkpoint can only refer to directories still in the walk.
        wp_delete_file($manifest);
    }

    /** Publish a complete list before a checkpoint can reference any offsets in it. */
    private function write_entries(string $file, string $manifest, array $entries): void
    {
        $temporary = $file . '.tmp';
        // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Return value is needed; wp_delete_file() returns nothing.
        if ((file_exists($temporary) || is_link($temporary)) && !@unlink($temporary)) {
            throw new \RuntimeException('Could not remove an interrupted media directory listing.');
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streams a temporary/lock file; WP_Filesystem has no stream or flock API.
        $stream = @fopen($temporary, 'xb');
        if (!$stream) {
            throw new \RuntimeException('Could not stage a media directory listing.');
        }

        try {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Writes to a stream opened with fopen(); WP_Filesystem has no stream API.
            if (fwrite($stream, self::HEADER) !== strlen(self::HEADER)) {
                throw new \RuntimeException('Could not write the media directory listing.');
            }
            foreach ($entries as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    $line = base64_encode($entry) . "\n";
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Writes to a stream opened with fopen(); WP_Filesystem has no stream API.
                    if (fwrite($stream, $line) !== strlen($line)) {
                        throw new \RuntimeException('Could not write a media directory entry.');
                    }
                }
            }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes a stream opened with fopen(); WP_Filesystem has no stream API.
            $closed = fclose($stream);
            // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Direct access is intentional for this plugin-owned path.
            if (!$closed || !@rename($temporary, $manifest)) {
                throw new \RuntimeException('Could not publish the media directory listing.');
            }
        }
        finally {
            if (is_resource($stream)) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes a stream opened with fopen(); WP_Filesystem has no stream API.
                fclose($stream);
            }
            if (is_file($temporary)) {
                wp_delete_file($temporary);
            }
        }
    }
}
