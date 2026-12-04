<?php
/**
 * @author    sh1zen
 * @copyright Copyright (C) 2025.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 */

namespace WPS\core;

/**
 * Generic Ajax Handler for all WOModules
 *
 * Required parameters:
 * modaction: action to execute
 * mod: module slug
 * modnonce: nonce for the WPS context
 */
class Ajax
{
    private string $context;

    public function __construct($context)
    {
        $this->context = $context;

        add_action("wp_ajax_wps", array($this, 'ajax_handler'), 10, 1);
    }

    public function ajax_handler($args = null)
    {
        if (!isset($_REQUEST['mod'])) {
            return;
        }

        $request = array_merge(array(
            'mod'        => 'none',
            'modcontext' => '',
            'modnonce'   => '',
            'modaction'  => 'none',
            'modargs'    => '',
            'modform'    => ''
        ), $_REQUEST);

        if (!is_string($request['modcontext']) || !is_string($request['mod']) || !is_string($request['modaction'])) {
            return;
        }

        $requested_context = sanitize_key(wp_unslash($request['modcontext']));

        if ($requested_context && $requested_context !== $this->context) {
            return;
        }

        $nonce = $request['modnonce'];
        if ('' === $nonce) {
            $nonce = $_REQUEST['_ajax_nonce'] ?? $_REQUEST['_wpnonce'] ?? '';
        }
        $nonce = is_string($nonce) ? sanitize_text_field(wp_unslash($nonce)) : '';

        if ('' === $nonce || !wp_verify_nonce($nonce, "{$this->context}-ajax-nonce")) {
            if (!$requested_context) {
                return;
            }

            self::response([
                'body'  => __('It seems that you are not allowed to do this request.', 'wp-optimizer'),
                'title' => __('Request error', 'wp-optimizer')
            ], 'error');
        }

        $object = wps($this->context)->moduleHandler->get_module_instance($request['mod']);

        $args = array(
            'action'    => StringHelper::sanitize_text($request['modaction']),
            'nonce'     => $nonce,
            'options'   => $request['modargs'],
            'form_data' => $request['modform'],
        );

        if (!is_null($object)) {

            if ($object->restricted_access('ajax')) {
                self::response([
                    'body'  => __('It seems that you are not allowed to do this request.', 'wp-optimizer'),
                    'title' => __('Request error', 'wp-optimizer')
                ], 'error');
            }

            $object->ajax_handler($args);
        }
        else {
            if (!$requested_context) {
                return;
            }

            self::response([
                'body'  => __('Wrong ajax request.', 'wp-optimizer'),
                'title' => __('Request error', 'wp-optimizer')
            ], 'error');
        }
    }

    public static function response($data = null, $status = 'success', $options = 0)
    {
        switch ($status) {

            case 'info':
            case 'error':
            case 'success':
            case 'warning':
                $status_code = 200;
                break;

            default:
                $status_code = absint($status);
        }

        $response = array('success' => $status_code === 200);

        if (is_string($status)) {
            $response['status'] = $status;
        }

        if (!empty($data)) {
            $response['data'] = $data;
        }

        wp_send_json($response, $status_code, $options);
    }
}
