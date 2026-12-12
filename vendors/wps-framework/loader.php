<?php
/**
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 */

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names come from plugin constants, $wpdb properties or quoted identifiers, and every value is bound with placeholders or cast to int.

use WPS\core\Utility;
use WPS\core\wps_wrapper;

const WPS_FRAMEWORK = __DIR__ . '/';
const WPS_ADDON_PATH = WPS_FRAMEWORK . 'addon/';

require_once WPS_FRAMEWORK . 'functions/time.php';
require_once WPS_FRAMEWORK . 'conf.php';

require_once WPS_FRAMEWORK . 'environment/php_polyfill/loader.php';
require_once WPS_FRAMEWORK . 'environment/wp_polyfill.php';

require_once WPS_FRAMEWORK . 'functions/autoload.php';

require_once WPS_FRAMEWORK . 'runtime/wps_wrapper.php';

require_once WPS_FRAMEWORK . 'storage/Query.class.php';
require_once WPS_FRAMEWORK . 'http/RequestActions.class.php';
require_once WPS_FRAMEWORK . 'cron/CronActions.class.php';
require_once WPS_FRAMEWORK . 'cron/CronLock.class.php';
require_once WPS_FRAMEWORK . 'admin/Ajax.class.php';
require_once WPS_FRAMEWORK . 'cache-loader.php';
require_once WPS_FRAMEWORK . 'content/TextReplacer.class.php';
require_once WPS_FRAMEWORK . 'runtime/Utility.class.php';
require_once WPS_FRAMEWORK . 'http/Rewriter.class.php';
require_once WPS_FRAMEWORK . 'content/Images.php';

require_once WPS_FRAMEWORK . 'runtime/Services.class.php';
require_once WPS_FRAMEWORK . 'http/HtmlOutputBuffer.class.php';
require_once WPS_FRAMEWORK . 'diagnostics/Stack.php';
require_once WPS_FRAMEWORK . 'diagnostics/Debug.class.php';
require_once WPS_FRAMEWORK . 'admin/Settings.class.php';
require_once WPS_FRAMEWORK . 'storage/Options.class.php';

require_once WPS_FRAMEWORK . 'cron/CronForModules.php';

require_once WPS_FRAMEWORK . 'admin/Graphic.class.php';
require_once WPS_FRAMEWORK . 'admin/wp-table.class.php';

require_once WPS_FRAMEWORK . 'http/RuleUtil.php';
require_once WPS_FRAMEWORK . 'diagnostics/PerformanceMeter.class.php';
require_once WPS_FRAMEWORK . 'runtime/Module.class.php';
require_once WPS_FRAMEWORK . 'runtime/ModuleHandler.class.php';

\WPS\core\Debug::initialize();


add_action('admin_enqueue_scripts', 'wps_admin_enqueue_scripts', 10, 0);
add_action('admin_print_styles', 'wps_admin_enqueue_ui', 15, 0);
add_filter('admin_body_class', 'wps_admin_body_classes');

// make sure to be fired after all modules are loaded to prevent serialize of incomplete php object class
add_action('init', ['\WPS\core\CronActions', 'Initialize'], 10000);

function wps_loaded(string $context = 'wps', $module = null): bool
{
    $debug = wps_core()->debug;
    wps_core()->debug = false;

    $loaded = wps($context);
    if ($module and is_null($loaded->$module)) {
        $loaded = false;
    }

    wps_core()->debug = $debug;

    return $loaded != false;
}

function wps(string $context = 'wps')
{
    if ($context === 'dump') {
        return wps_wrapper::registered_names();
    }

    $wrapper = wps_wrapper::registered($context);
    if ($wrapper === null) {
        wps_debug_log("WPS Framework >> object '$context' not defined");
        return false;
    }

    return $wrapper;
}

function wps_register(): wps_wrapper
{
    return new wps_wrapper();
}

/**
 * must be used only after init hook is fired
 */
function wps_core(): Utility
{
    return Utility::getInstance();
}

function wps_init(): void
{
    if (wps_wrapper::registered('wps') === null) {
        wps_register()
            ->set_name('wps')
            ->set_table('wps_core')
            ->enable_services()
            ->enable_storage()
            ->configure();
    }

    wps_maybe_upgrade('wps', WPS_VERSION, __DIR__ . '/upgrades/');
}

function wps_uninstall(): bool
{
    global $wpdb;

    $uby = array_flip(wps('dump'));

    unset($uby['wps']);

    if (count(array_filter($uby)) <= 1) {
        $wpdb->query("DROP TABLE IF EXISTS " . wps('wps')->options->table_name());
        delete_option('wps');

        return true;
    }

    return false;
}

wps_init();

// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
