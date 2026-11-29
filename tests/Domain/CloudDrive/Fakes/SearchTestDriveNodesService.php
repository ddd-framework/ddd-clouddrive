<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\Fakes;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItem;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItems;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListQuery;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodes;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\DriveNodesService;
use ReflectionClass;

/**
 * The nodes of every space in memory: the search over several spaces answers the nodes of the spaces it is given whose
 * name holds the words (the query's other conditions are proved on the query builder), and records what it was asked.
 */
class SearchTestDriveNodesService extends DriveNodesService
{
    /** @var DriveNode[] */
    public array $storedNodes = [];

    /** @var int[][] the space ids of every search, in order */
    public array $searchedSpaceIdLists = [];

    /** @var DriveNodeListQuery[] */
    public array $listQueries = [];

    public function __construct()
    {
    }

    public function addNode(int $driveNodeId, int $driveSpaceId, string $name): DriveNode
    {
        /** @var DriveNode $driveNode */
        $driveNode = (new ReflectionClass(DriveNode::class))->newInstanceWithoutConstructor();
        $driveNode->id = $driveNodeId;
        $driveNode->driveSpaceId = $driveSpaceId;
        $driveNode->parentNodeId = 1;
        $driveNode->nodeType = DriveNode::NODE_TYPE_FILE;
        $driveNode->name = $name;
        return $this->storedNodes[] = $driveNode;
    }

    public function findNodesOfSpacesByListQuery(array $driveSpaceIds, DriveNodeListQuery $driveNodeListQuery): DriveNodes
    {
        $this->searchedSpaceIdLists[] = $driveSpaceIds;
        $this->listQueries[] = $driveNodeListQuery;
        $foldedQuery = DriveNode::foldName((string)$driveNodeListQuery->nameQuery);
        $driveNodes = new DriveNodes();
        foreach ($this->storedNodes as $storedNode) {
            if (in_array((int)$storedNode->driveSpaceId, $driveSpaceIds, true) && str_contains(DriveNode::foldName((string)$storedNode->name), $foldedQuery)) {
                $driveNodes->add($storedNode);
            }
        }
        return $driveNodes;
    }

    public function buildListItems(DriveNodes $driveNodes, DriveSpace $driveSpace): DriveNodeListItems
    {
        $driveNodeListItems = new DriveNodeListItems();
        foreach ($driveNodes->getElements() as $driveNode) {
            $driveNodeListItem = new DriveNodeListItem();
            $driveNodeListItem->id = (int)$driveNode->id;
            $driveNodeListItem->driveSpaceId = (int)$driveSpace->id;
            $driveNodeListItem->name = (string)$driveNode->name;
            $driveNodeListItems->add($driveNodeListItem);
        }
        return $driveNodeListItems;
    }
}
