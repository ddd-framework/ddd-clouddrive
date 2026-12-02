<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Core;

use DDD\Domain\CloudDrive\Entities\Content\DriveRestoreGrant;
use DDD\Domain\CloudDrive\Entities\Settings\DriveServiceSettings;
use DDD\Domain\CloudDrive\Entities\Uploads\DriveStagedBlobUpload;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveCommitResolutions;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveCommitResult;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveStagedChange;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveStagedChanges;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopy;
use DDD\Domain\CloudDrive\Services\DriveServiceSettingsService;
use DDD\Domain\CloudDrive\Services\DriveWorkingCopiesService;
use DDD\Domain\CloudDrive\Services\DriveWorkingCopyListener;
use DDD\Domain\CloudDrive\Services\DriveWorkingCopyListenersService;
use DDD\Infrastructure\ObjectStorage\ObjectStorageUploadedPart;
use DDD\Infrastructure\ObjectStorage\ObjectStorageUploadedParts;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The working-copy client without a server: excluded paths (L2), the listener port around I7/I10, the byte routes
 * I16-I19 with the working-copy token and without a call context, the cursor of I13.
 */
class WorkingCopiesServiceTest extends DriveClientServicesTestCase
{
    /** @var string[] hooks the recording listener saw, in order */
    protected array $listenerCalls = [];

    protected function setUp(): void
    {
        parent::setUp();
        $driveServiceSettings = new DriveServiceSettings();
        $driveServiceSettings->workingCopyExcludedNames = ['.venv', 'node_modules', '.git'];
        static::getDriveServiceSettingsService()->setSettings($driveServiceSettings);
        $this->listenerCalls = [];
        $listenerCalls = &$this->listenerCalls;
        static::getDriveWorkingCopyListenersService()->setListeners([new class ($listenerCalls) implements DriveWorkingCopyListener {
            public function __construct(protected array &$listenerCalls)
            {
            }

            public function beforeWorkingCopyRead(DriveWorkingCopy $driveWorkingCopy): void
            {
                $this->listenerCalls[] = 'beforeWorkingCopyRead:' . $driveWorkingCopy->id;
            }

            public function afterWorkingCopyCommitted(DriveWorkingCopy $driveWorkingCopy, DriveCommitResult $driveCommitResult, ?DriveCommitResolutions $driveCommitResolutions): void
            {
                $this->listenerCalls[] = 'afterWorkingCopyCommitted:' . $driveCommitResult->committedFiles->count();
            }
        }]);
    }

    protected function tearDown(): void
    {
        static::getDriveServiceSettingsService()->reset();
        static::getDriveWorkingCopyListenersService()->setListeners([]);
        parent::tearDown();
    }

    public function testExcludedPathsMatchAnySegmentOfTheServiceList(): void
    {
        $driveWorkingCopiesService = static::getDriveWorkingCopiesService();
        $this->assertTrue($driveWorkingCopiesService->isExcludedPath('app/node_modules/x/index.js'));
        $this->assertTrue($driveWorkingCopiesService->isExcludedPath('.git/config'));
        $this->assertFalse($driveWorkingCopiesService->isExcludedPath('docs/node_modules.md'));
        $this->assertFalse($driveWorkingCopiesService->isExcludedPath('report.pdf'));
    }

    public function testStagingLeavesExcludedPathsOutAndSendsNothingWhenNoneRemain(): void
    {
        $driveWorkingCopy = $this->buildWorkingCopy();
        $result = $this->asSystem(fn() => static::getDriveWorkingCopiesService()->stageChanges($driveWorkingCopy, $this->buildStagedChanges('.venv/lib/a.py')));
        $this->assertSame(0, $result->count());
        $this->assertSame([], $this->requests);

        $this->queueJson('{"stagedUploads":{"elements":[]}}');
        $this->asSystem(fn() => static::getDriveWorkingCopiesService()->stageChanges($driveWorkingCopy, $this->buildStagedChanges('.venv/lib/a.py', 'notes/todo.md')));
        $this->assertSame('/api/drive/workingCopies/31/stage', $this->findRequestPath(0));
        $changes = $this->findRequestBody(0)['changes'];
        $this->assertCount(1, $changes);
        $this->assertSame('notes/todo.md', $changes[0]['path']);
        $this->assertArrayHasKey('x-drive-operation-key', $this->requests[0]['headers']);
    }

    public function testACommitTellsTheListenersBeforeAndAfter(): void
    {
        $driveWorkingCopy = $this->buildWorkingCopy();
        $this->queueJson('{"result":{"committedFiles":{"elements":[{"path":"a.md","versionId":5}]},"conflictedFiles":{"elements":[]},"refusedLines":[]}}');
        $driveCommitResult = $this->asSystem(fn() => static::getDriveWorkingCopiesService()->commitChanges($driveWorkingCopy, 'Save', ['a.md'], null, 'conv-1'));
        $this->assertSame(['beforeWorkingCopyRead:31', 'afterWorkingCopyCommitted:1'], $this->listenerCalls);
        $this->assertSame(1, $driveCommitResult->committedFiles->count());
        $this->assertSame(0, $driveCommitResult->conflictedFiles->count());
        $this->assertSame(['message' => 'Save', 'origin' => 'AGENT', 'paths' => ['a.md'], 'conversationKey' => 'conv-1'], $this->findRequestBody(0));
    }

    public function testCurrentEntriesFlushTheSandboxFirstAndPlainEntriesDoNot(): void
    {
        $driveWorkingCopy = $this->buildWorkingCopy();
        $this->queueJson('{"entries":{"elements":[{"path":"a.md","changeKind":"MODIFIED"}]}}', '{"entries":{"elements":[]}}');
        $this->assertSame(1, $this->asSystem(fn() => static::getDriveWorkingCopiesService()->findCurrentEntries($driveWorkingCopy))->count());
        $this->asSystem(fn() => static::getDriveWorkingCopiesService()->findEntries($driveWorkingCopy));
        $this->assertSame(['beforeWorkingCopyRead:31'], $this->listenerCalls);
    }

    public function testStagedBytesGoWithTheWorkingCopyTokenAndWithoutAContext(): void
    {
        $driveStagedBlobUpload = new DriveStagedBlobUpload();
        $driveStagedBlobUpload->driveBlobId = 77;
        $driveStagedBlobUpload->contentUrl = '/drive-content/workingCopies/blobs/77/content';
        $driveStagedBlobUpload->partUrlPrefix = '/drive-content/workingCopies/blobs/77/parts';
        $driveStagedBlobUpload->completeUrl = '/drive-content/workingCopies/blobs/77/complete';
        $driveStagedBlobUpload->workingCopyToken = 'wc-token';
        $this->queueJson('{"driveBlobId":77,"sizeBytes":5}', '{"etag":"\"e1\"","partNumber":2}', '{"driveBlob":{"id":77,"state":"STAGED"}}');
        $driveWorkingCopiesService = static::getDriveWorkingCopiesService();
        $driveWorkingCopiesService->putStagedBlob($driveStagedBlobUpload, 'hello');
        $etag = $driveWorkingCopiesService->putStagedBlobPart($driveStagedBlobUpload, 2, 'part');
        $uploadedParts = new ObjectStorageUploadedParts();
        foreach ([[3, '"e3"', 4], [2, '"e1"', null]] as [$partNumber, $partEtag, $partSize]) {
            $uploadedPart = new ObjectStorageUploadedPart();
            $uploadedPart->partNumber = $partNumber;
            $uploadedPart->etag = $partEtag;
            $uploadedPart->size = $partSize;
            $uploadedParts->add($uploadedPart);
        }
        $driveBlob = $driveWorkingCopiesService->completeStagedBlob($driveStagedBlobUpload, $uploadedParts);

        $this->assertSame(['PUT', 'http://drive.test/drive-content/workingCopies/blobs/77/content'], [$this->requests[0]['method'], $this->requests[0]['url']]);
        $this->assertSame('5', $this->requests[0]['headers']['content-length']);
        $this->assertSame('http://drive.test/drive-content/workingCopies/blobs/77/parts/2', $this->requests[1]['url']);
        $this->assertSame('"e1"', $etag);
        $this->assertSame(['POST', 'http://drive.test/drive-content/workingCopies/blobs/77/complete'], [$this->requests[2]['method'], $this->requests[2]['url']]);
        $this->assertSame(['parts' => [['partNumber' => 2, 'etag' => '"e1"'], ['partNumber' => 3, 'etag' => '"e3"']]], $this->findRequestBody(2), 'in part number order, number and ETag only');
        $this->assertSame('application/json', $this->requests[2]['headers']['content-type']);
        foreach ($this->requests as $request) {
            $this->assertSame('wc-token', $request['headers']['x-drive-token']);
            $this->assertArrayNotHasKey('x-drive-context', $request['headers']);
        }
        $this->assertSame(77, (int)$driveBlob->id);
    }

    public function testARestoreBlobIsReadWithItsToken(): void
    {
        $driveRestoreGrant = new DriveRestoreGrant();
        $driveRestoreGrant->driveBlobId = 9;
        $driveRestoreGrant->url = '/drive-content/workingCopies/blobs/9';
        $driveRestoreGrant->workingCopyToken = 'restore-token';
        $this->responseQueue[] = new MockResponse('old bytes', ['http_code' => 200]);
        $bytes = $this->asSystem(fn() => static::getDriveWorkingCopiesService()->readRestoreBlob($driveRestoreGrant));
        $this->assertSame('old bytes', $bytes);
        $this->assertSame('http://drive.test/drive-content/workingCopies/blobs/9', $this->requests[0]['url']);
        $this->assertSame('restore-token', $this->requests[0]['headers']['x-drive-token']);
    }

    public function testAnAcknowledgementBehindTheCursorSendsNothing(): void
    {
        $driveWorkingCopy = $this->buildWorkingCopy();
        $driveWorkingCopy->changeCursor = 40;
        static::getDriveWorkingCopiesService()->acknowledgeChanges($driveWorkingCopy, 40);
        $this->assertSame([], $this->requests);
        $this->queueJson('{"driveWorkingCopy":{"id":31,"driveSpaceId":4,"changeCursor":55}}');
        $this->asSystem(fn() => static::getDriveWorkingCopiesService()->acknowledgeChanges($driveWorkingCopy, 55));
        $this->assertSame(['toCursor' => 55], $this->findRequestBody(0));
        $this->assertSame(55, $driveWorkingCopy->changeCursor);
    }

    public function testAPullRequestIsConsumedWithTheQueryFlag(): void
    {
        $driveWorkingCopy = $this->buildWorkingCopy();
        $this->queueJson('{"isPullRequested":true}', '{"wasConsumed":true,"isPullRequested":false}');
        $this->asSystem(fn() => static::getDriveWorkingCopiesService()->requestPull($driveWorkingCopy));
        $this->assertTrue($driveWorkingCopy->isPullRequested);
        $this->assertTrue($this->asSystem(fn() => static::getDriveWorkingCopiesService()->consumePullRequest($driveWorkingCopy)));
        $this->assertSame('/api/drive/workingCopies/31/pullRequest', $this->findRequestPath(0));
        $this->assertSame('/api/drive/workingCopies/31/pullRequest?consume=true', $this->findRequestPath(1));
        $this->assertFalse($driveWorkingCopy->isPullRequested);
    }

    protected function buildWorkingCopy(): DriveWorkingCopy
    {
        $driveWorkingCopy = new DriveWorkingCopy();
        $driveWorkingCopy->id = 31;
        $driveWorkingCopy->driveSpaceId = 4;
        $driveWorkingCopy->workingCopyKey = 'sandbox:1';
        return $driveWorkingCopy;
    }

    protected function buildStagedChanges(string ...$paths): DriveStagedChanges
    {
        $driveStagedChanges = new DriveStagedChanges();
        foreach ($paths as $path) {
            $driveStagedChange = new DriveStagedChange();
            $driveStagedChange->path = $path;
            $driveStagedChange->changeKind = 'ADDED';
            $driveStagedChange->sha256 = str_repeat('a', 64);
            $driveStagedChange->sizeBytes = 3;
            $driveStagedChanges->add($driveStagedChange);
        }
        return $driveStagedChanges;
    }

    public static function getDriveWorkingCopiesService(): DriveWorkingCopiesService
    {
        /** @var DriveWorkingCopiesService $driveWorkingCopiesService */
        $driveWorkingCopiesService = DDDService::instance()->getService(DriveWorkingCopiesService::class);
        return $driveWorkingCopiesService;
    }

    public static function getDriveWorkingCopyListenersService(): DriveWorkingCopyListenersService
    {
        /** @var DriveWorkingCopyListenersService $driveWorkingCopyListenersService */
        $driveWorkingCopyListenersService = DDDService::instance()->getService(DriveWorkingCopyListenersService::class);
        return $driveWorkingCopyListenersService;
    }

    public static function getDriveServiceSettingsService(): DriveServiceSettingsService
    {
        /** @var DriveServiceSettingsService $driveServiceSettingsService */
        $driveServiceSettingsService = DDDService::instance()->getService(DriveServiceSettingsService::class);
        return $driveServiceSettingsService;
    }
}
