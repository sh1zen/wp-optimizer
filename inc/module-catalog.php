<?php
/**
 * Module catalog.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

return array(
    'directory' => '../modules',
    'namespace' => 'WPOptimizer\\modules',
    'modules'   => array(
        'activitylog'         => array('name' => 'Activity Log', 'scopes' => array('autoload', 'admin-page', 'settings'), 'nav_icons' => array('settings' => 'document', 'tools' => 'list')),
        'cache'               => array('name' => 'Cache', 'scopes' => array('settings', 'autoload', 'ajax'), 'nav_icons' => array('settings' => 'server')),
        'cloudflare'          => array('name' => 'Cloudflare', 'scopes' => array('core-settings', 'admin', 'ajax')),
        'cron'                => array('name' => 'Cron Manager', 'scopes' => array('core-settings', 'admin-page', 'cron'), 'nav_icons' => array('tools' => 'clock')),
        'database'            => array('name' => 'Database Manager', 'scopes' => array('admin-page', 'cron', 'settings'), 'nav_icons' => array('settings' => 'database', 'tools' => 'tools')),
        'media'               => array('name' => 'Media Optimizer', 'scopes' => array('autoload', 'cron', 'admin-page', 'settings'), 'nav_icons' => array('settings' => 'media-cleaner', 'tools' => 'image')),
        'minify'              => array('name' => 'Minify', 'scopes' => array('settings', 'autoload'), 'nav_icons' => array('settings' => 'code')),
        'modules_handler'     => array('name' => 'Modules Handler', 'scopes' => array('core-settings')),
        'pagespeed'           => array('name' => 'PageSpeed', 'scopes' => array('autoload', 'settings'), 'nav_icons' => array('settings' => 'pagespeed')),
        'performance_monitor' => array('name' => 'Performance Monitor', 'scopes' => array('autoload', 'admin-page', 'settings'), 'nav_icons' => array('settings' => 'pulse', 'tools' => 'chart')),
        'settings'            => array('name' => 'Settings', 'scopes' => array('core-settings', 'admin', 'ajax'), 'resettable' => false),
        'tracking'            => array('name' => 'Tracking', 'scopes' => array('core-settings')),
        'widget'              => array('name' => 'Widget', 'scopes' => array('settings', 'admin'), 'nav_icons' => array('settings' => 'box')),
        'wp_customizer'       => array('name' => 'Wp Customizer', 'scopes' => array('settings', 'autoload'), 'nav_icons' => array('settings' => 'sliders')),
        'wp_info'             => array('name' => 'System Info', 'scopes' => array('admin-page'), 'nav_icons' => array('tools' => 'info')),
        'wp_mail'             => array('name' => 'WP Mail', 'scopes' => array('settings', 'autoload', 'admin-page'), 'nav_icons' => array('settings' => 'send', 'tools' => 'mail')),
        'wp_optimizer'        => array('name' => 'Wp Optimizer', 'scopes' => array('settings', 'autoload', 'server-rules'), 'nav_icons' => array('settings' => 'bolt')),
        'wp_security'         => array('name' => 'Wp Security', 'scopes' => array('settings', 'autoload', 'server-rules'), 'nav_icons' => array('settings' => 'shield')),
        'wp_updates'          => array('name' => 'Wp Updates', 'scopes' => array('settings', 'autoload'), 'nav_icons' => array('settings' => 'repeat')),
    ),
);
