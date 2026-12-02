<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\Installation;

use DDD\Domain\AI\Entities\Installation\AgentInstallationFinding;
use DDD\Domain\AI\Services\Installation\AgentFeatureTableConditionProvider;
use DDD\Domain\AI\Services\Installation\AgentInstallationCheckInterface;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalSpace;
use DDD\Domain\CloudDrive\Services\Installation\DriveFeatureTableConditionProviderService;
use DDD\Domain\CloudDrive\Services\Installation\DriveRenditionsInstallationCheckService;
use DDD\Modules\CloudDrive\CloudDriveModule;
use DDD\Tests\CloudDrive\Unit\Agents\Support\RecordingDriveService;
use PHPUnit\Framework\TestCase;

/**
 * The installation part of ddd-agents' `app:agent:check-installation` after the cut: the renditions finding comes
 * from the service's status (L1), an unreachable service is BLOCKING; the host keeps only the external drives' mirror
 * tables, required while the service is configured and AgentConnections is on
 */
class DriveInstallationChecksTest extends TestCase
{
    protected ?RecordingDriveService $recordingDriveService = null;

    protected function tearDown(): void
    {
        $this->recordingDriveService?->uninstall();
        parent::tearDown();
    }

    public function testRenditionsRoutedNowhereOnTheServiceAreBlocking(): void
    {
        $this->installStatus(['renditionsEnabled' => true, 'renditionRoutingProblem' => 'DriveOfficeRenditionMessage is routed to no transport.']);
        $agentInstallationFindings = (new DriveRenditionsInstallationCheckService())->findInstallationFindings();
        self::assertSame(['GET /api/drive/system/status'], $this->recordingDriveService->listCalls());
        $agentInstallationFinding = $agentInstallationFindings->first();
        self::assertSame(AgentInstallationFinding::SEVERITY_BLOCKING, $agentInstallationFinding->severity);
        self::assertStringContainsString('routed to no transport', $agentInstallationFinding->message);
        $contextHeader = $this->recordingDriveService->requests[0]['headers']['x-drive-context'] ?? '';
        $claims = json_decode((string)base64_decode(strtr(explode('.', $contextHeader)[1] ?? '', '-_', '+/')), true);
        self::assertSame('SYSTEM', $claims['mode'] ?? null, 'L1 is a SYSTEM route');
        self::assertSame('system:installation-check', $claims['principalKey'] ?? null);
    }

    public function testNoFindingWhileRenditionsAreRoutedOrSwitchedOff(): void
    {
        foreach ([['renditionsEnabled' => true, 'renditionRoutingProblem' => null], ['renditionsEnabled' => false, 'renditionRoutingProblem' => 'not routed']] as $serviceStatus) {
            $this->installStatus($serviceStatus);
            self::assertSame(0, (new DriveRenditionsInstallationCheckService())->findInstallationFindings()->count());
            $this->recordingDriveService->uninstall();
        }
    }

    public function testAServiceThatDoesNotAnswerIsBlocking(): void
    {
        $this->recordingDriveService = new RecordingDriveService(static fn(): array => [401, ['error' => 'Unknown credential.']]);
        $this->recordingDriveService->install();
        $agentInstallationFinding = (new DriveRenditionsInstallationCheckService())->findInstallationFindings()->first();
        self::assertSame(AgentInstallationFinding::SEVERITY_BLOCKING, $agentInstallationFinding->severity);
        self::assertSame(DriveRenditionsInstallationCheckService::SERVICE_FINDING_SUBJECT, $agentInstallationFinding->subject);
    }

    public function testOnlyTheMirrorTablesOfExternalDrivesStayInTheHost(): void
    {
        self::assertSame(
            ['DriveExternalItem', 'DriveExternalRendition', 'DriveExternalSpace'],
            array_map(static fn(string $className): string => substr((string)strrchr($className, '\\'), 1), DriveFeatureTableConditionProviderService::EXTERNAL_DRIVE_TABLE_ENTITY_CLASSES)
        );
        self::assertFalse(defined(DriveFeatureTableConditionProviderService::class . '::DRIVE_TABLE_ENTITY_CLASSES'), 'the drive tables live in the service');
        $switchableProvider = new class () extends DriveFeatureTableConditionProviderService {
            public bool $driveEnabled = false;
            public bool $agentConnectionsEnabled = false;

            protected function isDriveEnabled(): bool
            {
                return $this->driveEnabled;
            }

            protected function areAgentConnectionsEnabled(): bool
            {
                return $this->agentConnectionsEnabled;
            }
        };
        foreach ([[false, false, false], [true, false, false], [false, true, false], [true, true, true]] as [$driveEnabled, $agentConnectionsEnabled, $isRequired]) {
            $switchableProvider->driveEnabled = $driveEnabled;
            $switchableProvider->agentConnectionsEnabled = $agentConnectionsEnabled;
            $reason = $switchableProvider->getFeatureTableConditions()->findReasonTableIsNotRequired(DriveExternalSpace::class, []);
            self::assertSame($isRequired, $reason === null, json_encode([$driveEnabled, $agentConnectionsEnabled]));
        }
    }

    public function testTheDriveIsEnabledWhenItsServiceIsConfigured(): void
    {
        $exposedProvider = new class () extends DriveFeatureTableConditionProviderService {
            public function isEnabled(): bool
            {
                return $this->isDriveEnabled();
            }
        };
        RecordingDriveService::getDriveServiceClient()->setSettings([]);
        self::assertFalse($exposedProvider->isEnabled());
        RecordingDriveService::getDriveServiceClient()->setSettings(['url' => 'http://drive.test']);
        self::assertTrue($exposedProvider->isEnabled());
        RecordingDriveService::getDriveServiceClient()->setSettings([]);
    }

    public function testTheInstallationPartRegistersOnlyBesideTheAgentPackagePort(): void
    {
        $namespacesRequiringClasses = CloudDriveModule::getNamespacesRequiringClasses();
        self::assertSame(CloudDriveModule::FEATURE_TABLE_CONDITION_PROVIDER_CLASS, $namespacesRequiringClasses['DDD\\Domain\\CloudDrive\\Services\\Installation\\'] ?? null);
        self::assertSame(AgentFeatureTableConditionProvider::class, CloudDriveModule::FEATURE_TABLE_CONDITION_PROVIDER_CLASS);
        self::assertTrue(is_subclass_of(DriveRenditionsInstallationCheckService::class, AgentInstallationCheckInterface::class));
    }

    /** @param array<string, mixed> $serviceStatus */
    protected function installStatus(array $serviceStatus): void
    {
        $this->recordingDriveService = new RecordingDriveService(static fn(): array => [200, $serviceStatus + [
            'scannerName' => 'clamd', 'isScannerReachable' => true, 'ingestBacklog' => 0, 'bulkIngestBacklog' => 0, 'staleTransferIds' => [],
        ]]);
        $this->recordingDriveService->install();
    }
}
