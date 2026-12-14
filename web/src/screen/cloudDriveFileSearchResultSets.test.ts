import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import { type CloudDriveFileSearchHit, type CloudDriveFileSearchSourceAnswer, cloudDriveFileSearchResultSetsOf, connectedDrivesToSearchOf } from './cloudDriveFileSearch.ts';
import type { DriveSpaceListItem } from '../types.ts';

const hitOf = (id: string, areaKey: number): CloudDriveFileSearchHit =>
  ({ file: { id, name: `${id}.pdf`, family: 'PDF', extension: 'pdf', modifiedAt: null, sizeBytes: 1 }, areaKey, areaName: `Drive ${areaKey}` }) as unknown as CloudDriveFileSearchHit;

const answerOf = (key: string, fields: Partial<CloudDriveFileSearchSourceAnswer>): CloudDriveFileSearchSourceAnswer => ({
  key,
  label: `Google Drive · ${key}`,
  status: 'done',
  hits: [],
  hasMore: false,
  isLoadingMore: false,
  ...fields,
});

describe('the connected drives of the drive screen as result sets', () => {
  it('answers one set per drive, each paging and retrying on its own', () => {
    const loadedMore: string[] = [];
    const retried: string[] = [];
    const sets = cloudDriveFileSearchResultSetsOf(
      [
        answerOf('21', { hits: [hitOf('a1', 21), hitOf('a2', 21)], hasMore: true }),
        answerOf('22', { hits: [hitOf('b1', 22)] }),
        answerOf('23', { status: 'error', reason: 'The drive did not answer.' }),
      ],
      'best',
      key => loadedMore.push(key),
      key => retried.push(key)
    );

    assert.deepEqual(sets.map(set => [set.key, set.hits.length, set.count ?? null, set.hasMore]), [
      ['21', 2, null, true],
      ['22', 1, 1, false],
      ['23', 0, null, false],
    ]);
    sets[0]?.onLoadMore?.();
    assert.deepEqual(loadedMore, ['21'], 'the "Show more" of the first drive pages that drive only');
    assert.equal(sets[1]?.onLoadMore, undefined, 'a drive without more offers none');
    sets[2]?.onRetry?.();
    assert.deepEqual(retried, ['23']);
    assert.equal(sets[2]?.errorDetail, 'The drive did not answer.');
  });

  it('keeps a drive that cannot be asked as a set with its reason', () => {
    const [set] = cloudDriveFileSearchResultSetsOf([answerOf('24', { status: 'unavailable', reason: 'Reconnect the drive.' })], 'best', () => undefined, () => undefined);
    assert.equal(set?.status, 'unavailable');
    assert.equal(set?.note, 'Reconnect the drive.');
  });

  it('asks two chosen connected drives with one request each, the third not', () => {
    const driveOf = (id: number, status: string): DriveSpaceListItem =>
      ({ id, displayName: `Drive ${id}`, rootNodeId: id * 10, spaceKind: 'externalDrive', external: { status, rootName: `Root ${id}` } }) as unknown as DriveSpaceListItem;
    const spaces = [{ id: 3, displayName: 'Team', rootNodeId: 30 } as unknown as DriveSpaceListItem, driveOf(21, 'CONNECTED'), driveOf(22, 'CONNECTED'), driveOf(23, 'CONNECTED'), driveOf(24, 'EXPIRED')];

    const chosen = connectedDrivesToSearchOf({ sources: { ownSpaces: false, connectedDriveKeys: ['21', '22', '24'] } } as never, spaces);
    assert.deepEqual(chosen.asked, ['21', '22'], 'one request per chosen drive, sent at once');
    assert.deepEqual(chosen.unusable.map(space => space.id), [24], 'a chosen drive that cannot be asked keeps its reason');
    assert.deepEqual(connectedDrivesToSearchOf({} as never, spaces).asked, ['21', '22', '23'], 'without a source filter every usable drive');
  });
});
