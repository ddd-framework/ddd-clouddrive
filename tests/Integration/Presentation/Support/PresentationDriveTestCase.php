<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Integration\Presentation\Support;

use DDD\DDDBundle;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Entities\StaticRegistry;
use DDD\Infrastructure\Libs\Config;
use DDD\Domain\CloudDrive\Services\DriveNodesService;
use DDD\Domain\CloudDrive\Services\DriveSpacesService;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveScopeGrant;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\DriveActorNamesService;
use DDD\Domain\CloudDrive\Services\DriveContentTokensService;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient;
use DDD\Infrastructure\Services\DDDService;
use DDD\Presentation\Api\Admin\CloudDrive\CloudDriveControllerTrait;
use DDD\Tests\CloudDrive\Integration\Support\DriveServerTestCase;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\Request;

/**
 * The host routes of the controller traits against the real drive server: a controller that uses the trait, a space
 * per test with a scope key the caller is granted, names without an account table, the host's own token secret.
 */
abstract class PresentationDriveTestCase extends DriveServerTestCase
{
    public const string CONTENT_TOKEN_SECRET = 'presentation-test-host-secret-0123456789';

    public const array ALL_RIGHTS = [DriveScopeGrant::RIGHT_READ, DriveScopeGrant::RIGHT_WRITE, DriveScopeGrant::RIGHT_MANAGE];

    /** @var string[] Package services a host checkout overrides at the same path: the package's own class here */
    public const array PACKAGE_SERVICE_CLASSES = [DriveActorNamesService::class, DriveSpacesService::class, DriveNodesService::class];

    protected object $controller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->controller = new class {
            use CloudDriveControllerTrait;
        };
        static::getDriveContentTokensService()->setSecret(self::CONTENT_TOKEN_SECRET);
        foreach (self::PACKAGE_SERVICE_CLASSES as $serviceClass) {
            StaticRegistry::$frameworkToAppClassNames[$serviceClass] = $serviceClass;
        }
        // entities read the default repository type from the environment, which the package's suite does not set
        if (!Config::getEnv('LAZYLOAD_DEFAULT_REPO_TYPE')) {
            LazyLoadRepo::setDafaultRepoType(LazyLoadRepo::DB);
        }
        // the package knows no account table: names are "Account <id>"
        static::replaceService(DriveActorNamesService::class, new class extends DriveActorNamesService {
            public function findAccountDisplayNames(array $accountIds): array
            {
                $accountDisplayNames = [];
                foreach ($accountIds as $accountId) {
                    $accountDisplayNames[(int)$accountId] = 'Account ' . (int)$accountId;
                }
                return $accountDisplayNames;
            }
        });
    }

    protected function tearDown(): void
    {
        static::replaceService(DriveActorNamesService::class, null);
        static::getDriveContentTokensService()->setSecret(null);
        foreach (self::PACKAGE_SERVICE_CLASSES as $serviceClass) {
            unset(StaticRegistry::$frameworkToAppClassNames[$serviceClass]);
        }
        parent::tearDown();
    }

    public static function getDriveContentTokensService(): DriveContentTokensService
    {
        /** @var DriveContentTokensService $driveContentTokensService */
        $driveContentTokensService = DDDService::instance()->getService(DriveContentTokensService::class);
        return $driveContentTokensService;
    }

    /** Puts a service into the suite's container (null = back to the class the container builds itself) */
    public static function replaceService(string $serviceClass, ?object $service): void
    {
        $container = (new ReflectionProperty(DDDBundle::class, 'defaultContainer'))->getValue();
        $testInstancesProperty = new ReflectionProperty($container, 'testInstances');
        $testInstances = $testInstancesProperty->getValue($container);
        if ($service === null) {
            unset($testInstances[$serviceClass]);
        } else {
            $testInstances[$serviceClass] = $service;
        }
        $testInstancesProperty->setValue($container, $testInstances);
    }

    /**
     * A fresh space (SYSTEM, K1) with the scope key `scope:<key>`
     *
     * @return array{0: int, 1: string, 2: int} space id, scope key, root node id
     */
    protected function createSpace(string $title = 'Presentation'): array
    {
        $spaceKey = static::uniqueKey('presentation');
        $scopeKey = 'scope:' . $spaceKey;
        $driveServiceResponse = $this->asSystem(fn() => static::getDriveServiceClient()->requestJson('PUT', '/system/spaces/keys/' . rawurlencode($spaceKey), [], [
            'spaceKind' => 'default', 'audience' => 'INTERNAL', 'title' => $title . ' ' . $spaceKey, 'scopeKeys' => [$scopeKey],
        ], DriveServiceClient::OPERATION_KEY_AUTO));
        /** @var DriveSpace $driveSpace */
        $driveSpace = $driveServiceResponse->hydrate('driveSpace', DriveSpace::class);
        return [(int)$driveSpace->id, $scopeKey, (int)$driveSpace->rootNodeId];
    }

    /**
     * Runs `$callback` as `account:7` with every right on `$scopeKey`
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    protected function asOwner(string $scopeKey, callable $callback, string $principalKey = 'account:7'): mixed
    {
        return $this->asUser($principalKey, [$scopeKey], self::ALL_RIGHTS, $callback);
    }

    /** A PUT of bytes as the browser sends it to the host */
    protected static function buildBytesRequest(string $bytes, array $headers = []): Request
    {
        $server = ['CONTENT_TYPE' => 'application/octet-stream', 'CONTENT_LENGTH' => (string)strlen($bytes)];
        foreach ($headers as $headerName => $headerValue) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $headerName))] = $headerValue;
        }
        return Request::create('/uploads', 'PUT', [], [], [], $server, $bytes);
    }
}
