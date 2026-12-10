<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\AI\Storage;

use DDD\Domain\AI\Entities\Connections\AgentConnectionsConfiguration;
use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Storage\AgentStoragePlace;
use DDD\Domain\AI\Entities\Storage\AgentStoragePlaces;
use DDD\Domain\AI\Services\Storage\AgentStorageFactsProvider;
use DDD\Domain\CloudDrive\Entities\Settings\DriveServiceSettings;
use DDD\Domain\CloudDrive\Entities\Settings\DriveSystemFolderSettings;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\DriveServiceSettingsService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use Throwable;

/**
 * The drive's places for the agent's knowledge of its storage (`describeStorage` of ddd-agents), read LIVE from the
 * drive service's settings (L2 `GET /settings`, kept {@see DriveServiceSettingsService::CACHE_SECONDS}): the own drive's
 * normal folders, each system folder of `systemFolders` (`work/`, `.agent/`: hidden, `expiryDays`, `scan`), the trash
 * and the older versions of the own drive's space kind, the mounted spaces and the connected drives. The service's
 * maintenance (`app:drive:maintain`) moves a system folder's file to the trash `expiryDays` after its last change and
 * deletes a trashed file for good after the kind's `trashRetentionDays`.
 *
 * Settings the service does not answer are stated as unknown in the place, never left out.
 */
class CloudDriveStorageFactsProviderService extends Service implements AgentStorageFactsProvider
{
    /** @var string The system of the own drive's places */
    public const string SYSTEM = 'Own drive (the cloud drive of the agent space)';

    /** @var string The system of the places outside the own drive */
    public const string OTHER_DRIVES_SYSTEM = 'Other drives';

    /** @var string Who removes expired and trashed files */
    public const string DRIVE_MAINTENANCE = 'the drive service\'s maintenance';

    /** @var array<string, string> What the known system folders hold (a folder the service adds later: a generic line) */
    public const array SYSTEM_FOLDER_CONTENTS = [
        'work' => 'the sandbox\'s scratch (the shell\'s work/<conversation>/)',
        '.agent' => 'the agent\'s own material the owner need not see (saved web pages, downloads)',
    ];

    /**
     * The reason a settings read failed, as `describeStorage` may show it: the HTTP status the drive service answered
     * (`HTTP 503`), else the exception's class name. Never the exception's message: `describeStorage` is a trusted tool
     * result (ddd-agents 1.1.2 no longer screens it), and a message may carry text of the service's answer.
     */
    protected static function buildSettingsFailureReason(Throwable $throwable): string
    {
        $serviceStatus = property_exists($throwable, 'serviceStatus') ? $throwable->serviceStatus : null;
        if (is_int($serviceStatus) && $serviceStatus > 0) {
            return 'HTTP ' . $serviceStatus;
        }
        $classNameParts = explode('\\', $throwable::class);
        return (string)end($classNameParts);
    }

    public function findStoragePlaces(?AgentToolCallProvenance $callProvenance): AgentStoragePlaces
    {
        $agentStoragePlaces = new AgentStoragePlaces();
        try {
            $driveServiceSettings = $this->getDriveServiceSettingsService()->getSettings();
        } catch (Throwable $throwable) {
            // stated, never hidden: the owner reads that the numbers are unknown right now
            $unknownPlace = $this->buildPlace(static::SYSTEM, 'own drive', 'every file of the own drive', '');
            $unknownPlace->drivePathPrefix = '';
            $unknownPlace->lifetime = 'unknown right now (the drive service did not answer its settings: ' . static::buildSettingsFailureReason($throwable) . ')';
            $agentStoragePlaces->add($unknownPlace);
            return $agentStoragePlaces;
        }
        $trashRetentionDays = $this->findOwnDriveSetting('trashRetentionDays');
        $trashSentence = $this->buildTrashSentence($trashRetentionDays);

        $normalFolderPlace = $this->buildPlace(static::SYSTEM, 'own drive, normal folders (e.g. out/, reports/)', 'files the owner sees in the drive screen', 'nobody (a person, or you on the owner\'s request)');
        $normalFolderPlace->drivePathPrefix = '';
        $normalFolderPlace->lifetime = 'until someone deletes it';
        $normalFolderPlace->isScanned = true;
        $normalFolderPlace->note = 'A deleted file ' . $trashSentence . '.';
        $agentStoragePlaces->add($normalFolderPlace);

        $unscannedFolderNames = $this->getDriveServiceSettingsService()->getUnscannedSystemFolderNames();
        foreach ($driveServiceSettings->systemFolders->getElements() as $driveSystemFolderSettings) {
            $systemFolderPlace = $this->buildSystemFolderPlace($driveSystemFolderSettings, $unscannedFolderNames, $trashSentence);
            $agentStoragePlaces->add($systemFolderPlace);
        }

        $trashPlace = $this->buildPlace(static::SYSTEM, 'the trash', 'deleted files and folders (restorable)', static::DRIVE_MAINTENANCE);
        $trashPlace->lifetimeDays = $trashRetentionDays;
        $trashPlace->lifetime = $trashRetentionDays !== null ? $trashRetentionDays . ' days after it was deleted, then gone for good' : 'until someone empties the trash';
        $trashPlace->note = 'Never empty a trash: a person does it in the drive screen.';
        $agentStoragePlaces->add($trashPlace);

        $versionsPlace = $this->buildVersionsPlace($driveServiceSettings);
        $agentStoragePlaces->add($versionsPlace);

        $mountedPlace = $this->buildPlace(static::OTHER_DRIVES_SYSTEM, 'drivespaces/<name>/', 'mounted spaces: the library (read-only) and shared spaces other people see', 'nobody (the people of that space)');
        $mountedPlace->lifetime = 'until someone deletes it';
        $mountedPlace->isScanned = true;
        $mountedPlace->note = 'What you write into a shared space is seen by its people: put only finished material there.';
        $agentStoragePlaces->add($mountedPlace);

        if ($this->areConnectedDrivesEnabled()) {
            $connectedPlace = $this->buildPlace(static::OTHER_DRIVES_SYSTEM, 'external/<id> (connected drives, e.g. Google Drive)', 'the files of a drive the owner connected; we keep no copy', 'the provider and the owner of that drive');
            $connectedPlace->lifetime = 'as the provider keeps it';
            $connectedPlace->note = 'The shell does not see them: copyFiles a file into the own drive first.';
            $agentStoragePlaces->add($connectedPlace);
        }
        return $agentStoragePlaces;
    }

    /**
     * One system folder: hidden, scanned as the service says ({@see DriveServiceSettingsService::getUnscannedSystemFolderNames()}),
     * its files trashed `expiryDays` after their last change (null: kept until someone deletes them)
     *
     * @param string[] $unscannedFolderNames
     */
    protected function buildSystemFolderPlace(DriveSystemFolderSettings $driveSystemFolderSettings, array $unscannedFolderNames, string $trashSentence): AgentStoragePlace
    {
        $folderName = $driveSystemFolderSettings->name;
        $expiryDays = $driveSystemFolderSettings->expiryDays;
        $systemFolderPlace = $this->buildPlace(
            static::SYSTEM,
            $folderName . '/',
            (static::SYSTEM_FOLDER_CONTENTS[$folderName] ?? 'a system folder of the drive'),
            $expiryDays !== null ? static::DRIVE_MAINTENANCE : 'nobody: no expiry is set for this folder'
        );
        $systemFolderPlace->drivePathPrefix = $folderName . '/';
        $systemFolderPlace->isHidden = true;
        $systemFolderPlace->isScanned = !in_array($folderName, $unscannedFolderNames, true);
        $systemFolderPlace->lifetimeDays = $expiryDays;
        $systemFolderPlace->lifetime = $expiryDays !== null
            ? $expiryDays . ' days after its last change (then it ' . $trashSentence . ')'
            : 'until someone deletes it';
        if (!$systemFolderPlace->isScanned) {
            $systemFolderPlace->note = 'Released without a malware scan: never store files of third parties (web downloads) there.';
        }
        return $systemFolderPlace;
    }

    /** Older versions of a file: the newest `keptVersions` stay, an older one goes after `versionRetentionDays` */
    protected function buildVersionsPlace(DriveServiceSettings $driveServiceSettings): AgentStoragePlace
    {
        $keptVersions = $this->findOwnDriveSetting('keptVersions');
        $versionRetentionDays = $this->findOwnDriveSetting('versionRetentionDays');
        $versionsPlace = $this->buildPlace(static::SYSTEM, 'older versions of a file', 'what a file held before a change (restorable)', static::DRIVE_MAINTENANCE);
        $versionsPlace->lifetimeDays = $versionRetentionDays;
        $versionsPlace->lifetime = match (true) {
            $keptVersions !== null && $versionRetentionDays !== null => 'as one of the newest ' . $keptVersions . ' versions, else ' . $versionRetentionDays . ' days after it was replaced',
            $versionRetentionDays !== null => $versionRetentionDays . ' days after it was replaced',
            $keptVersions !== null => 'as one of the newest ' . $keptVersions . ' versions',
            default => 'as long as the file (no version limit is set)',
        };
        if ($driveServiceSettings->versionTrashEnabled) {
            $versionsPlace->note = 'A single version can be put in the trash.';
        }
        return $versionsPlace;
    }

    /** `goes to the trash for 30 days, then it is gone for good` */
    protected function buildTrashSentence(?int $trashRetentionDays): string
    {
        return $trashRetentionDays !== null
            ? 'goes to the trash for ' . $trashRetentionDays . ' days, then it is gone for good'
            : 'goes to the trash until someone empties it';
    }

    /** A setting of the own drive's space kind (`agentSpace`, falling back to `default`); null when the service names none */
    protected function findOwnDriveSetting(string $settingName): ?int
    {
        $settingValue = $this->getDriveServiceSettingsService()->findSpaceKindSetting(DriveSpace::OWN_DRIVE_SPACE_KIND, $settingName);
        return is_numeric($settingValue) ? (int)$settingValue : null;
    }

    /** Whether the owner can connect drives (AgentConnections of ddd-agents switched on) */
    protected function areConnectedDrivesEnabled(): bool
    {
        return class_exists(AgentConnectionsConfiguration::class) && AgentConnectionsConfiguration::current()->isEnabled();
    }

    protected function buildPlace(string $system, string $location, string $holds, string $cleanedUpBy): AgentStoragePlace
    {
        $agentStoragePlace = new AgentStoragePlace();
        $agentStoragePlace->system = $system;
        $agentStoragePlace->location = $location;
        $agentStoragePlace->holds = $holds;
        $agentStoragePlace->cleanedUpBy = $cleanedUpBy;
        return $agentStoragePlace;
    }

    protected function getDriveServiceSettingsService(): DriveServiceSettingsService
    {
        /** @var DriveServiceSettingsService $driveServiceSettingsService */
        $driveServiceSettingsService = DDDService::instance()->getService(DriveServiceSettingsService::class);
        return $driveServiceSettingsService;
    }
}
