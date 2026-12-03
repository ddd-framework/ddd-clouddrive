import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import { DRIVE_DELETED_UPLOADER_LABEL, driveUploaderNameOf, driveUploaderViewsOf } from './driveFileMapping.ts';

describe('uploader names of the "Uploaded by" filter', () => {
  it('shows a deleted account under the fallback label, never its principal key', () => {
    const views = driveUploaderViewsOf([
      { principalKey: 'account:7', name: 'Ana', nodeCount: 2, fileCount: 2 },
      { principalKey: 'account:44', name: DRIVE_DELETED_UPLOADER_LABEL, isDeletedAccount: true, nodeCount: 1, fileCount: 1 },
      { principalKey: 'account:45', name: null, nodeCount: 1, fileCount: 1 },
      { principalKey: null, name: 'Ben', nodeCount: 1, fileCount: 1 },
    ]);
    assert.deepEqual(views, [
      { key: 'account:7', name: 'Ana', fileCount: 2 },
      { key: 'account:44', name: 'Deleted account', fileCount: 1 },
      { key: 'account:45', name: 'Deleted account', fileCount: 1 },
    ]);
    assert.ok(views.every(view => !view.name.startsWith('account:')));
  });

  it("keeps a host's own label of a deleted account and the key of a system job", () => {
    assert.equal(driveUploaderNameOf({ principalKey: 'account:44', name: 'Former employee', isDeletedAccount: true }), 'Former employee');
    assert.equal(driveUploaderNameOf({ principalKey: 'system:import', name: null }), 'system:import');
  });
});
