<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Remote;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Infrastructure\Traits\Serializer\Attributes\HideProperty;

/**
 * One drive service call as a complete HTTP request another transport sends (URL, the headers of the call's first
 * attempt with the credential and a fresh call context, body, timeout, a gateway's client certificate):
 * {@see \DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient::prepareJsonRequest()}. Carries the credential:
 * never serialized, logged or cached.
 */
class DrivePreparedRequest extends ValueObject
{
    public string $method = 'GET';

    #[HideProperty]
    public string $url = '';

    /** @var string[] The request headers by name */
    #[HideProperty]
    public array $headers = [];

    #[HideProperty]
    public ?string $body = null;

    public float $timeoutSeconds = 30;

    #[HideProperty]
    public ?string $clientCertificatePath = null;

    #[HideProperty]
    public ?string $clientKeyPath = null;

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic(spl_object_id($this) . '');
    }
}
