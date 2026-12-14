import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import {
  type CloudDriveFileSearchRequest,
  driveCrossSpaceFileSearchArgOf,
  driveCrossSpaceIdsOf,
  driveFileSearchArgOf,
  driveFileSearchFilterArgsOf,
  driveFileSearchUnappliedFiltersOf,
  EXTERNAL_DRIVE_UNSUPPORTED_FILTERS,
  externalDriveFileSearchArgOf,
  hasOnlyFilters,
} from './cloudDriveFileSearch.ts';
import { uploadersSpaceIdOf } from './useCloudDriveFileSearch.ts';

const request = (patch: Partial<CloudDriveFileSearchRequest> = {}): CloudDriveFileSearchRequest => ({
  q: 'Vertrag',
  place: 'all',
  areaKey: null,
  folderId: null,
  families: [],
  sort: 'best',
  includeBelowCut: false,
  ...patch,
});

describe('the source, space and further filters of the screen search', () => {
  it('sends uploader, created window and origin on our spaces', () => {
    const filtered = request({ uploadedBy: 'account:7', createdFrom: '2026-12-01', createdTo: '2026-12-13', origins: ['UPLOAD', 'AGENT'] });
    assert.deepEqual(driveFileSearchFilterArgsOf(filtered), { uploadedBy: 'account:7', createdFrom: '2026-12-01', createdTo: '2026-12-13', origin: 'UPLOAD,AGENT' });
    const crossSpaceArg = driveCrossSpaceFileSearchArgOf(filtered, [3, 4], 50, 'UTC');
    assert.equal(crossSpaceArg?.uploadedBy, 'account:7');
    assert.equal(crossSpaceArg?.origin, 'UPLOAD,AGENT');
    assert.equal(crossSpaceArg?.createdFrom, '2026-12-01');
    const spaceArg = driveFileSearchArgOf({ ...filtered, place: 'area', areaKey: 3 }, 300, 50, 'UTC');
    assert.deepEqual(spaceArg?.origins, ['UPLOAD', 'AGENT'], 'one space takes the origins as a list');
    assert.equal(spaceArg?.createdTo, '2026-12-13');
  });

  it('narrows our spaces to the space filter, never widens', () => {
    const narrowed = request({ sources: { ownSpaces: true, spaceKeys: ['4', '99'], connectedDriveKeys: null } });
    assert.deepEqual(driveCrossSpaceIdsOf(narrowed, [3, 4]), [4], 'a space the reader does not read is no id');
    assert.equal(driveCrossSpaceFileSearchArgOf(narrowed, [3, 4], 50, 'UTC')?.spaceIds, '4');
    assert.equal(driveCrossSpaceFileSearchArgOf(request({ sources: { ownSpaces: true, spaceKeys: ['99'], connectedDriveKeys: null } }), [3, 4], 50, 'UTC'), null);
    assert.equal(driveCrossSpaceFileSearchArgOf(request(), [3, 4], 50, 'UTC')?.spaceIds, '3,4');
  });

  it('never sends a connected drive the filters it cannot apply, and names them', () => {
    const filtered = request({ place: 'drives', createdByMe: true, createdFrom: '2026-12-13', origins: ['UPLOAD'] });
    const externalArg = externalDriveFileSearchArgOf(filtered, 9, 10) as Record<string, unknown> | null;
    assert.equal(externalArg?.createdFrom, '2026-12-13', 'the created window goes to the provider');
    assert.equal(externalArg?.createdByMe, undefined);
    assert.equal(externalArg?.origin, undefined);
    assert.deepEqual(driveFileSearchUnappliedFiltersOf(filtered, EXTERNAL_DRIVE_UNSUPPORTED_FILTERS), ['createdByMe', 'origin']);
    assert.deepEqual(driveFileSearchUnappliedFiltersOf(request(), EXTERNAL_DRIVE_UNSUPPORTED_FILTERS), [], 'nothing asked, nothing named');
  });

  it('a filter alone is a search', () => {
    assert.equal(hasOnlyFilters(request({ q: '', createdByMe: true })), true);
    assert.equal(hasOnlyFilters(request({ q: '' })), false);
  });

  it('lists the uploaders of the open space or of the one space of the filter', () => {
    assert.equal(uploadersSpaceIdOf({ place: 'area', areaKey: 3, folderId: null, spaceKeys: null }, [3, 4]), 3);
    assert.equal(uploadersSpaceIdOf({ place: 'all', areaKey: null, folderId: null, spaceKeys: ['4'] }, [3, 4]), 4);
    assert.equal(uploadersSpaceIdOf({ place: 'all', areaKey: null, folderId: null, spaceKeys: null }, [3, 4]), null, 'several spaces: no list');
    assert.equal(uploadersSpaceIdOf({ place: 'area', areaKey: 9, folderId: null, spaceKeys: null }, [3, 4]), null, 'a connected drive has no uploaders');
  });
});
