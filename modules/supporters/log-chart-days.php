<?php
/**
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 */

/**
 * Get the Unix timestamp of each local day start through tomorrow.
 */
function wpopt_chart_day_boundaries(int $days, int $timestamp): array
{
    $utc = new DateTimeZone('UTC');
    $timezone = wps_timezone() ?? $utc;
    $today = (new DateTimeImmutable('@' . $timestamp))->setTimezone($timezone)->format('Y-m-d');
    $days = max(1, $days);
    $day = (new DateTimeImmutable($today, $utc))->modify('-' . ($days - 1) . ' days');
    $boundaries = [];

    for ($i = 0; $i <= $days; $i++, $day = $day->modify('+1 day')) {
        $key = $day->format('Y-m-d');
        $local = new DateTimeImmutable($key, $timezone);
        if ($i < $days && $local->format('Y-m-d') !== $key) {
            continue;
        }

        $start = $local->getTimestamp();
        // A backward clock change at midnight can give the same day two starts.
        $previous = $local->setTimestamp($start - DAY_IN_SECONDS);
        $earlier = $start + $local->getOffset() - $previous->getOffset();
        if ($earlier < $start && $local->setTimestamp($earlier)->format('Y-m-d H:i:s') === $key . ' 00:00:00') {
            $start = $earlier;
        }
        $boundaries[$local->format('Y-m-d')] = $start;
    }

    return $boundaries;
}

/**
 * Group stored UTC instants by site day without using the database session's time zone.
 */
function wpopt_chart_day_case(array $days, bool $datetime): array
{
    $comparison = $datetime ? 'sent_date_gmt >= %s' : 'time >= %d';
    $cases = [];
    $arguments = [];
    foreach (array_reverse($days, true) as $bucket => $start) {
        $cases[] = 'WHEN ' . $comparison . ' THEN %s';
        $arguments[] = $datetime ? wps_utc_time('mysql', $start) : $start;
        $arguments[] = $bucket;
    }
    return ['CASE ' . implode(' ', $cases) . ' END', $arguments];
}
