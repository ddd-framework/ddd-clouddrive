<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Captions;

use DDD\Domain\Base\Entities\ValueObject;

/** One caption run of the host: off (with the reason) or the pictures it took */
class DriveCaptionRun extends ValueObject
{
    public bool $isDryRun = false;

    /** @var string|null Why nothing was captioned (host switch, no vision model, the service's tenant switch) */
    public ?string $offReason = null;

    /** @var string|null The model of the run */
    public ?string $model = null;

    /** @var string TILE or PREVIEW: the first input of every picture */
    public string $inputKind = 'TILE';

    public DriveCaptionRunEntries $entries;

    public function __construct()
    {
        $this->entries = new DriveCaptionRunEntries();
        parent::__construct();
    }
}
