<?php
/**
 * @author    sh1zen
 * @copyright Copyright (C) 2025.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 */

namespace WPS\core;

class Settings
{
    private $settings;

    private string $context;

    public function __construct($context)
    {
        $this->context = $context;

        $this->settings = get_option($context) ?: [];

        if (is_admin()) {
            add_action('admin_init', array($this, 'register_hooks'));
        }
    }

    public function switch_to_blog(): void
    {
        $this->settings = get_option($this->context) ?: array();
    }

    public static function check($settings, $key, $default = false)
    {
        $res = self::get_option($settings, $key, null);

        return $res === null ? $default : $res;
    }

    /** Resolve dot-separated paths and merge collection defaults at the selected node. */
    public static function get_option($settings, $setting_path, $default = false)
    {
        $setting_path = (string)$setting_path;

        // Empty or leading-dot paths select the root; split repeated dots in one pass.
        if ($setting_path !== '' && $setting_path[0] !== '.') {
            foreach (preg_split('/\.+/', $setting_path, -1, PREG_SPLIT_NO_EMPTY) as $slug) {
                if (!isset($settings[$slug])) {
                    return $default;
                }

                $settings = $settings[$slug];
            }
        }

        if (is_array($settings) or is_object($settings)) {
            $settings = wp_parse_args($settings, $default);
        }

        return $settings;
    }

    /**
     * Access to settings by path -> delimiter: "."
     *
     * @param string $context
     * @param mixed $default
     * @param bool $update -> if no option were found, update theme, with defaults values
     *
     * @return array|mixed|object|string
     */
    public function get(string $context = '', $default = [], bool $update = false)
    {
        $res = self::get_option($this->settings, $context, null);

        if (is_null($res)) {
            if ($update) {
                $this->update($context, $default);
            }

            return $default;
        }

        if (is_array($default) and is_array($res)) {
            $res = array_merge($default, $res);
        }

        return $res;
    }

    public function update($context, $option_data, $force = false): bool
    {
        if (empty($context)) {
            return false;
        }

        // remove consecutive dots and add a last one for while loop
        $setting_path = trim(preg_replace('#\.+#', '.', $context), '.');

        $settings = &$this->settings;

        while (($pos = strpos($setting_path, '.')) !== false) {

            $slug = substr($setting_path, 0, $pos);

            if (empty($slug)) {
                break;
            }

            if (!isset($settings[$slug])) {
                $settings[$slug] = [];
            }

            $settings = &$settings[$slug];

            $setting_path = substr($setting_path, $pos + 1);
        }

        if (!isset($this->settings[$context])) {
            $settings[$setting_path] = array();
        }

        if ($force) {
            $settings[$setting_path] = $option_data;
        }
        else {
            $settings[$setting_path] = wp_parse_args($option_data, $settings[$setting_path]);
        }

        return $this->reset($this->settings);
    }

    public function reset($options = array()): bool
    {
        $this->settings = $options;

        $updated = update_option($this->context, $options, 'yes');

        if (function_exists('wps_loaded') && wps_loaded($this->context, 'moduleHandler')) {
            wps($this->context)->moduleHandler->refresh_settings(is_array($options) ? $options : array());
        }

        return $updated;
    }

    public function render_core_settings(bool $standalone = true): void
    {
        $pages = $this->get_core_setting_pages();
        $classes = $standalone
            ? array('wps-wrap', 'wps', 'wps-core-settings-page', "{$this->context}-core-settings-page")
            : array('wps-core-settings-page', "{$this->context}-core-settings-page");

        settings_errors();

        if (!$standalone) {
            $this->render_core_setting_page('', false);
            return;
        }

        ?>
        <section class="<?php echo esc_attr(implode(' ', $classes)); ?>">
            <block class="wps">
                <section class='wps-header'>
                    <h1><?php echo esc_html(__('Core Settings', 'wps')); ?></h1>
                    <p><?php echo esc_html(apply_filters("wps_{$this->context}_core_settings_description", __('Configure plugin settings and shared tools.', 'wps'))); ?></p>
                </section>
                <?php

                if (!empty($pages)) {
                    $this->render_registered_setting_page($pages, '');
                }

                ?>
            </block>
        </section>
        <?php
    }

    public function get_core_setting_pages(): array
    {
        $pages = apply_filters("wps_{$this->context}_core_settings_pages", array(), $this);

        if (empty($pages)) {
            $pages = $this->build_module_setting_pages(array('core-settings'));
        }

        return $this->normalize_setting_pages($pages);
    }

    public function get_module_setting_pages(): array
    {
        $pages = apply_filters("wps_{$this->context}_module_settings_pages", array(), $this);

        if (empty($pages)) {
            $pages = $this->build_module_setting_pages(array('settings'), true);
        }

        return $this->normalize_setting_pages($pages);
    }

    public function build_admin_app_nav_update(array $module_settings = array(), array $labels = array(), array $tool_icons = array()): array
    {
        $labels = array_merge([
            'settings' => __('Settings', 'wps'),
            'tools'    => __('Tools', 'wps'),
        ], $labels);

        $sections = array();
        $setting_items = array();

        foreach ($this->get_module_setting_pages() as $page) {
            if (!$this->module_is_enabled_for_nav((string)$page['id'], $module_settings)) {
                continue;
            }

            $setting_items[] = array(
                'id'    => 'module-setting-' . $page['id'],
                'label' => $page['label'],
                'icon'  => $page['icon'],
                'url'   => wps_admin_route_url($this->context, 'module-setting-' . $page['id']),
            );
        }

        if (!empty($setting_items)) {
            $sections[] = array(
                'kind'  => 'settings',
                'label' => $labels['settings'],
                'items' => $setting_items,
            );
        }

        $tool_items = array();
        $module_handler = wps($this->context)->moduleHandler;

        foreach ($module_handler->get_modules(array('scopes' => 'admin-page'), true) as $module) {
            $slug = sanitize_key((string)($module['slug'] ?? ''));

            if (!$slug) {
                continue;
            }

            if (!$this->module_is_enabled_for_nav($slug, $module_settings)) {
                continue;
            }

            $tool_items[] = array(
                'id'    => 'module-' . $slug,
                'label' => (string)($module['name'] ?? $slug),
                'icon'  => (string)($tool_icons[$slug] ?? $module_handler->get_module_nav_icon($slug, 'tools') ?? 'tools'),
                'url'   => wps_admin_route_url($this->context, 'module-' . $slug),
            );
        }

        if (!empty($tool_items)) {
            $sections[] = array(
                'kind'  => 'tools',
                'label' => $labels['tools'],
                'items' => $tool_items,
            );
        }

        return array('sections' => $sections);
    }

    private function module_is_enabled_for_nav(string $slug, array $module_settings): bool
    {
        return !array_key_exists($slug, $module_settings) || (bool)$module_settings[$slug];
    }

    public function render_core_setting_page(string $page_id = '', bool $standalone = false): void
    {
        $pages = $this->get_core_setting_pages();

        if ($standalone) {
            settings_errors();
        }

        $this->render_registered_setting_page($pages, $page_id);
    }

    public function render_module_setting_page(string $page_id = '', bool $standalone = false): void
    {
        $pages = $this->get_module_setting_pages();

        if ($standalone) {
            settings_errors();
        }

        $this->render_registered_setting_page($pages, $page_id);
    }

    private function build_module_setting_pages(array $scopes, bool $only_active = false): array
    {
        $pages = array();
        $module_handler = wps($this->context)->moduleHandler;
        $modules = $module_handler->get_modules(array('scopes' => $scopes), $only_active);

        foreach ($modules as $module) {
            $object = $module_handler->get_module_instance($module);

            if (is_null($object)) {
                continue;
            }

            $pages[] = array(
                'id'          => $module['slug'],
                'label'       => $module['name'],
                'icon'        => $module_handler->get_module_nav_icon($module['slug'], 'settings') ?? 'tools',
                /* translators: %s: Module name */
                'description' => sprintf(__('Manage %s preferences for this plugin.', 'wps'), $module['name']),
                'callback'    => array($object, 'render_settings'),
            );
        }

        return $pages;
    }

    private function normalize_setting_pages(array $pages): array
    {
        $normalized = array();

        foreach ($pages as $page) {
            if (empty($page['id']) || empty($page['callback']) || !is_callable($page['callback'])) {
                continue;
            }

            $id = sanitize_key((string)$page['id']);

            $normalized[$id] = array(
                'id'          => $id,
                'label'       => (string)($page['label'] ?? $id),
                'icon'        => (string)($page['icon'] ?? 'settings'),
                'description' => (string)($page['description'] ?? ''),
                'status'      => (string)($page['status'] ?? ''),
                'callback'    => $page['callback'],
            );
        }

        return array_values($normalized);
    }

    private function render_registered_setting_page(array $pages, string $page_id): void
    {
        if (empty($pages)) {
            ?>
            <section class="wps-app-panel wps-core-settings-page <?php echo esc_attr("{$this->context}-core-settings-page"); ?>">
                <h1><?php echo esc_html(__('Settings', 'wps')); ?></h1>
                <p><?php echo esc_html(__('No settings are registered for this plugin.', 'wps')); ?></p>
            </section>
            <?php
            return;
        }

        $page_id = sanitize_key($page_id);
        $selected = $pages[0];

        foreach ($pages as $page) {
            if ($page['id'] === $page_id) {
                $selected = $page;
                break;
            }
        }

        ?>
        <section class="wps-app-panel wps-core-settings-page <?php echo esc_attr("{$this->context}-core-settings-page"); ?>">
            <?php
            $content = call_user_func($selected['callback']);

            if (is_string($content)) {
                echo $content;
            }
            ?>
        </section>
        <?php
    }

    public function register_hooks(): void
    {
        register_setting("$this->context-settings", $this->context, array(
            'type'              => 'array',
            'sanitize_callback' => array($this, 'validate')
        ));
    }

    public function render_modules_settings(bool $standalone = true)
    {
        $pages = $this->get_module_setting_pages();
        $page_id = $pages[0]['id'] ?? '';

        settings_errors();

        $this->render_module_setting_page($page_id, $standalone);
    }

    public function activate()
    {
        $options = get_option($this->context, array());

        if (empty($options)) {

            /**
             * Load all modules to be allowed them to set up their options
             */
            wps($this->context)->moduleHandler->setup_modules('all');

            $this->reset($this->settings);
        }
    }

    public function validate($input)
    {
        if (!isset($input['change'])) {
            return $input;
        }

        $module_handler = wps($this->context)->moduleHandler;
        $object = $module_handler->get_module_instance($input['change']);

        if (is_null($object)) {
            die();
        }

        $valid = $object->validate_settings($input);

        $new_settings = wp_parse_args(array($object->slug => $valid), $this->settings);

        if ($object->slug === $module_handler->get_activation_module()) {
            $module_handler->apply_module_status_changes($valid, $new_settings);
        }

        $this->settings = $new_settings;
        $module_handler->refresh_settings($this->settings);

        if (($_POST['option_page'] ?? '') === "{$this->context}-settings"
            && is_string($_POST['option_panel'] ?? null)
            && is_string($_POST['_wp_http_referer'] ?? null)) {
            $panel = sanitize_key(wp_unslash($_POST['option_panel']));
            $referer = wp_get_referer();

            if ($panel !== '' && $referer) {
                $settings_redirect = add_query_arg('settings-updated', 'true', $referer);
                add_filter('wp_redirect', static function ($location) use ($settings_redirect, $panel) {
                    if ($location === $settings_redirect) {
                        return explode('#', $location, 2)[0] . "#$panel";
                    }

                    return $location;
                });
            }
        }

        return $this->settings;
    }

    public function export(): string
    {
        return base64_encode(serialize($this->settings));
    }

    public function import($import_settings): bool
    {
        $decoded_settings = base64_decode((string)$import_settings, true);

        if (!is_string($decoded_settings) || '' === $decoded_settings) {
            return false;
        }

        $settings = @unserialize($decoded_settings, ['allowed_classes' => false]);

        if (!$settings or !is_array($settings)) {
            return false;
        }

        return $this->reset($settings);
    }

    public function get_context(): string
    {
        return $this->context;
    }
}
