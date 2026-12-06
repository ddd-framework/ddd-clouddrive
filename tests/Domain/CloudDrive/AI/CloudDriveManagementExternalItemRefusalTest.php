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

            public function resolveDrivePath(AgentDriveMounts $agentDriveMounts, string $argument, ?AgentToolCallProvenance $callProvenance = null): AgentDrivePath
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
            foreach (['renameFile', 'moveItem', 'trashDriveItem', 'createFile'] as $connectionToolName) {
                $methodOfTool = new \ReflectionMethod(\DDD\Presentation\Mcp\Client\Connections\AgentConnectionsFilesMCPPackage::class, $connectionToolName);
                self::assertStringContainsString($connectionToolName, $badRequestException->getMessage(), 'the refusal names the tools that exist: ' . $methodOfTool->getName());
            }
            self::assertStringNotContainsString('Drive space 0', $badRequestException->getMessage());
        }
    }

    public function testTheSkillDescriptionSendsAConnectedDriveItemToTheConnectionSkill(): void
    {
        $skillText = (string)file_get_contents(dirname(__DIR__, 4) . '/config/app/AI/Skills/CloudDrive/Management.md');
        self::assertSame(1, preg_match('/^---\n(.*?)\n---\n/s', $skillText, $frontmatterMatch));
        $frontmatter = \Symfony\Component\Yaml\Yaml::parse($frontmatterMatch[1]);
        $description = (string)preg_replace('/\s+/', ' ', (string)$frontmatter['description']);
        self::assertStringContainsString('Only an item below drivespaces/<name> of a connected Google Drive (upload, create, rename, move, trash) is Agent.Connections.Files; our drive, library and World files, also by number, stay here.', $description);
        self::assertStringNotContainsString('never these tools', $description, 'no blanket refusal that keeps the model off its own files');
        $decisionCriteria = (string)$frontmatter['decisionCriteria'];
        self::assertStringContainsString('Google Drive (drivespaces/<name>): Agent.Connections.Files.', $decisionCriteria, 'the criteria send a connected drive away');
        self::assertLessThanOrEqual(200, strlen($decisionCriteria), 'a root skill criteria line stays one line of at most 200 characters');
        foreach (['Upload/', 'rename', 'move', 'trash in a connected'] as $actionWord) {
            self::assertStringNotContainsString($actionWord, $decisionCriteria, "no '$actionWord' in the criteria: the action words of the exclusion drew the decision model to Management; they stay in the description");
        }
        self::assertStringContainsString('(also one named only by its number)', $decisionCriteria, 'the measured triggers stay');
        self::assertStringContainsString('a folder opened beside the chat', $decisionCriteria);
    }
}
