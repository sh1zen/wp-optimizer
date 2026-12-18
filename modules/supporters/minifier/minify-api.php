<?php
/**
 * Minify API.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

/**
 * Minify an HTML string.
 *
 * @param string $html    HTML.
 * @param array  $options Options.
 * @return string
 */
function wpopt_minify_html($html, $options = [])
{
    require_once __DIR__ . '/Minify.class.php';
    require_once __DIR__ . '/Minify_HTML.class.php';
    require_once __DIR__ . '/Minify_CSS.class.php';
    require_once __DIR__ . '/Minify_JS.class.php';

    return \WPOptimizer\modules\supporters\Minify_HTML::minify($html, $options);
}

/**
 * Wpopt minify css.
 *
 * @param mixed $css Css.
 * @param array $options Options.
 * @return mixed
 */
function wpopt_minify_css($css, $options = [])
{
    require_once __DIR__ . '/Minify.class.php';
    require_once __DIR__ . '/Minify_CSS.class.php';

    return \WPOptimizer\modules\supporters\Minify_CSS::minify($css, $options);
}

/**
 * Wpopt minify javascript.
 *
 * @param mixed $css Css.
 * @param array $options Options.
 * @return mixed
 */
function wpopt_minify_javascript($css, $options = [])
{
    require_once __DIR__ . '/Minify.class.php';
    require_once __DIR__ . '/Minify_JS.class.php';

    return \WPOptimizer\modules\supporters\Minify_JS::minify($css, $options);
}
