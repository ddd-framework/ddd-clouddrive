<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Integration\Agents\Support;

use Closure;
use DDD\Domain\AI\Entities\Browser\Files\BrowserFileSinkContext;
use DDD\Domain\AI\Entities\Browser\Files\BrowserFileToStore;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\AI\Browser\CloudDriveBrowserFileSinkService;
use stdClass;

/**
 * The browser sink with the test's own drive and operator instead of the host's records (agent space and account
 * rows); every route it calls is the real one. `$reservationChanger` may break a reservation before its bytes go.
 */
class TestAgentBrowserFileSinkService extends CloudDriveBrowserFileSinkService
{
    /** @var Closure(): ?DriveSpace */
    public Closure $ownDriveFinder;

    /** @var Closure(): DriveCallContext */
    public Closure $operatorContextBuilder;

    /** @var Closure(stdClass): void|null */
    public ?Closure $reservationChanger = null;

    public ?stdClass $lastReservation = null;

    public function findDriveSpaceOfContext(BrowserFileSinkContext $browserFileSinkContext): ?DriveSpace
    {
        return $this->findScratchDriveSpaceOfContext($browserFileSinkContext) ?? ($this->ownDriveFinder)();
    }

    public function buildOperatorContext(BrowserFileSinkContext $browserFileSinkContext): DriveCallContext
    {
        return ($this->operatorContextBuilder)();
    }

    public function sendContent(stdClass $reservation, BrowserFileToStore $browserFileToStore): void
    {
        $this->lastReservation = clone $reservation;
        if ($this->reservationChanger !== null) {
            ($this->reservationChanger)($reservation);
        }
        parent::sendContent($reservation, $browserFileToStore);
    }

    protected function waitBeforePartRetry(int $delaySeconds): void
    {
    }
}
