<?php

use WPS\core\Cache;
use WPS\core\UtilEnv;
use WPOptimizer\modules\supporters\StaticCacheDirectAccess;
use WPOptimizer\modules\supporters\UsedCss;

require_once WPOPT_SUPPORTERS . 'cache/staticcache_direct.class.php';
require_once WPOPT_SUPPORTERS . 'pagespeed/UsedCss.class.php';

global $wpdb;

$legacy_options = wps('wpopt')->options;
$legacy_options->remove_all('cache', 'folder_size');
if ($wpdb->last_error) {
    throw new RuntimeException('WP Optimizer could not remove old folder-size snapshots. Check the plugin options table and retry the upgrade.');
}

foreach (array('file', 'path') as $legacy_cursor_key) {
    $legacy_options->remove($legacy_cursor_key, 'orphaned_media_progress', 'media');
    if ($wpdb->last_error) {
        throw new RuntimeException('WP Optimizer could not remove the old orphan scan cursor. Check the plugin options table and retry the upgrade.');
    }
}

$orphan_cursor = $legacy_options->get('next', 'orphaned_media_progress', 'media', null, false);
if ($wpdb->last_error) {
    throw new RuntimeException('WP Optimizer could not read the orphan scan cursor. Check the plugin options table and retry the upgrade.');
}
if (is_string($orphan_cursor)) {
    $uploads_root = realpath(wp_get_upload_dir()['basedir']);
    if ($uploads_root === false || !$legacy_options->upsert('next', 'orphaned_media_progress', array(
        'root' => UtilEnv::normalize_path($uploads_root, true),
        'next' => $orphan_cursor,
        'offsets' => array(),
    ), 'media')) {
        throw new RuntimeException('WP Optimizer could not convert the orphan scan cursor. Check the uploads directory and plugin options table, then retry the upgrade.');
    }
}

$stored_cron = _get_cron_array();
$migrated_cron = $stored_cron;
foreach ($stored_cron as $timestamp => $hooks) {
    foreach ($hooks['wpopt_optimize_media_path'] ?? array() as $key => $event) {
        $job = $event['args'][0] ?? null;
        if (!is_array($job) || array_keys($job) !== array(0, 1)) {
            continue;
        }
        unset($migrated_cron[$timestamp]['wpopt_optimize_media_path'][$key]);
        $event['args'][0][] = null;
        $new_key = Cache::generate_key(...$event['args']);
        $migrated_cron[$timestamp]['wpopt_optimize_media_path'][$new_key] ??= $event;
    }
    foreach ($hooks[UsedCss::BUILD_HOOK] ?? array() as $key => $event) {
        $job_key = $event['args'][0] ?? '';
        if (!is_string($job_key) || !preg_match('/^[a-f0-9]{64}$/D', $job_key)) {
            continue;
        }
        $job = get_transient('wps_used_css_job_' . $job_key);
        foreach ($job['assets'] ?? array() as $asset) {
            if (!isset($asset['size'])) {
                unset($migrated_cron[$timestamp][UsedCss::BUILD_HOOK][$key]);
                break;
            }
        }
    }
    if (isset($migrated_cron[$timestamp][UsedCss::BUILD_HOOK]) && !$migrated_cron[$timestamp][UsedCss::BUILD_HOOK]) {
        unset($migrated_cron[$timestamp][UsedCss::BUILD_HOOK]);
        if (!$migrated_cron[$timestamp]) {
            unset($migrated_cron[$timestamp]);
        }
    }
}
if ($migrated_cron !== $stored_cron && !_set_cron_array($migrated_cron)) {
    throw new RuntimeException('WP Optimizer could not migrate queued media and Used CSS jobs. Check WordPress Cron storage and retry the upgrade.');
}

if (wp_unschedule_hook('wpopt_optimizer_update_check') === false) {
    throw new RuntimeException('WP Optimizer could not remove its obsolete update check. Check WordPress Cron storage and retry the upgrade.');
}

if (!wp_next_scheduled('wp_update_plugins')
    && wp_schedule_event(time(), 'twicedaily', 'wp_update_plugins') === false
    && !wp_next_scheduled('wp_update_plugins')) {
    throw new RuntimeException('WP Optimizer could not restore WordPress plugin update checks. Check WordPress Cron storage and retry the upgrade.');
}

if (!get_option('wps_used_css_legacy_cleaned')
    && !wp_next_scheduled(UsedCss::CLEANUP_HOOK, array(''))
    && wp_schedule_single_event(time() + 30 * DAY_IN_SECONDS, UsedCss::CLEANUP_HOOK, array('')) === false
    && !wp_next_scheduled(UsedCss::CLEANUP_HOOK, array(''))) {
    throw new RuntimeException('WP Optimizer could not schedule cleanup for older Used CSS files. Check WordPress Cron storage and retry the upgrade.');
}

StaticCacheDirectAccess::remove_legacy_runtime();
if (!StaticCacheDirectAccess::refresh_installed_runtime()) {
    error_log('WP Optimizer could not update the direct cache reader. Check write access to the WordPress root and cache directory, then save the static cache settings again.');
}
