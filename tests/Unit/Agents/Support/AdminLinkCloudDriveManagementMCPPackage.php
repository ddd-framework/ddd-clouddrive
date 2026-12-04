<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents\Support;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Services\Content\DriveHostUrlsService;
use DDD\Presentation\Mcp\Client\CloudDrive\CloudDriveManagementMCPPackage;

/** The drive tools' deep link of a node, built with the host URLs a test hands in */
class AdminLinkCloudDriveManagementMCPPackage extends CloudDriveManagementMCPPackage
{
    public static ?DriveHostUrlsService $driveHostUrlsService = null;

    public static function buildAdminLinkOfNodeForTest(DriveNode $driveNode, string $path): ?string
    {
        return static::buildAdminLinkOfNode($driveNode, $path);
    }

    protected static function getDriveHostUrlsService(): DriveHostUrlsService
    {
        return static::$driveHostUrlsService ?? parent::getDriveHostUrlsService();
    }
}
