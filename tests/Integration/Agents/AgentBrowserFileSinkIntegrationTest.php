<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Integration\Agents;

use DDD\Domain\AI\Entities\Browser\Files\BrowserFileSinkContext;
use DDD\Domain\AI\Entities\Browser\Files\BrowserFilesToStore;
use DDD\Domain\AI\Entities\Browser\Files\BrowserFileToStore;
use DDD\Domain\AI\Entities\Browser\Files\BrowserStoredFile;
use DDD\Domain\AI\Entities\Browser\Files\BrowserStoredFiles;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Tests\CloudDrive\Integration\Agents\Support\AgentDriveServerTestCase;
use DDD\Tests\CloudDrive\Integration\Agents\Support\TestAgentBrowserFileSinkService;
use Throwable;

/**
 * The browser's file sink on the drive service: a download is stored as the operator (F1, F3/F4, F5 with origin
 * UPLOAD, untrusted, bulk), found again by its hash (F6) instead of fetched twice, a failed send gives the upload up
 * (F8), the states of stored files come from their versions (C6 + D5)
 */
class AgentBrowserFileSinkIntegrationTest extends AgentDriveServerTestCase
{
    protected TestAgentBrowserFileSinkService $sinkService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sinkService = new TestAgentBrowserFileSinkService();
        $this->sinkService->ownDriveFinder = fn(): DriveSpace => $this->findOwnDriveSpace();
        $this->sinkService->operatorContextBuilder = fn(): DriveCallContext => $this->buildAgentContext();
    }

    public function testADownloadIsStoredOnceAndFoundAgainByItsHash(): void
    {
        $bytes = '%PDF-1.7 browser test ' . bin2hex(random_bytes(8));
        $storedFile = $this->sinkService->storeFile($this->createFile('report.pdf', $bytes), $this->createContext());

        self::assertContains($storedFile->getState(), [BrowserStoredFile::STATE_STORED, BrowserStoredFile::STATE_SCAN_PENDING], (string)$storedFile->refusalReason);
        self::assertSame('web/example.com/files/report.pdf', $storedFile->path);
        self::assertSame(hash('sha256', $bytes), $storedFile->sha256);
        $ownDriveMount = $this->findOwnDriveMount($this->findMounts());
        $agentDriveFileContent = $this->asAgent(fn() => static::getStore()->readDriveFileContent($this->buildProvenance(), static::buildPath($ownDriveMount, 'web/example.com/files/report.pdf'), 1024));
        self::assertSame($bytes, $agentDriveFileContent->getBytes());

        $browserFilesToStore = new BrowserFilesToStore();
        $knownFile = $this->createFile('copy-of-report.pdf', $bytes);
        $knownFile->sha256 = hash('sha256', $bytes);
        $browserFilesToStore->add($knownFile);
        $newFile = $this->createFile('other.pdf', 'other');
        $newFile->sha256 = hash('sha256', 'other');
        $browserFilesToStore->add($newFile);
        $storedFiles = $this->sinkService->findStoredFiles($browserFilesToStore, $this->createContext());
        self::assertSame(1, $storedFiles->count(), 'only the content the drive holds is not fetched again');
        self::assertSame('web/example.com/files/report.pdf', $storedFiles->first()?->path);
    }

    public function testAPageBelowTheHiddenDownloadsRootKeepsItsFolders(): void
    {
        $bytes = '<html>about ' . bin2hex(random_bytes(4)) . '</html>';
        $browserFileToStore = $this->createFile('index.html', $bytes);
        $browserFileToStore->targetFolder = '.agent/web/example.com/pages/about-us/';
        $storedFile = $this->sinkService->storeFile($browserFileToStore, $this->createContext());

        self::assertSame('.agent/web/example.com/pages/about-us/index.html', $storedFile->path, (string)$storedFile->refusalReason);
        $ownDriveSpace = $this->findOwnDriveSpace();
        $storedNode = $this->asAgent(fn() => $this->sinkService->findNodeOfPath($ownDriveSpace, '.agent/web/example.com/pages/about-us/index.html'));
        self::assertNotNull($storedNode, 'the page folder exists below the dot folder');
        self::assertTrue((bool)$storedNode->isSystem, '.agent is a system folder of the service: hidden from the owner\'s lists');
    }

    public function testATargetInTheUnscannedWorkFolderIsRefusedAndNothingIsWritten(): void
    {
        $browserFileToStore = $this->createFile('payload.pdf', '%PDF payload ' . bin2hex(random_bytes(4)));
        $browserFileToStore->targetFolder = 'work/conversation-1/downloads';
        $storedFile = $this->sinkService->storeFile($browserFileToStore, $this->createContext());

        self::assertSame(BrowserStoredFile::STATE_REFUSED, $storedFile->getState(), 'the service names work/ with scan false');
        self::assertStringContainsString('without a malware scan', (string)$storedFile->refusalReason);
        self::assertSame('work/conversation-1/downloads/payload.pdf', $storedFile->path);
        self::assertNull($this->sinkService->lastReservation, 'no upload was reserved');
        $ownDriveSpace = $this->findOwnDriveSpace();
        self::assertNull($this->asAgent(fn() => $this->sinkService->findNodeOfPath($ownDriveSpace, 'work/conversation-1/downloads/payload.pdf')), 'nothing was written');
    }

    public function testAFailedSendGivesTheUploadUpAndNothingIsStored(): void
    {
        $this->sinkService->reservationChanger = static function ($reservation): void {
            $reservation->uploadToken = 'not-the-token-of-this-upload';
        };
        $storeFailure = null;
        try {
            $storedFile = $this->sinkService->storeFile($this->createFile('broken.pdf', '%PDF broken ' . bin2hex(random_bytes(4))), $this->createContext());
            self::assertNotSame(BrowserStoredFile::STATE_STORED, $storedFile->getState());
        } catch (Throwable $throwable) {
            $storeFailure = $throwable;
        }
        self::assertNotNull($this->sinkService->lastReservation, 'the upload was reserved');
        $blobId = (int)$this->sinkService->lastReservation->driveBlobId;
        // F8 ran: the upload is given up, its blob FAILED (a second cancel answers the state it holds)
        self::assertSame('FAILED', $this->asAgent(fn(): string => static::getServiceCalls()->cancelUpload($blobId)));
        $ownDriveMount = $this->findOwnDriveMount($this->findMounts());
        $foundFiles = $this->asAgent(fn() => static::getStore()->findDriveFiles($this->buildProvenance(), [static::buildPath($ownDriveMount, 'web/example.com/files/broken.pdf')]));
        self::assertSame(0, $foundFiles->count(), 'no file was written' . ($storeFailure !== null ? ' (' . $storeFailure->getMessage() . ')' : ''));
    }

    public function testTheStatesOfStoredFilesComeFromTheirVersions(): void
    {
        $this->sinkService->storeFile($this->createFile('kept.pdf', '%PDF kept ' . bin2hex(random_bytes(4))), $this->createContext());
        $browserStoredFiles = new BrowserStoredFiles();
        foreach (['kept.pdf', 'never-stored.pdf'] as $fileName) {
            $browserStoredFile = new BrowserStoredFile();
            $browserStoredFile->path = 'web/example.com/files/' . $fileName;
            $browserStoredFile->state = BrowserStoredFile::STATE_SCAN_PENDING;
            $browserStoredFiles->add($browserStoredFile);
        }

        $currentStates = $this->sinkService->findFileStates($browserStoredFiles, $this->createContext());

        self::assertContains($currentStates->findByPath('web/example.com/files/kept.pdf')?->getState(), [BrowserStoredFile::STATE_STORED, BrowserStoredFile::STATE_SCAN_PENDING]);
        self::assertSame(BrowserStoredFile::STATE_FAILED, $currentStates->findByPath('web/example.com/files/never-stored.pdf')?->getState());
    }

    protected function createContext(): BrowserFileSinkContext
    {
        $browserFileSinkContext = new BrowserFileSinkContext();
        $browserFileSinkContext->agentSpaceId = (int)$this->agentSpace->id;
        $browserFileSinkContext->accountId = $this->accountId;
        $browserFileSinkContext->toolName = 'browser_download';
        return $browserFileSinkContext;
    }

    protected function createFile(string $fileName, string $bytes): BrowserFileToStore
    {
        $browserFileToStore = new BrowserFileToStore();
        $browserFileToStore->kind = 'download';
        $browserFileToStore->fileName = $fileName;
        $browserFileToStore->targetFolder = 'web/example.com/files';
        $browserFileToStore->sourceUrl = 'https://example.com/files/' . $fileName;
        $browserFileToStore->setBytes($bytes);
        return $browserFileToStore;
    }
}
