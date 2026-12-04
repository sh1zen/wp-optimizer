<?php
/**
 * Wps and constants.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2024.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

if (!defined("WPOPT_CACHE_DB_THRESHOLD_STORE")) {
    define('WPOPT_CACHE_DB_THRESHOLD_STORE', 0.001);
}

if (!defined("WPOPT_CACHE_DB_OPTIONS")) {
    define('WPOPT_CACHE_DB_OPTIONS', false);
}

define("WPOPT_ABSPATH", dirname(__DIR__) . '/');
const WPOPT_INCPATH = WPOPT_ABSPATH . 'inc/';
const WPOPT_MODULES = WPOPT_ABSPATH . 'modules/';
const WPOPT_ADMIN = WPOPT_ABSPATH . 'admin/';
const WPOPT_SUPPORTERS = WPOPT_MODULES . 'supporters/';
const WPOPT_STORAGE = WP_CONTENT_DIR . '/wpopt/';


// wps-framework commons.
if (!defined('WPS_FRAMEWORK')) {
    if (defined('WPS_FRAMEWORK_SOURCE') and file_exists(WPS_FRAMEWORK_SOURCE . 'loader.php')) {
        require_once WPS_FRAMEWORK_SOURCE . 'loader.php';
    }
    else {
        if (!file_exists(WPOPT_ABSPATH . 'vendors/wps-framework/loader.php')) {
            return;
        }
        require_once WPOPT_ABSPATH . 'vendors/wps-framework/loader.php';
    }
}

if ( ! function_exists('wp_cache_init') ) {
    $cache_file = ABSPATH . WPINC . '/cache.php';
    if ( file_exists($cache_file) ) {
        require_once $cache_file;
    }
}

global $wp_object_cache;
if ( function_exists('wp_cache_init') && ! $wp_object_cache ) {
    wp_cache_init();
}

wps_register()
    ->set_name('wpopt')
    ->set_table('wp_wpopt')
    ->set_module_catalog(WPOPT_INCPATH . 'module-catalog.php')
    ->set_activation_module('modules_handler')
    ->set_cron_settings_path('cron')
    ->enable_storage()
    ->enable_ajax()
    ->configure();

wps_register_translation(require __DIR__ . '/wps-translations.php', 'wp-optimizer', 'wpopt');

add_filter('wps_admin_menu_slugs', static function (array $slugs): array {
    $slugs['wpopt'] = 'wp-optimizer';
    return $slugs;
});
add_filter('wps_wpopt_core_settings_description', static function (): string {
    return __('Manage global modules, cron, telemetry, import and export tools.', 'wp-optimizer');
});

define('WPOPT_DEBUG', !wps_core()->online);

/**
 * Wpopt db table name.
 *
 * @param string $table Table.
 * @param int    $blog_id Blog id.
 * @return string
 */
function wpopt_db_table_name(string $table, int $blog_id = 0): string
{
    global $wpdb;

    static $tables = array(
        'log_mails'           => 'wpopt_mails',
        'activity_log'        => 'wpopt_activity_log',
        'request_performance' => 'wpopt_performance_monitor',
        'slow_queries'        => 'wpopt_performance_slow_queries',
        'cache_entries'       => 'wpopt_cache_entries',
    );

    if (!isset($tables[$table])) {
        return '';
    }

    return ($blog_id ? $wpdb->get_blog_prefix($blog_id) : $wpdb->prefix) . $tables[$table];
}

/**
 * Wpopt setup db table constants.
 *
 * @return void
 */
function wpopt_setup_db_table_constants(): void
{
    // prevent double initialization.
    if (defined('WPOPT_TABLE_LOG_MAILS')) {
        return;
    }

    define('WPOPT_TABLE_LOG_MAILS', wpopt_db_table_name('log_mails'));
    define('WPOPT_TABLE_ACTIVITY_LOG', wpopt_db_table_name('activity_log'));
    define('WPOPT_TABLE_REQUEST_PERFORMANCE', wpopt_db_table_name('request_performance'));
    define('WPOPT_TABLE_SLOW_QUERIES', wpopt_db_table_name('slow_queries'));
    define('WPOPT_TABLE_CACHE_ENTRIES', wpopt_db_table_name('cache_entries'));

}

wpopt_setup_db_table_constants();
