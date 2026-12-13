<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Foundation;

use DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient;

/** The client with the pauses past `maxAttempts` recorded instead of slept, and a web request on demand */
class WaitRecordingDriveServiceClient extends DriveServiceClient
{
    /** @var int[] the pauses past `maxAttempts`, in milliseconds */
    public array $transientRefusalWaits = [];

    public bool $isWebRequestForTest = false;

    protected function waitMillisecondsForTransientRefusal(int $delayMilliseconds): void
    {
        $this->transientRefusalWaits[] = $delayMilliseconds;
    }

    protected function waitBeforeRetry(int $attempt, ?string $retryAfter): void
    {
    }

    protected function isWebRequest(): bool
    {
        return $this->isWebRequestForTest;
    }
}
