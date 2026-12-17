<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Core\Support;

use DDD\Domain\CloudDrive\Entities\Imports\DriveImportOptions;
use DDD\Domain\CloudDrive\Services\DriveImportsService;

/** The import with the claim of the provider's malware check callable from a test */
class ClaimExposingDriveImportsService extends DriveImportsService
{
    public function callFindProviderMalwareScanMaxBytesOfWrite(?DriveImportOptions $driveImportOptions, int $writtenBytes, bool $isMetadataRemoved): ?int
    {
        return $this->findProviderMalwareScanMaxBytesOfWrite($driveImportOptions, $writtenBytes, $isMetadataRemoved);
    }
}
