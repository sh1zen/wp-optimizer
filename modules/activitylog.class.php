<?php
/**
 * Activitylog.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2024.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

namespace WPOptimizer\modules;

use WPS\core\RequestActions;
use WPS\core\addon\Exporter;
use WPS\core\CronActions;
use WPS\core\Graphic;
use WPS\core\Query;
use WPS\core\Rewriter;
use WPS\modules\Module;

use WPOptimizer\modules\supporters\ActivityLog;

/**
 *  Module for images optimization handling
 */
class Mod_ActivityLog extends Module
{
    /**
     * Name.
     *
     * @var string|null
     */
    public static ?string $name = 'Activity Log';


    /**
     * Context.
     *
     * @var string
     */
    protected string $context = 'wpopt';

    /**
     * Clear logs on shutdown.
     *
     * @var bool
     */
    private bool $clear_logs_on_shutdown = false;

    /**
     * Cleanup.
     *
     * @param array $settings Settings.
     * @param array $all_settings All settings.
     * @return bool
     */
    public function cleanup(array $settings = array(), array $all_settings = array()): bool
    {
        $cron_removed = wpopt_remove_cron_hooks(array('WPOPT-ActivityLog'));
        $logs_cleared = $this->clear_activity_logs();

        $this->clear_activity_logs_on_shutdown();

        return $cron_removed && $logs_cleared;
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
        $settings = !empty($settings) ? $settings : $this->option();
        $this->schedule_auto_clear($settings);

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

                    require_once WPOPT_SUPPORTERS . '/activity-log/ActivityLog_Table.class.php';

                    $format = $_REQUEST['export-format'] ?? 'csv';
                    $format = is_string($format) ? sanitize_key(wp_unslash($format)) : 'csv';

                    $table = new ActivityLog(['action_hook' => $this->action_hook, 'settings' => $this->option()]);

                    $exporter = new Exporter();

                    $exporter->format($format)->set_data($table->get_items())->prepare()->download('activity-log');
                    break;

                case 'reset':

                    $this->clear_activity_logs();

                    Rewriter::getInstance(admin_url('admin.php'))->add_query_args(array(
                        'page'    => 'wpopt-' . $this->slug,
                        'message' => 'wpopt-actlog-data-erased',
                    ))->redirect();
                    break;
            }
        });
    }

    /**
     * Clear activity logs.
     *
     * @return bool
     */
    private function clear_activity_logs(): bool
    {
        global $wpdb;

        $table = wpopt_db_table_name('activity_log');

        if ('' === $table || !preg_match('/^[A-Za-z0-9_]+$/', $table)) {
            return false;
        }

        $existing_table = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));

        if ($existing_table !== $table) {
            return true;
        }

        return false !== $wpdb->query('TRUNCATE TABLE ' . $table);
    }

    /**
     * Clear activity logs on shutdown.
     *
     * @return void
     */
    private function clear_activity_logs_on_shutdown(): void
    {
        if ($this->clear_logs_on_shutdown) {
            return;
        }

        $this->clear_logs_on_shutdown = true;

        add_action('shutdown', function (): void {
            $this->clear_activity_logs();
        }, PHP_INT_MAX);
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
            wpopt_remove_cron_hooks(array('WPOPT-ActivityLog'));
            return;
        }

        $lifetime = max(1, absint($settings['lifetime'] ?? $this->option('lifetime', 90)));

        CronActions::schedule("WPOPT-ActivityLog", DAY_IN_SECONDS, function () use ($lifetime) {
            Query::getInstance()->delete(['time' => time() - ($lifetime * DAY_IN_SECONDS), 'compare' => '<'], WPOPT_TABLE_ACTIVITY_LOG)->query();
        }, '08:00');
    }

    /**
     * Render sub modules.
     *
     * @param bool $standalone Standalone.
     * @return void
     */
    public function render_sub_modules(bool $standalone = true): void
    {
        $daily_series = $this->get_activity_daily_series(30);
        $summary = $this->get_activity_summary();

        require_once WPOPT_SUPPORTERS . '/activity-log/ActivityLog_Table.class.php';

        $table = new ActivityLog(['action_hook' => $this->action_hook, 'settings' => $this->option()]);

        $table->prepare_items();
        ?>
        <section class="wps-wrap wpopt-activity-log-page">
            <block class="wps">
                <?php echo $this->render_activity_charts($daily_series, $summary); ?>
                <section class='wps'>
                    <form method="GET" class="wps-list-table-form" autocapitalize="off" autocomplete="off">
                        <input type="hidden" name="page" value="<?php echo esc_attr($_REQUEST['page']); ?>"/>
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
     * Log plugin upgrade.
     *
     * @param \WP_Upgrader $upgrader Upgrader.
     * @param array        $extra Extra.
     * @return void
     */
    public function log_plugin_upgrade(\WP_Upgrader $upgrader, array $extra): void
    {
        if (!isset($extra['type']) or 'plugin' !== $extra['type'])
            return;

        if ('install' === $extra['action']) {

            $path = $upgrader->plugin_info();

            if (!$path) {
                return;
            }

            $data = get_plugin_data($upgrader->skin->result['local_destination'] . '/' . $path, true, false);

            $this->log('installed', 'plugin', [
                    'value' => "{$data['Name']} {$data['Version']}"
                ]
            );
        }

        if ('update' === $extra['action']) {
            if (isset($extra['bulk']) and $extra['bulk']) {
                $slugs = $extra['plugins'];
            }
            else {
                $plugin_slug = $upgrader->skin->plugin ?? $extra['plugin'];

                if (empty($plugin_slug)) {
                    return;
                }

                $slugs = array($plugin_slug);
            }

            foreach ($slugs as $slug) {
                $data = get_plugin_data(WP_PLUGIN_DIR . '/' . $slug, true, false);

                $this->log('upgraded', 'plugin', [
                        'value' => "{$data['Name']} {$data['Version']}"
                    ]
                );
            }
        }
    }

    /**
     * Log.
     *
     * @param mixed $action Action.
     * @param mixed $subject Subject.
     * @param array $fields Fields.
     * @return void
     */
    private function log($action, $subject, $fields = []): void
    {
        global $wpdb, $wp_query;

        $fields = array_merge(
            [
                'action'     => $action,
                'context'    => $subject,
                'value'      => '',
                'user_id'    => wps_core()->get_cuID(),
                'object_id'  => false,
                'ip'         => $this->option('log.ip') ? $this->get_ip() : '',
                'user_agent' => $this->option('log.user_agent') ? $_SERVER['HTTP_USER_AGENT'] : '',
                'request'    => $this->option('log.requests') ? maybe_serialize($_REQUEST) : '',
                'time'       => time()
            ],
            $fields
        );

        if (false === $fields['object_id']) {
            $fields['object_id'] = $wp_query->get_queried_object_id();
        }

        $fields['value'] = maybe_serialize($fields['value']);

        $wpdb->insert(WPOPT_TABLE_ACTIVITY_LOG, $fields);
    }

    /**
     * Get ip.
     *
     * @return string
     */
    private function get_ip(): string
    {
        $server_ip_keys = array(
            'HTTP_CF_CONNECTING_IP', // CloudFlare.
            'HTTP_TRUE_CLIENT_IP', // CloudFlare Enterprise header.
            'HTTP_CLIENT_IP',
            'HTTP_X_FORWARDED_FOR',
            'HTTP_X_FORWARDED',
            'HTTP_X_CLUSTER_CLIENT_IP',
            'HTTP_FORWARDED_FOR',
            'HTTP_FORWARDED',
            'REMOTE_ADDR',
        );

        foreach ($server_ip_keys as $key) {
            if (isset($_SERVER[$key]) and filter_var($_SERVER[$key], FILTER_VALIDATE_IP)) {
                return $_SERVER[$key];
            }
        }

        return '127.0.0.1';
    }

    /**
     * Log bad queries.
     *
     * @return void
     */
    public function log_bad_queries(): void
    {
        $raw_url = Rewriter::getInstance()->raw_url;
        $payloads = $this->get_suspicious_payloads();
        $rules = [];

        if ($this->option('bad_query.xss')) {
            $rules[] = [
                'action' => 'maybe-xss',
                'regex'  => '~(?:<\s*script\b|javascript:|on(?:error|load|click|mouseover)\s*=|alert\s*\(|prompt\s*\(|confirm\s*\(|document\.(?:cookie|location)|window\.location|<\s*iframe\b|<\s*svg\b)~i',
            ];
        }

        if ($this->option('bad_query.sql')) {
            $rules[] = [
                'action' => 'maybe-sql-injection',
                'regex'  => '~(?:\bunion\b\s+(?:all\s+)?\bselect\b|\bselect\b.+\bfrom\b|\binsert\b.+\binto\b|\bupdate\b.+\bset\b|\bdelete\b.+\bfrom\b|\bdrop\b\s+\btable\b|\binformation_schema\b|\bsleep\s*\(|\bbenchmark\s*\(|\bload_file\s*\(|(?:or|and)\s+1\s*=\s*1)~i',
            ];
        }

        if ($this->option('bad_query.traversal')) {
            $rules[] = [
                'action' => 'maybe-path-traversal',
                'regex'  => '~(?:\.\./|\.\.\\\\|/etc/passwd|/proc/self/environ|boot\.ini|win\.ini|web\.config|[a-z]:\\\\(?:windows|inetpub))~i',
            ];
        }

        if ($this->option('bad_query.command')) {
            $rules[] = [
                'action' => 'maybe-command-injection',
                'regex'  => '~(?:;|\|\||&&|`|\$\().{0,40}(?:curl|wget|bash|sh|cmd(?:\.exe)?|powershell|nc|netcat|python|perl)\b~i',
            ];
        }

        if ($this->option('bad_query.pages')) {
            $rules[] = [
                'action' => 'maybe info gathering',
                'regex'  => '~(?:wp-config(?:\.php(?:\.bak|\.old|\.save)?)?|\.env|composer\.(?:json|lock)|phpinfo(?:\.php)?|readme(?:\.html|\.txt)?|license\.txt|debug\.log|\.git(?:/|%2f)|\.svn(?:/|%2f)|backup|dump(?:\.sql)?|adminer(?:\.php)?)~i',
            ];
        }

        if ($this->option('bad_query.probes')) {
            $rules[] = [
                'action' => 'maybe-probe',
                'regex'  => '~(?:/boaform/admin|/vendor/phpunit|/cgi-bin/|/HNAP1|/\.well-known/|xmlrpc\.php|wlwmanifest\.xml|phpunit|thinkphp|laravel|\.aws/|/actuator|/server-status|/owa/)~i',
            ];
        }

        foreach ($rules as $rule) {
            $match = $this->match_suspicious_rule($payloads, $rule['regex']);

            if (empty($match)) {
                continue;
            }

            $this->log($rule['action'], 'bad_query', [
                'object_id' => 0,
                'value'     => [
                    'url'    => $raw_url,
                    'source' => $match['source'],
                    'match'  => $match['match'],
                ]
            ]);
        }

        foreach ($this->option('bad_query.regexes', []) as $regex) {

            $regex = trim($regex);

            if (!$regex) {
                continue;
            }

            $match = $this->match_suspicious_rule($payloads, $regex);

            if (!empty($match)) {
                $this->log("custom-regex", 'bad_query', [
                    'user_id'   => 0,
                    'object_id' => 0,
                    'value'     => [
                        'url'    => $raw_url,
                        'regex'  => $regex,
                        'source' => $match['source'],
                        'match'  => $match['match'],
                    ]
                ]);
            }
        }
    }

    /**
     * Get suspicious payloads.
     *
     * @return array
     */
    private function get_suspicious_payloads(): array
    {
        $payloads = [];

        $request_collections = [
            'url'          => Rewriter::getInstance()->raw_url ?? '',
            'query_string' => $_SERVER['QUERY_STRING'] ?? '',
            'request'      => $_REQUEST ?? [],
            'get'          => $_GET ?? [],
            'post'         => $_POST ?? [],
            'user_agent'   => $_SERVER['HTTP_USER_AGENT'] ?? '',
            'referer'      => $_SERVER['HTTP_REFERER'] ?? '',
            'uri'          => $_SERVER['REQUEST_URI'] ?? '',
        ];

        foreach ($request_collections as $source => $payload) {
            if (is_array($payload)) {
                $payload = wp_json_encode($payload);
            }

            $payload = $this->normalize_suspicious_payload($payload);

            if ('' === $payload) {
                continue;
            }

            $payloads[] = [
                'source' => $source,
                'value'  => $payload,
            ];
        }

        return $payloads;
    }

    /**
     * Normalize suspicious payload.
     *
     * @param mixed $value Value.
     * @return string
     */
    private function normalize_suspicious_payload($value): string
    {
        if (!is_scalar($value) || '' === $value) {
            return '';
        }

        $value = (string)$value;

        for ($i = 0; $i < 2; $i++) {
            $decoded = rawurldecode($value);

            if ($decoded === $value) {
                break;
            }

            $value = $decoded;
        }

        $value = html_entity_decode($value, ENT_QUOTES, 'UTF-8');
        $value = strtolower($value);
        $value = preg_replace('/\s+/', ' ', $value);

        return trim(substr($value, 0, 4000));
    }

    /**
     * Match suspicious rule.
     *
     * @param array  $payloads Payloads.
     * @param string $regex Regex.
     * @return array
     */
    private function match_suspicious_rule(array $payloads, string $regex): array
    {
        $pattern = $regex;

        if (@preg_match($pattern, '') === false) {
            $pattern = '~' . str_replace('~', '\~', $regex) . '~i';
        }

        if (@preg_match($pattern, '') === false) {
            return [];
        }

        foreach ($payloads as $payload) {
            if (!preg_match($pattern, $payload['value'], $matches)) {
                continue;
            }

            return [
                'source' => $payload['source'],
                'match'  => substr($matches[0] ?? $payload['value'], 0, 190),
            ];
        }

        return [];
    }

    /**
     * Initialize the component.
     *
     * @return void
     */
    protected function init(): void
    {
        $this->log_generator();

        if (filter_input(INPUT_GET, 'message') == 'wpopt-actlog-data-erased') {
            add_action('admin_notices', function () {
                $this->add_notices('success', __('All activities have been successfully deleted.', 'wp-optimizer'));
            }, 0);
        }
    }

    /**
     * Log generator.
     *
     * @return void
     */
    private function log_generator(): void
    {
        if ($this->option('users')) {

            add_action('wp_login_failed', function ($user_login) {
                $password = wp_unslash((string)($_POST['pwd'] ?? $_POST['password'] ?? ''));

                $this->log('failed-login', 'user', [
                    'value' => array_merge(
                        [
                            'username' => sanitize_text_field((string)$user_login),
                        ],
                        wpopt_encrypt_activity_log_password($password)
                    )
                ]);
            }, 10, 1);

            add_action('wp_login', function ($user_login, \WP_User $user) {

                $this->log('logged-in', 'user', [
                    'object_id' => $user->ID,
                    'value'     => $user_login
                ]);
            }, 10, 2);

            add_action('profile_update', function ($user_id) {

                $this->log('updated-profile', 'user', [
                    'object_id' => $user_id,
                    'value'     => wps_get_user($user_id)->display_name ?? ''
                ]);

            }, 10, 1);

            add_action('user_register', function ($user_id) {

                $this->log('registered', 'user', [
                    'object_id' => $user_id,
                    'value'     => wps_get_user($user_id)->display_name ?? ''
                ]);
            }, 10, 1);

            add_action('delete_user', function ($user_id, $reassign, \WP_User $user) {

                $this->log('delete', 'user', [
                        'object_id' => $user_id,
                        'value'     => $user->display_name
                    ]
                );

            }, 10, 3);
        }

        if ($this->option('attachments')) {

            add_action('add_attachment', function ($attachment_id) {
                $post = wps_get_post($attachment_id);
                $this->log('insert', 'attachment', [
                    'object_id' => $attachment_id,
                    'value'     => esc_html($post->post_name)
                ]);
            }, 10, 1);

            add_action('edit_attachment', function ($attachment_id) {
                $post = wps_get_post($attachment_id);
                $this->log('edit', 'attachment', [
                    'object_id' => $attachment_id,
                    'value'     => esc_html($post->post_name)
                ]);
            }, 10, 1);

            add_action('delete_attachment', function ($attachment_id) {
                $post = wps_get_post($attachment_id);
                $this->log('delete', 'attachment', [
                    'object_id' => $attachment_id,
                    'value'     => esc_html($post->post_name)
                ]);
            }, 10, 1);
        }

        if ($this->option('options')) {

            add_action('updated_option', function ($option, $old_value, $value) {
                $this->log('update', 'option', [
                    'object_id' => $option,
                    'value'     => [
                        'old' => $old_value,
                        'new' => $value
                    ]
                ]);
            }, 10, 3);
        }

        if ($this->option('plugins')) {

            add_action('activated_plugin', function ($plugin) {
                $this->log('update', 'option', [
                    'value' => $plugin
                ]);
            }, 10, 1);

            add_action('deactivated_plugin', function ($plugin) {
                $this->log('update', 'option', [
                    'value' => $plugin
                ]);
            }, 10, 1);

            add_action('upgrader_process_complete', [$this, 'log_plugin_upgrade'], 10, 2);
        }

        if ($this->option('posts')) {

            add_action('save_post', function ($post_ID, $post, $update) {
                $this->log($update ? 'update' : 'insert', 'post', [
                    'object_id' => $post_ID,
                    'value'     => $post->post_name
                ]);
            }, 10, 3);

            add_action('before_delete_post', function ($post_ID, \WP_Post $post) {
                $this->log('delete', 'post', [
                    'object_id' => $post_ID,
                    'value'     => $post->post_name
                ]);
            }, 10, 2);
        }

        if ($this->option('terms')) {

            add_action('created_term', function ($term_id, $tt_id, $taxonomy) {

                $term = wps_get_term($term_id);

                $this->log('insert', 'term', [
                    'object_id' => $term_id,
                    'value'     => [
                        'name'     => $term->name,
                        'taxonomy' => $taxonomy
                    ]
                ]);
            }, 10, 3);

            add_action('edited_term', function ($term_id, $tt_id, $taxonomy) {

                $term = wps_get_term($term_id);

                $this->log('update', 'term', [
                    'object_id' => $term_id,
                    'value'     => [
                        'name'     => $term->name,
                        'taxonomy' => $taxonomy
                    ]
                ]);
            }, 10, 3);

            add_action('delete_term', function ($term_id, $tt_id, $taxonomy, \WP_Term $deleted_term) {
                $this->log('delete', 'term', [
                    'object_id' => $term_id,
                    'value'     => [
                        'name'     => $deleted_term->name,
                        'taxonomy' => $taxonomy
                    ]
                ]);
            }, 10, 4);
        }

        if ($this->option('on_404')) {

            add_action('template_redirect', function () {
                if (is_404()) {
                    $this->log('404', '404', [
                        'object_id' => 0,
                        'value'     => Rewriter::getInstance()->raw_url
                    ]);
                }
            }, 10, 0);
        }

        if ($this->option('bad_query.active')) {
            add_action('init', [$this, 'log_bad_queries'], 10, 0);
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
        $auto_clear_active = (bool)$this->option('auto_clear', false);

        return $this->group_setting_fields(

            $this->group_setting_fields(
                $this->setting_field(__('Log IP addresses', 'wp-optimizer'), "log.ip", "checkbox", ['default_value' => false]),
                $this->setting_field(__('Log User Agent', 'wp-optimizer'), "log.user_agent", "checkbox", ['default_value' => false]),
                $this->setting_field(__('Log REQUEST arguments', 'wp-optimizer'), "log.requests", "checkbox", ['default_value' => false]),

            ),

            $this->group_setting_fields(
                $this->setting_field(__('Auto clear logs', 'wp-optimizer'), "auto_clear", "checkbox", ['default_value' => false]),
                $this->setting_field(
                    __('Keeps log for (days)', 'wp-optimizer'),
                    "lifetime",
                    "numeric",
                    $auto_clear_active
                        ? ['default_value' => 90]
                        : ['default_value' => 90, 'parent' => 'auto_clear']
                ),
            ),

            $this->group_setting_fields(
                $this->setting_field(__('User activity log (login, registration, deletion)', 'wp-optimizer'), "users", "checkbox", ['default_value' => true]),
                $this->setting_field(__('Posts activity log', 'wp-optimizer'), "posts", "checkbox", ['default_value' => false]),
                $this->setting_field(__('Terms activity log', 'wp-optimizer'), "terms", "checkbox", ['default_value' => false]),
                $this->setting_field(__('Attachments activity log', 'wp-optimizer'), "attachments", "checkbox", ['default_value' => false]),
            ),

            $this->group_setting_fields(

                $this->setting_field(__('Options update log', 'wp-optimizer'), "options", "checkbox", ['default_value' => false]),
                $this->setting_field(__('Plugin upgrades/installs log', 'wp-optimizer'), "plugins", "checkbox", ['default_value' => true]),
            ),

            $this->group_setting_fields(
                $this->setting_field(__('404 log', 'wp-optimizer'), "on_404", "checkbox", ['default_value' => false]),
                $this->setting_field(__('Bad query (maybe info gathering) activity log', 'wp-optimizer'), "bad_query.active", "checkbox", ['default_value' => false]),
                $this->setting_field(__('Try to match xss attempts', 'wp-optimizer'), "bad_query.xss", "checkbox", ['parent' => 'bad_query.active', 'default_value' => false]),
                $this->setting_field(__('Try to match sql injections attempts', 'wp-optimizer'), "bad_query.sql", "checkbox", ['parent' => 'bad_query.active', 'default_value' => false]),
                $this->setting_field(__('Try to match path traversal attempts', 'wp-optimizer'), "bad_query.traversal", "checkbox", ['parent' => 'bad_query.active', 'default_value' => false]),
                $this->setting_field(__('Try to match command injection attempts', 'wp-optimizer'), "bad_query.command", "checkbox", ['parent' => 'bad_query.active', 'default_value' => false]),
                $this->setting_field(__('Try to match access to inconsistent data', 'wp-optimizer'), "bad_query.pages", "checkbox", ['parent' => 'bad_query.active', 'default_value' => false]),
                $this->setting_field(__('Try to match probes and scanner requests', 'wp-optimizer'), "bad_query.probes", "checkbox", ['parent' => 'bad_query.active', 'default_value' => false]),
                $this->setting_field(__('Custom rules (one per line)', 'wp-optimizer'), "bad_query.regexes", "textarea_array", ['parent' => 'bad_query.active', 'value' => implode(PHP_EOL, $this->option('bad_query.regexes', []))]),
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
            'bad_query.command' => __('Track suspicious shell-style payloads and command execution attempts in request parameters.', 'wp-optimizer'),
            'bad_query.pages'   => __('Track requests that look like reconnaissance for sensitive files, backups or environment dumps.', 'wp-optimizer'),
            'bad_query.probes'  => __('Track automated probes against common exploit paths and scanner fingerprints.', 'wp-optimizer'),
            'bad_query.regexes' => __('Provide a list of custom regexes that you want to use to monitor bad url.', 'wp-optimizer'),
            'bad_query.sql'     => __('Track payloads that resemble SQL injection patterns in URLs, query strings and request bodies.', 'wp-optimizer'),
            'bad_query.traversal' => __('Track attempts to reach files outside the web root through traversal patterns and sensitive OS paths.', 'wp-optimizer'),
            'bad_query.xss'     => __('Track request payloads that resemble inline script injection or DOM-based XSS vectors.', 'wp-optimizer'),
        ];
    }

    /**
     * Get activity summary.
     *
     * @return array
     */
    private function get_activity_summary(): array
    {
        global $wpdb;

        $row = $wpdb->get_row(
            'SELECT COUNT(*) AS total_logs, COUNT(DISTINCT context) AS total_contexts, COUNT(DISTINCT action) AS total_actions FROM ' . WPOPT_TABLE_ACTIVITY_LOG,
            ARRAY_A
        );

        return [
            'total_logs'     => absint($row['total_logs'] ?? 0),
            'total_contexts' => absint($row['total_contexts'] ?? 0),
            'total_actions'  => absint($row['total_actions'] ?? 0),
        ];
    }

    /**
     * Get activity daily series.
     *
     * @param int $days Days.
     * @return array
     */
    private function get_activity_daily_series(int $days = 30): array
    {
        global $wpdb;

        $days = max(1, $days);
        $start_timestamp = strtotime('-' . ($days - 1) . ' days', current_time('timestamp'));

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT DATE(FROM_UNIXTIME(time)) AS bucket, context, COUNT(*) AS total
                 FROM ' . WPOPT_TABLE_ACTIVITY_LOG . '
                 WHERE time >= %d
                 GROUP BY DATE(FROM_UNIXTIME(time)), context
                 ORDER BY bucket ASC, total DESC',
                $start_timestamp
            ),
            ARRAY_A
        );

        $indexed = array();
        $context_totals = array();

        foreach ((array)$rows as $row) {
            $bucket = (string)$row['bucket'];
            $context = (string)$row['context'];
            $total = (int)$row['total'];

            if (!isset($indexed[$bucket])) {
                $indexed[$bucket] = array();
            }

            $indexed[$bucket][$context] = $total;
            $context_totals[$context] = ($context_totals[$context] ?? 0) + $total;
        }

        arsort($context_totals);
        $contexts = array_keys($context_totals);
        $palette = $this->get_activity_palette();
        $colors = array();

        foreach ($contexts as $index => $context) {
            $colors[$context] = $palette[$index % count($palette)];
        }

        $series = array();
        for ($i = 0; $i < $days; $i++) {
            $timestamp = strtotime('+' . $i . ' days', $start_timestamp);
            $bucket = wp_date('Y-m-d', $timestamp);
            $segments = array();
            $day_total = 0;

            foreach ($contexts as $context) {
                $value = (int)($indexed[$bucket][$context] ?? 0);
                $segments[$context] = $value;
                $day_total += $value;
            }

            $series[] = array(
                'bucket'   => $bucket,
                'label'    => wp_date('d M', $timestamp),
                'total'    => $day_total,
                'segments' => $segments,
            );
        }

        return array(
            'series'   => $series,
            'contexts' => $contexts,
            'colors'   => $colors,
        );
    }

    /**
     * Render activity charts.
     *
     * @param array $daily_series Daily series.
     * @param array $summary Summary.
     * @return string
     */
    private function render_activity_charts(array $daily_series, array $summary): string
    {
        ob_start();
        ?>
        <div class="wpopt-activity-shell">
            <div class="wpopt-activity-kpis">
                <div class="wpopt-activity-kpi">
                    <span class="wpopt-activity-kpi-icon"><?php echo Graphic::icon('list'); ?></span>
                    <div>
                        <span><?php _e('Total logs', 'wp-optimizer'); ?></span>
                        <strong><?php echo number_format_i18n($summary['total_logs']); ?></strong>
                    </div>
                </div>
                <div class="wpopt-activity-kpi">
                    <span class="wpopt-activity-kpi-icon"><?php echo Graphic::icon('database'); ?></span>
                    <div>
                        <span><?php _e('Collected contexts', 'wp-optimizer'); ?></span>
                        <strong><?php echo number_format_i18n($summary['total_contexts']); ?></strong>
                    </div>
                </div>
                <div class="wpopt-activity-kpi">
                    <span class="wpopt-activity-kpi-icon"><?php echo Graphic::icon('check'); ?></span>
                    <div>
                        <span><?php _e('Collected actions', 'wp-optimizer'); ?></span>
                        <strong><?php echo number_format_i18n($summary['total_actions']); ?></strong>
                    </div>
                </div>
            </div>
            <div class="wpopt-activity-daily">
                <?php echo !empty($daily_series) ? $this->render_activity_daily_chart($daily_series) : $this->render_activity_empty(); ?>
            </div>
        </div>
        <?php
        return ob_get_clean();
    }

    /**
     * Render activity daily chart.
     *
     * @param array $series Series.
     * @return string
     */
    private function render_activity_daily_chart(array $series): string
    {
        $daily_rows = $series['series'] ?? [];

        if (empty($daily_rows)) {
            return $this->render_activity_empty();
        }

        $total = 0;
        $peak_total = 0;
        $peak_label = '';

        foreach ($daily_rows as $point) {
            $value = (int)$point['total'];
            $total += $value;

            if ($value >= $peak_total) {
                $peak_total = $value;
                $peak_label = (string)$point['label'];
            }
        }

        $average = $total > 0 ? round($total / max(1, count($daily_rows)), 1) : 0;
        $axis_max = max(1, (int)ceil($peak_total * 1.25));
        if ($peak_total <= 1) {
            $axis_max = 2;
        }

        $width = 1120;
        $height = 250;
        $padding_top = 20;
        $padding_right = 16;
        $padding_bottom = 34;
        $padding_left = 44;
        $plot_width = $width - $padding_left - $padding_right;
        $plot_height = $height - $padding_top - $padding_bottom;
        $count = max(1, count($daily_rows));
        $step_x = $count > 1 ? $plot_width / ($count - 1) : 0;
        $points = array();

        foreach ($daily_rows as $index => $point) {
            $x = $padding_left + ($step_x * $index);
            $y = $padding_top + $plot_height - ($plot_height * ((int)$point['total'] / $axis_max));
            $points[] = round($x, 2) . ',' . round($y, 2);
        }

        ob_start();
        ?>
        <div class="wpopt-activity-daily-head">
            <div class="wpopt-activity-daily-title">
                <h2><?php _e('Activity volume by day', 'wp-optimizer'); ?></h2>
                <p><?php echo esc_html(sprintf(_n('Trend for the last %s day.', 'Trend for the last %s days.', count($daily_rows), 'wp-optimizer'), number_format_i18n(count($daily_rows)))); ?></p>
                <div class="wpopt-activity-legend">
                    <span class="wpopt-activity-legend-item">
                        <i class="wpopt-activity-legend-swatch"></i>
                        <?php _e('Logs collected', 'wp-optimizer'); ?>
                    </span>
                </div>
            </div>
            <div class="wpopt-activity-stat-grid">
                <div class="wpopt-activity-stat-card is-primary">
                    <span><?php _e('Last period', 'wp-optimizer'); ?></span>
                    <strong><?php echo number_format_i18n($total); ?></strong>
                    <small><?php echo esc_html(sprintf(_n('(Last %s day)', '(Last %s days)', count($daily_rows), 'wp-optimizer'), number_format_i18n(count($daily_rows)))); ?></small>
                </div>
                <div class="wpopt-activity-stat-card is-average">
                    <span><?php _e('Avg/day', 'wp-optimizer'); ?></span>
                    <strong><?php echo number_format_i18n($average, 1); ?></strong>
                    <small><?php _e('Logs/day', 'wp-optimizer'); ?></small>
                </div>
                <div class="wpopt-activity-stat-card is-peak">
                    <span><?php _e('Peak day', 'wp-optimizer'); ?></span>
                    <strong><?php echo number_format_i18n($peak_total); ?></strong>
                    <small><?php echo esc_html($peak_label); ?></small>
                </div>
            </div>
        </div>
        <svg class="wpopt-activity-line-chart" viewBox="0 0 <?php echo $width; ?> <?php echo $height; ?>" width="100%" height="250" role="img" aria-label="<?php esc_attr_e('Activity log trend by day', 'wp-optimizer'); ?>">
            <?php for ($step = 0; $step <= 4; $step++): ?>
                <?php $y = $padding_top + (($plot_height / 4) * $step); ?>
                <?php $tick_value = $axis_max - (($axis_max / 4) * $step); ?>
                <line x1="<?php echo $padding_left; ?>" y1="<?php echo round($y, 2); ?>" x2="<?php echo $padding_left + $plot_width; ?>" y2="<?php echo round($y, 2); ?>" class="wpopt-activity-grid-line"></line>
                <text x="12" y="<?php echo round($y + 4, 2); ?>" class="wpopt-activity-axis-label"><?php echo esc_html(number_format_i18n($tick_value, $axis_max <= 4 ? 1 : 0)); ?></text>
            <?php endfor; ?>
            <line x1="<?php echo $padding_left; ?>" y1="<?php echo $padding_top; ?>" x2="<?php echo $padding_left; ?>" y2="<?php echo $padding_top + $plot_height; ?>" class="wpopt-activity-axis-line"></line>
            <line x1="<?php echo $padding_left; ?>" y1="<?php echo $padding_top + $plot_height; ?>" x2="<?php echo $padding_left + $plot_width; ?>" y2="<?php echo $padding_top + $plot_height; ?>" class="wpopt-activity-axis-line"></line>
            <polyline points="<?php echo esc_attr(implode(' ', $points)); ?>" class="wpopt-activity-line"></polyline>
            <?php foreach ($daily_rows as $index => $point): ?>
                <?php
                $x = $padding_left + ($step_x * $index);
                $y = $padding_top + $plot_height - ($plot_height * ((int)$point['total'] / $axis_max));
                ?>
                <circle cx="<?php echo round($x, 2); ?>" cy="<?php echo round($y, 2); ?>" r="3.2" class="wpopt-activity-point"></circle>
                <?php if ($point['total'] > 0): ?>
                    <text x="<?php echo round($x, 2); ?>" y="<?php echo max(12, round($y - 8, 2)); ?>" class="wpopt-activity-value-label"><?php echo number_format_i18n($point['total']); ?></text>
                <?php endif; ?>
                <?php if (0 === $index % max(1, (int)floor(count($daily_rows) / 8)) || count($daily_rows) - 1 === $index): ?>
                    <text x="<?php echo round($x, 2); ?>" y="<?php echo $padding_top + $plot_height + 22; ?>" class="wpopt-activity-date-label"><?php echo esc_html($point['label']); ?></text>
                <?php endif; ?>
            <?php endforeach; ?>
        </svg>
        <?php
        return ob_get_clean();
    }

    /**
     * Get activity palette.
     *
     * @return array
     */
    private function get_activity_palette(): array
    {
        return array(
            '#0f766e',
            '#ea580c',
            '#2563eb',
            '#7c3aed',
            '#dc2626',
            '#0891b2',
            '#65a30d',
            '#d97706',
            '#be185d',
            '#4f46e5',
            '#16a34a',
            '#334155',
        );
    }

    /**
     * Render activity empty.
     *
     * @return string
     */
    private function render_activity_empty(): string
    {
        return '<div class="wpopt-activity-empty">' . esc_html__('No activity data available yet.', 'wp-optimizer') . '</div>';
    }
}


