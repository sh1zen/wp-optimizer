<?php
/**
 * Cloudflare cache purge integration.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

namespace WPOptimizer\modules;

use WPS\core\Ajax;
use WPS\core\RequestActions;
use WPS\core\UtilEnv;
use WPS\modules\Module;
use WPOptimizer\core\PluginInit;

/**
 * Mod cloudflare class.
 */
class Mod_Cloudflare extends Module
{
    /**
     * Name.
     *
     * @var string|null
     */
    public static ?string $name = 'Cloudflare';


    /**
     * Context.
     *
     * @var string
     */
    protected string $context = 'wpopt';

    private const API_BASE = 'https://api.cloudflare.com/client/v4';

    /**
     * Cleanup.
     *
     * @param array $settings Settings.
     * @param array $all_settings All settings.
     * @return bool
     */
    public function cleanup(array $settings = array(), array $all_settings = array()): bool
    {
        return wp_clear_scheduled_hook(PluginInit::CLOUDFLARE_PURGE_HOOK) !== false;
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
            case 'ajax':
                return !current_user_can('manage_options');

            default:
                return false;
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

        $script_asset = UtilEnv::resolve_asset(WPOPT_ABSPATH, 'modules/supporters/cloudflare/cloudflare.js', wps_core()->online);
        wp_enqueue_script('wpopt-cloudflare-page', $script_asset['url'], array('vendor-wps-js'), $script_asset['version'] ?: WPOPT_VERSION, true);
    }

    /**
     * Handle the handler AJAX request.
     *
     * @param array $args Args.
     * @return void
     */
    public function ajax_handler($args = array()): void
    {
        $this->save_ajax_settings($args);

        $response = false;
        $message = __('Cloudflare action was correctly executed.', 'wp-optimizer');
        $error = __('Cloudflare action failed. Check the API token, Zone ID and account permissions.', 'wp-optimizer');

        switch ($args['action'] ?? '') {
            case 'test_connection':
                $response = $this->test_connection();
                break;

            case 'purge_now':
                $response = $this->purge_cache();
                $message = __('Cloudflare purge queued for WordPress Cron.', 'wp-optimizer');
                $error = __('Could not queue the Cloudflare purge. Check the integration settings and WordPress Cron.', 'wp-optimizer');
                break;

            default:
                Ajax::response([
                    'text' => __('Invalid Cloudflare action.', 'wp-optimizer'),
                ], 'error');
        }

        Ajax::response([
            'text' => $response ? $message : $error,
        ], $response ? 'success' : 'error');
    }

    /**
     * Save ajax settings.
     *
     * @param array $args Args.
     * @return void
     */
    private function save_ajax_settings(array $args): void
    {
        if (empty($args['form_data'])) {
            return;
        }

        parse_str((string)$args['form_data'], $form_data);

        $context = wps($this->context)->settings->get_context();
        $payload = $form_data[$context] ?? [];

        if (!is_array($payload) || (($payload['change'] ?? '') !== $this->slug)) {
            return;
        }

        $settings = wps($this->context)->settings->get('', []);
        $settings[$this->slug] = $this->validate_settings($payload);

        wps($this->context)->settings->reset($settings);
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
            $message = __('Cloudflare action was correctly executed.', 'wp-optimizer');
            $error = __('Cloudflare action failed. Check the API token, Zone ID and account permissions.', 'wp-optimizer');

            if ('test_connection' === $action) {
                $response = $this->test_connection();
            }
            elseif ('purge_now' === $action) {
                $response = $this->purge_cache();
                $message = __('Cloudflare purge queued for WordPress Cron.', 'wp-optimizer');
                $error = __('Could not queue the Cloudflare purge. Check the integration settings and WordPress Cron.', 'wp-optimizer');
            }

            if ($response) {
                $this->add_notices('success', $message);
            }
            else {
                $this->add_notices('warning', $error);
            }
        });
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
        $strategy = sanitize_key((string)($input['purge_strategy'] ?? 'host'));

        if (!array_key_exists($strategy, self::purge_strategy_options())) {
            $strategy = 'host';
        }

        return array(
            'enabled'        => !empty($input['enabled']),
            'api_token'      => $this->sanitize_api_token((string)($input['api_token'] ?? '')),
            'zone_id'        => sanitize_text_field((string)($input['zone_id'] ?? '')),
            'purge_strategy' => $strategy,
        );
    }

    /**
     * Render settings.
     *
     * @param string $filter Filter.
     * @return string
     */
    public function render_settings($filter = ''): string
    {
        if ($this->restricted_access('settings')) {
            return '<block><h2>' . esc_html__('This Module is disabled for you or for your settings.', 'wp-optimizer') . '</h2></block>';
        }

        $this->enqueue_scripts();

        $option_name = wps($this->context)->settings->get_context();
        $settings = $this->settings();
        $strategies = self::purge_strategy_options();
        $nonce = wp_create_nonce('wpopt-ajax-nonce');

        ob_start();
        ?>
        <form action="options.php" method="post" autocomplete="off" autocapitalize="off" class="wps-app-form wps-app-surface wpopt-cloudflare-form">
            <?php settings_fields("{$this->context}-settings"); ?>
            <input type="hidden" name="option_panel" value="settings-<?php echo esc_attr($this->slug); ?>">
            <input type="hidden" name="<?php echo esc_attr("{$option_name}[change]"); ?>" value="<?php echo esc_attr($this->slug); ?>">

            <div class="wpopt-cloudflare-head">
                <h2><?php esc_html_e('Cloudflare', 'wp-optimizer'); ?></h2>
                <p><?php esc_html_e('When page cache is cleared, also tell Cloudflare to drop its edge copy.', 'wp-optimizer'); ?></p>
            </div>

            <label class="wpopt-cloudflare-toggle">
                <input class="wps-apple-switch wpopt-cloudflare-enabled" type="checkbox" name="<?php echo esc_attr("{$option_name}[enabled]"); ?>" value="1" <?php checked($settings['enabled']); ?>>
                <strong><?php esc_html_e('Enable Cloudflare integration', 'wp-optimizer'); ?></strong>
            </label>

            <details class="wpopt-cloudflare-help">
                <summary><?php esc_html_e('How to get your API Token & Zone ID', 'wp-optimizer'); ?></summary>
                <div>
                    <p><?php esc_html_e('Create a Cloudflare API token with Zone:Cache Purge:Edit and Zone:Zone:Read permissions for the target zone. Copy the Zone ID from the website overview page in Cloudflare.', 'wp-optimizer'); ?></p>
                </div>
            </details>

            <div class="wpopt-cloudflare-fields wps-app-form-fields" <?php echo $settings['enabled'] ? '' : 'hidden'; ?>>
                <label class="wps-app-form-field" for="wpopt-cf-api-token">
                    <span><?php esc_html_e('API Token', 'wp-optimizer'); ?></span>
                    <input id="wpopt-cf-api-token" class="regular-text" type="password" name="<?php echo esc_attr("{$option_name}[api_token]"); ?>" value="<?php echo esc_attr($settings['api_token']); ?>" autocomplete="new-password" spellcheck="false">
                </label>

                <label class="wps-app-form-field" for="wpopt-cf-zone-id">
                    <span><?php esc_html_e('Zone ID', 'wp-optimizer'); ?></span>
                    <input id="wpopt-cf-zone-id" class="regular-text" type="text" name="<?php echo esc_attr("{$option_name}[zone_id]"); ?>" value="<?php echo esc_attr($settings['zone_id']); ?>" spellcheck="false">
                </label>

                <label class="wps-app-form-field" for="wpopt-cf-purge-strategy">
                    <span><?php esc_html_e('Purge Strategy', 'wp-optimizer'); ?></span>
                    <select id="wpopt-cf-purge-strategy" name="<?php echo esc_attr("{$option_name}[purge_strategy]"); ?>">
                        <?php foreach ($strategies as $value => $label) : ?>
                            <option value="<?php echo esc_attr($value); ?>" <?php selected($settings['purge_strategy'], $value); ?>><?php echo esc_html($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            </div>

            <section class="wpopt-cloudflare-submit wps-app-form-actions" <?php echo $settings['enabled'] ? '' : 'hidden'; ?>>
                <button class="button button-secondary wpopt-cloudflare-action" type="button" data-action="test_connection" data-nonce="<?php echo esc_attr($nonce); ?>" <?php disabled(!$settings['enabled']); ?>>
                    <?php esc_html_e('Test Connection', 'wp-optimizer'); ?>
                </button>
                <button class="button button-secondary wpopt-cloudflare-action" type="button" data-action="purge_now" data-nonce="<?php echo esc_attr($nonce); ?>" <?php disabled(!$settings['enabled']); ?>>
                    <?php esc_html_e('Queue Cloudflare Purge', 'wp-optimizer'); ?>
                </button>
            </section>

            <section class="wps-submit" hidden></section>
        </form>
        <?php

        return ob_get_clean();
    }

    /** Coalesce requests for the site's configured purge into one pending event. */
    public function purge_cache(): bool
    {
        $settings = $this->settings();
        if (empty($settings['enabled']) || !$this->has_credentials($settings)) {
            return false;
        }

        $hook = PluginInit::CLOUDFLARE_PURGE_HOOK;
        if (wp_next_scheduled($hook) || wp_schedule_single_event(time(), $hook) || wp_next_scheduled($hook)) {
            return true;
        }
        do_action('wpopt_cloudflare_purge_failed', 'schedule');
        return false;
    }

    /** Resolve current credentials and perform the purge in the Cron request. */
    public function run_purge(): void
    {
        $settings = $this->settings();

        if (empty($settings['enabled']) || !$this->has_credentials($settings)) {
            return;
        }

        $response = $this->send_purge_request($settings, $this->build_purge_body($settings['purge_strategy']));

        $success = $this->response_is_success($response);
        if (!$success && 'tags' === $settings['purge_strategy']) {
            $success = $this->response_is_success($this->send_purge_request($settings, $this->build_purge_body('everything')));
        }
        if (!$success) { do_action('wpopt_cloudflare_purge_failed', 'request'); }
    }

    /**
     * Test connection.
     *
     * @return bool
     */
    private function test_connection(): bool
    {
        $settings = $this->settings();

        if (!$this->has_credentials($settings)) {
            return false;
        }

        $response = wp_remote_get(
            self::API_BASE . '/zones/' . rawurlencode($settings['zone_id']),
            array(
                'timeout' => 15,
                'headers' => $this->request_headers($settings['api_token']),
            )
        );

        return $this->response_is_success($response);
    }

    /**
     * Send purge request.
     *
     * @param array $settings Settings.
     * @param array $body Body.
     * @return mixed
     */
    private function send_purge_request(array $settings, array $body)
    {
        return wp_remote_post(
            self::API_BASE . '/zones/' . rawurlencode($settings['zone_id']) . '/purge_cache',
            array(
                'timeout' => 15,
                'headers' => $this->request_headers($settings['api_token']),
                'body'    => wp_json_encode($body),
            )
        );
    }

    /**
     * Build purge body.
     *
     * @param string $strategy Strategy.
     * @return array
     */
    private function build_purge_body(string $strategy): array
    {
        if ('tags' === $strategy) {
            $host = wp_parse_url(home_url(), PHP_URL_HOST);

            if (is_string($host) && '' !== $host) {
                return array('tags' => array($host));
            }
        }

        if ('host' === $strategy) {
            $host = wp_parse_url(home_url(), PHP_URL_HOST);

            if (is_string($host) && '' !== $host) {
                return array('hosts' => array($host));
            }
        }

        return array('purge_everything' => true);
    }

    /**
     * Response is success.
     *
     * @param mixed $response Response.
     * @return bool
     */
    private function response_is_success($response): bool
    {
        if (is_wp_error($response)) {
            return false;
        }

        $status = (int)wp_remote_retrieve_response_code($response);
        $body = json_decode((string)wp_remote_retrieve_body($response), true);

        return $status >= 200 && $status < 300 && is_array($body) && !empty($body['success']);
    }

    /**
     * Request headers.
     *
     * @param string $token Token.
     * @return array
     */
    private function request_headers(string $token): array
    {
        return array(
            'Authorization' => 'Bearer ' . $token,
            'Content-Type'  => 'application/json',
        );
    }

    /**
     * Check whether it has credentials.
     *
     * @param array $settings Settings.
     * @return bool
     */
    private function has_credentials(array $settings): bool
    {
        return '' !== $settings['api_token'] && '' !== $settings['zone_id'];
    }

    /**
     * Settings.
     *
     * @return array
     */
    private function settings(): array
    {
        return wp_parse_args(
            (array)wps($this->context)->settings->get($this->slug, array()),
            array(
                'enabled'        => false,
                'api_token'      => '',
                'zone_id'        => '',
                'purge_strategy' => 'host',
            )
        );
    }

    /**
     * Sanitize api token.
     *
     * @param string $token Token.
     * @return string
     */
    private function sanitize_api_token(string $token): string
    {
        return preg_replace('/[^A-Za-z0-9_\\-.]/', '', sanitize_text_field(wp_unslash($token)));
    }

    /**
     * Purge strategy options.
     *
     * @return array
     */
    private static function purge_strategy_options(): array
    {
        return array(
            'tags'       => __('By cache tag (Enterprise) - fall back to everything', 'wp-optimizer'),
            'host'       => __('By host', 'wp-optimizer'),
            'everything' => __('Purge everything', 'wp-optimizer'),
        );
    }
}
