<?php
/**
 * Media table.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

namespace WPOptimizer\modules\supporters;

if (!class_exists('WP_List_Table')) {
    require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

use WPS\core\UtilEnv;

/**
 * Core class used to display media items in a list table.
 *
 * @see \WP_List_Table
 */
class Media_Table extends \WPS\core\List_Table
{
    /**
     * Total count.
     *
     * @var int
     */
    private int $total_count = 0;

    /**
     * Constructor.
     *
     * @param array $args An associative array of arguments.
     * @see \WP_List_Table::__construct() for more information on default arguments.
     */
    public function __construct($args = array())
    {
        $this->modes = array(
            'list' => __('List view', 'wp-optimizer'),
        );

        parent::__construct(
            array(
                'singular' => 'media',
                'plural'   => 'media',
                'ajax'     => false,
                'screen'   => $args['screen'] ?? null,
            )
        );

        add_screen_option(
            'per_page',
            array(
                'default' => 50,
                'label'   => __('Images per page', 'wp-optimizer'),
                'option'  => 'media_cleaner_images_per_page',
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
        if ('media_cleaner_images_per_page' === $option)
            return $value;

        return $status;
    }

    /**
     * Process bulk action.
     *
     * @return mixed
     */
    public static function process_bulk_action()
    {
        if (!empty($_POST['filter_action'])) {
            return false;
        }

        $action = $_POST['action'] ?? '-1';
        if ('-1' === $action) {
            $action = $_POST['action2'] ?? '';
        }
        $action = is_string($action) ? sanitize_key(wp_unslash($action)) : '';

        if (!in_array($action, ['delete', 'ignore'], true)) {
            return false;
        }

        $nonce = $_POST['_wpnonce'] ?? '';
        if (!current_user_can('manage_options') || !is_string($nonce)
            || !wp_verify_nonce(sanitize_text_field(wp_unslash($nonce)), 'bulk-media')) {
            wp_die(esc_html__('Security check failed!', 'wp-optimizer'));
        }

        if (empty($_POST['bulk-media']) || !is_array($_POST['bulk-media'])) {
            return false;
        }

        $media_ids = [];
        foreach (wp_unslash($_POST['bulk-media']) as $value) {
            if (!is_string($value) && !is_int($value)) {
                return false;
            }
            $media_id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (false === $media_id) {
                return false;
            }
            $media_ids[] = $media_id;
        }

        foreach ($media_ids as $media_id) {
            ImagesProcessor::remove($media_id, 'delete' === $action);
        }

        return true;
    }

    /**
     * Set items.
     *
     * @param mixed $items Items.
     * @return void
     */
    public function set_items($items)
    {
        $this->items = array_slice($items, ($this->get_pagenum() - 1) * $this->get_items_per_page('media_cleaner_images_per_page', 50), $this->get_items_per_page('media_cleaner_images_per_page', 50));
        $this->total_count = count($items);
    }

    /**
     * Prepare items.
     *
     * @global string $mode List table view mode.
     * @global \WP_Query $wp_query WordPress Query object.
     * @global array $post_mime_types
     * @global array $avail_post_mime_types
     */
    public function prepare_items()
    {
        $columns = $this->get_columns();

        $this->_column_headers = array($columns, [], []);

        $this->set_pagination_args(array(
            'total_items' => $this->total_count,
            'per_page'    => $this->get_items_per_page('media_cleaner_images_per_page', 50)
        ));
    }

    /**
     * Get columns.
     *
     * @return array
     */
    public function get_columns()
    {
        return array(
            'cb'    => '<input type="checkbox" />',
            'image' => __('Image', 'wp-optimizer'),
            'path'  => __('Path', 'wp-optimizer'),
            'size'  => __('Size', 'wp-optimizer'),
            'cdate' => __('Last Modify Date', 'wp-optimizer')
        );
    }

    /**
     * No items.
     */
    public function no_items()
    {
        _e('No media files found.', 'wp-optimizer');
    }

    /**
     * Handles the checkbox column output.
     *
     * @param mixed $item Item.
     * @return string
     */
    public function column_cb($item)
    {
        return sprintf('<input type="checkbox" name="bulk-media[]" value="%s" />', $item['id']);
    }

    /**
     * Handles output for the default column.
     *
     * @param mixed  $item Item.
     * @param string $column_name Current column name.
     * @return bool|string
     */
    public function column_default($item, $column_name)
    {
        switch ($column_name) {
            case 'name':
                return "<span class='wpopt-table-item-label'>" . basename($item['obj_id']) . "</span>";
            case 'path':
                return "<span class='wpopt-table-item-label'>" . pathinfo($item['obj_id'], PATHINFO_DIRNAME) . "</span>";
            case 'size':
                return size_format(absint($item['value'][$column_name]));
            case 'cdate':
                return wps_time("Y-m-d H:i:s", 0, $item['value']['time']);
            default:
                return print_r($item, true);
        }

    }

    /**
     * Column image.
     *
     * @param mixed $item Item.
     * @return void
     */
    public function column_image($item)
    {
        ?>
        <strong class='has-media-icon'>
        <span class='media-icon image-icon'>
                <img width='48' height='64' src='<?php echo UtilEnv::path_to_url($item['obj_id'], true); ?>'
                     class='attachment-60x60 size-60x60' loading='lazy'>
            </span>
        <p class="filename">
            <span class="screen-reader-text"><?php _e('File name:', 'wp-optimizer'); ?> </span>
            <?php
            echo esc_html(wp_basename($item['obj_id']));
            ?>
        </p>
        <?php
    }

    /**
     * Get bulk actions.
     *
     * @return array
     */
    protected function get_bulk_actions()
    {
        return array(
            'delete' => __('Delete', 'wp-optimizer'),
            'ignore' => __('Ignore', 'wp-optimizer')
        );
    }

}
