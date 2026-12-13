// The drive's list payloads (mgamadeus/ddd-clouddrive ≥ 0.1.0-rc.10) as the view models of `./files`. Pure: no React,
// no request; the adapter hook (`useCloudDriveFileAdapter`) and the tests use them.
import { m, translateText } from '@mgamadeus/ddd-admin-ui/i18n';
import type { FileListOrder, FileListQuery, FileLocationMiss, FileLocationResolution, FileUploaderView } from '@mgamadeus/ddd-admin-ui/files';
import type { FileVersionTrashRefusal } from '@mgamadeus/ddd-admin-ui/files';
import {
  type FileAreaRefView,
  type FileAreaUsagePart,
  type FileAreaView,
  type FileEventView,
  type FileFamily,
  type FileScanStatus,
  type FileVersionSystemNote,
  type FileVersionView,
  type FileView,
  type FolderView,
  fileFamilyOfContentType,
  fileFamilyOfExtension,
} from '@mgamadeus/ddd-admin-ui/files';
import type {
  DriveChangeEventListItem,
  DriveChildrenArg,
  DriveSearchArg,
  DriveFamilyCountsArg,
  DriveFileFamily,
  DriveFileVersionListItem,
  DriveLocationNotFoundBody,
  DriveLocationResolveResponse,
  DriveNodeBulkResult,
  DriveNodeBulkSkip,
  DriveNodeListItem,
  DriveScanStatus,
  DriveSpaceListItem,
  DriveUploader,
} from '../types.ts';
import { DRIVE_COPY_SOURCE_EXTERNAL, driveCopyChipLabelOf } from './driveCopyOrigin.ts';
import { driveSpaceAreaKeyOf } from './driveSpaceOffers.ts';

/** The page size of a growing list; each "more" asks for one page more, up to `DRIVE_LIST_MAX_LIMIT`. */
export const DRIVE_LIST_PAGE_SIZE = 100;

/** The largest `limit` the drive answers in one call. */
export const DRIVE_LIST_MAX_LIMIT = 1000;

/** The most calls one "empty trash" makes (each removes one batch of the server). */
export const DRIVE_EMPTY_TRASH_MAX_CALLS = 200;

const DRIVE_FAMILIES: readonly DriveFileFamily[] = ['PDF', 'SPREADSHEET', 'DOCUMENT', 'PRESENTATION', 'CODE', 'TEXT', 'IMAGE', 'VECTOR', 'VIDEO', 'AUDIO', 'ARCHIVE', 'OTHER'];
const isDriveFamily = (value: string): value is DriveFileFamily => (DRIVE_FAMILIES as readonly string[]).includes(value);

/** The labels of the drive's own event types the file manager does not know. */
export const DRIVE_EVENT_LABELS: Readonly<Record<string, string>> = {
  READ_BY_AGENT: m('Read by the agent'),
  VIEWED: m('Viewed', { context: 'file-event' }),
  DOWNLOADED: m('Downloaded', { context: 'file-event' }),
};

/** The scan state the file manager shows: `PURGING` (the content is being removed) reads as not available. */
export const driveScanStatusOf = (scanStatus: DriveScanStatus | null | undefined): FileScanStatus => {
  switch (scanStatus) {
    case 'CLEAN':
    case 'PENDING':
    case 'UPLOADING':
    case 'INFECTED':
    case 'BLOCKED':
    case 'FAILED':
      return scanStatus;
    case 'PURGING':
      return 'FAILED';
    default:
      return 'PENDING';
  }
};

/** The family of a drive item: the server's family, else from the extension, else from the content type. */
export const driveFamilyOf = (item: Pick<DriveNodeListItem, 'family' | 'extension' | 'contentType' | 'name'>): FileFamily => {
  if (item.family && (DRIVE_FAMILIES as readonly string[]).includes(item.family)) return item.family;
  const extension = (item.extension ?? '') || extensionOfName(item.name);
  const byExtension = fileFamilyOfExtension(extension);
  if (byExtension !== 'OTHER') return byExtension;
  return fileFamilyOfContentType(item.contentType) ?? 'OTHER';
};

const extensionOfName = (name: string): string => {
  const dot = name.lastIndexOf('.');
  return dot > 0 && dot < name.length - 1 ? name.slice(dot + 1).toLowerCase() : '';
};

/** The folder a node sits in as the file manager names it: the space's root is `null`. */
export const driveFolderIdOf = (parentNodeId: number | null | undefined, rootNodeId: number | null | undefined): number | null =>
  parentNodeId === null || parentNodeId === undefined || parentNodeId === rootNodeId ? null : parentNodeId;

/** The drive's reason code of a version above the size limit of the malware check (stored and locked). */
export const DRIVE_SCAN_LIMIT_REASON_CODE = 'SCAN_TOO_LARGE';

/** The start of the drive's readable reason of a version above the scan limit (a service that sends no code). */
export const DRIVE_SCAN_LIMIT_REASON_PREFIX = 'scan limit: ';

/** Why the newest version is not current, typed, and the scan limit it was above: what the file manager shows of it. */
export interface DriveNewestVersionReason {
  newestVersionReasonCode: string | null;
  newestVersionScanLimitBytes: number | null;
}

/**
 * The typed reason of the newest version: the service's code and limit when it sends them; otherwise read from the
 * readable reason of a version above the scan limit (`scan limit: … (limit <n> bytes, …)`); null codes otherwise.
 */
export const driveNewestVersionReasonOf = (
  item: Pick<DriveNodeListItem, 'latestVersionStateReason' | 'latestVersionStateReasonCode' | 'latestVersionScanLimitBytes'>
): DriveNewestVersionReason => {
  const readableReason = item.latestVersionStateReason ?? '';
  const isScanLimitReason = readableReason.startsWith(DRIVE_SCAN_LIMIT_REASON_PREFIX);
  const reasonCode = item.latestVersionStateReasonCode ?? (isScanLimitReason ? DRIVE_SCAN_LIMIT_REASON_CODE : null);
  const limitOfReason = isScanLimitReason ? /\blimit (\d+) bytes\b/.exec(readableReason) : null;
  const scanLimitBytes = item.latestVersionScanLimitBytes ?? (limitOfReason ? Number(limitOfReason[1]) : null);
  return {
    newestVersionReasonCode: reasonCode,
    newestVersionScanLimitBytes: reasonCode === DRIVE_SCAN_LIMIT_REASON_CODE && scanLimitBytes !== null && scanLimitBytes > 0 ? scanLimitBytes : null,
  };
};

/**
 * The long edges in pixels of the previews the drive server makes by default (`derivatives.kinds` of
 * ddd-clouddrive-server): THUMBNAIL 320, TILE 960. A picture smaller than an edge keeps its size (never enlarged).
 */
export const DRIVE_PREVIEW_LONG_EDGES = { THUMBNAIL: 320, TILE: 960 } as const;

/** One size of a tile picture as `FileView.tileSources` of @mgamadeus/ddd-admin-ui takes it. */
export interface DriveTileSource {
  url: string;
  width: number;
  height: number;
}

/**
 * The sizes of a picture's tile for the grid's `srcset` (`FileView.tileSources`): its THUMBNAIL and its TILE preview
 * with their pixel sizes, from the aspect of `previewWidth` x `previewHeight` and {@link DRIVE_PREVIEW_LONG_EDGES}.
 * Only when the previews are READY with both kinds: `thumbnailUrl` is then the THUMBNAIL preview, never the original.
 * Null otherwise (the tile draws `tileUrl` alone).
 */
export const driveTileSourcesOf = (
  item: Pick<DriveNodeListItem, 'thumbnailUrl' | 'tileUrl' | 'previewState' | 'previewKinds' | 'previewWidth' | 'previewHeight'>
): DriveTileSource[] | null => {
  const { thumbnailUrl, tileUrl, previewWidth, previewHeight } = item;
  const previewKinds = item.previewKinds ?? [];
  if (item.previewState !== 'READY' || !thumbnailUrl || !tileUrl || !previewKinds.includes('THUMBNAIL') || !previewKinds.includes('TILE')) return null;
  if (!previewWidth || !previewHeight || previewWidth <= 0 || previewHeight <= 0) return null;
  const sizeOf = (url: string, longEdge: number): DriveTileSource => {
    const scale = Math.min(1, longEdge / Math.max(previewWidth, previewHeight));
    return { url, width: Math.max(1, Math.round(previewWidth * scale)), height: Math.max(1, Math.round(previewHeight * scale)) };
  };
  return [sizeOf(thumbnailUrl, DRIVE_PREVIEW_LONG_EDGES.THUMBNAIL), sizeOf(tileUrl, DRIVE_PREVIEW_LONG_EDGES.TILE)];
};

const tileSourcesFieldOf = (tileSources: DriveTileSource[] | null): { tileSources?: DriveTileSource[] } => (tileSources ? { tileSources } : {});

/** A file of the drive as a `FileView` (trash facts included when present; a trashed folder is marked `isFolder`). */
export const driveFileViewOf = (item: DriveNodeListItem, rootNodeId: number | null | undefined): FileView => ({
  id: item.id,
  areaKey: item.driveSpaceId,
  folderId: driveFolderIdOf(item.parentNodeId, rootNodeId),
  name: item.name,
  extension: (item.extension ?? '') || extensionOfName(item.name),
  family: driveFamilyOf(item),
  mimeType: item.contentType ?? null,
  sizeBytes: item.sizeBytes ?? 0,
  contentVersion: item.versionNumber ?? null,
  description: item.description ?? null,
  scanStatus: item.scanStatus ? driveScanStatusOf(item.scanStatus) : 'UPLOADING',
  hasPendingVersion: item.hasPendingVersion === true,
  newestVersionStatus: item.latestVersionScanStatus ? driveScanStatusOf(item.latestVersionScanStatus) : null,
  newestVersionNumber: item.latestVersionNumber ?? null,
  newestVersionReason: item.latestVersionStateReason ?? null,
  // spread: the fields of @mgamadeus/ddd-admin-ui 0.18; an older file manager ignores them
  ...driveNewestVersionReasonOf(item),
  hasWorkingCopyChanges: item.hasWorkingCopyChanges === true,
  thumbnailUrl: item.thumbnailUrl ?? null,
  // the service's pictures of a picture (@mgamadeus/ddd-admin-ui with tileUrl / previewUrl; an older file manager ignores them)
  ...(item.tileUrl ? { tileUrl: item.tileUrl } : {}),
  // the sizes of the tile picture for srcset (@mgamadeus/ddd-admin-ui with tileSources; an older file manager ignores them)
  ...tileSourcesFieldOf(driveTileSourcesOf(item)),
  ...(item.previewUrl ? { previewUrl: item.previewUrl } : {}),
  ...(item.hasPdfRendition === true ? { hasPdfRendition: true } : {}),
  ...(item.hasSanitizedImage === true ? { hasSanitizedImage: true } : {}),
  // the first lines of a text file for its tile (@mgamadeus/ddd-admin-ui with previewExcerpt; an older file manager ignores it)
  ...(item.previewExcerpt ? { previewExcerpt: item.previewExcerpt } : {}),
  uploadedBy: item.createdByName ?? null,
  uploadedOnBehalfOf: item.createdOnBehalfOfName ?? null,
  createdAt: item.createdAt ?? null,
  updatedAt: item.updatedAt ?? null,
  deletedAt: item.trashedAt ?? null,
  deletedBy: item.trashedByName ?? null,
  purgeAfter: item.purgeAfter ?? null,
  ...(item.nodeType === 'FOLDER' ? { isFolder: true } : {}),
  ...(item.copySourceName === DRIVE_COPY_SOURCE_EXTERNAL ? { originLabel: driveCopyChipLabelOf(item.copySourceName, item.copyProvider, translateText) } : {}),
});

/** The folders of a space as the tree reads them: the root itself is left out, its children hang at `null`. */
export const driveFolderViewsOf = (items: readonly DriveNodeListItem[], rootNodeId: number | null | undefined): FolderView[] =>
  items
    .filter(item => item.nodeType === 'FOLDER' && item.parentNodeId !== null && item.parentNodeId !== undefined && item.id !== rootNodeId)
    .map(item => ({
      id: item.id,
      areaKey: item.driveSpaceId,
      parentId: driveFolderIdOf(item.parentNodeId, rootNodeId),
      name: item.name,
      entryCount: item.childCount ?? null,
      createdBy: item.createdByName ?? null,
      createdOnBehalfOf: item.createdOnBehalfOfName ?? null,
      createdAt: item.createdAt ?? null,
      updatedAt: item.updatedAt ?? null,
    }));

/** The drive's note codes as the file manager names them (a move between spaces is a move from another area). */
const DRIVE_VERSION_NOTE_CODES: Readonly<Record<string, string>> = {
  RESTORED_FROM_VERSION: 'RESTORED_FROM_VERSION',
  TRANSFERRED_FROM_SPACE: 'MOVED_FROM_AREA',
  COPIED_FROM_PATH: 'COPIED_FROM_PATH',
};

/** A version's system note; null for free text or a code this package does not know (then `comment` is drawn). */
export const driveVersionNoteOf = (item: DriveFileVersionListItem): FileVersionSystemNote | null => {
  const code = item.commentCode ? DRIVE_VERSION_NOTE_CODES[item.commentCode] : undefined;
  if (!code) return null;
  return {
    code,
    versionNumber: item.commentParameters?.versionNumber ?? null,
    sourceAreaName: item.commentParameters?.sourceSpaceDisplayName ?? null,
    sourcePath: item.commentParameters?.sourcePath ?? null,
  };
};

/** A version of a file as the drawer lists it. */
export const driveVersionViewOf = (item: DriveFileVersionListItem): FileVersionView => ({
  id: item.id,
  versionNumber: item.versionNumber,
  sizeBytes: item.sizeBytes ?? 0,
  scanStatus: driveScanStatusOf(item.scanStatus),
  scanResultDetail: item.scanDetail ?? null,
  isCurrent: item.isCurrent,
  uploadedBy: item.authorName ?? null,
  uploadedOnBehalfOf: item.onBehalfOfName ?? null,
  createdAt: item.createdAt ?? null,
  comment: item.comment ?? null,
  systemNote: driveVersionNoteOf(item),
  canTrash: item.isTrashable ?? null,
  trashRefusal: item.trashRefusalCode ? (DRIVE_VERSION_TRASH_REFUSALS[item.trashRefusalCode] ?? null) : null,
});

/** The drive's codes why a version cannot go to the trash on its own, as the file manager names them. */
const DRIVE_VERSION_TRASH_REFUSALS: Readonly<Record<string, FileVersionTrashRefusal>> = {
  VERSION_IS_CURRENT: 'current',
  VERSION_IS_LATEST: 'latest',
  // newer than the shown version, still in its scan: it becomes the current one next, like the newest
  VERSION_IS_PENDING: 'latest',
  NO_WRITE_RIGHT: 'noRight',
  NODE_LOCKED_BY_TRANSFER: 'locked',
};

/** A change of a node as the drawer's activity lists it; a move or rename shows `old path → new path`. */
export const driveEventViewOf = (item: DriveChangeEventListItem): FileEventView => ({
  id: item.eventSource ? `${item.eventSource}-${item.id}` : item.id,
  type: item.eventType,
  occurredAt: item.occurredAt ?? null,
  actor: item.actorName ?? null,
  impersonatedBy: item.onBehalfOfName ?? null,
  detail: item.previousPath && item.path && item.previousPath !== item.path ? `${item.previousPath} → ${item.path}` : (item.detail ?? null),
  audience: item.audience ?? null,
  variant: item.contentVariant ?? null,
  clientIp: item.clientIp ?? null,
});

/**
 * Where a resolve answer leads, for the file manager: the space, the folder to open (a file's folder; `null` = the
 * root), the file whose details open, and the path with a leading slash.
 */
export const driveLocationResolutionOf = (response: DriveLocationResolveResponse): FileLocationResolution => {
  const item = response.item ?? null;
  const rootNodeId = response.ancestors?.elements?.[0]?.id ?? (item && (item.parentNodeId === null || item.parentNodeId === undefined) ? item.id : null);
  const isFile = item !== null && item.nodeType === 'FILE';
  const folderId = item === null ? null : isFile ? driveFolderIdOf(item.parentNodeId, rootNodeId) : item.id === rootNodeId ? null : item.id;
  return {
    found: true,
    areaKey: response.driveSpaceId,
    folderId,
    fileId: isFile && item ? item.id : null,
    path: `/${response.path.replace(/^\/+/, '')}`,
  };
};

/** The miss of a resolve request (its 404 body), for the path bar's message. */
export const driveLocationMissOf = (error: unknown): FileLocationMiss | null => {
  const failure = error as { status?: unknown; data?: DriveLocationNotFoundBody } | null;
  if (!failure || failure.status !== 404) return null;
  const body = failure.data ?? {};
  const deepest = body.deepestFolder ?? null;
  return {
    found: false,
    deepestFolderPath: deepest ? (deepest.parentNodeId === null || deepest.parentNodeId === undefined ? '/' : deepest.name) : null,
    missingSegment: body.missingSegment ?? null,
    message: body.error ?? null,
  };
};

/** The labels of the usage split of a space (the quota pill's tooltip). */
export const DRIVE_USAGE_PART_LABELS = {
  currentVersionBytes: m('Current versions'),
  olderVersionBytes: m('Older versions'),
  trashedBytes: m('Trash', { context: 'drive-usage' }),
  pendingBytes: m('Uploads being checked'),
} as const;

/** The usage split of a space when the server sends it (ddd-clouddrive ≥ rc.12), translated; `null` otherwise. */
export const driveUsagePartsOf = (quota: DriveSpaceListItem['quota']): FileAreaUsagePart[] | null => {
  const parts: FileAreaUsagePart[] = [];
  for (const key of Object.keys(DRIVE_USAGE_PART_LABELS) as (keyof typeof DRIVE_USAGE_PART_LABELS)[]) {
    const bytes = quota[key];
    if (typeof bytes === 'number') parts.push({ label: translateText(DRIVE_USAGE_PART_LABELS[key], key === 'trashedBytes' ? { context: 'drive-usage' } : {}), bytes });
  }
  return parts.length > 0 ? parts : null;
};

/** The quota that applies (`effectiveQuotaBytes`, else `quotaBytes`); `null` = no limit. */
export const effectiveQuotaOf = (quota: DriveSpaceListItem['quota']): number | null => {
  const quotaBytes = quota.effectiveQuotaBytes ?? quota.quotaBytes;
  return typeof quotaBytes === 'number' && quotaBytes > 0 ? quotaBytes : null;
};

/** A space as the file manager's area facts. */
export const driveAreaViewOf = (item: DriveSpaceListItem): FileAreaView => ({
  areaKey: item.id,
  isEnabled: true,
  quotaBytes: effectiveQuotaOf(item.quota),
  usedBytes: item.quota.usedBytes,
  maxFileSizeBytes: item.quota.maxFileSizeBytes > 0 ? item.quota.maxFileSizeBytes : null,
  trashRetentionDays: item.quota.trashRetentionDays > 0 ? item.quota.trashRetentionDays : null,
  fileCount: item.quota.fileCount,
  folderCount: item.quota.folderCount,
  usageParts: driveUsagePartsOf(item.quota),
});

/** A space as an entry of the area picker and the manager's `areas` (an offered space by `offer:<offerKey>`). */
export const driveAreaRefOf = (item: DriveSpaceListItem): FileAreaRefView => ({
  key: driveSpaceAreaKeyOf(item),
  name: item.displayName || item.title || `#${item.id}`,
  // `groupLabel` is the translated heading; `displayGroup` is an ordering code (`LIBRARY`), shown only without a label.
  groupLabel: item.groupLabel ?? item.displayGroup ?? null,
});

/** Every order the drive sorts by (folders first). */
export const DRIVE_ORDERS: readonly FileListOrder[] = ['name', 'created', 'updated', 'size', 'kind', 'extension', 'status', 'uploader'];

/**
 * The `children` request of a file manager query. A folder (or `'root'`) lists that folder; no folder, a name search
 * or a filter lists the whole space (`recursive`).
 */
export const driveChildrenArgOf = (query: FileListQuery, rootNodeId: number | null | undefined, limit: number): DriveChildrenArg => {
  const q = query.q?.trim() ?? '';
  // one folder; or (search, filters) the folder and below it (`recursive` with the folder), or the whole space
  const isFolderView = query.folderId !== undefined && q === '' && query.recursive !== true;
  const isSubtree = query.folderId !== undefined && query.recursive === true;
  const folderNodeId = query.folderId === undefined ? null : query.folderId === 'root' ? (rootNodeId ?? null) : Number(query.folderId);
  return {
    driveSpaceId: Number(query.areaKey),
    folderNodeId: isFolderView || isSubtree ? (folderNodeId ?? undefined) : undefined,
    recursive: isFolderView ? undefined : true,
    query: q === '' ? undefined : q,
    family: query.family && isDriveFamily(query.family) ? query.family : undefined,
    families: driveFamiliesOf(query.families),
    createdFrom: query.createdFrom || undefined,
    createdTo: query.createdTo || undefined,
    createdByMe: query.uploadedByMe ? true : undefined,
    updatedFrom: query.updatedFrom || undefined,
    updatedTo: query.updatedTo || undefined,
    uploadedBy: query.uploadedBy || undefined,
    orderBy: query.orderBy && DRIVE_ORDERS.includes(query.orderBy) ? query.orderBy : undefined,
    orderDirection: query.orderDirection,
    limit,
    includeSystem: false,
  };
};

/**
 * The search of a file manager query with words: names, words and meaning of the files (`inContent`), in the open
 * folder and every folder below it (`inFolderId`; the space's root or no folder = the whole space). The answer comes
 * ranked by the service (no `orderBy`); null without words (the list is a `children` request then).
 */
export const driveContentSearchArgOf = (query: FileListQuery, rootNodeId: number | null | undefined, limit: number): DriveSearchArg | null => {
  const q = query.q?.trim() ?? '';
  if (q === '') return null;
  const folderNodeId = query.folderId === undefined || query.folderId === 'root' ? null : Number(query.folderId);
  const childrenArg = driveChildrenArgOf(query, rootNodeId, limit);
  return {
    driveSpaceId: childrenArg.driveSpaceId,
    query: q,
    inContent: true,
    inFolderId: folderNodeId !== null && folderNodeId !== rootNodeId && Number.isFinite(folderNodeId) ? folderNodeId : undefined,
    family: childrenArg.family,
    families: childrenArg.families,
    createdFrom: childrenArg.createdFrom,
    createdTo: childrenArg.createdTo,
    createdByMe: childrenArg.createdByMe,
    updatedFrom: childrenArg.updatedFrom,
    updatedTo: childrenArg.updatedTo,
    uploadedBy: childrenArg.uploadedBy,
    limit,
    includeSystem: false,
  };
};

/**
 * `familyCounts` of a list query: the list's folder, search, dates and people as `children` reads them,
 * without the families, the order and the paging (the counts are those a type choice would list).
 */
export const driveFamilyCountsArgOf = (query: FileListQuery, rootNodeId: number | null | undefined): DriveFamilyCountsArg => {
  const { family: _family, families: _families, orderBy: _orderBy, orderDirection: _orderDirection, limit: _limit, cursor: _cursor, ...arg } = driveChildrenArgOf(
    query,
    rootNodeId,
    0
  );
  return arg;
};

/** The drive's families of a type filter (those it knows; each once). */
export const driveFamiliesOf = (families: readonly string[] | undefined): DriveFileFamily[] | undefined => {
  const known = [...new Set((families ?? []).filter(isDriveFamily))];
  return known.length > 0 ? known : undefined;
};

/** The server's default label of an uploader whose account no longer resolves (`DriveNodesService::LABEL_DELETED_UPLOADER`). */
export const DRIVE_DELETED_UPLOADER_LABEL = 'Deleted account';

/** The account principal keys (`account:<id>`) of the drive. */
const ACCOUNT_PRINCIPAL_KEY = /^account:\d+$/;

/**
 * The name of an uploader in the "Uploaded by" filter. An account whose name no longer resolves reads "Deleted account"
 * (translated) when the server sends its default label or no name (an older server); a host's own label stays
 * as it is; a principal key `account:<id>` is never shown.
 */
export const driveUploaderNameOf = (uploader: Pick<DriveUploader, 'principalKey' | 'name' | 'isDeletedAccount'>): string => {
  const name = (uploader.name ?? '').trim();
  const isAccount = ACCOUNT_PRINCIPAL_KEY.test(uploader.principalKey ?? '');
  if ((uploader.isDeletedAccount === true || isAccount) && (name === '' || name === DRIVE_DELETED_UPLOADER_LABEL)) {
    return translateText('Deleted account');
  }
  return name !== '' ? name : (uploader.principalKey ?? '');
};

/** The uploaders of an uploaders answer as the filter's options (the shared audience's, without a key, are left out). */
export const driveUploaderViewsOf = (uploaders: readonly DriveUploader[] | undefined): FileUploaderView[] =>
  (uploaders ?? []).flatMap(uploader =>
    uploader.principalKey ? [{ key: uploader.principalKey, name: driveUploaderNameOf(uploader), fileCount: uploader.fileCount }] : []
  );

/** The files of a list answer (folders, links and system nodes are left out). */
export const driveFileItemsOf = (items: readonly DriveNodeListItem[] | undefined): DriveNodeListItem[] =>
  (items ?? []).filter(item => item.nodeType === 'FILE' && item.isSystem !== true);

/** The next `limit` of a growing list, or `null` when the drive answers no more in one call. */
export const nextDriveListLimit = (limit: number): number | null => (limit >= DRIVE_LIST_MAX_LIMIT ? null : Math.min(DRIVE_LIST_MAX_LIMIT, limit + DRIVE_LIST_PAGE_SIZE));

/** What an "empty trash" removed over all its calls. */
export interface DriveEmptyTrashOutcome {
  calls: number;
  processedCount: number;
  fileCount: number;
  folderCount: number;
  /** The call limit was reached with more left (rare; the user empties again). */
  hasMore: boolean;
  /** What the calls left in the trash (e.g. `HOLDS_LIVE_NODE`), each node once. */
  skipped: DriveNodeBulkSkip[];
}

/** Empties a trash batch by batch: calls `emptyOnce` while the server answers `hasMore`, at most `maxCalls` times. */
export const emptyDriveTrashFully = async (
  emptyOnce: () => Promise<DriveNodeBulkResult>,
  maxCalls: number = DRIVE_EMPTY_TRASH_MAX_CALLS
): Promise<DriveEmptyTrashOutcome> => {
  const outcome: DriveEmptyTrashOutcome = { calls: 0, processedCount: 0, fileCount: 0, folderCount: 0, hasMore: false, skipped: [] };
  for (;;) {
    const result = await emptyOnce();
    outcome.calls += 1;
    outcome.processedCount += result.processedCount;
    outcome.fileCount += result.fileCount;
    outcome.folderCount += result.folderCount;
    outcome.hasMore = result.hasMore;
    for (const skip of result.skipped?.elements ?? []) {
      if (!outcome.skipped.some(known => known.driveNodeId === skip.driveNodeId)) outcome.skipped.push(skip);
    }
    if (!result.hasMore || result.processedCount === 0 || outcome.calls >= maxCalls) return outcome;
  }
};

/** One group of the space picker. */
export interface DriveSpaceGroup {
  /** `''` = spaces without a group. */
  label: string;
  areas: FileAreaRefView[];
}

/** Groups the spaces by `groupLabel` in the server's order (it sorts by group, then name): nothing is re-sorted. */
export const groupDriveSpaces = (areas: readonly FileAreaRefView[]): DriveSpaceGroup[] => {
  const groups = new Map<string, FileAreaRefView[]>();
  for (const area of areas) {
    const label = area.groupLabel ?? '';
    const group = groups.get(label);
    if (group) group.push(area);
    else groups.set(label, [area]);
  }
  return [...groups.entries()].map(([label, groupAreas]) => ({ label, areas: groupAreas }));
};

/** The group label shown beside a space's name; null when there is none or it only repeats the name (trimmed, case ignored). */
export function driveSpaceGroupLabelBesideNameOf(name: string | null | undefined, groupLabel: string | null | undefined): string | null {
  const trimmedGroupLabel = (groupLabel ?? '').trim();
  if (trimmedGroupLabel === '' || trimmedGroupLabel.toLocaleLowerCase() === (name ?? '').trim().toLocaleLowerCase()) {
    return null;
  }
  return trimmedGroupLabel;
}
