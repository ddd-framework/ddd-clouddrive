<?php

declare(strict_types=1);

/**
 * The drive server's console for the integration suite (`app:drive:schema:apply`), with the environment of
 * {@see DriveTestServer}.
 */
require __DIR__ . '/server-env.php';
$consolePath = (string)getenv('DDD_CLOUDDRIVE_SERVER_PATH') . '/app/bin/console';
$_SERVER['argv'] = $argv = [$consolePath, ...array_slice($argv, 1)];
require $consolePath;
