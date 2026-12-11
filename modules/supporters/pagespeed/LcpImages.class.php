<?php
/**
 * Lcp images.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

namespace WPOptimizer\modules\supporters;

/** Per-page image priority, lazy loading and LCP learning for PageSpeed. */
final class LcpImages
{
    /**
     * Coordinate a server-owned image manifest, learned candidates and lazy loading.
     *
     * @param string $html Html.
     *
     * @param bool   $learn Learn.
     *
     * @param bool   $lazy Lazy.
     *
     * @param array  $exclusions Exclusions.
     */
    public static function transform(string $html, bool $learn, bool $lazy, array $exclusions = array()): string
    {
        if (!class_exists('WP_HTML_Tag_Processor')) { return $html; }
        foreach (array('images', 'classes', 'urls') as $rule) { $exclusions[$rule] = FrontendAssets::rules($exclusions[$rule] ?? array()); }
        $page = FrontendAssets::page();
        $images = $sources = $owners = $known = array();
        $key = '';
        if ($learn) {
            $revision = FrontendAssets::revision();
            $markup = hash('sha256', $html);
            $memo_key = 'wps_lcp_discovery_' . hash('sha256', wp_json_encode(array($page, $revision, $exclusions)));
            $memo = get_transient($memo_key);
            if (($memo['markup'] ?? '') === $markup) {
                $key = $memo['key'];
                $known = get_transient('wps_lcp_' . $key);
                foreach ($memo['versions'] as $url => $version) {
                    if (FrontendAssets::version($url) !== $version) {
                        $key = '';
                        break;
                    }
                }
            }
            if ('' === $key) {
                $memo = self::discover($html, $page, $revision, $exclusions);
                $memo['markup'] = $markup;
                $memo['key'] = $key = hash('sha256', $page . wp_json_encode($memo['fingerprint'])
                    . wp_json_encode($memo['versions']) . wp_json_encode($exclusions) . $revision);
                if ($memo['cacheable']) {
                    unset($memo['fingerprint'], $memo['cacheable']);
                    set_transient($memo_key, $memo, DAY_IN_SECONDS);
                }
                $known = get_transient('wps_lcp_' . $key);
            }
            $images = $memo['images'];
            $sources = $memo['sources'];
            $owners = $memo['owners'];
            $known = is_array($known) ? $known : array();
        }
        $hints = ''; $mainUrls = array(); $mainImages = array();
        foreach ($known as $viewport => $url) {
            if (!isset($images[$url]) || !in_array($viewport, array('mobile', 'desktop'), true)) { continue; }
            $mainUrls[] = $url;
            foreach ($owners[$url] ?? array() as $owner) { $mainImages[$owner] = true; }
            $media = 'mobile' === $viewport ? '(max-width: 767px)' : '(min-width: 768px)';
            if (!empty($sources[$url]['media'])) {
                // Complex media lists cannot safely be intersected; retain original discovery instead.
                if (strpos($sources[$url]['media'], ',') !== false || preg_match('/\bnot\b/i', $sources[$url]['media'])) { continue; }
                $media = $sources[$url]['media'] . ' and ' . $media;
            }
            $hint = '<link rel="preload" as="image" fetchpriority="high" href="' . esc_url($url) . '" media="' . esc_attr($media) . '"';
            if (!empty($sources[$url]['type'])) { $hint .= ' type="' . esc_attr($sources[$url]['type']) . '"'; }
            foreach (array('crossorigin', 'referrerpolicy') as $attribute) {
                if (isset($sources[$url][$attribute])) {
                    $hint .= ' ' . $attribute . '="' . esc_attr(is_string($sources[$url][$attribute]) ? $sources[$url][$attribute] : '') . '"';
                }
            }
            // Only the measured picture source's responsive set participates, never other art directions.
            if (!empty($sources[$url]['set'])) {
                $hint .= ' imagesrcset="' . esc_attr($sources[$url]['set']) . '" imagesizes="' . esc_attr($sources[$url]['sizes'] ?: '100vw') . '"';
            }
            $hints .= $hint . ' data-wps-lcp="' . $viewport . '">';
        }
        $edit = new \WP_HTML_Tag_Processor($html);
        $index = 0; $pictureExcluded = false;
        while ($edit->next_tag(array('tag_closers' => 'visit'))) {
            if ($edit->get_tag() === 'PICTURE') {
                $pictureExcluded = !$edit->is_tag_closer() && (
                    FrontendAssets::matches((string)$edit->get_attribute('id'), $exclusions['images'] ?? array())
                    || FrontendAssets::matches((string)$edit->get_attribute('class'), $exclusions['classes'] ?? array()));
            }
            if ($edit->get_tag() !== 'IMG' || $edit->is_tag_closer()) { continue; }
            $index++;
            $src = FrontendAssets::absolute((string)$edit->get_attribute('src'), $page);
            $set = (string)$edit->get_attribute('srcset');
            $main = strtolower((string)$edit->get_attribute('fetchpriority')) === 'high'
                || $edit->get_attribute('data-wps-lcp') !== null || isset($mainImages[$index]);
            foreach ($mainUrls as $url) {
                if ($url === $src || strpos($set, $url) !== false || strpos($set, wp_parse_url($url, PHP_URL_PATH) ?: $url) !== false) { $main = true; }
            }
            $exclude = $pictureExcluded || FrontendAssets::matches($src . ' ' . $set, $exclusions['urls'] ?? array())
                || FrontendAssets::matches((string)$edit->get_attribute('id'), $exclusions['images'] ?? array())
                || FrontendAssets::matches((string)$edit->get_attribute('class'), $exclusions['classes'] ?? array());
            if ($main || $exclude) {
                $edit->set_attribute('loading', 'eager');
                if ($main) { $edit->set_attribute('fetchpriority', 'high'); }
            } elseif ($lazy && $edit->get_attribute('loading') === null) { $edit->set_attribute('loading', 'lazy'); }
        }
        $html = $edit->get_updated_html();
        if ($learn && $images && FrontendAssets::eligible()) {
            // Cached pages carry a signed, expiring manifest, not an anonymous unrestricted write API.
            $expires = time() + 7 * DAY_IN_SECONDS;
            set_transient('wps_lcp_manifest_' . $key, array('urls' => $images, 'revision' => $revision, 'page' => $page), 8 * DAY_IN_SECONDS);
            $config = array('endpoint' => admin_url('admin-ajax.php'), 'key' => $key, 'expires' => $expires,
                'token' => hash_hmac('sha256', $key . ':' . $expires, wp_salt('auth')), 'exclusions' => $exclusions);
            $hints .= '<script id="wps-lcp-config" type="application/json">' . wp_json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP) . '</script>';
            // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript -- Early head hint for a measurement script; it must be emitted with the preload tags.
            $hints .= '<script defer src="' . esc_url(FrontendAssets::runtime('lcp-images.js')) . '"></script>';
        }
        if ($learn) { FrontendAssets::diagnostic('lcp', array('preloads' => $known, 'manifest_images' => count($images), 'revision' => $key)); }
        return FrontendAssets::head($html, $hints);
    }

    /**
     * Discover responsive images, their owning tags and declared backgrounds.
     *
     * @param string $html Html.
     *
     * @param string $page Page.
     *
     * @param string $revision Revision.
     *
     * @param array  $exclusions Exclusions.
     */
    private static function discover(string $html, string $page, string $revision, array $exclusions): array
    {
        $scan = new \WP_HTML_Tag_Processor($html);
        $images = array(); $sources = array(); $versions = array(); $fingerprint = array(); $owners = array();
        $picture = array(); $pictureExcluded = false; $index = 0;
        $cacheable = true;
        while ($scan->next_tag(array('tag_closers' => 'visit'))) {
            $tag = $scan->get_tag();
            if ('PICTURE' === $tag) {
                $picture = array();
                $pictureExcluded = !$scan->is_tag_closer() && (
                    FrontendAssets::matches((string)$scan->get_attribute('id'), $exclusions['images'] ?? array())
                    || FrontendAssets::matches((string)$scan->get_attribute('class'), $exclusions['classes'] ?? array()));
                $fingerprint[] = array('PICTURE', $pictureExcluded);
            }
            if ($scan->is_tag_closer()) { continue; }
            if (in_array($tag, array('IMG', 'SOURCE'), true)) {
                if ('IMG' === $tag) { $index++; }
                $src = (string)$scan->get_attribute('src');
                $set = (string)$scan->get_attribute('srcset');
                $id = (string)$scan->get_attribute('id');
                $class = (string)$scan->get_attribute('class');
                $fingerprint[] = array($tag, $src, $set, $id, $class, $scan->get_attribute('media'), $scan->get_attribute('sizes'),
                    $scan->get_attribute('type'), $scan->get_attribute('crossorigin'), $scan->get_attribute('referrerpolicy'));
                if ($pictureExcluded || FrontendAssets::matches($src . ' ' . $set, $exclusions['urls'] ?? array())
                    || FrontendAssets::matches($id, $exclusions['images'] ?? array())
                    || FrontendAssets::matches($class, $exclusions['classes'] ?? array())) {
                    if ('IMG' === $tag) { foreach ($picture as $url) { unset($images[$url], $sources[$url]); } }
                    continue;
                }
                $urls = array($src);
                foreach (explode(',', $set) as $candidate) { $urls[] = preg_split('/\s+/', trim($candidate))[0]; }
                foreach (array_filter($urls) as $url) {
                    $url = FrontendAssets::absolute($url, $page);
                    if ('' !== $url) {
                        $images[$url] = true;
                        if (!isset($sources[$url]) || 'SOURCE' === $tag) {
                            $sources[$url] = array('set' => $set, 'sizes' => (string)$scan->get_attribute('sizes'), 'tag' => $tag,
                                'media' => (string)$scan->get_attribute('media'), 'type' => (string)$scan->get_attribute('type'),
                                'crossorigin' => $scan->get_attribute('crossorigin'), 'referrerpolicy' => $scan->get_attribute('referrerpolicy'));
                        }
                        $versions[$url] ??= FrontendAssets::version($url);
                        if ('SOURCE' === $tag) { $picture[] = $url; }
                        else { $owners[$url][] = $index; }
                    }
                }
                if ('IMG' === $tag) {
                    foreach ($picture as $url) {
                        $owners[$url][] = $index;
                        if (empty($sources[$url]['sizes'])) { $sources[$url]['sizes'] = (string)$scan->get_attribute('sizes'); }
                        $sources[$url]['crossorigin'] = $scan->get_attribute('crossorigin');
                        $sources[$url]['referrerpolicy'] = $scan->get_attribute('referrerpolicy');
                    }
                }
            }
            // Include declared background resources, without accepting arbitrary client URLs.
            $css = (string)$scan->get_attribute('style');
            $base = $page;
            $backgrounds = array();
            if ('LINK' === $tag && 'stylesheet' === strtolower((string)$scan->get_attribute('rel'))) {
                $base = FrontendAssets::absolute((string)$scan->get_attribute('href'), $page);
                $file = FrontendAssets::local($base);
                $signature = $file ? FrontendAssets::file_signature($file) : null;
                $versions[$base] = $base . ':' . ($signature['version'] ?? ($file ? 'unavailable' : 'remote'));
                if (null !== $signature && $signature['size'] < 1048576) {
                    $urls = self::stylesheet_urls($signature, $revision);
                    $cacheable = $cacheable && null !== $urls;
                    $backgrounds = $urls ?? array();
                }
            }
            if ('STYLE' === $tag) { $css .= $scan->get_modifiable_text(); }
            foreach (array_merge(self::css_urls($css), $backgrounds) as $url) {
                $url = FrontendAssets::absolute($url, $base);
                if (preg_match('~\.(avif|webp|png|jpe?g|gif|svg)(\?|$)~i', $url)
                    && !FrontendAssets::matches($url, $exclusions['urls'] ?? array())) {
                    $images[$url] = true; $versions[$url] ??= FrontendAssets::version($url);
                }
            }
        }
        return compact('images', 'sources', 'owners', 'versions', 'fingerprint', 'cacheable');
    }

    /**
     * Cache extracted URLs across pages and ordinary WordPress requests.
     *
     * @param array  $signature Signature.
     *
     * @param string $revision Revision.
     */
    private static function stylesheet_urls(array $signature, string $revision): ?array
    {
        $file = $signature['file'];
        $key = 'wps_lcp_css_' . hash('sha256', $file);
        $version = $signature['version'] . ':' . $revision;
        $cached = get_transient($key);
        if (($cached['version'] ?? '') === $version) { return $cached['urls']; }

        $css = @file_get_contents($file, false, null, 0, 1048576);
        if (false === $css || strlen($css) !== $signature['size'] || FrontendAssets::file_signature($file) !== $signature) {
            return null;
        }
        $urls = self::css_urls($css);
        set_transient($key, array('version' => $version, 'urls' => $urls), DAY_IN_SECONDS);
        return $urls;
    }

    /**
     * Extract URL references without changing CSS rules.
     *
     * @param string $css Css.
     */
    private static function css_urls(string $css): array
    {
        if ('' === $css) { return array(); }
        preg_match_all('~url\(\s*["\']?([^"\')]+)~i', $css, $matches);
        return $matches[1];
    }

    /**
     * Receive.
     *
     * @return void
     */
    public static function receive(): void
    {
        foreach (array('key', 'expires', 'token', 'viewport', 'url') as $field) {
            if (!isset($_POST[$field]) || !is_scalar($_POST[$field]) || strlen((string)$_POST[$field]) > 4096) {
                wp_send_json_error('Invalid measurement fields', 400);
            }
        }
        $key = (string)($_POST['key'] ?? ''); $expiry = (int)($_POST['expires'] ?? 0);
        $token = (string)($_POST['token'] ?? '');
        $viewport = (string)($_POST['viewport'] ?? '');
        $url = FrontendAssets::absolute(wp_unslash($_POST['url'] ?? ''), home_url('/'));
        $manifest = preg_match('/^[a-f0-9]{64}$/', $key) ? get_transient('wps_lcp_manifest_' . $key) : false;
        if (!$manifest || $expiry < time() || $expiry > time() + 8 * DAY_IN_SECONDS
            || !hash_equals(hash_hmac('sha256', $key . ':' . $expiry, wp_salt('auth')), $token)
            || FrontendAssets::revision() !== $manifest['revision'] || !isset($manifest['urls'][$url])
            || !in_array($viewport, array('mobile', 'desktop'), true)) { wp_send_json_error('Invalid or expired measurement', 403); }
        $known = get_transient('wps_lcp_' . $key) ?: array();
        if (($known[$viewport] ?? '') !== $url) {
            $rate = 'wps_lcp_rate_' . $key . '_' . $viewport;
            if (get_transient($rate)) { wp_send_json_success(); }
            set_transient($rate, true, MINUTE_IN_SECONDS);
            $known[$viewport] = $url;
            set_transient('wps_lcp_' . $key, $known, 7 * DAY_IN_SECONDS);
            do_action('wps_frontend_page_ready', $manifest['page']);
        }
        wp_send_json_success();
    }
}
