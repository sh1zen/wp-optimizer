<?php
/**
 * Functions.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2024.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

use WPS\core\CronActions;
use WPS\core\CronLock;
use WPOptimizer\core\PluginInit;
use WPOptimizer\modules\supporters\ImagesProcessor;

/**
 * Get the Unix timestamp of each local day start through tomorrow.
 *
 * @param int $days      Number of days.
 * @param int $timestamp Reference timestamp.
 * @return array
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
 *
 * @param array $days     Day boundaries.
 * @param bool  $datetime Whether the column is a datetime.
 * @return array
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

/**
 * Wpopt optimize image.
 *
 * @param string $path Path.
 * @param bool   $replace Replace.
 * @param array  $settings Settings.
 * @return mixed
 */
function wpopt_optimize_image(string $path, bool $replace = true, array $settings = [])
{
    if (!wps('wpopt')) {
        return false;
    }

    require_once WPOPT_SUPPORTERS . '/media/ImagesProcessor.class.php';

    $settings = array_merge(wps('wpopt')->settings->get('media'), $settings);

    $imageProcessor = ImagesProcessor::getInstance($settings);

    if ($imageProcessor->optimize_image($path, $replace, false) === \WPOptimizer\modules\supporters\IPC_SUCCESS) {
        return $imageProcessor->get_metadata('file');
    }

    return false;
}

/**
 * Optimize a folder and resume the packed job supplied by WordPress Cron.
 *
 * @param string|array $path Folder path on public calls, or the stored Cron job.
 * @param array        $settings Settings.
 */
function wpopt_optimize_media_path($path, array $settings = []): bool
{
    if (!wps('wpopt')) {
        return false;
    }

    $checkpoint = null;
    $continuation = is_array($path);
    if ($continuation) {
        // CronActions passes one array argument. Older events contain only path and settings.
        [$path, $settings, $checkpoint] = $path + [null, [], null];
    }
    if (!is_string($path) || strpos($path, "\0") !== false || !is_array($settings)) {
        return false;
    }
    if (null !== $checkpoint && (!is_array($checkpoint) || !is_string($checkpoint['root'] ?? null)
        || !is_string($checkpoint['next'] ?? null) || !is_array($checkpoint['offsets'] ?? null))) {
        return false;
    }

    require_once WPOPT_SUPPORTERS . '/media/ImagesProcessor.class.php';

    $settings = array_merge(wps('wpopt')->settings->get('media'), $settings);
    $ran = false;
    $hook = 'wpopt_optimize_media_path';
    $result = CronLock::run('wpopt:optimization', static function () use ($path, $settings, $checkpoint, $hook, &$ran): bool {
        $ran = true;
        $options = wps('wpopt')->options;
        if ($options->get('status', 'optimization', 'media', '', false) !== 'library-running'
            && !$options->upsert('status', 'optimization', 'running', 'media')) {
            return false;
        }

        try {
            $status = ImagesProcessor::getInstance($settings)->scan_dir($path, $checkpoint);
        }
        catch (\RuntimeException $error) {
            wps_log('Could not resume media folder optimization: ' . $error->getMessage(), 'cron', 'error');
            return false;
        }
        if (\WPOptimizer\modules\supporters\IPC_TIME_LIMIT === $status) {
            return CronActions::schedule_function($hook, $hook, time() + 30, [$path, $settings, $checkpoint]);
        }

        wpopt_remove_cron_hooks([$hook]);
        if ($options->get('status', 'optimization', 'media', '', false) === 'running') {
            $options->upsert('status', 'optimization', 'paused', 'media');
        }
        return \WPOptimizer\modules\supporters\IPC_SUCCESS === $status;
    });

    // A library batch may own the lock when WordPress consumes a folder continuation.
    return (!$ran && $continuation)
        ? CronActions::schedule_function($hook, $hook, time() + 30, [$path, $settings, $checkpoint])
        : $result;
}

/**
 * Wpopt remove cron hooks.
 *
 * @param array $hooks Hooks.
 * @return bool
 */
function wpopt_remove_cron_hooks(array $hooks): bool
{
    $removed = false;
    $crons = _get_cron_array();

    if (!is_array($crons)) {
        _set_cron_array(array());
        $crons = array();
        $removed = true;
    }

    foreach ($hooks as $hook) {
        $hook = (string)$hook;

        if ('' === $hook) {
            continue;
        }

        foreach ($crons as $timestamp => $cron) {
            if (!is_array($cron) || !isset($cron[$hook])) {
                continue;
            }

            unset($crons[$timestamp][$hook]);
            $removed = true;

            if (empty($crons[$timestamp])) {
                unset($crons[$timestamp]);
            }
        }
    }

    if ($removed) {
        ksort($crons);
        _set_cron_array($crons);
    }

    $events = get_option('wps#cron-events', array());

    if (is_array($events)) {
        foreach ($hooks as $hook) {
            unset($events[(string)$hook]);
        }

        update_option('wps#cron-events', array_filter($events), 'no');
    }

    return true;
}

/**
 * Wpopt cleanup media cron hooks.
 *
 * @return bool
 */
function wpopt_cleanup_media_cron_hooks(): bool
{
    return wpopt_remove_cron_hooks(array(
        'orphaned_media_scanner_cron_handler',
        'ipc_scanner_cron_handler',
        'wpopt_optimize_media_path',
    ));
}

/**
 * Wpopt minify html.
 *
 * @param mixed $html Html.
 * @param array $options Options.
 * @return mixed
 */
function wpopt_minify_html($html, $options = [])
{
    require_once WPOPT_SUPPORTERS . '/minifier/Minify.class.php';
    require_once WPOPT_SUPPORTERS . '/minifier/Minify_HTML.class.php';
    require_once WPOPT_SUPPORTERS . '/minifier/Minify_CSS.class.php';
    require_once WPOPT_SUPPORTERS . '/minifier/Minify_JS.class.php';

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
    require_once WPOPT_SUPPORTERS . '/minifier/Minify.class.php';
    require_once WPOPT_SUPPORTERS . '/minifier/Minify_CSS.class.php';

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
    require_once WPOPT_SUPPORTERS . '/minifier/Minify.class.php';
    require_once WPOPT_SUPPORTERS . '/minifier/Minify_JS.class.php';

    return \WPOptimizer\modules\supporters\Minify_JS::minify($css, $options);
}

/**
 * Wpopt record cache metric.
 *
 * @param string $layer Layer.
 * @param string $outcome Outcome.
 * @param int    $count Count.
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

/**
 * Wpopt get activity log password encryption key.
 *
 * @return string
 */
function wpopt_get_activity_log_password_encryption_key(): string
{
    static $key = null;

    if (is_string($key)) {
        return $key;
    }

    $key_material = implode('|', [
        wp_salt('auth'),
        wp_salt('secure_auth'),
        wp_salt('logged_in'),
        'wpopt-activity-log-password',
    ]);

    $key = hash('sha256', $key_material, true);

    return $key;
}

/**
 * Wpopt encrypt activity log password.
 *
 * @param string $password Password.
 * @return array
 */
function wpopt_encrypt_activity_log_password(string $password): array
{
    $payload = [
        'password_encrypted' => '',
        'password_present'   => '' !== $password,
        'enc_version'        => 1,
    ];

    if ('' === $password || !function_exists('openssl_encrypt')) {
        return $payload;
    }

    $cipher = 'aes-256-gcm';
    $iv_length = openssl_cipher_iv_length($cipher);

    if (!is_int($iv_length) || $iv_length <= 0) {
        return $payload;
    }

    try {
        $iv = random_bytes($iv_length);
    }
    catch (\Exception $exception) {
        return $payload;
    }

    $tag = '';
    $ciphertext = openssl_encrypt(
        $password,
        $cipher,
        wpopt_get_activity_log_password_encryption_key(),
        OPENSSL_RAW_DATA,
        $iv,
        $tag,
        'wpopt-activity-log-password-v1'
    );

    if (!is_string($ciphertext) || '' === $ciphertext || !is_string($tag) || '' === $tag) {
        return $payload;
    }

    $encoded_payload = wp_json_encode([
        'v'   => 1,
        'iv'  => base64_encode($iv),
        'tag' => base64_encode($tag),
        'ct'  => base64_encode($ciphertext),
    ]);

    if (!is_string($encoded_payload) || '' === $encoded_payload) {
        return $payload;
    }

    $payload['password_encrypted'] = base64_encode($encoded_payload);

    return $payload;
}

/**
 * Wpopt decrypt activity log password.
 *
 * @param mixed $payload Payload.
 * @return string
 */
function wpopt_decrypt_activity_log_password($payload): string
{
    if (!is_array($payload)) {
        return '';
    }

    $encrypted_payload = $payload['password_encrypted'] ?? '';

    if (!is_string($encrypted_payload) || '' === $encrypted_payload || !function_exists('openssl_decrypt')) {
        return '';
    }

    $decoded_payload = base64_decode($encrypted_payload, true);

    if (!is_string($decoded_payload) || '' === $decoded_payload) {
        return '';
    }

    $decoded_payload = json_decode($decoded_payload, true);

    if (!is_array($decoded_payload) || (int)($decoded_payload['v'] ?? 0) !== 1) {
        return '';
    }

    $iv = base64_decode((string)($decoded_payload['iv'] ?? ''), true);
    $tag = base64_decode((string)($decoded_payload['tag'] ?? ''), true);
    $ciphertext = base64_decode((string)($decoded_payload['ct'] ?? ''), true);

    if (!is_string($iv) || !is_string($tag) || !is_string($ciphertext) || '' === $tag) {
        return '';
    }

    $decrypted = openssl_decrypt(
        $ciphertext,
        'aes-256-gcm',
        wpopt_get_activity_log_password_encryption_key(),
        OPENSSL_RAW_DATA,
        $iv,
        $tag,
        'wpopt-activity-log-password-v1'
    );

    return is_string($decrypted) ? $decrypted : '';
}

