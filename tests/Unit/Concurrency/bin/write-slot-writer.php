<?php

declare(strict_types=1);

// One writer process of DriveWritesUnderLoadTest: takes a write slot of the shared lock directory, counts itself as a
// holder (max kept in the holders file under flock), holds the slot for a while, then releases it; prints the outcome.

use DDD\Tests\CloudDrive\Unit\Agents\Support\SlotLimitedAgentFileSinkService;
use DDD\Tests\CloudDrive\Unit\Concurrency\Fakes\ProcessSharedLockCache;

require dirname(__DIR__, 3) . '/bootstrap.php';

[, $lockDirectory, $holdersFile, $maxConcurrentWrites, $waitSeconds, $holdMilliseconds] = $argv;
$sink = new SlotLimitedAgentFileSinkService(new ProcessSharedLockCache($lockDirectory), (int)$maxConcurrentWrites, (int)$waitSeconds);
$sink->sleepsForReal = true;
$changeHolders = static function (int $delta) use ($holdersFile): void {
    $fileHandle = fopen($holdersFile, 'c+');
    flock($fileHandle, LOCK_EX);
    [$current, $maximum] = array_map('intval', array_pad(explode(' ', trim((string)stream_get_contents($fileHandle))), 2, '0'));
    $current += $delta;
    ftruncate($fileHandle, 0);
    rewind($fileHandle);
    fwrite($fileHandle, $current . ' ' . max($maximum, $current));
    flock($fileHandle, LOCK_UN);
    fclose($fileHandle);
};
$startedAt = microtime(true);
$writeSlot = $sink->acquireWriteSlot();
$waitedMilliseconds = (int)((microtime(true) - $startedAt) * 1000);
if ($writeSlot !== null) {
    $changeHolders(1);
    usleep((int)$holdMilliseconds * 1000);
    $changeHolders(-1);
    $sink->releaseWriteSlot($writeSlot);
}
echo json_encode(['gotSlot' => $writeSlot !== null, 'waitedMilliseconds' => $waitedMilliseconds]);
