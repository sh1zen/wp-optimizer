<?php
/**
 * Frontend assets.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

namespace WPOptimizer\modules\supporters;

use WPS\core\UtilEnv;
use WPS\core\StringHelper;
use WPOptimizer\core\PageTest;

/** Shared asset policy for WP Optimizer's frontend engines. */
final class FrontendAssets
{
    /**
     * Boot.
     *
     * @return void
     */
    public static function boot(): void
    {
        // WordPress fires deleted_post for attachments after the database delete succeeds.
        foreach (array('attachment_updated', 'switch_theme', 'upgrader_process_complete', 'edited_term', 'deleted_term', 'trashed_post', 'deleted_post') as $hook) {
            add_action($hook, array(self::class, 'invalidate_content'), 30, 0);
        }
        // Shared blocks, templates, navigation and styles affect pages beyond the saved post.
        foreach (array('wp_block', 'wp_template', 'wp_template_part', 'wp_global_styles', 'wp_navigation', 'nav_menu_item') as $type) {
            add_action('save_post_' . $type, static function ($id) {
                if (!wp_is_post_revision($id) && !wp_is_post_autosave($id)) { self::invalidate_content(); }
            }, 30, 1);
        }
        add_action('wp_ajax_wps_lcp_measure', array(LcpImages::class, 'receive'));
        add_action('wp_ajax_nopriv_wps_lcp_measure', array(LcpImages::class, 'receive'));
    }

    /** Keep page-cache invalidation active for content changes on all configurations. */
    public static function invalidate_content(): void
    {
        $wpopt = wps('wpopt');
        if ($wpopt->moduleHandler->module_is_active('pagespeed')
            && ($wpopt->settings->get('pagespeed.remove_unused_css', false)
                || $wpopt->settings->get('pagespeed.auto_preload_largest_image', false))) {
            self::invalidate();
            return;
        }
        do_action('wps_frontend_assets_invalidated');
    }

    /**
     * Invalidate.
     *
     * @return void
     */
    public static function invalidate(): void
    {
        update_option('wps_frontend_revision', wp_generate_uuid4(), false);
        do_action('wps_frontend_assets_invalidated');
    }

    /**
     * Revision.
     *
     * @return string
     */
    public static function revision(): string
    {
        return (string)get_option('wps_frontend_revision', '1');
    }

    /**
     * Watch settings.
     *
     * @param string $option Option.
     * @param array  $sections Sections.
     * @return void
     */
    public static function watch_settings(string $option, array $sections): void
    {
        add_action('update_option_' . $option, static function ($old, $new) use ($sections) {
            foreach ($sections as $section) {
                if (($old[$section] ?? array()) !== ($new[$section] ?? array())) { self::invalidate(); break; }
            }
        }, 30, 2);
    }

    /**
     * Page.
     *
     * @return string
     */
    public static function page(): string
    {
        // Personalized/query-string pages never share a generated result.
        $uri = wp_unslash($_SERVER['REQUEST_URI'] ?? '/');
        if (PageTest::is_optimized_request()) {
            $uri = remove_query_arg(array_keys(PageTest::QUERY_ARGS), $uri);
        }
        return self::absolute($uri, home_url('/'));
    }

    /**
     * Eligible.
     *
     * @return bool
     */
    public static function eligible(): bool
    {
        return !is_admin() && !is_user_logged_in() && !is_preview() && !is_feed()
            && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
            && !is_404() && (empty($_GET) || (PageTest::is_optimized_request()
                && !array_diff_key($_GET, PageTest::QUERY_ARGS)));
    }

    /**
     * Rules.
     *
     * @param mixed $value Value.
     * @return array
     */
    public static function rules($value): array
    {
        return array_values(array_filter(array_map('trim', is_array($value) ? $value : preg_split('/[\r\n]+/', (string)$value))));
    }

    /**
     * Matches.
     *
     * @param string $value Value.
     * @param mixed  $rules Rules.
     * @return bool
     */
    public static function matches(string $value, $rules): bool
    {
        return StringHelper::contains_any($value, self::rules($rules));
    }

    /**
     * Absolute.
     *
     * @param string $url Url.
     * @param string $base Base.
     * @return string
     */
    public static function absolute(string $url, string $base): string
    {
        $url = html_entity_decode(trim($url), ENT_QUOTES, 'UTF-8');
        if ('' === $url || preg_match('~^(data|javascript|blob):~i', $url)) { return ''; }
        $absolute = esc_url_raw(\WP_Http::make_absolute_url($url, $base), array('http', 'https'));
        return preg_replace_callback('/[^\x21-\x7E]/u', static function ($m) { return rawurlencode($m[0]); }, $absolute) ?? '';
    }

    /**
     * No network fetching, traversal or mapping remote URLs to local files.
     *
     * @param string $url Url.
     */
    public static function local(string $url): string
    {
        $site = wp_parse_url(site_url('/'));
        $parts = wp_parse_url($url);
        if (!$parts || strtolower($parts['host'] ?? '') !== strtolower($site['host'] ?? '')
            || ($parts['port'] ?? null) !== ($site['port'] ?? null)
            || !in_array($parts['scheme'] ?? '', array('http', 'https'), true)) { return ''; }
        $base = rtrim($site['path'] ?? '/', '/') . '/';
        $path = rawurldecode($parts['path'] ?? '');
        if (strpos($path, $base) !== 0 || strpos($path, "\0") !== false) { return ''; }
        $root = realpath(ABSPATH);
        $file = realpath(ABSPATH . substr($path, strlen($base)));
        return $file && is_file($file) && strpos(wp_normalize_path($file), rtrim(wp_normalize_path($root), '/') . '/') === 0 ? $file : '';
    }

    /**
     * Fingerprint a local asset without opening its contents.
     *
     * @param string $file File.
     */
    public static function file_signature(string $file): ?array
    {
        clearstatcache(true, $file);
        $stat = @stat($file);
        if (false === $stat) { return null; }

        return array('file' => $file, 'size' => $stat['size'],
            'version' => hash('sha256', wp_json_encode(array(
                $file, $stat['size'], $stat['mtime'], $stat['ctime'], $stat['ino'], $stat['dev'],
            ))));
    }

    /**
     * Keep local version checks independent of the object-cache backend.
     *
     * @param string $url Url.
     */
    public static function version(string $url): string
    {
        $file = self::local($url);
        if (!$file) { return $url . ':remote'; }
        return $url . ':' . (self::file_signature($file)['version'] ?? 'unavailable');
    }

    /**
     * Runtime.
     *
     * @param string $name Name.
     * @return string
     */
    public static function runtime(string $name): string
    {
        $file = WPOPT_ABSPATH . 'assets/' . $name;
        $version = self::file_signature($file)['version'] ?? WPOPT_VERSION;
        return add_query_arg('ver', substr($version, 0, 12), UtilEnv::path_to_url($file, true));
    }

    /**
     * Inline runtime.
     *
     * @param string $name Name.
     * @param string $id Id.
     * @return string
     */
    public static function inline_runtime(string $name, string $id): string
    {
        // WordPress applies the same nonce/attribute filters used by native inline scripts.
        $file = WPOPT_ABSPATH . 'assets/' . $name;
        return is_readable($file) ? wp_get_inline_script_tag(file_get_contents($file), array('id' => $id)) : '';
    }

    /**
     * Head.
     *
     * @param string $html Html.
     * @param string $markup Markup.
     * @return string
     */
    public static function head(string $html, string $markup): string
    {
        // Early in the head, ahead of stylesheet/script discovery.
        return preg_replace_callback('~<head\b[^>]*>~i', static function ($m) use ($markup) { return $m[0] . "\n" . $markup; }, $html, 1);
    }

    /**
     * Diagnostic.
     *
     * @param string $feature Feature.
     * @param array  $data Data.
     * @return void
     */
    public static function diagnostic(string $feature, array $data): void
    {
        // Persist a sample only when details change, at most once a minute per feature.
        $key = 'wps_frontend_diagnostic_' . $feature;
        $previous = get_transient($key);
        $now = time();
        if (!is_array($previous) || (($previous['details'] ?? null) !== $data && (int)($previous['time'] ?? 0) <= $now - MINUTE_IN_SECONDS)) {
            set_transient($key, array('page' => self::page(), 'time' => $now, 'details' => $data), DAY_IN_SECONDS);
        }
        do_action('wps_frontend_diagnostic', $feature, $data);
    }
}
