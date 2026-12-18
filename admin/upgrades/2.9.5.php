<?php
/**
 * 2 9 5.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

use WPOptimizer\modules\supporters\StaticCacheDirectAccess;
use WPOptimizer\modules\supporters\StaticCacheRules;

require_once WPOPT_SUPPORTERS . 'cache/staticcache_direct.class.php';
require_once WPOPT_SUPPORTERS . 'cache/staticcache_rules.class.php';

StaticCacheRules::clear_all_entries('wp_db');

if (StaticCacheDirectAccess::refresh_installed_runtime()) {
    StaticCacheDirectAccess::clear_legacy_indexes();
}
else {
    error_log('WP Optimizer could not refresh its installed direct-cache reader.');
}
