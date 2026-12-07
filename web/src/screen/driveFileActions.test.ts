import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import {
  buildCloudDriveFileActions,
  type CloudDriveFileActionTriggers,
  type DriveNodeFact,
  driveArchiveViewOf,
  driveEntriesResultOf,
  drivePurposeOf,
  driveTextContentTypeOf,
  driveUploadCompletionOf,
  fileUploadNameCheckOf,
  isSanitizedImageGrant,
  nextDriveCopyName,
} from './driveFileActions.ts';
import type {
  DriveContentGrant,
  DriveNodeListItem,
  DriveNodeResponse,
  DriveRenditionResponse,
  DriveUploadCompleteArg,
  DriveUploadNameCheckArg,
  DriveUploadNameChecksResponse,
} from '../types.ts';

const item = (overrides: Partial<DriveNodeListItem> = {}): DriveNodeListItem => ({
  id: 812,
  driveSpaceId: 3,
  parentNodeId: 40,
  nodeType: 'FILE',
  name: 'Notes.md',
  extension: 'md',
  contentType: 'text/markdown',
  sizeBytes: 12,
  versionNumber: 5,
  scanStatus: 'CLEAN',
  ...overrides,
});

const answer = <TResult>(result: TResult) => ({ unwrap: async () => result });

interface Recorded {
  completed: DriveUploadCompleteArg[];
  reserved: { fileName?: string | null; contentType?: string | null }[];
  sentBodies: Blob[];
  renditionRequests: unknown[];
}

/** Triggers that record what the writes send; `complete` answers each completed upload. */
const fakeTriggers = (
  complete: (arg: DriveUploadCompleteArg) => DriveNodeResponse,
  rendition: DriveRenditionResponse = { state: 'PENDING' }
): { triggers: CloudDriveFileActionTriggers; recorded: Recorded } => {
  const recorded: Recorded = { completed: [], reserved: [], sentBodies: [], renditionRequests: [] };
  const unused = () => {
    throw new Error('not called in this test');
  };
  const triggers = {
    reserveUpload: (arg: { fileName?: string | null; contentType?: string | null }) => {
      recorded.reserved.push({ fileName: arg.fileName, contentType: arg.contentType });
      return answer({ reservation: { driveBlobId: 900 + recorded.reserved.length, sizeBytes: 0 } });
    },
    putUploadContent: (arg: { body: Blob }) => {
      recorded.sentBodies.push(arg.body);
      return answer({ driveBlobId: 1 });
    },
    putUploadPart: unused,
    completeUpload: (arg: DriveUploadCompleteArg) => {
      recorded.completed.push(arg);
      return answer(complete(arg));
    },
    requestContent: unused,
    requestRendition: (arg: unknown) => {
      recorded.renditionRequests.push(arg);
      return answer(rendition);
    },
    moveNode: unused,
    updateMetadata: unused,
    createFolder: unused,
    moveNodes: unused,
    trashNodes: unused,
    restoreNodes: unused,
    purgeNodes: unused,
    emptyTrash: unused,
    restoreVersion: unused,
    createArchive: unused,
  } as unknown as CloudDriveFileActionTriggers;
  return { triggers, recorded };
};

const nodeFacts = (): Map<number, DriveNodeFact> => new Map([[812, { parentNodeId: 40, name: 'Notes.md', contentType: 'text/markdown' }]]);
const response = (overrides: Partial<DriveNodeResponse> = {}): DriveNodeResponse => ({ driveNode: { id: 812 } as never, path: '/Notes.md', item: item(), ...overrides });

describe('saving a text of the drive', () => {
  it('writes a new version on top of the version the text was read from', async () => {
    const { triggers, recorded } = fakeTriggers(() => response({ item: item({ versionNumber: 6 }) }));
    const actions = buildCloudDriveFileActions(triggers, { spaceId: 3, rootNodeId: 1, canManage: false, nodeFacts: nodeFacts(), getAgentConversationId: () => 24682 });
    const result = await actions.saveText?.(812, { text: '# Notes\n', baseVersionId: 77 });
    assert.equal(result?.status, 'saved');
    assert.equal(recorded.completed.length, 1);
    assert.deepEqual(
      { ...recorded.completed[0], driveBlobId: 0 },
      { driveBlobId: 0, folderNodeId: 40, name: 'Notes.md', comment: null, replaceExisting: false, expectedLatestVersionId: 77, agentConversationId: 24682 }
    );
    assert.deepEqual(recorded.reserved, [{ fileName: 'Notes.md', contentType: 'text/markdown' }]);
    assert.equal(await recorded.sentBodies[0]?.text(), '# Notes\n');
  });

  it('never replaces: a newer version answers a conflict and nothing more is sent', async () => {
    const { triggers, recorded } = fakeTriggers(() => response({ isConflict: true, conflictReason: 'the file has a newer version' }));
    const actions = buildCloudDriveFileActions(triggers, { spaceId: 3, rootNodeId: 1, canManage: false, nodeFacts: nodeFacts() });
    assert.deepEqual(await actions.saveText?.(812, { text: 'mine', baseVersionId: 77 }), { status: 'conflict', message: 'the file has a newer version' });
    assert.equal(recorded.completed.length, 1);
    assert.equal(recorded.completed[0]?.replaceExisting, false);
    assert.equal('agentConversationId' in (recorded.completed[0] ?? {}), false, 'no conversation, no field');
  });

  it('sends "no version" as the base when the base is unknown, so an existing file is a conflict', async () => {
    const { triggers, recorded } = fakeTriggers(() => response({ isConflict: true }));
    const actions = buildCloudDriveFileActions(triggers, { spaceId: 3, rootNodeId: 1, canManage: false, nodeFacts: nodeFacts() });
    assert.equal((await actions.saveText?.(812, { text: 'mine', baseVersionId: null }))?.status, 'conflict');
    assert.equal(recorded.completed[0]?.expectedLatestVersionId, null);
  });

  it('saves a copy beside the file under the next free name', async () => {
    const taken = new Set(['Notes (copy).md', 'Notes (copy 2).md']);
    const { triggers, recorded } = fakeTriggers(arg => (taken.has(arg.name) ? response({ isConflict: true }) : response({ item: item({ id: 990, name: arg.name }) })));
    const actions = buildCloudDriveFileActions(triggers, { spaceId: 3, rootNodeId: 1, canManage: false, nodeFacts: nodeFacts() });
    const copy = await actions.saveTextAsCopy?.(812, { text: 'mine', name: 'Notes (copy).md' });
    assert.equal(copy?.name, 'Notes (copy 3).md');
    assert.deepEqual(recorded.completed.map(arg => arg.name), ['Notes (copy).md', 'Notes (copy 2).md', 'Notes (copy 3).md']);
    // a copy is a new file in the same folder, never a version of a file that has the name
    assert.ok(recorded.completed.every(arg => arg.folderNodeId === 40 && arg.replaceExisting === false && arg.expectedLatestVersionId === null));
  });

  it('refuses a save of a file whose folder it does not know', async () => {
    const { triggers } = fakeTriggers(() => response());
    const actions = buildCloudDriveFileActions(triggers, { spaceId: 3, rootNodeId: 1, canManage: false, nodeFacts: new Map() });
    await assert.rejects(async () => actions.saveText?.(812, { text: 'x', baseVersionId: 1 }));
  });
});

describe('the PDF rendition of a document', () => {
  it('answers the content URL once it is ready', async () => {
    const { triggers, recorded } = fakeTriggers(() => response(), { state: 'READY', grant: { purpose: 'RENDITION', url: '/api/public/drive/content/t', fileName: 'letter.docx.pdf' } });
    const actions = buildCloudDriveFileActions(triggers, { spaceId: 3, rootNodeId: 1, canManage: false, nodeFacts: nodeFacts() });
    assert.deepEqual(await actions.getDownload(812, { disposition: 'inline', variant: 'PDF_RENDITION' }), {
      url: '/api/public/drive/content/t',
      fileName: 'letter.docx.pdf',
      expiresAt: null,
      state: 'ready',
    });
    assert.deepEqual(recorded.renditionRequests, [{ driveNodeId: 812, versionId: null }]);
  });

  it('says pending and failed without a URL', async () => {
    const pending = buildCloudDriveFileActions(fakeTriggers(() => response(), { state: 'PENDING' }).triggers, { spaceId: 3, rootNodeId: 1, canManage: false, nodeFacts: nodeFacts() });
    assert.deepEqual(await pending.getDownload(812, { disposition: 'inline', variant: 'PDF_RENDITION' }), { url: '', fileName: '', state: 'pending', message: null });
    const failed = buildCloudDriveFileActions(fakeTriggers(() => response(), { state: 'FAILED', reason: 'the document is encrypted' }).triggers, { spaceId: 3, rootNodeId: 1, canManage: false, nodeFacts: nodeFacts() });
    assert.deepEqual(await failed.getDownload(812, { disposition: 'inline', variant: 'PDF_RENDITION', versionId: 5 }), { url: '', fileName: '', state: 'failed', message: 'the document is encrypted' });
  });
});

describe('the sanitised picture of an SVG', () => {
  const actionsOf = (grant: DriveContentGrant, contentRequests: unknown[] = []) => {
    const { triggers } = fakeTriggers(() => response());
    (triggers as unknown as { requestContent: (arg: unknown) => unknown }).requestContent = (arg: unknown) => {
      contentRequests.push(arg);
      return answer({ grant });
    };
    return buildCloudDriveFileActions(triggers, { spaceId: 3, rootNodeId: 1, canManage: false, nodeFacts: nodeFacts() });
  };
  const sanitisedGrant: DriveContentGrant = { purpose: 'INLINE', url: '/api/public/drive/content/s', fileName: 'logo.svg', contentType: 'image/svg+xml', isInline: true };

  it('asks for the inline variant and answers the URL of the sanitised copy', async () => {
    const contentRequests: unknown[] = [];
    assert.equal(drivePurposeOf({ disposition: 'inline', variant: 'SANITIZED_IMAGE' }), 'INLINE');
    assert.deepEqual(await actionsOf(sanitisedGrant, contentRequests).getDownload(812, { disposition: 'inline', variant: 'SANITIZED_IMAGE', versionId: 5 }), {
      url: '/api/public/drive/content/s',
      fileName: 'logo.svg',
      expiresAt: null,
      state: 'ready',
    });
    assert.deepEqual(contentRequests, [{ driveNodeId: 812, purpose: 'INLINE', versionId: 5 }]);
  });

  it('hands over no URL when the answer is not the sanitised copy', async () => {
    const noPicture = { url: '', fileName: 'logo.svg', state: 'failed', message: null };
    // no copy could be made: the server answers the uploaded bytes as an attachment
    const attachment = { ...sanitisedGrant, contentType: 'application/octet-stream', isInline: false };
    assert.deepEqual(await actionsOf(attachment).getDownload(812, { disposition: 'inline', variant: 'SANITIZED_IMAGE' }), noPicture);
    // an attachment stays one whatever type it names
    assert.deepEqual(await actionsOf({ ...sanitisedGrant, isInline: false }).getDownload(812, { disposition: 'inline', variant: 'SANITIZED_IMAGE' }), noPicture);
    // a server that does not say `isInline` (before 0.2.0) is not trusted with a picture
    const silent: DriveContentGrant = { purpose: 'INLINE', url: '/api/public/drive/content/s', fileName: 'logo.svg', contentType: 'image/svg+xml' };
    assert.deepEqual(await actionsOf(silent).getDownload(812, { disposition: 'inline', variant: 'SANITIZED_IMAGE' }), noPicture);
    // another inline type is not the sanitised copy of an SVG
    assert.deepEqual(await actionsOf({ ...sanitisedGrant, contentType: 'text/plain; charset=utf-8' }).getDownload(812, { disposition: 'inline', variant: 'SANITIZED_IMAGE' }), noPicture);
  });

  it('reads the grant strictly', () => {
    assert.equal(isSanitizedImageGrant({ isInline: true, contentType: 'image/svg+xml' }), true);
    assert.equal(isSanitizedImageGrant({ isInline: true, contentType: 'Image/SVG+XML; charset=utf-8' }), true);
    assert.equal(isSanitizedImageGrant({ isInline: true, contentType: 'image/svg+xml-evil' }), false);
    assert.equal(isSanitizedImageGrant({ isInline: true, contentType: null }), false);
    assert.equal(isSanitizedImageGrant({ isInline: false, contentType: 'image/svg+xml' }), false);
    assert.equal(isSanitizedImageGrant({ contentType: 'image/svg+xml' }), false);
  });

  it('leaves every other preview as it was', async () => {
    const png: DriveContentGrant = { purpose: 'INLINE', url: '/api/public/drive/content/p', fileName: 'photo.png', contentType: 'image/png', isInline: true };
    assert.deepEqual(await actionsOf(png).getDownload(812, { disposition: 'inline', variant: 'PREVIEW' }), { url: '/api/public/drive/content/p', fileName: 'photo.png', expiresAt: null });
  });
});

describe('names and types of saved texts', () => {
  it('numbers the copies', () => {
    assert.equal(nextDriveCopyName('Notes (copy).md', 2), 'Notes (copy 2).md');
    assert.equal(nextDriveCopyName('Notes (Kopie).md', 4), 'Notes (Kopie 4).md');
    assert.equal(nextDriveCopyName('README (copy)', 2), 'README (copy 2)');
    assert.equal(nextDriveCopyName('plain.txt', 2), 'plain.txt 2');
  });

  it('keeps a stored text type and never sends a type a browser runs', () => {
    assert.equal(driveTextContentTypeOf('a.md', 'text/markdown; charset=utf-8'), 'text/markdown');
    assert.equal(driveTextContentTypeOf('a.md', null), 'text/markdown');
    assert.equal(driveTextContentTypeOf('a.csv', 'application/octet-stream'), 'text/csv');
    assert.equal(driveTextContentTypeOf('a.json', undefined), 'application/json');
    assert.equal(driveTextContentTypeOf('a.ts', 'video/mp2t'), 'text/plain');
    assert.equal(driveTextContentTypeOf('a.php', ''), 'text/plain');
    assert.equal(driveTextContentTypeOf('page.txt', 'text/html'), 'text/plain');
    assert.equal(driveTextContentTypeOf('a.xml', 'application/xml'), 'text/plain');
  });
});

describe('selections of the drive', () => {
  it('reads a bulk answer as done count and skipped ids', () => {
    assert.deepEqual(driveEntriesResultOf({ processedCount: 4, fileCount: 3, folderCount: 1, hasMore: false, skipped: { elements: [{ driveNodeId: 9, reason: 'In the trash already.' }] } }), {
      doneCount: 4,
      skipped: [{ id: '9', reason: 'In the trash already.' }],
    });
  });

  it('says the reason of a skipped node by its code; the server sentence only without a known code', () => {
    const result = driveEntriesResultOf({
      processedCount: 1, fileCount: 1, folderCount: 0, hasMore: false,
      skipped: { elements: [
        { driveNodeId: 9, reasonCode: 'NOT_TRASHED', reason: 'not in the trash' },
        { driveNodeId: 10, reasonCode: 'ROOT_FOLDER', reason: 'the root' },
        { driveNodeId: 11, reasonCode: null, reason: 'an old service sentence' },
      ] },
    });
    assert.deepEqual(result.skipped, [
      { id: '9', reason: 'It is not in the trash.' },
      { id: '10', reason: 'The top folder of a space stays where it is.' },
      { id: '11', reason: 'an old service sentence' },
    ]);
  });

  it('opens a prepared ZIP and names the paths it left out', () => {
    const archive = {
      driveArchiveId: 1, fileName: 'Plan.zip', fileCount: 2, folderCount: 1, totalBytes: 10, expiresAt: null, downloadUrl: '/drive/content/zip',
      skippedItems: { elements: [{ path: 'Plan/scan.pdf', reasonCode: 'PENDING', reason: 'Still in its check.' }] },
    };
    assert.deepEqual(driveArchiveViewOf(archive), { fileName: 'Plan.zip', downloadUrl: '/drive/content/zip', fileCount: 2, folderCount: 1, skipped: [{ name: 'Plan/scan.pdf', reason: 'Its check is still running.' }] });
    assert.throws(() => driveArchiveViewOf({ ...archive, downloadUrl: null }));
  });
});

describe('uploads whose name is taken (the conflict question)', () => {
  const file = () => new File(['hello'], 'Notes.md', { type: 'text/markdown', lastModified: 1 });
  const uploadInput = (resolution?: Parameters<typeof driveUploadCompletionOf>[1]) => ({ areaKey: 3, folderId: 40, file: file(), links: [], ...(resolution ? { resolution } : {}) });
  const noProgress = { onProgress: () => undefined };

  it('reads the check: taken file with its newest version, a folder never a version', () => {
    const fileCheck = fileUploadNameCheckOf({
      name: 'Notes.md', isTaken: true, keepBothName: 'Notes (2).md', canAddVersion: true, existingLatestVersionId: 77, existingItem: item(),
    });
    assert.deepEqual(fileCheck, {
      name: 'Notes.md', isTaken: true, keepBothName: 'Notes (2).md', isFolder: false, existingFileId: 812, existingVersionId: 77, canAddVersion: true,
    });
    const folderCheck = fileUploadNameCheckOf({
      name: 'Reports', isTaken: true, isFolder: true, keepBothName: 'Reports (2)', canAddVersion: true, existingItem: item({ nodeType: 'FOLDER', name: 'Reports' }),
    });
    assert.equal(folderCheck.canAddVersion, false);
    assert.equal(folderCheck.existingFileId, null);
    const readOnly = fileUploadNameCheckOf({ name: 'Notes.md', isTaken: true, keepBothName: 'Notes (2).md', canAddVersion: false, existingItem: item() });
    assert.equal(readOnly.canAddVersion, false);
    const free = fileUploadNameCheckOf({ name: 'new.txt', isTaken: false, keepBothName: '', canAddVersion: false });
    assert.equal(free.keepBothName, 'new.txt');
  });

  it('checks the names of a batch in the folder (the root as its node)', async () => {
    const { triggers } = fakeTriggers(() => response());
    const sent: DriveUploadNameCheckArg[] = [];
    const checked: DriveUploadNameChecksResponse = { items: { elements: [{ name: 'Notes.md', isTaken: true, keepBothName: 'Notes (2).md', canAddVersion: true, existingLatestVersionId: 77, existingItem: item() }] } };
    const withCheck = { ...triggers, checkUploadNames: (arg: DriveUploadNameCheckArg) => { sent.push(arg); return answer(checked); } } as unknown as CloudDriveFileActionTriggers;
    const actions = buildCloudDriveFileActions(withCheck, { spaceId: 3, rootNodeId: 1, canManage: false, nodeFacts: nodeFacts() });
    const checks = await actions.checkUploadNames?.({ areaKey: 3, folderId: null, names: ['Notes.md'] });
    assert.deepEqual(sent, [{ driveSpaceId: 3, folderNodeId: 1, names: ['Notes.md'] }]);
    assert.equal(checks?.[0]?.existingFileId, 812);
  });

  it('offers no check without the trigger (an older api): uploads go plain', () => {
    const { triggers } = fakeTriggers(() => response());
    const actions = buildCloudDriveFileActions(triggers, { spaceId: 3, rootNodeId: 1, canManage: false, nodeFacts: nodeFacts() });
    assert.equal(actions.checkUploadNames, undefined);
  });

  it('a new version completes on top of the checked version, under the same name', async () => {
    const { triggers, recorded } = fakeTriggers(() => response({ item: item({ versionNumber: 6 }) }));
    const actions = buildCloudDriveFileActions(triggers, { spaceId: 3, rootNodeId: 1, canManage: false, nodeFacts: nodeFacts() });
    const uploaded = await actions.upload(uploadInput({ kind: 'version', fileId: 812, baseVersionId: 77 }), noProgress);
    assert.equal(uploaded.id, 812);
    assert.equal(recorded.completed[0]?.name, 'Notes.md');
    assert.equal(recorded.completed[0]?.folderNodeId, 40);
    assert.equal(recorded.completed[0]?.expectedLatestVersionId, 77);
    assert.equal(recorded.completed[0]?.replaceExisting, false);
  });

  it('a new version without a known base goes on top of the newest', () => {
    assert.deepEqual(driveUploadCompletionOf('Notes.md', { kind: 'version', fileId: 812, baseVersionId: null }), { name: 'Notes.md', replaceExisting: true });
  });

  it('keep both completes under the proposed name, never replacing', async () => {
    const { triggers, recorded } = fakeTriggers(() => response({ item: item({ id: 813, name: 'Notes (2).md' }) }));
    const actions = buildCloudDriveFileActions(triggers, { spaceId: 3, rootNodeId: 1, canManage: false, nodeFacts: nodeFacts() });
    const uploaded = await actions.upload(uploadInput({ kind: 'keepBoth', name: 'Notes (2).md' }), noProgress);
    assert.equal(uploaded.name, 'Notes (2).md');
    assert.equal(recorded.completed[0]?.name, 'Notes (2).md');
    assert.equal(recorded.completed[0]?.replaceExisting, false);
    assert.equal('expectedLatestVersionId' in (recorded.completed[0] ?? {}), false);
  });

  it('a version written after the question is refused with a reason that invites a retry', async () => {
    const { triggers } = fakeTriggers(() => response({ isConflict: true, conflictReason: 'the file has a newer version' }));
    const actions = buildCloudDriveFileActions(triggers, { spaceId: 3, rootNodeId: 1, canManage: false, nodeFacts: nodeFacts() });
    await assert.rejects(actions.upload(uploadInput({ kind: 'version', fileId: 812, baseVersionId: 77 }), noProgress), /newer version meanwhile/);
    await assert.rejects(actions.upload(uploadInput({ kind: 'keepBoth', name: 'Notes (2).md' }), noProgress), /was taken meanwhile/);
  });

  it('a plain upload of a taken name keeps its refusal', async () => {
    const { triggers, recorded } = fakeTriggers(() => response({ isConflict: true }));
    const actions = buildCloudDriveFileActions(triggers, { spaceId: 3, rootNodeId: 1, canManage: false, nodeFacts: nodeFacts() });
    await assert.rejects(actions.upload(uploadInput(), noProgress), /exists already in this folder/);
    assert.equal(recorded.completed[0]?.replaceExisting, false);
  });
});

describe('purge and empty trash without the manage right', () => {
  it('are offered with the grant that empties the trash, and only then', () => {
    const { triggers } = fakeTriggers(() => response());
    const withoutRight = buildCloudDriveFileActions(triggers, { spaceId: 3, rootNodeId: 1, canManage: false, nodeFacts: nodeFacts() });
    assert.equal(withoutRight.purgeFiles, undefined);
    assert.equal(withoutRight.emptyTrash, undefined);
    const withGrant = buildCloudDriveFileActions(triggers, { spaceId: 3, rootNodeId: 1, canManage: false, canEmptyTrash: true, nodeFacts: nodeFacts() });
    assert.equal(typeof withGrant.purgeFiles, 'function');
    assert.equal(typeof withGrant.emptyTrash, 'function');
  });
});

describe('names the drive refuses', () => {
  const unsafeNameRefusal = { status: 400, data: { error: 'a name cannot contain <U+202E>.', reasonCode: 'NAME_UNSAFE_CHARACTERS' } };
  const refusing = () => ({ unwrap: async () => Promise.reject(unsafeNameRefusal) });
  const UNSAFE_NAME_TEXT = 'The name contains invisible or control characters. Please choose another name.';

  it('says a refused new folder, rename and upload in the person\'s language', async () => {
    const { triggers } = fakeTriggers(() => response());
    const actions = buildCloudDriveFileActions(
      { ...triggers, createFolder: refusing, moveNode: refusing, completeUpload: refusing } as unknown as CloudDriveFileActionTriggers,
      { spaceId: 3, rootNodeId: 1, canManage: false, nodeFacts: nodeFacts() }
    );
    const isTranslated = (error: { status: number; data: { error: string; reasonCode: string } }) =>
      error.status === 400 && error.data.error === UNSAFE_NAME_TEXT && error.data.reasonCode === 'NAME_UNSAFE_CHARACTERS';
    await assert.rejects(actions.createFolder!({ areaKey: 3, parentFolderId: null, name: 'Invoice‮fdp.exe' }), isTranslated);
    await assert.rejects(actions.patchFile!('812', { name: 'Invoice‮fdp.exe' }), isTranslated);
    await assert.rejects(
      actions.upload!({ areaKey: 3, folderId: 40, file: new File(['x'], 'Invoice‮fdp.exe'), links: [] } as never, { onProgress: () => undefined }),
      isTranslated
    );
  });

  it('says a refused row of a copy by the same text', () => {
    const result = driveEntriesResultOf({
      processedCount: 0, fileCount: 0, folderCount: 0, hasMore: false,
      skipped: { elements: [{ driveNodeId: 9, reasonCode: 'NAME_UNSAFE_CHARACTERS', reason: 'a name cannot contain <U+202E>' }] },
    });
    assert.deepEqual(result.skipped, [{ id: '9', reason: UNSAFE_NAME_TEXT }]);
  });
});
