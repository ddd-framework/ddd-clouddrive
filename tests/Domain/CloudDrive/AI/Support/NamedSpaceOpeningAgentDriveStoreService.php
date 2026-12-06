<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support;

use DDD\Domain\AI\Entities\AgentSpaces\AgentSpace;
use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Entities\Drives\AgentDriveMounts;
use DDD\Domain\CloudDrive\Entities\AI\Mounts\DriveSpaceMount;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\AI\DriveSpaceMountResolverService;
use DDD\Domain\CloudDrive\Services\DriveCallContextsService;
use DDD\Domain\CloudDrive\Services\DriveSpacesService;

/**
 * A host's drive store of the tests: opens one space by name through the host hook (the mode the host grants), acts
 * as a fixed audience, has an optional scratch drive and no drive service. Without a space it keeps the default hook.
 */
class NamedSpaceOpeningAgentDriveStoreService extends ExternalMountsOnlyAgentDriveStoreService
{
    /** @var DriveSpace|null The space the host opens by name; null = the package's default hook */
    public ?DriveSpace $namedDriveSpace = null;

    public string $grantedMode = AgentDriveMount::MODE_READ_WRITE;

    public string $agentAudience = DriveSpace::AUDIENCE_INTERNAL;

    public ?DriveSpace $scratchDriveSpace = null;

    /** @var string[] The mount names the host hook was asked for */
    public array $askedMountNames = [];

    public function __construct()
    {
        parent::__construct(new AgentDriveMounts());
    }

    public function findScratchDriveSpaceOfCall(AgentToolCallProvenance $callProvenance): ?DriveSpace
    {
        return $this->scratchDriveSpace;
    }

    protected function findNamedDriveSpaceMountOfCall(AgentToolCallProvenance $callProvenance, AgentSpace $agentSpace, string $mountName): ?DriveSpaceMount
    {
        $this->askedMountNames[] = $mountName;
        if ($this->namedDriveSpace === null) {
            return parent::findNamedDriveSpaceMountOfCall($callProvenance, $agentSpace, $mountName);
        }
        $driveSpaceMount = new DriveSpaceMount();
        $driveSpaceMount->driveSpace = $this->namedDriveSpace;
        $driveSpaceMount->mode = $this->grantedMode;
        $driveSpaceMount->audienceDescription = $this->namedDriveSpace->isShared() ? 'partner users of the record' : null;
        return $driveSpaceMount;
    }

    protected function getDriveSpaceMountResolverService(): DriveSpaceMountResolverService
    {
        $agentAudience = $this->agentAudience;
        return new class ($agentAudience) extends DriveSpaceMountResolverService {
            public function __construct(protected string $fixedAudience)
            {
            }

            public function findAgentAudienceOfCall(AgentToolCallProvenance $callProvenance): string
            {
                return $this->fixedAudience;
            }
        };
    }

    protected ?DriveCallContextsService $fixedAudienceCallContextsService = null;

    protected function getDriveCallContextsService(): DriveCallContextsService
    {
        return $this->fixedAudienceCallContextsService ??= new class () extends DriveCallContextsService {
            protected string $fixedAudience = DriveSpace::AUDIENCE_INTERNAL;

            public function setCurrentAudience(string $audience): void
            {
                $this->fixedAudience = $audience;
            }

            public function getCurrentAudience(): string
            {
                return $this->fixedAudience;
            }
        };
    }

    protected function getDriveSpacesService(): DriveSpacesService
    {
        return new DriveSpacesService();
    }
}
