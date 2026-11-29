<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\Fakes;

use DDD\Domain\Base\Entities\EntitySet;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaces;

/**
 * The spaces the caller reads, as the drive's space rights would answer them (`findAll` under the rights): the test
 * names them. It may even name an external space, so a test proves the search leaves it out on its own.
 */
class SearchTestDriveSpacesService extends ExternalTestDriveSpacesService
{
    /** @var int[] the spaces the rights let the caller read */
    public array $readableSpaceIds = [];

    public function findAll(?int $offset = null, ?int $limit = null, bool $useEntityRegistrCache = true): ?EntitySet
    {
        $driveSpaces = new DriveSpaces();
        foreach (array_slice($this->readableSpaceIds, (int)$offset, $limit) as $readableSpaceId) {
            if (isset($this->spacesById[$readableSpaceId])) {
                $driveSpace = $this->spacesById[$readableSpaceId];
                $driveSpaces->add($driveSpace);
            }
        }
        return $driveSpaces;
    }
}
