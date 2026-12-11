<?php
/**
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 */

// Load the cache backend before WordPress or the full WPS runtime is initialized.
const WPS_DRIVERS_PATH = __DIR__ . '/drivers/';

require_once __DIR__ . '/functions/time.php';
require_once __DIR__ . '/content/StringHelper.class.php';
require_once __DIR__ . '/environment/UtilEnv.php';
require_once __DIR__ . '/storage/Cache.class.php';
require_once __DIR__ . '/storage/Storage.class.php';
require_once __DIR__ . '/storage/Disk.class.php';
