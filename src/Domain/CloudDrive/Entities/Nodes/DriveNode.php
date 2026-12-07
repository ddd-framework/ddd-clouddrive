<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Nodes;

use DDD\Domain\Base\Entities\ChangeHistory\ChangeHistoryTrait;
use DDD\Domain\Base\Entities\Entity;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoad;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Entities\QueryOptions\QueryOptionsTrait;
use DDD\Domain\Base\Repo\DB\Database\DatabaseColumn;
use DDD\Domain\Base\Repo\DB\Database\DatabaseIndex;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Repo\Remote\DriveRemoteRepo;
use DDD\Domain\CloudDrive\Repo\Remote\Nodes\RemoteDriveNode;
use DDD\Domain\CloudDrive\Services\DriveNodesService;
use DDD\Domain\Common\Entities\MediaItems\AIImageKind;
use DDD\Infrastructure\Base\DateTime\DateTime;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotNull;

/**
 * A folder, a file or an in-space link of a drive space. Names are case-sensitive and unique per folder among live
 * nodes: the unique key is (`driveSpaceId`, `parentNodeId`, `nameSlot`), where `nameSlot` is the name of a live node
 * and `/trashed/<id>` of a trashed one (a name never holds a slash). `nameFolded` (lower case, no accents) serves search only. A file's
 * `latestVersionId` is the write head (pending versions included), `currentVersionId` the released read head.
 */
#[LazyLoadRepo(DriveRemoteRepo::TYPE, RemoteDriveNode::class, isDefault: true)]
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_UNIQUE, indexColumns: ['driveSpaceId', 'parentNodeId', 'nameSlot'], nullsNotDistinct: true)]
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_INDEX, indexColumns: ['driveSpaceId', 'nameFolded'])]
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_INDEX, indexColumns: ['driveSpaceId', 'trashedAt'])]
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_INDEX, indexColumns: ['driveSpaceId', 'expiresAt'])]
class DriveNode extends Entity
{
    use ChangeHistoryTrait, QueryOptionsTrait;

    public const string SERVICE_NAME = DriveNodesService::class;

    public const string NODE_TYPE_FOLDER = 'FOLDER';
    public const string NODE_TYPE_FILE = 'FILE';
    public const string NODE_TYPE_LINK = 'LINK';

    public const string ORIGIN_UPLOAD = 'UPLOAD';
    public const string ORIGIN_AGENT = 'AGENT';
    public const string ORIGIN_COPY = 'COPY';
    public const string ORIGIN_MIGRATED = 'MIGRATED';

    /** @var string Copied in from another file source (a media library, an attachment) by {@see \DDD\Domain\CloudDrive\Services\DriveImportsService} */
    public const string ORIGIN_IMPORT = 'IMPORT';

    /** @var string The prefix of the name slot of a trashed node; a name never contains a slash */
    public const string TRASHED_NAME_SLOT_PREFIX = "/trashed/";

    public const int MAX_NAME_LENGTH = 255;

    /**
     * @var string Characters a new or changed name never takes (the drive service's docs/api.md 4.14, reason code
     *     `NAME_UNSAFE_CHARACTERS`): C0 and C1 controls and DEL, the text-direction controls (U+200E, U+200F, U+061C,
     *     U+202A–U+202E, U+2066–U+2069), the line and paragraph separators (U+2028, U+2029), the invisible characters
     *     (U+200B, U+2060, U+FEFF, U+180E) and the tag characters (U+E0000–U+E007F, invisible ASCII for a model). They
     *     make `Invoice<U+202E>fdp.exe` show as `Invoiceexe.pdf`. Allowed: the joiners U+200C and U+200D (Persian and
     *     Indic names, emoji sequences) and the emoji variation selectors U+FE0E and U+FE0F. The drive service and its
     *     client keep this list and the two functions that use it byte-identical.
     */
    public const string UNSAFE_NAME_CHARACTERS_PATTERN = '/[\x{0000}-\x{001F}\x{007F}-\x{009F}\x{061C}\x{180E}\x{200B}\x{200E}\x{200F}\x{2028}-\x{202E}\x{2060}\x{2066}-\x{2069}\x{FEFF}\x{E0000}-\x{E007F}]/u';

    /** @var string The reason code of a new name refused by {@see UNSAFE_NAME_CHARACTERS_PATTERN} (the drive service's, and this client's for connected drives) */
    public const string UNSAFE_NAME_CHARACTERS_REASON_CODE = 'NAME_UNSAFE_CHARACTERS';

    /** @var string A name of nothing but the joiners U+200C / U+200D and whitespace (one joiner at least): it shows blank */
    public const string JOINERS_ONLY_NAME_PATTERN = '/^[\x{200C}\x{200D}\s\p{Z}]*[\x{200C}\x{200D}][\x{200C}\x{200D}\s\p{Z}]*$/u';

    /**
     * @var string Characters {@see escapeUnsafeNameCharacters()} writes visibly as `<U+200D>`: those of
     *     {@see UNSAFE_NAME_CHARACTERS_PATTERN} and the joiners U+200C and U+200D. The joiners are allowed in a name but
     *     stay escaped, so a line of a name stored with one reads, and hashes, as before the joiners were allowed.
     */
    public const string ESCAPED_NAME_CHARACTERS_PATTERN = '/[\x{0000}-\x{001F}\x{007F}-\x{009F}\x{061C}\x{180E}\x{200B}-\x{200F}\x{2028}-\x{202E}\x{2060}\x{2066}-\x{2069}\x{FEFF}\x{E0000}-\x{E007F}]/u';

    #[NotNull]
    public ?int $driveSpaceId = null;

    #[LazyLoad(addAsParent: true)]
    public ?DriveSpace $driveSpace;

    /** @var int|null The folder; null only for the space's root folder */
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_BIGINT)]
    public ?int $parentNodeId = null;

    #[NotNull]
    #[Choice(choices: [self::NODE_TYPE_FOLDER, self::NODE_TYPE_FILE, self::NODE_TYPE_LINK])]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $nodeType = self::NODE_TYPE_FILE;

    /** @var string The name, case-sensitive; '' for the root folder */
    #[NotNull]
    #[Length(max: self::MAX_NAME_LENGTH)]
    #[DatabaseColumn(collation: DatabaseColumn::COLLATION_UTF8MB4_BIN)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $name = '';

    /** @var string The unique slot of the name: the name while live, `/trashed/<id>` in the trash */
    #[NotNull]
    #[Length(max: 300)]
    #[DatabaseColumn(collation: DatabaseColumn::COLLATION_UTF8MB4_BIN)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $nameSlot = '';

    /** @var string The name in lower case without accents, for search; never an address */
    #[Length(max: self::MAX_NAME_LENGTH)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $nameFolded = '';

    /** @var int|null LINK: the node in the same space it points to */
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_BIGINT)]
    public ?int $linkTargetNodeId = null;

    /** @var int|null The released version people read */
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_BIGINT)]
    public ?int $currentVersionId = null;

    /** @var int|null The newest written version, pending included: the base a write compares and swaps */
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_BIGINT)]
    public ?int $latestVersionId = null;

    /** @var int|null The newest version's number */
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?int $versionNumber = null;

    /** @var int|null The newest version's size */
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_BIGINT)]
    public ?int $sizeBytes = null;

    #[Length(max: 255)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $contentType = null;

    /** @var string|null The newest version's SHA-256 (hex) */
    #[Length(max: 64)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $sha256 = null;

    /**
     * @var int|null The newest version's width in pixels: measured by the drive service from the bytes of a raster
     *     picture (JPEG, PNG, GIF, WebP, HEIC; header only, first frame, as stored, before any EXIF rotation); null for
     *     other files, a picture it could not measure, and files written before it measured
     */
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?int $imageWidth = null;

    /** @var int|null The newest version's height in pixels (see {@see $imageWidth}) */
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?int $imageHeight = null;

    /**
     * @var string|null The AI mark the newest version's bytes carry (`AIImageKind::GENERATED` or `EDITED`: the IPTC
     *     digital source type in its XMP), read by the drive service from pictures up to 25 MB; null = no mark found,
     *     not read (a larger picture, another file) or written before it read marks
     */
    #[Choice(choices: AIImageKind::ALL_KINDS)]
    #[Length(max: 16)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $aiImageKind = null;

    /** @var string|null Tags, lower case, wrapped in commas (`,report,q3,`) so `LIKE '%,q3,%'` finds one */
    #[Length(max: 1000)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $tags = null;

    #[Length(max: 2000)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $description = null;

    /** @var bool A system folder (`work/`): hidden in the screen, not scanned or indexed */
    #[NotNull]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?bool $isSystem = false;

    /** @var bool The content was written by a third party (a shared space, a web page) */
    #[NotNull]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?bool $isContentUntrusted = false;

    #[Length(max: 32)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $origin = self::ORIGIN_UPLOAD;

    /** @var int|null The node this one was copied from (another space possibly); no sync afterwards */
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_BIGINT)]
    public ?int $copiedFromNodeId = null;

    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_BIGINT)]
    public ?int $copiedFromVersionId = null;

    /** @var int Live children of a folder */
    #[NotNull]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?int $childCount = 0;

    public ?DateTime $expiresAt = null;

    public ?DateTime $trashedAt = null;

    /** @var string|null Who trashed the node (principal key) */
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    #[Length(max: 191)]
    public ?string $trashedByPrincipalKey = null;

    /** @var int|null The node whose trashing took this one along (a folder); restored with it */
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_BIGINT)]
    public ?int $trashedWithNodeId = null;

    /** @var string|null Who created the node (principal key) */
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    #[Length(max: 191)]
    public ?string $createdByPrincipalKey = null;

    /** @var int|null The PREPARED transfer that holds this node until its finalize (moves, trash, metadata and new versions answer 409 `NODE_LOCKED_BY_TRANSFER`) */
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_BIGINT)]
    public ?int $lockedByDriveTransferId = null;

    /** @return string[] */
    public function getTagList(): array
    {
        return array_values(array_filter(explode(',', (string)$this->tags), 'strlen'));
    }

    /** @param string[] $tagList */
    public function setTagList(array $tagList): void
    {
        $normalizedTags = [];
        foreach ($tagList as $tag) {
            $normalizedTag = str_replace(',', ' ', mb_strtolower(trim((string)$tag, " #\t\n")));
            if ($normalizedTag !== '' && mb_strlen($normalizedTag) <= 64) {
                $normalizedTags[$normalizedTag] = $normalizedTag;
            }
        }
        $this->tags = $normalizedTags === [] ? null : ',' . implode(',', array_values($normalizedTags)) . ',';
    }

    public function isFolder(): bool
    {
        return $this->nodeType === self::NODE_TYPE_FOLDER;
    }

    public function isFile(): bool
    {
        return $this->nodeType === self::NODE_TYPE_FILE;
    }

    public function isTrashed(): bool
    {
        return isset($this->trashedAt);
    }

    public function isLockedByTransfer(): bool
    {
        return ($this->lockedByDriveTransferId ?? null) !== null;
    }

    public function isRoot(): bool
    {
        return $this->parentNodeId === null;
    }

    /** The reference handed to tools and cards */
    public function buildReference(): string
    {
        return 'drive/' . $this->id;
    }

    public static function buildTrashedNameSlot(int $nodeId): string
    {
        return self::TRASHED_NAME_SLOT_PREFIX . $nodeId;
    }

    /** Lower case, accents removed, whitespace folded */
    public static function foldName(string $name): string
    {
        $foldedName = mb_strtolower($name);
        $transliteratedName = function_exists('transliterator_transliterate')
            ? transliterator_transliterate('Any-Latin; Latin-ASCII', $foldedName)
            : @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $foldedName);
        $foldedName = is_string($transliteratedName) && $transliteratedName !== '' ? $transliteratedName : $foldedName;
        return trim((string)preg_replace('/\s+/', ' ', $foldedName));
    }

    /**
     * The name as given, or a reason it cannot be one: empty, `.`/`..`, a slash, a control character, too long.
     */
    public static function findInvalidNameReason(string $name): ?string
    {
        if ($name === '' || $name === '.' || $name === '..') {
            return 'a name cannot be empty, "." or ".."';
        }
        if (str_contains($name, '/') || preg_match('/[\x00-\x1F\x7F]/', $name) === 1) {
            return 'a name cannot contain "/" or control characters';
        }
        if (mb_strlen($name) > self::MAX_NAME_LENGTH) {
            return 'a name has at most ' . self::MAX_NAME_LENGTH . ' characters';
        }
        return null;
    }

    /**
     * Why a new or changed name is refused for its characters ({@see UNSAFE_NAME_CHARACTERS_PATTERN}, or a name of
     * joiners and whitespace only, {@see JOINERS_ONLY_NAME_PATTERN}), the name and the characters shown as `<U+202E>`;
     * null when it holds none. A name that is no valid UTF-8 is refused as well. A stored name that holds such a
     * character stays usable; only a name the caller gives meets this rule.
     */
    public static function findUnsafeNameCharactersReason(string $name): ?string
    {
        $matchResult = preg_match_all(static::UNSAFE_NAME_CHARACTERS_PATTERN, $name, $unsafeCharacterMatches);
        if ($matchResult === false) {
            return 'a name must be valid UTF-8';
        }
        if ($matchResult === 0) {
            if (preg_match(static::JOINERS_ONLY_NAME_PATTERN, $name) === 1) {
                return sprintf('"%s": a name cannot consist of joiners (U+200C, U+200D) and blanks only', static::escapeUnsafeNameCharacters($name));
            }
            return null;
        }
        $unsafeCharacters = array_values(array_unique($unsafeCharacterMatches[0]));
        return sprintf(
            '"%s": a name cannot contain control, text-direction or invisible characters (%s)',
            static::escapeUnsafeNameCharacters($name),
            implode(', ', array_map(static fn (string $unsafeCharacter): string => sprintf('U+%04X', mb_ord($unsafeCharacter, 'UTF-8')), $unsafeCharacters))
        );
    }

    /**
     * The text with every character of {@see ESCAPED_NAME_CHARACTERS_PATTERN} (the refused ones and the joiners)
     * written visibly as `<U+202E>`, for lines people read (consent cards, refusals): a stored name never renders
     * invisibly or reversed there
     */
    public static function escapeUnsafeNameCharacters(string $text): string
    {
        $escapedText = preg_replace_callback(
            static::ESCAPED_NAME_CHARACTERS_PATTERN,
            static fn (array $characterMatch): string => sprintf('<U+%04X>', mb_ord($characterMatch[0], 'UTF-8')),
            $text
        );
        return is_string($escapedText) ? $escapedText : (string)mb_convert_encoding($text, 'UTF-8', 'UTF-8');
    }
}
