<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\External;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * The result of one item of a bulk move, trash or copy of a connected drive: done (`isOk`), or skipped with a reason
 * (`NOT_FOUND`, `FORBIDDEN`, `PLACE_READ_ONLY`, `INVALID`, `NAME_UNSAFE_CHARACTERS`, `PROVIDER_ERROR`) and the sentence a
 * person reads.
 * One item never stops the others. A copy from our drive (`…/items/copyFromDrive`) answers per file of our drive:
 * `driveNodeId` names it, `driveExternalItemId` is 0.
 */
class DriveExternalBulkItemResult extends ValueObject
{
    public const string REASON_NOT_FOUND = 'NOT_FOUND';
    public const string REASON_FORBIDDEN = 'FORBIDDEN';
    /** @var string The item lies in a place of the connection set to READ, or is one (ddd-agents 0.38.0's `PLACE_READ_ONLY`) */
    public const string REASON_PLACE_READ_ONLY = 'PLACE_READ_ONLY';
    public const string REASON_INVALID = 'INVALID';
    /** @var string A copy would carry a name with a control, text-direction or invisible character (the drive service's code) */
    public const string REASON_NAME_UNSAFE_CHARACTERS = 'NAME_UNSAFE_CHARACTERS';
    public const string REASON_PROVIDER_ERROR = 'PROVIDER_ERROR';

    public int $driveExternalItemId = 0;

    /** @var int|null Copy from our drive: the file of our drive this result is about */
    public ?int $driveNodeId = null;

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

    /** A file of our drive copied into the connected drive ({@see $driveNodeId}) */
    public static function okForNode(int $driveNodeId): static
    {
        $driveExternalBulkItemResult = static::ok(0);
        $driveExternalBulkItemResult->driveNodeId = $driveNodeId;
        return $driveExternalBulkItemResult;
    }

    /** A file of our drive not copied, with the reason */
    public static function skippedForNode(int $driveNodeId, string $reasonCode, string $reason): static
    {
        $driveExternalBulkItemResult = static::skipped(0, $reasonCode, $reason);
        $driveExternalBulkItemResult->driveNodeId = $driveNodeId;
        return $driveExternalBulkItemResult;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->driveNodeId !== null ? 'node:' . $this->driveNodeId : (string)$this->driveExternalItemId);
    }
}
