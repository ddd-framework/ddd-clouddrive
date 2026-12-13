<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Integration\Agents;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDrivePath;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveStagedChange;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveStagedChanges;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopy;
use DDD\Domain\CloudDrive\Services\DriveWorkingCopyListenersService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Tests\CloudDrive\Integration\Agents\Support\AgentDriveServerTestCase;
use DDD\Tests\CloudDrive\Integration\Agents\Support\CountingDriveWorkingCopyListener;
use ReflectionProperty;

/**
 * Files of the own drive the sandbox saved but did not commit are committed before `showFiles` shows them and before
 * `copyFiles` copies them: one flush of the sandbox and one commit for all of them, not one of each per file.
 */
class AgentDriveSourceCommitIntegrationTest extends AgentDriveServerTestCase
{
    protected CountingDriveWorkingCopyListener $countingListener;

    /** The provenance of the call whose working copy holds the saved files */
    protected AgentToolCallProvenance $callProvenance;

    /** @var iterable<mixed> */
    protected iterable $previousListeners = [];

    protected function setUp(): void
    {
        parent::setUp();
        $driveWorkingCopyListenersService = static::getDriveWorkingCopyListenersService();
        $this->previousListeners = (new ReflectionProperty(DriveWorkingCopyListenersService::class, 'listeners'))->getValue($driveWorkingCopyListenersService);
        $this->countingListener = new CountingDriveWorkingCopyListener();
        $driveWorkingCopyListenersService->setListeners([$this->countingListener]);
    }

    protected function tearDown(): void
    {
        static::getDriveWorkingCopyListenersService()->setListeners($this->previousListeners);
        parent::tearDown();
    }

    public function testShowFilesCommitsTheSavedFilesOfTheOwnDriveWithOneFlushAndOneCommit(): void
    {
        $contentsByPath = ['pics/a.txt' => 'picture a', 'pics/b.txt' => 'picture b', 'pics/c.txt' => 'picture c'];
        $agentDrivePaths = $this->saveIntoTheOwnWorkingCopy($contentsByPath);
        $callProvenance = $this->callProvenance;

        $agentDriveFiles = $this->asAgent(fn() => static::getStore()->findDriveFiles($callProvenance, $agentDrivePaths));

        self::assertSame(3, $agentDriveFiles->count(), 'every saved file shows as a card');
        self::assertSame(1, $this->countingListener->commitCount, 'one commit for all files');
        self::assertSame(array_keys($contentsByPath), $this->countingListener->committedPaths);
        self::assertLessThanOrEqual(2, $this->countingListener->flushCount, 'the flush before the read and the one of the commit, not two per file');
    }

    public function testCopyFilesCommitsItsSavedSourcesOnceAndCopiesEach(): void
    {
        $contentsByPath = ['draft/one.md' => 'one', 'draft/two.md' => 'two'];
        $agentDrivePaths = $this->saveIntoTheOwnWorkingCopy($contentsByPath);
        $callProvenance = $this->callProvenance;
        $ownDriveMount = $this->findOwnDriveMount($this->findMounts());

        $agentDriveSaveResult = $this->asAgent(fn() => static::getStore()->saveDriveFiles($callProvenance, $agentDrivePaths, $ownDriveMount, 'final'));

        self::assertSame([], $agentDriveSaveResult->refusedLines);
        self::assertSame(['final/one.md', 'final/two.md'], array_map(static fn($agentDriveFile): string => (string)$agentDriveFile->path, $agentDriveSaveResult->savedFiles->getElements()));
        self::assertSame(1, $this->countingListener->commitCount, 'one commit for all sources');
        self::assertLessThanOrEqual(2, $this->countingListener->flushCount);
        $agentDriveFileContent = $this->asAgent(fn() => static::getStore()->readDriveFileContent($callProvenance, static::buildPath($ownDriveMount, 'final/two.md'), 1024));
        self::assertSame('two', $agentDriveFileContent->getBytes(), 'the copy carries the saved content');
    }

    /**
     * Saves files into the working copy of the call (staged and uploaded, not committed), as the sandbox's save does
     *
     * under the provenance of the call ({@see $callProvenance}); answers the paths of the files
     *
     * @param array<string, string> $contentsByPath
     * @return AgentDrivePath[]
     */
    protected function saveIntoTheOwnWorkingCopy(array $contentsByPath): array
    {
        $ownDriveMount = $this->findOwnDriveMount($this->findMounts());
        $ownDriveSpace = $this->asSystem(fn(): ?DriveSpace => static::getMountResolver()->findOwnDriveSpace($this->agentSpace));
        $callProvenance = $this->callProvenance = $this->buildProvenance();
        $callProvenance->workspaceKey = 'space-' . (int)$this->agentSpace->id;
        $this->asAgent(function () use ($ownDriveSpace, $callProvenance, $contentsByPath): void {
            $driveWorkingCopiesService = static::getDriveWorkingCopiesService();
            $driveWorkingCopy = $driveWorkingCopiesService->findOrCreateWorkingCopy($ownDriveSpace, (string)$callProvenance->workspaceKey);
            $this->stageAndUploadContents($driveWorkingCopy, $contentsByPath);
        });
        $this->countingListener->flushCount = 0;
        $this->countingListener->commitCount = 0;
        $this->countingListener->committedPaths = [];
        $agentDrivePaths = [];
        foreach (array_keys($contentsByPath) as $path) {
            $agentDrivePaths[] = static::buildPath($ownDriveMount, (string)$path);
        }
        return $agentDrivePaths;
    }

    /** @param array<string, string> $contentsByPath */
    protected function stageAndUploadContents(DriveWorkingCopy $driveWorkingCopy, array $contentsByPath): void
    {
        $driveWorkingCopiesService = static::getDriveWorkingCopiesService();
        $driveStagedChanges = new DriveStagedChanges();
        foreach ($contentsByPath as $path => $content) {
            $driveStagedChange = new DriveStagedChange();
            $driveStagedChange->path = (string)$path;
            $driveStagedChange->changeKind = 'ADDED';
            $driveStagedChange->sha256 = hash('sha256', $content);
            $driveStagedChange->sizeBytes = strlen($content);
            $driveStagedChange->contentType = 'text/plain';
            $driveStagedChanges->add($driveStagedChange);
        }
        foreach ($driveWorkingCopiesService->stageChanges($driveWorkingCopy, $driveStagedChanges)->getElements() as $driveStagedUpload) {
            $driveStagedBlobUpload = $driveStagedUpload->stagedBlob ?? null;
            if ($driveStagedBlobUpload === null || $driveStagedBlobUpload->isContentKnown) {
                continue;
            }
            $driveWorkingCopiesService->putStagedBlob($driveStagedBlobUpload, $contentsByPath[$driveStagedUpload->path]);
            $driveWorkingCopiesService->completeStagedBlob($driveStagedBlobUpload);
        }
    }

    public static function getDriveWorkingCopyListenersService(): DriveWorkingCopyListenersService
    {
        /** @var DriveWorkingCopyListenersService $driveWorkingCopyListenersService */
        $driveWorkingCopyListenersService = DDDService::instance()->getService(DriveWorkingCopyListenersService::class);
        return $driveWorkingCopyListenersService;
    }
}
