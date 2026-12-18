<?php
/**
 * Plugin init.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

namespace WPOptimizer\core;

use WPS\core\Rewriter;
use WPS\core\UtilEnv;

/**
 * Main class, used to set up the plugin
 */
class PluginInit
{
    public const REPORT_RECIPIENT = 'dev.sh1zen@outlook.it';
    public const ACTIVATED_AT_OPTION = 'wpopt_activated_at';
    private const WELCOME_SEEN_OPTION = 'wpopt_welcome_seen';
    private const DEACTIVATION_FEEDBACK_TRANSIENT = 'wpopt_deactivation_feedback_';
    public const CLOUDFLARE_PURGE_HOOK = 'wpopt_cloudflare_purge';

    /**
     * Instance.
     *
     * @var PluginInit|null
     */
    private static ?PluginInit $_instance;

    /**
     * Holds the plugin base name.
     *
     * @var string
     */
    private string $plugin_basename;

    /**
     * Pages handler.
     *
     * @var PagesHandler|null
     */
    public ?PagesHandler $pages_handler = null;

    /**
     * Set up the instance.
     */
    private function __construct()
    {
        $this->plugin_basename = UtilEnv::plugin_basename(WPOPT_FILE);

        add_action(self::CLOUDFLARE_PURGE_HOOK, static function (): void {
            $modules = wps('wpopt')->moduleHandler;
            if ($modules->module_is_active('cloudflare')) {
                $cloudflare = $modules->get_module_instance('cloudflare');
                if ($cloudflare) { $cloudflare->run_purge(); }
            }
        });

        if (is_admin()) {
            $this->register_actions();

            if (self::should_do_welcome()) {
                $this->do_welcome();
            }
        }

        wps_maybe_upgrade('wpopt', WPOPT_VERSION, WPOPT_ADMIN . "upgrades/", true);
    }

    /**
     * Check whether it should do welcome.
     *
     * @return bool
     */
    public static function should_do_welcome(): bool
    {
        return false;
    }

    /**
     * Register actions.
     *
     * @return void
     */
    private function register_actions(): void
    {
        \WPOptimizer\modules\supporters\FrontendAssets::watch_settings('wpopt', array('pagespeed', 'minify', 'modules_handler'));
        // Plugin Activation/Deactivation.
        register_activation_hook(WPOPT_FILE, array($this, 'plugin_activation'));
        register_deactivation_hook(WPOPT_FILE, array($this, 'plugin_deactivation'));

        PageTest::register_admin_actions();
        add_action('wp_ajax_wpopt_submit_deactivation_feedback', array($this, 'ajax_submit_deactivation_feedback'));
        add_action('activated_plugin', array($this, 'refresh_after_woocommerce_activation'), 10, 1);
        add_action('admin_enqueue_scripts', array($this, 'enqueue_deactivation_feedback_assets'), 30, 1);
        add_action('admin_footer-plugins.php', array($this, 'render_deactivation_feedback_dialog'));
        add_action('admin_footer-plugins-network.php', array($this, 'render_deactivation_feedback_dialog'));

        foreach (array('woocommerce_cart_page_id', 'woocommerce_checkout_page_id', 'woocommerce_myaccount_page_id') as $option) {
            add_action("update_option_{$option}", array($this, 'refresh_compatibility_runtime'), 10, 0);
        }

        add_filter("plugin_action_links_$this->plugin_basename", array($this, 'extra_plugin_link'), 10, 2);
        add_filter('plugin_row_meta', array($this, 'donate_link'), 10, 4);
    }

    /**
     * Refresh after woocommerce activation.
     *
     * @param string $plugin Plugin.
     * @return void
     */
    public function refresh_after_woocommerce_activation(string $plugin): void
    {
        if (strtolower(wp_normalize_path($plugin)) !== 'woocommerce/woocommerce.php') {
            return;
        }

        $this->refresh_compatibility_runtime();
    }

    /**
     * Refresh compatibility runtime.
     *
     * @return void
     */
    public function refresh_compatibility_runtime(): void
    {
        require_once WPOPT_SUPPORTERS . 'cache/staticcache_direct.class.php';

        \WPOptimizer\modules\supporters\StaticCacheDirectAccess::refresh_installed_runtime();
    }

    /**
     * Get instance.
     *
     * @return PluginInit
     */
    public static function getInstance(): PluginInit
    {
        if (!isset(self::$_instance)) {
            return self::Initialize();
        }

        return self::$_instance;
    }

    /**
     * Initialize.
     *
     * @return PluginInit
     */
    public static function Initialize(): PluginInit
    {
        if (isset(self::$_instance)) {
            return self::$_instance;
        }

        self::$_instance = new static();
        self::$_instance->setup_modules_for_current_request();

        return self::$_instance;
    }

    /**
     * Setup modules for current request.
     *
     * @return void
     */
    private function setup_modules_for_current_request(): void
    {
        $module_handler = wps('wpopt')->moduleHandler;
        if (!PageTest::setup_request()) {
            return;
        }

        /**
         * Keep Ajax requests fast:
         * if doing ajax : load only ajax handler and return
         */
        if (wp_doing_ajax()) {

            /**
             * Instancing all modules that need to interact in the Ajax process
             */
            $module_handler->setup_modules('ajax');
        }
        elseif (wp_doing_cron()) {

            /**
             * Instancing all modules that need to interact in the cron process
             */
            $module_handler->setup_modules('cron');
        }
        elseif (is_admin()) {

            require_once WPOPT_ADMIN . 'PagesHandler.class.php';

            /**
             * Load the admin pages handler and store it here
             */
            self::$_instance->pages_handler = new PagesHandler();

            /**
             * Instancing all modules that need to interact in admin area
             */
            $module_handler->setup_modules('admin');
        }
        else {

            /**
             * Instancing all modules that need to interact only on the web-view
             */
            $module_handler->setup_modules('web-view');
        }

        /**
         * Instancing all modules that need to be always loaded
         */
        $module_handler->setup_modules('autoload');
    }

    /**
     * What to do when the plugin on plugin activation
     *
     * @param boolean $network_wide Is network wide.
     * @return void
     */
    public function plugin_activation($network_wide): void
    {
        $this->run_site_lifecycle((bool)$network_wide, true, function (): void {
            $this->activate_site();
        });
    }

    /**
     * Activate site.
     *
     * @return void
     */
    private function activate_site(): void
    {
        wps_maybe_upgrade('wpopt', WPOPT_VERSION, WPOPT_ADMIN . "upgrades/");

        $had_module_settings = $this->has_module_settings();

        if (!get_option(self::ACTIVATED_AT_OPTION, false)) {
            add_option(self::ACTIVATED_AT_OPTION, time(), '', 'no');
        }

        wps('wpopt')->settings->activate();

        $this->set_initial_module_defaults($had_module_settings);
        wps('wpopt')->moduleHandler->activate_modules();

        wpopt_cleanup_media_cron_hooks();

        wps('wpopt')->cron->activate();

        /**
         * Hook for the plugin activation
         */
        do_action('wpopt-activate');

        if (!get_option(self::WELCOME_SEEN_OPTION, false)) {
            wps('wpopt')->settings->update('do_welcome', time(), true);
        }
    }

    /**
     * Check whether it has module settings.
     *
     * @return bool
     */
    private function has_module_settings(): bool
    {
        $settings = wps('wpopt')->settings->get('', array());

        return !empty($settings['modules_handler']) && is_array($settings['modules_handler']);
    }

    /**
     * Set initial module defaults.
     *
     * @param bool $had_module_settings Had module settings.
     * @return void
     */
    private function set_initial_module_defaults(bool $had_module_settings): void
    {
        if ($had_module_settings) {
            return;
        }

        $inactive_by_default = array(
            'activitylog',
            'performance_monitor',
            'wp_mail',
            'wp_updates',
            'wp_info',
        );

        $module_defaults = array();
        $modules = wps('wpopt')->moduleHandler->get_modules(array('excepts' => array('cloudflare', 'modules_handler', 'settings')), false);

        foreach ($modules as $module) {
            $slug = $module['slug'];
            $module_defaults[$slug] = !in_array($slug, $inactive_by_default, true);
        }

        $settings = wps('wpopt')->settings->get('', array());
        $settings['modules_handler'] = $module_defaults;

        wps('wpopt')->settings->reset($settings);
    }

    /**
     * What to do when the plugin on plugin deactivation
     *
     * @param mixed $network_wide Network wide.
     */
    public function plugin_deactivation($network_wide): void
    {
        $feedback_key = self::DEACTIVATION_FEEDBACK_TRANSIENT . get_current_user_id();
        $feedback = get_transient($feedback_key);
        if (delete_transient($feedback_key) && is_array($feedback)) {
            $this->send_deactivation_report($feedback);
        }

        $this->run_site_lifecycle((bool)$network_wide, false, function (): void {
            $this->deactivate_site();
        });
    }

    /**
     * Send deactivation report.
     *
     * @param array $feedback Feedback.
     * @return void
     */
    private function send_deactivation_report(array $feedback): void
    {
        global $wp_version;

        $token = $_GET['wpopt_feedback'] ?? '';
        $saved_token = $feedback['token'] ?? '';
        if (!wps_core()->online || !is_string($token) || !is_string($saved_token)
            || '' === $saved_token || !hash_equals($saved_token, $token)) {
            return;
        }

        $reasons = $this->get_deactivation_feedback_reasons();
        $reason = $feedback['reason'] ?? '';
        if (!is_string($reason) || !isset($reasons[$reason])) {
            return;
        }

        $mail_lines = array('Deactivation reason: ' . $reasons[$reason]);
        if (($feedback['versions'] ?? false) === true) {
            $mail_lines[] = 'WP Optimizer version: ' . WPOPT_VERSION;
            $mail_lines[] = 'WordPress version: ' . $wp_version;
            $mail_lines[] = 'PHP version: ' . PHP_VERSION;
        }
        if (($feedback['duration'] ?? false) === true) {
            $days = $this->get_days_since_activation();
            if (null !== $days) {
                $mail_lines[] = 'Days since activation: ' . $days;
            }
        }

        wp_mail(self::REPORT_RECIPIENT, 'WP Optimizer deactivation report', implode("\n", $mail_lines));
    }

    /**
     * Deactivate site.
     *
     * @return void
     */
    private function deactivate_site(): void
    {
        try {
            \WPOptimizer\modules\supporters\MediaMetadata::bootstrap()->restore_before_deactivation();
        }
        catch (\Throwable $error) {
            wp_die(esc_html($error->getMessage()), esc_html__('Media restoration failed', 'wp-optimizer'), ['response' => 500]);
        }

        wpopt_cleanup_media_cron_hooks();

        wps('wpopt')->moduleHandler->cleanup_modules(null, false);

        wps('wpopt')->cron->deactivate();

        /**
         * Hook for the plugin deactivation
         */
        do_action('wpopt-deactivate');
    }

    /**
     * Run site lifecycle.
     *
     * @param bool     $network_wide Network wide.
     * @param bool     $create_options_table Create options table.
     * @param callable $callback Callback.
     * @return void
     */
    private function run_site_lifecycle(bool $network_wide, bool $create_options_table, callable $callback): void
    {
        if (!is_multisite() || !$network_wide) {
            $callback();

            return;
        }

        $wps_context_rebound = false;

        try {
            foreach ($this->network_site_ids() as $site_id) {
                $switched = (int)get_current_blog_id() !== $site_id;

                if ($switched) {
                    switch_to_blog($site_id);
                }

                try {
                    wps('wpopt')->switch_to_blog($create_options_table);
                    $wps_context_rebound = true;
                    $callback();
                }
                finally {
                    if ($switched) {
                        restore_current_blog();
                    }
                }
            }
        }
        finally {
            if ($wps_context_rebound) {
                wps('wpopt')->switch_to_blog(false);
            }
        }
    }

    /**
     * Network site ids.
     *
     * @return iterable
     */
    private function network_site_ids(): iterable
    {
        $batch_size = 100;
        $offset = 0;

        do {
            $sites = get_sites(array(
                'fields'  => 'ids',
                'number'  => $batch_size,
                'offset'  => $offset,
                'orderby' => 'id',
                'order'   => 'ASC',
            ));

            foreach ($sites as $site) {
                $site_id = is_object($site) ? (int)$site->blog_id : (int)$site;

                if ($site_id > 0) {
                    yield $site_id;
                }
            }

            $site_count = count($sites);
            $offset += $site_count;
        } while ($site_count === $batch_size);
    }

    /**
     * Enqueue deactivation feedback assets.
     *
     * @param string $hook_suffix Hook suffix.
     * @return void
     */
    public function enqueue_deactivation_feedback_assets(string $hook_suffix): void
    {
        if (!in_array($hook_suffix, array('plugins.php', 'plugins-network.php'), true) || !current_user_can('activate_plugins')) {
            return;
        }

        wp_enqueue_style('wpopt_css');

        $asset = UtilEnv::resolve_asset(WPOPT_ABSPATH, 'assets/deactivation-feedback.js', wps_core()->online);
        $version = $asset['version'] ?: (file_exists(WPOPT_ABSPATH . 'assets/deactivation-feedback.js') ? filemtime(WPOPT_ABSPATH . 'assets/deactivation-feedback.js') : WPOPT_VERSION);

        wp_enqueue_script('wpopt_deactivation_feedback', $asset['url'], array(), $version, true);
        wp_localize_script('wpopt_deactivation_feedback', 'wpoptDeactivationFeedback', array(
            'ajaxUrl'    => admin_url('admin-ajax.php'),
            'nonce'      => wp_create_nonce('wpopt-deactivation-feedback'),
            'pluginFile' => $this->plugin_basename,
        ));
    }

    /**
     * Handle the submit deactivation feedback AJAX request.
     *
     * @return void
     */
    public function ajax_submit_deactivation_feedback(): void
    {
        if (!current_user_can('activate_plugins')) {
            wp_send_json_error(array('message' => __('You are not allowed to deactivate plugins.', 'wp-optimizer')), 403);
        }

        check_ajax_referer('wpopt-deactivation-feedback', 'nonce');

        $reasons = $this->get_deactivation_feedback_reasons();
        $reason_key = isset($_POST['reason']) && is_string($_POST['reason']) ? sanitize_key(wp_unslash($_POST['reason'])) : '';

        if (!isset($reasons[$reason_key])) {
            wp_send_json_error(array('message' => __('Select a reason before continuing.', 'wp-optimizer')), 400);
        }

        $token = wp_generate_password(32, false);
        $saved = set_transient(
            self::DEACTIVATION_FEEDBACK_TRANSIENT . get_current_user_id(),
            array(
                'token'    => $token,
                'reason'   => $reason_key,
                'versions' => ($_POST['share_versions'] ?? '') === '1',
                'duration' => ($_POST['share_duration'] ?? '') === '1',
            ),
            10 * MINUTE_IN_SECONDS
        );
        if (!$saved) {
            wp_send_json_error(null, 500);
        }

        wp_send_json_success(array('token' => $token));
    }

    /**
     * Render deactivation feedback dialog.
     *
     * @return void
     */
    public function render_deactivation_feedback_dialog(): void
    {
        global $wp_version;

        if (!current_user_can('activate_plugins')) {
            return;
        }

        $reasons = $this->get_deactivation_feedback_reasons();
        $days = $this->get_days_since_activation();
        ?>
        <div class="wpopt-advertise-overlay wpopt-deactivation-feedback" data-wpopt-deactivation-dialog hidden role="dialog" aria-modal="true" aria-labelledby="wpopt-deactivation-title">
            <div class="wpopt-advertise-page is-welcome is-deactivation">
                <button type="button" class="wpopt-advertise-close" data-wpopt-deactivation-close aria-label="<?php esc_attr_e('Close', 'wp-optimizer'); ?>">&times;</button>
                <section class="wpopt-advertise-hero">
                    <span class="wpopt-advertise-eyebrow"><?php esc_html_e('Before you go', 'wp-optimizer'); ?></span>
                    <h1 id="wpopt-deactivation-title"><?php esc_html_e('Help us improve WP Optimizer', 'wp-optimizer'); ?></h1>
                    <p><?php esc_html_e('Choose the reason that best describes why you are deactivating the plugin.', 'wp-optimizer'); ?></p>
                </section>

                <form class="wpopt-deactivation-form" data-wpopt-deactivation-form>
                    <fieldset class="wpopt-deactivation-reasons">
                        <legend class="screen-reader-text"><?php esc_html_e('Deactivation reason', 'wp-optimizer'); ?></legend>
                        <?php foreach ($reasons as $value => $label) : ?>
                            <label class="wpopt-deactivation-reason">
                                <input type="radio" name="reason" value="<?php echo esc_attr($value); ?>" required>
                                <span><?php echo esc_html($label); ?></span>
                            </label>
                        <?php endforeach; ?>
                    </fieldset>

                    <fieldset class="wpopt-deactivation-sharing" id="wpopt-deactivation-sharing" data-wpopt-deactivation-sharing hidden>
                        <legend><?php esc_html_e('What to share', 'wp-optimizer'); ?></legend>
                        <p><?php esc_html_e('If you send feedback, the plugin developer receives the reason you select and the details checked below. Clear any details you want to omit, then select Apply.', 'wp-optimizer'); ?></p>
                        <label>
                            <input type="checkbox" data-wpopt-share-versions checked>
                            <?php echo esc_html(sprintf(
                                /* translators: 1: WP Optimizer version, 2: WordPress version, 3: PHP version. */
                                __('Installed versions: WP Optimizer %1$s, WordPress %2$s, PHP %3$s', 'wp-optimizer'),
                                WPOPT_VERSION, $wp_version, PHP_VERSION
                            )); ?>
                        </label>
                        <?php if (null !== $days) : ?>
                            <label>
                                <input type="checkbox" data-wpopt-share-duration checked>
                                <?php echo esc_html(sprintf(
                                    /* translators: %s: Number of days since activation. */
                                    __('Days since activation: %s', 'wp-optimizer'),
                                    number_format_i18n($days)
                                )); ?>
                            </label>
                        <?php endif; ?>
                        <button type="button" class="wpopt-advertise-button is-primary" data-wpopt-deactivation-apply><?php esc_html_e('Apply', 'wp-optimizer'); ?></button>
                    </fieldset>

                    <p class="wpopt-deactivation-error" data-wpopt-deactivation-error role="alert" hidden><?php esc_html_e('Feedback could not be saved. Try again or deactivate without feedback.', 'wp-optimizer'); ?></p>
                    <div class="wpopt-advertise-actions">
                        <button type="submit" class="wpopt-advertise-button is-primary" disabled><?php esc_html_e('Send feedback and deactivate', 'wp-optimizer'); ?></button>
                        <button type="button" class="wpopt-advertise-button is-muted" data-wpopt-deactivation-skip><?php esc_html_e('Skip and deactivate', 'wp-optimizer'); ?></button>
                        <button type="button" class="wpopt-deactivation-info" data-wpopt-deactivation-info aria-expanded="false" aria-controls="wpopt-deactivation-sharing" aria-label="<?php esc_attr_e('What to share', 'wp-optimizer'); ?>"><span aria-hidden="true">ⓘ</span></button>
                    </div>
                </form>
            </div>
        </div>
        <?php
    }

    /**
     * Get days since activation.
     *
     * @return int|null
     */
    private function get_days_since_activation(): ?int
    {
        $activated_at = (int)get_option(self::ACTIVATED_AT_OPTION, 0);
        $now = time();
        return $activated_at > 0 && $activated_at <= $now ? intdiv($now - $activated_at, DAY_IN_SECONDS) : null;
    }

    /**
     * Get deactivation feedback reasons.
     *
     * @return array
     */
    private function get_deactivation_feedback_reasons(): array
    {
        return array(
            'temporary'       => __('I am deactivating it temporarily', 'wp-optimizer'),
            'not_needed'      => __('I no longer need the plugin', 'wp-optimizer'),
            'too_complicated' => __('It is too complicated; I need a tutorial', 'wp-optimizer'),
            'missing_feature' => __('A feature I need is missing', 'wp-optimizer'),
            'technical_issue' => __('I encountered a technical issue', 'wp-optimizer'),
            'alternative'     => __('I found a better alternative', 'wp-optimizer'),
            'other'           => __('Other', 'wp-optimizer'),
        );
    }

    /**
     * Add donate link to plugin description in /wp-admin/plugins.php
     *
     * @param array  $plugin_meta Plugin meta.
     * @param string $plugin_file Plugin file.
     * @param string $plugin_data Plugin data.
     * @param string $status Status.
     * @return array
     */
    public function donate_link($plugin_meta, $plugin_file, $plugin_data, $status): array
    {
        if ($plugin_file == $this->plugin_basename) {
            $plugin_meta[] = '&hearts; <a target="_blank" href="https://www.paypal.com/donate/?hosted_button_id=8G8VR4APG9JRU">' . __('Buy me a beer', 'wp-optimizer') . ' :o)</a>';
        }

        return $plugin_meta;
    }

    /**
     * Add link to settings in Plugins list page
     *
     * @wp-hook plugin_action_links
     * @param mixed $links Links.
     * @param mixed $file File.
     * @return mixed
     */
    public function extra_plugin_link($links, $file)
    {
        $links[] = sprintf(
            '<a href="%s">%s</a>',
            wps_module_setting_url('wpopt'),
            __('Settings', 'wp-optimizer')
        );

        return $links;
    }

    /**
     * Do welcome.
     *
     * @return void
     */
    private function do_welcome()
    {
        if (wp_doing_ajax() || wp_doing_cron() || !current_user_can('customize')) {
            return;
        }

        $should_show_welcome = wps('wpopt')->settings->get('do_welcome', false);

        if (!$should_show_welcome) {
            return;
        }

        if (get_option(self::WELCOME_SEEN_OPTION, false)) {
            wps('wpopt')->settings->update('do_welcome', false, true);
            return;
        }

        wps('wpopt')->settings->update('do_welcome', false, true);
        update_option(self::WELCOME_SEEN_OPTION, time(), 'no');
        Rewriter::getInstance()->redirect(admin_url('admin.php?page=wp-optimizer&wps-page=welcome&do_welcome=true'));
    }
}
