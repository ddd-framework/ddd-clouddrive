<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\CloudDrive\Dtos;

use DDD\Domain\CloudDrive\Entities\Content\DriveContentGrant;
use DDD\Domain\CloudDrive\Entities\Renditions\DriveOfficeRendition;
use DDD\Presentation\Base\Dtos\RestResponseDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/**
 * Where the PDF rendition of an Office file stands. A connected drive's file whose fetched bytes are still in the
 * malware scan answers PENDING with `reasonCode` SCAN_PENDING and `retryAfterSeconds` (also the `Retry-After` header);
 * one whose bytes are still being fetched from the provider answers PENDING with `reasonCode` FETCH_PENDING.
 */
class DriveRenditionResponseDto extends RestResponseDto
{
    /** @var string READY (the grant opens the PDF), PENDING (it is being converted: ask again in a few seconds) or FAILED (see reason) */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public string $state = DriveOfficeRendition::STATE_PENDING;

    /** @var string|null FAILED only: why there is no rendition, in plain words */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?string $reason = null;

    /** @var DriveContentGrant|null READY only: the short-lived inline URL of the PDF and its facts */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?DriveContentGrant $grant = null;

    /** @var string|null PENDING of a connected drive's file only: SCAN_PENDING (the malware scan of the file still runs) or FETCH_PENDING (its bytes are still being fetched) */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?string $reasonCode = null;

    /** @var int|null PENDING with a reasonCode only: after how many seconds to ask again */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?int $retryAfterSeconds = null;

    /** The rendition as the route sends it; a pending scan carries `Retry-After` too */
    public static function fromRendition(DriveOfficeRendition $driveOfficeRendition): static
    {
        $responseDto = new static();
        $responseDto->state = $driveOfficeRendition->state;
        $responseDto->reason = $driveOfficeRendition->reason;
        $responseDto->grant = $driveOfficeRendition->grant;
        $responseDto->reasonCode = $driveOfficeRendition->reasonCode;
        $responseDto->retryAfterSeconds = $driveOfficeRendition->retryAfterSeconds;
        if ($driveOfficeRendition->retryAfterSeconds !== null) {
            $responseDto->headers->set('Retry-After', (string)$driveOfficeRendition->retryAfterSeconds);
        }
        return $responseDto;
    }
}
