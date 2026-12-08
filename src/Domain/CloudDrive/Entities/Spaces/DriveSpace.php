<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Spaces;

use DDD\Domain\Base\Entities\ChangeHistory\ChangeHistoryTrait;
use DDD\Domain\Base\Entities\Entity;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Entities\QueryOptions\QueryOptionsTrait;
use DDD\Domain\Base\Repo\DB\Database\DatabaseColumn;
use DDD\Domain\Base\Repo\DB\Database\DatabaseIndex;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Repo\Remote\DriveRemoteRepo;
use DDD\Domain\CloudDrive\Repo\Remote\Spaces\RemoteDriveSpace;
use DDD\Domain\CloudDrive\Services\DriveServiceSettingsService;
use DDD\Domain\CloudDrive\Services\DriveSpacesService;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotNull;

/**
 * One drive: a tree of folders and versioned files with one audience, fixed at creation. It lives in the drive service
 * (`mgamadeus/ddd-clouddrive-server`); a host reads it through {@see RemoteDriveSpace} and the client services. Who may
 * read, write and manage it is decided by the service from the space's scope keys and the call context the host signs
 * ({@see \DDD\Domain\CloudDrive\Services\DriveCallContextProvider}). A host links its own records to a
 * space in a table of its own (`driveSpaceId`, no foreign key). `spaceKind` selects the defaults of the service's
 * space kinds and decides no right.
 */
#[LazyLoadRepo(DriveRemoteRepo::TYPE, RemoteDriveSpace::class, isDefault: true)]
class DriveSpace extends Entity
{
    use ChangeHistoryTrait, QueryOptionsTrait;

    public const string SERVICE_NAME = DriveSpacesService::class;

    public const string AUDIENCE_INTERNAL = 'INTERNAL';
    public const string AUDIENCE_SHARED = 'SHARED';

    public const string DEFAULT_SPACE_KIND = 'default';

    /** @var string The kind of an EXTERNAL space: no quota or retention of ours, mounted by the level of its place, every write through its connection */
    public const string EXTERNAL_SPACE_KIND = 'externalDrive';

    /** @var string The kind of a library (the agent's read-only pool; DriveSpaceMountResolverService::LIBRARY_SPACE_KIND) */
    public const string LIBRARY_SPACE_KIND = 'library';

    /** @var string The kind of the own drive of an agent space (DriveSpaceMountResolverService::OWN_DRIVE_SPACE_KIND) */
    public const string OWN_DRIVE_SPACE_KIND = 'agentSpace';

    /** @var string The kind of an eval case's throwaway space (CloudDriveEvalWorkspaceParticipantService::SCRATCH_SPACE_KIND) */
    public const string EVAL_SCRATCH_SPACE_KIND = 'evalScratch';

    /** @var string|null The space's key, unique (≤ 191 chars): `world:<id>:files`, `agentSpace:<id>`, `evalScratch:<key>`, `external:<connectionId>:<rootItemId>` */
    #[Length(max: 191)]
    public ?string $spaceKey = null;

    /** @var string|null Optional owner as a principal key (`account:<id>`); decides no right and may change */
    #[Length(max: 191)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $ownerPrincipalKey = null;

    /** @var int|null The space's change sequence: the `spaceSeq` of its newest change event */
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_BIGINT)]
    public ?int $changeSeq = 0;

    /** @var string[]|null The space's scope keys; only in answers to SYSTEM calls (USER answers never carry them) */
    public ?array $scopeKeys;

    /** @var string Selects the defaults of the service's space kinds (L2 `spaceKinds`: quota, largest file, retention, label) */
    #[NotNull]
    #[Length(max: 64)]
    public ?string $spaceKind = self::DEFAULT_SPACE_KIND;

    /** @var string Who besides the staff sees the space; fixed at creation */
    #[NotNull]
    #[Choice(choices: [self::AUDIENCE_INTERNAL, self::AUDIENCE_SHARED])]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $audience = self::AUDIENCE_INTERNAL;

    /** @var string The space's name for people */
    #[Length(max: 255)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $title = null;

    /** @var int|null The root folder; created with the space */
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_BIGINT)]
    public ?int $rootNodeId = null;

    /** @var int|null Override of the kind's quota in bytes (versions and trash count) */
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_BIGINT)]
    public ?int $quotaBytes = null;

    /** @var int|null Override of the kind's largest file in bytes */
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_BIGINT)]
    public ?int $maxFileSizeBytes = null;

    /** @var int Bytes used and reserved: versions, trash and running uploads */
    #[NotNull]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_BIGINT)]
    public ?int $usedBytes = 0;

    /** @var int Live files (not trashed) */
    #[NotNull]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?int $fileCount = 0;

    /** @var int Live folders, the root excluded */
    #[NotNull]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?int $folderCount = 0;

    /** @var bool The audience reads only; the staff still writes */
    #[NotNull]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?bool $isAudienceWriteLocked = false;

    /** An EXTERNAL space shows a root of a drive connection; its binding is a {@see \DDD\Domain\CloudDrive\Entities\External\DriveExternalSpace} row */
    public function isExternal(): bool
    {
        return $this->spaceKind === self::EXTERNAL_SPACE_KIND;
    }

    /** The owner's account id when the owner is an account (`account:<id>`), else null */
    public function findOwnerAccountId(): ?int
    {
        $ownerPrincipalKey = $this->ownerPrincipalKey ?? null;
        return $ownerPrincipalKey !== null && preg_match('/^account:(\d+)$/', $ownerPrincipalKey, $matches) ? (int)$matches[1] : null;
    }

    public function isShared(): bool
    {
        return $this->audience === self::AUDIENCE_SHARED;
    }

    /**
     * One setting of the space's kind as the drive service names it (L2 `spaceKinds`, {@see DriveServiceSettingsService}),
     * with the `default` kind and `$defaultValue` as fallbacks
     */
    public function getSpaceKindSetting(string $settingName, mixed $defaultValue = null): mixed
    {
        /** @var DriveServiceSettingsService $driveServiceSettingsService */
        $driveServiceSettingsService = DDDService::instance()->getService(DriveServiceSettingsService::class);
        return $driveServiceSettingsService->findSpaceKindSetting($this->spaceKind ?? self::DEFAULT_SPACE_KIND, $settingName) ?? $defaultValue;
    }

    public function getEffectiveQuotaBytes(): int
    {
        return $this->quotaBytes ?? (int)$this->getSpaceKindSetting('quotaBytes', 5 * 1024 * 1024 * 1024);
    }

    public function getEffectiveMaxFileSizeBytes(): int
    {
        return $this->maxFileSizeBytes ?? (int)$this->getSpaceKindSetting('maxFileSizeBytes', 250 * 1024 * 1024);
    }

    public function getKeptVersionCount(): int
    {
        return (int)$this->getSpaceKindSetting('keptVersions', 20);
    }

    public function getVersionRetentionDays(): int
    {
        return (int)$this->getSpaceKindSetting('versionRetentionDays', 90);
    }

    public function getTrashRetentionDays(): int
    {
        return (int)$this->getSpaceKindSetting('trashRetentionDays', 30);
    }

    /** The name a mount shows for the space, e.g. `library` or `space-12` */
    public function buildMountName(): string
    {
        return $this->spaceKind === 'library' ? 'library' : 'space-' . $this->id;
    }

    public function buildDisplayTitle(): string
    {
        return $this->title !== null && $this->title !== '' ? $this->title : ($this->spaceKind . ' ' . $this->id);
    }
}
