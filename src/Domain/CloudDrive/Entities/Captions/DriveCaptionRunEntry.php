<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Captions;

use DDD\Domain\Base\Entities\ValueObject;

/** What a caption run did with one picture ({@see \DDD\Domain\CloudDrive\Services\AI\Captions\DriveCaptionsService}) */
class DriveCaptionRunEntry extends ValueObject
{
    /** @var string The caption was written */
    public const string OUTCOME_CAPTIONED = 'CAPTIONED';

    /** @var string Dry run: the picture would be captioned */
    public const string OUTCOME_WOULD_CAPTION = 'WOULD_CAPTION';

    /** @var string No caption: the picture could not be read or the model gave none (`reason`) */
    public const string OUTCOME_FAILED = 'FAILED';

    /** @var string The file shows another blob now (409 `CAPTION_BLOB_CHANGED`); the next run takes the new one */
    public const string OUTCOME_CHANGED = 'CHANGED';

    public int $driveNodeId = 0;

    public string $name = '';

    /** @var string `OUTCOME_*` */
    public string $outcome = '';

    public ?string $reason = null;

    public ?string $model = null;

    /** @var string|null The input of the caption that was kept: TILE or PREVIEW */
    public ?string $inputKind = null;

    /** @var bool A second look at the PREVIEW was made (the TILE showed text) */
    public bool $isSecondPass = false;

    public ?int $inputTokens = null;

    public ?int $outputTokens = null;

    public ?float $costInUSD = null;

    /** @var string|null The caption (foreign text) */
    public ?string $captionText = null;

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic((string)$this->driveNodeId);
    }
}
