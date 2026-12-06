<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Contexts;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * Who calls the drive service and with which rights: the claims the host signs into `X-Drive-Context`
 * for exactly one call. Built anew for every call by {@see \DDD\Domain\CloudDrive\Services\DriveCallContextsService}
 * (never reused across an account switch or the next message of a worker).
 */
class DriveCallContext extends ValueObject
{
    public const string MODE_USER = 'USER';
    public const string MODE_SYSTEM = 'SYSTEM';

    public const string AUDIENCE_INTERNAL = 'INTERNAL';
    public const string AUDIENCE_SHARED = 'SHARED';

    /** @var string USER or SYSTEM */
    public string $mode = self::MODE_USER;

    /** @var string The principal key of nobody signed in */
    public const string ANONYMOUS_PRINCIPAL_KEY = 'anonymous';

    /** @var string `account:<id>`; SYSTEM: `system:<job>`; nobody: {@see self::ANONYMOUS_PRINCIPAL_KEY} */
    public string $principalKey = self::ANONYMOUS_PRINCIPAL_KEY;

    /** @var string|null The operator behind an agent */
    public ?string $onBehalfOfPrincipalKey = null;

    /** @var string INTERNAL or SHARED (the partner mount) */
    public string $audience = self::AUDIENCE_INTERNAL;

    /** @var string[] Rights the caller holds on every space (a right implies the lower ones); ignored in SYSTEM */
    public array $unrestrictedRights = [];

    public DriveScopeGrants $scopeGrants;

    public function __construct()
    {
        $this->scopeGrants = new DriveScopeGrants();
        parent::__construct();
    }

    public static function forSystem(string $job, string $audience = self::AUDIENCE_INTERNAL): static
    {
        $driveCallContext = new static();
        $driveCallContext->mode = self::MODE_SYSTEM;
        $driveCallContext->principalKey = 'system:' . $job;
        $driveCallContext->audience = $audience;
        return $driveCallContext;
    }

    public static function principalKeyOfAccount(int|string $accountId): string
    {
        return 'account:' . $accountId;
    }

    /** The account id of an `account:<id>` key, else null */
    public static function accountIdOfPrincipalKey(?string $principalKey): ?int
    {
        if ($principalKey === null || !preg_match('/^account:(\d+)$/', $principalKey, $matches)) {
            return null;
        }
        return (int)$matches[1];
    }

    public function isSystem(): bool
    {
        return $this->mode === self::MODE_SYSTEM;
    }

    /** Whether the context holds `$right` on a space with the scope keys given (the client's own estimate; the service decides) */
    public function holdsRight(array $scopeKeys, string $right): bool
    {
        if ($this->isSystem()) {
            return true;
        }
        // EMPTY_TRASH without a scope: through MANAGE only
        $unrestrictedRight = $right === DriveScopeGrant::RIGHT_EMPTY_TRASH ? DriveScopeGrant::RIGHT_MANAGE : $right;
        if (in_array($unrestrictedRight, DriveScopeGrant::withImpliedRights($this->unrestrictedRights), true)) {
            return true;
        }
        return $this->scopeGrants->grantsAny($scopeKeys, $right);
    }

    /** @return array<string, mixed> the claims beside iss, aud, iat, exp, jti and cb */
    public function toClaims(): array
    {
        $claims = [
            'mode' => $this->mode,
            'principalKey' => $this->principalKey,
            'audience' => $this->audience,
        ];
        if ($this->onBehalfOfPrincipalKey !== null) {
            $claims['onBehalfOfPrincipalKey'] = $this->onBehalfOfPrincipalKey;
        }
        if (!$this->isSystem()) {
            $claims['unrestrictedRights'] = DriveScopeGrant::withImpliedRights($this->unrestrictedRights);
            $claims['scopeGrants'] = $this->scopeGrants->toClaims();
        }
        return $claims;
    }
}
