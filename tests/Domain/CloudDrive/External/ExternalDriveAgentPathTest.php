<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\External;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Services\Drives\AgentDriveStoresService;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalItem;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAgentStoreService;

/**
 * The path the agent reads a file of an external place under (`agentPath` of the list items and of the details,
 * `agentMountName` of the facts): it resolves through the agent's own mounts and path rule
 * ({@see AgentDriveStoresService::resolveDrivePath()}) to the same mirror item, a native document under its view
 * name, and it is built from the mirror's own path without a query per item.
 */
class ExternalDriveAgentPathTest extends ExternalDriveAdminTestCase
{
    public function testTheAgentPathOfAListedFileResolvesToTheSameItem(): void
    {
        $rootItems = $this->listRoot(self::SPACE_REPORTS, self::OWNER_ACCOUNT_ID);
        $mountName = $this->externalDriveAdminService->requireSpaceListItem(self::SPACE_REPORTS, self::OWNER_ACCOUNT_ID)->external->agentMountName;

        self::assertNotSame('', $mountName);
        $notes = $this->findListItem($rootItems, 'Notes.txt');
        self::assertSame('drivespaces/' . $mountName . '/Notes.txt', $notes->agentPath);
        self::assertSame('drivespaces/' . $mountName . '/Strategy.gdoc.md', $this->findListItem($rootItems, 'Strategy')->agentPath, 'a native document under the name of its view');
        self::assertSame((int)$this->mirrorItem(self::SPACE_REPORTS, 'file-notes')->id, (int)$this->resolveThroughTheAgentsMounts($notes->agentPath)->id);
    }

    public function testTheDetailsOfAFileInASubfolderCarryItsAgentPath(): void
    {
        $this->listRoot(self::SPACE_REPORTS, self::OWNER_ACCOUNT_ID);
        $this->externalDriveAdminService->listChildren($this->space(self::SPACE_REPORTS), self::OWNER_ACCOUNT_ID, (int)$this->mirrorItem(self::SPACE_REPORTS, 'sub-a')->id);
        $planItem = $this->mirrorItem(self::SPACE_REPORTS, 'file-plan');

        $driveExternalItemDetails = $this->externalDriveAdminService->getItemDetails((int)$planItem->id, self::OWNER_ACCOUNT_ID);

        self::assertStringEndsWith('/2026/Plan.txt', (string)$driveExternalItemDetails->agentPath);
        self::assertSame($driveExternalItemDetails->agentPath, $driveExternalItemDetails->item->agentPath);
        self::assertStringEndsWith('/2026', (string)$driveExternalItemDetails->ancestors->getElements()[array_key_last($driveExternalItemDetails->ancestors->getElements())]->agentPath, 'every folder above it has its path too');
        self::assertSame((int)$planItem->id, (int)$this->resolveThroughTheAgentsMounts((string)$driveExternalItemDetails->agentPath)->id);
    }

    public function testTheMountNamesFollowTheAgentsNamingOfEveryPlace(): void
    {
        $mountNamesBySpaceId = [];
        foreach ($this->externalDriveAdminService->findSpaceListItemsOfAccount(self::OWNER_ACCOUNT_ID)->getElements() as $spaceListItem) {
            $mountNamesBySpaceId[$spaceListItem->id] = $spaceListItem->external->agentMountName;
        }
        $agentMountNamesBySpaceId = [];
        foreach ($this->buildAgentStore()->buildMountsOfCall($this->buildCallProvenance())->getElements() as $agentDriveMount) {
            $agentMountNamesBySpaceId[(int)substr($agentDriveMount->spaceKey, strlen(ExternalDriveAgentStoreService::SPACE_KEY_PREFIX))] = $agentDriveMount->mountName;
        }
        ksort($mountNamesBySpaceId);
        ksort($agentMountNamesBySpaceId);

        self::assertSame($agentMountNamesBySpaceId, $mountNamesBySpaceId);
    }

    /** The mirror item the agent's mounts and path rule resolve a path to */
    protected function resolveThroughTheAgentsMounts(string $agentPath): DriveExternalItem
    {
        $agentDriveMounts = $this->buildAgentStore()->buildMountsOfCall($this->buildCallProvenance());
        $agentDrivePath = (new AgentDriveStoresService())->resolveDrivePath($agentDriveMounts, $agentPath);
        self::assertInstanceOf(AgentDriveMount::class, $agentDrivePath->agentDriveMount);
        $driveSpace = $this->space((int)substr($agentDrivePath->agentDriveMount->spaceKey, strlen(ExternalDriveAgentStoreService::SPACE_KEY_PREFIX)));
        $driveReach = $this->externalDriveSpacesService->requireReachOfSpaceForPerson($driveSpace, self::OWNER_ACCOUNT_ID);
        return $this->externalDriveContentService->requireItemByPath($driveSpace, $driveReach, $agentDrivePath->pathInMount, self::OWNER_ACCOUNT_ID);
    }

    protected function buildAgentStore(): ExternalDriveAgentStoreService
    {
        return new class (self::OWNER_ACCOUNT_ID) extends ExternalDriveAgentStoreService {
            public function __construct(protected int $actingAccountId)
            {
            }

            protected function findActingAccountId(AgentToolCallProvenance $callProvenance): ?int
            {
                return $this->actingAccountId;
            }
        };
    }

    /** A conversation of the owner nobody else reads: the owner's own reach of every root */
    protected function buildCallProvenance(): AgentToolCallProvenance
    {
        $callProvenance = new AgentToolCallProvenance(conversationId: 700, toolName: 'readFile');
        $callProvenance->agentSpaceId = 13;
        return $callProvenance;
    }
}
