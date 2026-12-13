<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Integration\Agents;

use DDD\Domain\AI\Entities\Drives\AgentDriveFile;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Entities\Files\AgentFileSinkContext;
use DDD\Domain\AI\Entities\Files\AgentFileToStore;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopy;
use DDD\Domain\CloudDrive\Services\AI\AgentSpaceDriveSpacesService;
use DDD\Domain\CloudDrive\Services\AI\DriveSpaceMountResolverService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Tests\CloudDrive\Integration\Agents\Support\AgentDriveServerTestCase;
use DDD\Tests\CloudDrive\Integration\Agents\Support\OwnDriveAgentFileSinkService;

/**
 * The agent's drive store on the drive service: the own drive by key (K2/K1) with the library mounted read-only (B4),
 * a folder page (C1), files by path and reference (C6/C7), Drive→Drive saves (F7) with the stale-base refusal (D1/D5),
 * a save from bytes, the content reader (D4)
 */
class AgentDriveStoreIntegrationTest extends AgentDriveServerTestCase
{
    public function testTheOwnDriveIsCreatedOnceByKeyAndTheLibraryIsMountedReadOnly(): void
    {
        $librarySpace = $this->createLibrary(['Brand/Logo.svg' => '<svg xmlns="http://www.w3.org/2000/svg"/>']);
        $agentDriveMounts = $this->findMounts();

        $ownDriveMount = $this->findOwnDriveMount($agentDriveMounts);
        self::assertSame(AgentDriveMount::MODE_READ_WRITE, $ownDriveMount->mode);
        $libraryMount = $this->findMountOfSpace($agentDriveMounts, $librarySpace);
        self::assertSame(AgentDriveMount::MODE_READ_ONLY, $libraryMount->mode);

        $ownDriveSpace = $this->asSystem(fn(): ?DriveSpace => static::getServiceCalls()->findSpaceByKey(DriveSpaceMountResolverService::buildOwnDriveSpaceKey((int)$this->agentSpace->id)));
        self::assertSame((string)$ownDriveSpace?->id, (string)$ownDriveMount->spaceKey);
        self::assertSame(DriveSpaceMountResolverService::OWN_DRIVE_SPACE_KIND, $ownDriveSpace?->spaceKind);
        self::assertSame((int)$this->agentSpace->id, (new AgentSpaceDriveSpacesService())->findAgentSpaceIdOfDriveSpaceId((int)$ownDriveSpace->id));

        static::getMountResolver()->reset();
        self::assertSame((string)$ownDriveMount->spaceKey, (string)$this->findOwnDriveMount($this->findMounts())->spaceKey, 'found again, not created twice');
    }

    public function testAFolderIsListedPageByPageAndFilesAreFoundByPathAndReference(): void
    {
        $librarySpace = $this->createLibrary(['Brand/a.txt' => 'a', 'Brand/b.txt' => 'b', 'Brand/c.txt' => 'c']);
        $agentDriveMounts = $this->findMounts();
        $libraryMount = $this->findMountOfSpace($agentDriveMounts, $librarySpace);
        $store = static::getStore();

        $this->asAgent(function () use ($store, $libraryMount, $agentDriveMounts): void {
            $firstPage = $store->listDriveFiles($this->buildProvenance(), static::buildPath($libraryMount, 'Brand'), null, 2);
            self::assertSame(3, $firstPage->totalCount);
            self::assertSame(['a.txt', 'b.txt'], array_map(static fn(AgentDriveFile $agentDriveFile): string => $agentDriveFile->name, $firstPage->agentDriveFiles->getElements()));
            self::assertNotNull($firstPage->nextCursor);
            $secondPage = $store->listDriveFiles($this->buildProvenance(), static::buildPath($libraryMount, 'Brand'), $firstPage->nextCursor, 2);
            self::assertSame(['c.txt'], array_map(static fn(AgentDriveFile $agentDriveFile): string => $agentDriveFile->name, $secondPage->agentDriveFiles->getElements()));
            self::assertSame('drivespaces/' . $libraryMount->mountName . '/Brand/c.txt', $secondPage->agentDriveFiles->first()->path);

            $foundFiles = $store->findDriveFiles($this->buildProvenance(), [static::buildPath($libraryMount, 'Brand/b.txt'), static::buildPath($libraryMount, 'Brand/missing.txt')]);
            self::assertSame(1, $foundFiles->count(), 'a missing path is left out');
            $reference = $foundFiles->first()->reference;
            $referencedFiles = $store->findDriveFiles($this->buildProvenance(), [static::buildReference($this->findOwnDriveMount($agentDriveMounts), (int)substr($reference, strlen('drive/')))]);
            self::assertSame('drivespaces/' . $libraryMount->mountName . '/Brand/b.txt', $referencedFiles->first()?->path, 'a reference takes the mount of its node\'s space');
        });
    }

    public function testALibraryFileIsSavedIntoTheOwnDriveAndReadBack(): void
    {
        $librarySpace = $this->createLibrary(['Brand/plan.md' => "# Plan\nv1"]);
        $agentDriveMounts = $this->findMounts();
        $libraryMount = $this->findMountOfSpace($agentDriveMounts, $librarySpace);
        $ownDriveMount = $this->findOwnDriveMount($agentDriveMounts);
        $store = static::getStore();

        $this->asAgent(function () use ($store, $libraryMount, $ownDriveMount): void {
            $saveResult = $store->saveDriveFiles($this->buildProvenance(), [static::buildPath($libraryMount, 'Brand/plan.md')], $ownDriveMount, 'copies');
            self::assertSame([], $saveResult->refusedLines);
            self::assertSame('copies/plan.md', $saveResult->savedFiles->first()?->path);

            $agentDriveFileContent = $store->readDriveFileContent($this->buildProvenance(), static::buildPath($ownDriveMount, 'copies/plan.md'), 1024);
            self::assertSame("# Plan\nv1", $agentDriveFileContent->getBytes());
            self::assertSame('plan.md', $agentDriveFileContent->fileName);
            self::assertSame(hash('sha256', "# Plan\nv1"), $agentDriveFileContent->sha256);

            try {
                $store->readDriveFileContent($this->buildProvenance(), static::buildPath($ownDriveMount, 'copies/plan.md'), 3);
                self::fail('A file over the limit is refused before its bytes are read.');
            } catch (BadRequestException $refusal) {
                self::assertStringContainsString('plan.md', $refusal->getMessage());
            }
            $this->expectException(NotFoundException::class);
            $store->readDriveFileContent($this->buildProvenance(), static::buildPath($ownDriveMount, 'copies/none.md'), 1024);
        });
    }

    public function testADraftCopiedFromAnOlderVersionOfTheTargetIsNotSavedOverANewerOne(): void
    {
        $ownDriveMount = $this->findOwnDriveMount($this->findMounts());
        $ownDriveSpace = $this->asSystem(fn(): ?DriveSpace => static::getMountResolver()->findOwnDriveSpace($this->agentSpace));
        $this->writeFiles($ownDriveSpace, ['plan.md' => 'v1']);
        $store = static::getStore();
        // the agent takes a draft of plan.md (F7 records the copy's origin), a colleague saves plan.md meanwhile
        $draftResult = $this->asAgent(fn() => $store->saveDriveFiles($this->buildProvenance(), [static::buildPath($ownDriveMount, 'plan.md')], $ownDriveMount, 'draft'));
        self::assertSame('draft/plan.md', $draftResult->savedFiles->first()?->path);
        $this->writeFiles($ownDriveSpace, ['plan.md' => 'v2 by a colleague']);

        $saveResult = $this->asAgent(fn() => $store->saveDriveFiles($this->buildProvenance(), [static::buildPath($ownDriveMount, 'draft/plan.md')], $ownDriveMount, ''));

        self::assertSame(0, $saveResult->savedFiles->count());
        self::assertCount(1, $saveResult->refusedLines);
        self::assertStringContainsString('newer version', $saveResult->refusedLines[0]);
        $agentDriveFileContent = $this->asAgent(fn() => $store->readDriveFileContent($this->buildProvenance(), static::buildPath($ownDriveMount, 'plan.md'), 1024));
        self::assertSame('v2 by a colleague', $agentDriveFileContent->getBytes(), 'the colleague\'s version stays');

        // copying the target onto the draft makes its newest version the base: then the save goes through
        $this->asAgent(fn() => $store->saveDriveFiles($this->buildProvenance(), [static::buildPath($ownDriveMount, 'plan.md')], $ownDriveMount, 'draft'));
        $againResult = $this->asAgent(fn() => $store->saveDriveFiles($this->buildProvenance(), [static::buildPath($ownDriveMount, 'draft/plan.md')], $ownDriveMount, ''));
        self::assertSame([], $againResult->refusedLines);
    }

    /**
     * A copy into the own drive during a turn reaches the sandbox of the call in the same turn: the working copy of the
     * call's key is marked for a pull, and its change feed lists the copy. The feed leaves out what a working copy wrote
     * itself (its runner holds those files), so a copy written under the sandbox's key never reached it.
     */
    public function testACopyIntoTheOwnDriveIsInTheFeedOfTheCallsWorkingCopyAndMarksItForAPull(): void
    {
        $librarySpace = $this->createLibrary(['Brand/logo.txt' => 'logo']);
        $agentDriveMounts = $this->findMounts();
        $libraryMount = $this->findMountOfSpace($agentDriveMounts, $librarySpace);
        $ownDriveMount = $this->findOwnDriveMount($agentDriveMounts);
        $ownDriveSpace = $this->asSystem(fn(): ?DriveSpace => static::getMountResolver()->findOwnDriveSpace($this->agentSpace));
        $callProvenance = $this->buildProvenance();
        $callProvenance->workspaceKey = 'space-' . (int)$this->agentSpace->id;
        $store = static::getStore();

        $this->asAgent(function () use ($store, $callProvenance, $libraryMount, $ownDriveMount, $ownDriveSpace): void {
            $driveWorkingCopiesService = static::getDriveWorkingCopiesService();
            $driveWorkingCopy = $driveWorkingCopiesService->findOrCreateWorkingCopy($ownDriveSpace, (string)$callProvenance->workspaceKey);
            $driveWorkingCopiesService->consumePullRequest($driveWorkingCopy);

            $saveResult = $store->saveDriveFiles($callProvenance, [static::buildPath($libraryMount, 'Brand/logo.txt')], $ownDriveMount, 'out/logos');

            self::assertSame([], $saveResult->refusedLines);
            self::assertTrue($driveWorkingCopiesService->isPullRequested($driveWorkingCopy), 'the sandbox pulls at its next call of this turn');
            $copiedFile = $driveWorkingCopiesService->findChangesSince($driveWorkingCopy)->changedFiles->findByPath('out/logos/logo.txt');
            self::assertNotNull($copiedFile, 'the copy is in the feed of the working copy');
            self::assertNotNull($copiedFile->versionId);
        });
    }

    /**
     * The field case: a picture of a single image call stored into a NEW folder of the own drive did not reach the
     * running sandbox in the same turn (no pull mark: only the next turn pulled). The sink marks the working copy of the
     * context's workspace, and the file is in its feed with its content hash, so the next shell call pulls it.
     */
    public function testAFileTheSinkWritesIntoANewFolderMarksTheSandboxForAPullAndIsInItsFeed(): void
    {
        $ownDriveSpace = $this->asSystem(fn(): ?DriveSpace => static::getMountResolver()->findOrCreateOwnDriveSpace($this->agentSpace));
        $workspaceKey = 'space-' . (int)$this->agentSpace->id;
        $driveWorkingCopiesService = static::getDriveWorkingCopiesService();
        $driveWorkingCopy = $this->asAgent(function () use ($driveWorkingCopiesService, $ownDriveSpace, $workspaceKey): DriveWorkingCopy {
            $driveWorkingCopy = $driveWorkingCopiesService->findOrCreateWorkingCopy($ownDriveSpace, $workspaceKey);
            $driveWorkingCopiesService->consumePullRequest($driveWorkingCopy);
            return $driveWorkingCopy;
        });
        $sink = new OwnDriveAgentFileSinkService($ownDriveSpace, $this->buildAgentContext());
        $agentFileToStore = new AgentFileToStore();
        $agentFileToStore->bytes = 'picture bytes';
        $agentFileToStore->contentType = 'text/plain';
        $agentFileToStore->folderPath = 'work/cards/img2';
        $agentFileToStore->fileName = 'tooth.txt';
        $agentFileSinkContext = new AgentFileSinkContext();
        $agentFileSinkContext->agentSpaceId = (int)$this->agentSpace->id;
        $agentFileSinkContext->accountId = $this->accountId;
        $agentFileSinkContext->workspaceKey = $workspaceKey;

        $agentStoredFile = $sink->storeFile($agentFileToStore, $agentFileSinkContext);

        self::assertTrue($agentStoredFile->isWritten(), (string)$agentStoredFile->reason);
        $this->asAgent(function () use ($driveWorkingCopiesService, $driveWorkingCopy): void {
            self::assertTrue($driveWorkingCopiesService->isPullRequested($driveWorkingCopy), 'the sandbox pulls at its next call of this turn');
            $storedFile = $driveWorkingCopiesService->findChangesSince($driveWorkingCopy)->changedFiles->findByPath('work/cards/img2/tooth.txt');
            self::assertNotNull($storedFile, 'the file in the new folder is in the feed of the working copy');
            self::assertSame(hash('sha256', 'picture bytes'), strtolower((string)$storedFile->sha256));
        });
    }

    public function testAFileWrittenFromBytesIsFoundAsACard(): void
    {
        $ownDriveMount = $this->findOwnDriveMount($this->findMounts());
        $ownDriveSpace = $this->asSystem(fn(): ?DriveSpace => static::getMountResolver()->findOwnDriveSpace($this->agentSpace));
        $this->asAgent(fn() => static::getDriveVersionsService()->writeFileContent($ownDriveSpace, 'notes/today.txt', 'hello', 'text/plain', 'agent note'));
        $store = static::getStore();

        $agentDriveFiles = $this->asAgent(fn() => $store->findDriveFiles($this->buildProvenance(), [static::buildPath($ownDriveMount, 'notes/today.txt')]));
        $agentDriveFile = $agentDriveFiles->first();
        self::assertSame('notes/today.txt', $agentDriveFile?->path);
        self::assertSame(5, $agentDriveFile?->sizeBytes);
        $cards = $this->asAgent(fn() => $store->findFileCards([$agentDriveFile->reference], null));
        self::assertSame('today.txt', $cards->first()?->name);
    }
}
