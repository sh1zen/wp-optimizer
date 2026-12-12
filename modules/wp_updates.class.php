<?php
/**
 * Wp updates.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

namespace WPOptimizer\modules;

use WPS\modules\Module;

/**
 * Module for updates handling
 */
class Mod_WP_Updates extends Module
{
    private const LEGACY_OPTIMIZER_UPDATE_CHECK_HOOK = 'wpopt_optimizer_update_check';


    /**
     * Context.
     *
     * @var string
     */
    protected string $context = 'wpopt';

    /**
     * Cleanup.
     *
     * @param array $settings Settings.
     * @param array $all_settings All settings.
     * @return bool
     */
    public function cleanup(array $settings = array(), array $all_settings = array()): bool
    {
        $this->clear_scheduled_hook(self::LEGACY_OPTIMIZER_UPDATE_CHECK_HOOK);
        $this->restore_scheduled_hook('wp_version_check');
        $this->restore_scheduled_hook('wp_update_plugins');
        $this->restore_scheduled_hook('wp_update_themes');

        return true;
    }

    /**
     * Activate.
     *
     * @param array $settings Settings.
     * @param array $all_settings All settings.
     * @return bool
     */
    public function activate(array $settings = array(), array $all_settings = array()): bool
    {
        $this->disable_updates();

        return true;
    }

    /**
     * Restricted access.
     *
     * @param string $context Context.
     * @return bool
     */
    public function restricted_access($context = ''): bool
    {
        if ('settings' === $context)
            return !current_user_can('manage_options');

        return false;
    }

    /**
     * Initialize the component.
     *
     * @return void
     */
    protected function init(): void
    {
        $this->disable_updates();
    }

    /**
     * Disable updates.
     *
     * @return void
     */
    private function disable_updates()
    {
        // Remove events created by older versions, regardless of the current settings.
        $this->clear_scheduled_hook(self::LEGACY_OPTIMIZER_UPDATE_CHECK_HOOK);
        // Restore WordPress plugin checks if an older version cleared their schedule.
        $this->restore_scheduled_hook('wp_update_plugins');

        if ($this->option('core-updates')) {
            remove_action('init', 'wp_version_check');

            add_filter('pre_option_update_core', '__return_null');

            add_filter('wp_auto_update_core', '__return_false');
            add_filter('auto_update_core', '__return_false');
            add_filter('allow_minor_auto_core_updates', '__return_false');
            add_filter('allow_major_auto_core_updates', '__return_false');
            add_filter('allow_dev_auto_core_updates', '__return_false');

            remove_action('wp_version_check', 'wp_version_check');

            $this->clear_scheduled_hook('wp_version_check');
        }

        if ($this->option('page-updates')) {
            // Remove updates page.

            add_action('admin_menu', function () {
                remove_submenu_page('index.php', 'update-core.php');
            });
        }

        if ($this->option('plugin-updates')) {
            add_filter('auto_update_plugin', '__return_false');
        }

        if ($this->option('theme-updates')) {
            // Disable theme checks.
            remove_action('load-update-core.php', 'wp_update_themes');
            remove_action('load-themes.php', 'wp_update_themes');
            remove_action('load-update.php', 'wp_update_themes');
            remove_action('wp_update_themes', 'wp_update_themes');
            remove_action('admin_init', '_maybe_update_themes');
            $this->clear_scheduled_hook('wp_update_themes');

            add_filter('auto_update_theme', '__return_false');
        }

        if ($this->option('message-updates')) {
            // Hide nag messages.
            remove_action('admin_notices', 'update_nag', 3);
            remove_action('network_admin_notices', 'update_nag', 3);
            remove_action('admin_notices', 'maintenance_nag');
            remove_action('network_admin_notices', 'maintenance_nag');
        }

        if ($this->option('automatic-updates')) {

            add_filter('automatic_updater_disabled', '__return_true');

            remove_action('admin_init', 'wp_maybe_auto_update');
            remove_action('admin_init', 'wp_auto_update_core');
            remove_action('wp_version_check', 'wp_version_check');
            remove_action('admin_init', '_maybe_update_core');
            remove_action('wp_maybe_auto_update', 'wp_maybe_auto_update');

            add_filter('auto_update_translation', '__return_false');

            add_filter('allow_minor_auto_core_updates', '__return_false');
            add_filter('allow_major_auto_core_updates', '__return_false');
            add_filter('allow_dev_auto_core_updates', '__return_false');

            add_filter('auto_update_core', '__return_false');
            add_filter('wp_auto_update_core', '__return_false');
            add_filter('auto_update_plugin', '__return_false');
            add_filter('auto_update_theme', '__return_false');
        }

        if ($this->option('mail-updates')) {
            add_filter('auto_core_update_send_email', '__return_false');
            add_filter('auto_core_update_send_email', '__return_false');
            add_filter('automatic_updates_send_debug_email ', '__return_false');
            add_filter('send_core_update_notification_email', '__return_false');
        }
    }

    /**
     * Clear scheduled hook.
     *
     * @param string $hook Hook.
     * @return void
     */
    private function clear_scheduled_hook(string $hook): void
    {
        if (wp_next_scheduled($hook)) {
            wp_clear_scheduled_hook($hook);
        }
    }

    /**
     * Restore scheduled hook.
     *
     * @param string $hook Hook.
     * @return void
     */
    private function restore_scheduled_hook(string $hook): void
    {
        if (!wp_next_scheduled($hook)) {
            wp_schedule_event(time(), 'twicedaily', $hook);
        }
    }

    /**
     * Setting fields.
     *
     * @param string $filter Filter.
     * @return array
     */
    protected function setting_fields($filter = ''): array
    {
        return $this->group_setting_fields(
            $this->setting_field(__('Disable Wordpress Core Updates', 'wp-optimizer'), "core-updates", "checkbox", ['risk' => 'danger']),
            $this->setting_field(__('Disable Automatic Plugin Updates', 'wp-optimizer'), "plugin-updates", "checkbox", ['risk' => 'danger']),
            $this->setting_field(__('Disable Themes Updates', 'wp-optimizer'), "theme-update", "checkbox", ['risk' => 'danger']),
            $this->setting_field(__('Disable Updates Messages', 'wp-optimizer'), "message-updates", "checkbox"),
            $this->setting_field(__('Remove Updates Page', 'wp-optimizer'), "page-updates", "checkbox"),
            $this->setting_field(__('Disable Automatic Updates', 'wp-optimizer'), "automatic-updates", "checkbox"),
            $this->setting_field(__('Disable WordPress update notices mail', 'wp-optimizer'), "mail-updates", "checkbox")
        );
    }

    /**
     * Infos.
     *
     * @return array
     */
    protected function infos(): array
    {
        return [
            'core-updates'      => __("Disable WordPress core update checks and background update routines.", 'wp-optimizer'),
            'plugin-updates'    => __("Disable automatic plugin updates while keeping plugin update checks enabled.", 'wp-optimizer'),
            'theme-update'      => __("Disable theme update checks and automatic theme updates.", 'wp-optimizer'),
            'message-updates'   => __("Hide update notifications in the WordPress admin area.", 'wp-optimizer'),
            'page-updates'      => __("Remove the Updates page from the WordPress admin menu.", 'wp-optimizer'),
            'automatic-updates' => __("Disable the automatic updater for core, plugins, themes and translations.", 'wp-optimizer'),
            'mail-updates'      => __("Disable automatic update notification emails sent by WordPress.", 'wp-optimizer'),
        ];
    }
}

