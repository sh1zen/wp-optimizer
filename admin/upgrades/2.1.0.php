<?php
/**
 * 2 1 0.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

WPS\core\UtilEnv::db_create(
    wpopt_db_table_name('activity_log'),
    [
        "fields"      => [
            "id"         => "bigint NOT NULL AUTO_INCREMENT",
            "action"     => "varchar(255)",
            "context"    => "varchar(255)",
            "value"      => "longtext",
            "user_id"    => "bigint",
            "object_id"  => "bigint",
            "ip"         => "varchar(80)",
            "user_agent" => "text",
            "request"    => "text",
            "time"       => "int"
        ],
        "primary_key" => "id"
    ],
    true
);
