<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Versions;

use DDD\Domain\Base\Entities\ChangeHistory\ChangeHistoryTrait;
use DDD\Domain\Base\Entities\Entity;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoad;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Entities\QueryOptions\QueryOptionsTrait;
use DDD\Domain\Base\Repo\DB\Database\DatabaseColumn;
use DDD\Domain\Base\Repo\DB\Database\DatabaseIndex;
use DDD\Domain\Common\Services\Files\FileSourcesService;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Repo\Remote\DriveRemoteRepo;
use DDD\Domain\CloudDrive\Repo\Remote\Versions\RemoteDriveFileVersion;
use DDD\Domain\CloudDrive\Services\DriveVersionsService;
use DDD\Domain\AI\Entities\Connections\AgentConnection;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Services\DDDService;
use ReflectionClass;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Constraints\Regex;

/**
 * One version of a file: its blob, the comment (a commit message), author and origin. A version is never changed
 * after it was written; its blob's state decides whether people can read it (RELEASED) or only its working copy.
 * An older version can be put in the trash on its own (`trashedAt`): it leaves the version history, keeps its blob
 * (and its bytes in the quota) and is restored into the history or deleted for good, like a trashed file.
 */
#[LazyLoadRepo(DriveRemoteRepo::TYPE, RemoteDriveFileVersion::class, isDefault: true)]
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_UNIQUE, indexColumns: ['driveNodeId', 'versionNumber'])]
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_INDEX, indexColumns: ['driveSpaceId', 'driveBlobId'])]
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_INDEX, indexColumns: ['driveSpaceId', 'trashedAt'])]
class DriveFileVersion extends Entity
{
    /** @var string The source name of a copy from a connected drive (the item id at the provider is the reference) */
    public const string IMPORT_SOURCE_NAME_EXTERNAL = 'external';

    /** The form of an import source name and provider: a letter, then letters, digits, `_`, `.`, `-` (≤ 32) */
    public const string IMPORT_NAME_PATTERN = '/^[A-Za-z][A-Za-z0-9_.-]{0,31}$/';

    use ChangeHistoryTrait, QueryOptionsTrait;

    public const string SERVICE_NAME = DriveVersionsService::class;

    #[NotNull]
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_BIGINT)]
    public ?int $driveSpaceId = null;

    #[NotNull]
    public ?int $driveNodeId = null;

    #[LazyLoad(addAsParent: true)]
    public ?DriveNode $driveNode;

    #[NotNull]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?int $versionNumber = 1;

    /** @var int The blob with the content; a version keeps it (no foreign key: dedup re-points versions, the sweep deletes blobs) */
    #[NotNull]
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_BIGINT)]
    public ?int $driveBlobId = null;

    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_BIGINT)]
    public ?int $sizeBytes = null;

    #[Length(max: 255)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $contentType = null;

    #[Length(max: 64)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $sha256 = null;

    /** @var string|null The version comment (commit message) */
    #[Length(max: 2000)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $comment = null;

    #[Length(max: 32)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $origin = DriveNode::ORIGIN_UPLOAD;

    #[NotNull]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?bool $isContentUntrusted = false;

    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    #[Length(max: 191)]
    public ?string $authorPrincipalKey = null;

    /** @var string|null The account an agent wrote this version for (principal key `account:<id>`, `system:<job>`) */
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    #[Length(max: 191)]
    public ?string $onBehalfOfPrincipalKey = null;

    /** @var string|null The conversation whose agent wrote it */
    #[Length(max: 64)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $conversationKey = null;

    /** @var int|null The version this one was copied from (another space possibly) */
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_BIGINT)]
    public ?int $copiedFromVersionId = null;

    /**
     * @var string|null Import: the file source the content came from (a registered `FileSource` name, or
     * `external` for a connected drive); null for every version that is no import or predates the typed origin.
     * Checked by its form, not against {@see getImportSourceNames()}: the entity is validated by the drive service,
     * which knows neither the host's file sources nor ddd-agents (a `Choice` there refused every host source).
     */
    #[Regex(pattern: self::IMPORT_NAME_PATTERN)]
    #[Length(max: 32)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $importSourceName = null;

    /** @var string|null Import: the file's id in that source (for a connected drive the id of its mirror row `DriveExternalItem`, not the provider's item id) */
    #[Length(max: 255)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $importSourceReference = null;

    /** @var int|null Import from a connected drive: the connection it came through (a snapshot; the row may be gone) */
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_BIGINT)]
    public ?int $importAgentConnectionId = null;

    /** @var DateTime|null When the version was put in the trash on its own (null: in the file's history) */
    public ?DateTime $trashedAt = null;

    /** @var string|null Who put the version in the trash (principal key) */
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    #[Length(max: 191)]
    public ?string $trashedByPrincipalKey = null;

    /** @var string|null Import from a connected drive: its provider (`AgentConnection::PROVIDER_*`), outlives the connection */
    #[Regex(pattern: self::IMPORT_NAME_PATTERN)]
    #[Length(max: 32)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $importProvider = null;

    /**
     * The source names of this process: the registered file sources plus the connected drives (a host's list; the
     * stored name is checked by its form, {@see IMPORT_NAME_PATTERN}).
     *
     * @return string[]
     */
    public static function getImportSourceNames(): array
    {
        /** @var FileSourcesService $fileSourcesService */
        $fileSourcesService = DDDService::instance()->getService(FileSourcesService::class);
        $sourceNames = $fileSourcesService->getSourceNames();
        $sourceNames[] = self::IMPORT_SOURCE_NAME_EXTERNAL;
        return array_values(array_unique($sourceNames));
    }

    /**
     * The providers of the agent connections (`AgentConnection::PROVIDER_*`); empty without ddd-agents.
     *
     * @return string[]
     */
    public static function getImportProviders(): array
    {
        if (!class_exists(AgentConnection::class)) {
            return [];
        }
        $providers = [];
        foreach ((new ReflectionClass(AgentConnection::class))->getConstants() as $constantName => $constantValue) {
            if (str_starts_with($constantName, 'PROVIDER_') && is_string($constantValue)) {
                $providers[] = $constantValue;
            }
        }
        return $providers;
    }

    /** True while the version is in the trash on its own (a version of a trashed file is not: the file is) */
    public function isTrashed(): bool
    {
        return isset($this->trashedAt);
    }

    /** True for a version written by an import with a typed origin (versions before the typed origin have none) */
    public function hasTypedImportOrigin(): bool
    {
        return $this->origin === DriveNode::ORIGIN_IMPORT && $this->importSourceName !== null;
    }
}
