<?php

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names come from plugin constants, $wpdb properties or quoted identifiers, and every value is bound with placeholders or cast to int.

// Bring existing Performance Monitor tables up to date without rebuilding history.
global $wpdb;

$performance_table = wpopt_db_table_name('request_performance');
$component_column = $wpdb->prepare('SHOW COLUMNS FROM ' . $performance_table . ' WHERE Field = %s', 'component_profile_json');
if ($wpdb->get_var($component_column) !== 'component_profile_json') {
    if ($wpdb->query('ALTER TABLE ' . $performance_table . ' ADD COLUMN component_profile_json longtext DEFAULT NULL') === false
        && $wpdb->get_var($component_column) !== 'component_profile_json') {
        error_log('WP Optimizer could not add the Performance Monitor component profile column to ' . $performance_table);
    }
}
delete_transient('wpopt_perf_component_column_' . md5($performance_table));

// Versioned WP_Query keys supersede the old dependency index. Its files expire normally.
require_once WPOPT_SUPPORTERS . 'cache/staticcache_rules.class.php';
\WPOptimizer\modules\supporters\StaticCacheRules::clear_all_entries('wp_query');

// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
