<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Core;

use DDD\Domain\CloudDrive\Services\DriveCallContextProviderService;
use DDD\Domain\CloudDrive\Testing\DriveCallContextProviderContractTestCase;
use DDD\Domain\Common\Entities\Accounts\Account;
use DDD\Domain\Common\Entities\Roles\Role;
use DDD\Domain\Common\Entities\Roles\Roles;

/**
 * The package's default provider against the contract (1.6): an admin (`roles->isAdmin()`) holds every right
 * unrestricted, any other account the own drive `agentDrive:account:<id>` with WRITE, nobody nothing.
 */
class DefaultDriveCallContextProviderContractTest extends DriveCallContextProviderContractTestCase
{
    public const int OWNER_ACCOUNT_ID = 7001;
    public const int OTHER_ACCOUNT_ID = 7002;
    public const int ADMIN_ACCOUNT_ID = 7003;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        // an in-memory Account reads its lazy-load attributes, which ask for the default repo type
        $_ENV['LAZYLOAD_DEFAULT_REPO_TYPE'] ??= 'DB';
    }

    protected function findSpaceScopeKeys(): array
    {
        return [DriveCallContextProviderService::OWN_DRIVE_SCOPE_KEY_PREFIX . self::OWNER_ACCOUNT_ID];
    }

    protected function createAccountWithoutRights(): Account
    {
        return static::buildAccount(self::OTHER_ACCOUNT_ID, false);
    }

    protected function createReaderAccount(): ?Account
    {
        return null;
    }

    protected function createWriterAccount(): ?Account
    {
        return static::buildAccount(self::OWNER_ACCOUNT_ID, false);
    }

    protected function createManagerAccount(): ?Account
    {
        return static::buildAccount(self::ADMIN_ACCOUNT_ID, true);
    }

    protected function findSystemOnlyScopeKeys(): array
    {
        return [];
    }

    protected function createOwnDriveOwnerAccount(): ?Account
    {
        return static::buildAccount(self::OWNER_ACCOUNT_ID, false);
    }

    public function testAnAdminHoldsEveryRightUnrestrictedAndOthersOnlyTheirOwnDrive(): void
    {
        $adminContext = $this->buildContextOf(static::buildAccount(self::ADMIN_ACCOUNT_ID, true));
        self::assertSame(['READ', 'WRITE', 'MANAGE'], $adminContext->unrestrictedRights);
        self::assertSame('account:' . self::ADMIN_ACCOUNT_ID, $adminContext->principalKey);
        $ownerContext = $this->buildContextOf(static::buildAccount(self::OWNER_ACCOUNT_ID, false));
        self::assertSame([], $ownerContext->unrestrictedRights);
        self::assertSame(1, $ownerContext->scopeGrants->count());
        self::assertSame(['agentDrive:account:' . self::OWNER_ACCOUNT_ID], $ownerContext->scopeGrants->first()->scopeKeys);
        self::assertSame(['READ', 'WRITE'], $ownerContext->scopeGrants->first()->rights);
    }

    public static function buildAccount(int $accountId, bool $isAdmin): Account
    {
        $account = new Account();
        $account->id = $accountId;
        $roles = new Roles();
        $role = new Role();
        $role->name = $isAdmin ? Role::ADMIN : Role::LOGIN;
        $role->isAdminRole = $isAdmin;
        $roles->add($role);
        $account->roles = $roles;
        return $account;
    }
}
