<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Versions;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Infrastructure\Base\DateTime\DateTime;

/**
 * One version of a file as a version history draws it: number, size, comment, author, scan status of its blob, and
 * whether it is the one the file shows (`isCurrent`) or its newest (`isLatest`). `isRestorable`: its content is
 * released and can become the newest version again. `isTrashable`: the caller may put it in the trash on its own (null
 * from a drive service that cannot trash versions; false with `trashRefusalCode` for why not).
 */
class DriveFileVersionListItem extends ValueObject
{
    /** A version made by restoring an older one (parameter versionNumber) */
    public const string COMMENT_CODE_RESTORED_FROM_VERSION = 'RESTORED_FROM_VERSION';

    /** A file moved here from another space (parameter sourceSpaceDisplayName, staff only) */
    public const string COMMENT_CODE_TRANSFERRED_FROM_SPACE = 'TRANSFERRED_FROM_SPACE';

    /** A file the agent copied here from a workspace path (parameter sourcePath, staff only) */
    public const string COMMENT_CODE_COPIED_FROM_PATH = 'COPIED_FROM_PATH';

    /** The version the file shows: restore an older one first, or trash the file */
    public const string TRASH_REFUSAL_IS_CURRENT = 'VERSION_IS_CURRENT';

    /** The newest version (written, maybe still in its scan): it becomes current next */
    public const string TRASH_REFUSAL_IS_LATEST = 'VERSION_IS_LATEST';

    /**
     * Newer than the version the file shows but not its newest (written, still in its scan, an upload after it): it
     * becomes the current one when its scan releases it, so it never goes to the trash on its own
     */
    public const string TRASH_REFUSAL_IS_PENDING = 'VERSION_IS_PENDING';

    /** The caller may not change the file (no write right, the space is write-locked for the audience) */
    public const string TRASH_REFUSAL_NO_RIGHT = 'NO_WRITE_RIGHT';

    /** A transfer holds the file until it is finalized */
    public const string TRASH_REFUSAL_LOCKED = 'NODE_LOCKED_BY_TRANSFER';

    /** @var string[] Why a version cannot be put in the trash */
    public const array TRASH_REFUSAL_CODES = [
        self::TRASH_REFUSAL_IS_CURRENT,
        self::TRASH_REFUSAL_IS_LATEST,
        self::TRASH_REFUSAL_IS_PENDING,
        self::TRASH_REFUSAL_NO_RIGHT,
        self::TRASH_REFUSAL_LOCKED,
    ];

    /** @var string[] Every system note a version can carry */
    public const array COMMENT_CODES = [
        self::COMMENT_CODE_RESTORED_FROM_VERSION,
        self::COMMENT_CODE_TRANSFERRED_FROM_SPACE,
        self::COMMENT_CODE_COPIED_FROM_PATH,
    ];

    public int $id = 0;

    public int $driveNodeId = 0;

    public int $versionNumber = 0;

    public ?int $sizeBytes = null;

    public ?string $contentType = null;

    /** @var string|null Free text a person or the agent wrote; null when the version carries a system note ({@see $commentCode}) */
    public ?string $comment = null;

    /** @var string|null A system note the client renders in its own language ({@see COMMENT_CODES}); null for free text */
    public ?string $commentCode = null;

    /** @var DriveFileVersionCommentParameters|null The values of the system note */
    public ?DriveFileVersionCommentParameters $commentParameters = null;

    /** @var string|null UPLOAD, AGENT, COPY or MIGRATED */
    public ?string $origin = null;

    public ?string $authorPrincipalKey = null;

    /** @var string|null The author as the current audience sees them ({@see \DDD\Domain\CloudDrive\Services\DriveActorNamesService::buildActorDisplayName()}) */
    public ?string $authorName = null;

    /** @var string|null The account the author wrote the version for (a staff member signed in as another account); null otherwise (principal key `account:<id>`, `system:<job>`) */
    public ?string $onBehalfOfPrincipalKey = null;

    /** @var string|null That account's display name */
    public ?string $onBehalfOfName = null;

    public ?DateTime $createdAt = null;

    /** @var string|null {@see \DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob::SCAN_STATUSES} */
    public ?string $scanStatus = null;

    /**
     * @var string|null The scanner's finding (a signature name) or why the scan could not run; a multi-tenant drive
     *     service sends no finding (only the outcome in {@see $scanStatus}), so a reader never relies on it
     */
    public ?string $scanDetail = null;

    public bool $isCurrent = false;

    public bool $isLatest = false;

    public bool $isRestorable = false;

    /** @var bool|null The caller may put this version in the trash; null when the drive service cannot trash versions */
    public ?bool $isTrashable = null;

    /** @var string|null Why not ({@see TRASH_REFUSAL_CODES}); null when it is trashable or the service cannot tell */
    public ?string $trashRefusalCode = null;

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic((string)$this->id);
    }
}
