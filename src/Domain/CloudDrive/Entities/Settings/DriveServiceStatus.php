<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Settings;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * The drive service's health (L1 `GET /system/status`): its malware scanner and signature age, the ingest backlog,
 * the Office rendition routing and transfers left PREPARED for too long. `isReachable` false: the service did not
 * answer (`problem` says why).
 */
class DriveServiceStatus extends ValueObject
{
    public bool $isReachable = true;

    /** @var string|null Why the service could not be asked */
    public ?string $problem = null;

    public string $scannerName = '';

    public bool $isScannerReachable = false;

    public ?int $signatureAgeHours = null;

    public ?string $scannerProblem = null;

    public int $ingestBacklog = 0;

    public int $bulkIngestBacklog = 0;

    public bool $renditionsEnabled = false;

    public ?string $renditionRoutingProblem = null;

    /** @var int[] Transfers PREPARED for longer than the service's warning time */
    public array $staleTransferIds = [];
}
