<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\CloudDrive\Dtos;

use DDD\Domain\CloudDrive\Entities\Content\DriveContentGrant;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalContentAnswer;
use DDD\Presentation\Base\Dtos\RestResponseDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/**
 * The content of a connected drive's file: READY with a short-lived content URL, or PENDING while the drive's malware
 * scan of the fetched bytes still runs (ask again after `retryAfterSeconds`; also sent as the `Retry-After` header).
 * A blocked file is a 400 with a `reasonCode` (CONTENT_INFECTED, CONTENT_BLOCKED, CONTENT_SCAN_FAILED).
 */
class DriveExternalContentResponseDto extends RestResponseDto
{
    /** @var string READY (the grant opens the file) or PENDING (still being checked: ask again after retryAfterSeconds) */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public string $state = DriveExternalContentAnswer::STATE_READY;

    /** @var string|null PENDING only: SCAN_PENDING (the malware scan of the file still runs) */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?string $reasonCode = null;

    /** @var int|null PENDING only: after how many seconds to ask again */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?int $retryAfterSeconds = null;

    /** @var DriveContentGrant|null READY only: the URL and its facts */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?DriveContentGrant $grant = null;

    /** The answer as the route sends it; a PENDING answer carries `Retry-After` too */
    public static function fromAnswer(DriveExternalContentAnswer $driveExternalContentAnswer): static
    {
        $responseDto = new static();
        $responseDto->state = $driveExternalContentAnswer->state;
        $responseDto->reasonCode = $driveExternalContentAnswer->reasonCode;
        $responseDto->retryAfterSeconds = $driveExternalContentAnswer->retryAfterSeconds;
        $responseDto->grant = $driveExternalContentAnswer->grant;
        if ($driveExternalContentAnswer->retryAfterSeconds !== null) {
            $responseDto->headers->set('Retry-After', (string)$driveExternalContentAnswer->retryAfterSeconds);
        }
        return $responseDto;
    }
}
