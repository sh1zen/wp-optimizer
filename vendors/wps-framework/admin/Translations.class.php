<?php
/**
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 */

namespace WPS\core;

final class Translations
{
    private static array $messages = [];
    private static bool $hooked = false;

    public static function register(string $message, string $domain): void
    {
        if ($domain === '' || $domain === 'wps') {
            throw new \InvalidArgumentException('Register WPS messages under the consuming plugin text domain.');
        }

        self::$messages[$message] ??= $domain;

        if (!self::$hooked) {
            $version = $GLOBALS['wp_version'] ?? '';
            $hook = version_compare($version, '5.5', '>=') ? 'gettext_wps' : 'gettext';
            add_filter($hook, [self::class, 'filter_gettext'], 10, 3);
            self::$hooked = true;
        }
    }

    public static function filter_gettext(string $translation, string $text, string $domain): string
    {
        if ($domain !== 'wps') {
            return $translation;
        }

        if (!did_action('init')) {
            return $text;
        }

        $plugin_domain = self::$messages[$text] ?? null;
        return $plugin_domain === null ? $text : translate($text, $plugin_domain);
    }
}
