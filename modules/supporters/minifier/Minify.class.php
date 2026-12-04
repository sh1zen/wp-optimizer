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

namespace WPOptimizer\modules\supporters;

use WPS\core\StringHelper;
use WPS\core\UtilEnv;

/**
 * Minify class.
 */
class Minify
{
    /**
     * Content.
     *
     * @var string
     */
    protected string $content;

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
    protected bool $multiProcess = false;

    /**
     * Options.
     *
     * @var array
     */
    protected array $options;

    /**
     * Set up the instance.
     *
     * @param mixed $content Content.
     * @param array $options Options.
     */
    public function __construct($content, $options = [])
    {
        $this->content = str_replace("\r\n", "\n", trim($content));
        $this->options = $options;

        $this->keepComments = isset($options['comments']) && UtilEnv::to_boolean($options['comments']);
    }

    /**
     * Minify.
     *
     * @param mixed $content Content.
     * @param array $options Options.
     * @return mixed
     */
    public static function minify($content, $options = [])
    {
        $minifier = new static($content, $options);

        $minifier->run();

        return $minifier->export();
    }

    /**
     * Run.
     *
     * @return void
     */
    public function run()
    {
    }

    /**
     * Export.
     *
     * @return mixed
     */
    public function export()
    {
        return $this->content;
    }

    /**
     * Hides everything between noptimize-comment tags.
     *
     * @param string $markup Markup to process.
     *
     * @return string
     */
    protected final function hide_noptimize($markup): string
    {
        return StringHelper::replace_contents_with_marker_if_exists(
            'NOPTIMIZE',
            '/<!--\s?noptimize\s?-->/',
            '#<!--\s?noptimize\s?-->.*?<!--\s?/\s?noptimize\s?-->#is',
            $markup
        );
    }

    /**
     * Unhide noptimize-tags.
     *
     * @param string $markup Markup to process.
     *
     * @return string
     */
    protected final function restore_noptimize($markup): string
    {
        return StringHelper::restore_marked_content('NOPTIMIZE', $markup);
    }

    /**
     * "Hides" content within HTML comments using a regex-based replacement
     * if HTML comment markers are found.
     * `<!--example-->` becomes `%%COMMENTS%%ZXhhbXBsZQ==%%COMMENTS%%`
     *
     * @param string $markup Markup to process.
     *
     * @return string
     */
    protected final function hide_comments($markup): string
    {
        return StringHelper::replace_contents_with_marker_if_exists(
            'COMMENTS',
            '<!--',
            '#<!--.*?-->#is',
            $markup
        );
    }

    /**
     * Restores original HTML comment markers inside a string whose HTML
     * comments have been "hidden" by using `hide_comments()`.
     *
     * @param string $markup Markup to process.
     *
     * @return string
     */
    protected final function restore_comments($markup): string
    {
        return StringHelper::restore_marked_content('COMMENTS', $markup);
    }
}