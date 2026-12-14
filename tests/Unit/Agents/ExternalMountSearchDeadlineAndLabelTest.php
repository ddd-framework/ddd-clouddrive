<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents;

use DDD\Domain\AI\Entities\Drives\AgentDriveFindRequest;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAgentStoreService;
use PHPUnit\Framework\TestCase;

/** A connected drive's search stops mirroring hits at the search's deadline; its mounts name their provider's drive */
class ExternalMountSearchDeadlineAndLabelTest extends TestCase
{
    public function testTheDeadlineOfASearchOverSeveralPlacesIsRead(): void
    {
        if (!property_exists(AgentDriveFindRequest::class, 'searchDeadlineHr')) {
            self::markTestSkipped('ddd-agents without search deadlines');
        }
        $agentDriveFindRequest = new AgentDriveFindRequest();
        self::assertFalse(ExternalDriveAgentStoreService::isFindDeadlinePassed($agentDriveFindRequest), 'no deadline: never passed');
        $agentDriveFindRequest->searchDeadlineHr = hrtime(true) + 5_000_000_000;
        self::assertFalse(ExternalDriveAgentStoreService::isFindDeadlinePassed($agentDriveFindRequest));
        $agentDriveFindRequest->searchDeadlineHr = hrtime(true) - 1;
        self::assertTrue(ExternalDriveAgentStoreService::isFindDeadlinePassed($agentDriveFindRequest));
    }

    public function testTheDriveOfAProviderIsNamedForPeople(): void
    {
        self::assertSame('Google Drive', ExternalDriveAgentStoreService::buildDriveNameOfProvider('GOOGLE'));
        self::assertSame('Google Drive', ExternalDriveAgentStoreService::buildDriveNameOfProvider('FAKE'), 'the fake provider stands in for Google Drive');
        self::assertSame('Dropbox drive', ExternalDriveAgentStoreService::buildDriveNameOfProvider('DROPBOX'));
    }
}
