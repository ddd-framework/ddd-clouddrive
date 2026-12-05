<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Anchors;

use DDD\Domain\Base\Entities\ChangeHistory\ChangeHistory;
use DDD\Domain\CloudDrive\Entities\Spaces\Anchors\DriveOrphanSpaceDecision;
use DDD\Domain\CloudDrive\Entities\Spaces\Anchors\DriveSpaceAnchor;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaces;
use DDD\Domain\CloudDrive\MessageHandlers\Anchors\RefreshDriveSpaceTitlesHandler;
use DDD\Domain\CloudDrive\MessageHandlers\Anchors\RefreshDriveSpaceTitlesMessage;
use DDD\Domain\CloudDrive\Services\Anchors\DriveOrphanSpacesService;
use DDD\Domain\CloudDrive\Services\Anchors\DriveSpaceAnchorsService;
use DDD\Domain\CloudDrive\Services\Anchors\DriveSpaceTitlesService;
use DDD\Domain\CloudDrive\Services\DriveSpacesService;
use DDD\Infrastructure\Base\DateTime\DateTime;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/**
 * The stored titles of anchored spaces follow their records (a title already right is never written, a dry run writes
 * nothing, a space without record keeps its title), a rename refreshes the spaces the host names for the record, and
 * the clean-up erases only empty spaces whose record is gone and eval scratch spaces older than 24 h. Stand-ins for the
 * drive service and the host's anchors.
 */
class DriveSpaceTitlesAndOrphansTest extends TestCase
{
    public function testATitleIsWrittenOnlyWhenItDiffersAndNeverInADryRun(): void
    {
        $driveSpacesService = $this->driveSpacesServiceStandIn();
        $driveSpacesService->storedTitlesBySpaceId = [8193 => 'Admin-Team', 9 => 'Persönlich · Mia Muster'];
        $driveSpaceTitlesService = $this->driveSpaceTitlesServiceWith($driveSpacesService, $this->anchorsStandIn());
        $adminTeamSpace = $this->space(8193, DriveSpace::OWN_DRIVE_SPACE_KIND, 'Agent space 13');
        $personalSpace = $this->space(9, DriveSpace::OWN_DRIVE_SPACE_KIND, 'Persönlich · Mia Muster');
        $deletedSpace = $this->space(70, DriveSpace::OWN_DRIVE_SPACE_KIND, 'Agent space 99');

        $dryRunChange = $driveSpaceTitlesService->refreshTitleOfSpace($adminTeamSpace, true);
        $this->assertSame(DriveSpaceTitlesService::OUTCOME_WOULD_UPDATE, $dryRunChange->outcome);
        $this->assertSame(['Agent space 13', 'Admin-Team'], [$dryRunChange->titleBefore, $dryRunChange->titleAfter]);
        $this->assertSame([], $driveSpacesService->writtenTitles, 'a dry run writes nothing');

        $this->assertSame(DriveSpaceTitlesService::OUTCOME_UPDATED, $driveSpaceTitlesService->refreshTitleOfSpace($adminTeamSpace)->outcome);
        $this->assertSame(DriveSpaceTitlesService::OUTCOME_UNCHANGED, $driveSpaceTitlesService->refreshTitleOfSpace($personalSpace)->outcome);
        $deletedChange = $driveSpaceTitlesService->refreshTitleOfSpace($deletedSpace);
        $this->assertSame(DriveSpaceTitlesService::OUTCOME_NO_ANCHOR, $deletedChange->outcome);
        $this->assertSame('Agent space 99', $deletedChange->titleAfter, 'a space without record keeps its title');
        $this->assertSame([8193 => 'Admin-Team'], $driveSpacesService->writtenTitles);
    }

    public function testARenameRefreshesTheSpacesTheHostNamesForTheRecord(): void
    {
        $driveSpacesService = $this->driveSpacesServiceStandIn();
        $driveSpacesService->storedTitlesBySpaceId = [41 => 'Restaurant · Zur Linde (neu)', 42 => 'Küche · Zur Linde (neu)'];
        $driveSpacesService->spacesByKey = [
            'restaurant:4' => $this->space(41, 'restaurant', 'Restaurant · Zur Linde'),
            'kitchen:4' => $this->space(42, 'restaurant', 'Küche · Zur Linde'),
            'restaurant:5' => $this->space(43, 'restaurant', 'Restaurant · Zur Post'),
        ];
        $driveSpaceAnchorsService = $this->anchorsStandIn();
        $driveSpaceAnchorsService->spaceKeysByAnchor = ['RESTAURANT:4' => ['restaurant:4', 'kitchen:4']];
        $titleChanges = $this->driveSpaceTitlesServiceWith($driveSpacesService, $driveSpaceAnchorsService)->refreshTitlesOfAnchor('RESTAURANT', 4);
        $this->assertSame([41, 42], $titleChanges->getDriveSpaceIds());
        $this->assertSame([41 => 'Restaurant · Zur Linde (neu)', 42 => 'Küche · Zur Linde (neu)'], $driveSpacesService->writtenTitles);
        $this->assertSame(0, $this->driveSpaceTitlesServiceWith($driveSpacesService, $driveSpaceAnchorsService)->refreshTitlesOfAnchor('RESTAURANT', 77)->count(), 'a record without spaces asks the drive nothing');
    }

    public function testTheRefreshMessageNamesARecordOfAKindTheHostRenames(): void
    {
        $handler = new class extends RefreshDriveSpaceTitlesHandler {
            public function __construct()
            {
            }

            protected function getDriveSpaceAnchorsService(): DriveSpaceAnchorsService
            {
                return new class extends DriveSpaceAnchorsService {
                    public function getRenamableAnchorKinds(): array
                    {
                        return ['RESTAURANT'];
                    }
                };
            }
        };
        foreach ([new RefreshDriveSpaceTitlesMessage('PARTNER', 4), new RefreshDriveSpaceTitlesMessage('RESTAURANT', 0), new RefreshDriveSpaceTitlesMessage('', 4)] as $message) {
            try {
                $handler($message);
                $this->fail('the message must be dropped: ' . $message->anchorKind . ' #' . $message->anchorId);
            } catch (UnrecoverableMessageHandlingException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testOnlyEmptySpacesWithoutRecordAndOldEvalScratchSpacesAreErased(): void
    {
        $driveSpaceAnchorsService = $this->anchorsStandIn();
        $driveSpaceAnchorsService->anchorsBySpaceId = [
            9732 => DriveSpaceAnchor::gone('RESTAURANT', 4, 'RESTAURANT_DELETED'),
            1080 => DriveSpaceAnchor::gone('RESTAURANT', null, 'NO_ANCHOR_KEY'),
            77 => DriveSpaceAnchor::gone(DriveSpaceAnchor::KIND_PERSON, 9, 'AGENT_SPACE_DELETED'),
            5 => DriveSpaceAnchor::unreadable('RESTAURANT', 5),
            6 => DriveSpaceAnchor::gone('RESTAURANT', 6, ''),
        ];
        $driveOrphanSpacesService = new class($driveSpaceAnchorsService) extends DriveOrphanSpacesService {
            /** @var int[] */
            public array $erasedSpaceIds = [];

            public function __construct(protected DriveSpaceAnchorsService $driveSpaceAnchorsServiceStandIn)
            {
            }

            protected function getDriveSpaceAnchorsService(): DriveSpaceAnchorsService
            {
                return $this->driveSpaceAnchorsServiceStandIn;
            }

            protected function eraseSpace(DriveSpace $driveSpace, DriveOrphanSpaceDecision $driveOrphanSpaceDecision): void
            {
                $this->erasedSpaceIds[] = (int)$driveSpace->id;
                $driveOrphanSpaceDecision->action = static::ACTION_ERASED;
            }
        };
        $emptyGoneSpace = $this->space(9732, 'restaurant', 'x', 0, 0);
        $keylessEmptySpace = $this->space(1080, 'restaurant', 'x', 0, 0);
        $goneSpaceWithFiles = $this->space(77, DriveSpace::OWN_DRIVE_SPACE_KIND, 'x', 3, 2048);
        $unreadableSpace = $this->space(5, 'restaurant', 'x', 0, 0);
        $liveSpaceWithoutAnchor = $this->space(4, 'restaurant', 'x', 0, 0);
        $oldScratchSpace = $this->space(939, DriveSpace::EVAL_SCRATCH_SPACE_KIND, 'x', 2, 900, '-3 days');
        $youngScratchSpace = $this->space(9730, DriveSpace::EVAL_SCRATCH_SPACE_KIND, 'x', 0, 0, '-2 hours');
        $scratchSpaceWithoutTimes = $this->space(9731, DriveSpace::EVAL_SCRATCH_SPACE_KIND, 'x', 0, 0);

        $this->assertSame(['WOULD_ERASE', 'RESTAURANT_DELETED'], $this->actionOf($driveOrphanSpacesService->decideAboutSpace($emptyGoneSpace, true)));
        $this->assertSame([], $driveOrphanSpacesService->erasedSpaceIds, 'a dry run erases nothing');

        $this->assertSame(['ERASED', 'RESTAURANT_DELETED'], $this->actionOf($driveOrphanSpacesService->decideAboutSpace($emptyGoneSpace, false)));
        $this->assertSame(['ERASED', 'NO_ANCHOR_KEY'], $this->actionOf($driveOrphanSpacesService->decideAboutSpace($keylessEmptySpace, false)));
        $this->assertSame(['KEEP_HAS_CONTENT', 'AGENT_SPACE_DELETED'], $this->actionOf($driveOrphanSpacesService->decideAboutSpace($goneSpaceWithFiles, false)));
        $this->assertNull($driveOrphanSpacesService->decideAboutSpace($unreadableSpace, false), 'a record that exists is not listed');
        $this->assertNull($driveOrphanSpacesService->decideAboutSpace($liveSpaceWithoutAnchor, false), 'a space without anchor is never erased');
        $this->assertSame(['ERASED', 'EVAL_SCRATCH_OLDER_THAN_24H'], $this->actionOf($driveOrphanSpacesService->decideAboutSpace($oldScratchSpace, false)), 'a throwaway space goes with its seed files');
        $this->assertSame(['KEEP_RECENT', 'EVAL_SCRATCH_YOUNGER_THAN_24H'], $this->actionOf($driveOrphanSpacesService->decideAboutSpace($youngScratchSpace, false)));
        $this->assertSame(['KEEP_RECENT', 'EVAL_SCRATCH_AGE_UNKNOWN'], $this->actionOf($driveOrphanSpacesService->decideAboutSpace($scratchSpaceWithoutTimes, false)));
        $this->assertSame([9732, 1080, 939], $driveOrphanSpacesService->erasedSpaceIds);
    }

    protected function driveSpacesServiceStandIn(): DriveSpacesService
    {
        return new class extends DriveSpacesService {
            /** @var array<int, string|null> */
            public array $storedTitlesBySpaceId = [];

            /** @var array<int, string> */
            public array $writtenTitles = [];

            /** @var array<string, DriveSpace> */
            public array $spacesByKey = [];

            public function __construct()
            {
            }

            public function buildStoredTitleOfSpace(DriveSpace $driveSpace): ?string
            {
                return $this->storedTitlesBySpaceId[(int)$driveSpace->id] ?? null;
            }

            public function updateStoredTitle(DriveSpace $driveSpace, string $title): DriveSpace
            {
                $this->writtenTitles[(int)$driveSpace->id] = $title;
                return $driveSpace;
            }

            public function runAsSystem(string $job, callable $callback, mixed ...$arguments): mixed
            {
                return $callback(...$arguments);
            }

            public function findSpacesByKeys(array $spaceKeys, bool $withUsage = false): DriveSpaces
            {
                $driveSpaces = new DriveSpaces();
                foreach ($spaceKeys as $spaceKey) {
                    if (isset($this->spacesByKey[$spaceKey])) {
                        $driveSpaces->add($this->spacesByKey[$spaceKey]);
                    }
                }
                return $driveSpaces;
            }
        };
    }

    public function testARenameIsDispatchedOnTheDefaultBusOfAContainerWhoseBusInterfaceAliasIsPrivate(): void
    {
        $recordingMessageBus = new class implements MessageBusInterface {
            /** @var Envelope[] */
            public array $envelopes = [];

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                return $this->envelopes[] = new Envelope($message, $stamps);
            }
        };
        $containerBuilder = new ContainerBuilder();
        $containerBuilder->register(DriveSpaceTitlesService::MESSAGE_BUS_SERVICE_ID)->setSynthetic(true)->setPublic(true);
        $containerBuilder->setAlias(MessageBusInterface::class, DriveSpaceTitlesService::MESSAGE_BUS_SERVICE_ID)->setPublic(false);
        $containerBuilder->compile();
        $containerBuilder->set(DriveSpaceTitlesService::MESSAGE_BUS_SERVICE_ID, $recordingMessageBus);
        $this->assertFalse($containerBuilder->has(MessageBusInterface::class), 'precondition: no public interface alias, as in a compiled application');

        $anchorsStandIn = new class extends DriveSpaceAnchorsService {
            public function mayAnchorNameSpaces(string $anchorKind, int $anchorId): bool
            {
                return true;
            }
        };
        $defaultContainerProperty = new ReflectionProperty(\DDD\DDDBundle::class, 'defaultContainer');
        $previousContainer = $defaultContainerProperty->getValue();
        $defaultContainerProperty->setValue(null, $containerBuilder);
        try {
            $this->driveSpaceTitlesServiceWith($this->driveSpacesServiceStandIn(), $anchorsStandIn)->dispatchTitleRefresh('CAMPAIGN', 12);
        } finally {
            $defaultContainerProperty->setValue(null, $previousContainer);
        }
        $this->assertCount(1, $recordingMessageBus->envelopes);
        $this->assertInstanceOf(RefreshDriveSpaceTitlesMessage::class, $recordingMessageBus->envelopes[0]->getMessage());
        $this->assertSame(DriveSpaceTitlesService::REFRESH_DELAY_MILLISECONDS, $recordingMessageBus->envelopes[0]->last(DelayStamp::class)?->getDelay());
    }

    public function testATranslatableNameWrittenBackInAnotherKeyOrderIsNoRename(): void
    {
        $this->assertSame(
            DriveSpaceTitlesService::buildComparableLabelColumns(['{"de::FORMAL": "Sommer", "en::FORMAL": "Summer"}', 4]),
            DriveSpaceTitlesService::buildComparableLabelColumns(['{"en::FORMAL":"Summer","de::FORMAL":"Sommer"}', 4])
        );
        $this->assertNotSame(
            DriveSpaceTitlesService::buildComparableLabelColumns(['{"de::FORMAL": "Sommer"}', 4]),
            DriveSpaceTitlesService::buildComparableLabelColumns(['{"de::FORMAL": "Winter"}', 4])
        );
        $this->assertNotSame(
            DriveSpaceTitlesService::buildComparableLabelColumns(['Zur Linde', 4]),
            DriveSpaceTitlesService::buildComparableLabelColumns(['Zur Linde', 5])
        );
    }

    protected function anchorsStandIn(): DriveSpaceAnchorsService
    {
        return new class extends DriveSpaceAnchorsService {
            /** @var array<string, string[]> */
            public array $spaceKeysByAnchor = [];

            /** @var array<int, DriveSpaceAnchor> */
            public array $anchorsBySpaceId = [];

            public function resolveAnchor(DriveSpace $driveSpace): ?DriveSpaceAnchor
            {
                return $this->anchorsBySpaceId[(int)$driveSpace->id] ?? null;
            }

            public function findSpaceKeysOfAnchor(string $anchorKind, int $anchorId): array
            {
                return $this->spaceKeysByAnchor[$anchorKind . ':' . $anchorId] ?? [];
            }
        };
    }

    protected function driveSpaceTitlesServiceWith(DriveSpacesService $driveSpacesService, DriveSpaceAnchorsService $driveSpaceAnchorsService): DriveSpaceTitlesService
    {
        return new class($driveSpacesService, $driveSpaceAnchorsService) extends DriveSpaceTitlesService {
            public function __construct(protected DriveSpacesService $driveSpacesServiceStandIn, protected DriveSpaceAnchorsService $driveSpaceAnchorsServiceStandIn)
            {
            }

            protected function getDriveSpacesService(): DriveSpacesService
            {
                return $this->driveSpacesServiceStandIn;
            }

            protected function getDriveSpaceAnchorsService(): DriveSpaceAnchorsService
            {
                return $this->driveSpaceAnchorsServiceStandIn;
            }
        };
    }

    /** @return string[] the decision's action and reason */
    protected function actionOf(?DriveOrphanSpaceDecision $driveOrphanSpaceDecision): array
    {
        return [(string)$driveOrphanSpaceDecision?->action, (string)$driveOrphanSpaceDecision?->reason];
    }

    protected function space(int $driveSpaceId, string $spaceKind, string $title, int $fileCount = 0, int $usedBytes = 0, ?string $createdAgo = null): DriveSpace
    {
        $driveSpace = DriveSpace::newInstance();
        $driveSpace->id = $driveSpaceId;
        $driveSpace->spaceKind = $spaceKind;
        $driveSpace->audience = DriveSpace::AUDIENCE_INTERNAL;
        $driveSpace->title = $title;
        $driveSpace->fileCount = $fileCount;
        $driveSpace->usedBytes = $usedBytes;
        if ($createdAgo !== null) {
            $changeHistory = new ChangeHistory();
            $changeHistory->createdTime = new DateTime($createdAgo);
            $changeHistory->modifiedTime = new DateTime($createdAgo);
            $driveSpace->changeHistory = $changeHistory;
        }
        return $driveSpace;
    }
}
