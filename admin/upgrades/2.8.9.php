<?php
/**
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 */

use WPOptimizer\core\ServerRules;

require_once WPOPT_SUPPORTERS . 'optisec/ServerRules.class.php';

$security_settings = (array)wps('wpopt')->settings->get('wp_security', array());
ServerRules::sync(array('srv_security'), $security_settings);
