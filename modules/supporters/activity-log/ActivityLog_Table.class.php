<?php
/**
 * Activity log table.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2024.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

namespace WPOptimizer\modules\supporters;

if (!class_exists('WP_List_Table')) {
    require_once(ABSPATH . 'wp-admin/includes/class-wp-list-table.php');
}

use WPS\core\RequestActions;
use WPS\core\Query;
use WPS\core\Settings;
use WPS\core\UtilEnv;

/**
 * Core class used to display activity logs.
 *
 * @see \WP_List_Table
 */
class ActivityLog extends \WPS\core\List_Table
{
    /**
     * Settings.
     *
     * @var mixed
     */
    private $settings;

    /**
     * Action hook.
     *
     * @var string
     */
    private string $action_hook;

    /**
     * Set up the instance.
     *
     * @param array $args Args.
     */
    public function __construct($args = array())
    {
        $this->modes = array(
            'list' => __('List view', 'wp-optimizer'),
        );

        $this->settings = $args['settings'];
        $this->action_hook = $args['action_hook'] ?? '';

        parent::__construct(
            array(
                'singular' => __('activity', 'wp-optimizer'),
                'plural'   => __('activities', 'wp-optimizer'),
                'ajax'     => false,
                'screen'   => get_current_screen(),
            )
        );

        add_screen_option(
            'per_page',
            array(
                'default' => 50,
                'label'   => __('Activities', 'wp-optimizer'),
                'option'  => 'edit_wpopt_logs_per_page',
            )
        );

        add_filter('set-screen-option', array($this, 'set_screen_option'), 10, 3);
    }

    /**
     * Set screen option.
     *
     * @param mixed $status Status.
     * @param mixed $option Option.
     * @param mixed $value Value.
     * @return mixed
     */
    public function set_screen_option($status, $option, $value)
    {
        if ('edit_wpopt_logs_per_page' === $option)
            return $value;

        return $status;
    }

    /**
     * Search box.
     *
     * @param mixed $text Text.
     * @param mixed $input_id Input id.
     * @return void
     */
    public function search_box($text, $input_id)
    {
        $search_data = $this->get_search_term($_REQUEST);

        $input_id = $input_id . '-search-input';
        ?>
        <p class="search-box">
            <label class="screen-reader-text" for="<?php echo esc_attr($input_id); ?>"><?php echo esc_html($text); ?>:</label>
            <input type="search" id="<?php echo esc_attr($input_id); ?>" name="s" value="<?php echo esc_attr($search_data); ?>" placeholder="<?php esc_attr_e('Search logs...', 'wp-optimizer'); ?>"/>
            <?php submit_button($text, 'button', false, false, array('id' => 'search-submit')); ?>
        </p>
        <?php
    }

    /**
     * Extra tablenav.
     *
     * @param mixed $which Which.
     * @return void
     */
    public function extra_tablenav($which)
    {
        if ('top' !== $which) {
            if ('bottom' === $which) {
                $this->extra_tablenav_footer();
            }
            return;
        }

        echo '<div class="alignleft actions">';


        if (!isset($_REQUEST['filter_date'])) {
            $_REQUEST['filter_date'] = '';
        }

        $date_options = array(
            ''          => __('All Time', 'wp-optimizer'),
            'today'     => __('Today', 'wp-optimizer'),
            'yesterday' => __('Yesterday', 'wp-optimizer'),
            'week'      => __('This Week', 'wp-optimizer'),
            'month'     => __('This Month', 'wp-optimizer'),
        );

        echo '<select name="filter_date" id="hs-filter-date">';
        foreach ($date_options as $key => $value) {
            printf('<option value="%s" %s>%s</option>', esc_attr($key), selected($_REQUEST['filter_date'], $key, false), esc_html($value));
        }
        echo '</select>';

        $actions = Query::getInstance()->tables(WPOPT_TABLE_ACTIVITY_LOG)->orderby('action', 'ASC', WPOPT_TABLE_ACTIVITY_LOG)->select('DISTINCT action')->query(false, true);

        if ($actions) {

            if (!isset($_REQUEST['filter_action'])) {
                $_REQUEST['filter_action'] = '';
            }

            echo '<select name="filter_action" id="hs-filter-filter_action">';
            printf('<option value="">%s</option>', esc_html__('All Actions', 'wp-optimizer'));
            foreach ($actions as $action) {
                printf('<option value="%s"%s>%s</option>', esc_attr((string)$action), selected($_REQUEST['filter_action'], $action, false), esc_html($this->get_action_label($action)));
            }
            echo '</select>';
        }

        submit_button(__('Filter', 'wp-optimizer'), 'button', 'aal-filter', false, array('id' => 'activity-query-submit'));

        $filters = array(
            'filter_date',
            'filter_user',
            'filter_action',
        );

        foreach ($filters as $filter) {
            if (!empty($_REQUEST[$filter])) {
                echo '<a href="' . esc_url($this->get_filtered_link()) . '"><span class="dashicons dashicons-dismiss"></span>' . esc_html__('Reset Filters', 'wp-optimizer') . '</a>';
                break;
            }
        }

        echo '</div>';
    }

    /**
     * Extra tablenav footer.
     *
     * @return void
     */
    public function extra_tablenav_footer()
    {
        $actions = [
            'csv'        => 'CSV',
            'json'       => 'JSON',
            'xml'        => 'XML',
            'ods'        => 'Spreadsheet',
            'serialized' => 'Serialized',
            'php_array'  => 'PHP ARRAY'
        ];
        ?>
        <div class="alignleft actions recordactions">
            <select name="export-format">
                <option value=""><?php echo esc_attr__('Export File Format', 'wp-optimizer'); ?></option>
                <?php foreach ($actions as $action_key => $action_title) : ?>
                    <option value="<?php echo esc_attr($action_key); ?>"><?php echo esc_html($action_title); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php echo RequestActions::get_action_button($this->action_hook, 'export', __('Export Data', 'wp-optimizer'), 'wps wps-button wpopt-btn is-info'); ?>
        <?php
    }

    /**
     * Get action label.
     *
     * @param mixed $action Action.
     * @return string
     */
    public function get_action_label($action): string
    {
        return ucwords(str_replace('-', ' ', __($action, 'wp-optimizer')));
    }

    /**
     * Get filtered link.
     *
     * @param string $name Name.
     * @param string $value Value.
     * @return string
     */
    private function get_filtered_link($name = '', $value = ''): string
    {
        $base_page_url = menu_page_url('wpopt-activitylog', false);

        if (empty($name)) {
            return $base_page_url;
        }

        return add_query_arg($name, $value, $base_page_url);
    }

    /**
     * Get search term.
     *
     * @param mixed $request Request.
     * @return string
     */
    private function get_search_term($request): string
    {
        $search = $request['s'] ?? '';

        if (!is_scalar($search)) {
            return '';
        }

        return sanitize_text_field(wp_unslash((string)$search));
    }

    /**
     * Render filter link.
     *
     * @param string $name Name.
     * @param mixed  $value Value.
     * @param string $label Label.
     * @return string
     */
    private function render_filter_link(string $name, $value, string $label): string
    {
        return sprintf(
            '<a href="%s">%s</a>',
            esc_url($this->get_filtered_link($name, (string)$value)),
            esc_html($label)
        );
    }

    /**
     * Render plain text.
     *
     * @param string $value Value.
     * @return string
     */
    private function render_plain_text(string $value): string
    {
        return '<span>' . esc_html($value) . '</span>';
    }

    /**
     * Render serialized value.
     *
     * @param mixed $value Value.
     * @return string
     */
    private function render_serialized_value($value): string
    {
        return '<span>' . esc_html(var_export(maybe_unserialize($value), true)) . '</span>';
    }

    /**
     * Get failed login meta.
     *
     * @param mixed $value Value.
     * @return array
     */
    private function get_failed_login_meta($value): array
    {
        $user_data = maybe_unserialize($value);

        if (!is_array($user_data)) {
            $user_data = [];
        }

        $user_data = array_merge([
            'username'           => '',
            'password'           => '',
            'password_encrypted' => '',
            'password_present'   => false,
            'enc_version'        => 0,
        ], $user_data);

        if ('' === (string)$user_data['password'] && '' !== (string)$user_data['password_encrypted']) {
            $user_data['password'] = wpopt_decrypt_activity_log_password($user_data);
        }

        return $user_data;
    }

    /**
     * Column default.
     *
     * @param mixed $item Item.
     * @param mixed $column_name Column name.
     * @return mixed
     */
    public function column_default($item, $column_name)
    {
        $return = false;

        switch ($item->context) {

            case 'plugin':
            case 'attachments':
                if ('meta' == $column_name) {
                    $return = $this->render_plain_text((string)$item->value);
                }
                break;

            case '404':
                if ('meta' == $column_name) {
                    $value = esc_url((string)$item->value);
                    $return = sprintf('<a target="_blank" rel="noopener noreferrer" href="%s">%s</a>', $value, esc_html($value));
                }
                break;

            case 'user':

                switch ($column_name) {

                    case 'user_id':
                        $user = wps_get_user($item->user_id ?: $item->object_id);
                        $return = $user ? $this->render_filter_link('filter_user', $user->ID, $user->display_name) : '<span>N/A</span>';
                        break;

                    case 'meta':
                        $user_data = $this->get_failed_login_meta($item->value);

                        $return = $item->object_id ?
                            $this->render_filter_link('filter_object_id', $item->object_id, (string)$item->value) :
                            '<span>username: <b>' . esc_html((string)$user_data['username']) . '</b></span><br><span>password: <b>' . esc_html((string)$user_data['password']) . '</b></span>';
                        break;
                }
                break;

            case 'post':
                if ('meta' == $column_name) {
                    $return = $this->render_filter_link('filter_object_id', $item->object_id, (string)$item->value);
                }
                break;

            case 'term':
                if ('meta' == $column_name) {
                    $term_data = array_merge(['taxonomy' => '', 'name' => ''], (array)maybe_unserialize($item->value) ?: []);
                    $return = $this->render_filter_link('filter_object_id', $item->object_id, trim($term_data['taxonomy'] . ' > ' . $term_data['name'], ' >'));
                }
                break;
        }

        if ($return) {
            return $return;
        }

        switch ($column_name) {

            case 'user_id':
                $user = wps_get_user($item->user_id);
                $return = $user ? $this->render_filter_link('filter_user', $user->ID, $user->display_name) : '<span>N/A</span>';
                break;

            case 'ip':
                $return = $this->render_filter_link('filter_ip', $item->ip, (string)$item->ip);
                break;

            case 'action':
                $return = $this->render_filter_link('filter_action', $item->action, $this->get_action_label($item->action));
                break;

            case 'request':
                $return = $this->render_serialized_value($item->request);
                break;

            case 'time':
                $return = sprintf('<strong>' . __('%s ago', 'wp-optimizer') . '</strong>', human_time_diff($item->time, time()));

                $return .= '<br/><a href="' . esc_url($this->get_filtered_link('filter_date', wps_time('d/m/Y', 0, $item->time))) . '">' . esc_html(wps_time(get_option('date_format'), 0, $item->time, true)) . '</a>';

                $return .= '<br/>' . esc_html(wps_time(get_option('time_format'), 0, $item->time, true));
                break;

            case 'meta':
                $return = '<span>' . esc_html((string)($item->value ?? 'N/B')) . '</span>';
                break;

            default:
                $return = '<span>' . esc_html((string)($item->$column_name ?? 'N/B')) . '</span>';
        }

        return $return;
    }

    /**
     * Parse query.
     *
     * @param string $request Request.
     * @return Query
     */
    private function parse_query($request = ''): Query
    {
        if (empty($request)) {
            $request = $_REQUEST;
        }

        $search_term = $this->get_search_term($request);

        $query = Query::getInstance();
        $query->tables(WPOPT_TABLE_ACTIVITY_LOG);

        if (!isset($request['orderby']) or !in_array($request['orderby'], array('time', 'ip', 'action', 'context', 'user_id', 'object_id'))) {
            $request['orderby'] = 'time';
        }

        $query->orderby($request['orderby'], $request['order'] ?? 'DESC', WPOPT_TABLE_ACTIVITY_LOG);

        if (!empty($request['filter_action'])) {

            $query->where(['action' => sanitize_text_field($request['filter_action'])]);
        }

        if (!empty($request['filter_ip'])) {

            $query->where(['ip' => sanitize_text_field($request['filter_ip'])]);
        }

        if (!empty($request['filter_user'])) {

            $query->where(['user_id' => sanitize_text_field($request['filter_user'])]);
        }

        if (!empty($request['filter_object_id'])) {

            $query->where(['object_id' => sanitize_text_field($request['filter_object_id'])]);
        }

        if (!empty($request['filter_date'])) {

            list($start_time, $end_time) = UtilEnv::epochs_timestamp($request['filter_date']);

            if (!empty($start_time) && !empty($end_time)) {

                $query->where([
                    ['time' => $start_time, 'compare' => '>='],
                    ['time' => $end_time, 'compare' => '<'],
                ]);
            }
        }

        if ('' !== $search_term) {
            $query->where(
                [
                    ['value' => $search_term, 'compare' => 'LIKE'],
                    ['user_agent' => $search_term, 'compare' => 'LIKE'],
                    ['request' => $search_term, 'compare' => 'LIKE']
                ],
                'OR'
            );
        }

        return $query;
    }

    /**
     * Get items.
     *
     * @param bool $use_limit Use limit.
     * @return mixed
     */
    public function get_items($use_limit = false)
    {
        // get requested order and other filters from _wp_http_referer.
        parse_str(parse_url($_REQUEST['_wp_http_referer'] ?? '', PHP_URL_QUERY) ?: '', $request);

        $query = $this->parse_query($request)->output(ARRAY_A);

        $items_per_page = $this->get_items_per_page('edit_wpopt_logs_per_page', 50);

        $offset = ($this->get_pagenum() - 1) * $items_per_page;

        if ($use_limit) {
            $query->limit($items_per_page);
        }

        return $query->offset($offset)->action('select')->columns('*')->query();
    }

    /**
     * Prepare items.
     *
     * @return void
     */
    public function prepare_items()
    {
        $query = $this->parse_query();
        $items_per_page = $this->get_items_per_page('edit_wpopt_logs_per_page', 50);
        $this->_column_headers = array($this->get_columns(), $this->get_hidden_columns(), $this->get_sortable_columns());

        $offset = ($this->get_pagenum() - 1) * $items_per_page;

        $total_items = $query->action('select')->columns('COUNT(*)')->query(true);
        $this->items = $query->limit($items_per_page)->offset($offset)->action('select')->columns('*')->recompile()->query();

        $this->set_pagination_args(array(
            'total_items' => $total_items,
            'per_page'    => $items_per_page,
            'total_pages' => ceil($total_items / $items_per_page),
        ));
    }

    /**
     * Get columns.
     *
     * @return mixed
     */
    public function get_columns()
    {
        return array(
            'time'       => __('Time', 'wp-optimizer'),
            'user_id'    => __('User', 'wp-optimizer'),
            'ip'         => __('IP', 'wp-optimizer'),
            'meta'       => __('Meta', 'wp-optimizer'),
            'action'     => __('Action', 'wp-optimizer'),
            'user_agent' => __('User-Agent', 'wp-optimizer'),
            'request'    => __('Request', 'wp-optimizer'),
        );
    }

    /**
     * Get sortable columns.
     *
     * @return mixed
     */
    protected function get_sortable_columns()
    {
        return array(
            'action'    => array('action', 'desc'),
            'user_id'   => array('user_id', 'desc'),
            'object_id' => array('object_id', 'desc'),
            'ip'        => array('ip', 'desc'),
            'time'      => array('time', 'asc'),
        );
    }

    /**
     * No items.
     *
     * @return void
     */
    public function no_items()
    {
        _e('No Logs found.', 'wp-optimizer');
    }

    /**
     * Get hidden columns.
     *
     * @return array
     */
    private function get_hidden_columns(): array
    {
        $columns = get_hidden_columns($this->screen);

        if (!Settings::get_option($this->settings, 'log.requests', true)) {
            $columns[] = 'request';
        }

        if (!Settings::get_option($this->settings, 'log.user_agent', true)) {
            $columns[] = 'user_agent';
        }

        if (!Settings::get_option($this->settings, 'log.ip', true)) {
            $columns[] = 'ip';
        }

        return $columns;
    }
}


