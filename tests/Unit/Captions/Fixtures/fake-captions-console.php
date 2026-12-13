<?php

declare(strict_types=1);

// A stand-in for bin/console in DriveCaptionsGenerateTest: answers `app:clouddrive:captions:generate --nodes=…
// --output=json` with one long caption per node; node 99 fails with exit code 1.
$driveNodeIds = [];
foreach ($argv as $argument) {
    if (str_starts_with($argument, '--nodes=')) {
        $driveNodeIds = array_map('intval', explode(',', substr($argument, strlen('--nodes='))));
    }
}
if (in_array(99, $driveNodeIds, true)) {
    fwrite(STDERR, 'model gateway refused');
    exit(1);
}
$entries = [];
foreach ($driveNodeIds as $driveNodeId) {
    $entries[] = [
        'driveNodeId' => $driveNodeId, 'name' => 'picture-' . $driveNodeId . '.jpg', 'outcome' => 'CAPTIONED', 'reason' => null,
        'model' => 'vision-model', 'inputKind' => 'TILE', 'isSecondPass' => false, 'inputTokens' => 800, 'outputTokens' => 60,
        'costInUSD' => 0.001, 'captionText' => str_repeat('A long caption of picture ' . $driveNodeId . '. ', 10),
    ];
}
echo "a log line before the run\n";
echo json_encode(['isDryRun' => false, 'offReason' => null, 'model' => 'vision-model', 'inputKind' => 'TILE', 'entries' => $entries]), "\n";
