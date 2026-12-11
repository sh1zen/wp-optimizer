<?php
/**
 * Page Test admin screen.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WP_Optimizer
 */

if (!defined('ABSPATH')) {
    exit;
}
?>
<section class="wps-wrap wpopt-shell wpopt-page-test-page">
    <div class="wpopt-page-test-stack">
        <div class="wpopt-page-test-head">
            <div>
                <h2><?php esc_html_e('Test a page', 'wp-optimizer'); ?></h2>
                <p><?php esc_html_e('Compare a measured request without WP Optimizer configuration against a warmed measured request using the current configuration. The first current-configuration scan is empty, then the diagnostic warmup collects slow queries and hooks before the final measurement.', 'wp-optimizer'); ?></p>
            </div>
            <span class="wpopt-page-test-badge"><?php esc_html_e('Live test', 'wp-optimizer'); ?></span>
        </div>

        <form class="wpopt-page-test-form" data-wpopt-page-test-form>
            <label class="screen-reader-text" for="wpopt-page-test-url"><?php esc_html_e('Page URL', 'wp-optimizer'); ?></label>
            <input id="wpopt-page-test-url" type="url" inputmode="url" placeholder="<?php echo esc_attr(home_url('/')); ?>" value="<?php echo esc_attr(home_url('/')); ?>" data-wpopt-page-test-url>
            <button type="submit" class="wps wps-button wpopt-btn is-info" data-wpopt-page-test-submit>
                <span class="wpopt-page-test-button-progress" aria-hidden="true"></span>
                <span class="dashicons dashicons-performance"></span>
                <span data-wpopt-page-test-button-text><?php esc_html_e('Test now', 'wp-optimizer'); ?></span>
            </button>
        </form>

        <div class="wpopt-page-test-status" data-wpopt-page-test-status aria-live="polite">
            <?php esc_html_e('Ready to test.', 'wp-optimizer'); ?>
        </div>

        <div class="wpopt-page-test-steps" data-wpopt-page-test-steps>
            <div class="wpopt-page-test-step" data-step="disabled">
                <span class="dashicons dashicons-hidden"></span>
                <strong><?php esc_html_e('Without WP Optimizer config', 'wp-optimizer'); ?></strong>
                <small><?php esc_html_e('Measured signed request with WP Optimizer modules bypassed for this load.', 'wp-optimizer'); ?></small>
                <div class="wpopt-page-test-step-metrics">
                    <span><b><?php esc_html_e('Request time', 'wp-optimizer'); ?></b><em data-wpopt-page-test-speed>--</em></span>
                    <span><b><?php esc_html_e('Memory', 'wp-optimizer'); ?></b><em data-wpopt-page-test-memory>--</em></span>
                </div>
            </div>
            <div class="wpopt-page-test-step" data-step="active_empty">
                <span class="dashicons dashicons-update"></span>
                <strong><?php esc_html_e('Current config empty scan', 'wp-optimizer'); ?></strong>
                <small><?php esc_html_e('Unmeasured request with the current configuration before diagnostic warmup.', 'wp-optimizer'); ?></small>
            </div>
            <div class="wpopt-page-test-step" data-step="warmup">
                <span class="dashicons dashicons-search"></span>
                <strong><?php esc_html_e('Current config diagnostic warmup', 'wp-optimizer'); ?></strong>
                <small><?php esc_html_e('Unmeasured request that scans slow queries, repeated queries, hooks and callbacks.', 'wp-optimizer'); ?></small>
            </div>
            <div class="wpopt-page-test-step" data-step="active">
                <span class="dashicons dashicons-chart-line"></span>
                <strong><?php esc_html_e('Current config measurement', 'wp-optimizer'); ?></strong>
                <small><?php esc_html_e('Measured request with the plugin active exactly as configured now.', 'wp-optimizer'); ?></small>
                <div class="wpopt-page-test-step-metrics">
                    <span><b><?php esc_html_e('Request time', 'wp-optimizer'); ?></b><em data-wpopt-page-test-speed>--</em></span>
                    <span><b><?php esc_html_e('Memory', 'wp-optimizer'); ?></b><em data-wpopt-page-test-memory>--</em></span>
                </div>
            </div>
        </div>

        <div class="wpopt-page-test-results" data-wpopt-page-test-results hidden>
            <div class="wpopt-page-test-result-summary" data-wpopt-page-test-summary hidden>
                <div class="wpopt-page-test-result-card" data-summary-card="speed">
                    <span class="dashicons dashicons-performance"></span>
                    <small><?php esc_html_e('Speed change', 'wp-optimizer'); ?></small>
                    <strong data-summary-value>--</strong>
                    <em data-summary-detail><?php esc_html_e('Current vs baseline', 'wp-optimizer'); ?></em>
                </div>
                <div class="wpopt-page-test-result-card" data-summary-card="ttfb">
                    <span class="dashicons dashicons-clock"></span>
                    <small><?php esc_html_e('TTFB change', 'wp-optimizer'); ?></small>
                    <strong data-summary-value>--</strong>
                    <em data-summary-detail><?php esc_html_e('Current vs baseline', 'wp-optimizer'); ?></em>
                </div>
                <div class="wpopt-page-test-result-card" data-summary-card="memory">
                    <span class="dashicons dashicons-database"></span>
                    <small><?php esc_html_e('Memory change', 'wp-optimizer'); ?></small>
                    <strong data-summary-value>--</strong>
                    <em data-summary-detail><?php esc_html_e('Current vs baseline', 'wp-optimizer'); ?></em>
                </div>
                <div class="wpopt-page-test-result-card" data-summary-card="size">
                    <span class="dashicons dashicons-media-code"></span>
                    <small><?php esc_html_e('Size change', 'wp-optimizer'); ?></small>
                    <strong data-summary-value>--</strong>
                    <em data-summary-detail><?php esc_html_e('Current vs baseline', 'wp-optimizer'); ?></em>
                </div>
            </div>
            <div class="wpopt-page-test-results-list" data-wpopt-page-test-result-body></div>
        </div>

        <div class="wpopt-page-test-diagnostics" data-wpopt-page-test-diagnostics hidden>
            <h3 class="wpopt-page-test-diagnostics-title"><?php esc_html_e('Optimization opportunities found during warmup', 'wp-optimizer'); ?></h3>

            <div class="wpopt-page-test-diagnostics-grid">
                <section class="wpopt-page-test-diagnostics-card" data-wpopt-page-test-diagnostics-hooks>
                    <h4><?php esc_html_e('Heavy hooks and callbacks', 'wp-optimizer'); ?></h4>
                    <div class="wpopt-page-test-diagnostics-content"></div>
                </section>
                <section class="wpopt-page-test-diagnostics-card" data-wpopt-page-test-diagnostics-queries>
                    <h4><?php esc_html_e('Slow queries', 'wp-optimizer'); ?></h4>
                    <div class="wpopt-page-test-diagnostics-content"></div>
                </section>
                <section class="wpopt-page-test-diagnostics-card" data-wpopt-page-test-diagnostics-duplicates>
                    <h4><?php esc_html_e('Repeated queries', 'wp-optimizer'); ?></h4>
                    <div class="wpopt-page-test-diagnostics-content"></div>
                </section>
            </div>
        </div>
    </div>
</section>
