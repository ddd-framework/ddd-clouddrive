<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents;

use DDD\Domain\AI\Entities\AgentSpaces\AgentSpace;
use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Conversations\AIConversation;
use DDD\Domain\AI\Entities\Conversations\FileChanges\AgentConversationFileReference;
use DDD\Domain\AI\Entities\Conversations\FileChanges\AgentConversationFileReferences;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Entities\Drives\AgentDriveMounts;
use DDD\Domain\AI\Entities\Drives\AgentDrivePath;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveStoreService;
use DDD\Domain\CloudDrive\Services\AI\DriveSpaceMountResolverService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Tests\CloudDrive\Unit\Agents\Support\AgentStepFakeDrive;
use DDD\Tests\CloudDrive\Unit\Agents\Support\OpenCloudDriveAgentConversationFileStatesProviderService;
use PHPUnit\Framework\TestCase;

/**
 * The drive calls of one typical agent step, counted by route against a drive answered in memory: the mounts of the
 * system context, a listing, a read, the cards of three files (two references, one path), a copy into the own drive
 * and the file states the tool results show. Every tool call resolves the call's mounts first, as ddd-agents' tools do.
 * `DRIVE_STEP_REPORT=1` prints the table per step.
 */
class AgentStepDriveCallsTest extends TestCase
{
    protected ?AgentStepFakeDrive $agentStepFakeDrive = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agentStepFakeDrive = new AgentStepFakeDrive();
        $this->agentStepFakeDrive->install();
    }

    protected function tearDown(): void
    {
        $this->agentStepFakeDrive?->uninstall();
        parent::tearDown();
    }

    /**
     * Before the read memo and the path lookups by C6 alone (ddd-clouddrive 2.6.0) the same step made 59 calls, the next
     * one 55 (`POST /spaces/query` 8, `GET /nodes/{id}` 16, `GET /system/spaces/keys/{key}` 7 per step). The memo is
     * emptied at every step start (as ddd-agents does), and working copies are never kept.
     */
    public function testOneStepOfAnAgentConversationCallsEachSpaceAndKeyOnce(): void
    {
        $this->forgetProcessMemos();
        $firstStepCounts = $this->runAgentStep(static::buildCallProvenance());
        $this->printReport('step 1 (nothing kept)', $firstStepCounts);
        $secondStepCounts = $this->runAgentStep(static::buildCallProvenance());
        $this->printReport('step 2 (the read memo emptied at the step start)', $secondStepCounts);

        // step 1 creates the conversation's working copy (a creation empties the memo once); step 2 finds it again
        self::assertLessThanOrEqual(35, static::countCalls($firstStepCounts));
        self::assertLessThanOrEqual(27, static::countCalls($secondStepCounts));
        // the mounts of every tool call after the first cost nothing: the spaces, the own drive and the scratch key once
        foreach (['listFiles reports', 'readDocument reports/plan.md', 'showFiles drive/703, drive/801, reports/plan.md'] as $toolSection) {
            self::assertArrayNotHasKey('POST /spaces/query', $secondStepCounts[$toolSection], $toolSection);
            self::assertArrayNotHasKey('GET /system/spaces/keys/{key}', $secondStepCounts[$toolSection], $toolSection);
        }
        // a read asks for its node once (C6 + C7, the path of the node from the same answer)
        self::assertSame(1, $firstStepCounts['readDocument reports/plan.md']['GET /nodes/{id}'] ?? 0);
        // the file states resolve a path by C6 alone and read the states in one batch
        self::assertArrayNotHasKey('GET /nodes/{id}', $firstStepCounts['file states of the tool results']);
        self::assertSame(1, $firstStepCounts['file states of the tool results']['GET /spaces/{id}/children'] ?? 0);
    }

    public function testTheCopyEmptiesTheMemoSoTheNextLookupsReadAgain(): void
    {
        $this->forgetProcessMemos();
        $stepCounts = $this->runAgentStep(static::buildCallProvenance());
        // the copy (a write) empties the memo: the file states read the spaces and paths again
        self::assertSame(1, $stepCounts['file states of the tool results']['POST /spaces/query'] ?? 0);
        self::assertGreaterThan(0, $stepCounts['file states of the tool results']['GET /spaces/{id}/resolve'] ?? 0);
    }

    protected function forgetProcessMemos(): void
    {
        AgentStepFakeDrive::getDriveServiceClient()->resetStateForScopeChange();
        /** @var DriveSpaceMountResolverService $driveSpaceMountResolverService */
        $driveSpaceMountResolverService = DDDService::instance()->getService(DriveSpaceMountResolverService::class);
        $driveSpaceMountResolverService->reset();
    }

    /** @param array<string, array<string, int>> $countsBySection */
    protected static function countCalls(array $countsBySection): int
    {
        return array_sum(array_map('array_sum', $countsBySection));
    }

    /**
     * @return array<string, array<string, int>> the calls of each part of the step by route
     */
    protected function runAgentStep(AgentToolCallProvenance $callProvenance): array
    {
        // ddd-agents empties the read memo at the start of every step (AgentProcessReadCachesService::REASON_STEP_START)
        AgentStepFakeDrive::getDriveServiceClient()->forgetReadMemo();
        $cloudDriveAgentDriveStoreService = static::getStore();
        $countsBySection = [];
        $sections = [
            'system context (mounts)' => function () use ($cloudDriveAgentDriveStoreService, $callProvenance): void {
                $cloudDriveAgentDriveStoreService->findMountsOfCall($callProvenance);
            },
            'listFiles reports' => function () use ($cloudDriveAgentDriveStoreService, $callProvenance): void {
                $agentDriveMounts = $cloudDriveAgentDriveStoreService->findMountsOfCall($callProvenance);
                $cloudDriveAgentDriveStoreService->listDriveFiles($callProvenance, static::buildPath($agentDriveMounts, 'reports'), null, 50);
            },
            'readDocument reports/plan.md' => function () use ($cloudDriveAgentDriveStoreService, $callProvenance): void {
                $agentDriveMounts = $cloudDriveAgentDriveStoreService->findMountsOfCall($callProvenance);
                $cloudDriveAgentDriveStoreService->readDriveFileContent($callProvenance, static::buildPath($agentDriveMounts, 'reports/plan.md'), 1_000_000);
            },
            'showFiles drive/703, drive/801, reports/plan.md' => function () use ($cloudDriveAgentDriveStoreService, $callProvenance): void {
                $agentDriveMounts = $cloudDriveAgentDriveStoreService->findMountsOfCall($callProvenance);
                $cloudDriveAgentDriveStoreService->findDriveFiles($callProvenance, [
                    static::buildPath($agentDriveMounts, null, 'drive/703'),
                    static::buildPath($agentDriveMounts, null, 'drive/801'),
                    static::buildPath($agentDriveMounts, 'reports/plan.md'),
                ]);
            },
            'copyFiles library guide.md -> reports' => function () use ($cloudDriveAgentDriveStoreService, $callProvenance): void {
                $agentDriveMounts = $cloudDriveAgentDriveStoreService->findMountsOfCall($callProvenance);
                $cloudDriveAgentDriveStoreService->saveDriveFiles($callProvenance, [static::buildPath($agentDriveMounts, 'guide.md', null, 1)], $agentDriveMounts->getElements()[0], 'reports');
            },
            'file states of the tool results' => function () use ($callProvenance): void {
                $agentConversationFileReferences = new AgentConversationFileReferences();
                foreach (['reports/plan.md', 'notes.txt', 'reports/guide.md'] as $path) {
                    $agentConversationFileReference = AgentConversationFileReference::ofPath(null, $path);
                    $agentConversationFileReference->driveSpaceId = AgentStepFakeDrive::OWN_SPACE_ID;
                    $agentConversationFileReferences->add($agentConversationFileReference);
                }
                (new OpenCloudDriveAgentConversationFileStatesProviderService())->collectFileStatesUnderCurrentContext($callProvenance->conversation ?? new AIConversation(), $agentConversationFileReferences);
            },
        ];
        foreach ($sections as $sectionName => $section) {
            $this->agentStepFakeDrive->resetRoutes();
            $section();
            $countsBySection[$sectionName] = $this->agentStepFakeDrive->countRoutes();
        }
        return $countsBySection;
    }

    /** @param array<string, array<string, int>> $countsBySection */
    protected function printReport(string $title, array $countsBySection): void
    {
        if (getenv('DRIVE_STEP_REPORT') !== '1') {
            return;
        }
        $lines = ['', '== ' . $title . ' =='];
        foreach ($countsBySection as $sectionName => $countsByRoute) {
            $lines[] = sprintf('%-50s %3d  %s', $sectionName, array_sum($countsByRoute), implode(', ', array_map(static fn(string $route, int $count): string => $route . ' x' . $count, array_keys($countsByRoute), $countsByRoute)));
        }
        $lines[] = sprintf('%-50s %3d', 'total', static::countCalls($countsBySection));
        fwrite(STDERR, implode("\n", $lines) . "\n");
    }

    public static function buildCallProvenance(): AgentToolCallProvenance
    {
        $agentSpace = new AgentSpace();
        $agentSpace->id = AgentStepFakeDrive::AGENT_SPACE_ID;
        $agentSpace->accountId = 3;
        $callProvenance = new AgentToolCallProvenance();
        $callProvenance->agentSpace = $agentSpace;
        $callProvenance->agentSpaceId = AgentStepFakeDrive::AGENT_SPACE_ID;
        $callProvenance->workspaceKey = 'conversation-1';
        return $callProvenance;
    }

    public static function buildPath(AgentDriveMounts $agentDriveMounts, ?string $pathInMount, ?string $reference = null, int $mountIndex = 0): AgentDrivePath
    {
        $agentDrivePath = new AgentDrivePath();
        /** @var AgentDriveMount $agentDriveMount */
        $agentDriveMount = $agentDriveMounts->getElements()[$mountIndex];
        $agentDrivePath->agentDriveMount = $agentDriveMount;
        $agentDrivePath->pathInMount = (string)$pathInMount;
        $agentDrivePath->reference = $reference;
        $agentDrivePath->argument = $reference ?? (string)$pathInMount;
        return $agentDrivePath;
    }

    public static function getStore(): CloudDriveAgentDriveStoreService
    {
        /** @var CloudDriveAgentDriveStoreService $cloudDriveAgentDriveStoreService */
        $cloudDriveAgentDriveStoreService = DDDService::instance()->getService(CloudDriveAgentDriveStoreService::class);
        return $cloudDriveAgentDriveStoreService;
    }
}
