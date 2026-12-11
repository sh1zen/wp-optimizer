# Shared admin UI

`Graphic::render_admin_app()` opts consumers into `wps-admin-ui`. The framework
enqueues the base stylesheet for registered admin contexts before page
rendering. It loads `assets/css/admin-ui.css` after styles queued through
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
hidden pages prefixed by the context and a hyphen. It assigns workspace body
classes to pages with a WPS context. Pass the context to
`wps_module_panel_url()` when you build a module link outside a plugin screen.
The helper returns `null` when it cannot infer a context.

To open an existing module URL in your workspace, register a handler for
`{$context}_render_module_workspace`. The action supplies the module slug
and a callback that renders the module content inside the workspace. The
WordPress submenu registration controls access.

Render registered settings inside the workspace with `Settings::render_core_setting_page()`
or `Settings::render_module_setting_page()`. Give the page title to the workspace shell.
Pass the activation module slug to `set_activation_module()` during registration. Set
`resettable` to `false` in a catalog entry to protect a module from individual
resets. WPS also protects the configured activation module.

Option rows use the opaque panel surface, including standalone tool blocks that
sit directly on the admin canvas. Structural page wrappers stay transparent.
Field labels, section headings and inline separators use an 8 px gap after the
icon box. Dependent rows indent the icon and label together.

Use `wps-app-form wps-app-surface` for an admin form that is a single panel.
Put the fields in `wps-options` and pass `wrap_loose_fields => false` to
`Graphic::generate_fields()`. Use `wps-app-form-actions` for visible actions.
The form spans the available content width. Put each tab's settings in its
own `wps-options` container. Field controls share a column, then stack below
their labels in narrow panels. Numeric steppers, text fields, image upload
fields and dropdowns align to the end of the column. Single-line text fields
and their editable replacements use up to 480 px. Upload and dropdown controls
use up to 380 px. These controls shrink to fit narrow columns. Workspace textareas
and multiline editors use up to 640 px and have a minimum height of 84 px.
Native textareas default to three rows and can resize vertically. Add
`wps-field-editor` to a contenteditable field that replaces a native control
and set its `aria-multiline` attribute.
Standalone pages opt into vertical scrolling. Collections of field groups
render their individual sections directly. Each named section keeps its own
heading and surface.

Range fields use a native slider between decrement and increment buttons.
Set `min`, `max` and `step` in `props` to define the allowed values. Use
`data-wps-range-value-suffix` in the same properties for a readout unit such as
`%`. Dragging, the keyboard and the step buttons update the same form field.

Use the `text_list` field type for a list of editable single-line values.
Pass an array of strings as the field value. The form submits one value per
row, and removing the last row saves an empty list. The remove button aligns
with its input. The WPS add action stays at the end of the editor. Standalone forms and
autosave use the same validation. Run `node tests/wps-admin-text-list.cjs` to
check rendering, focus, row changes and saved values.
For a custom form, call `Graphic::render_text_list()` with the field name, ID,
values and accessible label references. Enqueue `vendor-wps-text-list-css`
and `vendor-wps-js` when the form does not load the full WPS admin styles.

For native controls with hand-written markup, use `wps-app-form-fields` around
the rows and `wps-app-form-field` on each label and control pair. This gives the
controls a shared column and stacks them according to the available width.

In a `wps-list-table-form`, filters share a row with search and pagination when
space allows. The toolbar wraps when space runs out and stacks the controls on
narrow forms. Run
`node tests/wps-list-table-toolbar.cjs` to check the WP Mail and Members Control
Communications toolbars.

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
for forms or containers that use a manual save or a separate save handler.

A module settings page calls `Module::render_settings()` without a filter.
For standard settings tabs, override `Module::setting_tabs()`. Return an ordered
map with a unique slug for each tab. Each entry supplies a translated `title`,
an `icon` from the WPS sprite and a `fields` list. Place dependent fields in the
same tab as their parent. The module uses those field lists for validation and
renders every tab inside one WordPress form.

If the first field is a checkbox and all other fields depend on it through their
`parent` chain, WPS puts the checkbox in the shared **Activation** tab. It shows
the direct children in the original tab even when the checkbox is off. Child
fields with a different parent still follow that parent's state. The saved
checkbox still controls the feature at runtime.

If the module renders a custom tab layout, include every tab field, the WordPress
option group, the module identifier and the submit control in the same form.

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

To import settings in Members Control or Flexy SEO, upload an exported
`.conf` file and select **Import Plugin options**. The module reads the upload
before resetting modules. A missing, unreadable or empty file leaves settings
and module state intact.

Use `wps.showToast(state, translatedText)` for transient action feedback. The
framework owns the `wps-toast-host` and `.wps-toast` markup and the styles in
`assets/css/toast.css`; errors and warnings remain until dismissed. Every toast
has a close button. Server module notices and dynamic WPS action messages use
this same host. Inline guidance stays in its panel. Flexy SEO and Cloudflare use
this implementation. Tool page renderers write directly into the app content;
no buffering adapter is needed.

`vendor-wps-css` depends on `vendor-wps-toast-css` and `vendor-wps-text-list-css`. Admin pages with a custom layout
can enqueue just `vendor-wps-toast-css` and `vendor-wps-js`, and mark transient
WordPress notice containers with `data-wps-notices`. XML Importer uses this
integration for action and settings feedback on both admin pages.

Use authenticated admin pages to check field
labels, tab navigation and the complete page layout.

Run `node tests/wps-admin-number-stepper.cjs` to check control sizing and icon
spacing in WP Optimizer, Flexy SEO and Members Control settings at desktop and
mobile widths. Set `PHP_BINARY` and `WPS_CHROME_BINARY` if PHP and Chrome are
unavailable on PATH.

For WP Optimizer Page Test, run `php cms/tools/wpopt-page-test-regression.php` from
the site root with the site's PHP runtime. Open the generated
`cms/tools/wpopt-page-test-fixture.tmp.html` through localhost. Its isolated checks
cover HTTP failures in all four stages, network/body errors, missing test markers,
preparation failures, concurrent submits and retry. **Run real local requests**
uses signed URLs for five minutes; preparation and diagnostic display stay mocked.
Delete the generated HTML after checking because it contains temporary test URLs.
