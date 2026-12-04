<?php
/**
 * Staticcache runtime.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2024.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

namespace WPOptimizer\modules\supporters;

use WPS\core\Disk;
use WPS\core\Rewriter;
use WPS\core\Settings;
use WPS\core\Storage;

require_once __DIR__ . '/staticcache_direct.class.php';

/**
 * Static cache class.
 */
class StaticCache extends Cache_Dispatcher
{
    // fix child invoking.
    /**
     * Instance.
     *
     * @var Cache_Dispatcher|null
     */
    protected static ?Cache_Dispatcher $_Instance;

    private const DEFAULT_USER_SCOPE = 'not_logged_in';
    private const USER_SCOPES = array('both', 'logged_in', 'not_logged_in');
    private const STATUS_CACHE_GROUPS = array('2xx', '3xx', '4xx', '5xx');
    private const DEFAULT_STATUS_CACHE_POLICY = array('2xx', '4xx', '5xx');
    private const QUERY_ARG_EXCLUSIONS = array(
        'preview',
        's',
        'wpopt_page_test',
        'wpopt_page_test_expires',
        'wpopt_page_test_run',
        'wpopt_page_test_signature',
    );

    /**
     * Static rule id.
     *
     * @var string
     */
    private string $static_rule_id = '';
    /**
     * Static request path.
     *
     * @var string
     */
    private string $static_request_path = '';
    /**
     * Bypass reason.
     *
     * @var string
     */
    private string $bypass_reason = '';
    /**
     * Admin request context.
     *
     * @var bool
     */
    private bool $admin_request_context = false;
    /**
     * Request policy.
     *
     * @var CacheRequestPolicy|null
     */
    private ?CacheRequestPolicy $request_policy = null;
    /**
     * Snapshot expires at.
     *
     * @var int|null
     */
    private ?int $snapshot_expires_at = null;

    /** Page and index publication are ordered before the rendered response leaves PHP. */
    private static function snapshots(): Storage
    {
        static $storage;
        return $storage ?? ($storage = new Storage('wpopt', true, false));
    }

    /**
     * Get cache group.
     *
     * @return string
     */
    protected static function get_cache_group(): string
    {
        return "cache/static";
    }

    /** Static page dependency rows share the static index namespace. */
    protected static function get_index_namespace(): string
    {
        return 'static';
    }

    /**
     * Get static cache group.
     *
     * @return string
     */
    public static function get_static_cache_group(): string
    {
        return static::get_cache_group();
    }

    /**
     * Get storage size.
     *
     * @return int
     */
    public static function get_storage_size(): int
    {
        $storage = wps('wpopt')->storage;
        $cache_group = static::get_cache_group();
        $storage_size = method_exists($storage, 'get_size_bytes')
            ? (int)$storage->get_size_bytes($cache_group)
            : (method_exists($storage, 'get_path') ? Disk::calc_size($storage->get_path($cache_group)) : 0);

        return $storage_size + StaticCacheDirectAccess::get_index_size();
    }

    /**
     * Get storage file count.
     *
     * @return int
     */
    public static function get_storage_file_count(): int
    {
        $storage = wps('wpopt')->storage;
        $cache_group = static::get_cache_group();
        $path = method_exists($storage, 'get_path') ? $storage->get_path($cache_group) : '';

        return Disk::count_files($path) + StaticCacheDirectAccess::get_index_file_count();
    }

    /**
     * Flush.
     *
     * @param bool $lifetime Lifetime.
     * @param int  $blog_id Blog id.
     * @return void
     */
    public static function flush($lifetime = false, $blog_id = 0): void
    {
        parent::flush($lifetime, $blog_id);

        if ($lifetime) {
            StaticCacheDirectAccess::clear_expired_index((int)$blog_id, is_numeric($lifetime) ? (int)$lifetime : (int)wps_timestr2seconds($lifetime));
        }
        else {
            StaticCacheRules::clear_all_entries('static', (int)$blog_id);
            StaticCacheDirectAccess::clear_index((int)$blog_id);
        }
    }

    /**
     * Cache handler.
     *
     * @param \WP_Query $wp_query Wp query.
     * @return void
     */
    public function cache_handler(\WP_Query $wp_query)
    {
        if ($this->admin_request_context || is_admin()) {
            return;
        }

        if (!$wp_query->is_main_query()) {
            return;
        }

        $this->check_cacheability($wp_query);

        $this->static_request_path = Rewriter::getInstance()->get_request_path();
        $this->cache_key = $this->generate_key($this->static_request_path . $this->get_query_cache_fragment() . $wp_query->query_vars_hash . $this->get_user_cache_fragment());

        $this->maybe_render_cache();
    }

    /**
     * Admin cache handler.
     *
     * @return void
     */
    public function admin_cache_handler(): void
    {
        $this->admin_request_context = true;
        $this->check_admin_cacheability();

        $this->static_request_path = $this->get_admin_request_path();
        $this->cache_key = $this->generate_key($this->static_request_path . $this->get_admin_query_cache_fragment() . $this->get_user_cache_fragment());

        $this->maybe_render_cache();
    }

    /**
     * Check cacheability.
     *
     * @param \WP_Query $wp_query Wp query.
     * @return void
     */
    private function check_cacheability(\WP_Query $wp_query)
    {
        $this->is_cacheable = true;
        $this->bypass_reason = '';

        $automatic_bypass_reason = $this->request_policy()->automatic_bypass_reason();
        if ('' !== $automatic_bypass_reason) {
            $this->mark_not_cacheable($automatic_bypass_reason);
            return;
        }

        $this->check_rule_cacheability();
        if (!$this->is_cacheable) {
            $this->is_cacheable = (bool)apply_filters('wpopt_allow_static_cache', false, $wp_query);
            return;
        }

        $this->check_common_cacheability();

        if ($this->is_cacheable && (($this->admin_requests_are_disabled() && $wp_query->is_admin) or is_login() or $wp_query->is_robots or $wp_query->is_feed or $wp_query->is_comment_feed or $wp_query->is_preview)) {
            $this->mark_not_cacheable('wp_context');
        }
        elseif ($this->is_cacheable && (wp_doing_ajax() or wp_doing_cron())) {
            $this->mark_not_cacheable('ajax_or_cron');
        }
        elseif ($this->is_cacheable && ($wp_query->is_search || isset($_GET['preview']) || isset($_GET['s']))) {
            $this->mark_not_cacheable('search_or_preview');
        }

        $this->is_cacheable = apply_filters('wpopt_allow_static_cache', $this->is_cacheable, $wp_query);
    }

    /**
     * Check admin cacheability.
     *
     * @return void
     */
    private function check_admin_cacheability(): void
    {
        $this->is_cacheable = true;
        $this->bypass_reason = '';

        $automatic_bypass_reason = $this->request_policy()->automatic_bypass_reason();
        if ('' !== $automatic_bypass_reason) {
            $this->mark_not_cacheable($automatic_bypass_reason);
            return;
        }

        if ($this->admin_requests_are_disabled()) {
            $this->mark_not_cacheable('admin_disabled');
        }
        else {
            $this->check_common_cacheability();
        }

        if ($this->is_cacheable && (wp_doing_ajax() or wp_doing_cron() or is_login())) {
            $this->mark_not_cacheable('ajax_cron_or_login');
        }
        elseif ($this->is_cacheable && (isset($_GET['preview']) || isset($_GET['s']))) {
            $this->mark_not_cacheable('search_or_preview');
        }

        $this->is_cacheable = apply_filters('wpopt_allow_static_admin_cache', $this->is_cacheable, $this);
    }

    /**
     * Check common cacheability.
     *
     * @return void
     */
    private function check_common_cacheability(): void
    {
        $user_scope = $this->get_user_scope();
        $is_logged_in = is_user_logged_in();

        if ($this->request_is_page_test_disabled()) {
            $this->mark_not_cacheable('page_test_disabled');
        }
        elseif ($this->request_policy()->has_no_cache_cookie(true)) {
            $this->mark_not_cacheable('cookies');
        }
        elseif ($this->request_policy()->user_agent_is_excluded()) {
            $this->mark_not_cacheable('user_agent');
        }
        elseif ('logged_in' === $user_scope && !$is_logged_in) {
            $this->mark_not_cacheable('requires_logged_in');
        }
        elseif ('not_logged_in' === $user_scope && $is_logged_in) {
            $this->mark_not_cacheable('requires_logged_out');
        }
        elseif (defined('DONOTCACHEPAGE') || (defined("WPOPT_DISABLE_CACHE") and WPOPT_DISABLE_CACHE)) {
            $this->mark_not_cacheable('constant');
        }
        elseif (($_SERVER["REQUEST_METHOD"] ?? 'GET') !== 'GET') {
            $this->mark_not_cacheable('method');
        }
    }

    /**
     * Mark not cacheable.
     *
     * @param string $reason Reason.
     * @return void
     */
    private function mark_not_cacheable(string $reason): void
    {
        $this->is_cacheable = false;
        $this->bypass_reason = $reason;
    }

    /**
     * Get user cache fragment.
     *
     * @return string
     */
    private function get_user_cache_fragment(): string
    {
        if (!is_user_logged_in()) {
            return '';
        }

        return '|user:' . get_current_user_id();
    }

    /**
     * Admin requests are disabled.
     *
     * @return bool
     */
    private function admin_requests_are_disabled(): bool
    {
        return (bool)Settings::get_option($this->options, 'disable_admin_cache', true);
    }

    /**
     * Get user scope.
     *
     * @return string
     */
    private function get_user_scope(): string
    {
        $scope = isset($this->options['user_scope']) && is_scalar($this->options['user_scope'])
            ? sanitize_key((string)$this->options['user_scope'])
            : '';
        if (in_array($scope, self::USER_SCOPES, true)) {
            return $scope;
        }

        return self::DEFAULT_USER_SCOPE;
    }

    /**
     * Request is page test disabled.
     *
     * @return bool
     */
    private function request_is_page_test_disabled(): bool
    {
        return isset($_GET['wpopt_page_test'])
            && sanitize_key((string)wp_unslash($_GET['wpopt_page_test'])) === 'disabled';
    }

    /**
     * Request policy.
     *
     * @return CacheRequestPolicy
     */
    private function request_policy(): CacheRequestPolicy
    {
        if (!$this->request_policy) {
            $this->request_policy = new CacheRequestPolicy($this->options);
        }

        return $this->request_policy;
    }

    /**
     * Get query cache fragment.
     *
     * @return string
     */
    private function get_query_cache_fragment(): string
    {
        if (empty($this->options['cache_query_args'])) {
            return '';
        }

        return '|' . CacheRequestPolicy::normalized_query_string(self::QUERY_ARG_EXCLUSIONS);
    }

    /**
     * Get admin query cache fragment.
     *
     * @return string
     */
    private function get_admin_query_cache_fragment(): string
    {
        $query_string = CacheRequestPolicy::normalized_query_string(self::QUERY_ARG_EXCLUSIONS);

        return '' === $query_string ? '' : '|admin-query:' . $query_string;
    }

    /**
     * Get admin request path.
     *
     * @return string
     */
    private function get_admin_request_path(): string
    {
        return CacheRequestPolicy::normalize_request_path() ?: 'wp-admin';
    }

    /**
     * Check rule cacheability.
     *
     * @return void
     */
    private function check_rule_cacheability(): void
    {
        $this->static_rule_id = '';

        $result = $this->request_policy()->rule_cacheability(Rewriter::getInstance()->get_request_path());
        $this->static_rule_id = (string)$result['rule_id'];

        if (!$result['cacheable']) {
            $this->mark_not_cacheable((string)$result['reason']);
        }
    }

    /**
     * Maybe render cache.
     *
     * @return void
     */
    private function maybe_render_cache()
    {
        if (!$this->is_cacheable) {
            return;
        }

        if ($data = self::snapshots()->load($this->cache_key, self::get_cache_group(), false, 0, $this->snapshot_expires_at)) {
            wps('wps')->services->get('html_output_buffer')->serve_cached_html();
            // Complete delivery before WordPress shutdown and hit maintenance run.
            register_shutdown_function([$this, 'persist_cached_hit']);
            $this->send_debug_header('HIT');
            echo $this->prepare_cached_output($data);
            $this->finish_cached_response();
            exit();
        }

        if (!empty($this->options['direct_access_enabled'])) {
            StaticCacheDirectAccess::prune_request_index(
                $this->static_request_path,
                $this->get_static_direct_query_string(),
                self::get_cache_group(),
                $this->options
            );
        }
        StaticCacheRules::record_miss($this->static_rule_id);
    }

    /** Detach supported servers, or flush the cached body on other SAPIs. */
    private function finish_cached_response(): void
    {
        ignore_user_abort(true);
        if (function_exists('session_status') && session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
        elseif (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
        }
        else {
            // Other SAPIs can flush the body but cannot guarantee detachment.
            // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedWhile -- The loop condition does the work: it flushes every open buffer.
            while (ob_get_level() > 0 && ob_end_flush()) {
            }
            flush();
        }
    }

    /** Persist exact hit statistics and repair the direct index during shutdown. */
    public function persist_cached_hit(): void
    {
        StaticCacheRules::record_hit($this->static_rule_id);
        $this->record_static_direct_index();
    }

    /**
     * Cache buffer.
     *
     * @param mixed $buffer Buffer.
     * @return mixed
     */
    public function cache_buffer($buffer)
    {
        if (!$this->is_cacheable) {
            $this->send_debug_header('BYPASS', $this->bypass_reason ?: 'not_cacheable');
            return $buffer;
        }

        if ($this->response_status_is_cacheable()) {
            $payload = $this->create_cache_payload($buffer);

            if ('' !== $payload['body'] || $this->payload_has_location_header($payload)) {
                if (self::snapshots()->set($payload, $this->cache_key, self::get_cache_group(), $this->lifetime, true)) {
                    $this->snapshot_expires_at = time() + $this->lifetime;
                    $this->send_debug_header('STORE');
                    $this->record_static_direct_index();
                    StaticCacheRules::record_write($this->static_rule_id, $this->cache_key, $this->static_request_path, strlen($buffer));
                }
                else {
                    $this->send_debug_header('BYPASS', 'storage');
                }
            }
            else {
                $this->send_debug_header('BYPASS', 'empty_body');
            }
        }
        else {
            $this->send_debug_header('BYPASS', 'status_policy');
        }

        return $buffer;
    }

    /**
     * Record static direct index.
     *
     * @return void
     */
    private function record_static_direct_index(): void
    {
        StaticCacheDirectAccess::record(
            $this->static_request_path,
            $this->get_static_direct_query_string(),
            $this->cache_key,
            static::get_cache_group(),
            $this->options,
            $this->snapshot_expires_at ?? 0
        );
    }

    /**
     * Get static direct query string.
     *
     * @return string
     */
    private function get_static_direct_query_string(): string
    {
        if (empty($this->options['cache_query_args'])) {
            return '';
        }

        return CacheRequestPolicy::normalized_query_string(self::QUERY_ARG_EXCLUSIONS);
    }

    /**
     * Send debug header.
     *
     * @param string $status Status.
     * @param string $reason Reason.
     * @return void
     */
    private function send_debug_header(string $status, string $reason = ''): void
    {
        if (headers_sent()) {
            return;
        }

        $value = '' === $reason ? $status : "{$status}; reason={$reason}";
        header("X-WPOpt-Static-Cache: {$value}", true);
    }

    /**
     * Prepare cached output.
     *
     * @param mixed $data Data.
     * @return string
     */
    private function prepare_cached_output($data): string
    {
        if (!is_array($data)) {
            return (string)$data;
        }

        $status = isset($data['status']) ? absint($data['status']) : 200;
        if ($status >= 100 && $status <= 599 && !headers_sent()) {
            status_header($status);
        }

        if (!headers_sent() && !empty($data['headers']) && is_array($data['headers'])) {
            foreach ($data['headers'] as $header) {
                if (is_string($header) && $this->header_is_cacheable($header)) {
                    header($header, true);
                }
            }
        }

        return (string)($data['body'] ?? '');
    }

    /**
     * Create cache payload.
     *
     * @param string $buffer Buffer.
     * @return array
     */
    private function create_cache_payload(string $buffer): array
    {
        return array(
            'body' => $buffer,
            'status' => $this->get_current_response_status(),
            'headers' => $this->get_cacheable_response_headers(),
        );
    }

    /**
     * Get cacheable response headers.
     *
     * @return array
     */
    private function get_cacheable_response_headers(): array
    {
        if (!function_exists('headers_list')) {
            return array();
        }

        return array_values(array_filter(headers_list(), function ($header): bool {
            return is_string($header) && $this->header_is_cacheable($header);
        }));
    }

    /**
     * Header is cacheable.
     *
     * @param string $header Header.
     * @return bool
     */
    private function header_is_cacheable(string $header): bool
    {
        $header_name = strtolower(trim(strtok($header, ':') ?: ''));
        $allowed_headers = array(
            'content-type',
            'location',
            'x-robots-tag',
        );

        return in_array($header_name, $allowed_headers, true);
    }

    /**
     * Payload has location header.
     *
     * @param array $payload Payload.
     * @return bool
     */
    private function payload_has_location_header(array $payload): bool
    {
        foreach ((array)($payload['headers'] ?? array()) as $header) {
            if (is_string($header) && strtolower(trim(strtok($header, ':') ?: '')) === 'location') {
                return true;
            }
        }

        return false;
    }

    /**
     * Response status is cacheable.
     *
     * @return bool
     */
    private function response_status_is_cacheable(): bool
    {
        $policy = $this->get_status_cache_policy();
        if (empty($policy)) {
            return false;
        }

        return in_array($this->get_current_response_status_group(), $policy, true);
    }

    /**
     * Get current response status group.
     *
     * @return string
     */
    private function get_current_response_status_group(): string
    {
        $status = $this->get_current_response_status();

        return (int)floor($status / 100) . 'xx';
    }

    /**
     * Get current response status.
     *
     * @return int
     */
    private function get_current_response_status(): int
    {
        $status = function_exists('http_response_code') ? (int)http_response_code() : 200;

        if ($status < 100 || $status > 599) {
            return 200;
        }

        return $status;
    }

    /**
     * Get status cache policy.
     *
     * @return array
     */
    private function get_status_cache_policy(): array
    {
        $policy = Settings::get_option($this->options, 'status_cache_policy', $this->default_status_cache_policy());
        if (!is_array($policy)) {
            return $this->default_status_cache_policy();
        }

        return array_values(array_intersect(self::STATUS_CACHE_GROUPS, array_map('strval', $policy)));
    }

    /**
     * Default status cache policy.
     *
     * @return array
     */
    private function default_status_cache_policy(): array
    {
        return self::DEFAULT_STATUS_CACHE_POLICY;
    }

    /**
     * Launcher.
     *
     * @return void
     */
    protected function launcher()
    {
        // reset cacheability to ensure if correctly set by parse_query action.
        $this->is_cacheable = false;

        wps('wps')->services->get('html_output_buffer')->register('wpopt-static-cache', [$this, 'cache_buffer'], PHP_INT_MAX, true);

        if (is_admin() && !wp_doing_ajax()) {
            $this->admin_cache_handler();
        }

        add_action("parse_query", [$this, "cache_handler"], 100, 1);
    }
}
