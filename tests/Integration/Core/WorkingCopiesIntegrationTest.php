<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Integration\Core;

use DDD\Domain\CloudDrive\Entities\Content\DriveRestoreGrant;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveScopeGrant;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopy;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceForbiddenException;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceNotFoundException;

/**
 * The working copies against the real server: I1-I3, I5-I11, I13-I15 through {@see DriveWorkingCopiesService}, the byte
 * routes I16 + I18 (stage, PUT, complete, commit), I19 with an I14 grant, and 404 without a write grant.
 */
class WorkingCopiesIntegrationTest extends DriveCoreIntegrationTestCase
{
    public function testAWorkingCopyIsCreatedFoundByKeyAndNewest(): void
    {
        $driveSpace = $this->createSpace();
        $this->asWriterOf($driveSpace, function () use ($driveSpace): void {
            $driveWorkingCopiesService = static::getDriveWorkingCopiesService();
            $this->assertNull($driveWorkingCopiesService->findNewestWorkingCopy($driveSpace));
            $this->assertNull($driveWorkingCopiesService->findWorkingCopy($driveSpace, 'sandbox-a'));
            $driveWorkingCopy = $driveWorkingCopiesService->findOrCreateWorkingCopy($driveSpace, 'sandbox-a');
            $this->assertSame('sandbox-a', $driveWorkingCopy->workingCopyKey);
            $this->assertSame((int)$driveSpace->id, (int)$driveWorkingCopy->driveSpaceId);
            $this->assertSame((int)$driveWorkingCopy->id, (int)$driveWorkingCopiesService->findOrCreateWorkingCopy($driveSpace, 'sandbox-a')->id);
            $this->assertSame((int)$driveWorkingCopy->id, (int)$driveWorkingCopiesService->findWorkingCopy($driveSpace, 'sandbox-a')?->id);
            $this->assertSame((int)$driveWorkingCopy->id, (int)$driveWorkingCopiesService->findNewestWorkingCopy($driveSpace)?->id);
            $foundWorkingCopy = $driveWorkingCopiesService->find((int)$driveWorkingCopy->id, false);
            $this->assertInstanceOf(DriveWorkingCopy::class, $foundWorkingCopy);
            $this->assertFalse((bool)$foundWorkingCopy->isPullRequested);
        });
    }

    public function testStagedBytesAreCommittedAndShowInTheBaseMap(): void
    {
        $driveSpace = $this->createSpace();
        $content = static::uniqueContent('report');
        $driveCommitResult = $this->writeFiles($driveSpace, ['docs/report.txt' => $content]);
        $committedFile = $this->findCommittedFile($driveCommitResult, 'docs/report.txt');
        $this->assertSame(hash('sha256', $content), $committedFile->sha256);
        $this->assertSame(0, $driveCommitResult->conflictedFiles->count());

        $this->asWriterOf($driveSpace, function () use ($driveSpace, $content): void {
            $driveWorkingCopiesService = static::getDriveWorkingCopiesService();
            $otherWorkingCopy = $driveWorkingCopiesService->findOrCreateWorkingCopy($driveSpace, 'reader');
            $baseFile = $driveWorkingCopiesService->buildBaseMap($otherWorkingCopy)->findByPath('docs/report.txt');
            $this->assertNotNull($baseFile);
            $this->assertSame(strlen($content), (int)$baseFile->sizeBytes);
            $this->assertNotNull($baseFile->driveBlobId);
            $this->assertNotNull($baseFile->blobState, 'The base map carries the facts of the blob.');
        });
    }

    public function testEntriesDiscardAndCommitByPath(): void
    {
        $driveSpace = $this->createSpace();
        $this->asWriterOf($driveSpace, function () use ($driveSpace): void {
            $driveWorkingCopiesService = static::getDriveWorkingCopiesService();
            $driveWorkingCopy = $driveWorkingCopiesService->findOrCreateWorkingCopy($driveSpace, 'sandbox');
            $this->stageAndUpload($driveWorkingCopy, ['a.txt' => static::uniqueContent('a'), 'b.txt' => static::uniqueContent('b')]);
            $this->assertSame(2, $driveWorkingCopiesService->findEntries($driveWorkingCopy)->count());
            $this->assertSame(2, $driveWorkingCopiesService->findCurrentEntries($driveWorkingCopy)->count());
            $this->assertSame('a.txt', $driveWorkingCopiesService->findEntryByPath($driveWorkingCopy, 'a.txt')?->path);
            $this->assertNull($driveWorkingCopiesService->findEntryByPath($driveWorkingCopy, 'missing.txt'));
            $driveWorkingCopiesService->discardChanges($driveWorkingCopy, ['b.txt']);
            $this->assertNull($driveWorkingCopiesService->findEntryByPath($driveWorkingCopy, 'b.txt'));
            $driveCommitResult = $driveWorkingCopiesService->commitChanges($driveWorkingCopy, 'Only a');
            $this->assertNotNull($driveCommitResult->committedFiles->findByPath('a.txt'));
            $this->assertSame(0, $driveWorkingCopiesService->findEntries($driveWorkingCopy)->count());
        });
    }

    public function testChangesOfOthersAreFoundAndAcknowledged(): void
    {
        $driveSpace = $this->createSpace();
        $driveWorkingCopy = $this->asWriterOf($driveSpace, fn() => static::getDriveWorkingCopiesService()->findOrCreateWorkingCopy($driveSpace, 'runner'));
        $this->writeFiles($driveSpace, ['shared/plan.txt' => static::uniqueContent('plan')], 'other-writer');
        $this->asWriterOf($driveSpace, function () use ($driveWorkingCopy): void {
            $driveWorkingCopiesService = static::getDriveWorkingCopiesService();
            $driveWorkingCopyChanges = $driveWorkingCopiesService->findChangesSince($driveWorkingCopy);
            $this->assertNotNull($driveWorkingCopyChanges->changedFiles->findByPath('shared/plan.txt'));
            $this->assertGreaterThan(0, $driveWorkingCopyChanges->toCursor);
            $driveWorkingCopiesService->acknowledgeChanges($driveWorkingCopy, $driveWorkingCopyChanges->toCursor);
            $this->assertSame($driveWorkingCopyChanges->toCursor, (int)$driveWorkingCopy->changeCursor);
            $this->assertSame(0, $driveWorkingCopiesService->findChangesSince($driveWorkingCopy)->changedFiles->count());
        });
    }

    /**
     * The pull after an acknowledged pull still finds what others wrote: the feed's cursor is the space's sequence
     * (I4), not a change event id. Event ids count over every space; with another space written first, a cursor set to
     * an id ran ahead of the space's sequence and the feed left out every later change of the space.
     */
    public function testAChangeAfterAnAcknowledgedPullIsFoundWhileOtherSpacesChange(): void
    {
        $neighbourSpace = $this->createSpace('neighbour');
        $this->writeFiles($neighbourSpace, ['a.txt' => static::uniqueContent('a'), 'b.txt' => static::uniqueContent('b'), 'c.txt' => static::uniqueContent('c')], 'neighbour-writer');
        $driveSpace = $this->createSpace();
        $driveWorkingCopy = $this->asWriterOf($driveSpace, fn() => static::getDriveWorkingCopiesService()->findOrCreateWorkingCopy($driveSpace, 'runner'));
        $this->writeFiles($driveSpace, ['inbox/first.txt' => static::uniqueContent('first')], 'other-writer');
        $this->asWriterOf($driveSpace, function () use ($driveSpace, $driveWorkingCopy): void {
            $driveWorkingCopiesService = static::getDriveWorkingCopiesService();
            $driveWorkingCopyChanges = $driveWorkingCopiesService->findChangesSince($driveWorkingCopy);
            $this->assertNotNull($driveWorkingCopyChanges->changedFiles->findByPath('inbox/first.txt'));
            $this->assertSame(static::getDriveChangesService()->findNewestChangeId((int)$driveSpace->id), $driveWorkingCopyChanges->toCursor, 'the cursor is the space\'s sequence');
            $driveWorkingCopiesService->acknowledgeChanges($driveWorkingCopy, $driveWorkingCopyChanges->toCursor);
        });
        $this->writeFiles($driveSpace, ['.agent/web/example.org/logo.png' => static::uniqueContent('logo')], 'browser-sink');
        $this->asWriterOf($driveSpace, function () use ($driveWorkingCopy): void {
            $driveWorkingCopiesService = static::getDriveWorkingCopiesService();
            $currentWorkingCopy = $driveWorkingCopiesService->find((int)$driveWorkingCopy->id, false);
            $this->assertInstanceOf(DriveWorkingCopy::class, $currentWorkingCopy);
            $this->assertNotNull(
                $driveWorkingCopiesService->findChangesSince($currentWorkingCopy)->changedFiles->findByPath('.agent/web/example.org/logo.png'),
                'a file written after the acknowledged pull reaches the next pull'
            );
        });
    }

    public function testAPullIsRequestedReadAndConsumedOnce(): void
    {
        $driveSpace = $this->createSpace();
        $this->asWriterOf($driveSpace, function () use ($driveSpace): void {
            $driveWorkingCopiesService = static::getDriveWorkingCopiesService();
            $driveWorkingCopy = $driveWorkingCopiesService->findOrCreateWorkingCopy($driveSpace, 'pull');
            $this->assertFalse($driveWorkingCopiesService->isPullRequested($driveWorkingCopy));
            $driveWorkingCopiesService->requestPull($driveWorkingCopy);
            $this->assertTrue($driveWorkingCopiesService->isPullRequested($driveWorkingCopy));
            $this->assertTrue($driveWorkingCopiesService->consumePullRequest($driveWorkingCopy));
            $this->assertFalse($driveWorkingCopiesService->consumePullRequest($driveWorkingCopy));
            $this->assertFalse($driveWorkingCopiesService->isPullRequested($driveWorkingCopy));
        });
    }

    public function testARestoreGrantReadsTheBytesOfAnOldBlob(): void
    {
        $driveSpace = $this->createSpace();
        $content = static::uniqueContent('restore me');
        $committedFile = $this->findCommittedFile($this->writeFiles($driveSpace, ['old.txt' => $content]), 'old.txt');
        $this->asWriterOf($driveSpace, function () use ($driveSpace, $committedFile, $content): void {
            $driveWorkingCopiesService = static::getDriveWorkingCopiesService();
            $driveWorkingCopy = $driveWorkingCopiesService->findOrCreateWorkingCopy($driveSpace, 'restorer');
            /** @var DriveRestoreGrant $driveRestoreGrant */
            $driveRestoreGrant = static::getDriveServiceClient()->requestJson('POST', '/workingCopies/' . $driveWorkingCopy->id . '/restoreGrants', [], [
                'driveBlobId' => (int)$committedFile->driveBlobId, 'fileName' => 'old.txt',
            ])->hydrate('grant', DriveRestoreGrant::class);
            $this->assertSame($content, $driveWorkingCopiesService->readRestoreBlob($driveRestoreGrant));
        });
    }

    public function testACallerWithoutAGrantGets404AndAReaderMayNotCreate(): void
    {
        $driveSpace = $this->createSpace();
        $driveWorkingCopy = $this->asWriterOf($driveSpace, fn() => static::getDriveWorkingCopiesService()->findOrCreateWorkingCopy($driveSpace, 'private'));
        $this->asUser('account:9002', ['scope:other'], [DriveScopeGrant::RIGHT_WRITE], function () use ($driveSpace, $driveWorkingCopy): void {
            $driveWorkingCopiesService = static::getDriveWorkingCopiesService();
            $this->assertNull($driveWorkingCopiesService->findWorkingCopy($driveSpace, 'private'));
            $this->assertNull($driveWorkingCopiesService->find((int)$driveWorkingCopy->id, false));
            foreach ([
                'I7' => fn() => $driveWorkingCopiesService->findEntries($driveWorkingCopy),
                'I6' => fn() => $driveWorkingCopiesService->buildBaseMap($driveWorkingCopy),
                'I10' => fn() => $driveWorkingCopiesService->commitChanges($driveWorkingCopy, 'no'),
                'I1' => fn() => $driveWorkingCopiesService->findOrCreateWorkingCopy($driveSpace, 'mine'),
            ] as $routeName => $call) {
                try {
                    $call();
                    $this->fail(sprintf('%s without a grant must answer 404.', $routeName));
                } catch (DriveServiceNotFoundException $exception) {
                    $this->assertSame(404, $exception->serviceStatus);
                }
            }
        });
        $this->asUser('account:9003', [static::buildScopeKey($driveSpace)], [DriveScopeGrant::RIGHT_READ], function () use ($driveSpace): void {
            $this->expectException(DriveServiceForbiddenException::class);
            static::getDriveWorkingCopiesService()->findOrCreateWorkingCopy($driveSpace, 'reader');
        });
    }
}
