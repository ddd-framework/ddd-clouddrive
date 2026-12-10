<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Integration\Agents\Support;

use DDD\DDDBundle;
use DDD\Domain\AI\Entities\AgentSpaces\AgentSpace;
use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Entities\Drives\AgentDriveMounts;
use DDD\Domain\AI\Entities\Drives\AgentDrivePath;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveScopeGrant;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\AI\AgentDriveServiceCallsService;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveStoreService;
use DDD\Domain\CloudDrive\Services\AI\DriveSpaceMountResolverService;
use DDD\Domain\CloudDrive\Services\DriveContentTokensService;
use DDD\Domain\CloudDrive\Services\DriveVersionsService;
use DDD\Domain\CloudDrive\Services\DriveWorkingCopiesService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Tests\CloudDrive\Integration\Support\DriveServerTestCase;
use ReflectionClass;
use ReflectionProperty;

/**
 * The agent side of the drive against the real drive server: an agent space of a random id (so its own drive key
 * `agentSpace:<id>` is new), its account acting with the provider's own-drive grant and READ on one library, the
 * agent's paths built as the agent's path resolver builds them.
 */
abstract class AgentDriveServerTestCase extends DriveServerTestCase
{
    public const array READ_WRITE = [DriveScopeGrant::RIGHT_READ, DriveScopeGrant::RIGHT_WRITE];

    protected AgentSpace $agentSpace;

    protected int $accountId;

    /** @var string The scope key of the library space of this test (READ for the agent's account) */
    protected string $libraryScopeKey;

    /** @var array<string, string[]> Further grants of the agent's account by scope key (a team space of a test) */
    protected array $extraGrants = [];

    /** @var string[] Services a test replaced in the container (put back in tearDown) */
    protected array $replacedServiceClasses = [];

    protected function setUp(): void
    {
        parent::setUp();
        static::getMountResolver()->reset();
        static::getDriveContentTokensService()->setSecret('agent-drive-test-host-secret-0123456789');
        $this->accountId = random_int(100000, 9999999);
        /** @var AgentSpace $agentSpace */
        $agentSpace = (new ReflectionClass(AgentSpace::class))->newInstanceWithoutConstructor();
        $agentSpace->id = random_int(100000, 99999999);
        $agentSpace->accountId = $this->accountId;
        $this->agentSpace = $agentSpace;
        $this->libraryScopeKey = static::uniqueKey('library');
    }

    protected function tearDown(): void
    {
        foreach ($this->replacedServiceClasses as $serviceClass) {
            static::replaceService($serviceClass, null);
        }
        static::getMountResolver()->reset();
        static::getDriveContentTokensService()->setSecret(null);
        parent::tearDown();
    }

    /** Puts a test double in place of `$serviceClass` in the container until the test ends */
    public function useService(string $serviceClass, object $service): void
    {
        static::replaceService($serviceClass, $service);
        $this->replacedServiceClasses[] = $serviceClass;
    }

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

    /** A space of kind `team` the agent's account may read, write and manage (SYSTEM K1) */
    public function createTeamSpace(array $contentsByPath = []): DriveSpace
    {
        $teamScopeKey = static::uniqueKey('team');
        $this->extraGrants[$teamScopeKey] = [DriveScopeGrant::RIGHT_READ, DriveScopeGrant::RIGHT_WRITE, DriveScopeGrant::RIGHT_MANAGE];
        $template = DriveSpace::newInstance();
        $template->spaceKind = 'team';
        $template->audience = DriveSpace::AUDIENCE_INTERNAL;
        $template->title = 'Team ' . $teamScopeKey;
        $teamSpace = static::getServiceCalls()->findOrCreateSpaceByKey(static::uniqueKey('team'), $template, [$teamScopeKey], 'client-test');
        $this->writeFiles($teamSpace, $contentsByPath);
        return $teamSpace;
    }

    /** The own-drive scope key of the agent space's account, as the provider builds it */
    public function getOwnDriveScopeKey(): string
    {
        return static::getDriveCallContextsService()->getDriveCallContextProvider()->buildOwnDriveScopeKey($this->accountId);
    }

    /**
     * Runs `$callback` as the agent space's account: READ+WRITE on its own drive, READ on this test's library
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function asAgent(callable $callback): mixed
    {
        return static::getDriveCallContextsService()->runWithContext($this->buildAgentContext(), $callback);
    }

    /** The context of the agent space's account: READ+WRITE on its own drive, READ on this test's library */
    public function buildAgentContext(): DriveCallContext
    {
        $driveCallContext = new DriveCallContext();
        $driveCallContext->principalKey = DriveCallContext::principalKeyOfAccount($this->accountId);
        $driveCallContext->audience = DriveCallContext::AUDIENCE_INTERNAL;
        $ownDriveGrant = DriveScopeGrant::create([$this->getOwnDriveScopeKey()], self::READ_WRITE);
        $driveCallContext->scopeGrants->add($ownDriveGrant);
        $libraryGrant = DriveScopeGrant::create([$this->libraryScopeKey], [DriveScopeGrant::RIGHT_READ]);
        $driveCallContext->scopeGrants->add($libraryGrant);
        foreach ($this->extraGrants as $scopeKey => $rights) {
            $extraGrant = DriveScopeGrant::create([$scopeKey], $rights);
            $driveCallContext->scopeGrants->add($extraGrant);
        }
        return $driveCallContext;
    }

    /** The agent space's own drive (found or created as the store does) */
    public function findOwnDriveSpace(): DriveSpace
    {
        $ownDriveSpace = static::getMountResolver()->findOrCreateOwnDriveSpace($this->agentSpace);
        self::assertNotNull($ownDriveSpace);
        return $ownDriveSpace;
    }

    /** The library space of this test (created as SYSTEM, kind `library`), with files written into it */
    public function createLibrary(array $contentsByPath = []): DriveSpace
    {
        $template = DriveSpace::newInstance();
        $template->spaceKind = DriveSpaceMountResolverService::LIBRARY_SPACE_KIND;
        $template->audience = DriveSpace::AUDIENCE_INTERNAL;
        $template->title = 'Library ' . $this->libraryScopeKey;
        $librarySpace = static::getServiceCalls()->findOrCreateSpaceByKey(static::uniqueKey('library'), $template, [$this->libraryScopeKey], 'client-test');
        $this->writeFiles($librarySpace, $contentsByPath);
        return $librarySpace;
    }

    /** @param array<string, string> $contentsByPath */
    public function writeFiles(DriveSpace $driveSpace, array $contentsByPath): void
    {
        foreach ($contentsByPath as $path => $content) {
            $this->asSystem(static fn() => static::getDriveVersionsService()->writeFileContent($driveSpace, $path, $content, null, 'test seed', DriveNode::ORIGIN_MIGRATED));
        }
    }

    public function buildProvenance(): AgentToolCallProvenance
    {
        return AgentToolCallProvenance::forDirectCallWithoutAgent($this->agentSpace);
    }

    /** The agent's mounts of the call (own drive first), as the agent sees them */
    public function findMounts(): AgentDriveMounts
    {
        return $this->asAgent(fn(): AgentDriveMounts => static::getStore()->findMountsOfCall($this->buildProvenance()));
    }

    public function findOwnDriveMount(AgentDriveMounts $agentDriveMounts): AgentDriveMount
    {
        foreach ($agentDriveMounts->getElements() as $agentDriveMount) {
            if ($agentDriveMount->isOwnDrive) {
                return $agentDriveMount;
            }
        }
        self::fail('No own drive mounted.');
    }

    public function findMountOfSpace(AgentDriveMounts $agentDriveMounts, DriveSpace $driveSpace): AgentDriveMount
    {
        foreach ($agentDriveMounts->getElements() as $agentDriveMount) {
            if ((string)$agentDriveMount->spaceKey === (string)$driveSpace->id) {
                return $agentDriveMount;
            }
        }
        self::fail('Space ' . (int)$driveSpace->id . ' is not mounted.');
    }

    /** A path in a mount as the agent's resolver builds it from `<mount prefix><pathInMount>` */
    public static function buildPath(AgentDriveMount $agentDriveMount, string $pathInMount): AgentDrivePath
    {
        $agentDrivePath = new AgentDrivePath();
        $agentDrivePath->agentDriveMount = $agentDriveMount;
        $agentDrivePath->pathInMount = $pathInMount;
        $agentDrivePath->argument = $agentDriveMount->getPathPrefix() . $pathInMount;
        return $agentDrivePath;
    }

    /** A reference `drive/<nodeId>` resolved against the own drive mount */
    public static function buildReference(AgentDriveMount $ownDriveMount, int $driveNodeId): AgentDrivePath
    {
        $agentDrivePath = new AgentDrivePath();
        $agentDrivePath->agentDriveMount = $ownDriveMount;
        $agentDrivePath->reference = AgentDrivePath::REFERENCE_PREFIX . $driveNodeId;
        $agentDrivePath->argument = $agentDrivePath->reference;
        return $agentDrivePath;
    }

    public static function getStore(): CloudDriveAgentDriveStoreService
    {
        /** @var CloudDriveAgentDriveStoreService $store */
        $store = DDDService::instance()->getService(CloudDriveAgentDriveStoreService::class);
        return $store;
    }

    public static function getMountResolver(): DriveSpaceMountResolverService
    {
        /** @var DriveSpaceMountResolverService $driveSpaceMountResolverService */
        $driveSpaceMountResolverService = DDDService::instance()->getService(DriveSpaceMountResolverService::class);
        return $driveSpaceMountResolverService;
    }

    public static function getServiceCalls(): AgentDriveServiceCallsService
    {
        /** @var AgentDriveServiceCallsService $agentDriveServiceCallsService */
        $agentDriveServiceCallsService = DDDService::instance()->getService(AgentDriveServiceCallsService::class);
        return $agentDriveServiceCallsService;
    }

    public static function getDriveContentTokensService(): DriveContentTokensService
    {
        /** @var DriveContentTokensService $driveContentTokensService */
        $driveContentTokensService = DDDService::instance()->getService(DriveContentTokensService::class);
        return $driveContentTokensService;
    }

    public static function getDriveVersionsService(): DriveVersionsService
    {
        /** @var DriveVersionsService $driveVersionsService */
        $driveVersionsService = DDDService::instance()->getService(DriveVersionsService::class);
        return $driveVersionsService;
    }

    public static function getDriveWorkingCopiesService(): DriveWorkingCopiesService
    {
        /** @var DriveWorkingCopiesService $driveWorkingCopiesService */
        $driveWorkingCopiesService = DDDService::instance()->getService(DriveWorkingCopiesService::class);
        return $driveWorkingCopiesService;
    }
}
