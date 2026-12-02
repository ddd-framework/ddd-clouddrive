<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Exceptions;

/**
 * The facts of a refusal of the drive service (the DDD exception body `{"error": …}` plus `reasonCode`
 * and the exception's public fields), carried by the client's exception of the same status.
 */
trait DriveServiceErrorTrait
{
    /** @var string|null The contract's code of the refusal (e.g. `NODE_LOCKED_BY_TRANSFER`, `SYSTEM_ONLY`) */
    public ?string $reasonCode = null;

    /** @var int|null The HTTP status the service answered */
    public ?int $serviceStatus = null;

    /** @var string|null The service's release of the answer (`X-App-Release`), when it is a plain version string */
    public ?string $serviceRelease = null;

    /** @var string|null The feed's current epoch a 409 `CURSOR_FROM_OTHER_EPOCH` carries in its body */
    public ?string $epoch = null;

    /** @return static */
    public static function fromServiceAnswer(int $serviceStatus, string $message, ?string $reasonCode): static
    {
        $exception = new static($message);
        $exception->serviceStatus = $serviceStatus;
        $exception->reasonCode = $reasonCode;
        return $exception;
    }
}
