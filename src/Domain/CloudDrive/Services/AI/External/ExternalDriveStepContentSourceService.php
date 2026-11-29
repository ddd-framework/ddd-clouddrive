<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\AI\External;

use DDD\Domain\AI\Exceptions\Connections\AgentConnectionRefusedException;
use DDD\Domain\AI\Libs\Connections\AgentConnectionStepContent;
use DDD\Domain\AI\Listeners\Connections\AgentConnectionStepContentSource;
use DDD\Domain\AI\Services\Connections\AgentConnectionOperation;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\DriveBlobsService;
use DDD\Domain\CloudDrive\Services\DriveSpacesService;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use GuzzleHttp\Psr7\Utils;

/**
 * The bytes of an upload or a content replacement of a drive step whose `contentReference` is `driveBlob/<id>`
 * ({@see AgentConnectionStepContentSource}, registered by its tag). It opens only a blob that is RELEASED (the intake
 * passed: type policy, malware scan) and that belongs to an EXTERNAL space bound to the connection of the operation:
 * a blob of one of our own spaces, of another connection's space, or one that waits for or failed its scan is
 * refused. The bytes are streamed from the store into a temporary stream (in memory up to
 * {@see SPOOL_MEMORY_BYTES}, a temporary file beyond), never read as one string.
 */
class ExternalDriveStepContentSourceService extends Service implements AgentConnectionStepContentSource
{
    public const string REFERENCE_PREFIX = 'driveBlob/';

    public const int SPOOL_MEMORY_BYTES = 2097152;

    public const int CHUNK_BYTES = 1048576;

    public static function buildContentReference(DriveBlob $driveBlob): string
    {
        return static::REFERENCE_PREFIX . (int)$driveBlob->id;
    }

    public function supportsStepContentReference(string $contentReference): bool
    {
        return preg_match('/^driveBlob\/[1-9]\d*$/', $contentReference) === 1;
    }

    /**
     * @throws AgentConnectionRefusedException
     * @throws InternalErrorException
     */
    public function openStepContent(string $contentReference, AgentConnectionOperation $agentConnectionOperation): AgentConnectionStepContent
    {
        if (!$this->supportsStepContentReference($contentReference)) {
            throw new AgentConnectionRefusedException('This content reference names no stored upload.');
        }
        $driveBlob = $this->findBlob((int)substr($contentReference, strlen(static::REFERENCE_PREFIX)));
        if ($driveBlob === null) {
            throw new AgentConnectionRefusedException('The content to upload no longer exists.');
        }
        if (!$driveBlob->isReadableByPeople()) {
            throw new AgentConnectionRefusedException('The content to upload is not released (it waits for its scan or was refused by it).');
        }
        $driveSpace = $this->findSpace((int)$driveBlob->driveSpaceId);
        $driveExternalSpace = $driveSpace !== null && $driveSpace->isExternal() ? $this->getSpacesService()->findBindingOfSpace((int)$driveSpace->id) : null;
        if ($driveExternalSpace === null || (int)$driveExternalSpace->agentConnectionId !== (int)$agentConnectionOperation->agentConnection->id) {
            throw new AgentConnectionRefusedException('The content to upload does not belong to a drive of this connection.');
        }
        $stream = fopen('php://temp/maxmemory:' . static::SPOOL_MEMORY_BYTES, 'w+b');
        if ($stream === false) {
            throw new InternalErrorException('No temporary stream for the content to upload.');
        }
        $chunks = $this->getDriveBlobsService()->getStreamingObjectStorage()->readObjectChunks((string)$driveBlob->storageKey, null, static::CHUNK_BYTES);
        if ($chunks === null) {
            fclose($stream);
            throw new AgentConnectionRefusedException('The stored content to upload is missing.');
        }
        $sizeBytes = 0;
        foreach ($chunks as $chunk) {
            $sizeBytes += strlen($chunk);
            fwrite($stream, $chunk);
        }
        rewind($stream);
        return new AgentConnectionStepContent(Utils::streamFor($stream), $sizeBytes, (string)($driveBlob->contentType ?? 'application/octet-stream'));
    }

    /*
     * Blobs and spaces of kind externalDrive are system rows the drive's rights never grant: read with the rights
     * switched off; what is opened is decided by the checks above and by the gate that runs the step.
     */

    protected function findBlob(int $driveBlobId): ?DriveBlob
    {
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            $driveBlob = $this->getDriveBlobsService()->find($driveBlobId, false);
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        return $driveBlob instanceof DriveBlob ? $driveBlob : null;
    }

    protected function findSpace(int $driveSpaceId): ?DriveSpace
    {
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            /** @var DriveSpacesService $driveSpacesService */
            $driveSpacesService = DDDService::instance()->getService(DriveSpacesService::class);
            $driveSpace = $driveSpacesService->find($driveSpaceId, false);
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        return $driveSpace instanceof DriveSpace ? $driveSpace : null;
    }

    protected function getSpacesService(): ExternalDriveSpacesService
    {
        /** @var ExternalDriveSpacesService $externalDriveSpacesService */
        $externalDriveSpacesService = DDDService::instance()->getService(ExternalDriveSpacesService::class);
        return $externalDriveSpacesService;
    }

    protected function getDriveBlobsService(): DriveBlobsService
    {
        /** @var DriveBlobsService $driveBlobsService */
        $driveBlobsService = DDDService::instance()->getService(DriveBlobsService::class);
        return $driveBlobsService;
    }
}
