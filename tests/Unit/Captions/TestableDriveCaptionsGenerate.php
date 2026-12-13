<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Captions;

use DDD\Domain\CloudDrive\Entities\Captions\DriveCaptionRun;
use DDD\Symfony\Commands\CloudDriveClient\Captions\DriveCaptionsGenerate;

/** The caption command with a stand-in console script for its processes */
class TestableDriveCaptionsGenerate extends DriveCaptionsGenerate
{
    public function captionInProcessesForTest(DriveCaptionRun $dryDriveCaptionRun, int $concurrency): DriveCaptionRun
    {
        return $this->captionInProcesses($dryDriveCaptionRun, $concurrency, 'vision-model', null);
    }

    protected function findConsolePath(): string
    {
        return __DIR__ . '/Fixtures/fake-captions-console.php';
    }
}
