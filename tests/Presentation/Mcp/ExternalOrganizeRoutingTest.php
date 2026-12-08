<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Presentation\Mcp;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Entities\Drives\AgentDrivePath;
use DDD\Domain\AI\Services\Drives\AgentDriveStoresService;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveStoreService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Presentation\Mcp\Client\CloudDrive\CloudDriveManagementMCPPackage;
use DDD\Presentation\Mcp\Client\CloudDrive\Dtos\DriveFilesOrganizeRequestDto;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * `organizeDriveFiles` on a connected drive: a read-only mount refuses as before (naming what its level allows), a
 * writable one takes one rename or one move per call, never tags or a description
 */
class ExternalOrganizeRoutingTest extends TestCase
{
    public function testAReadOnlyMountRefusesAsBefore(): void
    {
        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('lies in a connected external drive');
        $this->organize(AgentDriveMount::MODE_READ_ONLY, ['rename' => 'New.txt']);
    }

    public function testTagsAndRenameWithMoveAreRefusedOnAWritableMount(): void
    {
        foreach ([
            [['tags' => ['x']], 'Tags and descriptions are kept for our drive only'],
            [['rename' => 'New.txt', 'moveTo' => 'drivespaces/gdrive/Archive'], 'rename and move are two calls'],
            [[], 'Name `rename` or `moveTo`'],
        ] as [$fields, $expectedMessage]) {
            try {
                $this->organize(AgentDriveMount::MODE_WRITE_WITH_CONSENT, $fields);
                $this->fail('refused');
            } catch (BadRequestException $refusal) {
                $this->assertStringContainsString($expectedMessage, $refusal->getMessage());
            }
        }
    }

    /** @param array<string, mixed> $fields */
    protected function organize(string $mountMode, array $fields): void
    {
        $agentDriveMount = new AgentDriveMount();
        $agentDriveMount->storeName = CloudDriveAgentDriveStoreService::STORE_NAME;
        $agentDriveMount->mountName = 'gdrive';
        $agentDriveMount->spaceKey = 'external/101';
        $agentDriveMount->mode = $mountMode;
        $agentDriveMount->isOutwardVisible = true;
        $externalPath = new AgentDrivePath();
        $externalPath->agentDriveMount = $agentDriveMount;
        $externalPath->pathInMount = 'Reports/Plan.txt';
        $externalPath->argument = 'drivespaces/gdrive/Reports/Plan.txt';
        $requestDto = new DriveFilesOrganizeRequestDto();
        $requestDto->path = $externalPath->argument;
        $requestDto->rename = $fields['rename'] ?? null;
        $requestDto->moveTo = $fields['moveTo'] ?? null;
        $requestDto->tags = $fields['tags'] ?? null;
        $requestDto->description = $fields['description'] ?? null;
        $package = (new ReflectionClass(CloudDriveManagementMCPPackage::class))->newInstanceWithoutConstructor();
        $organizeExternalItem = new ReflectionMethod($package, 'organizeExternalItem');
        $organizeExternalItem->invoke(
            $package,
            (new ReflectionClass(AgentDriveStoresService::class))->newInstanceWithoutConstructor(),
            AgentToolCallProvenance::forEvalHarness(null),
            $requestDto,
            $externalPath,
            $requestDto->rename
        );
    }
}
