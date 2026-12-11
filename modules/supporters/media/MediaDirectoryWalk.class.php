<?php
/**
 * Media directory walk.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

namespace WPOptimizer\modules\supporters;

/** Keep sorted sibling lists on disk so a continuation can seek to its next entry. */
final class MediaDirectoryWalk
{
    public const ORPHAN_JOB = 'orphan-media-scanner';
    public const FOLDER_JOB = 'optimize-media-path';
    private const HEADER = "<?php exit; ?>\n";
    /**
     * Root.
     *
     * @var string
     */
    private string $root;
    /**
     * Work.
     *
     * @var string
     */
    private string $work;
    /**
     * Workspace directory.
     *
     * @var string
     */
    private string $workspace_directory;
    /**
     * Sorted.
     *
     * @var bool
     */
    private bool $sorted;

    /**
     * Set up the instance.
     *
     * @param string $root Root.
     * @param string $job Job.
     * @param bool   $sorted Sorted.
     */
    public function __construct(string $root, string $job, bool $sorted = true)
    {
        $this->root = $root;
        $this->work = self::workspace($job);
        $content = realpath(WP_CONTENT_DIR) ?: WP_CONTENT_DIR;
        $this->workspace_directory = rtrim(str_replace('\\', '/', $content), '/') . '/.wpopt-media-walks';
        $this->sorted = $sorted;
    }

    /**
     * Workspace.
     *
     * @param string $job Job.
     * @return string
     */
    private static function workspace(string $job): string
    {
        global $wpdb;

        return WP_CONTENT_DIR . '/.wpopt-media-walks/' . hash('sha256', DB_NAME . ':' . $wpdb->prefix . ':' . $job);
    }

    /**
     * Clear only the files owned by this site's walk. The job lock protects the workspace.
     *
     * @param string $job Job.
     */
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
            if (preg_match('/^[a-f0-9]{64}\.(?:php|tmp)$/D', $file->getFilename()) && !@unlink($file->getPathname())) {
                return false;
            }
        }
        return @rmdir($work);
    }

    /**
     * Walk from an existing checkpoint, accepting the old root-relative path as well.
     *
     * @param mixed $checkpoint Checkpoint.
     * @throws \RuntimeException If the operation cannot be completed.
     */
    public function entries($checkpoint): \Generator
    {
        $next = is_array($checkpoint) ? $checkpoint['next'] : $checkpoint;
        $offsets = is_array($checkpoint) && $checkpoint['root'] === $this->root ? $checkpoint['offsets'] : [];
        if (is_link(dirname($this->work)) || is_link($this->work)
            || (!is_dir($this->work) && !@mkdir($this->work, 0750, true) && !is_dir($this->work))) {
            throw new \RuntimeException('Could not open the media scan workspace.');
        }
        yield from $this->walk('', $next, $offsets, []);
    }

    /**
     * Walk.
     *
     * @param string $parent Parent.
     * @param string $next Next.
     * @param array  $offsets Offsets.
     * @param array  $position Position.
     * @return \Generator
     * @throws \RuntimeException If the operation cannot be completed.
     */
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
            if (false === $entries) {
                if ('' === $parent) {
                    throw new \RuntimeException('Could not read the root media directory.');
                }
                return;
            }
            if ($this->sorted) {
                sort($entries, SORT_STRING);
            }
            elseif ('' !== $next_entry && !in_array($next_entry, $entries, true)) {
                // A missing native-order manifest cannot supply an offset for a removed file.
                $next_entry = $next_child = '';
            }
            $this->write_entries($file, $manifest, $entries);
            unset($offsets[$parent], $entries);
        }

        $stream = @fopen($manifest, 'rb');
        if (!$stream) {
            throw new \RuntimeException('Could not read a media directory checkpoint.');
        }
        try {
            $offset = $offsets[$parent] ?? strlen(self::HEADER);
            if (!is_int($offset) || $offset < strlen(self::HEADER) || fseek($stream, $offset) !== 0) {
                throw new \RuntimeException('Could not seek to the next media file.');
            }
            $started = $this->sorted || '' === $next_entry;
            while (!feof($stream)) {
                $position[$parent] = ftell($stream);
                $line = fgets($stream);
                if (false === $line) {
                    if (!feof($stream)) {
                        throw new \RuntimeException('Could not read a saved media path.');
                    }
                    break;
                }
                $entry = base64_decode(rtrim($line, "\r\n"), true);
                if (false === $entry || '' === $entry || '.' === $entry || '..' === $entry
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
                if ($entry !== $next_entry || '' === $next_child) {
                    yield $relative => [$info, ['root' => $this->root, 'next' => $relative, 'offsets' => $position]];
                }
                if (!$info->isLink() && $info->isDir() && $this->root . $relative !== $this->workspace_directory) {
                    yield from $this->walk($relative . '/', $entry === $next_entry ? $next_child : '', $offsets, $position);
                }
            }
        }
        finally {
            fclose($stream);
        }
        // The next checkpoint can only refer to directories still in the walk.
        @unlink($manifest);
    }

    /**
     * Publish a complete list before a checkpoint can reference any offsets in it.
     *
     * @param string $file File.
     *
     * @param string $manifest Manifest.
     *
     * @param array  $entries Entries.
     * @throws \RuntimeException If the operation cannot be completed.
     */
    private function write_entries(string $file, string $manifest, array $entries): void
    {
        $temporary = $file . '.tmp';
        if ((file_exists($temporary) || is_link($temporary)) && !@unlink($temporary)) {
            throw new \RuntimeException('Could not remove an interrupted media directory listing.');
        }
        $stream = @fopen($temporary, 'xb');
        if (!$stream) {
            throw new \RuntimeException('Could not stage a media directory listing.');
        }

        try {
            if (fwrite($stream, self::HEADER) !== strlen(self::HEADER)) {
                throw new \RuntimeException('Could not write the media directory listing.');
            }
            foreach ($entries as $entry) {
                if ('.' !== $entry && '..' !== $entry) {
                    $line = base64_encode($entry) . "\n";
                    if (fwrite($stream, $line) !== strlen($line)) {
                        throw new \RuntimeException('Could not write a media directory entry.');
                    }
                }
            }
            $closed = fclose($stream);
            if (!$closed || !@rename($temporary, $manifest)) {
                throw new \RuntimeException('Could not publish the media directory listing.');
            }
        }
        finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }
}
