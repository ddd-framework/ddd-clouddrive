'use client';

import { FlaskRound, Plus } from 'lucide-react';
import { type ReactNode, useCallback, useEffect, useMemo, useRef, useState } from 'react';

import { FILE_NAVIGATOR_ICON_CLASS, FILE_NAVIGATOR_ROW_CLASS, FileManager, type FileAreaIconKind, type FileAreaMaintenanceSlotProps, type FileAreaSearchOptions, type FileAreaSettingsSlotProps, type FileSearchOptions } from '@mgamadeus/ddd-admin-ui/files';
import type { CodeHighlighterLoader, MarkdownFileRenderer, PdfJsLoader } from '@mgamadeus/ddd-admin-ui/files';
import { useTranslate } from '@mgamadeus/ddd-admin-ui/i18n';
import type { EntityDrawerUrlAdapter } from '@mgamadeus/ddd-admin-ui/logic/pure';
import type { UrlStateAdapter } from '@mgamadeus/ddd-admin-ui/logic/pure';
import { type ConfirmOptions, ConfirmContext, notify, readStored, useConfirm, useMemoryUrlState, writeStored } from '@mgamadeus/ddd-admin-ui/logic';
import { PAGE_INSET_CLASS, PageHeader } from '@mgamadeus/ddd-admin-ui/page';
import { Card, CardContent } from '@mgamadeus/ddd-admin-ui/primitives';
import { cn, Skeleton, Switch, useLinkComponent } from '@mgamadeus/ddd-admin-ui/primitives';
import { useAdminUi } from '@mgamadeus/ddd-admin-ui/provider';
import type { CloudDriveApi } from '../api.ts';
import { CLOUD_DRIVE_SEARCH_SCOPE_LABELS, CLOUD_DRIVE_SEARCH_SCOPES } from './cloudDriveAreaSearch.ts';
import { cloudDriveNavigatorOf, cloudDrivePlacesOf } from './cloudDriveNavigator.ts';
import { CloudDriveOverview, ExternalDrivePlaceLock } from './CloudDriveOverview.tsx';
import { CloudDriveSpacePicker } from './CloudDriveSpacePicker.tsx';
import { type CloudDriveAreaSearchContext, createCloudDriveAreaSearchHook } from './useCloudDriveAreaSearch.ts';
import { type CloudDriveFileSearchContext, createCloudDriveFileSearchHook, createCloudDriveUploadersHook } from './useCloudDriveFileSearch.ts';
import { DRIVE_EVENT_LABELS } from './driveFileMapping.ts';
import { driveDeepLinkWritesOf, isDriveDeepLinkPending } from './driveDeepLink.ts';
import { externalDriveDeleteConfirmOf } from './externalDriveActions.ts';
import { EXTERNAL_DRIVE_GROUP_LABEL, driveAreaRefsOf, externalDriveProviderNameOf, externalDriveReadOnlyNoticeOf, externalDriveSpaceRightsOf, isExternalDriveSpace, mergeDriveSpaceItems } from './externalDriveMapping.ts';
import { type ExternalDriveConnectionHrefBuilder, ExternalDriveProviderIcon, type ExternalDriveReconnectHrefBuilder, ExternalDriveSpaceBanner } from './ExternalDriveSpaceBanner.tsx';
import { parseRecentDriveSpaceIds, RECENT_DRIVE_SPACES_STORAGE_ID, startDriveSpaceIdOf, withRecentDriveSpace } from './recentDriveSpaces.ts';
import { useCloudDriveAreaHead } from './cloudDriveAreaHead.tsx';
import type { CloudDriveSpaceHeadOptions } from './cloudDriveHeadTexts.ts';
import { CloudDriveSpaceSettingsDialog, type CloudDriveSpaceSettingsOptions } from './CloudDriveSpaceSettingsDialog.tsx';
import { useCloudDriveFileAdapter } from './useCloudDriveFileAdapter.ts';
import { driveSpaceItemsWithOffers } from './driveSpaceOffers.ts';
import { useDriveSpaceOfferOfUrl } from './useDriveSpaceOfferOfUrl.ts';
import { useExternalDriveFileAdapter } from './useExternalDriveFileAdapter.tsx';

/**
 * The URL parameters of the drive screen: `space`, `path` (`/a/b`; a folder node id still works), `file` (the details),
 * `fileTab` (`accesses`), `tab` (`trash`), `view`, `q`, the filters and `sort`.
 */
export const CLOUD_DRIVE_URL_KEYS = { area: 'space', folder: 'path', order: 'sort', file: 'file', fileTab: 'fileTab', tab: 'tab' } as const;

/** A deep link by node id (`?node=<id>`): replaced by `space` + `path` + `file` once the node is known. */
export const CLOUD_DRIVE_NODE_KEY = 'node';

/** One folder of a path (`null` id: the root). Kept for hosts that typed deep links with it. */
export interface CloudDriveFolderStep {
  id: number | null;
  name: string;
}

/** The place navigator of the drive screen (`CloudDriveScreenProps.placeNavigator`). */
export interface CloudDrivePlaceNavigatorOptions {
  /** The heading of our spaces (already translated; default "Our spaces"). */
  ownSectionLabel?: string;
  /** Group codes (`displayGroup`) whose one space stands at the top (a library, the reader's own space). */
  pinnedDisplayGroups?: readonly string[];
  /** The icon of a group code in the navigator and the overview; default a folder. */
  displayGroupIcons?: Readonly<Record<string, FileAreaIconKind>>;
  /** The icon of a space by its role under its parent entry (`roleKey`; defaults in `CLOUD_DRIVE_DEFAULT_ROLE_ICONS`). */
  roleIcons?: Readonly<Record<string, FileAreaIconKind>>;
  /**
   * The group code (`displayGroup`) whose space opens while the address names none and the reader opened none before
   * (`ADMIN_TEAM`); default the first of `pinnedDisplayGroups` that has a space. The last space used always wins.
   */
  startDisplayGroup?: string;
  /** Parent entries (Worlds) shown before the row "N more Worlds"; default 4, `null` = all. */
  parentVisibleLimit?: number | null;
  /**
   * The roles (`roleKey`) whose space is its parent entry's own area: the entry's row opens it, the role's icon
   * follows the name, a chevron only when other spaces stand under it (`['SHARED']`: a World opens its shared area,
   * its campaigns below). Default none.
   */
  parentAreaRoleKeys?: readonly string[];
}

export interface CloudDriveScreenProps {
  api: CloudDriveApi;
  /**
   * Also lists the spaces the server hides by default (test spaces; `GET /spaces/list?includeHiddenSpaces=true`, which
   * the server allows superadmins only). The host owns the switch.
   */
  includeHiddenSpaces?: boolean;
  /**
   * With `placeNavigator`: a switch "Show test spaces" at the navigator's foot that changes `includeHiddenSpaces`
   * (pass it to superadmins only). The spaces the server hides by default are then drawn dimmed with the badge "Test".
   */
  onIncludeHiddenSpacesChange?: (includeHiddenSpaces: boolean) => void;
  /** The page title; default "Drive". */
  title?: ReactNode;
  description?: ReactNode;
  /** The space shown first; default the first space in the picker's order. */
  initialSpaceId?: number;
  /** A folder to open first (a deep link); its space is read from the server. */
  initialFolderNodeId?: number;
  /** A file to open first (a deep link): its folder opens and its details drawer. */
  initialNodeId?: number;
  /** Actions next to the title. */
  headerActions?: ReactNode;
  /** The host's URL adapters (`useNextUrlStateAdapter`, `useNextDrawerUrlAdapter`); component state otherwise. */
  urlStateAdapter?: UrlStateAdapter;
  drawerUrlAdapter?: EntityDrawerUrlAdapter;
  /** pdf.js of the host for the PDF preview (without it a PDF offers its download only). */
  loadPdfJs?: PdfJsLoader;
  /** A highlighter of the host for the preview of source files (`codeHighlighterFromHighlightJs`); without it plain. */
  loadCodeHighlighter?: CodeHighlighterLoader;
  /** Draws a Markdown file as markup in the preview (`MarkdownPreview untrusted` of admin-ui `./markdown`); without it its source. */
  renderMarkdown?: MarkdownFileRenderer;
  /** Host controls next to the page actions (a usage link, a maintenance action). */
  renderAreaMaintenance?: (props: FileAreaMaintenanceSlotProps) => ReactNode;
  /** The space's settings (a drawer of the host): the manager adds a "Space settings" button that opens it. */
  renderAreaSettings?: (props: FileAreaSettingsSlotProps) => ReactNode;
  /** The label of an event type the drive does not know (host events); `null` = the built-in label. */
  formatEventType?: (type: string) => string | null | undefined;
  /** Grid or table first; default grid. */
  defaultView?: 'grid' | 'table';
  /** `page` (default): a full-height page with its header; `embedded`: inside a tab or a preview, header-less. */
  variant?: 'page' | 'embedded';
  /**
   * The host's settings of a connection behind a connected drive (and one of its released roots), as a link without
   * the host's base path: the banner of a connected drive then shows "Manage connection" (rendered with the
   * provider's link component). Without it the banner has no such link.
   */
  buildConnectionHref?: ExternalDriveConnectionHrefBuilder;
  /**
   * Group codes of our spaces (`displayGroup`, e.g. `['LIBRARY', 'PERSONAL']`) the group "Connected drives" follows
   * in the picker; without it the group comes last.
   */
  externalGroupAfter?: readonly string[];
  /**
   * The places as a navigator (from `md`; the picker below): an overview while the URL names no space, our spaces
   * (pinned, flat, in groups) and the connected drives under their connections with their states, the open place's
   * head and, for a place that cannot be read, its locked state, and one search over every place. Without it the
   * screen keeps the grouped picker.
   */
  placeNavigator?: CloudDrivePlaceNavigatorOptions;
  /**
   * The host's flow that connects a connection again (`placeNavigator` and the banner): shown as "Reconnect" to whoever
   * may, while a connection cannot be used.
   */
  buildReconnectHref?: ExternalDriveReconnectHrefBuilder;
  /** The host's page to connect another drive: the navigator's last row and the overview's empty state. */
  connectDriveHref?: string;
  /**
   * With `placeNavigator`: the head of the open space says per group (`displayGroup`) and
   * role (`roleKey`) what the space is — eyebrow, who sees it, a sentence, the tile — and switches between the spaces
   * of one parent entry (`switchRoles`: a World's Internal / Shared with partners). Keep the object stable.
   */
  spaceHead?: CloudDriveSpaceHeadOptions;
  /**
   * The space settings behind the head's gear: the title of a space of its own (`saveTitle`), a bound
   * one locked with its source (`titleLockOf`). A host `renderAreaSettings` wins. Keep the object stable.
   */
  spaceSettings?: CloudDriveSpaceSettingsOptions;
  /**
   * Options of the file search box besides its data hook (which the screen sets): `assistantName` ("Ask Mia"),
   * `onAsk`, `askLabel`, `showErrorDetails`, `onOpenPlace`, … of `FileSearchOptions` (admin-ui `./files`). Keep the object
   * stable.
   */
  fileSearch?: Omit<FileSearchOptions, 'useFileSearch'>;
}

/**
 * The drive screen: the file manager of `./files` on the drive (`useCloudDriveFileAdapter`) with a grouped, searchable
 * space picker. Folders, grid and table, upload straight to the store, details with preview, versions (restore) and
 * history, the malware status, the agents' unsaved changes, filters and orders, the trash (purge and empty for
 * managers). Needs mgamadeus/ddd-clouddrive ≥ 0.1.0-rc.10.
 *
 * With `createCloudDriveApi({ externalApiPrefix })` the connected drives of AgentConnections are listed beside the
 * spaces, in their own group: such a space runs on `useExternalDriveFileAdapter` (the provider's folders and files,
 * no trash, versions or history of ours) under a banner that names the connection, the root and the viewer's rights.
 * `space`, `path` and `file` work for it as for our spaces; `?node=<id>` names a node of our drive only.
 */
export const CloudDriveScreen = ({
  api,
  title,
  description,
  initialSpaceId,
  initialFolderNodeId,
  initialNodeId,
  headerActions,
  urlStateAdapter,
  drawerUrlAdapter,
  loadPdfJs,
  loadCodeHighlighter,
  renderMarkdown,
  renderAreaMaintenance,
  renderAreaSettings,
  formatEventType,
  defaultView,
  variant,
  buildConnectionHref,
  externalGroupAfter,
  placeNavigator,
  buildReconnectHref,
  connectDriveHref,
  includeHiddenSpaces = false,
  onIncludeHiddenSpacesChange,
  spaceHead,
  spaceSettings,
  fileSearch,
}: CloudDriveScreenProps) => {
  const { t } = useTranslate();
  const LinkComponent = useLinkComponent();
  // the default list is always read: the spaces only the list with hidden spaces names are the hidden ones (dimmed)
  const defaultSpacesQuery = api.useDriveSpacesQuery(undefined);
  const hiddenSpacesQuery = api.useDriveSpacesQuery({ includeHiddenSpaces: true }, { skip: !includeHiddenSpaces });
  // the switch keeps the default list on screen until the longer one is in
  const spacesQuery = includeHiddenSpaces && hiddenSpacesQuery.data ? hiddenSpacesQuery : defaultSpacesQuery;
  const defaultSpaceItems = defaultSpacesQuery.data?.items?.elements;
  const hiddenSpaceIds = useMemo(() => {
    if (!includeHiddenSpaces || !defaultSpaceItems) return new Set<number>();
    const listed = new Set(defaultSpaceItems.map(item => item.id));
    return new Set((hiddenSpacesQuery.data?.items?.elements ?? []).filter(item => !listed.has(item.id)).map(item => item.id));
  }, [includeHiddenSpaces, defaultSpaceItems, hiddenSpacesQuery.data]);
  // the spaces opened last (this browser): the start space and the order of the Worlds; read once after mounting, so
  // the Worlds do not move while the reader works
  const { storageKey: storageKeyOf } = useAdminUi();
  const recentStorageKey = storageKeyOf('file-manager', RECENT_DRIVE_SPACES_STORAGE_ID);
  // view, sort and columns per view, one set for every place of the drive
  const listPreferencesKey = storageKeyOf('file-manager', 'cloud-drive');
  const [recentAtStart, setRecentAtStart] = useState<number[] | null>(null);
  const recentRef = useRef<number[]>([]);
  useEffect(() => {
    const stored = parseRecentDriveSpaceIds(readStored('local', recentStorageKey));
    recentRef.current = stored;
    setRecentAtStart(stored);
  }, [recentStorageKey]);
  // the connected drives, when the host mounts their routes (staff only); a failed read leaves our spaces alone
  const listsExternalDrives = api.hasExternalDrives === true && api.audience !== 'shared';
  const externalSpacesQuery = api.useExternalDriveSpacesQuery(undefined, { skip: !listsExternalDrives });
  const ownSpaceItems = spacesQuery.data?.items?.elements;
  const externalSpaceItems = listsExternalDrives ? externalSpacesQuery.data?.items?.elements : undefined;
  const spaceItems = useMemo(
    () => (ownSpaceItems === undefined ? undefined : mergeDriveSpaceItems(ownSpaceItems, externalSpaceItems)),
    [ownSpaceItems, externalSpaceItems]
  );
  // the spaces offered before they exist (the viewer's own space): listed among the spaces, created on the first open
  const offeredSpaceItems = spacesQuery.data?.offeredSpaces?.elements;
  const placeSpaceItems = useMemo(
    () => (spaceItems === undefined ? undefined : driveSpaceItemsWithOffers(spaceItems, offeredSpaceItems)),
    [spaceItems, offeredSpaceItems]
  );
  const externalGroupLabel = t(EXTERNAL_DRIVE_GROUP_LABEL);
  const ownSectionLabel = placeNavigator?.ownSectionLabel ?? t('Our spaces', { context: 'drive-places' });
  const connections = listsExternalDrives ? externalSpacesQuery.data?.connections?.elements : undefined;
  const navigatorView = useMemo(
    () =>
      placeNavigator
        ? cloudDriveNavigatorOf(placeSpaceItems ?? [], connections, {
            ownSectionLabel,
            connectedSectionLabel: externalGroupLabel,
            pinnedDisplayGroups: placeNavigator.pinnedDisplayGroups,
            displayGroupIcons: placeNavigator.displayGroupIcons,
            roleIcons: placeNavigator.roleIcons,
            translate: (text, options) => t(text, options),
            hiddenSpaceIds,
            recentSpaceIds: recentAtStart ?? [],
            parentVisibleLimit: placeNavigator.parentVisibleLimit,
            ...(placeNavigator.parentAreaRoleKeys ? { parentAreaRoleKeys: placeNavigator.parentAreaRoleKeys } : {}),
          })
        : null,
    [placeNavigator, placeSpaceItems, connections, ownSectionLabel, externalGroupLabel, t, hiddenSpaceIds, recentAtStart]
  );
  // a connection's node shows its provider's logo
  const navigatorGroups = useMemo(
    () =>
      navigatorView?.groups.map(group => {
        const provider = navigatorView.providerByGroupKey[group.key];
        return provider ? { ...group, iconNode: <ExternalDriveProviderIcon provider={provider} className="size-[18px] text-muted-foreground" /> } : group;
      }),
    [navigatorView]
  );
  const areas = useMemo(
    () => navigatorView?.areas ?? driveAreaRefsOf(placeSpaceItems ?? [], externalGroupLabel, externalGroupAfter),
    [navigatorView, placeSpaceItems, externalGroupLabel, externalGroupAfter]
  );
  const memory = useMemoryUrlState();
  const listUrl = urlStateAdapter ?? memory.urlStateAdapter;
  const drawerUrl = drawerUrlAdapter ?? memory.drawerUrlAdapter;

  // The open space lives in the URL (`space`; the first space when absent), like the folder (`path`) and the file.
  const rawUrlSpace = listUrl.get(CLOUD_DRIVE_URL_KEYS.area);
  const urlSpace = Number(rawUrlSpace);
  // `space=offer:<key>` names an offered space: the existing one opens by id, else it is created first (once)
  const isOpeningOffer = useDriveSpaceOfferOfUrl({
    api,
    urlStateAdapter: listUrl,
    urlKey: CLOUD_DRIVE_URL_KEYS.area,
    spaces: spaceItems,
    offers: offeredSpaceItems,
    refetchSpaces: spacesQuery.refetch,
  });
  const urlSpaceId = Number.isInteger(urlSpace) && urlSpace > 0 && spaceItems?.some(item => item.id === urlSpace) ? urlSpace : null;
  // every space opened is remembered (most recent first) for the next visit
  useEffect(() => {
    if (urlSpaceId === null || recentAtStart === null || recentRef.current[0] === urlSpaceId) return;
    recentRef.current = withRecentDriveSpace(recentRef.current, urlSpaceId);
    writeStored('local', recentStorageKey, JSON.stringify(recentRef.current));
  }, [urlSpaceId, recentAtStart, recentStorageKey]);
  const initialSpace = initialSpaceId !== undefined && spaceItems?.some(item => item.id === initialSpaceId) ? initialSpaceId : null;
  // with the navigator the screen opens on the overview while the URL names no space
  const spaceId = urlSpaceId ?? initialSpace ?? (placeNavigator ? null : areas[0] ? Number(areas[0].key) : null);
  const spaceItem = spaceItems?.find(item => item.id === spaceId);
  const externalSpace = isExternalDriveSpace(spaceItem) ? spaceItem : null;
  const [appliedNodeId, setAppliedNodeId] = useState<number | null>(null);
  /** A node of our drive in this screen (the copy of a file of a connected drive): the deep link by node id. */
  const openDriveNode = useCallback(
    (driveNodeId: number) => {
      setAppliedNodeId(null);
      // a file of the connected drive still open in the drawer is no file of the space the link leads to
      drawerUrl.replace({ [CLOUD_DRIVE_URL_KEYS.file]: null });
      const updates = { [CLOUD_DRIVE_NODE_KEY]: String(driveNodeId), [CLOUD_DRIVE_URL_KEYS.tab]: null };
      if (listUrl.push) listUrl.push(updates);
      else listUrl.replace(updates);
    },
    [listUrl, drawerUrl]
  );
  // both adapters exist on every render (hooks); the open space's kind picks one. The manager is keyed by the kind
  // because the two call different hooks, and per connected drive because that adapter keeps state per drive (the
  // folders read along the start path, the pages of a list)
  // the manager may name a connected drive's space for one render before the URL reaches this screen: the drive
  // adapter then asks nothing about it (no `spaces/{id}` or `folders` request for a space it does not hold)
  const isExternalSpaceId = useCallback((driveSpaceId: number) => isExternalDriveSpace(spaceItems?.find(item => item.id === driveSpaceId)), [spaceItems]);
  const driveAdapter = useCloudDriveFileAdapter({ api, spaceId: externalSpace ? 0 : (spaceId ?? 0), isExternalSpace: isExternalSpaceId });
  const externalAdapter = useExternalDriveFileAdapter({
    api,
    spaceId: externalSpace ? externalSpace.id : 0,
    initialPath: listUrl.get(CLOUD_DRIVE_URL_KEYS.folder),
    onOpenDriveNode: openDriveNode,
    // and the other way round: a space of ours named for one render is not asked on the connected-drive routes
    isOwnSpace: driveSpaceId => spaceItems?.some(item => item.id === driveSpaceId && !isExternalDriveSpace(item)) ?? false,
    // a read refused for the place itself (also mid-call): the places are read again, the lock takes over
    onPlaceUnusable: () => void externalSpacesQuery.refetch?.(),
  });
  const adapter = externalSpace ? externalAdapter : driveAdapter;
  // a connected drive keeps its provider's trash: its navigator still offers our trash over every space (no space open)
  const driveTrashOverview = driveAdapter.capabilities?.trash?.useTrashOverview !== undefined;
  const managerAreas = useMemo(
    () => (driveTrashOverview ? areas.map(area => (isExternalSpaceId(Number(area.key)) ? { ...area, trashExcluded: true } : area)) : areas),
    [areas, driveTrashOverview, isExternalSpaceId]
  );
  // `tab=trash` without a space is the trash over every space: no start space is opened for it
  const trashWithoutSpace = driveTrashOverview && urlSpaceId === null && listUrl.get(CLOUD_DRIVE_URL_KEYS.tab) === 'trash';
  const isPartner = api.audience === 'shared';
  // the manager's own delete confirmation, worded for the provider's trash while a connected drive is open
  const hostConfirm = useConfirm();
  const externalProviderName = externalSpace ? externalDriveProviderNameOf(externalSpace.external.provider) : null;
  const managerConfirm = useCallback(
    (options: ConfirmOptions) => hostConfirm(externalProviderName === null ? options : externalDriveDeleteConfirmOf(options, externalProviderName)),
    [hostConfirm, externalProviderName]
  );

  // A deep link by node (`?node=<id>`, `initialNodeId` / `initialFolderNodeId`): its space, folder and (for a file)
  // the details drawer, once the node is known; the `node` parameter is then replaced by `space` + `path` + `file`.
  const urlNode = Number(listUrl.get(CLOUD_DRIVE_NODE_KEY));
  const urlNodeId = Number.isInteger(urlNode) && urlNode > 0 ? urlNode : null;
  const deepLinkNodeId = urlNodeId ?? initialNodeId ?? initialFolderNodeId;
  // waiting covers the write too: until the address no longer names the node, the manager is not drawn (no root first)
  const deepLinkPending = isDriveDeepLinkPending(deepLinkNodeId, appliedNodeId, urlNodeId);
  const deepLinkUnresolved = deepLinkNodeId !== undefined && appliedNodeId !== deepLinkNodeId;
  const deepLinkQuery = api.useDriveNodeQuery({ driveNodeId: deepLinkNodeId ?? 0 }, { skip: !deepLinkUnresolved });
  const deepLinkSpace = spaceItems?.find(item => item.id === deepLinkQuery.data?.driveNode.driveSpaceId);
  useEffect(() => {
    if (!deepLinkUnresolved || deepLinkNodeId === undefined) return;
    // a node that cannot be read, or whose space is not among the reader's spaces: the link is dropped, nothing waits
    if (deepLinkQuery.isError || (deepLinkQuery.data && spaceItems !== undefined && !deepLinkSpace)) {
      setAppliedNodeId(deepLinkNodeId);
      listUrl.replace({ [CLOUD_DRIVE_NODE_KEY]: null });
      return;
    }
    if (!deepLinkQuery.data || !deepLinkSpace) return;
    const deepLinkWrites = driveDeepLinkWritesOf(deepLinkQuery.data.driveNode, deepLinkSpace.rootNodeId);
    // one write of the list's address (the place and `node` removed); the drawer's file goes through the drawer's
    // adapter in the same tick (the host's URL writer merges same-tick writes into one)
    listUrl.replace({
      [CLOUD_DRIVE_NODE_KEY]: deepLinkWrites.list.node,
      [CLOUD_DRIVE_URL_KEYS.area]: deepLinkWrites.list.space,
      [CLOUD_DRIVE_URL_KEYS.folder]: deepLinkWrites.list.path,
    });
    if (deepLinkWrites.file !== null) drawerUrl.replace({ [CLOUD_DRIVE_URL_KEYS.file]: deepLinkWrites.file });
    setAppliedNodeId(deepLinkNodeId);
  }, [deepLinkUnresolved, deepLinkNodeId, deepLinkQuery.data, deepLinkQuery.isError, deepLinkSpace, spaceItems, listUrl, drawerUrl]);

  // With the navigator the screen always opens a space: while the address names
  // none, the host's initial space, else the last one used, else the start group's; the overview only when there is
  // none of them. Until the address names it the screen waits (no flash of the overview). Not before the connected
  // drives are listed: an address naming one of them would else be replaced by the start space.
  const spaceListsComplete = !(listsExternalDrives && externalSpacesQuery.isLoading);
  const startSpaceId =
    placeNavigator && spaceItems && spaceListsComplete && urlSpaceId === null && !trashWithoutSpace && !isOpeningOffer && deepLinkNodeId === undefined && !deepLinkPending && recentAtStart !== null
      ? (initialSpace ??
        startDriveSpaceIdOf(spaceItems, recentAtStart, { startDisplayGroup: placeNavigator.startDisplayGroup, pinnedDisplayGroups: placeNavigator.pinnedDisplayGroups }))
      : null;
  const awaitsStartSpace =
    Boolean(placeNavigator) && spaceItems !== undefined && urlSpaceId === null && !trashWithoutSpace && deepLinkNodeId === undefined && (recentAtStart === null || startSpaceId !== null);
  useEffect(() => {
    if (startSpaceId !== null) listUrl.replace({ [CLOUD_DRIVE_URL_KEYS.area]: String(startSpaceId) });
  }, [startSpaceId, listUrl]);

  const eventLabel = useCallback(
    (type: string) => formatEventType?.(type) ?? (DRIVE_EVENT_LABELS[type] ? t(DRIVE_EVENT_LABELS[type]) : null),
    [formatEventType, t]
  );
  const heading = title ?? t('Drive');

  // the search over every place: one hook for the screen's life, the spaces of the last render through a ref
  const searchContextRef = useRef<CloudDriveAreaSearchContext>({ spaces: [], ownLabel: ownSectionLabel });
  searchContextRef.current = { spaces: spaceItems ?? [], ownLabel: ownSectionLabel, buildReconnectHref };
  const useAreaSearch = useMemo(() => createCloudDriveAreaSearchHook(api, searchContextRef), [api]);
  const areaSearch = useMemo<FileAreaSearchOptions | undefined>(
    () =>
      placeNavigator && !isPartner
        ? {
            scopes: [
              { key: CLOUD_DRIVE_SEARCH_SCOPES.all, label: t(CLOUD_DRIVE_SEARCH_SCOPE_LABELS.all, { context: 'file-search-scope' }) },
              { key: CLOUD_DRIVE_SEARCH_SCOPES.own, label: ownSectionLabel },
              ...(listsExternalDrives ? [{ key: CLOUD_DRIVE_SEARCH_SCOPES.connected, label: externalGroupLabel }] : []),
            ],
            useAreaSearch,
          }
        : undefined,
    [placeNavigator, isPartner, useAreaSearch, t, ownSectionLabel, externalGroupLabel, listsExternalDrives]
  );
  // the file search (one field over names, content and meaning, places as tabs): an admin-ui with
  // `FileManagerProps.search` draws it and ignores `areaSearch`; an older one keeps `areaSearch`
  const fileSearchContextRef = useRef<CloudDriveFileSearchContext>({ spaces: [] });
  fileSearchContextRef.current = { spaces: spaceItems ?? [] };
  const useFileSearch = useMemo(() => createCloudDriveFileSearchHook(api, fileSearchContextRef), [api]);
  const useUploaders = useMemo(() => createCloudDriveUploadersHook(api, fileSearchContextRef), [api]);
  const connectedDriveKeysOfSearch = useMemo(
    () => (spaceItems ?? []).filter(space => isExternalDriveSpace(space) && space.external.status === 'CONNECTED').map(space => space.id),
    [spaceItems]
  );
  const fileSearchProps = useMemo(() => {
    if (!areaSearch) return {};
    // the source, space, uploaded-by, created and origin filters (admin-ui with `FileSearchOptions.filters`; an older
    // one ignores them): every filter the drive applies; a connected drive names uploader and origin as not applied.
    // A host's `fileSearch.filters` wins key by key.
    const searchFilters = {
      ...(listsExternalDrives && connectedDriveKeysOfSearch.length > 0 ? { sources: { connectedDriveKeys: connectedDriveKeysOfSearch } } : {}),
      spaces: true,
      uploadedByMe: true,
      useUploaders,
      created: true,
      origins: true,
      ...((fileSearch as { filters?: Record<string, unknown> } | undefined)?.filters ?? {}),
    };
    const filtersOption = { filters: searchFilters };
    return { search: { ...fileSearch, ...filtersOption, useFileSearch, ...(listsExternalDrives ? { connectedDrives: { label: externalGroupLabel } } : {}) } };
  }, [areaSearch, useFileSearch, useUploaders, connectedDriveKeysOfSearch, listsExternalDrives, externalGroupLabel, fileSearch]);
  const places = useMemo(
    () => (placeNavigator ? cloudDrivePlacesOf(placeSpaceItems ?? [], connections, placeNavigator.pinnedDisplayGroups, placeNavigator.displayGroupIcons) : null),
    [placeNavigator, placeSpaceItems, connections]
  );
  // the navigator's last row: an action row in brand ink, a row of the navigator (its icon on the rows' left edge)
  const navigatorFooter = connectDriveHref && listsExternalDrives ? (
    <LinkComponent href={connectDriveHref} data-tree-row="" className={cn(FILE_NAVIGATOR_ROW_CLASS, 'font-semibold text-brand-ink')}>
      <Plus aria-hidden className={FILE_NAVIGATOR_ICON_CLASS} />
      <span className="min-w-0 truncate">{t('Connect a drive')}</span>
    </LinkComponent>
  ) : null;
  // the navigator's foot: "Show test spaces" (the host passes the handler to superadmins only)
  const navigatorBottom =
    onIncludeHiddenSpacesChange && !isPartner ? (
      <label className="flex h-9 cursor-pointer items-center gap-3 px-3 text-[13px] font-medium text-foreground">
        <FlaskRound aria-hidden className={cn(FILE_NAVIGATOR_ICON_CLASS, 'text-muted-foreground')} />
        <span className="min-w-0 flex-1 truncate">{t('Show test spaces', { context: 'drive-places' })}</span>
        <Switch
          checked={includeHiddenSpaces}
          onCheckedChange={checked => onIncludeHiddenSpacesChange(checked)}
          className="h-[22px] w-9 px-0.5"
        />
      </label>
    ) : null;

  // the head of the open space: it replaces the page title and the drive's banner
  const selectSpace = useCallback(
    (driveSpaceId: number) => {
      const updates = { [CLOUD_DRIVE_URL_KEYS.area]: String(driveSpaceId), [CLOUD_DRIVE_URL_KEYS.folder]: null, [CLOUD_DRIVE_URL_KEYS.tab]: null };
      if (listUrl.push) listUrl.push(updates);
      else listUrl.replace(updates);
    },
    [listUrl]
  );
  const tileOfSpace = useCallback((space: { id: number }) => areas.find(area => String(area.key) === String(space.id))?.iconKind ?? null, [areas]);
  const areaHead = useCloudDriveAreaHead({
    api,
    spaces: spaceItems ?? [],
    space: spaceItem,
    texts: spaceHead,
    fallbackTileOf: tileOfSpace,
    onSelectSpace: selectSpace,
    buildConnectionHref,
    buildReconnectHref,
  });
  const refetchSpaces = spacesQuery.refetch;
  const renderSpaceSettings = useMemo(
    () =>
      spaceSettings && spaceItem
        ? ({ open, onClose }: FileAreaSettingsSlotProps) => (
            <CloudDriveSpaceSettingsDialog
              open={open}
              onOpenChange={next => !next && onClose()}
              space={spaceItem}
              options={spaceSettings}
              texts={spaceHead}
              fallbackTile={tileOfSpace(spaceItem)}
              onSaved={() => void refetchSpaces()}
            />
          )
        : undefined,
    [spaceSettings, spaceItem, spaceHead, tileOfSpace, refetchSpaces]
  );

  // the connected drives are awaited too: a link into one must not open another space first
  if (spacesQuery.isLoading || (listsExternalDrives && externalSpacesQuery.isLoading) || deepLinkPending || awaitsStartSpace || isOpeningOffer) {
    // with the navigator no page title: the place's head takes its spot once a place is open
    return placeNavigator ? (
      <div className={cn('flex flex-col gap-3', PAGE_INSET_CLASS)} aria-busy="true">
        <div className="flex items-center gap-3.5">
          <Skeleton className="size-12 rounded-[14px]" />
          <div className="flex flex-col gap-2">
            <Skeleton className="h-3 w-48" />
            <Skeleton className="h-7 w-72" />
          </div>
        </div>
        <Skeleton className="h-4 w-96 max-w-full" />
        <Skeleton className="h-10 w-full max-w-2xl rounded-full" />
        <Skeleton className="h-64 w-full rounded-3xl" />
      </div>
    ) : (
      <div className="space-y-4">
        <PageHeader title={heading} description={description} actions={headerActions} />
        <Skeleton className="h-10 w-72" />
        <Skeleton className="h-64 w-full" />
      </div>
    );
  }
  if (spaceItems === undefined || (spaceId === null && !placeNavigator)) {
    return (
      <div className="space-y-4">
        <PageHeader title={heading} description={description} actions={headerActions} />
        <Card>
          <CardContent className="py-10 text-center text-sm text-muted-foreground">
            {spacesQuery.isError
              ? t('The spaces could not be loaded.')
              : spaceItems === undefined && spacesQuery.data
                ? t('This drive needs mgamadeus/ddd-clouddrive 0.1.0-rc.10 or newer on the server.')
                : t('There is no space you may read.')}
          </CardContent>
        </Card>
      </div>
    );
  }

  return (
    <ConfirmContext.Provider value={managerConfirm}>
      <FileManager
        key={externalSpace ? `external-drive-${externalSpace.id}` : 'drive'}
        adapter={adapter}
        variant={variant}
        areas={managerAreas}
        urlKeys={CLOUD_DRIVE_URL_KEYS}
        preferencesStorageKey={listPreferencesKey}
        title={heading}
        description={description}
        headerActions={headerActions}
        // a connected drive: the level the server reports decides too (a place set to read only offers no write)
        canWrite={(spaceItem?.canWrite ?? false) && (!externalSpace || externalDriveSpaceRightsOf(externalSpace.external).canWrite)}
        urlStateAdapter={listUrl}
        drawerUrlAdapter={drawerUrl}
        loadPdfJs={loadPdfJs}
        loadCodeHighlighter={loadCodeHighlighter}
        renderMarkdown={renderMarkdown}
        defaultView={defaultView}
        renderAreaPicker={
          navigatorView
            ? props => <CloudDriveSpacePicker {...props} spaces={spaceItems} />
            : props => (
                <div className="space-y-3">
                  <CloudDriveSpacePicker {...props} spaces={spaceItems} />
                  {externalSpace && <ExternalDriveSpaceBanner api={api} space={externalSpace} buildConnectionHref={buildConnectionHref} buildReconnectHref={buildReconnectHref} />}
                </div>
              )
        }
        navigator={
          navigatorView
            ? { sections: navigatorView.sections, groups: navigatorGroups, footer: navigatorFooter, bottom: navigatorBottom, showOverviewEntry: false }
            : undefined
        }
        renderOverview={
          places
            ? ({ onSelectArea }) => (
                <CloudDriveOverview
                  places={places}
                  ownLabel={ownSectionLabel}
                  connectedLabel={externalGroupLabel}
                  displayGroupIcons={placeNavigator?.displayGroupIcons}
                  onSelectArea={onSelectArea}
                  listsExternalDrives={listsExternalDrives}
                  isExternalLoading={externalSpacesQuery.isLoading}
                  isExternalError={externalSpacesQuery.isError}
                  onRetryExternal={() => void externalSpacesQuery.refetch?.()}
                  buildConnectionHref={buildConnectionHref}
                  buildReconnectHref={buildReconnectHref}
                  connectDriveHref={connectDriveHref}
                />
              )
            : undefined
        }
        // the place's head on the page ground, instead of the page title and the banner
        areaHead={navigatorView && areaHead ? areaHead : undefined}
        renderAreaLock={
          navigatorView && externalSpace && externalSpace.external.status !== 'CONNECTED'
            ? () => <ExternalDrivePlaceLock place={externalSpace} buildReconnectHref={buildReconnectHref} />
            : undefined
        }
        areaSearch={areaSearch}
        {...fileSearchProps}
        renderAreaMaintenance={isPartner || externalSpace ? undefined : renderAreaMaintenance}
        renderAreaSettings={isPartner || externalSpace ? undefined : (renderAreaSettings ?? renderSpaceSettings)}
        formatEventType={eventLabel}
        // a locked place of a connected drive reads nothing: its lock says why, no "you may read" above it
        readOnlyNotice={
          externalSpace && externalSpace.external.status !== 'CONNECTED'
            ? undefined
            : externalSpace
              ? t(externalDriveReadOnlyNoticeOf(externalSpace.external))
              : t('You may read this space, but not change it.')
        }
      />
    </ConfirmContext.Provider>
  );
};
