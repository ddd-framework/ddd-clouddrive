<?php

declare(strict_types=1);

/**
 * Raw sink calls of this module that are fine, each with its reason (Core skill ddd-untrusted-input-specialist).
 * Checked by tests/UntrustedSinkScanTest.php. Scans, merges and renditions run in the drive service; the host's
 * downloads go through UntrustedContentHeaders.
 */
return [
    ['file' => 'src/Domain/CloudDrive/Services/Remote/DriveServiceClient.php', 'sink' => 'http-client', 'reason' => 'the client of the configured drive service (CloudDrive.settings.service.url, CLOUDDRIVE_SERVER_BASE_URL) with the host credential; paths are the contract\'s routes, never a URL from outside'],
];
