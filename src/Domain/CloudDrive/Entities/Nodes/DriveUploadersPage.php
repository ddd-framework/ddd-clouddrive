<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Nodes;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * The creators of a space or folder as the service answers them
 * ({@see \DDD\Domain\CloudDrive\Services\DriveNodesService::findUploaderPage()}): by name, and whether the service cut
 * the list
 */
class DriveUploadersPage extends ValueObject
{
    public DriveUploaders $uploaders;

    /** @var bool The service answered fewer creators than there are */
    public bool $isTruncated = false;

    public function __construct()
    {
        $this->uploaders = new DriveUploaders();
        parent::__construct();
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)spl_object_id($this));
    }
}
