<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\External;

use DDD\Domain\AI\Entities\Connections\AgentConnection;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Libs\Connections\AgentConnectionDriveReach;
use DDD\Domain\AI\Services\Connections\Adapters\DriveAgentConnectionAdapter;
use DDD\Domain\AI\Services\Connections\Adapters\GoogleDocumentsAgentConnectionAdapter;
use DDD\Domain\AI\Services\Connections\AgentConnectionAccess;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAgentStoreService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * The place line of a connected drive names where a change goes: read-only for the shell, but create, rename, move
 * and trash through Agent.Connections.Files (routing.changeExternalFile 2026-11-29: "read-only here" made the model
 * tell the owner the file cannot be renamed).
 */
class ExternalDrivePlaceLineTest extends TestCase
{
    public function testThePlaceLineNamesTheConnectionToolsForAChange(): void
    {
        $agentDriveMount = new AgentDriveMount();
        $agentDriveMount->mountName = 'Vertrieb';
        $agentConnection = (new ReflectionClass(AgentConnection::class))->newInstanceWithoutConstructor();
        $agentConnection->displayName = 'Test-Postfach';
        $agentConnection->externalAddress = 'owner@fake.invalid';
        $driveReach = new AgentConnectionDriveReach(
            $agentConnection,
            $this->createMock(AgentConnectionAccess::class),
            $this->createMock(DriveAgentConnectionAdapter::class),
            $this->createMock(GoogleDocumentsAgentConnectionAdapter::class)
        );
        $externalDriveAgentStoreService = (new ReflectionClass(ExternalDriveAgentStoreService::class))->newInstanceWithoutConstructor();

        $placeLine = $externalDriveAgentStoreService->buildPlaceLine($agentDriveMount, $driveReach, 'Test-Postfach · Vertrieb');

        self::assertSame('drivespaces/Vertrieb · Google Drive "Test-Postfach · Vertrieb" · connection Test-Postfach · account owner@fake.invalid · read-only for the shell; create, rename, move, trash: Agent.Connections.Files', $placeLine);
        self::assertStringNotContainsString('read-only here', $placeLine);

        // a released folder named with a text-direction character: the model reads it visibly
        $spoofedPlaceLine = $externalDriveAgentStoreService->buildPlaceLine($agentDriveMount, $driveReach, "Test-Postfach · Rech\u{202E}nungen");
        self::assertStringContainsString('Google Drive "Test-Postfach · Rech<U+202E>nungen"', $spoofedPlaceLine);
    }
}
