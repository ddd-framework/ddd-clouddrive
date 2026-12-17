<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\AI;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDriveFindRequest;
use DDD\Domain\AI\Entities\Drives\AgentDriveFile;
use DDD\Domain\AI\Entities\Drives\AgentDriveFindResult;
use DDD\Domain\AI\Entities\Drives\AgentDriveFiles;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Entities\Drives\AgentDrivePath;
use DDD\Domain\AI\Entities\Drives\AgentDriveTextRanges;
use DDD\Domain\AI\Services\Drives\AgentDriveFileFinder;
use DDD\Domain\CloudDrive\Entities\AI\Mounts\DriveMountedNode;
use DDD\Domain\CloudDrive\Entities\AI\Search\DriveCrossSpaceContinuation;
use DDD\Domain\CloudDrive\Entities\AI\Search\DriveMountSearchPlan;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveFileFamily;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItem;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItems;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListPage;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNameQuery;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodes;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveTextRanges;
use DDD\Domain\CloudDrive\Entities\Remote\DriveServiceCalls;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAgentStoreService;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveScopeGrant;
use DDD\Domain\CloudDrive\Services\DriveNodesService;
use DDD\Domain\CloudDrive\Services\DriveSearchService;
use DDD\Domain\CloudDrive\Services\DriveSpacesService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\AuthService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use DDD\Infrastructure\Untrusted\UnsafeNameCharacters;
use DDD\Domain\Base\Repo\DB\Doctrine\Scopes\ScopeBoundServiceStateInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * `findFiles` in the mounts of the drive store: a space of ours through the service's node search (C3: name, family,
 * change date, size, below a folder, the service's continuation; words search the content too where the service
 * has its content index (`inContent`: by the words and by their meaning, hits reranked like the screen's, each with
 * its passage, page and how it matched, see {@see applyContentMatches()}); kinds and tags filtered here, the stem
 * matches of a name merged here; system folders `work/` and `.agent/` only when `in` names a folder inside one, see
 * {@see includesSystemNodesBelow()}), an
 * external mount through {@see ExternalDriveAgentStoreService::findFiles()} (the provider's name and content search
 * inside the space's root).
 *
 * A content search for the agent is cut to what matches: one search over several spaces of ours sends the searches of
 * every space side by side and reranks their hits once ({@see findPrefetchedSearchPage()}); weak hits are left out and
 * counted ({@see isWeakContentHit()}), passage hits come before name hits and hits found by their facts alone
 * ({@see orderFoundFiles()}), whose description is cut and marked `matched by its description`
 * ({@see applyFoundDescription()}); a skipped meaning search is named.
 */
class CloudDriveAgentDriveFileFinderService extends Service implements AgentDriveFileFinder, ScopeBoundServiceStateInterface, ResetInterface
{
    /**
     * @var array<string, string[]> A findFiles kind → the file families of our drive. TEXT is every file the agent reads
     * as text: plain text and markdown (TEXT) and code and data files (CODE: JSON, XML, YAML, HTML, scripts), which
     * the drive keeps in a family of their own.
     */
    public const array FAMILIES_BY_KIND = [
        AgentDriveFindRequest::KIND_PDF => [DriveFileFamily::FAMILY_PDF],
        AgentDriveFindRequest::KIND_DOCUMENT => [DriveFileFamily::FAMILY_DOCUMENT],
        AgentDriveFindRequest::KIND_SPREADSHEET => [DriveFileFamily::FAMILY_SPREADSHEET],
        AgentDriveFindRequest::KIND_PRESENTATION => [DriveFileFamily::FAMILY_PRESENTATION],
        AgentDriveFindRequest::KIND_IMAGE => [DriveFileFamily::FAMILY_IMAGE],
        AgentDriveFindRequest::KIND_TEXT => [DriveFileFamily::FAMILY_TEXT, DriveFileFamily::FAMILY_CODE],
    ];

    /** @var string[] Kinds no space of ours holds (native documents of a provider) */
    public const array PROVIDER_ONLY_KINDS = [AgentDriveFindRequest::KIND_GOOGLE_DOC, AgentDriveFindRequest::KIND_GOOGLE_SHEET, AgentDriveFindRequest::KIND_GOOGLE_SLIDES];

    /** @var int The nodes the stem stage of a name search looks at, at most */
    public const int STEM_CANDIDATE_LIMIT = 200;

    /** @var string The setting of the lowest rerank score a content hit of `findFiles` keeps ({@see DEFAULT_MIN_RERANK_SCORE}) */
    public const string SETTING_MIN_RERANK_SCORE = 'CloudDrive.settings.search.agentMinRerankScore';

    /**
     * @var float The lowest rerank score kept when the setting is not given: ddd-ai's rerank answers a verdict (1.0 kept,
     *     0.0 left out, {@see DriveNodeListItem::$rerankScore}), so every hit it left out goes
     */
    public const float DEFAULT_MIN_RERANK_SCORE = 0.5;

    /** @var int The characters of a found file's description the model reads at most */
    public const int MAX_FOUND_DESCRIPTION_CHARACTERS = 160;

    /** @var string How a hit found by its facts alone (name, path, description, tags; no passage) is marked */
    public const string FACTS_MATCH_TEXT = 'matched by its description';

    /** @var string The note of a place left without hits that has more results; %s is a findFiles continuation */
    public const string MORE_RESULTS_NOTE = 'more results: %s (pass it as continuation)';

    /** @var string ddd-agents' search over the mounts, whose continuation encoding the paging note uses */
    public const string AGENT_DRIVE_FIND_SERVICE_CLASS = 'DDD\\Domain\\AI\\Services\\Drives\\AgentDriveFindService';

    /** @var string The note of a content search whose meaning part the service skipped */
    public const string MEANING_SKIPPED_NOTE = 'meaning search skipped, found by words and names only';

    /** The note of hits whose passages the drive service read too late, for a ddd-agents without `AgentDriveFindResult::$partialReason`; %d the hits */
    public const string PASSAGES_NOT_LOADED_NOTE = 'content passages of %d hits not loaded in time';

    /** `AgentDriveFindResult::PARTIAL_REASON_PASSAGES_NOT_LOADED` of ddd-agents 2.26.1 */
    public const string PARTIAL_REASON_PASSAGES_NOT_LOADED = 'PASSAGES_NOT_LOADED';

    /** `AgentDriveFindResult::PARTIAL_REASON_NAMES_ONLY` of ddd-agents 2.26.1 */
    public const string PARTIAL_REASON_NAMES_ONLY = 'NAMES_ONLY';

    /** Milliseconds of a search's deadline kept for the way back (the answer's transfer, the host's own work) */
    public const int DEADLINE_RETURN_MARGIN_MILLISECONDS = 1000;

    /** The least `deadlineMilliseconds` sent to the drive service (its own floor) */
    public const int MIN_SERVICE_DEADLINE_MILLISECONDS = 500;

    /** @var string The principal key prefix of an account in the drive service (`account:7`) */
    public const string ACCOUNT_PRINCIPAL_KEY_PREFIX = 'account:';

    /** @var AgentToolCallProvenance|null The call whose side-by-side pages were received (compared by identity) */
    protected ?AgentToolCallProvenance $receivedCallProvenance = null;

    /**
     * @var array<int, DriveNodeListPage> The pages a side-by-side search received and no mount took yet, by space id
     *     (implementation cache of one `findFiles` call, never serialized)
     */
    protected array $receivedPagesBySpaceId = [];

    /** @var AgentToolCallProvenance|null The call whose search pages are prefetched (compared by identity) */
    protected ?AgentToolCallProvenance $prefetchCallProvenance = null;

    /** @var string|null The search the prefetched pages answer ({@see buildPrefetchKey()}) */
    protected ?string $prefetchKey = null;

    /**
     * @var array<int, DriveNodeListPage> The pages of the prefetched spaces not yet taken, by space id, in the service's
     *     order (implementation cache of one `findFiles` call, never serialized)
     */
    protected array $prefetchedPagesBySpaceId = [];

    /** @var array<int, int> The joint rerank's position of each prefetched item, by its object id */
    protected array $prefetchRerankPositionByItemObjectId = [];

    /**
     * @var array<int, bool> The received pages of the call already reranked together ({@see acceptReceivedPagesRankedTogether()}),
     *     by space id: their mount reranks nothing more (implementation cache of one `findFiles` call)
     */
    protected array $rerankedReceivedSpaceIds = [];

    /** @var AgentToolCallProvenance|null The call whose spaces were read side by side (compared by identity, {@see prefetchSpacesOfCall()}) */
    protected ?AgentToolCallProvenance $spacesPrefetchCallProvenance = null;

    public function getStoreName(): string
    {
        return CloudDriveAgentDriveStoreService::STORE_NAME;
    }

    /** @var string The grouped finder port of ddd-agents 2.26+: beside it the external mounts have their own finder */
    public const string AGENT_DRIVE_GROUPED_FILE_FINDER_CLASS = 'DDD\\Domain\\AI\\Services\\Drives\\AgentDriveGroupedFileFinder';

    /**
     * A space of ours (its key is its id) or an external mount; beside ddd-agents 2.26+ the external mounts are
     * searched by {@see External\GroupedFinders\ExternalDriveAgentDriveGroupedFileFinderService} (the roots of one
     * connection with one provider search), so this finder leaves them out. A direct {@see findFiles()} of an external
     * mount still answers.
     */
    public function searchesMount(AgentDriveMount $agentDriveMount): bool
    {
        if (ExternalDriveAgentStoreService::isExternalMount($agentDriveMount)) {
            return static::class !== self::class || !interface_exists(static::AGENT_DRIVE_GROUPED_FILE_FINDER_CLASS);
        }
        return ctype_digit($agentDriveMount->spaceKey);
    }

    public function findFiles(AgentToolCallProvenance $callProvenance, AgentDriveMount $agentDriveMount, AgentDriveFindRequest $agentDriveFindRequest): AgentDriveFindResult
    {
        if (ExternalDriveAgentStoreService::isExternalMount($agentDriveMount)) {
            /** @var ExternalDriveAgentStoreService $externalDriveAgentStoreService */
            $externalDriveAgentStoreService = DDDService::instance()->getService(ExternalDriveAgentStoreService::class);
            return $externalDriveAgentStoreService->findFiles($callProvenance, $agentDriveMount, $agentDriveFindRequest);
        }
        $planStartedAt = hrtime(true);
        $driveMountSearchPlan = $this->buildSearchPlan($callProvenance, $agentDriveMount, $agentDriveFindRequest);
        if ($driveMountSearchPlan->earlyResult !== null) {
            return $driveMountSearchPlan->earlyResult;
        }
        if ($driveMountSearchPlan->agentDriveMount !== null && ExternalDriveAgentStoreService::isExternalMount($driveMountSearchPlan->agentDriveMount)) {
            /** @var ExternalDriveAgentStoreService $externalDriveAgentStoreService */
            $externalDriveAgentStoreService = DDDService::instance()->getService(ExternalDriveAgentStoreService::class);
            return $externalDriveAgentStoreService->findFiles($callProvenance, $driveMountSearchPlan->agentDriveMount, $agentDriveFindRequest);
        }
        $planMilliseconds = static::findMillisecondsSince($planStartedAt);
        $driveNodeListPage = $this->findSearchPageOfPlan($callProvenance, $agentDriveFindRequest, $driveMountSearchPlan);
        $driveNodeListPage->searchTimings = 'plan;dur=' . $planMilliseconds . ($driveNodeListPage->searchTimings !== null && $driveNodeListPage->searchTimings !== '' ? ', ' . $driveNodeListPage->searchTimings : '');
        return $this->buildFindResultOfPlan($callProvenance, $agentDriveFindRequest, $driveMountSearchPlan, $driveNodeListPage);
    }

    /** The whole milliseconds since `$startedAtHr` (an `hrtime(true)` value) */
    protected static function findMillisecondsSince(int $startedAtHr): int
    {
        return (int)round((hrtime(true) - $startedAtHr) / 1_000_000);
    }

    /**
     * Whether only a person's screen shows the hits of this request (ddd-agents 2.27.1+
     * `AgentDriveFindRequest::$isReadByPersonOnly`: the file search widget's next page of a place, "Search again"): the
     * page then keeps the service's order, as the drive screen does, without the model rerank, which only orders and
     * cuts hits for a model's answer
     */
    public static function isReadByPersonOnly(AgentDriveFindRequest $agentDriveFindRequest): bool
    {
        return property_exists($agentDriveFindRequest, 'isReadByPersonOnly') && $agentDriveFindRequest->isReadByPersonOnly === true;
    }

    /**
     * The C3 search of one mount of ours as a plan, before the call: `in` as a reference (`drive/<id>`) names a folder
     * of any space, so the search runs in the mount of that folder's space (an external mount's plan names that mount
     * and nothing else); only native documents of a provider asked: the answer without a call.
     *
     * @throws BadRequestException|NotFoundException
     */
    public function buildSearchPlan(AgentToolCallProvenance $callProvenance, AgentDriveMount $agentDriveMount, AgentDriveFindRequest $agentDriveFindRequest): DriveMountSearchPlan
    {
        $driveMountSearchPlan = new DriveMountSearchPlan();
        $inFolderNode = null;
        if (static::isReference($agentDriveFindRequest->pathInMount)) {
            $driveMountedNode = $this->requireReferencedFolder($callProvenance, $agentDriveMount, $agentDriveFindRequest->pathInMount);
            $agentDriveMount = $driveMountedNode->agentDriveMount;
            $inFolderNode = $driveMountedNode->driveNode;
        }
        $driveMountSearchPlan->agentDriveMount = $agentDriveMount;
        if (ExternalDriveAgentStoreService::isExternalMount($agentDriveMount)) {
            return $driveMountSearchPlan;
        }
        $requestedKinds = $agentDriveFindRequest->kinds;
        if ($requestedKinds !== [] && array_diff($requestedKinds, static::PROVIDER_ONLY_KINDS) === []) {
            // only native documents of a provider asked: none lie here
            $driveMountSearchPlan->earlyResult = $this->buildEmptyFindResult($agentDriveMount);
            return $driveMountSearchPlan;
        }
        // the space is read only to resolve a folder of `in`: a search of the whole space names it by the mount's key
        // (its id), and the service applies the caller's rights to it (C3 answers 404 for a space the caller does not
        // read, the search across spaces leaves it out): no read of every searched space before the search
        $driveSpaceId = ctype_digit($agentDriveMount->spaceKey) ? (int)$agentDriveMount->spaceKey : 0;
        $driveSpace = null;
        if ($driveSpaceId <= 0 || ($inFolderNode === null && $agentDriveFindRequest->pathInMount !== '')) {
            // a search over several mounts (ddd-agents gives it a deadline): the spaces of every mount of the call in
            // one window of reads, each plan's own read then answers from the memo
            if (static::findServiceDeadlineMilliseconds($agentDriveFindRequest) !== null) {
                $this->prefetchSpacesOfCall($callProvenance);
            }
            $driveSpace = $this->requireSpace($driveSpaceId);
        }
        $driveMountSearchPlan->isReadByPersonOnly = static::isReadByPersonOnly($agentDriveFindRequest);
        $limit = max(1, min(AgentDriveServiceCallsService::MAX_SEARCH_LIMIT, $agentDriveFindRequest->limit));
        // `*.json` words name extensions: the rest of the query is the name; one extension alone narrows the name search
        // to `.json`, the exact ending is checked here
        $driveExtensionQuery = DriveNameQuery::extractExtensions($agentDriveFindRequest->query);
        $nameQuery = $driveExtensionQuery->nameQuery;
        $extensions = $driveExtensionQuery->extensions;
        $serviceQuery = $nameQuery !== '' ? $nameQuery : (count($extensions) === 1 ? '.' . $extensions[0] : '');
        // C3: the service's node search with the filters it knows; the kinds and tags are filtered here
        $searchParameters = [
            'query' => $serviceQuery,
            'limit' => $limit,
            'changedSince' => $agentDriveFindRequest->changedSince?->format('Y-m-d'),
            'changedUntil' => $agentDriveFindRequest->changedUntil?->format('Y-m-d'),
            'minSizeBytes' => $agentDriveFindRequest->minSizeBytes,
            'maxSizeBytes' => $agentDriveFindRequest->maxSizeBytes,
        ];
        foreach ($this->buildCreationAndOriginParameters($callProvenance, $agentDriveFindRequest) as $parameterName => $parameterValue) {
            $searchParameters[$parameterName] = $parameterValue;
        }
        // only family kinds asked: the service filters by their families (FILE / FOLDER mixed in are filtered here)
        $familyKinds = array_values(array_intersect($requestedKinds, array_keys(static::FAMILIES_BY_KIND)));
        $families = $familyKinds !== [] && count($familyKinds) === count($requestedKinds)
            ? array_values(array_unique(array_merge(...array_map(static fn(string $kind): array => static::FAMILIES_BY_KIND[$kind], $familyKinds))))
            : [];
        $searchParameters['families'] = $families !== [] ? implode(',', $families) : null;
        // the kinds go to the service, too: without words the search is then the whole space (or folder) under the
        // filters instead of an empty name search; nothing asked and no words: every file and folder
        $serviceKinds = array_values(array_diff($requestedKinds, static::PROVIDER_ONLY_KINDS));
        if ($serviceKinds === [] && $serviceQuery === '') {
            $serviceKinds = [AgentDriveFindRequest::KIND_FILE, AgentDriveFindRequest::KIND_FOLDER];
        }
        // with words and no family the name search of every word stays (FILE / FOLDER are filtered here)
        $sendsKinds = $serviceKinds !== [] && ($serviceQuery === '' || $families !== []);
        $searchParameters['kinds'] = $sendsKinds ? implode(',', $serviceKinds) : null;
        if ($inFolderNode === null && $driveSpace !== null) {
            $inFolderNode = $this->requireFolder($driveSpace, $agentDriveMount, $agentDriveFindRequest->pathInMount);
        }
        if ($inFolderNode !== null) {
            $searchParameters['inFolderId'] = (int)$inFolderNode->id;
        }
        // system nodes (the sandbox's scratch in work/, the agent's material in .agent/) only when asked for by `in`;
        // always sent, so a service that would show them to a manager by default never does here
        $searchParameters['includeSystem'] = static::includesSystemNodesBelow($inFolderNode);
        $continuation = $agentDriveFindRequest->continuation !== null && $agentDriveFindRequest->continuation !== '' ? $agentDriveFindRequest->continuation : null;
        // the continuation of a grouped page: the space searched alone goes on behind the hits of it the pages showed
        $driveCrossSpaceContinuation = DriveCrossSpaceContinuation::fromContinuation($continuation);
        if ($driveCrossSpaceContinuation !== null) {
            $driveMountSearchPlan->crossSpaceContinuation = $driveCrossSpaceContinuation;
            $continuation = (string)$driveCrossSpaceContinuation->findOffsetOfSpace($driveSpaceId);
        }
        $searchParameters['continuation'] = $continuation;
        // the first page of a place asks for the hits of the whole place (`placeCounts`, the place's total in the
        // findFiles heading, ddd-agents 3.3.0); a space's own continued page does not: on C3 the service would count every
        // readable space once more for it (a continued group of spaces asks, CloudDriveAgentDriveGroupedMountSearchLoaderService)
        $searchParameters['placeCounts'] = $continuation === null ? true : null;
        // words search the files' text, too (unless the call asks for names only): a service without content index
        // answers by name and says so (`isContentSearchAvailable` false), an older service ignores the parameter
        $isNamesOnly = property_exists($agentDriveFindRequest, 'inContent') && $agentDriveFindRequest->inContent === false;
        $searchParameters['inContent'] = $nameQuery !== '' && !$isNamesOnly ? true : null;
        $driveMountSearchPlan->driveSpaceId = $driveSpaceId;
        $driveMountSearchPlan->searchParameters = $searchParameters;
        $driveMountSearchPlan->nameQuery = $nameQuery;
        $driveMountSearchPlan->extensions = $extensions;
        $driveMountSearchPlan->continuation = $continuation;
        $driveMountSearchPlan->limit = $limit;
        return $driveMountSearchPlan;
    }

    /**
     * The C3 filters of the created window, the uploader and the origin (ddd-agents with
     * `AgentDriveFindRequest::$createdSince`; with an older one none): `uploadedBy` `me` is the acting account's
     * principal key (`account:<id>`)
     *
     * @return array<string, mixed>
     */
    protected function buildCreationAndOriginParameters(AgentToolCallProvenance $callProvenance, AgentDriveFindRequest $agentDriveFindRequest): array
    {
        if (!property_exists($agentDriveFindRequest, 'createdSince')) {
            return [];
        }
        $parameters = [
            'createdFrom' => $agentDriveFindRequest->createdSince?->format('Y-m-d'),
            'createdTo' => $agentDriveFindRequest->createdUntil?->format('Y-m-d'),
            'origin' => $agentDriveFindRequest->origins !== [] ? implode(',', $agentDriveFindRequest->origins) : null,
        ];
        $uploaderPrincipalKey = $agentDriveFindRequest->uploadedBy;
        if ($agentDriveFindRequest->uploadedByMe) {
            $authAccountId = AuthService::instance()->getAccount()?->id;
            $actingAccountId = $callProvenance->getConversationOwnerAccountIdOrAuthAccountId($authAccountId !== null ? (int)$authAccountId : null);
            if ($actingAccountId === null) {
                throw new BadRequestException('uploadedBy `me` needs the account of this call, and there is none.');
            }
            $uploaderPrincipalKey = static::ACCOUNT_PRINCIPAL_KEY_PREFIX . $actingAccountId;
        }
        $parameters['uploadedBy'] = $uploaderPrincipalKey;
        return array_filter($parameters, static fn(mixed $parameterValue): bool => $parameterValue !== null);
    }

    /** The answer of a mount without a hit and without a call */
    protected function buildEmptyFindResult(AgentDriveMount $agentDriveMount): AgentDriveFindResult
    {
        $agentDriveFindResult = new AgentDriveFindResult();
        $agentDriveFindResult->agentDriveMount = $agentDriveMount;
        $agentDriveFindResult->placeLine = static::buildPlaceLineOfMount($agentDriveMount);
        return $agentDriveFindResult;
    }

    /** The identity line of a mount of ours: `own drive · <title>`, else its path, title and audience */
    public static function buildPlaceLineOfMount(AgentDriveMount $agentDriveMount): string
    {
        return $agentDriveMount->isOwnDrive
            ? 'own drive' . ($agentDriveMount->title !== '' ? ' · ' . $agentDriveMount->title : '')
            : rtrim($agentDriveMount->getPathPrefix(), '/') . ' · ' . $agentDriveMount->title . ($agentDriveMount->audienceDescription !== null ? ' · ' . $agentDriveMount->audienceDescription : '');
    }

    /**
     * The C3 page of a plan: the page a side-by-side search received for this space ({@see acceptReceivedPages()},
     * reranked here), the page of a joint search of every space of the call ({@see findPrefetchedSearchPage()}), else
     * the service's answer to the call now
     */
    protected function findSearchPageOfPlan(AgentToolCallProvenance $callProvenance, AgentDriveFindRequest $agentDriveFindRequest, DriveMountSearchPlan $driveMountSearchPlan): DriveNodeListPage
    {
        // a page only a person's screen shows keeps the service's order: no model rerank, no joint rerank of a prefetch
        $isReadByPersonOnly = static::isReadByPersonOnly($agentDriveFindRequest);
        $isRerankedTogether = $this->receivedCallProvenance === $callProvenance && isset($this->rerankedReceivedSpaceIds[$driveMountSearchPlan->driveSpaceId]);
        $driveNodeListPage = $this->takeReceivedSearchPage($callProvenance, $driveMountSearchPlan->driveSpaceId);
        if ($driveNodeListPage !== null) {
            if (!$isReadByPersonOnly && !$isRerankedTogether) {
                $rerankStartedAt = hrtime(true);
                $this->rerankContentHits($driveMountSearchPlan->nameQuery, $driveNodeListPage);
                $driveNodeListPage->addSearchTiming('rerank', static::findMillisecondsSince($rerankStartedAt));
            }
            return $driveNodeListPage;
        }
        $prefetchStartedAt = hrtime(true);
        $driveNodeListPage = $isReadByPersonOnly ? null : $this->findPrefetchedSearchPage($callProvenance, $agentDriveFindRequest, $driveMountSearchPlan->driveSpaceId, $driveMountSearchPlan->nameQuery, $driveMountSearchPlan->searchParameters);
        if ($driveNodeListPage !== null) {
            $driveNodeListPage->addSearchTiming('prefetch', static::findMillisecondsSince($prefetchStartedAt));
            return $driveNodeListPage;
        }
        $searchStartedAt = hrtime(true);
        $driveNodeListPage = $this->getAgentDriveServiceCallsService()->searchSpace($driveMountSearchPlan->driveSpaceId, $driveMountSearchPlan->searchParameters);
        static::fillNodesOfItems($driveNodeListPage);
        $driveNodeListPage->addSearchTiming('search', static::findMillisecondsSince($searchStartedAt));
        if (!$isReadByPersonOnly) {
            $rerankStartedAt = hrtime(true);
            $this->rerankContentHits($driveMountSearchPlan->nameQuery, $driveNodeListPage);
            $driveNodeListPage->addSearchTiming('rerank', static::findMillisecondsSince($rerankStartedAt));
        }
        return $driveNodeListPage;
    }

    /**
     * The pages a side-by-side search of the call received for spaces of ours (ddd-agents' `findFiles` over several
     * places, through Argus): each is taken once by the mount's {@see findFiles()} of the same call
     *
     * @param array<int, DriveNodeListPage> $driveNodeListPagesBySpaceId method-local map of the caller
     */
    public function acceptReceivedPages(AgentToolCallProvenance $callProvenance, array $driveNodeListPagesBySpaceId): void
    {
        if ($this->receivedCallProvenance !== $callProvenance) {
            $this->receivedPagesBySpaceId = [];
            $this->rerankedReceivedSpaceIds = [];
        }
        $this->receivedCallProvenance = $callProvenance;
        foreach ($driveNodeListPagesBySpaceId as $driveSpaceId => $driveNodeListPage) {
            $this->receivedPagesBySpaceId[(int)$driveSpaceId] = $driveNodeListPage;
        }
    }

    /**
     * The pages a side-by-side search received for every space of a search over every mount by words, ranked once
     * together as {@see prefetchSearchPagesOfMounts()} does; each mount's {@see findFiles()} then takes its page cut to
     * its limit ({@see findPrefetchedSearchPage()})
     *
     * @param array<int, DriveNodeListPage> $driveNodeListPagesBySpaceId method-local map of the caller
     * @param array<string, mixed> $searchParameters the parameters of the searches (one of them)
     */
    public function acceptJointlyRankedPages(AgentToolCallProvenance $callProvenance, array $driveNodeListPagesBySpaceId, string $nameQuery, array $searchParameters): void
    {
        $this->resetPrefetch();
        foreach ($driveNodeListPagesBySpaceId as $driveSpaceId => $driveNodeListPage) {
            $this->prefetchedPagesBySpaceId[(int)$driveSpaceId] = $driveNodeListPage;
        }
        $rerankStartedAt = hrtime(true);
        $this->rerankPrefetchedPages($nameQuery);
        // the one rerank of every page, named with the first place (its mount's stages show it)
        $firstPage = reset($this->prefetchedPagesBySpaceId);
        if ($firstPage instanceof DriveNodeListPage) {
            $firstPage->addSearchTiming('jointRerank', static::findMillisecondsSince($rerankStartedAt));
        }
        $this->prefetchCallProvenance = $callProvenance;
        $this->prefetchKey = static::buildPrefetchKey($searchParameters);
    }

    /**
     * The pages a grouped search of the call received for a continued page of several spaces of ours, reranked ONCE
     * together (their content hits joined by turns, as {@see rerankPrefetchedPages()} does; each page then in the order
     * of the verdict) instead of one rerank per mount; each is taken once by the mount's {@see findFiles()}, which
     * reranks nothing more. A page only a person reads is accepted without the rerank ({@see acceptReceivedPages()}).
     *
     * @param array<int, DriveNodeListPage> $driveNodeListPagesBySpaceId method-local map of the caller
     */
    public function acceptReceivedPagesRankedTogether(AgentToolCallProvenance $callProvenance, array $driveNodeListPagesBySpaceId, string $nameQuery): void
    {
        $this->acceptReceivedPages($callProvenance, $driveNodeListPagesBySpaceId);
        $itemListsOfPages = [];
        foreach ($driveNodeListPagesBySpaceId as $driveNodeListPage) {
            if ($driveNodeListPage->isContentSearchAvailable) {
                $itemListsOfPages[] = array_values($driveNodeListPage->items->getElements());
            }
        }
        $joinedItems = new DriveNodeListItems();
        for ($turn = 0; $itemListsOfPages !== [] && $turn < max(array_map('count', $itemListsOfPages)); $turn++) {
            foreach ($itemListsOfPages as $itemList) {
                if (isset($itemList[$turn])) {
                    $joinedItems->add($itemList[$turn]);
                }
            }
        }
        $rerankStartedAt = hrtime(true);
        $positionByItemObjectId = [];
        if ($joinedItems->count() >= 2) {
            foreach (array_values($this->getDriveSearchService()->rerankContentHitsWhenDue($nameQuery, true, true, $joinedItems)->getElements()) as $position => $driveNodeListItem) {
                $positionByItemObjectId[spl_object_id($driveNodeListItem)] = $position;
            }
        }
        $isFirstPage = true;
        foreach ($driveNodeListPagesBySpaceId as $driveSpaceId => $driveNodeListPage) {
            $this->rerankedReceivedSpaceIds[(int)$driveSpaceId] = true;
            if ($positionByItemObjectId !== [] && $driveNodeListPage->isContentSearchAvailable) {
                static::orderItemsByPositions($driveNodeListPage, $positionByItemObjectId);
                $this->getDriveSearchService()->orderNodesLikeItems($driveNodeListPage->driveNodes, $driveNodeListPage->items);
            }
            if ($isFirstPage) {
                $driveNodeListPage->addSearchTiming('jointRerank', static::findMillisecondsSince($rerankStartedAt));
                $isFirstPage = false;
            }
        }
    }

    /**
     * The items of a page in the order of a joint verdict (position by item object id); an item the verdict does not
     * hold keeps its place behind the ranked ones in the service's order
     *
     * @param array<int, int> $positionByItemObjectId
     */
    public static function orderItemsByPositions(DriveNodeListPage $driveNodeListPage, array $positionByItemObjectId): void
    {
        $serverPositionByObjectId = [];
        foreach (array_values($driveNodeListPage->items->getElements()) as $serverPosition => $driveNodeListItem) {
            $serverPositionByObjectId[spl_object_id($driveNodeListItem)] = $serverPosition;
        }
        $itemCount = count($serverPositionByObjectId);
        $driveNodeListPage->items->sort(static function (DriveNodeListItem $driveNodeListItem, DriveNodeListItem $otherDriveNodeListItem) use ($positionByItemObjectId, $serverPositionByObjectId, $itemCount): int {
            $objectId = spl_object_id($driveNodeListItem);
            $otherObjectId = spl_object_id($otherDriveNodeListItem);
            return ($positionByItemObjectId[$objectId] ?? PHP_INT_MAX - $itemCount + $serverPositionByObjectId[$objectId])
                <=> ($positionByItemObjectId[$otherObjectId] ?? PHP_INT_MAX - $itemCount + $serverPositionByObjectId[$otherObjectId]);
        });
    }

    /**
     * The spaces of every mount of ours the call searches ({@see CloudDriveAgentDriveStoreService::findRememberedMountsOfCall()}),
     * read side by side once per call ({@see DriveSpacesService::prefetchSpaces()}): each plan's check of its space
     * ({@see requireSpace()}) then answers from the client's read memo, not one round trip after another
     */
    protected function prefetchSpacesOfCall(AgentToolCallProvenance $callProvenance): void
    {
        if ($this->spacesPrefetchCallProvenance === $callProvenance) {
            return;
        }
        $this->spacesPrefetchCallProvenance = $callProvenance;
        $agentDriveMounts = $this->getCloudDriveAgentDriveStoreService()->findRememberedMountsOfCall($callProvenance);
        if ($agentDriveMounts === null) {
            return;
        }
        $driveSpaceIds = [];
        foreach ($agentDriveMounts->getElements() as $agentDriveMount) {
            if (!ExternalDriveAgentStoreService::isExternalMount($agentDriveMount) && ctype_digit($agentDriveMount->spaceKey)) {
                $driveSpaceIds[] = (int)$agentDriveMount->spaceKey;
            }
        }
        /** @var DriveSpacesService $driveSpacesService */
        $driveSpacesService = DDDService::instance()->getService(DriveSpacesService::class);
        $driveSpacesService->prefetchSpaces($driveSpaceIds);
    }

    /** The received page of the space for this call, taken once; null when none */
    protected function takeReceivedSearchPage(AgentToolCallProvenance $callProvenance, int $driveSpaceId): ?DriveNodeListPage
    {
        if ($this->receivedCallProvenance !== $callProvenance || !isset($this->receivedPagesBySpaceId[$driveSpaceId])) {
            return null;
        }
        $driveNodeListPage = $this->receivedPagesBySpaceId[$driveSpaceId];
        unset($this->receivedPagesBySpaceId[$driveSpaceId]);
        return $driveNodeListPage;
    }

    /**
     * The result of a plan from its C3 page: kinds, tags and extensions filtered here, the stem matches of a name
     * merged, weak content hits left out and counted, passage hits first, the notes beside the place line
     *
     * @throws NotFoundException no hit is left, but notes are ({@see applySearchNotes()})
     */
    public function buildFindResultOfPlan(AgentToolCallProvenance $callProvenance, AgentDriveFindRequest $agentDriveFindRequest, DriveMountSearchPlan $driveMountSearchPlan, DriveNodeListPage $driveNodeListPage): AgentDriveFindResult
    {
        $agentDriveMount = $driveMountSearchPlan->agentDriveMount;
        $agentDriveFindResult = $this->buildEmptyFindResult($agentDriveMount);
        $requestedKinds = $agentDriveFindRequest->kinds;
        $searchParameters = $driveMountSearchPlan->searchParameters;
        $nameQuery = $driveMountSearchPlan->nameQuery;
        $extensions = $driveMountSearchPlan->extensions;
        $continuation = $driveMountSearchPlan->continuation;
        $limit = $driveMountSearchPlan->limit;
        $driveSpaceId = $driveMountSearchPlan->driveSpaceId;
        $foundNodes = $driveNodeListPage->driveNodes;
        $nextContinuation = $driveNodeListPage->nextContinuation;
        $hitNodes = $foundNodes;
        $driveNameQuery = DriveNameQuery::fromQuery($nameQuery);
        if ($continuation === null && $foundNodes->count() < $limit && $driveNameQuery->hasStemWord() && !$driveNodeListPage->isContentSearchAvailable) {
            $hitNodes = static::mergeStemHits($foundNodes, $this->findStemCandidates($driveSpaceId, $searchParameters, $driveNameQuery), $driveNameQuery, $limit);
        }
        $itemsByNodeId = [];
        foreach ($driveNodeListPage->items->getElements() as $driveNodeListItem) {
            $itemsByNodeId[(int)$driveNodeListItem->id] = $driveNodeListItem;
        }
        $minRerankScore = $this->getMinRerankScore();
        $weakHitCount = 0;
        $tierByFileObjectId = [];
        $keptNodes = [];
        foreach ($hitNodes->getElements() as $foundNode) {
            if (!static::matchesKinds($foundNode, $requestedKinds)) {
                continue;
            }
            if (!static::matchesTags($foundNode, $agentDriveFindRequest->tags)) {
                continue;
            }
            if ($extensions !== [] && (!$foundNode->isFile() || !DriveNameQuery::hasOneOfExtensions((string)$foundNode->name, $extensions))) {
                continue;
            }
            $driveNodeListItem = $itemsByNodeId[(int)$foundNode->id] ?? null;
            if ($driveNodeListPage->isContentSearchAvailable && $driveNodeListItem !== null
                && static::isWeakContentHit($driveNodeListItem, $minRerankScore)
            ) {
                $weakHitCount++;
                continue;
            }
            $keptNodes[] = $foundNode;
        }
        // the path of every kept hit (its card and its link need it): from the hit's breadcrumb in the answer, else
        // read side by side into the client's read memo, not one round trip per hit while the files are built
        $nodeReadsStartedAt = hrtime(true);
        $pathInSpaceByNodeId = static::findPathsInSpaceOfSearchHits($driveNodeListPage, $keptNodes);
        $this->getDriveNodesService()->prefetchNodeDetails(array_map(
            static fn(DriveNode $keptNode): int => $keptNode->isRoot() || isset($pathInSpaceByNodeId[(int)$keptNode->id]) ? 0 : (int)$keptNode->id,
            $keptNodes
        ));
        $driveNodeListPage->addSearchTiming('nodeReads', static::findMillisecondsSince($nodeReadsStartedAt));
        $filesStartedAt = hrtime(true);
        $cloudDriveAgentDriveStoreService = $this->getCloudDriveAgentDriveStoreService();
        foreach ($keptNodes as $foundNode) {
            $driveNodeListItem = $itemsByNodeId[(int)$foundNode->id] ?? null;
            $pathInSpace = $pathInSpaceByNodeId[(int)$foundNode->id] ?? null;
            $agentDriveFile = $pathInSpace !== null
                ? $cloudDriveAgentDriveStoreService->buildAgentDriveFileAtPathInSpace($agentDriveMount, $foundNode, $pathInSpace)
                : $cloudDriveAgentDriveStoreService->buildAgentDriveFile($agentDriveMount, $foundNode);
            static::applyContentMatches($agentDriveFile, $driveNodeListItem);
            static::applyFoundDescription($agentDriveFile, $driveNodeListItem);
            $tierByFileObjectId[spl_object_id($agentDriveFile)] = static::findFoundFileTier($driveNodeListItem);
            $agentDriveFindResult->agentDriveFiles->add($agentDriveFile);
        }
        static::orderFoundFiles($agentDriveFindResult->agentDriveFiles, $tierByFileObjectId);
        $this->getCloudDriveAgentDriveStoreService()->markOwnMaterialOfCall($callProvenance, $agentDriveFindResult->agentDriveFiles);
        $driveNodeListPage->addSearchTiming('files', static::findMillisecondsSince($filesStartedAt));
        if (property_exists($agentDriveFindResult, 'searchTimings')) {
            // ddd-agents 2.27.1+: the stages of this place in the answer's timings
            $agentDriveFindResult->searchTimings = $driveNodeListPage->searchTimings;
        }
        $agentDriveFindResult->continuation = $nextContinuation;
        // the place's total over every page, when the service's count is the count of these hits: not when this side
        // filters the hits further (tags, extensions, kinds the service did not filter) or merged stem matches in
        static::applyTotalHitCount(
            $agentDriveFindResult,
            $hitNodes === $foundNodes && static::isHitCountOfService($agentDriveFindRequest, $driveMountSearchPlan) ? $driveNodeListPage->totalHitCount : null,
            $driveNodeListPage->isTotalHitCountAtLeast
        );
        if (property_exists($agentDriveFindResult, 'belowCutCount')) {
            $agentDriveFindResult->belowCutCount = $driveNodeListPage->belowCutCount;
            $agentDriveFindResult->scope = $driveNodeListPage->scopeKind;
        }
        $searchNotes = static::buildSearchNotes($weakHitCount, $driveNodeListPage->isMeaningSkipped);
        // hits whose passages the service read too late (its passages' time or the call's deadline): named, never hidden
        $passagesNotLoadedCount = static::countHitsWithPassagesNotLoaded($driveNodeListPage);
        if ($passagesNotLoadedCount > 0) {
            if (property_exists($agentDriveFindResult, 'partialReason')) {
                $agentDriveFindResult->partialReason = static::PARTIAL_REASON_PASSAGES_NOT_LOADED;
            } else {
                $searchNotes[] = sprintf(static::PASSAGES_NOT_LOADED_NOTE, $passagesNotLoadedCount);
            }
        }
        static::applySearchNotes(
            $agentDriveFindResult,
            $searchNotes,
            static::buildPagingContinuationOfMount($agentDriveMount, $nextContinuation)
        );
        return $agentDriveFindResult;
    }

    /**
     * Whether the service's count of a plan's search counts the hits `findFiles` shows: false when this side filters
     * them further (tags, `*.<extension>` words, kinds the service did not filter itself)
     */
    public static function isHitCountOfService(AgentDriveFindRequest $agentDriveFindRequest, DriveMountSearchPlan $driveMountSearchPlan): bool
    {
        if ($agentDriveFindRequest->tags !== [] || $driveMountSearchPlan->extensions !== []) {
            return false;
        }
        $requestedKinds = $agentDriveFindRequest->kinds;
        if ($requestedKinds === [] || ($driveMountSearchPlan->searchParameters['families'] ?? null) !== null) {
            return true;
        }
        $sentKinds = array_filter(explode(',', (string)($driveMountSearchPlan->searchParameters['kinds'] ?? '')));
        sort($sentKinds);
        sort($requestedKinds);
        return $sentKinds !== [] && $sentKinds === array_values($requestedKinds);
    }

    /**
     * Sets the total hit count of the mount's whole place on its result ({@see AgentDriveFindResult::$totalHitCount},
     * ddd-agents 3.3.0; summed per place there, the heading reads "2 of 352 hits"); with an older ddd-agents nothing.
     * Null leaves the total unknown.
     */
    public static function applyTotalHitCount(AgentDriveFindResult $agentDriveFindResult, ?int $totalHitCount, bool $isTotalHitCountAtLeast): void
    {
        if (!property_exists($agentDriveFindResult, 'totalHitCount') || !property_exists($agentDriveFindResult, 'isTotalHitCountAtLeast')) {
            return;
        }
        $agentDriveFindResult->totalHitCount = $totalHitCount !== null ? max(0, $totalHitCount) : null;
        $agentDriveFindResult->isTotalHitCountAtLeast = $totalHitCount !== null && $isTotalHitCountAtLeast;
    }

    /**
     * The path inside its space of every search hit whose breadcrumb the answer carries
     * ({@see DriveNodeListItem::findPathInSpaceOfSearchHit()}), by node id: no read of the node for those. A hit
     * without a known breadcrumb (an older service, a breadcrumb as deep as the service reads) is left out and read.
     *
     * @param DriveNode[] $driveNodes
     * @return array<int, string> method-local map for the caller (path by node id)
     */
    public static function findPathsInSpaceOfSearchHits(DriveNodeListPage $driveNodeListPage, array $driveNodes): array
    {
        if (!$driveNodeListPage->hasFolderNames) {
            return [];
        }
        $itemsByNodeId = [];
        foreach ($driveNodeListPage->items->getElements() as $driveNodeListItem) {
            $itemsByNodeId[(int)$driveNodeListItem->id] = $driveNodeListItem;
        }
        $pathInSpaceByNodeId = [];
        foreach ($driveNodes as $driveNode) {
            $driveNodeListItem = $itemsByNodeId[(int)$driveNode->id] ?? null;
            if ($driveNode->isRoot() || $driveNodeListItem === null || $driveNodeListItem->name !== (string)$driveNode->name) {
                continue;
            }
            $pathInSpace = $driveNodeListItem->findPathInSpaceOfSearchHit(true);
            if ($pathInSpace !== null) {
                $pathInSpaceByNodeId[(int)$driveNode->id] = $pathInSpace;
            }
        }
        return $pathInSpaceByNodeId;
    }

    /**
     * A content search's hits in the order of the screen's rerank ({@see DriveSearchService::rerankContentHitsWhenDue()}:
     * only when the service searched the content and the setting is on; the service's fused order otherwise), the
     * nodes ordered like their items. Never throws.
     */
    protected function rerankContentHits(string $query, DriveNodeListPage $driveNodeListPage): void
    {
        if (!$driveNodeListPage->isContentSearchAvailable || $driveNodeListPage->items->count() < 2) {
            return;
        }
        $driveSearchService = $this->getDriveSearchService();
        $driveNodeListPage->items = $driveSearchService->rerankContentHitsWhenDue($query, true, true, $driveNodeListPage->items);
        $driveSearchService->orderNodesLikeItems($driveNodeListPage->driveNodes, $driveNodeListPage->items);
    }

    /**
     * A content search of a drive service that answers its hits as items only (no `driveNodes`): the nodes built from
     * the items, in their order ({@see DriveNodesService::buildNodeOfListItem()} with type, size and version).
     */
    public static function fillNodesOfItems(DriveNodeListPage $driveNodeListPage): void
    {
        if ($driveNodeListPage->driveNodes->count() > 0 || $driveNodeListPage->items->count() === 0) {
            return;
        }
        foreach ($driveNodeListPage->items->getElements() as $driveNodeListItem) {
            $driveNode = DriveNodesService::buildNodeOfListItem($driveNodeListItem);
            $driveNode->contentType = $driveNodeListItem->contentType;
            $driveNode->versionNumber = $driveNodeListItem->versionNumber;
            $driveNode->sizeBytes = $driveNodeListItem->sizeBytes;
            $driveNodeListPage->driveNodes->add($driveNode);
        }
    }

    /**
     * How a content search found the file, from its item: `matchedBy` (one of the known values, case ignored; an
     * unknown value is not passed on), the passage and its page (ddd-agents with `AgentDriveFile::$matchedPassage`;
     * with an older one, and for an item without them, nothing is set). A MEANING hit reads `matched by meaning`, a
     * WORDS hit `words found` (ddd-agents' `AgentDriveFile::buildMatchLine()`).
     */
    public static function applyContentMatches(AgentDriveFile $agentDriveFile, ?DriveNodeListItem $driveNodeListItem): void
    {
        $matchedBy = $driveNodeListItem?->findKnownMatchedBy();
        if ($driveNodeListItem === null || $matchedBy === null || !property_exists($agentDriveFile, 'matchedPassage')) {
            return;
        }
        $agentDriveFile->matchedBy = $matchedBy;
        $agentDriveFile->matchedPassage = $driveNodeListItem->hasPassage() ? $driveNodeListItem->passage : null;
        $agentDriveFile->matchedPage = $driveNodeListItem->page;
        static::applySearchRanking($agentDriveFile, $driveNodeListItem);
    }

    /**
     * Why and where a search hit matched, for the file search widget (ddd-agents with `AgentDriveFile::$rankClass`;
     * with an older one nothing is set): rank class and score, the matched part, page kind and line, the marked ranges
     * of name and passage (UTF-16 code units), the below-the-cut mark and the caption part a picture matched by.
     */
    public static function applySearchRanking(AgentDriveFile $agentDriveFile, ?DriveNodeListItem $driveNodeListItem): void
    {
        if ($driveNodeListItem === null || !property_exists($agentDriveFile, 'rankClass')) {
            return;
        }
        $agentDriveFile->rankClass = in_array($driveNodeListItem->rankClass, DriveNodeListItem::RANK_CLASSES, true) ? $driveNodeListItem->rankClass : null;
        $agentDriveFile->searchScore = $driveNodeListItem->searchScore;
        $agentDriveFile->matchedPart = $driveNodeListItem->matchedPart;
        $agentDriveFile->matchedPageKind = $driveNodeListItem->page !== null ? $driveNodeListItem->pageKind : null;
        $agentDriveFile->matchedLine = $driveNodeListItem->line;
        $agentDriveFile->isBelowCut = $driveNodeListItem->isBelowCut;
        $agentDriveFile->meaningMatchText = $driveNodeListItem->meaningMatchText;
        $agentDriveFile->nameHighlights = static::buildAgentDriveTextRanges($driveNodeListItem->nameHighlights);
        $agentDriveFile->passageHighlights = $agentDriveFile->matchedPassage !== null ? static::buildAgentDriveTextRanges($driveNodeListItem->passageHighlights) : null;
    }

    /** The marked ranges of the drive answer as ddd-agents' ranges; null for none */
    protected static function buildAgentDriveTextRanges(?DriveTextRanges $driveTextRanges): ?AgentDriveTextRanges
    {
        if ($driveTextRanges === null || $driveTextRanges->count() === 0 || !class_exists(AgentDriveTextRanges::class)) {
            return null;
        }
        $ranges = [];
        foreach ($driveTextRanges->getElements() as $driveTextRange) {
            $ranges[] = ['start' => $driveTextRange->start, 'length' => $driveTextRange->length];
        }
        return AgentDriveTextRanges::fromRanges($ranges);
    }

    /**
     * The description of a found file as the model reads it: on one line, at most
     * {@see MAX_FOUND_DESCRIPTION_CHARACTERS} (a picture's caption or generation prompt is never printed whole); a hit
     * found by its facts alone ({@see DriveNodeListItem::isFactsOnlyHit()}) is marked {@see FACTS_MATCH_TEXT}, since
     * it has no passage that would say how it matched
     */
    public static function applyFoundDescription(AgentDriveFile $agentDriveFile, ?DriveNodeListItem $driveNodeListItem): void
    {
        $description = trim((string)preg_replace('/\s+/u', ' ', (string)$agentDriveFile->description));
        if (mb_strlen($description) > static::MAX_FOUND_DESCRIPTION_CHARACTERS) {
            $description = rtrim(mb_substr($description, 0, static::MAX_FOUND_DESCRIPTION_CHARACTERS - 1)) . '…';
        }
        if ($driveNodeListItem !== null && $driveNodeListItem->isFactsOnlyHit()) {
            $agentDriveFile->description = $description !== ''
                ? sprintf('%s: "%s"', static::FACTS_MATCH_TEXT, UnsafeNameCharacters::escapeUnsafeNameCharacters(str_replace('"', "'", $description)))
                : static::FACTS_MATCH_TEXT;
            return;
        }
        $agentDriveFile->description = $description !== '' ? $description : null;
    }

    /**
     * Whether the agent's `findFiles` leaves a hit out as weak: only a content or description hit (WORDS, MEANING) the
     * rerank judged below the setting {@see SETTING_MIN_RERANK_SCORE}. A hit without a rerank score (no ddd-ai, the
     * rerank off or past its deadline, a page of one hit, a hit beyond the rerank's candidates) stays: the drive service
     * matched it through its stemmer, accent folding and the folder path, so its verdict stands. A NAME hit stays
     * whatever its score; the rerank only orders it lower. A hit whose passage the service did not send
     * (`passageOmittedReason`) stays too: the rerank judged its name only.
     */
    public static function isWeakContentHit(DriveNodeListItem $driveNodeListItem, float $minRerankScore): bool
    {
        if ($driveNodeListItem->rerankScore === null || $driveNodeListItem->passageOmittedReason !== null) {
            return false;
        }
        $matchedBy = $driveNodeListItem->findKnownMatchedBy();
        if ($matchedBy !== DriveNodeListItem::MATCHED_BY_WORDS && $matchedBy !== DriveNodeListItem::MATCHED_BY_MEANING) {
            return false;
        }
        return $driveNodeListItem->rerankScore < $minRerankScore;
    }

    /** The order tier of a found file: 0 a passage hit, 1 a name hit or no content hit, 2 a hit by its facts alone */
    public static function findFoundFileTier(?DriveNodeListItem $driveNodeListItem): int
    {
        if ($driveNodeListItem === null) {
            return 1;
        }
        if ($driveNodeListItem->hasPassage() && $driveNodeListItem->findKnownMatchedBy() !== DriveNodeListItem::MATCHED_BY_NAME) {
            return 0;
        }
        return $driveNodeListItem->isFactsOnlyHit() ? 2 : 1;
    }

    /**
     * Passage hits first, then name hits, then hits by their facts alone ({@see findFoundFileTier()}); within a tier
     * the search's order stays
     *
     * @param array<int, int> $tierByFileObjectId the tier of each file by its object id (method-local map of the caller)
     */
    public static function orderFoundFiles(AgentDriveFiles $agentDriveFiles, array $tierByFileObjectId): void
    {
        $positionByFileObjectId = [];
        foreach (array_values($agentDriveFiles->getElements()) as $position => $agentDriveFile) {
            $positionByFileObjectId[spl_object_id($agentDriveFile)] = $position;
        }
        $agentDriveFiles->sort(static function (AgentDriveFile $agentDriveFile, AgentDriveFile $otherAgentDriveFile) use ($tierByFileObjectId, $positionByFileObjectId): int {
            $objectId = spl_object_id($agentDriveFile);
            $otherObjectId = spl_object_id($otherAgentDriveFile);
            return [$tierByFileObjectId[$objectId] ?? 1, $positionByFileObjectId[$objectId]] <=> [$tierByFileObjectId[$otherObjectId] ?? 1, $positionByFileObjectId[$otherObjectId]];
        });
    }

    /**
     * The notes of one mount's search: how many weak hits were left out, and that the service skipped the meaning
     * search
     *
     * @return string[]
     */
    public static function buildSearchNotes(int $weakHitCount, bool $isMeaningSkipped): array
    {
        $searchNotes = [];
        if ($weakHitCount > 0) {
            $searchNotes[] = sprintf($weakHitCount === 1 ? '%d weak hit left out' : '%d weak hits left out', $weakHitCount);
        }
        if ($isMeaningSkipped) {
            $searchNotes[] = static::MEANING_SKIPPED_NOTE;
        }
        return $searchNotes;
    }

    /** The hits of a page that come without their passage because the service read their text too late (`BUDGET`) */
    public static function countHitsWithPassagesNotLoaded(DriveNodeListPage $driveNodeListPage): int
    {
        $passagesNotLoadedCount = 0;
        foreach ($driveNodeListPage->items->getElements() as $driveNodeListItem) {
            if ($driveNodeListItem->passageOmittedReason === DriveNodeListItem::PASSAGE_OMITTED_REASON_BUDGET) {
                $passagesNotLoadedCount++;
            }
        }
        return $passagesNotLoadedCount;
    }

    /**
     * The `deadlineMilliseconds` to send with a search of a `findFiles` call over several places: what is left of the
     * call's deadline (ddd-agents' `AgentDriveFindRequest::$searchDeadlineHr`) less the way back
     * ({@see DEADLINE_RETURN_MARGIN_MILLISECONDS}, at most a fifth of it), at least {@see MIN_SERVICE_DEADLINE_MILLISECONDS};
     * null without a deadline (one place: no deadline)
     */
    public static function findServiceDeadlineMilliseconds(AgentDriveFindRequest $agentDriveFindRequest, ?int $nowHr = null): ?int
    {
        $searchDeadlineHr = property_exists($agentDriveFindRequest, 'searchDeadlineHr') ? $agentDriveFindRequest->searchDeadlineHr : null;
        if (!is_int($searchDeadlineHr)) {
            return null;
        }
        $remainingMilliseconds = (int)floor(($searchDeadlineHr - ($nowHr ?? hrtime(true))) / 1_000_000);
        $returnMarginMilliseconds = min(static::DEADLINE_RETURN_MARGIN_MILLISECONDS, intdiv(max(0, $remainingMilliseconds), 5));
        return max(static::MIN_SERVICE_DEADLINE_MILLISECONDS, $remainingMilliseconds - $returnMarginMilliseconds);
    }

    /**
     * Puts the notes where the model reads them: beside the place's line above its hits; without a hit, `findFiles`
     * names the place with the notes and answers "(nothing found)": with ddd-agents 2.25.2+ through
     * `AgentDriveFindResult::$nothingFoundNote` (the place counts as searched); with an older one, which names a
     * refused place with its message, the search ends here with {@see NotFoundException}. ddd-agents drops the continuation of a place that throws:
     * when the place has more results, the message carries a findFiles continuation of this place
     * (`$pagingContinuation`, {@see buildPagingContinuationOfMount()}), so the agent can page on.
     *
     * @param string[] $searchNotes
     * @throws NotFoundException no hit is left, but notes are (ddd-agents before 2.25.2)
     */
    public static function applySearchNotes(AgentDriveFindResult $agentDriveFindResult, array $searchNotes, ?string $pagingContinuation = null): void
    {
        if ($searchNotes === []) {
            return;
        }
        if ($agentDriveFindResult->agentDriveFiles->count() > 0) {
            $agentDriveFindResult->placeLine = ltrim($agentDriveFindResult->placeLine . ' · ' . implode(' · ', $searchNotes), ' ·');
            return;
        }
        if (property_exists($agentDriveFindResult, 'nothingFoundNote')) {
            // ddd-agents 2.25.2+: the place is named as searched with these notes, never as refused; its continuation
            // stays on the result
            $agentDriveFindResult->nothingFoundNote = implode('; ', $searchNotes);
            return;
        }
        if ($pagingContinuation !== null && $pagingContinuation !== '') {
            $searchNotes[] = sprintf(static::MORE_RESULTS_NOTE, $pagingContinuation);
        }
        throw new NotFoundException(sprintf('nothing found (%s).', implode('; ', $searchNotes)));
    }

    /**
     * The continuation of `findFiles` that goes on with this place alone from `$placeContinuation` (the encoding of
     * ddd-agents' {@see \DDD\Domain\AI\Services\Drives\AgentDriveFindService::encodeContinuation()}); null when the
     * place has no further page
     */
    public static function buildPagingContinuationOfMount(AgentDriveMount $agentDriveMount, ?string $placeContinuation): ?string
    {
        if ($placeContinuation === null || $placeContinuation === '') {
            return null;
        }
        $continuationByMountKey = [$agentDriveMount->uniqueKey() => $placeContinuation];
        if (method_exists(static::AGENT_DRIVE_FIND_SERVICE_CLASS, 'encodeContinuation')) {
            return (static::AGENT_DRIVE_FIND_SERVICE_CLASS)::encodeContinuation($continuationByMountKey);
        }
        return rtrim(strtr(base64_encode((string)json_encode($continuationByMountKey, JSON_UNESCAPED_SLASHES)), '+/', '-_'), '=');
    }

    /** The setting {@see SETTING_MIN_RERANK_SCORE} (unset = {@see DEFAULT_MIN_RERANK_SCORE}) */
    protected function getMinRerankScore(): float
    {
        return (float)(Config::getSetting(static::SETTING_MIN_RERANK_SCORE) ?? static::DEFAULT_MIN_RERANK_SCORE);
    }

    /**
     * The page of this space from one search of every space of ours that the call searches: when `findFiles` searches
     * every mount by words (no `in`, no place named in the words, the first page), the first space's call sends the
     * searches of all those spaces side by side and reranks their hits once over the joined list (with the rerank's
     * deadline); each later mount of the same call takes its page from here. Cut to the mount's limit in the service's
     * order. Null when this search is not such a search, the call's mounts are not known, fewer than 2 spaces are
     * searched, or this space's prefetch failed: the mount then searches on its own.
     *
     * @param array<string, mixed> $searchParameters
     */
    protected function findPrefetchedSearchPage(AgentToolCallProvenance $callProvenance, AgentDriveFindRequest $agentDriveFindRequest, int $driveSpaceId, string $nameQuery, array $searchParameters): ?DriveNodeListPage
    {
        if (!static::isSearchOfEveryMount($callProvenance, $agentDriveFindRequest, $searchParameters)) {
            return null;
        }
        $prefetchKey = static::buildPrefetchKey($searchParameters);
        if ($this->prefetchCallProvenance !== $callProvenance || $this->prefetchKey !== $prefetchKey) {
            $this->resetPrefetch();
            if (!$this->prefetchSearchPagesOfMounts($callProvenance, $driveSpaceId, $nameQuery, $searchParameters)) {
                return null;
            }
            $this->prefetchCallProvenance = $callProvenance;
            $this->prefetchKey = $prefetchKey;
        }
        $driveNodeListPage = $this->prefetchedPagesBySpaceId[$driveSpaceId] ?? null;
        unset($this->prefetchedPagesBySpaceId[$driveSpaceId]);
        if ($driveNodeListPage === null) {
            return null;
        }
        return $this->cutPrefetchedPage($driveNodeListPage, (int)($searchParameters['limit'] ?? AgentDriveServiceCallsService::MAX_SEARCH_LIMIT));
    }

    /**
     * Whether the search runs over every mount of the call by words: the first page, no folder, the content asked
     * for, and the tool's own arguments name no place (`in` empty, the words as given: ddd-agents did not take a place
     * out of them). Without the tool's arguments: false.
     *
     * @param array<string, mixed> $searchParameters
     */
    public static function isSearchOfEveryMount(AgentToolCallProvenance $callProvenance, AgentDriveFindRequest $agentDriveFindRequest, array $searchParameters): bool
    {
        if (($searchParameters['inContent'] ?? null) !== true || ($searchParameters['continuation'] ?? null) !== null
            || isset($searchParameters['inFolderId']) || $agentDriveFindRequest->pathInMount !== ''
        ) {
            return false;
        }
        $toolArguments = $callProvenance->toolArguments;
        if (!is_array($toolArguments) || trim((string)($toolArguments['in'] ?? '')) !== '') {
            return false;
        }
        $argumentWords = [];
        foreach (preg_split('/\s+/u', trim((string)($toolArguments['query'] ?? ''))) ?: [] as $argumentWord) {
            if ($argumentWord !== '' && !(str_starts_with($argumentWord, '#') && mb_strlen($argumentWord) > 1)) {
                $argumentWords[] = $argumentWord;
            }
        }
        return implode(' ', $argumentWords) === trim($agentDriveFindRequest->query);
    }

    /**
     * The search a prefetch answers: every parameter but the page size (later mounts of one call ask for fewer)
     *
     * @param array<string, mixed> $searchParameters
     */
    public static function buildPrefetchKey(array $searchParameters): string
    {
        unset($searchParameters['limit']);
        ksort($searchParameters);
        return hash('sha256', (string)json_encode($searchParameters, JSON_UNESCAPED_UNICODE));
    }

    /**
     * Sends the searches of every space of ours the call mounts side by side and reranks their content hits once;
     * false when the call's mounts are not known or fewer than 2 spaces (this one among them) are searched
     *
     * @param array<string, mixed> $searchParameters
     */
    protected function prefetchSearchPagesOfMounts(AgentToolCallProvenance $callProvenance, int $driveSpaceId, string $nameQuery, array $searchParameters): bool
    {
        $agentDriveMounts = $this->getCloudDriveAgentDriveStoreService()->findRememberedMountsOfCall($callProvenance);
        if ($agentDriveMounts === null) {
            return false;
        }
        $driveSpaceIds = [];
        foreach ($agentDriveMounts->getElements() as $agentDriveMount) {
            if ($this->searchesMount($agentDriveMount) && !ExternalDriveAgentStoreService::isExternalMount($agentDriveMount)) {
                $driveSpaceIds[(int)$agentDriveMount->spaceKey] = (int)$agentDriveMount->spaceKey;
            }
        }
        if (count($driveSpaceIds) < 2 || !isset($driveSpaceIds[$driveSpaceId])) {
            return false;
        }
        $driveServiceCalls = new DriveServiceCalls();
        $spaceIdByCallObjectId = [];
        foreach ($driveSpaceIds as $searchedDriveSpaceId) {
            $driveServiceCall = AgentDriveServiceCallsService::buildSearchSpaceCall($searchedDriveSpaceId, $searchParameters);
            $spaceIdByCallObjectId[spl_object_id($driveServiceCall)] = $searchedDriveSpaceId;
            $driveServiceCalls->add($driveServiceCall);
        }
        $this->getAgentDriveServiceCallsService()->requestSearchCallsSideBySide($driveServiceCalls);
        foreach ($driveServiceCalls->getElements() as $driveServiceCall) {
            if ($driveServiceCall->response === null) {
                // a failed space searches again on its own and names its failure there
                continue;
            }
            $driveNodeListPage = AgentDriveServiceCallsService::readSearchPage($driveServiceCall->response);
            static::fillNodesOfItems($driveNodeListPage);
            $this->prefetchedPagesBySpaceId[$spaceIdByCallObjectId[spl_object_id($driveServiceCall)]] = $driveNodeListPage;
        }
        $this->rerankPrefetchedPages($nameQuery);
        return true;
    }

    /**
     * One rerank over the content hits of every prefetched page, joined by turns (each space's best first, so the
     * rerank's candidates hold the head of every space); each item keeps its position in the verdict
     */
    protected function rerankPrefetchedPages(string $nameQuery): void
    {
        $joinedItems = new DriveNodeListItems();
        $itemListsOfPages = [];
        foreach ($this->prefetchedPagesBySpaceId as $driveNodeListPage) {
            if ($driveNodeListPage->isContentSearchAvailable) {
                $itemListsOfPages[] = array_values($driveNodeListPage->items->getElements());
            }
        }
        for ($turn = 0; $itemListsOfPages !== [] && $turn < max(array_map('count', $itemListsOfPages)); $turn++) {
            foreach ($itemListsOfPages as $itemList) {
                if (isset($itemList[$turn])) {
                    $driveNodeListItem = $itemList[$turn];
                    $joinedItems->add($driveNodeListItem);
                }
            }
        }
        if ($joinedItems->count() < 2) {
            return;
        }
        $driveSearchService = $this->getDriveSearchService();
        $rerankedItems = $driveSearchService->rerankContentHitsWhenDue($nameQuery, true, true, $joinedItems);
        foreach (array_values($rerankedItems->getElements()) as $position => $driveNodeListItem) {
            $this->prefetchRerankPositionByItemObjectId[spl_object_id($driveNodeListItem)] = $position;
        }
    }

    /**
     * A prefetched page as this mount's answer: its first `$limit` hits in the service's order (the continuation then
     * starts after them), ordered by the joint rerank. Null when it must be cut but its continuation is no offset: the
     * mount then searches on its own.
     */
    protected function cutPrefetchedPage(DriveNodeListPage $driveNodeListPage, int $limit): ?DriveNodeListPage
    {
        $itemElements = array_values($driveNodeListPage->items->getElements());
        if (count($itemElements) > $limit) {
            if ($driveNodeListPage->nextContinuation !== null && !ctype_digit($driveNodeListPage->nextContinuation)) {
                return null;
            }
            $keptItems = new DriveNodeListItems();
            $keptNodeIds = [];
            foreach (array_slice($itemElements, 0, max(1, $limit)) as $driveNodeListItem) {
                $keptItems->add($driveNodeListItem);
                $keptNodeIds[(int)$driveNodeListItem->id] = true;
            }
            $keptNodes = new DriveNodes();
            foreach ($driveNodeListPage->driveNodes->getElements() as $driveNode) {
                if (isset($keptNodeIds[(int)$driveNode->id])) {
                    $keptNodes->add($driveNode);
                }
            }
            $driveNodeListPage->items = $keptItems;
            $driveNodeListPage->driveNodes = $keptNodes;
            $driveNodeListPage->nextContinuation = (string)max(1, $limit);
            $driveNodeListPage->nextCursor = $driveNodeListPage->nextContinuation;
        }
        $positionByObjectId = $this->prefetchRerankPositionByItemObjectId;
        $itemCount = count($itemElements);
        $serverPositionByObjectId = [];
        foreach (array_values($driveNodeListPage->items->getElements()) as $serverPosition => $driveNodeListItem) {
            $serverPositionByObjectId[spl_object_id($driveNodeListItem)] = $serverPosition;
        }
        $driveNodeListPage->items->sort(static function (DriveNodeListItem $driveNodeListItem, DriveNodeListItem $otherDriveNodeListItem) use ($positionByObjectId, $serverPositionByObjectId, $itemCount): int {
            $objectId = spl_object_id($driveNodeListItem);
            $otherObjectId = spl_object_id($otherDriveNodeListItem);
            return ($positionByObjectId[$objectId] ?? PHP_INT_MAX - $itemCount + $serverPositionByObjectId[$objectId])
                <=> ($positionByObjectId[$otherObjectId] ?? PHP_INT_MAX - $itemCount + $serverPositionByObjectId[$otherObjectId]);
        });
        $driveSearchService = $this->getDriveSearchService();
        $driveSearchService->orderNodesLikeItems($driveNodeListPage->driveNodes, $driveNodeListPage->items);
        return $driveNodeListPage;
    }

    /** Forgets the prefetched pages of an earlier call */
    protected function resetPrefetch(): void
    {
        $this->receivedCallProvenance = null;
        $this->receivedPagesBySpaceId = [];
        $this->rerankedReceivedSpaceIds = [];
        $this->prefetchCallProvenance = null;
        $this->prefetchKey = null;
        $this->prefetchedPagesBySpaceId = [];
        $this->prefetchRerankPositionByItemObjectId = [];
    }

    /**
     * The stem candidates of a name search: one more search with the start every stem match shares (the prefilter of
     * {@see DriveNameQuery::findStemPrefilter()}) and the other filters, at most {@see STEM_CANDIDATE_LIMIT} nodes;
     * {@see mergeStemHits()} keeps those {@see DriveNameQuery::scoreName()} accepts.
     *
     * @param array<string, mixed> $searchParameters
     */
    protected function findStemCandidates(int $driveSpaceId, array $searchParameters, DriveNameQuery $driveNameQuery): DriveNodes
    {
        $searchParameters['query'] = $driveNameQuery->findStemPrefilter();
        $searchParameters['inContent'] = null;
        $searchParameters['continuation'] = null;
        $searchParameters['placeCounts'] = null;
        $searchParameters['limit'] = static::STEM_CANDIDATE_LIMIT;
        $driveNodeListPage = $this->getAgentDriveServiceCallsService()->searchSpace($driveSpaceId, $searchParameters);
        $candidateNodes = $driveNodeListPage->driveNodes;
        return $candidateNodes;
    }

    /**
     * Whether a search below this folder (and `listFiles` of it) takes system nodes in: only below a system folder
     * (`in` = `work/<key>`, `.agent/pages`), never for a whole mount or an ordinary folder, in the own drive and in
     * every mounted space alike. A search of the whole own drive would otherwise answer the scratch of every
     * conversation; the agent reaches its own scratch by naming its folder.
     */
    public static function includesSystemNodesBelow(?DriveNode $inFolderNode): bool
    {
        return $inFolderNode !== null && (bool)($inFolderNode->isSystem ?? false);
    }

    /**
     * Whether a node carries every tag asked for (none asked: every node); compared case-insensitively
     *
     * @param string[] $tags
     */
    public static function matchesTags(DriveNode $driveNode, array $tags): bool
    {
        if ($tags === []) {
            return true;
        }
        $nodeTags = array_map('mb_strtolower', $driveNode->getTagList());
        foreach ($tags as $tag) {
            if (!in_array(mb_strtolower(trim((string)$tag)), $nodeTags, true)) {
                return false;
            }
        }
        return true;
    }

    /**
     * The exact hits first, as the search ordered them; then the stem matches of the candidates that are no exact hit,
     * best match first, up to the page's limit.
     */
    public static function mergeStemHits(DriveNodes $exactNodes, DriveNodes $candidateNodes, DriveNameQuery $driveNameQuery, int $limit): DriveNodes
    {
        $hitNodes = new DriveNodes();
        $exactNodeIds = [];
        foreach ($exactNodes->getElements() as $exactNode) {
            $exactNodeIds[(int)$exactNode->id] = true;
            $hitNodes->add($exactNode);
        }
        $scoresByNodeId = [];
        foreach ($candidateNodes->getElements() as $candidateNode) {
            $score = $driveNameQuery->scoreName((string)$candidateNode->name);
            if ($score > 0 && !isset($exactNodeIds[(int)$candidateNode->id])) {
                $scoresByNodeId[(int)$candidateNode->id] = $score;
            }
        }
        // best score first; an equal score keeps the search's order
        for ($score = $driveNameQuery->getBestScore(); $score > 0; $score--) {
            foreach ($candidateNodes->getElements() as $candidateNode) {
                if ($hitNodes->count() >= $limit) {
                    return $hitNodes;
                }
                if (($scoresByNodeId[(int)$candidateNode->id] ?? 0) === $score) {
                    $hitNodes->add($candidateNode);
                }
            }
        }
        return $hitNodes;
    }

    /**
     * Whether a node is of one of the kinds (empty = every kind): FILE every file, FOLDER every folder, a family kind
     * the files of that family.
     *
     * @param string[] $kinds
     */
    public static function matchesKinds(DriveNode $driveNode, array $kinds): bool
    {
        if ($kinds === []) {
            return true;
        }
        foreach ($kinds as $kind) {
            if ($kind === AgentDriveFindRequest::KIND_FOLDER && $driveNode->isFolder()) {
                return true;
            }
            if ($kind === AgentDriveFindRequest::KIND_FILE && $driveNode->isFile()) {
                return true;
            }
            if (isset(static::FAMILIES_BY_KIND[$kind]) && $driveNode->isFile()
                && in_array(DriveFileFamily::findFamily($driveNode->contentType, (string)$driveNode->name), static::FAMILIES_BY_KIND[$kind], true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The space of the mount under the caller's read right (B2)
     *
     * @throws NotFoundException
     */
    protected function requireSpace(int $driveSpaceId): DriveSpace
    {
        /** @var DriveSpacesService $driveSpacesService */
        $driveSpacesService = DDDService::instance()->getService(DriveSpacesService::class);
        return $driveSpacesService->requireSpaceWithRight($driveSpaceId, DriveScopeGrant::RIGHT_READ);
    }

    /** Whether `in` arrived as a reference (`drive/<id>`, as ddd-agents resolves it), not as a path in the mount */
    public static function isReference(string $pathInMount): bool
    {
        return preg_match('#^' . preg_quote(AgentDrivePath::REFERENCE_PREFIX, '#') . '[A-Za-z0-9_-]+$#', $pathInMount) === 1;
    }

    /**
     * The folder a reference names and the mount of its space among the mounts of the call
     * ({@see CloudDriveAgentDriveStoreService::requireMountOfNodeOfCall()}: the resolution of listFiles and readDocument,
     * further drives of a host store included). An unknown, unreadable or unmounted node is not found; a file is refused.
     *
     * @throws BadRequestException|NotFoundException
     */
    protected function requireReferencedFolder(AgentToolCallProvenance $callProvenance, AgentDriveMount $agentDriveMount, string $reference): DriveMountedNode
    {
        $agentDrivePath = new AgentDrivePath();
        $agentDrivePath->argument = $reference;
        $agentDrivePath->reference = $reference;
        $agentDrivePath->agentDriveMount = $agentDriveMount;
        $cloudDriveAgentDriveStoreService = $this->getCloudDriveAgentDriveStoreService();
        $driveNode = $cloudDriveAgentDriveStoreService->findNodeOfReference($reference);
        if ($driveNode === null) {
            throw new NotFoundException(sprintf('"%s" does not exist (or you may not read it).', $reference));
        }
        $driveMountedNode = new DriveMountedNode();
        $driveMountedNode->agentDriveMount = $cloudDriveAgentDriveStoreService->requireMountOfNodeOfCall($callProvenance, $agentDrivePath, $driveNode);
        if (!$driveNode->isFolder()) {
            throw new BadRequestException(sprintf('"%s" is a file; `in` names a folder.', $reference));
        }
        $driveMountedNode->driveNode = $driveNode;
        return $driveMountedNode;
    }

    /**
     * The folder a path names inside the mount it was resolved in
     *
     * @throws BadRequestException|NotFoundException
     */
    protected function requireFolder(DriveSpace $driveSpace, AgentDriveMount $agentDriveMount, string $pathInMount): DriveNode
    {
        $agentDrivePath = new AgentDrivePath();
        $agentDrivePath->agentDriveMount = $agentDriveMount;
        $agentDrivePath->pathInMount = $pathInMount;
        $driveNode = $this->getCloudDriveAgentDriveStoreService()->findNodeOfPath($driveSpace, $agentDrivePath);
        if ($driveNode === null || (int)$driveNode->driveSpaceId !== (int)$driveSpace->id) {
            throw new NotFoundException(CloudDriveAgentDriveStoreService::appendNumberedFileHint(sprintf('"%s" is no folder of this drive.', $pathInMount), $pathInMount));
        }
        if (!$driveNode->isFolder()) {
            throw new BadRequestException(sprintf('"%s" is a file; `in` names a folder.', $pathInMount));
        }
        return $driveNode;
    }

    protected function getCloudDriveAgentDriveStoreService(): CloudDriveAgentDriveStoreService
    {
        /** @var CloudDriveAgentDriveStoreService $cloudDriveAgentDriveStoreService */
        $cloudDriveAgentDriveStoreService = DDDService::instance()->getService(CloudDriveAgentDriveStoreService::class);
        return $cloudDriveAgentDriveStoreService;
    }

    protected function getDriveNodesService(): DriveNodesService
    {
        /** @var DriveNodesService $driveNodesService */
        $driveNodesService = DDDService::instance()->getService(DriveNodesService::class);
        return $driveNodesService;
    }

    protected function getDriveSearchService(): DriveSearchService
    {
        /** @var DriveSearchService $driveSearchService */
        $driveSearchService = DDDService::instance()->getService(DriveSearchService::class);
        return $driveSearchService;
    }

    protected function getAgentDriveServiceCallsService(): AgentDriveServiceCallsService
    {
        /** @var AgentDriveServiceCallsService $agentDriveServiceCallsService */
        $agentDriveServiceCallsService = DDDService::instance()->getService(AgentDriveServiceCallsService::class);
        return $agentDriveServiceCallsService;
    }

    /** The prefetched search pages belong to one call of the previous scope: forgotten on a scope switch */
    public function resetStateForScopeChange(): void
    {
        $this->resetPrefetch();
        $this->spacesPrefetchCallProvenance = null;
    }

    /** The prefetched search pages belong to one call: forgotten before a new worker job (the messenger resets services after each message) and a new request of a long-running runtime */
    public function reset(): void
    {
        $this->resetPrefetch();
        $this->spacesPrefetchCallProvenance = null;
    }
}
