<?php
/**
 * Cache.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

namespace WPOptimizer\modules;

use WPS\core\Ajax;
use WPS\core\Disk;
use WPS\core\List_Table;
use WPS\core\RequestActions;
use WPS\core\CronActions;
use WPS\core\Settings;
use WPS\core\UtilEnv;
use WPS\modules\Module;

use WPOptimizer\modules\supporters\CacheDropIn;
use WPOptimizer\modules\supporters\DBCache;
use WPOptimizer\modules\supporters\ObjectCache;
use WPOptimizer\modules\supporters\QueryCache;
use WPOptimizer\modules\supporters\QueryCacheTypes;
use WPOptimizer\modules\supporters\StaticCache;
use WPOptimizer\modules\supporters\StaticCacheDirectAccess;
use WPOptimizer\modules\supporters\StaticCacheRules;
use WPOptimizer\modules\supporters\WP_Htaccess;

require_once __DIR__ . '/supporters/cache/querycache_types.class.php';

/**
 * Mod cache class.
 */
class Mod_Cache extends Module
{
    /**
     * Name.
     *
     * @var string|null
     */
    public static ?string $name = 'Cache';

    /**
     * Storage internal.
     *
     * @var string
     */
    public static string $storage_internal = 'cache';


    /**
     * Context.
     *
     * @var string
     */
    protected string $context = 'wpopt';

    /**
     * Dependencies loaded.
     *
     * @var bool
     */
    private bool $dependencies_loaded = false;
    /**
     * Cache auto purge suspensions.
     *
     * @var array
     */
    private array $cache_auto_purge_suspensions = array();
    /**
     * Cache auto purge dirty.
     *
     * @var array
     */
    private array $cache_auto_purge_dirty = array();
    /**
     * Cache runtime suspensions.
     *
     * @var array
     */
    private array $cache_runtime_suspensions = array();
    /**
     * Cache trash cleanup registered.
     *
     * @var bool
     */
    private bool $cache_trash_cleanup_registered = false;

    private const DEFAULT_STATIC_LIFESPAN = '04:00';
    private const DEFAULT_DYNAMIC_LIFESPAN = '01:00';
    private const DEFAULT_STATIC_USER_SCOPE = 'not_logged_in';
    private const STATIC_USER_SCOPES = array('both', 'logged_in', 'not_logged_in');
    private const DEFAULT_STATIC_STATUS_CACHE_POLICY = array('2xx', '4xx', '5xx');
    private const STATIC_STATUS_CACHE_GROUPS = array('2xx', '3xx', '4xx', '5xx');
    private const DEFAULT_LAYER_DISABLE_ADMIN_CACHE = true;
    private const DYNAMIC_CACHE_LAYERS = array('wp_query', 'wp_db');
    private const GLOBAL_DROPIN_LAYERS = array('wp_db', 'object_cache');
    private const CACHE_LAYERS = array('static_pages', 'wp_query', 'wp_db', 'object_cache');
    private const CACHE_RUNTIME_SUSPEND_LAYERS = array('wp_query', 'wp_db', 'object_cache');
    private const CACHE_TRASH_CLEANUP_HOOK = 'WPOPT-CacheTrashCleanup';
    private const CACHE_TRASH_CLEANUP_BATCH_LIMIT = 300;
    private const CACHE_TRASH_CLEANUP_TIME_BUDGET = 2.0;
    private const COMMON_CACHE_BOOLEAN_DEFAULTS = array(
        'cache_include_rules_only'      => false,
        'cache_query_args'              => false,
        'auto_purge_content'            => true,
        'user_agent_exclusions_enabled' => false,
        'no_cache_cookies_enabled'      => true,
    );
    private const CACHE_LAYER_BOOLEAN_DEFAULTS = self::COMMON_CACHE_BOOLEAN_DEFAULTS + array(
        'disable_admin_cache' => self::DEFAULT_LAYER_DISABLE_ADMIN_CACHE,
    );
    private const STATIC_BOOLEAN_DEFAULTS = self::COMMON_CACHE_BOOLEAN_DEFAULTS + array(
        'direct_access_enabled'         => false,
        'disable_admin_cache'           => self::DEFAULT_LAYER_DISABLE_ADMIN_CACHE,
    );

    /**
     * Validate settings.
     *
     * @param mixed $input Input.
     * @param bool  $filtering Filtering.
     * @return array
     */
    public function validate_settings($input, $filtering = false): array
    {
        $new_valid = parent::validate_settings($input, $filtering);
        $can_manage_global_dropins = $this->can_manage_global_dropins();
        $new_valid = $this->protect_global_dropin_settings($new_valid);

        $this->load_dependencies();

        $static_options_changed = false;
        $new_valid['static_pages'] = $this->validate_cache_layer_settings(
            'static_pages',
            (array)($new_valid['static_pages'] ?? array()),
            $input,
            (bool)$filtering,
            $static_options_changed
        );

        $dynamic_options_changed = array();
        foreach (self::DYNAMIC_CACHE_LAYERS as $layer) {
            if ('wp_db' === $layer && !$can_manage_global_dropins) {
                continue;
            }

            $layer_options_changed = false;
            $new_valid[$layer] = $this->validate_cache_layer_settings(
                $layer,
                (array)($new_valid[$layer] ?? array()),
                $input,
                (bool)$filtering,
                $layer_options_changed
            );

            if ($layer_options_changed) {
                $dynamic_options_changed[$layer] = true;
            }
        }

        if (!$filtering && isset($new_valid['static_pages'])) {
            $new_valid['static_pages']['direct_access_enabled'] = $this->sync_static_direct_access((array)$new_valid['static_pages']);
        }

        $wp_query_deactivating = $this->deactivating('wp_query.active', $new_valid);
        $wp_db_deactivating = $this->deactivating('wp_db.active', $new_valid);
        $static_pages_deactivating = $this->deactivating('static_pages.active', $new_valid);

        if ($static_options_changed && !$static_pages_deactivating) {
            $this->flush_single_cache_layer('static_pages');
        }

        if (!empty($dynamic_options_changed['wp_query']) && !$wp_query_deactivating) {
            $this->flush_single_cache_layer('wp_query');
        }

        if (!empty($dynamic_options_changed['wp_db']) && !$wp_db_deactivating) {
            $this->flush_single_cache_layer('wp_db');
        }

        if ($wp_query_deactivating) {
            $this->flush_single_cache_layer('wp_query');
        }

        if ($static_pages_deactivating) {
            $this->deactivate_static_cache_layer();
        }

        if ($can_manage_global_dropins && $this->activating('object_cache.active', $new_valid)) {
            if (!ObjectCache::activate($this->layer_admin_cache_disabled_from_settings($new_valid, 'object_cache'))) {
                $new_valid['object_cache']['active'] = false;
                $this->report_dropin_install_failure(CacheDropIn::OBJECT_CACHE);
            }
        }

        if ($can_manage_global_dropins && $this->deactivating('object_cache.active', $new_valid)) {
            ObjectCache::deactivate();
        }

        if ($can_manage_global_dropins && ($this->activating('wp_db.active', $new_valid) || !empty($dynamic_options_changed['wp_db'])) && !empty($new_valid['wp_db']['active'])) {
            if (!DBCache::activate($this->layer_options_from_settings($new_valid, 'wp_db'))) {
                $new_valid['wp_db'] = (array)$this->option('wp_db', array());
                $this->report_dropin_install_failure(CacheDropIn::DATABASE);
            }
        }

        if ($can_manage_global_dropins && $wp_db_deactivating) {
            CacheDropIn::remove(CacheDropIn::DATABASE);
            $this->flush_single_cache_layer('wp_db');
        }

        return $new_valid;
    }

    /**
     * Validate shared cache settings, retaining each layer's fields and invalidation policy.
     *
     * @param string $layer Layer.
     *
     * @param array  $layer_settings Layer settings.
     *
     * @param mixed  $input Input.
     *
     * @param bool   $filtering Filtering.
     *
     * @param bool   $options_changed Options changed.
     */
    private function validate_cache_layer_settings(string $layer, array $layer_settings, $input, bool $filtering, bool &$options_changed): array
    {
        $input = (array)$input;

        if (!$this->cache_layer_is_configurable($layer)) {
            return $layer_settings;
        }

        if (!$this->layer_input_exists($layer, $input, $filtering, 'active')) {
            if ($this->cache_layer_configuration_form_submitted($layer, $input, $filtering) || !array_key_exists('active', $layer_settings)) {
                $layer_settings['active'] = (bool)$this->option("{$layer}.active", false);
            }
        }

        $static = 'static_pages' === $layer;
        if ($static) {
            $layer_settings['rules'] = StaticCacheRules::normalize_rules($this->get_static_page_rules());
        }
        else {
            unset($layer_settings['rules'], $layer_settings['rules_namespace'], $layer_settings['cache_include_rules_only']);
        }

        $default_lifespan = $static ? self::DEFAULT_STATIC_LIFESPAN : self::DEFAULT_DYNAMIC_LIFESPAN;
        $current_lifespan = $this->normalize_static_lifespan($this->option("{$layer}.lifespan", $default_lifespan), $default_lifespan);
        $new_lifespan = $this->normalize_static_lifespan($this->read_layer_input($layer, $input, $filtering, 'lifespan', $current_lifespan), $default_lifespan);
        $layer_settings['lifespan'] = $new_lifespan;
        $options_changed = $this->layer_input_changed($layer, $input, $filtering, 'lifespan', $current_lifespan, $new_lifespan) || $options_changed;

        foreach ($this->cache_layer_boolean_defaults($layer) as $option_key => $default_value) {
            $current_value = (bool)$this->option("{$layer}.{$option_key}", $default_value);
            $new_value = (bool)$this->read_layer_input($layer, $input, $filtering, $option_key, $current_value);
            $layer_settings[$option_key] = $new_value;

            if ('auto_purge_content' !== $option_key || 'wp_query' === $layer) {
                $options_changed = $this->layer_input_changed($layer, $input, $filtering, $option_key, $current_value, $new_value) || $options_changed;
            }
        }

        if ($static) {
            $current_user_scope = $this->normalize_static_user_scope($this->option('static_pages.user_scope', self::DEFAULT_STATIC_USER_SCOPE));
            $new_user_scope = $this->normalize_static_user_scope($this->read_layer_input($layer, $input, $filtering, 'user_scope', $current_user_scope));
            $layer_settings['user_scope'] = $new_user_scope;
            $options_changed = $this->layer_input_changed($layer, $input, $filtering, 'user_scope', $current_user_scope, $new_user_scope) || $options_changed;
        }

        foreach (array('user_agent_exclusions' => $this->default_static_user_agent_exclusions(), 'no_cache_cookies' => array()) as $option_key => $default_value) {
            $current_patterns = $this->option("{$layer}.{$option_key}", $default_value);
            $new_patterns = $this->normalize_cache_patterns(
                $this->read_layer_input($layer, $input, $filtering, $option_key, $current_patterns)
            );
            $layer_settings[$option_key] = $new_patterns;
            if (!$static || 'user_agent_exclusions' !== $option_key) {
                $options_changed = $this->layer_input_changed($layer, $input, $filtering, $option_key,
                    $this->normalize_cache_patterns($current_patterns), $new_patterns) || $options_changed;
            }
        }

        if ($static) {
            $current_status_policy = $this->normalize_static_status_cache_policy($this->option('static_pages.status_cache_policy', $this->default_static_status_cache_policy()));
            $new_status_policy = $this->normalize_static_status_cache_policy($this->read_layer_input($layer, $input, $filtering, 'status_cache_policy', $current_status_policy));
            $layer_settings['status_cache_policy'] = $new_status_policy;
            $options_changed = $this->layer_input_changed($layer, $input, $filtering, 'status_cache_policy', $current_status_policy, $new_status_policy) || $options_changed;
        }

        if ('wp_query' === $layer) {
            $current_query_types = QueryCacheTypes::normalize($this->option('wp_query.query_types', QueryCacheTypes::DEFAULT_TYPES));
            $new_query_types = QueryCacheTypes::normalize(
                $this->read_layer_input($layer, $input, $filtering, 'query_types', $current_query_types)
            );
            $layer_settings['query_types'] = $new_query_types;
            $options_changed = $this->layer_input_changed($layer, $input, $filtering, 'query_types', $current_query_types, $new_query_types) || $options_changed;
        }

        if ('wp_db' === $layer) {
            $current_tables = $this->normalize_db_cache_tables($this->option('wp_db.tables', $this->default_db_cache_tables()));
            $new_tables = $this->normalize_db_cache_tables(
                $this->read_layer_input($layer, $input, $filtering, 'tables', $current_tables)
            );
            $layer_settings['tables'] = $new_tables;
            $options_changed = $this->layer_input_changed($layer, $input, $filtering, 'tables', $current_tables, $new_tables) || $options_changed;
        }

        return $layer_settings;
    }

    /**
     * Read nested or flat layer input, preserving submitted-value precedence.
     *
     * @param string $layer Layer.
     *
     * @param array  $input Input.
     *
     * @param bool   $filtering Filtering.
     *
     * @param string $option_key Option key.
     *
     * @param mixed  $current_value Current value.
     */
    private function read_layer_input(string $layer, array $input, bool $filtering, string $option_key, $current_value)
    {
        if (isset($input[$layer]) && is_array($input[$layer]) && array_key_exists($option_key, $input[$layer])) {
            return $input[$layer][$option_key];
        }

        $flat_key = "{$layer}.{$option_key}";

        if ($filtering) {
            return Settings::get_option($input, $flat_key, $current_value);
        }

        return array_key_exists($flat_key, $input) ? $input[$flat_key] : $current_value;
    }

    /**
     * Only submitted, non-filtered input can trigger cache invalidation.
     *
     * @param string $layer Layer.
     *
     * @param array  $input Input.
     *
     * @param bool   $filtering Filtering.
     *
     * @param string $option_key Option key.
     *
     * @param mixed  $current_value Current value.
     *
     * @param mixed  $new_value New value.
     */
    private function layer_input_changed(string $layer, array $input, bool $filtering, string $option_key, $current_value, $new_value): bool
    {
        if ($filtering || !$this->layer_input_exists($layer, $input, $filtering, $option_key)) {
            return false;
        }

        return $current_value !== $new_value;
    }

    /**
     * Recognize explicit null values in either supported input representation.
     *
     * @param string $layer Layer.
     *
     * @param array  $input Input.
     *
     * @param bool   $filtering Filtering.
     *
     * @param string $option_key Option key.
     */
    private function layer_input_exists(string $layer, array $input, bool $filtering, string $option_key): bool
    {
        if (isset($input[$layer]) && is_array($input[$layer]) && array_key_exists($option_key, $input[$layer])) {
            return true;
        }

        $flat_key = "{$layer}.{$option_key}";

        if (array_key_exists($flat_key, $input)) {
            return true;
        }

        return $filtering && Settings::get_option($input, $flat_key, null) !== null;
    }

    /**
     * Cache layer configuration form submitted.
     *
     * @param string $layer Layer.
     * @param array  $input Input.
     * @param bool   $filtering Filtering.
     * @return bool
     */
    private function cache_layer_configuration_form_submitted(string $layer, array $input, bool $filtering): bool
    {
        if ($filtering) {
            return false;
        }

        foreach ($this->cache_layer_configuration_keys($layer) as $option_key) {
            if ($this->layer_input_exists($layer, $input, false, $option_key)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Cache layer configuration keys.
     *
     * @param string $layer Layer.
     * @return array
     */
    private function cache_layer_configuration_keys(string $layer): array
    {
        $keys = array(
            'lifespan',
            'cache_query_args',
            'auto_purge_content',
            'disable_admin_cache',
            'user_agent_exclusions_enabled',
            'user_agent_exclusions',
            'no_cache_cookies_enabled',
            'no_cache_cookies',
        );

        if ($this->cache_layer_supports_rules($layer)) {
            $keys[] = 'cache_include_rules_only';
            $keys[] = 'direct_access_enabled';
            $keys[] = 'status_cache_policy';
            $keys[] = 'user_scope';
        }

        if ('wp_db' === $layer) {
            $keys = array_values(array_diff($keys, array('disable_admin_cache')));
        }

        if ('wp_query' === $layer) {
            $keys[] = 'query_types';
        }

        if ('wp_db' === $layer) {
            $keys[] = 'tables';
        }

        return $keys;
    }

    /**
     * Cache layer boolean defaults.
     *
     * @param string $layer Layer.
     * @return array
     */
    private function cache_layer_boolean_defaults(string $layer): array
    {
        if ('static_pages' === $layer) {
            return self::STATIC_BOOLEAN_DEFAULTS;
        }

        $defaults = self::CACHE_LAYER_BOOLEAN_DEFAULTS;

        unset($defaults['cache_include_rules_only']);

        if ('wp_db' === $layer) {
            unset($defaults['disable_admin_cache']);
        }

        return $defaults;
    }

    /**
     * Check whether it can manage global dropins.
     *
     * @return bool
     */
    private function can_manage_global_dropins(): bool
    {
        return !is_multisite() || current_user_can('manage_network_options');
    }

    /**
     * Report dropin install failure.
     *
     * @param string $name Name.
     * @return void
     */
    private function report_dropin_install_failure(string $name): void
    {
        $message = sprintf(__('Could not install the %s cache drop-in. Check for an existing drop-in and verify that the content directory is writable.', 'wp-optimizer'), $name);
        $this->add_notices('error', $message);
        error_log($message);
    }

    /**
     * Protect global dropin settings.
     *
     * @param array $settings Settings.
     * @return array
     */
    private function protect_global_dropin_settings(array $settings): array
    {
        if ($this->can_manage_global_dropins()) {
            return $settings;
        }

        foreach (self::GLOBAL_DROPIN_LAYERS as $layer) {
            $settings[$layer] = (array)$this->option($layer, array());
        }

        return $settings;
    }

    /**
     * Check whether it can manage cache layer.
     *
     * @param string $layer Layer.
     * @return bool
     */
    private function can_manage_cache_layer(string $layer): bool
    {
        return !in_array($layer, self::GLOBAL_DROPIN_LAYERS, true) || $this->can_manage_global_dropins();
    }

    /**
     * Cleanup.
     *
     * @param array $settings Settings.
     * @param array $all_settings All settings.
     * @return bool
     */
    public function cleanup(array $settings = array(), array $all_settings = array()): bool
    {
        $this->load_dependencies();

        $static_settings = (array)Settings::get_option($settings, 'static_pages', $this->option('static_pages', array()));
        $this->deactivate_static_direct_access_fast();
        $response = $this->toggle_static_direct_access_rules(StaticCacheDirectAccess::has_enabled_sites(), $static_settings);
        if ($this->can_manage_global_dropins()) {
            ObjectCache::deactivate();
            $response = CacheDropIn::remove(CacheDropIn::DATABASE) && $response;
            $this->flush_single_cache_layer('wp_db');
        }
        $this->deactivate_static_cache_layer();
        $this->flush_single_cache_layer('wp_query');
        wpopt_remove_cron_hooks(array('WPOPT-ClearCache'));

        return $response;
    }

    /**
     * Activate.
     *
     * @param array $settings Settings.
     * @param array $all_settings All settings.
     * @return bool
     */
    public function activate(array $settings = array(), array $all_settings = array()): bool
    {
        $this->load_dependencies();

        $settings = !empty($settings) ? $settings : $this->option();
        $static_settings = (array)Settings::get_option($settings, 'static_pages', array());
        $response = true;

        if (!empty($static_settings['direct_access_enabled'])) {
            $this->sync_static_direct_access($static_settings);
        }
        else {
            $this->deactivate_static_direct_access_fast();
            $this->toggle_static_direct_access_rules(StaticCacheDirectAccess::has_enabled_sites(), $static_settings);
        }

        if ($this->can_manage_global_dropins() && Settings::get_option($settings, 'object_cache.active')) {
            if (!ObjectCache::activate($this->layer_admin_cache_disabled_from_settings($settings, 'object_cache'))) {
                $this->report_dropin_install_failure(CacheDropIn::OBJECT_CACHE);
                $response = false;
            }
        }

        if ($this->can_manage_global_dropins() && Settings::get_option($settings, 'wp_db.active')) {
            if (!DBCache::activate($this->layer_options_from_settings($settings, 'wp_db'))) {
                $this->report_dropin_install_failure(CacheDropIn::DATABASE);
                $response = false;
            }
        }

        $this->schedule_expired_cache_cleanup($settings);

        return $response;
    }

    /**
     * Load dependencies.
     *
     * @return void
     */
    private function load_dependencies(): void
    {
        if ($this->dependencies_loaded) {
            return;
        }

        require_once WPOPT_SUPPORTERS . 'cache/staticcache.class.php';
        require_once WPOPT_SUPPORTERS . 'cache/dbcache.class.php';
        require_once WPOPT_SUPPORTERS . 'cache/querycache.class.php';
        require_once WPOPT_SUPPORTERS . 'cache/objectcache.class.php';
        require_once WPOPT_SUPPORTERS . 'optisec/localConf.php';

        $this->dependencies_loaded = true;
    }

    /**
     * Flush cache blog.
     *
     * @param mixed $blog_id Blog id.
     * @return void
     */
    public function flush_cache_blog($blog_id): void
    {
        $blog_id = absint($blog_id);
        if (!$blog_id) {
            return;
        }

        $this->load_dependencies();

        $this->flush_single_cache_layer('wp_db', $blog_id);
        $this->flush_single_cache_layer('static_pages', $blog_id);
        $this->flush_single_cache_layer('wp_query', $blog_id);
    }

    /**
     * Flush each site in the network identified by WordPress's network-cache hook.
     *
     * @param mixed $network_id Network id.
     */
    public function flush_cache_network($network_id): void
    {
        $network_id = absint($network_id);
        if (!$network_id) {
            return;
        }

        $site_ids = get_sites(array('network_id' => $network_id, 'fields' => 'ids', 'number' => 0));
        foreach ($site_ids as $site_id) {
            $this->flush_cache_blog($site_id);
        }
    }

    /**
     * Flush handler.
     *
     * @param mixed $arg Arg.
     * @return void
     */
    public function flush_handler($arg = null): void
    {
        $this->flush_cache();
    }

    /**
     * Purge query cache for post id.
     *
     * @param int           $post_id Post id.
     * @param \WP_Post|null $post Post.
     * @return void
     */
    public function purge_query_cache_for_post_id($post_id = 0, ?\WP_Post $post = null): void
    {
        $post_id = absint($post_id);
        if (!$this->wp_query_auto_purge_is_enabled() || !$post_id) {
            return;
        }

        $post = $post ?? get_post($post_id);
        if ($post instanceof \WP_Post) {
            QueryCache::invalidate_post($post);
        }
        else {
            QueryCache::invalidate_scopes(array('all'));
        }
    }

    /**
     * The regular post-cache hook covers the new type. Invalidate the old type as well.
     *
     * @param int      $post_id Post id.
     *
     * @param \WP_Post $after After.
     *
     * @param \WP_Post $before Before.
     */
    public function purge_query_cache_for_post_type_change(int $post_id, \WP_Post $after, \WP_Post $before): void
    {
        if ($before->post_type !== $after->post_type && $this->wp_query_auto_purge_is_enabled()) {
            QueryCache::invalidate_post_type($before->post_type);
        }
    }

    /**
     * Purge query cache for comments.
     *
     * @return void
     */
    public function purge_query_cache_for_comments(): void
    {
        // Native comment-count changes already clean the affected post cache.
        if ($this->wp_query_auto_purge_is_enabled()) {
            QueryCache::invalidate_scopes(array('comments'));
        }
    }

    /**
     * Purge query cache for taxonomy.
     *
     * @param string $taxonomy Taxonomy.
     * @return void
     */
    public function purge_query_cache_for_taxonomy(string $taxonomy = ''): void
    {
        if (!$this->wp_query_auto_purge_is_enabled() || '' === $taxonomy) {
            return;
        }

        QueryCache::invalidate_scopes(array('terms'));
    }

    /**
     * Purge query cache for user.
     *
     * @param int $user User.
     * @return void
     */
    public function purge_query_cache_for_user($user = 0): void
    {
        $user_id = is_object($user) ? absint($user->ID ?? 0) : absint($user);
        if ($this->wp_query_auto_purge_is_enabled() && $user_id) {
            QueryCache::invalidate_scopes(array('users'));
        }
    }

    /**
     * Flush cache.
     *
     * @param bool $just_expired Just expired.
     * @return void
     */
    private function flush_cache($just_expired = false): void
    {
        if (!$this->has_active_cache_layers()) {
            return;
        }

        $this->load_dependencies();

        $this->flush_cache_layers(
            (bool)$just_expired,
            (bool)$this->option('wp_query.active'),
            (bool)$this->option('static_pages.active'),
            (bool)$this->option('wp_db.active')
        );

        if (!$just_expired) {
            $this->purge_cloudflare_cache();
        }
    }

    /**
     * Flush cache layers.
     *
     * @param bool $just_expired Just expired.
     * @param bool $flush_query Flush query.
     * @param bool $flush_static Flush static.
     * @param bool $flush_db Flush db.
     * @return void
     */
    private function flush_cache_layers(bool $just_expired, bool $flush_query, bool $flush_static, bool $flush_db): void
    {
        if ($flush_query) {
            if ($just_expired) {
                QueryCache::flush($this->option('wp_query.lifespan'));
            }
            else {
                $this->flush_single_cache_layer('wp_query');
                $this->cache_auto_purge_dirty['wp_query'] = false;
            }
        }

        if ($flush_static) {
            if ($just_expired) {
                StaticCache::flush($this->option('static_pages.lifespan'));
            }
            else {
                $this->flush_single_cache_layer('static_pages');
                $this->cache_auto_purge_dirty['static_pages'] = false;
            }
        }

        if ($flush_db) {
            if ($just_expired) {
                DBCache::flush($this->option('wp_db.lifespan', self::DEFAULT_DYNAMIC_LIFESPAN));
            }
            else {
                $this->flush_single_cache_layer('wp_db');
                $this->cache_auto_purge_dirty['wp_db'] = false;
            }
        }

        $this->sync_cache_auto_purge_globals();
    }

    /**
     * Actions.
     *
     * @return void
     */
    public function actions(): void
    {
        $this->register_cache_trash_cleanup();
        $this->schedule_expired_cache_cleanup($this->option());

        if (!is_admin() || !current_user_can('manage_options')) {
            return;
        }

        RequestActions::request($this->action_hook, function ($action) {

            $this->load_dependencies();

            $response = $this->handle_cache_action((string)$action, $_POST);
            $notice_status = $response ? 'success' : 'warning';
            $notice_message = $response
                ? __('Action was correctly executed', 'wp-optimizer')
                : __('Action execution failed', 'wp-optimizer');

            $this->add_notices($notice_status, $notice_message);

            return array(
                'wps-status' => $notice_status,
                'wps-notice' => $notice_message,
            );
        }, false, true);
    }

    /**
     * Schedule expired cache cleanup.
     *
     * @param array $settings Settings.
     * @return void
     */
    private function schedule_expired_cache_cleanup(array $settings): void
    {
        if (!$this->settings_have_active_cache_layers($settings)) {
            wpopt_remove_cron_hooks(array('WPOPT-ClearCache'));
            return;
        }

        CronActions::schedule("WPOPT-ClearCache", HOUR_IN_SECONDS * 4, function () {
            $this->flush_cache(true);
        }, '06:00');
    }

    /**
     * Handle the handler AJAX request.
     *
     * @param array $args Args.
     * @return void
     */
    public function ajax_handler($args = array()): void
    {
        if (!current_user_can('manage_options')) {
            Ajax::response(array('text' => __('You are not allowed to perform this action.', 'wp-optimizer')), 'error');
        }

        if (empty($args['nonce']) || !UtilEnv::verify_nonce("{$this->context}-ajax-nonce", (string)$args['nonce'])) {
            Ajax::response(array('text' => __('Invalid request.', 'wp-optimizer')), 'error');
        }

        $this->load_dependencies();

        $form_data = array();
        parse_str((string)($args['form_data'] ?? ''), $form_data);

        $response = $this->handle_cache_action((string)($args['action'] ?? ''), $form_data);
        $action_layer = $this->cache_action_layer((string)($args['action'] ?? ''));
        $notice_status = $response ? 'success' : 'warning';

        Ajax::response(array(
            'text' => $response
                ? __('Action was correctly executed', 'wp-optimizer')
                : __('Action execution failed', 'wp-optimizer'),
            'html' => $this->render_cache_rules_section($action_layer),
        ), $notice_status);
    }

    /**
     * Handle cache action.
     *
     * @param string $action Action.
     * @param array  $input Input.
     * @return bool
     */
    private function handle_cache_action(string $action, array $input = array()): bool
    {
        if (strpos($action, 'reset_cache:') === 0) {
            return $this->reset_cache_layer(substr($action, strlen('reset_cache:')));
        }

        if ('reset_cache' === $action) {
            $this->flush_single_cache_layer('wp_query');
            $this->flush_single_cache_layer('static_pages');

            if ($this->can_manage_global_dropins()) {
                $this->flush_single_cache_layer('wp_db');
                ObjectCache::flush();
            }

            $this->purge_cloudflare_cache();

            return true;
        }

        if ('add_static_rule' === $action) {
            return $this->add_cache_rule('static_pages', $input);
        }

        if (strpos($action, 'add_cache_rule:') === 0) {
            return $this->add_cache_rule(substr($action, strlen('add_cache_rule:')), $input);
        }

        if (strpos($action, 'clear_static_rule:') === 0) {
            return $this->clear_cache_rule('static_pages', substr($action, strlen('clear_static_rule:')));
        }

        if (strpos($action, 'clear_cache_rule:') === 0) {
            [$layer, $rule_id] = $this->parse_cache_rule_action($action, 'clear_cache_rule:');
            return $this->clear_cache_rule($layer, $rule_id);
        }

        if (strpos($action, 'reset_static_rule_stats:') === 0) {
            return $this->reset_cache_rule_stats('static_pages', substr($action, strlen('reset_static_rule_stats:')));
        }

        if (strpos($action, 'reset_cache_rule_stats:') === 0) {
            [$layer, $rule_id] = $this->parse_cache_rule_action($action, 'reset_cache_rule_stats:');
            return $this->reset_cache_rule_stats($layer, $rule_id);
        }

        if (strpos($action, 'toggle_static_rule_mode:') === 0) {
            return $this->toggle_cache_rule_mode('static_pages', substr($action, strlen('toggle_static_rule_mode:')));
        }

        if (strpos($action, 'toggle_cache_rule_mode:') === 0) {
            [$layer, $rule_id] = $this->parse_cache_rule_action($action, 'toggle_cache_rule_mode:');
            return $this->toggle_cache_rule_mode($layer, $rule_id);
        }

        if (strpos($action, 'remove_static_rule:') === 0) {
            return $this->remove_cache_rule('static_pages', substr($action, strlen('remove_static_rule:')));
        }

        if (strpos($action, 'remove_cache_rule:') === 0) {
            [$layer, $rule_id] = $this->parse_cache_rule_action($action, 'remove_cache_rule:');
            return $this->remove_cache_rule($layer, $rule_id);
        }

        return false;
    }

    /**
     * Parse cache rule action.
     *
     * @param string $action Action.
     * @param string $prefix Prefix.
     * @return array
     */
    private function parse_cache_rule_action(string $action, string $prefix): array
    {
        $parts = explode(':', substr($action, strlen($prefix)), 2);

        return [
            sanitize_key((string)($parts[0] ?? '')),
            sanitize_key((string)($parts[1] ?? '')),
        ];
    }

    /**
     * Cache action layer.
     *
     * @param string $action Action.
     * @return string
     */
    private function cache_action_layer(string $action): string
    {
        if ('add_static_rule' === $action || false !== strpos($action, '_static_rule')) {
            return 'static_pages';
        }

        foreach (array('add_cache_rule:', 'clear_cache_rule:', 'reset_cache_rule_stats:', 'toggle_cache_rule_mode:', 'remove_cache_rule:') as $prefix) {
            if (strpos($action, $prefix) === 0) {
                return sanitize_key((string)strtok(substr($action, strlen($prefix)), ':')) ?: 'static_pages';
            }
        }

        return 'static_pages';
    }

    /**
     * Reset cache layer.
     *
     * @param string $layer Layer.
     * @return bool
     */
    private function reset_cache_layer(string $layer): bool
    {
        $layer = sanitize_key($layer);
        if (!$this->can_manage_cache_layer($layer)) {
            return false;
        }

        $layers = $this->get_cache_layers();

        if (!isset($layers[$layer]) || empty($layers[$layer]['active'])) {
            return false;
        }

        call_user_func($layers[$layer]['flush']);

        return true;
    }

    /**
     * Get cache layers.
     *
     * @return array
     */
    private function get_cache_layers(): array
    {
        $this->load_dependencies();

        $layers = [
            'wp_query' => [
                'label' => __('WP_Query Cache', 'wp-optimizer'),
                'active' => (bool)$this->option('wp_query.active'),
                'storage_group' => QueryCache::get_storage_cache_group(),
                'size' => static function (): int {
                    return self::storage_group_size_bytes('wp_query');
                },
                'files' => static function (): int {
                    return self::storage_group_file_count('wp_query');
                },
                'flush' => function (): void {
                    $this->flush_single_cache_layer('wp_query');
                },
            ],
            'wp_db' => [
                'label' => __('Database Query Cache', 'wp-optimizer'),
                'active' => (bool)$this->option('wp_db.active'),
                'storage_group' => DBCache::get_storage_cache_group(),
                'size' => static function (): int {
                    return self::storage_group_size_bytes('wp_db');
                },
                'files' => static function (): int {
                    return self::storage_group_file_count('wp_db');
                },
                'flush' => function (): void {
                    $this->flush_single_cache_layer('wp_db');
                },
            ],
            'object_cache' => [
                'label' => __('Object Cache', 'wp-optimizer'),
                'active' => (bool)$this->option('object_cache.active'),
                'storage_group' => '',
                'size' => null,
                'files' => null,
                'flush' => static function (): void {
                    ObjectCache::flush();
                },
            ],
            'static_pages' => [
                'label' => __('Static Pages Cache', 'wp-optimizer'),
                'active' => (bool)$this->option('static_pages.active'),
                'storage_group' => StaticCache::get_storage_cache_group(),
                'size' => static function (): int {
                    return StaticCache::get_storage_size();
                },
                'files' => static function (): int {
                    return StaticCache::get_storage_file_count();
                },
                'flush' => function (): void {
                    $this->flush_single_cache_layer('static_pages');
                },
            ],
        ];

        if (!$this->can_manage_global_dropins()) {
            unset($layers['wp_db'], $layers['object_cache']);
        }

        return $layers;
    }

    /**
     * Add cache rule.
     *
     * @param string $layer Layer.
     * @param array  $input Input.
     * @return bool
     */
    private function add_cache_rule(string $layer, array $input): bool
    {
        $layer = $this->normalize_cache_layer($layer);
        if ('' === $layer || !$this->cache_layer_supports_rules($layer)) {
            return false;
        }

        $raw_name = $input['static_rule_name'] ?? '';
        $raw_pattern = $input['static_rule_pattern'] ?? '';
        $raw_mode = $input['static_rule_mode'] ?? 'include';

        $name = is_scalar($raw_name) ? sanitize_text_field(wp_unslash((string)$raw_name)) : '';
        $pattern = is_scalar($raw_pattern) ? sanitize_text_field(wp_unslash((string)$raw_pattern)) : '';
        $mode = is_scalar($raw_mode) ? StaticCacheRules::normalize_rule_mode(sanitize_key(wp_unslash((string)$raw_mode))) : 'include';

        if (!StaticCacheRules::pattern_is_valid($pattern)) {
            return false;
        }

        $rules = StaticCacheRules::normalize_rules($this->get_cache_layer_rules($layer));
        $rules[] = StaticCacheRules::create_rule($name, $pattern, $mode);

        return $this->update_cache_layer_rules($layer, $rules);
    }

    /**
     * Clear cache rule.
     *
     * @param string $layer Layer.
     * @param string $rule_id Rule id.
     * @return bool
     */
    private function clear_cache_rule(string $layer, string $rule_id): bool
    {
        $layer = $this->normalize_cache_layer($layer);
        $rule_id = sanitize_key($rule_id);

        if ('' === $layer || !$this->cache_layer_supports_rules($layer) || '' === $rule_id) {
            return false;
        }

        StaticCacheRules::clear_rule($rule_id, $this->cache_layer_storage_group($layer), $this->cache_layer_rules_namespace($layer));

        return true;
    }

    /**
     * Reset cache rule stats.
     *
     * @param string $layer Layer.
     * @param string $rule_id Rule id.
     * @return bool
     */
    private function reset_cache_rule_stats(string $layer, string $rule_id): bool
    {
        $layer = $this->normalize_cache_layer($layer);
        $rule_id = sanitize_key($rule_id);

        if ('' === $layer || !$this->cache_layer_supports_rules($layer) || '' === $rule_id) {
            return false;
        }

        StaticCacheRules::delete_rule_stats($rule_id, $this->cache_layer_rules_namespace($layer));

        return true;
    }

    /**
     * Remove cache rule.
     *
     * @param string $layer Layer.
     * @param string $rule_id Rule id.
     * @return bool
     */
    private function remove_cache_rule(string $layer, string $rule_id): bool
    {
        $layer = $this->normalize_cache_layer($layer);
        $rule_id = sanitize_key($rule_id);

        if ('' === $layer || !$this->cache_layer_supports_rules($layer) || '' === $rule_id) {
            return false;
        }
        $removed = false;
        $rules = array_values(array_filter(
            StaticCacheRules::normalize_rules($this->get_cache_layer_rules($layer)),
            static function (array $rule) use ($rule_id, &$removed): bool {
                if ($rule['id'] === $rule_id) {
                    $removed = true;
                    return false;
                }

                return true;
            }
        ));

        if (!$removed) {
            return false;
        }

        StaticCacheRules::clear_rule($rule_id, $this->cache_layer_storage_group($layer), $this->cache_layer_rules_namespace($layer));
        StaticCacheRules::delete_rule_stats($rule_id, $this->cache_layer_rules_namespace($layer));

        return $this->update_cache_layer_rules($layer, $rules);
    }

    /**
     * Toggle cache rule mode.
     *
     * @param string $layer Layer.
     * @param string $rule_id Rule id.
     * @return bool
     */
    private function toggle_cache_rule_mode(string $layer, string $rule_id): bool
    {
        $layer = $this->normalize_cache_layer($layer);
        $rule_id = sanitize_key($rule_id);

        if ('' === $layer || !$this->cache_layer_supports_rules($layer) || '' === $rule_id) {
            return false;
        }

        $updated = false;
        $rules = array_map(
            static function (array $rule) use ($rule_id, &$updated): array {
                if ($rule['id'] !== $rule_id) {
                    return $rule;
                }

                $rule['mode'] = ($rule['mode'] ?? 'include') === 'include' ? 'exclude' : 'include';
                $updated = true;

                return $rule;
            },
            StaticCacheRules::normalize_rules($this->get_cache_layer_rules($layer))
        );

        if (!$updated) {
            return false;
        }

        $updated = $this->update_cache_layer_rules($layer, $rules);

        if ($updated) {
            $this->flush_single_cache_layer($layer);
        }

        return $updated;
    }

    /**
     * Get static page rules.
     *
     * @return array
     */
    private function get_static_page_rules(): array
    {
        return (array)wps('wpopt')->settings->get($this->slug . '.static_pages.rules', []);
    }

    /**
     * Get cache layer rules.
     *
     * @param string $layer Layer.
     * @return array
     */
    private function get_cache_layer_rules(string $layer): array
    {
        $layer = $this->normalize_cache_layer($layer);

        if ('' === $layer || !$this->cache_layer_supports_rules($layer)) {
            return array();
        }

        return (array)wps('wpopt')->settings->get($this->slug . ".{$layer}.rules", []);
    }

    /**
     * Normalize cache layer.
     *
     * @param string $layer Layer.
     * @return string
     */
    private function normalize_cache_layer(string $layer): string
    {
        $layer = sanitize_key($layer);

        return $this->cache_layer_is_configurable($layer) && $this->can_manage_cache_layer($layer) ? $layer : '';
    }

    /**
     * Cache layer is configurable.
     *
     * @param string $layer Layer.
     * @return bool
     */
    private function cache_layer_is_configurable(string $layer): bool
    {
        return in_array($layer, array('static_pages', 'wp_query', 'wp_db'), true);
    }

    /**
     * Cache layer supports rules.
     *
     * @param string $layer Layer.
     * @return bool
     */
    private function cache_layer_supports_rules(string $layer): bool
    {
        return 'static_pages' === $layer;
    }

    /**
     * Cache layer label.
     *
     * @param string $layer Layer.
     * @return string
     */
    private function cache_layer_label(string $layer): string
    {
        switch ($layer) {
            case 'wp_query':
                return __('WP_Query Cache', 'wp-optimizer');
            case 'wp_db':
                return __('Database Query Cache', 'wp-optimizer');
            case 'static_pages':
                return __('Static Pages Cache', 'wp-optimizer');
        }

        return __('Cache', 'wp-optimizer');
    }

    /**
     * Cache layer rules namespace.
     *
     * @param string $layer Layer.
     * @return string
     */
    private function cache_layer_rules_namespace(string $layer): string
    {
        return 'static_pages' === $layer ? 'static' : $layer;
    }

    /**
     * Cache layer storage group.
     *
     * @param string $layer Layer.
     * @return string
     */
    private function cache_layer_storage_group(string $layer): string
    {
        $this->load_dependencies();

        if ('wp_query' === $layer) {
            return QueryCache::get_storage_cache_group();
        }

        if ('wp_db' === $layer) {
            return DBCache::get_storage_cache_group();
        }

        return StaticCache::get_static_cache_group();
    }

    /**
     * Flush single cache layer.
     *
     * @param string $layer Layer.
     * @param int    $blog_id Blog id.
     * @return void
     */
    private function flush_single_cache_layer(string $layer, int $blog_id = 0): void
    {
        if ('wp_query' === $layer) {
            QueryCache::invalidate_scopes(array('all'), $blog_id);
            $this->flush_cache_storage_group(QueryCache::get_storage_cache_group(), $blog_id);
            return;
        }

        if ('wp_db' === $layer) {
            DBCache::invalidate($blog_id);
            $this->flush_cache_storage_group(DBCache::get_storage_cache_group(), $blog_id);
            StaticCacheRules::clear_all_entries('wp_db', $blog_id);
            return;
        }

        $this->flush_static_cache_layer($blog_id);
    }

    /**
     * Flush static cache layer.
     *
     * @param int $blog_id Blog id.
     * @return void
     */
    private function flush_static_cache_layer(int $blog_id = 0): void
    {
        require_once WPOPT_SUPPORTERS . 'cache/staticcache.class.php';
        $this->flush_cache_storage_group(StaticCache::get_storage_cache_group(), $blog_id);

        StaticCacheDirectAccess::clear_index($blog_id);

        StaticCacheRules::clear_all_entries('static', $blog_id);
    }

    /**
     * Deactivate static cache layer.
     *
     * @return void
     */
    private function deactivate_static_cache_layer(): void
    {
        $this->flush_static_cache_layer();
        $this->deactivate_static_direct_access_fast();
    }

    /**
     * Flush static direct index.
     *
     * @return void
     */
    private function flush_static_direct_index(): void
    {
        StaticCacheDirectAccess::clear_index();
    }

    /**
     * Deactivate static direct access fast.
     *
     * @return bool
     */
    private function deactivate_static_direct_access_fast(): bool
    {
        return StaticCacheDirectAccess::deactivate();
    }

    /**
     * Flush cache storage group.
     *
     * @param string $storage_group Storage group.
     * @param int    $blog_id Blog id.
     * @return void
     */
    private function flush_cache_storage_group(string $storage_group, int $blog_id = 0): void
    {
        if ('' === $storage_group) {
            return;
        }

        $storage = wps('wpopt')->storage;
        if (!is_dir($storage->get_path($storage_group, '', $blog_id))) {
            return;
        }
        $trash_root = $this->cache_trash_root();
        if (!Disk::make_path($trash_root, true)) {
            return;
        }

        $trash_name = sanitize_file_name(str_replace(array('/', '\\'), '-', trim($storage_group, '/\\')));
        if ($blog_id > 0) {
            $trash_name .= '-blog-' . $blog_id;
        }

        $destination = trailingslashit($trash_root) . $trash_name . '-' . wps_time('YmdHis') . '-' . wp_generate_password(8, false, false);

        if ($storage->detach($storage_group, $destination, $blog_id)) {
            $this->schedule_cache_trash_cleanup(10);
        }
    }

    /**
     * Cache trash root.
     *
     * @return string
     */
    private function cache_trash_root(): string
    {
        return trailingslashit(WPOPT_STORAGE) . 'cache-trash';
    }

    /**
     * Register cache trash cleanup.
     *
     * @return void
     */
    private function register_cache_trash_cleanup(): void
    {
        if ($this->cache_trash_cleanup_registered) {
            return;
        }

        add_action(self::CACHE_TRASH_CLEANUP_HOOK, array($this, 'cleanup_cache_trash'));
        $this->cache_trash_cleanup_registered = true;

        if ($this->cache_trash_has_entries()) {
            $this->schedule_cache_trash_cleanup(30);
        }
    }

    /**
     * Schedule cache trash cleanup.
     *
     * @param int $delay Delay.
     * @return void
     */
    private function schedule_cache_trash_cleanup(int $delay = 60): void
    {
        if (!function_exists('wp_next_scheduled') || !function_exists('wp_schedule_single_event')) {
            return;
        }

        if (!wp_next_scheduled(self::CACHE_TRASH_CLEANUP_HOOK)) {
            wp_schedule_single_event(time() + max(1, $delay), self::CACHE_TRASH_CLEANUP_HOOK);
        }
    }

    /**
     * Cleanup cache trash.
     *
     * @return void
     */
    public function cleanup_cache_trash(): void
    {
        if ($this->delete_cache_trash_batch()) {
            $this->schedule_cache_trash_cleanup(60);
        }
    }

    /**
     * Delete cache trash batch.
     *
     * @return bool
     */
    private function delete_cache_trash_batch(): bool
    {
        $trash_root = realpath($this->cache_trash_root());
        if (!$trash_root || !is_dir($trash_root)) {
            return false;
        }

        $deadline = microtime(true) + self::CACHE_TRASH_CLEANUP_TIME_BUDGET;
        $deleted = 0;

        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($trash_root, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );

            foreach ($iterator as $item) {
                if (microtime(true) >= $deadline || $deleted >= self::CACHE_TRASH_CLEANUP_BATCH_LIMIT) {
                    break;
                }

                $item_path = $item->getPathname();
                if (!$this->path_is_inside($item_path, $trash_root)) {
                    continue;
                }

                if ($item->isDir()) {
                    @rmdir($item_path);
                }
                else {
                    @unlink($item_path);
                }

                $deleted++;
            }
        } catch (\UnexpectedValueException $exception) {
            return false;
        }

        return $this->cache_trash_has_entries();
    }

    /**
     * Cache trash has entries.
     *
     * @return bool
     */
    private function cache_trash_has_entries(): bool
    {
        $trash_root = realpath($this->cache_trash_root());
        if (!$trash_root || !is_dir($trash_root)) {
            return false;
        }

        try {
            $iterator = new \FilesystemIterator($trash_root, \FilesystemIterator::SKIP_DOTS);
            return $iterator->valid();
        } catch (\UnexpectedValueException $exception) {
            return false;
        }
    }

    /**
     * Path is inside.
     *
     * @param string $path Path.
     * @param string $base Base.
     * @return bool
     */
    private function path_is_inside(string $path, string $base): bool
    {
        $path = wp_normalize_path($path);
        $base = trailingslashit(wp_normalize_path($base));

        return strpos($path, $base) === 0;
    }

    /**
     * Normalize static user scope.
     *
     * @param mixed $scope Scope.
     * @return string
     */
    private function normalize_static_user_scope($scope): string
    {
        $scope = is_scalar($scope) ? sanitize_key((string)$scope) : '';

        if (in_array($scope, self::STATIC_USER_SCOPES, true)) {
            return $scope;
        }

        return self::DEFAULT_STATIC_USER_SCOPE;
    }

    /**
     * Normalize the literal/regex lists shared by cache settings and runtime options.
     *
     * @param mixed $patterns Patterns.
     */
    private function normalize_cache_patterns($patterns): array
    {
        if (is_string($patterns)) {
            $patterns = preg_split("#[\r\n]+#", $patterns);
        }

        if (!is_array($patterns)) {
            return array();
        }

        return array_values(array_unique(array_filter(array_map(static function ($pattern): string {
            return sanitize_text_field(trim((string)$pattern));
        }, array_filter($patterns, 'is_scalar')))));
    }

    /**
     * Default static user agent exclusions.
     *
     * @return array
     */
    private function default_static_user_agent_exclusions(): array
    {
        return array(
            'curl',
            'wget',
            'python-requests',
            'Go-http-client',
            'Apache-HttpClient',
            'PostmanRuntime',
            'httpie',
            'libwww-perl',
            '/bot|crawler|spider/i',
        );
    }

    /**
     * Normalize static lifespan.
     *
     * @param mixed  $lifespan Lifespan.
     * @param string $default Default.
     * @return string
     */
    private function normalize_static_lifespan($lifespan, string $default = self::DEFAULT_STATIC_LIFESPAN): string
    {
        $lifespan = is_scalar($lifespan) ? trim((string)$lifespan) : '';

        if (preg_match('/^(\d{1,2}):(\d{2})(?::\d{2})?$/', $lifespan, $matches)) {
            $hours = min(23, max(0, (int)$matches[1]));
            $minutes = min(59, max(0, (int)$matches[2]));

            return sprintf('%02d:%02d', $hours, $minutes);
        }

        return $default;
    }

    /**
     * Default static status cache policy.
     *
     * @return array
     */
    private function default_static_status_cache_policy(): array
    {
        return self::DEFAULT_STATIC_STATUS_CACHE_POLICY;
    }

    /**
     * Get static status cache policy options.
     *
     * @return array
     */
    private function get_static_status_cache_policy_options(): array
    {
        return array(
            '2xx' => __('2xx Success', 'wp-optimizer'),
            '3xx' => __('3xx Redirects', 'wp-optimizer'),
            '4xx' => __('4xx Client errors', 'wp-optimizer'),
            '5xx' => __('5xx Server errors', 'wp-optimizer'),
        );
    }

    /**
     * Normalize static status cache policy.
     *
     * @param mixed $statuses Statuses.
     * @return array
     */
    private function normalize_static_status_cache_policy($statuses): array
    {
        if (is_string($statuses)) {
            $statuses = '' === $statuses ? array() : preg_split("#[\s,]+#", $statuses);
        }

        if (!is_array($statuses)) {
            return $this->default_static_status_cache_policy();
        }

        $normalized = array();

        foreach ($statuses as $status) {
            $status = strtolower(sanitize_key((string)$status));

            if (in_array($status, self::STATIC_STATUS_CACHE_GROUPS, true)) {
                $normalized[] = $status;
            }
        }

        return array_values(array_unique($normalized));
    }

    /**
     * Get wp query cache type options.
     *
     * @return array
     */
    private function get_wp_query_cache_type_options(): array
    {
        return array(
            'post'             => __('Post queries', 'wp-optimizer'),
            'page'             => __('Page queries', 'wp-optimizer'),
            'attachment'       => __('Attachment queries', 'wp-optimizer'),
            'custom_post_type' => __('Custom post type queries', 'wp-optimizer'),
            'taxonomy_query'   => __('Taxonomy queries', 'wp-optimizer'),
            'meta_query'       => __('Meta queries', 'wp-optimizer'),
            'search_query'     => __('Search queries', 'wp-optimizer'),
            'author_query'     => __('Author queries', 'wp-optimizer'),
            'date_query'       => __('Date queries', 'wp-optimizer'),
            'id_query'         => __('Specific ID/name queries', 'wp-optimizer'),
            'feed_query'       => __('Feed queries', 'wp-optimizer'),
        );
    }

    /**
     * Default db cache tables.
     *
     * @return array
     */
    private function default_db_cache_tables(): array
    {
        return array_keys($this->get_db_cache_table_options());
    }

    /**
     * Get db cache table options.
     *
     * @return array
     */
    private function get_db_cache_table_options(): array
    {
        global $wpdb;

        $tables = array();

        if ($wpdb instanceof \wpdb) {
            $results = $wpdb->get_col('SHOW TABLES');

            if (is_array($results)) {
                $tables = array_map('strval', $results);
            }
        }

        if (empty($tables) && isset($wpdb)) {
            foreach (array('posts', 'postmeta', 'terms', 'termmeta', 'term_taxonomy', 'term_relationships', 'comments', 'commentmeta', 'users', 'usermeta', 'options') as $property) {
                if (!empty($wpdb->{$property}) && is_string($wpdb->{$property})) {
                    $tables[] = $wpdb->{$property};
                }
            }
        }

        $tables = array_values(array_unique(array_filter($tables)));
        natcasesort($tables);

        $options = array();

        foreach ($tables as $table) {
            $table = (string)$table;
            $options[strtolower($table)] = $this->format_db_table_label($table);
        }

        return $options;
    }

    /**
     * Normalize db cache tables.
     *
     * @param mixed $tables Tables.
     * @return array
     */
    private function normalize_db_cache_tables($tables): array
    {
        if (is_string($tables)) {
            $tables = '' === $tables ? array() : preg_split("#[\s,]+#", $tables);
        }

        if (!is_array($tables)) {
            return $this->default_db_cache_tables();
        }

        $available = array_map('strtolower', array_keys($this->get_db_cache_table_options()));
        $requested = array_map(static function ($table): string {
            return strtolower((string)$table);
        }, $tables);
        $normalized = array_values(array_intersect($available, $requested));

        if (empty($normalized) && !empty(array_filter($tables))) {
            return $this->default_db_cache_tables();
        }

        return $normalized;
    }

    /**
     * Format db table label.
     *
     * @param string $table Table.
     * @return string
     */
    private function format_db_table_label(string $table): string
    {
        global $wpdb;

        $prefix = isset($wpdb) && is_string($wpdb->prefix ?? null) ? $wpdb->prefix : '';

        if ('' !== $prefix && 0 === strpos($table, $prefix)) {
            return substr($table, strlen($prefix)) ?: $table;
        }

        return $table;
    }

    /**
     * Update cache layer rules.
     *
     * @param string $layer Layer.
     * @param array  $rules Rules.
     * @return bool
     */
    private function update_cache_layer_rules(string $layer, array $rules): bool
    {
        $layer = $this->normalize_cache_layer($layer);

        if ('' === $layer || !$this->cache_layer_supports_rules($layer)) {
            return false;
        }

        $updated = wps('wpopt')->settings->update(
            $this->slug . ".{$layer}.rules",
            StaticCacheRules::normalize_rules($rules),
            true
        );

        if ('static_pages' === $layer && $updated && (bool)$this->option('static_pages.direct_access_enabled', false)) {
            $this->flush_static_direct_index();
            StaticCacheDirectAccess::write_runtime_files($this->static_direct_access_options());
        }

        return $updated;
    }

    /**
     * Sync static direct access.
     *
     * @param array $static_options Static options.
     * @return bool
     */
    private function sync_static_direct_access(array $static_options): bool
    {
        $requested = !empty($static_options['direct_access_enabled']);

        if (!$requested) {
            $this->deactivate_static_direct_access_fast();
            $this->toggle_static_direct_access_rules(StaticCacheDirectAccess::has_enabled_sites(), $static_options);
            return false;
        }

        if (empty($static_options['active'])) {
            $this->deactivate_static_direct_access_fast();
            $this->toggle_static_direct_access_rules(StaticCacheDirectAccess::has_enabled_sites(), $static_options);
            $this->add_notices('warning', __('Static cache direct access is saved but inactive until static page cache is enabled.', 'wp-optimizer'));

            return true;
        }

        if (StaticCacheDirectAccess::activate($static_options) && $this->toggle_static_direct_access_rules(true, $static_options)) {
            return true;
        }

        $this->add_notices('warning', __('Static cache direct access is saved, but server rules or runtime files could not be updated. Check server rules file and cache directory permissions.', 'wp-optimizer'));

        return true;
    }

    /**
     * Toggle static direct access rules.
     *
     * @param bool  $enabled Enabled.
     * @param array $static_options Static options.
     * @return bool
     */
    private function toggle_static_direct_access_rules(bool $enabled, array $static_options): bool
    {
        $settings = $this->option();
        $settings['static_pages'] = $static_options;

        $htaccess = new WP_Htaccess($settings);
        $htaccess->toggle_rule('static_direct_access', $enabled);

        return !$htaccess->edited() || $htaccess->write();
    }

    /**
     * Get static direct access status.
     *
     * @param array $static_options Static options.
     * @return array
     */
    private function get_static_direct_access_status(array $static_options): array
    {
        $settings = $this->option();
        $settings['static_pages'] = $static_options;

        $runtime_status = StaticCacheDirectAccess::status();
        $rules_path = WP_Htaccess::get_rules_path();
        $server_rule_exists = false;

        if ('' !== $rules_path) {
            $htaccess = new WP_Htaccess($settings);
            $server_rule_exists = $htaccess->has_rule('static_direct_access');
        }

        $ready = !empty($static_options['active'])
            && !empty($runtime_status['config_enabled'])
            && !empty($runtime_status['bootstrap_exists'])
            && $server_rule_exists;

        if (empty($static_options['active'])) {
            $message = __('Saved, but static page cache is disabled.', 'wp-optimizer');
        }
        elseif (empty($runtime_status['supported'])) {
            $message = __('Saved, but the WordPress root or cache directory is not writable.', 'wp-optimizer');
        }
        elseif (empty($runtime_status['config_enabled']) || empty($runtime_status['bootstrap_exists'])) {
            $message = __('Saved, but the direct access runtime files are not installed yet.', 'wp-optimizer');
        }
        elseif (!$server_rule_exists) {
            $message = sprintf(
                __('Runtime ready, but the server rule is missing in %s.', 'wp-optimizer'),
                '' !== $rules_path ? basename($rules_path) : WP_Htaccess::get_rules_file_name()
            );
        }
        else {
            $message = empty($static_options['disable_admin_cache']) && in_array(Settings::get_option($static_options, 'user_scope', self::DEFAULT_STATIC_USER_SCOPE), array('both', 'logged_in'), true)
                ? __('Installed: eligible anonymous and logged-in cache hits bypass WordPress.', 'wp-optimizer')
                : __('Installed: eligible anonymous cache hits bypass WordPress.', 'wp-optimizer');
        }

        return array(
            'ready'              => $ready,
            'message'            => $message,
            'runtime'            => $runtime_status,
            'rules_path'         => $rules_path,
            'rules_writable'     => WP_Htaccess::is_rules_file_writable(),
            'server_rule_exists' => $server_rule_exists,
        );
    }

    /**
     * Initialize the component.
     *
     * @return void
     */
    protected function init(): void
    {
        $this->register_cache_trash_cleanup();

        if (!$this->has_active_cache_layers()) {
            return;
        }

        if (is_multisite()) {
            require_once WPOPT_SUPPORTERS . 'cache/staticcache_direct.class.php';
            StaticCacheDirectAccess::register_multisite_hooks();
        }

        $this->cache_flush_hooks();

        $this->loader();
    }

    /**
     * Check whether it has active cache layers.
     *
     * @return bool
     */
    private function has_active_cache_layers(): bool
    {
        return $this->settings_have_active_cache_layers($this->option());
    }

    /**
     * Settings have active cache layers.
     *
     * @param array $settings Settings.
     * @return bool
     */
    private function settings_have_active_cache_layers(array $settings): bool
    {
        return (bool)Settings::get_option($settings, 'wp_query.active')
            || (bool)Settings::get_option($settings, 'wp_db.active')
            || (bool)Settings::get_option($settings, 'static_pages.active')
            || (bool)Settings::get_option($settings, 'object_cache.active');
    }

    /**
     * Layer options.
     *
     * @param string $layer Layer.
     * @return array
     */
    private function layer_options(string $layer): array
    {
        return $this->normalize_runtime_layer_options($layer, (array)$this->option($layer));
    }

    /**
     * Layer options from settings.
     *
     * @param array  $settings Settings.
     * @param string $layer Layer.
     * @return array
     */
    private function layer_options_from_settings(array $settings, string $layer): array
    {
        return $this->normalize_runtime_layer_options($layer, (array)Settings::get_option($settings, $layer, array()));
    }

    /**
     * Normalize runtime layer options.
     *
     * @param string $layer Layer.
     * @param array  $options Options.
     * @return array
     */
    private function normalize_runtime_layer_options(string $layer, array $options): array
    {
        if (!$this->cache_layer_is_configurable($layer)) {
            return $options;
        }

        if (in_array($layer, self::DYNAMIC_CACHE_LAYERS, true)) {
            $options = array_merge(
                array(
                    'lifespan' => self::DEFAULT_DYNAMIC_LIFESPAN,
                ),
                self::CACHE_LAYER_BOOLEAN_DEFAULTS,
                $options
            );
            $options['user_agent_exclusions'] = $this->normalize_cache_patterns($options['user_agent_exclusions'] ?? $this->default_static_user_agent_exclusions());
            $options['no_cache_cookies'] = $this->normalize_cache_patterns($options['no_cache_cookies'] ?? array());

            if ('wp_query' === $layer) {
                $options['query_types'] = QueryCacheTypes::normalize($options['query_types'] ?? QueryCacheTypes::DEFAULT_TYPES);
            }

            if ('wp_db' === $layer) {
                $options['tables'] = $this->normalize_db_cache_tables($options['tables'] ?? $this->default_db_cache_tables());
            }
        }

        if ($this->cache_layer_supports_rules($layer)) {
            $options['rules'] = StaticCacheRules::normalize_rules((array)($options['rules'] ?? $this->get_cache_layer_rules($layer)));
        }
        else {
            unset($options['rules'], $options['cache_include_rules_only']);
        }

        unset($options['rules_namespace']);

        return $options;
    }

    /**
     * Layer admin cache disabled from settings.
     *
     * @param array  $settings Settings.
     * @param string $layer Layer.
     * @return bool
     */
    private function layer_admin_cache_disabled_from_settings(array $settings, string $layer): bool
    {
        return (bool)Settings::get_option($settings, "{$layer}.disable_admin_cache", self::DEFAULT_LAYER_DISABLE_ADMIN_CACHE);
    }

    /**
     * Static direct access options.
     *
     * @return array
     */
    private function static_direct_access_options(): array
    {
        return (array)$this->option('static_pages', array());
    }

    /**
     * Purge cloudflare cache.
     *
     * @return bool
     */
    private function purge_cloudflare_cache(): bool
    {
        $cloudflare = wps('wpopt')->moduleHandler->get_module_instance('cloudflare');

        if (!$cloudflare || !method_exists($cloudflare, 'purge_cache')) {
            return false;
        }

        return (bool)$cloudflare->purge_cache();
    }

    /**
     * Static auto purge is enabled.
     *
     * @return bool
     */
    private function static_auto_purge_is_enabled(): bool
    {
        return (bool)$this->option('static_pages.auto_purge_content', true);
    }

    /**
     * Dynamic auto purge is enabled.
     *
     * @param string $layer Layer.
     * @return bool
     */
    private function dynamic_auto_purge_is_enabled(string $layer): bool
    {
        return (bool)$this->option("{$layer}.auto_purge_content", true);
    }

    /**
     * Wp query auto purge is enabled.
     *
     * @return bool
     */
    private function wp_query_auto_purge_is_enabled(): bool
    {
        if (!(bool)$this->option('wp_query.active') || !$this->dynamic_auto_purge_is_enabled('wp_query')) {
            return false;
        }

        if ($this->cache_auto_purge_is_suspended('wp_query')) {
            return false;
        }

        return true;
    }

    /**
     * Cache is active.
     *
     * @return bool
     */
    public function cache_is_active(): bool
    {
        return !empty($this->get_active_cache_layers());
    }

    /**
     * Suspend cache auto purge.
     *
     * @param string $source Source.
     * @return bool
     */
    public function suspend_cache_auto_purge(string $source = ''): bool
    {
        $active_layers = $this->get_active_cache_layers();

        if (empty($active_layers)) {
            return false;
        }

        foreach ($active_layers as $layer) {
            $this->increment_cache_auto_purge_suspension($layer);
            $this->mark_cache_auto_purge_dirty($layer);

            if (in_array($layer, self::CACHE_RUNTIME_SUSPEND_LAYERS, true)) {
                $this->increment_cache_runtime_suspension($layer);
            }
        }

        $this->sync_cache_auto_purge_globals();

        return true;
    }

    /**
     * Resume cache auto purge.
     *
     * @param bool   $flush_if_dirty Flush if dirty.
     * @param string $source Source.
     * @return bool
     */
    public function resume_cache_auto_purge(bool $flush_if_dirty = true, string $source = ''): bool
    {
        if (!$this->has_cache_auto_purge_suspensions()) {
            return false;
        }

        $remaining_auto_purge_suspensions = $this->cache_auto_purge_suspensions;
        foreach (self::CACHE_LAYERS as $layer) {
            if (empty($remaining_auto_purge_suspensions[$layer])) {
                continue;
            }

            $remaining_auto_purge_suspensions[$layer]--;

            if ($remaining_auto_purge_suspensions[$layer] <= 0) {
                unset($remaining_auto_purge_suspensions[$layer]);
            }
        }

        $should_flush_dirty_layers = $flush_if_dirty && empty(array_filter($remaining_auto_purge_suspensions));
        $flushed = true;

        if ($should_flush_dirty_layers) {
            $flushed = $this->flush_dirty_cache_layers();
        }

        foreach (self::CACHE_LAYERS as $layer) {
            $this->decrement_cache_auto_purge_suspension($layer);
        }

        foreach (self::CACHE_RUNTIME_SUSPEND_LAYERS as $layer) {
            $this->decrement_cache_runtime_suspension($layer);
        }

        $this->sync_cache_auto_purge_globals();

        return $flushed;
    }

    /**
     * Flush cache layers active.
     *
     * @return bool
     */
    public function flush_cache_layers_active(): bool
    {
        $active_layers = $this->get_active_cache_layers();

        if (empty($active_layers)) {
            $this->cache_auto_purge_dirty = array();
            $this->sync_cache_auto_purge_globals();
            return false;
        }

        $this->load_dependencies();
        $this->flush_cache_layers(
            false,
            in_array('wp_query', $active_layers, true),
            in_array('static_pages', $active_layers, true),
            in_array('wp_db', $active_layers, true)
        );

        if (in_array('object_cache', $active_layers, true)) {
            ObjectCache::flush();
            $this->cache_auto_purge_dirty['object_cache'] = false;
            $this->sync_cache_auto_purge_globals();
        }

        return true;
    }

    /**
     * Get active cache layers.
     *
     * @return array
     */
    private function get_active_cache_layers(): array
    {
        $active_layers = array();

        foreach (self::CACHE_LAYERS as $layer) {
            if ((bool)$this->option("{$layer}.active")) {
                $active_layers[] = $layer;
            }
        }

        return $active_layers;
    }

    /**
     * Cache auto purge is suspended.
     *
     * @param string $layer Layer.
     * @return bool
     */
    private function cache_auto_purge_is_suspended(string $layer): bool
    {
        if (empty($this->cache_auto_purge_suspensions[$layer])) {
            return false;
        }

        $this->mark_cache_auto_purge_dirty($layer);

        return true;
    }

    /**
     * Mark cache auto purge dirty.
     *
     * @param string $layer Layer.
     * @return void
     */
    private function mark_cache_auto_purge_dirty(string $layer): void
    {
        if (!in_array($layer, self::CACHE_LAYERS, true)) {
            return;
        }

        $this->cache_auto_purge_dirty[$layer] = true;
        $this->sync_cache_auto_purge_globals();
    }

    /**
     * Increment cache auto purge suspension.
     *
     * @param string $layer Layer.
     * @return void
     */
    private function increment_cache_auto_purge_suspension(string $layer): void
    {
        if (!in_array($layer, self::CACHE_LAYERS, true)) {
            return;
        }

        $this->cache_auto_purge_suspensions[$layer] = absint($this->cache_auto_purge_suspensions[$layer] ?? 0) + 1;
    }

    /**
     * Decrement cache auto purge suspension.
     *
     * @param string $layer Layer.
     * @return void
     */
    private function decrement_cache_auto_purge_suspension(string $layer): void
    {
        if (empty($this->cache_auto_purge_suspensions[$layer])) {
            return;
        }

        $this->cache_auto_purge_suspensions[$layer]--;

        if ($this->cache_auto_purge_suspensions[$layer] <= 0) {
            unset($this->cache_auto_purge_suspensions[$layer]);
        }
    }

    /**
     * Check whether it has cache auto purge suspensions.
     *
     * @return bool
     */
    private function has_cache_auto_purge_suspensions(): bool
    {
        return !empty(array_filter($this->cache_auto_purge_suspensions));
    }

    /**
     * Increment cache runtime suspension.
     *
     * @param string $layer Layer.
     * @return void
     */
    private function increment_cache_runtime_suspension(string $layer): void
    {
        if (!in_array($layer, self::CACHE_RUNTIME_SUSPEND_LAYERS, true)) {
            return;
        }

        $this->cache_runtime_suspensions[$layer] = absint($this->cache_runtime_suspensions[$layer] ?? 0) + 1;
    }

    /**
     * Decrement cache runtime suspension.
     *
     * @param string $layer Layer.
     * @return void
     */
    private function decrement_cache_runtime_suspension(string $layer): void
    {
        if (empty($this->cache_runtime_suspensions[$layer])) {
            return;
        }

        $this->cache_runtime_suspensions[$layer]--;

        if ($this->cache_runtime_suspensions[$layer] <= 0) {
            unset($this->cache_runtime_suspensions[$layer]);
        }
    }

    /**
     * Flush dirty cache layers.
     *
     * @return bool
     */
    private function flush_dirty_cache_layers(): bool
    {
        $active_layers = $this->get_active_cache_layers();
        $dirty_layers = array_values(array_filter($active_layers, function (string $layer): bool {
            return !empty($this->cache_auto_purge_dirty[$layer]);
        }));

        if (empty($dirty_layers)) {
            return true;
        }

        $this->load_dependencies();
        $this->flush_cache_layers(
            false,
            in_array('wp_query', $dirty_layers, true),
            in_array('static_pages', $dirty_layers, true),
            in_array('wp_db', $dirty_layers, true)
        );

        if (in_array('object_cache', $dirty_layers, true)) {
            ObjectCache::flush();
            $this->cache_auto_purge_dirty['object_cache'] = false;
            $this->sync_cache_auto_purge_globals();
        }

        return true;
    }

    /**
     * Sync cache auto purge globals.
     *
     * @return void
     */
    private function sync_cache_auto_purge_globals(): void
    {
        $GLOBALS['wpopt_cache_auto_purge_suspensions'] = array_sum(array_map('absint', $this->cache_auto_purge_suspensions));
        $GLOBALS['wpopt_cache_auto_purge_suspended_layers'] = array_keys(array_filter($this->cache_auto_purge_suspensions));
        $GLOBALS['wpopt_cache_auto_purge_dirty_layers'] = array_keys(array_filter($this->cache_auto_purge_dirty));
        $GLOBALS['wpopt_cache_runtime_suspensions'] = array_sum(array_map('absint', $this->cache_runtime_suspensions));
        $GLOBALS['wpopt_cache_runtime_suspended_layers'] = array_keys(array_filter($this->cache_runtime_suspensions));
    }

    /**
     * Purge static cache for post.
     *
     * @param int      $post_id Post id.
     * @param \WP_Post $post Post.
     * @param bool     $update Update.
     * @return void
     */
    public function purge_static_cache_for_post(int $post_id, \WP_Post $post, bool $update): void
    {
        if ($update || wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) {
            return;
        }

        $this->purge_static_cache_paths($this->get_post_related_static_paths($post));
    }

    /**
     * Purge static cache for post update.
     *
     * @param int      $post_id Post id.
     * @param \WP_Post $post_after Post after.
     * @param \WP_Post $post_before Post before.
     * @return void
     */
    public function purge_static_cache_for_post_update(int $post_id, \WP_Post $post_after, \WP_Post $post_before): void
    {
        if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) {
            return;
        }

        $paths = array_merge(
            $this->get_post_related_static_paths($post_before),
            $this->get_post_related_static_paths($post_after)
        );

        $this->purge_static_cache_paths($paths);
    }

    /**
     * Purge static cache for post id.
     *
     * @param int $post_id Post id.
     * @return void
     */
    public function purge_static_cache_for_post_id(int $post_id): void
    {
        if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) {
            return;
        }

        $post = get_post($post_id);
        if (!$post instanceof \WP_Post) {
            $this->purge_static_cache_paths(array(home_url('/')));
            return;
        }

        $this->purge_static_cache_paths($this->get_post_related_static_paths($post));
    }

    /**
     * Purge static cache for term.
     *
     * @param int    $term_id Term id.
     * @param int    $tt_id Tt id.
     * @param string $taxonomy Taxonomy.
     * @param mixed  $deleted_term Deleted term.
     * @return void
     */
    public function purge_static_cache_for_term(int $term_id, int $tt_id = 0, string $taxonomy = '', $deleted_term = null): void
    {
        $paths = array(home_url('/'));
        $term_link = $deleted_term instanceof \WP_Term
            ? get_term_link($deleted_term)
            : get_term_link($term_id, $taxonomy);

        if (!is_wp_error($term_link)) {
            $paths[] = $term_link;
        }

        $this->purge_static_cache_paths($paths);
    }

    /**
     * Purge static cache for object terms.
     *
     * @param int    $object_id Object id.
     * @param array  $terms Terms.
     * @param array  $tt_ids Tt ids.
     * @param string $taxonomy Taxonomy.
     * @param bool   $append Append.
     * @param array  $old_tt_ids Old tt ids.
     * @return void
     */
    public function purge_static_cache_for_object_terms(int $object_id, array $terms, array $tt_ids, string $taxonomy, bool $append, array $old_tt_ids): void
    {
        $post = get_post($object_id);
        if (!$post instanceof \WP_Post) {
            return;
        }

        $paths = $this->get_post_related_static_paths($post);

        if (!empty($old_tt_ids)) {
            $old_terms = get_terms(array(
                'taxonomy' => $taxonomy,
                'hide_empty' => false,
                'term_taxonomy_id' => array_map('absint', $old_tt_ids),
            ));

            if (!is_wp_error($old_terms)) {
                foreach ($old_terms as $term) {
                    $term_link = get_term_link($term);
                    if (!is_wp_error($term_link)) {
                        $paths[] = $term_link;
                    }
                }
            }
        }

        $this->purge_static_cache_paths($paths);
    }

    /**
     * Purge static cache for comment.
     *
     * @param string      $new_status New status.
     * @param string      $old_status Old status.
     * @param \WP_Comment $comment Comment.
     * @return void
     */
    public function purge_static_cache_for_comment(string $new_status, string $old_status, \WP_Comment $comment): void
    {
        if ($new_status === $old_status || ('approved' !== $new_status && 'approved' !== $old_status)) {
            return;
        }

        $post = get_post((int)$comment->comment_post_ID);
        if (!$post instanceof \WP_Post) {
            return;
        }

        $this->purge_static_cache_paths($this->get_post_related_static_paths($post));
    }

    /**
     * Get post related static paths.
     *
     * @param \WP_Post $post Post.
     * @return array
     */
    private function get_post_related_static_paths(\WP_Post $post): array
    {
        $paths = array(home_url('/'));

        $permalink = get_permalink($post);
        if (is_string($permalink) && '' !== $permalink) {
            $paths[] = $permalink;
        }

        $post_type_archive = get_post_type_archive_link($post->post_type);
        if (is_string($post_type_archive) && '' !== $post_type_archive) {
            $paths[] = $post_type_archive;
        }

        foreach (get_object_taxonomies($post->post_type, 'objects') as $taxonomy) {
            if (empty($taxonomy->public) && empty($taxonomy->publicly_queryable)) {
                continue;
            }

            $terms = get_the_terms($post, $taxonomy->name);
            if (empty($terms) || is_wp_error($terms)) {
                continue;
            }

            foreach ($terms as $term) {
                $term_link = get_term_link($term);
                if (!is_wp_error($term_link)) {
                    $paths[] = $term_link;
                }
            }
        }

        $author_link = get_author_posts_url((int)$post->post_author);
        if (is_string($author_link) && '' !== $author_link) {
            $paths[] = $author_link;
        }

        return $paths;
    }

    /**
     * Purge static cache paths.
     *
     * @param array $urls Urls.
     * @return int
     */
    private function purge_static_cache_paths(array $urls): int
    {
        if ($this->cache_auto_purge_is_suspended('static_pages')) {
            return 0;
        }

        $this->load_dependencies();

        $paths = array();
        foreach ($urls as $url) {
            $path = $this->url_to_static_request_path((string)$url);

            if (null === $path) {
                continue;
            }

            $paths[] = $path;
        }

        $paths = array_values(array_unique($paths));

        if (empty($paths)) {
            return 0;
        }

        return StaticCacheRules::clear_paths($paths, StaticCache::get_static_cache_group());
    }

    /**
     * Url to static request path.
     *
     * @param string $url Url.
     * @return string|null
     */
    private function url_to_static_request_path(string $url): ?string
    {
        if ('' === $url) {
            return null;
        }

        $path = wp_parse_url($url, PHP_URL_PATH);
        if (!is_string($path)) {
            return null;
        }

        $home_path = wp_parse_url(home_url('/'), PHP_URL_PATH);
        $home_path = is_string($home_path) ? trim($home_path, '/') : '';
        $path = trim($path, '/');

        if ('' !== $home_path && ($path === $home_path || 0 === strpos($path, $home_path . '/'))) {
            $path = trim(substr($path, strlen($home_path)), '/');
        }

        return $path;
    }

    /**
     * Cache flush hooks.
     *
     * @return void
     */
    private function cache_flush_hooks(): void
    {
        if ($this->option('static_pages.active')) {
            add_action('wps_frontend_page_ready', array($this, 'purge_frontend_asset_page'), 10, 1);
            add_action('wps_frontend_assets_invalidated', array($this, 'purge_frontend_asset_pages'), 10, 0);
        }
        if ($this->option('wp_query.active') or $this->option('wp_db.active') or $this->option('static_pages.active')) {

            add_action('clean_site_cache', array($this, 'flush_cache_blog'), 10, 1); // blog_id.
            add_action('clean_network_cache', array($this, 'flush_cache_network'), 10, 1);
        }

        if ($this->option('wp_query.active') && $this->dynamic_auto_purge_is_enabled('wp_query')) {
            add_action('clean_post_cache', array($this, 'purge_query_cache_for_post_id'), 10, 2);
            add_action('clean_attachment_cache', array($this, 'purge_query_cache_for_post_id'), 10, 1);
            add_action('post_updated', array($this, 'purge_query_cache_for_post_type_change'), 10, 3);
            add_action('clean_comment_cache', array($this, 'purge_query_cache_for_comments'), 10, 0);

            add_action('set_object_terms', array($this, 'purge_query_cache_for_post_id'), 10, 1);
            add_action('deleted_term_relationships', array($this, 'purge_query_cache_for_post_id'), 10, 1);
            add_action('clean_taxonomy_cache', array($this, 'purge_query_cache_for_taxonomy'), 10, 1);

            add_action('clean_user_cache', array($this, 'purge_query_cache_for_user'), 10, 1);
        }

        if ($this->option('static_pages.active') && $this->static_auto_purge_is_enabled()) {
            add_action('save_post', array($this, 'purge_static_cache_for_post'), 20, 3);
            add_action('post_updated', array($this, 'purge_static_cache_for_post_update'), 20, 3);
            add_action('before_delete_post', array($this, 'purge_static_cache_for_post_id'), 20, 1);
            add_action('trashed_post', array($this, 'purge_static_cache_for_post_id'), 20, 1);
            add_action('untrashed_post', array($this, 'purge_static_cache_for_post_id'), 20, 1);
            add_action('set_object_terms', array($this, 'purge_static_cache_for_object_terms'), 20, 6);
            add_action('edited_term', array($this, 'purge_static_cache_for_term'), 20, 3);
            add_action('delete_term', array($this, 'purge_static_cache_for_term'), 20, 4);
            add_action('transition_comment_status', array($this, 'purge_static_cache_for_comment'), 20, 3);
        }
    }

    /**
     * Purge frontend asset page.
     *
     * @param string $url Url.
     * @return void
     */
    public function purge_frontend_asset_page(string $url): void
    {
        if (wp_parse_url($url, PHP_URL_HOST) === wp_parse_url(home_url('/'), PHP_URL_HOST)) {
            $this->purge_static_cache_paths(array($url));
        }
    }

    /**
     * Purge frontend asset pages.
     *
     * @return void
     */
    public function purge_frontend_asset_pages(): void
    {
        $this->flush_static_cache_layer();
    }

    /**
     * Loader.
     *
     * @return void
     */
    private function loader(): void
    {
        if ($this->option('wp_query.active')) {
            require_once WPOPT_SUPPORTERS . 'cache/cache_dispatcher.class.php';
            require_once WPOPT_SUPPORTERS . 'cache/cache_request_policy.class.php';
            require_once WPOPT_SUPPORTERS . 'cache/querycache.class.php';
            QueryCache::getInstance($this->option('wp_query.lifespan', '04:00:00'), $this->layer_options('wp_query'));
        }

        if ($this->option('static_pages.active')) {
            require_once WPOPT_SUPPORTERS . 'cache/staticcache.class.php';
            StaticCache::getInstance($this->option('static_pages.lifespan', self::DEFAULT_STATIC_LIFESPAN . ':00'), $this->layer_options('static_pages'));
        }
    }

    /**
     * Setting fields.
     *
     * @param string $filter Filter.
     * @return array
     */
    protected function setting_fields($filter = ''): array
    {
        $fields = array(
            $this->group_setting_fields(
                $this->setting_field(__('WP_Query Cache', 'wp-optimizer'), 'wp_query_cache', 'separator'),
                $this->setting_field(__('Active', 'wp-optimizer'), "wp_query.active", "checkbox", ['default' => true]),
                $this->setting_field(__('Configure', 'wp-optimizer'), "wp_query.configuration", "conf", [
                    'parent' => 'wp_query.active',
                    'value'  => [
                        'text' => __('Configure', 'wp-optimizer'),
                        'href' => wps_admin_route_url('wpopt', 'conf-cache-wp_query'),
                    ],
                ]),
            ),
        );

        if ($this->can_manage_global_dropins()) {
            $fields[] = $this->group_setting_fields(
                $this->setting_field(__('Database Query Cache', 'wp-optimizer'), 'db_query_cache', 'separator'),
                $this->setting_field(__('Active', 'wp-optimizer'), "wp_db.active", "checkbox", ['default' => true]),
                $this->setting_field(__('Configure', 'wp-optimizer'), "wp_db.configuration", "conf", [
                    'parent' => 'wp_db.active',
                    'value'  => [
                        'text' => __('Configure', 'wp-optimizer'),
                        'href' => wps_admin_route_url('wpopt', 'conf-cache-wp_db'),
                    ],
                ]),
            );
            $fields[] = $this->group_setting_fields(
                $this->setting_field(__('Object Cache', 'wp-optimizer'), 'object_cache', 'separator'),
                $this->setting_field(__('Active', 'wp-optimizer'), "object_cache.active", "checkbox"),
            );
        }

        $fields[] = $this->group_setting_fields(
                $this->setting_field(__('Static Pages Cache', 'wp-optimizer'), 'static_page_cache', 'separator'),
                $this->setting_field(__('Active', 'wp-optimizer'), "static_pages.active", "checkbox"),
                $this->setting_field(__('Configure', 'wp-optimizer'), "static_pages.configuration", "conf", [
                    'parent' => 'static_pages.active',
                    'value'  => [
                        'text' => __('Configure', 'wp-optimizer'),
                        'href' => wps_admin_route_url('wpopt', 'conf-cache-static_pages'),
                    ],
                ]),
        );

        return $this->group_setting_fields(...$fields);
    }

    /**
     * Infos.
     *
     * @return array
     */
    protected function infos(): array
    {
        return [
            'wp_query_cache'        => __('Stores the results of WP_Query for faster retrieval on subsequent requests.', 'wp-optimizer'),
            'db_query_cache'        => __('Stores frequently used database queries in memory to reduce the number of queries made to the database, improving website performance.', 'wp-optimizer') . '<br/>' .
                __('Use Configure to set this engine lifetime, regex rules and request exclusions. WPOPT_CACHE_DB_LIFETIME can still override the generated lifetime when explicitly defined.', 'wp-optimizer') . '<br/>' .
                __('To enable caching also for option table paste "define(\'WPOPT_CACHE_DB_OPTIONS\', true)" in wp.config.', 'wp-optimizer'),
            'object_cache'          => __('Stores PHP objects in memory for fast retrieval, reducing the need to recreate objects, improving website performance. Needs Redis or Memcached to be installed.', 'wp-optimizer'),
            'static_page_cache'     => __('Stores static HTML pages generated from dynamic content to avoid repeated processing.', 'wp-optimizer')
        ];
    }

    /**
     * Print header.
     *
     * @return string
     */
    protected function print_header(): string
    {
        ob_start();
        ?>
        <form id="wpopt-cache-reset-action-form" method="POST" autocapitalize="off" autocomplete="off" class="wpopt-cache-reset-action-form" hidden>
            <?php RequestActions::nonce_field($this->action_hook); ?>
        </form>
        <?php
        return ob_get_clean();
    }

    /**
     * Print before settings fields.
     *
     * @return string
     */
    protected function print_before_settings_fields(): string
    {
        return $this->cache_reset_panel();
    }

    /**
     * Cache reset panel.
     *
     * @return string
     */
    private function cache_reset_panel(): string
    {
        $layers = array_filter(
            $this->get_cache_layers(),
            static function (array $layer): bool {
                return !empty($layer['active']);
            }
        );

        if (empty($layers)) {
            return '';
        }

        ob_start();
        ?>
        <div class="wpopt-cache-reset-panel">
            <?php foreach ($layers as $layer_key => $layer) : ?>
                <row class="wps-custom-action wpopt-cache-reset-row">
                    <div class="wpopt-cache-reset-copy">
                        <b class="wpopt-cache-reset-name"><?php echo esc_html($layer['label']); ?></b>
                        <span class="wpopt-cache-reset-size">
                            <span><?php _e('Cache size', 'wp-optimizer') ?></span>
                            <strong>
                                <?php
                                echo esc_html($this->cache_layer_size_label($layer));
                                ?>
                            </strong>
                        </span>
                    </div>
                    <button form="wpopt-cache-reset-action-form" class="wps wps-button wpopt-btn is-danger" type="submit" name="<?php echo esc_attr($this->action_hook); ?>" value="<?php echo esc_attr('reset_cache:' . $layer_key); ?>"><?php _e('Reset Cache', 'wp-optimizer'); ?></button>
                </row>
            <?php endforeach; ?>
        </div>
        <?php
        return ob_get_clean();
    }

    /**
     * Cache layer size label.
     *
     * @param array $layer Layer.
     * @return string
     */
    private function cache_layer_size_label(array $layer): string
    {
        if (!isset($layer['size']) || !is_callable($layer['size'])) {
            return __('N/A', 'wp-optimizer');
        }

        try {
            $bytes = max(0, (int)call_user_func($layer['size']));
            $file_count = isset($layer['files']) && is_callable($layer['files']) ? max(0, (int)call_user_func($layer['files'])) : null;
            $file_count_label = null !== $file_count
                ? sprintf(
                    ' (%s %s)',
                    function_exists('number_format_i18n') ? number_format_i18n($file_count) : number_format($file_count),
                    1 === $file_count ? __('file', 'wp-optimizer') : __('files', 'wp-optimizer')
                )
                : '';

            return sprintf(
                '%s%s',
                (string)size_format($bytes, 2),
                $file_count_label
            );
        } catch (\Throwable $exception) {
            return __('N/A', 'wp-optimizer');
        }
    }

    /**
     * Storage group size bytes.
     *
     * @param string $layer Layer.
     * @return int
     */
    private static function storage_group_size_bytes(string $layer): int
    {
        $storage = wps('wpopt')->storage;
        $storage_group = self::storage_group_for_layer($layer);

        if (method_exists($storage, 'get_size_bytes')) {
            return max(0, (int)$storage->get_size_bytes($storage_group));
        }

        if (method_exists($storage, 'get_path')) {
            return max(0, Disk::calc_size($storage->get_path($storage_group)));
        }

        return 0;
    }

    /**
     * Storage group file count.
     *
     * @param string $layer Layer.
     * @return int
     */
    private static function storage_group_file_count(string $layer): int
    {
        $storage = wps('wpopt')->storage;

        if (!method_exists($storage, 'get_path')) {
            return 0;
        }

        return Disk::count_files($storage->get_path(self::storage_group_for_layer($layer)));
    }

    /**
     * Storage group for layer.
     *
     * @param string $layer Layer.
     * @return string
     */
    private static function storage_group_for_layer(string $layer): string
    {
        switch ($layer) {
            case 'wp_query':
                return QueryCache::get_storage_cache_group();
            case 'wp_db':
                return DBCache::get_storage_cache_group();
            case 'static_pages':
                return StaticCache::get_storage_cache_group();
        }

        return '';
    }

    /**
     * Print footer.
     *
     * @return string
     */
    protected function print_footer(): string
    {
        return '';
    }

    /**
     * Get configuration page label.
     *
     * @param string $target Target.
     * @return string
     */
    public function get_configuration_page_label(string $target): string
    {
        if ('wp_query' === $target) {
            return __('WP_Query cache configuration', 'wp-optimizer');
        }

        if ('wp_db' === $target) {
            return __('Database query cache configuration', 'wp-optimizer');
        }

        if ('static_pages' === $target) {
            return __('Static cache configuration', 'wp-optimizer');
        }

        return __('Cache configuration', 'wp-optimizer');
    }

    /**
     * Render configuration page.
     *
     * @param string $target Target.
     * @return void
     */
    public function render_configuration_page(string $target): void
    {
        if ($this->restricted_access('settings')) {
            echo '<block><h2>' . esc_html__('This Module is disabled for you or for your settings.', 'wp-optimizer') . '</h2></block>';
            return;
        }

        if (!$this->can_manage_cache_layer($target)) {
            echo '<block><h2>' . esc_html__('Only a Multisite network administrator can manage global cache drop-ins.', 'wp-optimizer') . '</h2></block>';
            return;
        }

        if (in_array($target, self::DYNAMIC_CACHE_LAYERS, true)) {
            $this->render_dynamic_cache_configuration_page($target);
            return;
        }

        if ('static_pages' !== $target) {
            echo '<block><h2>' . esc_html__('Configuration not found.', 'wp-optimizer') . '</h2></block>';
            return;
        }

        $this->load_dependencies();

        $static_pages_active = (bool)$this->option('static_pages.active', false);
        $user_scope = $this->normalize_static_user_scope($this->option('static_pages.user_scope', self::DEFAULT_STATIC_USER_SCOPE));
        $static_lifespan = $this->normalize_static_lifespan($this->option('static_pages.lifespan', self::DEFAULT_STATIC_LIFESPAN));
        $cache_include_rules_only = (bool)$this->option('static_pages.cache_include_rules_only', false);
        $cache_query_args = (bool)$this->option('static_pages.cache_query_args', false);
        $auto_purge_content = (bool)$this->option('static_pages.auto_purge_content', true);
        $cache_admin_requests = !(bool)$this->option('static_pages.disable_admin_cache', self::DEFAULT_LAYER_DISABLE_ADMIN_CACHE);
        $user_agent_exclusions_enabled = (bool)$this->option('static_pages.user_agent_exclusions_enabled', false);
        $user_agent_exclusions = $this->normalize_cache_patterns($this->option('static_pages.user_agent_exclusions', $this->default_static_user_agent_exclusions()));
        if (empty($user_agent_exclusions)) {
            $user_agent_exclusions = $this->default_static_user_agent_exclusions();
        }
        $no_cache_cookies_enabled = (bool)$this->option('static_pages.no_cache_cookies_enabled', true);
        $no_cache_cookies = $this->normalize_cache_patterns($this->option('static_pages.no_cache_cookies', array()));
        $direct_access_enabled = (bool)$this->option('static_pages.direct_access_enabled', false);
        $direct_access_status = $this->get_static_direct_access_status((array)$this->option('static_pages', array()));
        $status_policy_options = $this->get_static_status_cache_policy_options();
        $status_cache_policy = $this->normalize_static_status_cache_policy($this->option('static_pages.status_cache_policy', $this->default_static_status_cache_policy()));
        $status_cache_policy_label = $status_cache_policy
            ? implode(', ', array_slice($status_cache_policy, 0, 4))
            : __('No statuses selected', 'wp-optimizer');
        $ignore_query_args = !$cache_query_args;
        $user_scope_options = array(
            'both' => __('Both', 'wp-optimizer'),
            'logged_in' => __('Logged in', 'wp-optimizer'),
            'not_logged_in' => __('Not logged in', 'wp-optimizer'),
        );
        $option_name = wps($this->context)->settings->get_context();

        ?>
        <section class="wps-wrap wpopt-static-conf">
            <div class="wpopt-static-conf-back">
                <a class="button button-secondary" href="<?php echo esc_url(wps_module_setting_url('wpopt', $this->slug)); ?>">
                    <span class="dashicons dashicons-arrow-left-alt2" aria-hidden="true"></span>
                    <span class="wpopt-back-label"><?php esc_html_e('Back to Cache settings', 'wp-optimizer'); ?></span>
                </a>
            </div>

            <block class="wps-gridRow wpopt-static-rules wpopt-static-conf-section wpopt-static-toggle-section">
                <div class="wpopt-static-rules-head">
                    <h3><?php esc_html_e('Caching options', 'wp-optimizer'); ?></h3>
                </div>
                <?php if (!$static_pages_active) : ?>
                    <div class="wpopt-static-config-warning">
                        <strong><?php esc_html_e('Static page cache is disabled.', 'wp-optimizer'); ?></strong>
                        <span><?php esc_html_e('These options are saved, but no pages are stored until Static pages is enabled from the main Cache settings.', 'wp-optimizer'); ?></span>
                    </div>
                <?php endif; ?>
                <form id="wps-options" action="options.php" method="post" autocapitalize="off" autocomplete="off" class="wpopt-static-toggle-form">
                    <?php settings_fields("{$this->context}-settings"); ?>
                    <input type="hidden" name="option_panel" value="settings-<?php echo esc_attr($this->slug); ?>">
                    <input type="hidden" name="<?php echo esc_attr("{$option_name}[change]"); ?>" value="<?php echo esc_attr($this->slug); ?>">
                    <div class="wpopt-static-toggle">
                        <span>
                            <strong><?php esc_html_e('Lifespan', 'wp-optimizer'); ?></strong>
                            <small><?php esc_html_e('How long each static page cache entry remains valid. Format: hours:minutes.', 'wp-optimizer'); ?></small>
                        </span>
                        <div class="wpopt-static-time-control">
                            <div class="wps-time-stepper wpopt-static-time-stepper">
                                <button class="wps-time-stepper-btn" type="button" data-wps-time-step="-1" aria-label="<?php esc_attr_e('Decrease time', 'wp-optimizer'); ?>">-</button>
                                <input class="wps-time-stepper-input" type="text" inputmode="numeric" pattern="[0-9]{2}:[0-9]{2}" maxlength="5" name="<?php echo esc_attr("{$option_name}[static_pages.lifespan]"); ?>" value="<?php echo esc_attr($static_lifespan); ?>" step="900" placeholder="00:00" aria-label="<?php esc_attr_e('Lifespan hours and minutes', 'wp-optimizer'); ?>">
                                <button class="wps-time-stepper-btn" type="button" data-wps-time-step="1" aria-label="<?php esc_attr_e('Increase time', 'wp-optimizer'); ?>">+</button>
                            </div>
                        </div>
                    </div>
                    <label class="wpopt-static-toggle">
                        <span>
                            <strong><?php esc_html_e('Cache only include regex rules', 'wp-optimizer'); ?></strong>
                            <small><?php esc_html_e('When disabled, all eligible pages are cached and include rules only track matching pages.', 'wp-optimizer'); ?></small>
                        </span>
                        <input type="hidden" name="<?php echo esc_attr("{$option_name}[static_pages.cache_include_rules_only]"); ?>" value="0">
                        <input class="wps-apple-switch" type="checkbox" name="<?php echo esc_attr("{$option_name}[static_pages.cache_include_rules_only]"); ?>" value="1" <?php checked($cache_include_rules_only); ?>>
                    </label>
                    <label class="wpopt-static-toggle">
                        <span>
                            <strong><?php esc_html_e('Ignore query args', 'wp-optimizer'); ?></strong>
                            <small><?php esc_html_e('When enabled, query parameters are ignored for static cache. Search queries remain excluded.', 'wp-optimizer'); ?></small>
                        </span>
                        <input type="hidden" name="<?php echo esc_attr("{$option_name}[static_pages.cache_query_args]"); ?>" value="1">
                        <input class="wps-apple-switch" type="checkbox" name="<?php echo esc_attr("{$option_name}[static_pages.cache_query_args]"); ?>" value="0" <?php checked($ignore_query_args); ?>>
                    </label>
                    <label class="wpopt-static-toggle">
                        <span>
                            <strong><?php esc_html_e('Auto purge on content changes', 'wp-optimizer'); ?></strong>
                            <small><?php esc_html_e('When content changes, only related static pages are cleared instead of flushing the whole cache.', 'wp-optimizer'); ?></small>
                        </span>
                        <input type="hidden" name="<?php echo esc_attr("{$option_name}[static_pages.auto_purge_content]"); ?>" value="0">
                        <input class="wps-apple-switch" type="checkbox" name="<?php echo esc_attr("{$option_name}[static_pages.auto_purge_content]"); ?>" value="1" <?php checked($auto_purge_content); ?>>
                    </label>
                    <label class="wpopt-static-toggle">
                        <span>
                            <strong><?php esc_html_e('Cache admin requests', 'wp-optimizer'); ?></strong>
                            <small><?php esc_html_e('When enabled, static PHP cache can run on WordPress admin requests. Direct access remains outside wp-admin so WordPress admin bootstraps normally.', 'wp-optimizer'); ?></small>
                        </span>
                        <input type="hidden" name="<?php echo esc_attr("{$option_name}[static_pages.disable_admin_cache]"); ?>" value="1">
                        <input class="wps-apple-switch" type="checkbox" name="<?php echo esc_attr("{$option_name}[static_pages.disable_admin_cache]"); ?>" value="0" <?php checked($cache_admin_requests); ?>>
                    </label>
                    <label class="wpopt-static-toggle">
                        <span>
                            <strong><?php esc_html_e('Direct access', 'wp-optimizer'); ?></strong>
                            <small><?php esc_html_e('When enabled, server rules route eligible requests to the static cache script before WordPress loads.', 'wp-optimizer'); ?></small>
                            <?php if ($direct_access_enabled) : ?>
                                <small class="wpopt-static-direct-status <?php echo $direct_access_status['ready'] ? 'is-ready' : 'is-warning'; ?>">
                                    <?php echo esc_html($direct_access_status['message']); ?>
                                </small>
                            <?php endif; ?>
                        </span>
                        <input type="hidden" name="<?php echo esc_attr("{$option_name}[static_pages.direct_access_enabled]"); ?>" value="0">
                        <input class="wps-apple-switch" type="checkbox" name="<?php echo esc_attr("{$option_name}[static_pages.direct_access_enabled]"); ?>" value="1" <?php checked($direct_access_enabled); ?>>
                    </label>
                    <label class="wpopt-static-toggle">
                        <span>
                            <strong><?php esc_html_e('User-agent exclusions', 'wp-optimizer'); ?></strong>
                            <small><?php esc_html_e('When enabled, matching user agents skip static cache. Add one plain text or PHP regex pattern per row.', 'wp-optimizer'); ?></small>
                        </span>
                        <input type="hidden" name="<?php echo esc_attr("{$option_name}[static_pages.user_agent_exclusions_enabled]"); ?>" value="0">
                        <input class="wps-apple-switch" type="checkbox" name="<?php echo esc_attr("{$option_name}[static_pages.user_agent_exclusions_enabled]"); ?>" value="1" <?php checked($user_agent_exclusions_enabled); ?> data-wpopt-user-agent-exclusions-toggle>
                    </label>
                    <div class="wpopt-static-toggle wpopt-static-toggle-list <?php echo $user_agent_exclusions_enabled ? '' : 'is-hidden'; ?>" data-wpopt-user-agent-patterns>
                        <span>
                            <strong id="wpopt-static-user-agent-label"><?php esc_html_e('User-agent patterns', 'wp-optimizer'); ?></strong>
                            <small id="wpopt-static-user-agent-help"><?php esc_html_e('Examples: Googlebot, curl, /bot|crawler/i', 'wp-optimizer'); ?></small>
                        </span>
                        <?php echo Graphic::render_text_list("{$option_name}[static_pages.user_agent_exclusions]", "wpopt-static-user-agent", $user_agent_exclusions, [
                            'aria-labelledby' => "wpopt-static-user-agent-label",
                            'aria-describedby' => "wpopt-static-user-agent-help",
                        ]); ?>
                    </div>
                    <label class="wpopt-static-toggle">
                        <span>
                            <strong><?php esc_html_e('No caching cookies', 'wp-optimizer'); ?></strong>
                            <small><?php esc_html_e('When enabled, matching request cookies skip static cache. Leave the list empty to match any cookie.', 'wp-optimizer'); ?></small>
                            <?php if ($no_cache_cookies_enabled) : ?>
                                <small class="wpopt-static-direct-status is-warning"><?php esc_html_e('Admin/logged-in browser visits usually carry cookies and will not populate static cache.', 'wp-optimizer'); ?></small>
                            <?php endif; ?>
                        </span>
                        <input type="hidden" name="<?php echo esc_attr("{$option_name}[static_pages.no_cache_cookies_enabled]"); ?>" value="0">
                        <input class="wps-apple-switch" type="checkbox" name="<?php echo esc_attr("{$option_name}[static_pages.no_cache_cookies_enabled]"); ?>" value="1" <?php checked($no_cache_cookies_enabled); ?> data-wpopt-no-cache-cookies-toggle>
                    </label>
                    <div class="wpopt-static-toggle wpopt-static-toggle-list <?php echo $no_cache_cookies_enabled ? '' : 'is-hidden'; ?>" data-wpopt-no-cache-cookies-patterns>
                        <span>
                            <strong id="wpopt-static-cookies-label"><?php esc_html_e('No caching cookie list', 'wp-optimizer'); ?></strong>
                            <small id="wpopt-static-cookies-help"><?php esc_html_e('Add one cookie name or name fragment per row. Examples: wordpress_logged_in_, woocommerce_items_in_cart.', 'wp-optimizer'); ?></small>
                        </span>
                        <?php echo Graphic::render_text_list("{$option_name}[static_pages.no_cache_cookies]", "wpopt-static-cookies", $no_cache_cookies, [
                            'aria-labelledby' => "wpopt-static-cookies-label",
                            'aria-describedby' => "wpopt-static-cookies-help",
                        ]); ?>
                    </div>
                    <label class="wpopt-static-toggle" for="wpopt-static-status-policy">
                        <span>
                            <strong><?php esc_html_e('HTTP status cache policy', 'wp-optimizer'); ?></strong>
                            <small><?php esc_html_e('Choose which response status families can be stored in static cache.', 'wp-optimizer'); ?></small>
                        </span>
                        <dropdown class="wps-dropdown wpopt-cache-multiselect" data-wpopt-cache-multiselect data-input-name="<?php echo esc_attr("{$option_name}[static_pages.status_cache_policy]"); ?>" data-empty-label="<?php esc_attr_e('No statuses selected', 'wp-optimizer'); ?>">
                            <row class="wps-input__wrapper">
                                <input id="wpopt-static-status-policy" type="hidden" value="<?php echo esc_attr(implode(',', $status_cache_policy)); ?>" autocomplete="off">
                                <span hidden data-wpopt-cache-inputs>
                                    <?php if (empty($status_cache_policy)) : ?>
                                        <input type="hidden" name="<?php echo esc_attr("{$option_name}[static_pages.status_cache_policy]"); ?>" value="">
                                    <?php else : ?>
                                        <?php foreach ($status_cache_policy as $status_group) : ?>
                                            <input type="hidden" name="<?php echo esc_attr("{$option_name}[static_pages.status_cache_policy][]"); ?>" value="<?php echo esc_attr($status_group); ?>">
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </span>
                                <strong class="width100 wps-input" data-wpopt-cache-label><?php echo esc_html($status_cache_policy_label); ?></strong>
                                <div class="wps-dropdown__opener">
                                    <svg class="wps-icon wps-icon__arrow" viewBox="0 0 16 16" width="16" height="16">
                                        <path d="M11.293 8L4.646 1.354l.708-.708L12.707 8l-7.353 7.354-.708-.708z"></path>
                                    </svg>
                                </div>
                            </row>
                            <div class="wps-multiselect__wrapper">
                                <ul class="wps-multiselect">
                                    <?php foreach ($status_policy_options as $status_group => $label) : ?>
                                        <li data-value="<?php echo esc_attr($status_group); ?>" data-label="<?php echo esc_attr($label); ?>" class="wps-multiselect__element <?php echo in_array($status_group, $status_cache_policy, true) ? 'is-selected' : ''; ?>">
                                            <span><?php echo esc_html($label); ?></span>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            </div>
                        </dropdown>
                    </label>
                    <label class="wpopt-static-toggle" for="wpopt-static-user-scope">
                        <span>
                            <strong><?php esc_html_e('User cache scope', 'wp-optimizer'); ?></strong>
                            <small><?php esc_html_e('Choose which visitor sessions can use static page cache.', 'wp-optimizer'); ?></small>
                        </span>
                        <dropdown class="wps-dropdown">
                            <row class="wps-input__wrapper">
                                <input name="<?php echo esc_attr("{$option_name}[static_pages.user_scope]"); ?>" id="wpopt-static-user-scope" type="hidden" value="<?php echo esc_attr($user_scope); ?>" autocomplete="off">
                                <strong class="width100 wps-input" data-input="wpopt-static-user-scope"><?php echo esc_html($user_scope_options[$user_scope]); ?></strong>
                                <div class="wps-dropdown__opener">
                                    <svg class="wps-icon wps-icon__arrow" viewBox="0 0 16 16" width="16" height="16">
                                        <path d="M11.293 8L4.646 1.354l.708-.708L12.707 8l-7.353 7.354-.708-.708z"></path>
                                    </svg>
                                </div>
                            </row>
                            <div class="wps-multiselect__wrapper">
                                <ul class="wps-multiselect">
                                    <?php foreach ($user_scope_options as $scope => $label) : ?>
                                        <li data-value="<?php echo esc_attr($scope); ?>" class="wps-multiselect__element"><span><?php echo esc_html($label); ?></span></li>
                                    <?php endforeach; ?>
                                </ul>
                            </div>
                        </dropdown>
                    </label>
                </form>
            </block>

            <?php echo $this->render_static_rules_section(); ?>
        </section>
        <?php
    }

    /**
     * Render dynamic cache configuration page.
     *
     * @param string $layer Layer.
     * @return void
     */
    private function render_dynamic_cache_configuration_page(string $layer): void
    {
        $layer = $this->normalize_cache_layer($layer);

        if (!in_array($layer, self::DYNAMIC_CACHE_LAYERS, true)) {
            echo '<block><h2>' . esc_html__('Configuration not found.', 'wp-optimizer') . '</h2></block>';
            return;
        }

        $layer_active = (bool)$this->option("{$layer}.active", false);
        $layer_label = $this->cache_layer_label($layer);
        $lifespan = $this->normalize_static_lifespan($this->option("{$layer}.lifespan", self::DEFAULT_DYNAMIC_LIFESPAN), self::DEFAULT_DYNAMIC_LIFESPAN);
        $cache_include_rules_only = $this->cache_layer_supports_rules($layer)
            ? (bool)$this->option("{$layer}.cache_include_rules_only", false)
            : false;
        $cache_query_args = (bool)$this->option("{$layer}.cache_query_args", false);
        $auto_purge_content = (bool)$this->option("{$layer}.auto_purge_content", true);
        $cache_admin_requests = 'wp_db' !== $layer
            && !(bool)$this->option("{$layer}.disable_admin_cache", self::DEFAULT_LAYER_DISABLE_ADMIN_CACHE);
        $user_agent_exclusions_enabled = (bool)$this->option("{$layer}.user_agent_exclusions_enabled", false);
        $user_agent_exclusions = $this->normalize_cache_patterns($this->option("{$layer}.user_agent_exclusions", $this->default_static_user_agent_exclusions()));
        if (empty($user_agent_exclusions)) {
            $user_agent_exclusions = $this->default_static_user_agent_exclusions();
        }
        $no_cache_cookies_enabled = (bool)$this->option("{$layer}.no_cache_cookies_enabled", true);
        $no_cache_cookies = $this->normalize_cache_patterns($this->option("{$layer}.no_cache_cookies", array()));
        $user_agent_exclusions_help = $this->cache_layer_supports_rules($layer)
            ? __('When enabled, matching user agents skip this cache engine. Add one plain text or PHP regex pattern per row.', 'wp-optimizer')
            : __('When enabled, matching user-agent text fragments skip this cache engine. Add one text fragment per row.', 'wp-optimizer');
        $query_type_options = $layer === 'wp_query' ? $this->get_wp_query_cache_type_options() : array();
        $query_types = $layer === 'wp_query'
            ? QueryCacheTypes::normalize($this->option('wp_query.query_types', QueryCacheTypes::DEFAULT_TYPES))
            : array();
        $query_type_labels = array_values(array_intersect_key($query_type_options, array_flip($query_types)));
        $query_type_label = empty($query_type_labels)
            ? __('No query types selected', 'wp-optimizer')
            : implode(', ', array_slice($query_type_labels, 0, 4)) . (count($query_type_labels) > 4 ? ', ...' : '');
        $db_table_options = 'wp_db' === $layer ? $this->get_db_cache_table_options() : array();
        $db_tables = 'wp_db' === $layer
            ? $this->normalize_db_cache_tables($this->option('wp_db.tables', $this->default_db_cache_tables()))
            : array();
        $db_table_labels = array_values(array_intersect_key($db_table_options, array_flip($db_tables)));
        $db_table_label = empty($db_table_labels)
            ? __('No tables selected', 'wp-optimizer')
            : implode(', ', array_slice($db_table_labels, 0, 4)) . (count($db_table_labels) > 4 ? ', ...' : '');
        $ignore_query_args = !$cache_query_args;
        $option_name = wps($this->context)->settings->get_context();
        ?>
        <section class="wps-wrap wpopt-static-conf">
            <div class="wpopt-static-conf-back">
                <a class="button button-secondary" href="<?php echo esc_url(wps_module_setting_url('wpopt', $this->slug)); ?>">
                    <span class="dashicons dashicons-arrow-left-alt2" aria-hidden="true"></span>
                    <span class="wpopt-back-label"><?php esc_html_e('Back to Cache settings', 'wp-optimizer'); ?></span>
                </a>
            </div>

            <block class="wps-gridRow wpopt-static-rules wpopt-static-conf-section wpopt-static-toggle-section">
                <div class="wpopt-static-rules-head">
                    <h3><?php echo esc_html(sprintf(__('%s options', 'wp-optimizer'), $layer_label)); ?></h3>
                </div>
                <?php if (!$layer_active) : ?>
                    <div class="wpopt-static-config-warning">
                        <strong><?php echo esc_html(sprintf(__('%s is disabled.', 'wp-optimizer'), $layer_label)); ?></strong>
                        <span><?php esc_html_e('These options are saved, but no entries are stored until this cache engine is enabled from the main Cache settings.', 'wp-optimizer'); ?></span>
                    </div>
                <?php endif; ?>
                <form id="wps-options" action="options.php" method="post" autocapitalize="off" autocomplete="off" class="wpopt-static-toggle-form">
                    <?php settings_fields("{$this->context}-settings"); ?>
                    <input type="hidden" name="option_panel" value="settings-<?php echo esc_attr($this->slug); ?>">
                    <input type="hidden" name="<?php echo esc_attr("{$option_name}[change]"); ?>" value="<?php echo esc_attr($this->slug); ?>">
                    <div class="wpopt-static-toggle">
                        <span>
                            <strong><?php esc_html_e('Lifespan', 'wp-optimizer'); ?></strong>
                            <small><?php esc_html_e('How long each cache entry remains valid. Format: hours:minutes.', 'wp-optimizer'); ?></small>
                        </span>
                        <div class="wpopt-static-time-control">
                            <div class="wps-time-stepper wpopt-static-time-stepper">
                                <button class="wps-time-stepper-btn" type="button" data-wps-time-step="-1" aria-label="<?php esc_attr_e('Decrease time', 'wp-optimizer'); ?>">-</button>
                                <input class="wps-time-stepper-input" type="text" inputmode="numeric" pattern="[0-9]{2}:[0-9]{2}" maxlength="5" name="<?php echo esc_attr("{$option_name}[{$layer}.lifespan]"); ?>" value="<?php echo esc_attr($lifespan); ?>" step="900" placeholder="00:00" aria-label="<?php esc_attr_e('Lifespan hours and minutes', 'wp-optimizer'); ?>">
                                <button class="wps-time-stepper-btn" type="button" data-wps-time-step="1" aria-label="<?php esc_attr_e('Increase time', 'wp-optimizer'); ?>">+</button>
                            </div>
                        </div>
                    </div>
                    <?php if ('wp_query' === $layer) : ?>
                        <label class="wpopt-static-toggle" for="wpopt-query-cache-types">
                            <span>
                                <strong><?php esc_html_e('Cached query types', 'wp-optimizer'); ?></strong>
                                <small><?php esc_html_e('Choose which WP_Query types can be stored by this cache engine.', 'wp-optimizer'); ?></small>
                            </span>
                            <dropdown class="wps-dropdown wpopt-cache-multiselect" data-wpopt-cache-multiselect data-input-name="<?php echo esc_attr("{$option_name}[wp_query.query_types]"); ?>" data-empty-label="<?php esc_attr_e('No query types selected', 'wp-optimizer'); ?>">
                                <row class="wps-input__wrapper">
                                    <input id="wpopt-query-cache-types" type="hidden" value="<?php echo esc_attr(implode(',', $query_types)); ?>" autocomplete="off">
                                    <span hidden data-wpopt-cache-inputs>
                                        <?php if (empty($query_types)) : ?>
                                            <input type="hidden" name="<?php echo esc_attr("{$option_name}[wp_query.query_types]"); ?>" value="">
                                        <?php else : ?>
                                            <?php foreach ($query_types as $query_type) : ?>
                                                <input type="hidden" name="<?php echo esc_attr("{$option_name}[wp_query.query_types][]"); ?>" value="<?php echo esc_attr($query_type); ?>">
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                    </span>
                                    <strong class="width100 wps-input" data-wpopt-cache-label><?php echo esc_html($query_type_label); ?></strong>
                                    <div class="wps-dropdown__opener">
                                        <svg class="wps-icon wps-icon__arrow" viewBox="0 0 16 16" width="16" height="16">
                                            <path d="M11.293 8L4.646 1.354l.708-.708L12.707 8l-7.353 7.354-.708-.708z"></path>
                                        </svg>
                                    </div>
                                </row>
                                <div class="wps-multiselect__wrapper">
                                    <ul class="wps-multiselect">
                                        <?php foreach ($query_type_options as $query_type => $label) : ?>
                                            <li data-value="<?php echo esc_attr($query_type); ?>" data-label="<?php echo esc_attr($label); ?>" class="wps-multiselect__element <?php echo in_array($query_type, $query_types, true) ? 'is-selected' : ''; ?>">
                                                <span><?php echo esc_html($label); ?></span>
                                            </li>
                                        <?php endforeach; ?>
                                    </ul>
                                </div>
                            </dropdown>
                        </label>
                    <?php endif; ?>
                    <?php if ('wp_db' === $layer) : ?>
                        <label class="wpopt-static-toggle" for="wpopt-db-cache-tables">
                            <span>
                                <strong><?php esc_html_e('Cached database tables', 'wp-optimizer'); ?></strong>
                                <small><?php esc_html_e('Choose which database tables can be stored by this cache engine.', 'wp-optimizer'); ?></small>
                            </span>
                            <dropdown class="wps-dropdown wpopt-cache-multiselect" data-wpopt-cache-multiselect data-input-name="<?php echo esc_attr("{$option_name}[wp_db.tables]"); ?>" data-empty-label="<?php esc_attr_e('No tables selected', 'wp-optimizer'); ?>">
                                <row class="wps-input__wrapper">
                                    <input id="wpopt-db-cache-tables" type="hidden" value="<?php echo esc_attr(implode(',', $db_tables)); ?>" autocomplete="off">
                                    <span hidden data-wpopt-cache-inputs>
                                        <?php if (empty($db_tables)) : ?>
                                            <input type="hidden" name="<?php echo esc_attr("{$option_name}[wp_db.tables]"); ?>" value="">
                                        <?php else : ?>
                                            <?php foreach ($db_tables as $table) : ?>
                                                <input type="hidden" name="<?php echo esc_attr("{$option_name}[wp_db.tables][]"); ?>" value="<?php echo esc_attr($table); ?>">
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                    </span>
                                    <strong class="width100 wps-input" data-wpopt-cache-label><?php echo esc_html($db_table_label); ?></strong>
                                    <div class="wps-dropdown__opener">
                                        <svg class="wps-icon wps-icon__arrow" viewBox="0 0 16 16" width="16" height="16">
                                            <path d="M11.293 8L4.646 1.354l.708-.708L12.707 8l-7.353 7.354-.708-.708z"></path>
                                        </svg>
                                    </div>
                                </row>
                                <div class="wps-multiselect__wrapper">
                                    <ul class="wps-multiselect">
                                        <?php foreach ($db_table_options as $table => $label) : ?>
                                            <li data-value="<?php echo esc_attr($table); ?>" data-label="<?php echo esc_attr($label); ?>" class="wps-multiselect__element <?php echo in_array($table, $db_tables, true) ? 'is-selected' : ''; ?>">
                                                <span><?php echo esc_html($label); ?></span>
                                            </li>
                                        <?php endforeach; ?>
                                    </ul>
                                </div>
                            </dropdown>
                        </label>
                    <?php endif; ?>
                    <?php if ($this->cache_layer_supports_rules($layer)) : ?>
                        <label class="wpopt-static-toggle">
                            <span>
                                <strong><?php esc_html_e('Cache only include regex rules', 'wp-optimizer'); ?></strong>
                                <small><?php esc_html_e('When enabled, this engine stores entries only for requests matching active include rules. Exclude rules always skip caching.', 'wp-optimizer'); ?></small>
                            </span>
                            <input type="hidden" name="<?php echo esc_attr("{$option_name}[{$layer}.cache_include_rules_only]"); ?>" value="0">
                            <input class="wps-apple-switch" type="checkbox" name="<?php echo esc_attr("{$option_name}[{$layer}.cache_include_rules_only]"); ?>" value="1" <?php checked($cache_include_rules_only); ?>>
                        </label>
                    <?php endif; ?>
                    <label class="wpopt-static-toggle">
                        <span>
                            <strong><?php esc_html_e('Ignore query args', 'wp-optimizer'); ?></strong>
                            <small><?php esc_html_e('When enabled, request query parameters are not added to this engine cache key.', 'wp-optimizer'); ?></small>
                        </span>
                        <input type="hidden" name="<?php echo esc_attr("{$option_name}[{$layer}.cache_query_args]"); ?>" value="1">
                        <input class="wps-apple-switch" type="checkbox" name="<?php echo esc_attr("{$option_name}[{$layer}.cache_query_args]"); ?>" value="0" <?php checked($ignore_query_args); ?>>
                    </label>
                    <label class="wpopt-static-toggle">
                        <span>
                            <strong><?php esc_html_e('Auto purge on content changes', 'wp-optimizer'); ?></strong>
                            <small><?php esc_html_e('When content, terms, comments or users change, this cache layer is flushed automatically.', 'wp-optimizer'); ?></small>
                        </span>
                        <input type="hidden" name="<?php echo esc_attr("{$option_name}[{$layer}.auto_purge_content]"); ?>" value="0">
                        <input class="wps-apple-switch" type="checkbox" name="<?php echo esc_attr("{$option_name}[{$layer}.auto_purge_content]"); ?>" value="1" <?php checked($auto_purge_content); ?>>
                    </label>
                    <?php if ('wp_db' !== $layer) : ?>
                        <label class="wpopt-static-toggle">
                            <span>
                                <strong><?php esc_html_e('Cache admin requests', 'wp-optimizer'); ?></strong>
                                <small><?php esc_html_e('When enabled, this cache engine can run during WordPress admin requests.', 'wp-optimizer'); ?></small>
                            </span>
                            <input type="hidden" name="<?php echo esc_attr("{$option_name}[{$layer}.disable_admin_cache]"); ?>" value="1">
                            <input class="wps-apple-switch" type="checkbox" name="<?php echo esc_attr("{$option_name}[{$layer}.disable_admin_cache]"); ?>" value="0" <?php checked($cache_admin_requests); ?>>
                        </label>
                    <?php endif; ?>
                    <label class="wpopt-static-toggle">
                        <span>
                            <strong><?php esc_html_e('User-agent exclusions', 'wp-optimizer'); ?></strong>
                            <small><?php echo esc_html($user_agent_exclusions_help); ?></small>
                        </span>
                        <input type="hidden" name="<?php echo esc_attr("{$option_name}[{$layer}.user_agent_exclusions_enabled]"); ?>" value="0">
                        <input class="wps-apple-switch" type="checkbox" name="<?php echo esc_attr("{$option_name}[{$layer}.user_agent_exclusions_enabled]"); ?>" value="1" <?php checked($user_agent_exclusions_enabled); ?> data-wpopt-user-agent-exclusions-toggle>
                    </label>
                    <div class="wpopt-static-toggle wpopt-static-toggle-list <?php echo $user_agent_exclusions_enabled ? '' : 'is-hidden'; ?>" data-wpopt-user-agent-patterns>
                        <span>
                            <strong id="<?php echo esc_attr("wpopt-{$layer}-user-agent-label"); ?>"><?php esc_html_e('User-agent patterns', 'wp-optimizer'); ?></strong>
                            <small id="<?php echo esc_attr("wpopt-{$layer}-user-agent-help"); ?>"><?php esc_html_e('Examples: Googlebot, curl, /bot|crawler/i', 'wp-optimizer'); ?></small>
                        </span>
                        <?php echo Graphic::render_text_list("{$option_name}[{$layer}.user_agent_exclusions]", "wpopt-{$layer}-user-agent", $user_agent_exclusions, [
                            'aria-labelledby' => "wpopt-{$layer}-user-agent-label",
                            'aria-describedby' => "wpopt-{$layer}-user-agent-help",
                        ]); ?>
                    </div>
                    <label class="wpopt-static-toggle">
                        <span>
                            <strong><?php esc_html_e('No caching cookies', 'wp-optimizer'); ?></strong>
                            <small><?php esc_html_e('When enabled, matching request cookies skip this cache engine. Leave the list empty to match any cookie.', 'wp-optimizer'); ?></small>
                        </span>
                        <input type="hidden" name="<?php echo esc_attr("{$option_name}[{$layer}.no_cache_cookies_enabled]"); ?>" value="0">
                        <input class="wps-apple-switch" type="checkbox" name="<?php echo esc_attr("{$option_name}[{$layer}.no_cache_cookies_enabled]"); ?>" value="1" <?php checked($no_cache_cookies_enabled); ?> data-wpopt-no-cache-cookies-toggle>
                    </label>
                    <div class="wpopt-static-toggle wpopt-static-toggle-list <?php echo $no_cache_cookies_enabled ? '' : 'is-hidden'; ?>" data-wpopt-no-cache-cookies-patterns>
                        <span>
                            <strong id="<?php echo esc_attr("wpopt-{$layer}-cookies-label"); ?>"><?php esc_html_e('No caching cookie list', 'wp-optimizer'); ?></strong>
                            <small id="<?php echo esc_attr("wpopt-{$layer}-cookies-help"); ?>"><?php esc_html_e('Add one cookie name or name fragment per row. Examples: wordpress_logged_in_, woocommerce_items_in_cart.', 'wp-optimizer'); ?></small>
                        </span>
                        <?php echo Graphic::render_text_list("{$option_name}[{$layer}.no_cache_cookies]", "wpopt-{$layer}-cookies", $no_cache_cookies, [
                            'aria-labelledby' => "wpopt-{$layer}-cookies-label",
                            'aria-describedby' => "wpopt-{$layer}-cookies-help",
                        ]); ?>
                    </div>
                </form>
            </block>

            <?php echo $this->cache_layer_supports_rules($layer) ? $this->render_cache_rules_section($layer) : ''; ?>
        </section>
        <?php
    }

    /**
     * Render static rules section.
     *
     * @return string
     */
    private function render_static_rules_section(): string
    {
        return $this->render_cache_rules_section('static_pages');
    }

    /**
     * Render cache rules section.
     *
     * @param string $layer Layer.
     * @return string
     */
    private function render_cache_rules_section(string $layer): string
    {
        $layer = $this->normalize_cache_layer($layer);

        if ('' === $layer) {
            $layer = 'static_pages';
        }

        if (!$this->cache_layer_supports_rules($layer)) {
            return '';
        }

        $rules_report = StaticCacheRules::get_rules_report(
            $this->get_cache_layer_rules($layer),
            $this->cache_layer_storage_group($layer),
            $this->cache_layer_rules_namespace($layer)
        );
        $layer_label = $this->cache_layer_label($layer);
        $add_action = 'static_pages' === $layer ? 'add_static_rule' : 'add_cache_rule:' . $layer;

        ob_start();
        ?>
        <block class="wps-gridRow wpopt-static-rules wpopt-static-conf-section" data-wpopt-static-rules-section>
            <div class="wpopt-static-rules-head">
                <div>
                    <h3><?php echo esc_html(sprintf(__('%s regex rules', 'wp-optimizer'), $layer_label)); ?></h3>
                    <p class="wpopt-muted"><?php esc_html_e('Create targeted rules for this cache engine and monitor their disk usage and cache activity.', 'wp-optimizer'); ?></p>
                </div>
                <span class="wpopt-static-rules-mode"><?php esc_html_e('Regex mode', 'wp-optimizer'); ?></span>
            </div>

            <form id="wpopt-static-conf-action-form" class="wpopt-static-rule-form" method="POST" autocapitalize="off" autocomplete="off" data-wpopt-static-rule-form>
                <?php RequestActions::nonce_field($this->action_hook); ?>
                <div class="wpopt-static-rule-fields">
                    <label class="wpopt-static-rule-field" for="wpopt-static-rule-name">
                        <span><?php esc_html_e('Rule name', 'wp-optimizer'); ?></span>
                        <input id="wpopt-static-rule-name" class="regular-text" type="text" name="static_rule_name" value="" placeholder="<?php esc_attr_e('Listings pages', 'wp-optimizer'); ?>">
                    </label>
                    <label class="wpopt-static-rule-field" for="wpopt-static-rule-pattern">
                        <span><?php esc_html_e('Regex rule', 'wp-optimizer'); ?></span>
                        <input id="wpopt-static-rule-pattern" class="regular-text" type="text" name="static_rule_pattern" value="" placeholder="<?php esc_attr_e('^vendita-', 'wp-optimizer'); ?>">
                    </label>
                    <fieldset class="wpopt-static-mode-field">
                        <legend><?php esc_html_e('Mode', 'wp-optimizer'); ?></legend>
                        <span class="wpopt-static-mode-toggle">
                            <label>
                                <input type="radio" name="static_rule_mode" value="include" checked>
                                <span><?php esc_html_e('Include', 'wp-optimizer'); ?></span>
                            </label>
                            <label>
                                <input type="radio" name="static_rule_mode" value="exclude">
                                <span><?php esc_html_e('Exclude', 'wp-optimizer'); ?></span>
                            </label>
                        </span>
                    </fieldset>
                </div>
                <div class="wpopt-static-rule-actions">
                    <p class="description"><?php esc_html_e('Matched against request paths such as "categoria/prodotto". Full PHP regex delimiters are supported.', 'wp-optimizer'); ?></p>
                    <button class="wps wps-button wpopt-btn is-info" type="submit" name="<?php echo esc_attr($this->action_hook); ?>" value="<?php echo esc_attr($add_action); ?>" data-wpopt-static-action="<?php echo esc_attr($add_action); ?>"><?php esc_html_e('Add', 'wp-optimizer'); ?></button>
                </div>
            </form>

            <?php if (!empty($rules_report)) : ?>
                <div class="wpopt-static-rules-table-wrap">
                    <?php echo $this->render_cache_rules_table($rules_report, $layer); ?>
                </div>
            <?php else : ?>
                <div class="wpopt-static-empty">
                    <strong><?php _e('No regex rules configured', 'wp-optimizer'); ?></strong>
                    <span><?php _e('Add a rule above to start tracking disk usage, hits and misses for this cache engine.', 'wp-optimizer'); ?></span>
                </div>
            <?php endif; ?>
        </block>
        <?php
        return ob_get_clean();
    }

    /**
     * Render cache rules table.
     *
     * @param array  $rules_report Rules report.
     * @param string $layer Layer.
     * @return string
     */
    private function render_cache_rules_table(array $rules_report, string $layer): string
    {
        $rows = array();

        foreach ($rules_report as $row) {
            $rule = $row['rule'];
            $stats = $row['stats'];
            $last_activity = max(absint($stats['last_hit']), absint($stats['last_miss']), absint($stats['last_write']));

            $rule_name = '<strong>' . esc_html($rule['name']) . '</strong>';

            if (empty($rule['active'])) {
                $rule_name .= '<br><span class="description">' . esc_html__('Inactive', 'wp-optimizer') . '</span>';
            }

            if ('static_pages' === $layer) {
                $clear_action = 'clear_static_rule:' . $rule['id'];
                $reset_action = 'reset_static_rule_stats:' . $rule['id'];
                $toggle_action = 'toggle_static_rule_mode:' . $rule['id'];
                $delete_action = 'remove_static_rule:' . $rule['id'];
            }
            else {
                $clear_action = 'clear_cache_rule:' . $layer . ':' . $rule['id'];
                $reset_action = 'reset_cache_rule_stats:' . $layer . ':' . $rule['id'];
                $toggle_action = 'toggle_cache_rule_mode:' . $layer . ':' . $rule['id'];
                $delete_action = 'remove_cache_rule:' . $layer . ':' . $rule['id'];
            }

            $actions = '<a class="button button-secondary" href="' . esc_url(RequestActions::get_url($this->action_hook, $clear_action)) . '" data-wpopt-static-action="' . esc_attr($clear_action) . '">' . esc_html__('Clear cache', 'wp-optimizer') . '</a>';
            $actions .= '<a class="button button-secondary" href="' . esc_url(RequestActions::get_url($this->action_hook, $reset_action)) . '" data-wpopt-static-action="' . esc_attr($reset_action) . '">' . esc_html__('Reset stats', 'wp-optimizer') . '</a>';
            $actions .= '<a class="button button-secondary" href="' . esc_url(RequestActions::get_url($this->action_hook, $toggle_action)) . '" data-wpopt-static-action="' . esc_attr($toggle_action) . '">' . esc_html('exclude' === $rule['mode'] ? __('Set include', 'wp-optimizer') : __('Set exclude', 'wp-optimizer')) . '</a>';
            $actions .= '<a class="button button-link-delete" href="' . esc_url(RequestActions::get_url($this->action_hook, $delete_action)) . '" data-wpopt-static-action="' . esc_attr($delete_action) . '" data-confirm="' . esc_attr__('Delete this rule and its stats?', 'wp-optimizer') . '">' . esc_html__('Delete rule', 'wp-optimizer') . '</a>';

            $rows[] = array(
                'rule' => $rule_name,
                'regex' => '<code>' . esc_html($rule['pattern']) . '</code>',
                'mode' => '<span class="wpopt-static-mode-pill is-' . esc_attr($rule['mode']) . '">' . esc_html('exclude' === $rule['mode'] ? __('Exclude', 'wp-optimizer') : __('Include', 'wp-optimizer')) . '</span>',
                'disk_space' => esc_html(size_format((int)$stats['bytes'])),
                'files' => esc_html(number_format_i18n((int)$stats['entries'])),
                'hits' => esc_html(number_format_i18n((int)$stats['hits'])),
                'misses' => esc_html(number_format_i18n((int)$stats['misses'])),
                'writes' => esc_html(number_format_i18n((int)$stats['writes'])),
                'hit_ratio' => '<span class="wpopt-static-ratio">' . esc_html($this->format_static_rule_hit_ratio((int)$stats['hits'], (int)$stats['misses'])) . '</span>',
                'last_activity' => $last_activity ? esc_html(wps_time(get_option('date_format') . ' ' . get_option('time_format'), 0, $last_activity, true)) : esc_html__('Never', 'wp-optimizer'),
                'actions' => array(
                    'content' => $actions,
                    'class' => 'wpopt-static-row-actions',
                ),
            );
        }

        return List_Table::generateHTML_table(array(
            'class' => 'striped wpopt-static-rules-table',
            'columns' => array(
                'rule' => __('Rule', 'wp-optimizer'),
                'regex' => __('Regex', 'wp-optimizer'),
                'mode' => __('Mode', 'wp-optimizer'),
                'disk_space' => __('Disk space', 'wp-optimizer'),
                'files' => __('Files', 'wp-optimizer'),
                'hits' => __('Hits', 'wp-optimizer'),
                'misses' => __('Misses', 'wp-optimizer'),
                'writes' => __('Writes', 'wp-optimizer'),
                'hit_ratio' => __('Hit ratio', 'wp-optimizer'),
                'last_activity' => __('Last activity', 'wp-optimizer'),
                'actions' => __('Actions', 'wp-optimizer'),
            ),
            'rows' => $rows,
            'empty' => __('No static cache rules configured', 'wp-optimizer'),
        ));
    }

    /**
     * Format static rule hit ratio.
     *
     * @param int $hits Hits.
     * @param int $misses Misses.
     * @return string
     */
    private function format_static_rule_hit_ratio(int $hits, int $misses): string
    {
        $total = $hits + $misses;

        if ($total <= 0) {
            return '0%';
        }

        return round(($hits / $total) * 100, 1) . '%';
    }
}
