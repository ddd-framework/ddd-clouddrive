// The writes of the file manager adapter of a connected drive, built from the mutation triggers of
// `createCloudDriveApi`. Every change happens at the provider: rename and move ask once before they run, a delete is
// a move to the provider's trash, an upload onto an existing name asks before it replaces. Pure: no React;
// `useExternalDriveFileAdapter` binds the triggers and the confirmation, the tests pass fakes.
import { m, translateText } from '@mgamadeus/ddd-admin-ui/i18n';
import type { FileDownloadOptions, FileEntriesResult, FileItemId, FileManagerActions, FileSkippedEntry, FileView, UploadProgressCallbacks } from '@mgamadeus/ddd-admin-ui/files';
import type { ConfirmOptions } from '@mgamadeus/ddd-admin-ui/logic';
import type { CloudDriveApi } from '../api.ts';
import { driveArchiveViewOf, drivePurposeOf, isSanitizedImageGrant } from './driveFileActions.ts';
import { driveFolderIdOf } from './driveFileMapping.ts';
import { drivePlaceReadOnlyText, driveReasonTextOf, driveRefusalTextOf, withDriveRefusalTexts } from './driveReasonTexts.ts';
import { completeExternalDriveUploadAfterCheck, type ExternalContentCheckAnnouncer, requestExternalDriveContentGrant, requestExternalDriveRendition } from './externalDriveContent.ts';
import { type ExternalDriveItemFact, externalDriveFileViewOf, rememberExternalDriveItems } from './externalDriveMapping.ts';
import type { DriveExternalItem, DriveExternalItemResponse, DriveExternalItemsBulkResponse, DriveExternalItemsCopyResponse, DriveExternalUploadCompleteArg } from '../types.ts';
import { driveUploadIdempotencyKeyOf, sendDriveUpload, type DriveUploadSender } from './upload.ts';

/**
 * The download options with the wait the file manager listens to (`FileDownloadOptions.onWaiting`, admin-ui 0.25.0
 * for a download, 0.25.1 for the preview box; an older manager sends none).
 */
export type ExternalDriveDownloadOptions = FileDownloadOptions & {
  onWaiting?: (notice: { text?: string | null }) => (() => void) | void;
};

/**
 * The announcer of a content check: tells the file manager the download or the preview waits, from the first PENDING
 * answer until the answer. The file manager that listens (`onWaiting`) shows the line itself (the preview box, the
 * drawer's Download), so the host's announcer (a loading notice) stays silent then: the same sentence twice, and a
 * notice over the drawer's head. Without a listener (an older host or file manager) the host's announcer alone.
 */
export const externalContentCheckAnnouncerWithWaiting = (
  announce: ExternalContentCheckAnnouncer | undefined,
  onWaiting: ExternalDriveDownloadOptions['onWaiting'] | undefined
): ExternalContentCheckAnnouncer | undefined => {
  if (!onWaiting) return announce;
  return notice => {
    const endWaiting = onWaiting({ text: notice.text });
    return () => {
      if (typeof endWaiting === 'function') endWaiting();
    };
  };
};

type TriggerOf<THook> = THook extends () => readonly [infer TTrigger, unknown] ? TTrigger : never;

/** The mutation triggers the writes call (the first element of each mutation hook). */
export interface ExternalDriveFileActionTriggers {
  reserveUpload: TriggerOf<CloudDriveApi['useReserveExternalDriveUploadMutation']>;
  putUploadContent: TriggerOf<CloudDriveApi['usePutExternalDriveUploadContentMutation']>;
  putUploadPart: TriggerOf<CloudDriveApi['usePutExternalDriveUploadPartMutation']>;
  completeUpload: TriggerOf<CloudDriveApi['useCompleteExternalDriveUploadMutation']>;
  requestContent: TriggerOf<CloudDriveApi['useExternalDriveContentMutation']>;
  requestRendition: TriggerOf<CloudDriveApi['useExternalDriveRenditionMutation']>;
  moveItem: TriggerOf<CloudDriveApi['useMoveExternalDriveItemMutation']>;
  trashItem: TriggerOf<CloudDriveApi['useTrashExternalDriveItemMutation']>;
  createFolder: TriggerOf<CloudDriveApi['useCreateExternalDriveFolderMutation']>;
  /** Up to 200 items in one call each, a result per item (ddd-clouddrive ≥ 0.11). */
  moveItems: TriggerOf<CloudDriveApi['useMoveExternalDriveItemsMutation']>;
  /** "Copy to …": up to 200 items into a folder of the same drive, a result per item. */
  copyItems: TriggerOf<CloudDriveApi['useCopyExternalDriveItemsMutation']>;
  trashItemsBulk: TriggerOf<CloudDriveApi['useTrashExternalDriveItemsMutation']>;
  /** A ZIP of items (Google Docs, Sheets, Slides as PDF). */
  createArchive: TriggerOf<CloudDriveApi['useCreateExternalDriveArchiveMutation']>;
}

/** What the viewer may do in the space (`external.canWrite` / `canTrash`). */
export interface ExternalDriveSpaceRights {
  canWrite: boolean;
  canTrash: boolean;
}

export interface ExternalDriveFileActionContext {
  /** The open connected drive. */
  spaceId: number;
  /** The mirror item id of the root folder (`null` folder of the file manager); `null` while the space loads. */
  rootNodeId: number | null;
  /** The viewer's rights in the space, read at each write; `null` = not known yet (the server decides). */
  getSpaceRights: () => ExternalDriveSpaceRights | null;
  /** The provider's product name for the texts (`Google Drive`). */
  getProviderName: () => string;
  /**
   * Where a write lands, for the confirmation: the account and the released root (`anna@example.com · Campaigns`);
   * absent or empty = not named.
   */
  getPlaceLine?: () => string;
  /** Facts of the items the lists showed, by mirror item id. */
  itemFacts: Map<number, ExternalDriveItemFact>;
  /**
   * Shows that the drive still checks a file the person opened or downloads (a loading notice with the line of
   * `notice.text`); answers the function that ends it. Absent = nothing is shown while the screen waits.
   */
  announceContentCheck?: ExternalContentCheckAnnouncer;
  /** Waits between two questions while a check runs (tests); default a timer. */
  waitForContentCheck?: (ms: number) => Promise<void>;
  /** Asks the person (`useConfirm()` of the host's provider); resolves `false` when declined. */
  confirm: (options: ConfirmOptions) => Promise<boolean>;
  /** A write went through: lists that were read page by page are read again. */
  onChanged?: () => void;
}

const CHANGE_SENTENCE = m('The change is made directly in %provider%.');
const MOVE_TARGET_SENTENCE = m('Target: “%path%” in %place%.');
const TRASH_SENTENCE = m('What is deleted here moves to the trash of %provider% and can be restored there. The change is made directly in %provider%.');
const TRASH_LABEL = m('Move to the trash of %provider%');
const NOTHING_CHANGED = m('Nothing was changed.');

/** The most items one bulk call of a connected drive takes. */
export const EXTERNAL_DRIVE_BULK_LIMIT = 200;

/** The answers of the bulk calls of a connected drive as the manager reads them. */
export const externalDriveEntriesResultOf = (responses: readonly DriveExternalItemsBulkResponse[]): FileEntriesResult => {
  const skipped: FileSkippedEntry[] = [];
  let doneCount = 0;
  for (const response of responses) {
    doneCount += response.okCount;
    for (const result of response.results?.elements ?? []) {
      if (!result.isOk) skipped.push({ id: String(result.driveExternalItemId), reason: driveReasonTextOf(result.reasonCode, result.reason) });
    }
  }
  return { doneCount, skipped };
};

/** The copy answers of a connected drive: a result per item, plus the lines of what was left out inside copied folders. */
export const externalDriveCopyResultOf = (responses: readonly DriveExternalItemsCopyResponse[]): FileEntriesResult => {
  const result = externalDriveEntriesResultOf(responses);
  const refused: FileSkippedEntry[] = responses.flatMap(response => (response.refusedLines ?? []).map(line => ({ id: null, name: line, reason: '' })));
  return { doneCount: result.doneCount, skipped: [...(result.skipped ?? []), ...refused] };
};

const chunksOf = <T>(values: readonly T[], size: number): T[][] => {
  const chunks: T[][] = [];
  for (let index = 0; index < values.length; index += size) chunks.push(values.slice(index, index + size));
  return chunks;
};

const toItemIds = (ids: readonly FileItemId[]): number[] => ids.map(id => Number(id)).filter(id => Number.isInteger(id) && id > 0);

/** The message of a failed request or a thrown error, when it carries one. */
const failureMessageOf = (error: unknown): string | null => {
  const refusal = driveRefusalTextOf(error);
  if (refusal !== null) return refusal;
  const failure = error as { data?: { error?: unknown; message?: unknown } | null; message?: unknown } | null;
  for (const candidate of [failure?.data?.error, failure?.data?.message, failure?.message]) {
    if (typeof candidate === 'string' && candidate.trim() !== '') return candidate.trim();
  }
  return null;
};

/** An error the upload tray reads as "cancelled" (the person declined), not as a failure. */
const declinedUploadError = (message: string): Error => {
  const error = new Error(message);
  error.name = 'AbortError';
  return error;
};

/** The result of a mutation trigger; `signal` aborts its request. */
const unwrapAbortable = <TResult>(request: { unwrap: () => Promise<TResult>; abort?: () => void }, signal?: AbortSignal): Promise<TResult> => {
  if (signal) {
    if (signal.aborted) request.abort?.();
    else signal.addEventListener('abort', () => request.abort?.(), { once: true });
  }
  return request.unwrap();
};

/** The content purpose of a download request of a connected drive: a preview is `INLINE`, everything else `DOWNLOAD`. */
export const externalDrivePurposeOf = (options: FileDownloadOptions): 'DOWNLOAD' | 'INLINE' => (drivePurposeOf(options) === 'DOWNLOAD' ? 'DOWNLOAD' : 'INLINE');

/**
 * Why a change of an item is refused before any request (`null`: it may run): the space's right, then a place set to
 * read only (`isPlaceReadOnly`: the item lies in one or is one), then the provider's answer for the item. An item the
 * lists did not show is left to the server.
 */
export const externalDriveRefusalOf = (
  action: 'edit' | 'trash' | 'addInside',
  fact: ExternalDriveItemFact | undefined,
  spaceRights: ExternalDriveSpaceRights | null,
  providerName: string
): string | null => {
  if (spaceRights !== null) {
    if (action === 'trash' && !spaceRights.canTrash) return translateText('Your access to this drive does not include deleting.');
    if (action !== 'trash' && !spaceRights.canWrite) return translateText('Your access to this drive does not include changes.');
  }
  if (fact === undefined) return null;
  if (fact.isPlaceReadOnly) return drivePlaceReadOnlyText();
  const replacements = { provider: providerName, name: fact.name };
  if (action === 'trash') return fact.canTrash ? null : translateText('%provider% does not allow deleting “%name%”.', { replacements });
  if (fact.canEdit) return null;
  return action === 'addInside'
    ? translateText('%provider% does not allow adding to “%name%”.', { replacements })
    : translateText('%provider% does not allow changing “%name%”.', { replacements });
};

/**
 * The file manager's own delete confirmation, worded for a connected drive: the item goes to the provider's trash and
 * the change happens there. The manager asks with its fixed texts (the adapter contract has no say in them), so the
 * drive screen routes its confirmations through this: a delete confirmation (destructive, the manager's "Delete" or
 * "Delete folder" button) keeps its title and gets the provider's sentence and button; any other confirmation — also
 * one of a manager that words its delete differently — passes unchanged.
 */
export const externalDriveDeleteConfirmOf = (options: ConfirmOptions, providerName: string): ConfirmOptions => {
  if (options.confirmVariant !== 'destructive' || options.requirePhrase !== undefined) return options;
  const deleteLabels = [translateText('Delete', { context: 'action' }), translateText('Delete folder')];
  if (options.confirmLabel === undefined || !deleteLabels.includes(options.confirmLabel)) return options;
  const replacements = { provider: providerName };
  return { ...options, description: translateText(TRASH_SENTENCE, { replacements }), confirmLabel: translateText(TRASH_LABEL, { replacements }) };
};

/**
 * The writes of the file manager in a connected drive. Rename and move ask once ("The change is made directly in
 * …"); a delete moves to the provider's trash (the manager asks, see `externalDriveDeleteConfirmOf`); an upload onto
 * an existing name asks before it replaces. What the space's rights or the provider do not allow is refused with a
 * sentence before any request; the server checks every write again.
 */
export const buildExternalDriveFileActions = (triggers: ExternalDriveFileActionTriggers, context: ExternalDriveFileActionContext): FileManagerActions => {
  const { reserveUpload, putUploadContent, putUploadPart, completeUpload, requestContent, requestRendition, moveItem, trashItem, createFolder, moveItems, copyItems, trashItemsBulk, createArchive } =
    triggers;
  const { spaceId, rootNodeId, getSpaceRights, getProviderName, getPlaceLine, itemFacts, confirm, onChanged, announceContentCheck, waitForContentCheck } = context;

  const rememberItems = (items: readonly DriveExternalItem[]) => rememberExternalDriveItems(itemFacts, items);
  /** The mirror item id of a folder of the manager (`null` = the root). */
  const parentItemIdOf = (folderId: FileItemId | null): number => {
    const parentItemId = folderId === null ? rootNodeId : Number(folderId);
    if (parentItemId === null || !Number.isInteger(parentItemId) || parentItemId <= 0) throw new Error(translateText('The drive is still loading. Retry in a moment.'));
    return parentItemId;
  };
  const refuse = (action: 'edit' | 'trash' | 'addInside', itemId: number): void => {
    const refusal = externalDriveRefusalOf(action, itemFacts.get(itemId), getSpaceRights(), getProviderName());
    if (refusal !== null) throw new Error(refusal);
  };
  const askOnce = async (title: string, confirmLabel: string, targetSentence?: string): Promise<void> => {
    const changeSentence = translateText(CHANGE_SENTENCE, { replacements: { provider: getProviderName() } });
    const description = targetSentence ? `${targetSentence} ${changeSentence}` : changeSentence;
    const confirmed = await confirm({ title, description, confirmLabel });
    if (!confirmed) throw new Error(translateText(NOTHING_CHANGED));
  };
  const fileViewOfResponse = (response: DriveExternalItemResponse): FileView => {
    const item = response.item;
    if (!item) throw new Error(translateText('The drive answered without the file.'));
    rememberItems([item]);
    return externalDriveFileViewOf(item, rootNodeId);
  };
  /** Runs `work` for every item, one after the other; one failure never stops the others. */
  const forEachItem = async (itemIds: readonly number[], work: (itemId: number) => Promise<unknown>): Promise<void> => {
    const failures: unknown[] = [];
    for (const itemId of itemIds) {
      try {
        await work(itemId);
      } catch (error) {
        failures.push(error);
      }
    }
    if (failures.length < itemIds.length) onChanged?.();
    if (failures.length === 0) return;
    if (itemIds.length === 1) throw failures[0];
    const summary = translateText('{count, plural, one {# item could not be changed.} other {# items could not be changed.}}', { count: failures.length });
    throw new Error([summary, failureMessageOf(failures[0])].filter(part => part !== null).join(' '));
  };
  const nameOf = (itemId: number): string => itemFacts.get(itemId)?.name ?? `#${itemId}`;
  const moveTitleOf = (itemIds: readonly number[]): string =>
    itemIds.length === 1
      ? translateText('Move “%name%”?', { replacements: { name: nameOf(itemIds[0] ?? 0) } })
      : translateText('{count, plural, one {Move # item?} other {Move # items?}}', { count: itemIds.length });
  /** The folder path of a target from the listed folders (`/` = the root), the root's name first. */
  const folderPathOf = (folderItemId: number | null): string => {
    const names: string[] = [];
    let currentItemId = folderItemId;
    for (let depth = 0; currentItemId !== null && currentItemId !== rootNodeId && depth < 40; depth++) {
      const fact = itemFacts.get(currentItemId);
      if (!fact) break;
      names.unshift(fact.name);
      currentItemId = fact.parentNodeId;
    }
    return `/${names.join('/')}`;
  };
  /** "Target: “/A/B” in anna@example.com · Campaigns." when the place is known; null otherwise. */
  const moveTargetSentenceOf = (targetParentItemId: number | null): string | undefined => {
    const place = (getPlaceLine?.() ?? '').trim();
    if (place === '' || targetParentItemId === null) return undefined;
    return translateText(MOVE_TARGET_SENTENCE, { replacements: { path: folderPathOf(targetParentItemId), place } });
  };
  /** Rename and / or move of one item, asked once. */
  const changeItem = async (itemId: number, change: { name?: string; folderId?: FileItemId | null }): Promise<void> => {
    refuse('edit', itemId);
    const targetParentItemId = change.folderId === undefined ? undefined : parentItemIdOf(change.folderId);
    if (change.name !== undefined) {
      await askOnce(translateText('Rename “%name%” to “%newName%”?', { replacements: { name: nameOf(itemId), newName: change.name } }), translateText('Rename', { context: 'action' }));
    } else {
      await askOnce(moveTitleOf([itemId]), translateText('Move', { context: 'action' }), moveTargetSentenceOf(targetParentItemId ?? null));
    }
    const response = await moveItem({
      driveExternalItemId: itemId,
      ...(targetParentItemId === undefined ? {} : { targetParentItemId }),
      ...(change.name === undefined ? {} : { name: change.name }),
    }).unwrap();
    if (response.item) rememberItems([response.item]);
    onChanged?.();
  };
  /** Move of several items: bulk calls of at most 200 items, a result per item. Checked and asked once before. */
  const moveItemsInBulk = async (itemIds: readonly number[], targetParentItemId: number): Promise<FileEntriesResult> => {
    const responses: DriveExternalItemsBulkResponse[] = [];
    for (const chunk of chunksOf(itemIds, EXTERNAL_DRIVE_BULK_LIMIT)) {
      const response = await moveItems({ driveSpaceId: spaceId, driveExternalItemIds: chunk, targetParentItemId }).unwrap();
      rememberItems((response.results?.elements ?? []).flatMap(result => (result.isOk && result.item ? [result.item] : [])));
      responses.push(response);
    }
    onChanged?.();
    return externalDriveEntriesResultOf(responses);
  };
  /** Several items to the provider's trash: bulk calls of at most 200 items, a result per item. */
  const trashItemsInBulk = async (itemIds: readonly number[]): Promise<FileEntriesResult> => {
    for (const itemId of itemIds) refuse('trash', itemId);
    const responses: DriveExternalItemsBulkResponse[] = [];
    for (const chunk of chunksOf(itemIds, EXTERNAL_DRIVE_BULK_LIMIT)) {
      const response = await trashItemsBulk({ driveSpaceId: spaceId, driveExternalItemIds: chunk }).unwrap();
      for (const result of response.results?.elements ?? []) if (result.isOk) itemFacts.delete(result.driveExternalItemId);
      responses.push(response);
    }
    onChanged?.();
    return externalDriveEntriesResultOf(responses);
  };
  /** For the file-only calls without a result per entry: skipped items become one error, like `forEachItem`. */
  const throwSkipped = (result: FileEntriesResult): void => {
    const skipped = result.skipped ?? [];
    if (skipped.length === 0) return;
    const summary = translateText('{count, plural, one {# item could not be changed.} other {# items could not be changed.}}', { count: skipped.length });
    throw new Error([summary, skipped[0]?.reason || null].filter(part => part !== null).join(' '));
  };
  const trashItems = async (itemIds: readonly number[]): Promise<void> => {
    if (itemIds.length > 1) {
      throwSkipped(await trashItemsInBulk(itemIds));
      return;
    }
    for (const itemId of itemIds) refuse('trash', itemId);
    await forEachItem(itemIds, async itemId => {
      await trashItem({ driveExternalItemId: itemId }).unwrap();
      itemFacts.delete(itemId);
    });
  };

  const driveUploadSender: DriveUploadSender = {
    putContent: (driveBlobId, body, signal) => unwrapAbortable(putUploadContent({ driveBlobId, body }), signal),
    putPart: (driveBlobId, partNumber, body, signal) => unwrapAbortable(putUploadPart({ driveBlobId, partNumber, body }), signal),
  };

  // a refused name (400 `NAME_UNSAFE_CHARACTERS`) reads in the person's language, not as the server's sentence
  return withDriveRefusalTexts<FileManagerActions>({
    upload: async (input, callbacks: UploadProgressCallbacks) => {
      const parentItemId = parentItemIdOf(input.folderId);
      refuse('addInside', parentItemId);
      const { file } = input;
      // the file's name lets the space refuse a type before any byte is sent; the key resumes an upload cut off before
      const { reservation } = await reserveUpload({
        driveSpaceId: spaceId,
        sizeBytes: file.size,
        contentType: file.type || null,
        fileName: file.name,
        idempotencyKey: driveUploadIdempotencyKeyOf({ driveSpaceId: spaceId, folderNodeId: parentItemId, name: file.name, sizeBytes: file.size, lastModified: file.lastModified }),
      }).unwrap();
      await sendDriveUpload(reservation, file, driveUploadSender, (sent, total) => callbacks.onProgress?.(sent, total), callbacks.signal);
      const target = { driveBlobId: reservation.driveBlobId, parentItemId, name: file.name };
      // while the drive's malware check of the bytes runs, the completion answers PENDING and keeps the upload: sent
      // again after `retryAfterSeconds` until it is written (ddd-clouddrive ≥ 2.32.0)
      const completeAfterCheck = (arg: DriveExternalUploadCompleteArg) =>
        completeExternalDriveUploadAfterCheck({ complete: () => completeUpload(arg).unwrap(), fileName: file.name, announce: announceContentCheck, wait: waitForContentCheck });
      let response = await completeAfterCheck(target);
      if (response.isConflict) {
        // a file of that name is there and nothing was written: the person decides, the upload stays valid for the retry
        const provider = getProviderName();
        const replace = await confirm({
          title: translateText('Replace the file?'),
          description: translateText('“%name%” exists already in this folder. Replacing it changes the file directly in %provider%.', { replacements: { name: file.name, provider } }),
          confirmLabel: translateText('Replace', { context: 'action' }),
        });
        if (!replace) throw declinedUploadError(translateText('Not uploaded: a file with this name exists already in this folder.'));
        const existingRevision = response.item?.revision ?? null;
        // sent once: a file that changed at the provider during this write is refused by the server (an error answer,
        // the upload is gone then) and the refusal is handed on; a change our copy knew of answers a conflict again
        response = await completeAfterCheck({ ...target, ...(existingRevision === null ? { replaceExisting: true } : { expectedRevision: existingRevision }) });
        if (response.isConflict) {
          throw new Error(response.conflictReason || translateText('The file was changed in the meantime. Nothing was replaced. Upload it again.'));
        }
      }
      const view = fileViewOfResponse(response);
      onChanged?.();
      return view;
    },
    getDownload: async (fileId, options) => {
      const driveExternalItemId = Number(fileId);
      if (options.variant === 'PDF_RENDITION') {
        // while the drive's malware check of the file runs, the route answers PENDING (`SCAN_PENDING`): asked again until
        // it is released, the preview box waits with its line (admin-ui 0.25.1, `onWaiting`) and opens by itself
        const rendition = await requestExternalDriveRendition({
          request: arg => requestRendition(arg).unwrap(),
          arg: { driveExternalItemId },
          fileName: nameOf(driveExternalItemId),
          announce: externalContentCheckAnnouncerWithWaiting(announceContentCheck, (options as ExternalDriveDownloadOptions).onWaiting),
          wait: waitForContentCheck,
        });
        if (rendition.state === 'READY' && rendition.grant) {
          return { url: rendition.grant.url, fileName: rendition.grant.fileName, expiresAt: rendition.grant.expiresAt ?? null, state: 'ready' };
        }
        return { url: '', fileName: '', state: rendition.state === 'FAILED' ? 'failed' : 'pending', message: rendition.reason ?? null };
      }
      // while the drive's malware check of the file runs, the route answers PENDING: asked again until it is released;
      // the file manager (admin-ui 0.25.0, `onWaiting`) disables the drawer's Download with a spinner meanwhile
      const grant = await requestExternalDriveContentGrant({
        request: arg => requestContent(arg).unwrap(),
        arg: { driveExternalItemId, purpose: externalDrivePurposeOf(options) },
        fileName: nameOf(driveExternalItemId),
        announce: externalContentCheckAnnouncerWithWaiting(announceContentCheck, (options as ExternalDriveDownloadOptions).onWaiting),
        wait: waitForContentCheck,
      });
      if (options.variant === 'SANITIZED_IMAGE') {
        // only a sanitised copy is a picture; the provider's bytes of an SVG never reach an <img>
        return isSanitizedImageGrant(grant)
          ? { url: grant.url, fileName: grant.fileName, expiresAt: grant.expiresAt ?? null, state: 'ready' }
          : { url: '', fileName: grant.fileName, state: 'failed', message: null };
      }
      return { url: grant.url, fileName: grant.fileName, expiresAt: grant.expiresAt ?? null };
    },
    patchFile: async (fileId, patch) => {
      if (patch.description !== undefined && patch.description.trim() !== '') {
        throw new Error(translateText('A file of %provider% has no description here.', { replacements: { provider: getProviderName() } }));
      }
      if (patch.name === undefined && patch.folderId === undefined) return;
      await changeItem(Number(fileId), { name: patch.name, folderId: patch.folderId });
    },
    moveFiles: async (fileIds, folderId) => {
      const itemIds = toItemIds(fileIds);
      if (itemIds.length === 0) return;
      const targetParentItemId = parentItemIdOf(folderId);
      for (const itemId of itemIds) refuse('edit', itemId);
      refuse('addInside', targetParentItemId);
      await askOnce(moveTitleOf(itemIds), translateText('Move', { context: 'action' }), moveTargetSentenceOf(targetParentItemId));
      // several files: the bulk call (one request per 200), never one request per file
      if (itemIds.length > 1) {
        throwSkipped(await moveItemsInBulk(itemIds, targetParentItemId));
        return;
      }
      await forEachItem(itemIds, async itemId => {
        const response = await moveItem({ driveExternalItemId: itemId, targetParentItemId }).unwrap();
        if (response.item) rememberItems([response.item]);
      });
    },
    trashFiles: async fileIds => trashItems(toItemIds(fileIds)),
    // a selection of files and folders: bulk calls of at most 200 items, a result per item (skipped ones are named)
    moveEntries: async ({ fileIds, folderIds, folderId }) => {
      const itemIds = toItemIds([...fileIds, ...folderIds]);
      if (itemIds.length === 0) return;
      const targetParentItemId = parentItemIdOf(folderId);
      for (const itemId of itemIds) refuse('edit', itemId);
      refuse('addInside', targetParentItemId);
      await askOnce(moveTitleOf(itemIds), translateText('Move', { context: 'action' }), moveTargetSentenceOf(targetParentItemId));
      return moveItemsInBulk(itemIds, targetParentItemId);
    },
    // "Copy to …": into a folder of the same drive at the provider (folders with their files, Google
    // Docs as they are), asked once; calls of at most 200 items, a result per item
    copyEntries: async ({ fileIds, folderIds, folderId, targetAreaKey }) => {
      if (targetAreaKey !== undefined && Number(targetAreaKey) !== spaceId) throw new Error(translateText('A connected drive copies only into its own folders.'));
      const itemIds = toItemIds([...fileIds, ...folderIds]);
      if (itemIds.length === 0) return;
      const targetParentItemId = parentItemIdOf(folderId);
      refuse('addInside', targetParentItemId);
      const title =
        itemIds.length === 1
          ? translateText('Copy “%name%”?', { replacements: { name: nameOf(itemIds[0] ?? 0) } })
          : translateText('{count, plural, one {Copy # item?} other {Copy # items?}}', { count: itemIds.length });
      await askOnce(title, translateText('Copy', { context: 'action' }), moveTargetSentenceOf(targetParentItemId));
      const responses: DriveExternalItemsCopyResponse[] = [];
      for (const chunk of chunksOf(itemIds, EXTERNAL_DRIVE_BULK_LIMIT)) {
        const response = await copyItems({ driveSpaceId: spaceId, driveExternalItemIds: chunk, targetParentItemId }).unwrap();
        rememberItems((response.results?.elements ?? []).flatMap(result => (result.isOk && result.item ? [result.item] : [])));
        responses.push(response);
      }
      onChanged?.();
      return externalDriveCopyResultOf(responses);
    },
    trashEntries: async ({ fileIds, folderIds }) => {
      const itemIds = toItemIds([...fileIds, ...folderIds]);
      if (itemIds.length === 0) return;
      return trashItemsInBulk(itemIds);
    },
    downloadEntries: async ({ fileIds, folderIds }) =>
      driveArchiveViewOf((await createArchive({ driveSpaceId: spaceId, driveExternalItemIds: toItemIds([...fileIds, ...folderIds]) }).unwrap()).archive),
    createFolder: async input => {
      const parentItemId = parentItemIdOf(input.parentFolderId);
      refuse('addInside', parentItemId);
      const response = await createFolder({ driveSpaceId: spaceId, parentItemId, name: input.name }).unwrap();
      const item = response.item;
      if (!item) throw new Error(translateText('The drive answered without the folder.'));
      rememberItems([item]);
      onChanged?.();
      return { id: item.id, areaKey: spaceId, parentId: driveFolderIdOf(item.parentNodeId, rootNodeId), name: item.name, fileCount: 0 };
    },
    patchFolder: async (folderId, patch) => {
      if (patch.name === undefined && patch.parentFolderId === undefined) return;
      if (patch.parentFolderId !== undefined) refuse('addInside', parentItemIdOf(patch.parentFolderId));
      await changeItem(Number(folderId), { name: patch.name, folderId: patch.parentFolderId });
    },
    deleteFolder: async folderId => {
      await trashItems(toItemIds([folderId]));
      return { trashedFiles: 0, deletedFolders: 1 };
    },
  });
};
