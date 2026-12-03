import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import { parseRecentDriveSpaceIds, RECENT_DRIVE_SPACES_LIMIT, startDriveSpaceIdOf, withRecentDriveSpace } from './recentDriveSpaces.ts';
import type { DriveSpaceListItem } from '../types.ts';

const QUOTA = { usedBytes: 0, quotaBytes: 0, maxFileSizeBytes: 0, fileCount: 0, folderCount: 0, trashRetentionDays: 30, keptVersionCount: 0, versionRetentionDays: 0 };
const space = (id: number, displayGroup: string): DriveSpaceListItem => ({ id, displayName: `Space ${id}`, displayGroup, quota: QUOTA, canWrite: true, canManage: false });
const SPACES = [space(1, 'LIBRARY'), space(2, 'ADMIN_TEAM'), space(3, 'PERSONAL'), space(10, 'WORLD'), space(11, 'WORLD')];

describe('recent drive spaces', () => {
  it('reads only a list of positive ids, once each, at most the limit', () => {
    assert.deepEqual(parseRecentDriveSpaceIds(null), []);
    assert.deepEqual(parseRecentDriveSpaceIds('not json'), []);
    assert.deepEqual(parseRecentDriveSpaceIds('{"a":1}'), []);
    assert.deepEqual(parseRecentDriveSpaceIds('[3, "4", 0, -2, 3, 1.5, 7]'), [3, 7]);
    const many = JSON.stringify(Array.from({ length: 40 }, (_, index) => index + 1));
    assert.equal(parseRecentDriveSpaceIds(many).length, RECENT_DRIVE_SPACES_LIMIT);
  });

  it('puts the opened space first and keeps every space once', () => {
    assert.deepEqual(withRecentDriveSpace([3, 7, 9], 7), [7, 3, 9]);
    assert.deepEqual(withRecentDriveSpace([3, 7, 9], 5, 3), [5, 3, 7]);
  });
});

describe('start space of the drive screen', () => {
  it('opens the most recent space the reader still has', () => {
    assert.equal(startDriveSpaceIdOf(SPACES, [99, 11, 1], { startDisplayGroup: 'ADMIN_TEAM' }), 11);
  });

  it('else the start group, else the first pinned group with a space, else nothing', () => {
    assert.equal(startDriveSpaceIdOf(SPACES, [], { startDisplayGroup: 'ADMIN_TEAM', pinnedDisplayGroups: ['LIBRARY'] }), 2);
    assert.equal(startDriveSpaceIdOf(SPACES, [99], { startDisplayGroup: 'NOPE', pinnedDisplayGroups: ['MISSING', 'PERSONAL', 'LIBRARY'] }), 3);
    assert.equal(startDriveSpaceIdOf(SPACES, [], {}), null);
    assert.equal(startDriveSpaceIdOf([], [1], { startDisplayGroup: 'ADMIN_TEAM' }), null);
  });
});
