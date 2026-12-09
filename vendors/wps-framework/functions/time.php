<?php
/**
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 */

/**
 * Format a Unix timestamp in the site's time zone.
 *
 * The timestamp and U formats return an integer with the site's UTC offset.
 * Pass true for $localized to use WordPress locale names in display formats.
 */
function wps_time($format = 'timestamp', $offset = 0, $basetime = false, $localized = false)
{
    global $wp_locale;
    if ($format === 'zero') {
        return '0000-00-00 00:00:00';
    }

    $time = ($basetime === false || $basetime === null ? time() : (int)$basetime) + (int)$offset;
    $timestamp = $format === 'timestamp' || $format === 'U';
    if ($format === 'mysql') {
        $format = 'Y-m-d H:i:s';
    }

    $timezone = wps_timezone();
    if ($timezone === null) {
        return wps_utc_time($format, $time);
    }

    $date = new DateTimeImmutable('@' . $time);
    if ($timestamp) {
        return $time + $timezone->getOffset($date);
    }
    $date = $date->setTimezone($timezone);

    if (!$localized || strpbrk($format, 'DFlMaAr') === false || empty($wp_locale->month) || empty($wp_locale->weekday)) {
        $formatted = $date->format($format);
    }
    else {
        $format = preg_replace_callback('/\\\\.|r/s', static function ($token) {
            return $token[0] === 'r' ? DATE_RFC2822 : $token[0];
        }, $format);
        $month = $wp_locale->get_month($date->format('m'));
        $weekday = $wp_locale->get_weekday((int)$date->format('w'));
        $names = [
            'D' => $wp_locale->get_weekday_abbrev($weekday),
            'F' => $month,
            'l' => $weekday,
            'M' => $wp_locale->get_month_abbrev($month),
            'a' => $wp_locale->get_meridiem($date->format('a')),
            'A' => $wp_locale->get_meridiem($date->format('A')),
        ];
        $translated = preg_replace_callback('/\\\\.|[DFlMaA]/s', static function ($token) use ($names) {
            return isset($names[$token[0]]) ? addcslashes($names[$token[0]], '\\A..Za..z') : $token[0];
        }, $format);
        $formatted = $date->format($translated);
        if (function_exists('wp_maybe_decline_date')) {
            $formatted = wp_maybe_decline_date($formatted, $format);
        }
    }

    return $localized && function_exists('apply_filters') ? apply_filters('wp_date', $formatted, $format, $time, $timezone) : $formatted;
}

/**
 * Format an instant for fields that use UTC.
 */
function wps_utc_time($format, ?int $timestamp = null)
{
    $timestamp = $timestamp ?? time();
    if ($format === 'timestamp' || $format === 'U') {
        return $timestamp;
    }
    if ($format === 'zero') {
        return '0000-00-00 00:00:00';
    }

    static $utc = null;
    $utc = $utc ?? new DateTimeZone('UTC');
    return (new DateTimeImmutable('@' . $timestamp))->setTimezone($utc)->format($format === 'mysql' ? 'Y-m-d H:i:s' : $format);
}

/**
 * Get the active site's time zone when its options are available and valid.
 */
function wps_timezone(): ?DateTimeZone
{
    static $reading_options = false;
    static $cached_name = null;
    static $timezone = null;

    // A WordPress option filter can log an event during timezone lookup.
    if ($reading_options || !function_exists('get_option')
        || (defined('WPINC') && !isset($GLOBALS['wpdb']->options, $GLOBALS['wp_object_cache']))) {
        return null;
    }

    $reading_options = true;
    try {
        $name = get_option('timezone_string');
        if (!$name) {
            $hours = get_option('gmt_offset');
            $minutes = is_numeric($hours) && abs((float)$hours) < 24 ? (int)round((float)$hours * 60) : 0;
            $name = sprintf('%s%02d:%02d', $minutes < 0 ? '-' : '+', intdiv(abs($minutes), 60), abs($minutes) % 60);
        }
    }
    finally {
        $reading_options = false;
    }

    // Read the active site's settings on each call and reuse only the parsed zone.
    if ($name !== $cached_name) {
        $cached_name = $name;
        $timezone = null;
        if (is_string($name) && strpos($name, "\0") === false) {
            try {
                $timezone = new DateTimeZone($name);
            }
            catch (Exception $exception) {
                // Use UTC for an invalid site setting.
            }
        }
    }

    return $timezone;
}

/**
 * Parse a site-local date into Unix seconds. Pass false for UTC input.
 */
function wps_str_to_time(string $timestamp, $gmt = true): int
{
    $date = wps_parse_datetime($timestamp, $gmt);
    return $date === null ? 0 : $date->getTimestamp();
}

/**
 * Format a stored date in the site zone. Pass false for UTC input.
 */
function wps_format_datetime(string $format, ?string $value, bool $zoned = true, bool $localized = false)
{
    $date = wps_parse_datetime($value, $zoned);
    if ($date === null) {
        return false;
    }

    return wps_time($format, 0, $date->getTimestamp(), $localized);
}

function wps_parse_datetime(?string $value, bool $zoned = true): ?DateTimeImmutable
{
    if ($value === null || trim($value) === '') {
        return null;
    }

    $timezone = ($zoned ? wps_timezone() : null) ?? new DateTimeZone('UTC');
    try {
        return new DateTimeImmutable($value, $timezone);
    }
    catch (Exception $exception) {
        return null;
    }
}

function wps_timestr2seconds($time = '')
{
    if (!$time or !preg_match("#^(\d{2}):(\d{2})#", "$time", $matches))
        return 0;

    return $matches[1] * HOUR_IN_SECONDS + $matches[2] * MINUTE_IN_SECONDS;
}
