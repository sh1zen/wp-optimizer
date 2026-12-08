# Shared admin UI

`Graphic::render_admin_app()` opts consumers into `wps-admin-ui`. The framework
loads `assets/css/admin-ui.css` after enqueued plugin styles through
`admin_print_styles`. The design applies to the WPS app shell and explicitly
opted-in standalone forms. The base stylesheet supports other admin integrations.

`assets/css/admin-ui.css` supplies the default palette, 8 px radius, 16 px grid
gap and 20 px panel padding. Use its shared panels, field groups, buttons and
tabs. The shell accepts optional `page_meta` text beside the page title.

A plugin can set `--wps-admin-theme-*` properties on its admin body class to
choose the workspace colors. `accent` and `accent-rgb` describe the same brand
color. `deep` supplies readable foregrounds and `action` can supply a darker
primary button color. `canvas`, `surface`, `line`, `ink`, `muted`, `soft`,
`selected` and `control-border` supply the panel and control colors.

Use `wps-app-dashboard` with `wps-app-dashboard-main` for a dashboard with
an overview, metrics and tile links. An optional `wps-app-dashboard-sidebar`
holds contextual resources in `wps-app-surface` panels. It sits beside the
dashboard when the workspace is wide and follows the main content on narrower
screens. The plugin renderer supplies the dashboard data and links.

For module navigation, declare `nav_icons` with `settings` and `tools` entries
in the module catalog for the sections the module supports. The values are names
from `assets/icons/wps-icons.svg`. Use distinct symbols when settings and tools
are separate destinations within the same sidebar.

Register the top-level WordPress menu slug with `wps_admin_menu_slugs`. Add one
entry keyed by the plugin's WPS context. Use `wps_admin_menu_slug()` when
registering the WordPress menu. WPS recognizes the registered menu slug and
hidden pages prefixed by the context and a hyphen. Pass the context to
`wps_module_panel_url()` when you build a module link outside a plugin screen.
The helper returns `null` when it cannot infer a context.

Use the `wps_{context}_core_settings_description` filter for custom text in
the standalone settings header. Pass `activation_module` in the `wps()`
registration to identify the module that stores activation settings. Set
`resettable` to `false` in a catalog entry to protect a module from individual
resets. WPS also protects the configured activation module.

Option rows use the opaque panel surface, including standalone tool blocks that
sit directly on the admin canvas. Structural page wrappers stay transparent.

Use `wps-app-form wps-app-surface` for an admin form that is a single panel.
Put the fields in `wps-options` and pass `wrap_loose_fields => false` to
`Graphic::generate_fields()`. Use `wps-app-form-actions` for visible actions.
The form spans the available content width. Field controls share a column, then
stack below their labels in narrow panels. Compact controls such as numeric
steppers align to the end of the column. Text fields and dropdowns fill the
column. Standalone pages opt into vertical scrolling. Collections of field groups
render their individual sections directly. Each named section keeps its own
heading and surface.

Range fields use a native slider between decrement and increment buttons.
Set `min`, `max` and `step` in `props` to define the allowed values. Use
`data-wps-range-value-suffix` in the same properties for a readout unit such as
`%`. Dragging, the keyboard and the step buttons update the same form field.

For native controls with hand-written markup, use `wps-app-form-fields` around
the rows and `wps-app-form-field` on each label and control pair. This gives the
controls a shared column and stacks them according to the available width.

Status labels must describe measured state. Do not supply a static `Healthy`
badge. Explain what a setting changes in its description; the renderer associates
its name and description with the control. Tabs expose their selected panel and
support arrow keys, Home, End, Enter and Space.

Framework settings forms use one toast per form for pending, saving, confirmed
success and failure. Idle forms show no notification. Success disappears
automatically; failures offer a retry. Leaving with unsaved changes
triggers the browser warning. Consumers with their own save endpoint can use
`wps.createSaveFeedback(form, retryCallback)` and call the returned function with
`(state, translatedText)`. Keep the persistence endpoint and validation in the
consumer.

Add `wps-admin-context-{context}` to the body class on the plugin's admin screens.
Use `wps_localize()` to supply `{context}_ajax_nonce` and
`{context}_settings_module` for shared autosave and module reset. Set
`{context}_activation_module` to the registered activation module slug to save
activation changes immediately. Supply a selector in `{context}_autosave_exclude`
for forms or containers that use the plugin's own autosave handler.

For the shared `wps` AJAX action, send the module in `mod`, its context in
`modcontext`, the action in `modaction`, and the context nonce in `modnonce`.
Use `modargs` for action arguments and `modform` for serialized form data.
The dispatcher verifies the nonce before it loads the module.
WordPress nonce fields also work when the request uses the same context nonce.
Module access checks still apply.

For regular settings forms, WordPress validates and issues the return redirect.
WPS appends the saved panel fragment to that redirect and preserves the query
parameters. Run `php -n tests/wps-admin-requests.php` from the CMS root to check
the dispatcher, action links and return URL. Run
`node --test tests/wps-admin-context.cjs` to check browser context, autosave
and reset with an isolated plugin context.

Use `wps.showToast(state, translatedText)` for transient action feedback. The
framework owns the `wps-toast-host` and `.wps-toast` markup and the styles in
`assets/css/toast.css`; errors and warnings remain until dismissed. Every toast
has a close button. Server module notices and dynamic WPS action messages use
this same host. Inline guidance stays in its panel. Flexy SEO and Cloudflare use
this implementation. Tool page renderers write directly into the app content;
no buffering adapter is needed.

`vendor-wps-css` depends on `vendor-wps-toast-css`. Admin pages with a custom layout
can enqueue just `vendor-wps-toast-css` and `vendor-wps-js`, and mark transient
WordPress notice containers with `data-wps-notices`. XML Importer uses this
integration for action and settings feedback on both admin pages.

Run `node mini-test/wps-toast-regression.cjs` from the CMS directory with
Playwright available through `NODE_PATH` and PHP on `PATH` (or set `PHP_BINARY`).
It uses installed Chrome by default; `WPS_TEST_BROWSER` selects another Playwright
browser channel. Run `php mini-test/wps-toast-notices.php` for the standalone PHP
renderer check, and `php mini-test/wps-toast-importer.php` for importer asset hooks
and settings markup. The browser check uses real framework and plugin assets,
bundled WordPress jQuery and fake AJAX replies.
It covers save feedback, retry, queued edits, independent forms, server and dynamic
notices, dismiss/expiry behavior, and desktop/mobile positioning. It does not
load WordPress or save settings. Use authenticated admin pages to check field
labels, tab navigation and the complete page layout.

Run `node mini-test/wps-option-surfaces.cjs` from the CMS directory with
Playwright available through `NODE_PATH`. It uses installed Chrome by default
(`WPS_TEST_BROWSER` selects another channel) and checks the production framework
and WP Optimizer styles at desktop and mobile widths. It covers opaque option
rows and hover states, grouped settings, transparent structural wrappers and
app scoping without loading WordPress or running media actions.

Run `php mini-test/wps-admin-dashboard.php` from the CMS directory to check the
admin dashboards and WP Optimizer's Page Test renderer with isolated data. The
check covers the support sidebar, health score, current navigation and scheduler
states, plus the shared navigation and metrics in Flexy SEO and Members Control.

Run `node mini-test/wps-admin-button-icons.cjs` to check plugin palettes,
sidebar icon sizes and scheduler button alignment in headless Chrome with
WordPress and WPS styles.
Set `PHP_BINARY` or `WPS_CHROME_BINARY` if the executables are installed at
different paths.

Run `node mini-test/wps-level-form.cjs` to check field alignment, scrolling,
grouped sections, dropdowns and slider buttons in the shared admin forms.
The headless Chrome check uses PHP 8 or newer and the same `PHP_BINARY` and
`WPS_CHROME_BINARY` settings.

Run `node tests/wps-admin-number-stepper.cjs` to check numeric stepper sizing and
alignment in WP Optimizer, Flexy SEO and Members Control settings at desktop
and mobile widths. Use the same `PHP_BINARY` and `WPS_CHROME_BINARY` settings.

For WP Optimizer Page Test, run `php cms/tools/wpopt-page-test-regression.php` from
the site root with the site's PHP runtime. Open the generated
`cms/tools/wpopt-page-test-fixture.tmp.html` through localhost. Its isolated checks
cover HTTP failures in all four stages, network/body errors, missing test markers,
preparation failures, concurrent submits and retry. **Run real local requests**
uses signed URLs for five minutes; preparation and diagnostic display stay mocked.
Delete the generated HTML after checking because it contains temporary test URLs.
