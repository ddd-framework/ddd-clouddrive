<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\External;

use DDD\Domain\CloudDrive\Repo\DB\External\DBDriveExternalRendition;
use DDD\Domain\CloudDrive\Services\External\DriveExternalRenditionsService;
use DDD\Domain\Base\Entities\ChangeHistory\ChangeHistoryTrait;
use DDD\Domain\Base\Entities\Entity;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoad;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Entities\QueryOptions\QueryOptions;
use DDD\Domain\Base\Entities\QueryOptions\QueryOptionsTrait;
use DDD\Domain\Base\Repo\DB\Database\DatabaseColumn;
use DDD\Domain\Base\Repo\DB\Database\DatabaseForeignKey;
use DDD\Domain\Base\Repo\DB\Database\DatabaseIndex;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Validation\Constraints\Choice;
use Symfony\Component\Validator\Constraints\Length;

/**
 * The cached bytes of one external item at one revision in one format (the original, a PDF, a CSV, the structured
 * read as markdown): a host row pointing at a blob of the EXTERNAL space in the drive service, written at the first
 * fetch whatever the intake answered (released, still in its malware scan, blocked), so a repeated open never fetches
 * the bytes from the provider again; the blob's state is read on every use and only a RELEASED blob is served
 * ({@see DriveExternalMaterialization}). Deleted with the space's mirror on revoke (our copies only; the blobs go with K8).
 *
 * @property DriveExternalRenditions $parent
 * @method DriveExternalRenditions getParent()
 * @method static DriveExternalRenditionsService getService()
 */
#[QueryOptions]
#[DatabaseIndex(DatabaseIndex::TYPE_UNIQUE, ['driveExternalItemId', 'providerRevision', 'format'])]
#[LazyLoadRepo(LazyLoadRepo::DB, DBDriveExternalRendition::class)]
class DriveExternalRendition extends Entity
{
    use ChangeHistoryTrait, QueryOptionsTrait;

    public const string FORMAT_ORIGINAL = 'ORIGINAL';
    public const string FORMAT_PDF = 'PDF';
    public const string FORMAT_CSV = 'CSV';
    public const string FORMAT_MARKDOWN = 'MARKDOWN';
    public const array FORMATS = [self::FORMAT_ORIGINAL, self::FORMAT_PDF, self::FORMAT_CSV, self::FORMAT_MARKDOWN];

    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_BIGINT)]
    public ?int $driveExternalItemId = null;

    /** @var DriveExternalItem|null The item (no foreign key constraint: revoke and forgetting an item delete the renditions themselves) */
    #[LazyLoad(repoType: LazyLoadRepo::DB, addAsParent: true)]
    #[DatabaseForeignKey(applyForeignKeyConstraint: false)]
    public ?DriveExternalItem $driveExternalItem;

    #[Length(max: 128)]
    public ?string $providerRevision = null;

    #[Length(max: 16)]
    #[Choice(choices: self::FORMATS)]
    public ?string $format = self::FORMAT_ORIGINAL;

    #[Length(max: 255)]
    public ?string $contentType = null;

    #[Length(max: 64)]
    public ?string $sha256 = null;

    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_BIGINT)]
    public ?int $sizeBytes = null;

    /** @var int|null The blob of the EXTERNAL space in the drive service that holds the bytes (intake K9/F3/K11; read by K12, served by K13) */
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_BIGINT)]
    public ?int $driveBlobId = null;

    #[Length(max: 255)]
    public ?string $fileName = null;

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic(($this->driveExternalItemId ?? 0) . '_' . $this->providerRevision . '_' . $this->format);
    }
}
