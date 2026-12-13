<?php

declare(strict_types=1);

/**
 * Raw sink calls of this module that are fine, each with its reason (Core skill ddd-untrusted-input-specialist).
 * Checked by tests/UntrustedSinkScanTest.php. Scans, merges and renditions run in the drive service; the host's
 * downloads go through UntrustedContentHeaders.
 */
return [
    ['file' => 'src/Domain/CloudDrive/Services/Remote/DriveServiceClient.php', 'sink' => 'http-client', 'reason' => 'the client of the configured drive service (CLOUDDRIVE_SERVER_URL) with the host credential; paths are the contract\'s routes, never a URL from outside'],
    ['file' => 'src/Symfony/Commands/CloudDriveClient/Captions/DriveCaptionsGenerate.php', 'sink' => 'shell', 'reason' => '--concurrency starts processes of this same console command as an argument list (no shell): integer node ids from the drive service, the operator\'s own --model and --input; no foreign text'],
];
