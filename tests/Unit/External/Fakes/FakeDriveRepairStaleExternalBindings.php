<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\External\Fakes;

use DDD\Domain\AI\Services\Connections\AgentConnectionsService;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveSpacesService;
use DDD\Symfony\Commands\CloudDriveClient\DriveRepairStaleExternalBindings;

/** The repair command on the in-memory services of a test, without a CLI account */
class FakeDriveRepairStaleExternalBindings extends DriveRepairStaleExternalBindings
{
    public function __construct(
        protected ExternalDriveSpacesService $testExternalDriveSpacesService,
        protected AgentConnectionsService $testAgentConnectionsService
    ) {
        parent::__construct();
    }

    protected function setCliAccount(): void
    {
    }

    protected function getExternalDriveSpacesService(): ExternalDriveSpacesService
    {
        return $this->testExternalDriveSpacesService;
    }

    protected function getAgentConnectionsService(): AgentConnectionsService
    {
        return $this->testAgentConnectionsService;
    }
}
