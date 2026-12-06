<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Integration\Agents;

use DDD\Domain\AI\Entities\Drives\AgentDriveFile;
use DDD\Domain\AI\Entities\Drives\AgentDriveFindRequest;
use DDD\Domain\AI\Entities\Evals\AgentEvalScope;
use DDD\Domain\AI\Entities\Evals\AgentEvalScratchFile;
use DDD\Domain\AI\Entities\Evals\AgentEvalScratchFiles;
use DDD\Domain\AI\Interfaces\AIConversationProgressReporterInterface;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\Common\Entities\Accounts\Account;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveFileFinderService;
use DDD\Domain\CloudDrive\Services\AI\DriveSpaceMountResolverService;
use DDD\Domain\CloudDrive\Services\AI\Eval\CloudDriveEvalWorkspaceParticipantService;
use DDD\Domain\CloudDrive\Services\Files\CloudDriveFileSourceService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Tests\CloudDrive\Integration\Agents\Support\AgentDriveServerTestCase;
use ReflectionClass;

/**
 * findFiles on the service's node search (C3, stems and tags on the client), an eval case's scratch drive (K1
 * `evalScratch:<key>`, seeds as SYSTEM with origin MIGRATED, erased at the end) and the drive as a file source of the
 * agent's other tools (C7 facts, D4 bytes)
 */
class AgentDriveFinderEvalAndFileSourceIntegrationTest extends AgentDriveServerTestCase
{
    public function testFilesAreFoundByNameStemKindAndTag(): void
    {
        $librarySpace = $this->createLibrary([
            'Codes/Gewinncodes.csv' => "code\nA1",
            'Codes/Gewinncode-Liste.pdf' => '%PDF-1.7 codes',
            'Notes/Notizen.txt' => 'notes',
        ]);
        $libraryMount = $this->findMountOfSpace($this->findMounts(), $librarySpace);
        $finder = new CloudDriveAgentDriveFileFinderService();

        $names = $this->asAgent(function () use ($finder, $libraryMount): array {
            $agentDriveFindRequest = new AgentDriveFindRequest();
            $agentDriveFindRequest->query = 'Gewinncodes';
            return array_map(static fn(AgentDriveFile $agentDriveFile): string => $agentDriveFile->name, $finder->findFiles($this->buildProvenance(), $libraryMount, $agentDriveFindRequest)->agentDriveFiles->getElements());
        });
        self::assertSame('Gewinncodes.csv', $names[0] ?? null, 'the exact hit first');
        self::assertContains('Gewinncode-Liste.pdf', $names, 'the stem finds the singular');
        self::assertNotContains('Notizen.txt', $names);

        $pdfNames = $this->asAgent(function () use ($finder, $libraryMount): array {
            $agentDriveFindRequest = new AgentDriveFindRequest();
            $agentDriveFindRequest->kinds = [AgentDriveFindRequest::KIND_PDF];
            $agentDriveFindRequest->pathInMount = 'Codes';
            return array_map(static fn(AgentDriveFile $agentDriveFile): string => $agentDriveFile->name, $finder->findFiles($this->buildProvenance(), $libraryMount, $agentDriveFindRequest)->agentDriveFiles->getElements());
        });
        self::assertSame(['Gewinncode-Liste.pdf'], $pdfNames);

        $taggedNames = $this->asAgent(function () use ($finder, $libraryMount): array {
            $agentDriveFindRequest = new AgentDriveFindRequest();
            $agentDriveFindRequest->tags = ['nothing-tagged'];
            return $finder->findFiles($this->buildProvenance(), $libraryMount, $agentDriveFindRequest)->agentDriveFiles->getElements();
        });
        self::assertSame([], $taggedNames);
    }

    public function testAnEvalCaseGetsASeededScratchDriveThatIsErasedAtItsEnd(): void
    {
        $workspaceKey = 'eval-' . bin2hex(random_bytes(5));
        $scratchFiles = new AgentEvalScratchFiles();
        foreach (['input/brief.md' => '# Brief', '../escape.txt' => 'x'] as $path => $content) {
            $scratchFile = new AgentEvalScratchFile();
            $scratchFile->path = $path;
            $scratchFile->content = $content;
            $scratchFiles->add($scratchFile);
        }
        $progressReporter = new class () implements AIConversationProgressReporterInterface {
            public function reportProgress(string $progressLine): void
            {
            }
        };
        /** @var Account $ownerAccount */
        $ownerAccount = (new ReflectionClass(Account::class))->newInstanceWithoutConstructor();
        $ownerAccount->id = $this->accountId;
        $agentEvalScope = AgentEvalScope::forAgentSpace(null, $ownerAccount);
        $participant = new CloudDriveEvalWorkspaceParticipantService();

        $preparedLines = $participant->prepareWorkspaceOfCase($agentEvalScope, $workspaceKey, $scratchFiles, $progressReporter);

        self::assertStringStartsWith('drive: scratch space ', $preparedLines[0]);
        self::assertContains('drive: seeded input/brief.md', $preparedLines);
        self::assertStringStartsWith('[ERROR] drive: ../escape.txt', $preparedLines[2] ?? '', 'a refused seed is reported, the case goes on');
        $scratchSpace = $this->asSystem(fn(): ?DriveSpace => static::getServiceCalls()->findSpaceByKey(DriveSpaceMountResolverService::buildScratchSpaceKey($workspaceKey)));
        self::assertSame(CloudDriveEvalWorkspaceParticipantService::SCRATCH_SPACE_KIND, $scratchSpace?->spaceKind);
        $seededNode = $this->asSystem(fn() => static::getStore()->findNodeOfPath($scratchSpace, static::buildPath($this->findOwnDriveMount($this->findMounts()), 'input/brief.md')));
        self::assertSame('MIGRATED', $seededNode?->origin);

        // the call of the case runs on the scratch drive: it is the own drive there
        $evalProvenance = $this->buildProvenance();
        $evalProvenance->workspaceKey = $workspaceKey;
        $ownDriveMount = $this->asAgent(fn() => $this->findOwnDriveMount(static::getStore()->findMountsOfCall($evalProvenance)));
        self::assertSame((string)$scratchSpace->id, (string)$ownDriveMount->spaceKey);

        $participant->cleanUpWorkspaceOfCase($workspaceKey, $progressReporter);
        self::assertNull($this->asSystem(fn(): ?DriveSpace => static::getServiceCalls()->findSpaceByKey(DriveSpaceMountResolverService::buildScratchSpaceKey($workspaceKey))), 'erased');
        self::assertSame([], $participant->cleanUpWorkspaceOfCase($workspaceKey, $progressReporter), 'a second clean-up finds nothing');
    }

    public function testTheDriveIsAFileSourceOfItsReadableFiles(): void
    {
        $librarySpace = $this->createLibrary(['Brand/brief.txt' => 'hello source']);
        $libraryMount = $this->findMountOfSpace($this->findMounts(), $librarySpace);
        $briefNodeId = (int)$this->asAgent(fn() => static::getStore()->findNodeOfPath($librarySpace, static::buildPath($libraryMount, 'Brand/brief.txt')))?->id;
        $fileSource = new CloudDriveFileSourceService();

        $this->asAgent(function () use ($fileSource, $briefNodeId): void {
            $fileFactsSet = $fileSource->findFilesFacts([(string)$briefNodeId, '999999999', 'x']);
            self::assertSame(1, $fileFactsSet->count());
            self::assertSame('brief.txt', $fileFactsSet->first()->name);
            $fileContent = $fileSource->readFileContent((string)$briefNodeId, 1024);
            self::assertSame('hello source', $fileContent->getContent());
            self::assertSame(hash('sha256', 'hello source'), $fileContent->fileFacts->sha256);
            try {
                $fileSource->readFileContent((string)$briefNodeId, 4);
                self::fail('A file over the limit is refused.');
            } catch (BadRequestException) {
            }
        });
        // a caller without the library's grant finds nothing
        $this->expectException(NotFoundException::class);
        $this->asUser('account:1', [], [], fn() => $fileSource->readFileContent((string)$briefNodeId, 1024));
    }
}
