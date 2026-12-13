import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import {
  CANVAS_TITLE_ROW_MIN_WIDTH_PX,
  canvasLabelOfDriveNode,
  cloudDriveFileCanvasReferenceAt,
  cloudDriveFileCanvasReferenceOf,
  cloudDriveFileLocationOf,
  cloudDriveFolderCanvasReferenceOf,
  driveLocationLinkOf,
  driveNodeIdOfCanvasReference,
  fileLocationOfDriveNode,
  externalItemIdOfCanvasReference,
  hiddenDriveFolderEntryCountOf,
  parseDriveFolderWidgetPayload,
  parseDriveLocationWidgetPayload,
  splitCloudDriveFileCanvasReference,
  titleSlotForRowWidth,
} from './cloudDriveFileCanvas.ts';

describe('the file canvas of the cloud drive', () => {
  it('opens for files the viewer previews, by their reference', () => {
    const names = ['notes.md', 'report.pdf', 'photo.JPG', 'data.csv', 'config.json', 'script.ts', 'log.txt', 'clip.mp4', 'voice.mp3'];
    for (const name of names) assert.equal(cloudDriveFileCanvasReferenceOf({ reference: ' drive/812 ', name }), 'drive/812', name);
    // a file without an extension, by its type
    assert.equal(cloudDriveFileCanvasReferenceOf({ reference: 'drive/5', name: 'scan', contentType: 'application/pdf' }), 'drive/5');
  });

  it('leaves folders, files without a preview and foreign references to the former actions', () => {
    assert.equal(cloudDriveFileCanvasReferenceOf({ reference: 'drive/40', name: 'web', isFolder: true }), null);
    for (const name of ['deck.pptx', 'budget.xlsx', 'letter.docx', 'bundle.zip', 'logo.svg', 'page.html', 'raw.heic', 'movie.avi', 'unknown']) {
      assert.equal(cloudDriveFileCanvasReferenceOf({ reference: 'drive/812', name }), null, name);
    }
    assert.equal(cloudDriveFileCanvasReferenceOf({ reference: 'workspace/out/notes.md', name: 'notes.md' }), null);
    assert.equal(cloudDriveFileCanvasReferenceOf({ reference: 'drive/abc', name: 'notes.md' }), null);
    assert.equal(cloudDriveFileCanvasReferenceOf({ reference: '', name: 'notes.md' }), null);
  });

  it('shows an office file with a page picture as that picture', () => {
    assert.equal(cloudDriveFileCanvasReferenceOf({ reference: 'drive/812', name: 'deck.pptx', thumbnailUrl: '/api/public/drive/content/t' }), 'drive/812');
  });

  it('reads the node of a reference and nothing else', () => {
    assert.equal(driveNodeIdOfCanvasReference('drive/812'), 812);
    for (const reference of [undefined, null, '', 'drive/0', 'drive/abc', 'drive/812/../1', 'https://evil.example/812', 'drive/99999999999999999999']) {
      assert.equal(driveNodeIdOfCanvasReference(reference), null, String(reference));
    }
  });

  it('opens an office file the server renders as a PDF', () => {
    assert.equal(cloudDriveFileCanvasReferenceOf({ reference: 'drive/812', name: 'letter.docx', hasPdfRendition: true }), 'drive/812');
    assert.equal(cloudDriveFileCanvasReferenceOf({ reference: 'drive/812', name: 'letter.docx', hasPdfRendition: false }), null);
  });

  it('opens an SVG only when the server shows it as its sanitised picture', () => {
    assert.equal(cloudDriveFileCanvasReferenceOf({ reference: 'drive/812', name: 'logo.svg', hasSanitizedImage: true }), 'drive/812');
    assert.equal(cloudDriveFileCanvasReferenceOf({ reference: 'drive/812', name: 'logo', contentType: 'image/svg+xml', hasSanitizedImage: true }), 'drive/812');
    assert.equal(cloudDriveFileCanvasReferenceOf({ reference: 'drive/812', name: 'logo.svg', hasSanitizedImage: false }), null);
    assert.equal(cloudDriveFileCanvasReferenceOf({ reference: 'drive/812', name: 'logo.svg' }), null);
    assert.equal(cloudDriveFileCanvasReferenceOf({ reference: 'drive/812', name: 'logo.svg', thumbnailUrl: '/api/public/drive/content/t' }), null);
  });
});

describe('the folder canvas of the cloud drive', () => {
  it('opens for a folder of the drive and for nothing else', () => {
    assert.equal(cloudDriveFolderCanvasReferenceOf({ reference: ' drive/40 ', isFolder: true }), 'drive/40');
    assert.equal(cloudDriveFolderCanvasReferenceOf({ reference: 'drive/40', isFolder: false }), null);
    assert.equal(cloudDriveFolderCanvasReferenceOf({ reference: 'drive/40' }), null);
    assert.equal(cloudDriveFolderCanvasReferenceOf({ reference: 'workspace/out', isFolder: true }), null);
  });

  it('reads a DriveFolder block: the node, the title and where it is', () => {
    assert.deepEqual(parseDriveFolderWidgetPayload(JSON.stringify({ driveNodeId: 40, name: 'Reports', path: '/2026/Reports', spaceTitle: 'Library' })), {
      reference: 'drive/40',
      driveNodeId: 40,
      externalItemId: null,
      driveSpaceId: null,
      title: 'Reports',
      location: 'Library · /2026/Reports',
      facts: null,
    });
    // the agent's title wins; a root folder is named by its space
    assert.equal(parseDriveFolderWidgetPayload(JSON.stringify({ driveNodeId: 40, name: 'Reports', title: 'The weekly reports' }))?.title, 'The weekly reports');
    assert.deepEqual(parseDriveFolderWidgetPayload(JSON.stringify({ driveNodeId: 7, path: '/', spaceTitle: 'Library' })), {
      reference: 'drive/7',
      driveNodeId: 7,
      externalItemId: null,
      driveSpaceId: null,
      title: 'Library',
      location: 'Library',
      facts: null,
    });
  });

  it('reads the facts of a card: counts, more than the first page, thumbnails with pictures of our drive only', () => {
    const folder = parseDriveFolderWidgetPayload(
      JSON.stringify({
        driveSpaceId: 31,
        driveNodeId: 40,
        reference: 'drive/40',
        name: 'Reports',
        fileCount: 7,
        folderCount: 2,
        filesSizeBytes: 2048,
        hasMoreEntries: true,
        thumbnails: [
          { reference: 'drive/41', name: 'Logo.png', contentType: 'image/png', isPicture: true },
          { reference: 'external/9', name: 'Chart.png', contentType: 'image/png', isPicture: true },
          { reference: 'javascript:alert(1)', name: 'x' },
          'drive/42',
          { reference: 'drive/43', name: 'Plan.pdf', contentType: 'application/pdf' },
          { reference: 'drive/44', name: 'A' },
          { reference: 'drive/45', name: 'B' },
        ],
      })
    );
    assert.equal(folder?.driveSpaceId, 31);
    assert.deepEqual(folder?.facts?.thumbnails.map(thumbnail => [thumbnail.reference, thumbnail.isPicture]), [
      ['drive/41', true],
      ['external/9', false],
      ['drive/43', false],
      ['drive/44', false],
    ]);
    assert.equal(folder?.facts?.fileCount, 7);
    assert.equal(folder?.facts?.hasMoreEntries, true);
    assert.equal(hiddenDriveFolderEntryCountOf(folder!.facts!), 5);
    assert.equal(hiddenDriveFolderEntryCountOf({ fileCount: 2, folderCount: 0, filesSizeBytes: null, hasMoreEntries: false, thumbnails: folder!.facts!.thumbnails.slice(0, 2) }), null);
    // a count of the wrong shape: the card is drawn as before
    assert.equal(parseDriveFolderWidgetPayload(JSON.stringify({ driveNodeId: 40, fileCount: '7', folderCount: 1 }))?.facts, null);
  });

  it('reads a folder of a connected drive by its item', () => {
    const folder = parseDriveFolderWidgetPayload(JSON.stringify({ driveSpaceId: 101, externalItemId: 412, reference: 'external/412', name: '2026', path: '/Reports/2026', spaceTitle: 'Team drive' }));
    assert.equal(folder?.reference, 'external/412');
    assert.equal(folder?.driveNodeId, null);
    assert.equal(folder?.externalItemId, 412);
    assert.equal(externalItemIdOfCanvasReference('external/412'), 412);
    assert.equal(externalItemIdOfCanvasReference('drive/412'), null);
    assert.equal(externalItemIdOfCanvasReference(null), null);
  });

  it('reads a block that names its node as a numeric string, as before the facts', () => {
    const folder = parseDriveFolderWidgetPayload(JSON.stringify({ driveNodeId: '812', name: 'Reports', path: '/Reports', spaceTitle: 'Library' }));
    assert.equal(folder?.reference, 'drive/812');
    assert.equal(folder?.driveNodeId, 812);
    assert.equal(folder?.facts, null);
    assert.equal(parseDriveFolderWidgetPayload(JSON.stringify({ externalItemId: '412' }))?.reference, 'external/412');
  });

  it('refuses a block that names no node, and cuts long texts', () => {
    for (const payload of [undefined, null, '', 'not json', '[]', '"drive/40"', '{}', '{"driveNodeId":0}', '{"driveNodeId":"abc"}', '{"driveNodeId":1.5}', '{"driveNodeId":-3}']) {
      assert.equal(parseDriveFolderWidgetPayload(payload), null, String(payload));
    }
    const long = parseDriveFolderWidgetPayload(JSON.stringify({ driveNodeId: 1, title: 'x'.repeat(5000), path: 42 }));
    assert.equal(long?.title.length, 200);
    assert.equal(long?.location, null);
  });
});

describe('titleSlotForRowWidth', () => {
  it('portals the head only into a measured row that is wide enough', () => {
    const slot = { id: 'slot' };
    assert.equal(titleSlotForRowWidth(slot, CANVAS_TITLE_ROW_MIN_WIDTH_PX), slot);
    assert.equal(titleSlotForRowWidth(slot, 1000), slot);
    assert.equal(titleSlotForRowWidth(slot, 390), null, 'a phone keeps the head in the viewer');
    assert.equal(titleSlotForRowWidth(slot, null), null, 'not measured yet');
    assert.equal(titleSlotForRowWidth(null, 1000), null, 'a canvas without the slot');
  });
});

describe('the drive canvases under a host frame', () => {
  it('lets the card head take any measured title row, the row head only a wide one', () => {
    const slot = { id: 'slot' };
    assert.equal(titleSlotForRowWidth(slot, 320, 'title'), slot);
    assert.equal(titleSlotForRowWidth(slot, null, 'title'), null);
    assert.equal(titleSlotForRowWidth(null, 900, 'title'), null);
    assert.equal(titleSlotForRowWidth(slot, 320), null);
    assert.equal(titleSlotForRowWidth(slot, CANVAS_TITLE_ROW_MIN_WIDTH_PX, 'row'), slot);
  });

  it('names the canvas after the loaded node of the expected kind only', () => {
    const file = { id: 812, nodeType: 'FILE', name: ' Angebot 2026.pdf ' };
    assert.equal(canvasLabelOfDriveNode(file, 812, 'FILE'), 'Angebot 2026.pdf');
    assert.equal(canvasLabelOfDriveNode(file, 813, 'FILE'), null);
    assert.equal(canvasLabelOfDriveNode(file, 812, 'FOLDER'), null);
    assert.equal(canvasLabelOfDriveNode(null, 812, 'FILE'), null);
    assert.equal(canvasLabelOfDriveNode({ id: 40, nodeType: 'FOLDER', name: '  ' }, 40, 'FOLDER'), null);
    assert.equal(canvasLabelOfDriveNode({ id: 40, nodeType: 'FOLDER', name: 'Verträge' }, 40, 'FOLDER'), 'Verträge');
  });
});

describe('the location of a file in the head of the file canvas', () => {
  it('names the space and the folder the file sits in', () => {
    assert.equal(fileLocationOfDriveNode({ spaceName: 'My files', folderName: 'reports' }), 'My files › reports');
  });

  it('names the space alone for a file in its root folder', () => {
    assert.equal(fileLocationOfDriveNode({ spaceName: ' My files ', folderName: null }), 'My files');
    assert.equal(fileLocationOfDriveNode({ spaceName: 'My files', folderName: '  ' }), 'My files');
  });

  it('says nothing while the space is unknown', () => {
    assert.equal(fileLocationOfDriveNode({ spaceName: null, folderName: 'reports' }), null);
    assert.equal(fileLocationOfDriveNode({ spaceName: '', folderName: null }), null);
  });
});

describe('the DriveLocation block', () => {
  const block = (fields: Record<string, unknown>) => JSON.stringify({ type: 'DriveLocation', ...fields });
  const noTexts = { driveNodeId: null, path: null, folderPath: null, folderName: null, query: null, title: null, adminLink: null };

  it('reads a valid block with every field', () => {
    assert.deepEqual(
      parseDriveLocationWidgetPayload(
        block({ driveSpaceId: 7, driveNodeId: 40, path: '/reports/2026/', query: ' Logo ', title: ' Logos ', adminLink: ' /app/drive?space=7&path=%2Freports&file= ' })
      ),
      {
        driveSpaceId: 7,
        driveNodeId: 40,
        path: 'reports/2026',
        folderPath: '/reports/2026',
        folderName: '2026',
        query: 'Logo',
        title: 'Logos',
        adminLink: '/app/drive?space=7&path=%2Freports&file=',
      }
    );
  });

  it('reads the space root: no node, an empty path', () => {
    assert.deepEqual(parseDriveLocationWidgetPayload(block({ driveSpaceId: '7', path: '' })), { driveSpaceId: 7, ...noTexts });
  });

  it('draws nothing without the space', () => {
    assert.equal(parseDriveLocationWidgetPayload(block({ driveNodeId: 40, path: 'reports' })), null);
    assert.equal(parseDriveLocationWidgetPayload(block({ driveSpaceId: null })), null);
  });

  it('draws nothing for ids of the wrong type or value', () => {
    for (const driveSpaceId of [0, -3, 1.5, '7a', true, [7], { id: 7 }, '']) {
      assert.equal(parseDriveLocationWidgetPayload(block({ driveSpaceId })), null, JSON.stringify(driveSpaceId));
    }
    // a node that is named but no node would send the link to the space's root while the card names a folder
    for (const driveNodeId of [0, 'abc', false, [40]]) {
      assert.equal(parseDriveLocationWidgetPayload(block({ driveSpaceId: 7, driveNodeId })), null, JSON.stringify(driveNodeId));
    }
    for (const payload of [undefined, null, '', 'not json', '[1,2]', '42', 'null']) {
      assert.equal(parseDriveLocationWidgetPayload(payload), null, String(payload));
    }
  });

  it('treats texts of the wrong type as absent and cuts long ones', () => {
    const location = parseDriveLocationWidgetPayload(block({ driveSpaceId: 7, path: 12, query: ['x'], title: { text: 'x' }, adminLink: 5 }));
    assert.deepEqual(location, { driveSpaceId: 7, ...noTexts });
    assert.equal(parseDriveLocationWidgetPayload(block({ driveSpaceId: 7, title: 'x'.repeat(500) }))?.title?.length, 200);
    assert.equal(parseDriveLocationWidgetPayload(block({ driveSpaceId: 7, adminLink: `/drive?${'x'.repeat(2100)}` }))?.adminLink, null);
  });

  it('keeps the whole path for the link while the card text is cut', () => {
    const longPath = `${'a'.repeat(150)}/${'b'.repeat(150)}`;
    const location = parseDriveLocationWidgetPayload(block({ driveSpaceId: 7, driveNodeId: 40, path: longPath }));
    assert.equal(location?.path?.length, 200);
    assert.equal(location?.folderPath, `/${longPath}`);
    assert.equal(parseDriveLocationWidgetPayload(block({ driveSpaceId: 7, driveNodeId: 40, path: 'a\tb' }))?.folderPath, null);
  });

  it('drops an adminLink with a control character, which a browser would strip into another origin', () => {
    for (const adminLink of ['/\t/evil.example/login', '/\n/evil.example/', '/\r/evil.example/', '/app/drive?space=7\t&path=%2F', '/app\r\n/drive', '/app/\u0000drive', '/app/\u007fdrive']) {
      assert.equal(parseDriveLocationWidgetPayload(block({ driveSpaceId: 7, adminLink }))?.adminLink, null, JSON.stringify(adminLink));
    }
    // an encoded tab is no control character: it stays a path of this origin
    assert.equal(parseDriveLocationWidgetPayload(block({ driveSpaceId: 7, adminLink: '/%09/host' }))?.adminLink, '/%09/host');
  });

  it('ignores unknown fields', () => {
    const location = parseDriveLocationWidgetPayload(block({ driveSpaceId: 7, driveNodeId: 40, path: 'reports', emittedBy: 'showDriveLocation', agentSpaceId: 3, extra: { a: 1 } }));
    assert.deepEqual(location, { ...noTexts, driveSpaceId: 7, driveNodeId: 40, path: 'reports', folderPath: '/reports', folderName: 'reports' });
  });
});

describe('the link of a DriveLocation block', () => {
  const location = (fields: Record<string, unknown>) => {
    const parsed = parseDriveLocationWidgetPayload(JSON.stringify({ driveSpaceId: 7, ...fields }));
    assert.ok(parsed);
    return parsed;
  };

  it("follows the host's adminLink as it is (with its base path), never through the route", () => {
    assert.deepEqual(driveLocationLinkOf(location({ driveNodeId: 40, path: 'reports', adminLink: '/app/drive?space=7&path=%2Freports&file=' }), '/drive'), {
      kind: 'document',
      href: '/app/drive?space=7&path=%2Freports&file=',
    });
    assert.deepEqual(driveLocationLinkOf(location({ adminLink: '/app/drive?space=7' }), null), { kind: 'document', href: '/app/drive?space=7' });
  });

  it('opens the folder by its path, never as a file, on the screen route without an adminLink', () => {
    assert.deepEqual(driveLocationLinkOf(location({ driveNodeId: 40, path: 'reports/2026' }), '/drive'), { kind: 'route', href: '/drive?space=7&path=%2Freports%2F2026' });
    // without a usable path the node names the folder
    assert.deepEqual(driveLocationLinkOf(location({ driveNodeId: 40 }), '/drive'), { kind: 'route', href: '/drive?space=7&node=40' });
    assert.deepEqual(driveLocationLinkOf(location({}), '/files'), { kind: 'route', href: '/files?space=7' });
    for (const link of [driveLocationLinkOf(location({ driveNodeId: 40, path: 'reports' }), '/drive'), driveLocationLinkOf(location({ driveNodeId: 40 }), '/drive')]) {
      assert.ok(link !== null && !link.href.includes('file='), link?.href);
    }
  });

  it('takes the screen route with the search for a search, since the template carries none', () => {
    assert.deepEqual(driveLocationLinkOf(location({ driveNodeId: 40, path: 'reports', query: 'Logo', adminLink: '/app/drive?space=7&path=%2Freports&file=' }), '/drive'), {
      kind: 'route',
      href: '/drive?space=7&path=%2Freports&q=Logo',
    });
    assert.deepEqual(driveLocationLinkOf(location({ query: 'Q3 report' }), '/drive'), { kind: 'route', href: '/drive?space=7&q=Q3+report' });
  });

  it('offers no link where none leads to what the card says', () => {
    assert.equal(driveLocationLinkOf(location({ query: 'Logo', adminLink: '/app/drive?space=7' }), null), null);
    assert.equal(driveLocationLinkOf(location({ driveNodeId: 40 }), null), null);
  });
});

describe('a file canvas at a search hit\'s place', () => {
  it('carries the place in the reference and reads it back', () => {
    const reference = cloudDriveFileCanvasReferenceAt('drive/812', { kind: 'page', number: 3 });
    assert.equal(reference, 'drive/812/at/page-3');
    assert.deepEqual(splitCloudDriveFileCanvasReference(reference), { reference: 'drive/812', location: { kind: 'page', number: 3 } });
    assert.equal(driveNodeIdOfCanvasReference(splitCloudDriveFileCanvasReference(reference).reference), 812);
    assert.deepEqual(splitCloudDriveFileCanvasReference('drive/812/at/line-41').location, { kind: 'line', number: 41 });
  });

  it('opens at the start without a place, or with one it does not know', () => {
    assert.equal(cloudDriveFileCanvasReferenceAt('drive/812', null), 'drive/812');
    assert.deepEqual(splitCloudDriveFileCanvasReference('drive/812'), { reference: 'drive/812', location: null });
    assert.deepEqual(splitCloudDriveFileCanvasReference(undefined), { reference: null, location: null });
    assert.equal(cloudDriveFileLocationOf({ kind: 'chapter', number: 2 }), null);
    assert.equal(cloudDriveFileLocationOf({ kind: 'page', number: 0 }), null);
    assert.equal(cloudDriveFileLocationOf(undefined), null, 'a card of an older ddd-agents has no openAtLocation');
    assert.deepEqual(cloudDriveFileLocationOf({ kind: 'slide', number: 7 }), { kind: 'slide', number: 7 });
  });
});
