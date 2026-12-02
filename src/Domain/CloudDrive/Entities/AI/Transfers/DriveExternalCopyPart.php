<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\AI\Transfers;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient;

/**
 * One file of a batch copy into an external drive: a provider item of the same connection with the revision read at
 * planning, or a snapshot of bytes in the target's space (`contentReference`).
 */
class DriveExternalCopyPart extends ValueObject
{
    public string $name = '';

    /** @var string The folder below the step's target folder ('' = the target itself) */
    public string $folderPath = '';

    public ?string $sourceItemId = null;

    public ?string $sourceRevisionId = null;

    public ?string $contentReference = null;

    public static function ofProviderItem(string $name, string $sourceItemId, string $sourceRevisionId): static
    {
        $driveExternalCopyPart = new static();
        $driveExternalCopyPart->name = $name;
        $driveExternalCopyPart->sourceItemId = $sourceItemId;
        $driveExternalCopyPart->sourceRevisionId = $sourceRevisionId;
        return $driveExternalCopyPart;
    }

    public static function ofContentReference(string $name, string $contentReference): static
    {
        $driveExternalCopyPart = new static();
        $driveExternalCopyPart->name = $name;
        $driveExternalCopyPart->contentReference = $contentReference;
        return $driveExternalCopyPart;
    }

    /** @return string[] The part as the step reads it (`copyPartsJson`) */
    public function toStepPart(): array
    {
        return DriveServiceClient::removeNullValues([
            'name' => $this->name,
            'folderPath' => $this->folderPath,
            'sourceItemId' => $this->sourceItemId,
            'sourceRevisionId' => $this->sourceRevisionId,
            'contentReference' => $this->contentReference,
        ]);
    }
}
