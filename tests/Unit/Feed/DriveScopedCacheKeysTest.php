<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Feed;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAdminService;
use DDD\Symfony\Commands\CloudDriveClient\DriveFeedConsume;
use DDD\Symfony\Commands\CloudDriveClient\DriveOutboxSend;
use DDD\Tests\CloudDrive\Unit\Feed\Fakes\EntryByEntryDriveOutboxService;
use DDD\Tests\CloudDrive\Unit\Feed\Fakes\InMemoryLockCache;
use DDD\Tests\CloudDrive\Unit\Feed\Fakes\LockedDriveOutboxSendCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The client's cache keys and locks of database data carry the active database scope: two tenant databases never
 * share a cached root path, a completion lock, the outbox sender's lock or a feed consumer's lock. Without an active
 * scope every key is byte-identical to before.
 */
class DriveScopedCacheKeysTest extends TestCase
{
    protected function tearDown(): void
    {
        EntityManagerFactory::setActiveScope(null);
    }

    /** @return string[] root path key, root ancestors key, completion lock key, outbox lock key, feed lock key */
    protected function buildAllKeys(): array
    {
        $externalDriveAdminService = new class () extends ExternalDriveAdminService {
            public function buildKeysForTest(): array
            {
                return [
                    $this->buildRootCacheKey(static::ROOT_PATH_CACHE_KEY_PREFIX, 7, 'root-item'),
                    $this->buildRootCacheKey(static::ROOT_ANCESTORS_CACHE_KEY_PREFIX, 7, 'root-item'),
                    $this->buildCompletionLockKey(42),
                ];
            }
        };
        $driveOutboxSend = new class () extends DriveOutboxSend {
            public function buildKeyForTest(): string
            {
                return $this->getSenderLockKey();
            }
        };
        $driveFeedConsume = new class () extends DriveFeedConsume {
            public static function buildKeyForTest(): string
            {
                return static::buildConsumerLockKey('default');
            }
        };
        return [...$externalDriveAdminService->buildKeysForTest(), $driveOutboxSend->buildKeyForTest(), $driveFeedConsume::buildKeyForTest()];
    }

    public function testWithoutAScopeTheKeysAreUnchanged(): void
    {
        $this->assertSame(
            [
                ExternalDriveAdminService::ROOT_PATH_CACHE_KEY_PREFIX . '7_' . sha1('root-item'),
                ExternalDriveAdminService::ROOT_ANCESTORS_CACHE_KEY_PREFIX . '7_' . sha1('root-item'),
                ExternalDriveAdminService::COMPLETION_LOCK_KEY_PREFIX . '42',
                'clouddrive_outbox_send',
                'clouddrive_feed_consume_default',
            ],
            $this->buildAllKeys()
        );
    }

    public function testTwoScopesGiveDistinctKeys(): void
    {
        $unscopedKeys = $this->buildAllKeys();
        EntityManagerFactory::setActiveScope('TENANT_A');
        $tenantAKeys = $this->buildAllKeys();
        EntityManagerFactory::setActiveScope('TENANT_B');
        $tenantBKeys = $this->buildAllKeys();
        EntityManagerFactory::setActiveScope('TENANT_B', 'g2');
        $tenantBNextGenerationKeys = $this->buildAllKeys();

        foreach (array_keys($unscopedKeys) as $keyIndex) {
            $keysOfAllScopes = [$unscopedKeys[$keyIndex], $tenantAKeys[$keyIndex], $tenantBKeys[$keyIndex], $tenantBNextGenerationKeys[$keyIndex]];
            $this->assertCount(4, array_unique($keysOfAllScopes), "key {$keyIndex}");
            $this->assertMatchesRegularExpression('/^[A-Za-z0-9_]+$/', $tenantAKeys[$keyIndex], 'no reserved characters');
        }
        $this->assertStringStartsWith('clouddrive_outbox_send_', $tenantAKeys[3]);
    }

    public function testTheSenderOfOneTenantDoesNotBlockTheSenderOfAnother(): void
    {
        $inMemoryLockCache = new InMemoryLockCache();
        EntityManagerFactory::setActiveScope('TENANT_A');
        $inMemoryLockCache->takeOverLock((new class () extends DriveOutboxSend {
            public function buildKeyForTest(): string
            {
                return $this->getSenderLockKey();
            }
        })->buildKeyForTest());

        EntityManagerFactory::setActiveScope('TENANT_B');
        $entryByEntryDriveOutboxService = new EntryByEntryDriveOutboxService();
        $exitCode = (new CommandTester(new LockedDriveOutboxSendCommand($entryByEntryDriveOutboxService, $inMemoryLockCache)))->execute([]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertSame(5, $entryByEntryDriveOutboxService->sentEntries, 'tenant B sends while tenant A holds its own lock');
    }
}
