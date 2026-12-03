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
 * mod-action: action to execute
 * mod: module slug
 */
class Ajax
{
    private string $context;

    public function __construct($context)
    {
        $this->context = $context;

        add_action("wp_ajax_wps", array($this, 'ajax_handler'), 10, 1);
    }

    /**
     * Note that nonce needs to be verified by each module
     */
    public function ajax_handler($args = null)
    {
        if (!isset($_REQUEST['mod'])) {
            return;
        }

        $request = array_merge(array(
            'mod'        => 'none',
            'mod_context' => '',
            'mod_nonce'  => '',
            'mod_action' => 'none',
            'mod_args'   => '',
            'mod_form'   => ''
        ), $_REQUEST);

        $requested_context = sanitize_key((string)$request['mod_context']);

        if ($requested_context && $requested_context !== $this->context) {
            return;
        }

        // A valid nonce is always required: a request without one must be rejected, not skipped (CSRF).
        $request['mod_nonce'] = is_scalar($request['mod_nonce']) ? sanitize_text_field(wp_unslash((string)$request['mod_nonce'])) : '';

        if (!UtilEnv::verify_nonce("{$this->context}-ajax-nonce", $request['mod_nonce'])) {
            if (!$requested_context) {
                return;
            }

            self::response([
                'body'  => "It seems that you are not allowed to do this request.",
                'title' => 'Request error'
            ], 'error');
        }

        $object = wps($this->context)->moduleHandler->get_module_instance($request['mod']);

        $args = array(
            'action'    => StringHelper::sanitize_text($request['mod_action']),
            'nonce'     => $request['mod_nonce'],
            'options'   => $request['mod_args'],
            'form_data' => $request['mod_form'],
        );

        if (!is_null($object)) {

            if ($object->restricted_access('ajax')) {
                self::response([
                    'body'  => 'It seems that you are not allowed to do this request.',
                    'title' => 'Request error'
                ], 'error');
            }

            $object->ajax_handler($args);
        }
        else {
            if (!$requested_context) {
                return;
            }

            self::response([
                'body'  => 'Wrong ajax request.',
                'title' => 'Request error'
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
