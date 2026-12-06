<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\Common\Entities\Files\Sources\FileFamily;
use DDD\Domain\Common\Entities\MediaItems\AIImageKind;
use DDD\Tests\CloudDrive\Domain\CloudDrive\Fakes\FixedPathCloudDriveFileSourceService;
use PHPUnit\Framework\TestCase;

/**
 * The file source `drive` takes a picture's width, height and AI mark from the node (measured by the drive service),
 * so Core's pixel cap refuses a huge picture before its bytes are read; while a newer version waits for its scan, the
 * node's facts are that version's and stay unknown here.
 */
class DriveFileSourcePictureFactsTest extends TestCase
{
    public function testThePictureFactsComeFromTheNode(): void
    {
        $fileFacts = (new FixedPathCloudDriveFileSourceService())->buildFileFactsOfNode($this->buildPictureNode(), $this->buildSpace());
        self::assertSame('drive/41', $fileFacts->fileReference->toString());
        self::assertSame(FileFamily::IMAGE, $fileFacts->family);
        self::assertSame([6000, 4000, AIImageKind::GENERATED], [$fileFacts->width, $fileFacts->height, $fileFacts->aiImageKind]);
    }

    public function testANodeWithoutPictureFactsLeavesThemUnknown(): void
    {
        $driveNode = $this->buildPictureNode();
        $driveNode->imageWidth = null;
        $driveNode->imageHeight = null;
        $driveNode->aiImageKind = null;
        $fileFacts = (new FixedPathCloudDriveFileSourceService())->buildFileFactsOfNode($driveNode, $this->buildSpace());
        self::assertSame([null, null, null], [$fileFacts->width, $fileFacts->height, $fileFacts->aiImageKind], 'a file written before the service measured');
    }

    public function testAPendingNewerVersionLeavesThePictureFactsUnknown(): void
    {
        $driveNode = $this->buildPictureNode();
        $driveNode->latestVersionId = 8;
        $fileFacts = (new FixedPathCloudDriveFileSourceService())->buildFileFactsOfNode($driveNode, $this->buildSpace());
        self::assertSame([null, null, null], [$fileFacts->width, $fileFacts->height, $fileFacts->aiImageKind], 'the node describes the waiting version, not the one read');
    }

    public function testAnUnknownMarkIsDropped(): void
    {
        $driveNode = $this->buildPictureNode();
        $driveNode->aiImageKind = 'SOMETHING_ELSE';
        $fileFacts = (new FixedPathCloudDriveFileSourceService())->buildFileFactsOfNode($driveNode, $this->buildSpace());
        self::assertNull($fileFacts->aiImageKind);
        self::assertSame(6000, $fileFacts->width);
    }

    protected function buildPictureNode(): DriveNode
    {
        $driveNode = new DriveNode();
        $driveNode->id = 41;
        $driveNode->driveSpaceId = 3;
        $driveNode->nodeType = DriveNode::NODE_TYPE_FILE;
        $driveNode->name = 'cover.jpg';
        $driveNode->contentType = 'image/jpeg';
        $driveNode->sizeBytes = 2048;
        $driveNode->currentVersionId = 7;
        $driveNode->latestVersionId = 7;
        $driveNode->imageWidth = 6000;
        $driveNode->imageHeight = 4000;
        $driveNode->aiImageKind = AIImageKind::GENERATED;
        return $driveNode;
    }

    protected function buildSpace(): DriveSpace
    {
        $driveSpace = new DriveSpace();
        $driveSpace->id = 3;
        $driveSpace->title = 'Pictures';
        $driveSpace->audience = DriveSpace::AUDIENCE_INTERNAL;
        return $driveSpace;
    }
}
