<?php
/**
 * Media API.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

use WPS\core\CronActions;
use WPS\core\CronLock;
use WPOptimizer\modules\supporters\ImagesProcessor;

/**
 * Wpopt optimize image.
 *
 * @param string $path Path.
 * @param bool   $replace Replace.
 * @param array  $settings Settings.
 * @return mixed
 */
function wpopt_optimize_image(string $path, bool $replace = true, array $settings = [])
{
    if (!wps('wpopt')) {
        return false;
    }

    require_once __DIR__ . '/ImagesProcessor.class.php';

    $settings = array_merge(wps('wpopt')->settings->get('media'), $settings);

    $imageProcessor = ImagesProcessor::getInstance($settings);

    if ($imageProcessor->optimize_image($path, $replace, false) === \WPOptimizer\modules\supporters\IPC_SUCCESS) {
        return $imageProcessor->get_metadata('file');
    }

    return false;
}

/**
 * Optimize a folder and resume the packed job supplied by WordPress Cron.
 *
 * @param string|array $path     Folder path on public calls, or the stored Cron job.
 * @param array        $settings Settings.
 * @return bool
 */
function wpopt_optimize_media_path($path, array $settings = []): bool
{
    if (!wps('wpopt')) {
        return false;
    }

    $checkpoint = null;
    $continuation = is_array($path);
    if ($continuation) {
        // CronActions passes one array argument. Older events contain only path and settings.
        [$path, $settings, $checkpoint] = $path + [null, [], null];
    }
    if (!is_string($path) || strpos($path, "\0") !== false || !is_array($settings)) {
        return false;
    }
    if (null !== $checkpoint && (!is_array($checkpoint) || !is_string($checkpoint['root'] ?? null)
        || !is_string($checkpoint['next'] ?? null) || !is_array($checkpoint['offsets'] ?? null))) {
        return false;
    }

    require_once __DIR__ . '/ImagesProcessor.class.php';

    $settings = array_merge(wps('wpopt')->settings->get('media'), $settings);
    $ran = false;
    $hook = 'wpopt_optimize_media_path';
    $result = CronLock::run('wpopt:optimization', static function () use ($path, $settings, $checkpoint, $hook, &$ran): bool {
        $ran = true;
        $options = wps('wpopt')->options;
        if ($options->get('status', 'optimization', 'media', '', false) !== 'library-running'
            && !$options->upsert('status', 'optimization', 'running', 'media')) {
            return false;
        }

        try {
            $status = ImagesProcessor::getInstance($settings)->scan_dir($path, $checkpoint);
        }
        catch (\RuntimeException $error) {
            wps_log('Could not resume media folder optimization: ' . $error->getMessage(), 'cron', 'error');
            return false;
        }
        if (\WPOptimizer\modules\supporters\IPC_TIME_LIMIT === $status) {
            return CronActions::schedule_function($hook, $hook, time() + 30, [$path, $settings, $checkpoint]);
        }

        wpopt_remove_cron_hooks([$hook]);
        if ($options->get('status', 'optimization', 'media', '', false) === 'running') {
            $options->upsert('status', 'optimization', 'paused', 'media');
        }
        return \WPOptimizer\modules\supporters\IPC_SUCCESS === $status;
    });

    // A library batch may own the lock when WordPress consumes a folder continuation.
    return (!$ran && $continuation)
        ? CronActions::schedule_function($hook, $hook, time() + 30, [$path, $settings, $checkpoint])
        : $result;
}

/**
 * Wpopt cleanup media cron hooks.
 *
 * @return bool
 */
function wpopt_cleanup_media_cron_hooks(): bool
{
    return wpopt_remove_cron_hooks(array(
        'orphaned_media_scanner_cron_handler',
        'ipc_scanner_cron_handler',
        'wpopt_optimize_media_path',
    ));
}
