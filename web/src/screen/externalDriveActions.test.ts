import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import type { ConfirmOptions } from '@mgamadeus/ddd-admin-ui/logic';

import {
  buildExternalDriveFileActions,
  type ExternalDriveDownloadOptions,
  type ExternalDriveFileActionTriggers,
  type ExternalDriveSpaceRights,
  externalDriveDeleteConfirmOf,
  externalDriveEntriesResultOf,
  externalDrivePurposeOf,
  externalDriveRefusalOf,
} from './externalDriveActions.ts';
import type { ExternalDriveItemFact } from './externalDriveMapping.ts';
import type {
  DriveContentGrant,
  DriveExternalItem,
  DriveExternalItemMoveArg,
  DriveExternalItemResponse,
  DriveExternalContentResponse,
  DriveExternalUploadCompleteArg,
  DriveRenditionResponse,
} from '../types.ts';

const SPACE_ID = 90;
const ROOT_ID = 500;

const item = (overrides: Partial<DriveExternalItem> = {}): DriveExternalItem => ({
  id: 812,
  driveSpaceId: SPACE_ID,
  parentNodeId: 640,
  nodeType: 'FILE',
  name: 'Plan.pdf',
  extension: 'pdf',
  family: 'PDF',
  contentType: 'application/pdf',
  sizeBytes: 12,
  scanStatus: 'CLEAN',
  externalKind: 'FILE',
  canEdit: true,
  canTrash: true,
  revision: 'rev-7',
  ...overrides,
});

const fact = (overrides: Partial<ExternalDriveItemFact> = {}): ExternalDriveItemFact => ({
  parentNodeId: 640,
  name: 'Plan.pdf',
  isFolder: false,
  externalKind: 'FILE',
  webViewLink: null,
  canEdit: true,
  canTrash: true,
  isPlaceReadOnly: false,
  revision: 'rev-7',
  ...overrides,
});

const answer = <TResult>(result: TResult) => ({ unwrap: async () => result });
const itemResponse = (overrides: Partial<DriveExternalItemResponse> = {}): DriveExternalItemResponse => ({ item: item(), path: '/Reports/Plan.pdf', ...overrides });

interface Recorded {
  reserved: { driveSpaceId: number; fileName?: string | null }[];
  sentBodies: Blob[];
  completed: DriveExternalUploadCompleteArg[];
  moved: DriveExternalItemMoveArg[];
  trashed: number[];
  createdFolders: unknown[];
  contentRequests: unknown[];
  /** The lines shown while a check ran, and how often they were ended. */
  contentChecks: { text: string; purpose: string; fileName: string }[];
  endedContentChecks: number;
  /** The pauses between two questions, in ms. */
  contentWaits: number[];
  renditionRequests: unknown[];
  confirmations: ConfirmOptions[];
  bulk: { kind: 'move' | 'copy' | 'trash' | 'archive'; arg: { driveSpaceId: number; driveExternalItemIds: number[]; targetParentItemId?: number | null } }[];
}

interface Setup {
  /** The answer of each completed upload, in order (the last one repeats). */
  completions?: DriveExternalItemResponse[];
  /** The completion call (1 = the first) the server refuses, and its error answer. */
  completionRefusal?: { atCall: number; error: unknown };
  /** What the person answers to each confirmation, in order (default: yes). */
  confirmAnswers?: boolean[];
  /** The account and root the confirmation names (default: none). */
  placeLine?: string;
  rights?: ExternalDriveSpaceRights | null;
  facts?: [number, ExternalDriveItemFact][];
  rendition?: DriveRenditionResponse;
  /** The answers of the rendition route in order (the last one repeats); an `Error`-like `{ status, data }` rejects. */
  renditionAnswers?: (DriveRenditionResponse | { status: number; data: Record<string, unknown> })[];
  grant?: DriveContentGrant;
  /** The answers of the content route in order (the last one repeats); an `Error`-like `{ status, data }` rejects. */
  contentAnswers?: (DriveExternalContentResponse | { status: number; data: Record<string, unknown> })[];
  failingMoveIds?: number[];
}

const setup = (options: Setup = {}) => {
  const recorded: Recorded = { reserved: [], sentBodies: [], completed: [], moved: [], trashed: [], createdFolders: [], contentRequests: [], contentChecks: [], endedContentChecks: 0, contentWaits: [], renditionRequests: [], confirmations: [], bulk: [] };
  const completions = options.completions ?? [itemResponse()];
  const confirmAnswers = [...(options.confirmAnswers ?? [])];
  let changes = 0;
  const triggers = {
    reserveUpload: (arg: { driveSpaceId: number; fileName?: string | null }) => {
      recorded.reserved.push({ driveSpaceId: arg.driveSpaceId, fileName: arg.fileName });
      return answer({ reservation: { driveBlobId: 900, sizeBytes: 0 } });
    },
    putUploadContent: (arg: { body: Blob }) => {
      recorded.sentBodies.push(arg.body);
      return answer({ driveBlobId: 900, sizeBytes: arg.body.size });
    },
    putUploadPart: () => {
      throw new Error('not called in this test');
    },
    completeUpload: (arg: DriveExternalUploadCompleteArg) => {
      recorded.completed.push(arg);
      if (options.completionRefusal && options.completionRefusal.atCall === recorded.completed.length) {
        const refusal = options.completionRefusal.error;
        return { unwrap: async () => Promise.reject(refusal) };
      }
      return answer(completions[Math.min(recorded.completed.length, completions.length) - 1] as DriveExternalItemResponse);
    },
    requestContent: (arg: unknown) => {
      recorded.contentRequests.push(arg);
      const contentAnswers = options.contentAnswers;
      if (contentAnswers && contentAnswers.length > 0) {
        const contentAnswer = contentAnswers[Math.min(recorded.contentRequests.length, contentAnswers.length) - 1];
        if (contentAnswer && 'status' in contentAnswer) return { unwrap: async () => Promise.reject(contentAnswer) };
        return answer(contentAnswer);
      }
      return answer({ grant: options.grant ?? { purpose: 'DOWNLOAD', url: '/drive/content/token', fileName: 'Plan.pdf' } });
    },
    requestRendition: (arg: unknown) => {
      recorded.renditionRequests.push(arg);
      const renditionAnswers = options.renditionAnswers;
      if (renditionAnswers && renditionAnswers.length > 0) {
        const renditionAnswer = renditionAnswers[Math.min(recorded.renditionRequests.length, renditionAnswers.length) - 1];
        if (renditionAnswer && 'status' in renditionAnswer) return { unwrap: async () => Promise.reject(renditionAnswer) };
        return answer(renditionAnswer);
      }
      return answer(options.rendition ?? { state: 'PENDING' });
    },
    moveItem: (arg: DriveExternalItemMoveArg) => {
      recorded.moved.push(arg);
      if (options.failingMoveIds?.includes(arg.driveExternalItemId)) {
        return { unwrap: async () => Promise.reject({ status: 403, data: { error: 'The provider does not allow it for this item.' } }) };
      }
      return answer(itemResponse({ item: item({ id: arg.driveExternalItemId, name: arg.name ?? 'Plan.pdf', parentNodeId: arg.targetParentItemId ?? 640 }) }));
    },
    trashItem: (arg: { driveExternalItemId: number }) => {
      recorded.trashed.push(arg.driveExternalItemId);
      return answer({ trashedItemId: arg.driveExternalItemId, parentNodeId: 640 });
    },
    moveItems: (arg: { driveSpaceId: number; driveExternalItemIds: number[]; targetParentItemId?: number | null }) => {
      recorded.bulk.push({ kind: 'move', arg });
      return answer(bulkAnswer(arg.driveExternalItemIds, options.failingMoveIds ?? []));
    },
    copyItems: (arg: { driveSpaceId: number; driveExternalItemIds: number[]; targetParentItemId: number }) => {
      recorded.bulk.push({ kind: 'copy', arg });
      return answer({ ...bulkAnswer(arg.driveExternalItemIds, options.failingMoveIds ?? []), copiedFileCount: 4, refusedLines: ['Reports/Big.zip: larger than 500 files'] });
    },
    trashItemsBulk: (arg: { driveSpaceId: number; driveExternalItemIds: number[] }) => {
      recorded.bulk.push({ kind: 'trash', arg });
      return answer(bulkAnswer(arg.driveExternalItemIds, options.failingMoveIds ?? []));
    },
    createArchive: (arg: { driveSpaceId: number; driveExternalItemIds: number[] }) => {
      recorded.bulk.push({ kind: 'archive', arg });
      return answer({
        archive: {
          driveArchiveId: 5, fileName: 'Reports.zip', fileCount: 3, folderCount: 1, totalBytes: 900, expiresAt: null, downloadUrl: '/drive/content/zip',
          skippedItems: { elements: [{ path: 'Reports/Sheet', reasonCode: 'EXPORT_FAILED', reason: 'Google could not export it.' }] },
        },
      });
    },
    createFolder: (arg: unknown) => {
      recorded.createdFolders.push(arg);
      return answer(itemResponse({ item: item({ id: 650, name: 'Drafts', nodeType: 'FOLDER', externalKind: 'FOLDER', parentNodeId: ROOT_ID }) }));
    },
  } as unknown as ExternalDriveFileActionTriggers;
  const itemFacts = new Map<number, ExternalDriveItemFact>(options.facts ?? [[812, fact()], [640, fact({ name: 'Reports', isFolder: true, externalKind: 'FOLDER', parentNodeId: ROOT_ID })]]);
  const actions = buildExternalDriveFileActions(triggers, {
    spaceId: SPACE_ID,
    rootNodeId: ROOT_ID,
    getSpaceRights: () => (options.rights === undefined ? { canWrite: true, canTrash: true } : options.rights),
    getProviderName: () => 'Google Drive',
    getPlaceLine: () => options.placeLine ?? '',
    itemFacts,
    confirm: async confirmation => {
      recorded.confirmations.push(confirmation);
      return confirmAnswers.length > 0 ? (confirmAnswers.shift() as boolean) : true;
    },
    onChanged: () => {
      changes += 1;
    },
    announceContentCheck: notice => {
      recorded.contentChecks.push({ text: notice.text, purpose: notice.purpose, fileName: notice.fileName });
      return () => {
        recorded.endedContentChecks += 1;
      };
    },
    waitForContentCheck: async ms => {
      recorded.contentWaits.push(ms);
    },
  });
  return { actions, recorded, itemFacts, changeCount: () => changes };
};

const bulkAnswer = (ids: readonly number[], failing: readonly number[]) => ({
  results: { elements: ids.map(id => ({ driveExternalItemId: id, isOk: !failing.includes(id), reasonCode: failing.includes(id) ? 'FORBIDDEN' : null, reason: failing.includes(id) ? 'Not allowed.' : null })) },
  okCount: ids.filter(id => !failing.includes(id)).length,
  skippedCount: ids.filter(id => failing.includes(id)).length,
});

const upload = (name = 'Plan.pdf'): File => new File(['plan'], name, { type: 'application/pdf', lastModified: 1 });

describe('what the rights allow in a connected drive', () => {
  it('refuses by the space first, then by the provider, and leaves an unknown item to the server', () => {
    const provider = 'Google Drive';
    assert.equal(externalDriveRefusalOf('edit', fact(), { canWrite: true, canTrash: false }, provider), null);
    assert.match(externalDriveRefusalOf('edit', fact(), { canWrite: false, canTrash: false }, provider) ?? '', /does not include changes/);
    assert.match(externalDriveRefusalOf('trash', fact(), { canWrite: true, canTrash: false }, provider) ?? '', /does not include deleting/);
    assert.equal(externalDriveRefusalOf('trash', fact(), { canWrite: true, canTrash: true }, provider), null);
    assert.equal(externalDriveRefusalOf('edit', fact({ canEdit: false }), { canWrite: true, canTrash: true }, provider), 'Google Drive does not allow changing “Plan.pdf”.');
    assert.equal(externalDriveRefusalOf('trash', fact({ canTrash: false }), { canWrite: true, canTrash: true }, provider), 'Google Drive does not allow deleting “Plan.pdf”.');
    assert.equal(externalDriveRefusalOf('addInside', fact({ name: 'Reports', canEdit: false }), { canWrite: true, canTrash: true }, provider), 'Google Drive does not allow adding to “Reports”.');
    assert.equal(externalDriveRefusalOf('trash', undefined, { canWrite: true, canTrash: true }, provider), null);
    assert.equal(externalDriveRefusalOf('edit', fact({ canEdit: false }), null, provider), 'Google Drive does not allow changing “Plan.pdf”.');
  });

  it('trashes an item the space and the provider allow, without a second question', async () => {
    const { actions, recorded, itemFacts, changeCount } = setup();
    await actions.trashFiles([812]);
    assert.deepEqual(recorded.trashed, [812]);
    assert.equal(recorded.confirmations.length, 0, 'the manager asked already');
    assert.equal(itemFacts.has(812), false);
    assert.equal(changeCount(), 1);
  });

  it('sends no trash request when the space has no delete right or the provider refuses the item', async () => {
    const withoutTrashRight = setup({ rights: { canWrite: true, canTrash: false } });
    await assert.rejects(withoutTrashRight.actions.trashFiles([812]), /does not include deleting/);
    assert.deepEqual(withoutTrashRight.recorded.trashed, []);

    const providerRefuses = setup({ facts: [[812, fact()], [813, fact({ name: 'Locked.pdf', canTrash: false })]] });
    await assert.rejects(providerRefuses.actions.trashFiles([812, 813]), /does not allow deleting “Locked.pdf”/);
    assert.deepEqual(providerRefuses.recorded.trashed, [], 'one refused item stops the whole delete before any request');

    await assert.rejects(withoutTrashRight.actions.deleteFolder(640), /does not include deleting/);
  });

  it('deletes a folder through the trash route', async () => {
    const { actions, recorded } = setup();
    assert.deepEqual(await actions.deleteFolder(640), { trashedFiles: 0, deletedFolders: 1 });
    assert.deepEqual(recorded.trashed, [640]);
  });

  it('sends no rename or move when the space is read-only or the provider refuses the item', async () => {
    const readOnly = setup({ rights: { canWrite: false, canTrash: false } });
    await assert.rejects(readOnly.actions.patchFile(812, { name: 'Plan v2.pdf' }), /does not include changes/);
    await assert.rejects(readOnly.actions.moveFiles([812], null), /does not include changes/);
    await assert.rejects(readOnly.actions.createFolder({ areaKey: SPACE_ID, parentFolderId: 640, name: 'Drafts' }), /does not include changes/);
    await assert.rejects(readOnly.actions.upload({ areaKey: SPACE_ID, folderId: 640, file: upload(), links: [] }, {}), /does not include changes/);
    assert.equal(readOnly.recorded.confirmations.length, 0);
    assert.equal(readOnly.recorded.moved.length + readOnly.recorded.createdFolders.length + readOnly.recorded.reserved.length, 0);

    const locked = setup({ facts: [[812, fact({ canEdit: false })]] });
    await assert.rejects(locked.actions.patchFile(812, { name: 'Plan v2.pdf' }), /does not allow changing “Plan.pdf”/);
    assert.equal(locked.recorded.confirmations.length, 0, 'nothing is asked for a change that cannot run');
    assert.deepEqual(locked.recorded.moved, []);
  });

  it('refuses a new folder or an upload inside a folder the provider does not let the viewer add to', async () => {
    const { actions, recorded } = setup({ facts: [[640, fact({ name: 'Reports', isFolder: true, canEdit: false })]] });
    await assert.rejects(actions.createFolder({ areaKey: SPACE_ID, parentFolderId: 640, name: 'Drafts' }), /does not allow adding to “Reports”/);
    await assert.rejects(actions.upload({ areaKey: SPACE_ID, folderId: 640, file: upload(), links: [] }, {}), /does not allow adding to “Reports”/);
    assert.equal(recorded.createdFolders.length + recorded.reserved.length, 0);
  });
});

describe('rename and move in a connected drive', () => {
  it('asks once that the change is made at the provider, then renames', async () => {
    const { actions, recorded, changeCount } = setup();
    await actions.patchFile(812, { name: 'Plan final.pdf' });
    assert.equal(recorded.confirmations.length, 1);
    assert.equal(recorded.confirmations[0]?.title, 'Rename “Plan.pdf” to “Plan final.pdf”?');
    assert.equal(recorded.confirmations[0]?.description, 'The change is made directly in Google Drive.');
    assert.deepEqual(recorded.moved, [{ driveExternalItemId: 812, name: 'Plan final.pdf' }]);
    assert.equal(changeCount(), 1);
  });

  it('changes nothing when the person declines', async () => {
    const { actions, recorded, changeCount } = setup({ confirmAnswers: [false] });
    await assert.rejects(actions.patchFile(812, { name: 'Plan final.pdf' }), /Nothing was changed/);
    assert.deepEqual(recorded.moved, []);
    assert.equal(changeCount(), 0);
  });

  it('asks once for several files and moves them in one bulk call into the folder (the root by its item id)', async () => {
    const { actions, recorded } = setup({ facts: [[812, fact()], [813, fact({ name: 'Notes.md' })]] });
    await actions.moveFiles([812, 813], null);
    assert.equal(recorded.confirmations.length, 1);
    assert.equal(recorded.confirmations[0]?.title, 'Move 2 items?');
    assert.deepEqual(recorded.moved, []);
    assert.deepEqual(recorded.bulk, [{ kind: 'move', arg: { driveSpaceId: SPACE_ID, driveExternalItemIds: [812, 813], targetParentItemId: ROOT_ID } }]);
  });

  it('names the target folder, the account and the root in the move question', async () => {
    const { actions, recorded } = setup({ placeLine: 'anna@example.com · Campaigns', facts: [[812, fact()], [640, fact({ name: 'Reports', isFolder: true, externalKind: 'FOLDER', parentNodeId: ROOT_ID })], [641, fact({ name: '2026', isFolder: true, externalKind: 'FOLDER', parentNodeId: 640 })]] });
    await actions.moveFiles([812], 641);
    assert.equal(recorded.confirmations[0]?.description, 'Target: “/Reports/2026” in anna@example.com · Campaigns. The change is made directly in Google Drive.');
    await actions.moveFiles([812], null);
    assert.match(String(recorded.confirmations[1]?.description), /^Target: “\/” in anna@example\.com · Campaigns\./);
  });

  it('moves the others when one item fails and reports the failure', async () => {
    const { actions, recorded, changeCount } = setup({ facts: [[812, fact()], [813, fact({ name: 'Notes.md' })]], failingMoveIds: [812] });
    await assert.rejects(actions.moveFiles([812, 813], 640), /1 item could not be changed\. The provider does not allow it\./);
    assert.deepEqual(recorded.bulk.map(call => call.arg.driveExternalItemIds), [[812, 813]]);
    assert.equal(changeCount(), 1);
  });

  it('renames and moves a folder with one question each', async () => {
    const { actions, recorded } = setup();
    await actions.patchFolder(640, { name: 'Reports 2026' });
    await actions.patchFolder(640, { parentFolderId: null });
    // the second question names the folder as the rename left it
    assert.deepEqual(recorded.confirmations.map(confirmation => confirmation.title), ['Rename “Reports” to “Reports 2026”?', 'Move “Reports 2026”?']);
    assert.deepEqual(recorded.moved, [
      { driveExternalItemId: 640, name: 'Reports 2026' },
      { driveExternalItemId: 640, targetParentItemId: ROOT_ID },
    ]);
  });

  it('stores no description for a file of the provider', async () => {
    const { actions, recorded } = setup();
    await assert.rejects(actions.patchFile(812, { description: 'The plan' }), /has no description here/);
    assert.deepEqual(recorded.moved, []);
  });
});

describe('the delete confirmation of the manager in a connected drive', () => {
  it('words a delete as a move to the trash of the provider and keeps the title', () => {
    const decorated = externalDriveDeleteConfirmOf({ title: 'Delete “Plan.pdf”?', description: 'This cannot be undone.', confirmLabel: 'Delete', confirmVariant: 'destructive' }, 'Google Drive');
    assert.equal(decorated.title, 'Delete “Plan.pdf”?');
    assert.equal(decorated.confirmLabel, 'Move to the trash of Google Drive');
    assert.equal(decorated.description, 'What is deleted here moves to the trash of Google Drive and can be restored there. The change is made directly in Google Drive.');
    assert.equal(decorated.confirmVariant, 'destructive');

    const folder = externalDriveDeleteConfirmOf({ title: 'Delete the folder “Reports”?', confirmLabel: 'Delete folder', confirmVariant: 'destructive' }, 'Google Drive');
    assert.equal(folder.confirmLabel, 'Move to the trash of Google Drive');
  });

  it('leaves every other confirmation as it is', () => {
    const discard: ConfirmOptions = { title: 'Discard changes?', confirmLabel: 'Discard', confirmVariant: 'destructive' };
    assert.equal(externalDriveDeleteConfirmOf(discard, 'Google Drive'), discard);
    const rename: ConfirmOptions = { title: 'Rename “Plan.pdf” to “Plan v2.pdf”?', confirmLabel: 'Rename' };
    assert.equal(externalDriveDeleteConfirmOf(rename, 'Google Drive'), rename);
    const typed: ConfirmOptions = { title: 'Empty the trash?', confirmLabel: 'Delete', confirmVariant: 'destructive', requirePhrase: 'EMPTY' };
    assert.equal(externalDriveDeleteConfirmOf(typed, 'Google Drive'), typed);
  });
});

describe('an upload into a connected drive', () => {
  it('reserves, sends the bytes and completes into the folder', async () => {
    const { actions, recorded, changeCount } = setup();
    const view = await actions.upload({ areaKey: SPACE_ID, folderId: 640, file: upload(), links: [] }, {});
    assert.deepEqual(recorded.reserved, [{ driveSpaceId: SPACE_ID, fileName: 'Plan.pdf' }]);
    assert.equal(recorded.sentBodies.length, 1);
    assert.deepEqual(recorded.completed, [{ driveBlobId: 900, parentItemId: 640, name: 'Plan.pdf' }]);
    assert.equal(recorded.confirmations.length, 0);
    assert.equal(view.id, 812);
    assert.equal(view.scanStatus, 'CLEAN');
    assert.equal(changeCount(), 1);
  });

  it('asks before it replaces a file of that name, then completes again with the revision it saw', async () => {
    const existing = item({ revision: 'rev-7' });
    const { actions, recorded } = setup({
      completions: [itemResponse({ item: existing, isConflict: true, conflictReason: 'A file of that name exists.' }), itemResponse({ item: item({ revision: 'rev-8' }) })],
    });
    const view = await actions.upload({ areaKey: SPACE_ID, folderId: null, file: upload(), links: [] }, {});
    assert.equal(recorded.confirmations.length, 1);
    assert.equal(recorded.confirmations[0]?.title, 'Replace the file?');
    assert.equal(recorded.confirmations[0]?.description, '“Plan.pdf” exists already in this folder. Replacing it changes the file directly in Google Drive.');
    assert.deepEqual(recorded.completed, [
      { driveBlobId: 900, parentItemId: ROOT_ID, name: 'Plan.pdf' },
      { driveBlobId: 900, parentItemId: ROOT_ID, name: 'Plan.pdf', expectedRevision: 'rev-7' },
    ]);
    assert.equal(recorded.reserved.length, 1, 'the upload stays valid for the retry: no second reservation');
    assert.equal(recorded.sentBodies.length, 1);
    assert.equal(view.contentVersion, 'rev-8');
  });

  it('sends the same completion again while the drive still checks the bytes, then shows the written file', async () => {
    const folder = item({ id: ROOT_ID, name: 'Reports' });
    const { actions, recorded, changeCount } = setup({
      completions: [
        itemResponse({ item: folder, path: '/', uploadState: 'PENDING', reasonCode: 'SCAN_PENDING', retryAfterSeconds: 3 }),
        itemResponse({ item: folder, path: '/', uploadState: 'PENDING', reasonCode: 'SCAN_PENDING', retryAfterSeconds: 3 }),
        itemResponse({ item: item({ revision: 'rev-2' }) }),
      ],
    });
    const view = await actions.upload({ areaKey: SPACE_ID, folderId: null, file: upload(), links: [] }, {});
    assert.equal(recorded.completed.length, 3);
    assert.deepEqual(recorded.completed[2], recorded.completed[0], 'the same completion, no new upload');
    assert.equal(recorded.reserved.length, 1);
    assert.equal(recorded.sentBodies.length, 1);
    assert.deepEqual(recorded.contentWaits, [3000, 3000]);
    assert.deepEqual(recorded.contentChecks, [{ text: 'Being checked – the upload finishes by itself', purpose: 'UPLOAD', fileName: 'Plan.pdf' }]);
    assert.equal(recorded.endedContentChecks, 1);
    assert.equal(view.contentVersion, 'rev-2');
    assert.equal(changeCount(), 1);
  });

  it('replaces by name when the existing file names no revision', async () => {
    const { actions, recorded } = setup({ completions: [itemResponse({ item: item({ revision: null }), isConflict: true }), itemResponse()] });
    await actions.upload({ areaKey: SPACE_ID, folderId: 640, file: upload(), links: [] }, {});
    assert.deepEqual(recorded.completed[1], { driveBlobId: 900, parentItemId: 640, name: 'Plan.pdf', replaceExisting: true });
  });

  it('writes nothing when the person keeps the existing file: the upload counts as cancelled', async () => {
    const { actions, recorded, changeCount } = setup({ completions: [itemResponse({ isConflict: true })], confirmAnswers: [false] });
    await assert.rejects(
      actions.upload({ areaKey: SPACE_ID, folderId: 640, file: upload(), links: [] }, {}),
      (error: Error) => error.name === 'AbortError' && /a file with this name exists already/.test(error.message)
    );
    assert.equal(recorded.completed.length, 1);
    assert.equal(changeCount(), 0);
  });

  it('replaces nothing when the file changed again meanwhile and says why', async () => {
    const { actions, recorded } = setup({
      completions: [itemResponse({ isConflict: true }), itemResponse({ item: item({ revision: 'rev-9' }), isConflict: true, conflictReason: 'The file changed since you looked at it.' })],
    });
    await assert.rejects(actions.upload({ areaKey: SPACE_ID, folderId: 640, file: upload(), links: [] }, {}), /The file changed since you looked at it\./);
    assert.equal(recorded.completed.length, 2);
    assert.equal(recorded.confirmations.length, 1, 'asked once, never in a loop');
  });

  it('hands on the refusal when the file changed at the provider during the replace: the upload is gone, nothing is sent again', async () => {
    const refusal = { status: 400, data: { error: 'The file changed at the provider. Upload it again.' } };
    const { actions, recorded, changeCount } = setup({ completions: [itemResponse({ isConflict: true })], completionRefusal: { atCall: 2, error: refusal } });
    await assert.rejects(actions.upload({ areaKey: SPACE_ID, folderId: 640, file: upload(), links: [] }, {}), (error: unknown) => error === refusal);
    assert.equal(recorded.completed.length, 2, 'the refused upload is not completed a third time');
    assert.equal(recorded.reserved.length, 1, 'and not reserved again by itself: the person uploads again');
    assert.equal(recorded.sentBodies.length, 1);
    assert.equal(changeCount(), 0);
  });
});

describe('content of a connected drive', () => {
  it('asks a preview as INLINE and everything else as DOWNLOAD', () => {
    assert.equal(externalDrivePurposeOf({ disposition: 'inline', variant: 'PREVIEW' }), 'INLINE');
    assert.equal(externalDrivePurposeOf({ disposition: 'attachment', variant: 'PREVIEW' }), 'INLINE');
    assert.equal(externalDrivePurposeOf({ disposition: 'attachment' }), 'DOWNLOAD');
    assert.equal(externalDrivePurposeOf({ disposition: 'attachment', variant: 'ORIGINAL' }), 'DOWNLOAD');
  });

  it('hands out the content URL of a download', async () => {
    const { actions, recorded } = setup({ grant: { purpose: 'DOWNLOAD', url: '/drive/content/token', fileName: 'Plan.pdf', expiresAt: '2026-11-28 12:00:00' } });
    assert.deepEqual(await actions.getDownload(812, { disposition: 'attachment' }), { url: '/drive/content/token', fileName: 'Plan.pdf', expiresAt: '2026-11-28 12:00:00' });
    assert.deepEqual(recorded.contentRequests, [{ driveExternalItemId: 812, purpose: 'DOWNLOAD' }]);
  });

  it('asks the rendition route for the PDF of an Office or native document', async () => {
    const pending = setup();
    assert.deepEqual(await pending.actions.getDownload(812, { disposition: 'inline', variant: 'PDF_RENDITION' }), { url: '', fileName: '', state: 'pending', message: null });
    assert.deepEqual(pending.recorded.renditionRequests, [{ driveExternalItemId: 812 }]);
    assert.equal(pending.recorded.contentRequests.length, 0);

    const ready = setup({ rendition: { state: 'READY', grant: { purpose: 'INLINE', url: '/drive/content/pdf', fileName: 'Plan.pdf' } } });
    assert.deepEqual(await ready.actions.getDownload(812, { disposition: 'inline', variant: 'PDF_RENDITION' }), { url: '/drive/content/pdf', fileName: 'Plan.pdf', expiresAt: null, state: 'ready' });

    const failed = setup({ rendition: { state: 'FAILED', reason: 'No PDF rendition for this file.' } });
    assert.deepEqual(await failed.actions.getDownload(812, { disposition: 'inline', variant: 'PDF_RENDITION' }), { url: '', fileName: '', state: 'failed', message: 'No PDF rendition for this file.' });
  });
  it('waits while the malware check of the file runs, says so, then opens the preview by itself', async () => {
    const pendingAnswer: DriveExternalContentResponse = { state: 'PENDING', reasonCode: 'SCAN_PENDING', retryAfterSeconds: 3 };
    const { actions, recorded } = setup({
      contentAnswers: [pendingAnswer, pendingAnswer, { state: 'READY', grant: { purpose: 'INLINE', url: '/drive/content/inline', fileName: 'Plan.pdf', isInline: true } }],
    });
    assert.deepEqual(await actions.getDownload(812, { disposition: 'inline', variant: 'PREVIEW' }), { url: '/drive/content/inline', fileName: 'Plan.pdf', expiresAt: null });
    assert.equal(recorded.contentRequests.length, 3, 'asked again until the check released the file');
    assert.deepEqual(recorded.contentWaits, [3000, 3000], 'after the time the server named');
    assert.deepEqual(recorded.contentChecks, [{ text: 'Being checked – the preview opens by itself', purpose: 'INLINE', fileName: 'Plan.pdf' }], 'one line for the whole wait');
    assert.equal(recorded.endedContentChecks, 1, 'and it ends when the preview opens');
  });

  it('starts the download by itself once the check released the file', async () => {
    const { actions, recorded } = setup({
      contentAnswers: [{ state: 'PENDING', reasonCode: 'SCAN_PENDING', retryAfterSeconds: 2 }, { state: 'READY', grant: { purpose: 'DOWNLOAD', url: '/drive/content/token', fileName: 'Plan.pdf' } }],
    });
    assert.deepEqual(await actions.getDownload(812, { disposition: 'attachment' }), { url: '/drive/content/token', fileName: 'Plan.pdf', expiresAt: null });
    assert.deepEqual(recorded.contentChecks.map(check => check.text), ['Being checked – the download starts by itself']);
    assert.equal(recorded.endedContentChecks, 1);
  });

  it('tells the file manager the download waits, and when it ends (the drawer disables Download meanwhile)', async () => {
    const { actions, recorded } = setup({
      contentAnswers: [{ state: 'PENDING', reasonCode: 'SCAN_PENDING', retryAfterSeconds: 2 }, { state: 'READY', grant: { purpose: 'DOWNLOAD', url: '/drive/content/token', fileName: 'Plan.pdf' } }],
    });
    const waits: string[] = [];
    const options: ExternalDriveDownloadOptions = {
      disposition: 'attachment',
      onWaiting: notice => {
        waits.push(`start: ${notice.text}`);
        return () => waits.push('end');
      },
    };
    assert.deepEqual(await actions.getDownload(812, options), { url: '/drive/content/token', fileName: 'Plan.pdf', expiresAt: null });
    assert.deepEqual(waits, ['start: Being checked – the download starts by itself', 'end'], 'one wait, ended with the answer');
    assert.deepEqual(recorded.contentChecks, [], 'the drawer shows the wait: no loading notice of the host on top');

    const released = setup({ contentAnswers: [{ state: 'READY', grant: { purpose: 'DOWNLOAD', url: '/drive/content/token', fileName: 'Plan.pdf' } }] });
    const noWaits: string[] = [];
    await released.actions.getDownload(812, { disposition: 'attachment', onWaiting: () => void noWaits.push('start') } as ExternalDriveDownloadOptions);
    assert.deepEqual(noWaits, [], 'a released file never waits');
  });

  it('gives up after about two minutes with a sentence, not a raw state', async () => {
    const { actions, recorded } = setup({ contentAnswers: [{ state: 'PENDING', reasonCode: 'SCAN_PENDING', retryAfterSeconds: 10 }] });
    await assert.rejects(actions.getDownload(812, { disposition: 'attachment' }), /The check of “Plan.pdf” takes longer than usual/);
    assert.equal(recorded.contentWaits.reduce((sum, ms) => sum + ms, 0), 120_000, 'bounded to two minutes');
    assert.equal(recorded.endedContentChecks, 1, 'the waiting line ends with the failure');
  });

  it('shows the readable reason of a blocked file instead of the server text', async () => {
    const blocked = setup({ contentAnswers: [{ status: 400, data: { error: '"Plan.pdf" cannot be opened: the malware check found malware in it.', reasonCode: 'CONTENT_INFECTED' } }] });
    await assert.rejects(blocked.actions.getDownload(812, { disposition: 'inline', variant: 'PREVIEW' }), (error: { status?: number; data?: { error?: string; reasonCode?: string } }) => {
      assert.equal(error.status, 400);
      assert.equal(error.data?.reasonCode, 'CONTENT_INFECTED');
      assert.equal(error.data?.error, 'This file cannot be opened: the malware check found malware in it.');
      return true;
    });
    assert.deepEqual(blocked.recorded.contentChecks, [], 'a refusal is no waiting state');
    const typePolicy = setup({ contentAnswers: [{ status: 400, data: { error: 'raw', reasonCode: 'CONTENT_BLOCKED' } }] });
    await assert.rejects(typePolicy.actions.getDownload(812, { disposition: 'attachment' }), (error: { data?: { error?: string } }) => /blocked by the malware check or the type rules/.test(error.data?.error ?? ''));
  });

  it('waits in the preview box while the malware check of a document runs, then opens its PDF by itself', async () => {
    const scanPending: DriveRenditionResponse = { state: 'PENDING', reasonCode: 'SCAN_PENDING', retryAfterSeconds: 3 };
    const { actions, recorded } = setup({
      facts: [[812, fact({ name: 'Budget.docx' })]],
      renditionAnswers: [scanPending, scanPending, { state: 'READY', grant: { purpose: 'RENDITION', url: '/drive/content/pdf', fileName: 'Budget.pdf' } }],
    });
    const waits: string[] = [];
    const options: ExternalDriveDownloadOptions = {
      disposition: 'inline',
      variant: 'PDF_RENDITION',
      onWaiting: notice => {
        waits.push(`start: ${notice.text}`);
        return () => waits.push('end');
      },
    };
    assert.deepEqual(await actions.getDownload(812, options), { url: '/drive/content/pdf', fileName: 'Budget.pdf', expiresAt: null, state: 'ready' });
    assert.equal(recorded.renditionRequests.length, 3, 'asked again until the check released the file');
    assert.deepEqual(recorded.contentWaits, [3000, 3000], 'after the time the server named');
    assert.deepEqual(waits, ['start: Being checked – the preview opens by itself', 'end'], 'the preview box waits once, with the line, and the wait ends with the answer');
    assert.deepEqual(recorded.contentChecks, [], 'the preview box shows the line: no loading notice over the drawer’s head');
    assert.equal(recorded.endedContentChecks, 0);
    assert.ok(!waits.join(' ').includes('Try again in a moment'), 'never "try again" while the screen asks again by itself');
  });

  it('raises the loading notice only when nobody listens to the wait (an older host or file manager)', async () => {
    const scanPending: DriveRenditionResponse = { state: 'PENDING', reasonCode: 'SCAN_PENDING', retryAfterSeconds: 2 };
    const ready: DriveRenditionResponse = { state: 'READY', grant: { purpose: 'RENDITION', url: '/drive/content/pdf', fileName: 'Budget.pdf' } };
    const listened = setup({ facts: [[812, fact({ name: 'Budget.docx' })]], renditionAnswers: [scanPending, ready] });
    const waits: string[] = [];
    await listened.actions.getDownload(812, { disposition: 'inline', variant: 'PDF_RENDITION', onWaiting: notice => void waits.push(`${notice.text}`) } as ExternalDriveDownloadOptions);
    assert.deepEqual(waits, ['Being checked – the preview opens by itself'], 'the preview box waits');
    assert.deepEqual(listened.recorded.contentChecks, [], 'no second line of the same sentence');

    const unlistened = setup({ facts: [[812, fact({ name: 'Budget.docx' })]], renditionAnswers: [scanPending, ready] });
    await unlistened.actions.getDownload(812, { disposition: 'inline', variant: 'PDF_RENDITION' });
    assert.deepEqual(unlistened.recorded.contentChecks.map(check => check.text), ['Being checked – the preview opens by itself'], 'the loading notice is the only sign of the wait');
    assert.equal(unlistened.recorded.endedContentChecks, 1);
  });

  it('hands a conversion that runs to the file manager after the check, and clamps the server pause', async () => {
    const { actions, recorded } = setup({ renditionAnswers: [{ state: 'PENDING', reasonCode: 'SCAN_PENDING', retryAfterSeconds: 600 }, { state: 'PENDING' }] });
    assert.deepEqual(await actions.getDownload(812, { disposition: 'inline', variant: 'PDF_RENDITION' }), { url: '', fileName: '', state: 'pending', message: null });
    assert.deepEqual(recorded.contentWaits, [15_000], 'a pause of ten minutes is bounded');
    assert.equal(recorded.renditionRequests.length, 2);
  });

  it('hands the deferred fetch of a large file (FETCH_PENDING) to the file manager at once, without the malware-check wait', async () => {
    const { actions, recorded } = setup({ renditionAnswers: [{ state: 'PENDING', reasonCode: 'FETCH_PENDING', retryAfterSeconds: 3 }] });
    assert.deepEqual(await actions.getDownload(812, { disposition: 'inline', variant: 'PDF_RENDITION' }), { url: '', fileName: '', state: 'pending', message: null });
    assert.equal(recorded.renditionRequests.length, 1, 'the file manager asks again itself');
    assert.deepEqual(recorded.contentWaits, []);
    assert.deepEqual(recorded.contentChecks, [], 'no "Being checked" line: nothing is being checked yet');
  });

  it('gives up on the preview after about two minutes with the "takes longer" sentence', async () => {
    const { actions, recorded } = setup({ renditionAnswers: [{ state: 'PENDING', reasonCode: 'SCAN_PENDING', retryAfterSeconds: 10 }] });
    await assert.rejects(actions.getDownload(812, { disposition: 'inline', variant: 'PDF_RENDITION' }), /The check of “Plan.pdf” takes longer than usual/);
    assert.equal(recorded.contentWaits.reduce((sum, ms) => sum + ms, 0), 120_000);
    assert.equal(recorded.endedContentChecks, 1);
  });

  it('shows the readable reason of a blocked document in the preview, without a wait', async () => {
    const blocked = setup({ renditionAnswers: [{ status: 400, data: { error: '"Plan.docx" cannot be opened: the malware check found malware in it.', reasonCode: 'CONTENT_INFECTED' } }] });
    await assert.rejects(blocked.actions.getDownload(812, { disposition: 'inline', variant: 'PDF_RENDITION' }), (error: { status?: number; data?: { error?: string; reasonCode?: string } }) => {
      assert.equal(error.status, 400);
      assert.equal(error.data?.reasonCode, 'CONTENT_INFECTED');
      assert.equal(error.data?.error, 'This file cannot be opened: the malware check found malware in it.');
      return true;
    });
    assert.deepEqual(blocked.recorded.contentChecks, [], 'a refusal is no waiting state');
    assert.deepEqual(blocked.recorded.contentWaits, []);
  });

  it('takes the grant of a server before 2.20.2 (no state) as it is', async () => {
    const { actions, recorded } = setup({ contentAnswers: [{ grant: { purpose: 'DOWNLOAD', url: '/drive/content/old', fileName: 'Plan.pdf' } }] });
    assert.deepEqual(await actions.getDownload(812, { disposition: 'attachment' }), { url: '/drive/content/old', fileName: 'Plan.pdf', expiresAt: null });
    assert.deepEqual(recorded.contentChecks, []);
  });
});

describe('selections of a connected drive', () => {
  it('moves files and folders in one bulk call after one question and names the skipped ones', async () => {
    const { actions, recorded, changeCount } = setup({ failingMoveIds: [640] });
    const facts = recorded;
    const result = await actions.moveEntries?.({ fileIds: [812], folderIds: [640], folderId: null });
    assert.equal(facts.confirmations.length, 1);
    assert.deepEqual(recorded.bulk, [{ kind: 'move', arg: { driveSpaceId: SPACE_ID, driveExternalItemIds: [812, 640], targetParentItemId: ROOT_ID } }]);
    assert.deepEqual(result, { doneCount: 1, skipped: [{ id: '640', reason: 'The provider does not allow it.' }] });
    assert.equal(changeCount(), 1);
  });

  it('copies a selection into a folder of the same drive after one question, naming skipped items and refused lines', async () => {
    const { actions, recorded, changeCount } = setup({ failingMoveIds: [640] });
    const result = await actions.copyEntries?.({ fileIds: [812], folderIds: [640], folderId: null });
    assert.equal(recorded.confirmations.length, 1);
    assert.deepEqual(recorded.bulk, [{ kind: 'copy', arg: { driveSpaceId: SPACE_ID, driveExternalItemIds: [812, 640], targetParentItemId: ROOT_ID } }]);
    assert.deepEqual(result, {
      doneCount: 1,
      skipped: [{ id: '640', reason: 'The provider does not allow it.' }, { id: null, name: 'Reports/Big.zip: larger than 500 files', reason: '' }],
    });
    assert.equal(changeCount(), 1);
  });

  it('refuses a copy into another area and one without the write right before any request', async () => {
    const other = setup();
    await assert.rejects(other.actions.copyEntries?.({ fileIds: [812], folderIds: [], folderId: null, targetAreaKey: SPACE_ID + 1 }) ?? Promise.resolve(), /copies only into its own folders/);
    const readOnly = setup({ rights: { canWrite: false, canTrash: false } });
    await assert.rejects(readOnly.actions.copyEntries?.({ fileIds: [812], folderIds: [], folderId: null }) ?? Promise.resolve(), /does not include changes/);
    assert.equal(other.recorded.bulk.length + readOnly.recorded.bulk.length, 0);
  });

  it('trashes a selection in one bulk call and forgets the trashed items', async () => {
    const { actions, recorded, itemFacts } = setup();
    const result = await actions.trashEntries?.({ fileIds: [812], folderIds: [640] });
    assert.deepEqual(recorded.bulk.map(call => call.kind), ['trash']);
    assert.deepEqual(result, { doneCount: 2, skipped: [] });
    assert.equal(itemFacts.has(812), false);
  });

  it('moves several files (no folder) in one bulk call too, and a skipped one fails the call', async () => {
    const { actions, recorded } = setup({ failingMoveIds: [640] });
    await assert.rejects(actions.moveFiles([812, 640], null), /could not be changed\. The provider does not allow it\./);
    assert.deepEqual(recorded.bulk, [{ kind: 'move', arg: { driveSpaceId: SPACE_ID, driveExternalItemIds: [812, 640], targetParentItemId: ROOT_ID } }]);
  });

  it('trashes several files in one bulk call', async () => {
    const { actions, recorded } = setup();
    await actions.trashFiles([812, 640]);
    assert.deepEqual(recorded.bulk.map(call => call.kind), ['trash']);
  });

  it('downloads a selection as one ZIP and hands on what it left out', async () => {
    const { actions, recorded } = setup();
    const archive = await actions.downloadEntries?.({ fileIds: [812], folderIds: [640] });
    assert.deepEqual(recorded.bulk, [{ kind: 'archive', arg: { driveSpaceId: SPACE_ID, driveExternalItemIds: [812, 640] } }]);
    assert.deepEqual(archive, { fileName: 'Reports.zip', downloadUrl: '/drive/content/zip', fileCount: 3, folderCount: 1, skipped: [{ name: 'Reports/Sheet', reason: 'The provider could not export it.' }] });
  });
});

describe('names a connected drive refuses', () => {
  const UNSAFE_NAME_TEXT = 'The name contains invisible or control characters. Please choose another name.';
  const unsafeNameRefusal = { status: 400, data: { error: '"upload" refused: a name cannot contain <U+202E>.', reasonCode: 'NAME_UNSAFE_CHARACTERS' } };

  it('says a refused upload in the person\'s language, status and code kept', async () => {
    const { actions } = setup({ completionRefusal: { atCall: 1, error: unsafeNameRefusal } });
    await assert.rejects(
      actions.upload!({ areaKey: SPACE_ID, folderId: 640, file: upload('Invoice‮fdp.exe'), links: [] } as never, { onProgress: () => undefined }),
      (error: { status: number; data: { error: string; reasonCode: string } }) =>
        error.status === 400 && error.data.error === UNSAFE_NAME_TEXT && error.data.reasonCode === 'NAME_UNSAFE_CHARACTERS'
    );
  });

  it('says a skipped item of a bulk copy by the same text', () => {
    const result = externalDriveEntriesResultOf([
      { results: { elements: [{ driveExternalItemId: 812, isOk: false, reasonCode: 'NAME_UNSAFE_CHARACTERS', reason: 'a name cannot contain <U+202E>' }] }, okCount: 0 } as never,
    ]);
    assert.deepEqual(result.skipped, [{ id: '812', reason: UNSAFE_NAME_TEXT }]);
  });
});

describe('a place of a connected drive set to read only', () => {
  const PLACE_READ_ONLY_TEXT = 'This place is set to read only: nothing can be uploaded, created, copied into, renamed, moved or deleted here.';
  const placeRefusal = {
    status: 403,
    data: { error: 'The place "Reports" of the connection "Team drive" is set to read only: …', reasonCode: 'PLACE_READ_ONLY', agentConnectionDriveRootId: 7001 },
  };

  it('refuses a change at an item of such a place before any request, by the place, not the provider', () => {
    const provider = 'Google Drive';
    const inPlace = fact({ canEdit: false, canTrash: false, isPlaceReadOnly: true });
    assert.equal(externalDriveRefusalOf('edit', inPlace, { canWrite: true, canTrash: true }, provider), PLACE_READ_ONLY_TEXT);
    assert.equal(externalDriveRefusalOf('trash', inPlace, { canWrite: true, canTrash: true }, provider), PLACE_READ_ONLY_TEXT);
    assert.equal(externalDriveRefusalOf('addInside', fact({ name: 'Reports', isFolder: true, canEdit: false, isPlaceReadOnly: true }), { canWrite: true, canTrash: true }, provider), PLACE_READ_ONLY_TEXT);
  });

  it('says the refusal of the server in the person\'s language, status and code kept', async () => {
    const { actions } = setup({ completionRefusal: { atCall: 1, error: placeRefusal } });
    await assert.rejects(
      actions.upload!({ areaKey: SPACE_ID, folderId: 640, file: upload('Plan.pdf'), links: [] } as never, { onProgress: () => undefined }),
      (error: { status: number; data: { error: string; reasonCode: string; agentConnectionDriveRootId: number } }) =>
        error.status === 403 && error.data.error === PLACE_READ_ONLY_TEXT && error.data.reasonCode === 'PLACE_READ_ONLY' && error.data.agentConnectionDriveRootId === 7001
    );
  });

  it('says a skipped item of a bulk action by the same text', () => {
    const result = externalDriveEntriesResultOf([
      { results: { elements: [{ driveExternalItemId: 812, isOk: false, reasonCode: 'PLACE_READ_ONLY', reason: 'The place … is set to read only' }] }, okCount: 0 } as never,
    ]);
    assert.deepEqual(result.skipped, [{ id: '812', reason: PLACE_READ_ONLY_TEXT }]);
  });
});
