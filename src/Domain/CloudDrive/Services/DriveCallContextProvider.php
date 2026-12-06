<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services;

use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Domain\Common\Entities\Accounts\Account;

/**
 * The host's answer to "which rights does this account hold on the drive": the USER context of a call.
 * Replaces the 0.9 `DriveSpaceRightsExtension` and the host overrides of the drive's rights. The package ships
 * {@see DriveCallContextProviderService} (an administrator of every resource, `Account::isAdminWithAccessToAllResources()`:
 * SUPERADMIN or ADMIN, holds every right; any other account, a tenant's own admin role included, its own drive); a host
 * overrides that service at the same path (e.g. `AppDriveCallContextProvider`) and proves its provider with a
 * subclass of {@see \DDD\Domain\CloudDrive\Testing\DriveCallContextProviderContractTestCase}.
 *
 * SYSTEM contexts are never built here: {@see DriveCallContextsService} sends SYSTEM only where the host switched the
 * rights off or named a system job.
 */
interface DriveCallContextProvider
{
    /** The USER context of `$authAccount` (null: nobody signed in, no grants); mode USER, audience INTERNAL */
    public function buildCallContext(?Account $authAccount): DriveCallContext;

    /** The scope key of the own drive of an agent space owned by `$ownerAccountId` (the default grant matches it) */
    public function buildOwnDriveScopeKey(int $ownerAccountId): string;
}
