<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Settings;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * What a client must know of the drive service (L2 `GET /settings`): part sizes of an upload, the names a working copy
 * never commits, the system folders, the Office rendition switch and the defaults and labels of the space kinds
 */
class DriveServiceSettings extends ValueObject
{
    /** @var int One part of a multipart upload */
    public int $partBytes = 16 * 1024 * 1024;

    /** @var int The largest upload sent in one request */
    public int $singlePartMaxBytes = 16 * 1024 * 1024;

    /** @var int The size from which a working copy's runner uploads in parts */
    public int $multipartThresholdBytes = 64 * 1024 * 1024;

    /** @var string[] Paths never taken into a working copy commit (gitignore-like prefixes and names) */
    public array $workingCopyExcludedNames = [];

    public DriveSystemFolderSettingsList $systemFolders;

    public bool $officeRenditionsEnabled = false;

    public int $officeRenditionMaxSourceBytes = 0;

    public DriveSpaceKindSettingsList $spaceKinds;

    /** @var bool The service puts single versions in the trash (D6–D9); false from a service before it (the field is missing) */
    public bool $versionTrashEnabled = false;

    /** @var bool The service answers the trash over spaces in one call (C20 `GET /trash`); false from a service before it */
    public bool $trashAcrossSpacesEnabled = false;

    public function __construct()
    {
        $this->systemFolders = new DriveSystemFolderSettingsList();
        $this->spaceKinds = new DriveSpaceKindSettingsList();
        parent::__construct();
    }
}
