'use client';

// The file manager of `./files` on the drive's endpoints (`createCloudDriveApi`, mgamadeus/ddd-clouddrive ≥ 0.1.0-rc.10).
import { useEffect, useMemo, useRef, useState } from 'react';

import { translateText } from '@mgamadeus/ddd-admin-ui/i18n';
import { formatDateTime } from '@mgamadeus/ddd-admin-ui/logic';

import type {
  FileListQuery,
  FileLocationMiss,
  FileLocationResolution,
  FileListState,
  FileManagerActions,
  FileManagerAdapter,
  FileManagerCapabilities,
  FileQueryOptions,
  FileQueryState,
  FileTrashQuery,
  FileUploadersQuery,
  FileUploadersView,
  FileTypeCountsView,
  FileAreaRefView,
} from '@mgamadeus/ddd-admin-ui/files';
import type { FileAreaKey, FileAreaView, FileDetailView, FileEventView, FileItemId, FolderView } from '@mgamadeus/ddd-admin-ui/files';
import { fileTypeCountsOf, isFileBeingChecked } from '@mgamadeus/ddd-admin-ui/files';
import type { CloudDriveApi } from '../api.ts';
import { driveAiDescriptionViewOf, type CloudDriveFileDetailView } from './driveAiDescription.ts';
import { driveCopyOriginViewOf } from './driveCopyOrigin.ts';
import { driveListPollingIntervalOf } from './driveListPolling.ts';
import { buildCloudDriveFileActions, type CloudDriveFileActionTriggers, type DriveNodeFact, rememberDriveNodes } from './driveFileActions.ts';
import {
  DRIVE_LIST_PAGE_SIZE,
  DRIVE_ORDERS,
  driveAreaRefOf,
  driveAreaViewOf,
  driveChildrenArgOf,
  driveContentSearchArgOf,
  driveFamilyCountsArgOf,
  driveEventViewOf,
  driveFileItemsOf,
  driveFileViewOf,
  driveFolderViewsOf,
  driveLocationMissOf,
  driveLocationResolutionOf,
  driveUploaderViewsOf,
  driveVersionViewOf,
  nextDriveListLimit,
} from './driveFileMapping.ts';
import type { DriveNodeListItem, DriveSpaceListItem } from '../types.ts';
import { isExternalDriveSpace } from './externalDriveMapping.ts';
import { driveTrashAreaViewOf, driveTrashEntryViewOf } from './driveTrash.ts';
import type { FileTrashOverviewQuery, FileTrashOverviewState } from '@mgamadeus/ddd-admin-ui/files';

/** How many changes the drawer shows. */
export const DRIVE_ACTIVITY_LIMIT = 20;

export interface UseCloudDriveFileAdapterOptions {
  /** `createCloudDriveApi(…)` of the host. */
  api: CloudDriveApi;
  /** The open space; writes without an area (move, trash, restore, purge) go to it. */
  spaceId: number;
  /**
   * The agent conversation the manager is shown beside (a file or folder canvas of the chat): a text saved there is
   * noted in that conversation by the server. It may change without a new adapter.
   */
  agentConversationId?: number | null;
  /** A space of a connected drive (the screen knows them): never asked through this adapter. */
  isExternalSpace?: (driveSpaceId: number) => boolean;
}

/** What the adapter reads at call time (it keeps its identity while these change). */
export interface CloudDriveFileAdapterContext {
  getAgentConversationId?: () => number | null;
  /**
   * A space of a connected drive: this adapter asks nothing about it (it has no own space row and no folders here). The
   * manager may name such a space for one render before the screen hands it to the external adapter.
   */
  isExternalSpace?: (driveSpaceId: number) => boolean;
}

/**
 * The capabilities of the drive besides the trash (which `createCloudDriveFileAdapter` adds with its own hook): the
 * same set for every space; the actions say what a viewer may do.
 */
export const CLOUD_DRIVE_FILE_CAPABILITIES: Omit<FileManagerCapabilities, 'trash'> = {
  versions: { replacementExtension: 'same' },
  activity: { limit: DRIVE_ACTIVITY_LIMIT },
  // every order and filter is the drive's (the backend sorts and filters every page; folders first); search and
  // filters look into the open folder and below it (`recursive` with `folderNodeId`, drive service ≥ r3)
  filters: { family: true, types: true, created: true, updated: true, uploadedByMe: true, subtree: true, orders: DRIVE_ORDERS },
  workingCopy: {},
  malwareScan: { enabled: true },
};

const EMPTY_LIST: FileListState = { items: [], isLoading: false, isFetchingMore: false, hasMore: false, loadMore: () => undefined, isError: false };

const toSpaceId = (areaKey: FileAreaKey | null | undefined): number => {
  const spaceId = Number(areaKey);
  return Number.isInteger(spaceId) && spaceId > 0 ? spaceId : 0;
};

/** A list that grows by one page per "more" (one request each time, so a write's refetch keeps every row current). */
const useGrowingLimit = (key: string): readonly [number, (next: number) => void] => {
  const [state, setState] = useState({ key, limit: DRIVE_LIST_PAGE_SIZE });
  const limit = state.key === key ? state.limit : DRIVE_LIST_PAGE_SIZE;
  return [limit, (next: number) => setState({ key, limit: next })] as const;
};

/**
 * A `FileManagerAdapter` on the drive: area = space, folder and file ids = node ids. Every space offers trash,
 * versions, activity, filters (family, created, mine, three orders), the working-copy mark and the malware status;
 * purge and empty trash appear only for a viewer with the space's manage right. Create it with
 * `useCloudDriveFileAdapter`; its identity changes only with `api` and `spaceId`.
 */
export const createCloudDriveFileAdapter = (api: CloudDriveApi, spaceId: number, adapterContext: CloudDriveFileAdapterContext = {}): FileManagerAdapter => {
  const nodeFacts = new Map<number, DriveNodeFact>();
  // The resolve trigger of the last render (`useActions` runs on every render of the manager): the location capability
  // is a plain function, the request a mutation hook.
  let resolveTrigger: ReturnType<CloudDriveApi['useResolveDriveLocationMutation']>[0] | null = null;
  const rememberNodes = (items: readonly DriveNodeListItem[]) => rememberDriveNodes(nodeFacts, items);
  /** The space of an area this adapter reads: 0 (nothing asked) for no space and for a space of a connected drive */
  const ownSpaceIdOf = (areaKey: FileAreaKey | null | undefined): number => {
    const driveSpaceId = toSpaceId(areaKey);
    return driveSpaceId !== 0 && adapterContext.isExternalSpace?.(driveSpaceId) ? 0 : driveSpaceId;
  };

  const useSpaceItem = (areaKey: FileAreaKey | null | undefined): { item: DriveSpaceListItem | undefined; isLoading: boolean; isError: boolean } => {
    const driveSpaceId = ownSpaceIdOf(areaKey);
    const spaceQuery = api.useDriveSpaceQuery({ driveSpaceId }, { skip: driveSpaceId === 0 });
    // while another space loads, the hook still holds the previous space: never hand out its root or quota
    const loadedItem = spaceQuery.data?.item ?? undefined;
    const item = loadedItem !== undefined && loadedItem.id === driveSpaceId ? loadedItem : undefined;
    return { item, isLoading: spaceQuery.isLoading || (driveSpaceId !== 0 && item === undefined && !spaceQuery.isError), isError: spaceQuery.isError };
  };

  const useArea = (areaKey: FileAreaKey): FileQueryState<FileAreaView> => {
    const space = useSpaceItem(areaKey);
    return { data: space.item ? driveAreaViewOf(space.item) : undefined, isLoading: space.isLoading, isError: space.isError };
  };

  const useFolders = (areaKey: FileAreaKey): FileQueryState<readonly FolderView[]> => {
    const space = useSpaceItem(areaKey);
    const driveSpaceId = ownSpaceIdOf(areaKey);
    const foldersQuery = api.useDriveFoldersQuery({ driveSpaceId, includeSystem: false }, { skip: driveSpaceId === 0 });
    // the previous space's tree while this one loads is no tree of this space (its folder ids would be asked here)
    const isStale = foldersQuery.isFetching && foldersQuery.currentData === undefined;
    const foldersData = isStale ? undefined : foldersQuery.data;
    const data = useMemo(
      () => (foldersData && space.item ? driveFolderViewsOf(foldersData.items.elements ?? [], space.item.rootNodeId) : undefined),
      [foldersData, space.item]
    );
    return { data, isLoading: foldersQuery.isLoading || space.isLoading, isFetching: foldersQuery.isFetching, isError: foldersQuery.isError };
  };

  const useFiles = (query: FileListQuery | null): FileListState => {
    const space = useSpaceItem(query?.areaKey);
    const [limit, setLimit] = useGrowingLimit(JSON.stringify(query));
    const rootNodeId = space.item?.rootNodeId;
    const skip = query === null || space.item === undefined;
    // files being checked: the list asks again with a growing interval until their scan is done (a new query restarts it)
    const queryKey = JSON.stringify(query);
    const [checking, setChecking] = useState<{ queryKey: string; sinceMs: number } | null>(null);
    const checkingSinceMs = checking !== null && checking.queryKey === queryKey ? checking.sinceMs : null;
    // words: the content search (names, words, meaning) in the open folder and below it, ranked by the service;
    // without words: the folder's children
    const searchArg = query && !skip ? driveContentSearchArgOf(query, rootNodeId, limit) : null;
    const isSearch = searchArg !== null;
    const pollingInterval = skip ? 0 : driveListPollingIntervalOf(checkingSinceMs, Date.now());
    const listQuery = api.useDriveChildrenQuery(
      query && !skip && !isSearch ? driveChildrenArgOf(query, rootNodeId, limit) : { driveSpaceId: 0 },
      { skip: skip || isSearch, pollingInterval: isSearch ? 0 : pollingInterval }
    );
    const searchQuery = api.useDriveSearchQuery(searchArg ?? { driveSpaceId: 0, query: '' }, { skip: !isSearch, pollingInterval: isSearch ? pollingInterval : 0 });
    const childrenQuery = isSearch ? searchQuery : listQuery;
    const items = useMemo(() => {
      const fileItems = driveFileItemsOf(childrenQuery.data?.items?.elements);
      rememberNodes(fileItems);
      return fileItems.map(item => driveFileViewOf(item, rootNodeId));
    }, [childrenQuery.data, rootNodeId]);
    const hasFileBeingChecked = !skip && items.some(isFileBeingChecked);
    useEffect(() => {
      if (!hasFileBeingChecked) {
        setChecking(previous => (previous === null ? previous : null));
        return;
      }
      setChecking(previous => (previous !== null && previous.queryKey === queryKey ? previous : { queryKey, sinceMs: Date.now() }));
    }, [hasFileBeingChecked, queryKey]);
    const nextLimit = nextDriveListLimit(limit);
    const hasMore = Boolean(isSearch ? childrenQuery.data?.nextContinuation : childrenQuery.data?.nextCursor) && nextLimit !== null;
    if (skip) return EMPTY_LIST;
    return {
      items,
      isLoading: childrenQuery.isLoading || space.isLoading,
      isRefetching: childrenQuery.isFetching && childrenQuery.data !== undefined && childrenQuery.currentData !== undefined,
      isFetchingMore: childrenQuery.isFetching && childrenQuery.data !== undefined && childrenQuery.currentData === undefined,
      hasMore,
      loadMore: () => {
        if (nextLimit !== null) setLimit(nextLimit);
      },
      isError: childrenQuery.isError,
      refetch: () => void childrenQuery.refetch(),
    };
  };

  const useTrash = (query: FileTrashQuery | null): FileListState => {
    const space = useSpaceItem(query?.areaKey);
    const [limit, setLimit] = useGrowingLimit(JSON.stringify(query));
    const driveSpaceId = ownSpaceIdOf(query?.areaKey);
    const skip = query === null || driveSpaceId === 0;
    const trashQuery = api.useDriveTrashQuery({ driveSpaceId, limit }, { skip });
    const rootNodeId = space.item?.rootNodeId;
    const items = useMemo(
      () => (trashQuery.data?.items?.elements ?? []).filter(item => item.nodeType === 'FILE' || item.nodeType === 'FOLDER').map(item => driveFileViewOf(item, rootNodeId)),
      [trashQuery.data, rootNodeId]
    );
    const nextLimit = nextDriveListLimit(limit);
    if (skip) return EMPTY_LIST;
    return {
      items,
      isLoading: trashQuery.isLoading,
      isRefetching: trashQuery.isFetching && trashQuery.currentData !== undefined,
      isFetchingMore: trashQuery.isFetching && trashQuery.data !== undefined && trashQuery.currentData === undefined,
      hasMore: Boolean(trashQuery.data?.nextCursor) && nextLimit !== null,
      loadMore: () => {
        if (nextLimit !== null) setLimit(nextLimit);
      },
      isError: trashQuery.isError,
    };
  };

  /** The trash over every space: one call, the area filter on the server, a page that grows by "more". */
  const useTrashOverview = (query: FileTrashOverviewQuery | null): FileTrashOverviewState => {
    const driveSpaceId = query?.areaKey === null || query?.areaKey === undefined ? null : toSpaceId(query.areaKey) || null;
    const [limit, setLimit] = useGrowingLimit(`trash-overview|${driveSpaceId ?? ''}`);
    const overviewQuery = api.useDriveTrashOverviewQuery({ driveSpaceId, limit }, { skip: query === null });
    const data = overviewQuery.data;
    const nextLimit = nextDriveListLimit(limit);
    const entries = useMemo(() => (data?.entries?.elements ?? []).map(driveTrashEntryViewOf), [data]);
    const areas = useMemo(() => (data?.areas?.elements ?? []).map(driveTrashAreaViewOf), [data]);
    return {
      entries,
      areas,
      includesVersions: data?.includesVersions ?? false,
      isLoading: query !== null && overviewQuery.isLoading,
      isRefetching: overviewQuery.isFetching && overviewQuery.currentData !== undefined,
      error: overviewQuery.isError ? translateText('The trash could not be loaded.') : null,
      hasMore: Boolean(data?.nextCursor) && nextLimit !== null,
      isFetchingMore: overviewQuery.isFetching && overviewQuery.data !== undefined && overviewQuery.currentData === undefined,
      loadMore: () => {
        if (nextLimit !== null) setLimit(nextLimit);
      },
    };
  };

  const useFile = (fileId: FileItemId | null, options?: FileQueryOptions): FileQueryState<FileDetailView> => {
    const driveNodeId = fileId === null ? 0 : Number(fileId);
    const skip = !Number.isInteger(driveNodeId) || driveNodeId <= 0;
    const pollingInterval = skip ? 0 : Math.max(0, options?.pollingIntervalMs ?? 0);
    const nodeQuery = api.useDriveNodeQuery({ driveNodeId }, { skip, pollingInterval });
    const versionsQuery = api.useDriveVersionsQuery({ driveNodeId }, { skip, pollingInterval });
    const eventsQuery = api.useDriveEventsQuery({ driveNodeId, limit: DRIVE_ACTIVITY_LIMIT, eventGroup: 'changes' }, { skip });
    const item = nodeQuery.data?.item ?? undefined;
    const space = useSpaceItem(item?.driveSpaceId);
    const data = useMemo((): CloudDriveFileDetailView | undefined => {
      if (!item || item.nodeType !== 'FILE') return undefined;
      rememberNodes([item]);
      return {
        ...driveFileViewOf(item, space.item?.rootNodeId),
        origin: driveCopyOriginViewOf(nodeQuery.data?.copyOrigin, { translate: translateText, formatDateTime: value => formatDateTime(value) }),
        // the picture's AI description (drive service 3.17.0): the drawer of admin-ui 0.25.0 shows it as plain text
        aiDescription: driveAiDescriptionViewOf(nodeQuery.data?.aiDescription),
        sha256: nodeQuery.data?.driveNode.sha256 ?? null,
        versions: versionsQuery.data?.items?.elements?.map(driveVersionViewOf),
        events: eventsQuery.data?.items?.elements?.map(driveEventViewOf),
      };
    }, [item, nodeQuery.data, versionsQuery.data, eventsQuery.data, space.item]);
    return {
      data,
      isLoading: nodeQuery.isLoading,
      isFetching: nodeQuery.isFetching || versionsQuery.isFetching,
      isError: nodeQuery.isError,
      refetch: () => {
        if (skip) return;
        void nodeQuery.refetch();
        void versionsQuery.refetch();
      },
    };
  };

  const useAccessEvents = (fileId: FileItemId | null): FileQueryState<readonly FileEventView[]> => {
    const driveNodeId = fileId === null ? 0 : Number(fileId);
    const skip = !Number.isInteger(driveNodeId) || driveNodeId <= 0;
    const accessesQuery = api.useDriveEventsQuery({ driveNodeId, limit: DRIVE_ACTIVITY_LIMIT, eventGroup: 'accesses' }, { skip });
    const data = useMemo(() => accessesQuery.data?.items?.elements?.map(driveEventViewOf), [accessesQuery.data]);
    return { data, isLoading: accessesQuery.isLoading, isFetching: accessesQuery.isFetching, isError: accessesQuery.isError };
  };

  const resolveLocation = async (areaKey: FileAreaKey, input: string): Promise<FileLocationResolution | FileLocationMiss> => {
    if (!resolveTrigger) throw new Error(translateText('The location could not be opened.'));
    try {
      return driveLocationResolutionOf(await resolveTrigger({ driveSpaceId: toSpaceId(areaKey) || spaceId, path: input.trim() }).unwrap());
    } catch (error) {
      const miss = driveLocationMissOf(error);
      if (miss) return miss;
      throw error;
    }
  };

  const useActions = (): FileManagerActions => {
    const space = useSpaceItem(spaceId);
    const [resolve] = api.useResolveDriveLocationMutation();
    resolveTrigger = resolve;
    const [reserveUpload] = api.useReserveDriveUploadMutation();
    const [checkUploadNames] = api.useCheckDriveUploadNamesMutation();
    const [putUploadContent] = api.usePutDriveUploadContentMutation();
    const [putUploadPart] = api.usePutDriveUploadPartMutation();
    const [completeUpload] = api.useCompleteDriveUploadMutation();
    const [requestContent] = api.useDriveContentMutation();
    const [requestRendition] = api.useDriveRenditionMutation();
    const [moveNode] = api.useMoveDriveNodeMutation();
    const [updateMetadata] = api.useUpdateDriveNodeMetadataMutation();
    const [createFolder] = api.useCreateDriveFolderMutation();
    const [moveNodes] = api.useMoveDriveNodesMutation();
    const [copyNodes] = api.useCopyDriveNodesMutation();
    const [trashNodes] = api.useTrashDriveNodesMutation();
    const [restoreNodes] = api.useRestoreDriveNodesMutation();
    const [purgeNodes] = api.usePurgeDriveNodesMutation();
    const [emptyTrash] = api.useEmptyDriveTrashMutation();
    const [restoreVersion] = api.useRestoreDriveVersionMutation();
    const [trashVersion] = api.useTrashDriveVersionMutation();
    const [restoreTrashedVersion] = api.useRestoreTrashedDriveVersionMutation();
    const [purgeVersions] = api.usePurgeDriveVersionsMutation();
    const [createArchive] = api.useCreateDriveArchiveMutation();
    const rootNodeId = space.item?.rootNodeId ?? null;
    const canManage = space.item?.canManage === true;
    const canEmptyTrash = space.item?.canEmptyTrash === true;

    const triggers: CloudDriveFileActionTriggers = {
      reserveUpload, checkUploadNames, putUploadContent, putUploadPart, completeUpload, requestContent, requestRendition, moveNode, updateMetadata, createFolder, moveNodes, copyNodes, trashNodes, restoreNodes,
      purgeNodes, emptyTrash, restoreVersion, createArchive, trashVersion, restoreTrashedVersion, purgeVersions,
    };
    return useMemo(
      () => buildCloudDriveFileActions(triggers, { spaceId, rootNodeId, canManage, canEmptyTrash, nodeFacts, getAgentConversationId: adapterContext.getAgentConversationId }),
      [canManage, canEmptyTrash, rootNodeId, reserveUpload, checkUploadNames, putUploadContent, putUploadPart, completeUpload, requestContent, requestRendition, moveNode, updateMetadata, createFolder, moveNodes, copyNodes, trashNodes, restoreNodes, purgeNodes, emptyTrash, restoreVersion, createArchive, trashVersion, restoreTrashedVersion, purgeVersions]
    );
  };

  /** The uploaders of the open folder (with what lies below it while the list looks into every folder). */
  const useUploaders = (query: FileUploadersQuery | null): FileQueryState<FileUploadersView> => {
    const driveSpaceId = query ? ownSpaceIdOf(query.areaKey) : 0;
    const space = useSpaceItem(query?.areaKey);
    const folderNodeId = !query || query.folderId === undefined ? undefined : query.folderId === 'root' ? (space.item?.rootNodeId ?? undefined) : Number(query.folderId);
    const uploadersQuery = api.useDriveUploadersQuery(
      { driveSpaceId, folderNodeId, recursive: query?.recursive || undefined, includeSystem: false },
      { skip: driveSpaceId === 0 || (query?.folderId === 'root' && space.item === undefined) }
    );
    const answer = uploadersQuery.data;
    const data = useMemo<FileUploadersView | undefined>(
      () =>
        answer
          ? {
              uploaders: driveUploaderViewsOf(answer.items?.elements),
              isTruncated: answer.isTruncated === true,
            }
          : undefined,
      [answer]
    );
    return { data, isLoading: uploadersQuery.isLoading, isFetching: uploadersQuery.isFetching, isError: uploadersQuery.isError, refetch: uploadersQuery.refetch };
  };

  /** The type menu's numbers: files per family and the folders of the list under its other filters. */
  const useTypeCounts = (query: FileListQuery | null): FileQueryState<FileTypeCountsView> => {
    const space = useSpaceItem(query?.areaKey);
    const skip = query === null || space.item === undefined || ownSpaceIdOf(query.areaKey) === 0;
    const countsQuery = api.useDriveFamilyCountsQuery(query && !skip ? driveFamilyCountsArgOf(query, space.item?.rootNodeId) : { driveSpaceId: 0 }, { skip });
    const answer = skip ? undefined : countsQuery.data;
    const data = useMemo<FileTypeCountsView | undefined>(
      () => (answer ? { counts: fileTypeCountsOf(answer.items?.elements ?? [], answer.folderCount) } : undefined),
      [answer]
    );
    return { data, isLoading: countsQuery.isLoading, isFetching: countsQuery.isFetching, isError: countsQuery.isError, refetch: countsQuery.refetch };
  };

  /** "Copy to …": every space of our drive the viewer may write; never a connected drive. */
  const useCopyTargetAreas = (): FileQueryState<readonly FileAreaRefView[]> => {
    const spacesQuery = api.useDriveSpacesQuery();
    const spaces = spacesQuery.data?.items?.elements;
    const data = useMemo(() => (spaces ? spaces.filter(space => space.canWrite && !isExternalDriveSpace(space)).map(driveAreaRefOf) : undefined), [spaces]);
    return { data, isLoading: spacesQuery.isLoading, isFetching: spacesQuery.isFetching, isError: spacesQuery.isError, refetch: spacesQuery.refetch };
  };

  return {
    useArea,
    useFolders,
    useFiles,
    useFile,
    useActions,
    capabilities: {
      ...CLOUD_DRIVE_FILE_CAPABILITIES,
      copyAcrossAreas: { useCopyTargetAreas },
      // who uploaded: the shared (partner) view gets no principal keys, so it offers no people filter
      filters:
        api.audience === 'shared'
          ? { ...CLOUD_DRIVE_FILE_CAPABILITIES.filters, useTypeCounts }
          : { ...CLOUD_DRIVE_FILE_CAPABILITIES.filters, uploadedBy: true, useUploaders, useTypeCounts },
      trash: { useTrash, useTrashOverview },
      activity: { limit: DRIVE_ACTIVITY_LIMIT, useAccessEvents },
      location: { resolveLocation },
      ...(api.audience === 'shared' ? { audience: 'partner' as const } : {}),
    },
  };
};

/** The drive's file manager adapter for one space; stable while `api` and `spaceId` stay the same. */
export const useCloudDriveFileAdapter = ({ api, spaceId, agentConversationId, isExternalSpace }: UseCloudDriveFileAdapterOptions): FileManagerAdapter => {
  const agentConversationIdRef = useRef<number | null>(agentConversationId ?? null);
  agentConversationIdRef.current = agentConversationId ?? null;
  const isExternalSpaceRef = useRef(isExternalSpace);
  isExternalSpaceRef.current = isExternalSpace;
  return useMemo(
    () =>
      createCloudDriveFileAdapter(api, spaceId, {
        getAgentConversationId: () => agentConversationIdRef.current,
        isExternalSpace: driveSpaceId => isExternalSpaceRef.current?.(driveSpaceId) ?? false,
      }),
    [api, spaceId]
  );
};
