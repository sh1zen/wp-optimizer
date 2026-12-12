<?php
/**
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 */

use WPS\core\UtilEnv;

require_once dirname(__DIR__) . '/admin/Translations.class.php';

function wps_admin_enqueue_scripts(): void
{
    $style_asset = UtilEnv::resolve_asset(dirname(__DIR__), 'assets/css/style.css');
    $toast_asset = UtilEnv::resolve_asset(dirname(__DIR__), 'assets/css/toast.css');
    $text_list_asset = UtilEnv::resolve_asset(dirname(__DIR__), 'assets/css/text-list.css');
    $script_asset = UtilEnv::resolve_asset(dirname(__DIR__), 'assets/js/core.js');

    wp_register_style('vendor-wps-toast-css', $toast_asset['url'], [], wps_core()->debug ? time() : ($toast_asset['version'] ?: WPS_VERSION));
    wp_register_style('vendor-wps-text-list-css', $text_list_asset['url'], [], wps_core()->debug ? time() : ($text_list_asset['version'] ?: WPS_VERSION));
    wp_register_style('vendor-wps-css', $style_asset['url'], ['vendor-wps-toast-css', 'vendor-wps-text-list-css'], wps_core()->debug ? time() : ($style_asset['version'] ?: WPS_VERSION));
    wp_register_script('vendor-wps-js', $script_asset['url'], ['jquery'], wps_core()->debug ? time() : ($script_asset['version'] ?: WPS_VERSION));

    if (wps_current_admin_context() !== '') {
        wp_enqueue_style('vendor-wps-css');
    }

    wps_localize([
        'text_close_warning' => __('Are you sure you want to leave?', 'wps'),
        'popup_alertTitle'   => __('Notice', 'wps'),
        'popup_confirmTitle' => __('Confirm action', 'wps'),
        'popup_confirmLabel' => __('Confirm', 'wps'),
        'popup_cancelLabel'  => __('Cancel', 'wps'),
        'popup_closeLabel'   => __('Close', 'wps'),
        'popup_actionLabel'  => __('Action', 'wps'),
        /* translators: %s: Module name */
        'wps_reset_module_confirm' => __('Reset %s to factory settings? Current module settings will be overwritten and the cleanup pipeline will run.', 'wps'),
        'wps_reset_module_success' => __('Module reset completed.', 'wps'),
        'wps_reset_module_failed'  => __('Module reset failed.', 'wps'),
        'autosave_pending'  => __('Unsaved changes', 'wps'),
        'autosave_saving'   => __('Saving changes…', 'wps'),
        'autosave_saved'    => __('All changes saved', 'wps'),
        'autosave_failed'   => __('Changes could not be saved. Please retry.', 'wps'),
        'autosave_retry'    => __('Retry save', 'wps'),
        'save_unconfirmed'  => __('Settings submitted. Save could not be confirmed.', 'wps'),
        'load_section_failed'        => __('Unable to load this section.', 'wps'),
        'load_option_preview_failed' => __('Unable to load option preview.', 'wps'),
        'invalid_request'            => __('Invalid request.', 'wps'),
        'upload_media'               => __('Upload media', 'wps'),
        'error'                      => __('Error', 'wps'),
        'request_processed'          => __('Request processed.', 'wps'),
        'unexpected_error'           => __('Something went wrong.', 'wps'),
        'parsing_response_error'     => __('Parsing response error.', 'wps'),
    ]);
}

/** Load the shared admin design after the consuming plugin's styles. */
function wps_admin_enqueue_ui(): void
{
    if (!wp_style_is('vendor-wps-css', 'enqueued')) {
        return;
    }

    $asset = UtilEnv::resolve_asset(dirname(__DIR__), 'assets/css/admin-ui.css');
    $styles = wp_styles();
    wp_enqueue_style('vendor-wps-admin-ui', $asset['url'], array_values($styles->queue),
        wps_core()->debug ? time() : ($asset['version'] ?: WPS_VERSION));
}


function wps_module_panel_url($module = '', $panel = '', ?string $context = null): ?string
{
    $context = $context ?? wps_current_admin_context();
    if ($context === '') {
        return null;
    }

    return wps_admin_route_url($context, $module ? "module-$module" : 'dashboard', [], $panel ? (string)$panel : '');
}

function wps_module_setting_url($context, $panel = ''): ?string
{
    if ($panel) {
        return wps_admin_route_url($context, "module-setting-$panel");
    }

    $module_handler = wps($context)->moduleHandler ?? null;
    $activation_module = $module_handler ? $module_handler->get_activation_module() : '';

    return wps_admin_route_url($context, $activation_module !== '' ? "setting-$activation_module" : 'dashboard');
}

function wps_admin_route_url(string $context, string $route = 'dashboard', array $args = [], string $fragment = ''): string
{
    $query = array_merge([
        'page'     => wps_admin_menu_slug($context),
        'wps-page' => $route,
    ], $args);

    return admin_url('admin.php?' . http_build_query($query) . ($fragment ? "#$fragment" : ''));
}

function wps_admin_menu_slug(string $context): string
{
    $slugs = apply_filters('wps_admin_menu_slugs', []);

    return $slugs[$context] ?? $context;
}

function wps_current_admin_context(): string
{
    if (!is_string($_GET['page'] ?? null)) {
        return '';
    }

    $page = sanitize_key(wp_unslash($_GET['page']));
    if ($page === '') {
        return '';
    }

    $slugs = apply_filters('wps_admin_menu_slugs', []);
    $context = array_search($page, $slugs, true);
    if ($context !== false) {
        return (string)$context;
    }

    $prefix = $page;
    while (($separator = strrpos($prefix, '-')) !== false) {
        $prefix = substr($prefix, 0, $separator);
        if (isset($slugs[$prefix])) {
            return $prefix;
        }
    }

    return (string)apply_filters('wps_admin_page_context', '', $page);
}

function wps_admin_body_classes(string $classes): string
{
    $context = sanitize_html_class(wps_current_admin_context());
    if ($context === '') {
        return $classes;
    }

    return trim($classes . ' wps-admin-screen wps-admin-context-' . $context);
}

function wps_run_upgrade($context, $version, $path): void
{
    $settings = wps($context)->settings->get('', ['ver' => '0.0.0']);

    UtilEnv::handle_upgrade($settings['ver'], $version, $path);

    $settings['ver'] = $version;

    wps($context)->settings->reset($settings);
}

function wps_maybe_upgrade($context, $new_version, $path, bool $defer_module_settings = false): void
{
    $current_version = wps($context)->settings->get('ver', false);

    // need upgrade
    if (!$current_version or version_compare($current_version, $new_version, '<')) {

        wps_run_upgrade($context, $new_version, $path);

        wps_core()->is_upgrading(true);

        if (wps_loaded($context, 'moduleHandler')) {
            $normalize_settings = [wps($context)->moduleHandler, 'upgrade'];
            // Schema upgrades run immediately. Settings fields can use translations at init.
            if ($defer_module_settings && !did_action('init')) {
                add_action('init', $normalize_settings, 0, 0);
            }
            else {
                $normalize_settings();
            }
        }
    }
}

/**
 * Register a direct-link admin screen and provide its title before the admin header renders.
 *
 * @return string|false The screen hook, or false if the user cannot access it.
 */
function wps_add_hidden_admin_page(string $page_title, string $menu_title, string $capability, string $slug, callable $callback)
{
    $hook = add_submenu_page('', $page_title, $menu_title, $capability, $slug, $callback);
    if ($hook !== false) {
        add_action("load-$hook", static function () use ($page_title): void {
            global $title;
            $title = $title ?: $page_title;
        });
    }
    return $hook;
}

function wps_localize($data = []): bool
{
    global $wp_scripts;

    if (empty($data) or !($wp_scripts instanceof WP_Scripts)) {
        return false;
    }

    if (wp_scripts()->query("vendor-wps-js", 'done')) {
        echo "<script type='text/javascript'>wps.locale.add(" . json_encode($data) . ")</script>";
    }
    else {
        return $wp_scripts->add_inline_script("vendor-wps-js", "wps.locale.add(" . json_encode($data) . ")", 'after');
    }

    return true;
}
