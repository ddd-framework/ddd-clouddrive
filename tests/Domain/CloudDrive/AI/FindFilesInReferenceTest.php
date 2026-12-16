<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\AI;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDriveFile;
use DDD\Domain\AI\Entities\Drives\AgentDriveFindRequest;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Entities\Drives\AgentDriveMounts;
use DDD\Domain\AI\Entities\Drives\AgentDrivePath;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveFileFinderService;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveStoreService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support\FixedMountsAgentDriveStoreService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support\PersonalDriveMountingAgentDriveStoreService;
use DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support\RecordingAgentDriveFileFinderService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * findFiles `in` as a reference (`drive/<id>`): it arrives with the own drive's mount and is searched in the mount of
 * the folder's space, resolved like listFiles and readDocument resolve it (the mounts of the call, a host's further
 * drives included). A path `in` stays in the mount it was resolved in.
 */
class FindFilesInReferenceTest extends TestCase
{
    public const int OWN_SPACE_ID = 7;
    public const int SHARED_SPACE_ID = 12;
    public const int PERSONAL_SPACE_ID = 44;

    public function testAFolderReferenceInAMountedSpaceIsSearchedInThatSpace(): void
    {
        $ownDriveMount = static::buildMount(self::OWN_SPACE_ID, '', true);
        $sharedMount = static::buildMount(self::SHARED_SPACE_ID, 'sales', false);
        $store = new FixedMountsAgentDriveStoreService(static::buildMounts($ownDriveMount, $sharedMount));
        $store->driveNodesById[812] = static::buildNode(812, self::SHARED_SPACE_ID, 'Offers', DriveNode::NODE_TYPE_FOLDER);
        $finder = new RecordingAgentDriveFileFinderService($store);
        $offerNode = static::buildNode(813, self::SHARED_SPACE_ID, 'offer-2027.pdf', DriveNode::NODE_TYPE_FILE);
        $finder->answeredNodes->add($offerNode);

        $agentDriveFindResult = $finder->findFiles(new AgentToolCallProvenance(), $ownDriveMount, static::buildRequest('drive/812'));

        self::assertSame([], $finder->requiredSpaceIds, 'no space read: the folder was read under the caller\'s rights, and the search runs in its space');
        self::assertSame(self::SHARED_SPACE_ID, $finder->sentSearches[0]['driveSpaceId']);
        self::assertSame(812, $finder->sentSearches[0]['inFolderId']);
        self::assertSame($sharedMount, $agentDriveFindResult->agentDriveMount);
        self::assertStringStartsWith('drivespaces/sales', $agentDriveFindResult->placeLine);
        self::assertSame(['drivespaces/sales/offer-2027.pdf'], static::findPaths($agentDriveFindResult->agentDriveFiles->getElements()));
    }

    public function testAFolderReferenceInAFurtherDriveOfTheHostStoreIsSearchedThere(): void
    {
        $ownDriveMount = static::buildMount(self::OWN_SPACE_ID, '', true);
        $personalDriveMount = static::buildMount(self::PERSONAL_SPACE_ID, 'my-drive', false);
        $store = new PersonalDriveMountingAgentDriveStoreService(static::buildMounts($ownDriveMount), $personalDriveMount);
        $store->driveNodesById[900] = static::buildNode(900, self::PERSONAL_SPACE_ID, 'Receipts', DriveNode::NODE_TYPE_FOLDER);
        $finder = new RecordingAgentDriveFileFinderService($store);

        $agentDriveFindResult = $finder->findFiles(new AgentToolCallProvenance(), $ownDriveMount, static::buildRequest('drive/900'));

        self::assertSame([], $finder->requiredSpaceIds);
        self::assertSame(self::PERSONAL_SPACE_ID, $finder->sentSearches[0]['driveSpaceId']);
        self::assertSame(900, $finder->sentSearches[0]['inFolderId']);
        self::assertSame($personalDriveMount, $agentDriveFindResult->agentDriveMount);
    }

    public function testTheSameReferenceWithoutTheHostsFurtherDriveIsNotFound(): void
    {
        $ownDriveMount = static::buildMount(self::OWN_SPACE_ID, '', true);
        $store = new FixedMountsAgentDriveStoreService(static::buildMounts($ownDriveMount));
        $store->driveNodesById[900] = static::buildNode(900, self::PERSONAL_SPACE_ID, 'Receipts', DriveNode::NODE_TYPE_FOLDER);
        $finder = new RecordingAgentDriveFileFinderService($store);

        $this->expectException(NotFoundException::class);
        try {
            $finder->findFiles(new AgentToolCallProvenance(), $ownDriveMount, static::buildRequest('drive/900'));
        } finally {
            self::assertSame([], $finder->sentSearches, 'nothing searched');
        }
    }

    public function testAFileReferenceIsRefusedAsNoFolder(): void
    {
        $ownDriveMount = static::buildMount(self::OWN_SPACE_ID, '', true);
        $sharedMount = static::buildMount(self::SHARED_SPACE_ID, 'sales', false);
        $store = new FixedMountsAgentDriveStoreService(static::buildMounts($ownDriveMount, $sharedMount));
        $store->driveNodesById[813] = static::buildNode(813, self::SHARED_SPACE_ID, 'offer-2027.pdf', DriveNode::NODE_TYPE_FILE);
        $finder = new RecordingAgentDriveFileFinderService($store);

        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('"drive/813" is a file; `in` names a folder.');
        $finder->findFiles(new AgentToolCallProvenance(), $ownDriveMount, static::buildRequest('drive/813'));
    }

    public function testAnUnknownOrUnreadableReferenceIsNotFound(): void
    {
        $ownDriveMount = static::buildMount(self::OWN_SPACE_ID, '', true);
        $finder = new RecordingAgentDriveFileFinderService(new FixedMountsAgentDriveStoreService(static::buildMounts($ownDriveMount)));

        $this->expectException(NotFoundException::class);
        $this->expectExceptionMessage('"drive/404" does not exist (or you may not read it).');
        $finder->findFiles(new AgentToolCallProvenance(), $ownDriveMount, static::buildRequest('drive/404'));
    }

    public function testAPathStaysInTheMountItWasResolvedIn(): void
    {
        $ownDriveMount = static::buildMount(self::OWN_SPACE_ID, '', true);
        $sharedMount = static::buildMount(self::SHARED_SPACE_ID, 'sales', false);
        $store = new FixedMountsAgentDriveStoreService(static::buildMounts($ownDriveMount, $sharedMount));
        $store->driveNodesBySpaceAndPath[self::SHARED_SPACE_ID . ':Offers'] = static::buildNode(812, self::SHARED_SPACE_ID, 'Offers', DriveNode::NODE_TYPE_FOLDER);
        $finder = new RecordingAgentDriveFileFinderService($store);

        $agentDriveFindResult = $finder->findFiles(new AgentToolCallProvenance(), $sharedMount, static::buildRequest('Offers'));

        self::assertSame([self::SHARED_SPACE_ID], $finder->requiredSpaceIds);
        self::assertSame(812, $finder->sentSearches[0]['inFolderId']);
        self::assertSame($sharedMount, $agentDriveFindResult->agentDriveMount);
    }

    public function testAPathOfAnotherSpaceIsNoFolderOfTheMount(): void
    {
        $ownDriveMount = static::buildMount(self::OWN_SPACE_ID, '', true);
        $store = new FixedMountsAgentDriveStoreService(static::buildMounts($ownDriveMount));
        $store->driveNodesBySpaceAndPath[self::SHARED_SPACE_ID . ':Offers'] = static::buildNode(812, self::SHARED_SPACE_ID, 'Offers', DriveNode::NODE_TYPE_FOLDER);
        $finder = new RecordingAgentDriveFileFinderService($store);

        $this->expectException(NotFoundException::class);
        $this->expectExceptionMessage('"Offers" is no folder of this drive.');
        $finder->findFiles(new AgentToolCallProvenance(), $ownDriveMount, static::buildRequest('Offers'));
    }

    public function testOnlyAReferenceOfOnePartIsAReference(): void
    {
        self::assertTrue(CloudDriveAgentDriveFileFinderService::isReference('drive/812'));
        self::assertFalse(CloudDriveAgentDriveFileFinderService::isReference('drive/Offers/2027'), 'a folder "drive" of the mount is a path');
        self::assertFalse(CloudDriveAgentDriveFileFinderService::isReference('Offers'));
        self::assertFalse(CloudDriveAgentDriveFileFinderService::isReference(''));
    }

    public function testTheStoreResolvesAReferenceAgainstTheMountsOfTheCall(): void
    {
        $ownDriveMount = static::buildMount(self::OWN_SPACE_ID, '', true);
        $personalDriveMount = static::buildMount(self::PERSONAL_SPACE_ID, 'my-drive', false);
        $store = new PersonalDriveMountingAgentDriveStoreService(static::buildMounts($ownDriveMount), $personalDriveMount);
        $agentDrivePath = new AgentDrivePath();
        $agentDrivePath->argument = 'drive/900';
        $agentDrivePath->reference = 'drive/900';
        $agentDrivePath->agentDriveMount = $ownDriveMount;
        $driveNode = static::buildNode(900, self::PERSONAL_SPACE_ID, 'Receipts', DriveNode::NODE_TYPE_FOLDER);

        self::assertSame($personalDriveMount, $store->requireMountOfNodeOfCall(new AgentToolCallProvenance(), $agentDrivePath, $driveNode));
        $store->driveNodesById[900] = $driveNode;
        self::assertSame($driveNode, $store->findNodeOfReference('drive/900'));
        self::assertNull($store->findNodeOfReference('drive/abc'));
        self::assertNull($store->findNodeOfReference('drive/901'));
    }

    protected static function buildMounts(AgentDriveMount ...$agentDriveMounts): AgentDriveMounts
    {
        $agentDriveMountSet = new AgentDriveMounts();
        foreach ($agentDriveMounts as $agentDriveMount) {
            $agentDriveMountSet->add($agentDriveMount);
        }
        return $agentDriveMountSet;
    }

    protected static function buildMount(int $driveSpaceId, string $mountName, bool $isOwnDrive): AgentDriveMount
    {
        $agentDriveMount = new AgentDriveMount();
        $agentDriveMount->storeName = CloudDriveAgentDriveStoreService::STORE_NAME;
        $agentDriveMount->spaceKey = (string)$driveSpaceId;
        $agentDriveMount->mountName = $mountName;
        $agentDriveMount->title = $isOwnDrive ? 'Admin-Team' : ucfirst($mountName);
        $agentDriveMount->mode = AgentDriveMount::MODE_READ_ONLY;
        $agentDriveMount->isOwnDrive = $isOwnDrive;
        return $agentDriveMount;
    }

    protected static function buildRequest(string $pathInMount): AgentDriveFindRequest
    {
        $agentDriveFindRequest = new AgentDriveFindRequest();
        $agentDriveFindRequest->query = '';
        $agentDriveFindRequest->kinds = [];
        $agentDriveFindRequest->limit = 20;
        $agentDriveFindRequest->pathInMount = $pathInMount;
        return $agentDriveFindRequest;
    }

    protected static function buildNode(int $driveNodeId, int $driveSpaceId, string $name, string $nodeType): DriveNode
    {
        /** @var DriveNode $driveNode */
        $driveNode = (new ReflectionClass(DriveNode::class))->newInstanceWithoutConstructor();
        $driveNode->id = $driveNodeId;
        $driveNode->driveSpaceId = $driveSpaceId;
        $driveNode->parentNodeId = 1;
        $driveNode->name = $name;
        $driveNode->nodeType = $nodeType;
        $driveNode->contentType = $nodeType === DriveNode::NODE_TYPE_FILE ? 'application/pdf' : null;
        return $driveNode;
    }

    /** @param AgentDriveFile[] $agentDriveFiles */
    protected static function findPaths(array $agentDriveFiles): array
    {
        return array_map(static fn(AgentDriveFile $agentDriveFile): string => $agentDriveFile->path, $agentDriveFiles);
    }
}
