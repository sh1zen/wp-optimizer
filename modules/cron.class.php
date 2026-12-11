<?php
/**
 * Cron.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

namespace WPOptimizer\modules;

use WPS\core\List_Table;
use WPS\modules\Module;

/**
 * Mod cron class.
 */
class Mod_Cron extends Module
{
    /**
     * Name.
     *
     * @var string|null
     */
    public static ?string $name = 'Cron Manager';


    /**
     * Context.
     *
     * @var string
     */
    protected string $context = 'wpopt';

    private const ACTION_NONCE = 'wpopt-cron-manager-action';
    private const DATETIME_INPUT_FORMAT = 'Y-m-d\TH:i';

    /**
     * Cron modules loaded.
     *
     * @var bool
     */
    private bool $cron_modules_loaded = false;

    /**
     * Custom schedules.
     *
     * @var array|null
     */
    private ?array $custom_schedules = null;

    /**
     * Callback lookup.
     *
     * @var array
     */
    private array $callback_lookup = array();

    /**
     * Formatted intervals.
     *
     * @var array
     */
    private array $formatted_intervals = array();

    /**
     * Cleanup.
     *
     * @param array $settings Settings.
     * @param array $all_settings All settings.
     * @return bool
     */
    public function cleanup(array $settings = array(), array $all_settings = array()): bool
    {
        wps('wpopt')->cron->deactivate();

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
        $settings = !empty($settings) ? $settings : wps('wpopt')->settings->get('cron', array());

        if (!empty($settings['active'])) {
            wps('wpopt')->cron->activate();
        }
        else {
            wps('wpopt')->cron->deactivate();
        }

        return true;
    }

    /**
     * Validate settings.
     *
     * @param mixed $input Input.
     * @param bool  $filtering Filtering.
     * @return array
     */
    public function validate_settings($input, $filtering = false): array
    {
        return wps('wpopt')->cron->cron_setting_validator($input, $filtering);
    }

    /**
     * Restricted access.
     *
     * @param string $context Context.
     * @return bool
     */
    public function restricted_access($context = ''): bool
    {
        switch ($context) {

            case 'settings':
            case 'render-admin':
                return !current_user_can('manage_options');

            default:
                return false;
        }
    }

    /**
     * Initialize the component.
     *
     * @return void
     */
    protected function init(): void
    {
        add_filter('cron_schedules', array($this, 'register_custom_schedules'));
    }

    /**
     * Setting fields.
     *
     * @param string $filter Filter.
     * @return array
     */
    protected function setting_fields($filter = ''): array
    {
        /**
         * Load here all module cron settings.
         */
        $this->load_cron_modules();

        return wps('wpopt')->cron->cron_setting_fields();
    }

    /**
     * Infos.
     *
     * @return array
     */
    protected function infos(): array
    {
        return array(
            'active'         => __('Enable or disable the Cron Manager. When active, scheduled tasks will run automatically.', 'wp-optimizer'),
            'execution-time' => __('Set the time of day when the cron task should be executed.', 'wp-optimizer'),
            'recurrence'     => __('Choose how often the optimization tasks should run.', 'wp-optimizer'),
            'database.active' => __('Automatically clean and optimize your database on the scheduled interval.', 'wp-optimizer'),
            'media.active'   => __('Automatically optimize uploaded images on the scheduled interval.', 'wp-optimizer'),
        );
    }

    /**
     * Register custom schedules.
     *
     * @param array $schedules Schedules.
     * @return array
     */
    public function register_custom_schedules(array $schedules): array
    {
        foreach ($this->get_custom_schedules() as $slug => $schedule) {
            $schedules[$slug] = array(
                'interval' => (int)$schedule['interval'],
                'display'  => (string)$schedule['display'],
            );
        }

        return $schedules;
    }

    /**
     * Render sub modules.
     *
     * @param bool $standalone Standalone.
     * @return void
     */
    public function render_sub_modules(bool $standalone = true): void
    {
        $this->load_cron_modules();
        $this->handle_cron_request();

        $search = $this->get_request_text('s');
        $now = time();
        $date_format = get_option('date_format') . ' ' . get_option('time_format');
        $events = $this->get_cron_events($search, $now);
        $summary = $this->get_event_summary($events);
        $schedules = wp_get_schedules();
        $custom_schedules = $this->get_custom_schedules();
        ?>
        <section class="wps-wrap wpopt-cron-manager">
            <div class="wpopt-cron-summary-block">
                <?php settings_errors('wpopt-cron-manager'); ?>
                <?php echo $this->render_summary($summary, $date_format); ?>
            </div>

            <div class="wpopt-cron-events-block">
                <?php echo $this->render_events_table($events, $schedules, $search, $date_format, $now); ?>
            </div>

            <?php echo $this->render_create_event_modal($schedules); ?>

            <div class="wpopt-cron-schedules-block">
                <h2><?php _e('Custom schedules', 'wp-optimizer'); ?></h2>
                <?php echo $this->render_schedules_table($schedules, $custom_schedules); ?>
            </div>
        </section>
        <?php
    }

    /**
     * Load cron modules.
     *
     * @return void
     */
    private function load_cron_modules(): void
    {
        if ($this->cron_modules_loaded) {
            return;
        }

        foreach (wps('wpopt')->moduleHandler->get_modules(array('scopes' => 'cron', 'excepts' => array('cron'))) as $module) {
            wps('wpopt')->moduleHandler->get_module_instance($module);
        }

        $this->cron_modules_loaded = true;
    }

    /**
     * Handle cron request.
     *
     * @return void
     */
    private function handle_cron_request(): void
    {
        if ('POST' !== ($_SERVER['REQUEST_METHOD'] ?? '') || empty($_POST['wpopt_cron_action'])) {
            return;
        }

        if (!current_user_can('manage_options')) {
            $this->add_cron_notice(__('You are not allowed to manage cron events.', 'wp-optimizer'), 'error');
            return;
        }

        if (!isset($_POST['_wpnonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_wpnonce'])), self::ACTION_NONCE)) {
            $this->add_cron_notice(__('Security check failed.', 'wp-optimizer'), 'error');
            return;
        }

        $action = sanitize_key(wp_unslash($_POST['wpopt_cron_action']));

        switch ($action) {
            case 'create_event':
                $this->create_event();
                break;

            case 'run_event':
                $this->run_event();
                break;

            case 'delete_event':
                $this->delete_event();
                break;

            case 'reschedule_event':
                $this->reschedule_event();
                break;

            case 'add_schedule':
                $this->add_schedule();
                break;

            case 'delete_schedule':
                $this->delete_schedule();
                break;
        }
    }

    /**
     * Create event.
     *
     * @return void
     */
    private function create_event(): void
    {
        $hook = $this->sanitize_hook((string)wp_unslash($_POST['event_hook'] ?? ''));
        $timestamp = $this->parse_local_datetime(wp_unslash($_POST['event_timestamp'] ?? ''));
        $recurrence = sanitize_key(wp_unslash($_POST['event_recurrence'] ?? 'single'));
        $args = $this->parse_json_args((string)wp_unslash($_POST['event_args'] ?? ''), $valid_args);

        if ('' === $hook || !$this->is_valid_hook($hook)) {
            $this->add_cron_notice(__('Use a valid hook name. Allowed characters are letters, numbers, underscore, dash, dot, slash and colon.', 'wp-optimizer'), 'error');
            return;
        }

        if (!$timestamp) {
            $this->add_cron_notice(__('Use a valid date and time.', 'wp-optimizer'), 'error');
            return;
        }

        if (!$valid_args) {
            $this->add_cron_notice(__('Arguments must be a valid JSON array.', 'wp-optimizer'), 'error');
            return;
        }

        if ('single' === $recurrence || '' === $recurrence) {
            $scheduled = wp_schedule_single_event($timestamp, $hook, $args);
        }
        elseif (isset(wp_get_schedules()[$recurrence])) {
            $scheduled = wp_schedule_event($timestamp, $recurrence, $hook, $args);
        }
        else {
            $this->add_cron_notice(__('Invalid recurrence selected.', 'wp-optimizer'), 'error');
            return;
        }

        if (false === $scheduled) {
            $this->add_cron_notice(__('Event was not scheduled. WordPress may already have an identical event at that timestamp.', 'wp-optimizer'), 'error');
            return;
        }

        $this->add_cron_notice(__('Cron event scheduled.', 'wp-optimizer'), 'updated');
    }

    /**
     * Run event.
     *
     * @return void
     */
    private function run_event(): void
    {
        $event = $this->get_posted_event();

        if (!$event) {
            $this->add_cron_notice(__('Cron event not found.', 'wp-optimizer'), 'error');
            return;
        }

        if (!has_action($event['hook'])) {
            $this->add_cron_notice(__('This event has no registered callback in the current request, so it cannot be run safely from the manager.', 'wp-optimizer'), 'error');
            return;
        }

        do_action_ref_array($event['hook'], array_values($event['args']));

        $this->add_cron_notice(__('Cron event executed. Its original schedule was preserved.', 'wp-optimizer'), 'updated');
    }

    /**
     * Delete event.
     *
     * @return void
     */
    private function delete_event(): void
    {
        $event = $this->get_posted_event();

        if (!$event) {
            $this->add_cron_notice(__('Cron event not found.', 'wp-optimizer'), 'error');
            return;
        }

        $deleted = wp_unschedule_event($event['timestamp'], $event['hook'], $event['args']);

        if (!$deleted) {
            $this->add_cron_notice(__('Cron event could not be deleted.', 'wp-optimizer'), 'error');
            return;
        }

        $this->add_cron_notice(__('Cron event deleted.', 'wp-optimizer'), 'updated');
    }

    /**
     * Reschedule event.
     *
     * @return void
     */
    private function reschedule_event(): void
    {
        $event = $this->get_posted_event();

        if (!$event) {
            $this->add_cron_notice(__('Cron event not found.', 'wp-optimizer'), 'error');
            return;
        }

        $new_timestamp = $this->parse_local_datetime(wp_unslash($_POST['new_timestamp'] ?? ''), $event['timestamp']);
        $new_recurrence = sanitize_key(wp_unslash($_POST['new_recurrence'] ?? 'single'));
        $new_hook = $this->sanitize_hook((string)wp_unslash($_POST['new_hook'] ?? $event['hook']));
        $raw_new_args = (string)wp_unslash($_POST['new_args'] ?? '');
        $new_args = $event['args'];

        if (!$new_timestamp) {
            $this->add_cron_notice(__('Use a valid date and time.', 'wp-optimizer'), 'error');
            return;
        }

        if ('' === $new_hook || !$this->is_valid_hook($new_hook)) {
            $this->add_cron_notice(__('Use a valid hook name. Allowed characters are letters, numbers, underscore, dash, dot, slash and colon.', 'wp-optimizer'), 'error');
            return;
        }

        if ('single' !== $new_recurrence && !isset(wp_get_schedules()[$new_recurrence])) {
            $this->add_cron_notice(__('Invalid recurrence selected.', 'wp-optimizer'), 'error');
            return;
        }

        if ('' !== trim($raw_new_args) && trim($raw_new_args) !== $this->format_args_json($event['args'])) {
            $new_args = $this->parse_json_args($raw_new_args, $valid_args);

            if (!$valid_args) {
                $this->add_cron_notice(__('Arguments must be a valid JSON array.', 'wp-optimizer'), 'error');
                return;
            }
        }

        $original = $event;
        $deleted = wp_unschedule_event($event['timestamp'], $event['hook'], $event['args']);

        if (!$deleted) {
            $this->add_cron_notice(__('Cron event could not be rescheduled.', 'wp-optimizer'), 'error');
            return;
        }

        if ('single' === $new_recurrence) {
            $scheduled = wp_schedule_single_event($new_timestamp, $new_hook, $new_args);
        }
        else {
            $scheduled = wp_schedule_event($new_timestamp, $new_recurrence, $new_hook, $new_args);
        }

        if (false === $scheduled) {
            $this->restore_event($original);
            $this->add_cron_notice(__('Cron event could not be rescheduled. The original event was restored.', 'wp-optimizer'), 'error');
            return;
        }

        $this->add_cron_notice(__('Cron event updated.', 'wp-optimizer'), 'updated');
    }

    /**
     * Add schedule.
     *
     * @return void
     */
    private function add_schedule(): void
    {
        $slug = sanitize_key(wp_unslash($_POST['schedule_slug'] ?? ''));
        $display = sanitize_text_field(wp_unslash($_POST['schedule_display'] ?? ''));
        $interval = absint(wp_unslash($_POST['schedule_interval'] ?? 0));

        if ('' === $slug || '' === $display || $interval < MINUTE_IN_SECONDS) {
            $this->add_cron_notice(__('Custom schedules need a slug, label and interval of at least 60 seconds.', 'wp-optimizer'), 'error');
            return;
        }

        $schedules = wp_get_schedules();
        $custom_schedules = $this->get_custom_schedules();

        if (isset($schedules[$slug]) && !isset($custom_schedules[$slug])) {
            $this->add_cron_notice(__('This schedule slug is reserved by WordPress or another plugin.', 'wp-optimizer'), 'error');
            return;
        }

        $custom_schedules[$slug] = array(
            'interval' => $interval,
            'display'  => $display,
        );

        if (!$this->save_custom_schedules($custom_schedules)) {
            $this->add_cron_notice(__('Custom schedule could not be saved.', 'wp-optimizer'), 'error');
            return;
        }

        $this->add_cron_notice(__('Custom schedule saved.', 'wp-optimizer'), 'updated');
    }

    /**
     * Delete schedule.
     *
     * @return void
     */
    private function delete_schedule(): void
    {
        $slug = sanitize_key(wp_unslash($_POST['schedule_slug'] ?? ''));
        $custom_schedules = $this->get_custom_schedules();

        if (!isset($custom_schedules[$slug])) {
            $this->add_cron_notice(__('Custom schedule not found.', 'wp-optimizer'), 'error');
            return;
        }

        unset($custom_schedules[$slug]);

        if (!$this->save_custom_schedules($custom_schedules)) {
            $this->add_cron_notice(__('Custom schedule could not be deleted.', 'wp-optimizer'), 'error');
            return;
        }

        $this->add_cron_notice(__('Custom schedule deleted. Events already using it should be rescheduled before the next run.', 'wp-optimizer'), 'updated');
    }

    /**
     * Get posted event.
     *
     * @return array
     */
    private function get_posted_event(): array
    {
        $timestamp = absint(wp_unslash($_POST['event_timestamp'] ?? 0));
        $hook = $this->sanitize_hook((string)wp_unslash($_POST['event_hook'] ?? ''));
        $signature = sanitize_text_field(wp_unslash($_POST['event_signature'] ?? ''));

        return $this->get_event($timestamp, $hook, $signature);
    }

    /**
     * Get event.
     *
     * @param int    $timestamp Timestamp.
     * @param string $hook Hook.
     * @param string $signature Signature.
     * @return array
     */
    private function get_event(int $timestamp, string $hook, string $signature): array
    {
        $crons = (array)_get_cron_array();

        if (!isset($crons[$timestamp][$hook][$signature])) {
            return array();
        }

        $event = $crons[$timestamp][$hook][$signature];
        $args = is_array($event['args'] ?? null) ? $event['args'] : array();

        return array(
            'timestamp' => $timestamp,
            'hook'      => $hook,
            'signature' => $signature,
            'schedule'  => $event['schedule'] ?? '',
            'args'      => $args,
            'interval'  => absint($event['interval'] ?? 0),
        );
    }

    /**
     * Restore event.
     *
     * @param array $event Event.
     * @return void
     */
    private function restore_event(array $event): void
    {
        if (empty($event['schedule'])) {
            wp_schedule_single_event($event['timestamp'], $event['hook'], $event['args']);
            return;
        }

        wp_schedule_event($event['timestamp'], $event['schedule'], $event['hook'], $event['args']);
    }

    /**
     * Get cron events.
     *
     * @param string $search Search.
     * @param int    $now Now.
     * @return array
     */
    private function get_cron_events(string $search, int $now): array
    {
        $crons = (array)_get_cron_array();
        $events = array();
        $search = strtolower(trim($search));

        foreach ($crons as $timestamp => $hooks) {
            $timestamp = (int)$timestamp;

            foreach ((array)$hooks as $hook => $instances) {
                $hook = (string)$hook;

                foreach ((array)$instances as $signature => $event) {
                    $args = is_array($event['args'] ?? null) ? $event['args'] : array();
                    $args_json = $this->format_args_json($args);

                    if ('' !== $search && false === stripos($hook . ' ' . $args_json, $search)) {
                        continue;
                    }

                    $events[] = array(
                        'timestamp'      => $timestamp,
                        'hook'           => $hook,
                        'signature'      => (string)$signature,
                        'schedule'       => (string)($event['schedule'] ?? ''),
                        'args'           => $args,
                        'args_json'      => $args_json,
                        'interval'       => absint($event['interval'] ?? 0),
                        'callback_found' => $this->has_callback($hook),
                        'is_due'         => $timestamp <= $now,
                    );
                }
            }
        }

        usort($events, static function ($a, $b) {
            return $a['timestamp'] <=> $b['timestamp'];
        });

        return $events;
    }

    /**
     * Get event summary.
     *
     * @param array $events Events.
     * @return array
     */
    private function get_event_summary(array $events): array
    {
        $summary = array(
            'total'             => count($events),
            'due'               => 0,
            'recurring'         => 0,
            'single'            => 0,
            'missing_callbacks' => 0,
            'next_event'        => null,
        );

        foreach ($events as $event) {
            $summary['due'] += $event['is_due'] ? 1 : 0;
            $summary['recurring'] += $event['schedule'] ? 1 : 0;
            $summary['single'] += $event['schedule'] ? 0 : 1;
            $summary['missing_callbacks'] += $event['callback_found'] ? 0 : 1;

            if (!$summary['next_event'] && !$event['is_due']) {
                $summary['next_event'] = $event;
            }
        }

        return $summary;
    }

    /**
     * Render summary.
     *
     * @param array  $summary Summary.
     * @param string $date_format Date format.
     * @return string
     */
    private function render_summary(array $summary, string $date_format): string
    {
        $next_event = $summary['next_event'];

        ob_start();
        ?>
        <div class="wpopt-cron-kpis">
            <div class="wpopt-cron-kpi"><span><?php _e('Events', 'wp-optimizer'); ?></span><strong><?php echo number_format_i18n($summary['total']); ?></strong></div>
            <div class="wpopt-cron-kpi"><span><?php _e('Due now', 'wp-optimizer'); ?></span><strong><?php echo number_format_i18n($summary['due']); ?></strong></div>
            <div class="wpopt-cron-kpi"><span><?php _e('Recurring', 'wp-optimizer'); ?></span><strong><?php echo number_format_i18n($summary['recurring']); ?></strong></div>
            <div class="wpopt-cron-kpi"><span><?php _e('Missing callbacks', 'wp-optimizer'); ?></span><strong><?php echo number_format_i18n($summary['missing_callbacks']); ?></strong></div>
        </div>
        <div class="wpopt-cron-health">
            <span class="wpopt-cron-badge <?php echo $summary['due'] ? 'is-warn' : 'is-ok'; ?>"><?php echo $summary['due'] ? esc_html__('Some events are overdue', 'wp-optimizer') : esc_html__('No overdue events', 'wp-optimizer'); ?></span>
            <span class="wpopt-cron-badge <?php echo $summary['missing_callbacks'] ? 'is-bad' : 'is-ok'; ?>"><?php echo $summary['missing_callbacks'] ? esc_html__('Callbacks need attention', 'wp-optimizer') : esc_html__('Callbacks loaded', 'wp-optimizer'); ?></span>
            <span class="wpopt-cron-badge"><?php echo $next_event ? esc_html(sprintf(__('Next: %s', 'wp-optimizer'), wps_time($date_format, 0, $next_event['timestamp'], true))) : esc_html__('No upcoming event', 'wp-optimizer'); ?></span>
        </div>
        <?php
        return ob_get_clean();
    }

    /**
     * Render event form.
     *
     * @param array $schedules Schedules.
     * @return string
     */
    private function render_event_form(array $schedules): string
    {
        ob_start();
        ?>
        <form method="POST" class="wpopt-cron-form-grid">
            <?php wp_nonce_field(self::ACTION_NONCE); ?>
            <input type="hidden" name="wpopt_cron_action" value="create_event">
            <label>
                <?php _e('Hook', 'wp-optimizer'); ?>
                <input type="text" name="event_hook" placeholder="my_plugin_cron_hook" required>
            </label>
            <label>
                <?php _e('First run', 'wp-optimizer'); ?>
                <input type="datetime-local" name="event_timestamp" value="<?php echo esc_attr(wps_time(self::DATETIME_INPUT_FORMAT, HOUR_IN_SECONDS)); ?>" required>
            </label>
            <label>
                <?php _e('Recurrence', 'wp-optimizer'); ?>
                <?php echo $this->render_schedule_select('event_recurrence', 'single', $schedules); ?>
            </label>
            <label class="wpopt-cron-full">
                <?php _e('Arguments as JSON', 'wp-optimizer'); ?>
                <textarea name="event_args" spellcheck="false">[]</textarea>
            </label>
            <div class="wpopt-cron-full">
                <button type="submit" class="wps wps-button wpopt-btn is-success"><?php _e('Schedule event', 'wp-optimizer'); ?></button>
                <span class="wpopt-cron-muted"><?php _e('Arguments are decoded as JSON and passed to the hook callback in order.', 'wp-optimizer'); ?></span>
            </div>
        </form>
        <?php
        return ob_get_clean();
    }

    /**
     * Render create event modal.
     *
     * @param array $schedules Schedules.
     * @return string
     */
    private function render_create_event_modal(array $schedules): string
    {
        ob_start();
        ?>
        <div id="wpopt-cron-create-event" class="wpopt-cron-modal" role="dialog" aria-modal="true" aria-labelledby="wpopt-cron-create-event-title">
            <a class="wpopt-cron-modal-backdrop" href="#" aria-label="<?php esc_attr_e('Close create event dialog', 'wp-optimizer'); ?>"></a>
            <div class="wpopt-cron-modal-panel">
                <div class="wpopt-cron-modal-head">
                    <h2 id="wpopt-cron-create-event-title"><?php _e('Create event', 'wp-optimizer'); ?></h2>
                    <a class="wpopt-cron-modal-close" href="#" aria-label="<?php esc_attr_e('Close create event dialog', 'wp-optimizer'); ?>">&times;</a>
                </div>
                <?php echo $this->render_event_form($schedules); ?>
            </div>
        </div>
        <?php
        return ob_get_clean();
    }

    /**
     * Render events table.
     *
     * @param array  $events Events.
     * @param array  $schedules Schedules.
     * @param string $search Search.
     * @param string $date_format Date format.
     * @param int    $now Now.
     * @return string
     */
    private function render_events_table(array $events, array $schedules, string $search, string $date_format, int $now): string
    {
        ob_start();
        ?>
        <div class="wpopt-cron-events-header">
            <div class="wpopt-cron-events-title">
                <span class="wpopt-cron-events-title-icon dashicons dashicons-calendar-alt" aria-hidden="true"></span>
                <div>
                    <h2><?php _e('Scheduled events', 'wp-optimizer'); ?></h2>
                    <p><?php _e('Manage and monitor your scheduled hooks and automated tasks.', 'wp-optimizer'); ?></p>
                </div>
            </div>
            <form method="GET" class="wpopt-cron-toolbar">
                <input type="hidden" name="page" value="<?php echo esc_attr($_GET['page'] ?? 'wpopt-cron'); ?>">
                <p class="search-box">
                    <a href="#wpopt-cron-create-event" class="button button-primary wpopt-cron-create-button"><span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span><?php _e('Create event', 'wp-optimizer'); ?></a>
                    <label class="screen-reader-text" for="wpopt-cron-search-input"><?php _e('Search events', 'wp-optimizer'); ?></label>
                    <input type="search" id="wpopt-cron-search-input" name="s" placeholder="<?php esc_attr_e('Search events', 'wp-optimizer'); ?>" value="<?php echo esc_attr($search); ?>">
                    <?php submit_button(__('Search', 'wp-optimizer'), 'button button-primary', false, false, array('id' => 'search-submit')); ?>
                </p>
            </form>
        </div>
        <div class="wpopt-cron-events">
            <?php if (empty($events)): ?>
                <div class="wpopt-cron-empty"><?php _e('No cron events found.', 'wp-optimizer'); ?></div>
            <?php endif; ?>
            <?php foreach ($events as $event): ?>
                <?php $relative_time = sprintf(
                    $event['is_due'] ? __('%s overdue', 'wp-optimizer') : __('in %s', 'wp-optimizer'),
                    human_time_diff(min($now, $event['timestamp']), max($now, $event['timestamp']))
                ); ?>
                <details class="wpopt-cron-event-row <?php echo $event['is_due'] ? 'is-due' : ''; ?>">
                    <summary class="wpopt-cron-event-summary">
                        <span class="wpopt-cron-row-icon dashicons dashicons-calendar-alt" aria-hidden="true"></span>
                        <div class="wpopt-cron-time">
                            <span class="wpopt-cron-cell-label"><?php _e('Next run', 'wp-optimizer'); ?></span>
                            <strong><?php echo esc_html(wps_time($date_format, 0, $event['timestamp'], true)); ?></strong>
                            <small><?php echo esc_html($relative_time); ?></small>
                        </div>
                        <div>
                            <span class="wpopt-cron-cell-label"><?php _e('Hook', 'wp-optimizer'); ?></span>
                            <code class="wpopt-cron-hook"><?php echo esc_html($event['hook']); ?></code>
                        </div>
                        <div>
                            <span class="wpopt-cron-cell-label"><?php _e('Schedule', 'wp-optimizer'); ?></span>
                            <span class="wpopt-cron-schedule">
                                <span class="dashicons dashicons-update-alt" aria-hidden="true"></span>
                                <?php echo esc_html($this->format_schedule_label($event, $schedules)); ?>
                            </span>
                        </div>
                        <div>
                            <span class="wpopt-cron-cell-label"><?php _e('Arguments', 'wp-optimizer'); ?></span>
                            <pre class="wpopt-cron-args"><?php echo esc_html($event['args_json']); ?></pre>
                        </div>
                        <div class="wpopt-cron-status">
                            <span class="wpopt-cron-cell-label"><?php _e('Status', 'wp-optimizer'); ?></span>
                            <span class="wpopt-cron-badge <?php echo $event['is_due'] ? 'is-warn' : 'is-ok'; ?>"><?php echo $event['is_due'] ? esc_html__('Due', 'wp-optimizer') : esc_html__('Scheduled', 'wp-optimizer'); ?></span>
                            <span class="wpopt-cron-badge <?php echo $event['callback_found'] ? 'is-ok' : 'is-bad'; ?>"><?php echo $event['callback_found'] ? esc_html__('Callback found', 'wp-optimizer') : esc_html__('Missing callback', 'wp-optimizer'); ?></span>
                        </div>
                        <span class="wpopt-cron-chevron dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span>
                    </summary>
                    <div class="wpopt-cron-event-actions">
                        <form method="POST" class="wpopt-cron-actions">
                            <?php wp_nonce_field(self::ACTION_NONCE); ?>
                            <?php echo $this->render_event_identity_fields($event); ?>
                            <div class="wpopt-cron-control is-date">
                                <label><?php _e('Next run', 'wp-optimizer'); ?></label>
                                <input type="datetime-local" name="new_timestamp" value="<?php echo esc_attr(wps_time(self::DATETIME_INPUT_FORMAT, 0, $event['timestamp'])); ?>">
                            </div>
                            <div class="wpopt-cron-control is-schedule">
                                <label><?php _e('Recurrence', 'wp-optimizer'); ?></label>
                                <?php echo $this->render_schedule_select('new_recurrence', $event['schedule'] ?: 'single', $schedules); ?>
                            </div>
                            <details class="wpopt-cron-edit">
                                <summary><span class="dashicons dashicons-edit" aria-hidden="true"></span><?php _e('Edit hook and arguments', 'wp-optimizer'); ?></summary>
                                <div class="wpopt-cron-edit-fields">
                                    <label>
                                        <?php _e('Hook', 'wp-optimizer'); ?>
                                        <input type="text" name="new_hook" value="<?php echo esc_attr($event['hook']); ?>" required>
                                    </label>
                                    <label>
                                        <?php _e('Arguments as JSON array', 'wp-optimizer'); ?>
                                        <textarea name="new_args" spellcheck="false"><?php echo esc_textarea($event['args_json']); ?></textarea>
                                    </label>
                                </div>
                            </details>
                            <div class="wpopt-cron-action-buttons">
                                <button type="submit" name="wpopt_cron_action" value="reschedule_event" class="wps wps-button wpopt-btn is-info"><span class="dashicons dashicons-saved" aria-hidden="true"></span><?php _e('Save', 'wp-optimizer'); ?></button>
                                <button type="submit" name="wpopt_cron_action" value="run_event" class="wps wps-button wpopt-btn is-success" <?php disabled(!$event['callback_found']); ?>><span class="dashicons dashicons-controls-play" aria-hidden="true"></span><?php _e('Run now', 'wp-optimizer'); ?></button>
                                <button type="submit" name="wpopt_cron_action" value="delete_event" class="wps wps-button wpopt-btn is-danger" data-wps-confirm="<?php echo esc_attr__('Delete this cron event?', 'wp-optimizer'); ?>"><span class="dashicons dashicons-trash" aria-hidden="true"></span><?php _e('Delete', 'wp-optimizer'); ?></button>
                            </div>
                        </form>
                    </div>
                </details>
            <?php endforeach; ?>
        </div>
        <?php
        return ob_get_clean();
    }

    /**
     * Render schedules table.
     *
     * @param array $schedules Schedules.
     * @param array $custom_schedules Custom schedules.
     * @return string
     */
    private function render_schedules_table(array $schedules, array $custom_schedules): string
    {
        $rows = array();

        foreach ($schedules as $slug => $schedule) {
            $is_custom_schedule = isset($custom_schedules[$slug]);
            $actions = '';

            if ($is_custom_schedule) {
                ob_start();
                ?>
                <form method="POST">
                    <?php wp_nonce_field(self::ACTION_NONCE); ?>
                    <input type="hidden" name="wpopt_cron_action" value="delete_schedule">
                    <input type="hidden" name="schedule_slug" value="<?php echo esc_attr($slug); ?>">
                    <button type="submit" class="wps wps-button wpopt-btn is-danger" data-wps-confirm="<?php echo esc_attr__('Delete this custom schedule?', 'wp-optimizer'); ?>"><?php _e('Delete', 'wp-optimizer'); ?></button>
                </form>
                <?php
                $actions = ob_get_clean();
            }
            else {
                $actions = '<span class="wpopt-cron-pill is-readonly">' . esc_html__('Read only', 'wp-optimizer') . '</span>';
            }

            $rows[] = array(
                'slug' => '<code>' . esc_html($slug) . '</code>',
                'label' => '<span class="wpopt-cron-schedule-label">' . esc_html($schedule['display'] ?? $slug) . '</span>',
                'interval' => '<span class="wpopt-cron-pill">' . esc_html($this->format_interval(absint($schedule['interval'] ?? 0))) . '</span>',
                'source' => '<span class="wpopt-cron-pill ' . ($is_custom_schedule ? 'is-source-custom' : '') . '">' . ($is_custom_schedule ? esc_html__('WP Optimizer', 'wp-optimizer') : esc_html__('WordPress/plugin', 'wp-optimizer')) . '</span>',
                'actions' => $actions,
            );
        }

        ob_start();
        ?>
        <div class="wpopt-cron-schedules-wrap">
            <?php
            echo List_Table::generateHTML_table(array(
                'class' => 'striped wpopt-cron-schedules',
                'columns' => array(
                    'slug' => __('Slug', 'wp-optimizer'),
                    'label' => __('Label', 'wp-optimizer'),
                    'interval' => __('Interval', 'wp-optimizer'),
                    'source' => __('Source', 'wp-optimizer'),
                    'actions' => __('Actions', 'wp-optimizer'),
                ),
                'rows' => $rows,
                'empty' => __('No schedules available.', 'wp-optimizer'),
            ));
            ?>
        </div>
        <h3><?php _e('Add custom schedule', 'wp-optimizer'); ?></h3>
        <form method="POST" class="wpopt-cron-actions">
            <?php wp_nonce_field(self::ACTION_NONCE); ?>
            <input type="hidden" name="wpopt_cron_action" value="add_schedule">
            <input type="text" name="schedule_slug" placeholder="every_10_minutes" required>
            <input type="text" name="schedule_display" placeholder="<?php esc_attr_e('Every 10 minutes', 'wp-optimizer'); ?>" required>
            <input type="number" name="schedule_interval" min="60" step="1" placeholder="600" required>
            <button type="submit" class="wps wps-button wpopt-btn is-success"><?php _e('Add schedule', 'wp-optimizer'); ?></button>
        </form>
        <?php
        return ob_get_clean();
    }

    /**
     * Render event identity fields.
     *
     * @param array $event Event.
     * @return string
     */
    private function render_event_identity_fields(array $event): string
    {
        return sprintf(
            '<input type="hidden" name="event_timestamp" value="%d"><input type="hidden" name="event_hook" value="%s"><input type="hidden" name="event_signature" value="%s">',
            (int)$event['timestamp'],
            esc_attr($event['hook']),
            esc_attr($event['signature'])
        );
    }

    /**
     * Render schedule select.
     *
     * @param string $name Name.
     * @param string $selected Selected.
     * @param array  $schedules Schedules.
     * @return string
     */
    private function render_schedule_select(string $name, string $selected, array $schedules): string
    {
        ob_start();
        ?>
        <select name="<?php echo esc_attr($name); ?>">
            <option value="single" <?php selected($selected, 'single'); ?>><?php _e('Single event', 'wp-optimizer'); ?></option>
            <?php foreach ($schedules as $slug => $schedule): ?>
                <option value="<?php echo esc_attr($slug); ?>" <?php selected($selected, $slug); ?>>
                    <?php echo esc_html(sprintf('%s (%s)', $schedule['display'] ?? $slug, $this->format_interval(absint($schedule['interval'] ?? 0)))); ?>
                </option>
            <?php endforeach; ?>
        </select>
        <?php
        return ob_get_clean();
    }

    /**
     * Get custom schedules.
     *
     * @return array
     */
    private function get_custom_schedules(): array
    {
        if (null !== $this->custom_schedules) {
            return $this->custom_schedules;
        }

        $module_settings = wps('wpopt')->settings->get($this->slug, array());
        $raw_schedules = $module_settings['custom_schedules'] ?? $this->option('custom_schedules', array());

        if (!is_array($raw_schedules)) {
            $this->custom_schedules = array();
            return $this->custom_schedules;
        }

        $schedules = array();

        foreach ($raw_schedules as $slug => $schedule) {
            if (!is_array($schedule)) {
                continue;
            }

            $slug = sanitize_key($slug);
            $interval = absint($schedule['interval'] ?? 0);
            $display = sanitize_text_field((string)($schedule['display'] ?? ''));

            if ('' === $slug || $interval < MINUTE_IN_SECONDS || '' === $display) {
                continue;
            }

            $schedules[$slug] = array(
                'interval' => $interval,
                'display'  => $display,
            );
        }

        $this->custom_schedules = $schedules;

        return $this->custom_schedules;
    }

    /**
     * Save custom schedules.
     *
     * @param array $custom_schedules Custom schedules.
     * @return bool
     */
    private function save_custom_schedules(array $custom_schedules): bool
    {
        $settings = wps('wpopt')->settings->get('', array());

        if (!is_array($settings)) {
            $settings = array();
        }

        if (!isset($settings[$this->slug]) || !is_array($settings[$this->slug])) {
            $settings[$this->slug] = array();
        }

        $settings[$this->slug]['custom_schedules'] = $custom_schedules;

        $saved = (bool)wps('wpopt')->settings->reset($settings);

        if ($saved) {
            $this->custom_schedules = $custom_schedules;
        }

        return $saved;
    }

    /**
     * Parse json args.
     *
     * @param string    $raw_args Raw args.
     * @param bool|null $valid Valid.
     * @return array
     */
    private function parse_json_args(string $raw_args, ?bool &$valid): array
    {
        $raw_args = trim($raw_args);

        if ('' === $raw_args) {
            $valid = true;
            return array();
        }

        $decoded = json_decode($raw_args, true);

        if (JSON_ERROR_NONE !== json_last_error() || !is_array($decoded) || !$this->is_list_array($decoded)) {
            $valid = false;
            return array();
        }

        $valid = true;
        return $decoded;
    }

    /**
     * Check whether list array.
     *
     * @param array $value Value.
     * @return bool
     */
    private function is_list_array(array $value): bool
    {
        if (array() === $value) {
            return true;
        }

        return array_keys($value) === range(0, count($value) - 1);
    }

    /**
     * Parse local datetime.
     *
     * @param string $value Value.
     * @param int    $original Original.
     * @return int
     */
    private function parse_local_datetime($value, int $original = 0): int
    {
        if (!is_string($value) || !preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2})?\z/', $value)) {
            return 0;
        }

        $format = strlen($value) === 16 ? self::DATETIME_INPUT_FORMAT : self::DATETIME_INPUT_FORMAT . ':s';

        // An unchanged minute can represent two instants or hide the event's seconds.
        if ($original > 0 && wps_time($format, 0, $original) === $value) {
            return $original;
        }

        $timestamp = wps_str_to_time($value);
        return $timestamp > 0 && wps_time($format, 0, $timestamp) === $value ? $timestamp : 0;
    }

    /**
     * Sanitize hook.
     *
     * @param string $hook Hook.
     * @return string
     */
    private function sanitize_hook(string $hook): string
    {
        return trim(sanitize_text_field($hook));
    }

    /**
     * Check whether valid hook.
     *
     * @param string $hook Hook.
     * @return bool
     */
    private function is_valid_hook(string $hook): bool
    {
        return (bool)preg_match('/^[A-Za-z0-9_\-\/.:]+$/', $hook);
    }

    /**
     * Get request text.
     *
     * @param string $key Key.
     * @return string
     */
    private function get_request_text(string $key): string
    {
        $value = $_GET[$key] ?? '';

        if (!is_scalar($value)) {
            return '';
        }

        return sanitize_text_field(wp_unslash((string)$value));
    }

    /**
     * Format schedule label.
     *
     * @param array $event Event.
     * @param array $schedules Schedules.
     * @return string
     */
    private function format_schedule_label(array $event, array $schedules): string
    {
        if (empty($event['schedule'])) {
            return __('Single event', 'wp-optimizer');
        }

        $schedule = $schedules[$event['schedule']] ?? array();
        $display = $schedule['display'] ?? $event['schedule'];
        $interval = absint($event['interval'] ?: ($schedule['interval'] ?? 0));

        if (!$interval) {
            return (string)$display;
        }

        return sprintf('%s, %s', $display, $this->format_interval($interval));
    }

    /**
     * Format interval.
     *
     * @param int $seconds Seconds.
     * @return string
     */
    private function format_interval(int $seconds): string
    {
        if (isset($this->formatted_intervals[$seconds])) {
            return $this->formatted_intervals[$seconds];
        }

        if ($seconds < MINUTE_IN_SECONDS) {
            return $this->formatted_intervals[$seconds] = sprintf(_n('%s second', '%s seconds', $seconds, 'wp-optimizer'), number_format_i18n($seconds));
        }

        if ($seconds < HOUR_IN_SECONDS) {
            $minutes = (int)round($seconds / MINUTE_IN_SECONDS);
            return $this->formatted_intervals[$seconds] = sprintf(_n('%s minute', '%s minutes', $minutes, 'wp-optimizer'), number_format_i18n($minutes));
        }

        if ($seconds < DAY_IN_SECONDS) {
            $hours = round($seconds / HOUR_IN_SECONDS, 1);
            return $this->formatted_intervals[$seconds] = sprintf(_n('%s hour', '%s hours', (int)ceil($hours), 'wp-optimizer'), number_format_i18n($hours, 1));
        }

        $days = round($seconds / DAY_IN_SECONDS, 1);
        return $this->formatted_intervals[$seconds] = sprintf(_n('%s day', '%s days', (int)ceil($days), 'wp-optimizer'), number_format_i18n($days, 1));
    }

    /**
     * Check whether it has callback.
     *
     * @param string $hook Hook.
     * @return bool
     */
    private function has_callback(string $hook): bool
    {
        if (!array_key_exists($hook, $this->callback_lookup)) {
            $this->callback_lookup[$hook] = has_action($hook) !== false;
        }

        return $this->callback_lookup[$hook];
    }

    /**
     * Format args json.
     *
     * @param array $args Args.
     * @return string
     */
    private function format_args_json(array $args): string
    {
        $json = wp_json_encode($args, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if (is_string($json)) {
            return $json;
        }

        return maybe_serialize($args);
    }

    /**
     * Add cron notice.
     *
     * @param string $message Message.
     * @param string $type Type.
     * @return void
     */
    private function add_cron_notice(string $message, string $type = 'updated'): void
    {
        add_settings_error('wpopt-cron-manager', sanitize_key(md5($message)), $message, $type);
    }
}
