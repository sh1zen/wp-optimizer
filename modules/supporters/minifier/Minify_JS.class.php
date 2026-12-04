<?php
/**
 * Minify js.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2024.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

namespace WPOptimizer\modules\supporters;

/**
 * JSMin.php - High-performance PHP implementation of Douglas Crockford's JSMin.
 *
 * Compatible with PHP 7.4 - 8.5
 * Optimized for speed with minimal memory allocations.
 *
 * @package JSMin
 * @license http://opensource.org/licenses/mit-license.php MIT License
 */
class Minify_JS extends Minify
{
    /**
     * Current character A.
     *
     * @var string|null
     */
    protected ?string $a = "\n";

    /**

     * Current character B.
     *
     * @var string|null
     */
    protected ?string $b = '';

    /**

     * Current position in input.
     *
     * @var int
     */
    protected int $idx = 0;

    /**

     * Length of input.
     *
     * @var int
     */
    protected int $len = 0;

    /**

     * Lookahead character.
     *
     * @var string|null
     */
    protected ?string $look = null;

    /**

     * Output buffer.
     *
     * @var string
     */
    protected string $out = '';

    /**

     * Last byte written to output.
     *
     * @var string
     */
    protected string $lastOut = '';

    /**

     * Kept comment buffer.
     *
     * @var string
     */
    protected string $kept = '';

    /**
     * Lookup table for alphanumeric chars.
     *
     * @var array<int, bool>
     */
    protected static array $alphaNum = [];

    /**
     * Lookup table for regexp prefix chars.
     *
     * @var array<string, bool>
     */
    protected static array $regexpPre = [];

    /**
     * Lookup table for newline context chars.
     *
     * @var array<string, bool>
     */
    protected static array $nlContext = [];

    /**
     * Lookup table for space context chars.
     *
     * @var array<string, bool>
     */
    protected static array $spContext = [];

    /**
     * Initialize lookup tables (called once)
     */
    protected static function initLookups(): void
    {
        if (!empty(self::$alphaNum)) {
            return;
        }

        // Alphanumeric: a-z, A-Z, 0-9, _, $, \, and > 126.
        for ($i = 0; $i < 256; $i++) {
            self::$alphaNum[$i] = (
                ($i >= 97 && $i <= 122) ||  // a-z.
                ($i >= 65 && $i <= 90) ||   // A-Z.
                ($i >= 48 && $i <= 57) ||   // 0-9
                95 === $i || 36 === $i || 92 === $i || // _ $ \
                $i > 126
            );
        }

        // Chars that indicate a regexp follows.
        foreach (str_split('(,=:[!&|?+-~*{;') as $c) {
            self::$regexpPre[$c] = true;
        }

        // Chars relevant for newline context.
        foreach (str_split('{[(+-!~') as $c) {
            self::$nlContext[$c] = true;
        }

        // Chars relevant for space context.
        foreach (str_split('}])+-"\'') as $c) {
            self::$spContext[$c] = true;
        }
    }

    /**
     * Main minification process
     */
    public function run(): void
    {
        self::initLookups();

        // Handle mbstring overload (PHP < 8.0 only).
        $mbEnc = null;
        if (PHP_VERSION_ID < 80000 && function_exists('mb_strlen')) {
            $overload = (int)@ini_get('mbstring.func_overload');
            if ($overload & 2) {
                $mbEnc = mb_internal_encoding();
                mb_internal_encoding('8bit');
            }
        }

        $content = $this->content;

        // Remove UTF-8 BOM.
        if (isset($content[0]) && "\xef" === $content[0] && isset($content[1], $content[2])) {
            $content = substr($content, 3);
        }

        // Initialize state.
        $this->len = strlen($content);
        $this->content = $content;
        $this->idx = 0;
        $this->out = '';
        $this->a = "\n";
        $this->b = '';
        $this->look = null;
        $this->lastOut = '';
        $this->kept = '';

        // Pre-size output buffer (estimate ~70% of input).
        if ($this->len > 1000) {
            $this->out = str_repeat(' ', (int)($this->len * 0.7));
            $this->out = '';
        }

        $this->actionDeleteAB();

        while (null !== $this->a) {
            $a = $this->a;
            $b = $this->b;

            if (' ' === $a) {
                if (('+' === $this->lastOut || '-' === $this->lastOut) && $b === $this->lastOut) {
                    $this->actionKeepA();
                }
                elseif (null !== $b && isset(self::$alphaNum[ord($b)]) && self::$alphaNum[ord($b)]) {
                    $this->actionKeepA();
                }
                else {
                    $this->actionDeleteA();
                }
            }
            elseif ("\n" === $a) {
                if (' ' === $b) {
                    $this->actionDeleteAB();
                }
                elseif (null === $b || (!isset(self::$nlContext[$b]) && (null === $b || !isset(self::$alphaNum[ord($b)]) || !self::$alphaNum[ord($b)]))) {
                    $this->actionDeleteA();
                }
                else {
                    $this->actionKeepA();
                }
            }
            elseif (null === $a || !isset(self::$alphaNum[ord($a)]) || !self::$alphaNum[ord($a)]) {
                if (' ' === $b || ("\n" === $b && !isset(self::$spContext[$a]))) {
                    $this->actionDeleteAB();
                }
                else {
                    $this->actionKeepA();
                }
            }
            else {
                $this->actionKeepA();
            }
        }

        if (null !== $mbEnc) {
            mb_internal_encoding($mbEnc);
        }

        $this->content = trim($this->out);
    }

    /**
     * Output A, copy B to A, get next B
     */
    protected function actionKeepA(): void
    {
        if (null !== $this->a) {
            $this->out .= $this->a;
            $this->lastOut = $this->a;
        }

        if ('' !== $this->kept) {
            $this->out = rtrim($this->out, "\n") . $this->kept;
            $this->kept = '';
        }

        $this->a = $this->b;

        if ("'" === $this->a || '"' === $this->a || '`' === $this->a) {
            $this->processString();
        }

        $this->b = $this->next();

        if ('/' === $this->b && $this->isRegexp()) {
            $this->processRegexp();
        }
    }

    /**
     * Copy B to A, get next B
     */
    protected function actionDeleteA(): void
    {
        $this->a = $this->b;

        if ("'" === $this->a || '"' === $this->a || '`' === $this->a) {
            $this->processString();
        }

        $this->b = $this->next();

        if ('/' === $this->b && $this->isRegexp()) {
            $this->processRegexp();
        }
    }

    /**
     * Get next B (handles "a + ++b" case)
     */
    protected function actionDeleteAB(): void
    {
        // Check for "+ +" or "- -" case.
        if (' ' === $this->b && ('+' === $this->a || '-' === $this->a)) {
            if (isset($this->content[$this->idx]) && $this->content[$this->idx] === $this->a) {
                $this->actionKeepA();
                return;
            }
        }

        $this->b = $this->next();

        if ('/' === $this->b && $this->isRegexp()) {
            $this->processRegexp();
        }
    }

    /**
     * Process string or template literal
     *
     * @throws \Exception If the operation cannot be completed.
     */
    protected function processString(): void
    {
        $delim = $this->a;
        $content = &$this->content;
        $idx = &$this->idx;
        $len = $this->len;
        $out = &$this->out;

        while (true) {
            $out .= $this->a;
            $this->lastOut = $this->a;

            // Inline get() for performance.
            if (null !== $this->look) {
                $c = $this->look;
                $this->look = null;
            }
            elseif ($idx < $len) {
                $c = $content[$idx++];
                $ord = ord($c);
                if ($ord < 32 && "\n" !== $c) {
                    $c = ("\r" === $c) ? "\n" : ' ';
                }
            }
            else {
                $c = null;
            }

            $this->a = $c;

            if ($c === $delim) {
                return;
            }

            if ('`' !== $delim && (null === $c || ord($c) <= 10)) {
                throw new \Exception("JSMin: Unterminated string at byte " . ($idx - 1));
            }

            if ('\\' === $c) {
                $out .= $c;
                $this->lastOut = $c;

                // Get escaped char.
                if (null !== $this->look) {
                    $this->a = $this->look;
                    $this->look = null;
                }
                elseif ($idx < $len) {
                    $c = $content[$idx++];
                    $ord = ord($c);
                    $this->a = ($ord < 32 && "\n" !== $c) ? (("\r" === $c) ? "\n" : ' ') : $c;
                }
                else {
                    $this->a = null;
                }
            }
        }
    }

    /**
     * Process regexp literal
     *
     * @throws \Exception If the operation cannot be completed.
     */
    protected function processRegexp(): void
    {
        $this->out .= ($this->a ?? '') . '/';
        $content = &$this->content;
        $idx = &$this->idx;
        $len = $this->len;
        $out = &$this->out;

        while (true) {
            // Inline get().
            if (null !== $this->look) {
                $c = $this->look;
                $this->look = null;
            }
            elseif ($idx < $len) {
                $c = $content[$idx++];
                $ord = ord($c);
                if ($ord < 32 && "\n" !== $c) {
                    $c = ("\r" === $c) ? "\n" : ' ';
                }
            }
            else {
                $c = null;
            }

            $this->a = $c;

            if ('[' === $c) {
                // Character class.
                while (true) {
                    $out .= $this->a;

                    if (null !== $this->look) {
                        $c = $this->look;
                        $this->look = null;
                    }
                    elseif ($idx < $len) {
                        $c = $content[$idx++];
                        $ord = ord($c);
                        if ($ord < 32 && "\n" !== $c) {
                            $c = ("\r" === $c) ? "\n" : ' ';
                        }
                    }
                    else {
                        $c = null;
                    }

                    $this->a = $c;

                    if (']' === $c) break;
                    if (null === $c || ord($c) <= 10) {
                        throw new \Exception("JSMin: Unterminated RegExp class at byte $idx");
                    }
                    if ('\\' === $c) {
                        $out .= $c;
                        if (null !== $this->look) {
                            $this->a = $this->look;
                            $this->look = null;
                        }
                        elseif ($idx < $len) {
                            $c = $content[$idx++];
                            $ord = ord($c);
                            $this->a = ($ord < 32 && "\n" !== $c) ? (("\r" === $c) ? "\n" : ' ') : $c;
                        }
                        else {
                            $this->a = null;
                        }
                    }
                }
            }

            if ('/' === $c) {
                $this->b = $this->next();
                return;
            }

            if (null === $c || ord($c) <= 10) {
                throw new \Exception("JSMin: Unterminated RegExp at byte $idx");
            }

            if ('\\' === $c) {
                $out .= $c;
                if (null !== $this->look) {
                    $c = $this->look;
                    $this->look = null;
                }
                elseif ($idx < $len) {
                    $c = $content[$idx++];
                    $ord = ord($c);
                    if ($ord < 32 && "\n" !== $c) {
                        $c = ("\r" === $c) ? "\n" : ' ';
                    }
                }
                else {
                    $c = null;
                }
                $this->a = $c;
            }

            $out .= $this->a ?? '';
            $this->lastOut = $this->a ?? '';
        }
    }

    /**
     * Get next character (inline-optimized)
     */
    protected function get(): ?string
    {
        if (null !== $this->look) {
            $c = $this->look;
            $this->look = null;
            return $c;
        }

        if ($this->idx >= $this->len) {
            return null;
        }

        $c = $this->content[$this->idx++];
        $ord = ord($c);

        if ($ord >= 32 || "\n" === $c) {
            return $c;
        }

        return ("\r" === $c) ? "\n" : ' ';
    }

    /**
     * Get next character, skipping comments
     */
    protected function next(): ?string
    {
        $c = $this->get();

        if ('/' !== $c) {
            return $c;
        }

        // Peek next char.
        if ($this->idx < $this->len) {
            $peek = $this->content[$this->idx];
        }
        else {
            return $c;
        }

        if ('/' === $peek) {
            $this->idx++;
            $this->consumeSingleComment();
            return "\n";
        }

        if ('*' === $peek) {
            $this->idx++;
            $this->consumeMultiComment();
            return ' ';
        }

        return $c;
    }

    /**
     * Consume single-line comment
     */
    protected function consumeSingleComment(): void
    {
        $content = &$this->content;
        $idx = &$this->idx;
        $len = $this->len;
        $start = $idx;

        while ($idx < $len) {
            $c = $content[$idx++];
            if ("\n" === $c || "\r" === $c) {
                // Check for IE conditional.
                $comment = substr($content, $start, $idx - $start - 1);
                if (isset($comment[0]) && '@' === $comment[0] && preg_match('/^@(?:cc_on|if|elif|else|end)\b/', $comment)) {
                    $this->kept .= "//{$comment}\n";
                }
                return;
            }
        }
    }

    /**
     * Consume multi-line comment
     *
     * @throws \Exception If the operation cannot be completed.
     */
    protected function consumeMultiComment(): void
    {
        $content = &$this->content;
        $idx = &$this->idx;
        $len = $this->len;
        $start = $idx;

        while ($idx < $len) {
            $c = $content[$idx++];

            if ('*' === $c && $idx < $len && '/' === $content[$idx]) {
                $idx++;
                $comment = substr($content, $start, $idx - $start - 2);

                if (isset($comment[0])) {
                    if ('!' === $comment[0]) {
                        $this->kept .= ('' === $this->kept ? "\n" : '') . "/*{$comment}*/\n";
                    }
                    elseif ('@' === $comment[0] && preg_match('/^@(?:cc_on|if|elif|else|end)\b/', $comment)) {
                        $this->kept .= "/*{$comment}*/";
                    }
                }
                return;
            }
        }

        throw new \Exception("JSMin: Unterminated comment at byte $idx");
    }

    /**
     * Check if current position indicates a regexp literal
     */
    protected function isRegexp(): bool
    {
        $a = $this->a;

        if (null !== $a && isset(self::$regexpPre[$a])) {
            return true;
        }

        if (' ' === $a || "\n" === $a) {
            if (strlen($this->out) < 2) {
                return true;
            }
        }

        // Check for keywords.
        $out = $this->out;
        $outLen = strlen($out);

        // Quick check: must end with a keyword char.
        if (0 === $outLen) {
            return false;
        }

        $lastChar = $out[$outLen - 1];

        // Keywords end with: e(case,else,typeof), n(in,return).
        if ('e' !== $lastChar && 'n' !== $lastChar) {
            return false;
        }

        // Check each keyword.
        $keywords = ['case' => 4, 'else' => 4, 'in' => 2, 'return' => 6, 'typeof' => 6];

        foreach ($keywords as $kw => $kwLen) {
            if ($outLen >= $kwLen) {
                $pos = $outLen - $kwLen;
                if (substr($out, $pos, $kwLen) === $kw) {
                    // Check char before keyword.
                    if (0 === $pos) {
                        if (' ' === $a || "\n" === $a) $this->a = '';
                        return true;
                    }
                    $before = $out[$pos - 1];
                    if (!isset(self::$alphaNum[ord($before)]) || !self::$alphaNum[ord($before)]) {
                        if (' ' === $a || "\n" === $a) $this->a = '';
                        return true;
                    }
                }
            }
        }

        return false;
    }
}