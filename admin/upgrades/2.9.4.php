<?php
/**
 * Bring existing Performance Monitor tables up to date without rebuilding history.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

use WPOptimizer\modules\Mod_Performance_Monitor;

require_once dirname(WPOPT_SUPPORTERS) . '/performance_monitor.class.php';

// Bring existing Performance Monitor tables up to date without rebuilding history.
global $wpdb;

$performance_table = wpopt_db_table_name('request_performance');
if (!Mod_Performance_Monitor::has_component_profile_column($performance_table)) {
    if ($wpdb->query('ALTER TABLE ' . $performance_table . ' ADD COLUMN component_profile_json longtext DEFAULT NULL') === false
        && !Mod_Performance_Monitor::has_component_profile_column($performance_table)) {
        error_log('WP Optimizer could not add the Performance Monitor component profile column to ' . $performance_table);
    }
}
delete_transient(Mod_Performance_Monitor::COMPONENT_COLUMN_CACHE_PREFIX . md5($performance_table));

// Versioned WP_Query keys supersede the old dependency index. Its files expire normally.
require_once WPOPT_SUPPORTERS . 'cache/staticcache_rules.class.php';
\WPOptimizer\modules\supporters\StaticCacheRules::clear_all_entries('wp_query');
