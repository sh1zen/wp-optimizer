<?php
/**
 * MySQL usage.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

namespace WPOptimizer\core;

/**
 * Read the data and index sizes in bytes for the current database.
 *
 * @param mixed $database Database name.
 * @return array
 */
function mysql_usage($database): array
{
    $usage = array('data' => 0, 'index' => 0);

    foreach ($database->get_results('SHOW TABLE STATUS') as $table) {
        $usage['data'] += $table->Data_length;
        $usage['index'] += $table->Index_length;
    }

    return $usage;
}
