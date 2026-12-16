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
 * A format of {@see UNSCANNED_VIEW_FORMATS} (`VIEW_ORIGINAL`, …) holds bytes released for viewing only, without our
 * malware scan (a connected drive's file its provider scanned; the setting
 * `CloudDrive.settings.connectedDriveViewing.skipMalwareScan`): the content and rendition routes serve it, nothing
 * else reads it. The agent, the sandbox, ZIP downloads and copies read the plain formats, whose bytes are always
 * scanned ({@see \DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveContentService::findOrStartViewMaterialization()}).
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

    /** @var string The prefix of a format whose bytes were released for viewing without our malware scan */
    public const string UNSCANNED_VIEW_FORMAT_PREFIX = 'VIEW_';

    /** @var string[] The formats of bytes released for viewing without our malware scan, one per format of {@see FORMATS} */
    public const array UNSCANNED_VIEW_FORMATS = [
        self::UNSCANNED_VIEW_FORMAT_PREFIX . self::FORMAT_ORIGINAL,
        self::UNSCANNED_VIEW_FORMAT_PREFIX . self::FORMAT_PDF,
        self::UNSCANNED_VIEW_FORMAT_PREFIX . self::FORMAT_CSV,
        self::UNSCANNED_VIEW_FORMAT_PREFIX . self::FORMAT_MARKDOWN,
    ];

    /** @var string[] Every format a row may hold */
    public const array STORED_FORMATS = [...self::FORMATS, ...self::UNSCANNED_VIEW_FORMATS];

    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_BIGINT)]
    public ?int $driveExternalItemId = null;

    /** @var DriveExternalItem|null The item (no foreign key constraint: revoke and forgetting an item delete the renditions themselves) */
    #[LazyLoad(repoType: LazyLoadRepo::DB, addAsParent: true)]
    #[DatabaseForeignKey(applyForeignKeyConstraint: false)]
    public ?DriveExternalItem $driveExternalItem;

    #[Length(max: 128)]
    public ?string $providerRevision = null;

    #[Length(max: 16)]
    #[Choice(choices: self::STORED_FORMATS)]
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

    /** The format of bytes released for viewing without our malware scan, for a format of {@see FORMATS} */
    public static function buildUnscannedViewFormat(string $format): string
    {
        return static::isUnscannedViewFormat($format) ? $format : static::UNSCANNED_VIEW_FORMAT_PREFIX . $format;
    }

    /** Whether a format holds bytes released for viewing without our malware scan */
    public static function isUnscannedViewFormat(?string $format): bool
    {
        return in_array((string)$format, static::UNSCANNED_VIEW_FORMATS, true);
    }

    /** The format of {@see FORMATS} a stored format stands for (`VIEW_ORIGINAL` → `ORIGINAL`) */
    public static function findBaseFormat(?string $format): string
    {
        $format = (string)$format;
        return static::isUnscannedViewFormat($format) ? substr($format, strlen(static::UNSCANNED_VIEW_FORMAT_PREFIX)) : $format;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic(($this->driveExternalItemId ?? 0) . '_' . $this->providerRevision . '_' . $this->format);
    }
}
