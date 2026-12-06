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
 * leave them out unless the agent names a folder inside one; the client's `findChildren()` and searches hide them
 * unless asked.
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
            $defaultNames = $crossSpaceNames();
            sort($defaultNames);
            self::assertSame(['notes-draft.txt', 'notes.txt'], $defaultNames, 'not given: a manager sees system nodes, as in the lists');
            $driveSearchRequest->includeSystem = false;
            self::assertSame(['notes.txt'], $crossSpaceNames());
        });
    }
}
