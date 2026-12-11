<?php
/**
 * Db list table.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

namespace WPOptimizer\modules\supporters;

use WPS\core\UtilEnv;

/**
 * Db list table class.
 */
class DB_List_Table extends \WPS\core\List_Table
{
    /**
     * Response message.
     *
     * @var mixed|string|void
     */
    private $response_message;

    /**
     * Response type.
     *
     * @var mixed|string
     */
    private $response_type;

    /**
     * Class constructor
     *
     * @param string $pagination_base_url Pagination base url.
     */
    public function __construct(string $pagination_base_url = '')
    {
        $this->response_type = 'updated';

        parent::__construct(array(
            'singular' => __('Table', 'wp-optimizer'),
            'plural'   => __('Tables', 'wp-optimizer'),
            'ajax'     => false
        ));
    }

    /** Text displayed when no customer data is available */
    public function no_items()
    {
        _e('No tables found.', 'wp-optimizer');
    }

    /**
     * Render a column when no column specific method exist.
     *
     * @param array  $item Item.
     * @param string $column_name Column name.
     *
     * @return mixed
     */
    public function column_default($item, $column_name)
    {
        switch ($column_name) {
            case 'table_name':
                return "<span class='wpopt-table-item-label'>" . $item[$column_name] . "</span>";
            case 'data_length':
            case 'data_free':
                return size_format(absint($item[$column_name]));
            case 'status':
            case 'engine':
            case 'table_rows':
                return $item[$column_name];
            default:
                return print_r($item, true); // Show the whole array for troubleshooting purposes.
        }
    }

    /**
     * Render the bulk edit checkbox
     *
     * @param array $item Item.
     *
     * @return string
     */
    public function column_cb($item)
    {
        return sprintf('<input type="checkbox" name="bulk-tables[]" value="%s" />', $item['table_name']);
    }

    /**
     * Returns an associative array containing the bulk action
     *
     * @return array
     */
    public function get_bulk_actions()
    {
        return array(
            'optimize' => __('Optimize', 'wp-optimizer'),
            'repair'   => __('Repair', 'wp-optimizer'),
            'empty'    => __('Empty rows', 'wp-optimizer'),
            'delete'   => __('Delete', 'wp-optimizer'),
            'innodb'   => __('Convert to InnoDB', 'wp-optimizer'),
            'myisam'   => __('Convert to MyISAM', 'wp-optimizer')
        );
    }

    /**
     * Handles data query and filter, sorting, and pagination.
     */
    public function prepare_items()
    {
        $columns = $this->get_columns();
        $hidden = $this->get_hidden_columns();
        $sortable = $this->get_sortable_columns();

        $this->_column_headers = array($columns, $hidden, $sortable);

        /** Process bulk action */
        $this->process_bulk_action();

        $per_page = $this->get_items_per_page('tables_per_page', 25);
        $current_page = $this->get_pagenum();
        $total_items = self::record_count();

        $this->set_pagination_args(array(
            'total_items' => $total_items,
            'per_page'    => $per_page
        ));

        $this->items = self::get_tables_data($per_page, $current_page);

        return array($this->response_message, $this->response_type);
    }

    /**
     *  Associative array of columns
     *
     * @return array
     */
    public function get_columns()
    {
        return array(
            'cb'          => '<input type="checkbox" />',
            'table_name'  => __('Table name', 'wp-optimizer'),
            'table_rows'  => __('Rows', 'wp-optimizer'),
            'data_length' => __('Size', 'wp-optimizer'),
            'data_free'   => __('Space lost', 'wp-optimizer'),
            'status'      => __('Status', 'wp-optimizer'),
            'engine'      => __('Table engine', 'wp-optimizer'),
        );
    }

    /** WP: Get columns that should be hidden */
    public function get_hidden_columns()
    {
        return [];
    }

    /**
     * Columns to make sortable.
     *
     * @return array
     */
    public function get_sortable_columns()
    {
        return array(
            'table_name'  => array('table_name', false),
            'table_rows'  => array('table_rows', false),
            'data_length' => array('data_length', false),
            'data_free'   => array('data_free', false),
            'engine'      => array('engine', false)
        );
    }

    /**
     * Process bulk action.
     *
     * @return void
     */
    public function process_bulk_action()
    {
        global $wpdb;

        if (!$this->current_action() || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST')
            return;

        // security check!
        if (empty($_POST['_wpnonce']) || !UtilEnv::verify_nonce('bulk-' . $this->_args['plural'], $_POST['_wpnonce'])) {
            wp_die(esc_html__('Security check failed.', 'wp-optimizer'));
        }

        wps('wpopt')->options->remove_all('cache', "get_tables_data");

        if (empty($_POST['bulk-tables'])) {
            $this->response_type = 'notice notice-warning';
            $this->response_message = __('Select at least one database table before applying a bulk action.', 'wp-optimizer');

            return;
        }

        $tables = filter_input(INPUT_POST, 'bulk-tables', FILTER_DEFAULT, FILTER_REQUIRE_ARRAY);

        if (!$tables) {
            return;
        }

        $processed = DBSupport::manage_tables($this->current_action(), $tables);

        $action_translators = array(
            'optimize' => __('optimized', 'wp-optimizer'),
            'repair'   => __('repaired', 'wp-optimizer'),
            'empty'    => __('emptied', 'wp-optimizer'),
            'delete'   => __('deleted', 'wp-optimizer'),
            'innodb'   => __('converted to InnoDB', 'wp-optimizer'),
            'myisam'   => __('converted to MyISAM', 'wp-optimizer')
        );

        if (count($tables) != $processed) {
            $this->response_type = 'error';
        }

        $this->response_message = sprintf(
            __('%1$s / %2$s tables were %3$s successfully!', 'wp-optimizer'),
            number_format_i18n($processed),
            number_format_i18n(count($tables)),
            $action_translators[$this->current_action()]
        );
    }

    /**
     * Returns the count of records in the database.
     *
     * @return null|string
     */
    public static function record_count()
    {
        global $wpdb;

        return $wpdb->get_var("SELECT count(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = '" . DB_NAME . "'");
    }

    /**
     * Retrieve customers data from the database
     *
     * @param int $per_page Per page.
     * @param int $current_page Current page.
     *
     * @return array
     */
    public static function get_tables_data(int $per_page = 20, int $current_page = 1)
    {
        global $wpdb;

        $order_by = $_GET['orderby'] ?? '';
        $order_by = is_string($order_by) ? sanitize_key(wp_unslash($order_by)) : '';
        $sort_columns = array('table_name', 'table_rows', 'data_length', 'data_free', 'engine');
        $order_by = in_array($order_by, $sort_columns, true) ? $order_by : '';
        $order = $_GET['order'] ?? '';
        $order = $order_by && is_string($order) && sanitize_key(wp_unslash($order)) === 'desc' ? 'DESC' : 'ASC';

        $options = wps('wpopt')->options;
        $cache_key = "{$per_page}.{$current_page}.{$order_by}.{$order}";
        if ($data = $options->get($cache_key, 'get_tables_data', 'cache', false)) {
            return $data;
        }

        $sql = "SELECT TABLE_NAME, ENGINE, TABLE_ROWS, DATA_LENGTH, DATA_FREE FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = '" . DB_NAME . "'";

        if ('' !== $order_by) {
            $sql .= " ORDER BY {$order_by} {$order}";
        }

        $sql .= " LIMIT $per_page";
        $sql .= ' OFFSET ' . ($current_page - 1) * $per_page;

        $items_to_display = array();

        foreach ((array)$wpdb->get_results($sql, ARRAY_A) as $table) {

            $status = __('Ok', 'wp-optimizer');

            if (($table['DATA_FREE'] ?? 0) > 0) {
                $status = __('Optimize', 'wp-optimizer');
            }

            $query_result = isset($table['TABLE_NAME']) ? $wpdb->get_results("CHECK TABLE " . $table['TABLE_NAME'] . " FAST") : [];

            foreach ((array)$query_result as $row) {
                if ('error' == $row->Msg_type) {
                    if (preg_match('/corrupt/i', $row->Msg_text)) {
                        $status = __('Repair', 'wp-optimizer');
                        break;
                    }
                }
            }

            $items_to_display[] = array(
                'table_name'  => $table['TABLE_NAME'] ?? __('Table name N/A', 'wp-optimizer'),
                'table_rows'  => $table['TABLE_ROWS'] ?? __('Rows N/A', 'wp-optimizer'),
                'data_length' => $table['DATA_LENGTH'] ?? __('Length N/A', 'wp-optimizer'),
                'data_free'   => $table['DATA_FREE'] ?? __('N/A', 'wp-optimizer'),
                'status'      => $status,
                'engine'      => $table['ENGINE'] ?? __('Engine N/A', 'wp-optimizer')
            );
        }

        $options->update($cache_key, 'get_tables_data', $items_to_display, 'cache', DAY_IN_SECONDS);

        return $items_to_display;
    }

    /**
     * Extra tablenav.
     *
     * @param mixed $which Which.
     * @return void
     */
    protected function extra_tablenav($which)
    {
    }
}

