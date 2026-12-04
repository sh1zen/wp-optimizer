<?php
/**
 * Plugin Name: WP Optimizer
 * Plugin URI: https://github.com/sh1zen/wp-optimizer/
 * Description: Page cache, lazy load, minify CSS/JS/HTML, image optimization & CDN, LCP preload and more — everything you need to improve Core Web Vitals, in one plugin.
 * Author: sh1zen
 * Author URI: https://sh1zen.github.io/
 * Text Domain: wp-optimizer
 * Version: 2.9.7
 * Requires at least: 5.0.0
 * Requires PHP: 7.4
 *
 * @package WPOptimizer
 */

const WPOPT_VERSION = '2.9.7';
const WPOPT_FILE = __FILE__;

// WordPress blocks new activations through the plugin header. This additional
// guard protects already-active installations after a server PHP downgrade.
if (version_compare(PHP_VERSION, '7.4', '<')) {
    return;
}

// setup constants.
require_once __DIR__ . '/inc/wps_and_constants.php';

// recovery must be registered before modules can trigger runtime errors.
require_once WPOPT_INCPATH . 'Recovery.class.php';
WPOptimizer\core\Recovery::bootstrap();

// essential.
require_once WPOPT_INCPATH . 'functions.php';
require_once WPOPT_INCPATH . 'Compatibility.class.php';
require_once WPOPT_INCPATH . 'cache-api.php';
require_once WPOPT_INCPATH . 'Report.class.php';
require_once WPOPT_INCPATH . 'PageTest.class.php';

// Frontend engines also register measurement endpoints and workers on AJAX/Cron requests.
require_once WPOPT_INCPATH . 'frontend-assets.php';

// Media storage must be available in every request context.
require_once WPOPT_SUPPORTERS . 'database/MediaMetadata.class.php';
WPOptimizer\modules\supporters\MediaMetadata::bootstrap();
require_once WPOPT_SUPPORTERS . 'media/MediaStatistics.class.php';
WPOptimizer\modules\supporters\MediaStatistics::register();

// initializer class.
require_once WPOPT_ADMIN . 'PluginInit.class.php';

/**
 * Initialize the plugin.
 */
WPOptimizer\core\PluginInit::Initialize();

wps_core()->meter->lap('wpopt-loaded');

if (wps('wpopt')->settings->get('tracking.errors', true)) {
    // on user consent allow error tracking report.
    wps_error_handler('wp-optimizer', null, true, [
        'plugin_name'    => 'WP Optimizer',
        'plugin_version' => WPOPT_VERSION,
        'recipient'      => WPOptimizer\core\PluginInit::REPORT_RECIPIENT,
    ]);
}
