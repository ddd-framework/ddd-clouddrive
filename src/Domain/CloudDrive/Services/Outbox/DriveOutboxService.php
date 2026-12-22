<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Outbox;

use DDD\Domain\Base\Services\EntitiesService;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveScopeGrant;
use DDD\Domain\CloudDrive\Entities\Outbox\DriveOutboxEntries;
use DDD\Domain\CloudDrive\Entities\Outbox\DriveOutboxEntry;
use DDD\Domain\CloudDrive\Entities\Outbox\DriveOutboxSendResult;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceConflictException;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceProtocolException;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceUnavailableException;
use DDD\Domain\CloudDrive\Exceptions\DriveTenantUnavailableException;
use DDD\Domain\CloudDrive\Services\DriveCallContextsService;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Exceptions\Exception;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\IssuesLogService;
use Psr\Log\LogLevel;
use Throwable;

/**
 * The host outbox ("Host outbox" in the service API (docs/api.md of mgamadeus/ddd-clouddrive-server)): what the host must tell the drive service after a change
 * of its own is written as a {@see DriveOutboxEntry} in the host's transaction together with that change, with its
 * operation key fixed at enqueue; {@see sendDueEntries()} (command `app:clouddrive:outbox:send`, cron or loop) sends
 * it with that SAME key until the service took it — a call that arrived before is replayed by the service
 * (`X-Drive-Operation-Replayed`), never done twice. A failure waits with an exponential backoff
 * ({@see calculateRetryDelaySeconds()}); after {@see GIVE_UP_AFTER_SECONDS} (24 h, the contract's limit; the service
 * keeps an operation 7 days) or at once on a refusal that a retry cannot change (a 4xx other than 401, 408, 409
 * `OPERATION_IN_PROGRESS`, 425 and 429, {@see isRetryable()}) the entry is given up and reported to the host's issue log.
 * A multi-tenant service's 503 `TENANT_UNAVAILABLE` ({@see DriveTenantUnavailableException}) ends the run after that
 * entry: the entry waits for its backoff or the service's `Retry-After` (the longer), the other due entries stay due and
 * the next run sends one of them first (one call per run while the tenant is out, no burst).
 *
 * Users: revoke of a connected drive (K8 with the expected key, {@see enqueueSpaceEraseOfKey()}), the end of a scratch
 * drive (K8, {@see enqueueSpaceErase()}), host events written inside a host transaction
 * (C15, {@see enqueueHostEvent()}), scope keys after an anchor moved (K3, {@see enqueueScopeKeys()}), the finalize of
 * an asynchronous transfer after the feed consumer re-linked (H4, {@see enqueueTransferFinalize()}).
 *
 * Entries of the same path go in the order they were written: one waits while an older one of its path is pending.
 * No `lastError` carries a URL or a query ({@see buildLastError()}).
 *
 * The row access is in {@see findDueEntries()}, {@see hasOlderPendingEntryOfPath()},
 * {@see findPendingEntryByOperationKey()} and {@see storeEntry()}; a test replaces them with an in-memory store.
 *
 * @method DriveOutboxEntry|null find(int|string|null $entityId, bool $useEntityRegistrCache = true)
 * @method DriveOutboxEntries findAll(?int $offset = null, $limit = null, bool $useEntityRegistrCache = true)
 */
class DriveOutboxService extends EntitiesService
{
    public const string DEFAULT_ENTITY_CLASS = DriveOutboxEntry::class;

    /** @var int After this long since enqueue an entry is given up (24 h) */
    public const int GIVE_UP_AFTER_SECONDS = 86400;

    /** @var int The wait after the first failure; doubled per further failure */
    public const int RETRY_BASE_SECONDS = 15;

    /** @var int The longest wait between two attempts */
    public const int RETRY_MAX_SECONDS = 1800;

    /** @var int Entries one run sends at most */
    public const int MAX_ENTRIES_PER_RUN = 200;

    public const string SYSTEM_JOB = 'outbox';

    /** @var string Reason codes of a 409 that a later attempt may get past */
    public const array RETRYABLE_CONFLICT_REASONS = ['OPERATION_IN_PROGRESS'];

    /**
     * @var int[] The 4xx a later attempt may get past (the host's credential or context key refused, which a fix of
     *     the host's configuration or a finished key rotation ends within the 24 h; a body too slow, a conflict of a
     *     running operation, too early, a rate or admission refusal); every other 4xx (403, 411, 413, 415, …) gives
     *     the entry up at once
     */
    public const array RETRYABLE_CLIENT_ERROR_STATUSES = [401, 408, 409, 425, 429];

    /**
     * Writes one call into the outbox (call it inside the host transaction of the change it belongs to). The context
     * is the current one unless given; the operation key a new one unless given. An entry of the same key that is still
     * pending is answered as it is (enqueue is idempotent by key).
     *
     * @param array<string, mixed>|null $body
     */
    public function enqueue(string $method, string $path, ?array $body = null, ?string $operationKey = null, ?DriveCallContext $driveCallContext = null): DriveOutboxEntry
    {
        $operationKey ??= $this->getDriveServiceClient()->newOperationKey('outbox:' . strtolower($method) . ':' . trim(str_replace('/', '.', $path), '.'));
        $pendingEntry = $this->findPendingEntryByOperationKey($operationKey);
        if ($pendingEntry !== null) {
            return $pendingEntry;
        }
        $driveCallContext ??= $this->getDriveCallContextsService()->buildCurrentCallContext();
        $driveOutboxEntry = DriveOutboxEntry::newInstance();
        $driveOutboxEntry->method = strtoupper($method);
        $driveOutboxEntry->path = $path;
        $driveOutboxEntry->body = $body !== null ? (string)json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null;
        $driveOutboxEntry->operationKey = $operationKey;
        $driveOutboxEntry->contextMode = $driveCallContext->mode;
        $driveOutboxEntry->principalKey = $driveCallContext->principalKey;
        $driveOutboxEntry->contextClaims = (string)json_encode($driveCallContext->toClaims(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $driveOutboxEntry->attempts = 0;
        $driveOutboxEntry->state = DriveOutboxEntry::STATE_PENDING;
        $driveOutboxEntry->createdAt = DateTime::fromTimestamp($this->getCurrentTimestamp());
        $driveOutboxEntry->nextAttemptAt = $driveOutboxEntry->createdAt;
        return $this->storeEntry($driveOutboxEntry);
    }

    /** K8 of a space (the end of a scratch drive; a revoke names the key: {@see enqueueSpaceEraseOfKey()}), SYSTEM, one key per space */
    public function enqueueSpaceErase(int $driveSpaceId, string $job = self::SYSTEM_JOB): DriveOutboxEntry
    {
        return $this->enqueue('POST', '/system/spaces/' . $driveSpaceId . '/erase', null, 'outbox-erase-space-' . $driveSpaceId, DriveCallContext::forSystem($job));
    }

    /**
     * K8 with the key the space must carry (`expectedSpaceKey`): a drive service that holds another space under the id
     * (its ids were given anew) refuses the erase instead of erasing that space; an older service ignores the field
     */
    public function enqueueSpaceEraseOfKey(int $driveSpaceId, string $expectedSpaceKey, string $job = self::SYSTEM_JOB): DriveOutboxEntry
    {
        return $this->enqueue(
            'POST',
            '/system/spaces/' . $driveSpaceId . '/erase',
            ['expectedSpaceKey' => $expectedSpaceKey],
            'outbox-erase-space-' . $driveSpaceId,
            DriveCallContext::forSystem($job)
        );
    }

    /**
     * C15: a host event on a node, under the caller's context (the READ right on the node's space is checked when it
     * is sent; the grants are those of the moment of the change)
     */
    public function enqueueHostEvent(int $driveNodeId, string $eventType, ?string $detail = null, ?DriveCallContext $driveCallContext = null): DriveOutboxEntry
    {
        return $this->enqueue('POST', '/nodes/' . $driveNodeId . '/hostEvents', ['eventType' => $eventType, 'detail' => $detail], null, $driveCallContext);
    }

    /**
     * K3: the scope keys of a space after its anchor moved (replaces the set), SYSTEM
     *
     * @param string[] $scopeKeys
     */
    public function enqueueScopeKeys(int $driveSpaceId, array $scopeKeys, string $job = self::SYSTEM_JOB): DriveOutboxEntry
    {
        return $this->enqueue('PUT', '/system/spaces/' . $driveSpaceId . '/scopeKeys', ['scopeKeys' => array_values(array_unique($scopeKeys))], null, DriveCallContext::forSystem($job));
    }

    /** H4: the second step of a transfer (the source nodes are purged), SYSTEM, one key per transfer */
    public function enqueueTransferFinalize(int $driveTransferId, string $job = self::SYSTEM_JOB): DriveOutboxEntry
    {
        return $this->enqueue('POST', '/transfers/' . $driveTransferId . '/finalize', null, 'outbox-transfer-finalize-' . $driveTransferId, DriveCallContext::forSystem($job));
    }

    /**
     * Sends every entry whose next attempt is due, oldest first, at most `$limit`. Entries of one resource (the same
     * path: the host events of one node, the calls on one space) keep their order: an entry waits while an older
     * entry of its path is still pending (a retry of it waits for its backoff), so UNLINKED never overtakes LINKED.
     * `$heartbeat` runs after every entry (the command refreshes its lock there); when it answers false the run stops.
     *
     * @param (callable(): bool)|null $heartbeat
     */
    public function sendDueEntries(?int $limit = null, ?callable $heartbeat = null): DriveOutboxSendResult
    {
        $driveOutboxSendResult = new DriveOutboxSendResult();
        /** @var array<string, true> $waitingPaths paths with an unsent older entry in this run */
        $waitingPaths = [];
        foreach ($this->findDueEntries(max(1, min(static::MAX_ENTRIES_PER_RUN, $limit ?? static::MAX_ENTRIES_PER_RUN)))->getElements() as $driveOutboxEntry) {
            $path = (string)$driveOutboxEntry->path;
            if (isset($waitingPaths[$path]) || $this->hasOlderPendingEntryOfPath($path, (int)$driveOutboxEntry->id)) {
                $waitingPaths[$path] = true;
                $driveOutboxSendResult->heldBackCount++;
                continue;
            }
            $this->sendEntry($driveOutboxEntry, $driveOutboxSendResult);
            if ($driveOutboxSendResult->isTenantUnavailable) {
                // 503 TENANT_UNAVAILABLE: every other entry would get the same answer; the next run tries again
                break;
            }
            if ($driveOutboxEntry->isPending()) {
                $waitingPaths[$path] = true;
            }
            if ($heartbeat !== null && $heartbeat() === false) {
                $driveOutboxSendResult->isLockLost = true;
                break;
            }
        }
        return $driveOutboxSendResult;
    }

    /**
     * One attempt of one entry: SENT when the service took it (or replayed it), else the next attempt after the
     * backoff, or GAVE_UP (and reported) after 24 h or on a refusal for good. One entry never stops the run.
     */
    public function sendEntry(DriveOutboxEntry $driveOutboxEntry, DriveOutboxSendResult $driveOutboxSendResult): void
    {
        if (!$driveOutboxEntry->isPending()) {
            return;
        }
        $nowTimestamp = $this->getCurrentTimestamp();
        $driveOutboxEntry->attempts = (int)$driveOutboxEntry->attempts + 1;
        try {
            $body = $driveOutboxEntry->body !== null ? json_decode($driveOutboxEntry->body, true, 64, JSON_THROW_ON_ERROR) : null;
            $driveServiceResponse = $this->getDriveCallContextsService()->runWithContext(
                static::buildContextOfClaims((string)$driveOutboxEntry->contextClaims),
                $this->getDriveServiceClient()->requestJson(...),
                (string)$driveOutboxEntry->method,
                (string)$driveOutboxEntry->path,
                [],
                $body,
                (string)$driveOutboxEntry->operationKey
            );
        } catch (Throwable $throwable) {
            $driveOutboxEntry->lastError = static::buildLastError($throwable);
            if (!static::isRetryable($throwable) || $this->isOverdue($driveOutboxEntry, $nowTimestamp)) {
                $driveOutboxEntry->state = DriveOutboxEntry::STATE_GAVE_UP;
                $this->storeEntry($driveOutboxEntry);
                $this->reportGivenUpEntry($driveOutboxEntry, $throwable);
                $driveOutboxSendResult->gaveUpCount++;
                return;
            }
            $retryDelaySeconds = static::calculateRetryDelaySeconds((int)$driveOutboxEntry->attempts);
            if ($throwable instanceof DriveTenantUnavailableException) {
                // the whole tenant is out at the service: wait at least as long as it asks, and send nothing more this run
                $retryDelaySeconds = max($retryDelaySeconds, min(static::RETRY_MAX_SECONDS, (int)($throwable->retryAfterSeconds ?? 0)));
                $driveOutboxSendResult->isTenantUnavailable = true;
            }
            $driveOutboxEntry->nextAttemptAt = DateTime::fromTimestamp($nowTimestamp + $retryDelaySeconds);
            $this->storeEntry($driveOutboxEntry);
            $driveOutboxSendResult->retryCount++;
            return;
        }
        $driveOutboxEntry->state = DriveOutboxEntry::STATE_SENT;
        $driveOutboxEntry->sentAt = DateTime::fromTimestamp($nowTimestamp);
        $this->storeEntry($driveOutboxEntry);
        $driveOutboxSendResult->sentCount++;
        if ($driveServiceResponse->isReplayed()) {
            $driveOutboxSendResult->replayedCount++;
        }
    }

    /** The stored error of a failed attempt: class and message, without URLs or queries (a token URL holds its token there), at most 1024 chars */
    public static function buildLastError(Throwable $throwable): string
    {
        return mb_substr(DriveServiceClient::removeUrlsFromMessage($throwable::class . ': ' . $throwable->getMessage()), 0, 1024);
    }

    /** The wait before attempt `$attempts + 1`: 15 s, 30 s, 60 s, … at most 30 min */
    public static function calculateRetryDelaySeconds(int $attempts): int
    {
        $exponent = max(0, min(20, $attempts - 1));
        return min(static::RETRY_MAX_SECONDS, static::RETRY_BASE_SECONDS * (2 ** $exponent));
    }

    /** Whether the 24 h since the entry was enqueued are over */
    public function isOverdue(DriveOutboxEntry $driveOutboxEntry, int $nowTimestamp): bool
    {
        $createdTimestamp = $driveOutboxEntry->createdAt?->getTimestamp() ?? $nowTimestamp;
        return $nowTimestamp - $createdTimestamp >= static::GIVE_UP_AFTER_SECONDS;
    }

    /**
     * A failure a later attempt may get past: the service unreachable or unavailable (5xx), a refusal of its web gateway
     * (429, 408), the host's credential refused (401: a configuration fix or a key rotation ends it, so a revoke's erase
     * is not lost to it; the same for a 403 `TRANSFER_CREDENTIAL`, the host given the broker's credential), an unknown route or method (host and service of different releases during a rollout), an
     * operation of the same key still running. Every other answer stays the same however often it is sent: a 4xx outside
     * {@see self::RETRYABLE_CLIENT_ERROR_STATUSES} (400, 403, 404, 411, 413, 415, …), a 409 of another reason (a key
     * mismatch).
     */
    public static function isRetryable(Throwable $throwable): bool
    {
        if ($throwable instanceof DriveServiceProtocolException) {
            // a protocol refusal (unknown route, 405) is a release skew between host and service: a rollout ends it
            return true;
        }
        if ($throwable instanceof DriveServiceConflictException) {
            return in_array($throwable->reasonCode, static::RETRYABLE_CONFLICT_REASONS, true);
        }
        if ($throwable instanceof DriveServiceUnavailableException) {
            if (DriveServiceClient::isTransferCredentialAnswer((int)($throwable->serviceStatus ?? 0), $throwable->reasonCode)) {
                // a configuration error of the host like a 401: fixing the credential ends it, the entry (an erase) waits
                return true;
            }
            // 0 (no answer), 5xx, 401, 408, 425, 429; a 411 or 415 comes as this exception too but never changes by itself
            return !static::isPermanentClientErrorStatus((int)($throwable->serviceStatus ?? 0));
        }
        return !$throwable instanceof Exception;
    }

    /** Whether a status is a 4xx that no later attempt changes (every 4xx outside {@see self::RETRYABLE_CLIENT_ERROR_STATUSES}) */
    public static function isPermanentClientErrorStatus(int $statusCode): bool
    {
        return $statusCode >= 400 && $statusCode < 500 && !in_array($statusCode, static::RETRYABLE_CLIENT_ERROR_STATUSES, true);
    }

    /** The call context of an entry, rebuilt from the claims stored at enqueue */
    public static function buildContextOfClaims(string $contextClaims): DriveCallContext
    {
        $claims = json_decode($contextClaims !== '' ? $contextClaims : '{}', true, 64, JSON_THROW_ON_ERROR);
        $driveCallContext = new DriveCallContext();
        $driveCallContext->mode = ($claims['mode'] ?? null) === DriveCallContext::MODE_SYSTEM ? DriveCallContext::MODE_SYSTEM : DriveCallContext::MODE_USER;
        $driveCallContext->principalKey = is_string($claims['principalKey'] ?? null) ? $claims['principalKey'] : 'anonymous';
        $driveCallContext->onBehalfOfPrincipalKey = is_string($claims['onBehalfOfPrincipalKey'] ?? null) ? $claims['onBehalfOfPrincipalKey'] : null;
        $driveCallContext->audience = is_string($claims['audience'] ?? null) ? $claims['audience'] : DriveCallContext::AUDIENCE_INTERNAL;
        $driveCallContext->unrestrictedRights = array_values(array_filter((array)($claims['unrestrictedRights'] ?? []), 'is_string'));
        foreach ((array)($claims['scopeGrants'] ?? []) as $grantClaim) {
            if (!is_array($grantClaim)) {
                continue;
            }
            $driveScopeGrant = DriveScopeGrant::create(
                array_values(array_filter((array)($grantClaim['scopeKeys'] ?? []), 'is_string')),
                array_values(array_filter((array)($grantClaim['rights'] ?? []), 'is_string'))
            );
            $driveCallContext->scopeGrants->add($driveScopeGrant);
        }
        return $driveCallContext;
    }

    /** Reports a given-up entry to the host's issue log (operation key, call, attempts, last error) */
    protected function reportGivenUpEntry(DriveOutboxEntry $driveOutboxEntry, Throwable $lastThrowable): void
    {
        /** @var IssuesLogService $issuesLogService */
        $issuesLogService = DDDService::instance()->getService(IssuesLogService::class);
        $exceptionDetails = null;
        $issuesLogService->logThrowable(
            new InternalErrorException(sprintf(
                'Drive outbox gave up %s %s (operation key %s) after %d attempts: %s',
                (string)$driveOutboxEntry->method,
                (string)$driveOutboxEntry->path,
                (string)$driveOutboxEntry->operationKey,
                (int)$driveOutboxEntry->attempts,
                (string)$driveOutboxEntry->lastError
            ), $exceptionDetails, $lastThrowable),
            LogLevel::ERROR,
            [
                'operationKey' => $driveOutboxEntry->operationKey,
                'method' => $driveOutboxEntry->method,
                'path' => $driveOutboxEntry->path,
                'principalKey' => $driveOutboxEntry->principalKey,
                'attempts' => $driveOutboxEntry->attempts,
                'createdAt' => (string)$driveOutboxEntry->createdAt,
                'serviceRelease' => DriveServiceClient::findServiceReleaseOfThrowable($lastThrowable),
            ],
            false,
            IssuesLogService::LOG_MESSAGE_SECTION_CLI
        );
    }

    /** The pending entries whose next attempt is due, oldest first */
    protected function findDueEntries(int $limit): DriveOutboxEntries
    {
        $repository = DriveOutboxEntries::getRepoClassInstance();
        $alias = $repository::getBaseModelAlias();
        $queryBuilder = $repository::createQueryBuilder(true);
        $queryBuilder->andWhere("{$alias}.state = :state")->setParameter('state', DriveOutboxEntry::STATE_PENDING)
            ->andWhere("{$alias}.nextAttemptAt <= :now")->setParameter('now', DateTime::fromTimestamp($this->getCurrentTimestamp())->format('Y-m-d H:i:s'))
            ->orderBy("{$alias}.id", 'ASC')->setMaxResults($limit);
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            $driveOutboxEntries = $repository->find($queryBuilder, false);
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        return $driveOutboxEntries instanceof DriveOutboxEntries ? $driveOutboxEntries : DriveOutboxEntries::newInstance();
    }

    /** Whether a pending entry of the same path, written before this one (a lower id), has not been sent yet */
    protected function hasOlderPendingEntryOfPath(string $path, int $driveOutboxEntryId): bool
    {
        $repository = DriveOutboxEntries::getRepoClassInstance();
        $alias = $repository::getBaseModelAlias();
        $queryBuilder = $repository::createQueryBuilder(true);
        $queryBuilder->andWhere("{$alias}.path = :path")->setParameter('path', $path)
            ->andWhere("{$alias}.state = :state")->setParameter('state', DriveOutboxEntry::STATE_PENDING)
            ->andWhere("{$alias}.id < :driveOutboxEntryId")->setParameter('driveOutboxEntryId', $driveOutboxEntryId)
            ->setMaxResults(1);
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            $driveOutboxEntries = $repository->find($queryBuilder, false);
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        return $driveOutboxEntries?->first() instanceof DriveOutboxEntry;
    }

    protected function findPendingEntryByOperationKey(string $operationKey): ?DriveOutboxEntry
    {
        $repository = DriveOutboxEntries::getRepoClassInstance();
        $alias = $repository::getBaseModelAlias();
        $queryBuilder = $repository::createQueryBuilder(true);
        $queryBuilder->andWhere("{$alias}.operationKey = :operationKey")->setParameter('operationKey', $operationKey)
            ->andWhere("{$alias}.state = :state")->setParameter('state', DriveOutboxEntry::STATE_PENDING)->setMaxResults(1);
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            $driveOutboxEntries = $repository->find($queryBuilder, false);
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        $driveOutboxEntry = $driveOutboxEntries?->first();
        return $driveOutboxEntry instanceof DriveOutboxEntry ? $driveOutboxEntry : null;
    }

    protected function storeEntry(DriveOutboxEntry $driveOutboxEntry): DriveOutboxEntry
    {
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            /** @var DriveOutboxEntry $storedEntry */
            $storedEntry = $driveOutboxEntry->update();
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        return $storedEntry;
    }

    /** Now, in seconds (a test moves it) */
    protected function getCurrentTimestamp(): int
    {
        return time();
    }

    protected function getDriveServiceClient(): DriveServiceClient
    {
        /** @var DriveServiceClient $driveServiceClient */
        $driveServiceClient = DDDService::instance()->getService(DriveServiceClient::class);
        return $driveServiceClient;
    }

    protected function getDriveCallContextsService(): DriveCallContextsService
    {
        /** @var DriveCallContextsService $driveCallContextsService */
        $driveCallContextsService = DDDService::instance()->getService(DriveCallContextsService::class);
        return $driveCallContextsService;
    }
}
