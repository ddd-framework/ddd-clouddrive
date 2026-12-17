<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Core;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileWrite;
use DDD\Domain\CloudDrive\Services\DriveVersionsService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The host side of versions: the write's fields mapped onto F5, the write result read from the node answer, a file
 * path split into folder and name, D4's refusals as null.
 */
class VersionsServiceTest extends DriveClientServicesTestCase
{
    public function testWriteFileSendsTheFileWriteFieldsToF5(): void
    {
        $this->queueJson('{"driveNode":{"id":40,"driveSpaceId":4,"latestVersionId":402,"currentVersionId":401},"driveFileVersions":{"elements":[{"id":402,"driveNodeId":40,"versionNumber":2}]}}');
        $driveFileWrite = new DriveFileWrite();
        $driveFileWrite->driveBlobId = 77;
        $driveFileWrite->comment = 'imported';
        $driveFileWrite->origin = DriveNode::ORIGIN_IMPORT;
        $driveFileWrite->expectedLatestVersionId = 401;
        $driveFileWrite->importSourceName = 'media';
        $driveFileWrite->importSourceReference = '901';
        $driveFileWrite->isBulk = true;
        $driveFileWrite->authorPrincipalKey = 'account:1';
        $folderNode = new DriveNode();
        $folderNode->id = 30;
        $driveFileWriteResult = $this->asSystem(fn() => static::getDriveVersionsService()->writeFile(new DriveSpace(), $folderNode, 'a.jpg', $driveFileWrite, 15));
        $this->assertSame('/api/drive/uploads/77/complete', $this->findRequestPath(0));
        $requestBody = $this->findRequestBody(0);
        $this->assertSame(30, $requestBody['folderNodeId']);
        $this->assertSame('a.jpg', $requestBody['name']);
        $this->assertSame(401, $requestBody['expectedLatestVersionId']);
        $this->assertFalse($requestBody['replaceExisting']);
        $this->assertSame(15, $requestBody['scanWaitSeconds']);
        $this->assertSame('IMPORT', $requestBody['fileWrite']['origin']);
        $this->assertSame('media', $requestBody['fileWrite']['importSourceName']);
        $this->assertTrue($requestBody['fileWrite']['isBulk']);
        // author and for whom come from the call context, never from the request
        $this->assertArrayNotHasKey('authorPrincipalKey', $requestBody['fileWrite']);
        $this->assertSame(40, $driveFileWriteResult->driveNode?->id);
        $this->assertSame(402, $driveFileWriteResult->driveFileVersion?->id);
        $this->assertFalse($driveFileWriteResult->isUnchanged);
        $this->assertFalse($driveFileWriteResult->isNewFile);
        $this->assertSame(401, $driveFileWriteResult->previousVersionId);
    }

    public function testTheProviderClaimTravelsBesideTheWriteFieldsAndNoScanWaitIsSent(): void
    {
        $this->queueJson('{"driveNode":{"id":41,"driveSpaceId":4,"latestVersionId":501},"driveFileVersions":{"elements":[{"id":501,"driveNodeId":41,"versionNumber":1}]}}');
        $driveFileWrite = new DriveFileWrite();
        $driveFileWrite->driveBlobId = 78;
        $driveFileWrite->origin = DriveNode::ORIGIN_IMPORT;
        $driveFileWrite->importSourceName = 'external';
        $driveFileWrite->importProvider = 'google';
        $driveFileWrite->providerMalwareScanMaxBytes = 104857600;
        $folderNode = new DriveNode();
        $folderNode->id = 30;
        $this->asSystem(fn() => static::getDriveVersionsService()->writeFile(new DriveSpace(), $folderNode, 'minutes.pdf', $driveFileWrite));
        $requestBody = $this->findRequestBody(0);
        $this->assertSame(104857600, $requestBody['providerMalwareScanMaxBytes'], 'a field of F5 itself');
        $this->assertArrayNotHasKey('providerMalwareScanMaxBytes', $requestBody['fileWrite'], 'never inside fileWrite');
        $this->assertArrayNotHasKey('scanWaitSeconds', $requestBody, 'the write does not wait for the scan');
    }

    public function testWriteResultOfAConflictAndOfAnUnchangedWrite(): void
    {
        $this->queueJson(
            '{"driveNode":{"id":40,"latestVersionId":405},"isConflict":true,"conflictReason":"a newer version exists"}',
            '{"driveNode":{"id":40,"latestVersionId":401},"driveFileVersions":{"elements":[{"id":401,"versionNumber":1}]}}'
        );
        $folderNode = new DriveNode();
        $folderNode->id = 30;
        $driveFileWrite = new DriveFileWrite();
        $driveFileWrite->driveBlobId = 1;
        $driveFileWrite->expectedLatestVersionId = 401;
        $conflictResult = $this->asSystem(fn() => static::getDriveVersionsService()->writeFile(new DriveSpace(), $folderNode, 'a.md', $driveFileWrite));
        $this->assertTrue($conflictResult->isConflict);
        $this->assertSame('a newer version exists', $conflictResult->conflictReason);
        $this->assertSame(405, $conflictResult->conflictVersionId);
        $unchangedResult = $this->asSystem(fn() => static::getDriveVersionsService()->writeFile(new DriveSpace(), $folderNode, 'a.md', $driveFileWrite));
        $this->assertTrue($unchangedResult->isUnchanged);
    }

    public function testSplitFilePath(): void
    {
        $this->assertSame(['a/b', 'c.md'], [DriveVersionsService::splitFilePath('/a//b/./c.md')->folderPath, DriveVersionsService::splitFilePath('/a//b/./c.md')->fileName]);
        $this->assertSame(['', 'c.md'], [DriveVersionsService::splitFilePath('c.md')->folderPath, DriveVersionsService::splitFilePath('c.md')->fileName]);
        $this->expectException(BadRequestException::class);
        DriveVersionsService::splitFilePath('a/../c.md');
    }

    public function testReadVersionContentAnswersNullWhenTheServiceRefuses(): void
    {
        $this->responseQueue[] = new MockResponse('{"error":"larger"}', ['http_code' => 404, 'response_headers' => ['Content-Type' => 'application/json']]);
        $this->responseQueue[] = new MockResponse('abc', ['http_code' => 200, 'response_headers' => ['Content-Type' => 'application/octet-stream']]);
        $this->assertNull($this->asSystem(fn() => static::getDriveVersionsService()->readVersionContent(40, 402, 10)));
        $this->assertSame('/api/drive/nodes/40/bytes?maxBytes=10&versionId=402', $this->findRequestPath(0));
        $this->assertSame('abc', $this->asSystem(fn() => static::getDriveVersionsService()->readVersionContent(40, null, 10, true)));
        $this->assertSame('/api/drive/nodes/40/bytes?maxBytes=10&recordsAgentRead=true', $this->findRequestPath(1));
    }

    public function testFindVersionsOfNodeKeepsTheOrderOfTheHistory(): void
    {
        $this->queueJson(
            '{"items":{"elements":[{"id":3,"driveNodeId":40,"versionNumber":3},{"id":1,"driveNodeId":40,"versionNumber":1}]}}',
            '{"items":{"elements":[{"driveFileVersion":{"id":1,"versionNumber":1},"driveNodeId":40},{"driveFileVersion":{"id":3,"versionNumber":3},"driveNodeId":40}]}}'
        );
        $driveFileVersions = $this->asSystem(fn() => static::getDriveVersionsService()->findVersionsOfNode(40));
        $this->assertSame('/api/drive/nodes/40/versions', $this->findRequestPath(0));
        $this->assertSame(['driveFileVersionIds' => [3, 1]], $this->findRequestBody(1));
        $this->assertSame([3, 1], array_map(static fn($driveFileVersion): int => (int)$driveFileVersion->id, $driveFileVersions->getElements()));
    }

    public static function getDriveVersionsService(): DriveVersionsService
    {
        /** @var DriveVersionsService $driveVersionsService */
        $driveVersionsService = DDDService::instance()->getService(DriveVersionsService::class);
        return $driveVersionsService;
    }
}
