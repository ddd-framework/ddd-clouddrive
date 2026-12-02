<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Blobs;

use DDD\Domain\Base\Entities\ValueObject;
use stdClass;

/** F6: a released blob of a space with a hash, and the live files whose current version holds it (their list items) */
class DriveReleasedBlob extends ValueObject
{
    public int $driveBlobId = 0;

    /** @var stdClass[] The list items of the files (`id`, `parentNodeId`, `name`, …) as the service answered them */
    public array $fileItems = [];

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)$this->driveBlobId);
    }
}
