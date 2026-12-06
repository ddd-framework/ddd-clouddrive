<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Spaces;

use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaces;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpacesAnswer;
use DDD\Domain\CloudDrive\Services\DriveSpacesService;
use PHPUnit\Framework\TestCase;

/** `findSpacesByScopeKeys()` asks the space query with the unique, non-empty scope keys, and nothing for none */
class DriveSpacesByScopeKeysTest extends TestCase
{
    public function testTheQueryCarriesTheUniqueScopeKeysAndNoKeysAskNothing(): void
    {
        $driveSpacesService = new class extends DriveSpacesService {
            /** @var array<int, array<string, mixed>> */
            public array $queriedBodies = [];

            public function __construct()
            {
            }

            protected function querySpaces(array $body): DriveSpacesAnswer
            {
                $this->queriedBodies[] = $body;
                $driveSpace = new DriveSpace();
                $driveSpace->id = 7;
                $driveSpacesAnswer = new DriveSpacesAnswer();
                $driveSpacesAnswer->driveSpaces = new DriveSpaces();
                $driveSpacesAnswer->driveSpaces->add($driveSpace);
                return $driveSpacesAnswer;
            }
        };

        self::assertSame(0, $driveSpacesService->findSpacesByScopeKeys(['', ''])->count());
        self::assertSame([], $driveSpacesService->queriedBodies, 'no keys ask nothing');

        $driveSpaces = $driveSpacesService->findSpacesByScopeKeys(['agentDrive:location:42', 'agentDrive:location:42', '']);
        self::assertSame(7, (int)$driveSpaces->first()->id);
        self::assertSame([['scopeKeys' => ['agentDrive:location:42'], 'withUsage' => false]], $driveSpacesService->queriedBodies);
    }
}
