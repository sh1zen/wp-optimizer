<?php
/**
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 */

namespace WPS\core;

/**
 * Generic Cron Handler for all WPS Modules
 */
class CronForModules
{
    private array $settings;

    private string $context;

    private array $modules;

    public function __construct($context, string $settings_path = '')
    {
        $this->context = $context;

        $defaults = array(
            'execution-time' => '01:00:00',
            'active'         => false,
            'recurrence'     => 'daily'
        );
        $this->settings = $settings_path !== '' ? wps($context)->settings->get($settings_path, $defaults) : $defaults;

        $this->modules = wps($this->context)->moduleHandler->get_modules('cron', true);

        add_action("$this->context-cron", [$this, 'exec_cron']);

        $this->sync_schedule();

        if (wp_doing_cron()) {
            add_action('init', [$this, 'restore_missing_schedule'], 10001);
        }
    }

    public function cron_setting_validator($input, $filtering): array
    {
        $input = is_array($input) ? $input : array();
        $schedules = array_keys(wp_get_schedules());

        $valid = $filtering ? wp_parse_args($input, $this->settings) : [];

        $recurrence = (string)($input['recurrence'] ?? ($this->settings['recurrence'] ?? 'daily'));

        $valid['active'] = $filtering ? !empty($input['active']) : isset($input['active']);
        $valid['execution-time'] = StringHelper::sanitize_text((string)($input['execution-time'] ?? ($this->settings['execution-time'] ?? '01:00')));
        $valid['recurrence'] = in_array($recurrence, $schedules, true) ? $recurrence : 'daily';

        if ($filtering) {
            return $valid;
        }

        $this->settings = array_merge($this->settings, $valid);
        $this->sync_schedule();

        foreach ($this->modules as $module) {
            $module_object = wps($this->context)->moduleHandler->get_module_instance($module);
            $valid = array_merge($valid, $module_object->cron_validate_settings($input, $filtering));
        }

        return $valid;
    }

    private function set_schedule($time, $recurrence = 'daily', bool $restoring = false): void
    {
        if (!$time) {
            return;
        }

        $scheduled = CronActions::schedule("$this->context-cron", $recurrence, [$this, 'exec_cron'], $time, true, $restoring);
        if ($restoring && !$scheduled) {
            wps_log("Could not restore the $this->context cron event.", 'cron', 'error');
        }
    }

    /** Repair the schedule during cron-only traffic, after custom recurrences load. */
    public function restore_missing_schedule(): void
    {
        if ($this->option('active') && wp_next_scheduled("$this->context-cron") === false) {
            CronLock::run($this->context, function (): bool {
                if (wp_next_scheduled("$this->context-cron") === false) {
                    $this->set_schedule($this->option('execution-time', '01:00'), $this->option('recurrence', 'daily'), true);
                }
                return true;
            });
        }
    }

    private function sync_schedule(): void
    {
        if (wp_doing_cron() || wp_doing_ajax()) {
            return;
        }

        if (!$this->option('active')) {
            $this->deactivate();
            return;
        }

        $this->set_schedule($this->option('execution-time', '01:00'), $this->option('recurrence', 'daily'));
    }

    public function deactivate(): void
    {
        CronActions::unschedule_event("$this->context-cron");
    }

    public function cron_setting_fields(): array
    {
        $schedules = array_keys(wp_get_schedules());

        $cron_settings = [
            ['type' => 'checkbox', 'name' => __('Active', 'wps'), 'id' => 'active', 'value' => $this->option('active')],
            ['type' => 'time', 'name' => __('Execution Time', 'wps'), 'id' => 'execution-time', 'value' => $this->option('execution-time', '01:00'), 'depend' => 'active'],
            ['type' => 'dropdown', 'name' => __('Schedule', 'wps'), 'id' => 'recurrence', 'list' => $schedules, 'value' => $this->option('recurrence', 'daily') ?: 'daily', 'depend' => 'active'],
        ];

        foreach ($this->modules as $module) {
            $module_object = wps($this->context)->moduleHandler->get_module_instance($module);
            $cron_settings = array_merge($cron_settings, $module_object->cron_setting_fields());
        }

        return $cron_settings;
    }

    public function option($path_name = '', $default = false)
    {
        return Settings::get_option($this->settings, $path_name, $default);
    }

    public function activate(): void
    {
        $this->sync_schedule();
    }

    /** Run one scheduled batch per site and context at a time. */
    public function exec_cron($args = array()): void
    {
        if (!$this->option('active')) {
            return;
        }

        CronLock::run($this->context, function () use ($args): bool {
            if (wps_core()->debug) {
                wps_core()->meter->lap('init_cron');
            }

            do_action("{$this->context}_exec_cron", $args);

            if (wps_core()->debug) {
                wps_core()->meter->lap('end_cron');
            }
            return true;
        });
    }

    /** Check whether a worker currently holds the lock. */
    public function is_running(): bool
    {
        return CronLock::is_held($this->context);
    }

    public function is_active($module)
    {
        return $this->option("$module.active");
    }
}
