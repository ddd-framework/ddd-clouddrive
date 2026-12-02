<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\WorkingCopies;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Domain\CloudDrive\Entities\Uploads\DriveStagedBlobUpload;

/**
 * Where the runner sends the bytes of one saved change (I8): `stagedBlob` names the byte routes I16/I17/I18 and the
 * working-copy token; a staged blob whose content is known needs no upload
 */
class DriveStagedUpload extends ValueObject
{
    public string $path = '';

    public ?DriveStagedBlobUpload $stagedBlob = null;

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic($this->path);
    }
}
