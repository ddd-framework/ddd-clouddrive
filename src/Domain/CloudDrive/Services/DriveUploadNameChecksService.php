<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services;

use DDD\Domain\CloudDrive\Entities\Contexts\DriveScopeGrant;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Uploads\DriveUploadNameCheck;
use DDD\Domain\CloudDrive\Entities\Uploads\DriveUploadNameChecks;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\Exception;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;

/**
 * The name check before an upload (the conflict question of the file manager): for each name of a batch whether the
 * folder holds a live entry of exactly that name, the name "keep both" gives the upload (the service's free name C17,
 * `Notes (2).md`) and whether the upload may become the existing file's next version. Under the caller's context: the
 * service's rights decide what the caller reads, the space's write right whether a version may be written. The answer
 * is advice: the upload's completion compares and swaps on the version the check named, so a name taken or a version
 * written meanwhile still answers a conflict there.
 */
class DriveUploadNameChecksService extends Service
{
    /** @var int The most names one check takes (a larger drop is checked in several calls) */
    public const int MAX_NAMES_PER_CHECK = 100;

    /**
     * The checks of `$names` (each name once, in the given order) in a folder of the space (`null` = its root). The
     * existing entries carry names as the audience sees them ({@see DriveActorNamesService::fillNames()}): a SHARED
     * caller (a partner) gets no principal keys, its staff under the host's name.
     *
     * @param string[] $names
     * @param string|null $audience the reader's audience; null = the current call's
     * @throws BadRequestException no name, or more than {@see MAX_NAMES_PER_CHECK}
     * @throws NotFoundException the space or the folder is not readable, or the folder is no folder of the space
     * @throws Exception
     */
    public function checkNames(int $driveSpaceId, ?int $folderNodeId, array $names, ?string $audience = null): DriveUploadNameChecks
    {
        $uniqueNames = array_values(array_unique(array_map('strval', $names)));
        if ($uniqueNames === []) {
            throw new BadRequestException('Name at least one file to check.');
        }
        if (count($uniqueNames) > static::MAX_NAMES_PER_CHECK) {
            throw new BadRequestException(sprintf('At most %d names per check.', static::MAX_NAMES_PER_CHECK));
        }
        $driveSpacesService = $this->getDriveSpacesService();
        $driveSpace = $driveSpacesService->requireSpaceWithRight($driveSpaceId, DriveScopeGrant::RIGHT_READ);
        $driveNodesService = $this->getDriveNodesService();
        $folderNode = $folderNodeId !== null ? $driveNodesService->findNodeOfSpace($driveSpace, $folderNodeId) : $driveNodesService->findRootNode($driveSpace);
        if ($folderNode === null || !$folderNode->isFolder() || $folderNode->isTrashed()) {
            throw new NotFoundException(sprintf('Folder %s of drive space %d not found.', $folderNodeId ?? 'root', $driveSpaceId));
        }
        $canWriteSpace = $driveSpacesService->findSpaceWithRight($driveSpaceId, DriveScopeGrant::RIGHT_WRITE) !== null;
        $driveUploadNameChecks = new DriveUploadNameChecks();
        $existingItems = [];
        foreach ($uniqueNames as $name) {
            $driveUploadNameCheck = $this->checkName($folderNode, $name, $canWriteSpace);
            $driveUploadNameChecks->add($driveUploadNameCheck);
            if (isset($driveUploadNameCheck->existingItem)) {
                $existingItems[] = $driveUploadNameCheck->existingItem;
            }
        }
        $this->getDriveActorNamesService()->fillNames($existingItems, $audience);
        return $driveUploadNameChecks;
    }

    /**
     * One name: a name the drive refuses anyway is answered free (the upload's completion names the reason)
     *
     * @throws Exception
     */
    protected function checkName(DriveNode $folderNode, string $name, bool $canWriteSpace): DriveUploadNameCheck
    {
        if (DriveNode::findInvalidNameReason($name) !== null) {
            return DriveUploadNameCheck::createFree($name);
        }
        $driveNodesService = $this->getDriveNodesService();
        $existingNode = $driveNodesService->findChildByName($folderNode, $name);
        if ($existingNode === null) {
            return DriveUploadNameCheck::createFree($name);
        }
        $driveUploadNameCheck = new DriveUploadNameCheck();
        $driveUploadNameCheck->name = $name;
        $driveUploadNameCheck->isTaken = true;
        $driveUploadNameCheck->isFolder = $existingNode->isFolder();
        $driveUploadNameCheck->keepBothName = $driveNodesService->findFreeName($folderNode, $name);
        $driveUploadNameCheck->existingItem = $driveNodesService->findNodeDetails((int)$existingNode->id)?->item;
        $driveUploadNameCheck->versionRefusalReason = static::findVersionRefusalReason($existingNode, $canWriteSpace);
        $driveUploadNameCheck->canAddVersion = $driveUploadNameCheck->versionRefusalReason === null;
        if ($driveUploadNameCheck->canAddVersion) {
            $driveUploadNameCheck->existingLatestVersionId = $existingNode->latestVersionId !== null ? (int)$existingNode->latestVersionId : null;
        }
        return $driveUploadNameCheck;
    }

    /** Why an upload cannot become the next version of `$existingNode`; null when it can */
    public static function findVersionRefusalReason(DriveNode $existingNode, bool $canWriteSpace): ?string
    {
        if (!$existingNode->isFile()) {
            return 'a folder has no versions';
        }
        if (!$canWriteSpace) {
            return 'the caller may not change files of this space';
        }
        if ($existingNode->isSystem ?? false) {
            return 'a system file is not changed by an upload';
        }
        if ($existingNode->isLockedByTransfer()) {
            return 'the file is being moved to another space';
        }
        return null;
    }

    protected function getDriveNodesService(): DriveNodesService
    {
        /** @var DriveNodesService $driveNodesService */
        $driveNodesService = DDDService::instance()->getService(DriveNodesService::class);
        return $driveNodesService;
    }

    protected function getDriveActorNamesService(): DriveActorNamesService
    {
        /** @var DriveActorNamesService $driveActorNamesService */
        $driveActorNamesService = DDDService::instance()->getService(DriveActorNamesService::class);
        return $driveActorNamesService;
    }

    protected function getDriveSpacesService(): DriveSpacesService
    {
        /** @var DriveSpacesService $driveSpacesService */
        $driveSpacesService = DDDService::instance()->getService(DriveSpacesService::class);
        return $driveSpacesService;
    }
}
