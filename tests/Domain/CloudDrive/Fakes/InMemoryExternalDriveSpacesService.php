<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\Fakes;

use DDD\Domain\CloudDrive\Entities\External\DriveExternalSpace;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalSpaces;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveSpacesService;

/** The external spaces service on in-memory bindings (space ↔ connection and root); every check is the real one */
class InMemoryExternalDriveSpacesService extends ExternalDriveSpacesService
{
    /** @var DriveExternalSpace[] by drive space id */
    public array $bindingsBySpaceId = [];

    public function addBinding(int $driveSpaceId, int $agentConnectionId, string $rootItemId): DriveExternalSpace
    {
        $driveExternalSpace = DriveExternalSpace::newInstance();
        $driveExternalSpace->id = $driveSpaceId * 10;
        $driveExternalSpace->driveSpaceId = $driveSpaceId;
        $driveExternalSpace->agentConnectionId = $agentConnectionId;
        $driveExternalSpace->externalRootItemId = $rootItemId;
        return $this->bindingsBySpaceId[$driveSpaceId] = $driveExternalSpace;
    }

    public function findBindingsOfConnection(int $agentConnectionId): DriveExternalSpaces
    {
        $driveExternalSpaces = DriveExternalSpaces::newInstance();
        foreach ($this->bindingsBySpaceId as $driveExternalSpace) {
            if ((int)$driveExternalSpace->agentConnectionId === $agentConnectionId) {
                $driveExternalSpaces->add($driveExternalSpace);
            }
        }
        return $driveExternalSpaces;
    }

    public function findBindingOfSpace(int $driveSpaceId): ?DriveExternalSpace
    {
        return $this->bindingsBySpaceId[$driveSpaceId] ?? null;
    }
}
