<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Feed;

use DDD\Domain\CloudDrive\Entities\Feed\DriveRefusedFile;
use DDD\Domain\CloudDrive\Services\DriveRefusedFileListenerInterface;
use RuntimeException;

/** A host's refused-file listener in a test: records each report, or fails when told to */
class RecordingRefusedFileListener implements DriveRefusedFileListenerInterface
{
    /** @var DriveRefusedFile[] */
    public array $refusedFiles = [];

    public bool $isFailing = false;

    public function onFileRefused(DriveRefusedFile $driveRefusedFile): void
    {
        if ($this->isFailing) {
            throw new RuntimeException('the host could not tell the owner');
        }
        $this->refusedFiles[] = $driveRefusedFile;
    }
}
