// The drive's answer as the file search of the file manager reads it (`FileManagerProps.search` of
// @mgamadeus/ddd-admin-ui ≥ the version with `FileSearch`): the request of each place, each hit as a
// `FileSearchHitView`, each answer as a `FileSearchPlaceResult`. Pure functions, no React, no request.
//
// The shapes below mirror the manager's contract (`FileSearchRequest`, `FileSearchHitView`, `FileSearchPlaceResult`,
// `FileSearchState`) structurally, so this package builds against every admin-ui of its peer range; the hook built
// from them is assignable to `FileSearchOptions.useFileSearch`.
import type { FileAreaKey, FileView } from '@mgamadeus/ddd-admin-ui/files';
import { driveFamiliesOf, driveFileViewOf } from './driveFileMapping.ts';
import { externalDriveFileViewOf, isExternalDriveSpace } from './externalDriveMapping.ts';
import { externalDriveHitFolderOf } from './cloudDriveAreaSearch.ts';
import type {
  DriveCrossSpaceSearchArg,
  DriveCrossSpaceSearchResponse,
  DriveExternalItem,
  DriveExternalSearchArg,
  DriveExternalSpaceListItem,
  DriveNodeListItem,
  DriveNodesResponse,
  DriveSearchArg,
  DriveSearchPassage,
  DriveSpaceListItem,
  DriveTextRange,
} from '../types.ts';

/** The places of the file search: the open folder with its subfolders, its area, every area, the connected drives. */
export type CloudDriveFileSearchPlace = 'folder' | 'area' | 'all' | 'drives';

/** The request of the manager's search (`FileSearchRequest`), as far as the drive reads it. */
export interface CloudDriveFileSearchRequest {
  q: string;
  place: CloudDriveFileSearchPlace;
  areaKey: FileAreaKey | null;
  folderId: string | number | null;
  families: readonly string[];
  changedFrom?: string;
  changedTo?: string;
  /** `best` (the service's order), `changed`, `name`, `size`. */
  sort: string;
  includeBelowCut: boolean;
  /** Recognised filters the reader took back (`filterName:value`): their words search as text again. */
  declinedRecognizedFilters?: readonly string[];
  /** "Search for X instead" after a correction: the words exactly as typed (no recognition, spelling or translation). */
  literalQuery?: boolean;
  /** The source and space filter (`FileSearchRequest.sources`); absent = every source, every area. */
  sources?: CloudDriveFileSearchSources;
  /** Uploaded by this principal (`uploadedBy`). */
  uploadedBy?: string;
  /** Uploaded by the reader (`createdByMe`). */
  createdByMe?: boolean;
  /** `YYYY-MM-DD`, both ends inclusive. */
  createdFrom?: string;
  createdTo?: string;
  /** Only files of these origins (`origin`). */
  origins?: readonly string[];
}

/** Which sources a search asks (`FileSearchSourceSelection` of the file manager). */
export interface CloudDriveFileSearchSources {
  /** Our spaces are searched. */
  ownSpaces: boolean;
  /** Only these of our spaces (space ids as keys); `null` = every space the reader reads. */
  spaceKeys: readonly string[] | null;
  /** Only these connected drives (space ids as keys); `null` = every one, `[]` = none. */
  connectedDriveKeys: readonly string[] | null;
}

/** The parameters of the further filters by their drive names. */
export interface CloudDriveFileSearchFilterArgs {
  uploadedBy?: string;
  createdByMe?: boolean;
  createdFrom?: string;
  createdTo?: string;
  /** Comma list of origins. */
  origin?: string;
}

/** The filters a connected drive cannot apply (a provider's drive knows no uploader and no origin): never sent to it, named. */
export const EXTERNAL_DRIVE_UNSUPPORTED_FILTERS: readonly (keyof CloudDriveFileSearchFilterArgs)[] = ['uploadedBy', 'createdByMe', 'origin'];

/** The further filters of a request as parameters, without `leftOut` (the filters a source cannot apply). */
export const driveFileSearchFilterArgsOf = (request: CloudDriveFileSearchRequest, leftOut: readonly string[] = []): CloudDriveFileSearchFilterArgs => {
  const skip = new Set(leftOut);
  const args: CloudDriveFileSearchFilterArgs = {};
  if (request.uploadedBy && !skip.has('uploadedBy')) args.uploadedBy = request.uploadedBy;
  if (request.createdByMe && !skip.has('createdByMe')) args.createdByMe = true;
  if (request.createdFrom && !skip.has('createdFrom')) args.createdFrom = request.createdFrom;
  if (request.createdTo && !skip.has('createdTo')) args.createdTo = request.createdTo;
  if (request.origins && request.origins.length > 0 && !skip.has('origin')) args.origin = request.origins.join(',');
  return args;
};

/** The asked filters of a request a source did not apply (of its `unsupportedFilters`, in the order of the parameters). */
export const driveFileSearchUnappliedFiltersOf = (request: CloudDriveFileSearchRequest, unsupported: readonly string[] | null | undefined): string[] => {
  if (!unsupported || unsupported.length === 0) return [];
  return Object.keys(driveFileSearchFilterArgsOf(request)).filter(name => unsupported.includes(name));
};

/** The space ids of the cross-space search: the space filter's spaces among ours, else all of ours. */
export const driveCrossSpaceIdsOf = (request: CloudDriveFileSearchRequest, ownSpaceIds: readonly number[]): number[] => {
  const spaceKeys = request.sources?.spaceKeys ?? null;
  if (spaceKeys === null) return [...ownSpaceIds];
  return ownSpaceIds.filter(spaceId => spaceKeys.includes(String(spaceId)));
};

export interface CloudDriveFileSearchTextRange {
  start: number;
  length: number;
}

export interface CloudDriveFileSearchPassage {
  passage: string;
  highlights?: readonly CloudDriveFileSearchTextRange[] | null;
  page?: number | null;
  pageKind?: string | null;
  line?: number | null;
}

/** One hit (`FileSearchHitView`). */
export interface CloudDriveFileSearchHit {
  file: FileView;
  areaKey: FileAreaKey;
  areaName: string;
  folderNames: readonly string[];
  folderParam: string;
  score?: number | null;
  rankClass?: string | null;
  matchedBy?: string | null;
  nameHighlights?: readonly CloudDriveFileSearchTextRange[] | null;
  passage?: string | null;
  passageHighlights?: readonly CloudDriveFileSearchTextRange[] | null;
  page?: number | null;
  pageKind?: string | null;
  line?: number | null;
  meaningMatchText?: string | null;
  /**
   * Which part of the file the hit matched: `PASSAGE` or `DESCRIPTION` (the facts: description, tags, the picture's
   * machine caption); null for a name hit. admin-ui 0.25.0 shows a description match in full in the preview.
   */
  matchedPart?: string | null;
  /** The query word as the service translated it (rank class `TRANSLATED_WORDS`: "via translation: eye"). */
  translatedTerm?: string | null;
  /** How close the hit's meaning is to the query (0–1); carried, not shown. */
  meaningSimilarity?: number | null;
  furtherMatches?: readonly CloudDriveFileSearchPassage[] | null;
  isBelowCut?: boolean;
}

export interface CloudDriveFileSearchRecognizedFilter {
  filterName: string;
  value: string;
  queryText: string;
}

/** The fixed periods of the manager's time filter (`FileSearchPeriod`). */
export type CloudDriveFileSearchPeriod = 'today' | 'week' | 'month' | 'year';

/** The service's period facet values by the manager's period. */
export const DRIVE_SEARCH_PERIODS_BY_FILE_SEARCH_PERIOD: Readonly<Record<CloudDriveFileSearchPeriod, string>> = {
  today: 'TODAY',
  week: 'LAST_7_DAYS',
  month: 'LAST_30_DAYS',
  year: 'THIS_YEAR',
};

/** The place of the manager for a scope kind of the service (connected drives are counted by the screen, not here). */
export const DRIVE_SEARCH_PLACES_BY_SCOPE_KIND: Readonly<Record<string, CloudDriveFileSearchPlace>> = {
  FOLDER: 'folder',
  SPACE: 'area',
  ALL_SPACES: 'all',
};

/** The answer of one place (`FileSearchPlaceResult`). */
export interface CloudDriveFileSearchPlaceResult {
  status: 'searching' | 'done' | 'error' | 'unavailable';
  hits: readonly CloudDriveFileSearchHit[];
  count?: number | null;
  /** `count` is a floor (`40+`). */
  countIsAtLeast?: boolean | null;
  belowCutCount?: number | null;
  hasMore?: boolean;
  isLoadingMore?: boolean;
  onLoadMore?: () => void;
  didYouMean?: string | null;
  recognizedFilters?: readonly CloudDriveFileSearchRecognizedFilter[] | null;
  familyCounts?: Readonly<Record<string, number>> | null;
  periodCounts?: Partial<Record<CloudDriveFileSearchPeriod, number>> | null;
  unreadable?: { total: number; scannedPdfs?: number | null; picturesWithoutDescription?: number | null } | null;
  /** The words were corrected (`autoCorrect`): the hits are those of this query, the typed words found nothing. */
  correctedQuery?: string | null;
  /** Only meaning hits too close together to tell a match from noise: all below the cut ("nothing certain found"). */
  isMeaningUncertain?: boolean;
  /** The typed words found nothing (with `correctedQuery`). */
  originalQueryHadNoHits?: boolean | null;
  /** `MODIFIED`: an answer without words, newest change first (no reason marks). */
  orderedBy?: string | null;
  bestMeaningSimilarity?: number | null;
  meaningSimilarityAtRank5?: number | null;
  /** A failure's raw text: never the screen's text, only behind an admin's "Details". */
  errorDetail?: string | null;
  note?: string | null;
  onRetry?: () => void;
  durationMs?: number | null;
  /** Sources of the place that did not apply some filters (`FileSearchPlaceResult.unappliedFilters`): named above the list. */
  unappliedFilters?: readonly { sourceLabel: string; filters: readonly string[] }[] | null;
  /**
   * The place's answer in independent sets, one per connected drive (`FileSearchPlaceResult.sets`, admin-ui 0.24.0+):
   * each with its own hits, count, "Show more" and retry. An older file manager ignores it and draws the merged list.
   */
  sets?: readonly CloudDriveFileSearchResultSet[] | null;
}

/** One connected drive's set of a place (`FileSearchResultSetView`): its own hits and paging. */
export interface CloudDriveFileSearchResultSet {
  /** The drive's space id. */
  key: string;
  label: string;
  status: 'searching' | 'done' | 'error' | 'unavailable';
  hits: readonly CloudDriveFileSearchHit[];
  count?: number | null;
  hasMore?: boolean;
  isLoadingMore?: boolean;
  /** The next page of THIS drive only. */
  onLoadMore?: () => void;
  note?: string | null;
  errorDetail?: string | null;
  onRetry?: () => void;
  unappliedFilters?: readonly { sourceLabel: string; filters: readonly string[] }[] | null;
}

/** What one connected drive of a place answered so far (the hook's progress of that drive). */
export interface CloudDriveFileSearchSourceAnswer {
  key: string;
  label: string;
  status: 'searching' | 'done' | 'error' | 'unavailable';
  hits: readonly CloudDriveFileSearchHit[];
  hasMore: boolean;
  isLoadingMore: boolean;
  /** Why it answered nothing or only in part (a drive that cannot be asked, a failure). */
  reason?: string | null;
  unappliedFilters?: readonly string[];
}

/**
 * One set per connected drive of a place, in the order of the drives: its hits in the place's order, a count only once
 * it is final, "Show more" and retry of THAT drive (`loadMoreOf` / `retryOf` get its key); a drive that cannot be asked
 * keeps its reason as the note, a failure as the error.
 */
export const cloudDriveFileSearchResultSetsOf = (
  sources: readonly CloudDriveFileSearchSourceAnswer[],
  sort: string,
  loadMoreOf: (key: string) => void,
  retryOf: (key: string) => void
): CloudDriveFileSearchResultSet[] =>
  sources.map(source => ({
    key: source.key,
    label: source.label,
    status: source.status,
    hits: sortCloudDriveFileSearchHits([...source.hits], sort),
    count: source.status === 'done' && !source.hasMore ? source.hits.length : null,
    hasMore: source.status === 'done' && source.hasMore,
    isLoadingMore: source.isLoadingMore,
    ...(source.status === 'done' && source.hasMore ? { onLoadMore: () => loadMoreOf(source.key) } : {}),
    note: source.status === 'unavailable' ? (source.reason ?? null) : null,
    errorDetail: source.status === 'error' ? (source.reason ?? null) : null,
    ...(source.status === 'error' ? { onRetry: () => retryOf(source.key) } : {}),
    unappliedFilters: source.unappliedFilters && source.unappliedFilters.length > 0 ? [{ sourceLabel: source.label, filters: source.unappliedFilters }] : null,
  }));

/**
 * The connected drives the drives tab asks: every usable chosen drive (all without a source filter), each with ONE
 * request of its own, all sent at once (a slow drive holds back nothing); the chosen drives that cannot be asked are
 * answered with their reason.
 */
export const connectedDrivesToSearchOf = (
  request: Pick<CloudDriveFileSearchRequest, 'sources'>,
  spaces: readonly DriveSpaceListItem[]
): { asked: string[]; unusable: DriveExternalSpaceListItem[] } => {
  const chosen = request.sources?.connectedDriveKeys ?? null;
  const asked: string[] = [];
  const unusable: DriveExternalSpaceListItem[] = [];
  for (const space of spaces) {
    if (!isExternalDriveSpace(space) || (chosen !== null && !chosen.includes(String(space.id)))) continue;
    if (space.external.status === 'CONNECTED') asked.push(String(space.id));
    else unusable.push(space);
  }
  return { asked, unusable };
};

/** What the hook answers (`FileSearchState`). */
export interface CloudDriveFileSearchState {
  places: Partial<Record<CloudDriveFileSearchPlace, CloudDriveFileSearchPlaceResult>>;
}

/** The page size of a search answer ("Show more" grows it, as the file list does). */
export const CLOUD_DRIVE_FILE_SEARCH_PAGE_SIZE = 50;

/** How long the screen waits before it asks a pending translation's search once more (the model answers in 0.5-1.7 s). */
export const CLOUD_DRIVE_TRANSLATION_REQUERY_DELAY_MS = 1500;

/** The rest time when a host answers pending without `queryTranslationRestMilliseconds` (its default setting). */
export const CLOUD_DRIVE_TRANSLATION_REST_DEFAULT_MS = 1200;

/** How often one request is asked again for its translation: once after the rest time, once for the model's answer. */
export const CLOUD_DRIVE_TRANSLATION_MAX_REQUERIES = 2;

/** The next search of a pending translation: after `delayMs`, with `translateQuery`. */
export interface CloudDriveTranslationRequery {
  delayMs: number;
  translateQuery: true;
}

/**
 * The next search of a request whose translation is still owed (`queryTranslationPending`), null for none. An answer
 * whose host did not ask the model (`queryTranslationRestMilliseconds`: the typing may go on) is asked again after
 * that rest time; an answer whose host asks the model after it, after `CLOUD_DRIVE_TRANSLATION_REQUERY_DELAY_MS`.
 * Every requery sends `translateQuery` (the typing rested on the query); at most `CLOUD_DRIVE_TRANSLATION_MAX_REQUERIES`
 * per request. The caller sends it only when the query is still the same ({@link translationRequeryArgOf}).
 */
export const queryTranslationRequeryOf = (
  answer: Pick<DriveNodesResponse, 'queryTranslationPending' | 'queryTranslationRestMilliseconds'> | Pick<DriveCrossSpaceSearchResponse, 'queryTranslationPending' | 'queryTranslationRestMilliseconds'> | undefined,
  requeryCount: number
): CloudDriveTranslationRequery | null => {
  if (answer?.queryTranslationPending !== true || requeryCount >= CLOUD_DRIVE_TRANSLATION_MAX_REQUERIES) return null;
  const restMs = answer.queryTranslationRestMilliseconds;
  if (typeof restMs === 'number' && Number.isFinite(restMs)) return { delayMs: Math.max(0, restMs), translateQuery: true };
  return { delayMs: CLOUD_DRIVE_TRANSLATION_REQUERY_DELAY_MS, translateQuery: true };
};

/**
 * The search arg of a translation requery: `arg` with `translateQuery`, only when the request the answer belonged to
 * (`answeredRequestKey`) is still the current one after the wait; null when the typing went on (nothing is sent).
 */
export const translationRequeryArgOf = <Arg extends object>(arg: Arg | null, answeredRequestKey: string, currentRequestKey: string): (Arg & { translateQuery: true }) | null =>
  arg !== null && answeredRequestKey !== '' && answeredRequestKey === currentRequestKey ? { ...arg, translateQuery: true } : null;

/** The ranges of a wire list (`{elements: [...]}`), only those that fit; null without any. */
export const driveTextRangesOf = (wire: { elements?: DriveTextRange[] } | null | undefined): CloudDriveFileSearchTextRange[] | null => {
  const ranges = (wire?.elements ?? []).filter(range => Number.isInteger(range.start) && Number.isInteger(range.length) && range.start >= 0 && range.length > 0);
  return ranges.length > 0 ? ranges.map(range => ({ start: range.start, length: range.length })) : null;
};

const passageOf = (wire: DriveSearchPassage): CloudDriveFileSearchPassage => ({
  passage: wire.passage,
  highlights: driveTextRangesOf(wire.highlights),
  page: wire.page ?? null,
  pageKind: wire.pageKind ?? null,
  line: wire.line ?? null,
});

/** The folder of a parent node as the manager's URL names it: `/` for the root, else the node id. */
const folderParamOf = (parentNodeId: number | null | undefined, rootNodeId: number | null | undefined): string =>
  parentNodeId === null || parentNodeId === undefined || parentNodeId === rootNodeId ? '/' : String(parentNodeId);

/**
 * The folder names from the space's root down to `parentNodeId`, from the space's folder list (`/folders`); empty for
 * the root and when the folder is not in the list (another space, a truncated list).
 */
export const driveFolderNamesOf = (parentNodeId: number | null | undefined, rootNodeId: number | null | undefined, folders: readonly DriveNodeListItem[] | undefined): string[] => {
  if (!folders || parentNodeId === null || parentNodeId === undefined || parentNodeId === rootNodeId) return [];
  const byId = new Map(folders.map(folder => [folder.id, folder]));
  const names: string[] = [];
  let current = byId.get(parentNodeId);
  while (current && current.id !== rootNodeId && names.length < 64) {
    names.unshift(current.name);
    current = current.parentNodeId === null || current.parentNodeId === undefined ? undefined : byId.get(current.parentNodeId);
  }
  return names;
};

/** The name of a space as a place path starts with it. */
export const driveSpaceNameOf = (space: DriveSpaceListItem): string => space.displayName || space.title || `#${space.id}`;

/** A hit of our drive. `folders`: the space's folder list when the screen has it (the place path's folders). */
export const driveFileSearchHitOf = (item: DriveNodeListItem, space: DriveSpaceListItem | undefined, folders?: readonly DriveNodeListItem[]): CloudDriveFileSearchHit => {
  const rootNodeId = space?.rootNodeId ?? null;
  const further = (item.furtherMatches?.elements ?? []).filter(match => typeof match.passage === 'string' && match.passage !== '').map(passageOf);
  return {
    file: driveFileViewOf(item, rootNodeId),
    areaKey: item.driveSpaceId,
    areaName: space ? driveSpaceNameOf(space) : `#${item.driveSpaceId}`,
    folderNames: Array.isArray(item.folderNames) ? item.folderNames : driveFolderNamesOf(item.parentNodeId, rootNodeId, folders),
    folderParam: folderParamOf(item.parentNodeId, rootNodeId),
    score: item.searchScore ?? null,
    rankClass: item.rankClass ?? null,
    matchedBy: item.matchedBy ?? null,
    nameHighlights: driveTextRangesOf(item.nameHighlights),
    passage: item.passage ?? null,
    passageHighlights: driveTextRangesOf(item.passageHighlights),
    page: item.page ?? null,
    pageKind: item.pageKind ?? null,
    line: item.line ?? null,
    // a hit found by a translation of the query shows the translated term (the „auge" ≈ „eye" of the row)
    meaningMatchText: item.meaningMatchText ?? (item.translatedTerm ? item.translatedTerm : null),
    translatedTerm: item.translatedTerm || null,
    matchedPart: item.matchedPart ?? null,
    ...(typeof item.meaningSimilarity === 'number' ? { meaningSimilarity: item.meaningSimilarity } : {}),
    furtherMatches: further.length > 0 ? further : null,
    ...(item.isBelowCut === true ? { isBelowCut: true } : {}),
  };
};

/** A hit of a connected drive: found by the provider's search (no rank class, no passage), its folders from its path. */
export const externalDriveFileSearchHitOf = (item: DriveExternalItem, place: DriveExternalSpaceListItem): CloudDriveFileSearchHit => {
  const folder = externalDriveHitFolderOf(item.agentPath);
  return {
    file: externalDriveFileViewOf(item, place.rootNodeId),
    areaKey: place.id,
    areaName: place.external.rootName || driveSpaceNameOf(place),
    folderNames: folder === '' ? [] : folder.split(' / '),
    folderParam: folderParamOf(item.parentNodeId, place.rootNodeId),
  };
};

/** The reader's time zone (the periods' days and time words); undefined where the browser does not name one. */
export const readerTimeZoneOf = (): string | undefined => {
  try {
    return Intl.DateTimeFormat().resolvedOptions().timeZone || undefined;
  } catch {
    return undefined;
  }
};

/**
 * The understanding parameters of every search of ours: recognised filters (minus those declined), auto-correction,
 * the other places' counts, facets and the reader's time zone.
 */
export const driveSearchUnderstandingOf = (request: CloudDriveFileSearchRequest, timeZone: string | undefined = readerTimeZoneOf()) => ({
  ...(request.literalQuery ? { literalQuery: true } : { recognizeFilters: true }),
  ...(request.declinedRecognizedFilters && request.declinedRecognizedFilters.length > 0 ? { declinedRecognizedFilters: request.declinedRecognizedFilters.join(',') } : {}),
  autoCorrect: !request.literalQuery,
  placeCounts: true,
  facets: true,
  ...(timeZone ? { timeZone } : {}),
});

/** A request with no words but a type or a time filter: the files of the filters, newest first (every place, `query=`). */
export const hasOnlyFilters = (request: CloudDriveFileSearchRequest): boolean =>
  request.q.trim() === '' &&
  (request.families.length > 0 || Boolean(request.changedFrom) || Boolean(request.changedTo) || Object.keys(driveFileSearchFilterArgsOf(request)).length > 0);

/** The search of the folder place (`inFolderId`; the root = the whole space) or the area place, ranked by the service. */
export const driveFileSearchArgOf = (
  request: CloudDriveFileSearchRequest,
  rootNodeId: number | null | undefined,
  limit: number,
  timeZone: string | undefined = readerTimeZoneOf()
): DriveSearchArg | null => {
  const q = request.q.trim();
  const driveSpaceId = Number(request.areaKey);
  if ((q === '' && !hasOnlyFilters(request)) || request.areaKey === null || !Number.isFinite(driveSpaceId) || driveSpaceId <= 0) return null;
  const folderNodeId = request.place === 'folder' && request.folderId !== null && request.folderId !== 'root' ? Number(request.folderId) : null;
  return {
    driveSpaceId,
    query: q,
    inContent: true,
    ...(folderNodeId !== null && Number.isFinite(folderNodeId) && folderNodeId !== rootNodeId ? { inFolderId: folderNodeId } : {}),
    ...(driveFamiliesOf(request.families) ? { families: driveFamiliesOf(request.families) } : {}),
    ...(request.changedFrom ? { updatedFrom: request.changedFrom } : {}),
    ...(request.changedTo ? { updatedTo: request.changedTo } : {}),
    ...(request.includeBelowCut ? { includeBelowCut: true } : {}),
    ...driveSpaceSearchFilterArgsOf(request),
    ...driveSearchUnderstandingOf(request, timeZone),
    limit,
    includeSystem: false,
  };
};

/** The further filters in the names of one space's search (`origins` as a list) */
const driveSpaceSearchFilterArgsOf = (request: CloudDriveFileSearchRequest): Pick<DriveSearchArg, 'uploadedBy' | 'createdByMe' | 'createdFrom' | 'createdTo' | 'origins'> => {
  const { origin, ...args } = driveFileSearchFilterArgsOf(request);
  return { ...args, ...(origin ? { origins: origin.split(',') as DriveSearchArg['origins'] } : {}) };
};

/** The families that are kinds too (`DriveSearchRequest::KINDS`): a connected drive applies these. */
const FAMILIES_THAT_ARE_KINDS: readonly string[] = ['PDF', 'DOCUMENT', 'SPREADSHEET', 'PRESENTATION', 'IMAGE', 'TEXT'];

/**
 * The kind a drive service before 3.15.0 filters a family by (it knows only `kinds` across areas): the family itself
 * where it is a kind, TEXT for CODE (the kind TEXT takes the families TEXT and CODE), FILE (every file) for the rest.
 * A drive service from 3.15.0 reads `families` and leaves these kinds aside.
 */
export const driveKindOfFamily = (family: string): string =>
  FAMILIES_THAT_ARE_KINDS.includes(family) ? family : family === 'CODE' ? 'TEXT' : 'FILE';

/** The search of every area of ours (`GET /search`, one request for all of them). */
export const driveCrossSpaceFileSearchArgOf = (
  request: CloudDriveFileSearchRequest,
  ownSpaceIds: readonly number[],
  limit: number,
  timeZone: string | undefined = readerTimeZoneOf()
): DriveCrossSpaceSearchArg | null => {
  const q = request.q.trim();
  const spaceIds = driveCrossSpaceIdsOf(request, ownSpaceIds);
  if ((q === '' && !hasOnlyFilters(request)) || spaceIds.length === 0) return null;
  const families = driveFamiliesOf(request.families);
  return {
    query: q,
    spaceIds: spaceIds.join(','),
    ...driveFileSearchFilterArgsOf(request),
    inContent: true,
    // families for a drive service from 3.15.0, the nearest kinds for an older one (an unknown kind answers 400)
    ...(families ? { families, kinds: [...new Set(families.map(driveKindOfFamily))].join(',') } : {}),
    ...(request.changedFrom ? { changedSince: request.changedFrom } : {}),
    ...(request.changedTo ? { changedUntil: request.changedTo } : {}),
    ...(request.includeBelowCut ? { includeBelowCut: true } : {}),
    ...driveSearchUnderstandingOf(request, timeZone),
    limit,
    includeSystem: false,
  };
};

/** The search of one connected drive (the provider's search inside the released folder). */
export const externalDriveFileSearchArgOf = (request: CloudDriveFileSearchRequest, driveSpaceId: number, limit: number): DriveExternalSearchArg | null => {
  const q = request.q.trim();
  // a filter without words is asked too (`query=`; a host from 2.13.1 lists the files of the filters)
  if (q === '' && !hasOnlyFilters(request)) return null;
  const families = driveFamiliesOf(request.families) ?? [];
  // as the host does: the families that are kinds go as kinds, the others as families (no provider applies them: the
  // answer names them in `unsupportedFilters`; a host before 2.14.0 ignores them)
  const kinds = families.filter(family => FAMILIES_THAT_ARE_KINDS.includes(family));
  const otherFamilies = families.filter(family => !FAMILIES_THAT_ARE_KINDS.includes(family));
  return {
    driveSpaceId,
    query: q,
    limit,
    ...(kinds.length > 0 ? { kinds: kinds.join(',') } : {}),
    ...(otherFamilies.length > 0 ? { families: otherFamilies } : {}),
    ...(request.changedFrom ? { changedSince: request.changedFrom } : {}),
    ...(request.changedTo ? { changedUntil: request.changedTo } : {}),
    // the created window goes to the provider; uploader and origin are no facts of its drive (named, never sent)
    ...(request.createdFrom ? { createdFrom: request.createdFrom } : {}),
    ...(request.createdTo ? { createdTo: request.createdTo } : {}),
  };
};

/**
 * The answer fields of a place beside its hits: the hits above the cut as the tab's count (only when the answer is
 * complete; with a next page the total is unknown), the weaker hits, and the reserved fields where the service sends
 * them (a null field hides its counter, chip or line).
 */
export const driveFileSearchAnswerOf = (
  answer: DriveNodesResponse | DriveCrossSpaceSearchResponse | undefined,
  hits: readonly CloudDriveFileSearchHit[]
): Pick<
  CloudDriveFileSearchPlaceResult,
  | 'count'
  | 'belowCutCount'
  | 'hasMore'
  | 'didYouMean'
  | 'recognizedFilters'
  | 'familyCounts'
  | 'periodCounts'
  | 'unreadable'
  | 'correctedQuery'
  | 'isMeaningUncertain'
  | 'originalQueryHadNoHits'
  | 'orderedBy'
  | 'bestMeaningSimilarity'
  | 'meaningSimilarityAtRank5'
> => {
  const hasMore = Boolean(answer?.nextContinuation);
  // a stage the service skipped under load (`skippedStages`) leaves its counts out: never zeros, never stale numbers
  const facetsSkipped = driveSearchSkipped(answer, 'FACETS');
  const placeCountsSkipped = driveSearchSkipped(answer, 'PLACE_COUNTS');
  const familyCounts: Record<string, number> = {};
  for (const facet of facetsSkipped ? [] : (answer?.facets?.families?.elements ?? [])) {
    if (typeof facet.value === 'string' && facet.value !== '' && Number.isFinite(facet.count)) familyCounts[facet.value] = facet.count;
  }
  const periodCounts: Partial<Record<CloudDriveFileSearchPeriod, number>> = {};
  const recentPeriods = facetsSkipped ? [] : (answer?.facets?.recentPeriods?.elements ?? []);
  for (const [period, value] of Object.entries(DRIVE_SEARCH_PERIODS_BY_FILE_SEARCH_PERIOD) as [CloudDriveFileSearchPeriod, string][]) {
    const facet = recentPeriods.find(candidate => candidate.value === value);
    if (facet && Number.isFinite(facet.count)) periodCounts[period] = facet.count;
  }
  const recognized = (answer?.recognizedFilters?.elements ?? []).filter(filter => filter.filterName !== '' && filter.queryText !== '');
  const unreadableFiles = answer?.unreadableFiles;
  const unreadable = unreadableFiles?.totalCount ?? answer?.unreadableFileCount;
  // the place's own count from the service when it counted it (a page with more hits than shown); else the hits above the cut
  const ownPlaceKind = answer?.scope?.kind;
  const ownPlaceCount = placeCountsSkipped
    ? undefined
    : (answer?.placeCounts?.elements ?? []).find(placeCount => placeCount.kind === ownPlaceKind && typeof placeCount.count === 'number' && placeCount.isAtLeast !== true);
  return {
    count: typeof ownPlaceCount?.count === 'number' ? ownPlaceCount.count : hasMore ? null : hits.filter(hit => hit.isBelowCut !== true).length,
    belowCutCount: answer?.isQualityCutApplied === true && typeof answer.belowCutCount === 'number' ? answer.belowCutCount : null,
    hasMore,
    didYouMean: answer?.didYouMean || null,
    recognizedFilters: recognized.length > 0 ? recognized.map(({ filterName, value, queryText }) => ({ filterName, value, queryText })) : null,
    familyCounts: Object.keys(familyCounts).length > 0 ? familyCounts : null,
    periodCounts: Object.keys(periodCounts).length > 0 ? periodCounts : null,
    unreadable:
      typeof unreadable === 'number' && unreadable > 0
        ? { total: unreadable, ...(unreadableFiles ? { scannedPdfs: unreadableFiles.scannedPdfCount, picturesWithoutDescription: unreadableFiles.pictureWithoutDescriptionCount } : {}) }
        : null,
    correctedQuery: answer?.correctedQuery || null,
    isMeaningUncertain: answer?.isMeaningUncertain === true,
    originalQueryHadNoHits: answer?.originalQueryHadNoHits ?? null,
    orderedBy: answer?.orderedBy ?? null,
    bestMeaningSimilarity: answer?.bestMeaningSimilarity ?? null,
    meaningSimilarityAtRank5: answer?.meaningSimilarityAtRank5 ?? null,
  };
};

/** Whether the service skipped a stage of this answer under load (`skippedStages`: PLACE_COUNTS, FACETS, MEANING, …). */
export const driveSearchSkipped = (answer: Pick<DriveNodesResponse, 'skippedStages'> | Pick<DriveCrossSpaceSearchResponse, 'skippedStages'> | undefined, stage: string): boolean =>
  Array.isArray(answer?.skippedStages) && answer.skippedStages.includes(stage);

/**
 * Whether an answer left out counts the screen shows (the other places' counts, the type and period counts): the
 * screen asks them once more on their own (`driveFileSearchCountsArgOf`).
 */
export const driveSearchSkippedCounts = (answer: Pick<DriveNodesResponse, 'skippedStages'> | Pick<DriveCrossSpaceSearchResponse, 'skippedStages'> | undefined): boolean =>
  driveSearchSkipped(answer, 'PLACE_COUNTS') || driveSearchSkipped(answer, 'FACETS');

/** The quiet second request for the counts an answer skipped: the same search, one hit, counts and facets only. */
export const driveFileSearchCountsArgOf = (arg: DriveSearchArg): DriveSearchArg => ({ ...arg, limit: 1, includeBelowCut: false });

/** The counts of a counts-only answer laid over the list's answer (the list's hits and fields stay). */
export const driveFileSearchCountsOverlayOf = <Answer extends DriveNodesResponse | DriveCrossSpaceSearchResponse>(answer: Answer | undefined, counts: Answer | undefined): Answer | undefined => {
  if (!answer || !counts || !driveSearchSkippedCounts(answer)) return answer;
  const stillSkipped = (answer.skippedStages ?? []).filter(stage => (stage === 'PLACE_COUNTS' || stage === 'FACETS') && driveSearchSkipped(counts, stage));
  return {
    ...answer,
    ...(driveSearchSkipped(answer, 'PLACE_COUNTS') && !driveSearchSkipped(counts, 'PLACE_COUNTS') ? { placeCounts: counts.placeCounts } : {}),
    ...(driveSearchSkipped(answer, 'FACETS') && !driveSearchSkipped(counts, 'FACETS') ? { facets: counts.facets } : {}),
    skippedStages: [...(answer.skippedStages ?? []).filter(stage => stage !== 'PLACE_COUNTS' && stage !== 'FACETS'), ...stillSkipped],
  };
};

/**
 * The counts of the other places of our drive (`placeCounts`: folder, area, all areas) as answers without hits, so the
 * tabs show their counters before they are opened; the place of the list itself and unknown counts are left out.
 */
export const driveFileSearchOtherPlacesOf = (
  answer: DriveNodesResponse | DriveCrossSpaceSearchResponse | undefined,
  listPlace: CloudDriveFileSearchPlace
): Partial<Record<CloudDriveFileSearchPlace, CloudDriveFileSearchPlaceResult>> => {
  const places: Partial<Record<CloudDriveFileSearchPlace, CloudDriveFileSearchPlaceResult>> = {};
  if (driveSearchSkipped(answer, 'PLACE_COUNTS')) return places;
  for (const placeCount of answer?.placeCounts?.elements ?? []) {
    const place = DRIVE_SEARCH_PLACES_BY_SCOPE_KIND[placeCount.kind];
    if (!place || place === listPlace || typeof placeCount.count !== 'number') continue;
    places[place] = { status: 'done', hits: [], count: placeCount.count, ...(placeCount.isAtLeast === true ? { countIsAtLeast: true } : {}) };
  }
  return places;
};

const changedOf = (hit: CloudDriveFileSearchHit): string => hit.file.updatedAt ?? hit.file.createdAt ?? '';

/**
 * The hits in the reader's order: `best` keeps the service's order; `changed` (newest first), `name` and `size`
 * (largest first) order the loaded hits in the browser. Hits below the cut stay after the others.
 */
export const sortCloudDriveFileSearchHits = (hits: readonly CloudDriveFileSearchHit[], sort: string): CloudDriveFileSearchHit[] => {
  if (sort !== 'changed' && sort !== 'name' && sort !== 'size') return [...hits];
  const compare = (a: CloudDriveFileSearchHit, b: CloudDriveFileSearchHit): number => {
    if (sort === 'changed') return changedOf(b).localeCompare(changedOf(a));
    if (sort === 'size') return (b.file.sizeBytes ?? 0) - (a.file.sizeBytes ?? 0);
    return a.file.name.localeCompare(b.file.name, undefined, { sensitivity: 'base', numeric: true });
  };
  return [...hits.filter(hit => hit.isBelowCut !== true).sort(compare), ...hits.filter(hit => hit.isBelowCut === true).sort(compare)];
};
