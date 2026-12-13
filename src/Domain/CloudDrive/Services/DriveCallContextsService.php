<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services;

use DDD\Domain\Base\Repo\DB\DBEntity;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Infrastructure\Services\AuthService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use DDD\Domain\Base\Repo\DB\Doctrine\Scopes\ScopeBoundServiceStateInterface;
use DDD\Symfony\Messenger\WorkerStateResetterInterface;

/**
 * Builds the call context of the current call, fresh for every call:
 *
 * - inside {@see self::runAsSystem()}: SYSTEM as `system:<job>`;
 * - when the host switched the entity rights off (`DDDService::deactivateEntityRightsRestrictions()`, the 0.9 way of a
 *   system operation): SYSTEM as `system:<defaultSystemJob>` (SYSTEM where the host switches the rights off);
 * - otherwise USER: the signed-in account through the host's {@see DriveCallContextProvider}, with the audience of the
 *   current mount ({@see self::runWithAudience()}, SHARED for the partner mount) and the operator behind an agent
 *   ({@see self::findOnBehalfOfPrincipalKey()}).
 *
 * Worker handlers call {@see self::reset()} between jobs; nothing here outlives a call except the two stacks.
 */
class DriveCallContextsService extends Service implements ScopeBoundServiceStateInterface, WorkerStateResetterInterface
{
    public const string DEFAULT_SYSTEM_JOB = 'host';

    /** @var string[] The audiences of nested {@see runWithAudience()} calls, innermost last */
    protected array $audienceStack = [];

    /** @var DriveCallContext[] Contexts of nested {@see runWithContext()} and {@see runAsSystem()} calls, innermost last (the innermost wins) */
    protected array $contextStack = [];

    /** @var string|null The operator behind an agent, set by the host for the current call */
    protected ?string $onBehalfOfPrincipalKey = null;

    /** The context of the next call to the drive service */
    public function buildCurrentCallContext(): DriveCallContext
    {
        if ($this->contextStack !== []) {
            return clone $this->contextStack[array_key_last($this->contextStack)];
        }
        $providerContext = $this->buildProviderContextOfSignedInAccount();
        $audience = $this->resolveAudience($providerContext);
        if (!DBEntity::getApplyRightsRestrictions()) {
            return DriveCallContext::forSystem(static::DEFAULT_SYSTEM_JOB, $audience);
        }
        $providerContext->mode = DriveCallContext::MODE_USER;
        $providerContext->audience = $audience;
        $providerContext->onBehalfOfPrincipalKey = $this->onBehalfOfPrincipalKey ?? $providerContext->onBehalfOfPrincipalKey;
        return $providerContext;
    }

    /**
     * Whether an error answer of this request may name the drive service's internals (its release, the service's
     * status, node ids in its sentences): only for an administrator of the host in the INTERNAL audience, and for a
     * run without a signed-in person (a command or worker, whose output goes to the logs). A partner (SHARED), a
     * person of a client API and anyone else get the cleaned sentence; the logs keep everything (the exception's message).
     */
    public function mayExposeServiceInternals(): bool
    {
        $authAccount = AuthService::instance()->getAccount();
        if ($authAccount === null) {
            return PHP_SAPI === 'cli';
        }
        $providerContext = $this->buildProviderContextOfSignedInAccount();
        if ($this->resolveAudience($providerContext) !== DriveCallContext::AUDIENCE_INTERNAL) {
            return false;
        }
        $driveCallContextProvider = $this->getDriveCallContextProvider();
        if ($driveCallContextProvider instanceof DriveCallContextProviderService) {
            return $driveCallContextProvider->maySeeServiceInternals($authAccount);
        }
        return $providerContext->unrestrictedRights !== [];
    }

    /** The provider's USER context of the signed-in account (null account: nobody, no grants) */
    public function buildProviderContextOfSignedInAccount(): DriveCallContext
    {
        return $this->getDriveCallContextProvider()->buildCallContext(AuthService::instance()->getAccount());
    }

    /**
     * The audience of a call outside a stacked context: SHARED when the provider bound the account to it (a partner
     * login: no mount, controller or job may lift the audience's write lock), else the mount's, else INTERNAL
     */
    protected function resolveAudience(DriveCallContext $providerContext): string
    {
        if ($providerContext->audience === DriveCallContext::AUDIENCE_SHARED) {
            return DriveCallContext::AUDIENCE_SHARED;
        }
        return $this->audienceStack !== [] ? $this->audienceStack[array_key_last($this->audienceStack)] : DriveCallContext::AUDIENCE_INTERNAL;
    }

    /**
     * Runs `$callback` with every drive call in SYSTEM mode as `system:<job>` (e.g. `files-purge`,
     * `browser-sink`). Use only where the host's code switched the rights off in 0.9.
     * `$arguments` go to the callback, so a caller passes a method (`$this->seedLibrary(...)`) instead of a closure.
     *
     * @template T
     * @param callable(mixed ...): T $callback
     * @return T
     */
    public function runAsSystem(string $job, callable $callback, mixed ...$arguments): mixed
    {
        return $this->runWithContext(DriveCallContext::forSystem($job, $this->getCurrentAudience()), $callback, ...$arguments);
    }

    /**
     * Runs `$callback` with every drive call under exactly `$driveCallContext` (an operator's context built by the
     * host, e.g. the sandbox's `runAsOperator`, or a test). The innermost of nested `runWithContext()` / `runAsSystem()` wins.
     * `$arguments` go to the callback.
     *
     * @template T
     * @param callable(mixed ...): T $callback
     * @return T
     */
    public function runWithContext(DriveCallContext $driveCallContext, callable $callback, mixed ...$arguments): mixed
    {
        $this->contextStack[] = $driveCallContext;
        try {
            return $callback(...$arguments);
        } finally {
            array_pop($this->contextStack);
        }
    }

    /**
     * Runs `$callback` with the audience given (SHARED for the partner mount of the controller trait); `$arguments`
     * go to the callback
     *
     * @template T
     * @param callable(mixed ...): T $callback
     * @return T
     */
    public function runWithAudience(string $audience, callable $callback, mixed ...$arguments): mixed
    {
        $this->audienceStack[] = $audience;
        try {
            return $callback(...$arguments);
        } finally {
            array_pop($this->audienceStack);
        }
    }

    public function getCurrentAudience(): string
    {
        if ($this->contextStack !== []) {
            return $this->contextStack[array_key_last($this->contextStack)]->audience;
        }
        return $this->resolveAudience($this->buildProviderContextOfSignedInAccount());
    }

    /** Sets the audience of the rest of the request (the controller trait at its entry; reset clears it) */
    public function setCurrentAudience(string $audience): void
    {
        $this->audienceStack = [$audience];
    }

    public function isSystemCall(): bool
    {
        if ($this->contextStack !== []) {
            return $this->contextStack[array_key_last($this->contextStack)]->isSystem();
        }
        return !DBEntity::getApplyRightsRestrictions();
    }

    /**
     * The principal the current call acts for: what the host set with {@see self::setOnBehalfOfPrincipalKey()} (the
     * operator behind an agent), else the stacked context's, else the provider's (a staff member impersonating a
     * partner acts on behalf of the partner). A host may override this service at the same path for its own rule.
     */
    public function findOnBehalfOfPrincipalKey(): ?string
    {
        if ($this->onBehalfOfPrincipalKey !== null) {
            return $this->onBehalfOfPrincipalKey;
        }
        if ($this->contextStack !== []) {
            return $this->contextStack[array_key_last($this->contextStack)]->onBehalfOfPrincipalKey;
        }
        return $this->buildProviderContextOfSignedInAccount()->onBehalfOfPrincipalKey;
    }

    public function setOnBehalfOfPrincipalKey(?string $onBehalfOfPrincipalKey): void
    {
        $this->onBehalfOfPrincipalKey = $onBehalfOfPrincipalKey;
    }

    /**
     * The principal key of the acting principal: the stacked context's, else the provider's (a staff member while it
     * impersonates), else the signed-in account's; null without one
     */
    public function findActingPrincipalKey(): ?string
    {
        if ($this->contextStack !== []) {
            return $this->contextStack[array_key_last($this->contextStack)]->principalKey;
        }
        $providerPrincipalKey = $this->buildProviderContextOfSignedInAccount()->principalKey;
        if ($providerPrincipalKey !== '' && $providerPrincipalKey !== DriveCallContext::ANONYMOUS_PRINCIPAL_KEY) {
            return $providerPrincipalKey;
        }
        $authAccount = AuthService::instance()->getAccount();
        return $authAccount !== null && isset($authAccount->id) ? DriveCallContext::principalKeyOfAccount((int)$authAccount->id) : null;
    }

    /** A new worker job: no stacked system job, audience or on-behalf principal survives */
    public function reset(): void
    {
        $this->contextStack = [];
        $this->audienceStack = [];
        $this->onBehalfOfPrincipalKey = null;
    }

    public function getDriveCallContextProvider(): DriveCallContextProvider
    {
        /** @var DriveCallContextProvider $driveCallContextProvider */
        $driveCallContextProvider = DDDService::instance()->getService(DriveCallContextProviderService::class);
        return $driveCallContextProvider;
    }

    /** The contexts, audiences and the operator behind an agent of the previous scope: forgotten on a scope switch */
    public function resetStateForScopeChange(): void
    {
        $this->reset();
    }

    /** A new worker job starts without a context, audience or operator of the previous job */
    public function resetWorkerStateForNewJob(): void
    {
        $this->reset();
    }
}
