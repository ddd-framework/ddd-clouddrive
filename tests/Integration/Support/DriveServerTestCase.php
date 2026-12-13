<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Integration\Support;

use DDD\DDDBundle;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveScopeGrant;
use DDD\Domain\CloudDrive\Services\DriveCallContextsService;
use DDD\Domain\CloudDrive\Services\Outbox\DriveHostTransactionsService;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient;
use DDD\Infrastructure\Services\DDDService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes\PassThroughHostTransactionsService;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Client ↔ server: the client's services against the real drive server ({@see DriveTestServer}) over HTTP. Skipped
 * without `DDD_CLOUDDRIVE_SERVER_TEST_DB=1`. Every test runs in fresh spaces (keys with a random suffix), so tests do
 * not see each other's data.
 */
abstract class DriveServerTestCase extends TestCase
{
    protected DriveTestServer $driveTestServer;

    /** @var object[]|null the container's test instances before this test put the host transaction in */
    protected ?array $baseContainerInstancesBefore = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (!DriveTestServer::isEnabled()) {
            $this->markTestSkipped('Needs the drive server and its test PostgreSQL (DDD_CLOUDDRIVE_SERVER_TEST_DB=1).');
        }
        $this->driveTestServer = DriveTestServer::get();
        // the suite has no host database: the host transaction (a transfer's re-links, the feed's page) runs through
        $container = (new ReflectionProperty(DDDBundle::class, 'defaultContainer'))->getValue();
        $testInstancesProperty = new ReflectionProperty($container, 'testInstances');
        $this->baseContainerInstancesBefore = $testInstancesProperty->getValue($container);
        $hostTransactionsService = new PassThroughHostTransactionsService();
        $testInstancesProperty->setValue($container, [
            DriveHostTransactionsService::class => $hostTransactionsService,
            DDDService::instance()->getContainerServiceClassNameForClass(DriveHostTransactionsService::class) ?? DriveHostTransactionsService::class => $hostTransactionsService,
        ] + $this->baseContainerInstancesBefore);
        static::getDriveServiceClient()->setSettings($this->driveTestServer->buildClientSettings());
        static::getDriveCallContextsService()->reset();
    }

    protected function tearDown(): void
    {
        if ($this->baseContainerInstancesBefore !== null) {
            $container = (new ReflectionProperty(DDDBundle::class, 'defaultContainer'))->getValue();
            (new ReflectionProperty($container, 'testInstances'))->setValue($container, $this->baseContainerInstancesBefore);
            $this->baseContainerInstancesBefore = null;
        }
        if (isset($this->driveTestServer)) {
            static::getDriveCallContextsService()->reset();
            static::getDriveServiceClient()->setSettings($this->driveTestServer->buildClientSettings());
            // the suite is one process: the calls counted here must not use up the budget of a later test that sets
            // its own settings (and with them the default `requestBudgetPerMinute`)
            (new ReflectionProperty(DriveServiceClient::class, 'requestCountsByRoute'))->setValue(static::getDriveServiceClient(), []);
        }
        parent::tearDown();
    }

    public static function getDriveServiceClient(): DriveServiceClient
    {
        /** @var DriveServiceClient $driveServiceClient */
        $driveServiceClient = DDDService::instance()->getService(DriveServiceClient::class);
        return $driveServiceClient;
    }

    public static function getDriveCallContextsService(): DriveCallContextsService
    {
        /** @var DriveCallContextsService $driveCallContextsService */
        $driveCallContextsService = DDDService::instance()->getService(DriveCallContextsService::class);
        return $driveCallContextsService;
    }

    /** A key unique to this test, e.g. `world:<random>:files` */
    public static function uniqueKey(string $prefix): string
    {
        return $prefix . ':' . bin2hex(random_bytes(6));
    }

    /**
     * Runs `$callback` as SYSTEM (`system:<job>`)
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function asSystem(callable $callback, string $job = 'client-test'): mixed
    {
        return static::getDriveCallContextsService()->runWithContext(DriveCallContext::forSystem($job), $callback);
    }

    /**
     * Runs `$callback` as a person with grants on the scope keys given
     *
     * @template T
     * @param string[] $scopeKeys
     * @param string[] $rights
     * @param callable(): T $callback
     * @return T
     */
    public function asUser(string $principalKey, array $scopeKeys, array $rights, callable $callback, string $audience = DriveCallContext::AUDIENCE_INTERNAL, array $unrestrictedRights = []): mixed
    {
        $driveCallContext = new DriveCallContext();
        $driveCallContext->principalKey = $principalKey;
        $driveCallContext->audience = $audience;
        $driveCallContext->unrestrictedRights = $unrestrictedRights;
        if ($scopeKeys !== []) {
            $driveScopeGrant = DriveScopeGrant::create($scopeKeys, $rights);
            $driveCallContext->scopeGrants->add($driveScopeGrant);
        }
        return static::getDriveCallContextsService()->runWithContext($driveCallContext, $callback);
    }
}
