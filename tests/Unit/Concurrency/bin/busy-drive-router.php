<?php

declare(strict_types=1);

// The router of a busy drive for DriveWritesUnderLoadTest (php -S with PHP_CLI_SERVER_WORKERS): at most
// DRIVE_TEST_SLOTS calls at once, each held DRIVE_TEST_HOLD_MS; any further call is refused like the gateway (429
// TOO_MANY_REQUESTS, Retry-After 1). The slots and the highest count at once live in DRIVE_TEST_STATE under flock.

$stateFile = (string)getenv('DRIVE_TEST_STATE');
$slotCount = (int)getenv('DRIVE_TEST_SLOTS');
$changeState = static function (callable $change) use ($stateFile): mixed {
    $fileHandle = fopen($stateFile, 'c+');
    flock($fileHandle, LOCK_EX);
    [$current, $maximum, $refused] = array_map('intval', array_pad(explode(' ', trim((string)stream_get_contents($fileHandle))), 3, '0'));
    [$current, $maximum, $refused, $answer] = $change($current, $maximum, $refused);
    ftruncate($fileHandle, 0);
    rewind($fileHandle);
    fwrite($fileHandle, $current . ' ' . $maximum . ' ' . $refused);
    flock($fileHandle, LOCK_UN);
    fclose($fileHandle);
    return $answer;
};
$isAdmitted = $changeState(static fn(int $current, int $maximum, int $refused): array => $current < $slotCount
    ? [$current + 1, max($maximum, $current + 1), $refused, true]
    : [$current, $maximum, $refused + 1, false]);
header('Content-Type: application/json');
if (!$isAdmitted) {
    http_response_code(429);
    header('Retry-After: 1');
    echo '{"error":"The service has no free slot for this call; retry later.","reasonCode":"TOO_MANY_REQUESTS"}';
    return true;
}
file_get_contents('php://input');
usleep((int)getenv('DRIVE_TEST_HOLD_MS') * 1000);
$changeState(static fn(int $current, int $maximum, int $refused): array => [$current - 1, $maximum, $refused, null]);
echo '{"etag":"\"abc\""}';
return true;
