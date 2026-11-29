<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\External;

use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAgentStoreService;

/**
 * External mounts are named as the owner says them (routing misses: the model guessed drivespaces/vertrieb while the
 * mount was Test-Postfach-Vertrieb-8228): the released folder's name, the whole title where two share it, the
 * numbered name only as the last way; a reserved name is never taken.
 */
class ExternalDriveMountNamesTest extends ExternalDriveAdminTestCase
{
    public function testTheFolderNameWinsTheTitleSeparatesTwinsTheNumberIsTheLastWay(): void
    {
        $titlesBySpaceId = [1 => 'Test-Postfach · Vertrieb', 2 => 'Test-Postfach · Marketing', 3 => 'Test-Postfach-2 · Marketing', 4 => 'Team · library', 5 => 'Test-Postfach-2'];
        $mountNames = ExternalDriveAgentStoreService::buildReadableMountNames($titlesBySpaceId, array_map(static fn (int $spaceId): string => 'numbered-' . $spaceId, array_combine(array_keys($titlesBySpaceId), array_keys($titlesBySpaceId))));
        self::assertSame('Vertrieb', $mountNames[1]);
        self::assertSame('Test-Postfach-Marketing', $mountNames[2]);
        self::assertSame('Test-Postfach-2-Marketing', $mountNames[3]);
        self::assertSame('Team-library', $mountNames[4], 'library is reserved for the library mount');
        self::assertSame('Test-Postfach-2', $mountNames[5]);
        self::assertSame('Verträge-2026', ExternalDriveAgentStoreService::slugMountName('Verträge 2026'));
    }
}
