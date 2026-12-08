# Framework translations

Write shared messages using WordPress gettext with the `wps` text domain.
Register a message from the consuming plugin:

```php
// In the plugin bootstrap.
wps_register_translation('Notice', 'wp-optimizer');

// In the framework.
$label = __('Notice', 'wps');
```

WPS filters the shared message and looks it up in the registered plugin's
text domain. Pass the plugin's WPS context as the third argument to limit a
registration to that context. Each bundled plugin registers its generated
lookup for its own context. WPS reads the context from the current admin page
or from `modcontext` in a WPS AJAX request. A message without a matching
registration uses the source text.

Use single-quoted message literals. Put a `translators:` comment before a
message that contains placeholders. Escape the result for its output context.
Before WordPress `init`, the filter returns the source text. WPS passes shared
script labels to JavaScript through the same lookup.

## Prepare a plugin release

1. Run `php tools/sync-wps-translations.php` from the CMS root after changing
   a shared message. This updates `inc/wps-translations.php` in each consumer.
2. Ship that file with its plugin and the matching WPS copy in
   `vendors/wps-framework/`. The generated file uses literal gettext calls
   so WordPress can extract shared messages into the plugin's language pack.
3. Manage translations through the plugin's Translate WordPress project.
   WordPress automatically loads the installed language pack for the active
   locale and the plugin's existing text domain.

To check the generated sources, run
`php -n tools/sync-wps-translations.php --check`. Run
`php -n tests/wps-translations.php` and repeat with `reverse` to verify
automatic language-pack loading in both plugin load orders. Use `legacy`
to check the general gettext filter used by WordPress versions before 5.5.
