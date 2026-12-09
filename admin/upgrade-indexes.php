<?php

/** Return the set of index names on the current site's table. */
function wpopt_upgrade_table_indexes(string $table): array
{
    global $wpdb;

    $quoted_table = '`' . str_replace('`', '``', $table) . '`';
    $indexes = [];
    foreach ((array)$wpdb->get_results("SHOW INDEX FROM $quoted_table", ARRAY_A) as $row) {
        $name = (string)($row['Key_name'] ?? '');
        if ($name !== '') {
            $indexes[$name] = true;
        }
    }

    return $indexes;
}
