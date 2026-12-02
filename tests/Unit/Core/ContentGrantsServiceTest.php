<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Core;

use DDD\Domain\CloudDrive\Entities\Content\DriveContentGrant;
use DDD\Domain\CloudDrive\Services\DriveContentGrantsService;
use DDD\Domain\CloudDrive\Services\DriveContentTokensService;
use DDD\Infrastructure\Services\DDDService;

/**
 * The host's URLs: the service answers grants and cards without a URL, the client mints its own content URL (a signed
 * token of the host, version 0 = current) in one place.
 */
class ContentGrantsServiceTest extends DriveClientServicesTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        static::getDriveContentTokensService()->setSecret(str_repeat('s', 32));
    }

    protected function tearDown(): void
    {
        static::getDriveContentTokensService()->setSecret(null);
        parent::tearDown();
    }

    public function testCreateContentGrantMintsTheHostUrlOfTheCheckedVersion(): void
    {
        $this->queueJson('{"grant":{"purpose":"INLINE","url":"","fileName":"a.png","driveNodeId":40,"driveFileVersionId":402,"isInline":true}}');
        $driveContentGrant = $this->asSystem(fn() => static::getDriveContentGrantsService()->createContentGrant(40, DriveContentGrant::PURPOSE_INLINE, 402));
        $this->assertSame('/api/drive/nodes/40/content?purpose=INLINE&versionId=402', $this->findRequestPath(0));
        $contentUrlPrefix = static::getDriveContentTokensService()->getContentUrlPrefix() . '/';
        $this->assertStringStartsWith($contentUrlPrefix, $driveContentGrant->url);
        $driveContentToken = static::getDriveContentTokensService()->readToken(substr($driveContentGrant->url, strlen($contentUrlPrefix)));
        $this->assertNotNull($driveContentToken);
        $this->assertSame(40, $driveContentToken->driveNodeId);
        $this->assertSame(402, $driveContentToken->driveFileVersionId);
        $this->assertSame(DriveContentGrant::PURPOSE_INLINE, $driveContentToken->purpose);
    }

    public function testFileCardsGetHostUrlsOnlyWhenReleased(): void
    {
        $this->queueJson('{"cards":{"elements":['
            . '{"reference":"drive/40","driveSpaceId":4,"name":"a.png","path":"/a.png","contentType":"image/png"},'
            . '{"reference":"drive/41","driveSpaceId":4,"name":"b.pdf","path":"/b.pdf","contentType":"application/pdf","state":"pending scan"},'
            . '{"reference":"drive/42","driveSpaceId":4,"name":"docs","path":"/docs","isFolder":true}'
            . ']}}');
        $driveFileCards = $this->asSystem(fn() => static::getDriveContentGrantsService()->findFileCards(['drive/40', 'drive/41', 'drive/42', 'drive/40']));
        $this->assertSame(['references' => ['drive/40', 'drive/41', 'drive/42']], $this->findRequestBody(0));
        $cards = array_values($driveFileCards->getElements());
        $this->assertNotNull($cards[0]->downloadUrl);
        $this->assertNotNull($cards[0]->inlineUrl);
        $this->assertNotNull($cards[0]->thumbnailUrl);
        $this->assertNotNull($cards[0]->urlsExpireAt);
        $this->assertNull($cards[1]->downloadUrl);
        $this->assertNull($cards[2]->downloadUrl);
        $contentUrlPrefix = static::getDriveContentTokensService()->getContentUrlPrefix() . '/';
        $driveContentToken = static::getDriveContentTokensService()->readToken(substr((string)$cards[0]->downloadUrl, strlen($contentUrlPrefix)));
        $this->assertSame(0, $driveContentToken?->driveFileVersionId);
        $this->assertSame(DriveContentGrant::PURPOSE_DOWNLOAD, $driveContentToken?->purpose);
    }

    public function testNoReferenceNoCall(): void
    {
        $this->assertSame(0, static::getDriveContentGrantsService()->findFileCards([])->count());
        $this->assertCount(0, $this->requests);
    }

    public function testResolveInlineContentType(): void
    {
        $driveContentGrantsService = static::getDriveContentGrantsService();
        $this->assertSame(DriveContentGrantsService::TEXT_INLINE_CONTENT_TYPE, $driveContentGrantsService->resolveInlineContentType('text/markdown'));
        $this->assertSame('application/pdf', $driveContentGrantsService->resolveInlineContentType('application/pdf'));
        $this->assertNull($driveContentGrantsService->resolveInlineContentType('text/html'));
        $this->assertSame(40, DriveContentGrantsService::findNodeIdOfReference('drive/40'));
        $this->assertNull(DriveContentGrantsService::findNodeIdOfReference('media/40'));
    }

    public static function getDriveContentGrantsService(): DriveContentGrantsService
    {
        /** @var DriveContentGrantsService $driveContentGrantsService */
        $driveContentGrantsService = DDDService::instance()->getService(DriveContentGrantsService::class);
        return $driveContentGrantsService;
    }

    public static function getDriveContentTokensService(): DriveContentTokensService
    {
        /** @var DriveContentTokensService $driveContentTokensService */
        $driveContentTokensService = DDDService::instance()->getService(DriveContentTokensService::class);
        return $driveContentTokensService;
    }
}
