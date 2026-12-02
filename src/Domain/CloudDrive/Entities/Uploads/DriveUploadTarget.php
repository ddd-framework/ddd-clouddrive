<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Uploads;

use DDD\Domain\Base\Entities\ValueObject;

/** Where the host streams the bytes of an upload (F3 / F4): the service's byte path and the upload token it goes with */
class DriveUploadTarget extends ValueObject
{
    /** @var string The service path of F3 (`…/content`) or F4 (`…/parts/<number>`) */
    public string $bytePath = '';

    /** @var string Sent as `X-Drive-Token`; never handed to a browser */
    public string $uploadToken = '';

    public static function create(string $bytePath, string $uploadToken): static
    {
        $driveUploadTarget = new static();
        $driveUploadTarget->bytePath = $bytePath;
        $driveUploadTarget->uploadToken = $uploadToken;
        return $driveUploadTarget;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->bytePath);
    }
}
