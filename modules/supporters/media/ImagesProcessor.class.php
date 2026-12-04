<?php
/**
 * Images processor.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2024.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

namespace WPOptimizer\modules\supporters;

const IPC_FAIL = 0;
const IPC_SUCCESS = 1;
const IPC_ALREADY_PROCESSED = 2;
const IPC_SKIP = 3;
const IPC_MEDIA_NOT_FOUND = 4;
const IPC_TIME_LIMIT = 5;
const IPC_NOT_WRITABLE = 6;

require_once WPOPT_SUPPORTERS . '/media/GD.class.php';
require_once __DIR__ . '/MediaDirectoryWalk.class.php';

use WPS\core\Settings;
use WPS\core\UtilEnv;

/**
 * Images processor class.
 */
class ImagesProcessor
{
    private const ORPHAN_SCAN_LIMIT = 128;
    private const ORPHAN_LOOKUP_SIZE = 32;

    /**
     * Settings.
     *
     * @var array
     */
    private array $settings;

    /**
     * Metadata.
     *
     * @var array
     */
    private array $metadata = [];

    /**
     * Set up the instance.
     *
     * @param array $settings Settings.
     */
    private function __construct($settings = array())
    {
        $this->settings = array_merge(
            [
                'use_imagick'          => true,
                'format'               => array(
                    'jpg'    => true,
                    'png'    => false,
                    'gif'    => true,
                    'webp'   => false,
                    'avif'   => false,
                    'others' => false
                ),
                'quality'              => 80,
                'keep_exif'            => false,
                'convert_to_webp'      => true,
                'convert_to_avif'      => false,
                'resize_larger_images' => false,
                'resize_width_px'      => 2560,
                'resize_height_px'     => 1440
            ],
            $settings
        );
    }

    /**
     * Get instance.
     *
     * @param array $settings Settings.
     * @return ImagesProcessor
     */
    public static function getInstance(array $settings = array()): ImagesProcessor
    {
        return new static($settings);
    }

    /**
     * Remove.
     *
     * @param mixed $media_id Media id.
     * @param bool  $unlink Unlink.
     * @return void
     */
    public static function remove($media_id, bool $unlink): void
    {
        $options = wps('wpopt')->options;
        $media = $options->get_by_id($media_id);

        if (!$media || 'media' !== $media['context'] || 'orphaned_media' !== $media['item']) {
            return;
        }

        if ($unlink && self::is_media_clean_candidate($media['obj_id'])) {
            $uploads = UtilEnv::wp_upload_dir('basedir');
            $root = $uploads ? realpath($uploads) : false;
            $path = realpath($media['obj_id']);
            if ($root && $path && !is_link($media['obj_id'])) {
                $root = UtilEnv::normalize_path($root, true);
                $path = UtilEnv::normalize_path($path);
                if (strpos($path, $root) === 0 && self::is_media_clean_candidate($path) && is_file($path)) {
                    $attached = self::is_attached_file($uploads, substr($path, strlen($root)));
                    if (null === $attached || (false === $attached && !self::unlink_file_safely($path))) {
                        return;
                    }
                }
            }
        }

        $options->remove_by_id($media_id);
    }

    /** Screen writable uploads in batches and checkpoint the first unfinished entry. */
    public function find_orphaned_media()
    {
        $uploads = UtilEnv::wp_upload_dir('basedir');
        $root = $uploads ? realpath($uploads) : false;
        if (!$root || !is_dir($root) || !is_readable($root)) {
            return IPC_FAIL;
        }

        $root = UtilEnv::normalize_path($root, true);
        $options = wps('wpopt')->options;
        $checkpoint = $options->get('next', 'orphaned_media_progress', 'media', '');
        if ((!$checkpoint || (is_array($checkpoint) && $checkpoint['root'] !== $root))
            && !MediaDirectoryWalk::clear(MediaDirectoryWalk::ORPHAN_JOB)) {
            return IPC_FAIL;
        }
        if (is_array($checkpoint) && $checkpoint['root'] !== $root) {
            $checkpoint = '';
        }

        $remaining = self::ORPHAN_SCAN_LIMIT;
        $visited = 0;
        $paths = [];
        $uploads_prefix = UtilEnv::normalize_path($uploads, true);
        $walk = new MediaDirectoryWalk($root, MediaDirectoryWalk::ORPHAN_JOB);
        foreach ($walk->entries($checkpoint) as $relative => [$file, $position]) {
            $paused = (0 === $visited++ % self::ORPHAN_LOOKUP_SIZE) && $this->do_pause('orphan-media-scanner');
            if ($paused || !$remaining || UtilEnv::safe_time_limit(3, 60) === false) {
                if (!$options->upsert('next', 'orphaned_media_progress', $paths ? $batch_start : $position, 'media')) {
                    return IPC_FAIL;
                }
                return $paused ? IPC_SKIP : IPC_TIME_LIMIT;
            }

            if ($file->isLink() || !self::is_media_clean_candidate($relative) || !$file->isFile() || !$file->isWritable()) {
                continue;
            }

            if (!$paths) {
                $batch_start = $position;
            }
            $paths[$relative] = $uploads_prefix . $relative;
            $remaining--;
            if (count($paths) === self::ORPHAN_LOOKUP_SIZE) {
                if (!self::record_orphans($root, $paths, $batch_start)) {
                    return IPC_FAIL;
                }
                $paths = [];
            }
        }

        if (($paths && !self::record_orphans($root, $paths, $batch_start))
            || !MediaDirectoryWalk::clear(MediaDirectoryWalk::ORPHAN_JOB)) {
            return IPC_FAIL;
        }
        $options->remove_all('media', 'orphaned_media_progress');
        return IPC_SUCCESS;
    }

    /**
     * Persist the batch start before querying, then record only provably unreferenced files.
     *
     * @param string $root Root.
     *
     * @param array  $paths Paths.
     *
     * @param array  $position Position.
     */
    private static function record_orphans(string $root, array $paths, array $position): bool
    {
        $options = wps('wpopt')->options;
        if (!$options->upsert('next', 'orphaned_media_progress', $position, 'media')) {
            return false;
        }

        $metadata = MediaMetadata::bootstrap();
        $direct = $metadata->directly_attached_paths($paths);
        if (null === $direct) {
            return false;
        }
        $paths = array_diff_key($paths, $direct);
        $candidates = $metadata->attachment_reference_candidates_for_paths($paths);
        if (null === $candidates) {
            return false;
        }

        $attachment_files = [];
        foreach ($paths as $relative => $path) {
            $key = self::file_reference_key($path);
            foreach ($candidates[$relative] as $id) {
                if (!array_key_exists($id, $attachment_files)) {
                    $attachment_files[$id] = self::attachment_references((int)$id);
                }
                $references = $attachment_files[$id];
                if (null === $references || isset($references[$key])) {
                    continue 2;
                }
            }

            $file = new \SplFileInfo($root . $relative);
            if (!$file->isLink() && $file->isFile() && $file->isWritable()
                && !$options->upsert($file->getPathname(), 'orphaned_media', [
                    'size' => $file->getSize(), 'time' => $file->getCTime(),
                ], 'media')) {
                return false;
            }
        }
        return true;
    }

    /**
     * Check whether attached file.
     *
     * @param string $uploads Uploads.
     * @param string $relative Relative.
     * @return bool|null
     */
    private static function is_attached_file(string $uploads, string $relative): ?bool
    {
        $path = UtilEnv::normalize_path($uploads, true) . $relative;
        if (wps_attachment_path_to_postid($path)) {
            return true;
        }

        $candidates = MediaMetadata::bootstrap()->attachment_reference_candidates($relative, $path);
        if (null === $candidates) {
            return null;
        }
        $key = self::file_reference_key($path);
        foreach ($candidates as $id) {
            $references = self::attachment_references((int)$id);
            if (null === $references || isset($references[$key])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Do pause.
     *
     * @param mixed $context Context.
     * @return bool
     */
    public function do_pause($context): bool
    {
        return wps('wpopt')->options->get("status", $context, "media", '', false) === 'paused';
    }

    /** Advance the batch cursor only after an attachment finishes processing. */
    public function scan_media()
    {
        global $wpdb;

        $options = wps('wpopt')->options;
        $scannedID = (int)$options->get('last_scanned_postID', 'scan_media', 'media', 0);

        while (UtilEnv::safe_time_limit(5, 60) !== false) {
            $post_ids = $wpdb->get_col("SELECT ID FROM $wpdb->posts WHERE post_type = 'attachment' AND ID > $scannedID AND post_mime_type LIKE '%image%' ORDER BY ID ASC LIMIT 30");

            if (empty($post_ids)) {
                return $wpdb->last_error ? IPC_FAIL : IPC_SUCCESS;
            }

            $optimized = [];
            $status = IPC_SUCCESS;
            foreach ($post_ids as $post_id) {
                if ($this->do_pause('optimization')) {
                    $status = IPC_SKIP;
                    break;
                }

                $result = $this->scan_post($post_id);
                if (IPC_TIME_LIMIT === $result || IPC_FAIL === $result) {
                    $status = $result;
                    break;
                }

                $scannedID = (int)$post_id;
                $optimized[] = $post_id;
                do_action('wpopt_media_optimized', $post_id);
            }

            if ($optimized) {
                wps()->options->remove_by_container($optimized);
                if (!$options->upsert('last_scanned_postID', 'scan_media', $scannedID, 'media')) {
                    return IPC_FAIL;
                }
            }
            if (IPC_SUCCESS !== $status) {
                return $status;
            }
        }

        return IPC_TIME_LIMIT;
    }

    /**
     * Optimize an attachment and publish completed changes before releasing their sources.
     *
     * @param mixed $attachment_id Attachment id.
     */
    public function scan_post($attachment_id)
    {
        if (UtilEnv::safe_time_limit(6, 60) === false) {
            return IPC_TIME_LIMIT;
        }

        $original = wp_get_attachment_metadata($attachment_id, true);
        if (!$original) {
            return IPC_MEDIA_NOT_FOUND;
        }

        $attached = get_post_meta($attachment_id, '_wp_attached_file', true);
        $file = $original['file'] ?? '';
        $file = $file ?: $attached;
        if (!$file) {
            return IPC_MEDIA_NOT_FOUND;
        }

        $metadata = $original;
        if (!isset($metadata['sizes']) || !is_array($metadata['sizes'])) {
            $metadata['sizes'] = [];
        }

        $sub_path = dirname($file);
        $sub_path = '.' === $sub_path ? '' : UtilEnv::normalize_path($sub_path, true);
        $container = UtilEnv::normalize_path(UtilEnv::wp_upload_dir('basedir'), true) . $sub_path;
        $processed = [];
        $removed_sizes = [];
        $main = $this->process_attachment_image($container . basename($file), $processed);
        if (IPC_MEDIA_NOT_FOUND === $main || IPC_TIME_LIMIT === $main) {
            return $main;
        }

        if (is_array($main)) {
            $metadata['file'] = $sub_path . basename($main['file']);
            $metadata['width'] = $main['width'];
            $metadata['height'] = $main['height'];
            $metadata['filesize'] = $main['filesize'];
        }

        $status = IPC_SUCCESS;
        if (isset($metadata['original_image'])) {
            $image = $this->process_attachment_image($container . $metadata['original_image'], $processed);
            if (is_array($image)) {
                $metadata['original_image'] = basename($image['file']);
            }
            elseif (IPC_MEDIA_NOT_FOUND === $image) {
                unset($metadata['original_image']);
            }
            elseif (IPC_TIME_LIMIT === $image) {
                $status = IPC_TIME_LIMIT;
            }
        }

        $max_width = Settings::get_option($this->settings, 'resize_width_px', 2560);
        $max_height = Settings::get_option($this->settings, 'resize_height_px', 1440);
        $remove_oversized = Settings::check($this->settings, 'resize_larger_images') &&
            is_numeric($max_width) && is_numeric($max_height);

        if (IPC_SUCCESS === $status) {
            foreach ($metadata['sizes'] as $size => $image) {
                $path = $container . $image['file'];
                if ($remove_oversized && strpos((string)$size, 'x') !== false) {
                    [$width, $height] = explode('x', $size, 2);
                    if (is_numeric($width) && is_numeric($height) && ($width > $max_width || $height > $max_height)) {
                        $removed_sizes[] = $path;
                        unset($metadata['sizes'][$size]);
                        continue;
                    }
                }

                $result = $this->process_attachment_image($path, $processed);
                if (is_array($result)) {
                    $result['file'] = basename($result['file']);
                    unset($result['wpopt']);
                    $metadata['sizes'][$size] = array_merge($image, $result);
                }
                elseif (IPC_MEDIA_NOT_FOUND === $result) {
                    unset($metadata['sizes'][$size]);
                }
                elseif (IPC_TIME_LIMIT === $result) {
                    $status = IPC_TIME_LIMIT;
                    break;
                }
            }
        }

        if (!$this->save_attachment($attachment_id, $original, $metadata, $attached, is_array($main) ? $main : null)) {
            // An unsuccessful write can leave a reference to either version.
            // Keep the sources and discard outputs only when the stored state is readable.
            $references = self::attachment_references($attachment_id);
            $post = get_post($attachment_id);
            foreach ($processed as $source => $image) {
                if (null !== $references && $post && $source !== $image['file'] &&
                    !isset($references[self::file_reference_key($image['file'])]) &&
                    UtilEnv::path_to_url($image['file'], true) !== $post->guid) {
                    self::unlink_file_safely($image['file']);
                }
            }
            return IPC_FAIL;
        }

        if ($processed || $removed_sizes) {
            $references = self::attachment_references($attachment_id);
            if (null === $references) {
                return IPC_FAIL;
            }

            foreach ($processed as $source => $image) {
                if (!isset($references[self::file_reference_key($image['file'])])) {
                    continue;
                }
                $this->publish_optimization($image);
                if ($source !== $image['file'] && !isset($references[self::file_reference_key($source)])) {
                    self::unlink_file_safely($source);
                }
            }
            foreach ($removed_sizes as $path) {
                if (!isset($references[self::file_reference_key($path)])) {
                    self::unlink_file_safely($path);
                }
            }
        }

        return $status;
    }

    /**
     * Reuse the result when several attachment entries share one file.
     *
     * @param string $path Path.
     *
     * @param array  $processed Processed.
     */
    private function process_attachment_image(string $path, array &$processed)
    {
        $path = UtilEnv::normalize_path($path);
        if (isset($processed[$path])) {
            return $processed[$path];
        }

        $result = $this->process_image($path);
        if (is_array($result)) {
            $processed[$path] = $result;
        }
        return $result;
    }

    /**
     * Persist through WordPress's metadata routing and restore previous values on failure.
     *
     * @param int        $id Id.
     *
     * @param array      $original Original.
     *
     * @param array      $metadata Metadata.
     *
     * @param string     $attached Attached.
     *
     * @param array|null $main Main.
     */
    private function save_attachment(int $id, array $original, array $metadata, string $attached, ?array $main): bool
    {
        global $wpdb;

        if (null !== $main) {
            $post = get_post($id);
            if (!$post || $wpdb->update($wpdb->posts, [
                'post_mime_type' => $main['mime-type'],
                'guid' => UtilEnv::path_to_url($main['file'], true),
            ], ['ID' => $id]) === false) {
                return false;
            }
        }

        $saved = wp_update_attachment_metadata($id, wp_slash($metadata)) !== false ||
            wp_get_attachment_metadata($id, true) === $metadata;
        if ($saved && (null === $main || $attached === $metadata['file'] ||
            update_post_meta($id, '_wp_attached_file', wp_slash($metadata['file'])) !== false ||
            get_post_meta($id, '_wp_attached_file', true) === $metadata['file'])) {
            if (null !== $main) {
                clean_post_cache($post);
            }
            return true;
        }

        if ($saved && $metadata !== $original) {
            update_post_meta($id, '_wp_attachment_metadata', wp_slash($original));
        }
        if (null !== $main) {
            $wpdb->update($wpdb->posts, ['post_mime_type' => $post->post_mime_type, 'guid' => $post->guid], ['ID' => $id]);
            clean_post_cache($post);
        }

        return false;
    }

    /**
     * Read the paths that WordPress still uses after publication or rollback.
     *
     * @param int $id Id.
     */
    private static function attachment_references(int $id): ?array
    {
        global $wpdb;

        $metadata = wp_get_attachment_metadata($id, true);
        if ($wpdb->last_error) {
            return null;
        }
        $attached = get_post_meta($id, '_wp_attached_file', true);
        if ($wpdb->last_error || (!$metadata && !$attached)) {
            return null;
        }

        $uploads = UtilEnv::normalize_path(UtilEnv::wp_upload_dir('basedir'), true);
        $files = [];
        $directories = [];
        foreach ([$metadata['file'] ?? '', $attached] as $file) {
            if (is_string($file) && '' !== $file) {
                $path = path_is_absolute($file) ? $file : $uploads . $file;
                $path = UtilEnv::normalize_path($path);
                $files[self::file_reference_key($path)] = true;
                $directories[dirname($path) . '/'] = true;
            }
        }

        $names = [];
        foreach (['original_image', 'thumb', 'source_image', 'animated_video', 'animated_video_poster'] as $key) {
            if (isset($metadata[$key])) {
                $names[] = $metadata[$key];
            }
        }
        $backups = get_post_meta($id, '_wp_attachment_backup_sizes', true);
        if ($wpdb->last_error) {
            return null;
        }
        foreach ([$metadata['sizes'] ?? [], $backups] as $sizes) {
            foreach ((array)$sizes as $size) {
                if (isset($size['file'])) {
                    $names[] = $size['file'];
                }
            }
        }
        foreach (array_keys($directories) as $directory) {
            foreach ($names as $name) {
                if (is_string($name) && '' !== $name) {
                    $files[self::file_reference_key($directory . $name)] = true;
                }
            }
        }
        return $files;
    }

    /**
     * Match equivalent attachment paths on the local filesystem.
     *
     * @param string $path Path.
     */
    private static function file_reference_key(string $path): string
    {
        $path = str_replace('/./', '/', UtilEnv::normalize_path($path));
        return DIRECTORY_SEPARATOR === '\\' ? strtolower($path) : $path;
    }

    /**
     * Optimize image.
     *
     * @param mixed $image_path Image path.
     * @param bool  $remove_converted Remove converted.
     * @param bool  $save_processed Save processed.
     * @return mixed
     */
    public function optimize_image($image_path, $remove_converted = false, $save_processed = true)
    {
        $image_path = UtilEnv::normalize_path($image_path);
        $metadata = $this->process_image($image_path);
        if (!is_array($metadata)) {
            return $metadata;
        }

        if ($remove_converted && $metadata['file'] !== $image_path) {
            self::unlink_file_safely($image_path);
        }

        $this->publish_optimization($metadata, $save_processed);

        return IPC_SUCCESS;
    }

    /**
     * Produce image data while leaving attachment publication to its caller.
     *
     * @param string $image_path Image path.
     */
    private function process_image(string $image_path)
    {
        if (UtilEnv::safe_time_limit(3, 60) === false) {
            return IPC_TIME_LIMIT;
        }

        clearstatcache(true, $image_path);
        if (!is_file($image_path)) {
            return IPC_MEDIA_NOT_FOUND;
        }
        if (!is_writable($image_path)) {
            return IPC_NOT_WRITABLE;
        }
        if (!$this->allow_optimization($image_path)) {
            return IPC_SKIP;
        }

        $metadata = false;
        if (extension_loaded('imagick') && Settings::check($this->settings, 'use_imagick')) {
            $metadata = $this->optimize_imagick($image_path);
        }
        elseif (extension_loaded('gd') || extension_loaded('gd2')) {
            $metadata = $this->optimize_gd($image_path);
        }
        if (!$metadata) {
            return IPC_FAIL;
        }

        $metadata['file'] = UtilEnv::normalize_path($metadata['file']);
        return $metadata;
    }

    /**
     * Record optimized files that have been published successfully.
     *
     * @param array $metadata Metadata.
     *
     * @param bool  $save_processed Save processed.
     */
    private function publish_optimization(array $metadata, bool $save_processed = true): void
    {
        if ($save_processed) {
            wps('wpopt')->options->add($metadata['file'], 'optimized_images', $metadata['wpopt'], 'media');
        }
        unset($metadata['wpopt']);
        $this->metadata = $metadata;
    }

    /**
     * Allow optimization.
     *
     * @param mixed $image_path Image path.
     * @return mixed
     */
    private function allow_optimization($image_path)
    {
        if (wps('wpopt')->options->get($image_path, 'optimized_images', 'media', null) !== null) {
            return false;
        }

        switch (strtolower(pathinfo($image_path, PATHINFO_EXTENSION))) {

            case 'jpg':
            case 'jpeg':
            case 'pjpeg':
            case 'jpe':
                return Settings::check($this->settings, 'format.jpg');

            case 'gif':
                return Settings::check($this->settings, 'format.gif');

            case 'png':
                return Settings::check($this->settings, 'format.png');

            case 'webp':
                return Settings::check($this->settings, 'format.webp');

            case 'avif':
                return Settings::check($this->settings, 'format.avif');

            case 'bmp':
            case 'xbm':
            case 'wbmp':
            case 'tif':
            case 'tiff':
            case 'heic':
                return Settings::check($this->settings, 'format.others');
        }

        return false;
    }

    /**
     * Optimize imagick.
     *
     * @param mixed $image_path Image path.
     * @return mixed
     */
    private function optimize_imagick($image_path)
    {
        $wpopt = array();
        $source_path = $image_path;

        try {

            $original_size = UtilEnv::filesize($image_path);

            $imagick = new \Imagick($image_path);

            if (!Settings::check($this->settings, 'keep_exif')) {

                $profiles = $imagick->getImageProfiles("icc", true);

                $imagick->stripImage();

                if (!empty($profiles)) {
                    $imagick->profileImage("icc", $profiles['icc']);
                }
            }

            if (Settings::check($this->settings, 'resize_larger_images')) {

                $width = Settings::get_option($this->settings, 'resize_width_px', 2560);
                $height = Settings::get_option($this->settings, 'resize_height_px', 1440);

                if (is_numeric($width) and is_numeric($height)) {

                    if ($imagick->getImageWidth() > $width or $imagick->getImageHeight() > $height) {
                        $imagick->scaleImage($width, $height, true);
                    }
                }
            }

            // $imagick->resampleImage(50, 50, \Imagick::FILTER_LANCZOS, 1);

            $conversion_format = $this->conversion_format();
            if (null !== $conversion_format) {
                if (!$imagick->setImageFormat($conversion_format)) {
                    return false;
                }

                if (strtolower(pathinfo($image_path, PATHINFO_EXTENSION)) !== $conversion_format) {
                    $wpopt['prev_ext'] = pathinfo($image_path, PATHINFO_EXTENSION);
                }

                $image_path = UtilEnv::change_file_extension($image_path, $conversion_format, true);
            }

            $quality = Settings::check($this->settings, 'quality', 80);

            if (!$quality) {
                $quality = 80;
            }

            $imagick->setImageCompressionQuality($quality);

            if (!$imagick->writeImage($image_path)) {
                if ($image_path !== $source_path) {
                    self::unlink_file_safely($image_path);
                }
                return false;
            }

            $width = $imagick->getImageWidth();
            $height = $imagick->getImageHeight();
            $mimetype = $imagick->getImageMimeType();

            $imagick->clear();
            $imagick->destroy();

        } catch (\Exception $e) {
            if ($image_path !== $source_path) {
                self::unlink_file_safely($image_path);
            }
            return false;
        }

        clearstatcache(true, $image_path);
        if (!is_file($image_path) || filesize($image_path) === 0) {
            if ($image_path !== $source_path) {
                self::unlink_file_safely($image_path);
            }
            return false;
        }

        $wpopt['prev_size'] = $original_size;
        $wpopt['size'] = UtilEnv::filesize($image_path);

        return ['width' => $width, 'height' => $height, 'mime-type' => $mimetype, 'file' => $image_path, 'filesize' => $wpopt['size'], 'wpopt' => $wpopt];
    }

    /**
     * Optimize gd.
     *
     * @param mixed $image_path Image path.
     * @return mixed
     */
    private function optimize_gd($image_path)
    {
        $wpopt = array();
        $source_path = $image_path;

        $original_size = UtilEnv::filesize($image_path);

        $imageGD = new GD($image_path);

        if (!Settings::check($this->settings, 'keep_exif')) {
            $imageGD->stripImage();
        }

        if (Settings::check($this->settings, 'resize_larger_images')) {
            $imageGD->scaleImage(
                Settings::get_option($this->settings, 'resize_width_px', 2560),
                Settings::get_option($this->settings, 'resize_height_px', 1440),
                true
            );
        }

        $conversion_format = $this->conversion_format();
        if (null !== $conversion_format) {
            if (!$imageGD->setImageFormat($conversion_format)) {
                return false;
            }

            if (strtolower(pathinfo($image_path, PATHINFO_EXTENSION)) !== $conversion_format) {
                $wpopt['prev_ext'] = pathinfo($image_path, PATHINFO_EXTENSION);
            }

            $image_path = UtilEnv::change_file_extension($image_path, $conversion_format, true);
        }

        $quality = Settings::check($this->settings, 'quality', 80);

        if (!$quality) {
            $quality = 80;
        }

        $imageGD->setImageCompressionQuality($quality);

        $width = $imageGD->width;
        $height = $imageGD->height;
        $mimetype = $imageGD->getImageMimeType();

        if ($width <= 0 || $height <= 0 || !$imageGD->writeImage($image_path)) {
            if ($image_path !== $source_path) {
                self::unlink_file_safely($image_path);
            }
            return false;
        }

        clearstatcache(true, $image_path);
        if (!is_file($image_path) || filesize($image_path) === 0) {
            if ($image_path !== $source_path) {
                self::unlink_file_safely($image_path);
            }
            return false;
        }

        $wpopt['prev_size'] = $original_size;
        $wpopt['size'] = UtilEnv::filesize($image_path);

        return ['width' => $width, 'height' => $height, 'mime-type' => $mimetype, 'file' => $image_path, 'filesize' => $wpopt['size'], 'wpopt' => $wpopt];
    }

    /**
     * Select the requested output format; AVIF wins if both converters are enabled.
     */
    private function conversion_format(): ?string
    {
        if (Settings::check($this->settings, 'convert_to_avif')) {
            return 'avif';
        }

        return Settings::check($this->settings, 'convert_to_webp') ? 'webp' : null;
    }

    /**
     * Get metadata.
     *
     * @param string $filter Filter.
     * @param string $default Default.
     * @return mixed
     */
    public function get_metadata($filter = '', $default = '')
    {
        if (empty($filter)) {
            return $this->metadata;
        }

        return $this->metadata[$filter] ?? $default;
    }

    /**
     * Resume a folder optimization at the file whose time budget expired.
     *
     * @param string     $path Path.
     *
     * @param array|null $checkpoint Checkpoint.
     */
    public function scan_dir($path = '', ?array &$checkpoint = null)
    {
        $root = '' !== $path && path_is_absolute($path) ? realpath($path) : false;
        if (!$root) {
            $root = realpath(ABSPATH . '/' . $path . '/');
        }
        if (!$root || !is_dir($root)) {
            return IPC_FAIL;
        }
        $root = UtilEnv::normalize_path($root, true);
        if ($checkpoint && $checkpoint['root'] !== $root) {
            $checkpoint = null;
        }
        if (!$checkpoint && !MediaDirectoryWalk::clear(MediaDirectoryWalk::FOLDER_JOB)) {
            return IPC_FAIL;
        }

        $walk = new MediaDirectoryWalk($root, MediaDirectoryWalk::FOLDER_JOB, false);
        foreach ($walk->entries($checkpoint ?? '') as [$file, $position]) {
            if ($this->do_pause('optimization')) {
                break;
            }
            if (!$file->isFile() || !$file->isWritable()) {
                if (UtilEnv::safe_time_limit(3, 60) === false) {
                    $checkpoint = $position;
                    return IPC_TIME_LIMIT;
                }
                continue;
            }
            if ($this->optimize_image($file->getPathname(), true) === IPC_TIME_LIMIT) {
                $checkpoint = $position;
                return IPC_TIME_LIMIT;
            }
        }

        // Release any open directory streams before removing the manifest files.
        unset($walk);
        $checkpoint = null;
        return MediaDirectoryWalk::clear(MediaDirectoryWalk::FOLDER_JOB) ? IPC_SUCCESS : IPC_FAIL;
    }

    /**
     * Share the image allowlist between scanning, display and deletion.
     *
     * @param string $path Path.
     */
    public static function is_media_clean_candidate(string $path): bool
    {
        return in_array(
            strtolower(pathinfo($path, PATHINFO_EXTENSION)),
            ['jpg', 'jpeg', 'jpe', 'pjpeg', 'png', 'gif', 'webp', 'avif', 'bmp', 'tif', 'tiff', 'ico', 'heic', 'heif', 'xbm', 'wbmp'],
            true
        );
    }

    /**
     * Remove a regular media file using PHP's warning-suppression contract.
     *
     * @param string $file_path File path.
     */
    private static function unlink_file_safely(string $file_path): bool
    {
        $file_path = UtilEnv::normalize_path($file_path);

        if ('' === $file_path) {
            return false;
        }

        clearstatcache(true, $file_path);

        if (!is_file($file_path)) {
            return false;
        }

        return @unlink($file_path);
    }
}
