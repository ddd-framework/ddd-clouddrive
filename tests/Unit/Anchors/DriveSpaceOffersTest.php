<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Anchors;

use DDD\Domain\Base\Entities\Translatable\Translatable;
use DDD\Domain\CloudDrive\Entities\Spaces\Anchors\DriveSpaceAnchor;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaceListItem;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaceListItems;
use DDD\Domain\CloudDrive\Entities\Spaces\Offers\DriveSpaceOffer;
use DDD\Domain\CloudDrive\Entities\Spaces\Offers\DriveSpaceOffers;
use DDD\Domain\CloudDrive\Services\Anchors\DriveSpaceAnchorsService;
use DDD\Domain\CloudDrive\Services\DriveSpacesService;
use DDD\Infrastructure\Exceptions\NotFoundException;
use PHPUnit\Framework\TestCase;

/**
 * Spaces offered before they exist (DriveSpaceAnchorsService::findSpaceOffers()): the space list shows an offered space
 * as an entry of its group at its place in the order, names the existing space of an offer by the offer's label (first
 * in its group), never creates a space; opening an offer creates it through the host, once per offer the caller has.
 * A host here: a "restaurant" app whose staff each have an own space. No drive service, no database.
 */
class DriveSpaceOffersTest extends TestCase
{
    protected DriveSpaceAnchorsService $driveSpaceAnchorsService;

    protected DriveSpacesService $driveSpacesService;

    protected function setUp(): void
    {
        $this->driveSpaceAnchorsService = new class extends DriveSpaceAnchorsService {
            /** @var array<string, DriveSpaceOffer[]> the offers by audience */
            public array $offersByAudience = [];

            /** @var array<string, DriveSpace> the spaces created by offer key (a second open finds the first) */
            public array $createdSpacesByOfferKey = [];

            public int $createCalls = 0;

            public int $findOffersCalls = 0;

            /** @var array<string, DriveSpaceOffer> offers the host answers by key only (left out of the list) */
            public array $offersByKey = [];

            public function findSpaceOfferOfKey(string $audience, string $offerKey): ?DriveSpaceOffer
            {
                return $audience === DriveSpace::AUDIENCE_INTERNAL ? ($this->offersByKey[$offerKey] ?? null) : null;
            }

            public function resolveAnchor(DriveSpace $driveSpace): ?DriveSpaceAnchor
            {
                return str_starts_with((string)($driveSpace->spaceKey ?? ''), 'agentSpace:')
                    ? DriveSpaceAnchor::withLabel(DriveSpaceAnchor::KIND_PERSON, (int)$driveSpace->id, 'Personal · %name%', ['name' => 'Staff ' . $driveSpace->id])
                    : null;
            }

            public function findSpaceOffers(string $audience): DriveSpaceOffers
            {
                $this->findOffersCalls++;
                $driveSpaceOffers = new DriveSpaceOffers();
                foreach ($this->offersByAudience[$audience] ?? [] as $driveSpaceOffer) {
                    $driveSpaceOffers->add($driveSpaceOffer);
                }
                return $driveSpaceOffers;
            }

            public function createOfferedSpace(DriveSpaceOffer $driveSpaceOffer): DriveSpace
            {
                $this->createCalls++;
                if (!isset($this->createdSpacesByOfferKey[$driveSpaceOffer->offerKey])) {
                    $driveSpace = DriveSpace::newInstance();
                    $driveSpace->id = 500;
                    $driveSpace->spaceKey = 'agentSpace:12';
                    $driveSpace->spaceKind = DriveSpace::OWN_DRIVE_SPACE_KIND;
                    $this->createdSpacesByOfferKey[$driveSpaceOffer->offerKey] = $driveSpace;
                }
                return $this->createdSpacesByOfferKey[$driveSpaceOffer->offerKey];
            }
        };
        $this->driveSpacesService = new class($this->driveSpaceAnchorsService) extends DriveSpacesService {
            public string $audience = DriveSpace::AUDIENCE_INTERNAL;

            public function __construct(protected DriveSpaceAnchorsService $driveSpaceAnchorsServiceStandIn)
            {
            }

            protected function getDriveSpaceAnchorsService(): DriveSpaceAnchorsService
            {
                return $this->driveSpaceAnchorsServiceStandIn;
            }

            public function getCurrentAudience(): string
            {
                return $this->audience;
            }

            public function getGroupLabels(): array
            {
                return [DriveSpaceAnchor::KIND_PERSON => static::LABEL_GROUP_PERSONAL];
            }

            public function getSpaceDisplayGroupRank(?string $displayGroup): int
            {
                return ['LIBRARY' => 0, DriveSpaceAnchor::KIND_PERSON => 1, 'RESTAURANTS' => 2][$displayGroup ?? ''] ?? 9;
            }

            protected function buildKindGroupLabel(DriveSpace $driveSpace): ?string
            {
                return null;
            }

            protected function translate(string $englishText, array $placeholders = []): string
            {
                return Translatable::replacePlaceholders($englishText === 'My space' ? 'Mein Bereich' : $englishText, $placeholders);
            }
        };
    }

    public function testAnOfferedSpaceIsListedAtItsPlaceAndNothingIsCreated(): void
    {
        $this->offer(DriveSpaceOffer::create('personal', null, 'My space', [], DriveSpaceAnchor::KIND_PERSON));
        // a superadmin's list: the library, two other people's existing spaces, a restaurant
        [$driveSpaces, $driveSpaceListItems] = $this->listOf([
            $this->space(1, 'library', null),
            $this->space(31, DriveSpace::OWN_DRIVE_SPACE_KIND, 'agentSpace:31'),
            $this->space(32, DriveSpace::OWN_DRIVE_SPACE_KIND, 'agentSpace:32'),
            $this->space(40, 'restaurant', 'restaurant:4', 'RESTAURANTS'),
        ]);

        $offeredSpaces = $this->driveSpacesService->buildOfferedSpaceListItems($driveSpaceListItems, $driveSpaces);

        $this->assertCount(1, $offeredSpaces->getElements());
        $offeredSpace = $offeredSpaces->getElements()[0];
        $this->assertSame(['personal', 'Mein Bereich', DriveSpaceAnchor::KIND_PERSON, 'Personal spaces', 1], [
            $offeredSpace->offerKey, $offeredSpace->displayName, $offeredSpace->displayGroup, $offeredSpace->groupLabel, $offeredSpace->listPosition,
        ], 'first of the personal spaces: after the library, before the other people\'s spaces');
        $this->assertSame(0, $this->driveSpaceAnchorsService->createCalls, 'listing never creates a space');
        foreach ($driveSpaceListItems->getElements() as $driveSpaceListItem) {
            $this->assertNull($driveSpaceListItem->offerKey, 'the other people\'s spaces are no offer of the caller');
        }
        $this->assertSame(['Personal · Staff 31', 'Personal · Staff 32'], [$driveSpaceListItems->getElements()[1]->displayName, $driveSpaceListItems->getElements()[2]->displayName]);
    }

    public function testTheExistingSpaceOfAnOfferIsNamedByItAndStandsFirstInItsGroup(): void
    {
        $this->offer(DriveSpaceOffer::create('personal', 'agentSpace:33', 'My space', [], DriveSpaceAnchor::KIND_PERSON));
        [$driveSpaces, $driveSpaceListItems] = $this->listOf([
            $this->space(1, 'library', null),
            $this->space(31, DriveSpace::OWN_DRIVE_SPACE_KIND, 'agentSpace:31'),
            $this->space(33, DriveSpace::OWN_DRIVE_SPACE_KIND, 'agentSpace:33'),
        ]);

        $this->assertSame([1, 33, 31], array_map(static fn(DriveSpaceListItem $item): int => $item->id, $driveSpaceListItems->getElements()));
        $ownItem = $driveSpaceListItems->getElements()[1];
        $this->assertSame(['personal', 'Mein Bereich', DriveSpaceAnchor::KIND_PERSON], [$ownItem->offerKey, $ownItem->displayName, $ownItem->displayGroup]);
        $this->assertCount(0, $this->driveSpacesService->buildOfferedSpaceListItems($driveSpaceListItems, $driveSpaces)->getElements(), 'an existing space is not offered again');
    }

    public function testOpeningAnOfferCreatesItThroughTheHostAndOnlyForTheCallersOffers(): void
    {
        $this->offer(DriveSpaceOffer::create('personal', null, 'My space', [], DriveSpaceAnchor::KIND_PERSON));

        $firstSpace = $this->driveSpacesService->openOfferedSpace('personal');
        $secondSpace = $this->driveSpacesService->openOfferedSpace('personal');
        $this->assertSame(500, (int)$firstSpace->id);
        $this->assertSame($firstSpace, $secondSpace, 'the host answers the same space on a second open');

        $this->expectException(NotFoundException::class);
        $this->driveSpacesService->openOfferedSpace('someoneElse');
    }

    public function testThePartnerAudienceGetsOnlyItsOwnOffersAndInvalidKeysAreDropped(): void
    {
        $this->offer(DriveSpaceOffer::create('personal', null, 'My space', [], DriveSpaceAnchor::KIND_PERSON));
        $this->driveSpaceAnchorsService->offersByAudience[DriveSpace::AUDIENCE_SHARED] = [DriveSpaceOffer::create('a/b', null, 'Broken'), DriveSpaceOffer::create('nolabel', null, ' ')];
        $this->driveSpacesService->audience = DriveSpace::AUDIENCE_SHARED;

        $this->assertCount(0, $this->driveSpacesService->findSpaceOffers()->getElements());
        try {
            $this->driveSpacesService->openOfferedSpace('personal');
            $this->fail('a staff offer opens for the partner audience');
        } catch (NotFoundException) {
            $this->assertSame(0, $this->driveSpaceAnchorsService->createCalls);
        }
    }

    public function testTheOffersAreAskedOncePerRequestAndForgottenOnReset(): void
    {
        $this->offer(DriveSpaceOffer::create('personal', null, 'My space', [], DriveSpaceAnchor::KIND_PERSON));
        $this->driveSpacesService->findSpaceOffers();
        $this->driveSpacesService->findSpaceOffers();
        $this->assertSame(1, $this->driveSpaceAnchorsService->findOffersCalls);
        $this->driveSpacesService->resetWorkerStateForNewJob();
        $this->driveSpacesService->findSpaceOffers();
        $this->assertSame(2, $this->driveSpaceAnchorsService->findOffersCalls);
    }

    public function testANestedOfferCarriesItsEntryRoleAndRankOfferedAndOnceItExists(): void
    {
        $sharedOffer = DriveSpaceOffer::create('shop-4', 'restaurant:4', 'Shop files · %name%', ['name' => 'Nord'], 'RESTAURANTS')
            ->nestUnder('shop:4', 'Nord', 'SHARED', 'Shared', [], 0);
        $eventOffer = DriveSpaceOffer::create('event-9', 'event:9', 'Event · %name%', ['name' => 'Fest'], 'RESTAURANTS')
            ->nestUnder('shop:4', 'Nord', 'EVENT', '%name%', ['name' => 'Fest'], 2);
        $this->offer($sharedOffer);
        $this->offer($eventOffer);
        [$driveSpaces, $driveSpaceListItems] = $this->listOf([
            $this->space(1, 'library', null),
            $this->space(40, 'restaurant', 'restaurant:4', 'RESTAURANTS'),
        ]);

        $existingItem = $driveSpaceListItems->getElements()[1];
        $this->assertSame(['shop-4', 'shop:4', 'Nord', 'SHARED', 'Shared', 0], [
            $existingItem->offerKey, $existingItem->parentGroupKey, $existingItem->parentLabel, $existingItem->roleKey, $existingItem->roleLabel, $existingItem->sortRank,
        ], 'the existing space is nested by its offer');
        $offeredSpaces = $this->driveSpacesService->buildOfferedSpaceListItems($driveSpaceListItems, $driveSpaces)->getElements();
        $this->assertCount(1, $offeredSpaces, 'only the event is not there yet');
        $this->assertSame(['event-9', 'shop:4', 'Nord', 'EVENT', 'Fest', 2], [
            $offeredSpaces[0]->offerKey, $offeredSpaces[0]->parentGroupKey, $offeredSpaces[0]->parentLabel, $offeredSpaces[0]->roleKey, $offeredSpaces[0]->roleLabel, $offeredSpaces[0]->sortRank,
        ]);
        $this->assertSame(0, $this->driveSpaceAnchorsService->createCalls);
    }

    public function testAnOfferLeftOutOfTheListOpensByItsKeyOnly(): void
    {
        $this->driveSpaceAnchorsService->offersByKey['archived-7'] = DriveSpaceOffer::create('archived-7', 'agentSpace:12', 'Archived');
        $this->driveSpaceAnchorsService->offersByKey['renamed'] = DriveSpaceOffer::create('other', null, 'Mismatch');

        $this->assertSame(500, (int)$this->driveSpacesService->openOfferedSpace('archived-7')->id);
        $this->assertCount(0, $this->driveSpacesService->findSpaceOffers()->getElements(), 'the list still leaves it out');
        try {
            $this->driveSpacesService->openOfferedSpace('renamed');
            $this->fail('an answer under another key opens');
        } catch (NotFoundException) {
        }
        $this->driveSpacesService->audience = DriveSpace::AUDIENCE_SHARED;
        $this->expectException(NotFoundException::class);
        $this->driveSpacesService->openOfferedSpace('archived-7');
    }

    protected function offer(DriveSpaceOffer $driveSpaceOffer): void
    {
        $this->driveSpaceAnchorsService->offersByAudience[DriveSpace::AUDIENCE_INTERNAL][] = $driveSpaceOffer;
    }

    /**
     * The list items of the spaces as the list route builds them: labels, the offers' names, the order
     *
     * @param DriveSpace[] $driveSpaces
     * @return array{0: DriveSpace[], 1: DriveSpaceListItems}
     */
    protected function listOf(array $driveSpaces): array
    {
        $driveSpaceListItems = new DriveSpaceListItems();
        foreach ($driveSpaces as $driveSpace) {
            $driveSpaceListItem = new DriveSpaceListItem();
            $driveSpaceListItem->id = (int)$driveSpace->id;
            $driveSpaceListItem->displayName = $this->driveSpacesService->buildSpaceDisplayName($driveSpace);
            $driveSpaceListItem->displayGroup = $driveSpace->spaceKind === 'library' ? 'LIBRARY' : $this->driveSpacesService->buildSpaceDisplayGroup($driveSpace);
            $this->driveSpacesService->applySpaceOfferToItem($driveSpace, $driveSpaceListItem);
            $driveSpaceListItems->add($driveSpaceListItem);
        }
        $driveSpaceListItems->sort($this->driveSpacesService->compareSpaceListItems(...));
        return [$driveSpaces, $driveSpaceListItems];
    }

    protected function space(int $driveSpaceId, string $spaceKind, ?string $spaceKey, ?string $displayGroup = null): DriveSpace
    {
        $driveSpace = DriveSpace::newInstance();
        $driveSpace->id = $driveSpaceId;
        $driveSpace->spaceKind = $spaceKind;
        $driveSpace->spaceKey = $spaceKey;
        $driveSpace->audience = DriveSpace::AUDIENCE_INTERNAL;
        $driveSpace->title = $displayGroup ?? 'Space ' . $driveSpaceId;
        return $driveSpace;
    }
}
