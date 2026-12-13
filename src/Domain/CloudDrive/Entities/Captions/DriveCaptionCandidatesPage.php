<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Captions;

use DDD\Domain\Base\Entities\ValueObject;

/** One K19 page: whether the service takes captions for this tenant, the candidates, where the next page starts */
class DriveCaptionCandidatesPage extends ValueObject
{
    /** @var bool The service takes captions here (its tenant switch, previews, table) */
    public bool $captionsEnabled = false;

    /** @var string|null Why it does not; null when it does */
    public ?string $captionsOffReason = null;

    public DriveCaptionCandidates $candidates;

    /** @var int|null `afterNodeId` of the next page; null at the end */
    public ?int $nextAfterNodeId = null;

    public function __construct()
    {
        $this->candidates = new DriveCaptionCandidates();
        parent::__construct();
    }
}
