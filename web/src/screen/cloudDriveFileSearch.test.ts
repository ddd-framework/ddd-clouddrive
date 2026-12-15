import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import {
  CLOUD_DRIVE_TRANSLATION_REQUERY_DELAY_MS,
  CLOUD_DRIVE_TRANSLATION_REST_DEFAULT_MS,
  queryTranslationRequeryOf,
  translationRequeryArgOf,
  type CloudDriveFileSearchHit,
  type CloudDriveFileSearchRequest,
  driveCrossSpaceFileSearchArgOf,
  driveFileSearchAnswerOf,
  driveFileSearchArgOf,
  driveFileSearchCountsArgOf,
  driveFileSearchCountsOverlayOf,
  driveFileSearchHitOf,
  driveFileSearchOtherPlacesOf,
  driveFolderNamesOf,
  driveKindOfFamily,
  driveSearchSkippedCounts,
  driveSearchUnderstandingOf,
  driveTextRangesOf,
  externalDriveFileSearchArgOf,
  externalDriveFileSearchHitOf,
  sortCloudDriveFileSearchHits,
} from './cloudDriveFileSearch.ts';
import type { DriveExternalItem, DriveExternalSpaceListItem, DriveNodeListItem, DriveSpaceListItem } from '../types.ts';

const QUOTA = { usedBytes: 0, quotaBytes: 0, maxFileSizeBytes: 0, fileCount: 0, folderCount: 0, trashRetentionDays: 30, keptVersionCount: 0, versionRetentionDays: 0 };
const space: DriveSpaceListItem = { id: 3, displayName: 'Team', rootNodeId: 300, quota: QUOTA, canWrite: true, canManage: false };
const place: DriveExternalSpaceListItem = {
  ...space,
  id: 9,
  rootNodeId: 900,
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
    status: 'CONNECTED',
  },
} as DriveExternalSpaceListItem;

const item = (id: number, overrides: Partial<DriveNodeListItem> = {}): DriveNodeListItem =>
  ({ id, driveSpaceId: 3, parentNodeId: 300, nodeType: 'FILE', name: `File ${id}.pdf`, sizeBytes: id * 10, ...overrides }) as DriveNodeListItem;
const folder = (id: number, parentNodeId: number, name: string): DriveNodeListItem => ({ ...item(id), nodeType: 'FOLDER', parentNodeId, name }) as DriveNodeListItem;

const request = (overrides: Partial<CloudDriveFileSearchRequest> = {}): CloudDriveFileSearchRequest => ({
  q: ' offer ',
  place: 'folder',
  areaKey: 3,
  folderId: 31,
  families: [],
  sort: 'best',
  includeBelowCut: false,
  ...overrides,
});

describe('cloudDriveFileSearch', () => {
  it('reads the wire ranges and drops those that do not fit', () => {
    assert.deepEqual(driveTextRangesOf({ elements: [{ start: 0, length: 3 }, { start: -1, length: 2 }, { start: 4, length: 0 }] }), [{ start: 0, length: 3 }]);
    assert.equal(driveTextRangesOf(null), null);
    assert.equal(driveTextRangesOf({ elements: [] }), null);
  });

  it('names the folders from the root down, empty at the root or outside the list', () => {
    const folders = [folder(31, 300, 'Sales'), folder(32, 31, '2026')];
    assert.deepEqual(driveFolderNamesOf(32, 300, folders), ['Sales', '2026']);
    assert.deepEqual(driveFolderNamesOf(300, 300, folders), []);
    assert.deepEqual(driveFolderNamesOf(77, 300, folders), []);
    assert.deepEqual(driveFolderNamesOf(32, 300, undefined), []);
  });

  it('maps a ranked hit with its marks, location and further matches', () => {
    const hit = driveFileSearchHitOf(
      item(5, {
        parentNodeId: 32,
        rankClass: 'PHRASE',
        searchScore: 0.8,
        matchedBy: 'WORDS',
        nameHighlights: { elements: [{ start: 0, length: 4 }] },
        passage: 'the offer of May',
        passageHighlights: { elements: [{ start: 4, length: 5 }] },
        page: 3,
        pageKind: 'SLIDE',
        meaningMatchText: 'the offer of May',
        matchedPart: 'PASSAGE',
        furtherMatches: { elements: [{ passage: 'second offer', page: 7, highlights: { elements: [{ start: 7, length: 5 }] } }, { passage: '' }] },
        isBelowCut: true,
      }),
      space,
      [folder(31, 300, 'Sales'), folder(32, 31, '2026')]
    );
    assert.equal(hit.areaKey, 3);
    assert.equal(hit.areaName, 'Team');
    assert.deepEqual(hit.folderNames, ['Sales', '2026']);
    assert.equal(hit.folderParam, '32');
    assert.equal(hit.rankClass, 'PHRASE');
    assert.equal(hit.score, 0.8);
    assert.deepEqual(hit.nameHighlights, [{ start: 0, length: 4 }]);
    assert.deepEqual(hit.passageHighlights, [{ start: 4, length: 5 }]);
    assert.equal(hit.page, 3);
    assert.equal(hit.pageKind, 'SLIDE');
    assert.equal(hit.meaningMatchText, 'the offer of May');
    assert.equal(hit.matchedPart, 'PASSAGE');
    assert.deepEqual(hit.furtherMatches, [{ passage: 'second offer', highlights: [{ start: 7, length: 5 }], page: 7, pageKind: null, line: null }]);
    assert.equal(hit.isBelowCut, true);
  });

  it('degrades on an older service: no rank, no marks, a file at the root', () => {
    const hit = driveFileSearchHitOf(item(6), space);
    assert.equal(hit.rankClass, null);
    assert.equal(hit.nameHighlights, null);
    assert.equal(hit.furtherMatches, null);
    assert.equal(hit.folderParam, '/');
    assert.deepEqual(hit.folderNames, []);
    assert.equal('isBelowCut' in hit, false);
  });

  it('maps a hit of a connected drive with the folders of its path', () => {
    const hit = externalDriveFileSearchHitOf({ ...item(8), driveSpaceId: 9, parentNodeId: 901, agentPath: 'drivespaces/offers/Sales/2026/File 8.pdf', externalKind: 'FILE' } as unknown as DriveExternalItem, place);
    assert.equal(hit.areaName, 'Offers');
    assert.deepEqual(hit.folderNames, ['Sales', '2026']);
    assert.equal(hit.folderParam, '901');
  });

  it('asks the folder with its subfolders, the area without a folder', () => {
    assert.deepEqual(driveFileSearchArgOf(request({ families: ['PDF', 'NOPE'], changedFrom: '2026-01-01', includeBelowCut: true, declinedRecognizedFilters: ['kinds:PDF'] }), 300, 50, 'Europe/Berlin'), {
      driveSpaceId: 3,
      query: 'offer',
      inContent: true,
      inFolderId: 31,
      families: ['PDF'],
      updatedFrom: '2026-01-01',
      includeBelowCut: true,
      recognizeFilters: true,
      declinedRecognizedFilters: 'kinds:PDF',
      autoCorrect: true,
      placeCounts: true,
      facets: true,
      timeZone: 'Europe/Berlin',
      limit: 50,
      includeSystem: false,
    });
    assert.equal(driveFileSearchArgOf(request({ q: '', families: ['PDF'] }), 300, 50, undefined)?.query, '', 'a type filter alone lists its files');
    assert.equal(driveFileSearchArgOf(request({ place: 'area' }), 300, 50)?.inFolderId, undefined);
    assert.equal(driveFileSearchArgOf(request({ folderId: 300 }), 300, 50)?.inFolderId, undefined);
    assert.equal(driveFileSearchArgOf(request({ q: '  ' }), 300, 50), null);
    assert.equal(driveFileSearchArgOf(request({ areaKey: null }), 300, 50), null);
  });

  it('asks every area of ours in one request and a connected drive on its own', () => {
    assert.deepEqual(driveCrossSpaceFileSearchArgOf(request({ place: 'all', families: ['IMAGE'], changedTo: '2026-12-01' }), [3, 4], 50, ''), {
      query: 'offer',
      spaceIds: '3,4',
      inContent: true,
      families: ['IMAGE'],
      kinds: 'IMAGE',
      changedUntil: '2026-12-01',
      recognizeFilters: true,
      autoCorrect: true,
      placeCounts: true,
      facets: true,
      limit: 50,
      includeSystem: false,
    });
    assert.equal(driveCrossSpaceFileSearchArgOf(request({ place: 'all' }), [], 50), null);
    assert.deepEqual(externalDriveFileSearchArgOf(request({ place: 'drives' }), 9, 10), { driveSpaceId: 9, query: 'offer', limit: 10 });
  });

  it('sends every family on the all-areas tab as families, with the nearest kinds for an older drive service', () => {
    const expectedKinds: Record<string, string> = {
      PDF: 'PDF', SPREADSHEET: 'SPREADSHEET', DOCUMENT: 'DOCUMENT', PRESENTATION: 'PRESENTATION', CODE: 'TEXT', TEXT: 'TEXT',
      IMAGE: 'IMAGE', VECTOR: 'FILE', VIDEO: 'FILE', AUDIO: 'FILE', ARCHIVE: 'FILE', OTHER: 'FILE',
    };
    for (const [family, kind] of Object.entries(expectedKinds)) {
      const arg = driveCrossSpaceFileSearchArgOf(request({ place: 'all', families: [family] }), [3], 50, '');
      assert.deepEqual(arg?.families, [family], family);
      assert.equal(arg?.kinds, kind, family);
      assert.equal(driveKindOfFamily(family), kind);
    }
    assert.equal(driveCrossSpaceFileSearchArgOf(request({ place: 'all', families: ['PDF', 'CODE', 'TEXT', 'VIDEO'] }), [3], 50, '')?.kinds, 'PDF,TEXT,FILE');
  });

  it('sends the families that are kinds to a connected drive as kinds, the others as families', () => {
    for (const family of ['PDF', 'SPREADSHEET', 'DOCUMENT', 'PRESENTATION', 'TEXT', 'IMAGE']) {
      const arg = externalDriveFileSearchArgOf(request({ place: 'drives', families: [family] }), 9, 10);
      assert.equal(arg?.kinds, family, family);
      assert.equal(arg?.families, undefined, family);
    }
    for (const family of ['CODE', 'VECTOR', 'VIDEO', 'AUDIO', 'ARCHIVE', 'OTHER']) {
      const arg = externalDriveFileSearchArgOf(request({ place: 'drives', families: [family] }), 9, 10);
      assert.equal(arg?.kinds, undefined, family);
      assert.deepEqual(arg?.families, [family], family);
    }
    assert.deepEqual(externalDriveFileSearchArgOf(request({ place: 'drives', families: ['PDF', 'VIDEO'] }), 9, 10), { driveSpaceId: 9, query: 'offer', limit: 10, kinds: 'PDF', families: ['VIDEO'] });
  });

  it('counts the hits above the cut only when the answer is complete, reserved fields only when sent', () => {
    const hits = [driveFileSearchHitOf(item(1), space), driveFileSearchHitOf(item(2, { isBelowCut: true }), space)];
    const complete = driveFileSearchAnswerOf(
      {
        driveNodes: {},
        isQualityCutApplied: true,
        belowCutCount: 4,
        didYouMean: 'offers',
        facets: { families: { elements: [{ value: 'PDF', count: 3 }] } },
        recognizedFilters: { elements: [{ filterName: 'kinds', value: 'PDF', queryText: 'pdf' }] },
        unreadableFileCount: 2,
      },
      hits
    );
    assert.deepEqual(complete, {
      count: 1,
      belowCutCount: 4,
      hasMore: false,
      didYouMean: 'offers',
      recognizedFilters: [{ filterName: 'kinds', value: 'PDF', queryText: 'pdf' }],
      familyCounts: { PDF: 3 },
      periodCounts: null,
      unreadable: { total: 2 },
      correctedQuery: null,
      isMeaningUncertain: false,
      originalQueryHadNoHits: null,
      orderedBy: null,
      bestMeaningSimilarity: null,
      meaningSimilarityAtRank5: null,
    });
    const paged = driveFileSearchAnswerOf({ driveNodes: {}, nextContinuation: 'x', belowCutCount: 0 }, hits);
    assert.equal(paged.count, null);
    assert.equal(paged.hasMore, true);
    assert.equal(paged.belowCutCount, null);
    assert.equal(paged.didYouMean, null);
    assert.equal(paged.familyCounts, null);
    assert.equal(paged.recognizedFilters, null);
    assert.equal(paged.unreadable, null);
  });

  it('maps the release 2 fields: periods, the unreadable split, the correction, the place counts, folders and translations', () => {
    const answer = {
      driveNodes: {},
      scope: { kind: 'FOLDER', driveSpaceId: 3, folderNodeId: 31 },
      nextContinuation: 'x',
      isMeaningUncertain: true,
      correctedQuery: 'offers',
      originalQueryHadNoHits: true,
      facets: { recentPeriods: { elements: [{ value: 'TODAY', count: 1 }, { value: 'LAST_7_DAYS', count: 2 }, { value: 'THIS_YEAR', count: 9 }] } },
      unreadableFileCount: 3,
      unreadableFiles: { totalCount: 3, scannedPdfCount: 1, pictureWithoutDescriptionCount: 2 },
      placeCounts: {
        elements: [
          { kind: 'FOLDER', count: 12 },
          { kind: 'SPACE', count: 40 },
          { kind: 'ALL_SPACES', count: 50, isAtLeast: true },
        ],
      },
    };
    const fields = driveFileSearchAnswerOf(answer, []);
    assert.equal(fields.count, 12, 'the service counted the place: the count stands although a next page exists');
    assert.deepEqual(fields.periodCounts, { today: 1, week: 2, year: 9 });
    assert.deepEqual(fields.unreadable, { total: 3, scannedPdfs: 1, picturesWithoutDescription: 2 });
    assert.equal(fields.correctedQuery, 'offers');
    assert.equal(fields.isMeaningUncertain, true);
    assert.deepEqual(
      driveFileSearchOtherPlacesOf(answer, 'folder'),
      { area: { status: 'done', hits: [], count: 40 }, all: { status: 'done', hits: [], count: 50, countIsAtLeast: true } },
      'a lower bound is a counter with a plus (50+)'
    );

    const hit = driveFileSearchHitOf(item(1, { folderNames: ['Team', 'assets'], translatedTerm: 'eye', rankClass: 'TRANSLATED_WORDS', matchedBy: 'TRANSLATION' }), space);
    assert.deepEqual(hit.folderNames, ['Team', 'assets'], "the service's folders win over the screen's folder list");
    assert.equal(hit.meaningMatchText, 'eye');
  });

  it('asks a pending translation again with translateQuery: after the rest time, then once for the model answer', () => {
    assert.equal(CLOUD_DRIVE_TRANSLATION_REQUERY_DELAY_MS, 1500);
    assert.equal(CLOUD_DRIVE_TRANSLATION_REST_DEFAULT_MS, 1200);
    // the host did not ask the model (the typing may go on): again after its rest time, now saying the typing rested
    assert.deepEqual(queryTranslationRequeryOf({ queryTranslationPending: true, queryTranslationRestMilliseconds: 900 }, 0), { delayMs: 900, translateQuery: true });
    // the flagged request started the call after its answer: once more for the translated hits
    assert.deepEqual(queryTranslationRequeryOf({ queryTranslationPending: true }, 1), { delayMs: 1500, translateQuery: true });
    assert.equal(queryTranslationRequeryOf({ queryTranslationPending: true }, 2), null, 'at most twice per request');
    assert.equal(queryTranslationRequeryOf({ queryTranslationPending: false, queryTranslationRestMilliseconds: 900 }, 0), null);
    assert.equal(queryTranslationRequeryOf({}, 0), null, 'a host that does not translate never says pending');
    assert.equal(queryTranslationRequeryOf(undefined, 0), null);
    // an older host (pending, no rest time) is asked once more after the delay, as before; it ignores the flag
    assert.deepEqual(queryTranslationRequeryOf({ queryTranslationPending: true }, 0), { delayMs: 1500, translateQuery: true });
  });

  it('sends the flag only when the query is unchanged after the rest time', () => {
    const arg = { query: 'auge', inContent: true, limit: 50 };
    const typedKey = JSON.stringify({ q: 'auge' });
    assert.deepEqual(translationRequeryArgOf(arg, typedKey, typedKey), { ...arg, translateQuery: true });
    assert.equal(translationRequeryArgOf(arg, JSON.stringify({ q: 'aug' }), typedKey), null, 'the typing went on: "aug" is never sent with the flag');
    assert.equal(translationRequeryArgOf(arg, '', ''), null, 'no request answered yet');
    assert.equal(translationRequeryArgOf(null, typedKey, typedKey), null);
    assert.equal('translateQuery' in arg, false, 'the first request never carries the flag');
  });

  it('keeps the service order for best first and the weaker hits last in every order', () => {
    const hits: CloudDriveFileSearchHit[] = [
      driveFileSearchHitOf(item(2, { name: 'b.pdf', updatedAt: '2026-01-02' }), space),
      driveFileSearchHitOf(item(9, { name: 'a.pdf', updatedAt: '2026-03-01', isBelowCut: true }), space),
      driveFileSearchHitOf(item(5, { name: 'c.pdf', updatedAt: '2026-02-01' }), space),
    ];
    const ids = (list: CloudDriveFileSearchHit[]) => list.map(hit => hit.file.id);
    assert.deepEqual(ids(sortCloudDriveFileSearchHits(hits, 'best')), [2, 9, 5]);
    assert.deepEqual(ids(sortCloudDriveFileSearchHits(hits, 'name')), [2, 5, 9]);
    assert.deepEqual(ids(sortCloudDriveFileSearchHits(hits, 'size')), [5, 2, 9]);
    assert.deepEqual(ids(sortCloudDriveFileSearchHits(hits, 'changed')), [5, 2, 9]);
  });
});

describe('cloudDriveFileSearch: search release 2 on the screen', () => {
  it('a filter without words is asked in every place, connected drives included (query=); empty words and no filter ask nothing', () => {
    const onlyPdf = request({ q: '', families: ['PDF'] });
    assert.equal(driveFileSearchArgOf(onlyPdf, 300, 50, undefined)?.query, '');
    assert.equal(driveCrossSpaceFileSearchArgOf({ ...onlyPdf, place: 'all' }, [3], 50, undefined)?.query, '');
    assert.deepEqual(externalDriveFileSearchArgOf({ ...onlyPdf, place: 'drives' }, 9, 10), { driveSpaceId: 9, query: '', limit: 10, kinds: 'PDF' });
    assert.equal(externalDriveFileSearchArgOf(request({ q: '  ', place: 'drives' }), 9, 10), null);
    assert.equal(driveFileSearchArgOf(request({ q: '' }), 300, 50, undefined), null);
  });
  it('"Search for X instead": the words as typed, no correction, no recognition', () => {
    const literal: Record<string, unknown> = driveSearchUnderstandingOf(request({ literalQuery: true }), undefined);
    assert.equal(literal.literalQuery, true);
    assert.equal(literal.autoCorrect, false);
    assert.equal('recognizeFilters' in literal, false);
    assert.equal(driveSearchUnderstandingOf(request(), undefined).autoCorrect, true);
  });
  it('passes the correction, the order, the translated term and the similarities through', () => {
    const answer = {
      items: { elements: [] },
      correctedQuery: 'lernkarten',
      originalQueryHadNoHits: true,
      orderedBy: 'MODIFIED',
      bestMeaningSimilarity: 0.61,
      meaningSimilarityAtRank5: 0.55,
    } as never;
    const fields = driveFileSearchAnswerOf(answer, []);
    assert.equal(fields.correctedQuery, 'lernkarten');
    assert.equal(fields.originalQueryHadNoHits, true);
    assert.equal(fields.orderedBy, 'MODIFIED');
    assert.equal(fields.bestMeaningSimilarity, 0.61);
    const hit = driveFileSearchHitOf(item(1, { rankClass: 'TRANSLATED_WORDS', translatedTerm: 'eye', meaningSimilarity: 0.7 } as never), space);
    assert.equal(hit.translatedTerm, 'eye');
    assert.equal(hit.meaningSimilarity, 0.7);
  });
  it('skipped counts are never shown: no other-place counts, no type counts; a counts-only answer fills them in', () => {
    const skipped = {
      items: { elements: [] },
      scope: { kind: 'FOLDER' },
      skippedStages: ['PLACE_COUNTS', 'FACETS'],
      placeCounts: { elements: [{ kind: 'SPACE', count: 3 }] },
      facets: { families: { elements: [{ value: 'PDF', count: 2 }] } },
    } as never;
    assert.equal(driveSearchSkippedCounts(skipped), true);
    assert.deepEqual(driveFileSearchOtherPlacesOf(skipped, 'folder'), {});
    assert.equal(driveFileSearchAnswerOf(skipped, []).familyCounts, null);
    const counts = { items: { elements: [] }, placeCounts: { elements: [{ kind: 'SPACE', count: 14 }, { kind: 'ALL_SPACES', count: 40, isAtLeast: true }] }, facets: { families: { elements: [{ value: 'PDF', count: 9 }] } } } as never;
    const merged = driveFileSearchCountsOverlayOf(skipped, counts);
    assert.deepEqual(driveFileSearchOtherPlacesOf(merged, 'folder'), {
      area: { status: 'done', hits: [], count: 14 },
      all: { status: 'done', hits: [], count: 40, countIsAtLeast: true },
    });
    assert.deepEqual(driveFileSearchAnswerOf(merged, []).familyCounts, { PDF: 9 });
    // the counts request skipped them too: they stay unshown
    assert.deepEqual(driveFileSearchOtherPlacesOf(driveFileSearchCountsOverlayOf(skipped, skipped), 'folder'), {});
    assert.equal(driveFileSearchCountsArgOf({ driveSpaceId: 3, query: 'x', limit: 50, includeBelowCut: true }).limit, 1);
  });
});

