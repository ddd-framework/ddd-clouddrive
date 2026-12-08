'use client';

import type { ComponentType, ReactNode } from 'react';

import {
  canvasInstanceIdForReference,
  messageAnchor,
  type PayloadConversationWidgetProps,
  sameCanvasIdentity,
  useConversationWidgetContext,
} from '@mgamadeus/ddd-agents/renderer';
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
}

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
    if (card.thumbnailUrl) thumbnailUrlsByReference[card.reference] = card.thumbnailUrl;
  }
  return thumbnailUrlsByReference;
};

/** The package's thumbnail row: a picture where the cards route gave one, else the file's type; `+N` for the rest. */
const DriveFolderThumbnailRow = ({ facts, thumbnailUrlsByReference }: DriveFolderThumbnailRowProps) => {
  const hiddenEntryCount = hiddenDriveFolderEntryCountOf(facts);
  if (facts.thumbnails.length === 0 && hiddenEntryCount === null) return null;
  return (
    <div className="flex items-center gap-1.5" data-slot="drive-folder-thumbnails">
      {facts.thumbnails.map(thumbnail => {
        const thumbnailUrl = thumbnailUrlsByReference[thumbnail.reference];
        return (
          <span
            key={thumbnail.reference}
            title={thumbnail.name}
            className="flex size-10 shrink-0 items-center justify-center overflow-hidden rounded-md bg-tint text-muted-foreground"
          >
            {thumbnailUrl ? (
              <img src={thumbnailUrl} alt="" className="size-full object-cover" loading="lazy" referrerPolicy="no-referrer" />
            ) : (
              <FileFamilyIcon family={fileFamilyOfContentType(thumbnail.contentType) ?? 'OTHER'} size="sm" />
            )}
          </span>
        );
      })}
      {hiddenEntryCount !== null ? (
        <span className="flex h-10 min-w-10 shrink-0 items-center justify-center rounded-md bg-tint px-2 text-[12px] font-medium text-muted-foreground">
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
 * soft accent ring and says "Opened". A block without facts renders as before. The block names a node of our drive or
 * an item of a connected drive (`external/<id>`); what the canvas shows is read under the viewer's rights. A block
 * that names neither draws nothing.
 */
export const createDriveFolderConversationWidget = ({
  api = null,
  renderThumbnailRow,
}: DriveFolderConversationWidgetOptions = {}): ComponentType<PayloadConversationWidgetProps> => {
  const DriveFolderConversationWidgetOfHost = ({ payload, justDelivered = false, messageId }: PayloadConversationWidgetProps) => {
    const { t } = useTranslate();
    const { canvas: openCanvas } = useConversationWidgetContext();
    const folder = parseDriveFolderWidgetPayload(payload);
    const facts = folder?.facts ?? null;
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
    // a block written before the facts: the card exactly as it was
    if (facts === null) return launcher;
    const isOpen = canvas !== undefined && openCanvas !== null && openCanvas !== undefined && sameCanvasIdentity(openCanvas, canvas);
    const countParts = [
      t('{count, plural, one {# file} other {# files}}', { count: facts.fileCount, context: 'drive-folder-card' }),
      facts.folderCount > 0 ? t('{count, plural, one {# folder} other {# folders}}', { count: facts.folderCount, context: 'drive-folder-card' }) : null,
      facts.filesSizeBytes !== null && facts.filesSizeBytes > 0 ? formatBytes(facts.filesSizeBytes) : null,
    ].filter((part): part is string => part !== null);
    const countsText = facts.hasMoreEntries ? t('More than %counts%', { replacements: { counts: countParts.join(' · ') }, context: 'drive-folder-card' }) : countParts.join(' · ');
    const rowProps: DriveFolderThumbnailRowProps = { folder, facts, thumbnailUrlsByReference };
    return (
      <div
        data-slot="drive-folder-card"
        data-open={isOpen ? 'true' : undefined}
        className={`flex flex-col gap-2 rounded-xl transition-shadow ${isOpen ? 'ring-2 ring-primary/35 ring-offset-1 ring-offset-background' : ''}`}
      >
        {launcher}
        <div className="flex flex-wrap items-center justify-between gap-2 px-1 pb-1">
          {renderThumbnailRow ? renderThumbnailRow(rowProps) : <DriveFolderThumbnailRow {...rowProps} />}
          <span className="text-[12px] text-muted-foreground" data-slot="drive-folder-counts">
            {isOpen ? `${t('Opened', { context: 'drive-folder-card' })} · ${countsText}` : countsText}
          </span>
        </div>
      </div>
    );
  };
  return DriveFolderConversationWidgetOfHost;
};

/** The `DriveFolder` card without an api: thumbnails drawn as their file type (`createDriveFolderConversationWidget`). */
export const DriveFolderConversationWidget = createDriveFolderConversationWidget();
