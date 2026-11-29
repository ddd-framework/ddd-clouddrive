'use client';

import { type ReactNode, useCallback, useEffect, useMemo, useState } from 'react';

import { FileManager, type FileAreaMaintenanceSlotProps, type FileAreaSettingsSlotProps } from '@mgamadeus/ddd-admin-ui/files';
import type { CodeHighlighterLoader, MarkdownFileRenderer, PdfJsLoader } from '@mgamadeus/ddd-admin-ui/files';
import { useTranslate } from '@mgamadeus/ddd-admin-ui/i18n';
import type { EntityDrawerUrlAdapter } from '@mgamadeus/ddd-admin-ui/logic/pure';
import type { UrlStateAdapter } from '@mgamadeus/ddd-admin-ui/logic/pure';
import { type ConfirmOptions, ConfirmContext, useConfirm, useMemoryUrlState } from '@mgamadeus/ddd-admin-ui/logic';
import { PageHeader } from '@mgamadeus/ddd-admin-ui/page';
import { Card, CardContent } from '@mgamadeus/ddd-admin-ui/primitives';
import { Skeleton } from '@mgamadeus/ddd-admin-ui/primitives';
import type { CloudDriveApi } from '../api.ts';
import { CloudDriveSpacePicker } from './CloudDriveSpacePicker.tsx';
import { DRIVE_EVENT_LABELS, driveFolderIdOf } from './driveFileMapping.ts';
import { externalDriveDeleteConfirmOf } from './externalDriveActions.ts';
import { EXTERNAL_DRIVE_GROUP_LABEL, driveAreaRefsOf, externalDriveProviderNameOf, isExternalDriveSpace, mergeDriveSpaceItems } from './externalDriveMapping.ts';
import { type ExternalDriveConnectionHrefBuilder, ExternalDriveSpaceBanner } from './ExternalDriveSpaceBanner.tsx';
import { useCloudDriveFileAdapter } from './useCloudDriveFileAdapter.ts';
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

export interface CloudDriveScreenProps {
  api: CloudDriveApi;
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
}: CloudDriveScreenProps) => {
  const { t } = useTranslate();
  const spacesQuery = api.useDriveSpacesQuery();
  // the connected drives, when the host mounts their routes (staff only); a failed read leaves our spaces alone
  const listsExternalDrives = api.hasExternalDrives === true && api.audience !== 'shared';
  const externalSpacesQuery = api.useExternalDriveSpacesQuery(undefined, { skip: !listsExternalDrives });
  const ownSpaceItems = spacesQuery.data?.items?.elements;
  const externalSpaceItems = listsExternalDrives ? externalSpacesQuery.data?.items?.elements : undefined;
  const spaceItems = useMemo(
    () => (ownSpaceItems === undefined ? undefined : mergeDriveSpaceItems(ownSpaceItems, externalSpaceItems)),
    [ownSpaceItems, externalSpaceItems]
  );
  const externalGroupLabel = t(EXTERNAL_DRIVE_GROUP_LABEL);
  const areas = useMemo(
    () => driveAreaRefsOf(spaceItems ?? [], externalGroupLabel, externalGroupAfter),
    [spaceItems, externalGroupLabel, externalGroupAfter]
  );
  const memory = useMemoryUrlState();
  const listUrl = urlStateAdapter ?? memory.urlStateAdapter;
  const drawerUrl = drawerUrlAdapter ?? memory.drawerUrlAdapter;

  // The open space lives in the URL (`space`; the first space when absent), like the folder (`path`) and the file.
  const urlSpace = Number(listUrl.get(CLOUD_DRIVE_URL_KEYS.area));
  const urlSpaceId = Number.isInteger(urlSpace) && urlSpace > 0 && spaceItems?.some(item => item.id === urlSpace) ? urlSpace : null;
  const initialSpace = initialSpaceId !== undefined && spaceItems?.some(item => item.id === initialSpaceId) ? initialSpaceId : null;
  const spaceId = urlSpaceId ?? initialSpace ?? (areas[0] ? Number(areas[0].key) : null);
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
  const driveAdapter = useCloudDriveFileAdapter({ api, spaceId: externalSpace ? 0 : (spaceId ?? 0) });
  const externalAdapter = useExternalDriveFileAdapter({
    api,
    spaceId: externalSpace ? externalSpace.id : 0,
    initialPath: listUrl.get(CLOUD_DRIVE_URL_KEYS.folder),
    onOpenDriveNode: openDriveNode,
  });
  const adapter = externalSpace ? externalAdapter : driveAdapter;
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
  const deepLinkNodeId = Number.isInteger(urlNode) && urlNode > 0 ? urlNode : (initialNodeId ?? initialFolderNodeId);
  const deepLinkPending = deepLinkNodeId !== undefined && appliedNodeId !== deepLinkNodeId;
  const deepLinkQuery = api.useDriveNodeQuery({ driveNodeId: deepLinkNodeId ?? 0 }, { skip: !deepLinkPending });
  const deepLinkSpace = spaceItems?.find(item => item.id === deepLinkQuery.data?.driveNode.driveSpaceId);
  useEffect(() => {
    if (!deepLinkPending || deepLinkNodeId === undefined) return;
    if (deepLinkQuery.isError) {
      setAppliedNodeId(deepLinkNodeId);
      listUrl.replace({ [CLOUD_DRIVE_NODE_KEY]: null });
      return;
    }
    if (!deepLinkQuery.data || !deepLinkSpace) return;
    const { driveNode } = deepLinkQuery.data;
    const isFolder = driveNode.nodeType === 'FOLDER';
    const folderId = isFolder ? driveFolderIdOf(driveNode.id, deepLinkSpace.rootNodeId) : driveFolderIdOf(driveNode.parentNodeId, deepLinkSpace.rootNodeId);
    listUrl.replace({
      [CLOUD_DRIVE_NODE_KEY]: null,
      [CLOUD_DRIVE_URL_KEYS.area]: String(driveNode.driveSpaceId),
      [CLOUD_DRIVE_URL_KEYS.folder]: folderId === null ? null : String(folderId),
    });
    if (!isFolder) drawerUrl.replace({ [CLOUD_DRIVE_URL_KEYS.file]: String(driveNode.id) });
    setAppliedNodeId(deepLinkNodeId);
  }, [deepLinkPending, deepLinkNodeId, deepLinkQuery.data, deepLinkQuery.isError, deepLinkSpace, listUrl, drawerUrl]);

  const eventLabel = useCallback(
    (type: string) => formatEventType?.(type) ?? (DRIVE_EVENT_LABELS[type] ? t(DRIVE_EVENT_LABELS[type]) : null),
    [formatEventType, t]
  );
  const heading = title ?? t('Drive');

  // the connected drives are awaited too: a link into one must not open another space first
  if (spacesQuery.isLoading || (listsExternalDrives && externalSpacesQuery.isLoading) || (deepLinkPending && deepLinkQuery.isLoading)) {
    return (
      <div className="space-y-4">
        <PageHeader title={heading} description={description} actions={headerActions} />
        <Skeleton className="h-10 w-72" />
        <Skeleton className="h-64 w-full" />
      </div>
    );
  }
  if (spaceId === null || spaceItems === undefined) {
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
        areas={areas}
        urlKeys={CLOUD_DRIVE_URL_KEYS}
        title={heading}
        description={description}
        headerActions={headerActions}
        canWrite={spaceItem?.canWrite ?? false}
        urlStateAdapter={listUrl}
        drawerUrlAdapter={drawerUrl}
        loadPdfJs={loadPdfJs}
        loadCodeHighlighter={loadCodeHighlighter}
        renderMarkdown={renderMarkdown}
        defaultView={defaultView}
        renderAreaPicker={props => (
          <div className="space-y-3">
            <CloudDriveSpacePicker {...props} spaces={spaceItems} />
            {externalSpace && <ExternalDriveSpaceBanner api={api} space={externalSpace} buildConnectionHref={buildConnectionHref} />}
          </div>
        )}
        renderAreaMaintenance={isPartner || externalSpace ? undefined : renderAreaMaintenance}
        renderAreaSettings={isPartner || externalSpace ? undefined : renderAreaSettings}
        formatEventType={eventLabel}
        readOnlyNotice={t('You may read this space, but not change it.')}
      />
    </ConfirmContext.Provider>
  );
};
