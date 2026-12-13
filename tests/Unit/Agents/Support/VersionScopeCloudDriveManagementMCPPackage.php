<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents\Support;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersionListItem;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersionListItems;
use DDD\Presentation\Mcp\Client\CloudDrive\CloudDriveManagementMCPPackage;
use DDD\Presentation\Mcp\Client\CloudDrive\Dtos\DriveFileVersionRescanRequestDto;

/** Opens the version lookup and the version wording of the management tools to a test */
class VersionScopeCloudDriveManagementMCPPackage extends CloudDriveManagementMCPPackage
{
    public function findVersionOfFileForTest(DriveFileVersionListItems $driveFileVersionListItems, DriveNode $driveNode, DriveFileVersionRescanRequestDto $requestDto): DriveFileVersionListItem
    {
        return $this->findVersionOfFile($driveFileVersionListItems, $driveNode, $requestDto, static::buildFileLabel($driveNode));
    }

    public function buildVersionStateTextForTest(DriveFileVersionListItem $driveFileVersionListItem, ?string $newestVersionStateText): string
    {
        return $this->buildVersionStateText($driveFileVersionListItem, $newestVersionStateText);
    }
}
