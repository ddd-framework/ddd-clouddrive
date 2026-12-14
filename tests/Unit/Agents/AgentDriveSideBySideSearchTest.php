<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents;

use DDD\Domain\AI\Entities\Connections\Adapters\AgentConnectionDriveItem;
use DDD\Domain\AI\Entities\Drives\AgentDriveFindRequest;
use DDD\Domain\CloudDrive\Entities\AI\Search\DriveMountSearchPlan;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalItem;
use DDD\Domain\CloudDrive\Entities\Remote\DriveServiceCall;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAgentStoreService;
use DDD\Domain\CloudDrive\Services\AI\MountSearches\CloudDriveAgentDriveMountSearchLoaderService;
use DDD\Domain\CloudDrive\Services\Remote\DriveCallContextSigner;
use DDD\Tests\CloudDrive\Unit\Foundation\WaitRecordingDriveServiceClient;
use PHPUnit\Framework\TestCase;

/**
 * The parts of ddd-agents' side-by-side `findFiles` on the drive's side: the C3 call as one prepared request and its
 * answer read back, the pages ranked together only for a first search by words over every mount, the kinds of a
 * connected drive checked with our file families, and the filters a connected drive cannot apply named.
 */
class AgentDriveSideBySideSearchTest extends TestCase
{
    public function testTheCallIsPreparedAsOneRequestWithCredentialAndContextAndItsAnswerIsRead(): void
    {
        $driveServiceClient = new WaitRecordingDriveServiceClient();
        $driveServiceClient->setSettings(['url' => 'http://drive.test', 'credential' => 'secret-credential', 'timeoutSeconds' => 12, 'clientCertificatePath' => '/certs/client.pem']);
        $driveServiceClient->setDriveCallContextSigner(new DriveCallContextSigner('host-1', 'key-1', sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())));
        $driveServiceCall = DriveServiceCall::create('GET', '/spaces/7/search');
        $driveServiceCall->query = ['query' => 'Vertrag', 'inContent' => true];

        $drivePreparedRequest = $driveServiceClient->prepareJsonRequest($driveServiceCall, DriveCallContext::forSystem('test'));

        self::assertSame('GET', $drivePreparedRequest->method);
        self::assertStringStartsWith('http://drive.test/api/drive/spaces/7/search?', $drivePreparedRequest->url);
        self::assertStringContainsString('query=Vertrag', $drivePreparedRequest->url);
        self::assertSame('Bearer secret-credential', $drivePreparedRequest->headers['Authorization']);
        self::assertArrayHasKey(WaitRecordingDriveServiceClient::HEADER_CONTEXT, $drivePreparedRequest->headers, 'a fresh call context for exactly this call');
        self::assertSame(12.0, $drivePreparedRequest->timeoutSeconds);
        self::assertSame('/certs/client.pem', $drivePreparedRequest->clientCertificatePath);
        self::assertNull($drivePreparedRequest->body);

        $driveServiceResponse = $driveServiceClient->buildJsonResponseOfAttemptAnswer(200, ['content-type' => 'application/json'], '{"isContentSearchAvailable":true,"nextContinuation":"20"}');
        self::assertTrue((bool)$driveServiceResponse->get('isContentSearchAvailable'));
        self::assertSame('20', $driveServiceResponse->get('nextContinuation'));
    }

    public function testPagesAreRankedTogetherOnlyForAFirstSearchByWordsOverEveryMount(): void
    {
        $firstPlan = $this->buildPlan(['query' => 'Vertrag', 'inContent' => true, 'continuation' => null, 'limit' => 20]);
        $secondPlan = $this->buildPlan(['query' => 'Vertrag', 'inContent' => true, 'continuation' => null, 'limit' => 20]);
        self::assertTrue(CloudDriveAgentDriveMountSearchLoaderService::areRankedTogether([$firstPlan, $secondPlan]));
        self::assertFalse(CloudDriveAgentDriveMountSearchLoaderService::areRankedTogether([$firstPlan]), 'one page: ranked alone');
        self::assertFalse(CloudDriveAgentDriveMountSearchLoaderService::areRankedTogether([$firstPlan, $this->buildPlan(['query' => 'Vertrag', 'inContent' => true, 'continuation' => '20'])]), 'a later page: ranked per mount');
        self::assertFalse(CloudDriveAgentDriveMountSearchLoaderService::areRankedTogether([$firstPlan, $this->buildPlan(['query' => 'Vertrag', 'inContent' => null])]), 'names only');
    }

    public function testTheKindsOfAConnectedDriveAreCheckedWithOurFileFamilies(): void
    {
        $vectorPicture = $this->buildItem(AgentConnectionDriveItem::KIND_FILE, 'image/svg+xml', 'logo.svg');
        $markdownText = $this->buildItem(AgentConnectionDriveItem::KIND_FILE, 'text/markdown', 'notes.md');
        $jsonData = $this->buildItem(AgentConnectionDriveItem::KIND_FILE, 'application/json', 'export.json');
        $nativeDocument = $this->buildItem(AgentConnectionDriveItem::KIND_GOOGLE_DOC, 'application/vnd.google-apps.document', 'Angebot');
        $folder = $this->buildItem(AgentConnectionDriveItem::KIND_FOLDER, 'application/vnd.google-apps.folder', 'Reports');

        self::assertFalse(ExternalDriveAgentStoreService::matchesKindsOfItem($vectorPicture, [AgentDriveFindRequest::KIND_TEXT]), 'an SVG is family VECTOR, no TEXT');
        self::assertTrue(ExternalDriveAgentStoreService::matchesKindsOfItem($markdownText, [AgentDriveFindRequest::KIND_TEXT]));
        self::assertTrue(ExternalDriveAgentStoreService::matchesKindsOfItem($jsonData, [AgentDriveFindRequest::KIND_TEXT]), 'TEXT takes code and data files, as in our drive');
        self::assertTrue(ExternalDriveAgentStoreService::matchesKindsOfItem($nativeDocument, [AgentDriveFindRequest::KIND_DOCUMENT]));
        self::assertTrue(ExternalDriveAgentStoreService::matchesKindsOfItem($nativeDocument, [AgentDriveFindRequest::KIND_GOOGLE_DOC]));
        self::assertFalse(ExternalDriveAgentStoreService::matchesKindsOfItem($folder, [AgentDriveFindRequest::KIND_TEXT]));
        self::assertTrue(ExternalDriveAgentStoreService::matchesKindsOfItem($folder, [AgentDriveFindRequest::KIND_FOLDER]));
        self::assertTrue(ExternalDriveAgentStoreService::matchesKindsOfItem($vectorPicture, []), 'no kinds: every item');
    }

    public function testAConnectedDriveNamesTheFiltersOnlyOurDriveKnows(): void
    {
        $agentDriveFindRequest = new AgentDriveFindRequest();
        self::assertSame([], ExternalDriveAgentStoreService::findRequestedOwnDriveOnlyFilters($agentDriveFindRequest));
        $agentDriveFindRequest->uploadedByMe = true;
        $agentDriveFindRequest->origins = [AgentDriveFindRequest::ORIGIN_UPLOAD];
        self::assertSame(['uploadedBy', 'origins'], ExternalDriveAgentStoreService::findRequestedOwnDriveOnlyFilters($agentDriveFindRequest));
    }

    /** @param array<string, mixed> $searchParameters */
    protected function buildPlan(array $searchParameters): DriveMountSearchPlan
    {
        $driveMountSearchPlan = new DriveMountSearchPlan();
        $driveMountSearchPlan->searchParameters = $searchParameters;
        return $driveMountSearchPlan;
    }

    protected function buildItem(string $kind, string $mimeType, string $displayName): DriveExternalItem
    {
        $driveExternalItem = new DriveExternalItem();
        $driveExternalItem->kind = $kind;
        $driveExternalItem->mimeType = $mimeType;
        $driveExternalItem->displayName = $displayName;
        return $driveExternalItem;
    }
}
