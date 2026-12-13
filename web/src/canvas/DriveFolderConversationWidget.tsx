'use client';

import { type ComponentType, type ReactNode, useEffect, useState } from 'react';

import {
  canvasInstanceIdForReference,
  messageAnchor,
  type PayloadConversationWidgetProps,
  sameCanvasIdentity,
  useConversationWidgetContext,
} from '@mgamadeus/ddd-agents/renderer';
import { DEFAULT_AGENTS_TEXTS, getWidgetSelfHydrationKeyFieldName, useAgentsTexts } from '@mgamadeus/ddd-agents/provider';
import { CanvasLauncherWidget } from '@mgamadeus/ddd-agents/widgets';
import { FileFamilyIcon, fileFamilyOfContentType, formatBytes } from '@mgamadeus/ddd-admin-ui/files';
import { useTranslate } from '@mgamadeus/ddd-admin-ui/i18n';
import type { CloudDriveApi } from '../api.ts';
import {
  CLOUD_DRIVE_FOLDER_CANVAS_ID,
  type DriveFolderWidgetFacts,
  type DriveFolderWidgetFields,
  hiddenDriveFolderEntryCountOf,
  parseDriveFolderWidgetPayload,
} from './cloudDriveFileCanvas.ts';
import { thumbnailRetryDelayMsOf } from './thumbnailRetry.ts';
import { buildDriveFolderCardCountsText, type DriveFolderCardTranslate, selectDriveFolderCardTranslate } from './driveFolderCardTexts.ts';
import {
  buildDriveFolderFactsLoaderInput,
  DRIVE_FOLDER_FACTS_LISTED_ENTRIES,
  type DriveFolderFactsLoader,
  type DriveFolderFactsLoaderInput,
  driveFolderAgentSpaceKeyOf,
  driveFolderFactsOfDriveNodes,
  driveFolderFactsOfExternalItems,
  loadDriveFolderFactsOnce,
} from './driveFolderFactsFallback.ts';
import styles from './DriveFolderConversationWidget.module.css';

/** The folder of the card's badge (the drawing of the `DriveFiles` rows of ddd-agents). */
const FolderGlyph = () => (
  <svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false" data-slot="drive-folder-glyph">
    <path
      fill="currentColor"
      d="M3 6.5A2.5 2.5 0 0 1 5.5 4h3.6c.6 0 1.2.24 1.65.66L12.2 6H18.5A2.5 2.5 0 0 1 21 8.5v9A2.5 2.5 0 0 1 18.5 20h-13A2.5 2.5 0 0 1 3 17.5v-11Z"
    />
  </svg>
);

/** What a host's own thumbnail row gets (`renderThumbnailRow`). */
export interface DriveFolderThumbnailRowProps {
  folder: DriveFolderWidgetFields;
  facts: DriveFolderWidgetFacts;
  /** The thumbnail URL of each picture by its reference (short-lived; read under the viewer's rights). */
  thumbnailUrlsByReference: Readonly<Record<string, string>>;
}

export interface DriveFolderConversationWidgetOptions {
  /**
   * `createCloudDriveApi(…)` of the host: the pictures of the thumbnail row are read through it (`POST /cards`, under
   * the viewer's rights). Without it every thumbnail is drawn as its file type.
   */
  api?: CloudDriveApi | null;
  /** The host's own thumbnail row in place of the package's (the card, its counts and its open state stay). */
  renderThumbnailRow?: (props: DriveFolderThumbnailRowProps) => ReactNode;
  /**
   * The host's reader of a folder's facts for a block without counts (written before 0.16.0), in place of the first
   * listing page through `api`; read once per folder (`loadDriveFolderFactsOnce`). Without it and without `api` such a
   * block keeps the bare card. It gets one argument object: the block's folder fields plus its agent space
   * (`agentSpaceKey` under the host's block field, e.g. `locationId`) and the folder's id (`folderId`).
   */
  loadFolderFacts?: DriveFolderFactsLoader | null;
  /**
   * The host's translation function of the card's texts (the counts as ICU plurals, "More than %counts%", "Opened";
   * context `drive-folder-card`, keys in `i18n-keys.json`), in the shape of admin-ui's `translateText(text, { context,
   * count, replacements })`; it wins over both defaults. Default: the chat's own text function
   * (`AgentsEnvironment.texts`, the source of the launcher part) when the chat has texts loaded, else admin-ui's
   * translation store (`useTranslate`).
   */
  translate?: DriveFolderCardTranslate | null;
}

/** The facts of a block without them, read through the host's loader (once per folder and loader). */
const useLoadedFolderFacts = (loadFolderFacts: DriveFolderFactsLoader | null, input: DriveFolderFactsLoaderInput | null): DriveFolderWidgetFacts | null => {
  const [loaded, setLoaded] = useState<{ loadKey: string; facts: DriveFolderWidgetFacts | null } | null>(null);
  const inputToLoad = loadFolderFacts !== null && input !== null && input.facts === null ? input : null;
  const loadKey = inputToLoad === null ? null : `${inputToLoad.reference}|${inputToLoad.agentSpaceKey ?? ''}`;
  useEffect(() => {
    if (loadFolderFacts === null || inputToLoad === null || loadKey === null) return undefined;
    let isCurrent = true;
    void loadDriveFolderFactsOnce(loadFolderFacts, inputToLoad).then(facts => {
      if (isCurrent) setLoaded({ loadKey, facts });
    });
    return () => {
      isCurrent = false;
    };
    // the folder is named by its reference and its agent space; a new payload object of the same folder reads nothing again
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [loadFolderFacts, loadKey]);
  return loadKey !== null && loaded?.loadKey === loadKey ? loaded.facts : null;
};

/**
 * The facts of a block without them, read through the host's api: the folder's first listing page (of our drive, or
 * of a connected drive after its item), cached per folder by the api's query cache. Nothing while `folder` is `null`.
 */
const useListedFolderFacts = (api: CloudDriveApi, folder: DriveFolderWidgetFields | null): DriveFolderWidgetFacts | null => {
  const driveNodeId = folder?.driveNodeId ?? null;
  const externalItemId = folder?.externalItemId ?? null;
  const knownSpaceId = folder?.driveSpaceId ?? null;
  // a block without its space: the node names it
  const nodeQuery = api.useDriveNodeQuery({ driveNodeId: driveNodeId ?? 0 }, { skip: driveNodeId === null || knownSpaceId !== null });
  const node = nodeQuery.data?.driveNode;
  const driveSpaceId = knownSpaceId ?? (node !== undefined && node.id === driveNodeId ? node.driveSpaceId : null);
  const childrenQuery = api.useDriveChildrenQuery(
    { driveSpaceId: driveSpaceId ?? 0, folderNodeId: driveNodeId, limit: DRIVE_FOLDER_FACTS_LISTED_ENTRIES, includeSystem: false },
    { skip: driveNodeId === null || driveSpaceId === null }
  );
  // a folder of a connected drive: its item names the space and whether it is the root
  const itemQuery = api.useExternalDriveItemQuery({ driveExternalItemId: externalItemId ?? 0 }, { skip: externalItemId === null });
  const item = itemQuery.data?.item;
  const folderItem = item !== undefined && item.id === externalItemId && item.nodeType === 'FOLDER' ? item : null;
  const isRootItem = folderItem !== null && (folderItem.parentNodeId === null || folderItem.parentNodeId === undefined);
  const externalChildrenQuery = api.useExternalDriveChildrenQuery(
    { driveSpaceId: folderItem?.driveSpaceId ?? 0, parentItemId: isRootItem ? null : externalItemId, limit: DRIVE_FOLDER_FACTS_LISTED_ENTRIES },
    { skip: folderItem === null }
  );
  if (driveNodeId !== null) {
    const listing = childrenQuery.data;
    return listing ? driveFolderFactsOfDriveNodes(listing.driveNodes?.elements ?? [], Boolean(listing.nextCursor)) : null;
  }
  if (externalItemId !== null) {
    const listing = externalChildrenQuery.data;
    return listing ? driveFolderFactsOfExternalItems(listing.items?.elements ?? [], Boolean(listing.nextCursor)) : null;
  }
  return null;
};

const NO_THUMBNAIL_URLS: Readonly<Record<string, string>> = {};

/** The pictures' thumbnail URLs through the cards route; nothing without an api or without pictures. */
const useThumbnailUrls = (api: CloudDriveApi | null | undefined, facts: DriveFolderWidgetFacts | null): Readonly<Record<string, string>> => {
  const pictureReferences = facts?.thumbnails.filter(thumbnail => thumbnail.isPicture).map(thumbnail => thumbnail.reference) ?? [];
  const useCardsQuery = api?.useDriveFileCardsQuery;
  // the hook of the host's api, or none: an api never changes during the widget's life
  const cardsQuery = useCardsQuery ? useCardsQuery({ references: pictureReferences }, { skip: pictureReferences.length === 0 }) : null;
  const cards = cardsQuery?.data?.cards?.elements;
  if (!cards || cards.length === 0) return NO_THUMBNAIL_URLS;
  const thumbnailUrlsByReference: Record<string, string> = {};
  for (const card of cards) {
    // a small picture: the thumbnail, else the service's tile picture (a HEIC or SVG picture has no thumbnail)
    const thumbnailUrl = card.thumbnailUrl ?? card.tileUrl;
    if (thumbnailUrl) thumbnailUrlsByReference[card.reference] = thumbnailUrl;
  }
  return thumbnailUrlsByReference;
};

/**
 * A thumbnail picture that is loaded again when it failed (a busy drive answers 503 for a while): the file's type in
 * its place while it waits, the type for good after the last try ({@link thumbnailRetryDelayMsOf}).
 */
const RetryingThumbnailPicture = ({ thumbnailUrl, fallback }: { thumbnailUrl: string; fallback: ReactNode }) => {
  const [failedAttempts, setFailedAttempts] = useState(0);
  const [isWaiting, setIsWaiting] = useState(false);
  useEffect(() => {
    setFailedAttempts(0);
    setIsWaiting(false);
  }, [thumbnailUrl]);
  useEffect(() => {
    if (!isWaiting) return undefined;
    const delayMs = thumbnailRetryDelayMsOf(failedAttempts);
    if (delayMs === null) return undefined;
    const timer = setTimeout(() => setIsWaiting(false), delayMs);
    return () => clearTimeout(timer);
  }, [isWaiting, failedAttempts]);
  if (isWaiting) return <>{fallback}</>;
  return (
    <img
      key={failedAttempts}
      src={thumbnailUrl}
      alt=""
      className={styles.picture}
      loading="lazy"
      referrerPolicy="no-referrer"
      onError={() => {
        setFailedAttempts(attempts => attempts + 1);
        setIsWaiting(true);
      }}
    />
  );
};

/** The package's thumbnail row: a picture where the cards route gave one, else the file's type; `+N` for the rest. */
const DriveFolderThumbnailRow = ({ facts, thumbnailUrlsByReference }: DriveFolderThumbnailRowProps) => {
  const hiddenEntryCount = hiddenDriveFolderEntryCountOf(facts);
  if (facts.thumbnails.length === 0 && hiddenEntryCount === null) return null;
  return (
    <div className={styles.thumbnails} data-slot="drive-folder-thumbnails">
      {facts.thumbnails.map(thumbnail => {
        const thumbnailUrl = thumbnailUrlsByReference[thumbnail.reference];
        return (
          <span key={thumbnail.reference} title={thumbnail.name} className={styles.thumbnail} data-slot="drive-folder-thumbnail">
            {thumbnailUrl ? (
              <RetryingThumbnailPicture
                thumbnailUrl={thumbnailUrl}
                fallback={<FileFamilyIcon family={fileFamilyOfContentType(thumbnail.contentType) ?? 'OTHER'} size="sm" />}
              />
            ) : (
              <FileFamilyIcon family={fileFamilyOfContentType(thumbnail.contentType) ?? 'OTHER'} size="sm" />
            )}
          </span>
        );
      })}
      {hiddenEntryCount !== null ? (
        <span className={styles.more} data-slot="drive-folder-more">
          {facts.hasMoreEntries ? `+${hiddenEntryCount}+` : `+${hiddenEntryCount}`}
        </span>
      ) : null}
    </div>
  );
};

/**
 * The renderer of the `DriveFolder` block of the agent (`showDriveFolder`): a card with the folder's name and place
 * that opens the folder canvas — once by itself when the message was just delivered, afterwards on a click. A block
 * with facts (ddd-clouddrive ≥ 0.16.0) adds a row under the card: up to four thumbnails (pictures through the cards
 * route of `api`, else the file's type), `+N` for the rest and the counts; while its canvas is open the card wears a
 * soft accent ring and says "Opened". A block without facts (written before 0.16.0) reads them once per folder: through
 * the host's `loadFolderFacts` (given the block's folder, its agent space and the folder's id), else the folder's first
 * listing page through `api`; with neither it renders as before. Every word of the card goes through one translation
 * function with a key of `i18n-keys.json` (`buildDriveFolderCardCountsText`): the host's `translate`, else the chat's
 * texts when it has any (`selectDriveFolderCardTranslate`), else admin-ui's translation store.
 * Styled by the package's stylesheet (`@mgamadeus/ddd-clouddrive/styles.css`, no Tailwind); the `data-slot` attributes
 * are the styling API for hosts. The block names a node of our drive or
 * an item of a connected drive (`external/<id>`); what the canvas shows is read under the viewer's rights. A block
 * that names neither draws nothing.
 */
export const createDriveFolderConversationWidget = ({
  api = null,
  renderThumbnailRow,
  loadFolderFacts = null,
  translate = null,
}: DriveFolderConversationWidgetOptions = {}): ComponentType<PayloadConversationWidgetProps> => {
  // the loader wins over the api; neither: a block without counts keeps the bare card
  const useFallbackFacts = (folder: DriveFolderWidgetFields | null, input: DriveFolderFactsLoaderInput | null): DriveFolderWidgetFacts | null => {
    const loadedFacts = useLoadedFolderFacts(loadFolderFacts, input);
    // the hook of the host's api, or none: the api and the loader never change during the widget's life
    const listedFacts = loadFolderFacts === null && api !== null ? useListedFolderFacts(api, folder?.facts === null ? folder : null) : null;
    return loadedFacts ?? listedFacts;
  };
  const DriveFolderConversationWidgetOfHost = (props: PayloadConversationWidgetProps) => {
    const { payload, justDelivered = false, messageId } = props;
    const { t } = useTranslate();
    // the chat's texts (the launcher part's source) when the chat has any; ddd-agents' default means none are loaded
    const agentsTexts = useAgentsTexts();
    const cardTranslate = selectDriveFolderCardTranslate({ translate, chatTexts: agentsTexts === DEFAULT_AGENTS_TEXTS ? null : agentsTexts, storeTranslate: t });
    const { canvas: openCanvas } = useConversationWidgetContext();
    const folder = parseDriveFolderWidgetPayload(payload);
    // the block's agent space (the host's block field, e.g. `locationId`): a prop of the block, else a field of its payload
    const agentSpaceKey = driveFolderAgentSpaceKeyOf(props, payload, getWidgetSelfHydrationKeyFieldName());
    const loaderInput = folder === null ? null : buildDriveFolderFactsLoaderInput(folder, agentSpaceKey);
    const fallbackFacts = useFallbackFacts(folder, loaderInput);
    const facts = folder?.facts ?? fallbackFacts;
    const thumbnailUrlsByReference = useThumbnailUrls(api, facts);
    if (folder === null) return null;
    const numericMessageId = messageId === undefined ? Number.NaN : Number(messageId);
    const canvas = Number.isFinite(numericMessageId)
      ? {
          canvasId: CLOUD_DRIVE_FOLDER_CANVAS_ID,
          instanceId: canvasInstanceIdForReference(CLOUD_DRIVE_FOLDER_CANVAS_ID, folder.reference),
          anchor: messageAnchor(numericMessageId),
        }
      : undefined;
    const launcher = (
      <CanvasLauncherWidget
        title={folder.title}
        translateTitle={false}
        subtitle={folder.location ?? undefined}
        translateSubtitle={false}
        leading={<FolderGlyph />}
        justDelivered={justDelivered}
        canvas={canvas}
        testId="drive-folder-widget"
      />
    );
    // a block written before the facts, with no loader and no api (or while they read): the card exactly as it was
    if (facts === null) return launcher;
    const isOpen = canvas !== undefined && openCanvas !== null && openCanvas !== undefined && sameCanvasIdentity(openCanvas, canvas);
    const countsText = buildDriveFolderCardCountsText(facts, { isOpen, translate: cardTranslate, formatSize: formatBytes });
    const rowProps: DriveFolderThumbnailRowProps = { folder, facts, thumbnailUrlsByReference };
    return (
      <div data-slot="drive-folder-card" data-open={isOpen ? 'true' : undefined} className={styles.card}>
        {launcher}
        <div className={styles.details} data-slot="drive-folder-details">
          {renderThumbnailRow ? renderThumbnailRow(rowProps) : <DriveFolderThumbnailRow {...rowProps} />}
          <span className={styles.counts} data-slot="drive-folder-counts">
            {countsText}
          </span>
        </div>
      </div>
    );
  };
  return DriveFolderConversationWidgetOfHost;
};

/** The `DriveFolder` card without an api: thumbnails drawn as their file type (`createDriveFolderConversationWidget`). */
export const DriveFolderConversationWidget = createDriveFolderConversationWidget();
