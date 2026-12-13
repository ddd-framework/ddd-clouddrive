<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Remote;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * One open ceiling of {@see DriveServiceClient::runWithRequestCeiling()}: the drive calls an operation may send, and
 * the calls it sent by route template (`GET /nodes/{id}`), so a refusal names the loop
 */
#[Exclude]
class DriveRequestCeiling
{
    /** @var array<string, int> The calls sent inside the ceiling, by route template */
    public array $requestCountsByRoute = [];

    public function __construct(
        public readonly string $label,
        public readonly int $maxRequests,
    ) {
    }

    public function countRequest(string $routeTemplate): void
    {
        $this->requestCountsByRoute[$routeTemplate] = ($this->requestCountsByRoute[$routeTemplate] ?? 0) + 1;
    }

    public function isExceeded(): bool
    {
        return array_sum($this->requestCountsByRoute) > $this->maxRequests;
    }
}
