<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Concurrency\Fakes;

use DDD\Infrastructure\Cache\Cache;
use LogicException;
use Symfony\Component\Cache\Adapter\PhpFilesAdapter;

/**
 * Locks shared by several processes, with the semantics of Core's Redis locks (acquire when free or expired, release
 * only with the owner's token), kept as files of one directory under `flock`
 */
class ProcessSharedLockCache extends Cache
{
    public function __construct(public string $directory)
    {
        parent::__construct([]);
    }

    public function getCacheAdapter(): PhpFilesAdapter
    {
        throw new LogicException('The process-shared lock cache keeps no entries.');
    }

    public function canHoldLocks(): bool
    {
        return true;
    }

    public function acquireLock(string $key, int $ttlSeconds): ?string
    {
        return $this->withLockedFile($key, static function (string $content) use ($ttlSeconds): array {
            [$token, $expiresAt] = array_pad(explode(' ', $content), 2, '0');
            if ($token !== '' && (float)$expiresAt > microtime(true)) {
                return [$content, null];
            }
            $newToken = bin2hex(random_bytes(8));
            return [$newToken . ' ' . (microtime(true) + $ttlSeconds), $newToken];
        });
    }

    public function refreshLock(string $key, string $token, int $ttlSeconds): bool
    {
        return $this->withLockedFile($key, static function (string $content) use ($token, $ttlSeconds): array {
            return str_starts_with($content, $token . ' ') ? [$token . ' ' . (microtime(true) + $ttlSeconds), true] : [$content, false];
        });
    }

    public function releaseLock(string $key, string $token): bool
    {
        return $this->withLockedFile($key, static function (string $content) use ($token): array {
            return str_starts_with($content, $token . ' ') ? ['', true] : [$content, false];
        });
    }

    /**
     * @param callable(string): array{0: string, 1: mixed} $change the new content and the answer
     */
    protected function withLockedFile(string $key, callable $change): mixed
    {
        $fileHandle = fopen($this->directory . '/' . sha1($key), 'c+');
        flock($fileHandle, LOCK_EX);
        try {
            $content = trim((string)stream_get_contents($fileHandle));
            [$newContent, $answer] = $change($content);
            ftruncate($fileHandle, 0);
            rewind($fileHandle);
            fwrite($fileHandle, $newContent);
            fflush($fileHandle);
            return $answer;
        } finally {
            flock($fileHandle, LOCK_UN);
            fclose($fileHandle);
        }
    }
}
