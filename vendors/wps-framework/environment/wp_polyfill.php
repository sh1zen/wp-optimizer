<?php
/**
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 */

if (!function_exists('wp_doing_ajax')) {
    function wp_doing_ajax()
    {
        return apply_filters('wp_doing_ajax', defined('DOING_AJAX') and DOING_AJAX);
    }
}

if (!function_exists('wp_doing_cron')) {
    function wp_doing_cron()
    {
        return apply_filters('wp_doing_cron', defined('DOING_CRON') and DOING_CRON);
    }
}

/**
 * Normalize a filesystem path.
 */
if (!function_exists('wp_normalize_path')) {
    /**
     * WordPress function to normalize a filesystem path; was added to WP core in WP 3.9
     *
     * @see wp_normalize_path() https://developer.wordpress.org/reference/functions/wp_normalize_path/#source for the original source code
     *
     * @param string $path Path to normalize.
     * @return string Normalized path.
     */
    function wp_normalize_path($path)
    {
        $wrapper = '';
        if (wp_is_stream($path)) {
            list($wrapper, $path) = explode('://', $path, 2);
            $wrapper .= '://';
        }
        // Standardise all paths to use /
        $path = str_replace('\\', '/', $path);
        // Replace multiple slashes down to a singular, allowing for network shares having two slashes.
        $path = preg_replace('|(?<=.)/+|', '/', $path);
        // Windows paths should uppercase the drive letter
        if (':' === substr($path, 1, 1)) {
            $path = ucfirst($path);
        }
        return $wrapper . $path;
    }
}

// WordPress 5.5 separated raw reads from registered metadata defaults.
if (!function_exists('get_metadata_raw')) {
    function get_metadata_raw($meta_type, $object_id, $meta_key = '', $single = false)
    {
        if (!$meta_type || !is_numeric($object_id)) {
            return false;
        }

        $object_id = absint($object_id);
        if (!$object_id) {
            return false;
        }

        $value = apply_filters("get_{$meta_type}_metadata", null, $object_id, $meta_key, $single, $meta_type);
        if ($value !== null) {
            return $single && is_array($value) ? $value[0] : $value;
        }

        $cache = wp_cache_get($object_id, $meta_type . '_meta');
        if (!$cache || !is_array($cache)) {
            $cache = update_meta_cache($meta_type, [$object_id]);
            $cache = $cache[$object_id] ?? null;
        }

        if (!$meta_key) {
            return $cache;
        }
        if (!isset($cache[$meta_key])) {
            return null;
        }

        return $single ? maybe_unserialize($cache[$meta_key][0]) : array_map('maybe_unserialize', $cache[$meta_key]);
    }
}

if (!function_exists('wp_get_inline_script_tag')) {
    function wp_get_inline_script_tag($data, $attributes = [])
    {
        // The legacy renderer can embed scripts that fit in a plain HTML script element.
        if (preg_match('~</script(?:[\s/>]|$)|<!--.*<script(?:[\s/>]|$)~is', $data) !== 0) {
            return '';
        }

        $legacy_attributes = !is_admin() && !current_theme_supports('html5', 'script');
        if ($legacy_attributes && !isset($attributes['type'])) {
            $attributes['type'] = 'text/javascript';
        }

        $attributes = apply_filters('wp_inline_script_attributes', $attributes, $data);
        $html = '<script';
        foreach ($attributes as $name => $value) {
            if ($value === false || !preg_match('/^[a-z_][a-z0-9_.:-]*$/iD', $name)) {
                continue;
            }
            $html .= ' ' . $name;
            if ($value !== true || $legacy_attributes) {
                $html .= '="' . esc_attr($value === true ? $name : $value) . '"';
            }
        }

        return $html . ">\n" . trim($data, "\n\r ") . "\n</script>\n";
    }
}

if (!function_exists('wp_getimagesize')) {
    function wp_getimagesize($filename, &$image_info = null)
    {
        if (defined('WP_DEBUG') && WP_DEBUG && !defined('WP_RUN_CORE_TESTS')) {
            return getimagesize($filename, $image_info);
        }

        return @getimagesize($filename, $image_info);
    }
}

if (!function_exists('is_login')) {
    function is_login()
    {
        $script = $_SERVER['SCRIPT_NAME'] ?? '';
        return $script !== '' && stripos(wp_login_url(), $script) !== false;
    }
}
