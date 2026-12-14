'use client';

// The file manager of `./files` on a connected drive (`CloudDriveExternalControllerTrait`: a drive of another
// provider, released through a connection of AgentConnections). Every item lives at the provider; the server keeps a
// mirror of what was listed.
import { Copy, ExternalLink } from 'lucide-react';
import { useEffect, useMemo, useRef, useState, useSyncExternalStore } from 'react';

import type {
  FileAreaKey,
  FileAreaView,
  FileDetailView,
  FileItemId,
  FileListQuery,
  FileListState,
  FileManagerActions,
  FileManagerAdapter,
  FileManagerCapabilities,
  FileQueryOptions,
  FileQueryState,
  FolderView,
} from '@mgamadeus/ddd-admin-ui/files';
import { m, translateText } from '@mgamadeus/ddd-admin-ui/i18n';
import { formatDateTime, notify, useConfirm } from '@mgamadeus/ddd-admin-ui/logic';
import type { ApiQueryHook } from '@mgamadeus/ddd-admin-ui/logic/pure';
import type { CloudDriveApi } from '../api.ts';
import { ExternalDriveCopyDialog, ExternalDriveOpenDialog } from './ExternalDriveDialogs.tsx';
import { externalDriveListFailureOf, externalDriveReasonCodeOf, isExternalDriveItemGone, isExternalDrivePlaceReason } from './externalDriveFailures.ts';
import { buildExternalDriveFileActions, type ExternalDriveFileActionTriggers } from './externalDriveActions.ts';
import type { ExternalContentCheckAnnouncer } from './externalDriveContent.ts';
import {
  EXTERNAL_DRIVE_SEARCH_PAGE_SIZE,
  type ExternalDriveItemFact,
  externalDriveAreaViewOf,
  externalDriveChildrenArgOf,
  externalDriveFileItemsOf,
  externalDriveFileDetailsOf,
  externalDriveFileViewOf,
  externalDriveFolderViewsOf,
  externalDriveProviderNameOf,
  EXTERNAL_DRIVE_TYPES_BY_FAMILY,
  externalDriveSearchArgOf,
  externalDriveSpaceRightsOf,
  externalItemsNameUnknownFolders,
  hasExternalDocumentView,
  isExternalDriveSearch,
  isExternalDriveSpace,
  rememberExternalDriveItems,
  safeExternalLinkOf,
} from './externalDriveMapping.ts';
import {
  advanceExternalDrivePathWalk,
  emptyExternalDrivePageChain,
  type ExternalDrivePage,
  type ExternalDrivePathWalk,
  externalDrivePageChainFor,
  externalDrivePagedItemsOf,
  externalDrivePathSegmentsOf,
  hasMoreExternalDrivePages,
  nextExternalDrivePageToken,
  startExternalDrivePathWalk,
  withExternalDrivePage,
  withExternalDrivePagesStopped,
  withExternalDrivePageWanted,
} from './externalDrivePaging.ts';
import type { DriveFileExportTarget, DriveFileTransferCapabilities } from './fileExportsContract.ts';
import type { DriveExternalChildrenResponse, DriveExternalItem, DriveExternalSearchResponse, DriveExternalSpaceListItem } from '../types.ts';

export interface UseExternalDriveFileAdapterOptions {
  /** `createCloudDriveApi(…)` of the host. */
  api: CloudDriveApi;
  /** The open connected drive (the id of its space). */
  spaceId: number;
  /**
   * The folder path the manager starts at (a deep link's `path`, display names: `/Reports/2026`). The folder list of
   * a connected drive holds only what was listed so far, so the adapter reads the folders along this path before it
   * hands out the list. Read when the adapter is created.
   */
  initialPath?: string | null;
  /** Shows a node of our drive in the drive screen (after "Copy to the drive"). It may change without a new adapter. */
  onOpenDriveNode?: (driveNodeId: number) => void;
  /** Whether a space is one of ours (no connected drive): the adapter asks nothing about it. */
  isOwnSpace?: (driveSpaceId: number) => boolean;
  /** A read said the place cannot be used (connection expired, paused, failed; root gone): read the places again. */
  onPlaceUnusable?: () => void;
}

/** What the adapter reads besides the api (it keeps its identity while the functions' answers change). */
export interface ExternalDriveFileAdapterContext {
  initialPath?: string | null;
  openDriveNode?: (driveNodeId: number) => void;
  /** Whether a space is one of ours (no connected drive): this adapter then asks nothing about it. */
  isOwnSpace?: (driveSpaceId: number) => boolean;
  /**
   * A read said the place cannot be used (`CONNECTION_EXPIRED`, `…_PAUSED`, `…_ERROR`, `ROOT_GONE`, also mid-call): the
   * screen reads the places again, so the place's lock takes the list's spot.
   */
  onPlaceUnusable?: () => void;
}

/**
 * The capabilities of a connected drive besides its copy targets (which `createExternalDriveFileAdapter` adds): no
 * trash of ours, no versions, no activity, no working copy, no links; filters: family and created range. Its files
 * count as released, so no check state is drawn.
 */
export const EXTERNAL_DRIVE_FILE_CAPABILITIES: FileManagerCapabilities = {
  malwareScan: { enabled: false },
  // the provider's search applies the family (as document types) and the created range, below the open folder
  filters: { family: true, created: true },
};

const EMPTY_LIST: FileListState = { items: [], isLoading: false, isFetchingMore: false, hasMore: false, loadMore: () => undefined, isError: false };
const FAILED_LIST: FileListState = { ...EMPTY_LIST, isError: true };
const NO_ITEMS: readonly DriveExternalItem[] = [];

const toSpaceId = (areaKey: FileAreaKey | null | undefined): number => {
  const spaceId = Number(areaKey);
  return Number.isInteger(spaceId) && spaceId > 0 ? spaceId : 0;
};

const childrenPageOf = (response: DriveExternalChildrenResponse): ExternalDrivePage => ({ items: response.items?.elements ?? NO_ITEMS, next: response.nextCursor || null });
const searchPageOf = (response: DriveExternalSearchResponse): ExternalDrivePage => ({ items: response.items?.elements ?? NO_ITEMS, next: response.nextContinuation || null });

/** A list read page by page. */
interface PagedList {
  items: readonly DriveExternalItem[];
  isLoading: boolean;
  isRefetching: boolean;
  isFetchingMore: boolean;
  hasMore: boolean;
  loadMore: () => void;
  isError: boolean;
  /** The failed first page's error (its `reasonCode` names why). */
  error: unknown;
  refetch: () => void;
}

/**
 * A list of a connected drive that grows page by page: the first page through one query (a write refetches it), each
 * further page with the token of the page before it (`argOf(token)`). A new first page or a write of the adapter
 * (`writes`) makes the tokens stale: the pages are read again, the rows shown stay until they are back.
 */
const usePagedList = <TArg, TResponse>(
  useQuery: ApiQueryHook<TArg, TResponse>,
  key: string,
  skip: boolean,
  writes: number,
  argOf: (token: string | null) => TArg,
  pageOf: (response: TResponse) => ExternalDrivePage
): PagedList => {
  const firstQuery = useQuery(argOf(null), { skip });
  const firstData = skip ? undefined : firstQuery.currentData;
  const firstPage = useMemo(() => (firstData === undefined ? undefined : pageOf(firstData)), [firstData, pageOf]);
  // biome-ignore lint/correctness/useExhaustiveDependencies: a new object per first page and per write is the point
  const stamp = useMemo(() => ({}), [firstData, writes]);
  const [storedChain, setStoredChain] = useState(() => emptyExternalDrivePageChain(key));
  const chain = useMemo(() => externalDrivePageChainFor(storedChain, key, stamp), [storedChain, key, stamp]);
  const owedToken = skip ? null : nextExternalDrivePageToken(firstPage, chain);
  // the page after a first page that is being read again would be asked with a token of the old one
  const token = firstQuery.isFetching ? null : owedToken;
  const moreQuery = useQuery(argOf(token), { skip: token === null });
  const moreData = token !== null && !moreQuery.isFetching ? moreQuery.currentData : undefined;
  const moreFailed = token !== null && !moreQuery.isFetching && moreQuery.isError;
  // biome-ignore lint/correctness/useExhaustiveDependencies: the chain and the first page are the ones the token was read from
  useEffect(() => {
    if (token === null) return;
    if (moreFailed) setStoredChain(withExternalDrivePagesStopped(chain));
    else if (moreData !== undefined) setStoredChain(withExternalDrivePage(firstPage, chain, token, pageOf(moreData)));
  }, [token, moreData, moreFailed]);

  const items = useMemo(() => externalDrivePagedItemsOf(firstPage, chain), [firstPage, chain]);
  // while owed pages are read again the rows of the last complete list stay on screen
  const shownRef = useRef<{ key: string; items: readonly DriveExternalItem[] }>({ key, items });
  if (owedToken === null || shownRef.current.key !== key) shownRef.current = { key, items };
  const shownItems = owedToken !== null && shownRef.current.items.length > items.length ? shownRef.current.items : items;

  return {
    items: shownItems,
    isLoading: !skip && firstData === undefined && !firstQuery.isError,
    isRefetching: !skip && firstQuery.isFetching && firstData !== undefined,
    isFetchingMore: owedToken !== null,
    hasMore: !skip && hasMoreExternalDrivePages(firstPage, chain),
    loadMore: () => setStoredChain(withExternalDrivePageWanted(firstPage, chain)),
    isError: !skip && firstQuery.isError && firstData === undefined,
    error: !skip && firstQuery.isError ? firstQuery.error : undefined,
    refetch: () => {
      if (!skip) void firstQuery.refetch();
    },
  };
};

/** Counts the adapter's writes; the lists read page by page listen to it. */
const createWriteCounter = () => {
  let count = 0;
  const listeners = new Set<() => void>();
  return {
    get: (): number => count,
    bump: (): void => {
      count += 1;
      for (const listener of listeners) listener();
    },
    subscribe: (listener: () => void): (() => void) => {
      listeners.add(listener);
      return () => {
        listeners.delete(listener);
      };
    },
  };
};

/**
 * A `FileManagerAdapter` on a connected drive: area = the external space, folder and file ids = mirror item ids.
 * Folders come from the server's folder list (it grows as folders are listed; the adapter reads it again when a
 * listing names folders it lacks), files from `/children` page by page, a name search from the provider's search.
 * Files count as released; a native document previews as the PDF the server renders. No trash, versions, activity,
 * working copy, links or location lookup; the copy targets "Open in <provider>" and "Copy to the drive" need a file
 * manager of `@mgamadeus/ddd-admin-ui` ≥ 0.9. Rename and move ask once before they run (`useConfirm()`), a delete
 * goes to the provider's trash. Create it with `useExternalDriveFileAdapter`; its identity changes only with `api`
 * and `spaceId`.
 */
export const createExternalDriveFileAdapter = (api: CloudDriveApi, spaceId: number, adapterContext: ExternalDriveFileAdapterContext = {}): FileManagerAdapter => {
  const itemFacts = new Map<number, ExternalDriveItemFact>();
  const writeCounter = createWriteCounter();
  // files the provider answered "not found" for (`ITEM_NOT_FOUND_AT_PROVIDER`): they leave the lists at once
  const goneItemIds = new Set<number>();
  const goneCounter = createWriteCounter();
  // The space of the last render (`useArea` and `useActions` run on every render of the manager): the writes and the
  // copy targets are plain functions and read the rights and the provider from it.
  let spaceOfLastRender: DriveExternalSpaceListItem | undefined;
  const providerName = (): string => externalDriveProviderNameOf(spaceOfLastRender?.external.provider);
  const rememberItems = (items: readonly DriveExternalItem[]) => rememberExternalDriveItems(itemFacts, items);

  /**
   * The space of an area this adapter reads: 0 (nothing asked) for no space and for a space of ours (the manager may
   * name it for one render before the screen switches to the drive adapter)
   */
  const externalSpaceIdOf = (areaKey: FileAreaKey | null | undefined): number => {
    const driveSpaceId = toSpaceId(areaKey);
    return driveSpaceId !== 0 && adapterContext.isOwnSpace?.(driveSpaceId) ? 0 : driveSpaceId;
  };

  const useSpaceItem = (areaKey: FileAreaKey | null | undefined): { item: DriveExternalSpaceListItem | undefined; isLoading: boolean; isError: boolean } => {
    const driveSpaceId = externalSpaceIdOf(areaKey);
    const spaceQuery = api.useExternalDriveSpaceQuery({ driveSpaceId }, { skip: driveSpaceId === 0 });
    // while another space loads, the hook still holds the previous space: never hand out its root or rights
    const loadedItem = spaceQuery.data?.item ?? undefined;
    const item = loadedItem !== undefined && loadedItem.id === driveSpaceId && isExternalDriveSpace(loadedItem) ? loadedItem : undefined;
    if (item !== undefined && item.id === spaceId) spaceOfLastRender = item;
    return { item, isLoading: spaceQuery.isLoading || (driveSpaceId !== 0 && item === undefined && !spaceQuery.isError), isError: spaceQuery.isError };
  };

  const useArea = (areaKey: FileAreaKey): FileQueryState<FileAreaView> => {
    const space = useSpaceItem(areaKey);
    return { data: space.item ? externalDriveAreaViewOf(space.item) : undefined, isLoading: space.isLoading, isError: space.isError };
  };

  /**
   * The folders along the start path are read before the folder list is handed out (`true` once that is done): a
   * manager that gets a list without them would report the path as not found.
   */
  const usePathWarmUp = (
    driveSpaceId: number,
    rootNodeId: number | null | undefined,
    folderItems: readonly DriveExternalItem[] | undefined,
    refetchFolders: () => unknown
  ): boolean => {
    const startPath = driveSpaceId === spaceId ? (adapterContext.initialPath ?? null) : null;
    const [isDone, setDone] = useState(() => externalDrivePathSegmentsOf(startPath).length === 0);
    const [walk, setWalk] = useState<ExternalDrivePathWalk | null>(null);
    const isPending = !isDone;
    const refetchFoldersRef = useRef(refetchFolders);
    refetchFoldersRef.current = refetchFolders;

    useEffect(() => {
      if (!isPending || walk !== null || folderItems === undefined || rootNodeId === null || rootNodeId === undefined) return;
      setWalk(startExternalDrivePathWalk(startPath, folderItems, rootNodeId));
    }, [isPending, walk, folderItems, rootNodeId, startPath]);

    const isWalking = isPending && walk !== null && walk.status === 'walking';
    const stepQuery = api.useExternalDriveChildrenQuery(
      isWalking && walk ? externalDriveChildrenArgOf(driveSpaceId, walk.parentItemId, rootNodeId, walk.cursor) : { driveSpaceId: 0 },
      { skip: !isWalking }
    );
    const stepData = isWalking && !stepQuery.isFetching ? stepQuery.currentData : undefined;
    const stepFailed = isWalking && !stepQuery.isFetching && stepQuery.isError;
    // biome-ignore lint/correctness/useExhaustiveDependencies: the walk is the one the read folder was asked for
    useEffect(() => {
      if (!isWalking || walk === null) return;
      if (stepFailed) setWalk({ ...walk, status: 'missed' });
      else if (stepData !== undefined) setWalk(advanceExternalDrivePathWalk(walk, stepData.items?.elements ?? NO_ITEMS, stepData.nextCursor || null, rootNodeId));
    }, [isWalking, stepData, stepFailed]);

    // the walk ended: the folders it read are in the server's list now, which is read once more
    useEffect(() => {
      if (!isPending || walk === null || walk.status === 'walking') return undefined;
      if (walk.requests === 0) {
        setDone(true);
        return undefined;
      }
      let isCurrent = true;
      const finish = () => {
        if (isCurrent) setDone(true);
      };
      const call = refetchFoldersRef.current() as { unwrap?: () => Promise<unknown> } | undefined;
      if (call && typeof call.unwrap === 'function') void call.unwrap().then(finish, finish);
      else finish();
      return () => {
        isCurrent = false;
      };
    }, [isPending, walk]);

    return isDone;
  };

  const useFolders = (areaKey: FileAreaKey): FileQueryState<readonly FolderView[]> => {
    const space = useSpaceItem(areaKey);
    const driveSpaceId = externalSpaceIdOf(areaKey);
    // a place whose connection cannot be used is not asked at all (the server would refuse every read): the folders
    // wait for the place's facts
    const isLocked = space.item !== undefined && space.item.external.status !== 'CONNECTED';
    const foldersQuery = api.useExternalDriveFoldersQuery({ driveSpaceId }, { skip: driveSpaceId === 0 || space.item === undefined || isLocked });
    // the previous space's tree while this one loads is no tree of this space (its folder ids would be asked here)
    const isStale = foldersQuery.isFetching && foldersQuery.currentData === undefined;
    const folderItems = isStale ? undefined : foldersQuery.data?.items?.elements;
    const rootNodeId = space.item?.rootNodeId;
    const isPathReady = usePathWarmUp(driveSpaceId, rootNodeId, folderItems, foldersQuery.refetch);
    const data = useMemo(() => {
      if (isLocked) return [];
      if (!folderItems || rootNodeId === undefined || !isPathReady) return undefined;
      rememberItems(folderItems);
      return externalDriveFolderViewsOf(folderItems, rootNodeId);
    }, [folderItems, rootNodeId, isPathReady, isLocked]);
    const hasFailed = foldersQuery.isError || space.isError;
    return {
      data,
      isLoading: driveSpaceId !== 0 && !hasFailed && !isLocked && (foldersQuery.isLoading || space.isLoading || data === undefined),
      isFetching: foldersQuery.isFetching,
      isError: foldersQuery.isError,
    };
  };

  const useFiles = (query: FileListQuery | null): FileListState => {
    const space = useSpaceItem(query?.areaKey);
    const driveSpaceId = externalSpaceIdOf(query?.areaKey);
    const rootNodeId = space.item?.rootNodeId;
    const isSearch = isExternalDriveSearch(query);
    // a family the provider has no document type for (video, audio, …) finds nothing there: no request
    const hasNoProviderType = query?.family !== undefined && EXTERNAL_DRIVE_TYPES_BY_FAMILY[query.family] === undefined;
    const skip = query === null || space.item === undefined || space.item.external.status !== 'CONNECTED';
    const queryKey = JSON.stringify(query);
    const writes = useSyncExternalStore(writeCounter.subscribe, writeCounter.get, writeCounter.get);
    const folderId = query?.folderId;
    const children = usePagedList(
      api.useExternalDriveChildrenQuery,
      `children|${queryKey}`,
      skip || isSearch,
      writes,
      token => externalDriveChildrenArgOf(driveSpaceId, folderId, rootNodeId, token),
      childrenPageOf
    );
    const search = usePagedList(
      api.useExternalDriveSearchQuery,
      `search|${queryKey}`,
      skip || !isSearch || hasNoProviderType,
      writes,
      token => (query === null ? { driveSpaceId, query: '' } : externalDriveSearchArgOf(query, driveSpaceId, rootNodeId, token, EXTERNAL_DRIVE_SEARCH_PAGE_SIZE)),
      searchPageOf
    );
    const list = isSearch ? search : children;
    const listedItems = list.items;
    const goneCount = useSyncExternalStore(goneCounter.subscribe, goneCounter.get, goneCounter.get);
    // biome-ignore lint/correctness/useExhaustiveDependencies: a file gone at the provider leaves the list (goneCount)
    const items = useMemo(() => {
      rememberItems(listedItems);
      return externalDriveFileItemsOf(listedItems)
        .filter(item => !goneItemIds.has(item.id))
        .map(item => externalDriveFileViewOf(item, rootNodeId));
    }, [listedItems, rootNodeId, goneCount]);
    // why the list failed, by its reason code only; a code about the place itself makes the screen read the
    // places again, and the lock takes over
    const reasonCode = list.isError ? externalDriveReasonCodeOf(list.error) : null;
    const isPlaceReason = isExternalDrivePlaceReason(reasonCode);
    useEffect(() => {
      if (isPlaceReason) adapterContext.onPlaceUnusable?.();
    }, [isPlaceReason]);
    const failure = useMemo(() => {
      const known = externalDriveListFailureOf(reasonCode);
      if (known === null) return null;
      const replacements = { replacements: { provider: providerName() } };
      return { ...known, title: translateText(known.title, replacements), description: known.description ? translateText(known.description, replacements) : null };
    }, [reasonCode]);

    // The manager draws a folder's subfolders from the folder list, which names a folder only once its parent was
    // listed: a listing with folders the list lacks reads it again (once per listing), and the first rows of a
    // folder wait for it, so files and subfolders appear together.
    const foldersQuery = api.useExternalDriveFoldersQuery({ driveSpaceId }, { skip });
    const folderItems = skip ? undefined : foldersQuery.currentData?.items?.elements;
    const lacksFolders = !skip && folderItems !== undefined && listedItems.length > 0 && externalItemsNameUnknownFolders(listedItems, folderItems, rootNodeId);
    const syncedListRef = useRef<readonly DriveExternalItem[] | null>(null);
    const refetchFolders = foldersQuery.refetch;
    const isFetchingFolders = foldersQuery.isFetching;
    // biome-ignore lint/correctness/useExhaustiveDependencies: one read of the folder list per listing
    useEffect(() => {
      if (!lacksFolders || isFetchingFolders || syncedListRef.current === listedItems) return;
      syncedListRef.current = listedItems;
      void refetchFolders();
    }, [lacksFolders, isFetchingFolders, listedItems]);
    const isAwaitingFolders = lacksFolders && (syncedListRef.current !== listedItems || isFetchingFolders);
    const shownKeyRef = useRef<string | null>(null);
    if (!skip && !list.isLoading && !isAwaitingFolders) shownKeyRef.current = queryKey;

    if (skip || hasNoProviderType) return space.isError ? FAILED_LIST : EMPTY_LIST;
    return {
      items,
      isLoading: list.isLoading || space.isLoading || (isAwaitingFolders && shownKeyRef.current !== queryKey),
      isRefetching: list.isRefetching,
      isFetchingMore: list.isFetchingMore,
      hasMore: list.hasMore,
      loadMore: list.loadMore,
      isError: list.isError,
      failure,
      refetch: list.refetch,
    };
  };

  const useFile = (fileId: FileItemId | null, options?: FileQueryOptions): FileQueryState<FileDetailView> => {
    const driveExternalItemId = fileId === null ? 0 : Number(fileId);
    const skip = !Number.isInteger(driveExternalItemId) || driveExternalItemId <= 0;
    const pollingInterval = skip ? 0 : Math.max(0, options?.pollingIntervalMs ?? 0);
    const itemQuery = api.useExternalDriveItemQuery({ driveExternalItemId }, { skip, pollingInterval });
    const item = skip ? undefined : (itemQuery.data?.item ?? undefined);
    const space = useSpaceItem(item?.driveSpaceId);
    const rootNodeId = space.item?.rootNodeId;
    const itemPath = skip ? undefined : itemQuery.data?.path;
    const isGone = !skip && itemQuery.isError && isExternalDriveItemGone(externalDriveReasonCodeOf(itemQuery.error));
    useEffect(() => {
      if (!isGone || goneItemIds.has(driveExternalItemId)) return;
      goneItemIds.add(driveExternalItemId);
      goneCounter.bump();
    }, [isGone, driveExternalItemId]);
    const data = useMemo((): FileDetailView | undefined => {
      if (!item || item.nodeType !== 'FILE') return undefined;
      rememberItems([item]);
      return {
        ...externalDriveFileViewOf(item, rootNodeId),
        ...externalDriveFileDetailsOf(item, space.item, itemPath, { translate: translateText, formatDateTime: value => formatDateTime(value) }),
      };
    }, [item, rootNodeId, space.item, itemPath]);
    return {
      data,
      isLoading: itemQuery.isLoading,
      isFetching: itemQuery.isFetching,
      isError: itemQuery.isError,
      refetch: () => {
        if (!skip) void itemQuery.refetch();
      },
    };
  };

  // while the drive checks a file the person opened or downloads: a loading notice (spinner) with the plain line, one
  // per file and purpose (a repeated question replaces it), closed when the preview opens, the download starts or it fails
  const announceExternalContentCheck: ExternalContentCheckAnnouncer = notice => {
    const noticeId = `drive-content-check:${notice.driveExternalItemId}:${notice.purpose}`;
    notify.loading(notice.text, { id: noticeId, description: notice.fileName });
    return () => notify.dismiss(noticeId);
  };

  const useActions = (): FileManagerActions => {
    const space = useSpaceItem(spaceId);
    const confirm = useConfirm();
    const [reserveUpload] = api.useReserveExternalDriveUploadMutation();
    const [putUploadContent] = api.usePutExternalDriveUploadContentMutation();
    const [putUploadPart] = api.usePutExternalDriveUploadPartMutation();
    const [completeUpload] = api.useCompleteExternalDriveUploadMutation();
    const [requestContent] = api.useExternalDriveContentMutation();
    const [requestRendition] = api.useExternalDriveRenditionMutation();
    const [moveItem] = api.useMoveExternalDriveItemMutation();
    const [trashItem] = api.useTrashExternalDriveItemMutation();
    const [createFolder] = api.useCreateExternalDriveFolderMutation();
    const [moveItems] = api.useMoveExternalDriveItemsMutation();
    const [copyItems] = api.useCopyExternalDriveItemsMutation();
    const [trashItemsBulk] = api.useTrashExternalDriveItemsMutation();
    const [createArchive] = api.useCreateExternalDriveArchiveMutation();
    const rootNodeId = space.item?.rootNodeId ?? null;

    const triggers: ExternalDriveFileActionTriggers = { reserveUpload, putUploadContent, putUploadPart, completeUpload, requestContent, requestRendition, moveItem, trashItem, createFolder, moveItems, copyItems, trashItemsBulk, createArchive };
    // biome-ignore lint/correctness/useExhaustiveDependencies: the triggers are listed one by one
    return useMemo(
      () =>
        buildExternalDriveFileActions(triggers, {
          spaceId,
          rootNodeId,
          // the level the server reports decides too: a place set to read only offers no write
          getSpaceRights: () => (spaceOfLastRender ? externalDriveSpaceRightsOf(spaceOfLastRender.external) : null),
          getProviderName: providerName,
          getPlaceLine: () =>
            spaceOfLastRender
              ? [spaceOfLastRender.external.accountLabel ?? spaceOfLastRender.external.connectionName, spaceOfLastRender.external.rootName]
                  .map(part => (part ?? '').trim())
                  .filter(part => part !== '')
                  .join(' · ')
              : '',
          itemFacts,
          confirm,
          onChanged: writeCounter.bump,
          announceContentCheck: announceExternalContentCheck,
        }),
      [rootNodeId, confirm, reserveUpload, putUploadContent, putUploadPart, completeUpload, requestContent, requestRendition, moveItem, trashItem, createFolder, moveItems, copyItems, trashItemsBulk, createArchive]
    );
  };

  // The file actions of a connected drive, as targets of the manager's "copy to" action (there is no other per-file
  // action in the adapter contract): the item at the provider, and a copy into our drive.
  const exportTargets: DriveFileExportTarget[] = [
    {
      key: 'openAtProvider',
      // the manager translates a label as it is: the provider's name is filled in here, read when the label is drawn
      get label(): string {
        return translateText('Open in %provider%', { replacements: { provider: providerName() } });
      },
      icon: <ExternalLink aria-hidden />,
      accepts: file => safeExternalLinkOf(itemFacts.get(Number(file.id))?.webViewLink) !== null,
      renderDialog: props => <ExternalDriveOpenDialog {...props} itemFacts={itemFacts} providerName={providerName()} />,
    },
    {
      key: 'copyToDrive',
      label: m('Copy to the drive'),
      icon: <Copy aria-hidden />,
      accepts: file => hasExternalDocumentView(itemFacts.get(Number(file.id))?.externalKind),
      renderDialog: props => (
        <ExternalDriveCopyDialog {...props} api={api} itemFacts={itemFacts} onOpenDriveNode={adapterContext.openDriveNode} />
      ),
    },
  ];
  const capabilities: FileManagerCapabilities & DriveFileTransferCapabilities = {
    ...EXTERNAL_DRIVE_FILE_CAPABILITIES,
    // a host's own copy sources (a media library) write into our drive's spaces, never into a connected drive
    imports: { sources: [] },
    exports: { targets: exportTargets },
  };

  return { useArea, useFolders, useFiles, useFile, useActions, capabilities };
};

/** The file manager adapter of one connected drive; stable while `api` and `spaceId` stay the same. */
export const useExternalDriveFileAdapter = ({ api, spaceId, initialPath, onOpenDriveNode, isOwnSpace, onPlaceUnusable }: UseExternalDriveFileAdapterOptions): FileManagerAdapter => {
  const initialPathRef = useRef<string | null>(initialPath ?? null);
  initialPathRef.current = initialPath ?? null;
  const isOwnSpaceRef = useRef(isOwnSpace);
  isOwnSpaceRef.current = isOwnSpace;
  const onPlaceUnusableRef = useRef(onPlaceUnusable);
  onPlaceUnusableRef.current = onPlaceUnusable;
  const onOpenDriveNodeRef = useRef(onOpenDriveNode);
  onOpenDriveNodeRef.current = onOpenDriveNode;
  const hasOpenDriveNode = onOpenDriveNode !== undefined;
  return useMemo(
    () =>
      createExternalDriveFileAdapter(api, spaceId, {
        initialPath: initialPathRef.current,
        openDriveNode: hasOpenDriveNode ? driveNodeId => onOpenDriveNodeRef.current?.(driveNodeId) : undefined,
        isOwnSpace: driveSpaceId => isOwnSpaceRef.current?.(driveSpaceId) ?? false,
        onPlaceUnusable: () => onPlaceUnusableRef.current?.(),
      }),
    [api, spaceId, hasOpenDriveNode]
  );
};
