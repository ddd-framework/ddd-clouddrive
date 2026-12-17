<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Versions;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient;

/**
 * The fields of a write a caller may name (decision 6; the `fileWrite` part of F5 and F7). Author and on-behalf come
 * from the call context only; `copiedFromNodeId` / `copiedFromVersionId` are honoured only in SYSTEM (F7 sets them from
 * its source itself).
 */
class DriveFileWriteFields extends ValueObject
{
    public ?string $origin = null;

    public ?bool $isContentUntrusted = null;

    public ?string $conversationKey = null;

    public ?int $copiedFromNodeId = null;

    public ?int $copiedFromVersionId = null;

    public ?string $workingCopyKey = null;

    public bool $ignoresExpectedVersion = false;

    /** @var bool The ingest of the version is a bulk ingest (`drive_ingest_bulk`) */
    public bool $isBulk = false;

    public ?string $importSourceName = null;

    public ?string $importSourceReference = null;

    public ?int $importAgentConnectionId = null;

    public ?string $importProvider = null;

    /**
     * @var int|null F5 `providerMalwareScanMaxBytes` (a field of the request beside `fileWrite`, never inside it):
     *     {@see DriveFileWrite::$providerMalwareScanMaxBytes}
     */
    public ?int $providerMalwareScanMaxBytes = null;

    /** The caller-settable fields of a {@see DriveFileWrite} (blob, author, comment and base travel elsewhere) */
    public static function fromFileWrite(DriveFileWrite $driveFileWrite): static
    {
        $driveFileWriteFields = new static();
        $driveFileWriteFields->origin = $driveFileWrite->origin;
        $driveFileWriteFields->isContentUntrusted = $driveFileWrite->isContentUntrusted;
        $driveFileWriteFields->conversationKey = $driveFileWrite->conversationKey;
        $driveFileWriteFields->copiedFromNodeId = $driveFileWrite->copiedFromNodeId;
        $driveFileWriteFields->copiedFromVersionId = $driveFileWrite->copiedFromVersionId;
        $driveFileWriteFields->workingCopyKey = $driveFileWrite->workingCopyKey;
        $driveFileWriteFields->ignoresExpectedVersion = $driveFileWrite->ignoresExpectedVersion;
        $driveFileWriteFields->isBulk = $driveFileWrite->isBulk;
        $driveFileWriteFields->importSourceName = $driveFileWrite->importSourceName;
        $driveFileWriteFields->importSourceReference = $driveFileWrite->importSourceReference;
        $driveFileWriteFields->importAgentConnectionId = $driveFileWrite->importAgentConnectionId;
        $driveFileWriteFields->importProvider = $driveFileWrite->importProvider;
        $driveFileWriteFields->providerMalwareScanMaxBytes = $driveFileWrite->providerMalwareScanMaxBytes;
        return $driveFileWriteFields;
    }

    /**
     * @return array<string, mixed> the JSON object of a request (`fileWrite`), unset fields left out;
     *     `providerMalwareScanMaxBytes` travels beside it ({@see \DDD\Domain\CloudDrive\Services\DriveVersionsService::completeUploadIntoFile()})
     */
    public function toRequestArray(): array
    {
        $requestArray = [
            'origin' => $this->origin,
            'isContentUntrusted' => $this->isContentUntrusted,
            'conversationKey' => $this->conversationKey,
            'copiedFromNodeId' => $this->copiedFromNodeId,
            'copiedFromVersionId' => $this->copiedFromVersionId,
            'workingCopyKey' => $this->workingCopyKey,
            'ignoresExpectedVersion' => $this->ignoresExpectedVersion,
            'isBulk' => $this->isBulk,
            'importSourceName' => $this->importSourceName,
            'importSourceReference' => $this->importSourceReference,
            'importAgentConnectionId' => $this->importAgentConnectionId,
            'importProvider' => $this->importProvider,
        ];
        return DriveServiceClient::removeNullValues($requestArray);
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic(md5((string)json_encode([$this->origin, $this->workingCopyKey, $this->conversationKey])));
    }
}
