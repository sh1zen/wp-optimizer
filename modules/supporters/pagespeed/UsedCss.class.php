<?php
/**
 * Used css.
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
use WPOptimizerVendor\Sabberworm\CSS\Parser;
use WPOptimizerVendor\Sabberworm\CSS\Settings;
use WPOptimizerVendor\Sabberworm\CSS\CSSList\CSSList;
use WPOptimizerVendor\Sabberworm\CSS\CSSList\AtRuleBlockList;
use WPOptimizerVendor\Sabberworm\CSS\RuleSet\DeclarationBlock;
use WPOptimizerVendor\Sabberworm\CSS\Value\URL;

/** Per-page Used CSS. Parsing and writing happen exclusively in a scheduled worker. */
final class UsedCss
{
    public const CLEANUP_HOOK = 'wps_used_css_cleanup';
    private const MAX_SOURCE_BYTES = 1048576;

    /**
     * Transform.
     *
     * @param string $html Html.
     * @param array  $config Config.
     * @return string
     */
    public static function transform(string $html, array $config): string
    {
        if (!FrontendAssets::eligible() || !class_exists('WP_HTML_Tag_Processor')) { return $html; }
        $page = FrontendAssets::page();
        if (FrontendAssets::matches($page, $config['exclude_pages'] ?? array())) { return $html; }
        $revision = FrontendAssets::revision();
        $markup = hash('sha256', $html);
        $memo_key = 'wps_used_css_markup_' . hash('sha256', $page . ':' . $revision);
        $memo = get_transient($memo_key);
        if (($memo['markup'] ?? '') !== $markup) {
            $memo = self::scan($html, $page);
            if (count($memo['tokens']) > 12000) { return $html; }
            $memo['markup'] = $markup;
            $memo['selectors'] = hash('sha256', wp_json_encode(array($memo['tokens'], $memo['dynamic'])));
            set_transient($memo_key, $memo, DAY_IN_SECONDS);
        }
        $assets = array();
        foreach ($memo['urls'] as $url) {
            if (FrontendAssets::matches($url, $config['exclude_files'] ?? array())) { continue; }
            $file = FrontendAssets::local($url);
            $asset = $file && preg_match('/\.css$/i', $file) && is_readable($file) ? FrontendAssets::file_signature($file) : null;
            if (null !== $asset && $asset['size'] <= self::MAX_SOURCE_BYTES) { $assets[$url] = $asset; }
        }
        if (!$assets || count($assets) > 40) { return $html; }

        $job = array('page' => $page, 'revision' => $revision, 'tokens' => $memo['tokens'],
            'assets' => $assets, 'dynamic' => $memo['dynamic'], 'config' => $config);
        $key = hash('sha256', wp_json_encode(array($page, $revision, $memo['selectors'], $assets, $config)));
        $ready = get_transient('wps_used_css_ready_' . $key);
        if (!is_array($ready)) {
            $status = get_transient('wps_used_css_failed_' . $key) ?: self::enqueue($key, $job);
            FrontendAssets::diagnostic('css', array('status' => $status, 'key' => $key));
            return $html;
        }
        if (!$ready['files']) {
            self::report_ready($ready, $memo['dynamic'], 0);
            return $html;
        }
        $edit = new \WP_HTML_Tag_Processor($html); $replaced = 0;
        while ($edit->next_tag('LINK')) {
            if (!self::can_rewrite_link($edit)) { continue; }
            $url = FrontendAssets::absolute((string)$edit->get_attribute('href'), $page);
            if (isset($ready['files'][$url]) && is_file($ready['files'][$url])) {
                $edit->set_attribute('data-wps-original-href', $url);
                $edit->set_attribute('href', UtilEnv::path_to_url($ready['files'][$url], true));
                $edit->set_attribute('data-wps-used-css', substr($key, 0, 12));
                $replaced++;
            }
        }
        self::report_ready($ready, $memo['dynamic'], $replaced);
        $runtime = $replaced ? FrontendAssets::inline_runtime('used-css-fallback.js', 'wps-used-css-fallback') : '';
        return '' !== $runtime ? FrontendAssets::head($edit->get_updated_html(), $runtime) : $html;
    }

    /**
     * Record the markup inputs independently of local file versions.
     *
     * @param string $html Html.
     *
     * @param string $page Page.
     */
    private static function scan(string $html, string $page): array
    {
        $scan = new \WP_HTML_Tag_Processor($html);
        $tokens = array(); $urls = array(); $dynamic = false;
        while ($scan->next_tag()) {
            $tag = $scan->get_tag(); $tokens[strtolower($tag)] = true;
            $id = $scan->get_attribute('id');
            if (is_string($id) && '' !== $id) { $tokens['#' . $id] = true; }
            foreach (preg_split('/\s+/', trim((string)$scan->get_attribute('class'))) as $class) {
                if ('' !== $class) { $tokens['.' . $class] = true; }
            }
            if ('SCRIPT' === $tag && !in_array((string)$scan->get_attribute('type'), array('application/json', 'application/ld+json', 'importmap'), true)) { $dynamic = true; }
            if (!method_exists($scan, 'get_attribute_names_with_prefix') || $scan->get_attribute_names_with_prefix('on')
                || $scan->get_attribute('contenteditable') !== null
                || preg_match('/^\s*javascript:/i', (string)$scan->get_attribute('href'))) { $dynamic = true; }
            if ('LINK' === $tag && self::can_rewrite_link($scan)) {
                $url = FrontendAssets::absolute((string)$scan->get_attribute('href'), $page);
                if ('' !== $url) { $urls[$url] = true; }
            }
        }
        ksort($tokens);
        return array('tokens' => $tokens, 'urls' => array_keys($urls), 'dynamic' => $dynamic);
    }

    /**
     * Leave alternate, disabled and integrity-protected stylesheets intact.
     *
     * @param \WP_HTML_Tag_Processor $link Link.
     */
    private static function can_rewrite_link(\WP_HTML_Tag_Processor $link): bool
    {
        return strtolower((string)$link->get_attribute('rel')) === 'stylesheet' && $link->get_attribute('integrity') === null
            && $link->get_attribute('onload') === null && $link->get_attribute('disabled') === null && $link->get_attribute('title') === null;
    }

    /**
     * Report ready.
     *
     * @param array $ready Ready.
     * @param bool  $dynamic Dynamic.
     * @param int   $replaced Replaced.
     * @return void
     */
    private static function report_ready(array $ready, bool $dynamic, int $replaced): void
    {
        FrontendAssets::diagnostic('css', array('status' => 'ready', 'replaced_files' => $replaced,
            'removed_selectors' => $ready['removed'], 'dynamic_policy' => $dynamic ? 'JS present: only declared static selectors may be pruned' : 'static document'));
    }

    /**
     * A saved payload can be retried until Cron accepts its event.
     *
     * @param string $key Key.
     *
     * @param array  $job Job.
     */
    private static function enqueue(string $key, array $job): string
    {
        $hook = 'wps_used_css_build';
        $args = array($key);
        $job_key = 'wps_used_css_job_' . $key;
        if ((int)get_option('wps_used_css_lock_' . $key) > time() - 300) {
            return 'building; original stylesheets retained';
        }
        if (!get_transient($job_key) && !set_transient($job_key, $job, DAY_IN_SECONDS) && !get_transient($job_key)) {
            return 'cannot save Used CSS job; original stylesheets retained';
        }
        if (!wp_next_scheduled($hook, $args)) {
            $scheduled = wp_schedule_single_event(time() + 10, $hook, $args, true);
            if ((false === $scheduled || is_wp_error($scheduled)) && !wp_next_scheduled($hook, $args)) {
                $reason = is_wp_error($scheduled) ? $scheduled->get_error_message() : 'Cron rejected the event';
                return 'cannot schedule Used CSS: ' . $reason . '; original stylesheets retained';
            }
        }
        return 'queued; original stylesheets retained';
    }

    /**
     * Build.
     *
     * @param string $key Key.
     * @return void
     * @throws \RuntimeException If the operation cannot be completed.
     */
    public static function build(string $key): void
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $key)) { return; }
        $job = get_transient('wps_used_css_job_' . $key);
        if (!$job || FrontendAssets::revision() !== $job['revision']) { delete_transient('wps_used_css_job_' . $key); return; }
        // add_option is atomic: concurrent cron requests cannot generate the same job twice.
        $lock = 'wps_used_css_lock_' . $key;
        if (!add_option($lock, time(), '', false)) {
            if ((int)get_option($lock) < time() - 300) { delete_option($lock); }
            return;
        }
        $files = array(); $removed = 0;
        try {
            $uploads = wp_upload_dir();
            if (!empty($uploads['error'])) { throw new \RuntimeException('Uploads directory unavailable'); }
            $day = (string)intdiv(time(), DAY_IN_SECONDS);
            $dir = $uploads['basedir'] . '/wps-used-css/' . $day;
            if (!wp_mkdir_p($dir)) { throw new \RuntimeException('Generated CSS directory unavailable'); }
            self::schedule_cleanup($day, ((int)$day + 31) * DAY_IN_SECONDS);
            if (!get_option('wps_used_css_legacy_cleaned')) {
                self::schedule_cleanup('', time() + 30 * DAY_IN_SECONDS);
            }
            $static_selectors = array_fill_keys(FrontendAssets::rules($job['config']['static_selectors'] ?? array()), true);
            $keep_selectors = FrontendAssets::rules($job['config']['keep_selectors'] ?? array());
            foreach ($job['assets'] as $url => $asset) {
                // Older queued jobs carry a content hash instead of a file signature.
                $file = FrontendAssets::local($url);
                $signature = $file ? FrontendAssets::file_signature($file) : null;
                if (null === $signature || $file !== $asset['file'] || $signature['size'] > self::MAX_SOURCE_BYTES
                    || (isset($asset['size']) && $signature !== $asset)) {
                    throw new \RuntimeException('Stylesheet changed while queued');
                }
                $css = @file_get_contents($file, false, null, 0, self::MAX_SOURCE_BYTES + 1);
                if (false === $css || strlen($css) !== $signature['size'] || FrontendAssets::file_signature($file) !== $signature
                    || (!isset($asset['size']) && hash('sha256', $css) !== $asset['version'])) {
                    throw new \RuntimeException('Stylesheet changed while being read');
                }
                $result = self::reduce_prepared($css, $job['tokens'], $job['dynamic'], $static_selectors, $keep_selectors, $url);
                if (0 === $result['removed']) { continue; }
                $dest = $dir . '/' . $key . '-' . substr(hash('sha256', $url), 0, 16) . '.css';
                $tmp = $dest . '.tmp';
                if (file_put_contents($tmp, $result['css'], LOCK_EX) !== strlen($result['css']) || !rename($tmp, $dest)) {
                    throw new \RuntimeException('Cannot publish generated stylesheet');
                }
                $files[$url] = $dest; $removed += $result['removed'];
            }
            if (FrontendAssets::revision() !== $job['revision']) { throw new \RuntimeException('Content changed while building'); }
            set_transient('wps_used_css_ready_' . $key, array('files' => $files, 'removed' => $removed), 7 * DAY_IN_SECONDS);
            do_action('wps_frontend_page_ready', $job['page']);
        } catch (\Throwable $error) {
            set_transient('wps_used_css_failed_' . $key, 'fallback: ' . $error->getMessage(), HOUR_IN_SECONDS);
            FrontendAssets::diagnostic('css', array('status' => 'original stylesheets retained', 'reason' => $error->getMessage()));
        } finally { delete_option($lock); delete_transient('wps_used_css_job_' . $key); }
    }

    /**
     * Each day's outputs share one expiry event.
     *
     * @param string $day Day.
     *
     * @param int    $when When.
     * @throws \RuntimeException If the operation cannot be completed.
     */
    private static function schedule_cleanup(string $day, int $when): void
    {
        $args = array($day);
        if (!wp_next_scheduled(self::CLEANUP_HOOK, $args)
            && !wp_schedule_single_event($when, self::CLEANUP_HOOK, $args)
            && !wp_next_scheduled(self::CLEANUP_HOOK, $args)) {
            throw new \RuntimeException('Cannot schedule Used CSS cleanup');
        }
    }

    /**
     * Drain an expired day in batches; migrate the old flat directory in a separate pass.
     *
     * @param string $day Day.
     */
    public static function cleanup(string $day): void
    {
        if ('' !== $day && (!ctype_digit($day) || (int)$day > intdiv(time(), DAY_IN_SECONDS) - 31)) { return; }
        $uploads = wp_get_upload_dir();
        $dir = $uploads['basedir'] . '/wps-used-css' . ('' === $day ? '' : '/' . $day);
        $cutoff = time() - 30 * DAY_IN_SECONDS;
        $retry = false;
        if (!empty($uploads['error'])) {
            $retry = true;
        } elseif (is_dir($dir) && !is_link($dir)) {
            $visited = 0;
            $entries = new \FilesystemIterator($dir, \FilesystemIterator::SKIP_DOTS);
            foreach ($entries as $old) {
                if ('' !== $day && 100 === $visited++) { $retry = true; break; }
                if ($old->isLink() || !$old->isFile() || !preg_match('/^[a-f0-9]{64}-[a-f0-9]{16}\.css(?:\.tmp)?$/D', $old->getFilename())) { continue; }
                if (('' === $day && $old->getMTime() >= $cutoff)
                    || (!@unlink($old->getPathname()) && is_file($old->getPathname()))) {
                    $retry = true;
                }
            }
            unset($entries);
            if ('' !== $day && !$retry) { @rmdir($dir); }
        }
        if ($retry) {
            self::schedule_cleanup($day, time() + ('' === $day ? DAY_IN_SECONDS : MINUTE_IN_SECONDS));
        } elseif ('' === $day) {
            update_option('wps_used_css_legacy_cleaned', '1', false);
        }
    }

    /**
     * The parser owns CSS structure; only plain selectors are eligible for removal.
     *
     * @param string $css Css.
     *
     * @param array  $tokens Tokens.
     *
     * @param bool   $dynamic Dynamic.
     *
     * @param array  $config Config.
     *
     * @param string $base Base.
     */
    public static function reduce(string $css, array $tokens, bool $dynamic, array $config, string $base): array
    {
        return self::reduce_prepared($css, $tokens, $dynamic,
            array_fill_keys(FrontendAssets::rules($config['static_selectors'] ?? array()), true),
            FrontendAssets::rules($config['keep_selectors'] ?? array()), $base);
    }

    /**
     * Reduce one stylesheet using the build's prepared selector set and keep patterns.
     *
     * @param string $css Css.
     *
     * @param array  $tokens Tokens.
     *
     * @param bool   $dynamic Dynamic.
     *
     * @param array  $static_selectors Static selectors.
     *
     * @param array  $keep_selectors Keep selectors.
     *
     * @param string $base Base.
     */
    private static function reduce_prepared(string $css, array $tokens, bool $dynamic, array $static_selectors, array $keep_selectors, string $base): array
    {
        $document = (new Parser($css, Settings::create()->withLenientParsing(false)))->parse();
        // Imports, nesting and newer syntax need complete understanding. Keep the original file.
        if (preg_match('/@import\b|@namespace\b|image-set\s*\(/i', $css)) { return array('css' => $css, 'removed' => 0); }
        $removed = 0;
        $walk = function (CSSList $list) use (&$walk, &$removed, $tokens, $dynamic, $static_selectors, $keep_selectors) {
            foreach ($list->getContents() as $item) {
                if ($item instanceof DeclarationBlock) {
                    $keep = array();
                    foreach ($item->getSelectors() as $selector) {
                        $text = $selector->getSelector();
                        $simple = preg_match('/^(?:[a-zA-Z][a-zA-Z0-9_-]*|[.#][a-zA-Z_][a-zA-Z0-9_-]*)$/D', $text);
                        $static = isset($static_selectors[$text]);
                        $token = ($text[0] ?? '') === '.' || ($text[0] ?? '') === '#' ? $text : strtolower($text);
                        if (!$simple || isset($tokens[$token]) || StringHelper::contains_any($text, $keep_selectors)
                            || ($dynamic && !$static)) { $keep[] = $selector; }
                        else { $removed++; }
                    }
                    if (!$keep) { $list->remove($item); }
                    else { $item->setSelectors($keep); }
                } elseif ($item instanceof AtRuleBlockList && in_array(strtolower($item->atRuleName()), array('media', 'supports'), true)) {
                    $walk($item);
                }
                // Preserve font faces, keyframes, custom properties, layers and unknown at-rules.
            }
        };
        $walk($document);
        if (!$removed) { return array('css' => $css, 'removed' => 0); }
        foreach ($document->getAllValues(null, true) as $value) {
            if ($value instanceof URL) {
                $url = $value->getURL()->getString();
                if ('' !== $url && '#' !== $url[0] && !preg_match('/^(data|blob):/i', $url)) {
                    $value->getURL()->setString(FrontendAssets::absolute($url, $base));
                }
            }
        }
        return array('css' => $document->render(), 'removed' => $removed);
    }
}

// Wire the cleanup event where its hook name and callback are defined.
add_action(UsedCss::CLEANUP_HOOK, array(UsedCss::class, 'cleanup'));
