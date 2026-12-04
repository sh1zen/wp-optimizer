<?php
/**
 * Pagespeed.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2024.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

namespace WPOptimizer\modules;

use WPS\core\UtilEnv;
use WPOptimizer\modules\supporters\FrontendAssets;
use WPOptimizer\modules\supporters\LcpImages;
use WPOptimizer\modules\supporters\ScriptTiming;
use WPOptimizer\modules\supporters\UsedCss;
use WPS\modules\Module;
use WPOptimizer\core\Compatibility;

/**
 * Frontend PageSpeed optimizations for rendered HTML.
 */
class Mod_Pagespeed extends Module
{
    /**
     * Name.
     *
     * @var string|null
     */
    public static ?string $name = "PageSpeed";


    /**
     * Context.
     *
     * @var string
     */
    protected string $context = 'wpopt';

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
        if (is_admin() || wp_doing_ajax() || wp_doing_cron() || (defined('REST_REQUEST') && REST_REQUEST)) {
            return;
        }

        if (function_exists('wp_get_speculation_rules_configuration') &&
            ($this->is_enabled('page_prefetching') || $this->is_enabled('disable_native_speculative_loading'))) {
            add_filter('wp_speculation_rules_configuration', array($this, 'configure_native_prefetch'));
        }

        if (!$this->has_enabled_optimization()) {
            return;
        }

        if ($this->is_enabled('defer_js') || $this->is_enabled('delay_js')) {
            new ScriptTiming(array(
                'defer' => $this->is_enabled('defer_js'), 'delay' => $this->is_enabled('delay_js'),
                'delay_handles' => $this->option('delay_handles', array()), 'delay_urls' => $this->option('delay_urls', array()),
                'exclude_handles' => $this->option('js_exclude_handles', array()), 'exclude_urls' => $this->option('js_exclude_urls', array()),
                'exclude_pages' => $this->option('js_exclude_pages', array()),
            ));
            add_filter('wps_script_timing_allowed', static function ($allowed) { return $allowed && !Compatibility::should_bypass_optimization(); });
        }

        wps('wps')->services->get('html_output_buffer')->register(
            'wpopt.pagespeed',
            array($this, 'optimize_html'),
            100
        );
    }

    /**
     * Configure Core's speculation rules without re-enabling contexts Core has disabled.
     *
     * @param mixed $configuration Configuration.
     */
    public function configure_native_prefetch($configuration)
    {
        if ($this->is_enabled('disable_native_speculative_loading')) {
            return null;
        }

        if ($this->is_enabled('page_prefetching') && is_array($configuration) &&
            ($configuration['mode'] ?? 'auto') === 'auto' &&
            ($configuration['eagerness'] ?? 'auto') === 'auto' &&
            !$this->has_native_default_override()) {
            $configuration['mode'] = 'prefetch';
            $configuration['eagerness'] = 'moderate';
        }

        return $configuration;
    }

    /**
     * Preserve site-level defaults introduced in WordPress 7.1.
     */
    private function has_native_default_override(): bool
    {
        foreach (array('WP_SPECULATIVE_LOADING_DEFAULT_MODE', 'WP_SPECULATIVE_LOADING_DEFAULT_EAGERNESS') as $name) {
            if (defined($name) || getenv($name) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Optimize html.
     *
     * @param mixed $buffer Buffer.
     * @return mixed
     */
    public function optimize_html($buffer)
    {
        if (Compatibility::should_bypass_optimization() || !is_string($buffer) || '' === $buffer || !UtilEnv::is_safe_buffering()) {
            return $buffer;
        }

        if (stripos($buffer, '<html') === false || stripos($buffer, '</html>') === false) {
            return $buffer;
        }

        if ($this->is_enabled('remove_unused_css')) {
            $buffer = UsedCss::transform($buffer, array(
                'exclude_files' => $this->option('css_exclude_files', array()),
                'exclude_pages' => $this->option('css_exclude_pages', array()),
                'keep_selectors' => $this->option('css_keep_selectors', array()),
                'static_selectors' => $this->option('css_static_selectors', array()),
            ));
        }
        $buffer = LcpImages::transform($buffer, $this->is_enabled('auto_preload_largest_image'), $this->is_enabled('lazyload_images', true), array(
            'images' => FrontendAssets::rules($this->option('lcp_exclude_images', array())),
            'classes' => FrontendAssets::rules($this->option('lcp_exclude_classes', array())),
            'urls' => FrontendAssets::rules($this->option('lcp_exclude_urls', array())),
        ));

        if ($this->is_enabled('lazyload_iframes', true)) {
            $buffer = $this->add_lazy_loading($buffer, 'iframe');
        }

        if ($this->is_enabled('lazyload_video', true)) {
            $buffer = $this->add_video_lazy_loading($buffer);
        }

        if ($this->is_enabled('lazyload_fonts', false)) {
            $buffer = $this->add_lazy_font_stylesheets($buffer);
        }

        if ($this->is_enabled('force_font_display_swap', false)) {
            $buffer = $this->force_font_display_swap($buffer);
        }

        if ($this->is_enabled('add_missing_image_dimensions', true)) {
            $buffer = $this->add_missing_image_dimensions($buffer);
        }

        $head_injections = array();

        if ($this->is_enabled('page_prefetching', false) && !function_exists('wp_get_speculation_rules_configuration')) {
            $head_injections[] = $this->page_prefetching_script();
        }

        if (!empty($head_injections)) {
            $buffer = $this->inject_before_head_close($buffer, implode("\n", array_filter($head_injections)));
        }

        return $buffer;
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
                $this->setting_field(__('Lazy loading', 'wp-optimizer'), false, 'separator'),
                $this->setting_field(__('Lazyload images', 'wp-optimizer'), 'lazyload_images', 'checkbox', array(
                    'default_value' => true,
                    'value'         => $this->option('lazyload_images', true),
                )),
                $this->setting_field(__('Lazy load iframes', 'wp-optimizer'), 'lazyload_iframes', 'checkbox', array('default_value' => true)),
                $this->setting_field(__('Lazy load video', 'wp-optimizer'), 'lazyload_video', 'checkbox', array('default_value' => true))
            ),
            $this->group_setting_fields(
                $this->setting_field(__('Font Optimization', 'wp-optimizer'), false, 'separator'),
                $this->setting_field(__('Force Font Display Swap', 'wp-optimizer'), 'force_font_display_swap', 'checkbox', array('default_value' => false)),
                $this->setting_field(__('Lazyload Fonts', 'wp-optimizer'), 'lazyload_fonts', 'checkbox', array('default_value' => false))
            ),
            $this->group_setting_fields(
                $this->setting_field(__('LCP optimizations', 'wp-optimizer'), false, 'separator'),
                $this->setting_field(__('Add missing images dimensions', 'wp-optimizer'), 'add_missing_image_dimensions', 'checkbox', array('default_value' => false)),
                $this->setting_field(__('Auto Preload Largest Image', 'wp-optimizer'), 'auto_preload_largest_image', 'checkbox', array('default_value' => false)),
                $this->list_field(__('Image IDs excluded from learning and lazy loading', 'wp-optimizer'), 'lcp_exclude_images'),
                $this->list_field(__('Image classes excluded from learning and lazy loading', 'wp-optimizer'), 'lcp_exclude_classes'),
                $this->list_field(__('Image URL fragments excluded from learning and lazy loading', 'wp-optimizer'), 'lcp_exclude_urls')
            ),
            $this->group_setting_fields(
                $this->setting_field(__('JavaScript execution', 'wp-optimizer'), false, 'separator'),
                $this->setting_field(__('Defer JavaScript with WordPress dependency checks', 'wp-optimizer'), 'defer_js', 'checkbox', array('default_value' => false)),
                $this->setting_field(__('Delay selected background scripts until idle', 'wp-optimizer'), 'delay_js', 'checkbox', array('default_value' => false)),
                $this->list_field(__('Handles to delay (exact names; one per line)', 'wp-optimizer'), 'delay_handles'),
                $this->list_field(__('Script URL fragments to delay', 'wp-optimizer'), 'delay_urls'),
                $this->list_field(__('Script handles excluded from execution changes', 'wp-optimizer'), 'js_exclude_handles'),
                $this->list_field(__('Script URL fragments excluded from execution changes', 'wp-optimizer'), 'js_exclude_urls'),
                $this->list_field(__('Page URL fragments excluded from execution changes', 'wp-optimizer'), 'js_exclude_pages')
            ),
            $this->group_setting_fields(
                $this->setting_field(__('Used CSS (separate from minification)', 'wp-optimizer'), false, 'separator'),
                $this->setting_field(__('Generate per-page Used CSS in the background', 'wp-optimizer'), 'remove_unused_css', 'checkbox', array('default_value' => false)),
                $this->list_field(__('Stylesheet URL fragments to preserve', 'wp-optimizer'), 'css_exclude_files'),
                $this->list_field(__('Page URL fragments excluded from Used CSS', 'wp-optimizer'), 'css_exclude_pages'),
                $this->list_field(__('Selector fragments to preserve', 'wp-optimizer'), 'css_keep_selectors'),
                $this->list_field(__('Static selectors safe to prune when absent (exact names)', 'wp-optimizer'), 'css_static_selectors')
            ),
            $this->group_setting_fields(
                $this->setting_field(__('Navigation', 'wp-optimizer'), false, 'separator'),
                $this->setting_field(__('Enable early page prefetching', 'wp-optimizer'), 'page_prefetching', 'checkbox', array('default_value' => false)),
                $this->setting_field(__('Disable WordPress speculative loading', 'wp-optimizer'), 'disable_native_speculative_loading', 'checkbox', array('default_value' => false))
            )
        );
    }

    /**
     * Infos.
     *
     * @return array
     */
    protected function infos(): array
    {
        return array(
            'lazyload_images'              => __("Adds native loading=\"lazy\" to images that do not already define a loading strategy.", 'wp-optimizer'),
            'force_font_display_swap'      => __("Adds font-display: swap to all @font-face declarations. Prevents invisible text while fonts load.", 'wp-optimizer'),
            'lazyload_fonts'               => __("Loads matching font stylesheets with a print-media/onload switch. This does not generate Used CSS or Critical CSS.", 'wp-optimizer'),
            'lazyload_iframes'             => __("Adds native loading=\"lazy\" to iframes that do not already define a loading strategy.", 'wp-optimizer'),
            'lazyload_video'               => __("Prevents videos from preloading data before the browser needs them.", 'wp-optimizer'),
            'add_missing_image_dimensions' => __("Adds width and height attributes to WordPress attachment images when metadata is available, reducing layout shifts and improving LCP stability.", 'wp-optimizer'),
            'auto_preload_largest_image'   => __("Learns the LCP image per public page and viewport. Later responses contain an early image preload; the main image stays eager. Picture sources and declared backgrounds are supported. Clear the page cache after changing exclusions.", 'wp-optimizer'),
            'defer_js' => __("Requests native defer on WordPress 6.3+. WordPress resolves dependency and inline-script constraints. Existing strategies are preserved.", 'wp-optimizer'),
            'delay_js' => __("Only explicitly selected background scripts are delayed until idle, with a five-second fallback. Menus, forms, consent and commerce infrastructure remain immediate. Head scripts, scripts needed by immediate dependents and separate localized data are preserved. No clicks are intercepted. Native script modules outside WordPress handles remain unchanged.", 'wp-optimizer'),
            'remove_unused_css' => __("A scheduled worker parses each page's local stylesheets. Originals remain until ready and on errors. Interactive states, complex selectors, keyframes and uncertain syntax are preserved. On pages with JavaScript, only selectors you declare static can be removed. This generates Used CSS, not Critical CSS. WordPress Cron must run.", 'wp-optimizer'),
            'css_static_selectors' => __("Declare only plain class, ID or tag selectors that JavaScript never adds. Examples: .old-banner or #retired-panel. Incorrect declarations can hide interactive content.", 'wp-optimizer'),
            'page_prefetching'             => __("On WordPress 6.8 or newer, uses Core's speculation rules with moderate eagerness when Core's defaults are unchanged. Explicit site settings are preserved. On older versions, prefetches same-origin links on hover or touch. WordPress may already load pages speculatively when this option is off.", 'wp-optimizer'),
            'disable_native_speculative_loading' => __("Stops WordPress Core from prefetching or prerendering pages. Use only if speculative requests conflict with site behavior; disabling them does not speed up navigation. Has no effect before WordPress 6.8.", 'wp-optimizer'),
        );
    }

    /**
     * Check whether it has enabled optimization.
     *
     * @return bool
     */
    private function has_enabled_optimization(): bool
    {
        $defaults = array(
            'lazyload_images'              => true,
            'lazyload_fonts'               => false,
            'force_font_display_swap'      => false,
            'lazyload_iframes'             => true,
            'lazyload_video'               => true,
            'add_missing_image_dimensions' => true,
            'auto_preload_largest_image'   => false,
            'page_prefetching'             => false,
            'defer_js'                     => false,
            'delay_js'                     => false,
            'remove_unused_css'            => false,
        );

        foreach ($defaults as $option => $default) {
            if ($this->is_enabled($option, $default)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check whether enabled.
     *
     * @param string $option Option.
     * @param bool   $default Default.
     * @return bool
     */
    private function is_enabled(string $option, bool $default = false): bool
    {
        return (bool)$this->option($option, $default);
    }

    /**
     * List field.
     *
     * @param string $label Label.
     * @param string $id Id.
     * @return array
     */
    private function list_field(string $label, string $id): array
    {
        return $this->setting_field($label, $id, 'textarea_array', array('value' => implode("\n", FrontendAssets::rules($this->option($id, array())))));
    }

    /**
     * Print header.
     *
     * @return string
     */
    protected function print_header(): string
    {
        $markup = '<details><summary>' . esc_html__('Sampled public-page optimization diagnostics', 'wp-optimizer') . '</summary>';
        foreach (array('lcp', 'scripts', 'css') as $feature) {
            $result = get_transient('wps_frontend_diagnostic_' . $feature);
            if ($result) { $markup .= '<h3>' . esc_html(strtoupper($feature)) . '</h3><pre style="white-space:pre-wrap;overflow-wrap:anywhere">' . esc_html(wp_json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) . '</pre>'; }
        }
        return $markup . '<p>' . esc_html__('Diagnostics update when results change, at most once per minute per feature. Purge page caches to process a fresh response after changing settings.', 'wp-optimizer') . '</p></details>';
    }

    /**
     * Add lazy loading.
     *
     * @param string $buffer Buffer.
     * @param string $tag Tag.
     * @return string
     */
    private function add_lazy_loading(string $buffer, string $tag): string
    {
        return preg_replace_callback(
            '#<' . preg_quote($tag, '#') . '\b([^>]*)>#i',
            static function ($matches) use ($tag) {
                $attributes = $matches[1];

                if (preg_match('#\sloading\s*=#i', $attributes) || preg_match('#\sfetchpriority=["\']high["\']#i', $attributes)) {
                    return $matches[0];
                }

                return '<' . $tag . $attributes . ' loading="lazy">';
            },
            $buffer
        );
    }

    /**
     * Add video lazy loading.
     *
     * @param string $buffer Buffer.
     * @return string
     */
    private function add_video_lazy_loading(string $buffer): string
    {
        return preg_replace_callback(
            '#<video\b([^>]*)>#i',
            static function ($matches) {
                $attributes = $matches[1];

                if (preg_match('#\spreload\s*=#i', $attributes)) {
                    return $matches[0];
                }

                return '<video' . $attributes . ' preload="none">';
            },
            $buffer
        );
    }

    /**
     * Add lazy font stylesheets.
     *
     * @param string $buffer Buffer.
     * @return string
     */
    private function add_lazy_font_stylesheets(string $buffer): string
    {
        return preg_replace_callback(
            '#<link\b([^>]*)>#i',
            static function ($matches) {
                $tag = $matches[0];
                $attributes = $matches[1];

                if (!preg_match('#\srel=["\']stylesheet["\']#i', $attributes)) {
                    return $tag;
                }

                if (!preg_match('#\shref=["\'][^"\']*(font|fonts\.googleapis\.com)[^"\']*["\']#i', $attributes)) {
                    return $tag;
                }

                if (preg_match('#\smedia\s*=#i', $attributes) || preg_match('#\sonload\s*=#i', $attributes)) {
                    return $tag;
                }

                return preg_replace(
                    '#<link\b#i',
                    '<link media="print" onload="this.media=\'all\'"',
                    $tag,
                    1
                );
            },
            $buffer
        );
    }

    /**
     * Force font display swap.
     *
     * @param string $buffer Buffer.
     * @return string
     */
    private function force_font_display_swap(string $buffer): string
    {
        if (stripos($buffer, '@font-face') === false) {
            return $buffer;
        }

        return preg_replace_callback(
            '#<style\b([^>]*)>(.*?)</style>#is',
            function ($matches) {
                return '<style' . $matches[1] . '>' . $this->force_font_display_swap_in_css($matches[2]) . '</style>';
            },
            $buffer
        );
    }

    /**
     * Force font display swap in css.
     *
     * @param string $css Css.
     * @return string
     */
    private function force_font_display_swap_in_css(string $css): string
    {
        $comment = '/\*[\s\S]*?\*/';
        $opaque = <<<'REGEX'
"(?:[^"\\]|\\[\s\S])*+"|'(?:[^'\\]|\\[\s\S])*+'
REGEX;
        $opaque = '(?:' . $opaque . '|' . $comment . ')';
        $spacing = '(?:\s|' . $comment . ')*';
        return preg_replace_callback(
            '~' . $opaque . '(*SKIP)(*F)|(?<open>@font-face' . $spacing . '\{)(?<body>(?:' . $opaque . '|[^{}"\'/]|/(?!\*))*+)\}~i',
            static function ($matches) use ($opaque, $spacing) {
                $body = $matches['body'];
                $body = preg_replace_callback(
                    '~' . $opaque . '(*SKIP)(*F)|((?:^|;)' . $spacing . 'font-display' . $spacing . ':' . $spacing . ')[\w-]+~i',
                    static function ($descriptor) { return $descriptor[1] . 'swap'; },
                    $body,
                    -1,
                    $replaced
                );
                if ($replaced) { return $matches['open'] . $body . '}'; }

                // A final descriptor may omit its semicolon, including before trailing comments.
                $separator = preg_match('~' . $opaque . '(*SKIP)(*F)|(?:^|;)' . $spacing . '$~', $body) ? '' : ';';
                return $matches['open'] . $body . $separator . 'font-display: swap;}';
            },
            $css
        );
    }

    /**
     * Add missing image dimensions.
     *
     * @param string $buffer Buffer.
     * @return string
     */
    private function add_missing_image_dimensions(string $buffer): string
    {
        return preg_replace_callback(
            '#<img\b([^>]*)>#i',
            function ($matches) {
                $tag = $matches[0];
                $attributes = $matches[1];

                if (preg_match('#\swidth\s*=#i', $attributes) && preg_match('#\sheight\s*=#i', $attributes)) {
                    return $tag;
                }

                $attachment_id = $this->extract_attachment_id($tag);

                if ($attachment_id <= 0) {
                    return $tag;
                }

                $dimensions = $this->resolve_image_dimensions($attachment_id, $tag);

                if (empty($dimensions['width']) || empty($dimensions['height'])) {
                    return $tag;
                }

                $insert = '';

                if (!preg_match('#\swidth\s*=#i', $attributes)) {
                    $insert .= ' width="' . absint($dimensions['width']) . '"';
                }

                if (!preg_match('#\sheight\s*=#i', $attributes)) {
                    $insert .= ' height="' . absint($dimensions['height']) . '"';
                }

                if ('' === $insert) {
                    return $tag;
                }

                return preg_replace('#<img\b#i', '<img' . $insert, $tag, 1);
            },
            $buffer
        );
    }

    /**
     * Extract attachment id.
     *
     * @param string $tag Tag.
     * @return int
     */
    private function extract_attachment_id(string $tag): int
    {
        if (preg_match('#\bwp-image-(\d+)\b#i', $tag, $matches)) {
            return absint($matches[1]);
        }

        if (preg_match('#\bdata-id=["\'](\d+)["\']#i', $tag, $matches)) {
            return absint($matches[1]);
        }

        return 0;
    }

    /**
     * Resolve image dimensions.
     *
     * @param int    $attachment_id Attachment id.
     * @param string $tag Tag.
     * @return array
     */
    private function resolve_image_dimensions(int $attachment_id, string $tag): array
    {
        $metadata = wp_get_attachment_metadata($attachment_id);

        if (empty($metadata) || !is_array($metadata)) {
            return array();
        }

        $src_basename = $this->extract_image_src_basename($tag);

        if ('' !== $src_basename && !empty($metadata['sizes']) && is_array($metadata['sizes'])) {
            foreach ($metadata['sizes'] as $size) {
                if (!empty($size['file']) && basename((string)$size['file']) === $src_basename && !empty($size['width']) && !empty($size['height'])) {
                    return array(
                        'width'  => absint($size['width']),
                        'height' => absint($size['height']),
                    );
                }
            }
        }

        if (empty($metadata['width']) || empty($metadata['height'])) {
            return array();
        }

        return array(
            'width'  => absint($metadata['width']),
            'height' => absint($metadata['height']),
        );
    }

    /**
     * Extract image src basename.
     *
     * @param string $tag Tag.
     * @return string
     */
    private function extract_image_src_basename(string $tag): string
    {
        if (!preg_match('#\bsrc=["\']([^"\']+)["\']#i', $tag, $matches)) {
            return '';
        }

        $path = wp_parse_url(html_entity_decode($matches[1]), PHP_URL_PATH);

        if (!is_string($path) || '' === $path) {
            return '';
        }

        return basename($path);
    }

    /**
     * Inject before head close.
     *
     * @param string $buffer Buffer.
     * @param string $markup Markup.
     * @return string
     */
    private function inject_before_head_close(string $buffer, string $markup): string
    {
        if ('' === $markup) {
            return $buffer;
        }

        if (stripos($buffer, '</head>') === false) {
            return $buffer;
        }

        return preg_replace('#</head>#i', $markup . "\n</head>", $buffer, 1);
    }

    /**
     * Page prefetching script.
     *
     * @return string
     */
    private function page_prefetching_script(): string
    {
        return <<<'HTML'
<script id="wpopt-pagespeed-prefetch">
(function(){if(window.wpoptPagePrefetch){return;}window.wpoptPagePrefetch=true;var prefetched={};function eligible(link){return link&&link.href&&link.origin===location.origin&&!link.hash&&!link.download&&link.target!=="_blank"&&!prefetched[link.href];}function prefetch(link){if(!eligible(link)){return;}prefetched[link.href]=true;var hint=document.createElement("link");hint.rel="prefetch";hint.href=link.href;document.head.appendChild(hint);}document.addEventListener("mouseover",function(event){var link=event.target.closest&&event.target.closest("a");if(link){prefetch(link);}}, {passive:true});document.addEventListener("touchstart",function(event){var link=event.target.closest&&event.target.closest("a");if(link){prefetch(link);}}, {passive:true});})();
</script>
HTML;
    }
}
