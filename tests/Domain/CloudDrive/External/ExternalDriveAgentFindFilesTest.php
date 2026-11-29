<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\External;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDriveFindRequest;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveStoreService;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAgentStoreService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\ForbiddenException;

/**
 * `findFiles` in an external mount (the agent's search, {@see ExternalDriveAgentStoreService::findFiles()}) on the
 * FAKE drive: a hit in a subfolder comes with its path and `external/<id>`, a hit of another root or outside every
 * root is left out, kinds filter, `in` narrows to a folder, and a call without a reach of the space finds nothing.
 */
class ExternalDriveAgentFindFilesTest extends ExternalDriveAdminTestCase
{
    public function testAHitInASubfolderComesWithItsPathAndReference(): void
    {
        $agentDriveFindResult = $this->buildStore(self::MEMBER_ACCOUNT_ID)->findFiles($this->buildCallProvenance(13), $this->buildMount(self::SPACE_REPORTS), $this->buildRequest('plan'));

        // `Report plan.txt` lies below root-b of the same connection, `Secret plan.txt` outside every root
        $hits = array_values($agentDriveFindResult->agentDriveFiles->getElements());
        self::assertCount(1, $hits);
        self::assertSame('drivespaces/reports/2026/Plan.txt', $hits[0]->path);
        self::assertMatchesRegularExpression('#^external/\d+$#', $hits[0]->reference);
        self::assertStringContainsString('connection Team drive', $agentDriveFindResult->placeLine, 'the identity card names the connection');
        self::assertStringStartsWith('drivespaces/reports · Google Drive', $agentDriveFindResult->placeLine);
        self::assertContains('findFiles', $this->agentConnectionActionsService->findRecordedToolNames(), 'the read went through the gate and is audited');
    }

    public function testKindsAndAFolderNarrowTheSearch(): void
    {
        $agentDriveStore = $this->buildStore(self::MEMBER_ACCOUNT_ID);
        $agentDriveMount = $this->buildMount(self::SPACE_REPORTS);

        $documentsOnly = $this->buildRequest('');
        $documentsOnly->kinds = [AgentDriveFindRequest::KIND_DOCUMENT];
        self::assertSame(['Budget.docx'], $this->namesOfHits($agentDriveStore->findFiles($this->buildCallProvenance(13), $agentDriveMount, $documentsOnly)));

        $insideTheSubfolder = $this->buildRequest('');
        $insideTheSubfolder->kinds = [AgentDriveFindRequest::KIND_FILE];
        $insideTheSubfolder->pathInMount = '2026';
        self::assertSame(['Plan.txt'], $this->namesOfHits($agentDriveStore->findFiles($this->buildCallProvenance(13), $agentDriveMount, $insideTheSubfolder)));

        $aFileAsFolder = $this->buildRequest('');
        $aFileAsFolder->pathInMount = 'Notes.txt';
        $this->expectException(BadRequestException::class);
        $agentDriveStore->findFiles($this->buildCallProvenance(13), $agentDriveMount, $aFileAsFolder);
    }

    public function testACallWithoutAReachOfTheSpaceFindsNothing(): void
    {
        $this->expectException(ForbiddenException::class);
        // space 14 reads root-b only: the Reports space is not its own
        $this->buildStore(self::STRANGER_ACCOUNT_ID)->findFiles($this->buildCallProvenance(14), $this->buildMount(self::SPACE_REPORTS), $this->buildRequest('plan'));
    }

    protected function buildStore(int $actingAccountId): ExternalDriveAgentStoreService
    {
        return new class ($actingAccountId) extends ExternalDriveAgentStoreService {
            public function __construct(protected int $actingAccountId)
            {
            }

            protected function findActingAccountId(AgentToolCallProvenance $callProvenance): ?int
            {
                return $this->actingAccountId;
            }
        };
    }

    protected function buildCallProvenance(int $agentSpaceId): AgentToolCallProvenance
    {
        $callProvenance = new AgentToolCallProvenance(conversationId: 700, toolName: 'findFiles');
        $callProvenance->agentSpaceId = $agentSpaceId;
        return $callProvenance;
    }

    protected function buildMount(int $driveSpaceId): AgentDriveMount
    {
        $agentDriveMount = new AgentDriveMount();
        $agentDriveMount->storeName = CloudDriveAgentDriveStoreService::STORE_NAME;
        $agentDriveMount->mountName = 'reports';
        $agentDriveMount->spaceKey = ExternalDriveAgentStoreService::SPACE_KEY_PREFIX . $driveSpaceId;
        $agentDriveMount->title = 'Reports';
        return $agentDriveMount;
    }

    protected function buildRequest(string $query): AgentDriveFindRequest
    {
        $agentDriveFindRequest = new AgentDriveFindRequest();
        $agentDriveFindRequest->query = $query;
        $agentDriveFindRequest->limit = 20;
        return $agentDriveFindRequest;
    }

    /** @return string[] */
    protected function namesOfHits(\DDD\Domain\AI\Entities\Drives\AgentDriveFindResult $agentDriveFindResult): array
    {
        $names = [];
        foreach ($agentDriveFindResult->agentDriveFiles->getElements() as $agentDriveFile) {
            $names[] = basename($agentDriveFile->path);
        }
        sort($names);
        return $names;
    }
}
