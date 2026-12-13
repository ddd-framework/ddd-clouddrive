// The search over every place of the drive screen, as pure functions: which places a request asks (our spaces in one
// request, each usable connected drive in its own), the request shape of both routes, and the groups of
// `FileAreaSearchResults` from the progress of `reduceFileAreaSearch`. No React, no request.
import { m } from '@mgamadeus/ddd-admin-ui/i18n';
import type { FileAreaSearchGroupView, FileAreaSearchHitView, FileAreaSearchProgress, FileAreaSearchProgressMap, FileAreaSearchRequest } from '@mgamadeus/ddd-admin-ui/files';
import { driveFileViewOf } from './driveFileMapping.ts';
import { EXTERNAL_DRIVE_TYPES_BY_FAMILY, externalDriveConnectionLabelOf, externalDriveFileViewOf, externalDriveProviderNameOf, isExternalDriveSpace } from './externalDriveMapping.ts';
import { externalDriveRootIconKindOf, externalDriveRootKindLabelOf } from './cloudDriveNavigator.ts';
import type { DriveExternalItem, DriveExternalSpaceListItem, DriveNodeListItem, DriveSearchFilters, DriveSpaceListItem } from '../types.ts';

/** The scopes of the search: every place, our spaces, the connected drives. */
export const CLOUD_DRIVE_SEARCH_SCOPES = { all: 'all', own: 'own', connected: 'connected' } as const;

/** The labels of the scopes (translate them). */
export const CLOUD_DRIVE_SEARCH_SCOPE_LABELS = {
  all: m('All places', { context: 'file-search-scope' }),
  own: m('Our spaces', { context: 'file-search-scope' }),
  connected: m('Connected drives', { context: 'file-search-scope' }),
} as const;

/** The progress key of our spaces (one request for all of them). */
export const CLOUD_DRIVE_OWN_SEARCH_KEY = 'own';

/** The page size of the search over our spaces (one request for all of them). */
export const CLOUD_DRIVE_AREA_SEARCH_PAGE_SIZE = 50;

/**
 * The page size per connected drive: the server mirrors every hit it has not seen before with its folders at the
 * provider (measured 2026-11-29 on a shared drive: 50 new hits 53.8 s, the same 50 again 1.4 s), so a drive answers
 * a short first page and "Show more" continues with the provider's cursor.
 */
export const CLOUD_DRIVE_CONNECTED_SEARCH_PAGE_SIZE = 10;

/** One hit: of our drive or of a connected drive. */
export type CloudDriveSearchHit = { source: 'own'; item: DriveNodeListItem } | { source: 'external'; item: DriveExternalItem };

/**
 * The request shape of both routes (`kinds` from the family, the changed range, sizes, the content switch); `null`
 * when the family has no kind the server can filter by (video, audio, …): nothing is asked, nothing is found.
 */
export const driveSearchFiltersOf = (request: FileAreaSearchRequest): DriveSearchFilters | null => {
  const kinds = request.family ? EXTERNAL_DRIVE_TYPES_BY_FAMILY[request.family] : undefined;
  if (request.family && !kinds) return null;
  return {
    query: request.q.trim(),
    limit: CLOUD_DRIVE_AREA_SEARCH_PAGE_SIZE,
    ...(kinds ? { kinds: kinds.join(',') } : {}),
    ...(request.changedFrom ? { changedSince: request.changedFrom } : {}),
    ...(request.changedTo ? { changedUntil: request.changedTo } : {}),
    ...(request.minSizeBytes !== undefined ? { minSizeBytes: request.minSizeBytes } : {}),
    ...(request.maxSizeBytes !== undefined ? { maxSizeBytes: request.maxSizeBytes } : {}),
    ...(request.inContent ? { inContent: true } : {}),
  };
};

/** What a request asks: our spaces (their ids, in one request), the usable places, the places it cannot ask (with why). */
export interface CloudDriveSearchPlan {
  ownSpaceIds: number[];
  places: DriveExternalSpaceListItem[];
  unusablePlaces: DriveExternalSpaceListItem[];
}

export const cloudDriveSearchPlanOf = (spaces: readonly DriveSpaceListItem[], scope: string): CloudDriveSearchPlan => {
  const plan: CloudDriveSearchPlan = { ownSpaceIds: [], places: [], unusablePlaces: [] };
  const seen = new Set<number>();
  for (const space of spaces) {
    if (seen.has(space.id)) continue;
    seen.add(space.id);
    if (isExternalDriveSpace(space)) {
      if (scope === CLOUD_DRIVE_SEARCH_SCOPES.own) continue;
      if (space.external.status === 'CONNECTED') plan.places.push(space);
      else plan.unusablePlaces.push(space);
    } else if (scope !== CLOUD_DRIVE_SEARCH_SCOPES.connected) {
      plan.ownSpaceIds.push(space.id);
    }
  }
  return plan;
};

/** Why a place was not searched (translate it). */
export const externalDriveNotSearchedReasonOf = (status: string | null | undefined): string => {
  if (status === 'EXPIRED') return m('The connection has expired: this place was not searched.');
  if (status === 'GRANT_REVOKED') return m('Access to the connection was revoked at the provider: this place was not searched.');
  if (status === 'PAUSED') return m('The connection is paused: this place was not searched.');
  return m('The connection cannot be used right now: this place was not searched.');
};

const REFUSAL_REASONS: Readonly<Record<string, string>> = {
  CONNECTION_EXPIRED: m('The connection has expired: this place was not searched.'),
  CONNECTION_PAUSED: m('The connection is paused: this place was not searched.'),
  CONNECTION_ERROR: m('The connection cannot be used right now: this place was not searched.'),
  ROOT_GONE: m('The released folder no longer exists at the provider.'),
  ACCESS_DENIED_AT_PROVIDER: m('The provider refuses access: this place was not searched.'),
  PROVIDER_UNAVAILABLE: m('The provider is not answering right now: this place was not searched.'),
};

/**
 * Why a search of a place failed, as a text to translate with its replacements: a refusal before the provider was
 * asked names its reason (`reasonCode`), else the server's message, else a general text.
 */
export const searchFailureTextOf = (error: unknown): string => {
  const failure = error as { data?: { reasonCode?: unknown; error?: unknown; message?: unknown } | null; message?: unknown } | null;
  const reasonCode = failure?.data?.reasonCode;
  if (typeof reasonCode === 'string' && REFUSAL_REASONS[reasonCode]) return REFUSAL_REASONS[reasonCode];
  for (const candidate of [failure?.data?.error, failure?.data?.message, failure?.message]) {
    if (typeof candidate === 'string' && candidate.trim() !== '') return candidate.trim();
  }
  return m('This place could not be searched.');
};

/** The texts and links the groups need from the screen. */
export interface CloudDriveSearchGroupContext {
  spaces: readonly DriveSpaceListItem[];
  /** The heading of the group of our spaces while they are still searching or found nothing (already translated). */
  ownLabel: string;
  translate: (text: string, options?: { context?: string; replacements?: Record<string, string | number> }) => string;
  /** The host's link to connect a place again (`null`: none). */
  buildReconnectHref?: (agentConnectionId: number) => string;
  loadMore: (key: string) => void;
  download?: (hit: CloudDriveSearchHit) => void;
}

const UNSUPPORTED_NOTE = m('Not applied here: %filters%.');
const CONTENT_NOTE = m('Searched by name only: the content of these files cannot be searched.');
const CUT_NOTE = m('Not everything was searched: narrow the search to see more.');

const noteOf = (progress: FileAreaSearchProgress<CloudDriveSearchHit>, translate: CloudDriveSearchGroupContext['translate']): string | null => {
  if (progress.status === 'error' || progress.status === 'unavailable') return progress.reason;
  const parts: string[] = [];
  const unsupported = progress.unsupportedFilters.filter(filter => filter !== 'inContent');
  if (progress.unsupportedFilters.includes('inContent')) parts.push(translate(CONTENT_NOTE));
  if (unsupported.length > 0) parts.push(translate(UNSUPPORTED_NOTE, { replacements: { filters: unsupported.join(', ') } }));
  if (progress.isCut) parts.push(translate(CUT_NOTE));
  if (progress.reason) parts.push(progress.reason);
  return parts.length > 0 ? parts.join(' ') : null;
};

/**
 * The folder of a hit as the reader reads it, from the agent path below the place (`drivespaces/<mount>/Reports/2026/
 * Plan.pdf` → `Reports / 2026`; a leading workspace folder is skipped), else `''`.
 */
export const externalDriveHitFolderOf = (agentPath: string | null | undefined): string => {
  const segments = (agentPath ?? '').split('/').filter(segment => segment !== '');
  const mountsAt = segments.findIndex(segment => segment === 'drivespaces' || segment === 'drives');
  const folders = segments.slice(mountsAt < 0 ? 1 : mountsAt + 2, -1);
  return folders.join(' / ');
};

const PAGE_SNIPPET = m('p. %page%: %passage%');

/**
 * Where a content search found the file, as the hit's snippet (plain text): the passage, with its page in a document
 * with pages; null for a name hit and outside a content search.
 */
export const contentSnippetOf = (item: DriveNodeListItem, translate: CloudDriveSearchGroupContext['translate']): string | null => {
  const passage = (item.passage ?? '').replace(/\s+/g, ' ').trim();
  if (passage === '' || item.matchedBy === 'NAME') return null;
  return typeof item.page === 'number' && item.page > 0
    ? translate(PAGE_SNIPPET, { replacements: { page: item.page, passage } })
    : passage;
};

const ownHitOf = (item: DriveNodeListItem, space: DriveSpaceListItem | undefined, context: CloudDriveSearchGroupContext, hit: CloudDriveSearchHit): FileAreaSearchHitView => {
  const rootNodeId = space?.rootNodeId ?? null;
  const parent = item.parentNodeId ?? null;
  const snippet = contentSnippetOf(item, context.translate);
  return {
    file: driveFileViewOf(item, rootNodeId),
    folderPath: '',
    folderParam: parent === null || parent === rootNodeId ? '/' : String(parent),
    ...(snippet !== null ? { snippet } : {}),
    ...(context.download ? { onDownload: () => context.download?.(hit) } : {}),
  };
};

const externalHitOf = (item: DriveExternalItem, place: DriveExternalSpaceListItem, context: CloudDriveSearchGroupContext, hit: CloudDriveSearchHit): FileAreaSearchHitView => {
  const parent = item.parentNodeId ?? null;
  const view = externalDriveFileViewOf(item, place.rootNodeId);
  return {
    file: view,
    folderPath: externalDriveHitFolderOf(item.agentPath),
    folderParam: parent === null || parent === place.rootNodeId ? '/' : String(parent),
    ...(context.download ? { onDownload: () => context.download?.(hit) } : {}),
  };
};

/**
 * The groups of the results, in the order of the spaces: our spaces with hits (each its own group; while the one
 * request runs or when it found nothing, one group named `ownLabel`), then every connected drive of the request (with
 * hits, still searching, not searched or failed). "Load more" of our spaces sits on their last group.
 */
export const cloudDriveSearchGroupsOf = (state: FileAreaSearchProgressMap<CloudDriveSearchHit>, context: CloudDriveSearchGroupContext): FileAreaSearchGroupView[] => {
  const { translate } = context;
  const groups: FileAreaSearchGroupView[] = [];
  const own = state.get(CLOUD_DRIVE_OWN_SEARCH_KEY);
  if (own) {
    const hitsBySpace = new Map<number, CloudDriveSearchHit[]>();
    for (const hit of own.hits) {
      const list = hitsBySpace.get(hit.item.driveSpaceId) ?? [];
      list.push(hit);
      hitsBySpace.set(hit.item.driveSpaceId, list);
    }
    const ownGroups: FileAreaSearchGroupView[] = [];
    for (const space of context.spaces) {
      if (isExternalDriveSpace(space)) continue;
      const hits = hitsBySpace.get(space.id);
      if (!hits || hits.length === 0) continue;
      ownGroups.push({
        areaKey: space.id,
        name: space.displayName || space.title || `#${space.id}`,
        origin: [context.ownLabel, space.groupLabel].filter(Boolean).join(' · '),
        iconKind: 'area',
        status: 'done',
        hits: hits.map(hit => ownHitOf(hit.item as DriveNodeListItem, space, context, hit)),
        hasMore: false,
      });
    }
    const note = noteOf(own, translate);
    const hasMore = own.status === 'done' && own.continuation !== null;
    if (ownGroups.length === 0) {
      groups.push({ areaKey: CLOUD_DRIVE_OWN_SEARCH_KEY, name: context.ownLabel, iconKind: 'area', status: own.status, hits: [], hasMore, isLoadingMore: own.isLoadingMore, onLoadMore: () => context.loadMore(CLOUD_DRIVE_OWN_SEARCH_KEY), note });
    } else {
      const last = ownGroups[ownGroups.length - 1];
      if (last) Object.assign(last, { hasMore, isLoadingMore: own.isLoadingMore, onLoadMore: () => context.loadMore(CLOUD_DRIVE_OWN_SEARCH_KEY), note });
      groups.push(...ownGroups);
    }
  }
  for (const space of context.spaces) {
    if (!isExternalDriveSpace(space)) continue;
    const progress = state.get(String(space.id));
    if (!progress) continue;
    const reconnect =
      progress.status === 'unavailable' && space.external.canReconnect === true && context.buildReconnectHref
        ? { label: translate(m('Reconnect')), href: context.buildReconnectHref(space.external.agentConnectionId) }
        : null;
    groups.push({
      areaKey: space.id,
      name: space.external.rootName || space.displayName,
      origin: [
        externalDriveProviderNameOf(space.external.provider),
        externalDriveConnectionLabelOf(space.external),
        translate(externalDriveRootKindLabelOf(space.external.rootKind), { context: 'external-drive-root' }),
      ].join(' · '),
      iconKind: externalDriveRootIconKindOf(space.external.rootKind),
      status: progress.status,
      hits: progress.hits.flatMap(hit => (hit.source === 'external' ? [externalHitOf(hit.item, space, context, hit)] : [])),
      hasMore: progress.status === 'done' && progress.continuation !== null,
      isLoadingMore: progress.isLoadingMore,
      onLoadMore: () => context.loadMore(String(space.id)),
      note: noteOf(progress, translate),
      action: reconnect,
    });
  }
  return groups;
};
