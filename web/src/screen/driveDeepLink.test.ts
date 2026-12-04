import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import { driveDeepLinkWritesOf, isDriveDeepLinkPending } from './driveDeepLink.ts';

const ROOT = 10;

describe('the deep link of the drive screen by node', () => {
  it('opens a folder as the open folder: space and folder in the address, node removed, no file drawer', () => {
    assert.deepEqual(driveDeepLinkWritesOf({ id: 40, driveSpaceId: 1, nodeType: 'FOLDER', parentNodeId: ROOT }, ROOT), {
      list: { node: null, space: '1', path: '40' },
      file: null,
    });
  });

  it('opens the space root as no folder and a file in its folder with the drawer', () => {
    assert.deepEqual(driveDeepLinkWritesOf({ id: ROOT, driveSpaceId: 1, nodeType: 'FOLDER', parentNodeId: null }, ROOT), {
      list: { node: null, space: '1', path: null },
      file: null,
    });
    assert.deepEqual(driveDeepLinkWritesOf({ id: 812, driveSpaceId: 1, nodeType: 'FILE', parentNodeId: 40 }, ROOT), {
      list: { node: null, space: '1', path: '40' },
      file: '812',
    });
    assert.deepEqual(driveDeepLinkWritesOf({ id: 813, driveSpaceId: 1, nodeType: 'FILE', parentNodeId: ROOT }, ROOT).list.path, null);
  });

  it('waits until the node is resolved AND the address no longer names it, so no root is drawn in between', () => {
    // no deep link
    assert.equal(isDriveDeepLinkPending(undefined, null, null), false);
    // `?node=40`: being read
    assert.equal(isDriveDeepLinkPending(40, null, 40), true);
    // resolved and written, but the router's write has not landed: the address still says node=40
    assert.equal(isDriveDeepLinkPending(40, 40, 40), true);
    // the address carries the place (node removed in the same write): the manager is drawn
    assert.equal(isDriveDeepLinkPending(undefined, 40, null), false);
    // a deep link the host passes as a prop: resolved once, the address never named it
    assert.equal(isDriveDeepLinkPending(40, 40, null), false);
    // a new deep link after an earlier one (a copy opened from a connected drive)
    assert.equal(isDriveDeepLinkPending(41, 40, 41), true);
  });
});
