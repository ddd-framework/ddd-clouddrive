<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\External;

use DDD\Domain\AI\Entities\Connections\AgentConnection;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileCopyOrigin;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersion;
use DDD\Domain\CloudDrive\Services\DriveImportsService;
use DDD\Domain\Common\Services\Files\FileSourcesService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\Fakes\FileImportDriveChangesService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\Fakes\FileImportDriveImportsService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\Fakes\FileImportDriveNodesService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\Fakes\FileImportDriveSpacesService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\Fakes\FileImportDriveVersionsService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\Fakes\FileImportDriveWorkingCopiesService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\Fakes\ListedVersionsDriveCopyOriginsService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\Fakes\ScriptedFileFlowPolicyService;
use ReflectionClass;

/**
 * The typed origin of a copy from a connected drive: the import stores source, reference,
 * connection and provider on the version; the details show the connection only while the caller still reaches it
 * through the connections' own rights and visibility, otherwise the provider snapshot alone. Older copies without the
 * typed fields have no origin (the free-text comment is never parsed).
 */
class ExternalDriveCopyOriginTest extends ExternalDriveAdminTestCase
{
    protected ListedVersionsDriveCopyOriginsService $driveCopyOriginsService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->driveCopyOriginsService = new ListedVersionsDriveCopyOriginsService();
    }

    public function testACopyStoresItsTypedOriginOnTheVersion(): void
    {
        $nodes = new FileImportDriveNodesService();
        $ownSpaces = new FileImportDriveSpacesService();
        $versions = new FileImportDriveVersionsService($nodes);
        $fileSourcesService = new FileSourcesService();
        $fileSourcesService->setFileSources([]);
        $driveImportsService = new FileImportDriveImportsService($fileSourcesService, new ScriptedFileFlowPolicyService(), $nodes, $ownSpaces, $versions, new FileImportDriveChangesService(), new FileImportDriveWorkingCopiesService());
        $this->replaceContainerInstance(DriveImportsService::class, $driveImportsService);
        $ownDriveSpace = $ownSpaces->addSpace(1, 'Own drive');
        $notes = $this->findListItem($this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID), 'Notes.txt');

        $this->externalDriveAdminService->copyItemToDrive($notes->id, self::MEMBER_ACCOUNT_ID, $ownDriveSpace, '/imports');

        $driveFileWrite = $versions->driveFileWritesByName['Notes.txt'];
        self::assertSame(DriveFileVersion::IMPORT_SOURCE_NAME_EXTERNAL, $driveFileWrite->importSourceName);
        self::assertSame((string)$notes->id, $driveFileWrite->importSourceReference, 'the reference is the mirror row of the copied item');
        self::assertSame(41, $driveFileWrite->importAgentConnectionId);
        self::assertSame(AgentConnection::PROVIDER_FAKE, $driveFileWrite->importProvider);
        self::assertStringContainsString('Notes.txt', (string)$driveFileWrite->comment, 'the readable label stays');
    }

    public function testTheOriginNamesTheConnectionAndTheItemWhileTheCallerReachesIt(): void
    {
        $driveFileVersion = $this->buildImportVersionOfNotes();

        $driveFileCopyOrigin = $this->completeOriginFor($driveFileVersion, self::MEMBER_ACCOUNT_ID);

        self::assertTrue($driveFileCopyOrigin->isConnectionReachable);
        self::assertSame(41, $driveFileCopyOrigin->agentConnectionId);
        self::assertSame('Team drive', $driveFileCopyOrigin->connectionName);
        self::assertSame('anna@example.com', $driveFileCopyOrigin->accountLabel);
        self::assertSame('Notes.txt', $driveFileCopyOrigin->originalName);
        self::assertSame(AgentConnection::PROVIDER_FAKE, $driveFileCopyOrigin->provider);
    }

    public function testACallerWithoutReachSeesOnlyTheProvider(): void
    {
        $driveFileVersion = $this->buildImportVersionOfNotes();

        $this->assertProviderOnly($this->completeOriginFor($driveFileVersion, self::STRANGER_ACCOUNT_ID));

        // the releases taken back: the member no longer reaches the connection, its owner still does
        $this->revokeReleases(41);
        $this->assertProviderOnly($this->completeOriginFor($driveFileVersion, self::MEMBER_ACCOUNT_ID));
        self::assertTrue($this->completeOriginFor($driveFileVersion, self::OWNER_ACCOUNT_ID)->isConnectionReachable);
    }

    public function testADeletedConnectionLeavesOnlyTheProviderSnapshot(): void
    {
        $driveFileVersion = $this->buildImportVersionOfNotes();
        unset($this->agentConnectionsService->connectionsById[41], $this->agentConnectionsService->releasesByConnectionId[41]);

        $driveFileCopyOrigin = $this->completeOriginFor($driveFileVersion, self::OWNER_ACCOUNT_ID);

        $this->assertProviderOnly($driveFileCopyOrigin);
        self::assertSame(DriveFileVersion::IMPORT_SOURCE_NAME_EXTERNAL, $driveFileCopyOrigin->sourceName);
    }

    public function testTheOldestImportVersionIsTheOriginAndOlderCopiesHaveNone(): void
    {
        $copiedNode = $this->buildFileNode(900);
        $laterUpload = $this->buildVersion(900, 3, null, null);
        $laterImport = $this->buildVersion(900, 2, DriveFileVersion::IMPORT_SOURCE_NAME_EXTERNAL, AgentConnection::PROVIDER_GOOGLE);
        $firstImport = $this->buildVersion(900, 1, DriveFileVersion::IMPORT_SOURCE_NAME_EXTERNAL, AgentConnection::PROVIDER_FAKE);
        // a copy from before the typed origin: only the free-text comment
        $olderCopy = $this->buildVersion(901, 1, null, null);
        $olderCopy->origin = DriveNode::ORIGIN_IMPORT;
        $olderCopy->comment = 'imported from external drive "Team drive · Reports"';
        $this->driveCopyOriginsService->driveFileVersions = [$laterUpload, $laterImport, $firstImport, $olderCopy];

        $driveFileCopyOrigin = $this->driveCopyOriginsService->findCopyOriginOfNode($copiedNode, null);
        self::assertSame((int)$firstImport->id, $driveFileCopyOrigin?->driveFileVersionId);
        self::assertSame(AgentConnection::PROVIDER_FAKE, $driveFileCopyOrigin->provider);
        self::assertNull($this->driveCopyOriginsService->findCopyOriginOfNode($this->buildFileNode(901), null));
        $driveFileCopyOrigins = $this->driveCopyOriginsService->findSnapshotOriginsOfNodes([900, 901]);
        self::assertSame(1, $driveFileCopyOrigins->count());
        self::assertSame((int)$firstImport->id, $driveFileCopyOrigins->findByDriveNodeId(900)?->driveFileVersionId);
        self::assertNull($driveFileCopyOrigins->findByDriveNodeId(901));

        // a partner (shared audience) never sees where a copy came from
        $audienceBefore = $this->driveSpacesService->enableAudience(DriveSpace::AUDIENCE_SHARED);
        self::assertNull($this->driveCopyOriginsService->findCopyOriginOfNode($copiedNode, self::MEMBER_ACCOUNT_ID));
        self::assertTrue($this->driveCopyOriginsService->findSnapshotOriginsOfNodes([900])->isEmpty());
        $this->driveSpacesService->enableAudience($audienceBefore);
    }

    public function testSourceNameAndProviderTakeOnlyTheKnownValues(): void
    {
        self::assertContains(DriveFileVersion::IMPORT_SOURCE_NAME_EXTERNAL, DriveFileVersion::getImportSourceNames());
        self::assertSame(
            [AgentConnection::PROVIDER_GOOGLE, AgentConnection::PROVIDER_IMAP, AgentConnection::PROVIDER_SLACK, AgentConnection::PROVIDER_FAKE],
            DriveFileVersion::getImportProviders()
        );
        $driveFileVersion = $this->buildVersion(900, 1, DriveFileVersion::IMPORT_SOURCE_NAME_EXTERNAL, AgentConnection::PROVIDER_FAKE);
        self::assertSame([], $this->findViolationMessagesOf($driveFileVersion, 'importProvider'));
        self::assertSame([], $this->findViolationMessagesOf($driveFileVersion, 'importSourceName'));
        $driveFileVersion->importProvider = 'DROPBOX';
        $driveFileVersion->importSourceName = 'somewhere';
        self::assertNotSame([], $this->findViolationMessagesOf($driveFileVersion, 'importProvider'));
        self::assertNotSame([], $this->findViolationMessagesOf($driveFileVersion, 'importSourceName'));
    }

    protected function completeOriginFor(DriveFileVersion $driveFileVersion, int $accountId): DriveFileCopyOrigin
    {
        $driveFileCopyOrigin = $this->driveCopyOriginsService->buildSnapshotOrigin($driveFileVersion);
        $this->externalDriveAdminService->completeCopyOrigin($driveFileCopyOrigin, $driveFileVersion, $accountId);
        return $driveFileCopyOrigin;
    }

    protected function assertProviderOnly(DriveFileCopyOrigin $driveFileCopyOrigin): void
    {
        self::assertFalse($driveFileCopyOrigin->isConnectionReachable);
        self::assertSame(AgentConnection::PROVIDER_FAKE, $driveFileCopyOrigin->provider);
        self::assertNull($driveFileCopyOrigin->agentConnectionId);
        self::assertNull($driveFileCopyOrigin->connectionName);
        self::assertNull($driveFileCopyOrigin->accountLabel);
        self::assertNull($driveFileCopyOrigin->originalName);
        self::assertNull($driveFileCopyOrigin->webViewLink);
    }

    /** The version a copy of "Notes.txt" (team connection 41, place Reports) wrote */
    protected function buildImportVersionOfNotes(): DriveFileVersion
    {
        $notes = $this->findListItem($this->listRoot(self::SPACE_REPORTS, self::MEMBER_ACCOUNT_ID), 'Notes.txt');
        $driveFileVersion = $this->buildVersion(900, 1, DriveFileVersion::IMPORT_SOURCE_NAME_EXTERNAL, AgentConnection::PROVIDER_FAKE);
        $driveFileVersion->importSourceReference = (string)$notes->id;
        $driveFileVersion->importAgentConnectionId = 41;
        return $driveFileVersion;
    }

    protected function buildVersion(int $driveNodeId, int $versionNumber, ?string $importSourceName, ?string $importProvider): DriveFileVersion
    {
        /** @var DriveFileVersion $driveFileVersion */
        $driveFileVersion = (new ReflectionClass(DriveFileVersion::class))->newInstanceWithoutConstructor();
        $driveFileVersion->id = $driveNodeId * 10 + $versionNumber;
        $driveFileVersion->driveNodeId = $driveNodeId;
        $driveFileVersion->driveSpaceId = 1;
        $driveFileVersion->versionNumber = $versionNumber;
        $driveFileVersion->origin = $importSourceName !== null ? DriveNode::ORIGIN_IMPORT : DriveNode::ORIGIN_UPLOAD;
        $driveFileVersion->importSourceName = $importSourceName;
        $driveFileVersion->importProvider = $importProvider;
        $driveFileVersion->importSourceReference = null;
        $driveFileVersion->importAgentConnectionId = null;
        $driveFileVersion->authorAccountId = self::MEMBER_ACCOUNT_ID;
        return $driveFileVersion;
    }

    protected function buildFileNode(int $driveNodeId): DriveNode
    {
        /** @var DriveNode $driveNode */
        $driveNode = (new ReflectionClass(DriveNode::class))->newInstanceWithoutConstructor();
        $driveNode->id = $driveNodeId;
        $driveNode->driveSpaceId = 1;
        $driveNode->nodeType = DriveNode::NODE_TYPE_FILE;
        $driveNode->name = 'Notes.txt';
        return $driveNode;
    }

    /** @return string[] the validation messages on one property of a version (none = valid) */
    protected function findViolationMessagesOf(DriveFileVersion $driveFileVersion, string $propertyName): array
    {
        $validationErrors = null;
        $validation = $driveFileVersion->validate($validationErrors, depth: 1);
        if ($validation === true || $validation === false) {
            return [];
        }
        $messages = [];
        foreach ($validation->getElements() as $validationError) {
            foreach ($validationError->getElements() as $validationResult) {
                if ($validationResult->propertyName === $propertyName) {
                    $messages[] = (string)$validationResult->errorMessage;
                }
            }
        }
        return $messages;
    }
}
