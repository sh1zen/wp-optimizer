<?php
/**
 * 2 8 3.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

use WPOptimizer\modules\supporters\StaticCacheRules;

global $wpdb;

require_once __DIR__ . '/../upgrade-indexes.php';
require_once WPOPT_SUPPORTERS . 'cache/staticcache_rules.class.php';

WPS\core\UtilEnv::db_create(
    wpopt_db_table_name('cache_entries'),
    [
        'fields'      => [
            'id'                      => 'bigint unsigned NOT NULL AUTO_INCREMENT',
            'namespace'               => "varchar(32) NOT NULL DEFAULT 'static'",
            'cache_key'               => 'varchar(191) NOT NULL',
            'cache_key_hash'          => 'char(32) NOT NULL',
            'rule_id'                 => "varchar(191) NOT NULL DEFAULT ''",
            'request_path'            => 'text NOT NULL',
            'request_path_hash'       => "char(32) NOT NULL DEFAULT ''",
            'bytes'                   => 'bigint unsigned NOT NULL DEFAULT 0',
            'dependency_type'         => "varchar(64) NOT NULL DEFAULT '__entry'",
            'dependency_value'        => "varchar(191) NOT NULL DEFAULT ''",
            'dependency_value_hash'   => "char(32) NOT NULL DEFAULT ''",
            'has_dependency_metadata' => 'tinyint(1) NOT NULL DEFAULT 0',
            'created_at'              => 'int unsigned NOT NULL DEFAULT 0',
            'updated_at'              => 'int unsigned NOT NULL DEFAULT 0',
        ],
        'primary_key' => 'id'
    ],
    false
);

$cache_entries = wpopt_db_table_name('cache_entries');
$indexes = wpopt_upgrade_table_indexes($cache_entries);

$wpopt_283_add_index = static function (string $name, string $definition) use ($wpdb, $cache_entries, $indexes): void {
    if (isset($indexes[$name])) {
        return;
    }

    $wpdb->query("ALTER TABLE $cache_entries ADD $definition");
};

$wpopt_283_add_index(
    'uniq_cache_dependency',
    'UNIQUE `uniq_cache_dependency` (`namespace`, `cache_key_hash`, `dependency_type`, `dependency_value_hash`) USING BTREE'
);
$wpopt_283_add_index('idx_cache_key', 'INDEX `idx_cache_key` (`namespace`, `cache_key_hash`) USING BTREE');
$wpopt_283_add_index('idx_rule', 'INDEX `idx_rule` (`namespace`, `dependency_type`, `rule_id`, `cache_key_hash`) USING BTREE');
$wpopt_283_add_index('idx_path', 'INDEX `idx_path` (`namespace`, `dependency_type`, `request_path_hash`, `cache_key_hash`) USING BTREE');
$wpopt_283_add_index('idx_dependency', 'INDEX `idx_dependency` (`namespace`, `dependency_type`, `dependency_value_hash`, `cache_key_hash`) USING BTREE');
$wpopt_283_add_index('idx_updated', 'INDEX `idx_updated` (`namespace`, `updated_at`) USING BTREE');

if (function_exists('wps') && isset(wps('wpopt')->options) && method_exists(wps('wpopt')->options, 'table_name')) {
    $wpopt_283_options_table = wps('wpopt')->options->table_name();
    $legacy_entries = [
        'static' => 'static_cache_entry',
        'wp_query' => 'wp_query_cache_entry',
        'wp_db' => 'wp_db_cache_entry',
    ];

    foreach ($legacy_entries as $namespace => $entry_option) {
        $last_id = 0;

        do {
            $rows = (array)$wpdb->get_results($wpdb->prepare(
                "SELECT * FROM $wpopt_283_options_table WHERE item = %s AND context = %s AND id > %d ORDER BY id ASC LIMIT 250",
                $entry_option,
                'cache',
                $last_id
            ));
            if ($wpdb->last_error) {
                throw new RuntimeException("Could not read the previous WP Optimizer cache index for $namespace.");
            }

            foreach ($rows as $row) {
                $last_id = max($last_id, absint($row->id ?? 0));

                $expiration = !empty($row->expiration) ? absint($row->expiration) : 0;
                if ($expiration > 0 && $expiration < time()) {
                    continue;
                }

                $cache_key = (string)($row->obj_id ?? '');
                $value = maybe_unserialize($row->value ?? '');
                $entry = is_array($value) ? $value : array();

                if ('' === $cache_key || empty($entry)) {
                    continue;
                }

                $dependency_source = array_diff_key(
                    $entry,
                    array_flip(array('rule_id', 'path', 'bytes', 'created_at', 'updated_at'))
                );
                if (!StaticCacheRules::replace_index_entry($cache_key, $namespace, $entry, $dependency_source)) {
                    throw new RuntimeException("Could not migrate the WP Optimizer $namespace cache index. Its source rows are still available.");
                }
            }

        } while (count($rows) === 250);

        if ($wpdb->delete($wpopt_283_options_table, ['context' => 'cache', 'item' => $entry_option], ['%s', '%s']) === false) {
            throw new RuntimeException("Could not clear the previous WP Optimizer cache index for $namespace.");
        }
    }
}
