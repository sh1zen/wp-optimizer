<?php

namespace WPS\core;

final class Translations
{
    private static array $messages = [];

    private static array $catalogs = [];

    private static bool $hooked = false;

    /** @param string|callable $message A source string or a lazy catalog lookup. */
    public static function register($message, string $domain, string $context): void
    {
        if ($domain === '' || $domain === 'wps') {
            throw new \InvalidArgumentException('Register WPS messages under the consuming plugin text domain.');
        }

        if (is_string($message)) {
            self::$messages[$context][$message][$domain] = true;
        }
        elseif (is_callable($message)) {
            self::$catalogs[$context ?: $domain] = $message;
        }
        else {
            throw new \InvalidArgumentException('Register a WPS source string or a callable catalog lookup.');
        }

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

        $context = wp_doing_ajax() && ($_REQUEST['action'] ?? '') === 'wps' && is_string($_REQUEST['modcontext'] ?? null)
            ? sanitize_key(wp_unslash($_REQUEST['modcontext']))
            : '';
        $context = $context ?: wps_current_admin_context();
        $domains = self::$messages[$context][$text] ?? [];
        if (count($domains) === 1) {
            return translate($text, array_key_first($domains));
        }

        $catalog = self::$catalogs[$context] ?? null;
        if ($catalog !== null && ($translated = $catalog($text)) !== null) {
            return $translated;
        }

        $defaults = self::$messages[''][$text] ?? [];
        return count($defaults) === 1 ? translate($text, array_key_first($defaults)) : $text;
    }
}
