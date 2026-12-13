<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Remote;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceResponse;
use Throwable;

/**
 * One JSON call of a batch the client sends side by side ({@see \DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient::requestJsonSideBySide()}):
 * what goes out, and afterwards the service's answer or the failure of the call (the client's exception of its status)
 */
class DriveServiceCall extends ValueObject
{
    public string $method = 'GET';

    public string $path = '';

    /** @var array<string, mixed> */
    public array $query = [];

    public mixed $body = null;

    /** @var string|null The operation key of a mutating call: fixed before the first attempt, so a retry is replayed, never applied twice */
    public ?string $operationKey = null;

    /** The answer once the call succeeded */
    public ?DriveServiceResponse $response = null;

    /** The failure once the call failed (after the client's own retries) */
    public ?Throwable $failure = null;

    public static function create(string $method, string $path, mixed $body = null, ?string $operationKey = null): static
    {
        $driveServiceCall = new static();
        $driveServiceCall->method = strtoupper($method);
        $driveServiceCall->path = $path;
        $driveServiceCall->body = $body;
        $driveServiceCall->operationKey = $operationKey;
        return $driveServiceCall;
    }

    public function uniqueKey(): string
    {
        // calls of a batch may be equal (two copies of one source): each keeps its place
        return static::uniqueKeyStatic(spl_object_id($this) . '');
    }
}
