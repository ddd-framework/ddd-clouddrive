<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Anchors;

use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaces;
use DDD\Domain\CloudDrive\Services\Anchors\DriveSpaceAnchorsService;
use DDD\Domain\CloudDrive\Services\Anchors\DriveSpaceTitlesService;
use DDD\Domain\CloudDrive\Services\DriveSpacesService;
use PHPUnit\Framework\TestCase;

/**
 * After a record changed, its spaces take the scope keys and the audience's write lock the host asks for
 * (DriveSpaceTitlesService::alignAccessOfSpaces(), hooks findScopeKeysOfAnchoredSpace() /
 * findAudienceWriteLockOfAnchoredSpace()): only what differs is written; null leaves a space as it is.
 */
class DriveSpaceAccessAlignmentTest extends TestCase
{
    public function testOnlyWhatDiffersIsWritten(): void
    {
        $writes = (object)['scopeKeys' => [], 'locks' => []];
        $anchors = new class extends DriveSpaceAnchorsService {
            public function findScopeKeysOfAnchoredSpace(DriveSpace $driveSpace): ?array
            {
                return match ($driveSpace->spaceKey) {
                    'moved' => ['own:1', 'parent:9'],
                    'unchanged' => ['parent:3', 'own:2'],
                    default => null,
                };
            }

            public function findAudienceWriteLockOfAnchoredSpace(DriveSpace $driveSpace): ?bool
            {
                return $driveSpace->spaceKey === 'moved' ? true : null;
            }
        };
        $drive = new class($writes) extends DriveSpacesService {
            public function __construct(protected object $writes)
            {
            }

            public function replaceScopeKeys(DriveSpace $driveSpace, array $scopeKeys): DriveSpace
            {
                $this->writes->scopeKeys[$driveSpace->spaceKey] = $scopeKeys;
                return $driveSpace;
            }

            public function updateSpaceLimits(DriveSpace $driveSpace, ?int $quotaBytes, ?int $maxFileSizeBytes, ?bool $isAudienceWriteLocked, ?string $title): DriveSpace
            {
                $this->writes->locks[$driveSpace->spaceKey] = $isAudienceWriteLocked;
                return $driveSpace;
            }
        };
        $titles = new class($anchors, $drive) extends DriveSpaceTitlesService {
            public function __construct(protected DriveSpaceAnchorsService $anchorsStandIn, protected DriveSpacesService $driveStandIn)
            {
            }

            protected function getDriveSpaceAnchorsService(): DriveSpaceAnchorsService
            {
                return $this->anchorsStandIn;
            }

            protected function getDriveSpacesService(): DriveSpacesService
            {
                return $this->driveStandIn;
            }
        };
        $driveSpaces = new DriveSpaces();
        foreach (['moved' => ['own:1', 'parent:5'], 'unchanged' => ['own:2', 'parent:3'], 'other' => ['x']] as $spaceKey => $scopeKeys) {
            $driveSpace = DriveSpace::newInstance();
            $driveSpace->spaceKey = $spaceKey;
            $driveSpace->scopeKeys = $scopeKeys;
            $driveSpaces->add($driveSpace);
        }

        $titles->alignAccessOfSpaces($driveSpaces);

        $this->assertSame(['moved' => ['own:1', 'parent:9']], $writes->scopeKeys, 'keys compared as sets: the unchanged space is not written');
        $this->assertSame(['moved' => true], $writes->locks);
        $this->assertSame(['own:1', 'parent:9'], $driveSpaces->getElements()[0]->scopeKeys);
    }

    public function testAlignAccessOfAnchorAlignsTheSpacesTheRecordNamesAtOnce(): void
    {
        $writes = (object)['scopeKeys' => [], 'askedKeys' => []];
        $anchors = new class extends DriveSpaceAnchorsService {
            public function findSpaceKeysOfAnchor(string $anchorKind, int $anchorId): array
            {
                return $anchorKind === 'RECORD' && $anchorId === 7 ? ['record:7:files'] : [];
            }

            public function findScopeKeysOfAnchoredSpace(DriveSpace $driveSpace): ?array
            {
                return ['record:7', 'parent:9'];
            }
        };
        $drive = new class($writes) extends DriveSpacesService {
            public function __construct(protected object $writes)
            {
            }

            public function runAsSystem(string $job, callable $callback, mixed ...$arguments): mixed
            {
                return $callback(...$arguments);
            }

            public function findSpacesByKeys(array $spaceKeys, bool $withUsage = false): DriveSpaces
            {
                $this->writes->askedKeys[] = $spaceKeys;
                $driveSpaces = new DriveSpaces();
                foreach ($spaceKeys as $spaceKey) {
                    $driveSpace = DriveSpace::newInstance();
                    $driveSpace->spaceKey = $spaceKey;
                    $driveSpace->scopeKeys = ['record:7', 'parent:5'];
                    $driveSpaces->add($driveSpace);
                }
                return $driveSpaces;
            }

            public function replaceScopeKeys(DriveSpace $driveSpace, array $scopeKeys): DriveSpace
            {
                $this->writes->scopeKeys[$driveSpace->spaceKey] = $scopeKeys;
                return $driveSpace;
            }
        };
        $titles = new class($anchors, $drive) extends DriveSpaceTitlesService {
            public function __construct(protected DriveSpaceAnchorsService $anchorsStandIn, protected DriveSpacesService $driveStandIn)
            {
            }

            protected function getDriveSpaceAnchorsService(): DriveSpaceAnchorsService
            {
                return $this->anchorsStandIn;
            }

            protected function getDriveSpacesService(): DriveSpacesService
            {
                return $this->driveStandIn;
            }
        };

        $titles->alignAccessOfAnchor('RECORD', 7);
        $titles->alignAccessOfAnchor('RECORD', 8);

        $this->assertSame([['record:7:files']], $writes->askedKeys, 'a record that names no space asks the drive nothing');
        $this->assertSame(['record:7:files' => ['parent:9', 'record:7']], $writes->scopeKeys);
    }
}
