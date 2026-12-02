<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services;

use DDD\Domain\CloudDrive\Entities\Settings\DriveServiceSettings;
use DDD\Domain\CloudDrive\Entities\Settings\DriveSpaceKindSettings;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient;
use DDD\Infrastructure\Exceptions\Exception;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;

/**
 * The drive service's settings a client needs (L2 `GET /settings`), read once per process and kept for
 * {@see self::CACHE_SECONDS} (a long-running worker sees a changed deployment after that).
 */
class DriveServiceSettingsService extends Service
{
    public const int CACHE_SECONDS = 600;

    protected ?DriveServiceSettings $driveServiceSettings = null;

    protected int $loadedAt = 0;

    /**
     * @throws Exception when the service cannot be asked
     */
    public function getSettings(): DriveServiceSettings
    {
        if ($this->driveServiceSettings === null || time() - $this->loadedAt > self::CACHE_SECONDS) {
            $driveServiceResponse = $this->getDriveServiceClient()->requestJson('GET', '/settings');
            $this->driveServiceSettings = $driveServiceResponse->hydrateBody(DriveServiceSettings::class);
            $this->loadedAt = time();
        }
        return $this->driveServiceSettings;
    }

    /** Sets the settings without asking the service (tests, a host that pins them) */
    public function setSettings(?DriveServiceSettings $driveServiceSettings): void
    {
        $this->driveServiceSettings = $driveServiceSettings;
        $this->loadedAt = $driveServiceSettings !== null ? time() : 0;
    }

    public function reset(): void
    {
        $this->setSettings(null);
    }

    /** The defaults of a space kind, falling back to the kind `default`; null when the service names neither */
    public function findSpaceKindSettings(string $spaceKind): ?DriveSpaceKindSettings
    {
        $spaceKinds = $this->getSettings()->spaceKinds;
        return $spaceKinds->findByKind($spaceKind) ?? $spaceKinds->findByKind('default');
    }

    /** One setting of a space kind (`label`, `quotaBytes`, `maxFileSizeBytes`, `keptVersions` …), falling back to `default` */
    public function findSpaceKindSetting(string $spaceKind, string $settingName): mixed
    {
        $spaceKinds = $this->getSettings()->spaceKinds;
        foreach ([$spaceKinds->findByKind($spaceKind), $spaceKinds->findByKind('default')] as $driveSpaceKindSettings) {
            if ($driveSpaceKindSettings instanceof DriveSpaceKindSettings && property_exists($driveSpaceKindSettings, $settingName) && $driveSpaceKindSettings->$settingName !== null) {
                return $driveSpaceKindSettings->$settingName;
            }
        }
        return null;
    }

    /** @return string[] names a working copy never commits (L2 `workingCopyExcludedNames`) */
    public function getWorkingCopyExcludedNames(): array
    {
        return array_values(array_map('strval', $this->getSettings()->workingCopyExcludedNames));
    }

    /** @return string[] the names of the system folders (`work`) */
    public function getSystemFolderNames(): array
    {
        return $this->getSettings()->systemFolders->getNames();
    }

    public function getDriveServiceClient(): DriveServiceClient
    {
        /** @var DriveServiceClient $driveServiceClient */
        $driveServiceClient = DDDService::instance()->getService(DriveServiceClient::class);
        return $driveServiceClient;
    }
}
