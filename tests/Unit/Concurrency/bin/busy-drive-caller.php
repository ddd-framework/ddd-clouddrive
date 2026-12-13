<?php

declare(strict_types=1);

// One caller process of DriveWritesUnderLoadTest: a PUT of bytes to the busy drive through DriveServiceClient with the
// shipped retry settings (maxAttempts 3, wait budget as given); prints whether it went through and how long it took.

use DDD\Domain\CloudDrive\Exceptions\DriveServiceUnavailableException;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient;

require dirname(__DIR__, 3) . '/bootstrap.php';

[, $serviceUrl, $waitBudgetSeconds] = $argv;
$driveServiceClient = new DriveServiceClient();
$driveServiceClient->setSettings(['url' => $serviceUrl, 'credential' => 'test-credential', 'maxAttempts' => 3, 'retryBaseDelayMilliseconds' => 200, 'transientRefusalWaitSeconds' => (int)$waitBudgetSeconds, 'timeoutSeconds' => 10]);
$startedAt = microtime(true);
$outcome = ['isWritten' => false, 'retryAfterSeconds' => null, 'message' => null];
try {
    $driveServiceClient->sendBytes('PUT', '/drive-content/uploads/content', str_repeat('x', 1024), 'upload-token');
    $outcome['isWritten'] = true;
} catch (DriveServiceUnavailableException $driveServiceUnavailableException) {
    $outcome['retryAfterSeconds'] = $driveServiceUnavailableException->retryAfterSeconds;
    $outcome['message'] = $driveServiceUnavailableException->getMessage();
}
$outcome['elapsedMilliseconds'] = (int)((microtime(true) - $startedAt) * 1000);
echo json_encode($outcome);
