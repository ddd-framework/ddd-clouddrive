<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Anchors;

use DDD\Domain\CloudDrive\Entities\Contexts\DriveScopeGrant;
use DDD\Domain\CloudDrive\Entities\Spaces\Anchors\DriveSpaceAnchor;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaceListItem;
use DDD\Domain\CloudDrive\Services\Anchors\DriveSpaceAnchorsService;
use DDD\Domain\CloudDrive\Services\DriveSpacesService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use PHPUnit\Framework\TestCase;

/**
 * The label pipeline of a space from the host's anchors (DriveSpaceAnchorsService): group, name and nesting of a list
 * item, "Deleted <kind> · <title>" for a gone record, the stored title of an unreadable one, the stored title in the
 * host's language, the rename rule and the hidden eval scratch spaces. A host here: a "restaurant" with a person's
 * space, no application knowledge. No drive service, no database.
 */
class DriveSpaceAnchorLabelsTest extends TestCase
{
    protected DriveSpaceAnchorsService $driveSpaceAnchorsService;

    protected DriveSpacesService $driveSpacesService;

    protected function setUp(): void
    {
        $this->driveSpaceAnchorsService = new class extends DriveSpaceAnchorsService {
            /** @var array<string, DriveSpaceAnchor|null> */
            public array $anchorsBySpaceKey = [];

            public function resolveAnchor(DriveSpace $driveSpace): ?DriveSpaceAnchor
            {
                return $this->anchorsBySpaceKey[(string)($driveSpace->spaceKey ?? '')] ?? null;
            }

            public function getAnchoredSpaceKinds(): array
            {
                return [DriveSpace::OWN_DRIVE_SPACE_KIND, 'restaurant'];
            }

            public function getSpaceKindsWithSystemTitle(): array
            {
                return [...parent::getSpaceKindsWithSystemTitle(), 'restaurant'];
            }

            public function getStoredTitleLanguageCode(): ?string
            {
                return 'de';
            }
        };
        $this->driveSpacesService = new class($this->driveSpaceAnchorsService) extends DriveSpacesService {
            /** @var array<int, string> */
            public array $writtenTitles = [];

            /** @var array<int, DriveSpace> */
            public array $spacesById = [];

            /** @var array<int, string|null> */
            public array $languagesSeen = [];

            public function __construct(protected DriveSpaceAnchorsService $driveSpaceAnchorsServiceStandIn)
            {
            }

            protected function getDriveSpaceAnchorsService(): DriveSpaceAnchorsService
            {
                return $this->driveSpaceAnchorsServiceStandIn;
            }

            protected function buildKindGroupLabel(DriveSpace $driveSpace): ?string
            {
                // the kind labels of the drive service (L2) are not asked here
                return null;
            }

            protected function translate(string $englishText, array $placeholders = []): string
            {
                $this->languagesSeen[] = $this->labelLanguageCode;
                // a host's translation: German texts in German, else the English text
                $germanTexts = ['Restaurant · %name%' => 'Restaurant · %name%', 'Personal · %name%' => 'Persönlich · %name%', 'Kitchen' => 'Küche'];
                $text = $this->labelLanguageCode === 'de' ? ($germanTexts[$englishText] ?? $englishText) : $englishText;
                return parent::translate($text, $placeholders);
            }

            public function requireSpaceWithRight(int $driveSpaceId, string $right = DriveScopeGrant::RIGHT_READ): DriveSpace
            {
                return $this->spacesById[$driveSpaceId];
            }

            public function updateStoredTitle(DriveSpace $driveSpace, string $title): DriveSpace
            {
                $this->writtenTitles[(int)$driveSpace->id] = $title;
                $driveSpace->title = $title;
                return $driveSpace;
            }
        };
    }

    public function testAnAnchorNamesGroupLabelAndNesting(): void
    {
        $this->driveSpaceAnchorsService->anchorsBySpaceKey['restaurant:4'] = DriveSpaceAnchor::withLabel('RESTAURANT', 4, 'Restaurant · %name%', ['name' => 'Zur Linde'], 'RESTAURANTS')
            ->nestUnder('restaurant:4', 'Zur Linde', 'KITCHEN', 'Kitchen', [], 1);
        $this->driveSpaceAnchorsService->anchorsBySpaceKey['agentSpace:6'] = DriveSpaceAnchor::withLabel(DriveSpaceAnchor::KIND_PERSON, 7, 'Personal · %name%', ['name' => 'Mia Muster']);
        $this->driveSpaceAnchorsService->anchorsBySpaceKey['agentSpace:8'] = DriveSpaceAnchor::withLabel('MENU', 30, 'Menu · %name%', ['name' => 'Sommerkarte'], 'RESTAURANTS')
            ->nestUnder('restaurant:4', 'Zur Linde', 'MENU', '%name%', ['name' => 'Sommerkarte'], 2);

        $restaurantSpace = $this->space(40, 'restaurant', 'restaurant:4', 'Alt');
        $this->assertSame('Restaurant · Zur Linde', $this->driveSpacesService->buildSpaceDisplayName($restaurantSpace));
        $this->assertSame('RESTAURANTS', $this->driveSpacesService->buildSpaceDisplayGroup($restaurantSpace));
        $driveSpaceListItem = new DriveSpaceListItem();
        $this->driveSpacesService->applySpaceNestingToItem($restaurantSpace, $driveSpaceListItem);
        $this->assertSame(['restaurant:4', 'Zur Linde', 'KITCHEN', 'Kitchen', 1], [$driveSpaceListItem->parentGroupKey, $driveSpaceListItem->parentLabel, $driveSpaceListItem->roleKey, $driveSpaceListItem->roleLabel, $driveSpaceListItem->sortRank]);

        $personalSpace = $this->space(41, DriveSpace::OWN_DRIVE_SPACE_KIND, 'agentSpace:6', 'Agent space 6');
        $this->assertSame('Personal · Mia Muster', $this->driveSpacesService->buildSpaceDisplayName($personalSpace));
        $this->assertSame(DriveSpaceAnchor::KIND_PERSON, $this->driveSpacesService->buildSpaceDisplayGroup($personalSpace), 'the anchor kind is the group by default');
        $this->assertSame('Personal spaces', $this->driveSpacesService->buildSpaceGroupLabel($personalSpace));

        $menuSpace = $this->space(42, DriveSpace::OWN_DRIVE_SPACE_KIND, 'agentSpace:8', null);
        $menuListItem = new DriveSpaceListItem();
        $this->driveSpacesService->applySpaceNestingToItem($menuSpace, $menuListItem);
        $this->assertSame('Sommerkarte', $menuListItem->roleLabel, 'a bare placeholder is the record\'s name');
    }

    public function testAGoneRecordSaysSoBeforeTheStoredTitleAndAnUnreadableOneShowsIt(): void
    {
        $this->driveSpaceAnchorsService->anchorsBySpaceKey['restaurant:5'] = DriveSpaceAnchor::gone('RESTAURANT', 5, 'RESTAURANT_DELETED');
        $this->driveSpaceAnchorsService->anchorsBySpaceKey['restaurant:6'] = DriveSpaceAnchor::unreadable('RESTAURANT', 6);
        $this->driveSpaceAnchorsService->anchorsBySpaceKey['restaurant:9'] = DriveSpaceAnchor::gone('RESTAURANT', 9, 'RESTAURANT_DELETED');

        $goneSpace = $this->space(50, 'restaurant', 'restaurant:5', 'Restaurant · Zur Post');
        $this->assertSame('Deleted restaurant · Restaurant · Zur Post', $this->driveSpacesService->buildSpaceDisplayName($goneSpace));
        $this->assertSame(DriveSpacesService::GROUP_UNASSIGNED, $this->driveSpacesService->buildSpaceDisplayGroup($goneSpace));
        $this->assertSame('Unassigned', $this->driveSpacesService->buildSpaceGroupLabel($goneSpace));

        $this->assertSame('Restaurant · Zum Hirsch', $this->driveSpacesService->buildSpaceDisplayName($this->space(51, 'restaurant', 'restaurant:6', 'Restaurant · Zum Hirsch')));
        $this->assertSame('Drive space 52', $this->driveSpacesService->buildSpaceDisplayName($this->space(52, 'restaurant', 'restaurant:9', '  ')), 'only a space without title falls back to its number');
    }

    public function testASpaceWithoutAnchorKeepsThePackageLabels(): void
    {
        $freeSpace = $this->space(60, 'default', null, 'Pressefotos');
        $this->assertSame('Pressefotos', $this->driveSpacesService->buildSpaceDisplayName($freeSpace));
        $this->assertSame('DEFAULT', $this->driveSpacesService->buildSpaceDisplayGroup($freeSpace));
        $this->assertSame('Library', $this->driveSpacesService->buildSpaceDisplayName($this->space(1, DriveSpace::LIBRARY_SPACE_KIND, null, 'Library')));
        $this->assertSame('Press kit', $this->driveSpacesService->buildSpaceDisplayName($this->space(2, DriveSpace::LIBRARY_SPACE_KIND, null, 'Press kit')));
        $this->assertSame(DriveSpacesService::GROUP_LIBRARY, $this->driveSpacesService->buildSpaceDisplayGroup($this->space(1, DriveSpace::LIBRARY_SPACE_KIND, null, 'Library')));
    }

    public function testAnEvalScratchSpaceNamesItsCaseAndRunAndIsHidden(): void
    {
        $scratchSpace = $this->space(945, DriveSpace::EVAL_SCRATCH_SPACE_KIND, 'evalScratch:eval-docs-chart-monthly-de-5f72dd6e', 'eval eval-docs-chart-monthly-de-5f72dd6e');
        $this->assertSame('Eval · docs-chart-monthly-de (5f72dd6e)', $this->driveSpacesService->buildSpaceDisplayName($scratchSpace));
        $this->assertSame(DriveSpacesService::GROUP_TESTS, $this->driveSpacesService->buildSpaceDisplayGroup($scratchSpace));
        $this->assertTrue($this->driveSpacesService->isSpaceHiddenInList($scratchSpace));
        $this->assertFalse($this->driveSpacesService->isSpaceHiddenInList($this->space(1, DriveSpace::LIBRARY_SPACE_KIND, null, 'Library')));
        $this->assertFalse($this->driveSpacesService->mayListHiddenSpaces(), 'nobody by default');

        $scratchSpace->spaceKey = 'evalScratch:eval-drive-concurrent-conflict-de-r2-bd55b662';
        $this->assertSame('drive-concurrent-conflict-de #2 (bd55b662)', DriveSpacesService::buildEvalScratchName($scratchSpace));
        $scratchSpace->spaceKey = null;
        $scratchSpace->title = 'eval eval-docs-xlsx-weekly-de-d154dee0';
        $this->assertSame('docs-xlsx-weekly-de (d154dee0)', DriveSpacesService::buildEvalScratchName($scratchSpace), 'without a space key the title names the run');
        $scratchSpace->title = '';
        $this->assertSame('#945', DriveSpacesService::buildEvalScratchName($scratchSpace));
    }

    public function testTheStoredTitleIsTheLabelInTheHostsLanguageOnlyWhileTheRecordExists(): void
    {
        $this->driveSpaceAnchorsService->anchorsBySpaceKey['agentSpace:6'] = DriveSpaceAnchor::withLabel(DriveSpaceAnchor::KIND_PERSON, 7, 'Personal · %name%', ['name' => 'Mia Muster']);
        $this->driveSpaceAnchorsService->anchorsBySpaceKey['agentSpace:9'] = DriveSpaceAnchor::gone(DriveSpaceAnchor::KIND_PERSON, null, 'AGENT_SPACE_DELETED');

        $this->assertSame('Persönlich · Mia Muster', $this->driveSpacesService->buildStoredTitleOfSpaceKey(DriveSpace::OWN_DRIVE_SPACE_KIND, 'agentSpace:6'));
        $this->assertContains('de', $this->driveSpacesService->languagesSeen);
        $this->assertSame('Personal · Mia Muster', $this->driveSpacesService->buildSpaceDisplayName($this->space(70, DriveSpace::OWN_DRIVE_SPACE_KIND, 'agentSpace:6', null)), 'the list label stays in the caller\'s language');
        $this->assertNull($this->driveSpacesService->buildStoredTitleOfSpaceKey(DriveSpace::OWN_DRIVE_SPACE_KIND, 'agentSpace:9'), 'a gone record keeps the title');
        $this->assertNull($this->driveSpacesService->buildStoredTitleOfSpace($this->space(1, DriveSpace::LIBRARY_SPACE_KIND, null, 'Library')), 'no anchor, no stored title');
    }

    public function testOnlyASpaceWhoseNameNoRecordSetsIsRenamed(): void
    {
        $this->assertTrue($this->driveSpacesService->isSpaceTitleEditable($this->space(1, DriveSpace::LIBRARY_SPACE_KIND, null, 'Library')));
        $this->assertTrue($this->driveSpacesService->isSpaceTitleEditable($this->space(2, 'default', null, 'Pressefotos')));
        foreach ([DriveSpace::OWN_DRIVE_SPACE_KIND, 'restaurant', DriveSpace::EVAL_SCRATCH_SPACE_KIND, DriveSpace::EXTERNAL_SPACE_KIND] as $spaceKind) {
            $this->assertFalse($this->driveSpacesService->isSpaceTitleEditable($this->space(3, $spaceKind, null, 'x')), $spaceKind);
        }

        $librarySpace = $this->space(1, DriveSpace::LIBRARY_SPACE_KIND, null, 'Library');
        $restaurantSpace = $this->space(40, 'restaurant', 'restaurant:4', 'Restaurant · Zur Linde');
        $this->driveSpacesService->spacesById = [1 => $librarySpace, 40 => $restaurantSpace];
        $this->driveSpacesService->renameSpace(1, "  Bibliothek   Zur Linde ");
        $this->assertSame([1 => 'Bibliothek Zur Linde'], $this->driveSpacesService->writtenTitles);
        foreach ([[40, 'Neuer Name'], [1, '   '], [1, str_repeat('a', DriveSpacesService::MAX_TITLE_LENGTH + 1)]] as [$driveSpaceId, $title]) {
            try {
                $this->driveSpacesService->renameSpace($driveSpaceId, $title);
                $this->fail("rename of $driveSpaceId to '$title' must be refused");
            } catch (BadRequestException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame([1 => 'Bibliothek Zur Linde'], $this->driveSpacesService->writtenTitles, 'a refused rename writes nothing');
    }

    public function testUnassignedAndTestsComeAfterTheKindsAndNoGroupLast(): void
    {
        $unassignedRank = $this->driveSpacesService->getSpaceDisplayGroupRank(DriveSpacesService::GROUP_UNASSIGNED);
        $testsRank = $this->driveSpacesService->getSpaceDisplayGroupRank(DriveSpacesService::GROUP_TESTS);
        $this->assertLessThan($testsRank, $unassignedRank);
        $this->assertLessThan($this->driveSpacesService->getSpaceDisplayGroupRank(null), $testsRank);
    }

    protected function space(int $driveSpaceId, string $spaceKind, ?string $spaceKey, ?string $title): DriveSpace
    {
        $driveSpace = DriveSpace::newInstance();
        $driveSpace->id = $driveSpaceId;
        $driveSpace->spaceKind = $spaceKind;
        $driveSpace->spaceKey = $spaceKey;
        $driveSpace->audience = DriveSpace::AUDIENCE_INTERNAL;
        $driveSpace->title = $title;
        return $driveSpace;
    }
}
