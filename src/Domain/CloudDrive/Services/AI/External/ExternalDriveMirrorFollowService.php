<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\AI\External;

use DDD\Domain\AI\Entities\Connections\Adapters\AgentConnectionDriveItem;
use DDD\Domain\AI\Listeners\Connections\AgentConnectionDriveItemWrittenListener;
use DDD\Domain\AI\Services\Connections\AgentConnectionDriveStepsService;
use DDD\Domain\AI\Services\Connections\AgentConnectionOperation;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalItem;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\DriveSpacesService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;

/**
 * The mirror of the external spaces follows a rename, move or trash a drive step made at the provider
 * ({@see AgentConnectionDriveItemWrittenListener}, registered by its tag): in every space bound to the operation's
 * connection that knows the item, a renamed or moved item gets its new name, folder and path from the provider's
 * answer (no further provider call); a folder whose name or place changed drops what the mirror held below it (the
 * paths there changed, the next listing reads them again); an item moved into a folder the space does not know, or
 * trashed, leaves the space's mirror.
 */
class ExternalDriveMirrorFollowService extends Service implements AgentConnectionDriveItemWrittenListener
{
    public function onDriveItemWritten(AgentConnectionOperation $agentConnectionOperation, string $stepKind, string $providerItemId, ?AgentConnectionDriveItem $writtenItem): void
    {
        $contentService = $this->getContentService();
        foreach ($this->getSpacesService()->findBindingsOfConnection((int)$agentConnectionOperation->agentConnection->id)->getElements() as $driveExternalSpace) {
            $driveSpace = $this->findSpace((int)$driveExternalSpace->driveSpaceId);
            $mirrorItem = $driveSpace !== null ? $contentService->findItemByProviderId($driveSpace, $providerItemId) : null;
            if ($driveSpace === null || $mirrorItem === null || ($mirrorItem->parentProviderItemId ?? null) === null) {
                // the space's root keeps our name and path (a released root may be renamed at the provider)
                continue;
            }
            if ($stepKind === AgentConnectionDriveStepsService::STEP_TRASH || $writtenItem === null) {
                $contentService->forgetItem($driveSpace, $mirrorItem);
                continue;
            }
            $this->followRenameOrMove($driveSpace, $mirrorItem, $writtenItem);
        }
    }

    protected function followRenameOrMove(DriveSpace $driveSpace, DriveExternalItem $mirrorItem, AgentConnectionDriveItem $writtenItem): void
    {
        $contentService = $this->getContentService();
        $parentItem = null;
        foreach ($writtenItem->parentIds as $parentProviderItemId) {
            $parentItem = $contentService->findItemByProviderId($driveSpace, (string)$parentProviderItemId);
            if ($parentItem !== null && $parentItem->isFolder()) {
                break;
            }
            $parentItem = null;
        }
        if ($parentItem === null) {
            // moved into a folder this space does not know (or out of its root): not part of this mirror any more
            $contentService->forgetItem($driveSpace, $mirrorItem);
            return;
        }
        $previousPath = (string)$mirrorItem->path;
        $followedItem = $contentService->mirrorItemBelow($driveSpace, $writtenItem, $parentItem);
        if ($followedItem->isFolder() && (string)$followedItem->path !== $previousPath) {
            $contentService->forgetFolderListing($driveSpace, $followedItem);
        }
    }

    protected function findSpace(int $driveSpaceId): ?DriveSpace
    {
        /** @var DriveSpacesService $driveSpacesService */
        $driveSpacesService = DDDService::instance()->getService(DriveSpacesService::class);
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            $driveSpace = $driveSpacesService->find($driveSpaceId, false);
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        return $driveSpace instanceof DriveSpace ? $driveSpace : null;
    }

    protected function getContentService(): ExternalDriveContentService
    {
        /** @var ExternalDriveContentService $externalDriveContentService */
        $externalDriveContentService = DDDService::instance()->getService(ExternalDriveContentService::class);
        return $externalDriveContentService;
    }

    protected function getSpacesService(): ExternalDriveSpacesService
    {
        /** @var ExternalDriveSpacesService $externalDriveSpacesService */
        $externalDriveSpacesService = DDDService::instance()->getService(ExternalDriveSpacesService::class);
        return $externalDriveSpacesService;
    }
}
