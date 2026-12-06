<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services;

use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveScopeGrant;
use DDD\Domain\Common\Entities\Accounts\Account;
use DDD\Infrastructure\Services\Service;

/**
 * The package's default call context provider, the behaviour of 0.9 without a rights extension:
 *
 * | Caller | Context |
 * |---|---|
 * | an administrator of every resource (`Account::isAdminWithAccessToAllResources()`: SUPERADMIN, or ADMIN) | `unrestrictedRights` READ, WRITE, MANAGE |
 * | any other account | the own-drive grant `agentDrive:account:<id>` with READ, WRITE |
 * | nobody | no grants |
 *
 * A host overrides this service at the same path (`App\Domain\CloudDrive\Services\DriveCallContextProviderService`).
 * Emptying the trash (and purging trashed entries, whoever trashed them) needs MANAGE by default; a host that lets a
 * caller do it without MANAGE gives the grant `canEmptyTrash` beside WRITE, per scope key:
 * `DriveScopeGrant::create([$scopeKey], [DriveScopeGrant::RIGHT_WRITE], canEmptyTrash: true)` (or
 * `[DriveScopeGrant::RIGHT_EMPTY_TRASH]` in the rights). It opens nothing else of MANAGE.
 */
class DriveCallContextProviderService extends Service implements DriveCallContextProvider
{
    public const string OWN_DRIVE_SCOPE_KEY_PREFIX = 'agentDrive:account:';

    public function buildCallContext(?Account $authAccount): DriveCallContext
    {
        $driveCallContext = new DriveCallContext();
        $driveCallContext->mode = DriveCallContext::MODE_USER;
        $accountId = $authAccount !== null && isset($authAccount->id) ? (int)$authAccount->id : 0;
        if ($accountId <= 0) {
            return $driveCallContext;
        }
        $driveCallContext->principalKey = DriveCallContext::principalKeyOfAccount($accountId);
        if ($this->isAdminAccount($authAccount)) {
            $driveCallContext->unrestrictedRights = DriveScopeGrant::RIGHTS_IN_ORDER;
            return $driveCallContext;
        }
        $ownDriveGrant = DriveScopeGrant::create([$this->buildOwnDriveScopeKey($accountId)], [DriveScopeGrant::RIGHT_WRITE]);
        $driveCallContext->scopeGrants->add($ownDriveGrant);
        return $driveCallContext;
    }

    public function buildOwnDriveScopeKey(int $ownerAccountId): string
    {
        return self::OWN_DRIVE_SCOPE_KEY_PREFIX . $ownerAccountId;
    }

    /**
     * Whether error answers may show this account the drive service's internals (release, service status, node ids):
     * an administrator of the host ({@see DriveCallContextsService::mayExposeServiceInternals()} adds the INTERNAL
     * audience). A host narrows or widens it at the same path.
     */
    public function maySeeServiceInternals(Account $authAccount): bool
    {
        return $this->isAdminAccount($authAccount);
    }

    /**
     * Whether the account administers every resource of the host: SUPERADMIN, or ADMIN
     * ({@see Account::isAdminWithAccessToAllResources()}). Not `roles->isAdmin()`: every role but the login role counts
     * there (an agency's or a partner's own admin role too) and would open every tenant's drive.
     */
    protected function isAdminAccount(Account $authAccount): bool
    {
        // read, not isset(): roles is a lazy-loaded relation, isset() would never load it
        if (($authAccount->roles ?? null) === null) {
            return false;
        }
        return $authAccount->isAdminWithAccessToAllResources();
    }
}
