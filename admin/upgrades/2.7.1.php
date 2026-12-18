<?php
/**
 * 2 7 1.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

global $wpdb;

$table_name = wpopt_db_table_name('log_mails');
$table_exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table_name));

if (!$table_exists) {
    return;
}

require_once __DIR__ . '/../upgrade-indexes.php';

if (isset(wpopt_upgrade_table_indexes($table_name)['speeder'])) {
    $wpdb->query('ALTER TABLE ' . $table_name . ' DROP INDEX `speeder`');
}
