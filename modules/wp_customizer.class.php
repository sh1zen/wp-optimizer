<?php
/**
 * Wp customizer.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

namespace WPOptimizer\modules;

use WPS\core\Rewriter;
use WPS\core\UtilEnv;
use WPS\modules\Module;

/**
 * Customizes built-in WordPress features.
 */
class Mod_WP_Customizer extends Module
{
    /**
     * Name.
     *
     * @var string|null
     */
    public static ?string $name = 'WP Customizer';


    /**
     * Context.
     *
     * @var string
     */
    protected string $context = 'wpopt';

    /**
     * Customize after init.
     *
     * @return void
     */
    public function customize_after_init(): void
    {
        // phpcs:ignore WordPress.WP.Capabilities.RoleFound -- Intentional role check for the admin bar toggle.
        if ($this->option('admin-bar.hide-non-admin') and !current_user_can('administrator')) {
            add_filter('show_admin_bar', '__return_false');
        }

        // phpcs:ignore WordPress.WP.Capabilities.RoleFound -- Intentional role check for the admin panel block.
        if ($this->option('admin-panel.block-non-admin') and !current_user_can('administrator') and !wp_doing_ajax()) {

            add_action('admin_init', function () {
                if (headers_sent()) {
                    echo '<script>window.location.replace("' . wps_core()->home_url . $this->option('non-admin-redirect_to', '') . '");</script>';
                }
                else {
                    Rewriter::getInstance()->redirect($this->option('non-admin-redirect_to', '/') ?: '/', 302);
                }

                exit;
            });
        }
    }

    /**
     * Admin bar remove items.
     *
     * @return void
     */
    public function admin_bar_remove_items(): void
    {
        global $wp_admin_bar;

        if ($this->option('admin-bar-items.wp-logo')) {
            $wp_admin_bar->remove_menu('wp-logo');
        }

        if ($this->option('admin-hide-comments')) {
            $wp_admin_bar->remove_menu('comments');
        }

        if ($this->option('admin-bar-items.updates')) {
            $wp_admin_bar->remove_menu('updates');
        }
    }

    /**
     * Restricted access.
     *
     * @param string $context Context.
     * @return bool
     */
    public function restricted_access($context = ''): bool
    {
        if ('settings' === $context) {
            return !current_user_can('manage_options');
        }

        return false;
    }

    /**
     * Initialize the component.
     *
     * @return void
     */
    protected function init(): void
    {
        $this->customize();

        add_action('init', [$this, 'customize_after_init']);
    }

    /**
     * Customize.
     *
     * @return void
     */
    private function customize(): void
    {
        if ($this->option('disable.ai') && function_exists('wp_supports_ai')) {
            add_filter('wp_supports_ai', '__return_false', PHP_INT_MAX);
            // Core prepares the AI registry for connector credentials even when AI is disabled.
            remove_action('init', '_wp_connectors_pass_default_keys_to_ai_client', 20);
        }

        if ($this->option('blocks-editor')) {

            // theme related things.
            remove_action('wp_enqueue_scripts', 'wp_enqueue_classic_theme_styles');
            remove_action('wp_enqueue_scripts', 'wp_common_block_scripts_and_styles');
            remove_filter('block_editor_settings_all', 'wp_add_editor_classic_theme_styles');

            remove_all_filters('use_block_editor_for_post');
            remove_all_filters('use_block_editor_for_post_type');

            add_filter('use_block_editor_for_post', '__return_false');
            add_filter('use_block_editor_for_post_type', '__return_false');

            add_action('wp_enqueue_scripts', function () {

                // Remove CSS on the front end.
                wp_dequeue_style('wp-block-library');

                // Remove Gutenberg theme.
                wp_dequeue_style('wp-block-library-theme');
            }, 100);

            remove_filter('the_content', 'do_blocks', 9);
            remove_filter('widget_block_content', 'do_blocks', 9);

            remove_filter('render_block_context', '_block_template_render_without_post_block_context');
            remove_filter('pre_wp_unique_post_slug', 'wp_filter_wp_template_unique_post_slug', 10, 5);
            remove_action('save_post_wp_template_part', 'wp_set_unique_slug_on_create_template_part');
            remove_action('wp_enqueue_scripts', 'wp_enqueue_block_template_skip_link');
            remove_action('wp_footer', 'the_block_template_skip_link');
            remove_action('after_setup_theme', 'wp_enable_block_templates', 1);
            remove_action('wp_loaded', '_add_template_loader_filters');

            // Footnotes Block.
            remove_action('init', '_wp_footnotes_kses_init');
            remove_action('set_current_user', '_wp_footnotes_kses_init');
            remove_filter('force_filtered_html_on_import', '_wp_footnotes_force_filtered_html_on_import_filter', 999);

            add_filter('use_widgets_block_editor', '__return_false');
        }

        if ($this->option('core-blocks')) {
            wps_remove_actions('init', 'register_block_core_');
        }

        if ($this->option('fonts-management')) {
            remove_action('wp_head', 'wp_print_font_faces', 50);
            remove_action('deleted_post', '_wp_after_delete_font_family', 10);
            remove_action('before_delete_post', '_wp_before_delete_font_face', 10);
            remove_action('init', '_wp_register_default_font_collections');
        }

        if ($this->option('global-style-disable')) {

            // disable global styles.
            remove_action('wp_enqueue_scripts', 'wp_enqueue_global_styles');
            remove_action('wp_footer', 'wp_enqueue_global_styles', 1);
        }

        if ($this->option('core-sitemap')) {

            remove_all_filters('wp_sitemaps_enabled');
            add_filter('wp_sitemaps_enabled', '__return_false');
            remove_action('init', 'wp_sitemaps_get_server');
        }

        if ($this->option('category-filter') and is_admin()) {

            $screen_base = Rewriter::getInstance()->get_basename('.php');

            if ('post' === $screen_base or 'edit' === $screen_base) {

                add_action('admin_enqueue_scripts', function () use ($screen_base) {
                    $script_asset = UtilEnv::resolve_asset(__DIR__, 'supporters/filter-categories.js', wps_core()->online);
                    wp_enqueue_script('wpopt-admin-script', $script_asset['url'], array('jquery'), $script_asset['version'] ?: WPOPT_VERSION, true);
                    wp_localize_script('wpopt-admin-script', 'fc_plugin', array(
                        'placeholder' => esc_html__('Filter %s', 'wp-optimizer'),
                        'screenName'  => $screen_base
                    ));
                });
            }
        }

        if ($this->option('emoji')) {

            remove_action('wp_head', 'print_emoji_detection_script', 7);
            remove_action('admin_print_scripts', 'print_emoji_detection_script');
            remove_filter('comment_text_rss', 'wp_staticize_emoji');
            remove_filter('the_content_feed', 'wp_staticize_emoji');
            remove_action('wp_print_styles', 'print_emoji_styles');
            remove_action('admin_print_styles', 'print_emoji_styles');
            remove_filter('wp_mail', 'wp_staticize_emoji_for_email');
            remove_action('embed_head', 'print_emoji_detection_script');

            remove_action('init', 'smilies_init', 5);

            // Remove from TinyMCE.
            add_filter('tiny_mce_plugins',
                function ($plugins) {
                    return is_array($plugins) ? array_diff($plugins, array('wpemoji')) : array();
                }
            );
        }

        if ($this->option('wpautop')) {
            remove_filter('the_content', 'wpautop');
            remove_filter('the_excerpt', 'wpautop');
        }

        if ($this->option('ping')) {

            remove_all_filters('pings_open');
            add_filter('pings_open', '__return_false', 20, 2);

            remove_all_actions('do_pings');
            remove_all_actions('do_all_pings');
        }

        if ($this->option('selfping')) {

            add_action('pre_ping', function (&$links) {

                $home = get_option('home');

                foreach ($links as $l => $link) {
                    if (str_starts_with($link, $home)) {
                        unset($links[$l]);
                    }
                }
            });
        }

        // disable feed links.
        if ($this->option('disable.feed-links')) {
            remove_action('wp_head', 'feed_links', 2);
            remove_action('wp_head', 'feed_links_extra', 3);

            add_action('template_redirect', function () {
                if (!is_feed()) {
                    return;
                }

                global $wp_query;

                $wp_query->set_404();
                status_header(404);
                nocache_headers();

                $template = get_404_template();

                if ($template) {
                    include $template;
                }

                exit;
            }, 1);
        }

        // disable xml rpc.
        if ($this->option('disable.xmlrpc')) {

            // Disable use XML-RPC.
            add_filter('xmlrpc_enabled', '__return_false');

            add_action('init', function () {
                if (!defined('XMLRPC_REQUEST') or !XMLRPC_REQUEST) {
                    return;
                }

                status_header(403);
                nocache_headers();
                exit;
            }, 0);

            add_filter('wp_headers', function ($headers) {
                unset($headers['X-Pingback']);

                return $headers;
            }, 100);

            remove_action('wp_head', 'rsd_link');
            remove_action('wp_head', 'wlwmanifest_link');
        }

        if ($this->option('disable.dashicons')) {
            add_action('wp_enqueue_scripts', function () {
                if (!is_user_logged_in()) {
                    wp_dequeue_style('dashicons');
                    wp_deregister_style('dashicons');
                }
            }, 100);
        }

        if ($this->option('admin-bar.hide')) {
            add_filter('show_admin_bar', '__return_false');
        }

        if ($this->option('widgets-disable')) {
            remove_all_actions('widgets_init');

            remove_action('init', 'wp_widgets_init', 1);
            remove_action('after_setup_theme', 'wp_setup_widgets_block_editor', 1);
            remove_action('plugins_loaded', 'wp_maybe_load_widgets', 0);
        }

        /**
         * Dashboard related
         */
        if ($this->option('welcome-panel')) {
            remove_all_actions('welcome_panel');
        }

        if ($this->option('dashboard') or $this->option('admin-hide-comments')) {

            add_action('wp_dashboard_setup', function () {

                if ($this->option('admin-hide-comments')) {
                    // Remove comments metabox from dashboard.
                    remove_meta_box('dashboard_recent_comments', 'dashboard', 'normal');
                }

                if ($this->option('dashboard.wpblog')) {
                    // Remove WordPress Blog Widget.
                    remove_meta_box('dashboard_primary', 'dashboard', 'side');
                    // Remove Other WordPress News Widget.
                    remove_meta_box('dashboard_secondary', 'dashboard', 'side');
                }

                if ($this->option('dashboard.quickpress')) {
                    // Remove Quick Press Widget.
                    remove_meta_box('dashboard_quick_press', 'dashboard', 'side');
                }
            });
        }

        if ($this->option('jquery-migrate')) {

            add_action('wp_default_scripts', function ($scripts) {

                if (!is_admin() and isset($scripts->registered['jquery'])) {
                    $script = $scripts->registered['jquery'];

                    if ($script->deps) {
                        // Check whether the script has any dependencies.
                        $script->deps = array_diff($script->deps, array('jquery-migrate'));
                    }
                }
            });
        }

        if ($this->option('admin-bar-items')) {
            add_action('wp_before_admin_bar_render', array($this, 'admin_bar_remove_items'), 0);
        }

        /**
         * Comments related.
         */
        if ($this->option('disable-comments')) {

            // Close comments on the front-end.
            add_filter('comments_open', '__return_false', 20, 0);
            add_filter('pings_open', '__return_false', 20, 0);

            // Hide existing comments.
            add_filter('comments_array', '__return_empty_array', 10, 0);

            add_action('admin_init', function () {

                // Disable support for comments and trackbacks in post types.
                foreach (get_post_types() as $post_type) {
                    if (post_type_supports($post_type, 'comments')) {
                        remove_post_type_support($post_type, 'comments');
                        remove_post_type_support($post_type, 'trackbacks');
                    }
                }
            });
        }

        if ($this->option('admin-hide-comments')) {

            // Remove comments page in menu.
            add_action('admin_menu', function () {
                remove_menu_page('edit-comments.php');
            });
        }

        if ($this->option('disable.custom_css_cb')) {
            remove_action('wp_head', 'wp_custom_css_cb', 101);
        }

        if ($this->option('disable.dns-prefetch')) {
            remove_action('wp_head', 'wp_resource_hints', 2);
            remove_filter('login_head', 'wp_resource_hints', 8);
        }

        if ($this->option('disable.shortlink')) {
            remove_action('template_redirect', 'wp_shortlink_header', 11);
            remove_action('wp_head', 'wp_shortlink_wp_head', 10);
        }

        if ($this->option('disable.oembed_and_rest')) {

            add_filter('rest_authentication_errors', function () {
                return new \WP_Error('rest_disabled', __('The REST API has been disabled on this site.', 'wp-optimizer'), array('status' => 403));
            });

            // Remove the REST API lines from the HTML Header.
            remove_action('wp_head', 'rest_output_link_wp_head', 10);
            remove_action('wp_head', 'wp_oembed_add_discovery_links', 10);

            // Disabled: remove_action( 'init', 'rest_api_init' ).
            remove_action('rest_api_init', 'rest_api_default_filters', 10);
            remove_action('rest_api_init', 'register_initial_settings', 10);
            remove_action('rest_api_init', 'create_initial_rest_routes', 99);
            remove_action('rest_api_init', 'wp_oembed_register_route');

            // Turn off oEmbed auto discovery.
            add_filter('embed_oembed_discover', '__return_false');

            // Don't filter oEmbed results.
            remove_filter('oembed_dataparse', 'wp_filter_oembed_result', 10);
            remove_filter('oembed_dataparse', 'wp_filter_oembed_iframe_title_attribute', 5);
            remove_filter('oembed_response_data', 'get_oembed_response_data_rich', 10);
            remove_filter('pre_oembed_result', 'wp_filter_pre_oembed_result', 10);
            remove_filter('embed_oembed_html', 'wp_maybe_enqueue_oembed_host_js');

            // Remove oEmbed-specific JavaScript from the front-end and back-end.
            remove_action('wp_head', 'wp_oembed_add_host_js');

            remove_action('template_redirect', 'rest_output_link_header', 11);
        }

        if ($this->option('disable.post_relational_links')) {
            remove_action('wp_head', 'start_post_rel_link');
            remove_action('wp_head', 'parent_post_rel_link');
            remove_action('wp_head', 'index_rel_link');
            remove_action('wp_head', 'adjacent_posts_rel_link');
        }
    }

    protected function setting_tabs(): array
    {
        return [
            'dashboard' => [
                'title' => __('Dashboard', 'wp-optimizer'),
                'icon' => 'grid',
                'fields' => [
                    $this->setting_field(__('Disable Dashboard Welcome Panel', 'wp-optimizer'), "welcome-panel", "checkbox", ['default_value' => true]),
                    $this->setting_field(__('Disable Dashboard WordPress Blog', 'wp-optimizer'), "dashboard.wpblog", "checkbox", ['default_value' => true]),
                    $this->setting_field(__('Disable Dashboard WordPress Quick Press', 'wp-optimizer'), "dashboard.quickpress", "checkbox", ['default_value' => true]),
                ],
            ],
            'admin' => [
                'title' => __('Admin', 'wp-optimizer'),
                'icon' => 'user',
                'fields' => [
                    $this->setting_field(__('Hide Admin Bar', 'wp-optimizer'), "admin-bar.hide", "checkbox"),
                    $this->setting_field(__('Hide Admin Bar for non admins', 'wp-optimizer'), "admin-bar.hide-non-admin", "checkbox", ['default_value' => true]),
                    $this->setting_field(__('Prevent access to admin dashboard for non admins', 'wp-optimizer'), "admin-panel.block-non-admin", "checkbox"),
                    $this->setting_field(__('Redirect to', 'wp-optimizer'), "non-admin-redirect_to", "text", ['parent' => 'admin-panel.block-non-admin', 'default_value' => '/']),
                    $this->setting_field(__('Remove WP logo', 'wp-optimizer'), "admin-bar-items.wp-logo", "checkbox", ['default_value' => true]),
                    $this->setting_field(__('Remove updates shortcut', 'wp-optimizer'), "admin-bar-items.updates", "checkbox", ['default_value' => true]),
                ],
            ],
            'editor' => [
                'title' => __('Page Editor', 'wp-optimizer'),
                'icon' => 'document',
                'fields' => [
                    $this->setting_field(__('Add a selection filter in category list', 'wp-optimizer'), 'category-filter', 'checkbox'),
                    $this->setting_field(__('Disable Block Editor (Gutenberg)', 'wp-optimizer'), "blocks-editor", "checkbox"),
                    $this->setting_field(__('Disable Core Blocks', 'wp-optimizer'), "core-blocks", "checkbox", ['parent' => 'blocks-editor']),
                    $this->setting_field(__('Disable Fonts Management', 'wp-optimizer'), "fonts-management", "checkbox"),
                    $this->setting_field(__('Disable Auto Paragraph', 'wp-optimizer'), "wpautop", "checkbox"),
                ],
            ],
            'theme' => [
                'title' => __('Theme', 'wp-optimizer'),
                'icon' => 'sliders',
                'fields' => [
                    $this->setting_field(__('Disable Global-Style', 'wp-optimizer'), "global-style-disable", "checkbox"),
                    $this->setting_field(__('Disable theme widgets', 'wp-optimizer'), "widgets-disable", "checkbox"),
                    $this->setting_field(__('Disable custom css', 'wp-optimizer'), "disable.custom_css_cb", "checkbox"),
                    $this->setting_field(__('Disable Dashicons on front-end', 'wp-optimizer'), "disable.dashicons", "checkbox"),
                ],
            ],
            'comments' => [
                'title' => __('Comments', 'wp-optimizer'),
                'icon' => 'list',
                'fields' => [
                    $this->setting_field(__("Disable comments", 'wp-optimizer'), "disable-comments", "checkbox"),
                    $this->setting_field(__("Hide comments shortcuts from admin pages", 'wp-optimizer'), "admin-hide-comments", "checkbox"),
                ],
            ],
            'links-and-api' => [
                'title' => __('Links, Feeds & APIs', 'wp-optimizer'),
                'icon' => 'code',
                'fields' => [
                    $this->setting_field(__('Disable DNS prefetch', 'wp-optimizer'), "disable.dns-prefetch", "checkbox"),
                    $this->setting_field(__('Disable short-link generator', 'wp-optimizer'), "disable.shortlink", "checkbox", ['default_value' => true]),
                    $this->setting_field(__('Disable Feed links', 'wp-optimizer'), "disable.feed-links", "checkbox"),
                    $this->setting_field(__('Disable WP-JSON API and oembed', 'wp-optimizer'), "disable.oembed_and_rest", "checkbox"),
                    $this->setting_field(__('Disable Post Relational Links', 'wp-optimizer'), "disable.post_relational_links", "checkbox"),
                    $this->setting_field(__('Disable XML-RPC', 'wp-optimizer'), "disable.xmlrpc", "checkbox"),
                ],
            ],
            'miscellaneous' => [
                'title' => __('Miscellanea', 'wp-optimizer'),
                'icon' => 'tools',
                'fields' => [
                    $this->setting_field(__('Disable WordPress AI features', 'wp-optimizer'), 'disable.ai', 'checkbox'),
                    $this->setting_field(__('Disable WordPress sitemap', 'wp-optimizer'), "core-sitemap", "checkbox"),
                    $this->setting_field(__('Disable pings', 'wp-optimizer'), "ping", "checkbox"),
                    $this->setting_field(__('Disable Self ping', 'wp-optimizer'), "selfping", "checkbox", ['default_value' => true]),
                    $this->setting_field(__('Disable WordPress Emoji support', 'wp-optimizer'), "emoji", "checkbox"),
                    $this->setting_field(__('Disable jQuery Migrate', 'wp-optimizer'), "jquery-migrate", "checkbox"),
                ],
            ],
        ];
    }

    /**
     * Infos.
     *
     * @return array
     */
    protected function infos(): array
    {
        return [
            'welcome-panel'        => __('Hide the welcome panel shown on the WordPress dashboard home screen.', 'wp-optimizer'),
            'dashboard.wpblog'     => __('Remove the default WordPress news/blog dashboard widgets.', 'wp-optimizer'),
            'dashboard.quickpress' => __('Remove the Quick Draft widget from dashboard.', 'wp-optimizer'),
            'admin-bar.hide'       => __('Hide the admin toolbar on the front-end for all users.', 'wp-optimizer'),
            'admin-bar.hide-non-admin' => __('Hide the admin toolbar only for users who are not administrators.', 'wp-optimizer'),
            'admin-panel.block-non-admin' => __('Block non-admin users from accessing wp-admin pages.', 'wp-optimizer'),
            'non-admin-redirect_to' => __('Path used to redirect non-admin users when dashboard access is blocked.', 'wp-optimizer'),
            'admin-bar-items.wp-logo' => __('Remove the WordPress logo item from the admin toolbar.', 'wp-optimizer'),
            'admin-bar-items.updates' => __('Remove the updates shortcut from the admin toolbar.', 'wp-optimizer'),
            'category-filter'      => __('Add a category filter selector in post and page admin lists.', 'wp-optimizer'),
            'blocks-editor'        => __('Disable the block editor (Gutenberg) and related frontend assets.', 'wp-optimizer'),
            'core-blocks'          => __('Disable registration of WordPress core blocks.', 'wp-optimizer'),
            'fonts-management'     => __('Disable WordPress built-in font management features.', 'wp-optimizer'),
            'wpautop'              => __('Disable automatic paragraph formatting applied to post content and excerpts.', 'wp-optimizer'),
            'global-style-disable'  => __('Stop WordPress from outputting Global Styles. Even classic themes can use theme.json and depend on these styles; check the site appearance after enabling this option.', 'wp-optimizer'),
            'widgets-disable'      => __('Disable WordPress widgets initialization and related widget editor hooks.', 'wp-optimizer'),
            'disable-comments'     => __('Disable comments and trackbacks on the front-end and post types.', 'wp-optimizer'),
            'admin-hide-comments'  => __('Hide comments shortcuts and related dashboard items in admin.', 'wp-optimizer'),
            'disable.dns-prefetch'  => __("WordPress DNS prefetch, preloads domain name system (DNS) information for external resources, reducing the time it takes to connect to them. If no external resources is used it's possible to disable it.", 'wp-optimizer'),
            'disable.shortlink'     => __("WordPress short-link generator creates shortened URLs for posts, pages or custom post types. In most cases not necessary.", 'wp-optimizer'),
            'disable.feed-links'   => __('Remove RSS and feed discovery links from page head output and return 404 for feed requests.', 'wp-optimizer'),
            'disable.oembed_and_rest' => __('Disable public REST API access and oEmbed discovery/output hooks.', 'wp-optimizer'),
            'disable.post_relational_links' => __('Remove adjacent, parent and index relational link tags from page head.', 'wp-optimizer'),
            'disable.xmlrpc'       => __('Disable XML-RPC endpoint usage and remove related RSD/WLW discovery tags.', 'wp-optimizer'),
            'disable.ai'           => __('Block requests through the built-in AI client and skip AI provider discovery in WordPress 7.0 or later. Other connectors remain available.', 'wp-optimizer'),
            'core-sitemap'         => __('Disable the native WordPress XML sitemap feature.', 'wp-optimizer'),
            'ping'                 => __('Disable outgoing pingbacks/trackbacks handling.', 'wp-optimizer'),
            'selfping'             => __('Prevent self-pingbacks for internal links on the same site.', 'wp-optimizer'),
            'emoji'                => __('Disable WordPress emoji scripts, styles and related filters.', 'wp-optimizer'),
            'disable.custom_css_cb' => __("WordPress Custom CSS is a feature that allows users to add their own custom styles to a WordPress website, without modifying the theme files.", 'wp-optimizer'),
            'disable.dashicons'     => __('Stop loading Dashicons on the front-end for logged-out visitors.', 'wp-optimizer'),
            'jquery-migrate'        => __("WordPress jQuery Migrate is a plugin that restores deprecated jQuery features removed in newer versions, ensuring compatibility with older themes and plugins.", 'wp-optimizer')
        ];
    }
}

