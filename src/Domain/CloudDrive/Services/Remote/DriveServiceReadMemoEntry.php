<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Remote;

use DDD\Domain\CloudDrive\Exceptions\DriveServiceNotFoundException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * One kept answer of the client's read memo ({@see DriveServiceClient::DEFAULT_READ_MEMO_SECONDS_BY_ROUTE}): the raw
 * JSON body of a read (decoded fresh on every hit, so no caller shares an object with another), or the facts of the
 * not-found answer of a route whose not-found is kept too ({@see DriveServiceClient::READ_MEMO_NOT_FOUND_ROUTES}; every
 * hit throws a fresh exception from them); until `expiresAt` (`microtime(true)`). An implementation detail of the client,
 * never serialised.
 */
#[Exclude]
class DriveServiceReadMemoEntry
{
    /**
     * @param array<string, string[]> $headers lower-case names
     */
    public function __construct(
        public readonly string $routeTemplate,
        public readonly float $expiresAt,
        public readonly int $statusCode = 200,
        public readonly array $headers = [],
        public readonly string $rawBody = '',
        public readonly ?string $notFoundMessage = null,
        public readonly ?string $notFoundReasonCode = null,
        public readonly ?string $notFoundServiceRelease = null,
        public readonly ?string $notFoundEpoch = null,
    ) {
    }

    /** The facts of a not-found answer (its message before the caller's audience, reason, release, epoch) */
    public static function forNotFoundAnswer(string $routeTemplate, float $expiresAt, DriveServiceNotFoundException $driveServiceNotFoundException): static
    {
        return new static(
            $routeTemplate,
            $expiresAt,
            404,
            [],
            '',
            $driveServiceNotFoundException->getMessage(),
            $driveServiceNotFoundException->reasonCode,
            $driveServiceNotFoundException->serviceRelease,
            $driveServiceNotFoundException->epoch
        );
    }

    public function isNotFoundAnswer(): bool
    {
        return $this->notFoundMessage !== null;
    }

    public function isExpired(): bool
    {
        return microtime(true) >= $this->expiresAt;
    }
}
