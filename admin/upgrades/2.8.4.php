<?php
/**
 * 2 8 4.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

global $wpdb;

require_once __DIR__ . '/../upgrade-indexes.php';

$wpopt_284_table_exists = static function (string $table) use ($wpdb): bool {
    if (!preg_match('/^[A-Za-z0-9_]+$/', $table)) {
        return false;
    }

    return (string)$wpdb->get_var(
        $wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))
    ) === $table;
};

$performance_indexes = array(
    'request_performance' => array(
        'idx_perf_window_type'  => '(`created_at_gmt`, `request_type`)',
        'idx_perf_window_label' => '(`created_at_gmt`, `request_type`, `request_label`(120))',
        'idx_perf_recent'       => '(`created_at_gmt`, `id`)',
    ),
    'slow_queries' => array(
        'idx_slow_window_runtime'   => '(`created_at_gmt`, `query_time_ms`)',
        'idx_slow_signature_window' => '(`sql_signature`, `created_at_gmt`, `query_time_ms`)',
        'idx_slow_request_log'      => '(`request_log_id`)',
    ),
);
foreach ($performance_indexes as $table_key => $required_indexes) {
    $table = wpopt_db_table_name($table_key);
    if (!$wpopt_284_table_exists($table)) {
        continue;
    }

    $existing_indexes = wpopt_upgrade_table_indexes($table);
    if (!$existing_indexes) {
        continue;
    }
    foreach (array_diff_key($required_indexes, $existing_indexes) as $name => $columns) {
        $wpdb->query("ALTER TABLE `$table` ADD INDEX `$name` $columns USING BTREE");
    }
}

$wpopt_284_store_wpopt_option = static function (string $obj_id, string $item, string $context, $value): bool {
    if (!function_exists('wps') || !isset(wps('wpopt')->options)) {
        return false;
    }

    $existing = wps('wpopt')->options->get($obj_id, $item, $context, null, false);

    if (maybe_serialize($existing) === maybe_serialize($value)) {
        return true;
    }

    return wps('wpopt')->options->update($obj_id, $item, $value, $context);
};

$legacy_options = array(
    'wpopt_perf_cache_cumulative' => array('cumulative_cache_metrics', 'performance_monitor'),
    'wpopt_configuration_backups' => array('configuration_backups', 'settings'),
);
foreach ($legacy_options as $option => [$item, $context]) {
    $value = get_option($option, array());
    if (!is_array($value) || !$value || $wpopt_284_store_wpopt_option($option, $item, $context, $value)) {
        delete_option($option);
    }
}

delete_option('wpopt_perf_cache_metrics_ready');
delete_option('wpopt_perf_component_profile_ready');
