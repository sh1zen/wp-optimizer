<?php
/**
 * Backward-compatible loader for the static cache runtime.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

namespace WPOptimizer\modules\supporters;

require_once __DIR__ . '/cache_dispatcher.class.php';
require_once __DIR__ . '/staticcache_rules.class.php';
require_once __DIR__ . '/cache_request_policy.class.php';
require_once __DIR__ . '/staticcache_direct.class.php';
require_once __DIR__ . '/staticcache_runtime.class.php';
