<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Versions;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;

/**
 * One write of a file: the blob with the new content and the version's facts. `expectedLatestVersionId` is the base
 * of a compare and swap: the node's write head must still be this version (null: the file must not exist yet);
 * `ignoresExpectedVersion` writes on top of whatever is there ("mine").
 */
class DriveFileWrite extends ValueObject
{
    public int $driveBlobId = 0;

    public ?string $comment = null;

    public string $origin = DriveNode::ORIGIN_UPLOAD;

    public bool $isContentUntrusted = false;

    public ?int $expectedLatestVersionId = null;

    public bool $ignoresExpectedVersion = false;

    public ?string $authorPrincipalKey = null;

    public ?string $onBehalfOfPrincipalKey = null;

    /** @var bool The ingest of the written version is a bulk ingest (the browser sink's downloads) */
    public bool $isBulk = false;

    public ?string $conversationKey = null;

    public ?string $workingCopyKey = null;

    public ?int $copiedFromNodeId = null;

    public ?int $copiedFromVersionId = null;

    /** @var string|null Import: the file source the content came from ({@see DriveFileVersion::$importSourceName}) */
    public ?string $importSourceName = null;

    /** @var string|null Import: the file's id in that source ({@see DriveFileVersion::$importSourceReference}) */
    public ?string $importSourceReference = null;

    /** @var int|null Import from a connected drive: the connection (snapshot) */
    public ?int $importAgentConnectionId = null;

    /** @var string|null Import from a connected drive: the provider (snapshot) */
    public ?string $importProvider = null;

    /**
     * @var int|null A copy from a connected drive whose provider checks files for malware itself, up to this many bytes
     *     (the provider adapter's declaration, capped by the service's limit): sent as F5 `providerMalwareScanMaxBytes`,
     *     the drive service releases the copy on the provider's verdict when it fits; null = scanned as every write
     */
    public ?int $providerMalwareScanMaxBytes = null;
}
