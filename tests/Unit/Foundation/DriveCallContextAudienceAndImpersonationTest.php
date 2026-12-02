<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Foundation;

use DDD\Domain\Base\Repo\DB\DBEntity;
use DDD\Domain\CloudDrive\Entities\Content\DriveContentGrant;
use DDD\Domain\CloudDrive\Entities\Content\DriveContentToken;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Domain\CloudDrive\Services\Content\DriveHostUrlsService;
use DDD\Domain\CloudDrive\Services\DriveCallContextProvider;
use DDD\Domain\CloudDrive\Services\DriveCallContextsService;
use DDD\Domain\CloudDrive\Services\DriveContentStreamsService;
use DDD\Domain\CloudDrive\Services\DriveContentTokensService;
use DDD\Domain\Common\Entities\Accounts\Account;
use PHPUnit\Framework\TestCase;

/**
 * Review findings 1 and 10 (2026-12-02): a SHARED audience the host's provider binds an account to (a partner login)
 * is never lifted by a mount, a controller, a job or a content token, so the service applies the area's write lock to
 * every call; and an impersonation the provider names (a staff member acting for a partner: principal staff,
 * `onBehalfOf` partner) reaches the context, the outbox, the history and the content token.
 */
class DriveCallContextAudienceAndImpersonationTest extends TestCase
{
    public const int PARTNER_ACCOUNT_ID = 501;

    public const int STAFF_ACCOUNT_ID = 9;

    /** A provider that binds every account to SHARED and names a staff member acting for it */
    public static function buildPartnerProvider(): DriveCallContextProvider
    {
        return new class implements DriveCallContextProvider {
            public function buildCallContext(?Account $authAccount): DriveCallContext
            {
                $driveCallContext = new DriveCallContext();
                $driveCallContext->audience = DriveCallContext::AUDIENCE_SHARED;
                $driveCallContext->principalKey = DriveCallContext::principalKeyOfAccount(DriveCallContextAudienceAndImpersonationTest::STAFF_ACCOUNT_ID);
                $driveCallContext->onBehalfOfPrincipalKey = DriveCallContext::principalKeyOfAccount(DriveCallContextAudienceAndImpersonationTest::PARTNER_ACCOUNT_ID);
                return $driveCallContext;
            }

            public function buildOwnDriveScopeKey(int $ownerAccountId): string
            {
                return 'agentDrive:account:' . $ownerAccountId;
            }
        };
    }

    public static function buildContextsService(): DriveCallContextsService
    {
        return new class extends DriveCallContextsService {
            public function getDriveCallContextProvider(): DriveCallContextProvider
            {
                return DriveCallContextAudienceAndImpersonationTest::buildPartnerProvider();
            }
        };
    }

    public function testASharedAudienceOfTheProviderIsNeverLiftedByAMountOrAJob(): void
    {
        $driveCallContextsService = static::buildContextsService();
        $driveCallContextsService->setCurrentAudience(DriveCallContext::AUDIENCE_INTERNAL);

        $this->assertSame(DriveCallContext::AUDIENCE_SHARED, $driveCallContextsService->buildCurrentCallContext()->audience);
        $this->assertSame(DriveCallContext::AUDIENCE_SHARED, $driveCallContextsService->getCurrentAudience());
        $insideInternalMount = $driveCallContextsService->runWithAudience(DriveCallContext::AUDIENCE_INTERNAL, fn(): DriveCallContext => $driveCallContextsService->buildCurrentCallContext());
        $this->assertSame(DriveCallContext::AUDIENCE_SHARED, $insideInternalMount->audience);
        $insideSystemJob = $driveCallContextsService->runAsSystem('links', fn(): DriveCallContext => $driveCallContextsService->buildCurrentCallContext());
        $this->assertSame(DriveCallContext::AUDIENCE_SHARED, $insideSystemJob->audience, 'a SYSTEM job in a partner request keeps the partner audience');
        $previousState = DBEntity::getApplyRightsRestrictions();
        DBEntity::setApplyRightsRestrictions(false);
        try {
            $this->assertSame(DriveCallContext::AUDIENCE_SHARED, $driveCallContextsService->buildCurrentCallContext()->audience);
        } finally {
            DBEntity::setApplyRightsRestrictions($previousState);
        }
    }

    public function testTheProvidersImpersonationReachesTheContextAndItsLookups(): void
    {
        $driveCallContextsService = static::buildContextsService();
        $driveCallContext = $driveCallContextsService->buildCurrentCallContext();

        $this->assertSame('account:' . self::STAFF_ACCOUNT_ID, $driveCallContext->principalKey);
        $this->assertSame('account:' . self::PARTNER_ACCOUNT_ID, $driveCallContext->onBehalfOfPrincipalKey);
        $this->assertSame('account:' . self::PARTNER_ACCOUNT_ID, $driveCallContextsService->findOnBehalfOfPrincipalKey());
        $this->assertSame('account:' . self::STAFF_ACCOUNT_ID, $driveCallContextsService->findActingPrincipalKey());
        $driveCallContextsService->setOnBehalfOfPrincipalKey('account:77');
        $this->assertSame('account:77', $driveCallContextsService->buildCurrentCallContext()->onBehalfOfPrincipalKey, 'the host\'s explicit operator wins');
    }

    public function testAContentTokenCarriesTheImpersonationAndItsFetchKeepsTheSharedAudience(): void
    {
        $driveContentTokensService = new DriveContentTokensService();
        $driveContentTokensService->setSecret('audience-test-secret-0123456789abcdef');
        $driveCallContextsService = static::buildContextsService();
        $driveHostUrlsService = new class ($driveContentTokensService, $driveCallContextsService) extends DriveHostUrlsService {
            public function __construct(protected DriveContentTokensService $testTokens, protected DriveCallContextsService $testContexts)
            {
            }

            protected function getDriveContentTokensService(): DriveContentTokensService
            {
                return $this->testTokens;
            }

            protected function getDriveCallContextsService(): DriveCallContextsService
            {
                return $this->testContexts;
            }

            protected function findCurrentAccountId(): ?int
            {
                return DriveCallContextAudienceAndImpersonationTest::PARTNER_ACCOUNT_ID;
            }
        };
        $contentUrl = $driveHostUrlsService->mintContentUrl(41, null, DriveContentGrant::PURPOSE_DOWNLOAD);
        $driveContentToken = $driveContentTokensService->readToken(substr($contentUrl, strrpos($contentUrl, '/') + 1));

        $this->assertInstanceOf(DriveContentToken::class, $driveContentToken);
        $this->assertSame(self::PARTNER_ACCOUNT_ID, $driveContentToken->accountId);
        $this->assertSame(self::STAFF_ACCOUNT_ID, $driveContentToken->actingAccountId);
        $this->assertSame(self::PARTNER_ACCOUNT_ID, $driveContentToken->onBehalfOfAccountId);
        $this->assertSame(DriveCallContext::AUDIENCE_SHARED, $driveContentToken->audience);

        // a token minted for INTERNAL still fetches as SHARED when the provider binds the account to it
        $driveContentToken->audience = DriveCallContext::AUDIENCE_INTERNAL;
        $driveContentStreamsService = new class ($driveCallContextsService) extends DriveContentStreamsService {
            public function __construct(protected DriveCallContextsService $testContexts)
            {
            }

            protected function getDriveCallContextsService(): DriveCallContextsService
            {
                return $this->testContexts;
            }

            protected function requireAccount(int $accountId): Account
            {
                $account = new Account();
                $account->id = $accountId;
                return $account;
            }

            public function buildContextOfTokenForTest(DriveContentToken $driveContentToken): DriveCallContext
            {
                return $this->buildCallContextOfToken($driveContentToken);
            }
        };
        $fetchContext = $driveContentStreamsService->buildContextOfTokenForTest($driveContentToken);
        $this->assertSame(DriveCallContext::AUDIENCE_SHARED, $fetchContext->audience);
        $this->assertSame('account:' . self::STAFF_ACCOUNT_ID, $fetchContext->principalKey);
        $this->assertSame('account:' . self::PARTNER_ACCOUNT_ID, $fetchContext->onBehalfOfPrincipalKey);
    }
}
