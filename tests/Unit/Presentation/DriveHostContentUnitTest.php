<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Presentation;

use DDD\Domain\CloudDrive\Entities\Content\DriveArchiveContentToken;
use DDD\Domain\CloudDrive\Entities\Content\DriveContentGrant;
use DDD\Domain\CloudDrive\Entities\Remote\DriveServiceRequestParts;
use DDD\Domain\CloudDrive\Entities\Content\DriveContentToken;
use DDD\Domain\CloudDrive\Entities\Content\DriveExternalContentToken;
use DDD\Domain\CloudDrive\Entities\Content\DriveFileCard;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItem;
use DDD\Domain\CloudDrive\Entities\Uploads\DriveUploadReservation;
use DDD\Domain\CloudDrive\Services\Content\DriveHostUrlsService;
use DDD\Domain\CloudDrive\Services\Content\DriveUploadBytesService;
use DDD\Domain\CloudDrive\Services\DriveContentTokensService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Libs\JWTPayload;
use DDD\Infrastructure\Services\DDDService;
use DDD\Presentation\Api\Admin\CloudDrive\CloudDriveControllerTrait;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveChildrenGetRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveUploadCompleteRequestDto;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * The host's own pieces of the byte path without a service: its content tokens (own secret, no fallback, expired vs
 * forged), the URLs it mints (thumbnails of released raster images only, cards, deep links), the reservation as the
 * browser sees it, the byte route of a reservation and the parameters a route forwards.
 */
class DriveHostContentUnitTest extends TestCase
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

    public function testATokenWithoutABaseKeyIsRefusedAndNeverFallsBackToAppSecret(): void
    {
        $driveContentTokensService = new DriveContentTokensService();
        $previousAppSecret = getenv('APP_SECRET');
        putenv('APP_SECRET=an-app-secret-long-enough-for-a-key');
        $_ENV['APP_SECRET'] = 'an-app-secret-long-enough-for-a-key';
        $driveContentTokensService->setSecret('');
        try {
            $this->expectException(InternalErrorException::class);
            $this->expectExceptionMessage(JWTPayload::ENV_HASH_KEY);
            $driveContentTokensService->createToken($this->buildToken(time() + 60));
        } finally {
            $driveContentTokensService->setSecret(null);
            unset($_ENV['APP_SECRET']);
            putenv($previousAppSecret === false ? 'APP_SECRET' : 'APP_SECRET=' . $previousAppSecret);
        }
    }

    public function testEveryKindIsAPurposeJwtThatNeverPassesAsAPlainOrAnotherKindsToken(): void
    {
        $driveContentTokensService = $this->getDriveContentTokensService();
        $contentToken = $driveContentTokensService->createToken($this->buildToken(time() + 60));
        $driveArchiveContentToken = new DriveArchiveContentToken();
        $driveArchiveContentToken->driveArchiveId = 12;
        $driveArchiveContentToken->driveSpaceId = 3;
        $driveArchiveContentToken->expiresAt = time() + 60;
        $archiveToken = $driveContentTokensService->createArchiveToken($driveArchiveContentToken);

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_\-]+\.[A-Za-z0-9_\-]+\.[A-Za-z0-9_\-]+$/', $contentToken, 'the route requirement of the content token');
        $this->assertLessThanOrEqual(DriveContentTokensService::MAX_TOKEN_LENGTH, strlen($contentToken));
        $this->assertFalse(JWTPayload::getParametersFromJWT($contentToken), 'never a login token');
        $this->assertSame(5, JWTPayload::getParametersFromJWT($contentToken, DriveContentTokensService::PURPOSE_CONTENT)['n'] ?? null);
        $this->assertFalse(JWTPayload::getParametersFromJWT($contentToken, DriveContentTokensService::PURPOSE_ARCHIVE));
        $this->assertSame(12, JWTPayload::getParametersFromJWT($archiveToken, DriveContentTokensService::PURPOSE_ARCHIVE)['z'] ?? null);
        $this->assertNull($driveContentTokensService->readTokenIgnoringExpiry(str_repeat('a', DriveContentTokensService::MAX_TOKEN_LENGTH + 1)));
    }

    public function testAnExpiredTokenIsToldApartFromAForgedOneAndKindsDoNotMix(): void
    {
        $driveContentTokensService = $this->getDriveContentTokensService();
        $expiredToken = $driveContentTokensService->createToken($this->buildToken(time() - 1));
        $this->assertNull($driveContentTokensService->readToken($expiredToken));
        $this->assertSame(5, $driveContentTokensService->readTokenIgnoringExpiry($expiredToken)?->driveNodeId);
        $this->assertNull($driveContentTokensService->readTokenIgnoringExpiry($expiredToken . 'x'));
        $validToken = $driveContentTokensService->createToken($this->buildToken(time() + 60));
        $this->assertSame(0, $driveContentTokensService->readToken($validToken)?->driveFileVersionId);
        $this->assertNull($driveContentTokensService->readExternalToken($validToken));
        $driveExternalContentToken = new DriveExternalContentToken();
        $driveExternalContentToken->driveExternalItemId = 3;
        $driveExternalContentToken->providerRevision = 'r1';
        $driveExternalContentToken->format = 'ORIGINAL';
        $driveExternalContentToken->accountId = 4;
        $driveExternalContentToken->expiresAt = time() + 60;
        $externalToken = $driveContentTokensService->createExternalToken($driveExternalContentToken);
        $this->assertNull($driveContentTokensService->readToken($externalToken));
        $this->assertSame(3, $driveContentTokensService->readExternalToken($externalToken)?->driveExternalItemId);
        $driveContentTokensService->setSecret('another-host-secret-0123456789');
        $this->assertNull($driveContentTokensService->readTokenIgnoringExpiry($validToken));
    }

    public function testThumbnailsOnlyForReleasedRasterImagesAndCardsGetHostUrlsAndADeepLink(): void
    {
        $driveHostUrlsService = new DriveHostUrlsService();
        $imageItem = $this->buildListItem('image/png', 'CLEAN');
        $driveHostUrlsService->applyToListItem($imageItem);
        $this->assertStringStartsWith('/api/public/drive/content/', (string)$imageItem->thumbnailUrl);
        $thumbnailToken = $this->getDriveContentTokensService()->readToken(substr((string)$imageItem->thumbnailUrl, strlen('/api/public/drive/content/')));
        $this->assertSame(DriveContentGrant::PURPOSE_THUMBNAIL, $thumbnailToken?->purpose);
        $this->assertSame(0, $thumbnailToken?->driveFileVersionId);
        foreach ([$this->buildListItem('image/png', 'PENDING'), $this->buildListItem('image/svg+xml', 'CLEAN'), $this->buildListItem('application/pdf', 'CLEAN')] as $otherItem) {
            $driveHostUrlsService->applyToListItem($otherItem);
            $this->assertNull($otherItem->thumbnailUrl);
        }
        $driveFileCard = new DriveFileCard();
        $driveFileCard->reference = 'drive/12';
        $driveFileCard->contentType = 'image/jpeg';
        $driveHostUrlsService->applyToFileCard($driveFileCard);
        $this->assertNotNull($driveFileCard->downloadUrl);
        $this->assertSame($driveFileCard->inlineUrl, $driveFileCard->thumbnailUrl);
        $blockedCard = new DriveFileCard();
        $blockedCard->reference = 'drive/13';
        $blockedCard->state = 'blocked';
        $driveHostUrlsService->applyToFileCard($blockedCard);
        $this->assertNull($blockedCard->downloadUrl);
        if ($driveHostUrlsService->getAdminLinkTemplate() === null) {
            $this->assertNull($driveHostUrlsService->buildAdminLink(1, 2, null, 'a b'));
        }
    }

    public function testAReservationReachesTheBrowserWithoutTheHostsByteRouteAndToken(): void
    {
        $driveUploadReservation = new DriveUploadReservation();
        $driveUploadReservation->driveBlobId = 4;
        $driveUploadReservation->uploadToken = 'secret-token';
        $driveUploadReservation->partUploadUrlPrefix = '/drive-content/uploads/parts';
        $driveUploadBytesService = new DriveUploadBytesService();
        $driveUploadTarget = $driveUploadBytesService->findUploadTargetOfReservation($driveUploadReservation, 2);
        $this->assertSame(['/drive-content/uploads/parts/2', 'secret-token'], [$driveUploadTarget->bytePath, $driveUploadTarget->uploadToken]);
        DriveUploadBytesService::stripHostOnlyFields($driveUploadReservation);
        $this->assertNull($driveUploadReservation->uploadToken);
        $this->assertNull($driveUploadReservation->partUploadUrlPrefix);
        $this->expectException(BadRequestException::class);
        $driveUploadBytesService->findUploadTargetOfReservation($driveUploadReservation, 2);
    }

    public function testABodyWithoutContentLengthIsRefused(): void
    {
        $request = Request::create('/uploads', 'PUT', [], [], [], [], 'bytes');
        $request->headers->remove('Content-Length');
        $this->expectException(BadRequestException::class);
        DriveUploadBytesService::requireContentLength($request);
    }

    public function testARouteForwardsQueryAndBodyParametersButNoPathOrHostOnlyOnes(): void
    {
        $childrenRequestDto = new DriveChildrenGetRequestDto();
        $childrenRequestDto->driveSpaceId = 3;
        $childrenRequestDto->recursive = true;
        $childrenRequestDto->query = 'report';
        $driveServiceRequestParts = $this->buildRequestParts($childrenRequestDto, []);
        $this->assertSame(['recursive' => true, 'query' => 'report'], $driveServiceRequestParts->query);
        $this->assertSame([], $driveServiceRequestParts->body);
        $completeRequestDto = new DriveUploadCompleteRequestDto();
        $completeRequestDto->driveBlobId = 9;
        $completeRequestDto->name = 'a.txt';
        $completeRequestDto->agentConversationId = 5;
        $completeRequestDto->scanWaitSeconds = 3;
        $driveServiceRequestParts = $this->buildRequestParts($completeRequestDto, ['agentConversationId']);
        $this->assertSame([], $driveServiceRequestParts->query);
        $this->assertSame(['name' => 'a.txt', 'scanWaitSeconds' => 3], $driveServiceRequestParts->body);
    }

    protected function buildRequestParts(object $requestDto, array $excludedParameterNames): DriveServiceRequestParts
    {
        $controller = new class {
            use CloudDriveControllerTrait;
        };
        return $controller::buildDriveServiceRequestParts($requestDto, $excludedParameterNames);
    }

    protected function buildListItem(string $contentType, string $scanStatus): DriveNodeListItem
    {
        $driveNodeListItem = new DriveNodeListItem();
        $driveNodeListItem->id = 21;
        $driveNodeListItem->nodeType = DriveNode::NODE_TYPE_FILE;
        $driveNodeListItem->contentType = $contentType;
        $driveNodeListItem->scanStatus = $scanStatus;
        return $driveNodeListItem;
    }

    protected function buildToken(int $expiresAt): DriveContentToken
    {
        $driveContentToken = new DriveContentToken();
        $driveContentToken->driveNodeId = 5;
        $driveContentToken->driveFileVersionId = 0;
        $driveContentToken->purpose = DriveContentGrant::PURPOSE_DOWNLOAD;
        $driveContentToken->accountId = 7;
        $driveContentToken->expiresAt = $expiresAt;
        return $driveContentToken;
    }

    protected function getDriveContentTokensService(): DriveContentTokensService
    {
        /** @var DriveContentTokensService $driveContentTokensService */
        $driveContentTokensService = DDDService::instance()->getService(DriveContentTokensService::class);
        return $driveContentTokensService;
    }
}
