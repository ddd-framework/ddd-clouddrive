<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\External;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAgentStoreService;

/**
 * A bare provider id for the connection tools: the mirror item of each mounted space that knows it, with its reference
 * (`external/<id>`) and connection, so a Sheets or Docs call without `connection` reaches the right drive. An id the
 * mirror does not know yields nothing (the provider is not asked).
 */
class ExternalDriveAgentProviderItemTest extends ExternalDriveAdminTestCase
{
    public function testAKnownProviderIdNamesItsReferenceAndConnection(): void
    {
        $this->listRoot(self::SPACE_REPORTS, self::OWNER_ACCOUNT_ID);
        $notesItem = $this->mirrorItem(self::SPACE_REPORTS, 'file-notes');

        $agentConnectionItemReferences = $this->buildAgentStore()->findConnectionItemsOfProviderItem('file-notes', $this->buildCallProvenance());

        self::assertSame(1, $agentConnectionItemReferences->count());
        $agentConnectionItemReference = $agentConnectionItemReferences->first();
        self::assertSame(ExternalDriveAgentStoreService::SPACE_KEY_PREFIX . $notesItem->id, $agentConnectionItemReference->reference);
        self::assertSame(41, $agentConnectionItemReference->agentConnectionId);
        self::assertSame('file-notes', $agentConnectionItemReference->providerItemId);
    }

    public function testAnIdTheMirrorDoesNotKnowYieldsNothing(): void
    {
        $this->listRoot(self::SPACE_REPORTS, self::OWNER_ACCOUNT_ID);

        self::assertSame(0, $this->buildAgentStore()->findConnectionItemsOfProviderItem('sheet-nobody-knows', $this->buildCallProvenance())->count());
        self::assertSame(0, $this->buildAgentStore()->findConnectionItemsOfProviderItem('  ', $this->buildCallProvenance())->count());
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

    protected function buildCallProvenance(): AgentToolCallProvenance
    {
        $callProvenance = new AgentToolCallProvenance(conversationId: 700, toolName: 'readSheetRange');
        $callProvenance->agentSpaceId = 13;
        return $callProvenance;
    }
}
