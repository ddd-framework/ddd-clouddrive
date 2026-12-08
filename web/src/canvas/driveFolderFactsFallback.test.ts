import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import type { DriveExternalItem, DriveNode } from '../types.ts';
import { parseDriveFolderWidgetPayload } from './cloudDriveFileCanvas.ts';
import {
  buildDriveFolderFactsLoaderInput,
  DRIVE_FOLDER_FACTS_LISTED_ENTRIES,
  type DriveFolderFactsLoaderInput,
  driveFolderAgentSpaceKeyOf,
  driveFolderFactsOfDriveNodes,
  driveFolderFactsOfExternalItems,
  escapeUnsafeNameCharacters,
  loadDriveFolderFactsOnce,
} from './driveFolderFactsFallback.ts';

const driveNode = (id: number, fields: Partial<DriveNode> = {}): DriveNode => ({
  id,
  driveSpaceId: 7,
  nodeType: 'FILE',
  name: `file-${id}.txt`,
  contentType: 'text/plain',
  sizeBytes: 100,
  currentVersionId: id * 10,
  ...fields,
});

const externalItem = (id: number, fields: Partial<DriveExternalItem> = {}): DriveExternalItem =>
  ({ id, driveSpaceId: 9, nodeType: 'FILE', name: `item-${id}.pdf`, contentType: 'application/pdf', sizeBytes: 50, externalKind: 'FILE', canEdit: false, canTrash: false, ...fields }) as DriveExternalItem;

describe('the facts of a DriveFolder card written before the counts', () => {
  it('counts the first listing page of our drive as the tool does, pictures first', () => {
    const facts = driveFolderFactsOfDriveNodes(
      [
        driveNode(1, { nodeType: 'FOLDER', name: 'Invoices', contentType: null, sizeBytes: null }),
        driveNode(2),
        driveNode(3, { name: 'photo.jpg', contentType: 'image/jpeg', sizeBytes: 2000 }),
        // a picture waiting for its scan has no thumbnail
        driveNode(4, { name: 'new.png', contentType: 'image/png', currentVersionId: null }),
        driveNode(5, { name: 'b.webp', contentType: 'IMAGE/WEBP' }),
        driveNode(6),
      ],
      false
    );
    assert.equal(facts.fileCount, 5);
    assert.equal(facts.folderCount, 1);
    assert.equal(facts.filesSizeBytes, 2400);
    assert.equal(facts.hasMoreEntries, false);
    assert.deepEqual(
      facts.thumbnails.map(thumbnail => [thumbnail.reference, thumbnail.isPicture]),
      [
        ['drive/3', true],
        ['drive/5', true],
        ['drive/2', false],
        ['drive/4', false],
      ]
    );
  });

  it('marks a folder with a next page as holding more, and counts at most one page', () => {
    assert.equal(driveFolderFactsOfDriveNodes([driveNode(1)], true).hasMoreEntries, true);
    const nodes = Array.from({ length: DRIVE_FOLDER_FACTS_LISTED_ENTRIES + 1 }, (_, index) => driveNode(index + 1));
    const facts = driveFolderFactsOfDriveNodes(nodes, false);
    assert.equal(facts.fileCount, DRIVE_FOLDER_FACTS_LISTED_ENTRIES);
    assert.equal(facts.hasMoreEntries, true);
  });

  it('draws the files of a connected drive as their type and shows unsafe names visibly', () => {
    const facts = driveFolderFactsOfExternalItems(
      [externalItem(1, { nodeType: 'FOLDER', externalKind: 'FOLDER' }), externalItem(2, { name: 'Invoice\u202Efdp.exe', contentType: 'image/png' })],
      false
    );
    assert.equal(facts.fileCount, 1);
    assert.equal(facts.folderCount, 1);
    assert.deepEqual(facts.thumbnails, [{ reference: 'external/2', name: 'Invoice<U+202E>fdp.exe', contentType: 'image/png', isPicture: false }]);
    assert.equal(escapeUnsafeNameCharacters('a\u200Db\u{E0041}'), 'a<U+200D>b<U+E0041>');
  });

  it('asks the host loader once per folder and keeps a failure as no facts', async () => {
    const folder = parseDriveFolderWidgetPayload(JSON.stringify({ driveNodeId: 40, name: 'Reports' }));
    assert.ok(folder !== null && folder.facts === null);
    let calls = 0;
    const loader = async () => {
      calls += 1;
      // a loader of a host may leave out a field of a thumbnail: the facts are read, not trusted
      return { fileCount: 3, folderCount: 1, filesSizeBytes: 12, hasMoreEntries: false, thumbnails: [{ reference: 'drive/41', name: 'a.png', isPicture: true }] } as never;
    };
    const [first, second] = await Promise.all([loadDriveFolderFactsOnce(loader, folder), loadDriveFolderFactsOnce(loader, folder)]);
    assert.equal(calls, 1);
    assert.equal(first, second);
    assert.equal(first?.fileCount, 3);
    assert.deepEqual(first?.thumbnails, [{ reference: 'drive/41', name: 'a.png', contentType: null, isPicture: true }]);

    let failingCalls = 0;
    const failingLoader = async () => {
      failingCalls += 1;
      throw new Error('offline');
    };
    assert.equal(await loadDriveFolderFactsOnce(failingLoader, folder), null);
    assert.equal(await loadDriveFolderFactsOnce(failingLoader, folder), null);
    assert.equal(failingCalls, 1);
    // an answer of another shape is no facts
    assert.equal(await loadDriveFolderFactsOnce(async () => ({ fileCount: -1 }) as never, folder), null);
  });

  it('reads the block’s agent space from its prop, else from its payload, under the host’s field', () => {
    const payload = JSON.stringify({ driveNodeId: 40, locationId: 12 });
    assert.equal(driveFolderAgentSpaceKeyOf({ locationId: '7' }, payload, 'locationId'), '7');
    assert.equal(driveFolderAgentSpaceKeyOf({}, payload, 'locationId'), 12);
    assert.equal(driveFolderAgentSpaceKeyOf({ agentSpaceId: 3 }, payload, 'agentSpaceId'), 3);
    assert.equal(driveFolderAgentSpaceKeyOf({ locationId: ' ' }, '{not json', 'locationId'), null);
    assert.equal(driveFolderAgentSpaceKeyOf({}, JSON.stringify({ locationId: { id: 1 } }), 'locationId'), null);
  });

  it('hands the loader one object: the folder’s fields, its agent space and its id', async () => {
    const folder = parseDriveFolderWidgetPayload(JSON.stringify({ externalItemId: 55, driveSpaceId: 9, name: 'Shared' }));
    assert.ok(folder !== null);
    const received: DriveFolderFactsLoaderInput[] = [];
    const loader = async (input: DriveFolderFactsLoaderInput) => {
      received.push(input);
      return { fileCount: 1, folderCount: 0 } as never;
    };
    await loadDriveFolderFactsOnce(loader, buildDriveFolderFactsLoaderInput(folder, 12));
    await loadDriveFolderFactsOnce(loader, buildDriveFolderFactsLoaderInput(folder, 12));
    // the same folder in another agent space is read again (the host may answer under that space's rights)
    await loadDriveFolderFactsOnce(loader, buildDriveFolderFactsLoaderInput(folder, 13));
    assert.deepEqual(
      received.map(input => [input.reference, input.folderId, input.driveSpaceId, input.agentSpaceKey]),
      [
        ['external/55', 55, 9, 12],
        ['external/55', 55, 9, 13],
      ]
    );
  });

  it('keeps a loader of 0.17 that reads only the folder’s fields working', async () => {
    const folder = parseDriveFolderWidgetPayload(JSON.stringify({ driveNodeId: 70, driveSpaceId: 4 }));
    assert.ok(folder !== null);
    // typed as 0.17 typed it: the folder's fields only
    const oldLoader = async (oldFolder: NonNullable<typeof folder>) => ({ fileCount: oldFolder.driveNodeId ?? 0, folderCount: 0 }) as never;
    assert.equal((await loadDriveFolderFactsOnce(oldLoader, folder))?.fileCount, 70);
    let seen: DriveFolderFactsLoaderInput | null = null;
    await loadDriveFolderFactsOnce(async input => {
      seen = input;
      return null;
    }, folder);
    assert.deepEqual(seen === null ? null : [(seen as DriveFolderFactsLoaderInput).agentSpaceKey, (seen as DriveFolderFactsLoaderInput).folderId], [null, 70]);
  });
});
