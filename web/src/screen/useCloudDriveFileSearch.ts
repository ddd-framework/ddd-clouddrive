'use client';

// The search hook of the drive screen for the file manager's file search (`FileManagerProps.search.useFileSearch`):
// it asks the place of the list only. The open folder (with its subfolders) and the open area are one ranked search of
// the space (`GET /spaces/{id}/search`, `inContent`, `inFolderId`); every area of ours is one request over all of them
// (`GET /search`); the connected drives are asked each on its own, at once, a slow or failing drive holds back nothing,
// and two or more of them answer as independent sets (`sets`, one per drive with its own "Show more").
// The answer is mapped by `cloudDriveFileSearch.ts`; fields the service leaves null hide their counter, chip or line.
// A word met for the first time is answered before its translation (`queryTranslationPending`) and the host asks its
// model only for a query the typing rested on: the search is asked again with `translateQuery` after the host's rest time
// (`queryTranslationRestMilliseconds`) when the query is still the same, then once more after
// `CLOUD_DRIVE_TRANSLATION_REQUERY_DELAY_MS` for the model's answer; each answer, translated hits included, replaces the list.
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';

import { useTranslate } from '@mgamadeus/ddd-admin-ui/i18n';
import type { ApiMutationCall } from '@mgamadeus/ddd-admin-ui/logic/pure';
import type { CloudDriveApi } from '../api.ts';
import { externalDriveNotSearchedReasonOf, searchFailureTextOf } from './cloudDriveAreaSearch.ts';
import {
  CLOUD_DRIVE_FILE_SEARCH_PAGE_SIZE,
  type CloudDriveFileSearchHit,
  type CloudDriveFileSearchPlaceResult,
  type CloudDriveFileSearchRequest,
  type CloudDriveFileSearchSourceAnswer,
  cloudDriveFileSearchResultSetsOf,
  connectedDrivesToSearchOf,
  type CloudDriveFileSearchState,
  driveCrossSpaceFileSearchArgOf,
  driveFileSearchAnswerOf,
  driveFileSearchArgOf,
  driveFileSearchCountsArgOf,
  driveFileSearchCountsOverlayOf,
  driveFileSearchHitOf,
  driveFileSearchOtherPlacesOf,
  driveSpaceNameOf,
  driveFileSearchUnappliedFiltersOf,
  EXTERNAL_DRIVE_UNSUPPORTED_FILTERS,
  externalDriveFileSearchArgOf,
  externalDriveFileSearchHitOf,
  driveSearchSkippedCounts,
  hasOnlyFilters,
  queryTranslationRequeryOf,
  translationRequeryArgOf,
  sortCloudDriveFileSearchHits,
} from './cloudDriveFileSearch.ts';
import { nextDriveListLimit } from './driveFileMapping.ts';
import { isExternalDriveSpace } from './externalDriveMapping.ts';
import type { DriveCrossSpaceSearchResponse, DriveExternalItem, DriveExternalSpaceListItem, DriveNodeListItem, DriveSpaceListItem } from '../types.ts';

/** What the search reads from the screen on every render (a ref: the hook itself stays one function). */
export interface CloudDriveFileSearchContext {
  spaces: readonly DriveSpaceListItem[];
}

/** The key of the request over our areas (`GET /search`). */
const OWN_KEY = 'own';

interface SourceProgress {
  status: 'searching' | 'done' | 'error' | 'unavailable';
  own: DriveNodeListItem[];
  external: DriveExternalItem[];
  continuation: string | null;
  isLoadingMore: boolean;
  answer?: DriveCrossSpaceSearchResponse;
  reason?: string;
  /** The filters the source's answer named as not applied (`unsupportedFilters`). */
  unsupportedFilters?: readonly string[];
}

type SourceCall = ApiMutationCall<{ own: DriveNodeListItem[]; external: DriveExternalItem[]; nextContinuation?: string | null; answer?: DriveCrossSpaceSearchResponse; unsupportedFilters?: readonly string[] }>;

const NO_CALL = () => [() => ({ unwrap: () => Promise.reject(new Error('not available')), abort: () => undefined }), { isLoading: false }] as const;
const EMPTY_FOLDERS: DriveNodeListItem[] = [];
const EMPTY_STATE: CloudDriveFileSearchState = { places: {} };

/**
 * Builds the file search hook of the drive screen for `api`; `contextRef` holds the spaces of the last render. Create
 * it once per api (`useMemo`): the manager calls it on every render. Pass it as `search={{ useFileSearch }}`.
 */
export const createCloudDriveFileSearchHook = (api: CloudDriveApi, contextRef: { current: CloudDriveFileSearchContext }) => {
  const useCrossSpace = api.useFetchDriveCrossSpaceSearchMutation ?? NO_CALL;
  const useExternal = api.useFetchExternalDriveSearchMutation ?? NO_CALL;

  return (request: CloudDriveFileSearchRequest | null): CloudDriveFileSearchState => {
    const { t } = useTranslate();
    const [fetchOwn] = useCrossSpace();
    const [fetchExternal] = useExternal();
    const spaces = contextRef.current.spaces;
    const openSpace = request && request.areaKey !== null ? spaces.find(space => String(space.id) === String(request.areaKey)) : undefined;
    const isSpacePlace = request !== null && (request.place === 'folder' || request.place === 'area');
    const ownOpenSpace = openSpace && !isExternalDriveSpace(openSpace) ? openSpace : undefined;
    const requestKey = request === null ? '' : JSON.stringify(request);

    // the folder and area places: one ranked search of the open space; "Show more" grows its page as the file list does
    const [growth, setGrowth] = useState({ key: '', limit: CLOUD_DRIVE_FILE_SEARCH_PAGE_SIZE });
    const limit = growth.key === requestKey ? growth.limit : CLOUD_DRIVE_FILE_SEARCH_PAGE_SIZE;
    const spaceArg = request && isSpacePlace && ownOpenSpace ? driveFileSearchArgOf(request, ownOpenSpace.rootNodeId, limit) : null;
    // a pending translation: the space search again with `translateQuery` (once after the rest time, once more for the
    // model's answer), only while the request and page size stay the same
    const spaceRequeryKey = `${requestKey}|${limit}`;
    const spaceRequeryKeyRef = useRef(spaceRequeryKey);
    spaceRequeryKeyRef.current = spaceRequeryKey;
    const [spaceTranslationRequery, setSpaceTranslationRequery] = useState({ key: '', count: 0 });
    const spaceRequeryCount = spaceTranslationRequery.key === spaceRequeryKey ? spaceTranslationRequery.count : 0;
    const spaceQueryArg = spaceRequeryCount > 0 ? translationRequeryArgOf(spaceArg, spaceTranslationRequery.key, spaceRequeryKey) : spaceArg;
    const spaceQuery = api.useDriveSearchQuery(spaceQueryArg ?? { driveSpaceId: 0, query: '' }, { skip: spaceQueryArg === null });
    // the open space's folders (the manager loads them too): the folders of the place path at each hit
    const foldersQuery = api.useDriveFoldersQuery({ driveSpaceId: ownOpenSpace?.id ?? 0, includeSystem: false }, { skip: request === null || !ownOpenSpace });
    const folders = foldersQuery.data?.items.elements ?? EMPTY_FOLDERS;

    // counts the answer skipped under load (other places, types, periods): asked once more on their own, one hit, quietly
    const skippedCountsAnswer = spaceArg !== null ? spaceQuery.currentData : undefined;
    const countsArg = spaceArg !== null && driveSearchSkippedCounts(skippedCountsAnswer) ? driveFileSearchCountsArgOf(spaceArg) : null;
    const countsQuery = api.useDriveSearchQuery(countsArg ?? { driveSpaceId: 0, query: '' }, { skip: countsArg === null });
    const countsAnswer = countsArg !== null ? countsQuery.currentData : undefined;

    const spaceAnswer = spaceArg !== null ? spaceQuery.currentData : undefined;
    // biome-ignore lint/correctness/useExhaustiveDependencies: asked again per answer of a request, at most twice
    useEffect(() => {
      const requery = queryTranslationRequeryOf(spaceAnswer, spaceRequeryCount);
      if (!requery) return;
      const answeredKey = spaceRequeryKey;
      const timer = setTimeout(() => {
        // the typing went on: the new request is asked without the flag, this one never again
        if (spaceRequeryKeyRef.current !== answeredKey) return;
        setSpaceTranslationRequery({ key: answeredKey, count: spaceRequeryCount + 1 });
        // the first requery changes the arg (with `translateQuery`), the next asks the same arg again
        if (spaceRequeryCount > 0) void spaceQuery.refetch();
      }, requery.delayMs);
      return () => clearTimeout(timer);
    }, [spaceAnswer, spaceRequeryKey, spaceRequeryCount]);

    // every area, the connected drives and a connected drive's own folder or area: calls, each source on its own
    const [sources, setSources] = useState<{ key: string; progress: Record<string, SourceProgress> }>({ key: '', progress: {} });
    const generationRef = useRef(0);
    const callsRef = useRef<Map<string, { abort: () => void }>>(new Map());
    const requeryOfGenerationRef = useRef({ generation: 0, count: 0 });
    const requeryTimerRef = useRef<ReturnType<typeof setTimeout> | null>(null);

    const call = useCallback(
      (key: string, continuation: string | null, sourceLimit: number, translateQuery: boolean): SourceCall | null => {
        if (!request) return null;
        const context = contextRef.current;
        if (key === OWN_KEY) {
          const ownIds = context.spaces.filter(space => !isExternalDriveSpace(space)).map(space => space.id);
          const arg = driveCrossSpaceFileSearchArgOf(request, ownIds, sourceLimit);
          if (!arg) return null;
          const started = fetchOwn({ ...arg, ...(continuation ? { continuation } : {}), ...(translateQuery ? { translateQuery: true } : {}) });
          return {
            abort: started.abort,
            unwrap: () =>
              started.unwrap().then(answer => ({ own: answer.items?.elements ?? [], external: [], nextContinuation: answer.nextContinuation, answer, unsupportedFilters: answer.unsupportedFilters ?? [] })),
          };
        }
        const arg = externalDriveFileSearchArgOf(request, Number(key), sourceLimit);
        if (!arg) return null;
        const place = context.spaces.find(space => String(space.id) === key);
        const folderNodeId = request.place === 'folder' && request.folderId !== null && request.folderId !== 'root' ? Number(request.folderId) : null;
        const inFolder = folderNodeId !== null && Number.isFinite(folderNodeId) && folderNodeId !== place?.rootNodeId ? { inFolderId: folderNodeId } : {};
        const started = fetchExternal({ ...arg, ...inFolder, ...(continuation ? { continuation } : {}) });
        return {
          abort: started.abort,
          unwrap: () =>
            started.unwrap().then(answer => ({
              own: [],
              external: answer.items?.elements ?? [],
              nextContinuation: answer.nextContinuation,
              // uploader and origin were never sent to it (`EXTERNAL_DRIVE_UNSUPPORTED_FILTERS`): named as not applied too
              unsupportedFilters: [...new Set([...(answer.unsupportedFilters ?? []), ...EXTERNAL_DRIVE_UNSUPPORTED_FILTERS])],
            })),
        };
      },
      // biome-ignore lint/correctness/useExhaustiveDependencies: the request is read through its key
      [requestKey, fetchOwn, fetchExternal]
    );

    const run = useCallback(
      (key: string, continuation: string | null, generation: number, translateQuery = false): void => {
        // a connected drive answers in short pages (each new hit is mirrored at the provider), our areas in full pages
        const started = call(key, continuation, key === OWN_KEY ? CLOUD_DRIVE_FILE_SEARCH_PAGE_SIZE : 10, translateQuery);
        if (!started) {
          setSources(previous => ({ ...previous, progress: { ...previous.progress, [key]: { status: 'done', own: [], external: [], continuation: null, isLoadingMore: false } } }));
          return;
        }
        callsRef.current.set(key, started);
        const update = (next: (current: SourceProgress | undefined) => SourceProgress) => {
          if (generationRef.current !== generation) return;
          setSources(previous => ({ ...previous, progress: { ...previous.progress, [key]: next(previous.progress[key]) } }));
        };
        started.unwrap().then(
          answer => {
            // a pending translation: our areas again with `translateQuery` (after the rest time, then once more for the
            // model's answer) while the request stays the same; the answer replaces the list
            const requeryCount = requeryOfGenerationRef.current.generation === generation ? requeryOfGenerationRef.current.count : 0;
            const requery = key === OWN_KEY && continuation === null ? queryTranslationRequeryOf(answer.answer, requeryCount) : null;
            if (requery) {
              requeryOfGenerationRef.current = { generation, count: requeryCount + 1 };
              requeryTimerRef.current = setTimeout(() => {
                if (generationRef.current === generation) run(key, null, generation, requery.translateQuery);
              }, requery.delayMs);
            }
            update(current => {
              const append = continuation !== null && current !== undefined;
              return {
                status: 'done',
                own: [...(append ? current.own : []), ...answer.own.filter(item => item.nodeType === 'FILE')],
                external: [...(append ? current.external : []), ...answer.external.filter(item => item.nodeType === 'FILE')],
                continuation: answer.nextContinuation ?? null,
                isLoadingMore: false,
                answer: answer.answer ?? current?.answer,
                unsupportedFilters: answer.unsupportedFilters ?? current?.unsupportedFilters,
              };
            });
          },
          (error: unknown) =>
            update(current => ({
              status: current && current.own.length + current.external.length > 0 ? 'done' : 'error',
              own: current?.own ?? [],
              external: current?.external ?? [],
              continuation: null,
              isLoadingMore: false,
              answer: current?.answer,
              reason: t(searchFailureTextOf(error)),
            }))
        );
      },
      [call, t]
    );

    const sourceKeys = useMemo((): { asked: string[]; unusable: DriveExternalSpaceListItem[] } => {
      if (!request) return { asked: [], unusable: [] };
      // the source filter: our spaces only while it keeps them, the connected drives it names (all without a filter)
      if (request.place === 'all') return { asked: request.sources && !request.sources.ownSpaces ? [] : [OWN_KEY], unusable: [] };
      if (request.q.trim() === '' && !hasOnlyFilters(request)) return { asked: [], unusable: [] };
      if (request.place === 'drives') return connectedDrivesToSearchOf(request, spaces);
      if (openSpace && isExternalDriveSpace(openSpace)) {
        return openSpace.external.status === 'CONNECTED' ? { asked: [String(openSpace.id)], unusable: [] } : { asked: [], unusable: [openSpace] };
      }
      return { asked: [], unusable: [] };
      // biome-ignore lint/correctness/useExhaustiveDependencies: one plan per request and per list of places
    }, [requestKey, spaces, openSpace]);
    const planKey = `${requestKey}|${sourceKeys.asked.join(',')}|${sourceKeys.unusable.map(space => space.id).join(',')}`;

    // biome-ignore lint/correctness/useExhaustiveDependencies: one search per request and per list of places
    useEffect(() => {
      generationRef.current += 1;
      const generation = generationRef.current;
      for (const started of callsRef.current.values()) started.abort();
      callsRef.current.clear();
      const progress: Record<string, SourceProgress> = {};
      for (const key of sourceKeys.asked) progress[key] = { status: 'searching', own: [], external: [], continuation: null, isLoadingMore: false };
      for (const space of sourceKeys.unusable) {
        progress[String(space.id)] = { status: 'unavailable', own: [], external: [], continuation: null, isLoadingMore: false, reason: t(externalDriveNotSearchedReasonOf(space.external.status)) };
      }
      setSources({ key: planKey, progress });
      for (const key of sourceKeys.asked) run(key, null, generation);
      return () => {
        for (const started of callsRef.current.values()) started.abort();
        if (requeryTimerRef.current !== null) clearTimeout(requeryTimerRef.current);
      };
    }, [planKey]);

    const loadMoreSources = useCallback(() => {
      for (const [key, progress] of Object.entries(sources.progress)) {
        if (progress.status !== 'done' || progress.continuation === null || progress.isLoadingMore) continue;
        setSources(previous => ({ ...previous, progress: { ...previous.progress, [key]: { ...progress, isLoadingMore: true } } }));
        run(key, progress.continuation, generationRef.current);
      }
    }, [sources, run]);

    // one connected drive's next page: its set pages on its own, the other drives stay as they are
    const loadMoreSource = useCallback(
      (key: string) => {
        const progress = sources.progress[key];
        if (!progress || progress.status !== 'done' || progress.continuation === null || progress.isLoadingMore) return;
        setSources(previous => ({ ...previous, progress: { ...previous.progress, [key]: { ...progress, isLoadingMore: true } } }));
        run(key, progress.continuation, generationRef.current);
      },
      [sources, run]
    );

    const retrySource = useCallback(
      (key: string) => {
        const progress = sources.progress[key];
        if (!progress || progress.status !== 'error') return;
        setSources(previous => ({ ...previous, progress: { ...previous.progress, [key]: { ...progress, status: 'searching', reason: undefined } } }));
        run(key, null, generationRef.current);
      },
      [sources, run]
    );

    const retrySources = useCallback(() => {
      for (const [key, progress] of Object.entries(sources.progress)) {
        if (progress.status !== 'error') continue;
        setSources(previous => ({ ...previous, progress: { ...previous.progress, [key]: { ...progress, status: 'searching', reason: undefined } } }));
        run(key, null, generationRef.current);
      }
    }, [sources, run]);

    const nextLimit = nextDriveListLimit(limit);
    const loadMoreSpace = useCallback(() => {
      if (nextLimit !== null) setGrowth({ key: requestKey, limit: nextLimit });
    }, [nextLimit, requestKey]);

    return useMemo((): CloudDriveFileSearchState => {
      if (!request) return EMPTY_STATE;
      const spaceById = new Map(spaces.map(space => [space.id, space]));
      const sort = request.sort;

      if (spaceArg !== null) {
        // while "Show more" loads, the shorter page stays (no list jumping); a new request starts empty
        // the same for the translation requery (its arg carries `translateQuery`): the untranslated hits stay meanwhile
        const listAnswer = spaceQuery.currentData ?? (spaceQuery.isFetching && (limit > CLOUD_DRIVE_FILE_SEARCH_PAGE_SIZE || spaceRequeryCount > 0) ? spaceQuery.data : undefined);
        const answer = driveFileSearchCountsOverlayOf(listAnswer, countsAnswer);
        const items = (answer?.items?.elements ?? []).filter(item => item.nodeType === 'FILE');
        const hits = items.map(item => driveFileSearchHitOf(item, spaceById.get(item.driveSpaceId) ?? ownOpenSpace, item.driveSpaceId === ownOpenSpace?.id ? folders : undefined));
        const fields = driveFileSearchAnswerOf(answer, hits);
        const result: CloudDriveFileSearchPlaceResult = {
          status: spaceQuery.isError && !answer ? 'error' : answer === undefined ? 'searching' : 'done',
          hits: sortCloudDriveFileSearchHits(hits, sort),
          ...fields,
          hasMore: fields.hasMore === true && nextLimit !== null,
          isLoadingMore: spaceQuery.isFetching && answer !== undefined,
          onLoadMore: loadMoreSpace,
          // the failure's text only behind an admin's "Details"; the screen says a plain sentence
          ...(spaceQuery.isError ? { errorDetail: t(searchFailureTextOf(spaceQuery.error)), onRetry: () => void spaceQuery.refetch() } : {}),
        };
        const spaceUnapplied = driveFileSearchUnappliedFiltersOf(request, answer?.unsupportedFilters);
        if (spaceUnapplied.length > 0 && ownOpenSpace) result.unappliedFilters = [{ sourceLabel: driveSpaceNameOf(ownOpenSpace), filters: spaceUnapplied }];
        return { places: { ...driveFileSearchOtherPlacesOf(answer, request.place), [request.place]: result } };
      }

      if (sources.key !== planKey) return { places: { [request.place]: { status: 'searching', hits: [] } } };
      const entries = Object.entries(sources.progress);
      if (entries.length === 0) return { places: { [request.place]: { status: 'done', hits: [], count: 0 } } };
      const hits: CloudDriveFileSearchHit[] = [];
      const notes: string[] = [];
      const failures: string[] = [];
      const unappliedFilters: { sourceLabel: string; filters: string[] }[] = [];
      let answer: DriveCrossSpaceSearchResponse | undefined;
      for (const [key, progress] of entries) {
        const unapplied = progress.status === 'done' ? driveFileSearchUnappliedFiltersOf(request, progress.unsupportedFilters) : [];
        if (unapplied.length > 0) {
          const place = key === OWN_KEY ? undefined : spaceById.get(Number(key));
          const sourceLabel = key === OWN_KEY ? t('Own drive') : place && isExternalDriveSpace(place) ? place.external.rootName || driveSpaceNameOf(place) : place ? driveSpaceNameOf(place) : key;
          unappliedFilters.push({ sourceLabel, filters: unapplied });
        }
        if (key === OWN_KEY) {
          answer = progress.answer;
          for (const item of progress.own) hits.push(driveFileSearchHitOf(item, spaceById.get(item.driveSpaceId), item.driveSpaceId === ownOpenSpace?.id ? folders : undefined));
        } else {
          const place = spaceById.get(Number(key));
          if (place && isExternalDriveSpace(place)) for (const item of progress.external) hits.push(externalDriveFileSearchHitOf(item, place));
          if (progress.reason) {
            const text = entries.length > 1 && place && isExternalDriveSpace(place) ? `${place.external.rootName || driveSpaceNameOf(place)}: ${progress.reason}` : progress.reason;
            (progress.status === 'unavailable' ? notes : failures).push(text);
          }
        }
        if (key === OWN_KEY && progress.reason) failures.push(progress.reason);
      }
      // several connected drives: each its own set (its hits, count and "Show more"), no merged list to page
      const driveEntries = entries.filter(([key]) => key !== OWN_KEY);
      const sourceAnswers: CloudDriveFileSearchSourceAnswer[] = driveEntries.map(([key, progress]) => {
        const place = spaceById.get(Number(key));
        const isConnectedPlace = place !== undefined && isExternalDriveSpace(place);
        return {
          key,
          label: isConnectedPlace ? place.external.rootName || driveSpaceNameOf(place) : place ? driveSpaceNameOf(place) : key,
          status: progress.status,
          hits: isConnectedPlace ? progress.external.map(item => externalDriveFileSearchHitOf(item, place)) : [],
          hasMore: progress.continuation !== null,
          isLoadingMore: progress.isLoadingMore,
          reason: progress.reason ?? null,
          unappliedFilters: progress.status === 'done' ? driveFileSearchUnappliedFiltersOf(request, progress.unsupportedFilters) : [],
        };
      });
      const resultSets = driveEntries.length > 1 && driveEntries.length === entries.length ? cloudDriveFileSearchResultSetsOf(sourceAnswers, sort, loadMoreSource, retrySource) : null;
      const statuses = entries.map(([, progress]) => progress.status);
      const status = statuses.includes('searching') ? 'searching' : statuses.every(value => value === 'unavailable') ? 'unavailable' : statuses.every(value => value === 'error' || value === 'unavailable') ? 'error' : 'done';
      const hasMore = entries.some(([, progress]) => progress.status === 'done' && progress.continuation !== null);
      const fields = driveFileSearchAnswerOf(answer, hits);
      return {
        places: {
          ...driveFileSearchOtherPlacesOf(answer, request.place),
          [request.place]: {
            status,
            hits: sortCloudDriveFileSearchHits(hits, sort),
            ...fields,
            count: hasMore || status === 'searching' ? null : fields.count,
            hasMore,
            isLoadingMore: entries.some(([, progress]) => progress.isLoadingMore),
            onLoadMore: loadMoreSources,
            note: notes.length > 0 ? notes.join(' ') : null,
            errorDetail: failures.length > 0 ? failures.join(' ') : null,
            unappliedFilters: unappliedFilters.length > 0 ? unappliedFilters : null,
            ...(statuses.includes('error') ? { onRetry: retrySources } : {}),
            ...(resultSets !== null ? { sets: resultSets } : {}),
          },
        },
      };
      // biome-ignore lint/correctness/useExhaustiveDependencies: the request is read through its key
    }, [requestKey, spaces, spaceArg === null, spaceQuery.currentData, spaceQuery.data, spaceQuery.isFetching, spaceQuery.isError, countsAnswer, folders, sources, planKey, limit, spaceRequeryCount, nextLimit, loadMoreSpace, loadMoreSources, loadMoreSource, retrySources, retrySource, t]);
  };
};

/** The query of the "Uploaded by" choices (`FileSearchUploadersQuery` of the file manager). */
export interface CloudDriveFileSearchUploadersQuery {
  place: string;
  areaKey: string | number | null;
  folderId: string | number | null;
  spaceKeys: readonly string[] | null;
}

/** The "Uploaded by" choices (`FileQueryState<FileUploadersView>` of the file manager). */
export interface CloudDriveFileSearchUploadersState {
  data: { uploaders: { key: string; name: string; fileCount?: number | null }[]; isTruncated?: boolean } | undefined;
  isLoading: boolean;
  isFetching?: boolean;
  isError: boolean;
  refetch?: () => void;
}

/** The space whose uploaders a query lists: the open space (folder and area places), else the one space of the space filter. */
export const uploadersSpaceIdOf = (query: CloudDriveFileSearchUploadersQuery | null, ownSpaceIds: readonly number[]): number | null => {
  if (query === null) return null;
  const candidate = query.place === 'folder' || query.place === 'area' ? Number(query.areaKey) : query.spaceKeys && query.spaceKeys.length === 1 ? Number(query.spaceKeys[0]) : NaN;
  return Number.isFinite(candidate) && ownSpaceIds.includes(candidate) ? candidate : null;
};

/**
 * Builds the "Uploaded by" choices of the file search (`FileSearchFilterOptions.useUploaders`): who uploaded files in the
 * open space (its subtree from the open folder) or in the one space of the space filter (`GET /spaces/{id}/uploaders`);
 * across several spaces no list (the menu offers "Me"). Create it once per api (`useMemo`).
 */
export const createCloudDriveUploadersHook = (api: CloudDriveApi, contextRef: { current: CloudDriveFileSearchContext }) => {
  return (query: CloudDriveFileSearchUploadersQuery | null): CloudDriveFileSearchUploadersState => {
    const ownSpaceIds = contextRef.current.spaces.filter(space => !isExternalDriveSpace(space)).map(space => space.id);
    const driveSpaceId = uploadersSpaceIdOf(query, ownSpaceIds);
    const folderNodeId = query && query.place === 'folder' && query.folderId !== null && query.folderId !== 'root' ? Number(query.folderId) : null;
    const uploadersQuery = api.useDriveUploadersQuery(
      { driveSpaceId: driveSpaceId ?? 0, ...(folderNodeId !== null && Number.isFinite(folderNodeId) ? { folderNodeId } : {}), recursive: true, includeSystem: false },
      { skip: driveSpaceId === null }
    );
    if (driveSpaceId === null) return { data: { uploaders: [] }, isLoading: false, isError: false };
    const answer = uploadersQuery.data;
    return {
      data: answer
        ? {
            uploaders: (answer.items?.elements ?? []).filter(uploader => uploader.principalKey !== null).map(uploader => ({ key: String(uploader.principalKey), name: uploader.name ?? String(uploader.principalKey), fileCount: uploader.fileCount })),
            isTruncated: answer.isTruncated,
          }
        : undefined,
      isLoading: uploadersQuery.isLoading,
      isFetching: uploadersQuery.isFetching,
      isError: uploadersQuery.isError,
      refetch: () => void uploadersQuery.refetch(),
    };
  };
};
