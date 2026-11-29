<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\AI;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDriveFindRequest;
use DDD\Domain\AI\Entities\Drives\AgentDriveFindResult;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Entities\Drives\AgentDrivePath;
use DDD\Domain\AI\Services\Drives\AgentDriveFileFinder;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveFileFamily;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListQuery;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAgentStoreService;
use DDD\Domain\CloudDrive\Services\DriveNodesService;
use DDD\Domain\CloudDrive\Services\DriveSpacesService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;

/**
 * `findFiles` in the mounts of the drive store: a space of ours through the node search
 * ({@see DriveNodesService::findNodesByListQuery()}: name, family, change date, below a folder, offset pages), an
 * external mount through {@see ExternalDriveAgentStoreService::findFiles()} (the provider's name and content search
 * inside the space's root).
 */
class CloudDriveAgentDriveFileFinderService extends Service implements AgentDriveFileFinder
{
    /** @var array<string, string> A findFiles kind → the file family of our drive */
    public const array FAMILIES_BY_KIND = [
        AgentDriveFindRequest::KIND_PDF => DriveFileFamily::FAMILY_PDF,
        AgentDriveFindRequest::KIND_DOCUMENT => DriveFileFamily::FAMILY_DOCUMENT,
        AgentDriveFindRequest::KIND_SPREADSHEET => DriveFileFamily::FAMILY_SPREADSHEET,
        AgentDriveFindRequest::KIND_PRESENTATION => DriveFileFamily::FAMILY_PRESENTATION,
        AgentDriveFindRequest::KIND_IMAGE => DriveFileFamily::FAMILY_IMAGE,
        AgentDriveFindRequest::KIND_TEXT => DriveFileFamily::FAMILY_TEXT,
    ];

    /** @var string[] Kinds no space of ours holds (native documents of a provider) */
    public const array PROVIDER_ONLY_KINDS = [AgentDriveFindRequest::KIND_GOOGLE_DOC, AgentDriveFindRequest::KIND_GOOGLE_SHEET, AgentDriveFindRequest::KIND_GOOGLE_SLIDES];

    public function getStoreName(): string
    {
        return CloudDriveAgentDriveStoreService::STORE_NAME;
    }

    /** A space of ours (its key is its id) or an external mount */
    public function searchesMount(AgentDriveMount $agentDriveMount): bool
    {
        return ExternalDriveAgentStoreService::isExternalMount($agentDriveMount) || ctype_digit($agentDriveMount->spaceKey);
    }

    public function findFiles(AgentToolCallProvenance $callProvenance, AgentDriveMount $agentDriveMount, AgentDriveFindRequest $agentDriveFindRequest): AgentDriveFindResult
    {
        if (ExternalDriveAgentStoreService::isExternalMount($agentDriveMount)) {
            /** @var ExternalDriveAgentStoreService $externalDriveAgentStoreService */
            $externalDriveAgentStoreService = DDDService::instance()->getService(ExternalDriveAgentStoreService::class);
            return $externalDriveAgentStoreService->findFiles($callProvenance, $agentDriveMount, $agentDriveFindRequest);
        }
        $agentDriveFindResult = new AgentDriveFindResult();
        $agentDriveFindResult->agentDriveMount = $agentDriveMount;
        $agentDriveFindResult->placeLine = $agentDriveMount->isOwnDrive
            ? 'own drive' . ($agentDriveMount->title !== '' ? ' · ' . $agentDriveMount->title : '')
            : rtrim($agentDriveMount->getPathPrefix(), '/') . ' · ' . $agentDriveMount->title . ($agentDriveMount->audienceDescription !== null ? ' · ' . $agentDriveMount->audienceDescription : '');
        $requestedKinds = $agentDriveFindRequest->kinds;
        if ($requestedKinds !== [] && array_diff($requestedKinds, static::PROVIDER_ONLY_KINDS) === []) {
            // only native documents of a provider asked: none lie here
            return $agentDriveFindResult;
        }
        $driveSpace = $this->requireSpace((int)$agentDriveMount->spaceKey);
        $driveNodeListQuery = new DriveNodeListQuery();
        $driveNodeListQuery->isRecursive = true;
        $driveNodeListQuery->nameQuery = $agentDriveFindRequest->query !== '' ? $agentDriveFindRequest->query : null;
        $driveNodeListQuery->modifiedFrom = $agentDriveFindRequest->changedSince;
        $driveNodeListQuery->modifiedTo = $agentDriveFindRequest->changedUntil;
        $driveNodeListQuery->minSizeBytes = $agentDriveFindRequest->minSizeBytes;
        $driveNodeListQuery->maxSizeBytes = $agentDriveFindRequest->maxSizeBytes;
        $driveNodeListQuery->tags = $agentDriveFindRequest->tags;
        $driveNodeListQuery->limit = max(1, $agentDriveFindRequest->limit);
        $familyKinds = array_values(array_intersect($requestedKinds, array_keys(static::FAMILIES_BY_KIND)));
        if (count($familyKinds) === 1 && count($requestedKinds) === 1) {
            $driveNodeListQuery->family = static::FAMILIES_BY_KIND[$familyKinds[0]];
        }
        if ($agentDriveFindRequest->pathInMount !== '') {
            $driveNodeListQuery->belowFolderNodeId = (int)$this->requireFolder($driveSpace, $agentDriveMount, $agentDriveFindRequest->pathInMount)->id;
        }
        $offset = $agentDriveFindRequest->continuation !== null && ctype_digit($agentDriveFindRequest->continuation) ? (int)$agentDriveFindRequest->continuation : 0;
        $driveNodeListQuery->offset = $offset;
        $driveNodesService = $this->getDriveNodesService();
        $foundNodes = $driveNodesService->findNodesByListQuery($driveSpace, $driveNodeListQuery);
        /** @var CloudDriveAgentDriveStoreService $cloudDriveAgentDriveStoreService */
        $cloudDriveAgentDriveStoreService = DDDService::instance()->getService(CloudDriveAgentDriveStoreService::class);
        foreach ($foundNodes->getElements() as $foundNode) {
            if ($driveNodeListQuery->family === null && !static::matchesKinds($foundNode, $requestedKinds)) {
                continue;
            }
            $agentDriveFile = $cloudDriveAgentDriveStoreService->buildAgentDriveFile($agentDriveMount, $foundNode);
            $agentDriveFindResult->agentDriveFiles->add($agentDriveFile);
        }
        if ($foundNodes->count() >= $driveNodeListQuery->limit) {
            $agentDriveFindResult->continuation = (string)($offset + $driveNodeListQuery->limit);
        }
        return $agentDriveFindResult;
    }

    /**
     * Whether a node is of one of the kinds (empty = every kind): FILE every file, FOLDER every folder, a family kind
     * the files of that family.
     *
     * @param string[] $kinds
     */
    public static function matchesKinds(DriveNode $driveNode, array $kinds): bool
    {
        if ($kinds === []) {
            return true;
        }
        foreach ($kinds as $kind) {
            if ($kind === AgentDriveFindRequest::KIND_FOLDER && $driveNode->isFolder()) {
                return true;
            }
            if ($kind === AgentDriveFindRequest::KIND_FILE && $driveNode->isFile()) {
                return true;
            }
            if (isset(static::FAMILIES_BY_KIND[$kind]) && $driveNode->isFile()
                && DriveFileFamily::findFamily($driveNode->contentType, (string)$driveNode->name) === static::FAMILIES_BY_KIND[$kind]) {
                return true;
            }
        }
        return false;
    }

    /** @throws NotFoundException */
    protected function requireSpace(int $driveSpaceId): DriveSpace
    {
        /** @var DriveSpacesService $driveSpacesService */
        $driveSpacesService = DDDService::instance()->getService(DriveSpacesService::class);
        // the mount is the call's: its store decided the reach when it mounted the space
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            $driveSpace = $driveSpacesService->find($driveSpaceId, false);
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        if (!$driveSpace instanceof DriveSpace) {
            throw new NotFoundException('This drive space no longer exists.');
        }
        return $driveSpace;
    }

    /** @throws BadRequestException|NotFoundException */
    protected function requireFolder(DriveSpace $driveSpace, AgentDriveMount $agentDriveMount, string $pathInMount): DriveNode
    {
        $agentDrivePath = new AgentDrivePath();
        $agentDrivePath->agentDriveMount = $agentDriveMount;
        if (str_starts_with($pathInMount, AgentDrivePath::REFERENCE_PREFIX)) {
            $agentDrivePath->reference = $pathInMount;
        } else {
            $agentDrivePath->pathInMount = $pathInMount;
        }
        /** @var CloudDriveAgentDriveStoreService $cloudDriveAgentDriveStoreService */
        $cloudDriveAgentDriveStoreService = DDDService::instance()->getService(CloudDriveAgentDriveStoreService::class);
        $driveNode = $cloudDriveAgentDriveStoreService->findNodeOfPath($driveSpace, $agentDrivePath);
        if ($driveNode === null || (int)$driveNode->driveSpaceId !== (int)$driveSpace->id) {
            throw new NotFoundException(sprintf('"%s" is no folder of this drive.', $pathInMount));
        }
        if (!$driveNode->isFolder()) {
            throw new BadRequestException(sprintf('"%s" is a file; `in` names a folder.', $pathInMount));
        }
        return $driveNode;
    }

    protected function getDriveNodesService(): DriveNodesService
    {
        /** @var DriveNodesService $driveNodesService */
        $driveNodesService = DDDService::instance()->getService(DriveNodesService::class);
        return $driveNodesService;
    }
}
