<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Installation;

use DDD\Domain\AI\Entities\Installation\AgentFeatureTableCondition;
use DDD\Domain\AI\Entities\Installation\AgentFeatureTableConditions;
use DDD\Domain\AI\Services\Installation\AgentFeatureTableConditionProvider;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalItem;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalRendition;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalSpace;
use DDD\Domain\AI\Entities\Connections\AgentConnectionsConfiguration;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient;
use DDD\Modules\CloudDrive\CloudDriveModule;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;

/**
 * The tables the drive client keeps in the host for `app:agent:check-installation` of ddd-agents (>= 0.5.0). Since
 * 0.10.0 the drive's own tables live in the drive service (contract E3a: no host creates them); what stays in the host
 * are the mirror tables of external drives (E9), required only while the drive is enabled — its service
 * is configured (`CloudDrive.settings.service.url` / `CLOUDDRIVE_SERVER_BASE_URL`) — and AgentConnections of ddd-agents
 * is switched on. Registered only beside ddd-agents 0.5.0 or later (`CloudDriveModule::getNamespacesRequiringClasses()`).
 */
class DriveFeatureTableConditionProviderService extends Service implements AgentFeatureTableConditionProvider
{
    /** @var string What reads the external drive tables, for the reason of the check */
    public const string EXTERNAL_DRIVE_FEATURE_DESCRIPTION = 'external drives (the cloud drive service CloudDrive.settings.service.url and AgentConnections of ddd-agents, AI.agentConnections.enabled)';

    /** @var string[] The tables only external drives read: required while the drive AND AgentConnections are enabled */
    public const array EXTERNAL_DRIVE_TABLE_ENTITY_CLASSES = [
        DriveExternalItem::class,
        DriveExternalRendition::class,
        DriveExternalSpace::class,
    ];

    public function getFeatureTableConditions(): AgentFeatureTableConditions
    {
        $agentFeatureTableConditions = new AgentFeatureTableConditions();
        $areExternalDrivesEnabled = $this->isDriveEnabled() && $this->areAgentConnectionsEnabled();
        foreach (static::EXTERNAL_DRIVE_TABLE_ENTITY_CLASSES as $entityClassName) {
            $externalDriveTableCondition = AgentFeatureTableCondition::create($entityClassName, static::EXTERNAL_DRIVE_FEATURE_DESCRIPTION, $areExternalDrivesEnabled);
            $agentFeatureTableConditions->add($externalDriveTableCondition);
        }
        return $agentFeatureTableConditions;
    }

    /** AgentConnections of ddd-agents is installed and switched on */
    protected function areAgentConnectionsEnabled(): bool
    {
        return class_exists(CloudDriveModule::AGENT_CONNECTIONS_CLASS) && AgentConnectionsConfiguration::current()->isEnabled();
    }

    /** Whether the drive is enabled: the URL of its service is configured (reads configuration only, never calls it) */
    protected function isDriveEnabled(): bool
    {
        /** @var DriveServiceClient $driveServiceClient */
        $driveServiceClient = DDDService::instance()->getService(DriveServiceClient::class);
        return trim((string)$driveServiceClient->getSetting('url', '')) !== '';
    }
}
