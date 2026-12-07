import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import { cloudDriveNavigatorOf, cloudDrivePlacesOf, externalDriveConnectionStatusLabelOf, externalDriveConnectionStatusOf, orderCloudDriveParents } from './cloudDriveNavigator.ts';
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
    assert.equal(sharedDrive?.iconKind, 'teamDrive');
    assert.equal(sharedDrive?.groupKey, 'connection-7');
    assert.equal(sharedDrive?.detail, 'Shared drive · Connection 7 · person7@example.org');
    // the account's dot names the state; a root of it shows none of its own
    const expired = view.areas.find(area => area.key === 11);
    assert.deepEqual([expired?.status, expired?.statusLabel], [undefined, undefined]);
    assert.equal(view.groups.find(group => group.key === 'connection-9')?.statusLabel, 'Expired');
    assert.deepEqual(view.providerByGroupKey, { 'connection-7': 'GOOGLE', 'connection-9': 'GOOGLE' });
    assert.equal(view.sections[0]?.label, '', 'our section has no heading');
  });

  it('shows a root with a state of its own that differs from its connection', () => {
    const view = cloudDriveNavigatorOf([place(11, 9, 'ERROR')], [connection(9, 'CONNECTED')], OPTIONS);
    assert.deepEqual([view.areas[0]?.status, view.areas[0]?.statusLabel], ['error', 'Error']);
  });

  it('has no connected section without connections', () => {
    const view = cloudDriveNavigatorOf([own(1, 'LIBRARY')], [], OPTIONS);
    assert.deepEqual(view.sections.map(section => section.key), ['own']);
  });

  it('names the state of a connection', () => {
    assert.deepEqual(['CONNECTED', 'EXPIRED', 'GRANT_REVOKED', 'PAUSED', 'ERROR', 'SOMETHING'].map(externalDriveConnectionStatusOf), ['ok', 'warning', 'warning', 'warning', 'error', 'error']);
    assert.equal(externalDriveConnectionStatusLabelOf('GRANT_REVOKED'), 'Access revoked');
  });
});

describe('cloudDriveNavigatorOf with parent entries (Worlds)', () => {
  const inWorld = (id: number, worldId: number, roleKey: string, roleLabel: string, sortRank: number): DriveSpaceListItem => ({
    ...own(id, 'WORLD', 'Worlds'),
    parentGroupKey: `world:${worldId}`,
    parentLabel: `World ${worldId}`,
    roleKey,
    roleLabel,
    sortRank,
  });
  const options = { ownSectionLabel: 'Ours', connectedSectionLabel: 'Connected drives', translate: (text: string) => text, pinnedDisplayGroups: ['LIBRARY'], displayGroupIcons: { WORLD: 'world' as const } };

  it('puts each World into a collapsed group of a Worlds section, its spaces named by their role, the groups after it in a section without a heading', () => {
    const view = cloudDriveNavigatorOf(
      [own(1, 'LIBRARY'), inWorld(10, 7, 'SHARED', 'Shared with partners', 1), inWorld(11, 7, 'INTERNAL', 'Internal', 0), inWorld(12, 7, 'CAMPAIGN', 'Summer ride', 2), inWorld(20, 8, 'SHARED', 'Shared with partners', 1), own(30, 'UNASSIGNED', 'Unassigned'), own(31, 'UNASSIGNED', 'Unassigned')],
      [],
      options
    );
    assert.deepEqual(view.sections.map(section => [section.key, section.label]), [['own', ''], ['group-WORLD', 'Worlds'], ['own-after', '']]);
    const worlds = view.sections[1];
    assert.deepEqual([worlds?.showCount, worlds?.visibleLimit, worlds?.moreLabel], [true, 4, '%count% more Worlds']);
    const world7 = view.groups.find(group => group.key === 'parent-world:7');
    assert.equal(world7?.label, 'World 7');
    assert.equal(world7?.startsCollapsed, true);
    assert.equal(world7?.sectionKey, 'group-WORLD');
    assert.deepEqual([world7?.mark, world7?.showCount], ['W7', false]);
    const inWorld7 = view.areas.filter(area => area.groupKey === 'parent-world:7');
    assert.deepEqual(inWorld7.map(area => [area.key, area.name, area.iconKind]), [[11, 'Internal', 'internal'], [10, 'Shared with partners', 'shared'], [12, 'Summer ride', 'campaign']]);
    assert.deepEqual(inWorld7[0]?.leadingCrumbs, ['World 7']);
    const unassigned = view.groups.find(group => group.key === 'group-UNASSIGNED');
    assert.deepEqual([unassigned?.sectionKey, unassigned?.iconKind], ['own-after', 'inbox']);
  });

  it('opens a World\'s shared area from the World\'s row with parentAreaRoleKeys, its campaigns below', () => {
    const view = cloudDriveNavigatorOf(
      [own(1, 'LIBRARY'), inWorld(10, 7, 'SHARED', 'Shared with partners', 0), inWorld(12, 7, 'CAMPAIGN', 'Summer ride', 2), inWorld(20, 8, 'SHARED', 'Shared with partners', 0)],
      [],
      { ...options, parentAreaRoleKeys: ['SHARED'] }
    );
    const world7 = view.groups.find(group => group.key === 'parent-world:7');
    assert.deepEqual([world7?.areaKey, world7?.accessIconKind, world7?.accessLabel], [10, 'shared', 'Shared with partners']);
    const sharedArea = view.areas.find(area => area.key === 10);
    assert.deepEqual([sharedArea?.name, sharedArea?.groupKey, sharedArea?.leadingCrumbs], ['World 7', 'parent-world:7', undefined], 'named by its World, no crumb before it');
    assert.equal(view.areas.find(area => area.key === 12)?.name, 'Summer ride');
    assert.equal(view.groups.find(group => group.key === 'parent-world:8')?.areaKey, 20);
  });

  it('offers a World\'s and a campaign\'s area before they exist, nested by their offer', () => {
    const view = cloudDriveNavigatorOf(
      [
        own(1, 'LIBRARY'),
        { ...inWorld(0, 7, 'SHARED', 'Shared with partners', 0), offerKey: 'world-7', isOffered: true },
        { ...inWorld(0, 7, 'CAMPAIGN', 'Summer ride', 2), offerKey: 'campaign-30', isOffered: true },
      ],
      [],
      { ...options, parentAreaRoleKeys: ['SHARED'] }
    );
    const world7 = view.groups.find(group => group.key === 'parent-world:7');
    assert.equal(world7?.areaKey, 'offer:world-7');
    assert.deepEqual(view.areas.filter(area => area.groupKey === 'parent-world:7').map(area => area.key), ['offer:world-7', 'offer:campaign-30']);
  });

  it('orders the Worlds: recently opened first, then alphabetically', () => {
    const spaces = [inWorld(10, 7, 'SHARED', 'Shared', 1), inWorld(20, 8, 'SHARED', 'Shared', 1), inWorld(30, 9, 'SHARED', 'Shared', 1)].map(space => ({
      ...space,
      parentLabel: { 10: 'Walfer', 20: 'Bertrange', 30: 'Nordstad' }[space.id] ?? '',
    }));
    const order = (recentSpaceIds: number[]) =>
      cloudDriveNavigatorOf(spaces, [], { ...options, recentSpaceIds })
        .groups.map(group => group.label);
    assert.deepEqual(order([]), ['Bertrange', 'Nordstad', 'Walfer']);
    assert.deepEqual(order([30, 99, 10]), ['Nordstad', 'Walfer', 'Bertrange']);
    assert.deepEqual(
      orderCloudDriveParents([{ key: 'b', label: 'beta 10', spaces: [] }, { key: 'a', label: 'Beta 9', spaces: [] }]).map(parent => parent.key),
      ['a', 'b'],
      'numbers compare by value, case is ignored'
    );
  });

  it('marks the spaces the server lists only on request: dimmed with a badge, a pinned group stays pinned', () => {
    const hiddenSpaceIds = new Set([41, 42, 50, 51]);
    const personal = (id: number, name: string): DriveSpaceListItem => ({ ...own(id, 'PERSONAL', 'Personal spaces'), displayName: `Personal · ${name}` });
    const view = cloudDriveNavigatorOf(
      [
        own(1, 'LIBRARY'),
        personal(40, 'Alex'),
        personal(41, 'API Test Admin'),
        personal(42, 'Rights Test'),
        inWorld(50, 7, 'INTERNAL', 'Internal', 0),
        inWorld(51, 7, 'SHARED', 'Shared with partners', 1),
        inWorld(60, 8, 'SHARED', 'Shared with partners', 1),
      ],
      [],
      { ...options, pinnedDisplayGroups: ['LIBRARY', 'PERSONAL'], hiddenSpaceIds, translate: (text: string) => (text === 'Test' ? 'Test!' : text) }
    );
    const pinned = view.areas.filter(area => area.pinned);
    assert.deepEqual(pinned.map(area => [area.key, area.name, area.depth ?? 0, area.dimmed ?? false, area.badge ?? null]), [
      [1, 'Space 1', 0, false, null],
      [40, 'Personal · Alex', 0, false, null],
      [41, 'API Test Admin', 1, true, 'Test!'],
      [42, 'Rights Test', 1, true, 'Test!'],
    ]);
    const testWorld = view.groups.find(group => group.key === 'parent-world:7');
    assert.deepEqual([testWorld?.dimmed, testWorld?.badge], [true, 'Test!']);
    assert.ok(view.areas.filter(area => area.groupKey === 'parent-world:7').every(area => area.dimmed === true && !area.badge));
    assert.equal(view.groups.find(group => group.key === 'parent-world:8')?.dimmed, undefined);
  });

  it('shows every World without a limit', () => {
    const view = cloudDriveNavigatorOf([inWorld(10, 7, 'SHARED', 'Shared', 1)], [], { ...options, parentVisibleLimit: null });
    assert.equal(view.sections.find(section => section.key === 'group-WORLD')?.visibleLimit, undefined);
  });

  it('keeps a group without parent entries as it was', () => {
    const view = cloudDriveNavigatorOf([own(1, 'LIBRARY'), own(2, 'TEAM', 'Teams'), own(3, 'TEAM', 'Teams')], [], options);
    assert.deepEqual(view.sections.map(section => section.key), ['own']);
    assert.equal(view.groups[0]?.key, 'group-TEAM');
  });
});
