<?php

// Load the cache backend before WordPress or the full WPS runtime is initialized.
const WPS_DRIVERS_PATH = __DIR__ . '/drivers/';

require_once __DIR__ . '/StringHelper.class.php';
require_once __DIR__ . '/UtilEnv.php';
require_once __DIR__ . '/Cache.class.php';
require_once __DIR__ . '/Storage.class.php';
require_once __DIR__ . '/Disk.class.php';
