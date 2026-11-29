import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import { cloudDriveNavigatorOf, cloudDrivePlacesOf, externalDriveConnectionStatusOf } from './cloudDriveNavigator.ts';
import type { DriveExternalConnectionListItem, DriveExternalSpaceListItem, DriveSpaceListItem } from '../types.ts';

const QUOTA = { usedBytes: 0, quotaBytes: 0, maxFileSizeBytes: 0, fileCount: 0, folderCount: 0, trashRetentionDays: 30, keptVersionCount: 0, versionRetentionDays: 0 };
const own = (id: number, displayGroup: string | null, groupLabel: string | null = displayGroup): DriveSpaceListItem => ({
  id,
  displayName: `Space ${id}`,
  displayGroup,
  groupLabel,
  quota: QUOTA,
  canWrite: true,
  canManage: false,
});
const place = (id: number, agentConnectionId: number, status = 'CONNECTED', rootKind: 'SHARED_DRIVE' | 'FOLDER' = 'FOLDER'): DriveExternalSpaceListItem => ({
  ...own(id, 'EXTERNAL', 'Connected drives'),
  spaceKind: 'externalDrive',
  external: {
    provider: 'GOOGLE',
    agentConnectionId,
    connectionName: `Connection ${agentConnectionId}`,
    accountLabel: `person${agentConnectionId}@example.org`,
    rootItemId: `root-${id}`,
    rootName: `Root ${id}`,
    rootKind,
    level: 'READ',
    canWrite: false,
    canTrash: false,
    status,
  },
});
const connection = (agentConnectionId: number, status = 'CONNECTED', placeCount = 0): DriveExternalConnectionListItem => ({
  agentConnectionId,
  provider: 'GOOGLE',
  connectionName: `Connection ${agentConnectionId}`,
  accountLabel: `person${agentConnectionId}@example.org`,
  status,
  isOwn: true,
  canReconnect: true,
  canManage: true,
  placeCount,
});
const translate = (text: string) => text;
const OPTIONS = { ownSectionLabel: 'Ours', connectedSectionLabel: 'Connected drives', pinnedDisplayGroups: ['LIBRARY', 'PERSONAL'], translate };

describe('drive places', () => {
  it('pins a pinned group of one space, keeps a group of several, stands a single space on its own', () => {
    const view = cloudDrivePlacesOf([own(1, 'LIBRARY'), own(2, 'WORLD'), own(3, 'WORLD'), own(4, 'TESTS'), own(5, null), own(6, 'PERSONAL')], [], ['LIBRARY', 'PERSONAL']);
    assert.deepEqual(view.pinned.map(space => space.id), [1, 6]);
    assert.deepEqual(view.own.map(group => [group.key, group.spaces.length]), [['group-WORLD', 2], ['group-TESTS', 1], ['space-5', 1]]);
  });

  it('lists every connection the server names, also one without places, then a connection only a place names', () => {
    const view = cloudDrivePlacesOf([own(1, 'LIBRARY'), place(10, 7), place(11, 9, 'EXPIRED'), place(12, 7)], [connection(7, 'CONNECTED', 2), connection(8)]);
    assert.deepEqual(view.connections.map(entry => [entry.connection.agentConnectionId, entry.places.map(p => p.id)]), [
      [7, [10, 12]],
      [8, []],
      [9, [11]],
    ]);
    assert.equal(view.connections[2]?.connection.status, 'EXPIRED');
  });
});

describe('drive navigator', () => {
  it('builds two sections, our groups and the connection nodes with their states', () => {
    const view = cloudDriveNavigatorOf([own(1, 'LIBRARY'), own(2, 'WORLD'), own(3, 'WORLD'), place(10, 7, 'CONNECTED', 'SHARED_DRIVE'), place(11, 9, 'EXPIRED')], [connection(7), connection(9, 'EXPIRED')], {
      ...OPTIONS,
      displayGroupIcons: { LIBRARY: 'library', WORLD: 'world' },
    });
    assert.deepEqual(view.sections.map(section => section.key), ['own', 'connected']);
    assert.deepEqual(view.groups.map(group => [group.key, group.kind, group.status ?? null]), [
      ['group-WORLD', 'group', null],
      ['connection-7', 'connection', 'ok'],
      ['connection-9', 'connection', 'warning'],
    ]);
    const library = view.areas.find(area => area.key === 1);
    assert.equal(library?.pinned, true);
    assert.equal(library?.iconKind, 'library');
    const sharedDrive = view.areas.find(area => area.key === 10);
    assert.equal(sharedDrive?.iconKind, 'sharedDrive');
    assert.equal(sharedDrive?.groupKey, 'connection-7');
    assert.equal(sharedDrive?.detail, 'Shared drive · Connection 7 · person7@example.org');
    const expired = view.areas.find(area => area.key === 11);
    assert.deepEqual([expired?.status, expired?.statusLabel], ['warning', 'Expired']);
  });

  it('has no connected section without connections', () => {
    const view = cloudDriveNavigatorOf([own(1, 'LIBRARY')], [], OPTIONS);
    assert.deepEqual(view.sections.map(section => section.key), ['own']);
  });

  it('names the state of a connection', () => {
    assert.deepEqual(['CONNECTED', 'EXPIRED', 'PAUSED', 'ERROR', 'SOMETHING'].map(externalDriveConnectionStatusOf), ['ok', 'warning', 'warning', 'error', 'error']);
  });
});
