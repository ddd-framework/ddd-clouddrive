<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\AI;

use DDD\Domain\CloudDrive\Entities\Remote\DriveServiceCall;
use DDD\Domain\CloudDrive\Entities\Remote\DriveServiceCalls;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveReleasedBlob;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItem;
use DDD\Domain\CloudDrive\Entities\Versions\DriveNodeWriteAnswer;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItems;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListPage;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodes;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchScope;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaces;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceNotFoundException;
use DDD\Domain\CloudDrive\Services\DriveCallContextsService;
use DDD\Domain\CloudDrive\Services\DriveSearchService;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceResponse;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use stdClass;

/**
 * The service routes the agent side of the client calls with arguments no general client service takes (the agent
 * side of ddd-agents and ddd-agent-browser): own drives and scratch spaces by `spaceKey` (K1/K2, SYSTEM), readable
 * spaces of a kind (B4), a folder page with its cursor (C1), the node search (C3), the bytes of a version for the agent
 * (D4 with `recordsAgentRead`), the copy Drive → Drive (F7), the blob facts of versions (D5), a released blob by hash
 * (F6), the upload of the browser sink (F1, F3/F4, F5 with the write fields, F8), a node's history (C14), a rescan
 * (D3) and the service status (L1). Every call runs under the current call context
 * ({@see DriveCallContextsService::buildCurrentCallContext()}) unless the method says SYSTEM.
 */
class AgentDriveServiceCallsService extends Service
{
    /** @var string The system job of the mount resolver's own-drive and library calls (`system:agent-drive`) */
    public const string SYSTEM_JOB_AGENT_DRIVE = 'agent-drive';

    /** @var int The service's largest page of a node search (C3) */
    public const int MAX_SEARCH_LIMIT = 200;

    /** @var int The searches of several spaces of one `findFiles` call sent at once */
    public const int MAX_SIDE_BY_SIDE_SEARCHES = 4;

    /** K2 (SYSTEM): the space of a key; null when none exists */
    public function findSpaceByKey(string $spaceKey, string $systemJob = self::SYSTEM_JOB_AGENT_DRIVE): ?DriveSpace
    {
        try {
            $driveServiceResponse = $this->getDriveCallContextsService()->runWithContext(
                DriveCallContext::forSystem($systemJob),
                $this->getDriveServiceClient()->requestJson(...), 'GET', '/system/spaces/keys/' . rawurlencode($spaceKey)
            );
        } catch (DriveServiceNotFoundException) {
            return null;
        }
        $driveSpace = $driveServiceResponse->hydrate('driveSpace', DriveSpace::class);
        return $driveSpace instanceof DriveSpace ? $driveSpace : null;
    }

    /**
     * K1 (SYSTEM): finds or creates the space of a key (idempotent by key on the service). `$driveSpace` carries kind,
     * audience, title and owner of a new space; `$scopeKeys` the scope keys it gets.
     *
     * @param string[] $scopeKeys
     */
    public function findOrCreateSpaceByKey(string $spaceKey, DriveSpace $driveSpace, array $scopeKeys, string $systemJob = self::SYSTEM_JOB_AGENT_DRIVE): DriveSpace
    {
        $requestBody = static::buildSpaceEnsureBody($driveSpace, $scopeKeys);
        $driveServiceResponse = $this->getDriveCallContextsService()->runWithContext(
            DriveCallContext::forSystem($systemJob),
            $this->getDriveServiceClient()->requestJson(...), 'PUT', '/system/spaces/keys/' . rawurlencode($spaceKey), [], $requestBody, DriveServiceClient::OPERATION_KEY_AUTO
        );
        /** @var DriveSpace $ensuredSpace */
        $ensuredSpace = $driveServiceResponse->hydrate('driveSpace', DriveSpace::class);
        return $ensuredSpace;
    }

    /**
     * The body of K1 from a space template
     *
     * @param string[] $scopeKeys
     * @return array<string, mixed>
     */
    public static function buildSpaceEnsureBody(DriveSpace $driveSpace, array $scopeKeys): array
    {
        return DriveServiceClient::removeNullValues([
            'spaceKind' => (string)($driveSpace->spaceKind ?? DriveSpace::DEFAULT_SPACE_KIND),
            'audience' => (string)($driveSpace->audience ?? DriveSpace::AUDIENCE_INTERNAL),
            'title' => $driveSpace->title ?? null,
            'ownerPrincipalKey' => $driveSpace->ownerPrincipalKey ?? null,
            // limits of a space the call creates; an existing space keeps its own (K4 changes them)
            'quotaBytes' => isset($driveSpace->quotaBytes) && $driveSpace->quotaBytes > 0 ? $driveSpace->quotaBytes : null,
            'maxFileSizeBytes' => isset($driveSpace->maxFileSizeBytes) && $driveSpace->maxFileSizeBytes > 0 ? $driveSpace->maxFileSizeBytes : null,
            'isAudienceWriteLocked' => ($driveSpace->isAudienceWriteLocked ?? false) ? true : null,
            'scopeKeys' => array_values(array_unique(array_map('strval', $scopeKeys))),
        ]);
    }

    /** B4: the spaces of a kind the current caller may read (at most the service's cap) */
    public function findReadableSpacesOfKind(string $spaceKind): DriveSpaces
    {
        $driveServiceResponse = $this->getDriveServiceClient()->requestJson('POST', '/spaces/query', [], ['spaceKind' => $spaceKind]);
        $driveSpaces = $driveServiceResponse->hydrate('driveSpaces', DriveSpaces::class);
        return $driveSpaces instanceof DriveSpaces ? $driveSpaces : new DriveSpaces();
    }

    /**
     * C1: one page of a folder (`driveNodes`), and the cursor of the next page (`nextCursor`, null on the last)
     */
    public function findChildrenPage(int $driveSpaceId, int $folderNodeId, ?string $cursor, int $limit, bool $includeSystem): DriveNodeListPage
    {
        $driveServiceResponse = $this->getDriveServiceClient()->requestJson('GET', '/spaces/' . $driveSpaceId . '/children', [
            'folderNodeId' => $folderNodeId,
            'cursor' => $cursor,
            'limit' => $limit,
            'includeSystem' => $includeSystem,
        ]);
        $driveNodeListPage = new DriveNodeListPage();
        $driveNodes = $driveServiceResponse->hydrate('driveNodes', DriveNodes::class);
        if ($driveNodes instanceof DriveNodes) {
            $driveNodeListPage->driveNodes = $driveNodes;
        }
        $nextCursor = $driveServiceResponse->get('nextCursor');
        $driveNodeListPage->nextCursor = is_string($nextCursor) && $nextCursor !== '' ? $nextCursor : null;
        return $driveNodeListPage;
    }

    /**
     * C3: the nodes of a space matching a search (name query and filters of `DriveSearchGetRequestDto`; `driveNodes`),
     * their items (a content search's `passage`, `page` and `matchedBy` on them), whether the content and the meaning
     * were searched (and whether the service skipped the meaning part, `meaningSkipped`), and the continuation of the
     * next page (`nextContinuation` = `nextCursor`, null on the last)
     *
     * @param array<string, mixed> $searchParameters
     */
    public function searchSpace(int $driveSpaceId, array $searchParameters): DriveNodeListPage
    {
        $driveServiceCall = static::buildSearchSpaceCall($driveSpaceId, $searchParameters);
        $driveServiceResponse = $this->getDriveServiceClient()->requestJson($driveServiceCall->method, $driveServiceCall->path, $driveServiceCall->query);
        return static::readSearchPage($driveServiceResponse);
    }

    /**
     * The C3 call of {@see searchSpace()}, to send side by side with the searches of other spaces
     * ({@see requestSearchCallsSideBySide()}; read its answer with {@see readSearchPage()})
     *
     * @param array<string, mixed> $searchParameters
     */
    public static function buildSearchSpaceCall(int $driveSpaceId, array $searchParameters): DriveServiceCall
    {
        $searchParameters['query'] = (string)($searchParameters['query'] ?? '');
        $driveServiceCall = DriveServiceCall::create('GET', '/spaces/' . $driveSpaceId . '/search');
        $driveServiceCall->query = $searchParameters;
        return $driveServiceCall;
    }

    /**
     * Sends searches of several spaces side by side, at most {@see MAX_SIDE_BY_SIDE_SEARCHES} at once, under the call
     * context of now; fills each call's `response` or `failure`, never throws for one call
     */
    public function requestSearchCallsSideBySide(DriveServiceCalls $driveServiceCalls): void
    {
        $this->getDriveServiceClient()->requestJsonSideBySide($driveServiceCalls, static::MAX_SIDE_BY_SIDE_SEARCHES);
    }

    /** The page of a C3 answer ({@see searchSpace()}) */
    public static function readSearchPage(DriveServiceResponse $driveServiceResponse): DriveNodeListPage
    {
        $driveNodeListPage = new DriveNodeListPage();
        $driveNodes = $driveServiceResponse->hydrate('driveNodes', DriveNodes::class);
        if ($driveNodes instanceof DriveNodes) {
            $driveNodeListPage->driveNodes = $driveNodes;
        }
        $driveNodeListItems = $driveServiceResponse->hydrate('items', DriveNodeListItems::class);
        if ($driveNodeListItems instanceof DriveNodeListItems) {
            $driveNodeListPage->items = $driveNodeListItems;
        }
        $driveNodeListPage->isContentSearchAvailable = (bool)$driveServiceResponse->get('isContentSearchAvailable');
        $driveNodeListPage->isMeaningSearchAvailable = (bool)$driveServiceResponse->get('isMeaningSearchAvailable');
        $driveNodeListPage->isMeaningSkipped = DriveSearchService::isMeaningSkippedInAnswer($driveServiceResponse);
        $driveNodeListPage->hasFolderNames = DriveSearchService::isFolderNamesInAnswer($driveServiceResponse);
        $driveNodeListPage->belowCutCount = max(0, (int)$driveServiceResponse->get('belowCutCount'));
        $driveSearchScope = $driveServiceResponse->hydrate('scope', DriveSearchScope::class);
        $driveNodeListPage->scopeKind = $driveSearchScope instanceof DriveSearchScope ? $driveSearchScope->kind : null;
        // the count of the searched place (asked with `placeCounts=true` on a first page): null when skipped or not asked
        $driveSearchPlaceCount = DriveSearchService::findPlaceCountOfAnswer($driveServiceResponse, $driveNodeListPage->scopeKind);
        $driveNodeListPage->totalHitCount = $driveSearchPlaceCount?->count;
        $driveNodeListPage->isTotalHitCountAtLeast = $driveSearchPlaceCount !== null && $driveSearchPlaceCount->isAtLeast;
        $nextContinuation = $driveServiceResponse->get('nextContinuation') ?? $driveServiceResponse->get('nextCursor');
        $driveNodeListPage->nextContinuation = is_string($nextContinuation) && $nextContinuation !== '' ? $nextContinuation : null;
        $driveNodeListPage->nextCursor = $driveNodeListPage->nextContinuation;
        $driveNodeListPage->addServiceSearchTimings(DriveSearchService::findServiceSearchTimingsOfAnswer($driveServiceResponse));
        return $driveNodeListPage;
    }

    /**
     * D4: the released bytes of a file's current version (or `$driveFileVersionId`), at most `$maxBytes`;
     * `$recordsAgentRead` writes READ_BY_AGENT on the service
     */
    public function readNodeBytes(int $driveNodeId, ?int $driveFileVersionId, int $maxBytes, bool $recordsAgentRead): string
    {
        $driveServiceResponse = $this->getDriveServiceClient()->requestBytes('GET', '/nodes/' . $driveNodeId . '/bytes', [
            'versionId' => $driveFileVersionId,
            'maxBytes' => $maxBytes,
            'recordsAgentRead' => $recordsAgentRead ? true : null,
        ], null, [], $maxBytes);
        return (string)$driveServiceResponse->bytes;
    }

    /**
     * F7: copies a file Drive → Drive in one call into the folder of `$targetFolderNodeId`, else of `$targetFolderPath`
     * (created when missing). Answers the written node (or the current one on a lost compare and
     * set), whether the compare and set was lost and why.
     *
     * @param array<string, mixed>|null $fileWriteFields `DriveFileWriteFields` (origin, isContentUntrusted, workingCopyKey, …)
     */
    public function copyFile(
        int $targetDriveSpaceId,
        int $sourceDriveNodeId,
        ?int $sourceDriveFileVersionId,
        string $targetFolderPath,
        ?string $name,
        ?string $comment,
        ?int $expectedLatestVersionId,
        ?array $fileWriteFields,
        ?int $targetFolderNodeId = null
    ): DriveNodeWriteAnswer {
        $driveServiceCall = static::buildCopyFileCall($targetDriveSpaceId, $sourceDriveNodeId, $sourceDriveFileVersionId, $targetFolderPath, $name, $comment, $expectedLatestVersionId, $fileWriteFields, $targetFolderNodeId);
        $driveServiceResponse = $this->getDriveServiceClient()->requestJson($driveServiceCall->method, $driveServiceCall->path, [], $driveServiceCall->body, DriveServiceClient::OPERATION_KEY_AUTO);
        return static::readWriteAnswer($driveServiceResponse);
    }

    /**
     * The F7 call of {@see copyFile()}, to send side by side with other copies
     * ({@see DriveServiceClient::requestJsonSideBySide()}; read its answer with {@see readWriteAnswer()})
     *
     * @param array<string, mixed>|null $fileWriteFields
     */
    public static function buildCopyFileCall(
        int $targetDriveSpaceId,
        int $sourceDriveNodeId,
        ?int $sourceDriveFileVersionId,
        string $targetFolderPath,
        ?string $name,
        ?string $comment,
        ?int $expectedLatestVersionId,
        ?array $fileWriteFields,
        ?int $targetFolderNodeId = null
    ): DriveServiceCall {
        $requestBody = DriveServiceClient::removeNullValues([
            'sourceDriveNodeId' => $sourceDriveNodeId,
            'sourceDriveFileVersionId' => $sourceDriveFileVersionId,
            'targetFolderNodeId' => $targetFolderNodeId,
            'targetFolderPath' => trim($targetFolderPath, '/') !== '' ? trim($targetFolderPath, '/') : null,
            'name' => $name,
            'comment' => $comment,
            'expectedLatestVersionId' => $expectedLatestVersionId,
            'fileWrite' => $fileWriteFields,
        ]);
        return DriveServiceCall::create('POST', '/spaces/' . $targetDriveSpaceId . '/copies', $requestBody);
    }

    /**
     * The node, its list item, the conflict flag and its reason of a write answer (F5, F7: `DriveNodeGetResponseDto`)
     *
     */
    public static function readWriteAnswer(DriveServiceResponse $driveServiceResponse): DriveNodeWriteAnswer
    {
        $driveNodeWriteAnswer = new DriveNodeWriteAnswer();
        $driveNode = $driveServiceResponse->hydrate('driveNode', DriveNode::class);
        $conflictReason = $driveServiceResponse->get('conflictReason');
        $driveNodeWriteAnswer->driveNode = $driveNode instanceof DriveNode ? $driveNode : null;
        $driveNodeListItem = $driveServiceResponse->hydrate('item', DriveNodeListItem::class);
        $driveNodeWriteAnswer->item = $driveNodeListItem instanceof DriveNodeListItem ? $driveNodeListItem : null;
        $driveNodeWriteAnswer->isConflict = (bool)$driveServiceResponse->get('isConflict');
        $driveNodeWriteAnswer->conflictReason = is_string($conflictReason) ? $conflictReason : null;
        return $driveNodeWriteAnswer;
    }

    /**
     * D5: the versions of the ids with the facts of their blobs (`driveNodeId`, `blobState`, `blobStateReasonCode`,
     * `blobCreatedAt`, `driveFileVersion`), keyed by version id; versions of spaces the caller cannot read are left out
     *
     * @param int[] $driveFileVersionIds
     * @return array<int, stdClass>
     */
    public function findVersionStates(array $driveFileVersionIds, ?int $driveSpaceId = null): array
    {
        $driveFileVersionIds = DriveServiceClient::normalizePositiveIds($driveFileVersionIds);
        if ($driveFileVersionIds === []) {
            return [];
        }
        $requestBody = DriveServiceClient::removeNullValues(['driveFileVersionIds' => $driveFileVersionIds, 'driveSpaceId' => $driveSpaceId]);
        $driveServiceResponse = $this->getDriveServiceClient()->requestJson('POST', '/versions/query', [], $requestBody);
        $versionStatesById = [];
        foreach (static::listElements($driveServiceResponse->get('items')) as $versionState) {
            $versionId = (int)($versionState->driveFileVersion->id ?? 0);
            if ($versionId > 0) {
                $versionStatesById[$versionId] = $versionState;
            }
        }
        return $versionStatesById;
    }

    /**
     * F6: the id of a released blob of the space with the hash and the live files whose current version holds it
     * (their list items, with `parentNodeId` and `name`); null when the space holds none
     *
     */
    public function findReleasedBlob(int $driveSpaceId, string $sha256): ?DriveReleasedBlob
    {
        try {
            $driveServiceResponse = $this->getDriveServiceClient()->requestJson('GET', '/spaces/' . $driveSpaceId . '/releasedBlobs/' . strtolower($sha256));
        } catch (DriveServiceNotFoundException) {
            return null;
        }
        $driveReleasedBlob = new DriveReleasedBlob();
        $driveReleasedBlob->driveBlobId = (int)($driveServiceResponse->get('driveBlob')->id ?? 0);
        $driveReleasedBlob->fileItems = static::listElements($driveServiceResponse->get('items'));
        return $driveReleasedBlob;
    }

    /**
     * F1: reserves an upload in the space; the reservation as the service sent it (`driveBlobId`, `uploadToken`,
     * `uploadUrl` or `partUploadUrlPrefix` with `partSizeBytes`, `partCount`, `isContentKnown`)
     *
     * @param array<string, mixed> $uploadRequest `DriveUploadReserveRequestDto` fields (sizeBytes, contentType, sha256, fileName, …)
     */
    public function reserveUpload(int $driveSpaceId, array $uploadRequest): stdClass
    {
        $driveServiceResponse = $this->getDriveServiceClient()->requestJson('POST', '/spaces/' . $driveSpaceId . '/uploads', [], $uploadRequest, DriveServiceClient::OPERATION_KEY_AUTO);
        $reservation = $driveServiceResponse->get('reservation');
        return $reservation instanceof stdClass ? $reservation : new stdClass();
    }

    /**
     * F3 / F4: sends the bytes of a reserved upload (whole, or one part with `$partNumber`)
     *
     * @param string|resource $content
     */
    public function sendUploadBytes(stdClass $reservation, mixed $content, int $contentLength, ?int $partNumber = null): DriveServiceResponse
    {
        $uploadPath = $partNumber !== null
            ? rtrim((string)($reservation->partUploadUrlPrefix ?? DriveServiceClient::CONTENT_PREFIX . '/uploads/parts'), '/') . '/' . $partNumber
            : (string)($reservation->uploadUrl ?? DriveServiceClient::CONTENT_PREFIX . '/uploads/content');
        return $this->getDriveServiceClient()->sendBytes('PUT', $uploadPath, $content, (string)($reservation->uploadToken ?? ''), $contentLength);
    }

    /**
     * F5: completes an upload into a file of the folder path (created when missing)
     *
     * @param array<string, mixed>|null $fileWriteFields `DriveFileWriteFields`
     */
    public function completeUpload(int $driveBlobId, string $folderPath, string $name, ?string $comment, ?int $expectedLatestVersionId, ?array $fileWriteFields, ?int $scanWaitSeconds = null): DriveNodeWriteAnswer
    {
        $requestBody = DriveServiceClient::removeNullValues([
            'name' => $name,
            'folderPath' => trim($folderPath, '/') !== '' ? trim($folderPath, '/') : null,
            'comment' => $comment,
            'expectedLatestVersionId' => $expectedLatestVersionId,
            'fileWrite' => $fileWriteFields,
            'scanWaitSeconds' => $scanWaitSeconds,
        ]);
        $driveServiceResponse = $this->getDriveServiceClient()->requestJson('POST', '/uploads/' . $driveBlobId . '/complete', [], $requestBody, DriveServiceClient::OPERATION_KEY_AUTO);
        return static::readWriteAnswer($driveServiceResponse);
    }

    /** F8: gives an unfinished upload up (its reserved bytes back at once); the blob's state after it */
    public function cancelUpload(int $driveBlobId): string
    {
        $driveServiceResponse = $this->getDriveServiceClient()->requestJson('DELETE', '/uploads/' . $driveBlobId, [], null, DriveServiceClient::OPERATION_KEY_AUTO);
        return (string)($driveServiceResponse->get('state') ?? '');
    }

    /**
     * C14: the history of a node, newest first (`DriveChangeEventListItem` objects as sent; names may be empty)
     *
     * @return stdClass[]
     */
    public function findNodeHistory(int $driveNodeId, int $limit, ?string $eventGroup): array
    {
        $driveServiceResponse = $this->getDriveServiceClient()->requestJson('GET', '/nodes/' . $driveNodeId . '/events', ['limit' => $limit, 'eventGroup' => $eventGroup]);
        return static::listElements($driveServiceResponse->get('items'));
    }

    /**
     * D3: runs the scan of a version again; the blob state after it, PENDING when a multi-tenant drive service queued
     * the scan as a job ({@see DriveBlob::findStateOfRescanAnswer()})
     */
    public function rescanVersion(int $driveFileVersionId): string
    {
        $driveServiceResponse = $this->getDriveServiceClient()->requestJson('POST', '/versions/' . $driveFileVersionId . '/rescan', [], new stdClass(), DriveServiceClient::OPERATION_KEY_AUTO);
        return DriveBlob::findStateOfRescanAnswer(is_string($driveServiceResponse->get('state')) ? $driveServiceResponse->get('state') : null, $driveServiceResponse->get('isQueued'));
    }

    /** L1 (SYSTEM): the service's status (`DriveServiceStatusResponseDto` as sent) */
    public function findServiceStatus(string $systemJob = 'installation-check'): stdClass
    {
        $driveServiceResponse = $this->getDriveCallContextsService()->runWithContext(
            DriveCallContext::forSystem($systemJob),
            $this->getDriveServiceClient()->requestJson(...), 'GET', '/system/status'
        );
        return $driveServiceResponse->data ?? new stdClass();
    }

    /**
     * The elements of a set as the service serialises it: a plain list, or an object with `elements`
     *
     * @return stdClass[]
     */
    public static function listElements(mixed $serializedSet): array
    {
        return DriveServiceClient::findObjectElements($serializedSet);
    }

    public function getDriveServiceClient(): DriveServiceClient
    {
        /** @var DriveServiceClient $driveServiceClient */
        $driveServiceClient = DDDService::instance()->getService(DriveServiceClient::class);
        return $driveServiceClient;
    }

    public function getDriveCallContextsService(): DriveCallContextsService
    {
        /** @var DriveCallContextsService $driveCallContextsService */
        $driveCallContextsService = DDDService::instance()->getService(DriveCallContextsService::class);
        return $driveCallContextsService;
    }
}
