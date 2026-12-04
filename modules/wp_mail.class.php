<?php
/**
 * Wp mail.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2024.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

namespace WPOptimizer\modules;

use PHPMailer\PHPMailer\PHPMailer;
use WPOptimizer\modules\supporters\WPMails;
use WPS\core\addon\Exporter;
use WPS\core\CronActions;
use WPS\core\Query;
use WPS\core\RequestActions;
use WPS\core\StringHelper;
use WPS\core\UtilEnv;
use WPS\modules\Module;

/**
 * Mod wp mail class.
 */
class Mod_WP_Mail extends Module
{
    /**
     * Name.
     *
     * @var string|null
     */
    public static ?string $name = 'WP Mail';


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
        return wpopt_remove_cron_hooks(array('WPOPT-WP-Mails'));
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
        $this->schedule_auto_clear(!empty($settings) ? $settings : $this->option());

        return true;
    }

    /**
     * Actions.
     *
     * @return void
     */
    public function actions(): void
    {
        $this->schedule_auto_clear($this->option());

        if (!is_admin() || !current_user_can('manage_options')) {
            return;
        }

        RequestActions::request($this->action_hook, function ($action) {

            require_once WPS_ADDON_PATH . 'Exporter.class.php';

            switch ($action) {

                case 'export':

                    require_once WPOPT_SUPPORTERS . 'wp-mails/WPMails_Table.class.php';

                    $format = $_REQUEST['export-format'] ?? 'csv';
                    $format = is_string($format) ? sanitize_key(wp_unslash($format)) : 'csv';

                    $table = new WPMails(['action_hook' => $this->action_hook, 'settings' => $this->option()]);

                    $exporter = new Exporter();

                    $exporter->format($format)->set_data($table->get_items())->prepare()->download('wp-mails');
                    break;

                case 'reset':

                    Query::getInstance()->tables(WPOPT_TABLE_LOG_MAILS)->action('TRUNCATE')->query();

                    wp_safe_redirect(add_query_arg('message', 'wpopt-wpmails-data-erased', wps_module_panel_url('wp_mail', '', 'wpopt')));
                    exit;
                    break;
            }
        });
    }

    /**
     * Schedule auto clear.
     *
     * @param array $settings Settings.
     * @return void
     */
    private function schedule_auto_clear(array $settings): void
    {
        if (empty($settings['auto_clear'])) {
            wpopt_remove_cron_hooks(array('WPOPT-WP-Mails'));
            return;
        }

        CronActions::schedule("WPOPT-WP-Mails", DAY_IN_SECONDS, function () {
             Query::getInstance()->delete(['sent_date' => wps_time('mysql', WEEK_IN_SECONDS), 'compare' => '<'], WPOPT_TABLE_LOG_MAILS)->query();
        }, '08:00');
    }

    /**
     * Mail logger.
     *
     * @param mixed $mail_info Mail info.
     * @return mixed
     */
    public function mail_logger($mail_info)
    {
        $original_mail_info = $mail_info;

        $mail_to = is_array($mail_info['to']) ? $mail_info['to'] : explode(',', $mail_info['to']);
        $mail_to = array_map('sanitize_email', $mail_to);

        $attachedFiles = [];
        if (!empty($mail_info['attachments'])) {
            $files = $mail_info['attachments'];

            foreach ($files as $value) {
                $attachedFiles[] = substr($value, strpos($value, '/uploads/') + strlen('/uploads/') - 1, strlen($value));
            }
        }

        $allowed_html = wp_kses_allowed_html('post');
        $allowed_html['style'] = [];

        $this->insert_mail_log([
            'to_email'         => implode(', ', $mail_to),
            'subject'          => StringHelper::sanitize_text($mail_info['subject']),
            'message'          => wp_kses($mail_info['message'], $allowed_html),
            'headers'          => implode(',', (array)$mail_info['headers']),
            'attachments_file' => implode(',', $attachedFiles),
        ], time());

        return $original_mail_info;
    }

    /**
     * Insert mail log.
     *
     * @param array $mail_log Mail log.
     * @param int   $sent_at Sent at.
     * @return bool
     */
    private function insert_mail_log(array $mail_log, int $sent_at): bool
    {
        global $wpdb;

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $inserted = $wpdb->query(
                $wpdb->prepare(
                    'INSERT IGNORE INTO `' . WPOPT_TABLE_LOG_MAILS . '`
                    (`to_email`, `subject`, `message`, `headers`, `sent_date`, `sent_date_gmt`, `attachments_file`)
                    VALUES (%s, %s, %s, %s, %s, %s, %s)',
                    $mail_log['to_email'],
                    $mail_log['subject'],
                    $mail_log['message'],
                    $mail_log['headers'],
                    wps_time('mysql', $attempt, $sent_at),
                    wps_utc_time('mysql', $sent_at + $attempt),
                    $mail_log['attachments_file']
                )
            );

            if ($inserted) {
                return true;
            }
        }

        return false;
    }

    /**
     * Set up phpmailer.
     *
     * @param PHPMailer $phpmailer Phpmailer.
     * @return void
     */
    public function set_up_phpmailer(PHPMailer $phpmailer): void
    {
        $phpmailer->Host = $this->option('server.host', '');
        $phpmailer->Port = $this->option('server.port', 465);

        if ($this->option('smtp.active', false)) {

            $phpmailer->isSMTP();

            if (!empty($this->option('smtp.username', '')) or !empty($this->option('smtp.password', ''))) {
                $phpmailer->SMTPAuth = true;

                // Check if user has disabled SMTPAutoTLS.
                $phpmailer->SMTPAutoTLS = $this->option('smtp.autotls', false);
                // Set the SMTPSecure value, if set to none, leave this blank. Possible values: 'ssl', 'tls', ''.
                $phpmailer->SMTPSecure = $this->option('smtp.encryption', 'ssl');

                $phpmailer->Username = $this->option('smtp.username', '');
                $phpmailer->Password = $this->option('smtp.password', '');
            }
        }

        // Insecure SSL option.
        if ($this->option('ssl.self-signed', false)) {
            $phpmailer->SMTPOptions = [
                'ssl' => [
                    'verify_peer'       => false,
                    'verify_peer_name'  => false,
                    'allow_self_signed' => true,
                ],
            ];
        }

        $phpmailer->Timeout = $this->option('server.timeout', 10);
    }

    /**
     * Initialize the component.
     *
     * @return void
     */
    protected function init(): void
    {
        if ($this->option('active', false)) {
            add_filter('phpmailer_init', [$this, 'set_up_phpmailer']);
        }

        if ($this->option('log-mail', false)) {
            add_filter('wp_mail', [$this, 'mail_logger']);
        }


        if (filter_input(INPUT_GET, 'message') == 'wpopt-wpmails-data-erased') {
            add_action('admin_notices', function () {
                $this->add_notices('success', __('All mails have been successfully deleted.', 'wp-optimizer'));
            }, 0);
        }
    }

    /**
     * Enqueue scripts.
     *
     * @return void
     */
    public function enqueue_scripts(): void
    {
        parent::enqueue_scripts();

        $script_asset = UtilEnv::resolve_asset(WPOPT_ABSPATH, 'modules/supporters/wp-mails/wp-mails.js', wps_core()->online);

        wp_enqueue_script(
            'wpopt-mail-log-page',
            $script_asset['url'],
            array('vendor-wps-js'),
            $script_asset['version'] ?: WPOPT_VERSION,
            true
        );
    }

    /**
     * Render sub modules.
     *
     * @param bool $standalone Standalone.
     * @return void
     */
    public function render_sub_modules(bool $standalone = true): void
    {
        require_once WPOPT_SUPPORTERS . 'wp-mails/WPMails_Table.class.php';

        $table = new WPMails(['action_hook' => $this->action_hook, 'settings' => $this->option()]);
        $mail_series = $this->get_mail_daily_series(30);

        $table->prepare_items();
        ?>
        <section class="wps-wrap">
            <block class="wps">
                <?php echo $this->render_mail_daily_chart($mail_series); ?>
                <section class='wps'>
                    <form method="GET" action="<?php echo esc_url(admin_url('admin.php')); ?>" class="wps-list-table-form wpopt-mail-log-form" autocapitalize="off" autocomplete="off">
                        <input type="hidden" name="page" value="<?php echo esc_attr(wps_admin_menu_slug('wpopt')); ?>"/>
                        <input type="hidden" name="wps-page" value="module-wp_mail"/>
                        <?php $table->display(); ?>
                        <?php RequestActions::nonce_field($this->action_hook); ?>
                    </form>
                </section>
            </block>
            <div class="wps wpopt-log-actions-panel" style="display:block;width:100%;box-sizing:border-box;margin-top:18px;padding:16px 18px;border:1px solid #dbe7f4;border-radius:10px;background:#ffffff;">
                <div class="wps-inline wpopt-log-actions-row" style="display:flex;flex-wrap:wrap;align-items:center;gap:10px 12px;margin:0;">
                    <strong>Actions:</strong>
                    <a href="<?php RequestActions::get_url($this->action_hook, 'reset', false, true); ?>"
                       class="wps wps-button wpopt-btn is-danger">
                        <?php _e('Reset Log', 'wp-optimizer') ?>
                    </a>
                </div>
            </div>
        </section>
        <?php
    }

    /**
     * Get mail daily series.
     *
     * @param int $days Days.
     * @return array
     */
    private function get_mail_daily_series(int $days = 30): array
    {
        global $wpdb;

        $boundaries = wpopt_chart_day_boundaries($days, time());
        $last_day = array_key_last($boundaries);
        $end = array_pop($boundaries);
        $start = reset($boundaries);
        [$bucket_sql, $arguments] = wpopt_chart_day_case($boundaries, true);
        $legacy = "(sent_date_gmt IS NULL OR sent_date_gmt < '1000-01-01 00:00:00')";

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT CASE WHEN $legacy THEN DATE(sent_date) ELSE $bucket_sql END AS bucket, COUNT(*) AS total
                 FROM " . WPOPT_TABLE_LOG_MAILS . "
                 WHERE (sent_date_gmt >= %s AND sent_date_gmt < %s)
                    OR ($legacy AND sent_date >= %s AND sent_date < %s)
                 GROUP BY bucket
                 ORDER BY bucket ASC",
                array_merge($arguments, [
                    wps_utc_time('mysql', $start),
                    wps_utc_time('mysql', $end),
                    array_key_first($boundaries) . ' 00:00:00',
                    $last_day . ' 00:00:00',
                ])
            ),
            ARRAY_A
        );

        $indexed = array();
        foreach ((array)$rows as $row) {
            $indexed[$row['bucket']] = (int)$row['total'];
        }

        $series = array();
        foreach ($boundaries as $bucket => $timestamp) {
            $series[] = array(
                'bucket' => $bucket,
                'label'  => wps_time('d M', 0, $timestamp, true),
                'total'  => $indexed[$bucket] ?? 0,
            );
        }

        return $series;
    }

    /**
     * Render mail daily chart.
     *
     * @param array $series Series.
     * @return string
     */
    private function render_mail_daily_chart(array $series): string
    {
        if (empty($series)) {
            return '<div class="wpopt-perf-empty">' . esc_html__('No mail activity available yet.', 'wp-optimizer') . '</div>';
        }

        $max_value = 1;
        $total_sent = 0;
        foreach ($series as $point) {
            $max_value = max($max_value, (int)$point['total']);
            $total_sent += (int)$point['total'];
        }

        $width = 1600;
        $height = 260;
        $padding_top = 24;
        $padding_right = 20;
        $padding_bottom = 42;
        $padding_left = 42;
        $plot_width = $width - $padding_left - $padding_right;
        $plot_height = $height - $padding_top - $padding_bottom;
        $point_count = max(1, count($series) - 1);
        $points = array();

        foreach ($series as $index => $point) {
            $x = $padding_left + (($plot_width / $point_count) * $index);
            $y = $padding_top + $plot_height - (($plot_height * ((int)$point['total'] / $max_value)));
            $points[] = round($x, 2) . ',' . round($y, 2);
        }

        ob_start();
        ?>
        <style>
            .wpopt-mails-chart-wrap { width:90.909%; margin:4px auto 26px; zoom:1.1; }
            .wpopt-mails-chart-summary {
                display:inline-flex;
                align-items:center;
                gap:14px;
                margin:0 0 14px;
                padding:14px 18px;
                border:1px solid rgba(15, 23, 42, 0.08);
                border-radius:16px;
                background:linear-gradient(135deg, #ecfeff 0%, #f8fafc 100%);
                color:#0f172a;
            }
            .wpopt-mails-chart-total {
                display:flex;
                flex-direction:column;
                min-width:92px;
            }
            .wpopt-mails-chart-total strong {
                font-size:28px;
                line-height:1;
                color:#0f766e;
            }
            .wpopt-mails-chart-total span {
                margin-top:4px;
                font-size:11px;
                letter-spacing:.08em;
                text-transform:uppercase;
                color:#0f766e;
            }
            .wpopt-mails-chart-copy {
                max-width:420px;
                font-size:13px;
                color:#334155;
            }
            .wpopt-mails-chart-copy b { color:#0f172a; }
            .wpopt-mails-chart-wrap svg { display:block; width:min(100%, 1540px); max-width:100%; margin:0 auto; }
        </style>
        <div class="wpopt-mails-chart-wrap">
            <div class="wpopt-mails-chart-summary">
                <div class="wpopt-mails-chart-total">
                    <strong><?php echo number_format_i18n($total_sent); ?></strong>
                    <span><?php _e('Total sent', 'wp-optimizer'); ?></span>
                </div>
                <div class="wpopt-mails-chart-copy">
                    <b><?php _e('Daily email volume', 'wp-optimizer'); ?></b><br>
                    <?php echo esc_html(sprintf(_n('Mail trend for the last %s day.', 'Mail trend for the last %s days.', count($series), 'wp-optimizer'), number_format_i18n(count($series)))); ?>
                </div>
            </div>
            <svg viewBox="0 0 <?php echo $width; ?> <?php echo $height; ?>" width="100%" height="260" role="img" aria-label="<?php esc_attr_e('Mails sent per day', 'wp-optimizer'); ?>">
                <line x1="<?php echo $padding_left; ?>" y1="<?php echo $padding_top; ?>" x2="<?php echo $padding_left; ?>" y2="<?php echo $padding_top + $plot_height; ?>" stroke="#cbd5e1" stroke-width="1"/>
                <line x1="<?php echo $padding_left; ?>" y1="<?php echo $padding_top + $plot_height; ?>" x2="<?php echo $padding_left + $plot_width; ?>" y2="<?php echo $padding_top + $plot_height; ?>" stroke="#cbd5e1" stroke-width="1"/>
                <text x="10" y="<?php echo $padding_top + 8; ?>" fill="#64748b" font-size="11"><?php echo number_format_i18n($max_value); ?></text>
                <text x="14" y="<?php echo $padding_top + $plot_height; ?>" fill="#64748b" font-size="11">0</text>
                <polyline fill="none" stroke="#0f766e" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" points="<?php echo esc_attr(implode(' ', $points)); ?>"></polyline>
                <?php foreach ($series as $index => $point): ?>
                    <?php
                    $x = $padding_left + (($plot_width / $point_count) * $index);
                    $y = $padding_top + $plot_height - (($plot_height * ((int)$point['total'] / $max_value)));
                    ?>
                    <circle cx="<?php echo round($x, 2); ?>" cy="<?php echo round($y, 2); ?>" r="3.5" fill="#0f766e"></circle>
                    <?php if (0 === $index % max(1, (int)floor(count($series) / 8)) || count($series) - 1 === $index): ?>
                        <text x="<?php echo round($x, 2); ?>" y="<?php echo $padding_top + $plot_height + 18; ?>" text-anchor="middle" fill="#64748b" font-size="10"><?php echo esc_html($point['label']); ?></text>
                    <?php endif; ?>
                <?php endforeach; ?>
            </svg>
        </div>
        <?php
        return ob_get_clean();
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

            $this->group_setting_fields(
                $this->setting_field(__('Server Conf', 'wp-optimizer'), false, "separator"),
                $this->setting_field(__('Configuration Override', 'wp-optimizer'), "active", "checkbox"),
                $this->setting_field(__('Host', 'wp-optimizer'), "server.host", "text"),
                $this->setting_field(__('Port', 'wp-optimizer'), "server.port", "numeric", ['default_value' => 465]),
                $this->setting_field(__('Timeout', 'wp-optimizer'), "server.timeout", "numeric", ['default_value' => 10]),
                $this->setting_field(__('SMTP', 'wp-optimizer'), false, "separator"),
                $this->setting_field(__('Enable', 'wp-optimizer'), "smtp.active", "checkbox"),
                $this->setting_field(__('Username', 'wp-optimizer'), "smtp.username", "text", ['parent' => 'smtp.active']),
                $this->setting_field(__('Password', 'wp-optimizer'), "smtp.password", "text", ['parent' => 'smtp.active']),
                $this->setting_field(__('Encryption', 'wp-optimizer'), "smtp.encryption", "dropdown", ['parent' => 'smtp.active', 'list' => ['ssl', 'tls', ''], 'default_value' => 'ssl']),
                $this->setting_field(__('AutoTLS', 'wp-optimizer'), "smtp.autotls", "text", ['parent' => 'smtp.active', 'default_value' => false]),
                $this->setting_field(__('SSL', 'wp-optimizer'), false, "separator"),
                $this->setting_field(__('Allow self signed ssl certificate', 'wp-optimizer'), "ssl.self-signed", "checkbox", ['default_value' => false, 'risk' => 'danger']),
            ),

            $this->group_setting_fields(
                $this->setting_field(__('General', 'wp-optimizer'), false, "separator"),
                $this->setting_field(__('Mails logging', 'wp-optimizer'), "log-mail", "checkbox", ['default_value' => true]),
                $this->setting_field(__('Delete mails older then a week', 'wp-optimizer'), "auto_clear", "checkbox"),
            )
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
            'active' => __('If enabled allow to inject the below connection specification into phpmailer of WordPress', 'wp-optimizer'),
        ];
    }
}


