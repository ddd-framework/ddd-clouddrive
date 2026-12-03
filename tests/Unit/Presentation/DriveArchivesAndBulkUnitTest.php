<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Presentation;

use DDD\Domain\CloudDrive\Entities\Archives\DriveArchiveSkippedItems;
use DDD\Domain\CloudDrive\Entities\Content\DriveArchiveContentToken;
use DDD\Domain\CloudDrive\Entities\Content\DriveContentToken;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalBulkItemResult;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalBulkItemResults;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeBulkResult;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeBulkSkip;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAdminService;
use DDD\Domain\CloudDrive\Services\DriveArchivesService;
use DDD\Domain\CloudDrive\Services\DriveContentTokensService;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceResponse;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\ForbiddenException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Infrastructure\Services\DDDService;
use PHPUnit\Framework\TestCase;

/**
 * The host's side of ZIP downloads and of the bulk routes of connected drives without a service: the archive token
 * (its own kind next to a file's and an external item's), the answer of E5 / K18 as the host's archive, and the result
 * per item of a bulk call (one refused item never stops the others).
 */
class DriveArchivesAndBulkUnitTest extends TestCase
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

    public function testTheArchiveTokenIsAKindOfItsOwn(): void
    {
        $driveContentTokensService = $this->getDriveContentTokensService();
        $driveArchiveContentToken = new DriveArchiveContentToken();
        $driveArchiveContentToken->driveArchiveId = 12;
        $driveArchiveContentToken->driveSpaceId = 3;
        $driveArchiveContentToken->isExternal = true;
        $driveArchiveContentToken->accountId = 7;
        $driveArchiveContentToken->audience = 'INTERNAL';
        $driveArchiveContentToken->expiresAt = time() + 60;
        $archiveToken = $driveContentTokensService->createArchiveToken($driveArchiveContentToken);
        $readToken = $driveContentTokensService->readArchiveTokenIgnoringExpiry($archiveToken);
        $this->assertSame(12, $readToken?->driveArchiveId);
        $this->assertSame(3, $readToken->driveSpaceId);
        $this->assertTrue($readToken->isExternal);
        $this->assertSame(7, $readToken->accountId);
        $this->assertFalse($readToken->isExpired());
        $this->assertNull($driveContentTokensService->readTokenIgnoringExpiry($archiveToken), 'never read as a file\'s token');
        $this->assertNull($driveContentTokensService->readExternalTokenIgnoringExpiry($archiveToken), 'never read as an external item\'s token');
        $this->assertNull($driveContentTokensService->readArchiveTokenIgnoringExpiry($archiveToken . 'x'), 'forged');

        $driveContentToken = new DriveContentToken();
        $driveContentToken->driveNodeId = 5;
        $driveContentToken->driveFileVersionId = 0;
        $driveContentToken->purpose = 'DOWNLOAD';
        $driveContentToken->expiresAt = time() + 60;
        $this->assertNull($driveContentTokensService->readArchiveTokenIgnoringExpiry($driveContentTokensService->createToken($driveContentToken)), 'a file\'s token is no archive token');
        $driveArchiveContentToken->expiresAt = time() - 1;
        $this->assertTrue($driveContentTokensService->readArchiveTokenIgnoringExpiry($driveContentTokensService->createArchiveToken($driveArchiveContentToken))?->isExpired());
    }

    public function testTheServicesAnswerBecomesTheHostsArchive(): void
    {
        $driveServiceResponse = new DriveServiceResponse(200, [], json_decode((string)json_encode([
            'driveArchiveId' => 9,
            'fileName' => 'Berichte.zip',
            'fileCount' => 3,
            'folderCount' => 1,
            'totalBytes' => 1234,
            'expiresAt' => '2026-12-03 12:15:00',
            'skippedItems' => ['elements' => [['path' => 'Berichte/x.pdf', 'reasonCode' => 'PENDING', 'reason' => 'not checked yet']]],
        ])));
        $driveArchive = DriveArchivesService::buildArchive($driveServiceResponse);
        $this->assertSame(9, $driveArchive->driveArchiveId);
        $this->assertSame('Berichte.zip', $driveArchive->fileName);
        $this->assertSame(1234, $driveArchive->totalBytes);
        $this->assertSame('2026-12-03', $driveArchive->expiresAt?->format('Y-m-d'));
        $this->assertInstanceOf(DriveArchiveSkippedItems::class, $driveArchive->skippedItems);
        $this->assertSame('PENDING', $driveArchive->skippedItems->first()?->reasonCode);
    }

    public function testABulkSkipKeepsTheServicesReasonCode(): void
    {
        $driveServiceResponse = new DriveServiceResponse(200, [], json_decode((string)json_encode(['result' => [
            'driveNodeIds' => [4],
            'skipped' => ['elements' => [
                ['driveNodeId' => 5, 'reasonCode' => 'NAME_TAKEN', 'reason' => 'the name exists in the target folder'],
                ['driveNodeId' => 6, 'reason' => 'from a service without codes'],
            ]],
        ]])));
        $driveNodeBulkResult = $driveServiceResponse->hydrate('result', DriveNodeBulkResult::class);
        $this->assertInstanceOf(DriveNodeBulkResult::class, $driveNodeBulkResult);
        $reasonCodes = array_map(static fn(DriveNodeBulkSkip $driveNodeBulkSkip): ?string => $driveNodeBulkSkip->reasonCode, $driveNodeBulkResult->skipped->getElements());
        $this->assertSame([DriveNodeBulkSkip::REASON_NAME_TAKEN, null], array_values($reasonCodes));

        $ownResult = new DriveNodeBulkResult();
        $ownResult->addSkip(7, 'in the trash', DriveNodeBulkSkip::REASON_TRASHED);
        $this->assertSame('TRASHED', $ownResult->skipped->first()?->reasonCode);
    }

    public function testEveryBulkItemAnswersDoneOrSkippedWithItsReason(): void
    {
        $externalDriveAdminService = new class extends ExternalDriveAdminService {
            public function moveItem(int $driveExternalItemId, int $accountId, ?int $targetParentItemId, ?string $name): \DDD\Domain\CloudDrive\Entities\External\DriveExternalItemDetails
            {
                return match ($driveExternalItemId) {
                    1 => new \DDD\Domain\CloudDrive\Entities\External\DriveExternalItemDetails(),
                    2 => throw new NotFoundException('Item not found.'),
                    3 => throw new ForbiddenException('The drive does not let this connection edit "x".'),
                    default => throw new BadRequestException('A folder is not moved into itself or into one of its own folders.'),
                };
            }
        };
        $driveExternalBulkItemResults = $externalDriveAdminService->moveItems([1, 2, 3, 4, 2], 7, 50);
        $this->assertInstanceOf(DriveExternalBulkItemResults::class, $driveExternalBulkItemResults);
        $this->assertSame(4, $driveExternalBulkItemResults->count(), 'each item once');
        $this->assertSame(1, $driveExternalBulkItemResults->countOk());
        $reasonCodes = array_map(static fn(DriveExternalBulkItemResult $driveExternalBulkItemResult): ?string => $driveExternalBulkItemResult->reasonCode, $driveExternalBulkItemResults->getElements());
        $this->assertSame([null, 'NOT_FOUND', 'FORBIDDEN', 'INVALID'], array_values($reasonCodes));
        $this->expectException(BadRequestException::class);
        $externalDriveAdminService->moveItems(range(1, ExternalDriveAdminService::MAX_BULK_ITEMS + 1), 7, 50);
    }

    protected function getDriveContentTokensService(): DriveContentTokensService
    {
        /** @var DriveContentTokensService $driveContentTokensService */
        $driveContentTokensService = DDDService::instance()->getService(DriveContentTokensService::class);
        return $driveContentTokensService;
    }
}
