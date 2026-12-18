<?php
/**
 * Load WP Optimizer's frontend engines and register their endpoints and workers.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

/** Load WP Optimizer's frontend engines and register their endpoints and workers. */
spl_autoload_register(static function (string $class): void {
    $prefix = 'WPOptimizerVendor\\Sabberworm\\CSS\\';
    if (strpos($class, $prefix) === 0) {
        $file = WPOPT_ABSPATH . 'vendors/css-parser/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) { require_once $file; }
    }
});

require_once __DIR__ . '/FrontendAssets.class.php';
require_once __DIR__ . '/LcpImages.class.php';
require_once __DIR__ . '/ScriptTiming.class.php';
require_once __DIR__ . '/UsedCss.class.php';
\WPOptimizer\modules\supporters\FrontendAssets::boot();
add_action(\WPOptimizer\modules\supporters\UsedCss::BUILD_HOOK, array(\WPOptimizer\modules\supporters\UsedCss::class, 'build'), 10, 1);
