<?php
/**
 * Minify css.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2024.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

namespace WPOptimizer\modules\supporters;

use WPS\core\UtilEnv;

/**
 * Minify css class.
 */
class Minify_CSS extends Minify
{
    private const PLACEHOLDER_PREFIX = "\x1A";
    private const PLACEHOLDER_SUFFIX = "\x1B";

    private const STRING_TOKEN = <<<'REGEX'
"(?:[^"\\]|\\[\s\S])*+"|'(?:[^'\\]|\\[\s\S])*+'
REGEX;

    /**
     * Preserved.
     *
     * @var array
     */
    private array $preserved = [];
    /**
     * Preserved index.
     *
     * @var int
     */
    private int $preservedIndex = 0;

    /**
     * Run.
     *
     * @return void
     */
    public function run(): void
    {
        $css = $this->content;

        $this->preserved = [];
        $this->preservedIndex = 0;

        $base = $this->options['source_url'] ?? '';
        if ('' === $base && !empty($this->options['file_path'])) {
            $path = str_replace('\\', '/', $this->options['file_path']);
            $directory = substr($path, -1) === '/' ? $path : dirname($path);
            $base = rtrim(UtilEnv::path_to_url($directory), '/') . '/stylesheet.css';
        }
        // Recognize import strings and URL tokens outside strings and comments.
        $css = $this->preserveTokens($css, $base);
        $css = $this->preserveMathFunctions($css);

        // Normalize whitespace while retaining descendant combinators.
        $css = preg_replace('#[\r\n\t]+#', ' ', $css);
        $css = preg_replace('#  +#', ' ', $css);
        $css = preg_replace('#\s*([{};,])\s*#', '$1', $css);
        $css = preg_replace('#\s*([\])])#', '$1', $css);
        $css = preg_replace('#([\[(])\s*#', '$1', $css);
        $css = preg_replace('#:\s+#', ':', $css);

        // Remove the optional last semicolon before }.
        $css = str_replace(';}', '}', $css);

        $this->content = trim($this->restorePreserved($css));
    }

    /**
     * Protect CSS tokens and resolve relocatable references against their original URL.
     *
     * @param string $css Css.
     *
     * @param string $base Base.
     */
    private function preserveTokens(string $css, string $base): string
    {
        $pattern = <<<'REGEX'
~
    (?<import>@import(?:[\t\n\r\f ]|/\*[\s\S]*?\*/)+)(?<import_value>%1$s)
    | (?<![\w\\-])url\(\s*(?<url_value>%1$s|(?:[^"'()\\\s]|\\[\s\S])*+)\s*\)
    | (?<comment>/\*[\s\S]*?\*/)
    | %1$s
    | \\(?:[a-f0-9]{1,6}[ \t\n\r\f]?|[^\r\n])
~ix
REGEX;
        return preg_replace_callback(sprintf($pattern, self::STRING_TOKEN), function (array $match) use ($base): string {
            if (isset($match['comment']) && '' !== $match['comment']) {
                return substr($match[0], 0, 3) === '/*!' ? $this->preserve($match[0]) : '';
            }
            if (!empty($match['import'])) {
                return '@import ' . $this->preserve($this->rebaseReference($match['import_value'], $base));
            }
            if (isset($match['url_value'])) {
                return $this->preserve('url(' . $this->rebaseReference($match['url_value'], $base) . ')');
            }
            return $this->preserve($match[0]);
        }, $css);
    }

    /**
     * Keep CSS quoting and same-document fragment references.
     *
     * @param string $value Value.
     *
     * @param string $base Base.
     */
    private function rebaseReference(string $value, string $base): string
    {
        if ('' === $base || '' === $value) { return $value; }
        $quote = '"' === $value[0] || "'" === $value[0] ? $value[0] : '';
        $url = '' === $quote ? $value : substr($value, 1, -1);
        if ('' === $url || preg_match('~^(?:[/#]|[a-z][a-z\d+.-]*:)~i', $url)) { return $value; }

        return $quote . \WP_Http::make_absolute_url($url, $base) . $quote;
    }

    /**
     * Preserve.
     *
     * @param string $content Content.
     * @return string
     */
    private function preserve(string $content): string
    {
        $placeholder = self::PLACEHOLDER_PREFIX . $this->preservedIndex . self::PLACEHOLDER_SUFFIX;
        $this->preserved[$placeholder] = $content;
        $this->preservedIndex++;
        return $placeholder;
    }

    /**
     * Preserve math functions.
     *
     * @param string $css Css.
     * @return string
     */
    private function preserveMathFunctions(string $css): string
    {
        $pattern = '#\b(calc|min|max|clamp)\s*\(#i';
        $offset = 0;

        while (preg_match($pattern, $css, $match, PREG_OFFSET_CAPTURE, $offset)) {
            $funcStart = (int) $match[0][1];
            $parenStart = $funcStart + strlen($match[0][0]) - 1;

            $depth = 1;
            $i = $parenStart + 1;
            $len = strlen($css);

            while ($i < $len && $depth > 0) {
                $char = $css[$i];
                if ('(' === $char) {
                    $depth++;
                }
                elseif (')' === $char) {
                    $depth--;
                }
                $i++;
            }

            if (0 === $depth) {
                $fullMatch = substr($css, $funcStart, $i - $funcStart);
                $placeholder = $this->preserve($fullMatch);
                $css = substr($css, 0, $funcStart) . $placeholder . substr($css, $i);
                $offset = $funcStart + strlen($placeholder);
            }
            else {
                $offset = $parenStart + 1;
            }
        }

        return $css;
    }

    /**
     * Restore preserved.
     *
     * @param string $css Css.
     * @return string
     */
    private function restorePreserved(string $css): string
    {
        if (empty($this->preserved)) {
            return $css;
        }

        $preserved = array_reverse($this->preserved, true);
        return str_replace(array_keys($preserved), array_values($preserved), $css);
    }
}
