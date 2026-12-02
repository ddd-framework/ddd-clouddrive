<?php

declare(strict_types=1);

/**
 * Router of `php -S` for the drive server of the integration suite: every request goes to the server's front
 * controller (`DDD_CLOUDDRIVE_SERVER_PATH/app/public/index.php`).
 */
require __DIR__ . '/server-env.php';
$serverPath = (string)getenv('DDD_CLOUDDRIVE_SERVER_PATH');
$_SERVER['SCRIPT_FILENAME'] = $serverPath . '/app/public/index.php';
$_SERVER['SCRIPT_NAME'] = '/index.php';
require $serverPath . '/app/public/index.php';
