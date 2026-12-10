<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Integration\Core;

use DDD\Domain\CloudDrive\Entities\Contexts\DriveScopeGrant;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveCommitResult;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveStagedChange;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveStagedChanges;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopy;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopyFile;
use DDD\Domain\CloudDrive\Services\DriveChangesService;
use DDD\Domain\CloudDrive\Services\DriveMaintenanceService;
use DDD\Domain\CloudDrive\Services\DriveSpaceTransfersService;
use DDD\Domain\CloudDrive\Services\DriveWorkingCopiesService;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient;
use DDD\Infrastructure\Services\DDDService;
use DDD\Tests\CloudDrive\Integration\Support\DriveServerTestCase;

/**
 * Helpers of the client-service suites against the real server: a fresh space with one scope key, files written
 * through a working copy (I1, I8, I16, I18, I10) by a writer of that key.
 */
abstract class DriveCoreIntegrationTestCase extends DriveServerTestCase
{
    public const string WRITER_PRINCIPAL_KEY = 'account:9001';

    /** A fresh INTERNAL space (K1 as SYSTEM) whose one scope key is `scope:<spaceKey>` */
    protected function createSpace(string $prefix = 'core'): DriveSpace
    {
        $spaceKey = static::uniqueKey($prefix);
        /** @var DriveSpace $driveSpace */
        $driveSpace = $this->asSystem(fn() => static::getDriveServiceClient()->requestJson('PUT', '/system/spaces/keys/' . rawurlencode($spaceKey), [], [
            'spaceKind' => 'default', 'audience' => 'INTERNAL', 'title' => 'Test ' . $spaceKey, 'scopeKeys' => ['scope:' . $spaceKey],
        ], DriveServiceClient::OPERATION_KEY_AUTO))->hydrate('driveSpace', DriveSpace::class);
        return $driveSpace;
    }

    /** The one scope key of a space of {@see self::createSpace()} */
    public static function buildScopeKey(DriveSpace $driveSpace): string
    {
        return 'scope:' . $driveSpace->spaceKey;
    }

    /**
     * Runs `$callback` as the writer with the given right on the space (MANAGE for G4/G5)
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    protected function asWriterOf(DriveSpace $driveSpace, callable $callback, string $right = DriveScopeGrant::RIGHT_WRITE, ?DriveSpace $otherDriveSpace = null): mixed
    {
        $scopeKeys = [static::buildScopeKey($driveSpace)];
        if ($otherDriveSpace !== null) {
            $scopeKeys[] = static::buildScopeKey($otherDriveSpace);
        }
        return $this->asUser(self::WRITER_PRINCIPAL_KEY, $scopeKeys, [$right], $callback);
    }

    /**
     * Writes files through a working copy of the space: stage, PUT the bytes, complete, commit
     *
     * @param array<string, string> $contentsByPath
     */
    protected function writeFiles(DriveSpace $driveSpace, array $contentsByPath, string $workingCopyKey = 'writer'): DriveCommitResult
    {
        return $this->asWriterOf($driveSpace, function () use ($driveSpace, $contentsByPath, $workingCopyKey): DriveCommitResult {
            $driveWorkingCopiesService = static::getDriveWorkingCopiesService();
            $driveWorkingCopy = $driveWorkingCopiesService->findOrCreateWorkingCopy($driveSpace, $workingCopyKey);
            $this->stageAndUpload($driveWorkingCopy, $contentsByPath);
            return $driveWorkingCopiesService->commitChanges($driveWorkingCopy, 'Write ' . implode(', ', array_keys($contentsByPath)), array_keys($contentsByPath));
        });
    }

    /**
     * Stages ADDED changes and sends their bytes (I8, I16, I18) under the current context
     *
     * @param array<string, string> $contentsByPath
     */
    protected function stageAndUpload(DriveWorkingCopy $driveWorkingCopy, array $contentsByPath): void
    {
        $driveWorkingCopiesService = static::getDriveWorkingCopiesService();
        $driveStagedChanges = new DriveStagedChanges();
        foreach ($contentsByPath as $path => $content) {
            $driveStagedChange = new DriveStagedChange();
            $driveStagedChange->path = $path;
            $driveStagedChange->changeKind = 'ADDED';
            $driveStagedChange->sha256 = hash('sha256', $content);
            $driveStagedChange->sizeBytes = strlen($content);
            $driveStagedChange->contentType = 'text/plain';
            $driveStagedChanges->add($driveStagedChange);
        }
        $driveStagedUploads = $driveWorkingCopiesService->stageChanges($driveWorkingCopy, $driveStagedChanges);
        foreach ($driveStagedUploads->getElements() as $driveStagedUpload) {
            $driveStagedBlobUpload = $driveStagedUpload->stagedBlob ?? null;
            if ($driveStagedBlobUpload === null || $driveStagedBlobUpload->isContentKnown) {
                continue;
            }
            $driveWorkingCopiesService->putStagedBlob($driveStagedBlobUpload, $contentsByPath[$driveStagedUpload->path]);
            $driveWorkingCopiesService->completeStagedBlob($driveStagedBlobUpload);
        }
    }

    /** The committed file of a path */
    protected function findCommittedFile(DriveCommitResult $driveCommitResult, string $path): DriveWorkingCopyFile
    {
        $driveWorkingCopyFile = $driveCommitResult->committedFiles->findByPath($path);
        $this->assertNotNull($driveWorkingCopyFile, sprintf('"%s" was not committed: %s', $path, $driveCommitResult->buildSummaryLine()));
        return $driveWorkingCopyFile;
    }

    /** A random text, so no blob of another test is reused */
    public static function uniqueContent(string $label): string
    {
        return $label . ' ' . bin2hex(random_bytes(16)) . "\n";
    }

    public static function getDriveChangesService(): DriveChangesService
    {
        /** @var DriveChangesService $driveChangesService */
        $driveChangesService = DDDService::instance()->getService(DriveChangesService::class);
        return $driveChangesService;
    }

    public static function getDriveWorkingCopiesService(): DriveWorkingCopiesService
    {
        /** @var DriveWorkingCopiesService $driveWorkingCopiesService */
        $driveWorkingCopiesService = DDDService::instance()->getService(DriveWorkingCopiesService::class);
        return $driveWorkingCopiesService;
    }

    public static function getDriveSpaceTransfersService(): DriveSpaceTransfersService
    {
        /** @var DriveSpaceTransfersService $driveSpaceTransfersService */
        $driveSpaceTransfersService = DDDService::instance()->getService(DriveSpaceTransfersService::class);
        return $driveSpaceTransfersService;
    }

    public static function getDriveMaintenanceService(): DriveMaintenanceService
    {
        /** @var DriveMaintenanceService $driveMaintenanceService */
        $driveMaintenanceService = DDDService::instance()->getService(DriveMaintenanceService::class);
        return $driveMaintenanceService;
    }
}
