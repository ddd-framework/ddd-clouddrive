<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\Fakes;

use DDD\Domain\Base\Entities\Entity;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersion;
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

    public function find(string|int|null $entityId, bool $useEntityRegistrCache = true): ?Entity
    {
        return $this->versionsById[(int)$entityId] ?? null;
    }

    public function readVersionContent(DriveNode $driveNode, DriveFileVersion $driveFileVersion, int $maxBytes): ?string
    {
        $this->contentReads[] = (int)$driveFileVersion->id;
        if (!isset($this->releasedContentsByVersionId[(int)$driveFileVersion->id])) {
            throw new NotFoundException('The content of this version is not released.');
        }
        $content = $this->releasedContentsByVersionId[(int)$driveFileVersion->id];
        return strlen($content) > $maxBytes ? null : $content;
    }
}
