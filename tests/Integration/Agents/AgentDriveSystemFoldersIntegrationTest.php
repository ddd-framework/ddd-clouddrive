<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Integration\Agents;

use DDD\Domain\AI\Entities\Drives\AgentDriveFile;
use DDD\Domain\AI\Entities\Drives\AgentDriveFindRequest;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveScopeGrant;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchRequest;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveFileFinderService;
use DDD\Domain\CloudDrive\Services\DriveNodesService;
use DDD\Domain\CloudDrive\Services\DriveSearchService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Tests\CloudDrive\Integration\Agents\Support\AgentDriveServerTestCase;

/**
 * System folders of the own drive (`work/` scratch of the sandbox, `.agent/` material) against the real server, with
 * MANAGE on the own drive (the service would show system nodes to a manager by default): findFiles and listFiles
 * leave them out unless the agent names a folder inside one, in the own drive and in a mounted space alike; the
 * client's `findChildren()` and searches hide them unless asked.
 */
class AgentDriveSystemFoldersIntegrationTest extends AgentDriveServerTestCase
{
    public function testTheAgentFindsSystemNodesOnlyInsideTheSystemFolderItNames(): void
    {
        $this->extraGrants[$this->getOwnDriveScopeKey()] = [DriveScopeGrant::RIGHT_MANAGE];
        $ownDriveSpace = $this->findOwnDriveSpace();
        $this->writeFiles($ownDriveSpace, [
            'Documents/report.txt' => 'plain',
            'work/conversation-1/report-draft.txt' => 'scratch',
            '.agent/pages/report-page.html' => '<p>saved</p>',
        ]);
        $ownDriveMount = $this->findOwnDriveMount($this->findMounts());
        $finder = new CloudDriveAgentDriveFileFinderService();
        $findNames = fn(string $query, string $pathInMount): array => $this->asAgent(function () use ($finder, $ownDriveMount, $query, $pathInMount): array {
            $agentDriveFindRequest = new AgentDriveFindRequest();
            $agentDriveFindRequest->query = $query;
            $agentDriveFindRequest->pathInMount = $pathInMount;
            $names = array_map(static fn(AgentDriveFile $agentDriveFile): string => $agentDriveFile->name, $finder->findFiles($this->buildProvenance(), $ownDriveMount, $agentDriveFindRequest)->agentDriveFiles->getElements());
            sort($names);
            return $names;
        });

        self::assertSame(['report.txt'], $findNames('report', ''), 'the whole own drive: no scratch, no saved page');
        self::assertSame(['report-draft.txt'], $findNames('report', 'work/conversation-1'), 'its own scratch, by naming the folder');
        self::assertSame(['report-page.html'], $findNames('report', '.agent'), 'the hidden material, by naming .agent');

        $listNames = fn(string $pathInMount): array => $this->asAgent(fn(): array => array_map(
            static fn(AgentDriveFile $agentDriveFile): string => $agentDriveFile->name,
            static::getStore()->listDriveFiles($this->buildProvenance(), static::buildPath($ownDriveMount, $pathInMount), null, 50)->agentDriveFiles->getElements()
        ));
        self::assertSame(['Documents'], $listNames(''), 'the own drive\'s root hides work/ and .agent/');
        self::assertSame(['report-draft.txt'], $listNames('work/conversation-1'), 'inside a system folder its files are listed');
    }

    public function testAMountedSpaceHidesItsSystemFoldersAsTheOwnDriveDoes(): void
    {
        $librarySpace = $this->createLibrary([
            'Docs/draft-plan.txt' => 'plain',
            'work/conversation-1/draft-scratch.txt' => 'scratch',
            '.agent/pages/draft-page.html' => '<p>saved</p>',
        ]);
        $libraryMount = $this->findMountOfSpace($this->findMounts(), $librarySpace);
        $finder = new CloudDriveAgentDriveFileFinderService();
        $findNames = fn(string $pathInMount): array => $this->asAgent(function () use ($finder, $libraryMount, $pathInMount): array {
            $agentDriveFindRequest = new AgentDriveFindRequest();
            $agentDriveFindRequest->query = 'draft';
            $agentDriveFindRequest->pathInMount = $pathInMount;
            $names = array_map(static fn(AgentDriveFile $agentDriveFile): string => $agentDriveFile->name, $finder->findFiles($this->buildProvenance(), $libraryMount, $agentDriveFindRequest)->agentDriveFiles->getElements());
            sort($names);
            return $names;
        });
        $listNames = fn(string $pathInMount): array => $this->asAgent(fn(): array => array_map(
            static fn(AgentDriveFile $agentDriveFile): string => $agentDriveFile->name,
            static::getStore()->listDriveFiles($this->buildProvenance(), static::buildPath($libraryMount, $pathInMount), null, 50)->agentDriveFiles->getElements()
        ));

        self::assertSame(['Docs'], $listNames(''), 'the root of a mounted space hides work/ and .agent/, as findFiles does');
        $rootListing = $this->asAgent(fn() => static::getStore()->listDriveFiles($this->buildProvenance(), static::buildPath($libraryMount, ''), null, 50));
        self::assertSame(1, $rootListing->totalCount, 'the count of a root hiding its system folders leaves them out');
        self::assertSame(['draft-scratch.txt'], $listNames('work/conversation-1'), 'a system folder named by path is listed');
        self::assertSame(['draft-page.html'], $listNames('.agent/pages'));
        self::assertSame(['draft-plan.txt'], $findNames(''), 'the whole mounted space: no system nodes');
        self::assertSame(['draft-scratch.txt'], $findNames('work/conversation-1'), 'inside a named system folder: found');
    }

    public function testClientCallsHideSystemNodesUnlessAsked(): void
    {
        $this->extraGrants[$this->getOwnDriveScopeKey()] = [DriveScopeGrant::RIGHT_MANAGE];
        $ownDriveSpace = $this->findOwnDriveSpace();
        $this->writeFiles($ownDriveSpace, ['notes.txt' => 'plain', 'work/conversation-1/notes-draft.txt' => 'scratch']);
        /** @var DriveNodesService $driveNodesService */
        $driveNodesService = DDDService::instance()->getService(DriveNodesService::class);
        /** @var DriveSearchService $driveSearchService */
        $driveSearchService = DDDService::instance()->getService(DriveSearchService::class);

        $this->asAgent(function () use ($driveNodesService, $driveSearchService, $ownDriveSpace): void {
            $rootNode = $driveNodesService->findRootNode($ownDriveSpace);
            self::assertNotNull($rootNode);
            $childNames = static fn(iterable $driveNodes): array => array_map(static fn(DriveNode $driveNode): string => (string)$driveNode->name, [...$driveNodes]);
            self::assertSame(['notes.txt'], $childNames($driveNodesService->findChildren($rootNode)->getElements()), 'findChildren() without the argument: no system folder');
            self::assertSame(['work', 'notes.txt'], $childNames($driveNodesService->findChildren($rootNode, null, 100, true)->getElements()));
            self::assertSame(['notes.txt'], $childNames($driveNodesService->searchNodesByName([(int)$ownDriveSpace->id], 'notes')->getElements()));

            $driveSearchRequest = new DriveSearchRequest();
            $driveSearchRequest->query = 'notes';
            $driveSearchRequest->kinds = [DriveSearchRequest::KIND_FILE];
            $crossSpaceNames = static fn(): array => array_map(static fn($item): string => (string)$item->name, $driveSearchService->searchReadableSpaces($driveSearchRequest, [(int)$ownDriveSpace->id])->items->getElements());
            self::assertSame(['notes.txt'], $crossSpaceNames(), 'not set: hidden also from a manager (the client always sends false)');
            $driveSearchRequest->includeSystem = true;
            $includedNames = $crossSpaceNames();
            sort($includedNames);
            self::assertSame(['notes-draft.txt', 'notes.txt'], $includedNames);
        });
    }
}
