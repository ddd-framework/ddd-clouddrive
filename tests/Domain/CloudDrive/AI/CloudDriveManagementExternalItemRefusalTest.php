<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\AI;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Entities\Drives\AgentDriveMounts;
use DDD\Domain\AI\Entities\Drives\AgentDrivePath;
use DDD\Domain\AI\Services\Drives\AgentDriveStoresService;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveStoreService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Presentation\Mcp\Client\CloudDrive\CloudDriveManagementMCPPackage;
use PHPUnit\Framework\TestCase;

/** A file of a connected external drive is refused by the drive management tools with the tools that do take it */
class CloudDriveManagementExternalItemRefusalTest extends TestCase
{
    public function testAnExternalReferenceIsRefusedWithTheBaseAndTheConnectionTools(): void
    {
        $externalMount = new AgentDriveMount();
        $externalMount->storeName = CloudDriveAgentDriveStoreService::STORE_NAME;
        $externalMount->mountName = 'Sales';
        $externalMount->spaceKey = 'external/12';
        $agentDriveStoresService = new class ($externalMount) extends AgentDriveStoresService {
            public function __construct(protected AgentDriveMount $externalMount)
            {
            }

            public function findMountsOfCall(AgentToolCallProvenance $callProvenance): AgentDriveMounts
            {
                $agentDriveMounts = new AgentDriveMounts();
                $agentDriveMounts->add($this->externalMount);
                return $agentDriveMounts;
            }

            public function resolveDrivePath(AgentDriveMounts $agentDriveMounts, string $argument): AgentDrivePath
            {
                $agentDrivePath = new AgentDrivePath();
                $agentDrivePath->agentDriveMount = $this->externalMount;
                $agentDrivePath->pathInMount = 'Logo.png';
                $agentDrivePath->reference = $argument;
                $agentDrivePath->argument = $argument;
                return $agentDrivePath;
            }
        };
        $managementPackage = new class () extends CloudDriveManagementMCPPackage {
            public function requireNodeForTest(AgentDriveStoresService $agentDriveStoresService, CloudDriveAgentDriveStoreService $cloudDriveAgentDriveStoreService, string $argument): void
            {
                $this->requireNodeOfArgument($agentDriveStoresService, $cloudDriveAgentDriveStoreService, AgentToolCallProvenance::forEvalHarness(null), $argument);
            }
        };

        try {
            $managementPackage->requireNodeForTest($agentDriveStoresService, $this->createMock(CloudDriveAgentDriveStoreService::class), 'external/22');
            self::fail('an external item must be refused');
        } catch (BadRequestException $badRequestException) {
            self::assertStringContainsString('connected external drive', $badRequestException->getMessage());
            self::assertStringContainsString('Agent.Files', $badRequestException->getMessage());
            self::assertStringContainsString('Agent.Connections.Files', $badRequestException->getMessage());
            self::assertStringNotContainsString('Drive space 0', $badRequestException->getMessage());
        }
    }
}
