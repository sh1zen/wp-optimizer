<?php
/**
 * Querycache.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

namespace WPOptimizer\modules\supporters;

use WPS\core\Cache;
use WPS\core\Storage;

require_once __DIR__ . '/querycache_types.class.php';

/**
 * Query cache class.
 */
class QueryCache extends Cache_Dispatcher
{
    // fix child invoking.
    /**
     * Instance.
     *
     * @var Cache_Dispatcher|null
     */
    protected static ?Cache_Dispatcher $_Instance;

    private const REVISION_GROUP = 'query-revisions';
    private const ID_BUCKET_COUNT = 256;
    /**
     * Data.
     *
     * @var array
     */
    private array $data = [];
    /**
     * Request policy.
     *
     * @var CacheRequestPolicy|null
     */
    private ?CacheRequestPolicy $request_policy = null;

    /** Revisions are durable immediately, including on requests that skipped cache lookup. */
    private static function revision_storage(): Storage
    {
        static $storage;
        return $storage ?? ($storage = new Storage('wpopt', true, false, true, true));
    }

    /**
     * Make older files unreachable. Their normal expiry handles physical deletion.
     *
     * @param array $scopes Scopes.
     *
     * @param int   $blog_id Blog id.
     * @throws \RuntimeException If the operation cannot be completed.
     */
    public static function invalidate_scopes(array $scopes, int $blog_id = 0): void
    {
        $storage = self::revision_storage();
        $revision = wp_generate_uuid4();
        foreach (array_unique($scopes) as $scope) {
            if (!$storage->set($revision, $scope, self::REVISION_GROUP, 0, true, $blog_id)) {
                throw new \RuntimeException('WP Optimizer cannot invalidate WP_Query cache scope: ' . $scope);
            }
        }
    }

    /**
     * Post id scope.
     *
     * @param int $post_id Post id.
     * @return string
     */
    private static function post_id_scope(int $post_id): string
    {
        return 'id-' . ($post_id % self::ID_BUCKET_COUNT);
    }

    /**
     * Post type scope.
     *
     * @param string $post_type Post type.
     * @return string
     */
    private static function post_type_scope(string $post_type): string
    {
        return 'type-' . sanitize_key($post_type);
    }

    /**
     * Invalidate post.
     *
     * @param \WP_Post $post Post.
     * @return void
     */
    public static function invalidate_post(\WP_Post $post): void
    {
        self::invalidate_scopes(array('wide', self::post_type_scope($post->post_type), self::post_id_scope((int)$post->ID)));
    }

    /**
     * Invalidate post type.
     *
     * @param string $post_type Post type.
     * @return void
     */
    public static function invalidate_post_type(string $post_type): void
    {
        self::invalidate_scopes(array(self::post_type_scope($post_type)));
    }

    /**
     * Resolve scope from the query, including posts that could enter a future result.
     *
     * @param \WP_Query $query Query.
     */
    private function query_scopes(\WP_Query $query): array
    {
        foreach (array(
            'posts_search', 'posts_search_orderby', 'posts_where', 'posts_join', 'posts_where_paged',
            'posts_groupby', 'posts_join_paged', 'posts_orderby', 'posts_distinct', 'post_limits',
            'posts_fields', 'posts_clauses', 'posts_where_request', 'posts_groupby_request',
            'posts_join_request', 'posts_orderby_request', 'posts_distinct_request', 'posts_fields_request',
            'post_limits_request', 'posts_clauses_request', 'posts_request', 'get_meta_sql', 'get_tax_sql',
        ) as $hook) {
            if (has_filter($hook)) {
                return array('wide', 'terms', 'users', 'comments');
            }
        }

        $types = (array)$query->get('post_type');
        if ($query->is_comment_feed()) {
            return array('wide', 'terms', 'comments');
        }
        if ($query->is_attachment() || $query->is_posts_page || in_array('attachment', $types, true)
            || in_array('any', $types, true) || ($query->is_tax() && !$query->get('post_type'))) {
            return array('wide', 'terms');
        }

        // Snapshots are captured before WordPress injects sticky posts.
        $id = $query->get('p') ?: $query->get('page_id');
        $ids = $id ? array($id) : (array)$query->get('post__in', array());
        if ($ids && count($ids) <= 8) {
            $scopes = array_map(static function ($id): string { return self::post_id_scope(absint($id)); }, $ids);
        }
        else {
            $types = array_filter($types) ?: array($query->is_page() ? 'page' : 'post');
            $scopes = array_map(array(self::class, 'post_type_scope'), $types);
        }
        $scopes = array_values(array_unique($scopes));
        sort($scopes);
        if (!empty($query->tax_query->queries)) {
            $scopes[] = 'terms';
        }
        return $scopes;
    }
    /**
     * Extract post ids.
     *
     * @param mixed $posts Posts.
     * @return array|null
     */
    private function extract_post_ids($posts): ?array
    {
        if (!is_array($posts)) {
            return null;
        }

        $post_ids = [];

        foreach ($posts as $post) {
            if (is_numeric($post)) {
                $post_id = absint($post);
            }
            elseif (is_array($post)) {
                $post_id = absint($post['ID'] ?? 0);
            }
            elseif (is_object($post)) {
                $post_id = absint($post->ID ?? 0);
            }
            else {
                return null;
            }

            if (!$post_id) {
                return null;
            }

            $post_ids[] = $post_id;
        }

        return $post_ids;
    }

    /**
     * Restore cached posts.
     *
     * @param mixed $cached_posts Cached posts.
     * @return array|null
     */
    private function restore_cached_posts($cached_posts): ?array
    {
        $post_ids = $this->extract_post_ids($cached_posts);

        if (is_null($post_ids)) {
            return null;
        }

        // WordPress handles the term and metadata flags after posts_pre_query.
        _prime_post_caches($post_ids, false, false);

        $posts = array_map('get_post', $post_ids);

        foreach ($posts as $post) {
            if (!$post instanceof \WP_Post) {
                return null;
            }
        }

        return $posts;
    }

    /**
     * Isolate cached post objects from mutation by later result filters.
     *
     * @param mixed $posts Posts.
     */
    private function copy_post_snapshot($posts): ?array
    {
        if (!is_array($posts)) {
            return null;
        }

        $snapshot = array();
        foreach ($posts as $post) {
            if (!$post instanceof \WP_Post || $post->ID <= 0) {
                return null;
            }
            $snapshot[] = clone $post;
        }
        return $snapshot;
    }

    /**
     * Cache delete.
     *
     * @param string $key Key.
     * @return void
     */
    private function cache_delete(string $key): void
    {
        if ('' === $key) {
            return;
        }

        wps('wpopt')->storage->delete(static::get_cache_group(), $key);
    }

    /**
     * Request is cacheable.
     *
     * @return bool
     */
    private function request_is_cacheable(): bool
    {
        if ($this->runtime_cache_is_suspended()) {
            return false;
        }

        if ($this->request_policy()->automatic_bypass_reason() !== '' || $this->request_policy()->has_no_cache_cookie() || $this->request_policy()->user_agent_is_excluded()) {
            return false;
        }

        return true;
    }

    /**
     * Runtime cache is suspended.
     *
     * @return bool
     */
    private function runtime_cache_is_suspended(): bool
    {
        return function_exists('wpopt_cache_runtime_is_suspended') && wpopt_cache_runtime_is_suspended('wp_query');
    }

    /**
     * Request policy.
     *
     * @return CacheRequestPolicy
     */
    private function request_policy(): CacheRequestPolicy
    {
        if (!$this->request_policy) {
            $this->request_policy = new CacheRequestPolicy(array_merge($this->options, array(
                'plain_text_patterns_only' => true,
            )));
        }

        return $this->request_policy;
    }

    /**
     * Query type is cacheable.
     *
     * @param \WP_Query $wp_query Wp query.
     * @return bool
     */
    private function query_type_is_cacheable(\WP_Query $wp_query): bool
    {
        $allowed_types = QueryCacheTypes::normalize($this->options['query_types'] ?? QueryCacheTypes::DEFAULT_TYPES, true);

        if (empty($allowed_types)) {
            return false;
        }

        return !empty(array_intersect($allowed_types, $this->get_query_types($wp_query)));
    }

    /**
     * Get query types.
     *
     * @param \WP_Query $wp_query Wp query.
     * @return array
     */
    private function get_query_types(\WP_Query $wp_query): array
    {
        $types = array();
        $query_vars = is_array($wp_query->query_vars) ? $wp_query->query_vars : array();
        $post_types = $this->get_query_post_types($query_vars);

        foreach ($post_types as $post_type) {
            if ('post' === $post_type) {
                $types[] = 'post';
            }
            elseif ('page' === $post_type) {
                $types[] = 'page';
            }
            elseif ('attachment' === $post_type) {
                $types[] = 'attachment';
            }
            else {
                $types[] = 'custom_post_type';
            }
        }

        if ($this->query_has_taxonomy_constraints($query_vars)) {
            $types[] = 'taxonomy_query';
        }

        if ($this->query_has_meta_constraints($query_vars)) {
            $types[] = 'meta_query';
        }

        if ($this->query_has_search_constraints($wp_query, $query_vars)) {
            $types[] = 'search_query';
        }

        if ($this->query_has_author_constraints($wp_query, $query_vars)) {
            $types[] = 'author_query';
        }

        if ($this->query_has_date_constraints($wp_query, $query_vars)) {
            $types[] = 'date_query';
        }

        if ($this->query_has_id_constraints($query_vars)) {
            $types[] = 'id_query';
        }

        if ($wp_query->is_feed()) {
            $types[] = 'feed_query';
        }

        if (empty($types)) {
            $types[] = 'post';
        }

        return array_values(array_unique($types));
    }

    /**
     * Get query post types.
     *
     * @param array $query_vars Query vars.
     * @return array
     */
    private function get_query_post_types(array $query_vars): array
    {
        $post_type = $query_vars['post_type'] ?? '';

        if ('' === $post_type || null === $post_type) {
            if (!empty($query_vars['page_id']) || !empty($query_vars['pagename'])) {
                return array('page');
            }

            if (!empty($query_vars['attachment']) || !empty($query_vars['attachment_id'])) {
                return array('attachment');
            }

            return array('post');
        }

        if ('any' === $post_type) {
            return array('post', 'page', 'attachment', 'custom_post_type');
        }

        return array_values(array_filter(array_map('sanitize_key', (array)$post_type)));
    }

    /**
     * Query has taxonomy constraints.
     *
     * @param array $query_vars Query vars.
     * @return bool
     */
    private function query_has_taxonomy_constraints(array $query_vars): bool
    {
        foreach (array('cat', 'category_name', 'category__and', 'category__in', 'category__not_in', 'tag', 'tag_id', 'tag__and', 'tag__in', 'tag__not_in', 'tag_slug__and', 'tag_slug__in', 'tax_query') as $key) {
            if (!empty($query_vars[$key])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Query has meta constraints.
     *
     * @param array $query_vars Query vars.
     * @return bool
     */
    private function query_has_meta_constraints(array $query_vars): bool
    {
        return !empty($query_vars['meta_query']) || !empty($query_vars['meta_key']);
    }

    /**
     * Query has search constraints.
     *
     * @param \WP_Query $wp_query Wp query.
     * @param array     $query_vars Query vars.
     * @return bool
     */
    private function query_has_search_constraints(\WP_Query $wp_query, array $query_vars): bool
    {
        return $wp_query->is_search() || (isset($query_vars['s']) && '' !== trim((string)$query_vars['s']));
    }

    /**
     * Query has author constraints.
     *
     * @param \WP_Query $wp_query Wp query.
     * @param array     $query_vars Query vars.
     * @return bool
     */
    private function query_has_author_constraints(\WP_Query $wp_query, array $query_vars): bool
    {
        foreach (array('author', 'author_name', 'author__in', 'author__not_in') as $key) {
            if (!empty($query_vars[$key])) {
                return true;
            }
        }

        return $wp_query->is_author();
    }

    /**
     * Query has date constraints.
     *
     * @param \WP_Query $wp_query Wp query.
     * @param array     $query_vars Query vars.
     * @return bool
     */
    private function query_has_date_constraints(\WP_Query $wp_query, array $query_vars): bool
    {
        foreach (array('year', 'monthnum', 'w', 'day', 'hour', 'minute', 'second', 'm', 'date_query') as $key) {
            if (!empty($query_vars[$key])) {
                return true;
            }
        }

        return $wp_query->is_date();
    }

    /**
     * Query has id constraints.
     *
     * @param array $query_vars Query vars.
     * @return bool
     */
    private function query_has_id_constraints(array $query_vars): bool
    {
        foreach (array('p', 'page_id', 'attachment_id', 'name', 'pagename', 'post__in', 'post__not_in', 'post_name__in') as $key) {
            if (!empty($query_vars[$key])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Key the filtered request before WordPress can split it into an ID-only query.
     *
     * @param \WP_Query $wp_query Wp query.
     */
    private function get_query_cache_key(\WP_Query $wp_query): string
    {
        global $wpdb;

        $auto_purge = $this->options['auto_purge_content'] ?? true;
        $scopes = array('all');
        if ($auto_purge) {
            $scopes = array_merge($scopes, $this->query_scopes($wp_query));
        }

        $storage = self::revision_storage();
        $revisions = array();
        foreach ($scopes as $scope) {
            $revisions[$scope] = $storage->get($scope, self::REVISION_GROUP);
        }

        return $this->request_scoped_cache_key(Cache::generate_key(
            'wp_query:v2',
            (bool)$auto_purge,
            (string)$wp_query->query_vars_hash,
            $wpdb->remove_placeholder_escape($wp_query->request),
            $revisions
        ));
    }

    /**
     * Action posts pre query.
     *
     * @param mixed     $posts Posts.
     * @param \WP_Query $wp_query Wp query.
     * @return mixed
     */
    public function action_posts_pre_query($posts, \WP_Query $wp_query)
    {
        $query_id = spl_object_id($wp_query);
        unset($this->data[$query_id]);

        if ($this->runtime_cache_is_suspended()) {
            return $posts;
        }

        if (!$this->is_cacheable || null !== $posts || empty($wp_query->request)) {
            return $posts;
        }

        if (!$wp_query->query_vars['cache_results'] or $wp_query->query_vars['suppress_filters']) {
            return $posts;
        }

        // These paths can change the result shape or rewrite SQL after posts_pre_query.
        if (in_array($wp_query->get('fields'), array('ids', 'id=>parent'), true)
            || has_filter('posts_request_ids') || has_filter('split_the_query')) {
            return $posts;
        }

        if (!$this->query_type_is_cacheable($wp_query)) {
            return $posts;
        }

        $cache_key = $this->get_query_cache_key($wp_query);
        $cached_data = $this->cache_get($cache_key);

        if (is_array($cached_data) and array_key_exists('posts', $cached_data)) {

            $posts = !empty($cached_data['snapshot'])
                ? $this->copy_post_snapshot($cached_data['posts'])
                : $this->restore_cached_posts($cached_data['posts']);

            if (!empty($posts)) {
                if (function_exists('wpopt_record_cache_metric')) {
                    wpopt_record_cache_metric('query', 'hit');
                }

                $wp_query->found_posts = absint($cached_data['found_posts'] ?? 0);
                $wp_query->max_num_pages = absint($cached_data['max_num_pages'] ?? 0);
            }
            else {
                $posts = null;
                $this->cache_delete($cache_key);
            }
        }

        if (is_null($posts)) {
            if (function_exists('wpopt_record_cache_metric')) {
                wpopt_record_cache_metric('query', 'miss');
            }
            $this->data[$query_id] = array('key' => $cache_key);
        }

        return $posts;
    }

    /**
     * Action posts results.
     *
     * @param mixed     $posts Posts.
     * @param \WP_Query $wp_query Wp query.
     * @return mixed
     */
    public function action_posts_results($posts, \WP_Query $wp_query)
    {
        if ($this->runtime_cache_is_suspended()) {
            return $posts;
        }

        if (!$this->is_cacheable) {
            return $posts;
        }

        $query_id = spl_object_id($wp_query);
        if (isset($this->data[$query_id])) {
            $snapshot = (bool)($this->options['auto_purge_content'] ?? true);
            $cache_posts = $snapshot ? $this->copy_post_snapshot($posts) : $this->extract_post_ids($posts);
            if (!empty($cache_posts)) {
                $this->data[$query_id]['posts'] = $cache_posts;
                $this->data[$query_id]['snapshot'] = $snapshot;
            }
            else {
                unset($this->data[$query_id]);
            }
        }

        return $posts;
    }

    /**
     * Publish under the revisions captured before SQL was executed.
     *
     * @param mixed     $posts Posts.
     *
     * @param \WP_Query $wp_query Wp query.
     */
    public function commit($posts, \WP_Query $wp_query)
    {
        if ($this->runtime_cache_is_suspended()) {
            return $posts;
        }

        if (!$this->is_cacheable) {
            return $posts;
        }

        $query_id = spl_object_id($wp_query);
        $data = $this->data[$query_id] ?? array();
        unset($this->data[$query_id]);

        if (!empty($data['posts']) && !empty($posts)) {
            $this->cache_set($data['key'], array(
                'posts'         => $data['posts'],
                'snapshot'      => $data['snapshot'],
                'found_posts'   => absint($wp_query->found_posts),
                'max_num_pages' => absint($wp_query->max_num_pages),
            ));
        }

        return $posts;
    }

    /**
     * Launcher.
     *
     * @return void
     */
    protected function launcher()
    {
        if (!$this->request_is_cacheable()) {
            $this->is_cacheable = false;
            return;
        }

        // Respect results supplied by earlier posts_pre_query filters.
        add_filter('posts_pre_query', array($this, 'action_posts_pre_query'), PHP_INT_MAX, 2);

        // Capture posts before WordPress applies its final result filters.
        add_filter('posts_results', array($this, 'action_posts_results'), PHP_INT_MIN, 2);

        // Publish when the final result is nonempty.
        add_filter('the_posts', array($this, 'commit'), 10, 2);
    }
}
