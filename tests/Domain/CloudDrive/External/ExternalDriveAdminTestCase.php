<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\External;

use DDD\DDDBundle;
use DDD\Domain\AI\Entities\Connections\AgentConnection;
use DDD\Domain\AI\Entities\Connections\AgentConnectionCapabilityCeilings;
use DDD\Domain\AI\Entities\Connections\AgentConnectionPermission;
use DDD\Domain\AI\Entities\Connections\AgentConnectionRelease;
use DDD\Domain\AI\Entities\Connections\AgentConnectionReleases;
use DDD\Domain\AI\Entities\Connections\AgentConnectionsConfiguration;
use DDD\Domain\AI\Entities\Connections\AgentConnectionScopeBoundaries;
use DDD\Domain\AI\Entities\Connections\AgentConnectionScopeBoundary;
use DDD\Domain\AI\Services\Connections\Adapters\Fake\FakeAgentConnectionAdapter;
use DDD\Domain\AI\Services\Connections\AgentConnectionActionsService;
use DDD\Domain\AI\Services\Connections\AgentConnectionAdaptersService;
use DDD\Domain\AI\Services\Connections\AgentConnectionDrivePlaceLevelsService;
use DDD\Domain\AI\Services\Connections\AgentConnectionDriveReleasesService;
use DDD\Domain\AI\Services\Connections\AgentConnectionDriveScopeService;
use DDD\Domain\AI\Services\Connections\AgentConnectionDriveStepsService;
use DDD\Domain\AI\Services\Connections\AgentConnectionOperationsService;
use DDD\Domain\AI\Services\Connections\AgentConnectionsService;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalItem;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalNodeListItem;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalNodeListItems;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Uploads\DriveUploadRequest;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAdminService;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAgentStoreService;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveContentService;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveSpacesService;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveStepContentSourceService;
use DDD\Infrastructure\Libs\JWTPayload;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveBlobsService;
use DDD\Domain\CloudDrive\Entities\Settings\DriveServiceSettings;
use DDD\Domain\CloudDrive\Services\DriveNodesService;
use DDD\Domain\CloudDrive\Services\DriveServiceSettingsService;
use DDD\Domain\CloudDrive\Services\External\DriveExternalItemsService;
use DDD\Domain\CloudDrive\Services\Outbox\DriveHostTransactionsService;
use DDD\Domain\CloudDrive\Services\Outbox\DriveOutboxService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes\InMemoryDriveOutboxService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes\InMemoryDriveService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes\PassThroughHostTransactionsService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes\TestAccountNamesService;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\ObjectStorage\FilesystemObjectStorage;
use DDD\Infrastructure\Untrusted\IsolatedProcess;
use DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes\ExternalTestAgentConnectionActionsService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes\ExternalTestAgentConnectionDriveReleasesService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes\ExternalTestAgentConnectionsService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes\ExternalTestDriveAdminService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes\ExternalTestDrivePlaceLevelsService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes\InMemoryExternalDriveContentService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes\InMemoryExternalDriveItemsService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes\InMemoryExternalDriveSpacesService;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * The stage of the external drive tests: the FAKE drive adapter of ddd-agents with one world, the real connection
 * gate, steps and roots rule on in-memory connections, releases and audit, the drive's mirror, blobs and spaces in
 * memory behind the seam of the drive service's SYSTEM routes ({@see InMemoryDriveService}). No database.
 *
 * The world: connection 41 "Team drive" (owner account 1) holds three folder roots — `root-a` "Reports" (space 101),
 * `root-b` "Team B" (space 102), `root-c` "Team C" (space 104). It is released to agent space 13 for `root-a` (files
 * up to WRITE_WITH_APPROVAL) and to agent space 14 for `root-b` (READ); `root-c` is released to nobody. Account 5 is
 * a member of both spaces, account 6 of none. Connection 42 "Marketing drive" (owner account 2) holds the shared
 * drive `shared-1` (space 103) and is released to nobody.
 */
abstract class ExternalDriveAdminTestCase extends TestCase
{
    public const int OWNER_ACCOUNT_ID = 1;
    public const int MARKETING_OWNER_ACCOUNT_ID = 2;
    public const int MEMBER_ACCOUNT_ID = 5;
    public const int STRANGER_ACCOUNT_ID = 6;

    public const int SPACE_REPORTS = 101;
    public const int SPACE_TEAM_B = 102;
    public const int SPACE_MARKETING = 103;
    public const int SPACE_TEAM_C = 104;

    public const string FOLDER_MIME_TYPE = 'application/vnd.google-apps.folder';
    public const string DOCX_MIME_TYPE = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

    protected string $rootDirectory;

    protected FilesystemObjectStorage $objectStorage;

    protected ExternalTestAgentConnectionsService $agentConnectionsService;

    protected ExternalTestAgentConnectionActionsService $agentConnectionActionsService;

    protected ExternalTestAgentConnectionDriveReleasesService $agentConnectionDriveReleasesService;

    protected InMemoryExternalDriveSpacesService $externalDriveSpacesService;

    protected InMemoryExternalDriveContentService $externalDriveContentService;

    /** The drive service's SYSTEM routes of EXTERNAL spaces (spaces, blobs, bytes) */
    protected InMemoryDriveService $driveService;

    protected TestAccountNamesService $accountNamesService;

    protected PassThroughHostTransactionsService $hostTransactionsService;

    protected InMemoryDriveOutboxService $driveOutboxService;

    /** The service's settings (L2) without asking it: Office renditions on */
    protected DriveServiceSettingsService $driveServiceSettingsService;

    protected ExternalTestDriveAdminService $externalDriveAdminService;

    /** The place levels of ddd-agents (0.38.0: a place set to READ refuses a person's writes too) */
    protected ExternalTestDrivePlaceLevelsService $drivePlaceLevelsService;


    /** @var array<int, array<string, mixed>> the items of the FAKE world, by id (a test changes one and seeds again) */
    protected array $worldItemsById = [];

    /** @var object[] the container's instances before the test */
    protected array $containerInstancesBefore = [];

    /** @var mixed `APP_SECURITY_JWT_SIGNING_KEY` before the test (the base key of the content tokens) */
    protected mixed $jwtHashKeyBefore = null;

    /** @var array<string, mixed> the config values before the test */
    protected array $configValuesBefore = [];

    protected function setUp(): void
    {
        $this->jwtHashKeyBefore = $_ENV[JWTPayload::ENV_HASH_KEY] ?? null;
        $_ENV[JWTPayload::ENV_HASH_KEY] = 'test-secret-of-the-external-drive-tests';
        $this->rootDirectory = sys_get_temp_dir() . '/clouddrive-external-' . bin2hex(random_bytes(4));
        mkdir($this->rootDirectory, 0700, true);
        $this->objectStorage = new FilesystemObjectStorage($this->rootDirectory . '/store');

        $configTree = new ReflectionProperty(Config::class, 'configTree');
        $this->configValuesBefore = $configTree->isInitialized() ? (array)$configTree->getValue() : [];
        $configValues = $this->configValuesBefore;
        $configValues['AI']['agentConnections'] = [
            'enabled' => true,
            'adapters' => [
                AgentConnection::PROVIDER_FAKE => ['enabled' => true],
                'classes' => [AgentConnection::PROVIDER_FAKE => FakeAgentConnectionAdapter::class],
            ],
        ];
        $configTree->setValue(null, $configValues);

        $this->agentConnectionsService = new ExternalTestAgentConnectionsService();
        $this->agentConnectionActionsService = new ExternalTestAgentConnectionActionsService();
        $this->agentConnectionDriveReleasesService = new ExternalTestAgentConnectionDriveReleasesService();
        $this->externalDriveSpacesService = new InMemoryExternalDriveSpacesService();
        $this->externalDriveContentService = new InMemoryExternalDriveContentService();
        $this->externalDriveSpacesService->inMemoryExternalDriveContentService = $this->externalDriveContentService;
        $this->driveService = new InMemoryDriveService();
        $this->accountNamesService = new TestAccountNamesService();
        $this->accountNamesService->accountDisplayNames = [self::OWNER_ACCOUNT_ID => 'Anna Owner'];
        $this->hostTransactionsService = new PassThroughHostTransactionsService();
        $this->driveOutboxService = new InMemoryDriveOutboxService();
        $driveServiceSettings = new DriveServiceSettings();
        $driveServiceSettings->officeRenditionsEnabled = true;
        $driveServiceSettings->officeRenditionMaxSourceBytes = 50 * 1024 * 1024;
        $this->driveServiceSettingsService = new DriveServiceSettingsService();
        $this->driveServiceSettingsService->setSettings($driveServiceSettings);
        $this->externalDriveAdminService = new ExternalTestDriveAdminService();
        $this->drivePlaceLevelsService = new ExternalTestDrivePlaceLevelsService();
        // folder listings are stamped with the real time: the service's clock starts there and a test moves it on
        $this->externalDriveAdminService->testTimestamp = time();
        $agentConnectionAdaptersService = new AgentConnectionAdaptersService();
        $agentConnectionAdaptersService->registerAdapter(AgentConnection::PROVIDER_FAKE, new FakeAgentConnectionAdapter());
        $externalDriveStepContentSourceService = new ExternalDriveStepContentSourceService();
        $agentConnectionDriveStepsService = new AgentConnectionDriveStepsService();
        $agentConnectionDriveStepsService->setStepContentSources([$externalDriveStepContentSourceService]);

        $container = (new ReflectionProperty(DDDBundle::class, 'defaultContainer'))->getValue();
        $testInstancesProperty = new ReflectionProperty($container, 'testInstances');
        $this->containerInstancesBefore = $testInstancesProperty->getValue($container);
        $testInstancesProperty->setValue($container, $this->buildContainerInstances([
            AgentConnectionsService::class => $this->agentConnectionsService,
            AgentConnectionActionsService::class => $this->agentConnectionActionsService,
            AgentConnectionDriveReleasesService::class => $this->agentConnectionDriveReleasesService,
            AgentConnectionAdaptersService::class => $agentConnectionAdaptersService,
            AgentConnectionOperationsService::class => new AgentConnectionOperationsService(),
            AgentConnectionDriveStepsService::class => $agentConnectionDriveStepsService,
            AgentConnectionDriveScopeService::class => new AgentConnectionDriveScopeService(),
            ExternalDriveSpacesService::class => $this->externalDriveSpacesService,
            ExternalDriveContentService::class => $this->externalDriveContentService,
            ExternalDriveAdminService::class => $this->externalDriveAdminService,
            ExternalDriveAgentStoreService::class => new ExternalDriveAgentStoreService(),
            AgentConnectionDrivePlaceLevelsService::class => $this->drivePlaceLevelsService,
            ExternalDriveStepContentSourceService::class => $externalDriveStepContentSourceService,
            DriveExternalItemsService::class => new InMemoryExternalDriveItemsService($this->externalDriveContentService),
            ExternalDriveBlobsService::class => $this->driveService,
            DriveNodesService::class => $this->accountNamesService,
            DriveHostTransactionsService::class => $this->hostTransactionsService,
            DriveOutboxService::class => $this->driveOutboxService,
            DriveServiceSettingsService::class => $this->driveServiceSettingsService,
        ]) + $this->containerInstancesBefore);

        $this->seedWorld();
        $this->buildConnectionsAndSpaces();
    }

    /**
     * The instances under the names the container is asked for: a host application's same-path subclass replaces a
     * framework class (`DDD\…` → `App\…`), so a suite that runs inside a host registers its doubles under both names.
     *
     * @param array<class-string, object> $instancesByClass
     * @return array<string, object>
     */
    protected function buildContainerInstances(array $instancesByClass): array
    {
        $containerInstances = [];
        foreach ($instancesByClass as $className => $instance) {
            $containerInstances[$className] = $instance;
            $containerInstances[DDDService::instance()->getContainerServiceClassNameForClass($className) ?? $className] = $instance;
        }
        return $containerInstances;
    }

    /** Puts one more double into the container of the running test */
    protected function replaceContainerInstance(string $className, object $instance): void
    {
        $container = (new ReflectionProperty(DDDBundle::class, 'defaultContainer'))->getValue();
        $testInstancesProperty = new ReflectionProperty($container, 'testInstances');
        $testInstancesProperty->setValue($container, $this->buildContainerInstances([$className => $instance]) + $testInstancesProperty->getValue($container));
    }

    protected function tearDown(): void
    {
        $container = (new ReflectionProperty(DDDBundle::class, 'defaultContainer'))->getValue();
        (new ReflectionProperty($container, 'testInstances'))->setValue($container, $this->containerInstancesBefore);
        (new ReflectionProperty(Config::class, 'configTree'))->setValue(null, $this->configValuesBefore);
        FakeAgentConnectionAdapter::reset();
        if ($this->jwtHashKeyBefore === null) {
            unset($_ENV[JWTPayload::ENV_HASH_KEY]);
        } else {
            $_ENV[JWTPayload::ENV_HASH_KEY] = $this->jwtHashKeyBefore;
        }
        if (isset($this->rootDirectory)) {
            IsolatedProcess::removeWorkingDirectory($this->rootDirectory);
        }
    }

    protected function seedWorld(): void
    {
        $everythingAllowed = ['canEdit' => true, 'canComment' => true, 'canShare' => true, 'canTrash' => true];
        $items = [
            ['id' => 'my-drive', 'name' => 'My Drive', 'mimeType' => self::FOLDER_MIME_TYPE, 'version' => '1'],
            ['id' => 'clients', 'name' => 'Clients', 'mimeType' => self::FOLDER_MIME_TYPE, 'parents' => ['my-drive'], 'version' => '1'],
            ['id' => 'root-a', 'name' => 'Reports', 'mimeType' => self::FOLDER_MIME_TYPE, 'parents' => ['clients'], 'version' => '1', 'webViewLink' => 'https://drive.example/root-a'],
            ['id' => 'sub-a', 'name' => '2026', 'mimeType' => self::FOLDER_MIME_TYPE, 'parents' => ['root-a'], 'version' => '1'],
            ['id' => 'file-plan', 'name' => 'Plan.txt', 'mimeType' => 'text/plain', 'parents' => ['sub-a'], 'headRevisionId' => '3', 'content' => 'plan v3'],
            ['id' => 'file-notes', 'name' => 'Notes.txt', 'mimeType' => 'text/plain', 'parents' => ['root-a'], 'headRevisionId' => '1', 'content' => 'notes'],
            ['id' => 'file-budget', 'name' => 'Budget.docx', 'mimeType' => self::DOCX_MIME_TYPE, 'parents' => ['root-a'], 'headRevisionId' => '2', 'content' => $this->buildDocx()],
            ['id' => 'doc-strategy', 'name' => 'Strategy', 'mimeType' => 'application/vnd.google-apps.document', 'parents' => ['root-a'], 'version' => '7', 'content' => '%PDF-1.7 exported strategy'],
            ['id' => 'root-b', 'name' => 'Team B', 'mimeType' => self::FOLDER_MIME_TYPE, 'parents' => ['my-drive'], 'version' => '1'],
            ['id' => 'file-b', 'name' => 'Report plan.txt', 'mimeType' => 'text/plain', 'parents' => ['root-b'], 'headRevisionId' => '1', 'content' => 'b'],
            ['id' => 'root-c', 'name' => 'Team C', 'mimeType' => self::FOLDER_MIME_TYPE, 'parents' => ['my-drive'], 'version' => '1'],
            ['id' => 'outside', 'name' => 'Private', 'mimeType' => self::FOLDER_MIME_TYPE, 'parents' => ['my-drive'], 'version' => '1'],
            ['id' => 'file-secret', 'name' => 'Secret plan.txt', 'mimeType' => 'text/plain', 'parents' => ['outside'], 'headRevisionId' => '1', 'content' => 'secret'],
            ['id' => 'shared-1', 'name' => 'Marketing', 'mimeType' => self::FOLDER_MIME_TYPE, 'driveId' => 'shared-1', 'version' => '1'],
            ['id' => 'file-brief', 'name' => 'Brief.txt', 'mimeType' => 'text/plain', 'parents' => ['shared-1'], 'driveId' => 'shared-1', 'headRevisionId' => '1', 'content' => 'brief'],
        ];
        $this->worldItemsById = [];
        foreach ($items as $itemJson) {
            $this->worldItemsById[$itemJson['id']] = $itemJson + ['capabilities' => $everythingAllowed];
        }
        $this->seedWorldItems();
    }

    /** Puts {@see $worldItemsById} into the FAKE drive (after a test changed an item as the provider's own change) */
    protected function seedWorldItems(): void
    {
        FakeAgentConnectionAdapter::reset();
        FakeAgentConnectionAdapter::seed(['drive' => ['items' => array_values($this->worldItemsById)]]);
    }

    protected function buildConnectionsAndSpaces(): void
    {
        $teamConnection = $this->addConnection(41, 'Team drive', self::OWNER_ACCOUNT_ID, 'anna@example.com', 'root-a', 'root-b', 'root-c');
        $this->addConnection(42, 'Marketing drive', self::MARKETING_OWNER_ACCOUNT_ID, 'marketing@example.com', 'shared-1');
        $this->agentConnectionsService->memberAgentSpaceIdsByAccountId[self::MEMBER_ACCOUNT_ID] = [13, 14];
        $this->addRelease($teamConnection, 13, AgentConnectionPermission::LEVEL_WRITE_WITH_APPROVAL, 'root-a');
        $this->addRelease($teamConnection, 14, AgentConnectionPermission::LEVEL_READ, 'root-b');
        $agentConnectionPermission = AgentConnectionPermission::newInstance();
        $agentConnectionPermission->id = 1;
        $agentConnectionPermission->capability = AgentConnectionPermission::CAPABILITY_FILES;
        $agentConnectionPermission->level = AgentConnectionPermission::LEVEL_DELETE_WITH_APPROVAL;
        $this->agentConnectionsService->permissions->add($agentConnectionPermission);

        $this->addExternalSpace(self::SPACE_REPORTS, 'Team drive · Reports', 41, 'root-a');
        $this->addExternalSpace(self::SPACE_TEAM_B, 'Team drive · Team B', 41, 'root-b');
        $this->addExternalSpace(self::SPACE_TEAM_C, 'Team drive · Team C', 41, 'root-c');
        $this->addExternalSpace(self::SPACE_MARKETING, 'Marketing drive', 42, 'shared-1');
        $this->agentConnectionDriveReleasesService->addTestRoot(7001, 'root-a', 'Reports');
        $this->agentConnectionDriveReleasesService->addTestRoot(7002, 'root-b', 'Team B');
        $this->agentConnectionDriveReleasesService->addTestRoot(7003, 'shared-1', 'Marketing');
    }

    protected function addConnection(int $agentConnectionId, string $displayName, int $ownerAccountId, string $externalAddress, string ...$rootItemIds): AgentConnection
    {
        $agentConnection = AgentConnection::newInstance();
        $agentConnection->id = $agentConnectionId;
        $agentConnection->displayName = $displayName;
        $agentConnection->provider = AgentConnection::PROVIDER_FAKE;
        $agentConnection->ownership = AgentConnection::OWNERSHIP_ACCOUNT_GRANTED;
        $agentConnection->accountId = $ownerAccountId;
        $agentConnection->externalAddress = $externalAddress;
        $agentConnection->status = AgentConnection::STATUS_CONNECTED;
        $agentConnection->environment = AgentConnectionsConfiguration::current()->getCurrentStage();
        $agentConnection->scopeBoundaries = $this->buildFolderBoundaries(...$rootItemIds);
        return $this->agentConnectionsService->connectionsById[$agentConnectionId] = $agentConnection;
    }

    protected function addRelease(AgentConnection $agentConnection, int $agentSpaceId, string $filesCeiling, string ...$rootItemIds): AgentConnectionRelease
    {
        $agentConnectionRelease = AgentConnectionRelease::newInstance();
        $agentConnectionRelease->id = $agentSpaceId * 10;
        $agentConnectionRelease->targetType = AgentConnectionRelease::TARGET_AGENT_SPACE;
        $agentConnectionRelease->agentSpaceId = $agentSpaceId;
        $agentConnectionRelease->capabilityCeilings = AgentConnectionCapabilityCeilings::fromLevelsByCapability([AgentConnectionPermission::CAPABILITY_FILES => $filesCeiling]);
        $agentConnectionRelease->scopeBoundaries = $this->buildFolderBoundaries(...$rootItemIds);
        $this->agentConnectionsService->releasesByConnectionId[(int)$agentConnection->id] ??= new AgentConnectionReleases();
        $this->agentConnectionsService->releasesByConnectionId[(int)$agentConnection->id]->add($agentConnectionRelease);
        return $agentConnectionRelease;
    }

    /** Takes every release of a connection back (the owner revoked them) */
    protected function revokeReleases(int $agentConnectionId): void
    {
        $this->agentConnectionsService->releasesByConnectionId[$agentConnectionId] = new AgentConnectionReleases();
    }

    protected function buildFolderBoundaries(string ...$rootItemIds): AgentConnectionScopeBoundaries
    {
        $scopeBoundaries = [];
        foreach ($rootItemIds as $rootItemId) {
            $scopeBoundaries[] = AgentConnectionScopeBoundary::of('FOLDER', $rootItemId);
        }
        return AgentConnectionScopeBoundaries::ofBoundaries(...$scopeBoundaries);
    }

    protected function addExternalSpace(int $driveSpaceId, string $title, int $agentConnectionId, string $rootItemId): DriveSpace
    {
        $this->externalDriveSpacesService->addBinding($driveSpaceId, $agentConnectionId, $rootItemId);
        return $this->driveService->addSpace($driveSpaceId, $title, DriveSpace::EXTERNAL_SPACE_KIND, ExternalDriveBlobsService::buildSpaceKey($agentConnectionId, $rootItemId));
    }

    protected function space(int $driveSpaceId): DriveSpace
    {
        return $this->externalDriveAdminService->requireSpace($driveSpaceId);
    }

    /** The mirror row of a provider item (it exists once its folder was listed or a search met it) */
    protected function mirrorItem(int $driveSpaceId, string $providerItemId): DriveExternalItem
    {
        return $this->externalDriveContentService->requireMirrorItem($this->space($driveSpaceId), $providerItemId);
    }

    /** Lists the root of a space as the account (the mirror then knows its children) */
    protected function listRoot(int $driveSpaceId, int $accountId): DriveExternalNodeListItems
    {
        return $this->externalDriveAdminService->listChildren($this->space($driveSpaceId), $accountId)->items;
    }

    /** @return string[] the names of list items in their order */
    protected function namesOf(DriveExternalNodeListItems $driveExternalNodeListItems): array
    {
        return array_values(array_map(static fn (DriveExternalNodeListItem $listItem): string => $listItem->name, $driveExternalNodeListItems->getElements()));
    }

    protected function findListItem(DriveExternalNodeListItems $driveExternalNodeListItems, string $name): DriveExternalNodeListItem
    {
        foreach ($driveExternalNodeListItems->getElements() as $listItem) {
            if ($listItem->name === $name) {
                return $listItem;
            }
        }
        self::fail('No list item named ' . $name);
    }

    /** A reserved upload into a space with its bytes sent; answers the blob id */
    protected function uploadBytes(int $driveSpaceId, int $accountId, string $fileName, string $content, string $contentType = 'text/plain', ?string $idempotencyKey = null): int
    {
        $driveUploadRequest = new DriveUploadRequest();
        $driveUploadRequest->sizeBytes = strlen($content);
        $driveUploadRequest->contentType = $contentType;
        $driveUploadRequest->fileName = $fileName;
        $driveUploadRequest->idempotencyKey = $idempotencyKey;
        $driveUploadReservation = $this->externalDriveAdminService->reserveUpload($this->space($driveSpaceId), $accountId, $driveUploadRequest);
        $driveBlob = $this->externalDriveAdminService->requireUpload($driveUploadReservation->driveBlobId, $accountId);
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, $content);
        rewind($stream);
        $this->externalDriveAdminService->writeUploadContent($driveBlob, $stream, strlen($content));
        fclose($stream);
        return $driveUploadReservation->driveBlobId;
    }

    /** @return array<string, mixed>|null the item of the FAKE world as the provider holds it now */
    protected function findProviderItemByName(string $name, string $parentItemId): ?array
    {
        foreach ((array)((new ReflectionProperty(FakeAgentConnectionAdapter::class, 'world'))->getValue()['drive']['items'] ?? []) as $itemJson) {
            if (($itemJson['name'] ?? null) === $name && in_array($parentItemId, (array)($itemJson['parents'] ?? []), true) && empty($itemJson['trashed'])) {
                return (array)$itemJson;
            }
        }
        return null;
    }

    /** The bytes of a minimal docx container */
    protected function buildDocx(): string
    {
        $containerPath = $this->rootDirectory . '/container-' . bin2hex(random_bytes(4)) . '.zip';
        $zipArchive = new \ZipArchive();
        self::assertTrue($zipArchive->open($containerPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        $zipArchive->addFromString('[Content_Types].xml', '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>');
        $zipArchive->addFromString('word/document.xml', '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body/></w:document>');
        $zipArchive->close();
        return (string)file_get_contents($containerPath);
    }
}
