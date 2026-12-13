<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents;

use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Services\AI\AgentDriveServiceCallsService;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersionListItem;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersionListItems;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Presentation\Mcp\Client\CloudDrive\Dtos\DriveFileVersionRescanRequestDto;
use DDD\Tests\CloudDrive\Unit\Agents\Support\VersionScopeCloudDriveManagementMCPPackage;
use PHPUnit\Framework\TestCase;

/**
 * rescanDriveFileVersion finds a version only among the versions of the file the call names: by its number, by an
 * earlier version id that is one of them, else the newest. A number or id of another file is refused without a word
 * about that other version. getDriveFile's version lines read the newest version in the head line's words.
 */
class RescanVersionScopeTest extends TestCase
{
    protected const int NODE_ID = 812;

    public function testTheVersionNumberIsFoundAmongTheFilesOwnVersions(): void
    {
        $foundVersion = (new VersionScopeCloudDriveManagementMCPPackage())->findVersionOfFileForTest(static::buildVersions(), static::buildFileNode(), static::buildRequest(2, null));

        self::assertSame(5002, $foundVersion->id);
    }

    public function testWithoutANumberTheNewestVersionIsMeant(): void
    {
        $foundVersion = (new VersionScopeCloudDriveManagementMCPPackage())->findVersionOfFileForTest(static::buildVersions(), static::buildFileNode(), static::buildRequest(null, null));

        self::assertSame(3, $foundVersion->versionNumber);
    }

    public function testAnEarlierVersionIdIsTakenOnlyWhenItIsAVersionOfTheFile(): void
    {
        $versionScopePackage = new VersionScopeCloudDriveManagementMCPPackage();
        self::assertSame(2, $versionScopePackage->findVersionOfFileForTest(static::buildVersions(), static::buildFileNode(), static::buildRequest(null, 5002))->versionNumber);

        try {
            // the field case: the version NUMBER 2 passed as id names a version of some other file
            $versionScopePackage->findVersionOfFileForTest(static::buildVersions(), static::buildFileNode(), static::buildRequest(null, 2));
            self::fail('An id that is no version of the file is refused.');
        } catch (BadRequestException $refusal) {
            self::assertSame('That versionId is no version of "plan.pdf" (drive/812). Give `versionNumber` as getDriveFile lists it (its versions: v1, v2, v3).', $refusal->getMessage());
        }
    }

    public function testAVersionOfAnotherNodeInTheAnswerIsNeverTaken(): void
    {
        $driveFileVersionListItems = static::buildVersions();
        // an answer that carried a version of another node (number 4) is never read as one of this file
        $versionOfOtherNode = static::buildVersion(9, 999, 4, DriveBlob::SCAN_STATUS_FAILED, false, false);
        $driveFileVersionListItems->add($versionOfOtherNode);

        $this->expectException(BadRequestException::class);
        (new VersionScopeCloudDriveManagementMCPPackage())->findVersionOfFileForTest($driveFileVersionListItems, static::buildFileNode(), static::buildRequest(4, null));
    }

    public function testAnUnknownNumberIsRefusedWithTheFilesVersions(): void
    {
        $this->expectExceptionMessage('"plan.pdf" (drive/812) has no version number 7 (its versions: v1, v2, v3).');
        (new VersionScopeCloudDriveManagementMCPPackage())->findVersionOfFileForTest(static::buildVersions(), static::buildFileNode(), static::buildRequest(7, null));
    }

    public function testOutsideAToolCallNothingIsResolved(): void
    {
        $this->expectExceptionMessage('rescanDriveFileVersion runs only as a tool call of an agent conversation.');
        (new VersionScopeCloudDriveManagementMCPPackage())->rescanDriveFileVersion(static::buildRequest(2, null), new AgentDriveServiceCallsService());
    }

    public function testTheNewestVersionReadsLikeTheHeadLine(): void
    {
        $versionScopePackage = new VersionScopeCloudDriveManagementMCPPackage();
        $blockedNewest = static::buildVersion(5003, self::NODE_ID, 3, DriveBlob::SCAN_STATUS_BLOCKED, false, true);

        self::assertSame('blocked by the scan, will not be available', $versionScopePackage->buildVersionStateTextForTest($blockedNewest, 'blocked by the scan, will not be available'));
        self::assertSame('66.6 MB is above the scan limit', $versionScopePackage->buildVersionStateTextForTest($blockedNewest, '66.6 MB is above the scan limit'));
        self::assertSame('blocked by the scan, will not be available', $versionScopePackage->buildVersionStateTextForTest($blockedNewest, null), 'never "pending scan" for a blocked version');
        self::assertSame('scan failed: rescanDriveFileVersion runs it again', $versionScopePackage->buildVersionStateTextForTest(static::buildVersion(5003, self::NODE_ID, 3, DriveBlob::SCAN_STATUS_FAILED, false, true), 'pending scan, still being checked'));
        self::assertSame('current', $versionScopePackage->buildVersionStateTextForTest(static::buildVersion(5002, self::NODE_ID, 2, DriveBlob::SCAN_STATUS_CLEAN, true, false), null));
    }

    protected static function buildFileNode(): DriveNode
    {
        $driveNode = new DriveNode();
        $driveNode->id = self::NODE_ID;
        $driveNode->name = 'plan.pdf';
        $driveNode->nodeType = DriveNode::NODE_TYPE_FILE;
        return $driveNode;
    }

    protected static function buildVersions(): DriveFileVersionListItems
    {
        $driveFileVersionListItems = new DriveFileVersionListItems();
        $newestVersion = static::buildVersion(5003, self::NODE_ID, 3, DriveBlob::SCAN_STATUS_BLOCKED, false, true);
        $currentVersion = static::buildVersion(5002, self::NODE_ID, 2, DriveBlob::SCAN_STATUS_CLEAN, true, false);
        $firstVersion = static::buildVersion(5001, self::NODE_ID, 1, DriveBlob::SCAN_STATUS_CLEAN, false, false);
        $driveFileVersionListItems->add($newestVersion, $currentVersion, $firstVersion);
        return $driveFileVersionListItems;
    }

    protected static function buildVersion(int $id, int $driveNodeId, int $versionNumber, string $scanStatus, bool $isCurrent, bool $isLatest): DriveFileVersionListItem
    {
        $driveFileVersionListItem = new DriveFileVersionListItem();
        $driveFileVersionListItem->id = $id;
        $driveFileVersionListItem->driveNodeId = $driveNodeId;
        $driveFileVersionListItem->versionNumber = $versionNumber;
        $driveFileVersionListItem->scanStatus = $scanStatus;
        $driveFileVersionListItem->isCurrent = $isCurrent;
        $driveFileVersionListItem->isLatest = $isLatest;
        return $driveFileVersionListItem;
    }

    protected static function buildRequest(?int $versionNumber, ?int $versionId): DriveFileVersionRescanRequestDto
    {
        $requestDto = new DriveFileVersionRescanRequestDto();
        $requestDto->path = 'drive/812';
        $requestDto->versionNumber = $versionNumber;
        $requestDto->versionId = $versionId;
        return $requestDto;
    }
}
