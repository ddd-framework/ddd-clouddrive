import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import {
  advanceExternalDrivePathWalk,
  emptyExternalDrivePageChain,
  type ExternalDrivePage,
  externalDrivePageChainFor,
  externalDrivePagedItemsOf,
  externalDrivePathSegmentsOf,
  hasMoreExternalDrivePages,
  nextExternalDrivePageToken,
  startExternalDrivePathWalk,
  withExternalDrivePage,
  withExternalDrivePagesStopped,
  withExternalDrivePageWanted,
} from './externalDrivePaging.ts';
import type { DriveExternalItem } from '../types.ts';

const ROOT_ID = 500;

const hit = (id: number, overrides: Partial<DriveExternalItem> = {}): DriveExternalItem => ({
  id,
  driveSpaceId: 90,
  parentNodeId: ROOT_ID,
  nodeType: 'FILE',
  name: `Report ${id}.pdf`,
  externalKind: 'FILE',
  canEdit: true,
  canTrash: true,
  ...overrides,
});

const folder = (id: number, name: string, parentNodeId: number | null): DriveExternalItem => hit(id, { name, parentNodeId, nodeType: 'FOLDER', externalKind: 'FOLDER' });

const page = (ids: number[], next: string | null): ExternalDrivePage => ({ items: ids.map(id => hit(id)), next });

describe('a search of a connected drive, page by page', () => {
  const firstStamp = { answer: 1 };
  const first = page([1, 2], 'token-2');

  it('asks for no further page until the reader wants one', () => {
    const chain = externalDrivePageChainFor(emptyExternalDrivePageChain('search|plan'), 'search|plan', firstStamp);
    assert.equal(nextExternalDrivePageToken(first, chain), null);
    assert.equal(hasMoreExternalDrivePages(first, chain), true);
    assert.deepEqual(externalDrivePagedItemsOf(first, chain).map(item => item.id), [1, 2]);
  });

  it('continues with the continuation of the page before, up to the end', () => {
    let chain = externalDrivePageChainFor(emptyExternalDrivePageChain('search|plan'), 'search|plan', firstStamp);
    chain = withExternalDrivePageWanted(first, chain);
    assert.equal(nextExternalDrivePageToken(first, chain), 'token-2');

    chain = withExternalDrivePage(first, chain, 'token-2', page([3, 4], 'token-3'));
    assert.equal(nextExternalDrivePageToken(first, chain), null, 'the wanted page is there');
    assert.equal(hasMoreExternalDrivePages(first, chain), true);

    chain = withExternalDrivePageWanted(first, chain);
    assert.equal(nextExternalDrivePageToken(first, chain), 'token-3');
    chain = withExternalDrivePage(first, chain, 'token-3', page([5], null));
    assert.equal(hasMoreExternalDrivePages(first, chain), false);
    assert.equal(nextExternalDrivePageToken(first, chain), null);
    assert.deepEqual(externalDrivePagedItemsOf(first, chain).map(item => item.id), [1, 2, 3, 4, 5]);
    assert.equal(withExternalDrivePageWanted(first, chain), chain, 'nothing more to want at the end');
  });

  it('wants one page at a time and drops an answer of another continuation', () => {
    let chain = withExternalDrivePageWanted(first, externalDrivePageChainFor(emptyExternalDrivePageChain('search|plan'), 'search|plan', firstStamp));
    assert.equal(withExternalDrivePageWanted(first, chain), chain, 'a page is still being read');
    assert.equal(withExternalDrivePage(first, chain, 'token-9', page([9], null)), chain, 'a late answer');
    chain = withExternalDrivePage(first, chain, 'token-2', page([3], null));
    assert.equal(withExternalDrivePage(first, chain, 'token-2', page([3], null)), chain, 'the same page twice');
    assert.deepEqual(externalDrivePagedItemsOf(first, chain).map(item => item.id), [1, 2, 3]);
  });

  it('keeps an item two pages name once', () => {
    const chain = withExternalDrivePage(first, withExternalDrivePageWanted(first, externalDrivePageChainFor(emptyExternalDrivePageChain('k'), 'k', firstStamp)), 'token-2', page([2, 3], null));
    assert.deepEqual(externalDrivePagedItemsOf(first, chain).map(item => item.id), [1, 2, 3]);
  });

  it('reads the pages again after a new first page or a write, as many as were wanted', () => {
    let chain = withExternalDrivePageWanted(first, externalDrivePageChainFor(emptyExternalDrivePageChain('search|plan'), 'search|plan', firstStamp));
    chain = withExternalDrivePage(first, chain, 'token-2', page([3, 4], null));
    assert.equal(externalDrivePageChainFor(chain, 'search|plan', firstStamp), chain, 'the same first page keeps the pages');

    const refreshedFirst = page([1, 2], 'token-2b');
    const refreshed = externalDrivePageChainFor(chain, 'search|plan', { answer: 2 });
    assert.equal(refreshed.pages.length, 0);
    assert.equal(refreshed.wanted, 1);
    assert.equal(nextExternalDrivePageToken(refreshedFirst, refreshed), 'token-2b', 'the stale continuation is never sent again');
  });

  it('starts empty for another search and stops after a page that could not be read', () => {
    let chain = withExternalDrivePageWanted(first, externalDrivePageChainFor(emptyExternalDrivePageChain('search|plan'), 'search|plan', firstStamp));
    const other = externalDrivePageChainFor(chain, 'search|budget', firstStamp);
    assert.equal(other.wanted, 0);
    assert.equal(other.pages.length, 0);

    chain = withExternalDrivePagesStopped(chain);
    assert.equal(nextExternalDrivePageToken(first, chain), null);
    assert.equal(hasMoreExternalDrivePages(first, chain), true, 'the reader may ask again');
    assert.equal(nextExternalDrivePageToken(first, withExternalDrivePageWanted(first, chain)), 'token-2');
  });

  it('has nothing to read before the first page arrived', () => {
    const chain = emptyExternalDrivePageChain('k');
    assert.equal(nextExternalDrivePageToken(undefined, chain), null);
    assert.equal(hasMoreExternalDrivePages(undefined, chain), false);
    assert.deepEqual(externalDrivePagedItemsOf(undefined, chain), []);
  });
});

describe('the path of a link into a connected drive', () => {
  it('reads the names of a path', () => {
    assert.deepEqual(externalDrivePathSegmentsOf('/Reports//2026/'), ['Reports', '2026']);
    assert.deepEqual(externalDrivePathSegmentsOf('/'), []);
    assert.deepEqual(externalDrivePathSegmentsOf(null), []);
  });

  it('needs no request for the root or a path the folder list holds', () => {
    const known = [folder(ROOT_ID, 'Campaigns', null), folder(640, 'Reports', ROOT_ID), folder(641, '2026', 640)];
    assert.equal(startExternalDrivePathWalk('', known, ROOT_ID).status, 'done');
    const walk = startExternalDrivePathWalk('/Reports/2026', known, ROOT_ID);
    assert.equal(walk.status, 'done');
    assert.equal(walk.requests, 0);
  });

  it('walks from the deepest known folder through the folders it reads', () => {
    const known = [folder(ROOT_ID, 'Campaigns', null), folder(640, 'Reports', ROOT_ID)];
    let walk = startExternalDrivePathWalk('/Reports/2026/Q4', known, ROOT_ID);
    assert.deepEqual([walk.status, walk.index, walk.parentItemId], ['walking', 1, 640]);

    walk = advanceExternalDrivePathWalk(walk, [folder(641, '2026', 640), hit(1, { parentNodeId: 640 })], null, ROOT_ID);
    assert.deepEqual([walk.status, walk.index, walk.parentItemId, walk.requests], ['walking', 2, 641, 1]);

    walk = advanceExternalDrivePathWalk(walk, [folder(642, 'q4', 641)], null, ROOT_ID);
    assert.deepEqual([walk.status, walk.parentItemId, walk.requests], ['done', 642, 2], 'a name is found whatever its case');
  });

  it('starts at the root when the folder list holds only the root', () => {
    let walk = startExternalDrivePathWalk('/Reports', [folder(ROOT_ID, 'Campaigns', null)], ROOT_ID);
    assert.deepEqual([walk.status, walk.parentItemId], ['walking', null]);
    walk = advanceExternalDrivePathWalk(walk, [folder(640, 'Reports', ROOT_ID)], null, ROOT_ID);
    assert.equal(walk.status, 'done');
  });

  it('reads the next page of a long folder before it gives up, and misses a name that is no folder', () => {
    let walk = startExternalDrivePathWalk('/Reports/plan.pdf', [folder(ROOT_ID, 'Campaigns', null), folder(640, 'Reports', ROOT_ID)], ROOT_ID);
    walk = advanceExternalDrivePathWalk(walk, [hit(1, { parentNodeId: 640 })], 'cursor-2', ROOT_ID);
    assert.deepEqual([walk.status, walk.cursor], ['walking', 'cursor-2']);
    walk = advanceExternalDrivePathWalk(walk, [hit(2, { name: 'plan.pdf', parentNodeId: 640 })], null, ROOT_ID);
    assert.deepEqual([walk.status, walk.requests], ['missed', 2], 'a file of that name is no folder');
    assert.equal(advanceExternalDrivePathWalk(walk, [], null, ROOT_ID), walk, 'a finished walk stays as it is');
  });
});
