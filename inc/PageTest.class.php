<?php
/**
 * Signed Page Test requests.
 *
 * @package WP_Optimizer
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 */

namespace WPOptimizer\core;

use WPS\core\UtilEnv;

/** Signed Page Test requests and their diagnostics. */
final class PageTest
{
    public const QUERY_ARGS = array(
        'wpopt_page_test' => true,
        'wpopt_page_test_expires' => true,
        'wpopt_page_test_run' => true,
        'wpopt_page_test_signature' => true,
    );

    /**
     * Current test mode.
     *
     * @var string
     */
    private static string $mode = '';

    /**
     * Register admin actions.
     *
     * @return void
     */
    public static function register_admin_actions(): void
    {
        add_action('wp_ajax_wpopt_page_test_prepare', array(self::class, 'ajax_prepare'));
        add_action('wp_ajax_wpopt_page_test_diagnostics', array(self::class, 'ajax_diagnostics'));
    }

    /** Set up the signed test request and report whether optimizer modules should load. */
    public static function setup_request(): bool
    {
        $mode = self::$mode = self::get_request_mode();

        if ('' !== $mode) {
            self::register_runtime_headers($mode);

            if ('warmup' === $mode) {
                self::register_warmup_diagnostics(self::get_run_id());
            }

            if ('disabled' === $mode) {
                add_action('send_headers', static function (): void {
                    header('X-WP-Optimizer-Test: disabled-modules');
                }, 0);

                return false;
            }
        }

        return true;
    }

    /**
     * Handle the prepare page test AJAX request.
     *
     * @return void
     */
    public static function ajax_prepare(): void
    {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array(
                'message' => __('You are not allowed to run this test.', 'wp-optimizer'),
            ), 403);
        }

        check_ajax_referer('wpopt-page-test', 'nonce');

        $raw_url = isset($_POST['url']) ? (string)wp_unslash($_POST['url']) : '';
        $url = self::normalize_url($raw_url);

        if (!$url) {
            wp_send_json_error(array(
                'message' => __('Enter a valid URL from this WordPress site.', 'wp-optimizer'),
            ), 400);
        }

        $expires = time() + 5 * MINUTE_IN_SECONDS;
        $run_id = wp_generate_uuid4();

        wp_send_json_success(array(
            'url'          => $url,
            'disabled_url' => self::build_test_url($url, 'disabled', $expires, $run_id),
            'warmup_url'   => self::build_test_url($url, 'warmup', $expires, $run_id),
            'active_url'   => self::build_test_url($url, 'active', $expires, $run_id),
            'run_id'       => $run_id,
            'expires'      => $expires,
        ));
    }

    /**
     * Handle the page test diagnostics AJAX request.
     *
     * @return void
     */
    public static function ajax_diagnostics(): void
    {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array(
                'message' => __('You are not allowed to read this test report.', 'wp-optimizer'),
            ), 403);
        }

        check_ajax_referer('wpopt-page-test', 'nonce');

        $run_id = isset($_POST['run_id']) ? sanitize_text_field(wp_unslash($_POST['run_id'])) : '';

        if (!self::is_valid_run_id($run_id)) {
            wp_send_json_error(array(
                'message' => __('Invalid page test report id.', 'wp-optimizer'),
            ), 400);
        }

        $diagnostics = get_transient(self::diagnostics_key($run_id));

        if (!is_array($diagnostics)) {
            wp_send_json_success(array(
                'ready' => false,
            ));
        }

        wp_send_json_success(array(
            'ready'       => true,
            'diagnostics' => $diagnostics,
        ));
    }

    /**
     * Build test url.
     *
     * @param string $url Url.
     * @param string $mode Mode.
     * @param int    $expires Expires.
     * @param string $run_id Run id.
     * @return string
     */
    private static function build_test_url(string $url, string $mode, int $expires, string $run_id): string
    {
        $test_url = add_query_arg(array(
            'wpopt_page_test'         => $mode,
            'wpopt_page_test_expires' => $expires,
            'wpopt_page_test_run'     => $run_id,
        ), $url);
        $signature = self::signature(self::signature_subject($test_url), $expires);

        return esc_url_raw(add_query_arg('wpopt_page_test_signature', $signature, $test_url));
    }

    /**
     * Normalize url.
     *
     * @param string $url Url.
     * @return string
     */
    private static function normalize_url(string $url): string
    {
        $url = trim($url);

        if ('' === $url) {
            return '';
        }

        if (strpos($url, '//') === 0) {
            $url = (is_ssl() ? 'https:' : 'http:') . $url;
        }
        elseif (!preg_match('#^https?://#i', $url)) {
            $url = home_url('/' . ltrim($url, '/'));
        }

        $parts = wp_parse_url($url);

        if (!is_array($parts) || empty($parts['host'])) {
            return '';
        }

        $scheme = strtolower((string)($parts['scheme'] ?? ''));

        if (!in_array($scheme, array('http', 'https'), true)) {
            return '';
        }

        $allowed_hosts = array_filter(array_map('strtolower', array(
            (string)wp_parse_url(home_url(), PHP_URL_HOST),
            (string)wp_parse_url(site_url(), PHP_URL_HOST),
            isset($_SERVER['HTTP_HOST']) ? preg_replace('/:\d+$/', '', strtolower((string)wp_unslash($_SERVER['HTTP_HOST']))) : '',
        )));
        $allowed_hosts = array_values(array_unique($allowed_hosts));

        if (!in_array(strtolower((string)$parts['host']), $allowed_hosts, true)) {
            return '';
        }

        $port = isset($parts['port']) ? ':' . absint($parts['port']) : '';
        $path = isset($parts['path']) && '' !== $parts['path'] ? $parts['path'] : '/';
        $query = isset($parts['query']) && '' !== $parts['query'] ? '?' . $parts['query'] : '';

        return esc_url_raw($scheme . '://' . $parts['host'] . $port . $path . $query);
    }

    /**
     * Get request mode.
     *
     * @return string
     */
    private static function get_request_mode(): string
    {
        foreach (array_keys(self::QUERY_ARGS) as $key) {
            if (isset($_GET[$key]) && !is_string($_GET[$key])) {
                return '';
            }
        }
        $mode = isset($_GET['wpopt_page_test']) ? sanitize_key((string)wp_unslash($_GET['wpopt_page_test'])) : '';

        if (!in_array($mode, array('disabled', 'warmup', 'active'), true)) {
            return '';
        }

        $expires = isset($_GET['wpopt_page_test_expires']) ? absint($_GET['wpopt_page_test_expires']) : 0;
        $signature = isset($_GET['wpopt_page_test_signature']) ? sanitize_text_field(wp_unslash($_GET['wpopt_page_test_signature'])) : '';

        if ($expires < time() || '' === $signature) {
            return '';
        }

        $subject = self::signature_subject(self::current_url());
        $expected = self::signature($subject, $expires);

        return hash_equals($expected, $signature) ? $mode : '';
    }

    /** Allow frontend engines to recognize the signed optimized phases. */
    public static function is_optimized_request(): bool
    {
        return 'warmup' === self::$mode || 'active' === self::$mode;
    }

    /**
     * Get run id.
     *
     * @return string
     */
    private static function get_run_id(): string
    {
        $run_id = isset($_GET['wpopt_page_test_run']) ? sanitize_text_field(wp_unslash($_GET['wpopt_page_test_run'])) : '';

        return self::is_valid_run_id($run_id) ? $run_id : '';
    }

    /**
     * Is valid run id.
     *
     * @param string $run_id Run id.
     * @return bool
     */
    private static function is_valid_run_id(string $run_id): bool
    {
        return (bool)preg_match('/^[a-f0-9-]{32,40}$/i', $run_id);
    }

    /**
     * Diagnostics key.
     *
     * @param string $run_id Run id.
     * @return string
     */
    private static function diagnostics_key(string $run_id): string
    {
        return 'wpopt_page_test_diag_' . md5($run_id);
    }

    /**
     * Register runtime headers.
     *
     * @param string $mode Mode.
     * @return void
     */
    private static function register_runtime_headers(string $mode): void
    {
        if (!function_exists('header_register_callback')) {
            return;
        }

        header_register_callback(static function () use ($mode): void {
            if (headers_sent()) {
                return;
            }

            header('X-WP-Optimizer-Test-Mode: ' . $mode);
            header('X-WP-Optimizer-Memory-Usage: ' . memory_get_usage(true));
            header('X-WP-Optimizer-Memory-Peak: ' . memory_get_peak_usage(true));
        });
    }

    /**
     * Register warmup diagnostics.
     *
     * @param string $run_id Run id.
     * @return void
     */
    private static function register_warmup_diagnostics(string $run_id): void
    {
        if ('' === $run_id) {
            return;
        }

        global $wpdb;

        if (isset($wpdb) && is_object($wpdb) && property_exists($wpdb, 'save_queries')) {
            $wpdb->save_queries = true;
        }

        $hook_samples = array();
        $hook_starts = array();
        $hooks = array(
            'plugins_loaded',
            'setup_theme',
            'after_setup_theme',
            'init',
            'wp_loaded',
            'parse_request',
            'send_headers',
            'parse_query',
            'pre_get_posts',
            'wp',
            'template_redirect',
            'wp_head',
            'loop_start',
            'the_post',
            'loop_end',
            'wp_footer',
        );

        foreach ($hooks as $hook_name) {
            add_action($hook_name, static function () use (&$hook_starts, $hook_name): void {
                $hook_starts[$hook_name] = array(
                    'time'   => microtime(true),
                    'memory' => memory_get_usage(true),
                );
            }, -999999, 0);

            add_action($hook_name, static function () use (&$hook_starts, &$hook_samples, $hook_name): void {
                if (empty($hook_starts[$hook_name])) {
                    return;
                }

                $started = $hook_starts[$hook_name];
                $duration_ms = max(0, round((microtime(true) - (float)$started['time']) * 1000, 3));
                $memory_delta = memory_get_usage(true) - (int)$started['memory'];

                $hook_samples[] = array(
                    'hook'           => $hook_name,
                    'duration_ms'    => $duration_ms,
                    'memory_delta'   => $memory_delta,
                    'callback_count' => self::count_hook_callbacks($hook_name),
                    'callbacks'      => self::sample_hook_callbacks($hook_name, 5),
                );
            }, 999999, 0);
        }

        add_action('shutdown', static function () use ($run_id, &$hook_samples): void {
            self::store_diagnostics($run_id, $hook_samples);
        }, PHP_INT_MAX, 0);
    }

    /**
     * Store diagnostics.
     *
     * @param string $run_id Run id.
     * @param array  $hook_samples Hook samples.
     * @return void
     */
    private static function store_diagnostics(string $run_id, array $hook_samples): void
    {
        global $wpdb;

        $queries = isset($wpdb->queries) && is_array($wpdb->queries) ? $wpdb->queries : array();
        $slow_queries = self::extract_slow_queries($queries);
        $duplicate_queries = self::extract_duplicate_queries($queries);
        $hook_samples = self::normalize_hook_samples($hook_samples);

        set_transient(self::diagnostics_key($run_id), array(
            'created_at'        => wps_time('mysql'),
            'total_queries'     => count($queries),
            'slow_queries'      => $slow_queries,
            'duplicate_queries' => $duplicate_queries,
            'hooks'             => $hook_samples,
            'suggestions'       => self::build_suggestions($slow_queries, $duplicate_queries, $hook_samples, count($queries)),
            'runtime'           => array(
                'memory_peak' => memory_get_peak_usage(true),
                'memory_used' => memory_get_usage(true),
            ),
        ), 10 * MINUTE_IN_SECONDS);
    }

    /**
     * Extract slow queries.
     *
     * @param array $queries Queries.
     * @return array
     */
    private static function extract_slow_queries(array $queries): array
    {
        $rows = array();

        foreach ($queries as $query) {
            if (!is_array($query) || !isset($query[0], $query[1])) {
                continue;
            }

            $rows[] = array(
                'sql'       => self::trim_sample_text((string)$query[0], 260),
                'time_ms'   => round((float)$query[1] * 1000, 3),
                'caller'    => self::trim_sample_text((string)($query[2] ?? ''), 180),
            );
        }

        usort($rows, static function (array $a, array $b): int {
            return $b['time_ms'] <=> $a['time_ms'];
        });

        return array_slice($rows, 0, 8);
    }

    /**
     * Extract duplicate queries.
     *
     * @param array $queries Queries.
     * @return array
     */
    private static function extract_duplicate_queries(array $queries): array
    {
        $groups = array();

        foreach ($queries as $query) {
            if (!is_array($query) || !isset($query[0], $query[1])) {
                continue;
            }

            $signature = self::normalize_query_signature((string)$query[0]);

            if (!isset($groups[$signature])) {
                $groups[$signature] = array(
                    'query'    => self::trim_sample_text((string)$query[0], 220),
                    'count'    => 0,
                    'time_ms'  => 0,
                );
            }

            $groups[$signature]['count']++;
            $groups[$signature]['time_ms'] += (float)$query[1] * 1000;
        }

        $groups = array_filter($groups, static function (array $group): bool {
            return $group['count'] > 1;
        });

        usort($groups, static function (array $a, array $b): int {
            if ($a['count'] === $b['count']) {
                return $b['time_ms'] <=> $a['time_ms'];
            }

            return $b['count'] <=> $a['count'];
        });

        foreach ($groups as &$group) {
            $group['time_ms'] = round((float)$group['time_ms'], 3);
        }
        unset($group);

        return array_slice(array_values($groups), 0, 6);
    }

    /**
     * Normalize hook samples.
     *
     * @param array $hook_samples Hook samples.
     * @return array
     */
    private static function normalize_hook_samples(array $hook_samples): array
    {
        usort($hook_samples, static function (array $a, array $b): int {
            return $b['duration_ms'] <=> $a['duration_ms'];
        });

        return array_slice($hook_samples, 0, 10);
    }

    /**
     * Build suggestions.
     *
     * @param array $slow_queries Slow queries.
     * @param array $duplicate_queries Duplicate queries.
     * @param array $hooks Hooks.
     * @param int   $total_queries Total queries.
     * @return array
     */
    private static function build_suggestions(array $slow_queries, array $duplicate_queries, array $hooks, int $total_queries): array
    {
        $suggestions = array();

        if (!empty($slow_queries)) {
            $suggestions[] = array(
                'type'  => 'query',
                'title' => __('Review slow database queries', 'wp-optimizer'),
                'text'  => sprintf(__('The warmup request recorded %s slow query samples. Check the callers and add indexes, caching, or reduce repeated lookups where possible.', 'wp-optimizer'), number_format_i18n(count($slow_queries))),
            );
        }

        if (!empty($duplicate_queries)) {
            $suggestions[] = array(
                'type'  => 'duplicates',
                'title' => __('Reduce repeated queries', 'wp-optimizer'),
                'text'  => __('Repeated SQL signatures were detected during warmup. Object/query caching or moving repeated lookups outside loops can reduce this cost.', 'wp-optimizer'),
            );
        }

        if ($total_queries > 100) {
            $suggestions[] = array(
                'type'  => 'queries',
                'title' => __('High query count', 'wp-optimizer'),
                'text'  => sprintf(__('The warmup request executed %s queries. Review autoloaded options, widgets, page builders and template loops.', 'wp-optimizer'), number_format_i18n($total_queries)),
            );
        }

        if (!empty($hooks)) {
            $suggestions[] = array(
                'type'  => 'callbacks',
                'title' => __('Inspect heavy hooks and callbacks', 'wp-optimizer'),
                'text'  => __('The hooks below consumed the most warmup time. Disable unused modules/plugins or move expensive callbacks behind stricter conditions.', 'wp-optimizer'),
            );
        }

        return array_slice($suggestions, 0, 6);
    }

    /**
     * Normalize query signature.
     *
     * @param string $query Query.
     * @return string
     */
    private static function normalize_query_signature(string $query): string
    {
        $query = preg_replace("/'[^']*'/", '?', $query);
        $query = preg_replace('/"[^"]*"/', '?', (string)$query);
        $query = preg_replace('/\b\d+\b/', '?', (string)$query);
        $query = preg_replace('/\s+/', ' ', (string)$query);

        return strtolower(trim((string)$query));
    }

    /**
     * Trim sample text.
     *
     * @param string $text Text.
     * @param int    $limit Limit.
     * @return string
     */
    private static function trim_sample_text(string $text, int $limit): string
    {
        $text = trim(preg_replace('/\s+/', ' ', $text));

        if (strlen($text) <= $limit) {
            return $text;
        }

        return substr($text, 0, max(0, $limit - 3)) . '...';
    }

    /**
     * Count hook callbacks.
     *
     * @param string $hook_name Hook name.
     * @return int
     */
    private static function count_hook_callbacks(string $hook_name): int
    {
        global $wp_filter;

        if (empty($wp_filter[$hook_name]) || !is_object($wp_filter[$hook_name]) || !property_exists($wp_filter[$hook_name], 'callbacks')) {
            return 0;
        }

        $count = 0;

        foreach ((array)$wp_filter[$hook_name]->callbacks as $priority => $callbacks) {
            if (in_array((int)$priority, array(-999999, 999999), true)) {
                continue;
            }

            $count += is_array($callbacks) ? count($callbacks) : 0;
        }

        return $count;
    }

    /**
     * Sample hook callbacks.
     *
     * @param string $hook_name Hook name.
     * @param int    $limit Limit.
     * @return array
     */
    private static function sample_hook_callbacks(string $hook_name, int $limit): array
    {
        global $wp_filter;

        if (empty($wp_filter[$hook_name]) || !is_object($wp_filter[$hook_name]) || !property_exists($wp_filter[$hook_name], 'callbacks')) {
            return array();
        }

        $samples = array();

        foreach ((array)$wp_filter[$hook_name]->callbacks as $priority => $callbacks) {
            if (in_array((int)$priority, array(-999999, 999999), true)) {
                continue;
            }

            foreach ((array)$callbacks as $callback) {
                $samples[] = 'p' . (string)$priority . ': ' . self::callback_label($callback['function'] ?? null);

                if (count($samples) >= $limit) {
                    return $samples;
                }
            }
        }

        return $samples;
    }

    /**
     * Callback label.
     *
     * @param mixed $callback Callback.
     * @return string
     */
    private static function callback_label($callback): string
    {
        if (is_string($callback)) {
            return $callback;
        }

        if (is_array($callback)) {
            $owner = $callback[0] ?? '';
            $method = (string)($callback[1] ?? '');

            if (is_object($owner)) {
                return get_class($owner) . '::' . $method;
            }

            return (string)$owner . '::' . $method;
        }

        if ($callback instanceof \Closure) {
            return 'Closure';
        }

        return 'Callback';
    }

    /**
     * Current url.
     *
     * @return string
     */
    private static function current_url(): string
    {
        $host = isset($_SERVER['HTTP_HOST']) ? (string)wp_unslash($_SERVER['HTTP_HOST']) : (string)wp_parse_url(home_url(), PHP_URL_HOST);
        $request_uri = isset($_SERVER['REQUEST_URI']) ? (string)wp_unslash($_SERVER['REQUEST_URI']) : '/';

        return (is_ssl() ? 'https://' : 'http://') . $host . $request_uri;
    }

    /**
     * Signature subject.
     *
     * @param string $url Url.
     * @return string
     */
    private static function signature_subject(string $url): string
    {
        $unsigned_url = remove_query_arg('wpopt_page_test_signature', $url);
        $parts = wp_parse_url($unsigned_url);

        if (!is_array($parts)) {
            return '/';
        }

        $path = isset($parts['path']) && '' !== $parts['path'] ? $parts['path'] : '/';
        $query_args = array();

        if (!empty($parts['query'])) {
            parse_str((string)$parts['query'], $query_args);
            ksort($query_args);
        }

        return $path . (empty($query_args) ? '' : '?' . http_build_query($query_args, '', '&', PHP_QUERY_RFC3986));
    }

    /**
     * Signature.
     *
     * @param string $subject Subject.
     * @param int    $expires Expires.
     * @return string
     */
    private static function signature(string $subject, int $expires): string
    {
        return hash_hmac('sha256', $expires . '|' . $subject, wp_salt('auth'));
    }

    /** Use the request marker for the PHP page-cache bypass. */
    public static function bypasses_static_cache(): bool
    {
        return isset($_GET['wpopt_page_test'])
            && sanitize_key((string)wp_unslash($_GET['wpopt_page_test'])) === 'disabled';
    }

    /**
     * Render.
     *
     * @return void
     */
    public static function render(): void
    {
        $script = UtilEnv::resolve_asset(WPOPT_ABSPATH, 'assets/page-test.js', wps_core()->online);
        wp_enqueue_script('wpopt_page_test', $script['url'], array('jquery'), $script['version'] ?: WPOPT_VERSION, true);

        wp_localize_script('wpopt_page_test', 'wpoptPageTest', array(
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce'   => wp_create_nonce('wpopt-page-test'),
            'homeUrl' => home_url('/'),
            'scanPauseMs' => 250,
            'labels'  => array(
                'preparing'     => __('Preparing signed test URL...', 'wp-optimizer'),
                'baseline'      => __('Measuring without WP Optimizer configuration...', 'wp-optimizer'),
                'activeEmpty'   => __('Scanning current WP Optimizer configuration without diagnostics...', 'wp-optimizer'),
                'warmup'        => __('Warming up current WP Optimizer configuration...', 'wp-optimizer'),
                'active'        => __('Measuring with current WP Optimizer configuration...', 'wp-optimizer'),
                'complete'      => __('Test complete.', 'wp-optimizer'),
                'failed'        => __('The test could not be completed.', 'wp-optimizer'),
                'running'       => __('Running', 'wp-optimizer'),
                'done'          => __('Done', 'wp-optimizer'),
                'failedStatus'  => __('Failed', 'wp-optimizer'),
                'notAvailable'  => __('N/A', 'wp-optimizer'),
                'sameSiteError' => __('Enter a valid URL from this WordPress site.', 'wp-optimizer'),
                'prepareFailed' => __('Could not prepare the test. Reload this admin page and try again.', 'wp-optimizer'),
                'networkFailed' => __('%1$s: request failed. Check the connection and try again.', 'wp-optimizer'),
                'httpFailed' => __('%1$s failed (HTTP %2$s). No comparison was produced.', 'wp-optimizer'),
                'invalidResponse' => __('%1$s: the signed test response could not be verified. Check redirects or caching and try again.', 'wp-optimizer'),
                'pass'          => __('Pass', 'wp-optimizer'),
                'status'        => __('Status', 'wp-optimizer'),
                'total'         => __('Total', 'wp-optimizer'),
                'ttfb'          => __('TTFB', 'wp-optimizer'),
                'cache'         => __('Cache', 'wp-optimizer'),
                'memory'        => __('Memory', 'wp-optimizer'),
                'size'          => __('Size', 'wp-optimizer'),
                'baselineValue' => __('Baseline', 'wp-optimizer'),
                'speedChange'   => __('Speed change', 'wp-optimizer'),
                'ttfbChange'    => __('TTFB change', 'wp-optimizer'),
                'memoryChange'  => __('Memory change', 'wp-optimizer'),
                'sizeChange'    => __('Size change', 'wp-optimizer'),
                'currentVsBase' => __('Current vs baseline', 'wp-optimizer'),
                'diagnosticsEmpty'      => __('No actionable warmup diagnostics were captured for this run.', 'wp-optimizer'),
                'heavyHooks'            => __('Heavy hooks and callbacks', 'wp-optimizer'),
                'slowQueries'           => __('Slow queries', 'wp-optimizer'),
                'repeatedQueries'       => __('Repeated queries', 'wp-optimizer'),
                'callbacks'             => __('Callbacks', 'wp-optimizer'),
                'callbackSamples'       => __('Callback samples', 'wp-optimizer'),
                'time'                  => __('Time', 'wp-optimizer'),
                'count'                 => __('Count', 'wp-optimizer'),
                'caller'                => __('Caller', 'wp-optimizer'),
                'query'                 => __('Query', 'wp-optimizer'),
            ),
        ));

        require WPOPT_ADMIN . 'page-test.php';
    }
}
