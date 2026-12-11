<?php
/**
 * Request cache metrics.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

/**
 * Record cache hits or misses for the current request.
 *
 * @param string $layer   Cache layer.
 * @param string $outcome Either hit or miss.
 * @param int    $count   Number of lookups.
 * @return void
 */
function wpopt_record_cache_metric(string $layer, string $outcome, int $count = 1): void
{
    if ($count < 1) {
        return;
    }

    if (!isset($GLOBALS['wpopt_request_cache_metrics']) || !is_array($GLOBALS['wpopt_request_cache_metrics'])) {
        $GLOBALS['wpopt_request_cache_metrics'] = array(
            'cache_hits'         => 0,
            'cache_misses'       => 0,
            'db_cache_hits'      => 0,
            'db_cache_misses'    => 0,
            'query_cache_hits'   => 0,
            'query_cache_misses' => 0,
        );
    }

    $layer = 'query' === $layer ? 'query' : 'db';
    $outcome = 'miss' === $outcome ? 'miss' : 'hit';

    $GLOBALS['wpopt_request_cache_metrics']['hit' === $outcome ? 'cache_hits' : 'cache_misses'] += $count;

    if ('query' === $layer) {
        $GLOBALS['wpopt_request_cache_metrics']['hit' === $outcome ? 'query_cache_hits' : 'query_cache_misses'] += $count;
        return;
    }

    $GLOBALS['wpopt_request_cache_metrics']['hit' === $outcome ? 'db_cache_hits' : 'db_cache_misses'] += $count;
}

/**
 * Wpopt get request cache metrics.
 *
 * @return array
 */
function wpopt_get_request_cache_metrics(): array
{
    $metrics = isset($GLOBALS['wpopt_request_cache_metrics']) && is_array($GLOBALS['wpopt_request_cache_metrics'])
        ? $GLOBALS['wpopt_request_cache_metrics']
        : array();

    $metrics = array_merge(
        array(
            'cache_hits'         => 0,
            'cache_misses'       => 0,
            'db_cache_hits'      => 0,
            'db_cache_misses'    => 0,
            'query_cache_hits'   => 0,
            'query_cache_misses' => 0,
        ),
        $metrics
    );

    $metrics['db_cache_hits'] = max(0, absint($metrics['db_cache_hits']));
    $metrics['db_cache_misses'] = max(0, absint($metrics['db_cache_misses']));
    $metrics['query_cache_hits'] = max(0, absint($metrics['query_cache_hits']));
    $metrics['query_cache_misses'] = max(0, absint($metrics['query_cache_misses']));
    $metrics['cache_hits'] = $metrics['db_cache_hits'] + $metrics['query_cache_hits'];
    $metrics['cache_misses'] = $metrics['db_cache_misses'] + $metrics['query_cache_misses'];

    return $metrics;
}
