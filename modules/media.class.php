<?php
/**
 * Media.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2024.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

namespace WPOptimizer\modules;

use WPS\core\Ajax;
use WPS\core\CronActions;
use WPS\core\CronLock;
use WPOptimizer\modules\supporters\MediaDirectoryWalk;
use WPOptimizer\modules\supporters\MediaStatistics;
use WPS\core\Graphic;
use WPS\core\UtilEnv;
use WPS\modules\Module;

use WPOptimizer\modules\supporters\Media_Table;
use WPOptimizer\modules\supporters\ImagesProcessor;

/**
 *  Module for images optimization handling
 */
class Mod_Media extends Module
{
    /**
     * Name.
     *
     * @var string|null
     */
    public static ?string $name = "Media Optimizer";


    /**
     * Context.
     *
     * @var string
     */
    protected string $context = 'wpopt';

    private const SCAN_HOOKS = [
        'orphan-media-scanner' => 'orphaned_media_scanner_cron_handler',
        'optimization' => 'ipc_scanner_cron_handler',
    ];
    private const LIBRARY_RUNNING = 'library-running';
    private const LIBRARY_CONTINUATION_ARGS = [['resume' => true]];
    private const CONTINUATION_DELAY = ['optimization' => 30, 'orphan-media-scanner' => 5];
    private const RETRY_DELAY = 300;

    /**
     * Image processor loaded.
     *
     * @var bool
     */
    private bool $image_processor_loaded = false;

    /**
     * Load image processor.
     *
     * @return void
     */
    private function load_image_processor(): void
    {
        if ($this->image_processor_loaded) {
            return;
        }

        require_once WPOPT_SUPPORTERS . '/media/ImagesProcessor.class.php';

        $this->image_processor_loaded = true;
    }

    /**
     * Cleanup.
     *
     * @param array $settings Settings.
     * @param array $all_settings All settings.
     * @return bool
     */
    public function cleanup(array $settings = array(), array $all_settings = array()): bool
    {
        $this->status('orphan-media-scanner', 'paused');
        $this->status('optimization', 'paused');

        return wpopt_cleanup_media_cron_hooks();
    }

    /**
     * Cron setting fields.
     *
     * @return array
     */
    public function cron_setting_fields(): array
    {
        return [
            ['type' => 'checkbox', 'name' => __('Auto optimize images', 'wp-optimizer'), 'id' => 'media.active', 'value' => wps($this->context)->cron->is_active($this->slug), 'depend' => 'active']
        ];
    }

    /**
     * Handle the handler AJAX request.
     *
     * @param array $args Args.
     * @return void
     */
    public function ajax_handler($args = array()): void
    {
        $response = array();

        switch ($args['action']) {

            case 'reset-stats':
                if (!MediaStatistics::reset_sizes()) {
                    Ajax::response(__('Could not reset media optimization statistics. Please try again.', 'wp-optimizer'), 'error');
                    return;
                }
                $response = __('Media optimization statistics has been successfully reset.', 'wp-optimizer');
                break;

            case 'scan-orphaned-media':
                if (!$this->start_scan('orphan-media-scanner')) {
                    Ajax::response(__('Could not schedule the orphaned media scan.', 'wp-optimizer'), 'error');
                    return;
                }
                $response = __('Orphaned media scanner is successfully started.', 'wp-optimizer');
                break;

            case 'pause-orphaned-media':
                if (!$this->pause_scan('orphan-media-scanner')) {
                    Ajax::response(__('Could not pause the orphaned media scan.', 'wp-optimizer'), 'error');
                    return;
                }
                $response = __('Orphaned media scanner is shutting down.', 'wp-optimizer');
                break;

            case 'reset-orphaned-media':
                if (!$this->reset_scan('orphan-media-scanner', ['orphaned_media_progress', 'orphaned_media'])) {
                    Ajax::response(__('Could not reset the orphaned media scanner. Please try again.', 'wp-optimizer'), 'error');
                    return;
                }
                $response = __('Orphaned media scanner has been successfully reset.', 'wp-optimizer');
                break;

            case 'pause-ipc-posts':
                if (!$this->pause_scan('optimization')) {
                    Ajax::response(__('Could not pause media optimization.', 'wp-optimizer'), 'error');
                    return;
                }
                $response = __('Media optimization scan is shutting down.', 'wp-optimizer');
                break;

            case 'start-ipc-posts':
                if (!$this->start_scan('optimization')) {
                    Ajax::response(__('Could not schedule media optimization.', 'wp-optimizer'), 'error');
                    return;
                }
                $response = __('Media optimization scan is successfully started.', 'wp-optimizer');
                break;

            case 'reset-ipc-posts':
                if (!$this->reset_scan('optimization', ['scan_media'])) {
                    Ajax::response(__('Could not reset media optimization. Please try again.', 'wp-optimizer'), 'error');
                    return;
                }
                $response = __('Media posts optimization has been successfully reset.', 'wp-optimizer');
                break;
        }

        if (empty($response)) {
            Ajax::response(__('Action not supported', 'wp-optimizer'), 'error');
        }
        else {
            Ajax::response($response, 'success');
        }
    }

    /**
     * Status.
     *
     * @param mixed $context Context.
     * @param bool  $value Value.
     * @return mixed
     */
    public function status($context, $value = false)
    {
        if ($value) {
            return wps('wpopt')->options->update("status", $context, $value, "media");
        }

        $status = wps('wpopt')->options->get("status", $context, "media", '');
        return $status === self::LIBRARY_RUNNING ? 'running' : $status;
    }

    /**
     * Orphaned media scanner cron handler.
     *
     * @return void
     */
    public function orphaned_media_scanner_cron_handler(): void
    {
        $this->run_scan('orphan-media-scanner');
    }

    /** Restore consumed or missing events from durable scan state during WordPress bootstrap. */
    public function recover_scans(): void
    {
        foreach (array_keys(self::SCAN_HOOKS) as $scan) {
            if ($this->scan_is_active($scan) && $this->next_scan($scan) === false) {
                CronLock::run('wpopt:' . $scan, function () use ($scan): bool {
                    return !$this->scan_is_active($scan, false) || $this->next_scan($scan) !== false
                        || $this->schedule_scan($scan, self::CONTINUATION_DELAY[$scan]);
                });
            }
        }
    }

    /**
     * Scan is active.
     *
     * @param string $scan Scan.
     * @param bool   $cache Cache.
     * @return bool
     */
    private function scan_is_active(string $scan, bool $cache = true): bool
    {
        $status = wps('wpopt')->options->get('status', $scan, 'media', '', $cache);
        if ($scan !== 'optimization') {
            return $status === 'running';
        }

        // A legacy library batch used the same status as directory optimization.
        return $status === self::LIBRARY_RUNNING || ($status === 'running'
            && CronActions::get_scheduled_function(self::SCAN_HOOKS[$scan]) !== false);
    }

    /**
     * Next scan.
     *
     * @param string $scan Scan.
     * @return mixed
     */
    private function next_scan(string $scan)
    {
        $hook = self::SCAN_HOOKS[$scan];
        if ($scan === 'optimization') {
            $timestamp = wp_next_scheduled($hook, self::LIBRARY_CONTINUATION_ARGS);
            if ($timestamp !== false) {
                return $timestamp;
            }
        }

        return wp_next_scheduled($hook);
    }

    /**
     * Schedule scan.
     *
     * @param string $scan Scan.
     * @param int    $delay Delay.
     * @return bool
     */
    private function schedule_scan(string $scan, int $delay): bool
    {
        $hook = self::SCAN_HOOKS[$scan];
        $args = $scan === 'optimization' ? self::LIBRARY_CONTINUATION_ARGS : [];
        if (CronActions::schedule_function($hook, [$this, $hook], time() + $delay, ...$args)) {
            return true;
        }

        wps_log("Could not schedule the $scan media scan.", 'cron', 'error');
        return false;
    }

    /**
     * Mark scan active.
     *
     * @param string $scan Scan.
     * @return bool
     */
    private function mark_scan_active(string $scan): bool
    {
        return wps('wpopt')->options->upsert('status', $scan, $scan === 'optimization' ? self::LIBRARY_RUNNING : 'running', 'media');
    }

    /**
     * Start scan.
     *
     * @param string $scan Scan.
     * @return bool
     */
    private function start_scan(string $scan): bool
    {
        return CronLock::run('wpopt:' . $scan, function () use ($scan): bool {
            return $this->mark_scan_active($scan) && ($this->next_scan($scan) !== false || $this->schedule_scan($scan, 0));
        });
    }

    /**
     * Pause scan.
     *
     * @param string $scan Scan.
     * @return bool
     */
    private function pause_scan(string $scan): bool
    {
        return wps('wpopt')->options->upsert('status', $scan, 'paused', 'media')
            && wpopt_remove_cron_hooks([self::SCAN_HOOKS[$scan]]);
    }

    /**
     * Stop in-flight work before removing checkpoints and results.
     *
     * @param string $scan Scan.
     *
     * @param array  $items Items.
     */
    private function reset_scan(string $scan, array $items): bool
    {
        if (!$this->pause_scan($scan)) {
            return false;
        }

        return CronLock::run('wpopt:' . $scan, function () use ($scan, $items): bool {
            global $wpdb;

            if (!$this->pause_scan($scan)) {
                return false;
            }
            if ($scan === 'orphan-media-scanner') {
                require_once WPOPT_SUPPORTERS . '/media/MediaDirectoryWalk.class.php';
                if (!MediaDirectoryWalk::clear(MediaDirectoryWalk::ORPHAN_JOB)) {
                    return false;
                }
            }

            foreach ($items as $item) {
                wps('wpopt')->options->remove_all('media', $item);
                if ($wpdb->last_error) {
                    return false;
                }
            }
            return true;
        }, 10);
    }

    /**
     * Keep failed or interrupted work active so the next event can resume its checkpoint.
     *
     * @param string $scan Scan.
     *
     * @param bool   $start Start.
     *
     * @param bool   $legacy Legacy.
     */
    private function run_scan(string $scan, bool $start = false, bool $legacy = false): void
    {
        CronLock::run('wpopt:' . $scan, function () use ($scan, $start, $legacy): bool {
            if (!$this->scan_is_active($scan, false)) {
                $can_start = $start || ($legacy && CronActions::get_scheduled_function(self::SCAN_HOOKS[$scan]) !== false);
                if (!$can_start || !$this->mark_scan_active($scan)) {
                    return false;
                }
            }

            // Leave a future event in place before work that could terminate PHP.
            if (!$this->schedule_scan($scan, self::RETRY_DELAY)) {
                return false;
            }

            try {
                $this->load_image_processor();
                $processor = ImagesProcessor::getInstance($this->option());
                $result = $scan === 'optimization' ? $processor->scan_media() : $processor->find_orphaned_media();
            }
            catch (\Throwable $error) {
                wps_log("The $scan media scan was interrupted: " . $error->getMessage(), 'cron', 'error');
                return false;
            }

            if (!$this->scan_is_active($scan, false)) {
                return true;
            }
            if ($result === \WPOptimizer\modules\supporters\IPC_TIME_LIMIT) {
                return $this->schedule_scan($scan, self::CONTINUATION_DELAY[$scan]);
            }
            if ($result === \WPOptimizer\modules\supporters\IPC_FAIL) {
                wps_log("The $scan media scan failed and will retry from its checkpoint.", 'cron', 'error');
                return false;
            }

            return $this->pause_scan($scan);
        });
    }

    /**
     * Enqueue scripts.
     *
     * @return void
     */
    public function enqueue_scripts(): void
    {
        parent::enqueue_scripts();
        $script_asset = UtilEnv::resolve_asset(WPOPT_ABSPATH, 'modules/supporters/media/media.js', wps_core()->online);
        wp_enqueue_script('wpopt-media-page', $script_asset['url'], array('vendor-wps-js'), $script_asset['version'] ?: WPOPT_VERSION);
    }

    /**
     * Render media cleaner panel.
     *
     * @return string
     */
    public function render_mediaCleaner_Panel(): string
    {
        $this->load_image_processor();
        require_once WPOPT_SUPPORTERS . '/media/Media_Table.class.php';

        Media_Table::process_bulk_action();

        $nonce = wp_create_nonce('wpopt-ajax-nonce');

        $media2Clean = wps('wpopt')->options->get_all('orphaned_media', 'media', [], 1000);
        $media2Clean = array_filter($media2Clean, static function ($media) {
            return ImagesProcessor::is_media_clean_candidate($media['obj_id']);
        });
        $scannerRunning = $this->status('orphan-media-scanner') === 'running';

        ob_start();
        ?>
        <block class="wps-options">
            <row class="wps-row">
                <?php echo Graphic::icon('media-cleaner', 'wps-row-icon'); ?>
                <div class="wps-option">
                    <strong><?php _e('Scan orphaned media', 'wp-optimizer'); ?></strong>
                    <span class="wps-option-description"><?php _e('Find uploaded files that are no longer referenced by WordPress content, then review the results before deleting anything.', 'wp-optimizer'); ?></span>
                </div>
                <div class="wps-value wps-inline-actions">
                    <?php if ($scannerRunning): ?>
                        <span class="wps-status-pill is-info"><?php _e('Running', 'wp-optimizer'); ?></span>
                    <?php endif; ?>
                    <button class="wps wps-button wpopt-btn is-info"
                        <?php echo $scannerRunning ? 'disabled' : '' ?>
                            data-wps="ajax-action" data-mod="media" data-action="scan-orphaned-media"
                            data-nonce="<?php echo $nonce ?>">
                        <?php echo __('Scan now', 'wp-optimizer') ?>
                    </button>
                    <button class="wps wps-button wpopt-btn is-info"
                        <?php echo $scannerRunning ? '' : 'disabled' ?>
                            data-wps="ajax-action" data-mod="media" data-action="pause-orphaned-media"
                            data-nonce="<?php echo $nonce ?>">
                        <?php echo __('Pause', 'wp-optimizer') ?>
                    </button>
                    <button class="wps wps-button wpopt-btn is-danger"
                        <?php echo $scannerRunning ? 'disabled' : '' ?>
                            data-wps="ajax-action" data-mod="media" data-action="reset-orphaned-media"
                            data-nonce="<?php echo $nonce ?>">
                        <?php echo __('Reset', 'wp-optimizer') ?>
                    </button>
                </div>
            </row>
        </block>
        <?php
        if (empty($media2Clean)) {
            ?>
            <block class="wps-options">
                <row class="wps-row">
                    <?php echo Graphic::icon('check', 'wps-row-icon'); ?>
                    <div class="wps-option">
                        <strong><?php _e('No orphaned media found', 'wp-optimizer'); ?></strong>
                        <span class="wps-option-description"><?php _e('Run a scan when you want to refresh the orphaned media list.', 'wp-optimizer'); ?></span>
                    </div>
                    <div class="wps-value">
                        <span class="wps-status-pill"><?php _e('Clean', 'wp-optimizer'); ?></span>
                    </div>
                </row>
            </block>
            <?php
        }
        else {
            $table = new Media_Table();

            $table->set_items($media2Clean);

            $table->prepare_items();

            ?>
            <form class="wps-list-table-form wpopt-media-cleaner-form" method="post" action="<?php echo wps_module_panel_url($this->slug, "media-cleaner", 'wpopt'); ?>">
                <?php $table->display(); ?>
            </form>
            <?php
        }

        return (string)ob_get_clean();
    }

    /**
     * Render images optimizer panel.
     *
     * @return string
     */
    public function render_imagesOptimizer_Panel(): string
    {
        $nonce = wp_create_nonce('wpopt-ajax-nonce');
        $scheduled = $this->next_scan('optimization');
        $active = $this->status('optimization') === 'running';
        $isRunning = $active && CronLock::is_held('wpopt:optimization');
        $hasImageEngine = extension_loaded('imagick') || extension_loaded('gd') || extension_loaded('gd2');
        ob_start();
        ?>
        <notice class="wps wpopt-media-preflight-notice">
            <h3><?php echo __('Before start optimizing makes sure you did:', 'wp-optimizer') ?></h3>
            <ul class="wps-list">
                <li>
                    <strong><?php echo sprintf(__('Read related <a href="%s">FAQ</a>.', 'wp-optimizer'), admin_url('admin.php?page=wpopt-faqs')) ?></strong>
                </li>
                <li>
                    <strong><?php echo sprintf(__('Set up your optimization parameters <a href="%s">here</a>.', 'wp-optimizer'), wps_module_setting_url('wpopt', 'media')); ?></strong>
                </li>
            </ul>
            <strong><?php echo sprintf(__('Note that optimization will run in background and time required depends on number of media you have. <a href="%s">Cron</a> must be active.', 'wp-optimizer'), wps_admin_route_url('wpopt', 'setting-cron')); ?></strong>
        </notice>
        <block class="wps-options">
            <?php if (!extension_loaded('imagick')): ?>
                <row class="wps-row">
                    <?php echo Graphic::icon($hasImageEngine ? 'info' : 'tools', 'wps-row-icon'); ?>
                    <div class="wps-option">
                        <strong><?php _e('Image engine support', 'wp-optimizer'); ?></strong>
                        <span class="wps-option-description">
                            <?php
                            if (!$hasImageEngine) {
                                echo sprintf(__('Install <a href="%s">Imagick</a> or <a href="%s">GD</a> to run image optimization on this server.', 'wp-optimizer'), 'https://www.php.net/manual/en/book.imagick.php', 'https://www.php.net/manual/en/book.image.php');
                            }
                            else {
                                echo sprintf(__('GD is available, but <a href="%s">Imagick</a> is recommended for broader image format support and better optimization results.', 'wp-optimizer'), 'https://www.php.net/manual/en/book.imagick.php');
                            }
                            ?>
                        </span>
                    </div>
                    <div class="wps-value">
                        <span class="wps-status-pill is-warning"><?php echo $hasImageEngine ? __('Recommended', 'wp-optimizer') : __('Required', 'wp-optimizer'); ?></span>
                    </div>
                </row>
            <?php endif; ?>

            <row class="wps-row">
                <?php echo Graphic::icon('image', 'wps-row-icon'); ?>
                <div class="wps-option">
                    <strong><?php _e('Optimize media library', 'wp-optimizer'); ?></strong>
                    <span class="wps-option-description">
                        <?php
                        if ($scheduled) {
                            echo sprintf(__('Optimization is scheduled for %s.', 'wp-optimizer'), wps_time('mysql', 0, $scheduled));
                        }
                        else {
                            _e('Runs silently in the background and processes the library according to the current Media Optimizer settings.', 'wp-optimizer');
                        }
                        ?>
                    </span>
                </div>
                <div class="wps-value wps-inline-actions">
                    <?php if ($isRunning): ?>
                        <span class="wps-status-pill is-info"><?php _e('Running', 'wp-optimizer'); ?></span>
                    <?php elseif ($scheduled || $active): ?>
                        <span class="wps-status-pill is-info"><?php _e('Scheduled', 'wp-optimizer'); ?></span>
                    <?php endif; ?>
                    <button class="wps wps-button wpopt-btn is-info"
                        <?php echo ($scheduled || $active) ? 'disabled' : '' ?>
                            data-wps="ajax-action" data-mod="media" data-action="start-ipc-posts"
                            data-nonce="<?php echo $nonce; ?>">
                        <?php echo __('Start', 'wp-optimizer') ?>
                    </button>
                    <button class="wps wps-button wpopt-btn is-info"
                        <?php echo ($scheduled || $active) ? '' : 'disabled' ?>
                            data-wps="ajax-action" data-mod="media" data-action="pause-ipc-posts"
                            data-nonce="<?php echo $nonce; ?>">
                        <?php echo __('Pause', 'wp-optimizer') ?>
                    </button>
                    <button class="wps wps-button wpopt-btn is-danger"
                        <?php echo $active ? 'disabled' : '' ?>
                            data-wps="ajax-action" data-mod="media" data-action="reset-ipc-posts"
                            data-nonce="<?php echo $nonce; ?>">
                        <?php echo __('Reset', 'wp-optimizer') ?>
                    </button>
                </div>
            </row>
        </block>
        <?php
        return (string)ob_get_clean();
    }

    /**
     * Render sub modules.
     *
     * @param bool $standalone Standalone.
     * @return void
     */
    public function render_sub_modules(bool $standalone = true): void
    {
        ?>
        <section class="wps-wrap wpopt-media-optimizer-page">
            <block class="wps">
                <?php
                echo Graphic::generateHTML_tabs_panels(array(
                        array(
                            'id'                => 'images-optimizer',
                            'panel-title'       => __('Images optimizer', 'wp-optimizer'),
                            'panel-description' => __('Compress, resize and process image attachments in the background.', 'wp-optimizer'),
                            'panel-icon'        => 'image',
                            'tab-icon'          => 'image',
                            'callback'          => array($this, 'render_imagesOptimizer_Panel')
                        ),
                        array(
                            'id'                => 'media-cleaner',
                            'panel-title'       => __('Media cleaner', 'wp-optimizer'),
                            'panel-description' => __('Find attachments that are no longer referenced and review them before removal.', 'wp-optimizer'),
                            'panel-icon'        => 'media-cleaner',
                            'tab-icon'          => 'media-cleaner',
                            'callback'          => array($this, 'render_mediaCleaner_Panel')
                        ),
                        array(
                            'id'                => 'stats',
                            'panel-title'       => __('Stats', 'wp-optimizer'),
                            'panel-description' => __('Track processed images and estimated space saved by optimization.', 'wp-optimizer'),
                            'panel-icon'        => 'chart',
                            'tab-icon'          => 'chart',
                            'callback'          => array($this, 'render_stats')
                        ),
                    )
                );
                ?>
            </block>
        </section>
        <?php
    }

    /**
     * Cron handler.
     *
     * @param array $args Args.
     * @return void
     */
    public function cron_handler($args = array()): void
    {
        $this->run_scan('optimization', true);
    }

    /**
     * Image Cleaner Processor Cron Job handler
     *
     * @param array $continuation Continuation.
     *
     * @return void
     */
    public function ipc_scanner_cron_handler($continuation = []): void
    {
        // Older queued events had no continuation argument and could start a new scan.
        $this->run_scan('optimization', false, $continuation === []);
    }

    /**
     * Render stats.
     *
     * @param array $args Args.
     * @return string
     */
    public function render_stats($args = array()): string
    {
        [$all_media_count, $optimized_images_count] = MediaStatistics::library_counts();
        [$size, $prev_size] = MediaStatistics::sizes(true);

        $saved_space = $prev_size ? min(round(($prev_size - $size) / $prev_size * 100, 2), 100) : 0;

        $processed_percentile = ($all_media_count and $optimized_images_count) ? min(round($optimized_images_count / $all_media_count * 100, 2), 100) : 0;
        $optimized_images_count = (int)$optimized_images_count;
        $all_media_count = (int)$all_media_count;
        $media_left_count = max(0, $all_media_count - $optimized_images_count);
        $saved_bytes = max(0, $prev_size - $size);
        $processed_progress = max(0, min((float)$processed_percentile, 100));
        $saved_progress = max(0, min((float)$saved_space, 100));
        $format_percent = static function (float $value): string {
            $precision = abs($value - round($value)) < 0.005 ? 0 : (abs(($value * 10) - round($value * 10)) < 0.005 ? 1 : 2);

            return number_format_i18n($value, $precision) . '%';
        };

        ob_start();
        ?>
        <section class="wpopt-media-stats">
            <div class="wpopt-media-stats-summary">
                <div class="wpopt-media-stats-summary-item">
                    <?php echo Graphic::icon('image', 'wpopt-media-stat-icon'); ?>
                    <div class="wpopt-media-stat-copy">
                        <strong><?php _e('Media optimized', 'wp-optimizer'); ?></strong>
                        <span class="wpopt-media-stat-value"><?php echo esc_html(number_format_i18n($optimized_images_count)); ?></span>
                    </div>
                </div>
                <div class="wpopt-media-stats-summary-item">
                    <?php echo Graphic::icon('box', 'wpopt-media-stat-icon'); ?>
                    <div class="wpopt-media-stat-copy">
                        <strong><?php _e('Left', 'wp-optimizer'); ?></strong>
                        <span class="wpopt-media-stat-value"><?php echo esc_html(number_format_i18n($media_left_count)); ?></span>
                    </div>
                </div>
            </div>

            <div class="wpopt-media-stats-grid">
                <article class="wpopt-media-stat-card">
                    <?php echo Graphic::icon('chart', 'wpopt-media-stat-icon is-green'); ?>
                    <div class="wpopt-media-stat-card-body">
                        <strong><?php _e('Processed media library', 'wp-optimizer'); ?></strong>
                        <div class="wpopt-media-progress-ring is-complete" style="--wpopt-media-progress: <?php echo esc_attr($processed_progress); ?>%;">
                            <span><?php echo esc_html($format_percent($processed_progress)); ?></span>
                        </div>
                        <p><?php echo $processed_progress >= 100 ? esc_html__('Your entire media library has been processed.', 'wp-optimizer') : esc_html(sprintf(__('%s of your media library has been processed.', 'wp-optimizer'), $format_percent($processed_progress))); ?></p>
                    </div>
                </article>

                <article class="wpopt-media-stat-card">
                    <?php echo Graphic::icon('database', 'wpopt-media-stat-icon'); ?>
                    <div class="wpopt-media-stat-card-body">
                        <strong><?php _e('Space freed up', 'wp-optimizer'); ?></strong>
                        <span class="wpopt-media-stat-value is-large"><?php echo esc_html(size_format($saved_bytes, 2)); ?></span>
                        <div class="wpopt-media-progress-ring" style="--wpopt-media-progress: <?php echo esc_attr($saved_progress); ?>%;">
                            <span><?php echo esc_html($format_percent($saved_progress)); ?></span>
                        </div>
                        <p><?php _e('Percentage of total savings capacity achieved.', 'wp-optimizer'); ?></p>
                    </div>
                </article>
            </div>

            <div class="wpopt-media-stats-reset">
                <?php echo Graphic::icon('repeat', 'wpopt-media-stat-icon'); ?>
                <div class="wpopt-media-stat-copy">
                    <strong><?php _e('Reset statistics', 'wp-optimizer'); ?></strong>
                    <span><?php _e('This will clear all statistics and start tracking again.', 'wp-optimizer'); ?></span>
                </div>
                <button class="wps wps-button wpopt-btn is-neutral"
                    <?php echo $this->status('optimization') === 'running' ? 'disabled' : '' ?>
                        data-wps="ajax-action" data-mod="media" data-action="reset-stats"
                        data-nonce="<?php echo wp_create_nonce('wpopt-ajax-nonce'); ?>">
                    <?php echo __('Reset', 'wp-optimizer') ?>
                </button>
            </div>
        </section>
        <?php

        return (string)ob_get_clean();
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
     * Initialize the component.
     *
     * @return void
     */
    public function init(): void
    {
        if (wp_doing_cron()) {
            $this->load_image_processor();
        }
        if (wp_doing_cron() || is_admin()) {
            add_action('init', [$this, 'recover_scans'], 10001);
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
            $this->group_setting_fields(
                $this->setting_field(__('Images optimization preferences', 'wp-optimizer'), false, 'separator'),
                $this->setting_field(__('Auto optimize uploads', 'wp-optimizer'), 'auto_optimize_uploads', 'link', ['value' => ['text' => __('set it here', 'wp-optimizer'), 'href' => wps_admin_route_url('wpopt', 'setting-cron')]]),
                $this->setting_field(__('Use Imagick (if installed)', 'wp-optimizer'), "use_imagick", "checkbox", ['default_value' => true]),
                $this->setting_field(__('Optimization intensity', 'wp-optimizer'), "quality", "range", [
                        'default_value' => 8,
                        'value'         => $this->quality_intensity_value(),
                        'classes'       => 'wpopt-optimization-intensity-range',
                        'props'         => [
                                'min'  => '0',
                                'max'  => '10',
                                'step' => '1',
                        ],
                ]),
                $this->setting_field(__('Keep all the EXIF data of your images', 'wp-optimizer'), "keep_exif", "checkbox", ['default_value' => false]),
                $this->setting_field(__('Resize larger images', 'wp-optimizer'), "resize_larger_images", "checkbox", ['default_value' => false]),
                $this->setting_field(__('max with (px)', 'wp-optimizer'), "resize_width_px", "number", ['default_value' => 2560, 'parent' => 'resize_larger_images']),
                $this->setting_field(__('max height (px)', 'wp-optimizer'), "resize_height_px", "number", ['default_value' => 1440, 'parent' => 'resize_larger_images']),
            ),

            $this->group_setting_fields(
                $this->setting_field(__('Formats', 'wp-optimizer'), false, 'separator'),
                $this->setting_field(__('Convert all images to new webp format', 'wp-optimizer'), "convert_to_webp", "checkbox", ['default_value' => false]),
                $this->setting_field(__('Convert images to AVIF', 'wp-optimizer'), "convert_to_avif", "checkbox", ['default_value' => false]),
                $this->setting_field(__('Optimize JPG/JPEG', 'wp-optimizer'), "format.jpg", "checkbox", ['default_value' => true]),
                $this->setting_field(__('Optimize PNG', 'wp-optimizer'), "format.png", "checkbox", ['default_value' => true]),
                $this->setting_field(__('Optimize GIF', 'wp-optimizer'), "format.gif", "checkbox", ['default_value' => true]),
                $this->setting_field(__('Optimize WEBP', 'wp-optimizer'), "format.webp", "checkbox", ['default_value' => true]),
                $this->setting_field(__('Optimize AVIF', 'wp-optimizer'), "format.avif", "checkbox", ['default_value' => true]),
                $this->setting_field(__('Optimize other formats (tiff, heic, bmp)', 'wp-optimizer'), "format.others", "checkbox", ['default_value' => false]),
            )
        );
    }

    /**
     * Quality intensity value.
     *
     * @return int
     */
    private function quality_intensity_value(): int
    {
        $quality = absint($this->option('quality', 8));

        if ($quality > 10) {
            return min(10, max(0, (int)round($quality / 10)));
        }

        return min(10, max(0, $quality));
    }

    /**
     * Infos.
     *
     * @return array
     */
    protected function infos(): array
    {
        return [
            'auto_optimize_uploads' => __("Automatically compresses and resizes images for faster loading, improving website performance.", 'wp-optimizer'),
            'use_imagick'           => __("A PHP extension for creating, modifying and manipulating images, it makes optimization faster.", 'wp-optimizer'),
            'convert_to_webp'       => __("WebP is a modern image format with superior compression efficiency, reducing file size and improving website performance.", 'wp-optimizer'),
            'convert_to_avif'       => __("Convert selected images to AVIF using the active image library. A successful conversion replaces the original; a failed conversion keeps it. When WebP and AVIF conversion are both enabled, AVIF takes priority.", 'wp-optimizer'),
        ];
    }
}
