<?php
/**
 * Settings.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

namespace WPOptimizer\modules;

use WPS\core\RequestActions;
use WPS\core\addon\Exporter;
use WPS\core\Graphic;
use WPS\core\List_Table;
use WPS\modules\Module;

/**
 * Mod settings class.
 */
class Mod_Settings extends Module
{
    /**
     * Name.
     *
     * @var string|null
     */
    public static ?string $name = 'Settings';

    private const BACKUP_OPTION = 'wpopt_configuration_backups';
    private const BACKUP_ITEM = 'configuration_backups';
    private const BACKUP_CONTEXT = 'settings';
    private const BACKUP_MIN_INTERVAL_SECONDS = 900;
    private const BACKUP_MAX_ENTRIES = 50;


    /**
     * Context.
     *
     * @var string
     */
    protected string $context = 'wpopt';

    /**
     * Initialize the component.
     *
     * @return void
     */
    protected function init(): void
    {
        add_filter('pre_update_option_wpopt', array($this, 'backup_before_wpopt_option_update'), 10, 3);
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

            case 'ajax':
            case 'settings':
                return !current_user_can('manage_options');

            default:
                return false;
        }
    }

    /**
     * Actions.
     *
     * @return void
     */
    public function actions(): void
    {
        if (!is_admin() || !current_user_can('manage_options')) {
            return;
        }

        RequestActions::request($this->action_hook, function ($action) {

            $response = false;
            $action_parts = explode(':', (string)$action, 2);
            $action = $action_parts[0];
            $backup_id = sanitize_key((string)($action_parts[1] ?? ''));

            switch ($action) {

                case 'reset_options':
                    $response = wps('wpopt')->moduleHandler->reset_modules(null, false);
                    $response = wps('wpopt')->settings->reset() && $response;
                    $response &= wps('wpopt')->moduleHandler->upgrade();
                    $response = $this->apply_configuration_lifecycle(wps('wpopt')->settings->get('', array())) && $response;
                    $this->redirect_after_action($response);
                    break;

                case 'restore_options':
                    $response = wps('wpopt')->moduleHandler->upgrade();
                    if ($response) {
                        $response = $this->apply_configuration_lifecycle(wps('wpopt')->settings->get('', array())) && $response;
                    }
                    break;

                case 'export_options':

                    require_once WPS_ADDON_PATH . 'Exporter.class.php';

                    $exporter = new Exporter();

                    $exporter->set_raw(wps('wpopt')->settings->export());
                    $exporter->format('text');
                    $exporter->download('wpopt-export.conf');

                    unset($exporter);

                    break;

                case 'import_options':
                    $response = false;
                    $uploaded_file = $_FILES['conf_file'] ?? null;

                    if (is_array($uploaded_file) && (int)($uploaded_file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                        $tmp_name = (string)($uploaded_file['tmp_name'] ?? '');

                        if ('' !== $tmp_name && is_uploaded_file($tmp_name)) {
                            $response = wps('wpopt')->moduleHandler->reset_modules(null, false);
                            $response = wps('wpopt')->settings->import((string)file_get_contents($tmp_name)) && $response;
                        }
                    }

                    $response &= wps('wpopt')->moduleHandler->upgrade();
                    if ($response) {
                        $response = $this->apply_configuration_lifecycle(wps('wpopt')->settings->get('', array())) && $response;
                    }
                    break;

                case 'restore_configuration_backup':
                    $backup_settings = $this->get_backup_settings($backup_id);

                    if (is_array($backup_settings)) {
                        $response = wps('wpopt')->moduleHandler->reset_modules(null, false);
                        $response = wps('wpopt')->settings->reset($backup_settings) && $response;
                        $response = $response && $this->apply_configuration_lifecycle($backup_settings);
                        $this->redirect_after_action($response);
                    }

                    break;

                case 'delete_configuration_backup':
                    $response = $this->delete_configuration_backup($backup_id);
                    break;
            }

            if ($response) {
                $this->add_notices('success', __('Action was correctly executed', 'wp-optimizer'));
            }
            else {
                $this->add_notices('warning', __('Action execution failed', 'wp-optimizer'));
            }
        });
    }

    /**
     * Redirect after action.
     *
     * @param bool $response Response.
     * @return void
     */
    private function redirect_after_action(bool $response): void
    {
        wp_safe_redirect(
            add_query_arg(
                array(
                    'wps-status' => $response ? 'success' : 'warning',
                    'wps-notice' => $response ? __('Action was correctly executed', 'wp-optimizer') : __('Action execution failed', 'wp-optimizer'),
                ),
                wps_admin_route_url('wpopt', 'setting-settings')
            )
        );
        exit;
    }

    /**
     * Handle the handler AJAX request.
     *
     * @param array $args Args.
     * @return void
     */
    public function ajax_handler($args = array()): void
    {
        if (($args['action'] ?? '') === 'reset_module') {
            $this->handle_module_reset_ajax($args, array('tracking'), array(
                'invalid' => __('Invalid module reset request.', 'wp-optimizer'),
                'failed'  => __('Factory reset failed for %s.', 'wp-optimizer'),
                'success' => __('%s has been reset to factory settings.', 'wp-optimizer'),
            ));
            return;
        }

        if (($args['action'] ?? '') !== 'autosave_settings') {
            parent::ajax_handler($args);
            return;
        }

        $this->handle_settings_autosave_ajax((string)($args['form_data'] ?? ''), array(
            'invalid_payload' => __('Cannot detect which module must be saved.', 'wp-optimizer'),
            'invalid_module'  => __('Invalid module settings payload.', 'wp-optimizer'),
            'save_failed'     => __('Autosave failed while updating settings.', 'wp-optimizer'),
            'saved'           => __('Settings autosaved.', 'wp-optimizer'),
        ), array(
            'settings' => __('Settings', 'wp-optimizer'),
            'tools'    => __('Optimization', 'wp-optimizer'),
        ));
    }

    /**
     * Backup before wpopt option update.
     *
     * @param mixed $value Value.
     * @param mixed $old_value Old value.
     * @param mixed $option Option.
     * @return mixed
     */
    public function backup_before_wpopt_option_update($value, $old_value, $option)
    {
        if (defined('WPOPT_RECOVERY_RUNNING') && WPOPT_RECOVERY_RUNNING) {
            return $value;
        }

        if ('wpopt' !== $option || maybe_serialize($value) === maybe_serialize($old_value)) {
            return $value;
        }

        if (!$this->create_configuration_backup(is_array($old_value) ? $old_value : array())) {
            return $old_value;
        }

        return $value;
    }

    /**
     * Apply configuration lifecycle.
     *
     * @param array $settings Settings.
     * @return bool
     */
    private function apply_configuration_lifecycle(array $settings): bool
    {
        $response = wps('wpopt')->moduleHandler->activate_modules_for_settings($settings);

        do_action('wpopt_configuration_restored', $settings, $response);

        return $response;
    }

    /**
     * Create configuration backup.
     *
     * @param array|null $settings Settings.
     * @return bool
     */
    private function create_configuration_backup(?array $settings = null): bool
    {
        $settings = is_array($settings) ? $settings : wps('wpopt')->settings->get('', []);
        $backups = $this->get_configuration_backups();
        $now = time();

        if ($this->has_recent_configuration_backup($backups, $now)) {
            return true;
        }

        array_unshift($backups, array(
            'id'         => wps_time('YmdHis', 0, $now) . '-' . strtolower(wp_generate_password(8, false, false)),
            'created_at' => $now,
            'settings'   => base64_encode(serialize($settings)),
        ));

        $backups = $this->limit_configuration_backups($backups);

        return $this->update_configuration_backups($backups);
    }

    /**
     * Check whether it has recent configuration backup.
     *
     * @param array $backups Backups.
     * @param int   $now Now.
     * @return bool
     */
    private function has_recent_configuration_backup(array $backups, int $now): bool
    {
        return !empty($backups) && (int)$backups[0]['created_at'] >= ($now - self::BACKUP_MIN_INTERVAL_SECONDS);
    }

    /**
     * Get configuration backups.
     *
     * @return array
     */
    private function get_configuration_backups(): array
    {
        $backups = wps('wpopt')->options->get(self::BACKUP_OPTION, self::BACKUP_ITEM, self::BACKUP_CONTEXT, array(), false);

        if (!is_array($backups)) {
            return array();
        }

        $backups = array_values(array_filter($backups, function ($backup) {
            return is_array($backup)
                && !empty($backup['id'])
                && !empty($backup['created_at'])
                && !empty($backup['settings']);
        }));

        usort($backups, function ($a, $b) {
            return (int)$b['created_at'] <=> (int)$a['created_at'];
        });

        $limited_backups = $this->limit_configuration_backups($backups);

        if (count($limited_backups) !== count($backups)) {
            $this->update_configuration_backups($limited_backups);
        }

        return $limited_backups;
    }

    /**
     * Limit configuration backups.
     *
     * @param array $backups Backups.
     * @return array
     */
    private function limit_configuration_backups(array $backups): array
    {
        return array_slice(array_values($backups), 0, self::BACKUP_MAX_ENTRIES);
    }

    /**
     * Get backup settings.
     *
     * @param string $backup_id Backup id.
     * @return array|null
     */
    private function get_backup_settings(string $backup_id): ?array
    {
        if ('' === $backup_id) {
            return null;
        }

        foreach ($this->get_configuration_backups() as $backup) {
            if ((string)$backup['id'] !== $backup_id) {
                continue;
            }

            $decoded_settings = base64_decode((string)$backup['settings'], true);

            if (!is_string($decoded_settings) || '' === $decoded_settings) {
                return null;
            }

            $settings = @unserialize($decoded_settings, array('allowed_classes' => false));

            return is_array($settings) ? $settings : null;
        }

        return null;
    }

    /**
     * Delete configuration backup.
     *
     * @param string $backup_id Backup id.
     * @return bool
     */
    private function delete_configuration_backup(string $backup_id): bool
    {
        if ('' === $backup_id) {
            return false;
        }

        $deleted = false;
        $backups = array_values(array_filter($this->get_configuration_backups(), function ($backup) use ($backup_id, &$deleted) {
            if ((string)$backup['id'] === $backup_id) {
                $deleted = true;
                return false;
            }

            return true;
        }));

        return $deleted && $this->update_configuration_backups($backups);
    }

    /**
     * Update configuration backups.
     *
     * @param array $backups Backups.
     * @return bool
     */
    private function update_configuration_backups(array $backups): bool
    {
        $backups = array_values($backups);

        if (empty($backups)) {
            wps('wpopt')->options->remove(self::BACKUP_OPTION, self::BACKUP_ITEM, self::BACKUP_CONTEXT);

            return true;
        }

        $existing = wps('wpopt')->options->get(self::BACKUP_OPTION, self::BACKUP_ITEM, self::BACKUP_CONTEXT, null, false);

        if (maybe_serialize($existing) === maybe_serialize($backups)) {
            return true;
        }

        return wps('wpopt')->options->update(self::BACKUP_OPTION, self::BACKUP_ITEM, $backups, self::BACKUP_CONTEXT);
    }

    /**
     * Print footer.
     *
     * @return string
     */
    protected function print_footer(): string
    {
        ob_start();
        ?>
        <form method="POST" autocapitalize="off" autocomplete="off" enctype="multipart/form-data">

            <?php RequestActions::nonce_field($this->action_hook); ?>

            <block class="wps-gridRow wps-settings-setup wps-settings-transfer wpopt-settings-transfer">
                <row class="wps-custom-action wps-settings-actions">
                    <button type="submit"
                            name="<?php echo esc_attr($this->action_hook); ?>"
                            value="reset_options"
                            class="wps wps-button wpopt-btn is-danger"
                            data-wps-confirm="<?php echo esc_attr__('Are you sure you want to reset plugin options? Current plugin options will be overwritten.', 'wp-optimizer'); ?>">
                        <span class="dashicons dashicons-trash"></span>
                        <span><?php esc_html_e('Reset Plugin options', 'wp-optimizer'); ?></span>
                    </button>
                    <button type="submit"
                            name="<?php echo esc_attr($this->action_hook); ?>"
                            value="restore_options"
                            class="wps wps-button wpopt-btn is-neutral">
                        <span class="dashicons dashicons-update-alt"></span>
                        <span><?php esc_html_e('Restore Plugin options', 'wp-optimizer'); ?></span>
                    </button>
                    <button type="submit"
                            name="<?php echo esc_attr($this->action_hook); ?>"
                            value="export_options"
                            class="wps wps-button wpopt-btn is-info">
                        <span class="dashicons dashicons-upload"></span>
                        <span><?php esc_html_e('Export Plugin options', 'wp-optimizer'); ?></span>
                    </button>
                </row>
                <row class="wps-custom-action wps-settings-import">
                    <label class="wps-import-dropzone" for="wpopt-conf-file">
                        <span class="wps-import-dropzone-icon">
                            <?php echo Graphic::icon('external'); ?>
                        </span>
                        <span class="wps-import-dropzone-copy">
                            <strong><?php esc_html_e('Drop configuration file here', 'wp-optimizer'); ?></strong>
                            <small><?php esc_html_e('or choose the exported .conf file from your computer.', 'wp-optimizer'); ?></small>
                        </span>
                        <input id="wpopt-conf-file" class="wps-import-file" type="file" name="conf_file" accept=".conf,text/plain">
                    </label>
                    <span class="wps-import-divider wpopt-import-divider"><span><?php esc_html_e('or', 'wp-optimizer'); ?></span></span>
                    <div class="wps-import-action wpopt-import-action">
                        <button type="submit"
                                name="<?php echo esc_attr($this->action_hook); ?>"
                                value="import_options"
                                class="wps wps-button wpopt-btn is-info"
                                data-wps-confirm="<?php echo esc_attr__('Are you sure you want to import plugin options? Current plugin options may be overwritten.', 'wp-optimizer'); ?>">
                            <span class="dashicons dashicons-upload"></span>
                            <span><?php esc_html_e('Import Plugin options', 'wp-optimizer'); ?></span>
                        </button>
                        <p><?php esc_html_e('Import settings from a .conf file to apply saved configuration.', 'wp-optimizer'); ?></p>
                    </div>
                </row>
            </block>

            <?php echo $this->render_configuration_backups(); ?>
        </form>
        <?php
        return ob_get_clean();
    }

    /**
     * Render configuration backups.
     *
     * @return string
     */
    private function render_configuration_backups(): string
    {
        $backups = $this->get_configuration_backups();

        ob_start();
        ?>
        <block class="wps-gridRow wpopt-configuration-backups">
            <header class="wpopt-configuration-backups-header">
                <div>
                    <h2><?php esc_html_e('Configuration backups', 'wp-optimizer'); ?></h2>
                    <p><?php esc_html_e('A backup is created before configuration changes. If the newest backup is less than 15 minutes old, no new backup is created. WP Optimizer keeps the newest 50 backups and removes older entries automatically.', 'wp-optimizer'); ?></p>
                </div>
            </header>

            <?php if (empty($backups)) : ?>
                <div class="wpopt-configuration-backups-empty">
                    <?php esc_html_e('No configuration backups available yet.', 'wp-optimizer'); ?>
                </div>
            <?php else : ?>
                <div class="wpopt-configuration-backups-table-wrap">
                    <?php echo $this->render_configuration_backups_table($backups); ?>
                </div>
            <?php endif; ?>
        </block>
        <?php

        return ob_get_clean();
    }

    /**
     * Render configuration backups table.
     *
     * @param array $backups Backups.
     * @return string
     */
    private function render_configuration_backups_table(array $backups): string
    {
        $rows = array();

        foreach ($backups as $backup) {
            $created_at = (int)$backup['created_at'];

            ob_start();
            ?>
            <div class="wpopt-configuration-backups-actions">
                <button type="submit"
                        name="<?php echo esc_attr($this->action_hook); ?>"
                        value="<?php echo esc_attr('restore_configuration_backup:' . (string)$backup['id']); ?>"
                        class="wps wps-button wpopt-btn is-neutral"
                        data-wps-confirm="<?php echo esc_attr__('Restore this configuration backup? Current plugin options will be overwritten.', 'wp-optimizer'); ?>">
                    <span class="dashicons dashicons-update-alt"></span>
                    <span><?php esc_html_e('Restore', 'wp-optimizer'); ?></span>
                </button>
                <button type="submit"
                        name="<?php echo esc_attr($this->action_hook); ?>"
                        value="<?php echo esc_attr('delete_configuration_backup:' . (string)$backup['id']); ?>"
                        class="wps wps-button wpopt-btn is-danger"
                        data-wps-confirm="<?php echo esc_attr__('Delete this configuration backup?', 'wp-optimizer'); ?>">
                    <span class="dashicons dashicons-trash"></span>
                    <span><?php esc_html_e('Delete', 'wp-optimizer'); ?></span>
                </button>
            </div>
            <?php

            $rows[] = array(
                'date' => '<strong>' . esc_html(wps_time(get_option('date_format') . ' ' . get_option('time_format'), 0, $created_at, true)) . '</strong><code>' . esc_html((string)$backup['id']) . '</code>',
                'age' => esc_html(sprintf(__('%s ago', 'wp-optimizer'), human_time_diff($created_at, time()))),
                'actions' => ob_get_clean(),
            );
        }

        return List_Table::generateHTML_table(array(
            'class' => 'wps wpopt-configuration-backups-table',
            'columns' => array(
                'date' => __('Date', 'wp-optimizer'),
                'age' => __('Age', 'wp-optimizer'),
                'actions' => __('Actions', 'wp-optimizer'),
            ),
            'rows' => $rows,
            'empty' => __('No configuration backups available yet.', 'wp-optimizer'),
        ));
    }
}


