<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes;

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

    public function findConnectionIdsWithBindings(): array
    {
        $agentConnectionIds = array_values(array_unique(array_map(static fn (DriveExternalSpace $driveExternalSpace): int => (int)$driveExternalSpace->agentConnectionId, $this->bindingsBySpaceId)));
        sort($agentConnectionIds);
        return $agentConnectionIds;
    }

    public function findBindingOfSpace(int $driveSpaceId): ?DriveExternalSpace
    {
        return $this->bindingsBySpaceId[$driveSpaceId] ?? null;
    }

    /** @var int[] the spaces whose mirror was deleted (revoke, SPACE_ERASED) */
    public array $deletedMirrorSpaceIds = [];

    public ?InMemoryExternalDriveContentService $inMemoryExternalDriveContentService = null;

    protected function storeBinding(DriveExternalSpace $driveExternalSpace): void
    {
        $driveExternalSpace->id ??= (int)$driveExternalSpace->driveSpaceId * 10;
        $this->bindingsBySpaceId[(int)$driveExternalSpace->driveSpaceId] = $driveExternalSpace;
    }

    public function deleteMirrorOfSpace(int $driveSpaceId): void
    {
        $this->deletedMirrorSpaceIds[] = $driveSpaceId;
        unset($this->bindingsBySpaceId[$driveSpaceId]);
        if ($this->inMemoryExternalDriveContentService === null) {
            return;
        }
        foreach ($this->inMemoryExternalDriveContentService->itemsById as $itemId => $driveExternalItem) {
            if ((int)$driveExternalItem->driveSpaceId !== $driveSpaceId) {
                continue;
            }
            foreach ($this->inMemoryExternalDriveContentService->renditionsById as $renditionId => $driveExternalRendition) {
                if ((int)$driveExternalRendition->driveExternalItemId === (int)$itemId) {
                    unset($this->inMemoryExternalDriveContentService->renditionsById[$renditionId]);
                }
            }
            unset($this->inMemoryExternalDriveContentService->itemsById[$itemId]);
        }
    }
}
