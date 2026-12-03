import assert from 'node:assert/strict';
import { test } from 'node:test';

import { driveSpaceAreaKeyOf, driveSpaceItemsWithOffers, driveSpaceOfferKeyOfAreaKey, driveSpaceOfferUrlActionOf } from './driveSpaceOffers.ts';
import type { DriveSpaceListItem, DriveSpaceOfferListItem } from '../types.ts';

const space = (id: number, displayGroup: string, offerKey?: string): DriveSpaceListItem => ({
  id,
  displayName: `Space ${id}`,
  displayGroup,
  groupLabel: displayGroup,
  quota: { usedBytes: 0, quotaBytes: 0, maxFileSizeBytes: 0, fileCount: 0, folderCount: 0, trashRetentionDays: 0, keptVersionCount: 0, versionRetentionDays: 0 },
  canWrite: true,
  canManage: false,
  ...(offerKey ? { offerKey } : {}),
});
const offer = (offerKey: string, listPosition: number, displayGroup = 'PERSONAL'): DriveSpaceOfferListItem => ({ offerKey, displayName: 'My space', displayGroup, groupLabel: 'Personal spaces', listPosition });

test('an offer stands at its place in the server order, with the key offer:<key>', () => {
  const merged = driveSpaceItemsWithOffers([space(1, 'LIBRARY'), space(2, 'ADMIN_TEAM'), space(3, 'PERSONAL'), space(4, 'WORLD')], [offer('personal', 2)]);
  assert.deepEqual(merged.map(driveSpaceAreaKeyOf), [1, 2, 'offer:personal', 3, 4]);
  assert.equal(merged[2]?.isOffered, true);
  assert.equal(merged[2]?.id, 0);
});

test('an offer after the last space and none at all', () => {
  assert.deepEqual(driveSpaceItemsWithOffers([space(1, 'LIBRARY')], [offer('personal', 1)]).map(driveSpaceAreaKeyOf), [1, 'offer:personal']);
  assert.deepEqual(driveSpaceItemsWithOffers([space(1, 'LIBRARY')], undefined).map(driveSpaceAreaKeyOf), [1]);
});

test('an offer whose space exists is left out (the space carries the offer key)', () => {
  const merged = driveSpaceItemsWithOffers([space(1, 'LIBRARY'), space(9, 'PERSONAL', 'personal')], [offer('personal', 1)]);
  assert.deepEqual(merged.map(driveSpaceAreaKeyOf), [1, 9]);
});

test('the area key of an offer is parsed only for a valid key', () => {
  assert.equal(driveSpaceOfferKeyOfAreaKey('offer:personal'), 'personal');
  assert.equal(driveSpaceOfferKeyOfAreaKey('offer:'), null);
  assert.equal(driveSpaceOfferKeyOfAreaKey('offer:a/b'), null);
  assert.equal(driveSpaceOfferKeyOfAreaKey('12'), null);
  assert.equal(driveSpaceOfferKeyOfAreaKey(12), null);
});

test('the URL naming an offer: open it, go to its existing space, or forget an unknown one', () => {
  const offers = [offer('personal', 0)];
  assert.deepEqual(driveSpaceOfferUrlActionOf('offer:personal', [space(1, 'LIBRARY')], offers), { kind: 'open', offerKey: 'personal' });
  assert.deepEqual(driveSpaceOfferUrlActionOf('offer:personal', [space(9, 'PERSONAL', 'personal')], []), { kind: 'existing', driveSpaceId: 9 });
  assert.deepEqual(driveSpaceOfferUrlActionOf('offer:other', [space(1, 'LIBRARY')], offers), { kind: 'unknown', offerKey: 'other' });
  assert.deepEqual(driveSpaceOfferUrlActionOf('7', [space(7, 'LIBRARY')], offers), { kind: 'none' });
  assert.deepEqual(driveSpaceOfferUrlActionOf('offer:personal', undefined, offers), { kind: 'none' }, 'nothing before the list is in');
});
