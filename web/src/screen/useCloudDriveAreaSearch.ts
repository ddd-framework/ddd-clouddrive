'use client';

// The search hook of the drive screen (`FileAreaSearchOptions.useAreaSearch`): our spaces in one request, each usable
// connected drive in its own, all at once; each place's answer is shown as it arrives (`reduceFileAreaSearch`), a
// slow provider holds back nothing, an expired place is named with its next step.
import { useCallback, useEffect, useMemo, useReducer, useRef } from 'react';

import {
  type FileAreaSearchEvent,
  type FileAreaSearchProgressMap,
  type FileAreaSearchRequest,
  type FileAreaSearchState,
  reduceFileAreaSearch,
} from '@mgamadeus/ddd-admin-ui/files';
import { useTranslate } from '@mgamadeus/ddd-admin-ui/i18n';
import type { ApiMutationCall } from '@mgamadeus/ddd-admin-ui/logic/pure';
import type { CloudDriveApi } from '../api.ts';
import {
  CLOUD_DRIVE_CONNECTED_SEARCH_PAGE_SIZE,
  CLOUD_DRIVE_OWN_SEARCH_KEY,
  type CloudDriveSearchHit,
  cloudDriveSearchGroupsOf,
  cloudDriveSearchPlanOf,
  driveSearchFiltersOf,
  externalDriveNotSearchedReasonOf,
  searchFailureTextOf,
} from './cloudDriveAreaSearch.ts';
import type { DriveSearchFilters, DriveSpaceListItem } from '../types.ts';

/** What the search reads from the screen on every render (a ref: the hook itself stays one function). */
export interface CloudDriveAreaSearchContext {
  spaces: readonly DriveSpaceListItem[];
  /** The heading of our spaces (already translated). */
  ownLabel: string;
  buildReconnectHref?: (agentConnectionId: number) => string;
}

type SearchCall = (filters: DriveSearchFilters, key: string) => ApiMutationCall<{ hits: CloudDriveSearchHit[]; nextContinuation?: string | null; unsupportedFilters?: string[] | null; isCut?: boolean | null }>;

const NO_CALL = () => [() => ({ unwrap: () => Promise.reject(new Error('not available')), abort: () => undefined }), { isLoading: false }] as const;

const reduce = (state: FileAreaSearchProgressMap<CloudDriveSearchHit>, event: FileAreaSearchEvent<CloudDriveSearchHit>) => reduceFileAreaSearch(state, event);
const EMPTY_STATE: FileAreaSearchProgressMap<CloudDriveSearchHit> = new Map();

/**
 * Builds the search hook of the drive screen for `api`; `contextRef` holds the spaces and texts of the last render.
 * Create it once per api (`useMemo`): the manager calls it on every render.
 */
export const createCloudDriveAreaSearchHook = (api: CloudDriveApi, contextRef: { current: CloudDriveAreaSearchContext }) => {
  const useCrossSpace = api.useFetchDriveCrossSpaceSearchMutation ?? NO_CALL;
  const useExternal = api.useFetchExternalDriveSearchMutation ?? NO_CALL;

  return (request: FileAreaSearchRequest | null): FileAreaSearchState => {
    const { t } = useTranslate();
    const [fetchOwn] = useCrossSpace();
    const [fetchExternal] = useExternal();
    const [state, dispatch] = useReducer(reduce, EMPTY_STATE);
    const context = contextRef.current;
    const spaceKey = context.spaces.map(space => `${space.id}:${'external' in space ? String((space as { external: { status: string } }).external.status) : ''}`).join(',');
    const requestKey = request === null ? '' : `${JSON.stringify(request)}|${spaceKey}`;
    const generationRef = useRef(0);
    const filtersRef = useRef<DriveSearchFilters | null>(null);
    const callsRef = useRef<Map<string, { abort: () => void }>>(new Map());

    const call: SearchCall = useCallback(
      (filters, key) => {
        if (key === CLOUD_DRIVE_OWN_SEARCH_KEY) {
          const ownIds = cloudDriveSearchPlanOf(contextRef.current.spaces, 'own').ownSpaceIds;
          // the screen never shows system folders (work/, .agent/), as its lists: said explicitly, because the service
          // shows them to a manager when it is not given
          const started = fetchOwn({ ...filters, spaceIds: ownIds.join(','), includeSystem: false });
          return {
            abort: started.abort,
            unwrap: () => started.unwrap().then(answer => ({ ...answer, hits: (answer.items?.elements ?? []).map(item => ({ source: 'own' as const, item })) })),
          };
        }
        // a connected drive answers in pages of its own size: each new hit is mirrored with its folders at the provider
        // (about a second per hit not seen before), so the first page stays short and "Show more" goes on
        const started = fetchExternal({ ...filters, limit: CLOUD_DRIVE_CONNECTED_SEARCH_PAGE_SIZE, driveSpaceId: Number(key) });
        return {
          abort: started.abort,
          unwrap: () => started.unwrap().then(answer => ({ ...answer, hits: (answer.items?.elements ?? []).map(item => ({ source: 'external' as const, item })) })),
        };
      },
      [fetchOwn, fetchExternal]
    );

    const run = useCallback(
      (key: string, filters: DriveSearchFilters, append: boolean, generation: number) => {
        const started = call(filters, key);
        callsRef.current.set(key, started);
        started.unwrap().then(
          answer => {
            if (generationRef.current !== generation) return;
            dispatch({
              type: 'pageArrived',
              areaKey: key,
              hits: answer.hits.filter(hit => hit.item.nodeType === 'FILE'),
              continuation: answer.nextContinuation ?? null,
              unsupportedFilters: answer.unsupportedFilters ?? [],
              isCut: answer.isCut === true,
              append,
            });
          },
          (error: unknown) => {
            if (generationRef.current !== generation) return;
            dispatch({ type: 'failed', areaKey: key, reason: t(searchFailureTextOf(error)) });
          }
        );
      },
      [call, t]
    );

    // biome-ignore lint/correctness/useExhaustiveDependencies: one search per request and per list of places
    useEffect(() => {
      generationRef.current += 1;
      const generation = generationRef.current;
      for (const started of callsRef.current.values()) started.abort();
      callsRef.current.clear();
      if (request === null) {
        dispatch({ type: 'started', areaKeys: [] });
        return undefined;
      }
      const plan = cloudDriveSearchPlanOf(contextRef.current.spaces, request.scope);
      const filters = driveSearchFiltersOf(request);
      filtersRef.current = filters;
      const keys = [...(plan.ownSpaceIds.length > 0 ? [CLOUD_DRIVE_OWN_SEARCH_KEY] : []), ...plan.places.map(place => String(place.id))];
      const unavailable = new Map(plan.unusablePlaces.map(place => [String(place.id), t(externalDriveNotSearchedReasonOf(place.external.status))]));
      dispatch({ type: 'started', areaKeys: keys, unavailable });
      for (const key of keys) {
        if (filters === null) dispatch({ type: 'pageArrived', areaKey: key, hits: [], continuation: null, append: false, unsupportedFilters: ['kinds'] });
        else run(key, filters, false, generation);
      }
      return () => {
        for (const started of callsRef.current.values()) started.abort();
      };
    }, [requestKey]);

    const loadMore = useCallback(
      (key: string) => {
        const progress = state.get(key);
        const filters = filtersRef.current;
        if (!progress || progress.continuation === null || progress.isLoadingMore || filters === null) return;
        dispatch({ type: 'moreRequested', areaKey: key });
        run(key, { ...filters, continuation: progress.continuation }, true, generationRef.current);
      },
      [state, run]
    );

    return useMemo(
      () => ({
        groups:
          request === null
            ? []
            : cloudDriveSearchGroupsOf(state, {
                spaces: context.spaces,
                ownLabel: context.ownLabel,
                translate: t,
                buildReconnectHref: context.buildReconnectHref,
                loadMore,
              }),
      }),
      [request === null, state, context.spaces, context.ownLabel, context.buildReconnectHref, loadMore, t]
    );
  };
};
