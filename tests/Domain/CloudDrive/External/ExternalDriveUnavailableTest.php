<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\External;

use DDD\Domain\AI\Entities\Connections\AgentConnection;
use DDD\Domain\AI\Entities\Connections\AgentConnectionDriveRoot;
use DDD\Domain\AI\Services\Connections\AgentConnectionAdaptersService;
use DDD\Domain\AI\Services\Connections\AgentConnectionReach;
use DDD\Domain\CloudDrive\Entities\Content\DriveContentGrant;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchRequest;
use DDD\Domain\CloudDrive\Exceptions\DriveExternalSpaceUnavailableException;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAdminService;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Exceptions\ForbiddenException;
use DDD\Infrastructure\Services\DDDService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\Fakes\CountingFakeAgentConnectionAdapter;
use Throwable;

/**
 * An unusable connection or a root gone at the provider: every content route of the file manager refuses with a
 * machine-readable reason BEFORE any provider call (the FAKE drive counts its calls), the space list and the space
 * answer the facts without a provider call, and an account that does not reach the connection learns no reason.
 */
class ExternalDriveUnavailableTest extends ExternalDriveAdminTestCase
{
    protected int $notesItemId = 0;

    protected int $strategyItemId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        CountingFakeAgentConnectionAdapter::resetCounting();
        /** @var AgentConnectionAdaptersService $agentConnectionAdaptersService */
        $agentConnectionAdaptersService = DDDService::instance()->getService(AgentConnectionAdaptersService::class);
        $agentConnectionAdaptersService->registerAdapter(AgentConnection::PROVIDER_FAKE, new CountingFakeAgentConnectionAdapter());
        // the mirror knows the root's children while the connection still works
        $this->listRoot(self::SPACE_REPORTS, self::OWNER_ACCOUNT_ID);
        $this->notesItemId = (int)$this->mirrorItem(self::SPACE_REPORTS, 'file-notes')->id;
        $this->strategyItemId = (int)$this->mirrorItem(self::SPACE_REPORTS, 'doc-strategy')->id;
        self::assertGreaterThan(0, CountingFakeAgentConnectionAdapter::$providerCalls, 'the counting drive answers the listing of a usable connection');
        CountingFakeAgentConnectionAdapter::$providerCalls = 0;
    }

    protected function tearDown(): void
    {
        CountingFakeAgentConnectionAdapter::resetCounting();
        parent::tearDown();
    }

    public function testAnExpiredConnectionRefusesEveryContentRouteBeforeAnyProviderCall(): void
    {
        $this->setConnectionStatus(AgentConnection::STATUS_EXPIRED);
        $adminService = $this->externalDriveAdminService;
        $searchRequest = new DriveSearchRequest();
        $searchRequest->query = 'plan';

        $refusals = [
            'listChildren' => $this->catchRefusal(fn () => $adminService->listChildren($this->space(self::SPACE_REPORTS), self::OWNER_ACCOUNT_ID)),
            'listKnownFolders' => $this->catchRefusal(fn () => $adminService->listKnownFolders($this->space(self::SPACE_REPORTS), self::OWNER_ACCOUNT_ID)),
            'search' => $this->catchRefusal(fn () => $adminService->search($this->space(self::SPACE_REPORTS), self::OWNER_ACCOUNT_ID, 'plan')),
            'searchPlace' => $this->catchRefusal(fn () => $adminService->searchPlace($this->space(self::SPACE_REPORTS), self::OWNER_ACCOUNT_ID, $searchRequest)),
            'getItemDetails' => $this->catchRefusal(fn () => $adminService->getItemDetails($this->notesItemId, self::OWNER_ACCOUNT_ID)),
            'createContentGrant' => $this->catchRefusal(fn () => $adminService->createContentGrant($this->notesItemId, self::OWNER_ACCOUNT_ID, DriveContentGrant::PURPOSE_INLINE)),
            'requestRendition' => $this->catchRefusal(fn () => $adminService->requestRendition($this->strategyItemId, self::OWNER_ACCOUNT_ID)),
            'createFolder' => $this->catchRefusal(fn () => $adminService->createFolder($this->space(self::SPACE_REPORTS), self::OWNER_ACCOUNT_ID, null, 'New')),
            'trashItem' => $this->catchRefusal(fn () => $adminService->trashItem($this->notesItemId, self::OWNER_ACCOUNT_ID)),
        ];

        foreach ($refusals as $route => $refusal) {
            self::assertInstanceOf(DriveExternalSpaceUnavailableException::class, $refusal, $route . ' refuses with a reason');
            self::assertSame(DriveExternalSpaceUnavailableException::REASON_CONNECTION_EXPIRED, $refusal->reasonCode, $route);
            self::assertSame(41, $refusal->agentConnectionId, $route);
            self::assertSame(self::SPACE_REPORTS, $refusal->driveSpaceId, $route);
            self::assertSame(403, $refusal->getCode(), $route);
        }
        self::assertSame(0, CountingFakeAgentConnectionAdapter::$providerCalls, 'no route asked the provider');
    }

    public function testTheSpaceListAndTheSpaceAnswerTheFactsWithoutAProviderCall(): void
    {
        $this->setConnectionStatus(AgentConnection::STATUS_EXPIRED);
        $this->agentConnectionsService->connectionsById[41]->lastErrorAt = DateTime::fromString('2026-11-28 10:15:00');

        $spaceListItem = $this->externalDriveAdminService->requireSpaceListItem(self::SPACE_REPORTS, self::OWNER_ACCOUNT_ID);
        $spaceListItems = $this->externalDriveAdminService->findSpaceListItemsOfAccount(self::OWNER_ACCOUNT_ID);

        self::assertSame(AgentConnection::STATUS_EXPIRED, $spaceListItem->external->status);
        self::assertSame('2026-11-28', $spaceListItem->external->statusSince?->format('Y-m-d'));
        self::assertTrue($spaceListItem->external->canReconnect);
        self::assertFalse($spaceListItem->external->canWrite);
        self::assertSame(3, $spaceListItems->count(), 'the places of an expired connection stay listed');
        self::assertSame(0, CountingFakeAgentConnectionAdapter::$providerCalls);
    }

    public function testAConnectionWhoseGrantWasRevokedAsksForTheReconnectBeforeAnyProviderCall(): void
    {
        $this->setConnectionStatus(AgentConnection::STATUS_GRANT_REVOKED);

        $refusal = $this->catchRefusal(fn () => $this->externalDriveAdminService->listChildren($this->space(self::SPACE_REPORTS), self::OWNER_ACCOUNT_ID));
        $itemRefusal = $this->catchRefusal(fn () => $this->externalDriveAdminService->createContentGrant($this->notesItemId, self::OWNER_ACCOUNT_ID, DriveContentGrant::PURPOSE_INLINE));

        self::assertInstanceOf(DriveExternalSpaceUnavailableException::class, $refusal);
        self::assertSame(DriveExternalSpaceUnavailableException::REASON_CONNECTION_EXPIRED, $refusal->reasonCode, 'the same step as an expired grant: connect again');
        self::assertStringContainsString('revoked at the provider', $refusal->getMessage());
        self::assertSame(41, $refusal->agentConnectionId);
        self::assertInstanceOf(DriveExternalSpaceUnavailableException::class, $itemRefusal);
        self::assertSame(DriveExternalSpaceUnavailableException::REASON_CONNECTION_EXPIRED, $itemRefusal->reasonCode);
        self::assertSame(0, CountingFakeAgentConnectionAdapter::$providerCalls, 'no route asked the provider');

        $agentConnection = $this->agentConnectionsService->connectionsById[41];
        self::assertTrue(ExternalDriveAdminService::doesConnectionNeedReconnect($agentConnection));
        self::assertTrue(ExternalDriveAdminService::isConnectionGrantRevoked($agentConnection));
        $this->setConnectionStatus(AgentConnection::STATUS_EXPIRED);
        self::assertTrue(ExternalDriveAdminService::doesConnectionNeedReconnect($agentConnection));
        self::assertFalse(ExternalDriveAdminService::isConnectionGrantRevoked($agentConnection));
        self::assertStringContainsString('has expired', (string)$this->catchRefusal(fn () => $this->externalDriveAdminService->listChildren($this->space(self::SPACE_REPORTS), self::OWNER_ACCOUNT_ID))?->getMessage());
        $this->setConnectionStatus(AgentConnection::STATUS_PAUSED);
        self::assertFalse(ExternalDriveAdminService::doesConnectionNeedReconnect($agentConnection));
    }

    public function testThePlacesOfAConnectionWhoseGrantWasRevokedStayListedWithItsStatus(): void
    {
        $this->setConnectionStatus(AgentConnection::STATUS_GRANT_REVOKED);
        $this->agentConnectionsService->connectionsById[41]->lastErrorAt = DateTime::fromString('2026-12-06 09:00:00');

        $spaceListItem = $this->externalDriveAdminService->requireSpaceListItem(self::SPACE_REPORTS, self::OWNER_ACCOUNT_ID);
        $spaceListItems = $this->externalDriveAdminService->findSpaceListItemsOfAccount(self::OWNER_ACCOUNT_ID);

        self::assertSame(AgentConnection::STATUS_GRANT_REVOKED, $spaceListItem->external->status);
        self::assertSame('2026-12-06', $spaceListItem->external->statusSince?->format('Y-m-d'));
        self::assertTrue($spaceListItem->external->canReconnect);
        self::assertFalse($spaceListItem->external->canWrite);
        self::assertStringContainsString('connection grant revoked', $spaceListItem->external->buildIdentityLine());
        self::assertSame(3, $spaceListItems->count(), 'the places of a revoked grant stay listed (locked, "Reconnect")');
        self::assertSame(0, CountingFakeAgentConnectionAdapter::$providerCalls);
    }

    public function testAConnectionInErrorStaysListedAsALockedPlaceTheAgentDoesNotReach(): void
    {
        $this->setConnectionStatus(AgentConnection::STATUS_ERROR);
        $this->agentConnectionsService->connectionsById[41]->lastErrorAt = DateTime::fromString('2026-11-27 18:30:00');

        $spaceListItems = $this->externalDriveAdminService->findSpaceListItemsOfAccount(self::OWNER_ACCOUNT_ID);
        $spaceListItem = $this->externalDriveAdminService->requireSpaceListItem(self::SPACE_REPORTS, self::OWNER_ACCOUNT_ID);

        self::assertSame(3, $spaceListItems->count(), 'the places of a connection in ERROR stay in the list (locked, "Reconnect")');
        self::assertSame(AgentConnection::STATUS_ERROR, $spaceListItem->external->status);
        self::assertSame('2026-11-27', $spaceListItem->external->statusSince?->format('Y-m-d'));
        self::assertTrue($spaceListItem->external->canReconnect, 'the owner connects it again');
        self::assertFalse($spaceListItem->external->canWrite);
        self::assertSame(DriveExternalSpaceUnavailableException::REASON_CONNECTION_ERROR, $this->reasonOfListing(), 'its content stays locked with the reason');
        self::assertSame(
            0,
            $this->externalDriveSpacesService->findReachableSpacesOfAccount(self::OWNER_ACCOUNT_ID, AgentConnectionReach::ofPerson())->count(),
            'what reads or the agent mounts still asks the usable connections: a connection in ERROR is none'
        );
        self::assertSame(0, CountingFakeAgentConnectionAdapter::$providerCalls, 'nothing asked the provider');
    }

    public function testPausedErrorAndARootGoneAtTheProviderHaveTheirOwnReason(): void
    {
        $this->setConnectionStatus(AgentConnection::STATUS_PAUSED);
        self::assertSame(DriveExternalSpaceUnavailableException::REASON_CONNECTION_PAUSED, $this->reasonOfListing());

        $this->setConnectionStatus(AgentConnection::STATUS_ERROR);
        self::assertSame(DriveExternalSpaceUnavailableException::REASON_CONNECTION_ERROR, $this->reasonOfListing());

        $this->setConnectionStatus(AgentConnection::STATUS_CONNECTED);
        $this->agentConnectionDriveReleasesService->addTestRoot(7001, 'root-a', 'Reports', AgentConnectionDriveRoot::STATUS_LOST);
        self::assertSame(DriveExternalSpaceUnavailableException::REASON_ROOT_GONE, $this->reasonOfListing());
        self::assertSame(0, CountingFakeAgentConnectionAdapter::$providerCalls);
    }

    public function testAnAccountThatDoesNotReachTheConnectionLearnsNoReason(): void
    {
        $this->setConnectionStatus(AgentConnection::STATUS_EXPIRED);

        $refusal = $this->catchRefusal(fn () => $this->externalDriveAdminService->listChildren($this->space(self::SPACE_REPORTS), self::STRANGER_ACCOUNT_ID));

        self::assertInstanceOf(ForbiddenException::class, $refusal);
        self::assertNotInstanceOf(DriveExternalSpaceUnavailableException::class, $refusal);
    }

    public function testTheRefusalIsRenderedWithItsReasonCode(): void
    {
        $refusal = DriveExternalSpaceUnavailableException::forReason(DriveExternalSpaceUnavailableException::REASON_CONNECTION_EXPIRED, 'The connection "Team drive" has expired.', 41, 101);

        $body = json_decode($refusal->toJSON(), true);

        self::assertSame('CONNECTION_EXPIRED', $body['reasonCode']);
        self::assertSame(41, $body['agentConnectionId']);
        self::assertSame(101, $body['driveSpaceId']);
        self::assertSame('The connection "Team drive" has expired.', $body['error']);
        self::assertSame(403, DriveExternalSpaceUnavailableException::getErrorCode());
    }

    protected function setConnectionStatus(string $status): void
    {
        $this->agentConnectionsService->connectionsById[41]->status = $status;
    }

    protected function reasonOfListing(): ?string
    {
        $refusal = $this->catchRefusal(fn () => $this->externalDriveAdminService->listChildren($this->space(self::SPACE_REPORTS), self::OWNER_ACCOUNT_ID));
        return $refusal instanceof DriveExternalSpaceUnavailableException ? $refusal->reasonCode : null;
    }

    protected function catchRefusal(callable $call): ?Throwable
    {
        try {
            $call();
        } catch (Throwable $throwable) {
            return $throwable;
        }
        return null;
    }
}
