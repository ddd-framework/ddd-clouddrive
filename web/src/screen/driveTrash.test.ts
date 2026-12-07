import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import { buildCloudDriveRequests } from '../api.ts';
import type { DriveNodeBulkResult, DriveTrashEntry } from '../types.ts';
import { driveVersionViewOf } from './driveFileMapping.ts';
import { type DriveTrashEntryTriggers, driveTrashAreaViewOf, driveTrashEntryViewOf, purgeDriveTrashEntries, restoreDriveTrashEntries } from './driveTrash.ts';

const entryOf = (overrides: Partial<DriveTrashEntry>): DriveTrashEntry => ({
  kind: 'NODE',
  id: 31,
  driveSpaceId: 7,
  spaceDisplayName: 'Bibliothek',
  driveNodeId: 31,
  name: 'plan.pdf',
  nodeType: 'FILE',
  extension: 'pdf',
  originPath: 'Reports',
  isOriginFolderGone: false,
  canRestore: true,
  canPurge: false,
  ...overrides,
});

const done = (processedCount: number): DriveNodeBulkResult => ({ processedCount, fileCount: processedCount, folderCount: 0, hasMore: false });

describe('drive trash over every space', () => {
  it('maps files, folders and versions with their original place', () => {
    const file = driveTrashEntryViewOf(entryOf({ trashedByName: 'Example Org', trashedAt: '2026-12-03T10:00:00+00:00' }));
    assert.equal(file.key, 'file-31');
    assert.equal(file.family, 'PDF');
    assert.equal(file.areaKey, 7);
    assert.equal(file.deletedBy, 'Example Org');
    const folder = driveTrashEntryViewOf(entryOf({ id: 14, driveNodeId: 14, nodeType: 'FOLDER', name: 'Alt', extension: '', isOriginFolderGone: true, originPath: '', sizeBytes: 0 }));
    assert.equal(folder.kind, 'folder');
    assert.equal(folder.isOriginFolderGone, true);
    assert.equal(folder.sizeBytes, null);
    const version = driveTrashEntryViewOf(entryOf({ kind: 'VERSION', id: 901, versionNumber: 2, originPath: 'Reports/plan.pdf' }));
    assert.equal(version.key, 'version-901');
    assert.equal(version.fileId, 31);
    assert.equal(version.versionNumber, 2);
    const area = driveTrashAreaViewOf({ driveSpaceId: 7, displayName: 'Bibliothek', entryCount: 2, isCut: false, canRestore: true, canEmpty: false, trashRetentionDays: 30 });
    assert.deepEqual([area.areaKey, area.canEmpty, area.retentionDays], [7, false, 30]);
  });

  it('restores and purges per space: nodes in one call, versions by their routes', async () => {
    const calls: string[] = [];
    const triggers: DriveTrashEntryTriggers = {
      restoreNodes: async (spaceId, nodeIds) => (calls.push(`restoreNodes ${spaceId} ${nodeIds.join(',')}`), done(nodeIds.length)),
      purgeNodes: async (spaceId, nodeIds) => (calls.push(`purgeNodes ${spaceId} ${nodeIds.join(',')}`), done(nodeIds.length)),
      restoreVersion: async (fileId, versionId) => calls.push(`restoreVersion ${fileId} ${versionId}`),
      purgeVersions: async (spaceId, versionIds) => (calls.push(`purgeVersions ${spaceId} ${versionIds.join(',')}`), { ...done(0), versionCount: versionIds.length }),
    };
    const entries = [
      driveTrashEntryViewOf(entryOf({})),
      driveTrashEntryViewOf(entryOf({ kind: 'VERSION', id: 901 })),
      driveTrashEntryViewOf(entryOf({ id: 40, driveNodeId: 40, driveSpaceId: 8 })),
    ];
    assert.equal((await restoreDriveTrashEntries(triggers, entries)).doneCount, 3);
    assert.equal((await purgeDriveTrashEntries(triggers, entries)).doneCount, 3);
    assert.deepEqual(calls, [
      'restoreNodes 7 31',
      'restoreVersion 31 901',
      'restoreNodes 8 40',
      'purgeNodes 7 31',
      'purgeVersions 7 901',
      'purgeNodes 8 40',
    ]);
  });

  it('marks a version trashable only when the drive says so', () => {
    const base = { id: 7, driveNodeId: 41, versionNumber: 1, isCurrent: false, isLatest: false, isRestorable: true };
    assert.equal(driveVersionViewOf({ ...base, isTrashable: true }).canTrash, true);
    assert.equal(driveVersionViewOf(base).canTrash, null, 'an older drive service: no "Delete version"');
    assert.equal(driveVersionViewOf({ ...base, isCurrent: true, isTrashable: false, trashRefusalCode: 'VERSION_IS_CURRENT' }).trashRefusal, 'current');
    assert.equal(driveVersionViewOf({ ...base, isTrashable: false, trashRefusalCode: 'NO_WRITE_RIGHT' }).trashRefusal, 'noRight');
  });

  it('asks one page of the trash over every space, filtered on the server', () => {
    const requests = buildCloudDriveRequests('/api/admin/common/cloudDrive');
    assert.equal(requests.trashOverview({ driveSpaceId: 7, limit: 200 }).url, '/api/admin/common/cloudDrive/trash?driveSpaceId=7&limit=200');
    assert.equal(requests.trashOverview({ driveSpaceId: null, limit: 100 }).url, '/api/admin/common/cloudDrive/trash?limit=100');
  });
});

describe('the origin filter of the lists', () => {
  it('sends the origins as one comma list `origin` on children and search, nothing without them', () => {
    const requests = buildCloudDriveRequests('/api/drive');
    assert.equal(requests.children({ driveSpaceId: 3, recursive: true, origins: ['AGENT', 'UPLOAD'] }).url, '/api/drive/spaces/3/children?includeSystem=false&recursive=true&origin=AGENT%2CUPLOAD');
    assert.equal(requests.search({ driveSpaceId: 3, query: 'plan', origins: ['COPY'] }).url, '/api/drive/spaces/3/search?query=plan&includeSystem=false&origin=COPY');
    assert.equal(requests.children({ driveSpaceId: 3, origins: [] }).url, '/api/drive/spaces/3/children?includeSystem=false');
  });
});

describe('system folders in the searches', () => {
  // the service shows system nodes to a manager when includeSystem is absent: both searches always send it
  it('sends includeSystem on search and the search over every space always, false when it is not given', () => {
    const requests = buildCloudDriveRequests('/api/drive');
    assert.equal(requests.search({ driveSpaceId: 3, query: 'plan', includeSystem: false }).url, '/api/drive/spaces/3/search?query=plan&includeSystem=false');
    assert.equal(requests.search({ driveSpaceId: 3, query: 'plan' }).url, '/api/drive/spaces/3/search?query=plan&includeSystem=false');
    assert.equal(requests.search({ driveSpaceId: 3, query: 'plan', includeSystem: true }).url, '/api/drive/spaces/3/search?query=plan&includeSystem=true');
    assert.equal(requests.crossSpaceSearch({ query: 'plan', spaceIds: '3', includeSystem: false }).url, '/api/drive/search?query=plan&spaceIds=3&includeSystem=false');
    assert.equal(requests.crossSpaceSearch({ query: 'work' }).url, '/api/drive/search?query=work&includeSystem=false');
    assert.equal(requests.crossSpaceSearch({ query: 'work', includeSystem: true }).url, '/api/drive/search?query=work&includeSystem=true');
  });

  it('sends includeSystem=false on the uploaders and folders lists the screen asks for', () => {
    const requests = buildCloudDriveRequests('/api/drive');
    assert.equal(requests.uploaders({ driveSpaceId: 3, folderNodeId: 7, includeSystem: false }).url, '/api/drive/spaces/3/uploaders?folderNodeId=7&includeSystem=false');
    assert.equal(requests.folders({ driveSpaceId: 3, includeSystem: false }).url, '/api/drive/spaces/3/folders?includeSystem=false');
  });

  // the service shows system nodes to a manager when includeSystem is absent: every list always sends it
  it('sends includeSystem on children, familyCounts, folders and uploaders always, false when it is not given', () => {
    const requests = buildCloudDriveRequests('/api/drive');
    assert.equal(requests.children({ driveSpaceId: 3, folderNodeId: 7 }).url, '/api/drive/spaces/3/children?folderNodeId=7&includeSystem=false');
    assert.equal(requests.children({ driveSpaceId: 3, includeSystem: true }).url, '/api/drive/spaces/3/children?includeSystem=true');
    assert.equal(requests.familyCounts({ driveSpaceId: 3, recursive: true }).url, '/api/drive/spaces/3/familyCounts?includeSystem=false&recursive=true');
    assert.equal(requests.familyCounts({ driveSpaceId: 3, includeSystem: true }).url, '/api/drive/spaces/3/familyCounts?includeSystem=true');
    assert.equal(requests.folders({ driveSpaceId: 3 }).url, '/api/drive/spaces/3/folders?includeSystem=false');
    assert.equal(requests.folders({ driveSpaceId: 3, includeSystem: true }).url, '/api/drive/spaces/3/folders?includeSystem=true');
    assert.equal(requests.uploaders({ driveSpaceId: 3 }).url, '/api/drive/spaces/3/uploaders?includeSystem=false');
    assert.equal(requests.uploaders({ driveSpaceId: 3, includeSystem: true }).url, '/api/drive/spaces/3/uploaders?includeSystem=true');
  });
});
