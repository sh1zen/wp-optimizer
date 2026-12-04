<?php
/**
 * Minify.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2024.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

namespace WPOptimizer\modules;

use WPS\core\Disk;
use WPS\core\UtilEnv;
use WPS\modules\Module;
use WPOptimizer\core\Compatibility;
use WPOptimizer\modules\supporters\FrontendAssets;
use WPOptimizer\modules\supporters\Minify_Assets;
use WPOptimizer\modules\supporters\Minify_CSS;
use WPOptimizer\modules\supporters\Minify_HTML;
use WPOptimizer\modules\supporters\Minify_JS;

/**
 * Minify HTML and prepare local assets through a scheduled worker.
 */
class Mod_Minify extends Module
{
    /**
     * Name.
     *
     * @var string|null
     */
    public static ?string $name = 'Minify';


    /**
     * Context.
     *
     * @var string
     */
    protected string $context = 'wpopt';

    private const ASSET_BUILD_HOOK = 'wpopt_minify_asset_build';

    /**
     * Cleanup.
     *
     * @param array $settings Settings.
     * @param array $all_settings All settings.
     * @return bool
     */
    public function cleanup(array $settings = array(), array $all_settings = array()): bool
    {
        wp_clear_scheduled_hook(self::ASSET_BUILD_HOOK);
        Disk::delete(WPOPT_STORAGE . 'minify');

        return true;
    }

    /**
     * Minify.
     *
     * @param mixed $buffer Buffer.
     * @return mixed
     */
    public function minify($buffer)
    {
        if (Compatibility::should_bypass_optimization() || !UtilEnv::is_safe_buffering() || !$this->is_valid_buffer($buffer)) {
            return $buffer;
        }

        if (!Compatibility::buffer_contains_page_builder_markup($buffer) && apply_filters("wpopt_allow_minify_html", $this->option('html.active'))) {

            $buffer = Minify_HTML::minify($buffer, [
                    'comments'   => !$this->option('html.remove_comments', false),
                    'minify_js'  => $this->option('html.minify_js', false),
                    'minify_css' => $this->option('html.minify_css', false),
            ]);
        }

        $enabled = array(
            'js' => apply_filters('wpopt_allow_minify_js', $this->option('js.active')),
            'css' => apply_filters('wpopt_allow_minify_css', $this->option('css.active')),
        );
        return ($enabled['js'] || $enabled['css']) ? Minify_Assets::rewrite($buffer, $enabled, array(
            'js' => $this->option('js.combine', false),
            'css' => $this->option('css.combine', false),
        ), \Closure::fromCallable(array($this, 'generated_url'))) : $buffer;
    }

    /**
     * Use ready output or enqueue a build. Null means pending and false means unavailable.
     *
     * @param array  $urls Urls.
     * @param string $type Type.
     *
     * @return string|false|null
     */
    private function generated_url(array $urls, string $type)
    {
        $file = $this->asset_path($urls, $type);
        if (is_file($file)) {
            $url = UtilEnv::path_to_url($file, true);
            return '' !== $url ? $url : false;
        }

        $bundle = count($urls) > 1;
        if (get_transient($this->asset_skip_key($file))) { return false; }
        foreach ($urls as $url) {
            if ($this->local_source($url, $type) === '') { return false; }
        }
        $source = $bundle ? $urls : $urls[0];
        $args = array($source, $type);
        if (!wp_next_scheduled(self::ASSET_BUILD_HOOK, $args)) {
            $scheduled = wp_schedule_single_event(time() + 10, self::ASSET_BUILD_HOOK, $args, true);
            if ((is_wp_error($scheduled) || !$scheduled) && !wp_next_scheduled(self::ASSET_BUILD_HOOK, $args)) {
                $this->report_asset_failure($urls, $type,
                    is_wp_error($scheduled) ? $scheduled->get_error_message() : 'Cannot schedule asset minification');
                return false;
            }
        }
        return null;
    }

    /**
     * Use ordered bundle keys and version the corrected CSS output.
     *
     * @param array  $urls Urls.
     *
     * @param string $type Type.
     */
    private function asset_path(array $urls, string $type): string
    {
        $key = count($urls) > 1 ? 'bundle|' . serialize($urls) : $urls[0];
        return WPOPT_STORAGE . 'minify/' . $type . '/' . md5(('css' === $type ? 'css-v2|' : '') . $key) . '.' . $type;
    }

    /**
     * Asset skip key.
     *
     * @param string $file File.
     * @return string
     */
    private function asset_skip_key(string $file): string
    {
        // Keep existing negative bundle records valid.
        return 'wpopt_minify_bundle_skip_' . basename($file);
    }

    /**
     * Apply the same source policy before scheduling and before reading.
     *
     * @param string $url Url.
     *
     * @param string $type Type.
     */
    private function local_source(string $url, string $type): string
    {
        $file = FrontendAssets::local($url);
        return '' !== $file && strtolower(pathinfo($file, PATHINFO_EXTENSION)) === $type
            && is_readable($file) ? $file : '';
    }

    /**
     * Report asset failure.
     *
     * @param array  $urls Urls.
     * @param string $type Type.
     * @param string $message Message.
     * @return void
     */
    private function report_asset_failure(array $urls, string $type, string $message): void
    {
        foreach ($urls as $url) {
            do_action('wpopt_minify_asset_failed', $url, $type, $message);
        }
    }

    /**
     * Resolve local input in Cron, lock without waiting, and publish complete output.
     *
     * @param string|string[] $original_url Source URL or ordered bundle members.
     * @param string          $type Type.
     * @throws \RuntimeException If the operation cannot be completed.
     */
    public function build_asset($original_url, string $type): void
    {
        $urls = is_array($original_url) ? array_values($original_url) : array($original_url);
        $bundle = count($urls) > 1;
        if (!in_array($type, array('css', 'js'), true)
            || !apply_filters('wpopt_allow_minify_' . $type, $this->option($type . '.active'))
            || !$urls || count($urls) > Minify_Assets::MAX_BUNDLE_FILES
            || ($bundle && !$this->option($type . '.combine', false))) {
            return;
        }
        foreach ($urls as $url) {
            if (!is_string($url) || Compatibility::is_optimization_sensitive_asset($url)) { return; }
        }

        $file = $this->asset_path($urls, $type);
        $lock = null;
        $temporary = '';
        try {
            if (is_file($file)) { return; }
            if (!Disk::make_path(dirname($file))) {
                throw new \RuntimeException('Generated asset directory unavailable');
            }
            $lock = fopen($file . '.lock', 'c');
            if (false === $lock) { throw new \RuntimeException('Cannot open asset generation lock'); }
            if (!flock($lock, LOCK_EX | LOCK_NB)) { return; }
            // Another worker may have published while this request resolved the source.
            clearstatcache(true, $file);
            if (is_file($file)) { return; }
            $parts = array();
            foreach ($urls as $url) {
                $source = $this->local_source($url, $type);
                if ('' === $source) {
                    throw new \RuntimeException('Minification requires a readable local ' . $type . ' file');
                }
                $content = file_get_contents($source);
                if (false === $content) { throw new \RuntimeException('Cannot read minification source'); }
                if ($bundle && $this->requires_separate_asset($content, $type)) {
                    set_transient($this->asset_skip_key($file), true, HOUR_IN_SECONDS);
                    return;
                }
                $parts[] = 'js' === $type ? Minify_JS::minify($content)
                    : Minify_CSS::minify($content, array('source_url' => $url));
            }
            $data = implode('js' === $type ? "\n;\n" : "\n", $parts);
            $temporary = $file . '.tmp';
            if (file_put_contents($temporary, $data, LOCK_EX) !== strlen($data) || !rename($temporary, $file)) {
                throw new \RuntimeException('Cannot publish minified asset');
            }
            $temporary = '';
        } catch (\Throwable $error) {
            set_transient($this->asset_skip_key($file), true, HOUR_IN_SECONDS);
            $this->report_asset_failure($urls, $type, $error->getMessage());
        } finally {
            if ('' !== $temporary && is_file($temporary)) { unlink($temporary); }
            if (is_resource($lock)) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
            // Keep the lock file: unlinking it would let workers lock different inodes.
        }
    }

    /**
     * Keep constructs whose behavior depends on a separate source file.
     *
     * @param string $content Content.
     *
     * @param string $type Type.
     */
    private function requires_separate_asset(string $content, string $type): bool
    {
        if ('css' === $type) {
            return substr($content, 0, 3) === "\xEF\xBB\xBF" || preg_match('~@(?:import|namespace|charset)\b~i', $content);
        }
        return preg_match('~["\']use strict["\']|\b(?:currentScript|sourceURL|sourceMappingURL)\b|\bimport\s*\(|\bdocument\s*\.\s*(?:scripts|write(?:ln)?)\b|^#!~', $content) === 1;
    }

    /**
     * Returns true if given markup is considered valid/processable/optimizable.
     *
     * @param mixed $content Content.
     */
    private function is_valid_buffer($content): bool
    {
        // Defaults to true.
        $valid = true;

        $has_no_html_tag = !str_contains($content, '<html');
        $has_xsl_stylesheet = (str_contains($content, '<xsl:stylesheet') or str_contains($content, '<?xml-stylesheet'));
        $has_html5_doctype = (preg_match('/^<!DOCTYPE.+html>/i', ltrim($content)) > 0);
        $has_noptimize_page = str_contains($content, '<!-- noptimize-page -->');

        if ($has_no_html_tag) {
            // Can't be valid amp markup without an html tag preceding it.
            $is_amp_markup = false;
        }
        else {
            $is_amp_markup = $this->is_amp_markup($content);
        }

        // If it's not html, or if it's amp or contains xsl stylesheets we don't touch it.
        if (($has_no_html_tag && !$has_html5_doctype) || $is_amp_markup || $has_xsl_stylesheet || $has_noptimize_page) {
            $valid = false;
        }

        return $valid;
    }

    /**
     * Returns true if given $content is considered to be AMP markup.
     * This is far from actual validation against AMP spec, but it'll do for now.
     *
     * @param string $content Markup to check.
     * @return bool
     */
    private function is_amp_markup($content): bool
    {
        // Short-circuit if the page is already AMP from the start.
        if (
                preg_match(
                        sprintf(
                                '#^(?:<!.*?>|\s+)*+<html(?=\s)[^>]*?\s(%1$s|%2$s|%3$s)(\s|=|>)#is',
                                'amp',
                                "\xE2\x9A\xA1", // From \AmpProject\Attribute::AMP_EMOJI.
                                "\xE2\x9A\xA1\xEF\xB8\x8F" // From \AmpProject\Attribute::AMP_EMOJI_ALT, per https://github.com/ampproject/amphtml/issues/25990.
                        ),
                        $content
                )
        ) {
            return true;
        }

        // Or else short-circuit if the AMP plugin will be processing the output to be an AMP page.
        if (function_exists('amp_is_request')) {
            return amp_is_request(); // For AMP plugin v2.0+.
        }
        elseif (function_exists('is_amp_endpoint')) {
            return is_amp_endpoint(); // For older/other AMP plugins (still supported in 2.0 as an alias).
        }

        return false;
    }

    /**
     * Restricted access.
     *
     * @param string $context Context.
     * @return bool
     */
    public function restricted_access($context = ''): bool
    {
        if ('settings' === $context) {
            return !current_user_can('manage_options');
        }

        return false;
    }

    /**
     * Check whether it has active minifiers.
     *
     * @return bool
     */
    private function has_active_minifiers(): bool
    {
        return (bool)$this->option('html.active', false)
            || (bool)$this->option('js.active', false)
            || (bool)$this->option('css.active', false);
    }

    /**
     * Initialize the component.
     *
     * @return void
     */
    public function init(): void
    {
        if (!$this->has_active_minifiers()) {
            return;
        }

        require_once WPOPT_SUPPORTERS . '/minifier/Minify.class.php';
        require_once WPOPT_SUPPORTERS . '/minifier/Minify_Assets.class.php';
        require_once WPOPT_SUPPORTERS . '/minifier/Minify_HTML.class.php';
        require_once WPOPT_SUPPORTERS . '/minifier/Minify_CSS.class.php';
        require_once WPOPT_SUPPORTERS . '/minifier/Minify_JS.class.php';

        add_action(self::ASSET_BUILD_HOOK, array($this, 'build_asset'), 10, 2);

        wps('wps')->services->get('html_output_buffer')->register(
            'wpopt.minify',
            array($this, 'minify'),
            1000
        );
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
                        $this->setting_field(__('Minify HTML', 'wp-optimizer'), "html.active", "checkbox", ['default_value' => true]),
                        $this->setting_field(__('Remove Comments', 'wp-optimizer'), "html.remove_comments", "checkbox", ['parent' => 'html.active']),
                        $this->setting_field(__('Minify inline css', 'wp-optimizer'), "html.minify_css", "checkbox", ['parent' => 'html.active', 'default_value' => true]),
                        $this->setting_field(__('Minify inline js', 'wp-optimizer'), "html.minify_js", "checkbox", ['parent' => 'html.active', 'default_value' => false]),
                ),
                $this->group_setting_fields(
                        $this->setting_field(__('Minify JavaScript', 'wp-optimizer'), "js.active", "checkbox"),
                        $this->setting_field(__('Try to combine scripts', 'wp-optimizer'), "js.combine", "checkbox", ['parent' => 'js.active']),
                ),
                $this->group_setting_fields(
                        $this->setting_field(__('Minify CSS', 'wp-optimizer'), "css.active", "checkbox"),
                        $this->setting_field(__('Try to combine stylesheets', 'wp-optimizer'), "css.combine", "checkbox", ['parent' => 'css.active']),
                )
        );
    }

    /**
     * Print header.
     *
     * @return string
     */
    protected function print_header(): string
    {
        return '';
    }
}

