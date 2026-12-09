<?php
/**
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 */

namespace WPOptimizer\core;

use WPS\core\Settings;
use WPOptimizer\modules\supporters\WP_Htaccess;

class ServerRules
{
    private static array $groups = array();

    public static function register(string $module, array $rules, bool $requires_file_mods = false): void
    {
        self::$groups[$module] = array('rules' => $rules, 'requires_file_mods' => $requires_file_mods);
    }

    public static function registered_groups(): array
    {
        return self::$groups;
    }

    public static function rules_for(string $module): array
    {
        if (!isset(self::$groups[$module])) {
            throw new \LogicException("Register server rules for module '$module' before applying them.");
        }

        return self::$groups[$module]['rules'];
    }

    public static function load_writer(): void
    {
        require_once __DIR__ . '/localConf.php';
    }

    public static function prepare(array $rules, array $settings): WP_Htaccess
    {
        self::load_writer();
        $writer = new WP_Htaccess($settings);

        foreach ($rules as $rule) {
            $writer->toggle_rule($rule, Settings::get_option($settings, "$rule.active"));
        }

        return $writer;
    }

    public static function sync(array $rules, array $settings): bool
    {
        $writer = self::prepare($rules, $settings);

        return !$writer->edited() || $writer->write();
    }

    public static function deactivate(array $rules): bool
    {
        return self::sync($rules, array_fill_keys($rules, array('active' => false)));
    }
}
