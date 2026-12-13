<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Integration\Presentation;

use DDD\Domain\Common\Entities\Accounts\Account;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveScopeGrant;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\DriveCallContextProviderService;
use DDD\Domain\CloudDrive\Services\DriveVersionsService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveChildrenGetRequestDto;
use DDD\Tests\CloudDrive\Integration\Presentation\Support\PresentationDriveTestCase;
use DDD\Tests\CloudDrive\Integration\Support\DriveTestServer;

/**
 * The children list of a folder of 60 pictures with READY previews through the host's route, as a host runs it (no
 * stacked context: the host's provider builds the call context of the signed-in account): every picture gets its
 * preview URLs, and the host builds the call context a fixed number of times for the page, not once per URL.
 */
class DriveChildrenListingIntegrationTest extends PresentationDriveTestCase
{
    public const int PICTURE_COUNT = 60;

    public function testAPageOfSixtyPicturesBuildsTheCallContextAFixedNumberOfTimes(): void
    {
        [$driveSpaceId, $scopeKey, $rootNodeId] = $this->createSpace('Pictures');
        $driveSpace = new DriveSpace();
        $driveSpace->id = $driveSpaceId;
        $driveSpace->rootNodeId = $rootNodeId;
        /** @var DriveVersionsService $driveVersionsService */
        $driveVersionsService = DDDService::instance()->getService(DriveVersionsService::class);
        $driveNodeIds = [];
        $this->asOwner($scopeKey, function () use ($driveVersionsService, $driveSpace, &$driveNodeIds): void {
            for ($pictureNumber = 1; $pictureNumber <= self::PICTURE_COUNT; $pictureNumber++) {
                $driveNodeIds[] = (int)$driveVersionsService->writeFileContent($driveSpace, 'grid/photo-' . $pictureNumber . '.png', static::buildPng(8 + $pictureNumber, 6), 'image/png')->driveNode->id;
            }
        });
        static::insertReadyPreviewsOfNodes($driveNodeIds);
        $folderNodeId = (int)static::findParentNodeIdOfNode($driveNodeIds[0]);

        $countingProvider = new class ($scopeKey) extends DriveCallContextProviderService {
            public int $buildCount = 0;

            public function __construct(protected string $scopeKey)
            {
            }

            public function buildCallContext(?Account $authAccount): DriveCallContext
            {
                $this->buildCount++;
                $driveCallContext = new DriveCallContext();
                $driveCallContext->mode = DriveCallContext::MODE_USER;
                $driveCallContext->principalKey = 'account:7';
                $driveScopeGrant = DriveScopeGrant::create([$this->scopeKey], self::ALL_RIGHTS_OF_TEST);
                $driveCallContext->scopeGrants->add($driveScopeGrant);
                return $driveCallContext;
            }

            public const array ALL_RIGHTS_OF_TEST = [DriveScopeGrant::RIGHT_READ, DriveScopeGrant::RIGHT_WRITE, DriveScopeGrant::RIGHT_MANAGE];
        };
        static::replaceService(DriveCallContextProviderService::class, $countingProvider);
        try {
            $childrenRequestDto = new DriveChildrenGetRequestDto();
            $childrenRequestDto->driveSpaceId = $driveSpaceId;
            $childrenRequestDto->folderNodeId = $folderNodeId;
            $childrenRequestDto->limit = 100;
            $this->controller->listDriveChildren($childrenRequestDto);
            $countingProvider->buildCount = 0;
            $startedAt = hrtime(true);
            $childrenResponseDto = $this->controller->listDriveChildren($childrenRequestDto);
            $elapsedMilliseconds = (hrtime(true) - $startedAt) / 1e6;
        } finally {
            static::replaceService(DriveCallContextProviderService::class, null);
        }
        if (getenv('DDD_CLOUDDRIVE_CLIENT_TEST_TRACE') === '1') {
            fwrite(STDERR, sprintf("\nhost children of %d pictures: %.1f ms, call context built %d times\n", self::PICTURE_COUNT, $elapsedMilliseconds, $countingProvider->buildCount));
        }
        $this->assertCount(self::PICTURE_COUNT, $childrenResponseDto->items->getElements());
        foreach ($childrenResponseDto->items->getElements() as $driveNodeListItem) {
            $this->assertNotNull($driveNodeListItem->tileUrl, 'every picture has its tile');
            $this->assertNotNull($driveNodeListItem->thumbnailUrl, 'every picture has its thumbnail');
        }
        // two for the service call, three for who the URLs are for (account, on behalf of, acting): not one per URL
        $this->assertLessThanOrEqual(5, $countingProvider->buildCount, 'the call context is built for the page, not for each URL');
    }

    /** A PNG of its own bytes per size (one blob per picture) */
    protected static function buildPng(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, (int)imagecolorallocate($image, 40, 120, 200));
        ob_start();
        imagepng($image);
        return (string)ob_get_clean();
    }

    /**
     * The previews of the files READY (the suite's server makes no derivatives: their rows wait as PENDING)
     *
     * @param int[] $driveNodeIds
     */
    protected static function insertReadyPreviewsOfNodes(array $driveNodeIds): void
    {
        $pdo = DriveTestServer::get()->openDatabaseConnection();
        $insertStatement = $pdo->prepare('INSERT INTO "DriveBlobDerivatives" ("driveSpaceId", "driveBlobId", "kind", "variant", "state", "contentType", "byteSize", "width", "height", "storageKey", "sha256", "generatorVersion", "created", "updated")'
            . ' SELECT "node"."driveSpaceId", "version"."driveBlobId", ?, \'webp\', \'READY\', \'image/webp\', 100, ?, ?, ?, ?, 1, NOW(), NOW()'
            . ' FROM "DriveNodes" "node" JOIN "DriveFileVersions" "version" ON "version"."id" = "node"."currentVersionId" WHERE "node"."id" = ?'
            . ' ON CONFLICT ("driveBlobId", "kind", "variant") DO UPDATE SET "state" = \'READY\', "width" = EXCLUDED."width", "height" = EXCLUDED."height", "storageKey" = EXCLUDED."storageKey"');
        foreach ($driveNodeIds as $driveNodeId) {
            foreach (['THUMBNAIL' => 320, 'TILE' => 960, 'PREVIEW' => 2048] as $kind => $longEdge) {
                $insertStatement->execute([$kind, $longEdge, intdiv($longEdge * 3, 4), 'derivatives/' . $driveNodeId . '/' . $kind, str_repeat('0', 64), $driveNodeId]);
            }
        }
    }

    protected static function findParentNodeIdOfNode(int $driveNodeId): ?int
    {
        $statement = DriveTestServer::get()->openDatabaseConnection()->prepare('SELECT "parentNodeId" FROM "DriveNodes" WHERE "id" = ?');
        $statement->execute([$driveNodeId]);
        $parentNodeId = $statement->fetchColumn();
        return $parentNodeId !== false && $parentNodeId !== null ? (int)$parentNodeId : null;
    }
}
