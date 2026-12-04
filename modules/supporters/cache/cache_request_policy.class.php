<?php
/**
 * Cache request policy.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2024.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

namespace WPOptimizer\modules\supporters;

use WPS\core\Settings;
use WPS\core\StringHelper;
use WPOptimizer\core\Compatibility;

/**
 * Cache request policy class.
 */
class CacheRequestPolicy
{
    /**
     * Options.
     *
     * @var array
     */
    private array $options;

    /**
     * Set up the instance.
     *
     * @param array $options Options.
     */
    public function __construct(array $options)
    {
        $this->options = $options;
    }

    /**
     * Rule cacheability.
     *
     * @param string $request_path Request path.
     * @return array
     */
    public function rule_cacheability(string $request_path): array
    {
        return StaticCacheRules::cacheability(
            (array)Settings::get_option($this->options, 'rules', []),
            $request_path,
            (bool)Settings::get_option($this->options, 'cache_include_rules_only', false)
        );
    }

    /**
     * Check whether it has no cache cookie.
     *
     * @param bool $default_enabled Default enabled.
     * @return bool
     */
    public function has_no_cache_cookie(bool $default_enabled = false): bool
    {
        if (!(bool)Settings::get_option($this->options, 'no_cache_cookies_enabled', $default_enabled)) {
            return false;
        }

        if (empty($_COOKIE) || !is_array($_COOKIE)) {
            return false;
        }

        $patterns = Settings::get_option($this->options, 'no_cache_cookies', array());
        if (empty($patterns) || !is_array($patterns)) {
            return true;
        }

        $patterns = array_filter($patterns);
        foreach (array_keys($_COOKIE) as $cookie_name) {
            foreach ($patterns as $pattern) {
                if ($this->pattern_matches((string)$pattern, (string)$cookie_name)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * User agent is excluded.
     *
     * @return bool
     */
    public function user_agent_is_excluded(): bool
    {
        if (!(bool)Settings::get_option($this->options, 'user_agent_exclusions_enabled', false)) {
            return false;
        }

        $patterns = Settings::get_option($this->options, 'user_agent_exclusions', array());
        if (empty($patterns) || !is_array($patterns)) {
            return false;
        }

        $user_agent = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
        if ('' === $user_agent) {
            return false;
        }

        foreach (array_filter($patterns) as $pattern) {
            if ($this->pattern_matches((string)$pattern, $user_agent)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Automatic bypass reason.
     *
     * @return string
     */
    public function automatic_bypass_reason(): string
    {
        return Compatibility::cache_bypass_reason();
    }

    /**
     * Normalize request path.
     *
     * @return string
     */
    public static function normalize_request_path(): string
    {
        $path = parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        $path = rawurldecode((string)($path ?: '/'));
        $path = preg_replace('#/+#', '/', $path);

        if (function_exists('home_url')) {
            $site_path = parse_url(home_url('/'), PHP_URL_PATH);
            $site_path = '/' . trim((string)$site_path, '/');

            if ('/' !== $site_path && (0 === stripos($path, $site_path . '/') || 0 === strcasecmp($path, $site_path))) {
                $path = substr($path, strlen($site_path));
            }
        }

        return trim((string)$path, '/');
    }

    /**
     * Normalized query string.
     *
     * @param array $excluded_keys Excluded keys.
     * @return string
     */
    public static function normalized_query_string(array $excluded_keys = array()): string
    {
        if (empty($_GET) || !is_array($_GET)) {
            return '';
        }

        $args = function_exists('wp_unslash') ? wp_unslash($_GET) : $_GET;

        foreach ($excluded_keys as $key) {
            unset($args[$key]);
        }

        if (empty($args)) {
            return '';
        }

        ksort($args);

        return http_build_query($args, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Pattern matches text.
     *
     * @param string $pattern Pattern.
     * @param string $value Value.
     * @return bool
     */
    public static function pattern_matches_text(string $pattern, string $value): bool
    {
        $pattern = trim($pattern);
        if ('' === $pattern) {
            return false;
        }

        if (StringHelper::str_is_valid_regex($pattern)) {
            set_error_handler(static function () {
            }, E_WARNING);
            $matched = preg_match($pattern, $value) === 1;
            restore_error_handler();

            return $matched;
        }

        return stripos($value, $pattern) !== false;
    }

    /**
     * Pattern matches.
     *
     * @param string $pattern Pattern.
     * @param string $value Value.
     * @return bool
     */
    private function pattern_matches(string $pattern, string $value): bool
    {
        if (!empty($this->options['plain_text_patterns_only'])) {
            $pattern = trim($pattern);

            return '' !== $pattern && false !== stripos($value, $pattern);
        }

        return self::pattern_matches_text($pattern, $value);
    }
}
