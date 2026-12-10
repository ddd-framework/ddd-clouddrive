<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents;

use DDD\Domain\AI\Entities\AgentSpaces\AgentSpace;
use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDriveFindRequest;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Entities\Drives\AgentDrivePath;
use DDD\Domain\CloudDrive\Entities\AI\Transfers\DriveTransferSource;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNameQuery;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodes;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\AI\AgentDriveServiceCallsService;
use DDD\Domain\CloudDrive\Services\AI\AgentSpaceDriveSpacesService;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveFileFinderService;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveStoreService;
use DDD\Domain\CloudDrive\Services\AI\DriveSpaceMountResolverService;
use DDD\Domain\CloudDrive\Services\AI\SavePrecheck\CloudDriveAgentDriveSavePrecheckService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Tests\CloudDrive\Unit\Agents\Support\RecordingDriveService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use stdClass;

/**
 * What stays client logic on the agent side after the cut: the space keys of own and scratch drives (E10, decision
 * 11), the own drive's creation by K2/K1 as SYSTEM with the provider's scope key, the parsing of the service's sets,
 * the stem merge and kind/tag filters of findFiles, the copy's write fields, the transfer source of a D5 state, the
 * save precheck
 */
class AgentDriveClientLogicTest extends TestCase
{
    protected ?RecordingDriveService $recordingDriveService = null;

    protected function tearDown(): void
    {
        $this->recordingDriveService?->uninstall();
        /** @var DriveSpaceMountResolverService $driveSpaceMountResolverService */
        $driveSpaceMountResolverService = DDDService::instance()->getService(DriveSpaceMountResolverService::class);
        $driveSpaceMountResolverService->reset();
        parent::tearDown();
    }

    public function testTheSpaceKeysOfOwnAndScratchDrives(): void
    {
        self::assertSame('agentSpace:42', DriveSpaceMountResolverService::buildOwnDriveSpaceKey(42));
        self::assertSame(42, DriveSpaceMountResolverService::parseAgentSpaceIdOfSpaceKey('agentSpace:42'));
        foreach ([null, '', 'agentSpace:', 'agentSpace:0', 'agentSpace:4x', 'world:42:files', 'evalScratch:agentSpace:42'] as $otherKey) {
            self::assertNull(DriveSpaceMountResolverService::parseAgentSpaceIdOfSpaceKey($otherKey), (string)$otherKey);
        }
        self::assertSame('evalScratch:case-7', DriveSpaceMountResolverService::buildScratchSpaceKey('case-7'));
        $driveSpace = new DriveSpace();
        $driveSpace->spaceKey = 'agentSpace:9';
        self::assertSame(9, (new AgentSpaceDriveSpacesService())->findAgentSpaceIdOfDriveSpace($driveSpace));
        $driveSpace->spaceKey = 'world:9:files';
        self::assertNull((new AgentSpaceDriveSpacesService())->findAgentSpaceIdOfDriveSpace($driveSpace));
    }

    public function testAMissingOwnDriveIsCreatedByKeyAsSystemWithTheOwnersScopeKey(): void
    {
        $this->recordingDriveService = new RecordingDriveService(static function (string $method, string $path, string $body): array {
            if ($method === 'GET') {
                return [404, ['error' => 'No space with this key.']];
            }
            $request = json_decode($body, true);
            return [200, ['driveSpace' => ['id' => 77, 'spaceKey' => 'agentSpace:42', 'spaceKind' => $request['spaceKind'], 'ownerPrincipalKey' => $request['ownerPrincipalKey']]]];
        });
        $this->recordingDriveService->install();
        $agentSpace = (new ReflectionClass(AgentSpace::class))->newInstanceWithoutConstructor();
        $agentSpace->id = 42;
        $agentSpace->accountId = 5;
        $driveSpaceMountResolverService = new DriveSpaceMountResolverService();

        $ownDriveSpace = $driveSpaceMountResolverService->findOrCreateOwnDriveSpace($agentSpace);

        self::assertSame(77, (int)$ownDriveSpace?->id);
        self::assertSame(
            ['GET /api/drive/system/spaces/keys/agentSpace:42', 'PUT /api/drive/system/spaces/keys/agentSpace:42'],
            array_map(static fn(array $request): string => $request['method'] . ' ' . rawurldecode($request['path']), $this->recordingDriveService->requests)
        );
        $ensureRequest = json_decode($this->recordingDriveService->requests[1]['body'], true);
        self::assertSame('agentSpace', $ensureRequest['spaceKind']);
        self::assertSame('account:5', $ensureRequest['ownerPrincipalKey']);
        self::assertSame(['agentDrive:account:5'], $ensureRequest['scopeKeys']);
        self::assertNotEmpty($this->recordingDriveService->requests[1]['headers']['x-drive-operation-key'] ?? '', 'K1 carries an operation key');
        foreach ($this->recordingDriveService->requests as $request) {
            $claims = json_decode((string)base64_decode(strtr(explode('.', $request['headers']['x-drive-context'] ?? '')[1] ?? '', '-_', '+/')), true);
            self::assertSame('system:agent-drive', $claims['principalKey'] ?? null, 'K1/K2 are SYSTEM routes');
        }
        // found again within the memo time: no further call
        $driveSpaceMountResolverService->findOwnDriveSpace($agentSpace);
        self::assertCount(2, $this->recordingDriveService->requests);
    }

    public function testAnAgentSpaceNotStoredYetHasNoOwnDrive(): void
    {
        $agentSpace = (new ReflectionClass(AgentSpace::class))->newInstanceWithoutConstructor();
        self::assertNull((new DriveSpaceMountResolverService())->findOrCreateOwnDriveSpace($agentSpace));
    }

    public function testTheSetsOfTheServiceAreReadInBothShapes(): void
    {
        $element = (object)['id' => 1];
        self::assertSame([$element], AgentDriveServiceCallsService::listElements([$element]));
        self::assertSame([$element], AgentDriveServiceCallsService::listElements((object)['elements' => [$element]]));
        self::assertSame([$element], AgentDriveServiceCallsService::listElements((object)['0' => $element]));
        self::assertSame([], AgentDriveServiceCallsService::listElements(null));
        $driveSpace = new DriveSpace();
        $driveSpace->spaceKind = 'agentSpace';
        $driveSpace->title = 'Agent space 3';
        self::assertSame(
            ['spaceKind' => 'agentSpace', 'audience' => 'INTERNAL', 'title' => 'Agent space 3', 'scopeKeys' => ['a', 'b']],
            AgentDriveServiceCallsService::buildSpaceEnsureBody($driveSpace, ['a', 'b', 'a'])
        );
        $driveSpace->quotaBytes = 50 * 1024 * 1024;
        $driveSpace->maxFileSizeBytes = 10 * 1024 * 1024;
        $driveSpace->isAudienceWriteLocked = true;
        self::assertSame(
            ['spaceKind' => 'agentSpace', 'audience' => 'INTERNAL', 'title' => 'Agent space 3', 'quotaBytes' => 52428800, 'maxFileSizeBytes' => 10485760, 'isAudienceWriteLocked' => true, 'scopeKeys' => ['a']],
            AgentDriveServiceCallsService::buildSpaceEnsureBody($driveSpace, ['a']),
            'a space created by the call gets its limits in the same call'
        );
    }

    public function testACopyIsWrittenAsACopyAndKeepsThirdPartyContentUntrusted(): void
    {
        self::assertSame(['origin' => DriveNode::ORIGIN_COPY, 'isContentUntrusted' => true], CloudDriveAgentDriveStoreService::buildCopyWriteFields(true, null));
        self::assertSame(['origin' => DriveNode::ORIGIN_COPY, 'isContentUntrusted' => false], CloudDriveAgentDriveStoreService::buildCopyWriteFields(false, null));
        self::assertArrayNotHasKey('workingCopyKey', CloudDriveAgentDriveStoreService::buildCopyWriteFields(true, 'ws-1'), 'a copy is no write of the sandbox: its working copy must see it in the change feed, a key passed is ignored');
    }

    /**
     * The 1.0.0 signature stays: an override with the working copy key as a required second parameter still loads and
     * reaches the parent, which ignores the key (deprecated)
     */
    public function testAnOverrideOfTheCopyWriteFieldsWithTheOneZeroZeroSignatureStillWorks(): void
    {
        $storeWithOverride = new class extends CloudDriveAgentDriveStoreService {
            public static function buildCopyWriteFields(bool $isContentUntrusted, ?string $workingCopyKey): array
            {
                return parent::buildCopyWriteFields($isContentUntrusted, $workingCopyKey) + ['hostField' => 'kept'];
            }
        };

        self::assertSame(
            ['origin' => DriveNode::ORIGIN_COPY, 'isContentUntrusted' => false, 'hostField' => 'kept'],
            $storeWithOverride::buildCopyWriteFields(false, 'ws-1')
        );
    }

    public function testTheListingCountNeverIncludesHiddenSystemFolders(): void
    {
        $rootNode = DriveNode::newInstance();
        $rootNode->childCount = 5;
        $subFolderNode = DriveNode::newInstance();
        $subFolderNode->parentNodeId = 1;
        $subFolderNode->childCount = 7;

        self::assertSame(7, CloudDriveAgentDriveStoreService::buildListingTotalCount($subFolderNode, false, null, 'next', 3), 'below the root no system folder is hidden: the counter');
        self::assertSame(5, CloudDriveAgentDriveStoreService::buildListingTotalCount($rootNode, true, null, 'next', 3), 'system nodes listed: the counter');
        self::assertSame(3, CloudDriveAgentDriveStoreService::buildListingTotalCount($rootNode, false, null, null, 3), 'a root hiding them on one page: its entries, not the counter');
        self::assertNull(CloudDriveAgentDriveStoreService::buildListingTotalCount($rootNode, false, null, 'next', 3), 'more pages: unknown, the cursor says more follow');
        self::assertNull(CloudDriveAgentDriveStoreService::buildListingTotalCount($rootNode, false, 'previous', null, 3), 'a later page: unknown');
    }

    public function testTheTransferSourceCarriesTheVersionAndTheBlobFactsOfD5(): void
    {
        $versionState = new stdClass();
        $versionState->driveFileVersion = (object)['id' => 31, 'driveBlobId' => 41, 'driveSpaceId' => 5, 'sizeBytes' => 12, 'sha256' => str_repeat('a', 64), 'contentType' => 'text/plain'];
        $versionState->blobState = DriveBlob::STATE_RELEASED;
        $driveTransferSource = DriveTransferSource::ofVersionState('plan.md', 21, $versionState);
        self::assertSame('plan.md', $driveTransferSource->name);
        self::assertSame(21, $driveTransferSource->driveNodeId);
        self::assertSame(31, $driveTransferSource->driveFileVersionId);
        self::assertSame(41, $driveTransferSource->driveBlob?->id);
        self::assertTrue($driveTransferSource->driveBlob?->isReadableByPeople());
        self::assertNull($driveTransferSource->driveBlob?->storageKey, 'the client never knows a storage key');
    }

    public function testTheStemMatchesFollowTheExactHitsAndKindsAndTagsFilter(): void
    {
        $exactNodes = new DriveNodes();
        $exactNode = self::buildNode(1, 'Gewinncodes.csv', 'text/csv');
        $exactNodes->add($exactNode);
        $candidateNodes = new DriveNodes();
        foreach ([self::buildNode(1, 'Gewinncodes.csv', 'text/csv'), self::buildNode(2, 'Gewinncode-Liste.pdf', 'application/pdf'), self::buildNode(3, 'Notizen.txt', 'text/plain')] as $candidateNode) {
            $candidateNodes->add($candidateNode);
        }
        $driveNameQuery = DriveNameQuery::fromQuery('Gewinncodes');
        $hitNodes = CloudDriveAgentDriveFileFinderService::mergeStemHits($exactNodes, $candidateNodes, $driveNameQuery, 10);
        $hitIds = array_map(static fn(DriveNode $driveNode): int => (int)$driveNode->id, $hitNodes->getElements());
        self::assertSame(1, $hitIds[0], 'the exact hit first');
        self::assertNotContains(3, $hitIds);
        self::assertSame(count($hitIds), count(array_unique($hitIds)), 'no node twice');

        self::assertTrue(CloudDriveAgentDriveFileFinderService::matchesKinds(self::buildNode(2, 'a.pdf', 'application/pdf'), [AgentDriveFindRequest::KIND_PDF]));
        self::assertFalse(CloudDriveAgentDriveFileFinderService::matchesKinds(self::buildNode(2, 'a.pdf', 'application/pdf'), [AgentDriveFindRequest::KIND_IMAGE]));
        // TEXT covers the CODE family too: JSON, YAML and scripts stay findable as text
        self::assertTrue(CloudDriveAgentDriveFileFinderService::matchesKinds(self::buildNode(5, 'config.json', 'application/json'), [AgentDriveFindRequest::KIND_TEXT]));
        self::assertTrue(CloudDriveAgentDriveFileFinderService::matchesKinds(self::buildNode(6, 'notes.md', 'text/markdown'), [AgentDriveFindRequest::KIND_TEXT]));
        self::assertFalse(CloudDriveAgentDriveFileFinderService::matchesKinds(self::buildNode(5, 'config.json', 'application/json'), [AgentDriveFindRequest::KIND_PDF]));
        $taggedNode = self::buildNode(4, 'logo.svg', 'image/svg+xml');
        $taggedNode->setTagList(['Logo', '2026']);
        self::assertTrue(CloudDriveAgentDriveFileFinderService::matchesTags($taggedNode, []));
        self::assertTrue(CloudDriveAgentDriveFileFinderService::matchesTags($taggedNode, ['logo']));
        self::assertTrue(CloudDriveAgentDriveFileFinderService::matchesTags($taggedNode, ['logo', '2026']));
        self::assertFalse(CloudDriveAgentDriveFileFinderService::matchesTags($taggedNode, ['logo', '2025']));
    }

    public function testAPrecheckWithoutFilesOfOtherSourcesRefusesNothingAndCallsNothing(): void
    {
        $this->recordingDriveService = new RecordingDriveService(static fn(): array => [500, ['error' => 'not expected']]);
        $this->recordingDriveService->install();
        $targetMount = new AgentDriveMount();
        $targetMount->storeName = CloudDriveAgentDriveStoreService::STORE_NAME;
        $targetMount->spaceKey = '12';
        $targetMount->mode = AgentDriveMount::MODE_WRITE_WITH_CONSENT;
        $drivePath = new AgentDrivePath();
        $drivePath->argument = 'drive/5';
        $drivePath->reference = 'drive/5';
        $drivePath->agentDriveMount = $targetMount;
        $callProvenance = (new ReflectionClass(AgentToolCallProvenance::class))->newInstanceWithoutConstructor();
        $agentDriveSaveRefusals = (new CloudDriveAgentDriveSavePrecheckService())->findSaveRefusals($callProvenance, [$drivePath], $targetMount, 'reports');
        self::assertSame(0, $agentDriveSaveRefusals->count());
        self::assertSame([], $this->recordingDriveService->requests, 'copies inside the drive have no flow rule');
    }

    protected static function buildNode(int $driveNodeId, string $name, string $contentType): DriveNode
    {
        /** @var DriveNode $driveNode */
        $driveNode = (new ReflectionClass(DriveNode::class))->newInstanceWithoutConstructor();
        $driveNode->id = $driveNodeId;
        $driveNode->name = $name;
        $driveNode->contentType = $contentType;
        $driveNode->nodeType = DriveNode::NODE_TYPE_FILE;
        $driveNode->tags = null;
        return $driveNode;
    }
}
