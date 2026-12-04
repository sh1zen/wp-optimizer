<?php
/**
 * Regenerate the installed direct-cache reader with the current miss handling.
 *
 * @package WPOptimizer
 */

require_once WPOPT_SUPPORTERS . 'cache/staticcache_direct.class.php';

if (!\WPOptimizer\modules\supporters\StaticCacheDirectAccess::refresh_installed_runtime()) {
    error_log('WP Optimizer could not refresh its installed direct-cache reader.');
}
