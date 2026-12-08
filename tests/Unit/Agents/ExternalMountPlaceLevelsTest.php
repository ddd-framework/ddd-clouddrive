<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents;

use DDD\Domain\AI\Entities\Connections\AgentConnection;
use DDD\Domain\AI\Entities\Connections\AgentConnectionDriveRoot;
use DDD\Domain\AI\Entities\Connections\AgentConnectionDriveRoots;
use DDD\Domain\AI\Entities\Connections\AgentConnectionPermission;
use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Services\Connections\AgentConnectionDriveRootRulesService;
use DDD\Domain\AI\Services\Connections\AgentConnectionReach;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaces;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAgentStoreService;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveSpacesService;
use PHPUnit\Framework\TestCase;

/**
 * A mount of a connected drive follows the FILES level of its place (ddd-agents 0.36.0): READ read-only, write with
 * consent, SEND_BY_RULE read and write; without place levels (an older ddd-agents, the column missing) every such
 * mount stays read-only, as before.
 */
class ExternalMountPlaceLevelsTest extends TestCase
{
    public function testTheModeOfEachLevel(): void
    {
        $this->assertSame(AgentDriveMount::MODE_READ_ONLY, ExternalDriveAgentStoreService::buildMountModeOfFilesLevel(null));
        $this->assertSame(AgentDriveMount::MODE_READ_ONLY, ExternalDriveAgentStoreService::buildMountModeOfFilesLevel(AgentConnectionPermission::LEVEL_OFF));
        $this->assertSame(AgentDriveMount::MODE_READ_ONLY, ExternalDriveAgentStoreService::buildMountModeOfFilesLevel(AgentConnectionPermission::LEVEL_READ));
        $this->assertSame(AgentDriveMount::MODE_READ_ONLY, ExternalDriveAgentStoreService::buildMountModeOfFilesLevel(AgentConnectionPermission::LEVEL_DRAFT));
        $this->assertSame(AgentDriveMount::MODE_WRITE_WITH_CONSENT, ExternalDriveAgentStoreService::buildMountModeOfFilesLevel(AgentConnectionPermission::LEVEL_WRITE_WITH_APPROVAL));
        $this->assertSame(AgentDriveMount::MODE_WRITE_WITH_CONSENT, ExternalDriveAgentStoreService::buildMountModeOfFilesLevel(AgentConnectionPermission::LEVEL_SEND_WITH_APPROVAL));
        $this->assertSame(AgentDriveMount::MODE_READ_WRITE, ExternalDriveAgentStoreService::buildMountModeOfFilesLevel(AgentConnectionPermission::LEVEL_SEND_BY_RULE));
    }

    public function testThePlaceLevelIsTheStrictestOfTheActiveRootsOfTheSpace(): void
    {
        $noRuleItems = static fn (AgentConnectionDriveRoot $agentConnectionDriveRoot): array => [];
        $this->assertNull(
            ExternalDriveAgentStoreService::findStrictestPlaceFilesLevel(static::buildRoots(['root-a' => null, 'root-b' => null]), 'root-a', $noRuleItems),
            'no root carries a level: as the connection'
        );
        $this->assertSame(
            AgentConnectionPermission::LEVEL_READ,
            ExternalDriveAgentStoreService::findStrictestPlaceFilesLevel(static::buildRoots(['root-a' => AgentConnectionPermission::LEVEL_READ, 'root-b' => AgentConnectionPermission::LEVEL_SEND_BY_RULE]), 'root-a', $noRuleItems)
        );
        $this->assertNull(
            ExternalDriveAgentStoreService::findStrictestPlaceFilesLevel(static::buildRoots(['root-a' => null, 'root-b' => AgentConnectionPermission::LEVEL_READ]), 'root-a', $noRuleItems),
            'the level of another place does not reach this one'
        );
        $this->assertSame(
            AgentConnectionPermission::LEVEL_READ,
            ExternalDriveAgentStoreService::findStrictestPlaceFilesLevel(static::buildRoots(['root-a' => 'SOMETHING_ELSE']), 'root-a', $noRuleItems),
            'a stored value no level knows counts as READ'
        );
        $endedRoots = static::buildRoots(['root-a' => AgentConnectionPermission::LEVEL_READ]);
        $endedRoots->first()->status = AgentConnectionDriveRoot::STATUS_REVOKED;
        $this->assertNull(ExternalDriveAgentStoreService::findStrictestPlaceFilesLevel($endedRoots, 'root-a', $noRuleItems), 'an ended root counts no more');
    }

    public function testTheReadOnlyPlacesOfAPersonAreTheActiveRootsSetToReadOrToAnUnknownValue(): void
    {
        $ruleRootsResolved = 0;
        $resolveRuleItems = static function (AgentConnectionDriveRoot $agentConnectionDriveRoot) use (&$ruleRootsResolved): array {
            $ruleRootsResolved++;
            return ['shared-1', 'shared-2'];
        };
        $agentConnectionDriveRoots = static::buildRoots([
            'root-a' => AgentConnectionPermission::LEVEL_READ,
            'root-b' => AgentConnectionPermission::LEVEL_WRITE_WITH_APPROVAL,
            'root-c' => AgentConnectionPermission::LEVEL_SEND_BY_RULE,
            'root-d' => null,
            'root-e' => 'SOMETHING_ELSE',
        ]);
        $this->assertSame(['root-a', 'root-e'], ExternalDriveAgentStoreService::findReadOnlyPlaceItemIds($agentConnectionDriveRoots, $resolveRuleItems));
        $this->assertSame(0, $ruleRootsResolved, 'no rule root, nothing resolved');

        $ruleRoot = AgentConnectionDriveRoot::newInstance();
        $ruleRoot->id = 9;
        $ruleRoot->itemId = null;
        $ruleRoot->rootKind = AgentConnectionDriveRootRulesService::RULES[0];
        $ruleRoot->status = AgentConnectionDriveRoot::STATUS_ACTIVE;
        $ruleRoot->filesLevel = AgentConnectionPermission::LEVEL_READ;
        $agentConnectionDriveRoots->add($ruleRoot);
        $agentConnectionDriveRoots->first()->status = AgentConnectionDriveRoot::STATUS_REVOKED;
        $this->assertSame(['root-e', 'shared-1', 'shared-2'], ExternalDriveAgentStoreService::findReadOnlyPlaceItemIds($agentConnectionDriveRoots, $resolveRuleItems), 'an ended root counts no more; a rule root by what it stands for');
        $this->assertSame(1, $ruleRootsResolved);
    }

    public function testARuleRootReachesTheSharedDrivesItStandsFor(): void
    {
        $agentConnectionDriveRoots = new AgentConnectionDriveRoots();
        $ruleRoot = AgentConnectionDriveRoot::newInstance();
        $ruleRoot->id = 9;
        $ruleRoot->itemId = null;
        $ruleRoot->rootKind = AgentConnectionDriveRootRulesService::RULES[0];
        $ruleRoot->status = AgentConnectionDriveRoot::STATUS_ACTIVE;
        $ruleRoot->filesLevel = AgentConnectionPermission::LEVEL_WRITE_WITH_APPROVAL;
        $agentConnectionDriveRoots->add($ruleRoot);
        $resolvedRules = 0;
        $resolveRuleItems = static function (AgentConnectionDriveRoot $agentConnectionDriveRoot) use (&$resolvedRules): array {
            $resolvedRules++;
            return ['shared-1', 'shared-2'];
        };
        $this->assertSame(AgentConnectionPermission::LEVEL_WRITE_WITH_APPROVAL, ExternalDriveAgentStoreService::findStrictestPlaceFilesLevel($agentConnectionDriveRoots, 'shared-2', $resolveRuleItems));
        $this->assertNull(ExternalDriveAgentStoreService::findStrictestPlaceFilesLevel($agentConnectionDriveRoots, 'shared-9', $resolveRuleItems));
        $this->assertSame(2, $resolvedRules);
    }

    public function testWithoutPlaceLevelsEveryMountStaysReadOnly(): void
    {
        $externalDriveAgentStoreService = static::buildMountingService(false, [701 => AgentConnectionPermission::LEVEL_SEND_BY_RULE], []);
        $agentDriveMount = $externalDriveAgentStoreService->buildMountsOfCall(AgentToolCallProvenance::forEvalHarness(null))->first();
        $this->assertSame(AgentDriveMount::MODE_READ_ONLY, $agentDriveMount->mode);
        $this->assertSame(AgentDriveMount::MODE_READ_ONLY, $agentDriveMount->getEffectiveWriteMode());
        $this->assertStringContainsString('read here; edit native documents', (string)$agentDriveMount->audienceDescription);
    }

    public function testTheMountFollowsTheLowerOfConnectionAndPlace(): void
    {
        $externalDriveAgentStoreService = static::buildMountingService(
            true,
            [
                701 => AgentConnectionPermission::LEVEL_SEND_BY_RULE,
                702 => AgentConnectionPermission::LEVEL_SEND_BY_RULE,
                703 => AgentConnectionPermission::LEVEL_SEND_BY_RULE,
                704 => AgentConnectionPermission::LEVEL_WRITE_WITH_APPROVAL,
            ],
            [
                701 => AgentConnectionPermission::LEVEL_READ,
                702 => AgentConnectionPermission::LEVEL_WRITE_WITH_APPROVAL,
                703 => null,
                704 => AgentConnectionPermission::LEVEL_SEND_BY_RULE,
            ]
        );
        $modesBySpaceKey = [];
        $effectiveModesBySpaceKey = [];
        foreach ($externalDriveAgentStoreService->buildMountsOfCall(AgentToolCallProvenance::forEvalHarness(null))->getElements() as $agentDriveMount) {
            $modesBySpaceKey[$agentDriveMount->spaceKey] = $agentDriveMount->mode;
            $effectiveModesBySpaceKey[$agentDriveMount->spaceKey] = $agentDriveMount->getEffectiveWriteMode();
        }
        $this->assertSame([
            'external/701' => AgentDriveMount::MODE_READ_ONLY,
            'external/702' => AgentDriveMount::MODE_WRITE_WITH_CONSENT,
            'external/703' => AgentDriveMount::MODE_READ_WRITE,
            'external/704' => AgentDriveMount::MODE_WRITE_WITH_CONSENT,
        ], $modesBySpaceKey, 'a place never lifts its connection, it only lowers it');
        $this->assertSame(AgentDriveMount::MODE_READ_WRITE, $effectiveModesBySpaceKey['external/703'], 'the mount asks no consent of its own: the outward step decides');
    }

    /** @param array<string, string|null> $levelsByRootItemId */
    protected static function buildRoots(array $levelsByRootItemId): AgentConnectionDriveRoots
    {
        $agentConnectionDriveRoots = new AgentConnectionDriveRoots();
        $rootId = 1;
        foreach ($levelsByRootItemId as $rootItemId => $filesLevel) {
            $agentConnectionDriveRoot = AgentConnectionDriveRoot::newInstance();
            $agentConnectionDriveRoot->id = $rootId++;
            $agentConnectionDriveRoot->agentConnectionId = 41;
            $agentConnectionDriveRoot->itemId = $rootItemId;
            $agentConnectionDriveRoot->rootKind = AgentConnectionDriveRoot::KIND_FOLDER;
            $agentConnectionDriveRoot->status = AgentConnectionDriveRoot::STATUS_ACTIVE;
            $agentConnectionDriveRoot->filesLevel = $filesLevel;
            $agentConnectionDriveRoots->add($agentConnectionDriveRoot);
        }
        return $agentConnectionDriveRoots;
    }

    /**
     * @param array<int, string> $connectionLevelsBySpaceId
     * @param array<int, string|null> $placeLevelsBySpaceId
     */
    protected static function buildMountingService(bool $arePlaceFilesLevelsAvailable, array $connectionLevelsBySpaceId, array $placeLevelsBySpaceId): ExternalDriveAgentStoreService
    {
        $spacesService = new class ($connectionLevelsBySpaceId) extends ExternalDriveSpacesService {
            /** @param array<int, string> $connectionLevelsBySpaceId */
            public function __construct(protected array $connectionLevelsBySpaceId)
            {
            }

            public function findReachableSpacesOfAccount(int $accountId, ?AgentConnectionReach $agentConnectionReach = null, ?string $onlyProvider = null): DriveSpaces
            {
                $driveSpaces = new DriveSpaces();
                foreach (array_keys($this->connectionLevelsBySpaceId) as $driveSpaceId) {
                    $driveSpace = new DriveSpace();
                    $driveSpace->id = $driveSpaceId;
                    $driveSpace->title = 'Team drive · Place ' . $driveSpaceId;
                    $driveSpaces->add($driveSpace);
                }
                return $driveSpaces;
            }

            public function buildMountName(DriveSpace $driveSpace): string
            {
                return 'place-' . $driveSpace->id;
            }

            public function findFilesLevelOfSpace(int $driveSpaceId, int $accountId, AgentConnectionReach $agentConnectionReach): ?string
            {
                return $this->connectionLevelsBySpaceId[$driveSpaceId] ?? null;
            }
        };
        return new class ($spacesService, $arePlaceFilesLevelsAvailable, $placeLevelsBySpaceId) extends ExternalDriveAgentStoreService {
            /** @param array<int, string|null> $placeLevelsBySpaceId */
            public function __construct(protected ExternalDriveSpacesService $testSpacesService, protected bool $testPlaceLevels, protected array $placeLevelsBySpaceId)
            {
            }

            public function arePlaceFilesLevelsAvailable(): bool
            {
                return $this->testPlaceLevels;
            }

            public function findPlaceFilesLevelOfSpace(int $driveSpaceId): ?string
            {
                return $this->testPlaceLevels ? ($this->placeLevelsBySpaceId[$driveSpaceId] ?? null) : null;
            }

            protected function findActingAccountId(AgentToolCallProvenance $callProvenance): ?int
            {
                return 5;
            }

            protected function getSpacesService(): ExternalDriveSpacesService
            {
                return $this->testSpacesService;
            }
        };
    }
}
