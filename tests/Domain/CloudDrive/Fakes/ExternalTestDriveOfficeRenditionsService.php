<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\Fakes;

use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Renditions\DriveOfficeRenditionSettings;
use DDD\Domain\CloudDrive\Services\DriveOfficeRenditionsService;

/**
 * The rendition service for content that is no node: renditions on, the dispatch of a blob's conversion recorded
 * (and run at once when the test says so), and a converter that writes a fixed PDF instead of starting LibreOffice.
 */
class ExternalTestDriveOfficeRenditionsService extends DriveOfficeRenditionsService
{
    public DriveOfficeRenditionSettings $testSettings;

    public int $testTimestamp = 1_800_000_000;

    /** @var string[] `<blob id> <file name>` of the recorded dispatches */
    public array $dispatchedBlobConversions = [];

    public bool $isRenderedOnDispatch = false;

    public int $conversionCount = 0;

    public function __construct()
    {
        $this->testSettings = new DriveOfficeRenditionSettings();
        $this->testSettings->enabled = true;
    }

    public function getSettings(): DriveOfficeRenditionSettings
    {
        return $this->testSettings;
    }

    protected function getCurrentTimestamp(): int
    {
        return $this->testTimestamp;
    }

    protected function dispatchRenditionOfBlob(DriveBlob $driveBlob, string $fileName): void
    {
        $this->dispatchedBlobConversions[] = (int)$driveBlob->id . ' ' . $fileName;
        if ($this->isRenderedOnDispatch) {
            $this->renderRenditionOfBlob($driveBlob, $fileName);
        }
    }

    protected function convertToPdf(DriveOfficeRenditionSettings $driveOfficeRenditionSettings, string $workingDirectory, string $sourceFilePath, string $extension): string
    {
        $this->conversionCount++;
        $outputDirectory = static::buildOutputDirectory($workingDirectory);
        mkdir($outputDirectory, 0700);
        $renditionFilePath = $outputDirectory . '/source.pdf';
        file_put_contents($renditionFilePath, "%PDF-1.7\nfake rendition of an external file");
        return $renditionFilePath;
    }
}
