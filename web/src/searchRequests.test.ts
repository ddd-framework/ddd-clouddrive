import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import { buildCloudDriveRequests } from './requests.ts';

/** The type filter goes out as `families` on every search route (one space, all areas, a connected drive). */
describe('search requests: the type filter', () => {
  const requests = buildCloudDriveRequests('/api/drive');

  it('sends families on one space', () => {
    assert.match(requests.search({ driveSpaceId: 3, query: '', families: ['PDF'] }).url, /[?&]families=PDF(&|$)/);
  });

  it('sends families across spaces', () => {
    assert.match(requests.crossSpaceSearch({ query: '', families: ['PDF', 'IMAGE'], spaceIds: '3,4' }).url, /[?&]families=PDF%2CIMAGE(&|$)/);
  });

  it('sends families to a connected drive', () => {
    assert.match(requests.externalSearch({ driveSpaceId: 5, query: '', families: ['PDF'] }).url, /[?&]families=PDF(&|$)/);
  });
});
