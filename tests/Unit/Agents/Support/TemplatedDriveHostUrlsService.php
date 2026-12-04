<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents\Support;

use DDD\Domain\CloudDrive\Services\Content\DriveHostUrlsService;

/** The host's URLs with a link template of the test instead of the configured one */
class TemplatedDriveHostUrlsService extends DriveHostUrlsService
{
    public function __construct(public string $adminLinkTemplate)
    {
    }

    public function getAdminLinkTemplate(): ?string
    {
        return $this->adminLinkTemplate;
    }
}
