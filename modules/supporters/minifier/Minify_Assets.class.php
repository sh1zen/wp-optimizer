<?php
/**
 * Minify assets.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

namespace WPOptimizer\modules\supporters;

use WPOptimizer\core\Compatibility;

/** Select external asset tags and keep bundles within compatible, adjacent runs. */
final class Minify_Assets
{
    public const MAX_BUNDLE_FILES = 16;
    private const TAG_ATTRIBUTES = <<<'REGEX'
(?:[^"'<>]++|"[^"]*+"|'[^']*+')*+
REGEX;

    /**
     * Rewrite.
     *
     * @param string   $html Html.
     * @param array    $enabled Enabled.
     * @param array    $combine Combine.
     * @param callable $generated_url Generated url.
     * @return string
     */
    public static function rewrite(string $html, array $enabled, array $combine, callable $generated_url): string
    {
        $pattern = <<<'REGEX'
~<!--[\s\S]*?(?:-->|$)
 | <script(?=[\s/>])(?<script_attributes>%1$s)>(?<script_body>[\s\S]*?)</script\s*>
 | <link(?=[\s/>])(?<link_attributes>%1$s)>
 | <(?<raw>script|style|textarea|title|xmp|iframe|noembed|noframes|noscript)(?=[\s/>])%1$s>[\s\S]*?(?:</\k<raw>\s*>|$)
 | (?<context></?(?:template|svg|math))(?=[\s/>])%1$s>
 | </?[a-z]%1$s>
~ix
REGEX;
        $pattern = sprintf($pattern, self::TAG_ATTRIBUTES);
        $offset = 0;
        $end = 0;
        $context_depth = 0;
        $run = array();
        $updates = array();

        while (preg_match($pattern, $html, $match, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL, $offset)) {
            list($tag, $start) = $match[0];
            $offset = $start + strlen($tag);
            if (null !== $match['context'][0]) {
                if ('/' === $tag[1]) {
                    $context_depth = max(0, $context_depth - 1);
                } elseif (substr($tag, -2) !== '/>' || stripos($tag, '<template') === 0) {
                    $context_depth++;
                }
            }

            $asset = 0 === $context_depth ? self::asset($match, $enabled, $combine) : null;
            if ($run && (!$asset || null === $asset['signature'] || $run[0]['signature'] !== $asset['signature']
                || count($run) >= self::MAX_BUNDLE_FILES || strspn($html, " \t\r\n\f", $end, $start - $end) !== $start - $end
                || in_array($asset['url'], array_column($run, 'url'), true))) {
                self::rewrite_run($run, $generated_url, $updates);
                $run = array();
            }
            if ($asset) {
                $run[] = $asset;
                $end = $offset;
            }
        }
        self::rewrite_run($run, $generated_url, $updates);

        // Apply edits in document order without invalidating original offsets.
        $parts = array();
        $offset = 0;
        foreach ($updates as list($start, $end, $replacement)) {
            $parts[] = substr($html, $offset, $start - $offset) . $replacement;
            $offset = $end;
        }
        $parts[] = substr($html, $offset);
        return implode('', $parts);
    }

    /**
     * Read attributes without matching lookalike text inside another attribute.
     *
     * @param array $match Match.
     *
     * @param array $enabled Enabled.
     *
     * @param array $combine Combine.
     */
    private static function asset(array $match, array $enabled, array $combine): ?array
    {
        $script = null !== $match['script_attributes'][0];
        $type = $script ? 'js' : 'css';
        $source = $script ? 'src' : 'href';
        list($markup, $offset) = $match[$script ? 'script_attributes' : 'link_attributes'];
        if (null === $markup || !$enabled[$type]) { return null; }
        $pattern = <<<'REGEX'
~\G[\t\n\r\f ]+([^\t\n\r\f /<>=\x00"']+)(?:[\t\n\r\f ]*=[\t\n\r\f ]*("[^"]*"|'[^']*'|[^\t\n\r\f "'`=<>]+))?~
REGEX;
        $attributes = array();
        $end = 0;
        preg_match_all($pattern, $markup, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);
        foreach ($matches as $attribute) {
            $name = strtolower($attribute[1][0]);
            if (array_key_exists($name, $attributes)) { return null; }
            $attributes[$name] = $attribute[2];
            $end = $attribute[0][1] + strlen($attribute[0][0]);
        }
        if (!in_array(trim(substr($markup, $end), " \t\r\n\f"), array('', '/'), true)) { return null; }
        if (isset($attributes['integrity']) || isset($attributes['data-wps-used-css'])
            || (!$script && strcasecmp(self::attribute_value($attributes['rel'][0] ?? null), 'stylesheet') !== 0)) {
            return null;
        }
        $url = self::attribute_value($attributes[$source][0] ?? null);
        if ('' === $url || 0 !== strpos($url, wps_core()->home_url) || false !== strpos($url, 'min')
            || Compatibility::is_optimization_sensitive_asset($url)) { return null; }

        // A removed tag must have no independent execution or stylesheet behavior.
        $signature = null;
        if ($combine[$type]) {
            $allowed = $script ? array('src', 'type', 'defer', 'id') : array('href', 'rel', 'media', 'type', 'id');
            $declared_type = strtolower(self::attribute_value($attributes['type'][0] ?? null));
            $types = $script ? array('', 'text/javascript', 'application/javascript') : array('', 'text/css');
            $core_id = !isset($attributes['id']) || preg_match('~^[\w.:-]+-' . $type . '$~D',
                self::attribute_value($attributes['id'][0]));
            if (!array_diff(array_keys($attributes), $allowed) && in_array($declared_type, $types, true)
                && $core_id && (!$script || trim($match['script_body'][0]) === '')) {
                $signature = $script ? 'js:' . (isset($attributes['defer']) ? 'defer' : 'blocking')
                    : 'css:' . self::attribute_value($attributes['media'][0] ?? null);
            }
        }
        return array('url' => $url, 'type' => $type, 'signature' => $signature,
            'start' => $match[0][1], 'end' => $match[0][1] + strlen($match[0][0]),
            'value_start' => $offset + $attributes[$source][1], 'value_length' => strlen($attributes[$source][0]));
    }

    /**
     * Attribute value.
     *
     * @param string|null $value Value.
     * @return string
     */
    private static function attribute_value(?string $value): string
    {
        if (null === $value || '' === $value) { return ''; }
        if ('"' === $value[0] || "'" === $value[0]) { $value = substr($value, 1, -1); }
        return html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * Use a bundle when ready, or process its members separately if it is unsuitable.
     *
     * @param array    $run Run.
     *
     * @param callable $generated_url Generated url.
     *
     * @param array    $updates Updates.
     */
    private static function rewrite_run(array $run, callable $generated_url, array &$updates): void
    {
        if (count($run) > 1) {
            $url = $generated_url(array_column($run, 'url'), $run[0]['type']);
            if (is_string($url)) {
                $updates[] = self::url_edit($run[0], $url);
                $updates[] = array($run[0]['end'], $run[count($run) - 1]['end'], '');
                return;
            }
            if (null === $url) { return; }
        }
        foreach ($run as $asset) {
            $url = $generated_url(array($asset['url']), $asset['type']);
            if (is_string($url)) { $updates[] = self::url_edit($asset, $url); }
        }
    }

    /**
     * Url edit.
     *
     * @param array  $asset Asset.
     * @param string $url Url.
     * @return array
     */
    private static function url_edit(array $asset, string $url): array
    {
        return array($asset['value_start'], $asset['value_start'] + $asset['value_length'], '"' . esc_url($url) . '"');
    }
}
