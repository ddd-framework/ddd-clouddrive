<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\AI;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDriveFindRequest;
use DDD\Domain\AI\Entities\Drives\AgentDriveFile;
use DDD\Domain\AI\Entities\Drives\AgentDriveFindResult;
use DDD\Domain\AI\Entities\Drives\AgentDriveMount;
use DDD\Domain\AI\Entities\Drives\AgentDrivePath;
use DDD\Domain\AI\Services\Drives\AgentDriveFileFinder;
use DDD\Domain\CloudDrive\Entities\AI\Mounts\DriveMountedNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveFileFamily;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItem;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListPage;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNameQuery;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodes;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAgentStoreService;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveScopeGrant;
use DDD\Domain\CloudDrive\Services\DriveNodesService;
use DDD\Domain\CloudDrive\Services\DriveSearchService;
use DDD\Domain\CloudDrive\Services\DriveSpacesService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;

/**
 * `findFiles` in the mounts of the drive store: a space of ours through the service's node search (C3: name, family,
 * change date, size, below a folder, the service's continuation; words search the content too where the service
 * has its content index (`inContent`: by the words and by their meaning, hits reranked like the screen's, each with
 * its passage, page and how it matched, see {@see applyContentMatches()}); kinds and tags filtered here, the stem
 * matches of a name merged here; system folders `work/` and `.agent/` only when `in` names a folder inside one, see
 * {@see includesSystemNodesBelow()}), an
 * external mount through {@see ExternalDriveAgentStoreService::findFiles()} (the provider's name and content search
 * inside the space's root).
 */
class CloudDriveAgentDriveFileFinderService extends Service implements AgentDriveFileFinder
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

    public function getStoreName(): string
    {
        return CloudDriveAgentDriveStoreService::STORE_NAME;
    }

    /** A space of ours (its key is its id) or an external mount */
    public function searchesMount(AgentDriveMount $agentDriveMount): bool
    {
        return ExternalDriveAgentStoreService::isExternalMount($agentDriveMount) || ctype_digit($agentDriveMount->spaceKey);
    }

    public function findFiles(AgentToolCallProvenance $callProvenance, AgentDriveMount $agentDriveMount, AgentDriveFindRequest $agentDriveFindRequest): AgentDriveFindResult
    {
        // `in` as a reference (`drive/<id>`) names a folder of any space: it arrives with the own drive's mount, the
        // search runs in the mount of that folder's space (resolved like listFiles and readDocument resolve it)
        $inFolderNode = null;
        if (static::isReference($agentDriveFindRequest->pathInMount)) {
            $driveMountedNode = $this->requireReferencedFolder($callProvenance, $agentDriveMount, $agentDriveFindRequest->pathInMount);
            $agentDriveMount = $driveMountedNode->agentDriveMount;
            $inFolderNode = $driveMountedNode->driveNode;
        }
        if (ExternalDriveAgentStoreService::isExternalMount($agentDriveMount)) {
            /** @var ExternalDriveAgentStoreService $externalDriveAgentStoreService */
            $externalDriveAgentStoreService = DDDService::instance()->getService(ExternalDriveAgentStoreService::class);
            return $externalDriveAgentStoreService->findFiles($callProvenance, $agentDriveMount, $agentDriveFindRequest);
        }
        $agentDriveFindResult = new AgentDriveFindResult();
        $agentDriveFindResult->agentDriveMount = $agentDriveMount;
        $agentDriveFindResult->placeLine = $agentDriveMount->isOwnDrive
            ? 'own drive' . ($agentDriveMount->title !== '' ? ' · ' . $agentDriveMount->title : '')
            : rtrim($agentDriveMount->getPathPrefix(), '/') . ' · ' . $agentDriveMount->title . ($agentDriveMount->audienceDescription !== null ? ' · ' . $agentDriveMount->audienceDescription : '');
        $requestedKinds = $agentDriveFindRequest->kinds;
        if ($requestedKinds !== [] && array_diff($requestedKinds, static::PROVIDER_ONLY_KINDS) === []) {
            // only native documents of a provider asked: none lie here
            return $agentDriveFindResult;
        }
        $driveSpace = $this->requireSpace((int)$agentDriveMount->spaceKey);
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
        if ($inFolderNode === null && $agentDriveFindRequest->pathInMount !== '') {
            $inFolderNode = $this->requireFolder($driveSpace, $agentDriveMount, $agentDriveFindRequest->pathInMount);
        }
        if ($inFolderNode !== null) {
            $searchParameters['inFolderId'] = (int)$inFolderNode->id;
        }
        // system nodes (the sandbox's scratch in work/, the agent's material in .agent/) only when asked for by `in`;
        // always sent, so a service that would show them to a manager by default never does here
        $searchParameters['includeSystem'] = static::includesSystemNodesBelow($inFolderNode);
        $continuation = $agentDriveFindRequest->continuation !== null && $agentDriveFindRequest->continuation !== '' ? $agentDriveFindRequest->continuation : null;
        $searchParameters['continuation'] = $continuation;
        // words search the files' text, too: a service without content index answers by name and says so
        // (`isContentSearchAvailable` false), an older service ignores the parameter
        $searchParameters['inContent'] = $nameQuery !== '' ? true : null;
        $agentDriveServiceCallsService = $this->getAgentDriveServiceCallsService();
        $driveNodeListPage = $agentDriveServiceCallsService->searchSpace((int)$driveSpace->id, $searchParameters);
        static::fillNodesOfItems($driveNodeListPage);
        $this->rerankContentHits($nameQuery, $driveNodeListPage);
        $foundNodes = $driveNodeListPage->driveNodes;
        $nextContinuation = $driveNodeListPage->nextContinuation;
        $hitNodes = $foundNodes;
        $driveNameQuery = DriveNameQuery::fromQuery($nameQuery);
        if ($continuation === null && $foundNodes->count() < $limit && $driveNameQuery->hasStemWord() && !$driveNodeListPage->isContentSearchAvailable) {
            $hitNodes = static::mergeStemHits($foundNodes, $this->findStemCandidates((int)$driveSpace->id, $searchParameters, $driveNameQuery), $driveNameQuery, $limit);
        }
        $itemsByNodeId = [];
        foreach ($driveNodeListPage->items->getElements() as $driveNodeListItem) {
            $itemsByNodeId[(int)$driveNodeListItem->id] = $driveNodeListItem;
        }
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
            $agentDriveFile = $this->getCloudDriveAgentDriveStoreService()->buildAgentDriveFile($agentDriveMount, $foundNode);
            static::applyContentMatches($agentDriveFile, $itemsByNodeId[(int)$foundNode->id] ?? null);
            $agentDriveFindResult->agentDriveFiles->add($agentDriveFile);
        }
        $this->getCloudDriveAgentDriveStoreService()->markOwnMaterialOfCall($callProvenance, $agentDriveFindResult->agentDriveFiles);
        $agentDriveFindResult->continuation = $nextContinuation;
        return $agentDriveFindResult;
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
        /** @var DriveSearchService $driveSearchService */
        $driveSearchService = DDDService::instance()->getService(DriveSearchService::class);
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
     * How a content search found the file, from its item: `matchedBy`, the passage and its page (ddd-agents with
     * `AgentDriveFile::$matchedPassage`; with an older one, and for an item without them, nothing is set)
     */
    public static function applyContentMatches(AgentDriveFile $agentDriveFile, ?DriveNodeListItem $driveNodeListItem): void
    {
        if ($driveNodeListItem === null || $driveNodeListItem->matchedBy === null || !property_exists($agentDriveFile, 'matchedPassage')) {
            return;
        }
        $agentDriveFile->matchedBy = $driveNodeListItem->matchedBy;
        $agentDriveFile->matchedPassage = $driveNodeListItem->passage;
        $agentDriveFile->matchedPage = $driveNodeListItem->page;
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
            throw new NotFoundException(sprintf('"%s" is no folder of this drive.', $pathInMount));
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

    protected function getAgentDriveServiceCallsService(): AgentDriveServiceCallsService
    {
        /** @var AgentDriveServiceCallsService $agentDriveServiceCallsService */
        $agentDriveServiceCallsService = DDDService::instance()->getService(AgentDriveServiceCallsService::class);
        return $agentDriveServiceCallsService;
    }
}
