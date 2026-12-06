<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItems;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListQuery;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchRequest;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchResult;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceCallsTrait;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Services\Service;

/**
 * One search over the drive service's spaces the caller reads (C4): the service decides which spaces (at most 500,
 * `isCut` beyond) and answers the hits, files first, with an offset continuation; the client fills the people's names.
 * The service's spaces have no content search: `inContent` true comes back as an unsupported filter. External spaces
 * (connected drives) are searched one by one through their connection, never here.
 */
class DriveSearchService extends Service
{
    use DriveServiceCallsTrait;

    /** @var int The most spaces one search covers; more readable spaces mark the answer as cut */
    public const int MAX_SPACES = 500;

    public const int DEFAULT_LIMIT = 50;

    public const int MAX_LIMIT = 200;

    /**
     * One page of hits in every readable space (or only in those of `$onlySpaceIds` the caller reads; an id the caller
     * does not read yields no hit), files first, each with its space
     *
     * @param int[] $onlySpaceIds
     * @throws BadRequestException no words and no filter, a bad continuation or size
     */
    public function searchReadableSpaces(DriveSearchRequest $driveSearchRequest, array $onlySpaceIds = []): DriveSearchResult
    {
        $driveSearchRequest->requireValidSizes();
        if (trim($driveSearchRequest->query) === '' && !$driveSearchRequest->hasFilters()) {
            throw new BadRequestException('A search needs words or a filter.');
        }
        static::parseContinuation($driveSearchRequest->continuation);
        $onlySpaceIds = array_values(array_unique(array_filter(array_map('intval', $onlySpaceIds))));
        $driveServiceResponse = $this->readFromService('GET', '/search', [
            'query' => $driveSearchRequest->query,
            'kinds' => $driveSearchRequest->kinds !== [] ? implode(',', $driveSearchRequest->kinds) : null,
            'changedSince' => $driveSearchRequest->changedSince?->format('Y-m-d'),
            'changedUntil' => $driveSearchRequest->changedUntil?->format('Y-m-d'),
            'minSizeBytes' => $driveSearchRequest->minSizeBytes,
            'maxSizeBytes' => $driveSearchRequest->maxSizeBytes,
            'inContent' => $driveSearchRequest->inContent,
            'continuation' => $driveSearchRequest->continuation,
            'limit' => max(1, min(static::MAX_LIMIT, $driveSearchRequest->limit ?? static::DEFAULT_LIMIT)),
            'spaceIds' => $onlySpaceIds !== [] ? implode(',', $onlySpaceIds) : null,
            'includeSystem' => $driveSearchRequest->includeSystem,
        ]);
        $driveSearchResult = new DriveSearchResult();
        $driveSearchResult->items = $driveServiceResponse->hydrate('items', DriveNodeListItems::class) ?? new DriveNodeListItems();
        $driveSearchResult->nextContinuation = $driveServiceResponse->get('nextContinuation');
        $driveSearchResult->supportedSearchFilters = array_values(array_map('strval', (array)($driveServiceResponse->get('supportedSearchFilters') ?? [])));
        $driveSearchResult->unsupportedFilters = array_values(array_map('strval', (array)($driveServiceResponse->get('unsupportedFilters') ?? [])));
        $driveSearchResult->isCut = (bool)$driveServiceResponse->get('isCut');
        $this->getDriveActorNamesService()->fillNames([$driveSearchResult->items]);
        return $driveSearchResult;
    }

    /**
     * The filters of the request that a search of the service's spaces does not apply: `inContent` true (no content
     * search). The same rule as the service's, for answers the client builds itself.
     *
     * @return string[]
     */
    public function findUnsupportedFilters(DriveSearchRequest $driveSearchRequest): array
    {
        return $driveSearchRequest->inContent === true ? [DriveSearchRequest::FILTER_IN_CONTENT] : [];
    }

    /** The list query of a request: the whole space, the words of the name, kinds, change window, size range */
    public function buildListQuery(DriveSearchRequest $driveSearchRequest): DriveNodeListQuery
    {
        $driveNodeListQuery = new DriveNodeListQuery();
        $driveNodeListQuery->isRecursive = true;
        $driveNodeListQuery->nameQuery = trim($driveSearchRequest->query) !== '' ? $driveSearchRequest->query : null;
        $driveNodeListQuery->kinds = $driveSearchRequest->kinds;
        $driveNodeListQuery->modifiedFrom = $driveSearchRequest->changedSince;
        $driveNodeListQuery->modifiedTo = $driveSearchRequest->changedUntil;
        $driveNodeListQuery->minSizeBytes = $driveSearchRequest->minSizeBytes;
        $driveNodeListQuery->maxSizeBytes = $driveSearchRequest->maxSizeBytes;
        return $driveNodeListQuery;
    }

    /**
     * The offset of a continuation (empty = the first page)
     *
     * @throws BadRequestException
     */
    public static function parseContinuation(?string $continuation): int
    {
        if ($continuation === null || $continuation === '') {
            return 0;
        }
        if (!ctype_digit($continuation)) {
            throw new BadRequestException('continuation is the nextContinuation of the previous page.');
        }
        return (int)$continuation;
    }
}
