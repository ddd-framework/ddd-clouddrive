<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes;

use DDD\Domain\AI\Services\Connections\AgentConnectionDrivePlaceLevelsService;

/**
 * The place levels of ddd-agents without a database: whether the column of place levels exists is the test's switch;
 * the places themselves are the real rules over the test's roots and the FAKE drive
 */
class ExternalTestDrivePlaceLevelsService extends AgentConnectionDrivePlaceLevelsService
{
    /** @var bool The column `filesLevel` of the drive roots exists (false: every place inherits, as before the DDL) */
    public bool $placeFilesLevelsAvailable = true;

    public function arePlaceFilesLevelsAvailable(): bool
    {
        return $this->placeFilesLevelsAvailable;
    }
}
