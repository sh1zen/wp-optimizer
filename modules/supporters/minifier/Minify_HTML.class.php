<?php
/**
 * Minify html.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2024.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

namespace WPOptimizer\modules\supporters;

/**
 * Minify html class.
 */
class Minify_HTML extends Minify
{
    /**
     * Is xhtml.
     *
     * @var bool
     */
    private bool $isXhtml;
    /**
     * Keep comments.
     *
     * @var bool
     */
    protected bool $keepComments;
    /**
     * Multi process.
     *
     * @var bool
     */
    protected bool $multiProcess;

    /**
     * Replacement hash.
     *
     * @var string
     */
    private string $_replacementHash;
    /**
     * Placeholders.
     *
     * @var array
     */
    private array $_placeholders = [];
    /**
     * Placeholder count.
     *
     * @var int
     */
    private int $_placeholderCount = 0;

    // Pre-compiled regex patterns (compiled once, reused).
    private const PATTERN_OPAQUE = <<<'REGEX'
~<!--(?<comment>[\s\S]*?)-->|(?<open><(?<tag>script|style|textarea|title)(?=[\s/>])(?:[^"'<>]|"[^"]*"|'[^']*')*>)(?<body>[\s\S]*?)</\k<tag>\s*>|(?<markup></?[a-z](?:[^"'<>]|"[^"]*"|'[^']*')*>)~i
REGEX;
    private const PATTERN_PRE = <<<'REGEX'
~<pre(?=[\s/>])(?:[^"'<>]|"[^"]*"|'[^']*')*>[\s\S]*?</pre\s*>~i
REGEX;
    private const PATTERN_DATA_URI = '~(=(["\'])data:.*\2)~Ui';
    private const PATTERN_TRIM_LINES = '~^\s+|\s+$~mu';
    private const PATTERN_OUTSIDE_TAG = '~>([^<]+)<~';
    private const PATTERN_OPEN_TAG = '~(<[a-z-]+)\s+([^>]+>)~iu';
    private const PATTERN_CDATA_CHECK = '~[<&]|--|]]>~';
    private const PATTERN_HTML_COMMENT_CSS = '~^\s*<!--|-->\s*$~';
    private const PATTERN_HTML_COMMENT_JS = '~^\s*<!--\s*|\s*(?://)?\s*-->\s*$~u';

    /**
     * Set up the instance.
     *
     * @param string $html Html.
     * @param array  $options Options.
     */
    public function __construct(string $html, array $options = [])
    {
        $options += [
            'minify_css'    => false,
            'minify_js'     => false,
            'comments'      => false,
            'multi_process' => false
        ];

        parent::__construct($html, $options);

        $this->isXhtml = strpos($this->content, '<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML') !== false;
        $this->keepComments = $options['comments'];
        $this->multiProcess = $options['multi_process'];

        // Select once per request; this digest identifies temporary placeholders.
        static $hashAlgorithm = null;
        $hashAlgorithm ??= in_array('xxh3', hash_algos(), true) ? 'xxh3' : 'md5';
        $this->_replacementHash = '%MINIFYHTML' . hash($hashAlgorithm, $this->content) . '_';
    }

    /**
     * Run.
     *
     * @return void
     */
    public function run(): void
    {
        $this->_placeholders = [];
        $this->_placeholderCount = 0;

        // Noptimize.
        $this->content = $this->hide_noptimize($this->content);

        $this->process();

        // Restore noptimize.
        $this->content = $this->restore_noptimize($this->content);

        // Fixes for Revslider data attribs.
        if (apply_filters('wpopt_minify_filter_dataattrib', false)) {
            $this->content = preg_replace(
                ['~\n(data-.*$)\n~Um', '~<[^>]*(="[^"\'<>\s]*)(\w)~'],
                [' $1 ', '$1 $2'],
                $this->content
            );
        }
    }

    /**
     * Process.
     *
     * @return void
     */
    protected function process(): void
    {
        $content = $this->content;

        // Consume raw-text blocks and comments in document order.
        $content = preg_replace_callback(self::PATTERN_OPAQUE, function (array $match): string {
            if (isset($match['markup'])) { return $match[0]; }
            switch (strtolower($match['tag'] ?? '')) {
                case 'script':
                    return $this->_removeScriptCB($match['open'], $match['body']);
                case 'style':
                    return $this->_removeStyleCB($match['open'], $match['body']);
                case '':
                    $comment = $match['comment'];
                    if (!$this->keepComments && ($comment[0] ?? '') !== '[' && strpos($comment, '<![') === false) {
                        return '';
                    }
            }
            return $this->_reservePlace($match[0]);
        }, $content);
        $content = preg_replace_callback(self::PATTERN_PRE, function (array $match): string {
            return $this->_reservePlace($match[0]);
        }, $content);

        // Replace data: URIs with placeholders.
        $content = preg_replace_callback(self::PATTERN_DATA_URI, [$this, '_removeDataURICB'], $content);

        // Trim each line.
        $content = preg_replace(self::PATTERN_TRIM_LINES, ' ', $content);

        // Keep each text boundary's space. CSS can lay out adjacent tags inline.
        $content = preg_replace_callback(self::PATTERN_OUTSIDE_TAG, [$this, '_outsideTagCB'], $content);

        // Normalize whitespace in open tags.
        $content = preg_replace(self::PATTERN_OPEN_TAG, '$1 $2', $content);

        // Restore placeholders (reverse order).
        if ($this->_placeholders) {
            $keys = array_keys($this->_placeholders);
            $values = array_values($this->_placeholders);

            // Reverse for correct nesting order.
            $keys = array_reverse($keys);
            $values = array_reverse($values);

            $content = str_replace($keys, $values, $content);

            if ($this->multiProcess) {
                $content = str_replace($keys, $values, $content);
            }
        }

        $this->content = $content;
    }

    /**
     * Outside tag cb.
     *
     * @param array $m M.
     * @return string
     */
    protected function _outsideTagCB(array $m): string
    {
        return '>' . preg_replace('~^[ \t\r\n\f]+|[ \t\r\n\f]+$~', ' ', $m[1]) . '<';
    }

    /**
     * Reserve place.
     *
     * @param string $content Content.
     * @return string
     */
    protected function _reservePlace(string $content): string
    {
        $placeholder = $this->_replacementHash . $this->_placeholderCount++ . '%';
        $this->_placeholders[$placeholder] = $content;
        return $placeholder;
    }

    /**
     * Remove data uricb.
     *
     * @param array $m M.
     * @return string
     */
    protected function _removeDataURICB(array $m): string
    {
        return $this->_reservePlace($m[1]);
    }

    /**
     * Remove style cb.
     *
     * @param string $openStyle Open style.
     * @param string $css Css.
     * @return string
     */
    private function _removeStyleCB(string $openStyle, string $css): string
    {
        // Remove HTML comments.
        $css = preg_replace(self::PATTERN_HTML_COMMENT_CSS, '', $css);

        // Remove CDATA section markers.
        if (strpos($css, '<![CDATA[') !== false) {
            $css = str_replace(['<![CDATA[', ']]>'], '', $css);
        }

        $css = $this->options['minify_css'] ? Minify_CSS::minify($css) : trim($css);

        if ($this->isXhtml && preg_match(self::PATTERN_CDATA_CHECK, $css)) {
            return $this->_reservePlace("{$openStyle}/*<![CDATA[*/{$css}/*]]>*/</style>");
        }

        return $this->_reservePlace("{$openStyle}{$css}</style>");
    }

    /**
     * Remove script cb.
     *
     * @param string $openScript Open script.
     * @param string $js Js.
     * @return string
     */
    private function _removeScriptCB(string $openScript, string $js): string
    {
        if (!$this->keepComments) {
            // Remove HTML comments.
            $js = preg_replace(self::PATTERN_HTML_COMMENT_JS, '', $js);

            // Remove CDATA section markers.
            if (strpos($js, '<![CDATA[') !== false) {
                $js = str_replace(['<![CDATA[', ']]>'], '', $js);
            }
        }

        $js = $this->options['minify_js'] ? Minify_JS::minify($js) : trim($js);

        if ($this->isXhtml && preg_match(self::PATTERN_CDATA_CHECK, $js)) {
            return $this->_reservePlace("{$openScript}/*<![CDATA[*/{$js}/*]]>*/</script>");
        }

        return $this->_reservePlace("{$openScript}{$js}</script>");
    }
}
