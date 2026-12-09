<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents;

use DDD\Domain\AI\Entities\Drives\AgentDriveFile;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Tests\CloudDrive\Unit\Agents\Support\RecordingDriveService;
use DDD\Tests\CloudDrive\Unit\Agents\Support\StateOfNodeCloudDriveAgentDriveStoreService;
use PHPUnit\Framework\TestCase;

/**
 * The state of a drive file for the agent: an unreleased newest version is pending scan, blocked or quarantined by the
 * scan status of its blob (the `AgentDriveFile::STATE_*` constants of ddd-agents 0.40.0), content of a third party is
 * marked, a page of a listing asks the service once; without the constants every unreleased version stays
 * `pending scan` and the service is not asked
 */
class AgentDriveFileStatesTest extends TestCase
{
    protected ?RecordingDriveService $recordingDriveService = null;

    /** @var array<int, array{0: string, 1: string|null}> blob state and reason code by version id */
    protected array $blobStatesByVersionId = [];

    /** @var int|null A status the version query answers with instead of its items (a refused or failed lookup) */
    protected ?int $versionQueryRefusalStatus = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (!defined(AgentDriveFile::class . '::STATE_BLOCKED')) {
            self::markTestSkipped('needs ddd-agents 0.40.0 (AgentDriveFile::STATE_*)');
        }
        StateOfNodeCloudDriveAgentDriveStoreService::$hasStateConstants = true;
        $this->recordingDriveService = new RecordingDriveService(function (string $method, string $path, string $body): array {
            if (!str_ends_with($path, '/versions/query')) {
                return [404, ['error' => 'unexpected ' . $path]];
            }
            if ($this->versionQueryRefusalStatus !== null) {
                return [$this->versionQueryRefusalStatus, ['error' => 'refused', 'reasonCode' => 'TEST_REFUSAL']];
            }
            $items = [];
            foreach (json_decode($body, true)['driveFileVersionIds'] ?? [] as $versionId) {
                if (isset($this->blobStatesByVersionId[$versionId])) {
                    [$blobState, $reasonCode] = $this->blobStatesByVersionId[$versionId];
                    $items[] = ['driveFileVersion' => ['id' => $versionId], 'blobState' => $blobState, 'blobStateReasonCode' => $reasonCode];
                }
            }
            return [200, ['items' => $items]];
        });
        $this->recordingDriveService->install();
    }

    protected function tearDown(): void
    {
        $this->recordingDriveService?->uninstall();
        StateOfNodeCloudDriveAgentDriveStoreService::$hasStateConstants = true;
        parent::tearDown();
    }

    public function testAVersionWaitingForItsScanIsPendingScan(): void
    {
        $this->blobStatesByVersionId[11] = [DriveBlob::STATE_PENDING, null];
        self::assertSame(AgentDriveFile::STATE_PENDING_SCAN, (new StateOfNodeCloudDriveAgentDriveStoreService())->findStateOfNode(static::buildFileNode(11)));
    }

    public function testAVersionTheTypePolicyOrTheScanLimitRefusedIsBlocked(): void
    {
        $this->blobStatesByVersionId[11] = [DriveBlob::STATE_BLOCKED, DriveBlob::STATE_REASON_CODE_TYPE_POLICY];
        $this->blobStatesByVersionId[12] = [DriveBlob::STATE_BLOCKED, DriveBlob::STATE_REASON_CODE_SCAN_TOO_LARGE];
        $stateOfNodeStoreService = new StateOfNodeCloudDriveAgentDriveStoreService();
        foreach ([11, 12] as $versionId) {
            $agentDriveFile = new AgentDriveFile();
            $agentDriveFile->state = $stateOfNodeStoreService->findStateOfNode(static::buildFileNode($versionId));
            self::assertSame(AgentDriveFile::STATE_BLOCKED, $agentDriveFile->state);
            self::assertTrue($agentDriveFile->isRefusedByScan());
        }
    }

    public function testAVersionTheMalwareScanFoundSomethingInIsQuarantined(): void
    {
        $this->blobStatesByVersionId[11] = [DriveBlob::STATE_BLOCKED, DriveBlob::STATE_REASON_CODE_SCAN_INFECTED];
        $agentDriveFile = new AgentDriveFile();
        $agentDriveFile->state = (new StateOfNodeCloudDriveAgentDriveStoreService())->findStateOfNode(static::buildFileNode(11));
        self::assertSame(AgentDriveFile::STATE_QUARANTINED, $agentDriveFile->state);
        self::assertSame('quarantined by the scan, will not be available', $agentDriveFile->buildStateText());
    }

    public function testAFailedScanOrAnUnansweredVersionStaysPendingScan(): void
    {
        $this->blobStatesByVersionId[11] = [DriveBlob::STATE_SCAN_FAILED, DriveBlob::STATE_REASON_CODE_SCAN_FAILED];
        $stateOfNodeStoreService = new StateOfNodeCloudDriveAgentDriveStoreService();
        self::assertSame(AgentDriveFile::STATE_PENDING_SCAN, $stateOfNodeStoreService->findStateOfNode(static::buildFileNode(11)));
        self::assertSame(AgentDriveFile::STATE_PENDING_SCAN, $stateOfNodeStoreService->findStateOfNode(static::buildFileNode(99)));
    }

    public function testARefusedOrFailedLookupKeepsPendingScanAndNeverFailsTheListing(): void
    {
        $this->blobStatesByVersionId[11] = [DriveBlob::STATE_BLOCKED, DriveBlob::STATE_REASON_CODE_SCAN_INFECTED];
        foreach ([400, 401, 403, 404, 409, 500, 503] as $refusalStatus) {
            $this->versionQueryRefusalStatus = $refusalStatus;
            $stateOfNodeStoreService = new StateOfNodeCloudDriveAgentDriveStoreService();
            $stateOfNodeStoreService->prefetchStatesOfPage(7, [static::buildFileNode(11)]);
            self::assertSame(AgentDriveFile::STATE_PENDING_SCAN, $stateOfNodeStoreService->findStateOfNode(static::buildFileNode(11)), 'status ' . $refusalStatus);
            self::assertSame(AgentDriveFile::STATE_PENDING_SCAN, (new StateOfNodeCloudDriveAgentDriveStoreService())->findStateOfNode(static::buildFileNode(11)), 'status ' . $refusalStatus);
        }
    }

    public function testContentOfAThirdPartyIsMarkedAndAPlainFileOrFolderHasNoState(): void
    {
        $stateOfNodeStoreService = new StateOfNodeCloudDriveAgentDriveStoreService();
        $untrustedNode = static::buildFileNode(null);
        $untrustedNode->isContentUntrusted = true;
        self::assertSame(AgentDriveFile::STATE_WRITTEN_BY_THIRD_PARTY, $stateOfNodeStoreService->findStateOfNode($untrustedNode));
        self::assertNull($stateOfNodeStoreService->findStateOfNode(static::buildFileNode(null)));
        $folderNode = new DriveNode();
        $folderNode->nodeType = DriveNode::NODE_TYPE_FOLDER;
        self::assertNull($stateOfNodeStoreService->findStateOfNode($folderNode));
        self::assertSame([], $this->recordingDriveService->requests, 'a released file asks the service nothing');
    }

    public function testAListedPageAsksTheServiceOnceForAllItsUnreleasedVersions(): void
    {
        $this->blobStatesByVersionId[11] = [DriveBlob::STATE_PENDING, null];
        $this->blobStatesByVersionId[12] = [DriveBlob::STATE_BLOCKED, DriveBlob::STATE_REASON_CODE_SCAN_INFECTED];
        $pageNodes = [static::buildFileNode(11), static::buildFileNode(12), static::buildFileNode(null)];
        $stateOfNodeStoreService = new StateOfNodeCloudDriveAgentDriveStoreService();
        $stateOfNodeStoreService->prefetchStatesOfPage(7, $pageNodes);
        self::assertSame(AgentDriveFile::STATE_PENDING_SCAN, $stateOfNodeStoreService->findStateOfNode($pageNodes[0]));
        self::assertSame(AgentDriveFile::STATE_QUARANTINED, $stateOfNodeStoreService->findStateOfNode($pageNodes[1]));
        self::assertNull($stateOfNodeStoreService->findStateOfNode($pageNodes[2]));
        self::assertCount(1, $this->recordingDriveService->requests);
        self::assertSame([11, 12], json_decode($this->recordingDriveService->requests[0]['body'], true)['driveFileVersionIds']);
    }

    public function testWithoutTheStateConstantsEveryUnreleasedVersionStaysPendingScanWithoutAsking(): void
    {
        StateOfNodeCloudDriveAgentDriveStoreService::$hasStateConstants = false;
        $this->blobStatesByVersionId[11] = [DriveBlob::STATE_BLOCKED, DriveBlob::STATE_REASON_CODE_SCAN_INFECTED];
        $stateOfNodeStoreService = new StateOfNodeCloudDriveAgentDriveStoreService();
        $stateOfNodeStoreService->prefetchStatesOfPage(7, [static::buildFileNode(11)]);
        self::assertSame('pending scan', $stateOfNodeStoreService->findStateOfNode(static::buildFileNode(11)));
        $untrustedNode = static::buildFileNode(null);
        $untrustedNode->isContentUntrusted = true;
        self::assertSame('written by a third party', $stateOfNodeStoreService->findStateOfNode($untrustedNode));
        self::assertSame([], $this->recordingDriveService->requests);
    }

    /** A file of space 7 whose newest version is the given one, never released (null: a released file, version 5) */
    protected static function buildFileNode(?int $unreleasedNewestVersionId): DriveNode
    {
        $driveNode = new DriveNode();
        $driveNode->driveSpaceId = 7;
        $driveNode->nodeType = DriveNode::NODE_TYPE_FILE;
        $driveNode->currentVersionId = $unreleasedNewestVersionId === null ? 5 : null;
        $driveNode->latestVersionId = $unreleasedNewestVersionId ?? 5;
        return $driveNode;
    }
}
