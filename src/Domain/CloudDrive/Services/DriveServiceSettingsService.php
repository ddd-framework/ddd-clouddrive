<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services;

use DDD\Domain\CloudDrive\Entities\Settings\DriveScanLimitBreach;
use DDD\Domain\CloudDrive\Entities\Settings\DriveServiceSettings;
use DDD\Domain\CloudDrive\Entities\Settings\DriveSpaceKindSettings;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient;
use DDD\Infrastructure\Exceptions\Exception;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use Throwable;
use DDD\Domain\Base\Repo\DB\Doctrine\Scopes\ScopeBoundServiceStateInterface;

/**
 * The drive service's settings a client needs (L2 `GET /settings`), read once per process and kept for
 * {@see self::CACHE_SECONDS} (a long-running worker sees a changed deployment after that).
 */
class DriveServiceSettingsService extends Service implements ScopeBoundServiceStateInterface
{
    public const int CACHE_SECONDS = 600;

    /** @var string[] System folders whose files are released unscanned unless the service names `scan` true for them */
    public const array KNOWN_UNSCANNED_SYSTEM_FOLDER_NAMES = ['work'];

    /**
     * @var string[] System folders that count as scanned when the service names no `scan` (a service before 0.5.0, where
     *     `.agent` is no system folder and its files are scanned like any other)
     */
    public const array SCANNED_SYSTEM_FOLDER_NAMES_WITHOUT_SCAN_SETTING = ['.agent'];

    /** @var int Seconds the settings are not asked again after the service failed to answer them */
    public const int UNAVAILABLE_RETRY_SECONDS = 30;

    protected ?DriveServiceSettings $driveServiceSettings = null;

    protected int $loadedAt = 0;

    /** @var int Until when (unix time) {@see getUnscannedSystemFolderNames()} answers without asking, after a failure */
    protected int $unavailableUntil = 0;

    /**
     * @var string[]|null The answer of {@see getUnscannedSystemFolderNames()} from the last settings read; kept when a
     *     later refresh fails (null: never read in this process)
     */
    protected ?array $lastKnownUnscannedSystemFolderNames = null;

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
        $this->unavailableUntil = 0;
        $this->lastKnownUnscannedSystemFolderNames = null;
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

    /**
     * The system folders whose files the service releases without a malware scan: each folder whose `scan` is false;
     * a folder without `scan` (a service before 0.5.0) except {@see SCANNED_SYSTEM_FOLDER_NAMES_WITHOUT_SCAN_SETTING};
     * always {@see KNOWN_UNSCANNED_SYSTEM_FOLDER_NAMES} unless the service names `scan` true for it. When the settings
     * cannot be read (a refresh after {@see CACHE_SECONDS} included), the last answer of this process, or the known
     * ones (`work`) when they were never read; the service is not asked again for {@see UNAVAILABLE_RETRY_SECONDS}.
     * Never throws: a writer of foreign files refuses these folders.
     *
     * @return string[] folder names, exact (the drive compares a root folder's name exactly)
     */
    public function getUnscannedSystemFolderNames(): array
    {
        if ($this->unavailableUntil > time()) {
            return $this->lastKnownUnscannedSystemFolderNames ?? static::KNOWN_UNSCANNED_SYSTEM_FOLDER_NAMES;
        }
        try {
            $driveSystemFolderSettingsList = $this->getSettings()->systemFolders;
        } catch (Throwable) {
            $this->unavailableUntil = time() + static::UNAVAILABLE_RETRY_SECONDS;
            return $this->lastKnownUnscannedSystemFolderNames ?? static::KNOWN_UNSCANNED_SYSTEM_FOLDER_NAMES;
        }
        $unscannedFolderNames = [];
        $scannedFolderNames = [];
        foreach ($driveSystemFolderSettingsList->getElements() as $driveSystemFolderSettings) {
            $isScanned = $driveSystemFolderSettings->scan
                ?? in_array($driveSystemFolderSettings->name, static::SCANNED_SYSTEM_FOLDER_NAMES_WITHOUT_SCAN_SETTING, true);
            if ($isScanned) {
                $scannedFolderNames[] = $driveSystemFolderSettings->name;
            } else {
                $unscannedFolderNames[] = $driveSystemFolderSettings->name;
            }
        }
        foreach (static::KNOWN_UNSCANNED_SYSTEM_FOLDER_NAMES as $knownFolderName) {
            if (!in_array($knownFolderName, $scannedFolderNames, true)) {
                $unscannedFolderNames[] = $knownFolderName;
            }
        }
        $this->lastKnownUnscannedSystemFolderNames = array_values(array_unique($unscannedFolderNames));
        return $this->lastKnownUnscannedSystemFolderNames;
    }

    /**
     * The largest version the service's malware scan takes ({@see DriveServiceSettings::$maxScannableFileBytes}); null
     * when none is known: a service before the field, or the settings cannot be read now (never throws: the callers
     * only add a warning, and without a known limit they behave as before)
     */
    public function findMaxScannableFileBytes(): ?int
    {
        if ($this->unavailableUntil > time()) {
            return null;
        }
        try {
            $maxScannableFileBytes = $this->getSettings()->maxScannableFileBytes ?? null;
        } catch (Throwable) {
            $this->unavailableUntil = time() + static::UNAVAILABLE_RETRY_SECONDS;
            return null;
        }
        return $maxScannableFileBytes !== null && $maxScannableFileBytes > 0 ? (int)$maxScannableFileBytes : null;
    }

    /**
     * The largest file the service releases on a provider's malware check instead of its own scan
     * ({@see DriveServiceSettings::$providerScanVerdictEnabled}); null when it does not (a service before it, or the
     * settings cannot be read now). Never throws: without an answer a copy is scanned as before.
     */
    public function findProviderScanVerdictMaxFileBytes(): ?int
    {
        if ($this->unavailableUntil > time()) {
            return null;
        }
        try {
            $driveServiceSettings = $this->getSettings();
        } catch (Throwable) {
            $this->unavailableUntil = time() + static::UNAVAILABLE_RETRY_SECONDS;
            return null;
        }
        $maxFileBytes = $driveServiceSettings->providerScanVerdictMaxFileBytes ?? null;
        return $driveServiceSettings->providerScanVerdictEnabled && $maxFileBytes !== null && $maxFileBytes > 0 ? (int)$maxFileBytes : null;
    }

    /**
     * The breach of the scan limit by a version of `$sizeBytes` at `$path` (a path in its space): larger than
     * {@see findMaxScannableFileBytes()} and outside the system folders whose files are released without a scan
     * ({@see getUnscannedSystemFolderNames()}, a nested path only). Null when it fits or no limit is known.
     *
     * @param int|null $previousVersionNumber the version people keep seeing; null for a new file
     */
    public function findScanLimitBreach(?int $sizeBytes, ?string $path = null, ?int $previousVersionNumber = null): ?DriveScanLimitBreach
    {
        if ($sizeBytes === null) {
            return null;
        }
        $maxScannableFileBytes = $this->findMaxScannableFileBytes();
        if ($maxScannableFileBytes === null || $sizeBytes <= $maxScannableFileBytes) {
            return null;
        }
        $pathInSpace = ltrim((string)$path, '/');
        if (str_contains($pathInSpace, '/') && in_array(explode('/', $pathInSpace, 2)[0], $this->getUnscannedSystemFolderNames(), true)) {
            return null;
        }
        return DriveScanLimitBreach::of($sizeBytes, $maxScannableFileBytes, $previousVersionNumber);
    }

    public function getDriveServiceClient(): DriveServiceClient
    {
        /** @var DriveServiceClient $driveServiceClient */
        $driveServiceClient = DDDService::instance()->getService(DriveServiceClient::class);
        return $driveServiceClient;
    }

    /** The settings the drive service answered for the previous scope (its tenant): read again after a scope switch */
    public function resetStateForScopeChange(): void
    {
        $this->reset();
    }
}
