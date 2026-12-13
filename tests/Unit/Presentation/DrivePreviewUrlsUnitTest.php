<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Presentation;

use DDD\Domain\Common\Entities\Accounts\Account;
use DDD\Domain\CloudDrive\Entities\Content\DriveContentGrant;
use DDD\Domain\CloudDrive\Entities\Content\DriveContentToken;
use DDD\Domain\CloudDrive\Entities\Content\DriveFileCard;
use DDD\Domain\CloudDrive\Entities\Content\DriveFileCards;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItem;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItems;
use DDD\Domain\CloudDrive\Services\Content\DriveHostUrlsService;
use DDD\Domain\CloudDrive\Services\DriveCallContextProvider;
use DDD\Domain\CloudDrive\Services\DriveCallContextsService;
use DDD\Domain\CloudDrive\Services\DriveContentStreamsService;
use DDD\Domain\CloudDrive\Services\DriveContentTokensService;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceResponse;
use DDD\Infrastructure\Libs\JWTPayload;
use DDD\Infrastructure\Services\DDDService;
use PHPUnit\Framework\TestCase;

/**
 * Previews of pictures on the host's side: a list item with READY previews gets the URLs of its preview kinds (the
 * thumbnail is the 320 px preview), the URLs are the same for half their window and valid for at least the window,
 * the token carries the kind (`d`) only for a preview, and the fetch asks E3 for the preview with `cacheUntil` = the
 * token's end; every other item keeps the thumbnail of the original.
 */
class DrivePreviewUrlsUnitTest extends TestCase
{
    public const string SECRET = 'unit-test-host-secret-0123456789';

    protected function setUp(): void
    {
        parent::setUp();
        $this->getDriveContentTokensService()->setSecret(self::SECRET);
    }

    protected function tearDown(): void
    {
        $this->getDriveContentTokensService()->setSecret(null);
        parent::tearDown();
    }

    public function testAListItemWithReadyPreviewsGetsTheUrlsOfItsKinds(): void
    {
        $driveNodeListItem = $this->buildListItem('READY', ['THUMBNAIL', 'TILE']);
        (new DriveHostUrlsService())->applyToListItem($driveNodeListItem);

        $thumbnailToken = $this->readTokenOfUrl((string)$driveNodeListItem->thumbnailUrl);
        $this->assertSame(DriveContentToken::DERIVATIVE_THUMBNAIL, $thumbnailToken?->derivativeKind);
        $this->assertSame(44, $thumbnailToken?->driveFileVersionId, 'the version the previews belong to');
        $this->assertSame(DriveContentGrant::PURPOSE_THUMBNAIL, $thumbnailToken?->purpose);
        $this->assertSame(DriveContentToken::DERIVATIVE_TILE, $this->readTokenOfUrl((string)$driveNodeListItem->tileUrl)?->derivativeKind);
        $this->assertNull($driveNodeListItem->previewUrl, 'PREVIEW is not READY');
    }

    public function testAHeicPictureGetsItsTileAndPreviewButNoThumbnail(): void
    {
        $driveNodeListItem = $this->buildListItem('READY', ['THUMBNAIL', 'TILE', 'PREVIEW']);
        $driveNodeListItem->contentType = 'image/heic';
        (new DriveHostUrlsService())->applyToListItem($driveNodeListItem);
        $this->assertNull($driveNodeListItem->thumbnailUrl, 'a screen would open the original inline');
        $this->assertSame(DriveContentToken::DERIVATIVE_TILE, $this->readTokenOfUrl((string)$driveNodeListItem->tileUrl)?->derivativeKind);
        $this->assertSame(DriveContentToken::DERIVATIVE_PREVIEW, $this->readTokenOfUrl((string)$driveNodeListItem->previewUrl)?->derivativeKind);
    }

    public function testAFileCardWithReadyPreviewsGetsTheirUrls(): void
    {
        $driveFileCard = new DriveFileCard();
        $driveFileCard->reference = 'drive/21';
        $driveFileCard->contentType = 'image/jpeg';
        $driveFileCard->previewState = 'READY';
        $driveFileCard->previewKinds = ['THUMBNAIL', 'TILE', 'PREVIEW'];
        $driveFileCard->previewVersionId = 44;
        (new DriveHostUrlsService())->applyToFileCard($driveFileCard);
        $this->assertSame(DriveContentToken::DERIVATIVE_THUMBNAIL, $this->readTokenOfUrl((string)$driveFileCard->thumbnailUrl)?->derivativeKind);
        $this->assertSame(DriveContentToken::DERIVATIVE_TILE, $this->readTokenOfUrl((string)$driveFileCard->tileUrl)?->derivativeKind);
        $this->assertSame(DriveContentToken::DERIVATIVE_PREVIEW, $this->readTokenOfUrl((string)$driveFileCard->previewUrl)?->derivativeKind);
        $this->assertNull($this->readTokenOfUrl((string)$driveFileCard->inlineUrl)?->derivativeKind, 'the inline URL stays the original');

        $heicCard = new DriveFileCard();
        $heicCard->reference = 'drive/22';
        $heicCard->contentType = 'image/heic';
        $heicCard->previewState = 'READY';
        $heicCard->previewKinds = ['THUMBNAIL', 'TILE'];
        $heicCard->previewVersionId = 45;
        (new DriveHostUrlsService())->applyToFileCard($heicCard);
        $this->assertNull($heicCard->thumbnailUrl);
        $this->assertNotNull($heicCard->tileUrl);
    }

    public function testAnOfficeDocumentGetsItsPicturesLikeAPdfAndATextFileItsExcerptWithoutUrls(): void
    {
        $driveHostUrlsService = new DriveHostUrlsService();
        $officeItem = $this->buildListItem(DriveHostUrlsService::PREVIEW_STATE_READY, ['THUMBNAIL', 'TILE', 'PREVIEW']);
        $officeItem->contentType = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
        $driveHostUrlsService->applyToListItem($officeItem);
        $this->assertNotNull($officeItem->tileUrl);
        $this->assertNotNull($officeItem->previewUrl);

        $textItemValues = (object)[
            'id' => 22, 'nodeType' => DriveNode::NODE_TYPE_FILE, 'contentType' => 'text/markdown', 'scanStatus' => DriveHostUrlsService::SCAN_STATUS_CLEAN,
            'previewState' => 'READY', 'previewKinds' => [], 'previewVersionId' => 45, 'previewExcerpt' => "# Notes\n<b>not bold</b>",
        ];
        $textItem = new DriveNodeListItem();
        $textItem->setPropertiesFromObject($textItemValues);
        $driveHostUrlsService->applyToListItem($textItem);
        $this->assertSame("# Notes\n<b>not bold</b>", $textItem->previewExcerpt, 'the excerpt arrives as the service sent it');
        $this->assertNull($textItem->tileUrl);
        $this->assertNull($textItem->previewUrl);

        $textCardValues = (object)['previewState' => 'READY', 'previewExcerpt' => 'first line'];
        $textCard = new DriveFileCard();
        $textCard->setPropertiesFromObject($textCardValues);
        $this->assertSame('first line', $textCard->previewExcerpt);
        $this->assertSame('first line', json_decode($textCard->toJSON())->previewExcerpt ?? null, 'passed on to the host\'s readers');
    }

    public function testItemsWithoutReadyPreviewsKeepTheThumbnailOfTheOriginal(): void
    {
        $driveHostUrlsService = new DriveHostUrlsService();
        foreach ([$this->buildListItem('PENDING', []), $this->buildListItem('FAILED', []), $this->buildListItem(null, [])] as $driveNodeListItem) {
            $driveHostUrlsService->applyToListItem($driveNodeListItem);
            $thumbnailToken = $this->readTokenOfUrl((string)$driveNodeListItem->thumbnailUrl);
            $this->assertNotNull($thumbnailToken);
            $this->assertNull($thumbnailToken->derivativeKind);
            $this->assertSame(0, $thumbnailToken->driveFileVersionId);
            $this->assertNull($driveNodeListItem->tileUrl);
        }
    }

    public function testAPreviewUrlIsTheSameForHalfItsWindowAndValidForAtLeastTheWindow(): void
    {
        $driveHostUrlsService = new DriveHostUrlsService();
        $stepStart = intdiv(time(), 1800) * 1800;
        $firstUrl = $driveHostUrlsService->mintPreviewUrl(21, 44, DriveContentToken::DERIVATIVE_THUMBNAIL, $stepStart + 5);
        $laterUrl = $driveHostUrlsService->mintPreviewUrl(21, 44, DriveContentToken::DERIVATIVE_THUMBNAIL, $stepStart + 1799);
        $this->assertSame($firstUrl, $laterUrl, 'a second visit in the step asks for the cached URL');
        $this->assertNotSame($firstUrl, $driveHostUrlsService->mintPreviewUrl(21, 44, DriveContentToken::DERIVATIVE_THUMBNAIL, $stepStart + 1800));
        $this->assertSame($stepStart + 3600 + 1800, $driveHostUrlsService->findPreviewUrlExpiresAt($stepStart + 1799));
        $this->assertGreaterThanOrEqual(3600, $driveHostUrlsService->findPreviewUrlExpiresAt($stepStart + 1799) - ($stepStart + 1799), 'a tile scrolled to an hour later still loads');
    }

    public function testOnlyAPreviewTokenCarriesTheKindAndAForeignKindIsRefused(): void
    {
        $driveContentTokensService = $this->getDriveContentTokensService();
        $driveContentToken = new DriveContentToken();
        $driveContentToken->driveNodeId = 5;
        $driveContentToken->purpose = DriveContentGrant::PURPOSE_THUMBNAIL;
        $driveContentToken->expiresAt = time() + 60;
        $contentToken = $driveContentTokensService->createToken($driveContentToken);
        $this->assertArrayNotHasKey('d', JWTPayload::getParametersFromJWT($contentToken, DriveContentTokensService::PURPOSE_CONTENT) ?: []);
        $driveContentToken->derivativeKind = DriveContentToken::DERIVATIVE_PREVIEW;
        $this->assertSame('PREVIEW', $driveContentTokensService->readToken($driveContentTokensService->createToken($driveContentToken))?->derivativeKind);
        $foreignKindToken = JWTPayload::createJWTFromParameters(['n' => 5, 'v' => 0, 'p' => 'THUMBNAIL', 'd' => 'ORIGINAL'], 60, purpose: DriveContentTokensService::PURPOSE_CONTENT);
        $this->assertNull($driveContentTokensService->readToken($foreignKindToken));
    }

    public function testTheFetchOfAPreviewAsksForItWithTheEndOfItsWindow(): void
    {
        $recordingDriveServiceClient = new class extends DriveServiceClient {
            /** @var array<string, mixed>|null */
            public ?array $lastBody = null;

            public function requestJson(string $method, string $path, array $query = [], mixed $body = null, ?string $operationKey = null, ?DriveCallContext $driveCallContext = null, array $headers = []): DriveServiceResponse
            {
                $this->lastBody = $body;
                return new DriveServiceResponse(200, [], (object)['url' => '/drive-content/deliveries?token=t']);
            }
        };
        $driveContentStreamsService = new class ($recordingDriveServiceClient) extends DriveContentStreamsService {
            public function __construct(protected DriveServiceClient $recordingDriveServiceClient)
            {
            }

            public function requestDeliveryOfTokenForTest(DriveContentToken $driveContentToken): string
            {
                return $this->requestDeliveryOfToken($driveContentToken);
            }

            protected function getDriveServiceClient(): DriveServiceClient
            {
                return $this->recordingDriveServiceClient;
            }

            protected function buildCallContextOfToken(DriveContentToken $driveContentToken): DriveCallContext
            {
                return new DriveCallContext();
            }
        };
        $driveContentToken = new DriveContentToken();
        $driveContentToken->driveNodeId = 21;
        $driveContentToken->driveFileVersionId = 44;
        $driveContentToken->purpose = DriveContentGrant::PURPOSE_THUMBNAIL;
        $driveContentToken->expiresAt = 1_900_000_000;
        $driveContentStreamsService->requestDeliveryOfTokenForTest($driveContentToken);
        $this->assertSame(['driveNodeId' => 21, 'versionId' => 44, 'purpose' => 'THUMBNAIL'], $recordingDriveServiceClient->lastBody, 'content as before');

        $driveContentToken->derivativeKind = DriveContentToken::DERIVATIVE_TILE;
        $driveContentStreamsService->requestDeliveryOfTokenForTest($driveContentToken);
        $this->assertSame('TILE', $recordingDriveServiceClient->lastBody['derivative'] ?? null);
        $this->assertSame(1_900_000_000, $recordingDriveServiceClient->lastBody['cacheUntil'] ?? null);
    }

    /** @param string[] $previewKinds */
    public function testAListOfSixtyPicturesResolvesWhoItsUrlsAreForOnce(): void
    {
        $countingProvider = new class implements DriveCallContextProvider {
            public int $buildCount = 0;

            public function buildCallContext(?Account $authAccount): DriveCallContext
            {
                $this->buildCount++;
                $driveCallContext = new DriveCallContext();
                $driveCallContext->audience = DriveCallContext::AUDIENCE_SHARED;
                $driveCallContext->principalKey = DriveCallContext::principalKeyOfAccount(9);
                $driveCallContext->onBehalfOfPrincipalKey = DriveCallContext::principalKeyOfAccount(5);
                return $driveCallContext;
            }

            public function buildOwnDriveScopeKey(int $ownerAccountId): string
            {
                return 'agentDrive:account:' . $ownerAccountId;
            }
        };
        $driveCallContextsService = new class ($countingProvider) extends DriveCallContextsService {
            public function __construct(protected DriveCallContextProvider $testProvider)
            {
            }

            public function getDriveCallContextProvider(): DriveCallContextProvider
            {
                return $this->testProvider;
            }
        };
        $driveHostUrlsService = new class ($driveCallContextsService) extends DriveHostUrlsService {
            public function __construct(protected DriveCallContextsService $testContexts)
            {
            }

            protected function getDriveCallContextsService(): DriveCallContextsService
            {
                return $this->testContexts;
            }

            protected function findCurrentAccountId(): ?int
            {
                return 5;
            }
        };
        $driveNodeListItems = new DriveNodeListItems();
        for ($itemNumber = 1; $itemNumber <= 60; $itemNumber++) {
            $driveNodeListItem = $this->buildListItem('READY', ['THUMBNAIL', 'TILE', 'PREVIEW']);
            $driveNodeListItem->id = $itemNumber;
            $driveNodeListItems->add($driveNodeListItem);
        }
        $driveFileCards = new DriveFileCards();
        for ($cardNumber = 1; $cardNumber <= 20; $cardNumber++) {
            $driveFileCard = new DriveFileCard();
            $driveFileCard->reference = 'drive/' . $cardNumber;
            $driveFileCard->contentType = 'image/jpeg';
            $driveFileCards->add($driveFileCard);
        }

        $driveHostUrlsService->applyToListItems($driveNodeListItems);
        $this->assertSame(3, $countingProvider->buildCount, 'account, on behalf of and acting account: once for the list, not once per URL');
        $driveHostUrlsService->applyToFileCards($driveFileCards);
        $this->assertSame(6, $countingProvider->buildCount, 'once for the cards');

        foreach ($driveNodeListItems->getElements() as $driveNodeListItem) {
            foreach ([$driveNodeListItem->thumbnailUrl, $driveNodeListItem->tileUrl, $driveNodeListItem->previewUrl] as $previewUrl) {
                $driveContentToken = $this->readTokenOfUrl((string)$previewUrl);
                $this->assertSame($driveNodeListItem->id, $driveContentToken?->driveNodeId);
                $this->assertSame([5, DriveCallContext::AUDIENCE_SHARED, 5, 9], [$driveContentToken->accountId, $driveContentToken->audience, $driveContentToken->onBehalfOfAccountId, $driveContentToken->actingAccountId]);
            }
        }
        foreach ($driveFileCards->getElements() as $driveFileCard) {
            $driveContentToken = $this->readTokenOfUrl((string)$driveFileCard->downloadUrl);
            $this->assertSame('drive/' . $driveContentToken?->driveNodeId, $driveFileCard->reference);
            $this->assertSame([5, DriveCallContext::AUDIENCE_SHARED, 5, 9], [$driveContentToken->accountId, $driveContentToken->audience, $driveContentToken->onBehalfOfAccountId, $driveContentToken->actingAccountId]);
        }

        $foldersOnly = new DriveNodeListItems();
        $folderListItem = new DriveNodeListItem();
        $folderListItem->id = 99;
        $folderListItem->nodeType = DriveNode::NODE_TYPE_FOLDER;
        $foldersOnly->add($folderListItem);
        $driveHostUrlsService->applyToListItems($foldersOnly);
        $this->assertSame(6, $countingProvider->buildCount, 'a list without files resolves nobody');
    }

    public function testAnOverrideOfBuildContentTokenStillBuildsEveryTokenOfAList(): void
    {
        // a host that restricts its tokens in buildContentToken(): lists, cards and single URLs keep going through it
        $restrictingHostUrlsService = new class extends DriveHostUrlsService {
            public int $buildCount = 0;

            protected function buildContentToken(int $driveNodeId, ?int $driveFileVersionId, string $purpose, ?int $expiresAt = null): DriveContentToken
            {
                $this->buildCount++;
                $driveContentToken = parent::buildContentToken($driveNodeId, $driveFileVersionId, $purpose, $expiresAt);
                $driveContentToken->audience = DriveCallContext::AUDIENCE_SHARED;
                return $driveContentToken;
            }
        };
        $driveNodeListItems = new DriveNodeListItems();
        for ($itemNumber = 1; $itemNumber <= 3; $itemNumber++) {
            $driveNodeListItem = $this->buildListItem('READY', ['THUMBNAIL', 'TILE', 'PREVIEW']);
            $driveNodeListItem->id = $itemNumber;
            $driveNodeListItems->add($driveNodeListItem);
        }
        $plainListItem = $this->buildListItem(null, []);
        $plainListItem->id = 4;
        $driveNodeListItems->add($plainListItem);
        $driveFileCards = new DriveFileCards();
        $driveFileCard = new DriveFileCard();
        $driveFileCard->reference = 'drive/7';
        $driveFileCard->contentType = 'image/jpeg';
        $driveFileCard->previewState = 'READY';
        $driveFileCard->previewKinds = ['TILE'];
        $driveFileCard->previewVersionId = 44;
        $driveFileCards->add($driveFileCard);

        $restrictingHostUrlsService->applyToListItems($driveNodeListItems);
        $this->assertSame(10, $restrictingHostUrlsService->buildCount, 'three previews of three pictures and the original of the fourth: each through the override');
        $restrictingHostUrlsService->applyToFileCards($driveFileCards);
        $this->assertSame(13, $restrictingHostUrlsService->buildCount, 'download, inline and tile of the card');
        $singleUrl = $restrictingHostUrlsService->mintPreviewUrl(8, 44, DriveContentToken::DERIVATIVE_TILE);
        $this->assertSame(14, $restrictingHostUrlsService->buildCount);

        $mintedUrls = [$singleUrl, $driveFileCard->downloadUrl, $driveFileCard->inlineUrl, $driveFileCard->tileUrl, $plainListItem->thumbnailUrl];
        foreach (array_slice($driveNodeListItems->getElements(), 0, 3) as $driveNodeListItem) {
            array_push($mintedUrls, $driveNodeListItem->thumbnailUrl, $driveNodeListItem->tileUrl, $driveNodeListItem->previewUrl);
        }
        foreach ($mintedUrls as $mintedUrl) {
            $this->assertSame(DriveCallContext::AUDIENCE_SHARED, $this->readTokenOfUrl((string)$mintedUrl)?->audience, 'the override\'s restriction holds for ' . $mintedUrl);
        }
    }

    protected function buildListItem(?string $previewState, array $previewKinds): DriveNodeListItem
    {
        $driveNodeListItem = new DriveNodeListItem();
        $driveNodeListItem->id = 21;
        $driveNodeListItem->nodeType = DriveNode::NODE_TYPE_FILE;
        $driveNodeListItem->contentType = 'image/png';
        $driveNodeListItem->scanStatus = DriveHostUrlsService::SCAN_STATUS_CLEAN;
        $driveNodeListItem->previewState = $previewState;
        $driveNodeListItem->previewKinds = $previewKinds;
        $driveNodeListItem->previewVersionId = $previewState === null ? null : 44;
        return $driveNodeListItem;
    }

    protected function readTokenOfUrl(string $url): ?DriveContentToken
    {
        $driveContentTokensService = $this->getDriveContentTokensService();
        $prefix = $driveContentTokensService->getContentUrlPrefix() . '/';
        return str_starts_with($url, $prefix) ? $driveContentTokensService->readToken(substr($url, strlen($prefix))) : null;
    }

    protected function getDriveContentTokensService(): DriveContentTokensService
    {
        /** @var DriveContentTokensService $driveContentTokensService */
        $driveContentTokensService = DDDService::instance()->getService(DriveContentTokensService::class);
        return $driveContentTokensService;
    }
}
