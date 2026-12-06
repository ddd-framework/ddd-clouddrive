<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Presentation\Mcp;

use DDD\Domain\AI\Entities\Connections\AgentConnectionPermission;
use DDD\Presentation\Mcp\Client\CloudDrive\CloudDriveManagementMCPPackage;
use PHPUnit\Framework\TestCase;

/** The refusal for an item of a connected drive names only the write tools the connection's FILES level allows */
class ExternalItemRefusalTest extends TestCase
{
    public function testReadLevelNamesNoWriteTool(): void
    {
        $refusal = CloudDriveManagementMCPPackage::buildExternalItemRefusal('external/7', 'Sales/Q1.pdf', AgentConnectionPermission::LEVEL_READ);
        foreach (['renameFile', 'moveItem', 'trashDriveItem', 'createFile', 'copyFiles'] as $writeTool) {
            self::assertStringNotContainsString($writeTool, $refusal);
        }
        self::assertStringContainsString('allows reading only here', $refusal);
        self::assertStringContainsString('readDocument / showFiles', $refusal);
    }

    public function testWriteLevelLeavesOutTheTrash(): void
    {
        $refusal = CloudDriveManagementMCPPackage::buildExternalItemRefusal('external/7', 'Sales/Q1.pdf', AgentConnectionPermission::LEVEL_WRITE_WITH_APPROVAL);
        self::assertStringContainsString('renameFile, moveItem (into another folder of the same drive), createFile (a new text file)', $refusal);
        self::assertStringNotContainsString('trashDriveItem', $refusal);
    }

    public function testDeleteLevelAndAnUnknownLevelNameEveryTool(): void
    {
        foreach ([AgentConnectionPermission::LEVEL_DELETE_WITH_APPROVAL, null] as $filesLevel) {
            $refusal = CloudDriveManagementMCPPackage::buildExternalItemRefusal('external/7', 'Sales/Q1.pdf', $filesLevel);
            self::assertStringContainsString('renameFile, moveItem (into another folder of the same drive), trashDriveItem, createFile (a new text file); a copy into it with copyFiles', $refusal);
        }
    }
}
