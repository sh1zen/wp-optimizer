# Framework translations

Write shared messages using WordPress gettext with the `wps` text domain.
Register a message from the consuming plugin:

```php
// In the plugin bootstrap.
\WPS\core\Translations::register('Notice', 'wp-optimizer');

// In the framework.
$label = __('Notice', 'wps');
```

Each bundled plugin loads its generated registrations during startup. WPS
stores the first registered text domain for each shared message and ignores
later registrations of that message. The filter asks WordPress to translate
the message in that domain on every request. If the domain has no translation,
WordPress returns the source text.

Use single-quoted message literals. Put a `translators:` comment before a
message that contains placeholders. Escape the result for its output context.
Before WordPress `init`, the filter returns the source text. WPS passes shared
script labels to JavaScript through the same lookup.

## Prepare a plugin release

1. Run `php tools/sync-wps-translations.php` from the CMS root after changing
   a shared message. This updates `inc/wps-translations.php` in each consumer.
2. Ship that file with its plugin and the matching WPS copy in
   `vendors/wps-framework/`. Translate WordPress extracts the original gettext
   calls from the bundled framework into the plugin's language pack. To check
   extraction from a packaged plugin, run `wp i18n make-pot . --ignore-domain`
   from its directory.
3. Manage translations through the plugin's Translate WordPress project.
   WordPress automatically loads the installed language pack for the active
   locale and the plugin's existing text domain.

To check the generated sources, run
`php -n tools/sync-wps-translations.php --check`. Run
`php -n tests/wps-translations.php` and repeat with `reverse` to verify
language-pack loading and first-registration priority in both load orders. Use `legacy`
to check the general gettext filter used by WordPress versions before 5.5.
