<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Feed\Fakes;

use DDD\Infrastructure\Cache\Cache;
use LogicException;
use Symfony\Component\Cache\Adapter\PhpFilesAdapter;

/**
 * Locks in memory with the semantics of Core's Redis locks: acquire when free, refresh and release only with the
 * owner's token (compare-and-delete). Shared by several commands of one test: they compete for the same keys.
 */
class InMemoryLockCache extends Cache
{
    /** @var array<string, string> lock key => owner token */
    public array $lockTokensByKey = [];

    /** @var string[] "key token" of every release call, in order */
    public array $releaseCalls = [];

    public bool $isLockCapable = true;

    protected int $nextTokenNumber = 1;

    public function __construct()
    {
        parent::__construct([]);
    }

    /** Never called: the commands use locks only (a narrower return type than the base's union) */
    public function getCacheAdapter(): PhpFilesAdapter
    {
        throw new LogicException('The in-memory lock cache keeps no entries.');
    }

    public function canHoldLocks(): bool
    {
        return $this->isLockCapable;
    }

    public function acquireLock(string $key, int $ttlSeconds): ?string
    {
        $this->assertLockTtl($ttlSeconds);
        if (isset($this->lockTokensByKey[$key])) {
            return null;
        }
        $token = 'token-' . $this->nextTokenNumber++;
        $this->lockTokensByKey[$key] = $token;
        return $token;
    }

    public function refreshLock(string $key, string $token, int $ttlSeconds): bool
    {
        $this->assertLockTtl($ttlSeconds);
        return ($this->lockTokensByKey[$key] ?? null) === $token;
    }

    public function releaseLock(string $key, string $token): bool
    {
        $this->releaseCalls[] = $key . ' ' . $token;
        if (($this->lockTokensByKey[$key] ?? null) !== $token) {
            return false;
        }
        unset($this->lockTokensByKey[$key]);
        return true;
    }

    /** Another process takes the lock (the own one expired): a token this cache never handed to the command */
    public function takeOverLock(string $key): string
    {
        $this->lockTokensByKey[$key] = 'foreign-token';
        return 'foreign-token';
    }
}
