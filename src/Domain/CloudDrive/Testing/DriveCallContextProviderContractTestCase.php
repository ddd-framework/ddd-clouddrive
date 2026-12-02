<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Testing;

use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveScopeGrant;
use DDD\Domain\CloudDrive\Services\DriveCallContextProvider;
use DDD\Domain\CloudDrive\Services\DriveCallContextProviderService;
use DDD\Domain\Common\Entities\Accounts\Account;
use DDD\Infrastructure\Services\DDDService;
use PHPUnit\Framework\TestCase;

/**
 * The contract of a host's call context provider, extended by the host's suite: the checks run
 * on the contexts the provider builds for the host's accounts, without the drive service (the service's scope-key
 * filter has its own tests). Per right: an account without rights holds none on the space's scope keys; WRITE implies
 * READ, READ does not imply WRITE; MANAGE implies WRITE, WRITE does not imply MANAGE; `unrestrictedRights` and every
 * grant are closed (a right implies the lower ones); a USER context never carries the scope keys of SYSTEM-only
 * actions; the own-drive key matches the provider's grant.
 *
 * The accounts are built in memory (an id, roles): no database is needed.
 */
abstract class DriveCallContextProviderContractTestCase extends TestCase
{
    /** @return string[] The scope keys of a host space the accounts of the hooks below are judged against */
    abstract protected function findSpaceScopeKeys(): array;

    /** An account that holds no right on the space */
    abstract protected function createAccountWithoutRights(): Account;

    /** An account that may read but not write the space; null when the host has no such role */
    abstract protected function createReaderAccount(): ?Account;

    /** An account that may write but not manage the space; null when the host has no such role */
    abstract protected function createWriterAccount(): ?Account;

    /** An account that may manage the space; null when the host has no such role */
    abstract protected function createManagerAccount(): ?Account;

    /** @return string[] Scope keys only SYSTEM may reach (no USER context may hold a grant on them); empty when none */
    abstract protected function findSystemOnlyScopeKeys(): array;

    /** An account whose own drive the provider grants (`buildOwnDriveScopeKey()` of its id); null when the host has none */
    protected function createOwnDriveOwnerAccount(): ?Account
    {
        return null;
    }

    /** The provider under test: the host's service at the package's path */
    protected function getDriveCallContextProvider(): DriveCallContextProvider
    {
        /** @var DriveCallContextProviderService $driveCallContextProviderService */
        $driveCallContextProviderService = DDDService::instance()->getService(DriveCallContextProviderService::class);
        return $driveCallContextProviderService;
    }

    public function testNobodySignedInHoldsNoRight(): void
    {
        $driveCallContext = $this->getDriveCallContextProvider()->buildCallContext(null);
        self::assertFalse($driveCallContext->isSystem());
        self::assertSame([], $driveCallContext->unrestrictedRights);
        self::assertSame(0, $driveCallContext->scopeGrants->count());
        foreach (DriveScopeGrant::RIGHTS_IN_ORDER as $right) {
            self::assertFalse($driveCallContext->holdsRight($this->findSpaceScopeKeys(), $right), sprintf('Nobody must not hold %s.', $right));
        }
    }

    public function testAnAccountWithoutRightsHoldsNoRightOnTheSpace(): void
    {
        $driveCallContext = $this->buildContextOf($this->createAccountWithoutRights());
        foreach (DriveScopeGrant::RIGHTS_IN_ORDER as $right) {
            self::assertFalse($driveCallContext->holdsRight($this->findSpaceScopeKeys(), $right), sprintf('An account without rights must not hold %s.', $right));
        }
    }

    public function testWriteImpliesReadAndReadDoesNotImplyWrite(): void
    {
        $writerAccount = $this->createWriterAccount();
        if ($writerAccount !== null) {
            $writerContext = $this->buildContextOf($writerAccount);
            self::assertTrue($writerContext->holdsRight($this->findSpaceScopeKeys(), DriveScopeGrant::RIGHT_WRITE));
            self::assertTrue($writerContext->holdsRight($this->findSpaceScopeKeys(), DriveScopeGrant::RIGHT_READ));
        }
        $readerAccount = $this->createReaderAccount();
        if ($readerAccount !== null) {
            $readerContext = $this->buildContextOf($readerAccount);
            self::assertTrue($readerContext->holdsRight($this->findSpaceScopeKeys(), DriveScopeGrant::RIGHT_READ));
            self::assertFalse($readerContext->holdsRight($this->findSpaceScopeKeys(), DriveScopeGrant::RIGHT_WRITE));
        }
        if ($writerAccount === null && $readerAccount === null) {
            $this->markTestSkipped('The host has no reader and no writer role.');
        }
    }

    public function testManageImpliesWriteAndWriteDoesNotImplyManage(): void
    {
        $managerAccount = $this->createManagerAccount();
        if ($managerAccount !== null) {
            $managerContext = $this->buildContextOf($managerAccount);
            foreach (DriveScopeGrant::RIGHTS_IN_ORDER as $right) {
                self::assertTrue($managerContext->holdsRight($this->findSpaceScopeKeys(), $right), sprintf('A manager must hold %s.', $right));
            }
        }
        $writerAccount = $this->createWriterAccount();
        if ($writerAccount !== null) {
            self::assertFalse($this->buildContextOf($writerAccount)->holdsRight($this->findSpaceScopeKeys(), DriveScopeGrant::RIGHT_MANAGE));
        }
        if ($managerAccount === null && $writerAccount === null) {
            $this->markTestSkipped('The host has no manager and no writer role.');
        }
    }

    public function testUnrestrictedRightsAndGrantsAreClosed(): void
    {
        foreach ($this->buildContextsOfAllAccounts() as $accountLabel => $driveCallContext) {
            self::assertSame(
                DriveScopeGrant::withImpliedRights($driveCallContext->unrestrictedRights),
                array_values($driveCallContext->unrestrictedRights),
                sprintf('unrestrictedRights of the %s must be closed (a right with every lower one, lowest first).', $accountLabel)
            );
            foreach ($driveCallContext->scopeGrants->getElements() as $driveScopeGrant) {
                self::assertSame(DriveScopeGrant::withImpliedRights($driveScopeGrant->rights), array_values($driveScopeGrant->rights), sprintf('A grant of the %s must be closed.', $accountLabel));
            }
            $claims = $driveCallContext->toClaims();
            self::assertSame(DriveScopeGrant::withImpliedRights($claims['unrestrictedRights'] ?? []), $claims['unrestrictedRights'] ?? []);
        }
    }

    public function testAUserContextNeverCarriesSystemOnlyScopeKeys(): void
    {
        $systemOnlyScopeKeys = $this->findSystemOnlyScopeKeys();
        foreach ($this->buildContextsOfAllAccounts() as $accountLabel => $driveCallContext) {
            self::assertSame(DriveCallContext::MODE_USER, $driveCallContext->mode, sprintf('The %s must get a USER context.', $accountLabel));
            self::assertFalse($driveCallContext->isSystem());
            foreach ($driveCallContext->scopeGrants->getElements() as $driveScopeGrant) {
                foreach ($systemOnlyScopeKeys as $systemOnlyScopeKey) {
                    foreach (DriveScopeGrant::RIGHTS_IN_ORDER as $right) {
                        self::assertFalse($driveScopeGrant->grants($systemOnlyScopeKey, $right), sprintf('The %s must not hold %s on the SYSTEM-only key %s.', $accountLabel, $right, $systemOnlyScopeKey));
                    }
                }
            }
        }
    }

    public function testTheOwnDriveKeyMatchesTheGrantOfItsOwner(): void
    {
        $ownerAccount = $this->createOwnDriveOwnerAccount();
        if ($ownerAccount === null) {
            $this->markTestSkipped('The host grants no own drive per account.');
        }
        $driveCallContextProvider = $this->getDriveCallContextProvider();
        $ownDriveScopeKey = $driveCallContextProvider->buildOwnDriveScopeKey((int)$ownerAccount->id);
        $ownerContext = $driveCallContextProvider->buildCallContext($ownerAccount);
        self::assertTrue($ownerContext->holdsRight([$ownDriveScopeKey], DriveScopeGrant::RIGHT_WRITE));
        self::assertTrue($ownerContext->holdsRight([$ownDriveScopeKey], DriveScopeGrant::RIGHT_READ));
        self::assertFalse($this->buildContextOf($this->createAccountWithoutRights())->holdsRight([$ownDriveScopeKey], DriveScopeGrant::RIGHT_READ), 'Another account must not hold the own drive of the owner.');
    }

    protected function buildContextOf(Account $account): DriveCallContext
    {
        return $this->getDriveCallContextProvider()->buildCallContext($account);
    }

    /** @return array<string, DriveCallContext> the contexts of every account the hooks give, by label */
    protected function buildContextsOfAllAccounts(): array
    {
        $accountsByLabel = [
            'account without rights' => $this->createAccountWithoutRights(),
            'reader' => $this->createReaderAccount(),
            'writer' => $this->createWriterAccount(),
            'manager' => $this->createManagerAccount(),
            'own-drive owner' => $this->createOwnDriveOwnerAccount(),
        ];
        $contextsByLabel = [];
        foreach ($accountsByLabel as $accountLabel => $account) {
            if ($account !== null) {
                $contextsByLabel[$accountLabel] = $this->buildContextOf($account);
            }
        }
        return $contextsByLabel;
    }
}
