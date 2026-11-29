<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\External;

use DDD\Domain\AI\Entities\Connections\AgentConnection;
use DDD\Domain\AI\Entities\Connections\AgentConnectionPermission;
use DDD\Domain\AI\Services\Connections\AgentConnectionAdaptersService;
use DDD\Domain\AI\Services\Connections\AgentConnectionsService;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalConnectionListItem;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalConnectionListItems;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Tests\CloudDrive\Domain\CloudDrive\Fakes\CountingFakeAgentConnectionAdapter;

/**
 * The connections of the file manager's overview ({@see \DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAdminService::findConnectionListItemsOfAccount()}):
 * every drive connection the account reaches, also with no released root and when it is expired, with its number of
 * places; another account's private connection never, not for an admin of every space and not for a manager of the
 * system connections; a release makes a connection visible to the members of its space. No provider call.
 *
 * Beside the world of {@see ExternalDriveAdminTestCase}: connection 43 "Empty drive" of the owner (no space), the
 * system connection 44 "Team mailbox drive" released to space 13, and account 9 that is a member of spaces 13 and 14
 * and manages the system connections (a superadmin).
 */
class ExternalDriveConnectionsListTest extends ExternalDriveAdminTestCase
{
    public const int SUPERADMIN_ACCOUNT_ID = 9;

    protected function setUp(): void
    {
        parent::setUp();
        CountingFakeAgentConnectionAdapter::resetCounting();
        /** @var AgentConnectionAdaptersService $agentConnectionAdaptersService */
        $agentConnectionAdaptersService = \DDD\Infrastructure\Services\DDDService::instance()->getService(AgentConnectionAdaptersService::class);
        $agentConnectionAdaptersService->registerAdapter(AgentConnection::PROVIDER_FAKE, new CountingFakeAgentConnectionAdapter());
        $this->addConnection(43, 'Empty drive', self::OWNER_ACCOUNT_ID, 'anna@example.com');
        $systemConnection = $this->addConnection(44, 'Team mailbox drive', self::OWNER_ACCOUNT_ID, 'team@example.com');
        $systemConnection->ownership = AgentConnection::OWNERSHIP_AGENT_OWNED;
        $systemConnection->accountId = null;
        $this->addRelease($systemConnection, 13, AgentConnectionPermission::LEVEL_READ);
        $this->agentConnectionsService->memberAgentSpaceIdsByAccountId[self::SUPERADMIN_ACCOUNT_ID] = [13, 14];
    }

    protected function tearDown(): void
    {
        CountingFakeAgentConnectionAdapter::resetCounting();
        parent::tearDown();
    }

    public function testTheOwnerSeesEveryOwnConnectionAlsoOneWithoutAPlace(): void
    {
        $connections = $this->externalDriveAdminService->findConnectionListItemsOfAccount(self::OWNER_ACCOUNT_ID);

        self::assertSame(['Empty drive', 'Team drive'], $this->namesOfConnections($connections), 'the private connection of account 2 is not among them');
        $emptyDrive = $this->connection($connections, 43);
        self::assertSame(0, $emptyDrive->placeCount, 'a connection with no released root is listed with zero places');
        self::assertTrue($emptyDrive->isOwn);
        self::assertTrue($emptyDrive->canReconnect);
        self::assertTrue($emptyDrive->canManage);
        self::assertSame(AgentConnectionsService::VISIBILITY_OWNER_ONLY, $emptyDrive->visibility);
        $teamDrive = $this->connection($connections, 41);
        self::assertSame(3, $teamDrive->placeCount, 'its three roots are three places');
        self::assertSame(AgentConnectionsService::VISIBILITY_AGENT_SPACE, $teamDrive->visibility);
        self::assertSame('anna@example.com', $teamDrive->accountLabel);
        self::assertSame('CONNECTED', $teamDrive->status);
        self::assertNull($teamDrive->statusSince);
        self::assertSame(0, CountingFakeAgentConnectionAdapter::$providerCalls, 'the list is built from the stored rows');
    }

    public function testAnExpiredConnectionIsListedWithItsStateAndSinceWhen(): void
    {
        $teamConnection = $this->agentConnectionsService->connectionsById[41];
        $teamConnection->status = AgentConnection::STATUS_EXPIRED;
        $teamConnection->lastErrorAt = DateTime::fromString('2026-11-20 08:00:00');

        $connections = $this->externalDriveAdminService->findConnectionListItemsOfAccount(self::OWNER_ACCOUNT_ID);

        $teamDrive = $this->connection($connections, 41);
        self::assertSame(AgentConnection::STATUS_EXPIRED, $teamDrive->status);
        self::assertSame('2026-11-20', $teamDrive->statusSince?->format('Y-m-d'));
        self::assertSame(3, $teamDrive->placeCount, 'its places stay counted (they are listed with the state)');
        self::assertTrue($teamDrive->canReconnect, 'the owner connects it again, whatever the status');
        self::assertSame(0, CountingFakeAgentConnectionAdapter::$providerCalls);
    }

    public function testAConnectionInErrorIsListedWithItsPlacesARevokedOneNot(): void
    {
        $this->agentConnectionsService->connectionsById[41]->status = AgentConnection::STATUS_ERROR;
        $this->agentConnectionsService->connectionsById[41]->lastErrorAt = DateTime::fromString('2026-11-27 18:30:00');
        $this->agentConnectionsService->connectionsById[43]->status = AgentConnection::STATUS_REVOKED;

        $connections = $this->externalDriveAdminService->findConnectionListItemsOfAccount(self::OWNER_ACCOUNT_ID);

        self::assertSame(['Team drive'], $this->namesOfConnections($connections), 'a disconnected connection leaves the list');
        $teamDrive = $this->connection($connections, 41);
        self::assertSame(AgentConnection::STATUS_ERROR, $teamDrive->status);
        self::assertSame('2026-11-27', $teamDrive->statusSince?->format('Y-m-d'));
        self::assertSame(3, $teamDrive->placeCount, 'its places are listed (locked) and counted');
        self::assertTrue($teamDrive->canReconnect);
        self::assertSame(0, CountingFakeAgentConnectionAdapter::$providerCalls);
    }

    public function testAReleaseMakesAConnectionVisibleToAMemberWithoutTheOwnersRights(): void
    {
        $connections = $this->externalDriveAdminService->findConnectionListItemsOfAccount(self::MEMBER_ACCOUNT_ID);

        self::assertSame(['Team drive', 'Team mailbox drive'], $this->namesOfConnections($connections));
        $teamDrive = $this->connection($connections, 41);
        self::assertFalse($teamDrive->isOwn);
        self::assertFalse($teamDrive->canReconnect, 'only the owner connects it again');
        self::assertFalse($teamDrive->canManage);
        self::assertSame('Anna Owner', $teamDrive->ownerLabel, 'everyone else is told who can');
        self::assertSame(2, $teamDrive->placeCount, 'the member reaches root-a (space 13) and root-b (space 14), not root-c');
        self::assertFalse($this->connection($connections, 44)->canReconnect, 'a member who does not manage system connections');
    }

    public function testAPrivateConnectionOfAnotherAccountIsInvisibleAlsoForASuperadmin(): void
    {
        $otherAdminConnections = $this->externalDriveAdminService->findConnectionListItemsOfAccount(self::STRANGER_ACCOUNT_ID, true);
        self::assertSame([], $this->namesOfConnections($otherAdminConnections), 'an admin of no released space sees none, also as a manager of system connections');

        $superadminConnections = $this->externalDriveAdminService->findConnectionListItemsOfAccount(self::SUPERADMIN_ACCOUNT_ID, true);
        self::assertNotContains('Marketing drive', $this->namesOfConnections($superadminConnections), 'owner decision 2: never another admin\'s private connection');
        self::assertNotContains('Empty drive', $this->namesOfConnections($superadminConnections));
        self::assertSame(['Team drive', 'Team mailbox drive'], $this->namesOfConnections($superadminConnections));
        self::assertTrue($this->connection($superadminConnections, 44)->canReconnect, 'a manager of system connections connects a system connection again');
        self::assertFalse($this->connection($superadminConnections, 41)->canReconnect, 'but never another account\'s own connection');
    }

    public function testAConnectionWhoseFilesAreOffIsNoDriveConnection(): void
    {
        $this->agentConnectionsService->permissions->first()->level = AgentConnectionPermission::LEVEL_OFF;

        self::assertSame([], $this->namesOfConnections($this->externalDriveAdminService->findConnectionListItemsOfAccount(self::OWNER_ACCOUNT_ID)));
    }

    public function testTheSpaceListAnswersTheConnectionsWithThePlacesItListed(): void
    {
        $spaceListItems = $this->externalDriveAdminService->findSpaceListItemsOfAccount(self::MEMBER_ACCOUNT_ID);
        $connections = $this->externalDriveAdminService->findConnectionListItemsOfAccount(self::MEMBER_ACCOUNT_ID, false, $spaceListItems);

        self::assertSame(2, $this->connection($connections, 41)->placeCount);
        self::assertSame(0, $this->connection($connections, 44)->placeCount, 'the system connection holds no space yet');
    }

    /** @return string[] */
    protected function namesOfConnections(DriveExternalConnectionListItems $driveExternalConnectionListItems): array
    {
        $names = [];
        foreach ($driveExternalConnectionListItems->getElements() as $driveExternalConnectionListItem) {
            $names[] = $driveExternalConnectionListItem->connectionName;
        }
        return $names;
    }

    protected function connection(DriveExternalConnectionListItems $driveExternalConnectionListItems, int $agentConnectionId): DriveExternalConnectionListItem
    {
        foreach ($driveExternalConnectionListItems->getElements() as $driveExternalConnectionListItem) {
            if ($driveExternalConnectionListItem->agentConnectionId === $agentConnectionId) {
                return $driveExternalConnectionListItem;
            }
        }
        self::fail('No connection ' . $agentConnectionId);
    }
}
