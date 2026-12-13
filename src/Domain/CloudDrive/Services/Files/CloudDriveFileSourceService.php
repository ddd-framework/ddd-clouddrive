<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Files;

use DDD\Domain\CloudDrive\Services\Content\DriveHostUrlsService;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveScopeGrant;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersion;
use DDD\Domain\CloudDrive\Entities\Content\DriveContentToken;
use DDD\Domain\CloudDrive\Services\DriveContentStreamsService;
use DDD\Domain\CloudDrive\Services\DriveVersionsService;
use DDD\Domain\CloudDrive\Services\DriveNodesService;
use DDD\Domain\CloudDrive\Services\DriveSpacesService;
use DDD\Domain\Common\Entities\Files\Sources\FileAudience;
use DDD\Domain\Common\Entities\MediaItems\AIImageKind;
use DDD\Domain\Common\Entities\Files\Sources\FileContent;
use DDD\Domain\Common\Entities\Files\Sources\FileFacts;
use DDD\Domain\Common\Entities\Files\Sources\FileFactsSet;
use DDD\Domain\Common\Entities\Files\Sources\FileFamily;
use DDD\Domain\Common\Entities\Files\Sources\FileImagePreview;
use DDD\Domain\Common\Entities\Files\Sources\FileReference;
use DDD\Domain\Common\Services\Files\FileSource;
use DDD\Domain\Common\Services\Files\ReadyImagePreviewFileSourceInterface;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;

/**
 * The drive as a file source: `drive/<nodeId>` names a file node, read as its current released version. A file
 * exists for a caller with the read right on its space; a folder, a trashed file and a file without a released
 * version (still in its scan, or refused by it) do not. Facts: C7 per id (at most 200) and B2 per space; the bytes:
 * D4 of the drive service ({@see DriveVersionsService::readVersionContent()}) after the same checks as a download; the client never reaches the store.
 * A picture's width, height and AI mark come from the node (measured by the service at the ingest), so a reader's pixel
 * cap refuses a huge picture before its bytes are read.
 *
 * Pictures: the READY derivatives of the file's current released version (THUMBNAIL, TILE, PREVIEW: WebP the service
 * rendered once, without metadata) are answered as ready pictures ({@see ReadyImagePreviewFileSourceInterface}), read
 * through E3 and the delivery as call class `preview` after the same checks as the bytes; while a derivative is pending
 * or absent the answer is null and Core renders the picture from the original.
 */
class CloudDriveFileSourceService extends Service implements FileSource, ReadyImagePreviewFileSourceInterface
{
    public const string SOURCE_NAME = 'drive';

    /** @var string[] Root folders whose files are a person's own data, unless `CloudDrive.settings.personalFolders` names some: none */
    public const array DEFAULT_PERSONAL_FOLDERS = [];

    /** @var int A ready picture larger than this is not read (the service's PREVIEW is about 150 KB) */
    public const int READY_PREVIEW_MAX_BYTES = 4194304;

    /**
     * @var int How long a browser may keep a ready picture: a derivative never changes for its version (Core's file
     * route caps it at its own maximum, one day by default, since its URL names the file, not the version)
     */
    public const int READY_PREVIEW_CACHE_SECONDS = 2592000;

    /** @var int Facts of at most this many files per call */
    public const int MAX_FACTS_PER_CALL = 200;

    public function getSourceName(): string
    {
        return self::SOURCE_NAME;
    }

    public function findFilesFacts(array $ids): FileFactsSet
    {
        $fileFactsSet = new FileFactsSet();
        $readableSpacesById = [];
        foreach (array_slice(array_values($ids), 0, static::MAX_FACTS_PER_CALL) as $id) {
            $driveNode = $this->findReadableFileNode((string)$id);
            if ($driveNode === null) {
                continue;
            }
            $driveSpaceId = (int)$driveNode->driveSpaceId;
            if (!array_key_exists($driveSpaceId, $readableSpacesById)) {
                $readableSpacesById[$driveSpaceId] = $this->getDriveSpacesService()->findSpaceWithRight($driveSpaceId, DriveScopeGrant::RIGHT_READ);
            }
            $driveSpace = $readableSpacesById[$driveSpaceId];
            if (!$driveSpace instanceof DriveSpace) {
                continue;
            }
            $fileFacts = $this->buildFileFacts($driveNode, $driveSpace);
            $fileFactsSet->add($fileFacts);
        }
        return $fileFactsSet;
    }

    public function readFileContent(string $id, int $maxBytes): FileContent
    {
        $driveNode = $this->requireReadableFileNode($id);
        $driveSpace = $this->requireReadableSpaceOfNode($driveNode, $id);
        // the checks of a download on the service (D4): read right, trash rule, a released version (never one waiting
        // for or refused by its scan), at most `$maxBytes`
        if ((int)$driveNode->currentVersionId === (int)($driveNode->latestVersionId ?? $driveNode->currentVersionId)
            && $driveNode->sizeBytes !== null && (int)$driveNode->sizeBytes > $maxBytes
        ) {
            throw new BadRequestException(sprintf('%s has %d bytes; at most %d are read here.', $driveNode->buildReference(), (int)$driveNode->sizeBytes, $maxBytes));
        }
        $currentVersion = $this->getDriveVersionsService()->findVersionsByIds([(int)$driveNode->currentVersionId])->first();
        $contentBytes = $currentVersion instanceof DriveFileVersion ? $this->getDriveVersionsService()->readVersionContent($driveNode, $currentVersion, $maxBytes) : null;
        if ($contentBytes === null) {
            throw new NotFoundException(sprintf('The released content of %s is not readable.', $driveNode->buildReference()));
        }
        if (strlen($contentBytes) > $maxBytes) {
            throw new BadRequestException(sprintf('%s is larger than %d bytes.', $driveNode->buildReference(), $maxBytes));
        }
        $fileFacts = $this->buildFileFacts($driveNode, $driveSpace);
        $fileFacts->sizeBytes = strlen($contentBytes);
        $fileFacts->sha256 = hash('sha256', $contentBytes);
        $fileFacts->family = FileFamily::fromContentType($fileFacts->contentType, $fileFacts->name);
        return FileContent::fromFactsAndContent($fileFacts, $contentBytes);
    }

    /**
     * The READY derivative of the file's current released version in a variant (THUMBNAIL, TILE, PREVIEW), with the
     * same read right and release checks as {@see readFileContent()}; null while it is pending or absent (Core renders
     * the picture instead). The version is the node's current one, so a new version never shows the old picture.
     */
    public function findReadyImagePreview(string $id, string $previewVariant, int $maxEdgePixels): ?FileImagePreview
    {
        if (!in_array($previewVariant, DriveContentToken::DERIVATIVE_KINDS, true)) {
            return null;
        }
        $driveNode = $this->requireReadableFileNode($id);
        $this->requireReadableSpaceOfNode($driveNode, $id);
        $derivativeBytes = $this->getDriveContentStreamsService()->readDerivativeContent(
            $driveNode,
            (int)$driveNode->currentVersionId,
            $previewVariant,
            static::READY_PREVIEW_MAX_BYTES
        );
        if ($derivativeBytes === null) {
            return null;
        }
        $fileImagePreview = new FileImagePreview();
        // type, width and height are measured from the bytes by Core's FileSourcesService
        $fileImagePreview->contentType = 'image/webp';
        $fileImagePreview->width = 0;
        $fileImagePreview->height = 0;
        $fileImagePreview->cacheMaxAgeSeconds = static::READY_PREVIEW_CACHE_SECONDS;
        $fileImagePreview->setContent($derivativeBytes);
        return $fileImagePreview;
    }

    /**
     * Who sees a file of the space at this path: a person's own data below a personal folder (wherever it lies, so
     * a copy of a copy stays personal), people outside the staff in a shared space, else the staff.
     */
    public function findAudienceOfPath(DriveSpace $driveSpace, string $path): string
    {
        $firstSegment = explode('/', trim($path, '/'))[0];
        if ($firstSegment !== '' && in_array($firstSegment, $this->getPersonalFolders(), true)) {
            return FileAudience::PERSONAL;
        }
        return $driveSpace->isShared() ? FileAudience::SHARED : FileAudience::INTERNAL;
    }

    /** @return string[] The root folders whose files are a person's own data */
    public function getPersonalFolders(): array
    {
        $personalFolders = Config::get('CloudDrive.settings.personalFolders');
        return is_array($personalFolders) ? array_values(array_map('strval', $personalFolders)) : static::DEFAULT_PERSONAL_FOLDERS;
    }

    /**
     * The live file node with a released version an id names
     *
     * @throws NotFoundException for anything else
     */
    protected function requireReadableFileNode(string $id): DriveNode
    {
        return $this->findReadableFileNode($id) ?? throw new NotFoundException(sprintf('%s/%s was not found.', self::SOURCE_NAME, $id));
    }

    /**
     * The node's space when the caller may read it
     *
     * @throws NotFoundException without the read right (the same answer as an unknown id)
     */
    protected function requireReadableSpaceOfNode(DriveNode $driveNode, string $id): DriveSpace
    {
        $driveSpace = $this->getDriveSpacesService()->findSpaceWithRight((int)$driveNode->driveSpaceId, DriveScopeGrant::RIGHT_READ);
        if (!$driveSpace instanceof DriveSpace) {
            throw new NotFoundException(sprintf('%s/%s was not found.', self::SOURCE_NAME, $id));
        }
        return $driveSpace;
    }

    /** The live file node an id names when it has a released version; null for anything else */
    protected function findReadableFileNode(string $id): ?DriveNode
    {
        if (preg_match('/^[1-9][0-9]{0,17}$/', $id) !== 1) {
            return null;
        }
        $driveNode = $this->getDriveNodesService()->findNodeDetails((int)$id)?->driveNode;
        if (!$driveNode instanceof DriveNode || !$driveNode->isFile() || $driveNode->isTrashed() || $driveNode->currentVersionId === null) {
            return null;
        }
        return $driveNode;
    }

    protected function buildFileFacts(DriveNode $driveNode, DriveSpace $driveSpace): FileFacts
    {
        $driveNodesService = $this->getDriveNodesService();
        $fileFacts = new FileFacts();
        $fileFacts->fileReference = new FileReference(self::SOURCE_NAME, (string)$driveNode->id);
        $fileFacts->name = (string)$driveNode->name;
        $fileFacts->contentType = $driveNode->contentType;
        $fileFacts->family = FileFamily::fromContentType($driveNode->contentType, (string)$driveNode->name);
        $fileFacts->sizeBytes = $driveNode->sizeBytes;
        $fileFacts->sha256 = $driveNode->sha256;
        // the picture facts the service measured from the newest version's bytes: they describe what is read only while
        // the newest version is the released one (a newer version waiting for its scan leaves them unknown); with width
        // and height Core's pixel cap refuses a huge picture before its bytes are read
        if (static::isNewestVersionShown($driveNode)) {
            $fileFacts->width = $driveNode->imageWidth ?? null;
            $fileFacts->height = $driveNode->imageHeight ?? null;
            $fileFacts->aiImageKind = AIImageKind::isKnownAIImageKind($driveNode->aiImageKind ?? null) ? $driveNode->aiImageKind : null;
        }
        $fileFacts->audience = $this->findAudienceOfPath($driveSpace, $driveNodesService->buildPath($driveNode));
        $fileFacts->isContentUntrusted = (bool)$driveNode->isContentUntrusted || $driveSpace->isShared();
        $fileFacts->containerLabel = $driveSpace->buildDisplayTitle();
        if ($this->getDriveHostUrlsService()->getAdminLinkTemplate() !== null) {
            $fileFacts->setOpenLinkIfSafe($this->getDriveHostUrlsService()->buildAdminLinkOfNode($driveNode, $driveNodesService->buildPath($driveNode)));
        }
        return $fileFacts;
    }

    /** True when the node's newest version is the released one it shows: the node's facts then describe the bytes read */
    public static function isNewestVersionShown(DriveNode $driveNode): bool
    {
        return $driveNode->currentVersionId !== null
            && (int)$driveNode->currentVersionId === (int)($driveNode->latestVersionId ?? $driveNode->currentVersionId);
    }

    protected function getDriveNodesService(): DriveNodesService
    {
        /** @var DriveNodesService $driveNodesService */
        $driveNodesService = DDDService::instance()->getService(DriveNodesService::class);
        return $driveNodesService;
    }

    protected function getDriveSpacesService(): DriveSpacesService
    {
        /** @var DriveSpacesService $driveSpacesService */
        $driveSpacesService = DDDService::instance()->getService(DriveSpacesService::class);
        return $driveSpacesService;
    }

    protected function getDriveVersionsService(): DriveVersionsService
    {
        /** @var DriveVersionsService $driveVersionsService */
        $driveVersionsService = DDDService::instance()->getService(DriveVersionsService::class);
        return $driveVersionsService;
    }

    protected function getDriveContentStreamsService(): DriveContentStreamsService
    {
        /** @var DriveContentStreamsService $driveContentStreamsService */
        $driveContentStreamsService = DDDService::instance()->getService(DriveContentStreamsService::class);
        return $driveContentStreamsService;
    }

    protected function getDriveHostUrlsService(): DriveHostUrlsService
    {
        /** @var DriveHostUrlsService $driveHostUrlsService */
        $driveHostUrlsService = DDDService::instance()->getService(DriveHostUrlsService::class);
        return $driveHostUrlsService;
    }
}
