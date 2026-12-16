<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Nodes;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Traits\Serializer\Attributes\HideProperty;

/**
 * One file or folder as a file manager draws it: the node's facts plus what a list needs beside them — the family,
 * the scan status of what the file shows, a pending newer version, uncommitted working-copy changes, display names of
 * the people, a thumbnail of a released raster image, and in the trash when it is purged.
 */
class DriveNodeListItem extends ValueObject
{
    /** @var string A content search hit matched by meaning (the dense part of the drive service's content index) */
    public const string MATCHED_BY_MEANING = 'MEANING';

    /** @var string A content search hit matched by the words of its text */
    public const string MATCHED_BY_WORDS = 'WORDS';

    /** @var string A search hit matched by its name */
    public const string MATCHED_BY_NAME = 'NAME';

    /** @var string A content search hit found by a translation of the query ({@see $translatedTerm}: "auge" ≈ "eye") */
    public const string MATCHED_BY_TRANSLATION = 'TRANSLATION';

    /** @var string[] Every value of {@see $matchedBy} */
    public const array MATCHED_BY_VALUES = [self::MATCHED_BY_MEANING, self::MATCHED_BY_WORDS, self::MATCHED_BY_NAME, self::MATCHED_BY_TRANSLATION];

    /** A content search hit found in a passage of the file's text */
    public const string MATCHED_PART_PASSAGE = 'PASSAGE';

    /** A content search hit found by the file's facts: its name, path, description or tags */
    public const string MATCHED_PART_DESCRIPTION = 'DESCRIPTION';

    /** Rank class of a search hit: the folded name equals the query (with or without its extension) */
    public const string RANK_CLASS_EXACT_NAME = 'EXACT_NAME';

    /** Rank class: the folded name starts with the query */
    public const string RANK_CLASS_NAME_PREFIX = 'NAME_PREFIX';

    /** Rank class: the name, description or tags hold the query's words as one phrase (queries of two words or more) */
    public const string RANK_CLASS_PHRASE = 'PHRASE';

    /** Rank class: every content word of the query is in the name or in the file (words of the index) */
    public const string RANK_CLASS_ALL_WORDS = 'ALL_WORDS';

    /**
     * Rank class: holds a translation of the query (the host's `translatedTerms`, e.g. "eye" for "auge") in its name or
     * words; below the literal classes, above meaning
     */
    public const string RANK_CLASS_TRANSLATED_WORDS = 'TRANSLATED_WORDS';

    /**
     * Rank class: holds the query's words only in its description, tags or path, not in its name or text (a stored
     * generation prompt, say); under the cut when the search has name or text hits, a long description counts less
     */
    public const string RANK_CLASS_DESCRIPTION_WORDS = 'DESCRIPTION_WORDS';

    /** Rank class: found by the meaning of the query (its embedding), not by all of its words */
    public const string RANK_CLASS_MEANING = 'MEANING';

    /** Rank class: some, not all, content words of the query are in the file (after the meaning hits) */
    public const string RANK_CLASS_SOME_WORDS = 'SOME_WORDS';

    /** @var string[] The rank classes, best first: a search answers its hits in this order */
    public const array RANK_CLASSES = [
        self::RANK_CLASS_EXACT_NAME, self::RANK_CLASS_NAME_PREFIX, self::RANK_CLASS_PHRASE, self::RANK_CLASS_ALL_WORDS,
        self::RANK_CLASS_TRANSLATED_WORDS, self::RANK_CLASS_DESCRIPTION_WORDS, self::RANK_CLASS_MEANING, self::RANK_CLASS_SOME_WORDS,
    ];

    public int $id = 0;

    public int $driveSpaceId = 0;

    /** @var int|null The folder; null for the root */
    public ?int $parentNodeId = null;

    /** @var string FOLDER, FILE or LINK */
    public string $nodeType = DriveNode::NODE_TYPE_FILE;

    public string $name = '';

    /** @var string Lower case, without the dot ('' for folders and names without one) */
    public string $extension = '';

    /** @var string|null One of {@see DriveFileFamily::FAMILIES}; null for folders */
    public ?string $family = null;

    public ?string $contentType = null;

    /** @var int|null Size of the newest version */
    public ?int $sizeBytes = null;

    public ?int $versionNumber = null;

    /** @var int|null Live children of a folder */
    public ?int $childCount = null;

    public ?string $description = null;

    /** @var string[] */
    public array $tags = [];

    /**
     * @var string|null What the file shows ({@see \DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob::SCAN_STATUSES}):
     *      the released version's, or while none is released the newest version's; null for folders
     */
    public ?string $scanStatus = null;

    /** @var bool A newer version waits for its scan while the current one stays readable */
    public bool $hasPendingVersion = false;

    /** @var int|null The newest version's number, when it is not the current one (waiting, failed or refused) */
    public ?int $latestVersionNumber = null;

    /** @var string|null The newest version's state when it is not the current one: UPLOADING, PENDING, FAILED, INFECTED, BLOCKED, PURGING */
    public ?string $latestVersionScanStatus = null;

    /**
     * @var string|null Why the newest version is not current (the scan's finding, the type policy's refusal), when
     *     known; a multi-tenant drive service names no finding of the scan (the outcome is {@see $latestVersionScanStatus})
     */
    public ?string $latestVersionStateReason = null;

    /** @var string|null The code of {@see $latestVersionStateReason} (the blob's `stateReasonCode`: `SCAN_TOO_LARGE`, `TYPE_POLICY`, …); null while the version is readable or from an older service */
    public ?string $latestVersionStateReasonCode = null;

    /** @var int|null The scan limit in bytes the newest version was above (`SCAN_TOO_LARGE`); null otherwise or from an older service */
    public ?int $latestVersionScanLimitBytes = null;

    /**
     * @var string|null The AI mark of the file's picture (`AIImageKind::GENERATED` or `EDITED`), as the drive service
     *     read it from the newest version's bytes; null for folders, other files, pictures without a mark or not read
     *     (above 25 MB, or written before the service read marks). A screen shows its AI badge from it
     */
    public ?string $aiImageKind = null;

    /** @var bool A working copy (an agent sandbox) holds saved, uncommitted changes of this node */
    public bool $hasWorkingCopyChanges = false;

    /** @var bool Written by a third party (a shared space): shown, never trusted */
    public bool $isContentUntrusted = false;

    public bool $isSystem = false;

    /**
     * @var string|null A short-lived inline URL of a released JPEG, PNG, GIF or WebP; with `previewState` READY the
     *     host's URL of its THUMBNAIL preview (320 px WebP, cacheable for the URL's window) instead of the original
     */
    public ?string $thumbnailUrl = null;

    /**
     * @var string|null The previews of a released picture (JPEG, PNG, GIF, WebP, HEIC, SVG), PDF or Office document
     *     (page 1, where the service has Office renditions on), or the excerpt of a text file: PENDING, RUNNING, READY,
     *     FAILED (the file gives no picture) or NOT_APPLICABLE; null for every other file and from a service without
     *     previews
     */
    public ?string $previewState = null;

    /** @var string[] The READY preview kinds (THUMBNAIL, TILE, PREVIEW) */
    public array $previewKinds = [];

    /** @var int|null The version the previews belong to (the shown one) */
    public ?int $previewVersionId = null;

    /** @var string|null A tiny `data:image/webp;base64,…` picture to show while the thumbnail loads */
    public ?string $previewPlaceholder = null;

    /** @var int|null Width of the largest READY preview (its aspect is the picture's) */
    public ?int $previewWidth = null;

    /** @var int|null Height of the largest READY preview */
    public ?int $previewHeight = null;

    /**
     * @var string|null The first lines of a released text, code, CSV or Markdown file as plain text (at most 8 lines,
     *     600 characters by the service's default; control and text-direction characters written as `<U+XXXX>`), its
     *     tile instead of a picture; `previewKinds` stays empty. Foreign text: show it as text (a `<pre>`), never as
     *     markup. Null for every other file and from an older service
     */
    public ?string $previewExcerpt = null;

    /** @var string|null The host's URL of the TILE preview (960 px WebP) when READY */
    public ?string $tileUrl = null;

    /** @var string|null The host's URL of the PREVIEW preview (2048 px WebP) when READY: a lightbox before the original */
    public ?string $previewUrl = null;

    /** @var bool The server offers a PDF rendition of this released Office file (`GET …/nodes/{id}/rendition`) */
    public bool $hasPdfRendition = false;

    /**
     * @var bool The server offers this released SVG as a picture from its sanitised copy: an INLINE grant
     * (`GET …/nodes/{id}/content?purpose=INLINE`) answers the copy as `image/svg+xml` for an `<img>`, or an attachment
     * (`isInline` false) when no copy could be made
     */
    public bool $hasSanitizedImage = false;

    public ?string $createdByPrincipalKey = null;

    /** @var string|null The creator's display name (the application's names; null when it gives none) */
    public ?string $createdByName = null;

    /** @var string|null The account the creator acted for (a staff member signed in as another account); null otherwise (principal key `account:<id>`, `system:<job>`) */
    public ?string $createdOnBehalfOfPrincipalKey = null;

    /** @var string|null That account's display name */
    public ?string $createdOnBehalfOfName = null;

    public ?DateTime $createdAt = null;

    public ?DateTime $updatedAt = null;

    public ?DateTime $trashedAt = null;

    public ?string $trashedByPrincipalKey = null;

    public ?string $trashedByName = null;

    /** @var DateTime|null Trash only: when the maintenance deletes it for good */
    public ?DateTime $purgeAfter = null;

    /**
     * @var string|null A copy: the file source it came from (`external` = a connected drive), from the oldest version
     * with a typed import origin; null for every other file and outside the internal audience
     */
    public ?string $copySourceName = null;

    /** @var string|null A copy from a connected drive: its provider (`AgentConnection::PROVIDER_*`), e.g. for "Kopie aus Google Drive" */
    public ?string $copyProvider = null;

    /**
     * @var string|null A file's origin (`DriveNode::ORIGIN_*`: UPLOAD, AGENT, COPY, IMPORT, MIGRATED): how the file came
     *     into being, set by its first write and never changed by later versions; null for folders, links and the files
     *     of a connected drive (and from a service before 0.4.0)
     */
    public ?string $origin = null;

    /**
     * @var string|null The origin of the version the file shows (`DriveFileVersion::$origin`: the current version, while
     *     none is released the newest); null where `origin` is null
     */
    public ?string $currentVersionOrigin = null;

    /**
     * @var string|null A content search hit (`inContent=true` on a service with the content index): the text around
     *     the hit, up to about 600 characters. Foreign text of the file: shown as text, never interpreted; null for
     *     name hits, other lists and older services
     */
    public ?string $passage = null;

    /** {@see $passageOmittedReason}: the drive service read the hit's text too late (its passages' time or the call's deadline) */
    public const string PASSAGE_OMITTED_REASON_BUDGET = 'BUDGET';

    /** {@see $passageOmittedReason}: the passage lies past the part of a long text the service reads */
    public const string PASSAGE_OMITTED_REASON_READ_CAP = 'READ_CAP';

    /** {@see $passageOmittedReason}: the hit is past the hits of a page that get a passage */
    public const string PASSAGE_OMITTED_REASON_PAGE_LIMIT = 'PAGE_LIMIT';

    /**
     * @var string|null A content hit found in a passage of its text that comes without it, and why: `BUDGET`,
     *     `READ_CAP` or `PAGE_LIMIT` (drive server 3.16.1); null with a passage, for a name hit and from older services.
     *     The hit itself is never dropped for it
     */
    public ?string $passageOmittedReason = null;

    /** @var int|null The 1-based page of {@see $passage} in the document; null when unknown or without passage */
    public ?int $page = null;

    /** {@see $page} counts pages (PDF, text, documents) */
    public const string PAGE_KIND_PAGE = 'PAGE';

    /** {@see $page} counts the slides of a presentation */
    public const string PAGE_KIND_SLIDE = 'SLIDE';

    /** {@see $page} counts the sheets of a spreadsheet */
    public const string PAGE_KIND_SHEET = 'SHEET';

    /** @var string|null What {@see $page} counts: PAGE, SLIDE or SHEET; null without page */
    public ?string $pageKind = null;

    /** @var int|null The 1-based line where the passage starts, in a text without pages (text, Markdown, code); null otherwise */
    public ?int $line = null;

    /**
     * @var string|null What the meaning of the query matched: the part of a picture's machine caption (a sentence of
     *     the caption, its visible text or a keyword; to mark "auge" ≈ "eye"), or for a hit found by meaning in its text
     *     the sentence of {@see $passage} closest to the query ({@see $meaningMatchRange} says where); null for other hits
     *     and when the service could not tell within its deadline. Foreign text: shown as text, never interpreted
     */
    public ?string $meaningMatchText = null;

    /**
     * @var bool|null The passage's page was read by OCR (a scanned page without text layer): its words may hold reading
     *     errors; false when the service read the hit's text and it was no OCR; null when not known (a hit past the
     *     service's passage limit, whose text was not read; a listing; a service without OCR)
     */
    public ?bool $isReadByOcr = null;

    /**
     * @var DriveTextRange|null Where {@see $meaningMatchText} lies in {@see $passage} (UTF-16 code units: the indices of
     *     a JavaScript string); null when it is not in the passage (a caption word of a picture) or there is none
     */
    public ?DriveTextRange $meaningMatchRange = null;

    /**
     * @var DriveSearchPassages|null Further matched places in the same file beside the hit's own passage (other pages,
     *     slides, sheets or lines), best first, each with its highlights; null when there are none and from services
     *     before the one that sends them
     */
    public ?DriveSearchPassages $furtherMatches = null;

    /**
     * @var string[] The folders of a search hit from below its space's root down to the folder that holds it (the
     *     breadcrumb: `['Team', 'assets']`; empty = the root); names of people's folders, shown as text. Empty outside a
     *     search and from services before the one that sends it
     */
    public array $folderNames = [];

    /**
     * @var string|null The translation of the query that found the hit (`matchedBy` TRANSLATION, rank class
     *     TRANSLATED_WORDS), to show "auge" ≈ "eye"; null for other hits and from services before the one that sends it
     */
    public ?string $translatedTerm = null;

    /**
     * @var string|null The strongest way a search hit matched: MEANING, WORDS, NAME or TRANSLATION ({@see MATCHED_BY_VALUES}); null
     *     outside a content search and from older services
     */
    public ?string $matchedBy = null;

    /**
     * @var string|null Which part of the file a content search hit matched: PASSAGE ({@see MATCHED_PART_PASSAGE}) or
     *     DESCRIPTION ({@see MATCHED_PART_DESCRIPTION}); null for name hits, other lists and older services
     */
    public ?string $matchedPart = null;

    /**
     * @var string|null The rank class of a content search hit ({@see RANK_CLASSES}, best first): the answer is ordered by
     *     class, then by score inside a class; null outside a content search and from services before 3.8.0
     */
    public ?string $rankClass = null;

    /**
     * @var float|null The hit's score inside its rank class (reciprocal rank fusion of name, words and meaning; higher =
     *     better); comparable only within one answer; null outside a content search
     */
    public ?float $searchScore = null;

    /**
     * @var float|null The cosine similarity of the query's meaning to the hit's best matching part (0 to 1; higher =
     *     closer), for every hit the meaning search found, whatever its class; null when meaning did not find it,
     *     outside a content search and from services before 3.15.0
     */
    public ?float $meaningSimilarity = null;

    /**
     * @var bool|null Some of the file's passages still wait for their meaning vectors (a backlog): found by meaning
     *     through the parts that have one; null when not known (services before 3.15.2, hits past the passage limit)
     */
    public ?bool $isMeaningPending = null;

    /**
     * @var DriveTextRanges|null The parts of {@see $name} that match the query's words (UTF-16 code units); null outside
     *     a content search, empty when the name does not hold a query word
     */
    public ?DriveTextRanges $nameHighlights = null;

    /**
     * @var DriveTextRanges|null The parts of {@see $passage} that match the query's words (UTF-16 code units); null
     *     without passage
     */
    public ?DriveTextRanges $passageHighlights = null;

    /**
     * @var bool The hit is below the search's quality cut: sent only when the request asked for those hits
     *     (`includeBelowCut=true`), after every hit above the cut
     */
    public bool $isBelowCut = false;

    /**
     * @var float|null The client's rerank of a content search judged this hit ({@see \DDD\Domain\CloudDrive\Services\DriveSearchService::rerankContentHitsWhenDue()}):
     *     1.0 = the rerank kept it, 0.0 = the rerank judged it and left it out; null = no rerank ran or it was not
     *     judged (beyond the rerank's candidates). Set by the client, never sent by the service and never serialized
     */
    #[HideProperty]
    public ?float $rerankScore = null;

    /**
     * The way the hit matched as one of {@see MATCHED_BY_VALUES} (case and spaces ignored); null for none or an unknown
     * value
     */
    public function findKnownMatchedBy(): ?string
    {
        $matchedBy = strtoupper(trim((string)$this->matchedBy));
        return in_array($matchedBy, self::MATCHED_BY_VALUES, true) ? $matchedBy : null;
    }

    /**
     * @var int The breadcrumb the drive service reads for a hit ({@see $folderNames}) stops at this many levels: a list
     *     this long may lack its top folders, so the path is read instead
     */
    public const int MAX_TRUSTED_FOLDER_NAMES = 63;

    /**
     * The path of a search hit inside its space (`Team/assets/logo.png`) from its breadcrumb and name, without a read
     * of the node: null when the answer carried no breadcrumbs (`$hasFolderNames` false: an older service, an empty
     * list could not tell the root from unknown), for a name or folder name that cannot be a path segment, and for a
     * breadcrumb as deep as the service's read of it ({@see MAX_TRUSTED_FOLDER_NAMES})
     */
    public function findPathInSpaceOfSearchHit(bool $hasFolderNames): ?string
    {
        if (!$hasFolderNames || $this->name === '' || count($this->folderNames) >= self::MAX_TRUSTED_FOLDER_NAMES) {
            return null;
        }
        $pathSegments = [];
        foreach ([...$this->folderNames, $this->name] as $pathSegment) {
            if (!is_string($pathSegment) || $pathSegment === '' || str_contains($pathSegment, '/')) {
                return null;
            }
            $pathSegments[] = $pathSegment;
        }
        return implode('/', $pathSegments);
    }

    /** Whether the hit carries a passage of the file's text */
    public function hasPassage(): bool
    {
        return trim((string)$this->passage) !== '';
    }

    /**
     * Whether a content search found the file by its facts only (path, name, description, tags; e.g. a picture by its
     * caption): matched by words or meaning, but without a passage of its text. A hit whose passage the drive service
     * left out ({@see $passageOmittedReason}: read too late, past the read cap or the page's passage hits) was found in
     * its text and is no facts-only hit.
     */
    public function isFactsOnlyHit(): bool
    {
        return in_array($this->findKnownMatchedBy(), [self::MATCHED_BY_WORDS, self::MATCHED_BY_MEANING], true)
            && !$this->hasPassage()
            && trim((string)($this->passageOmittedReason ?? '')) === '';
    }

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic((string)$this->id);
    }
}
