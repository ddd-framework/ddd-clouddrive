<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\External;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * The result of one item of a bulk move or bulk trash of a connected drive: done (`isOk`), or skipped with a reason
 * (`NOT_FOUND`, `FORBIDDEN`, `INVALID`, `NAME_UNSAFE_CHARACTERS`, `PROVIDER_ERROR`) and the sentence a person reads.
 * One item never stops the others.
 */
class DriveExternalBulkItemResult extends ValueObject
{
    public const string REASON_NOT_FOUND = 'NOT_FOUND';
    public const string REASON_FORBIDDEN = 'FORBIDDEN';
    public const string REASON_INVALID = 'INVALID';
    /** @var string A copy would carry a name with a control, text-direction or invisible character (the drive service's code) */
    public const string REASON_NAME_UNSAFE_CHARACTERS = 'NAME_UNSAFE_CHARACTERS';
    public const string REASON_PROVIDER_ERROR = 'PROVIDER_ERROR';

    public int $driveExternalItemId = 0;

    public bool $isOk = false;

    public ?string $reasonCode = null;

    public ?string $reason = null;

    /** @var DriveExternalNodeListItem|null Move: the item as it lies now; copy: the new copy */
    public ?DriveExternalNodeListItem $item = null;

    /** @var int|null Trash: the mirror item of the folder it lay in */
    public ?int $parentNodeId = null;

    /** @var int Copy: the files copied (a folder: those below it) */
    public int $copiedFileCount = 0;

    /** @var string[] Copy: each file not copied, "path: reason" (a folder's files the provider or the limits refused) */
    public array $refusedLines = [];

    public static function ok(int $driveExternalItemId): static
    {
        $driveExternalBulkItemResult = new static();
        $driveExternalBulkItemResult->driveExternalItemId = $driveExternalItemId;
        $driveExternalBulkItemResult->isOk = true;
        return $driveExternalBulkItemResult;
    }

    public static function skipped(int $driveExternalItemId, string $reasonCode, string $reason): static
    {
        $driveExternalBulkItemResult = new static();
        $driveExternalBulkItemResult->driveExternalItemId = $driveExternalItemId;
        $driveExternalBulkItemResult->reasonCode = $reasonCode;
        $driveExternalBulkItemResult->reason = $reason;
        return $driveExternalBulkItemResult;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)$this->driveExternalItemId);
    }
}
