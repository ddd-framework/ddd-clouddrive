'use client';

import { ExternalLink } from 'lucide-react';
import { type ComponentType, useEffect, useState } from 'react';

import {
  type CanvasBodyProps,
  referenceOfCanvasInstanceId,
  useCanvasLabel,
  useCanvasTitleSlot,
  useConversationWidgetContext,
} from '@mgamadeus/ddd-agents/renderer';
import { FileFamilyIcon, type FilePreviewLoaders, FileViewer, type FileViewerHeaderVariant } from '@mgamadeus/ddd-admin-ui/files';
import { useTranslate } from '@mgamadeus/ddd-admin-ui/i18n';
import { Button, Skeleton, Tooltip, TooltipContent, TooltipTrigger, useLinkComponent } from '@mgamadeus/ddd-admin-ui/primitives';
import type { CloudDriveApi } from '../api.ts';
import { useCloudDriveFileAdapter } from '../screen/useCloudDriveFileAdapter.ts';
import {
  type CloudDriveFileLocation,
  canvasLabelOfDriveNode,
  driveNodeIdOfCanvasReference,
  fileLocationOfDriveNode,
  splitCloudDriveFileCanvasReference,
  titleSlotForRowWidth,
} from './cloudDriveFileCanvas.ts';
import { buildDriveScreenHref } from '../agents/driveScreenHref.ts';

export interface CloudDriveFileCanvasOptions extends FilePreviewLoaders {
  /** `createCloudDriveApi(…)` of the host: the canvas reads the file, its versions and its content through it. */
  api: CloudDriveApi;
  /**
   * The route the host mounted the drive screen at, for "Show in the drive" (default `/drive`); `null` shows no such
   * link.
   */
  screenRoute?: string | null;
  /**
   * The look of the viewer's head (`FileViewer` `headerVariant`): `row` (default) the compact row with labelled
   * buttons; `title` the card head (large name, facts line, icon buttons with a tooltip, ⋯ menu), for a host that frames
   * the canvas as a card.
   */
  fileHeaderVariant?: FileViewerHeaderVariant;
}

interface CloudDriveFileViewerProps extends CloudDriveFileCanvasOptions {
  spaceId: number;
  driveNodeId: number;
  /** The folder the file sits in (`DriveNode.parentNodeId`): named in the eyebrow of the `title` head. */
  parentNodeId: number | null;
  /** Where the viewer opens the file (a search hit's page, slide or line); null at the start. */
  openAt?: CloudDriveFileLocation | null;
}

/**
 * The pane's title slot while its row is wide enough for the viewer's head ({@see titleSlotForRowWidth}); the row is
 * measured, so a pane pulled narrow (or the overlay of a phone) gets the head back as the viewer's own first row.
 */
const useWideTitleSlot = (headerVariant: FileViewerHeaderVariant): HTMLElement | null => {
  const titleSlot = useCanvasTitleSlot();
  const [rowWidth, setRowWidth] = useState<number | null>(null);
  useEffect(() => {
    const row = titleSlot?.parentElement ?? null;
    if (row === null) {
      setRowWidth(null);
      return undefined;
    }
    setRowWidth(row.getBoundingClientRect().width);
    const resizeObserver = new ResizeObserver(entries => setRowWidth(entries[0]?.contentRect.width ?? null));
    resizeObserver.observe(row);
    return () => resizeObserver.disconnect();
  }, [titleSlot]);
  return titleSlotForRowWidth(titleSlot, rowWidth, headerVariant);
};

/** The viewer once the file's space is known: the file manager's adapter of that space feeds `FileViewer`. */
const CloudDriveFileViewer = ({
  api,
  spaceId,
  driveNodeId,
  parentNodeId,
  screenRoute = '/drive',
  fileHeaderVariant = 'row',
  loadPdfJs,
  loadCodeHighlighter,
  renderMarkdown,
  openAt = null,
}: CloudDriveFileViewerProps) => {
  const { t } = useTranslate();
  // the host's router link (`AdminUiProvider.linkComponent`): the route is given without the app's base path
  const LinkComponent = useLinkComponent();
  // a text saved here is noted in the conversation the canvas belongs to (the server writes the note)
  const { conversationId } = useConversationWidgetContext();
  const adapter = useCloudDriveFileAdapter({ api, spaceId, agentConversationId: conversationId ?? null });
  // the viewer's right on the file's space decides whether a text file offers "Edit"; the server checks it again
  const spaceQuery = api.useDriveSpaceQuery({ driveSpaceId: spaceId });
  const canWrite = spaceQuery.data?.item?.id === spaceId && spaceQuery.data.item.canWrite === true;
  // the `title` head's eyebrow says where the file lies ("File · My files › reports"): the space's name, and the
  // folder unless it is the space's root, both read through the routes the canvas reads anyway
  const space = spaceQuery.data?.item?.id === spaceId ? spaceQuery.data.item : null;
  const rootNodeId = space?.rootNodeId ?? spaceQuery.data?.driveSpace?.rootNodeId ?? null;
  const isInSubfolder = fileHeaderVariant === 'title' && parentNodeId !== null && rootNodeId !== null && parentNodeId !== rootNodeId;
  const folderQuery = api.useDriveNodeQuery({ driveNodeId: parentNodeId ?? 0 }, { skip: !isInSubfolder });
  const folder = isInSubfolder && folderQuery.data?.item?.id === parentNodeId ? folderQuery.data.item : null;
  const location =
    fileHeaderVariant === 'title'
      ? fileLocationOfDriveNode({
          spaceName: space ? space.displayName || space.title : null,
          // in a subfolder the eyebrow waits for its name, so it does not change under the reader's eyes
          folderName: folder?.nodeType === 'FOLDER' ? folder.name : null,
        })
      : null;
  const eyebrow =
    location === null || (isInSubfolder && folder === null) ? undefined : t('File · %location%', { replacements: { location } });
  // the canvas pane's title row beside its close button (behaviour `titleBesideCloseButton`): the viewer's head goes
  // there while the row is wide enough, else it stays the viewer's first row
  const titleSlot = useWideTitleSlot(fileHeaderVariant);
  const driveScreenHref = screenRoute === null ? null : buildDriveScreenHref({ node: driveNodeId }, screenRoute);
  const showInDriveLabel = t('Show in the drive');
  return (
    <FileViewer
      headerContainer={titleSlot}
      headerVariant={fileHeaderVariant}
      eyebrow={eyebrow}
      adapter={adapter}
      fileId={driveNodeId}
      canWrite={canWrite}
      loadPdfJs={loadPdfJs}
      loadCodeHighlighter={loadCodeHighlighter}
      renderMarkdown={renderMarkdown}
      // `openAt` is read by admin-ui ≥ 0.22.0; an older viewer ignores it and opens at the start
      {...({ openAt } as Record<string, unknown>)}
      actions={
        driveScreenHref === null ? undefined : fileHeaderVariant === 'title' ? (
          // the card head's icon button, round and tinted like the head's own (admin-ui `FileViewerHeadIconButton`):
          // the label is its accessible name and its tooltip
          <Tooltip>
            <TooltipTrigger asChild>
              <Button asChild variant="ghost" size="icon" className="size-[34px] rounded-full bg-tint text-foreground hover:bg-tint-strong">
                <LinkComponent href={driveScreenHref} aria-label={showInDriveLabel}>
                  <ExternalLink />
                </LinkComponent>
              </Button>
            </TooltipTrigger>
            <TooltipContent>{showInDriveLabel}</TooltipContent>
          </Tooltip>
        ) : (
          <Button asChild variant="ghost" size="sm">
            <LinkComponent href={driveScreenHref}>
              <ExternalLink />
              {showInDriveLabel}
            </LinkComponent>
          </Button>
        )
      }
    />
  );
};

interface CloudDriveFileCanvasProps extends CloudDriveFileCanvasOptions {
  /** The node the canvas pointer names; `null` for a pointer that names none. */
  driveNodeId: number | null;
  /** Where to open the file (the pointer's place: a search hit's page, slide or line); absent or null at the start. */
  openAt?: CloudDriveFileLocation | null;
}

/**
 * One drive file in the canvas: the node is read under the viewer's rights (its space decides the adapter), then the
 * viewer of `@mgamadeus/ddd-admin-ui/files` shows it — preview, version choice, download, and "Edit" for a text file
 * in a space the viewer may write. A node that is gone, not readable or a folder says so; nothing is shown from the
 * pointer itself.
 */
export const CloudDriveFileCanvas = ({ driveNodeId, openAt = null, ...options }: CloudDriveFileCanvasProps) => {
  const { t } = useTranslate();
  const nodeQuery = options.api.useDriveNodeQuery({ driveNodeId: driveNodeId ?? 0 }, { skip: driveNodeId === null });
  const item = nodeQuery.data?.item ?? null;
  const isThisFile = item !== null && item.id === driveNodeId && item.nodeType === 'FILE';
  // the file's name for a host that frames the canvas with a tab or a head (`sideLabel` of its SplitView)
  useCanvasLabel(canvasLabelOfDriveNode(item, driveNodeId, 'FILE'));

  if (driveNodeId !== null && isThisFile) {
    return (
      <div data-slot="cloud-drive-file-canvas" className="flex h-full min-h-0 flex-col px-3 pb-3">
        <CloudDriveFileViewer {...options} spaceId={item.driveSpaceId} driveNodeId={driveNodeId} parentNodeId={item.parentNodeId ?? null} openAt={openAt} />
      </div>
    );
  }
  if (driveNodeId !== null && !nodeQuery.isError && (item === null || item.id !== driveNodeId)) {
    return (
      <div className="flex h-full min-h-0 flex-col gap-3 px-3 pb-3" aria-busy>
        <Skeleton className="h-9 w-2/3" />
        <Skeleton className="min-h-56 w-full flex-1 rounded-xl" />
      </div>
    );
  }
  return (
    <div className="px-3 pb-3">
      <div className="flex flex-col items-center gap-3 rounded-xl bg-tint px-6 py-8 text-center">
        <FileFamilyIcon family="OTHER" size="lg" />
        <p className="max-w-sm text-[13px] text-muted-foreground">{t('This file is not available. It was removed, or you may not open it.')}</p>
      </div>
    </div>
  );
};

/**
 * The canvas body of `registerCanvasKind` for the file canvas: the pointer's instance id carries the file's reference
 * (`canvasInstanceIdForReference`) and, for a search hit, the place to open at (`drive/812/at/page-3`,
 * `splitCloudDriveFileCanvasReference`), nothing else.
 */
export const createCloudDriveFileCanvasBody = (options: CloudDriveFileCanvasOptions): ComponentType<CanvasBodyProps> => {
  const CloudDriveFileCanvasBody = ({ canvas }: CanvasBodyProps) => {
    const { reference, location } = splitCloudDriveFileCanvasReference(referenceOfCanvasInstanceId(canvas.instanceId));
    return <CloudDriveFileCanvas {...options} driveNodeId={driveNodeIdOfCanvasReference(reference)} openAt={location} />;
  };
  return CloudDriveFileCanvasBody;
};
