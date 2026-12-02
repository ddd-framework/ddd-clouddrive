<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\WorkingCopies;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Infrastructure\Base\DateTime\DateTime;

/**
 * One file of a working copy as the runner keeps it: its path, node, base version and content hash; with a saved
 * change its kind and staged blob, after a commit that left it out the conflict. A pull marks a file the drive
 * trashed or moved away as removed.
 */
class DriveWorkingCopyFile extends ValueObject
{
    public string $path = '';

    public ?string $previousPath = null;

    public ?int $driveNodeId = null;

    public ?int $versionId = null;

    public ?int $versionNumber = null;

    /**
     * @var int|null A committed file: the version that was the file's newest before the commit (the version a new one
     * replaced, the last version of a trashed file); null for a new file, a move without new content and a commit
     * that wrote no version
     */
    public ?int $previousVersionId = null;

    /** @var string|null A committed file: the conversation key its saved change carried */
    public ?string $conversationKey = null;

    public ?string $sha256 = null;

    public ?int $sizeBytes = null;

    public ?string $contentType = null;

    /** @var int|null The blob that holds the content: the version's (released or pending) or the staged one */
    public ?int $driveBlobId = null;

    /** @var string|null The saved change (ADDED, MODIFIED, DELETED, MOVED); null = clean */
    public ?string $changeKind = null;

    public ?int $stagedDriveBlobId = null;

    /** @var string|null The state of the blob behind the file: the staged blob's, else the one of `driveBlobId` ({@see \DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob} STATE_*) */
    public ?string $blobState = null;

    /** @var string|null Why the blob is in its state (`SCAN_INFECTED`, `TYPE_POLICY` …) */
    public ?string $blobStateReasonCode = null;

    /** @var DateTime|null When that blob was created (a scan stuck for long is reported) */
    public ?DateTime $blobCreatedAt = null;

    public ?string $conflictReason = null;

    public ?int $conflictVersionId = null;

    /** @var bool A pull: the file is gone from the drive (trashed, moved away) */
    public bool $isRemoved = false;

    /** @var bool A system-folder file (`work/`): never listed without `--all` */
    public bool $isSystem = false;

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic($this->path);
    }

    public function buildStatusLine(): string
    {
        $lineParts = [$this->path];
        if ($this->changeKind !== null) {
            $lineParts[] = match ($this->changeKind) {
                DriveWorkingCopyEntry::CHANGE_ADDED => 'new, uncommitted',
                DriveWorkingCopyEntry::CHANGE_DELETED => 'deleted, uncommitted',
                DriveWorkingCopyEntry::CHANGE_MOVED => 'moved from ' . $this->previousPath . ', uncommitted',
                default => 'changed, uncommitted',
            };
        }
        if ($this->conflictReason !== null) {
            $lineParts[] = 'CONFLICT: ' . $this->conflictReason;
        }
        return implode(' · ', $lineParts);
    }
}
