<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Nodes;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Infrastructure\Base\DateTime\Date;

/**
 * What a file list asks for: one folder or the whole space (`isRecursive`), a name, families, a creation and change
 * window, the caller's own uploads or one creator's, an order ({@see ORDER_BY_VALUES}; names in natural order) and a page. Without filters and with the default order a folder lists like
 * {@see \DDD\Domain\CloudDrive\Services\DriveNodesService::findChildren()} (folders first, by name).
 */
class DriveNodeListQuery extends ValueObject
{
    public const string ORDER_BY_NAME = 'name';
    public const string ORDER_BY_CREATED = 'created';
    public const string ORDER_BY_SIZE = 'size';
    /** @var string Changed (never changed: created) */
    public const string ORDER_BY_UPDATED = 'updated';
    /** @var string The family in {@see DriveFileFamily::FAMILIES} order, then the extension, then the name */
    public const string ORDER_BY_KIND = 'kind';
    /** @var string The extension, then the name */
    public const string ORDER_BY_EXTENSION = 'extension';
    /** @var string The scan status of the shown version (clean, uploading, pending, failed, blocked, infected, purging), then the name */
    public const string ORDER_BY_STATUS = 'status';
    /** @var string The creator by the host's names (the client sends their order), then the name */
    public const string ORDER_BY_UPLOADER = 'uploader';
    public const array ORDER_BY_VALUES = [
        self::ORDER_BY_NAME, self::ORDER_BY_CREATED, self::ORDER_BY_UPDATED, self::ORDER_BY_SIZE, self::ORDER_BY_KIND,
        self::ORDER_BY_EXTENSION, self::ORDER_BY_STATUS, self::ORDER_BY_UPLOADER,
    ];

    /** @var int The most principal keys of an uploader order one list request carries (the query of a GET) */
    public const int MAX_UPLOADER_ORDER_KEYS = 200;

    public const string DIRECTION_ASC = 'asc';
    public const string DIRECTION_DESC = 'desc';

    /** @var int|null The folder; null = the root (ignored with `isRecursive`) */
    public ?int $folderNodeId = null;

    /** @var bool Every live node of the space, not only one folder's children */
    public bool $isRecursive = false;

    /** @var string|null Words of the name (case and accents do not matter) */
    public ?string $nameQuery = null;

    /** @var string|null One of {@see DriveFileFamily::FAMILIES}: files of that family only */
    public ?string $family = null;

    /** @var string[] Files of any of these families ({@see DriveFileFamily::FAMILIES}, OTHER included); `family` adds to them */
    public array $families = [];

    /** @var string|null Only nodes this principal created (the uploader filter; a principal key of the uploaders route) */
    public ?string $uploadedByPrincipalKey = null;

    /**
     * @var string[] Only files whose node origin is one of these ({@see ORIGINS}); empty = every origin. A recursive list
     *     then leaves folders out, a folder listing keeps its folders
     */
    public array $origins = [];

    /** @var string[] Every origin the `origin` filter takes ({@see DriveNode} `ORIGIN_*`) */
    public const array ORIGINS = [
        DriveNode::ORIGIN_UPLOAD, DriveNode::ORIGIN_AGENT, DriveNode::ORIGIN_COPY, DriveNode::ORIGIN_IMPORT, DriveNode::ORIGIN_MIGRATED,
    ];

    /** @var Date|null Created on or after this day */
    public ?Date $createdFrom = null;

    /** @var Date|null Created on or before this day */
    public ?Date $createdTo = null;

    /** @var Date|null Changed (never changed: created) on or after this day */
    public ?Date $modifiedFrom = null;

    /** @var Date|null Changed on or before this day */
    public ?Date $modifiedTo = null;

    /** @var int|null Files of at least this many bytes (folders and links drop out) */
    public ?int $minSizeBytes = null;

    /** @var int|null Files of at most this many bytes (folders and links drop out) */
    public ?int $maxSizeBytes = null;

    /** @var int|null Only nodes anywhere below this folder (with `isRecursive`) */
    public ?int $belowFolderNodeId = null;

    /** @var string[] Tags every node carries (lower case) */
    public array $tags = [];

    /** @var string[] Of {@see DriveSearchRequest::KINDS}: a node of one of them (FOLDER, FILE, a file family); empty = every kind */
    public array $kinds = [];

    /** @var string[] The filter names a space's search takes (the external search's names; file types go by `family`) */
    public const array SEARCH_FILTERS = ['modifiedFrom', 'modifiedTo', 'createdFrom', 'createdTo', 'minSizeBytes', 'maxSizeBytes', 'inFolderId'];

    /** @var string|null Only nodes this account created (principal key `account:<id>`, `system:<job>`) */
    public ?string $createdByPrincipalKey = null;

    /** @var string One of ORDER_BY_VALUES */
    public string $orderBy = self::ORDER_BY_NAME;

    /** @var string `asc` or `desc` */
    public string $orderDirection = self::DIRECTION_ASC;

    /** @var int[] Only these nodes (at most {@see MAX_NODE_IDS}); empty = no restriction */
    public array $driveNodeIds = [];

    /** @var int The most node ids one list query takes */
    public const int MAX_NODE_IDS = 500;

    public bool $includeSystem = false;

    public int $limit = 100;

    /** @var int Rows skipped (the page cursor of a filtered or reordered list) */
    public int $offset = 0;

    /** True when nothing narrows the list (no name, family, window, creator, origin or node ids): its size comes from counters */
    public function isUnfiltered(): bool
    {
        return $this->nameQuery === null && $this->family === null && $this->createdFrom === null && $this->createdTo === null
            && $this->createdByPrincipalKey === null && $this->driveNodeIds === [] && !$this->hasSearchFilters()
            && $this->families === [] && $this->uploadedByPrincipalKey === null && $this->origins === [];
    }

    /** True when a change window, a size range, a folder, tags or kinds narrow the list */
    public function hasSearchFilters(): bool
    {
        return $this->modifiedFrom !== null || $this->modifiedTo !== null || $this->minSizeBytes !== null
            || $this->maxSizeBytes !== null || $this->belowFolderNodeId !== null || $this->tags !== [] || $this->kinds !== [];
    }

    /** True when the list is a plain folder listing (the name cursor of findChildren() applies) */
    public function isPlainFolderListing(): bool
    {
        return !$this->isRecursive && $this->nameQuery === null && $this->family === null && $this->createdFrom === null
            && $this->createdTo === null && $this->createdByPrincipalKey === null && $this->driveNodeIds === []
            && !$this->hasSearchFilters() && $this->orderBy === self::ORDER_BY_NAME && $this->orderDirection === self::DIRECTION_ASC
            && $this->families === [] && $this->uploadedByPrincipalKey === null && $this->origins === [];
    }
}
