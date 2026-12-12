<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Blobs;

use DDD\Domain\Base\Entities\ChangeHistory\ChangeHistoryTrait;
use DDD\Domain\Base\Entities\Entity;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Entities\QueryOptions\QueryOptionsTrait;
use DDD\Domain\Base\Repo\DB\Database\DatabaseColumn;
use DDD\Domain\Base\Repo\DB\Database\DatabaseIndex;
use DDD\Domain\CloudDrive\Repo\Remote\DriveRemoteRepo;
use DDD\Domain\CloudDrive\Repo\Remote\Blobs\RemoteDriveBlob;
use DDD\Domain\CloudDrive\Services\DriveBlobsService;
use DDD\Domain\Common\Entities\MediaItems\AIImageKind;
use DDD\Infrastructure\Base\DateTime\DateTime;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotNull;

/**
 * The bytes of one or more versions of a space: one object in the store under a key of its own, written once and never
 * overwritten. Its state says what may read it: UPLOADING (the bytes are on their way), STAGED (held by a working copy,
 * not yet a version), PENDING (a version waits for its scan), RELEASED (people may read it), BLOCKED (the scan
 * found malware), SCAN_FAILED (the scanner could not run; scanned again by the maintenance), FAILED, PURGING (the sweep removes it). Equal content of one space shares a released blob.
 */
#[LazyLoadRepo(DriveRemoteRepo::TYPE, RemoteDriveBlob::class, isDefault: true)]
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_UNIQUE, indexColumns: ['storageKey'])]
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_INDEX, indexColumns: ['driveSpaceId', 'sha256'])]
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_INDEX, indexColumns: ['state', 'expiresAt'])]
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_INDEX, indexColumns: ['driveSpaceId', 'idempotencyKey'])]
class DriveBlob extends Entity
{
    use ChangeHistoryTrait, QueryOptionsTrait;

    public const string SERVICE_NAME = DriveBlobsService::class;

    public const string STATE_UPLOADING = 'UPLOADING';
    public const string STATE_STAGED = 'STAGED';
    public const string STATE_PENDING = 'PENDING';
    public const string STATE_RELEASED = 'RELEASED';
    public const string STATE_BLOCKED = 'BLOCKED';
    /** @var string The scanner could not run: not readable by people, scanned again by the maintenance */
    public const string STATE_SCAN_FAILED = 'SCAN_FAILED';
    public const string STATE_FAILED = 'FAILED';
    public const string STATE_PURGING = 'PURGING';
    public const array STATES = [
        self::STATE_UPLOADING, self::STATE_STAGED, self::STATE_PENDING, self::STATE_RELEASED,
        self::STATE_BLOCKED, self::STATE_SCAN_FAILED, self::STATE_FAILED, self::STATE_PURGING,
    ];

    /** The scan status a file manager shows ({@see findScanStatus()}) */
    public const string SCAN_STATUS_UPLOADING = 'UPLOADING';
    public const string SCAN_STATUS_PENDING = 'PENDING';
    public const string SCAN_STATUS_CLEAN = 'CLEAN';
    public const string SCAN_STATUS_INFECTED = 'INFECTED';
    public const string SCAN_STATUS_FAILED = 'FAILED';
    public const string SCAN_STATUS_PURGING = 'PURGING';
    /**
     * Refused by the space's type policy (the bytes do not fit the name, a program …), or too large for the malware
     * scan ({@see isBlockedByScanLimit()}): blocked, but not by a finding
     */
    public const string SCAN_STATUS_BLOCKED = 'BLOCKED';

    /** The start of the readable state reason of a scan that hit the scanner's time limit ({@see STATE_REASON_CODE_SCAN_TIME_LIMIT}) */
    public const string STATE_REASON_SCAN_TIME_LIMIT_PREFIX = 'scan time limit: ';

    /** The start of the readable state reason of a blob above the scanner's limit ({@see buildScanLimitReason()}) */
    public const string STATE_REASON_SCAN_LIMIT_PREFIX = 'scan limit: ';

    /** Blocked by a finding of the malware scan */
    public const string STATE_REASON_CODE_SCAN_INFECTED = 'SCAN_INFECTED';
    /** Above the scanner's limit: stored, not checked, nobody can read it; scanned again once the limit allows its size */
    public const string STATE_REASON_CODE_SCAN_TOO_LARGE = 'SCAN_TOO_LARGE';
    /** Not checked yet: the worker had not enough local room for the file and the scan; tried again by the maintenance */
    public const string STATE_REASON_CODE_SCAN_NO_LOCAL_ROOM = 'SCAN_NO_LOCAL_ROOM';
    /** The scan could not run (scanner missing, no signatures, timeout); tried again by the maintenance */
    public const string STATE_REASON_CODE_SCAN_FAILED = 'SCAN_FAILED';
    /**
     * Not checked yet: the scan ran longer than the scanner's time limit (clamd MaxScanTime, finding
     * `Heuristics.Limits.Exceeded.MaxScanTime`). Not a size limit and not a finding: the blob waits in SCAN_FAILED and
     * the maintenance scans it again
     */
    public const string STATE_REASON_CODE_SCAN_TIME_LIMIT = 'SCAN_TIME_LIMIT';
    /** Refused by the space's type policy */
    public const string STATE_REASON_CODE_TYPE_POLICY = 'TYPE_POLICY';
    /** The object is missing in the store */
    public const string STATE_REASON_CODE_STORE_OBJECT_MISSING = 'STORE_OBJECT_MISSING';
    /** The stored bytes do not match the announced SHA-256 */
    public const string STATE_REASON_CODE_CONTENT_MISMATCH = 'CONTENT_MISMATCH';
    public const array STATE_REASON_CODES = [
        self::STATE_REASON_CODE_SCAN_INFECTED, self::STATE_REASON_CODE_SCAN_TOO_LARGE, self::STATE_REASON_CODE_SCAN_NO_LOCAL_ROOM,
        self::STATE_REASON_CODE_SCAN_FAILED, self::STATE_REASON_CODE_TYPE_POLICY, self::STATE_REASON_CODE_STORE_OBJECT_MISSING,
        self::STATE_REASON_CODE_CONTENT_MISMATCH, self::STATE_REASON_CODE_SCAN_TIME_LIMIT,
    ];

    /**
     * @var string[] The readable reason of each state reason code, for an answer without a reason text: a multi-tenant
     *     drive service sends only the scan's outcome (the code), never the scanner's finding or its own words
     */
    public const array STATE_REASON_TEXTS_BY_CODE = [
        self::STATE_REASON_CODE_SCAN_INFECTED => 'malware found by the scan',
        self::STATE_REASON_CODE_SCAN_TOO_LARGE => 'too large for the malware scan',
        self::STATE_REASON_CODE_SCAN_NO_LOCAL_ROOM => 'not scanned yet (no local room for the scan)',
        self::STATE_REASON_CODE_SCAN_FAILED => 'the malware scan could not run',
        self::STATE_REASON_CODE_SCAN_TIME_LIMIT => 'the malware scan ran past its time limit',
        self::STATE_REASON_CODE_TYPE_POLICY => 'refused by the type policy of the space',
        self::STATE_REASON_CODE_STORE_OBJECT_MISSING => 'the stored object is missing',
        self::STATE_REASON_CODE_CONTENT_MISMATCH => 'the stored bytes do not match their SHA-256',
    ];

    /** The start of the state reason of a blob the type policy refused */
    public const string STATE_REASON_TYPE_POLICY_PREFIX = 'type policy: ';

    /** The start of the state reason of a scan that could not run (rc.1 stored such blobs BLOCKED; the maintenance repairs them) */
    public const string STATE_REASON_SCAN_FAILED_PREFIX = 'scan failed';
    public const array SCAN_STATUSES = [
        self::SCAN_STATUS_UPLOADING, self::SCAN_STATUS_PENDING, self::SCAN_STATUS_CLEAN, self::SCAN_STATUS_INFECTED,
        self::SCAN_STATUS_FAILED, self::SCAN_STATUS_PURGING, self::SCAN_STATUS_BLOCKED,
    ];

    #[NotNull]
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_BIGINT)]
    public ?int $driveSpaceId = null;

    /** @var string The object's key in the store: `<spaceId>/<blob id>-<random>`, never reused */
    #[NotNull]
    #[Length(max: 255)]
    public ?string $storageKey = null;

    #[NotNull]
    #[Choice(choices: self::STATES)]
    #[Length(max: 16)]
    public ?string $state = self::STATE_UPLOADING;

    /** @var int The size the upload announced; after completion the size the store reported */
    #[NotNull]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_BIGINT)]
    public ?int $sizeBytes = 0;

    /** @var string|null SHA-256 (hex) computed by the server from the stored bytes, or announced by a working copy */
    #[Length(max: 64)]
    public ?string $sha256 = null;

    /** @var string|null MD5 (base64) the store verifies on upload */
    #[Length(max: 32)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $contentMd5 = null;

    #[Length(max: 255)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $contentType = null;

    /**
     * @var int|null Width in pixels of a released raster picture (JPEG, PNG, GIF, WebP, HEIC), measured by the ingest
     *     from the stored bytes (header only, first frame, before any EXIF rotation); null for other files, a picture
     *     that could not be measured, and blobs ingested before the drive measured
     */
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?int $imageWidth = null;

    /** @var int|null Height in pixels (see {@see $imageWidth}) */
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?int $imageHeight = null;

    /**
     * @var string|null The AI mark of a released picture up to 25 MB (`AIImageKind::GENERATED` or `EDITED`), read by
     *     the ingest from its XMP; null = no mark, not read (larger, no picture) or ingested before the drive read marks
     */
    #[Choice(choices: AIImageKind::ALL_KINDS)]
    #[Length(max: 16)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $aiImageKind = null;

    /** @var string|null The multipart upload of the store, while one runs */
    #[Length(max: 255)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $multipartUploadId = null;

    /** @var string|null The client's key of one upload: a retried reserve gets the same blob */
    #[Length(max: 128)]
    public ?string $idempotencyKey = null;

    /** @var string|null Why the scan blocked it, or the failure, for people (the wording may change; code reads {@see $stateReasonCode}) */
    #[Length(max: 1000)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $stateReason = null;

    /** @var string|null Why it is blocked or not checked, typed ({@see self::STATE_REASON_CODES}); null = released, pending, or written before the code */
    #[Choice(choices: self::STATE_REASON_CODES)]
    #[Length(max: 32)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $stateReasonCode = null;

    /** @var int|null The malware scanner's limit in bytes when the blob was last checked; null = unknown */
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_BIGINT)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?int $scanLimitBytes = null;

    /** @var DateTime|null An unfinished upload or an unreferenced staged blob is swept after this */
    public ?DateTime $expiresAt = null;

    /**
     * @var DateTime|null When the last ingest message for this blob was dispatched (database time): while it waits, the
     *     maintenance does not send another ({@see hasPendingIngestMessage()})
     */
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?DateTime $ingestDispatchedAt = null;

    /** @var DateTime|null When an ingest worker last finished a message for this blob (database time, also on failure) */
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?DateTime $ingestHandledAt = null;

    /**
     * True while the last dispatched ingest message has not been handled and is younger than `$lostMessageHours`: the
     * maintenance does not send another one (the same rule as {@see \DDD\Domain\CloudDrive\Services\DriveBlobsService::addNoPendingIngestMessageCondition()}).
     */
    public function hasPendingIngestMessage(int $nowTimestamp, int $lostMessageHours): bool
    {
        $ingestDispatchedAt = $this->ingestDispatchedAt ?? null;
        if (!$ingestDispatchedAt instanceof DateTime) {
            return false;
        }
        $ingestHandledAt = $this->ingestHandledAt ?? null;
        if ($ingestHandledAt instanceof DateTime && $ingestHandledAt->getTimestamp() >= $ingestDispatchedAt->getTimestamp()) {
            return false;
        }
        return $ingestDispatchedAt->getTimestamp() >= $nowTimestamp - max(1, $lostMessageHours) * 3600;
    }

    /**
     * Why the blob is in its state, for people: the service's reason text where the answer carried one (a single-tenant
     * service names the scanner's finding there), else the text of its reason code ({@see STATE_REASON_TEXTS_BY_CODE};
     * an unknown code in lower case), else null. Code never reads the text: a multi-tenant service sends only the
     * outcome, and the wording may change.
     */
    public function findReadableStateReason(): ?string
    {
        return static::buildReadableStateReason($this->stateReason ?? null, $this->stateReasonCode ?? null);
    }

    /** {@see findReadableStateReason()} of a reason text and a reason code as an answer carries them */
    public static function buildReadableStateReason(?string $stateReason, ?string $stateReasonCode): ?string
    {
        $stateReason = trim((string)$stateReason);
        if ($stateReason !== '') {
            return $stateReason;
        }
        $stateReasonCode = trim((string)$stateReasonCode);
        if ($stateReasonCode === '') {
            return null;
        }
        return static::STATE_REASON_TEXTS_BY_CODE[$stateReasonCode] ?? strtolower(str_replace('_', ' ', $stateReasonCode));
    }

    /**
     * The blob state a rescan (D3) answered. A single-tenant drive service scans inside the call and answers the state
     * after the scan; a multi-tenant one queues the scan as an ingest job and answers the state when it queued it
     * (PENDING, or `isQueued` true beside a state the job has not changed yet): such an answer is PENDING here, so a
     * caller never reads a queued rescan as one that failed again.
     */
    public static function findStateOfRescanAnswer(?string $state, mixed $isQueued = null): string
    {
        $state = (string)$state;
        if ($isQueued === true && !in_array($state, [self::STATE_RELEASED, self::STATE_BLOCKED, self::STATE_PURGING], true)) {
            return self::STATE_PENDING;
        }
        return $state;
    }

    public function isReadableByPeople(): bool
    {
        return $this->state === self::STATE_RELEASED;
    }

    /**
     * The blob's state as a file manager names it: UPLOADING, PENDING (staged or waiting for its scan), CLEAN
     * (released), INFECTED (blocked by the scan), BLOCKED (refused by the type policy), FAILED (the scan could not run,
     * or the upload failed), PURGING.
     */
    public function findScanStatus(): string
    {
        return match ($this->state) {
            self::STATE_UPLOADING => self::SCAN_STATUS_UPLOADING,
            self::STATE_RELEASED => self::SCAN_STATUS_CLEAN,
            self::STATE_BLOCKED => ($this->stateReasonCode ?? null) === self::STATE_REASON_CODE_TYPE_POLICY
                || str_starts_with((string)$this->stateReason, self::STATE_REASON_TYPE_POLICY_PREFIX)
                || $this->isBlockedByScanLimit()
                ? self::SCAN_STATUS_BLOCKED : self::SCAN_STATUS_INFECTED,
            self::STATE_SCAN_FAILED, self::STATE_FAILED => self::SCAN_STATUS_FAILED,
            self::STATE_PURGING => self::SCAN_STATUS_PURGING,
            default => self::SCAN_STATUS_PENDING,
        };
    }

    /**
     * Blocked because it is above the malware scanner's limit, not because of a finding: the scan-limit reason, or a
     * clamscan limit finding stored as `malware: …Heuristics.Limits.Exceeded…` before that reason existed.
     */
    public function isBlockedByScanLimit(): bool
    {
        return $this->state === self::STATE_BLOCKED && ($this->stateReasonCode ?? null) === self::STATE_REASON_CODE_SCAN_TOO_LARGE;
    }

    /**
     * The readable state reason of a blob above the scanner's limit: stored, not checked, locked (for people; the limit
     * the code reads is {@see $scanLimitBytes}).
     *
     * @param int|null $limitBytes the scanner's limit (null = unknown)
     * @param int $fileBytes the file's size
     * @param string|null $scannerOutput the scanner's own words, if it ran
     */
    public static function buildScanLimitReason(?int $limitBytes, int $fileBytes, ?string $scannerOutput = null): string
    {
        $reason = self::STATE_REASON_SCAN_LIMIT_PREFIX . sprintf(
            'too large for the malware scan (%sfile %d bytes); stored and locked until a scan with a higher limit',
            $limitBytes !== null ? 'limit ' . $limitBytes . ' bytes, ' : '',
            $fileBytes
        );
        $scannerOutput = trim((string)$scannerOutput);
        return mb_substr($scannerOutput !== '' ? $reason . ': ' . $scannerOutput : $reason, 0, 1000);
    }
}
