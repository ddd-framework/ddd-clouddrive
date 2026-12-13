import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import {
  CLOUD_DRIVE_OWN_SEARCH_KEY,
  type CloudDriveSearchHit,
  cloudDriveSearchGroupsOf,
  cloudDriveSearchPlanOf,
  contentSnippetOf,
  driveSearchFiltersOf,
  externalDriveHitFolderOf,
  externalDriveNotSearchedReasonOf,
  searchFailureTextOf,
} from './cloudDriveAreaSearch.ts';
import type { DriveExternalItem, DriveExternalSpaceListItem, DriveNodeListItem, DriveSpaceListItem } from '../types.ts';

const QUOTA = { usedBytes: 0, quotaBytes: 0, maxFileSizeBytes: 0, fileCount: 0, folderCount: 0, trashRetentionDays: 30, keptVersionCount: 0, versionRetentionDays: 0 };
const own = (id: number): DriveSpaceListItem => ({ id, displayName: `Space ${id}`, groupLabel: 'Worlds', rootNodeId: id * 100, quota: QUOTA, canWrite: true, canManage: false });
const place = (id: number, status = 'CONNECTED', canReconnect = true): DriveExternalSpaceListItem => ({
  ...own(id),
  spaceKind: 'externalDrive',
  external: {
    provider: 'GOOGLE',
    agentConnectionId: 7,
    connectionName: 'Marketing',
    accountLabel: 'anna@example.org',
    rootItemId: 'root',
    rootName: 'Offers',
    rootKind: 'SHARED_DRIVE',
    level: 'READ',
    canWrite: false,
    canTrash: false,
    status,
    canReconnect,
  },
});
const node = (id: number, driveSpaceId: number, parentNodeId: number): DriveNodeListItem => ({ id, driveSpaceId, parentNodeId, nodeType: 'FILE', name: `File ${id}.pdf`, extension: 'pdf' });
const externalItem = (id: number, driveSpaceId: number): DriveExternalItem => ({
  id,
  driveSpaceId,
  parentNodeId: 555,
  nodeType: 'FILE',
  name: 'Plan',
  externalKind: 'GOOGLE_DOC',
  canEdit: false,
  canTrash: false,
  agentPath: 'drivespaces/Marketing-Offers-10/Reports/2026/Plan.gdoc.md',
});
const translate = (text: string, options?: { replacements?: Record<string, string | number> }) =>
  Object.entries(options?.replacements ?? {}).reduce((result, [name, value]) => result.replace(`%${name}%`, String(value)), text);

describe('search over every place', () => {
  it('asks our spaces in one request and each usable place on its own; an expired place is not asked', () => {
    const spaces = [own(1), own(2), place(10), place(11, 'EXPIRED')];
    const all = cloudDriveSearchPlanOf(spaces, 'all');
    assert.deepEqual(all.ownSpaceIds, [1, 2]);
    assert.deepEqual(all.places.map(p => p.id), [10]);
    assert.deepEqual(all.unusablePlaces.map(p => p.id), [11]);
    assert.deepEqual(cloudDriveSearchPlanOf(spaces, 'own').places, []);
    assert.deepEqual(cloudDriveSearchPlanOf(spaces, 'connected').ownSpaceIds, []);
  });

  it('sends the one request shape; a family without a server kind asks nothing', () => {
    assert.deepEqual(driveSearchFiltersOf({ q: ' offer ', scope: 'all', inContent: true, family: 'DOCUMENT', changedFrom: '2026-11-01', maxSizeBytes: 1024 }), {
      query: 'offer',
      limit: 50,
      kinds: 'DOCUMENT,GOOGLE_DOC',
      changedSince: '2026-11-01',
      maxSizeBytes: 1024,
      inContent: true,
    });
    assert.equal(driveSearchFiltersOf({ q: 'x', scope: 'all', inContent: false, family: 'VIDEO' }), null);
  });

  it('groups our hits per space, names the not searched place with its reconnect link, notes a filter not applied', () => {
    const spaces = [own(1), own(2), place(10), place(11, 'EXPIRED')];
    const hits: CloudDriveSearchHit[] = [
      { source: 'own', item: node(5, 2, 200) },
      { source: 'own', item: node(6, 1, 77) },
    ];
    const state = new Map([
      [CLOUD_DRIVE_OWN_SEARCH_KEY, { status: 'done' as const, hits, continuation: 'next', isLoadingMore: false, unsupportedFilters: ['inContent'], isCut: false, reason: null }],
      ['10', { status: 'done' as const, hits: [{ source: 'external' as const, item: externalItem(30, 10) }], continuation: null, isLoadingMore: false, unsupportedFilters: [], isCut: false, reason: null }],
      ['11', { status: 'unavailable' as const, hits: [], continuation: null, isLoadingMore: false, unsupportedFilters: [], isCut: false, reason: 'expired' }],
    ]);
    const groups = cloudDriveSearchGroupsOf(state, { spaces, ownLabel: 'Ours', translate, loadMore: () => undefined, buildReconnectHref: id => `/connections?connection=${id}&reconnect=1` });
    assert.deepEqual(groups.map(group => [group.areaKey, group.status, group.hits.length]), [
      [1, 'done', 1],
      [2, 'done', 1],
      [10, 'done', 1],
      [11, 'unavailable', 0],
    ]);
    assert.deepEqual([groups[0]?.hits[0]?.folderParam, groups[1]?.hits[0]?.folderParam], ['77', '/']);
    assert.equal(groups[1]?.hasMore, true, 'load more of our spaces sits on their last group');
    assert.match(groups[1]?.note ?? '', /by name only/);
    assert.equal(groups[2]?.origin, 'Google Drive · Marketing · anna@example.org · Shared drive');
    assert.equal(groups[2]?.hits[0]?.folderPath, 'Reports / 2026');
    assert.equal(groups[2]?.hits[0]?.file.sizeBytes, 0);
    assert.deepEqual(groups[3]?.action, { label: 'Reconnect', href: '/connections?connection=7&reconnect=1' });
  });

  it('shows one group of our spaces while they search', () => {
    const state = new Map([[CLOUD_DRIVE_OWN_SEARCH_KEY, { status: 'searching' as const, hits: [], continuation: null, isLoadingMore: false, unsupportedFilters: [], isCut: false, reason: null }]]);
    const groups = cloudDriveSearchGroupsOf(state, { spaces: [own(1)], ownLabel: 'Ours', translate, loadMore: () => undefined });
    assert.deepEqual(groups.map(group => [group.name, group.status]), [['Ours', 'searching']]);
  });

  it('reads the folder of a hit from its agent path and the reason of a refusal', () => {
    assert.equal(externalDriveHitFolderOf('drivespaces/offers/Plan.pdf'), '');
    assert.equal(externalDriveHitFolderOf('/workspace/drivespaces/offers/A/B/Plan.pdf'), 'A / B');
    assert.equal(externalDriveHitFolderOf(null), '');
    assert.match(searchFailureTextOf({ status: 403, data: { reasonCode: 'CONNECTION_EXPIRED', error: 'x' } }), /expired/);
    assert.match(externalDriveNotSearchedReasonOf('GRANT_REVOKED'), /revoked at the provider/);
    assert.match(externalDriveNotSearchedReasonOf('EXPIRED'), /expired/);
    assert.equal(searchFailureTextOf({ data: { error: 'Provider down' } }), 'Provider down');
  });

  it('shows where a content search found a file as its snippet, with the page; a name hit has none', () => {
    const meaningHit: DriveNodeListItem = { ...node(4, 1, 100), passage: 'notice period\n of three months', page: 3, matchedBy: 'MEANING' };
    const wordsHit: DriveNodeListItem = { ...node(5, 1, 100), passage: 'Kündigungsfrist', matchedBy: 'WORDS' };
    const nameHit: DriveNodeListItem = { ...node(6, 1, 100), passage: 'ignored', matchedBy: 'NAME' };
    assert.equal(contentSnippetOf(meaningHit, translate), 'p. 3: notice period of three months');
    assert.equal(contentSnippetOf(wordsHit, translate), 'Kündigungsfrist');
    assert.equal(contentSnippetOf(nameHit, translate), null);
    assert.equal(contentSnippetOf(node(7, 1, 100), translate), null);
    const hits: CloudDriveSearchHit[] = [meaningHit, nameHit].map(item => ({ source: 'own' as const, item }));
    const state = new Map([[CLOUD_DRIVE_OWN_SEARCH_KEY, { status: 'done' as const, hits, continuation: null, isLoadingMore: false, unsupportedFilters: [], isCut: false, reason: null }]]);
    const groups = cloudDriveSearchGroupsOf(state, { spaces: [own(1)], ownLabel: 'Ours', translate, loadMore: () => undefined });
    assert.equal(groups[0]?.hits[0]?.snippet, 'p. 3: notice period of three months');
    assert.equal(groups[0]?.hits[1]?.snippet, undefined);
  });
});
