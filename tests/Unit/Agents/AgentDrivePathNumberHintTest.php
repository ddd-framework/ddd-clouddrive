<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Entities\Drives\AgentDrivePath;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveStoreService;
use DDD\Infrastructure\Exceptions\NotFoundException;
use PHPUnit\Framework\TestCase;

/**
 * A path that does not resolve and ends in a number (`drivespaces/world-1011928/1310`): the refusal says that a file
 * known by its number is `drive/<number>`; the number is never resolved to a node.
 */
class AgentDrivePathNumberHintTest extends TestCase
{
    public function testTheHintFollowsAPathEndingInANumberOnly(): void
    {
        self::assertSame(
            '"drivespaces/world-1011928/1310" does not exist. A file known by its number is `drive/1310`.',
            CloudDriveAgentDriveStoreService::appendNumberedFileHint('"drivespaces/world-1011928/1310" does not exist.', 'drivespaces/world-1011928/1310/')
        );
        foreach (['drivespaces/world-1011928/report-1310.pdf', 'drivespaces/world-1011928', '', '1310a'] as $path) {
            self::assertSame('refused.', CloudDriveAgentDriveStoreService::appendNumberedFileHint('refused.', $path));
        }
    }

    public function testListFilesOfANumberedPathRefusesWithTheHintAndResolvesNothing(): void
    {
        $storeService = new class () extends CloudDriveAgentDriveStoreService {
            /** @var string[] */
            public array $lookedUpPaths = [];

            protected function requireMount(AgentDrivePath $agentDrivePath): AgentDriveMount
            {
                $agentDriveMount = new AgentDriveMount();
                $agentDriveMount->spaceKey = '77';
                return $agentDriveMount;
            }

            protected function requireSpaceOfMount(AgentDriveMount $agentDriveMount): DriveSpace
            {
                $driveSpace = new DriveSpace();
                $driveSpace->id = 77;
                return $driveSpace;
            }

            public function findNodeOfPath(DriveSpace $driveSpace, AgentDrivePath $agentDrivePath): ?DriveNode
            {
                $this->lookedUpPaths[] = $agentDrivePath->pathInMount;
                return null;
            }
        };
        $agentDrivePath = new AgentDrivePath();
        $agentDrivePath->argument = 'drivespaces/world-1011928/1310';
        $agentDrivePath->pathInMount = '1310';
        try {
            $storeService->listDriveFiles(new AgentToolCallProvenance(), $agentDrivePath, null, 50);
            self::fail('a path that does not resolve is refused');
        } catch (NotFoundException $notFoundException) {
            self::assertStringEndsWith('A file known by its number is `drive/1310`.', $notFoundException->getMessage());
        }
        self::assertSame(['1310'], $storeService->lookedUpPaths, 'only the path is looked up, never the number as a node');
    }
}
