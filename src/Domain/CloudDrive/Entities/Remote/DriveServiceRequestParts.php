<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Remote;

use DDD\Domain\Base\Entities\ValueObject;

/** A host request split for the drive service: the fields that go into the query and those that go into the body */
class DriveServiceRequestParts extends ValueObject
{
    /** @var array<string, mixed> */
    public array $query = [];

    /** @var array<string, mixed> */
    public array $body = [];

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic(spl_object_id($this) . '');
    }
}
