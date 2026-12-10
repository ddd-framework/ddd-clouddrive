<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Installation;

use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Domain\AI\Entities\Installation\AgentInstallationFinding;
use DDD\Domain\AI\Entities\Installation\AgentInstallationFindings;
use DDD\Domain\AI\Services\Installation\AgentInstallationCheckInterface;
use DDD\Domain\CloudDrive\Services\DriveCallContextsService;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceResponse;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use stdClass;
use Throwable;

/**
 * Installation check `driveRenditions` of `app:agent:check-installation` (ddd-agents >= 0.5.0), read from the drive
 * service's status (L1 `GET /system/status`, SYSTEM `system:installation-check`): the Office renditions are switched on
 * on the service, but its rendition message reaches no worker there (`renditionRoutingProblem`) — every file without
 * a stored PDF then answers FAILED. BLOCKING. A service the host cannot reach (not configured, refused, down) is a
 * BLOCKING finding of its own: no drive tool works without it.
 *
 * Registered only beside ddd-agents 0.5.0 or later (`CloudDriveModule::getNamespacesRequiringClasses()`).
 */
class DriveRenditionsInstallationCheckService extends Service implements AgentInstallationCheckInterface
{
    public const string CHECK_NAME = 'driveRenditions';

    /** @var string The subject of a rendition finding: the service's settings key of the renditions */
    public const string FINDING_SUBJECT = 'CloudDrive.Server.settings.officeRenditions';

    /** @var string The subject of an unreachable service: the client's settings of the service */
    public const string SERVICE_FINDING_SUBJECT = 'CloudDrive.settings.service';

    /** @var string The system job of the status call */
    public const string SYSTEM_JOB = 'installation-check';

    public function getInstallationCheckName(): string
    {
        return static::CHECK_NAME;
    }

    public function findInstallationFindings(): AgentInstallationFindings
    {
        $agentInstallationFindings = AgentInstallationFindings::newInstance();
        try {
            $serviceStatus = $this->findServiceStatus();
        } catch (Throwable $statusFailure) {
            $agentInstallationFindings->addFinding(
                static::CHECK_NAME,
                AgentInstallationFinding::SEVERITY_BLOCKING,
                static::SERVICE_FINDING_SUBJECT,
                'The drive service does not answer its status (L1): ' . mb_substr($statusFailure->getMessage(), 0, 300),
                'Set CLOUDDRIVE_SERVER_URL, CLOUDDRIVE_SERVER_API_KEY, CLOUDDRIVE_CONTEXT_KEY_ID, CLOUDDRIVE_CONTEXT_PRIVATE_KEY and CloudDrive.settings.service.hostId, and check that the service runs.'
            );
            return $agentInstallationFindings;
        }
        $renditionRoutingProblem = isset($serviceStatus->renditionRoutingProblem) && is_string($serviceStatus->renditionRoutingProblem) && $serviceStatus->renditionRoutingProblem !== ''
            ? $serviceStatus->renditionRoutingProblem
            : null;
        if ($renditionRoutingProblem === null || !($serviceStatus->renditionsEnabled ?? false)) {
            return $agentInstallationFindings;
        }
        $agentInstallationFindings->addFinding(
            static::CHECK_NAME,
            AgentInstallationFinding::SEVERITY_BLOCKING,
            static::FINDING_SUBJECT,
            'The drive service reports: ' . $renditionRoutingProblem,
            'On the drive service: route the rendition message to its rendition transport and run its worker, or switch the Office renditions off (Devops).'
        );
        return $agentInstallationFindings;
    }

    /** L1 as SYSTEM: the service's status as it sent it */
    protected function findServiceStatus(): stdClass
    {
        /** @var DriveCallContextsService $driveCallContextsService */
        $driveCallContextsService = DDDService::instance()->getService(DriveCallContextsService::class);
        /** @var DriveServiceClient $driveServiceClient */
        $driveServiceClient = DDDService::instance()->getService(DriveServiceClient::class);
        $driveServiceResponse = $driveCallContextsService->runWithContext(
            DriveCallContext::forSystem(static::SYSTEM_JOB),
            $driveServiceClient->requestJson(...), 'GET', '/system/status'
        );
        return $driveServiceResponse->data ?? new stdClass();
    }
}
