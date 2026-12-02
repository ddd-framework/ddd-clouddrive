<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\Fakes;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersion;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersions;
use DDD\Domain\CloudDrive\Services\DriveVersionsService;
use DDD\Infrastructure\Exceptions\NotFoundException;
use ReflectionClass;

/** Versions with their released contents in memory; a version without a content is one the drive does not release */
class ScriptedContentDriveVersionsService extends DriveVersionsService
{
    /** @var DriveFileVersion[] by id */
    public array $versionsById = [];

    /** @var string[] the released content by version id */
    public array $releasedContentsByVersionId = [];

    /** @var int[] every version whose content was read, in order */
    public array $contentReads = [];

    public function __construct()
    {
    }

    public function addVersion(int $driveFileVersionId, int $driveNodeId, string $content, ?string $contentType, bool $isReleased = true): DriveFileVersion
    {
        /** @var DriveFileVersion $driveFileVersion */
        $driveFileVersion = (new ReflectionClass(DriveFileVersion::class))->newInstanceWithoutConstructor();
        $driveFileVersion->id = $driveFileVersionId;
        $driveFileVersion->driveNodeId = $driveNodeId;
        $driveFileVersion->sha256 = hash('sha256', $content);
        $driveFileVersion->sizeBytes = strlen($content);
        $driveFileVersion->contentType = $contentType;
        $this->versionsById[$driveFileVersionId] = $driveFileVersion;
        if ($isReleased) {
            $this->releasedContentsByVersionId[$driveFileVersionId] = $content;
        }
        return $driveFileVersion;
    }

    public function find(string|int|null $entityId, bool $useEntityRegistrCache = true): ?DriveFileVersion
    {
        return $this->versionsById[(int)$entityId] ?? null;
    }

    /** @param int[] $driveFileVersionIds */
    public function findVersionsByIds(array $driveFileVersionIds, ?int $driveSpaceId = null): DriveFileVersions
    {
        $driveFileVersions = new DriveFileVersions();
        foreach ($driveFileVersionIds as $driveFileVersionId) {
            if (isset($this->versionsById[(int)$driveFileVersionId])) {
                $driveFileVersions->add($this->versionsById[(int)$driveFileVersionId]);
            }
        }
        return $driveFileVersions;
    }

    public function readVersionContent(DriveNode|int $driveNode, DriveFileVersion|int|null $driveFileVersion, int $maxBytes, bool $recordsAgentRead = false): ?string
    {
        $driveFileVersionId = $driveFileVersion instanceof DriveFileVersion ? (int)$driveFileVersion->id : (int)$driveFileVersion;
        $this->contentReads[] = $driveFileVersionId;
        if (!isset($this->releasedContentsByVersionId[$driveFileVersionId])) {
            throw new NotFoundException('The content of this version is not released.');
        }
        $content = $this->releasedContentsByVersionId[$driveFileVersionId];
        return strlen($content) > $maxBytes ? null : $content;
    }
}
