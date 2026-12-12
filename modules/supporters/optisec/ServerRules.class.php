<?php
/**
 * Server rules.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

namespace WPOptimizer\core;

use WPS\core\Settings;
use WPOptimizer\modules\supporters\WP_Htaccess;

/**
 * Registry of the server rules each module manages.
 */
class ServerRules
{
    /**
     * Registered rule groups, keyed by module.
     *
     * @var array
     */
    private static array $groups = array();

    /**
     * Register the server rules of a module.
     *
     * @param string $module             Module slug.
     * @param array  $rules              Rule names.
     * @param bool   $requires_file_mods Whether file modifications must be allowed.
     * @return void
     */
    public static function register(string $module, array $rules, bool $requires_file_mods = false): void
    {
        self::$groups[$module] = array('rules' => $rules, 'requires_file_mods' => $requires_file_mods);
    }

    /**
     * Get all registered rule groups.
     *
     * @return array
     */
    public static function registered_groups(): array
    {
        return self::$groups;
    }

    /**
     * Get the rules registered for a module.
     *
     * @param string $module Module slug.
     * @return array
     * @throws \LogicException When the module has not registered rules.
     */
    public static function rules_for(string $module): array
    {
        if (!isset(self::$groups[$module])) {
            throw new \LogicException("Register server rules for module '$module' before applying them.");
        }

        return self::$groups[$module]['rules'];
    }

    /**
     * Load the server rules writer.
     *
     * @return void
     */
    public static function load_writer(): void
    {
        require_once __DIR__ . '/localConf.php';
    }

    /**
     * Build a writer with each rule toggled according to the settings.
     *
     * @param array $rules    Rule names.
     * @param array $settings Settings.
     * @return WP_Htaccess
     */
    public static function prepare(array $rules, array $settings): WP_Htaccess
    {
        self::load_writer();
        $writer = new WP_Htaccess($settings);

        foreach ($rules as $rule) {
            $writer->toggle_rule($rule, Settings::get_option($settings, "$rule.active"));
        }

        return $writer;
    }

    /**
     * Write the rules to the server configuration if they changed.
     *
     * @param array $rules    Rule names.
     * @param array $settings Settings.
     * @return bool
     */
    public static function sync(array $rules, array $settings): bool
    {
        $writer = self::prepare($rules, $settings);

        return !$writer->edited() || $writer->write();
    }

    /**
     * Deactivate the given rules.
     *
     * @param array $rules Rule names.
     * @return bool
     */
    public static function deactivate(array $rules): bool
    {
        return self::sync($rules, array_fill_keys($rules, array('active' => false)));
    }
}
