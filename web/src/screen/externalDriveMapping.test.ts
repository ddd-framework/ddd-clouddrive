import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import { filePreviewKind, isFileReleased } from '@mgamadeus/ddd-admin-ui/files';

import { groupDriveSpaces } from './driveFileMapping.ts';
import {
  driveAreaRefsOf,
  EXTERNAL_DRIVE_CHILDREN_PAGE_SIZE,
  externalDriveAreaViewOf,
  externalDriveChildrenArgOf,
  externalDriveConnectionLabelOf,
  externalDriveFileDetailsOf,
  externalDriveFileItemsOf,
  externalDriveFileViewOf,
  externalDriveFolderViewsOf,
  externalDriveItemFactOf,
  externalDriveProviderNameOf,
  externalDriveReadOnlyNoticeOf,
  externalDriveRightsOf,
  externalDriveRootTextOf,
  externalDriveSearchArgOf,
  externalDriveSpaceDetailOf,
  externalDriveSpaceRightsOf,
  externalDriveStatusNoticeOf,
  externalDriveVisibilityTextOf,
  externalItemsNameUnknownFolders,
  hasExternalDocumentView,
  isExternalDriveSearch,
  isExternalDriveSpace,
  isNativeExternalDocument,
  mergeDriveSpaceItems,
  safeExternalLinkOf,
} from './externalDriveMapping.ts';
import type { DriveExternalItem, DriveExternalSpaceFacts, DriveExternalSpaceListItem, DriveSpaceListItem, DriveSpaceQuota } from '../types.ts';

const ROOT_ID = 500;

const quota = (overrides: Partial<DriveSpaceQuota> = {}): DriveSpaceQuota => ({
  usedBytes: 2048,
  quotaBytes: 0,
  maxFileSizeBytes: 104857600,
  fileCount: 3,
  folderCount: 1,
  trashRetentionDays: 30,
  keptVersionCount: 5,
  versionRetentionDays: 90,
  ...overrides,
});

const facts = (overrides: Partial<DriveExternalSpaceFacts> = {}): DriveExternalSpaceFacts => ({
  provider: 'GOOGLE',
  agentConnectionId: 7,
  connectionName: 'Marketing',
  accountLabel: 'anna@example.com',
  driveRootId: 12,
  rootItemId: '0AExampleRoot',
  rootName: 'Campaigns',
  rootKind: 'SHARED_DRIVE',
  level: 'WRITE_WITH_APPROVAL',
  canWrite: true,
  canTrash: false,
  status: 'CONNECTED',
  ...overrides,
});

const externalSpace = (overrides: Partial<DriveExternalSpaceListItem> = {}): DriveExternalSpaceListItem => ({
  id: 90,
  title: 'Marketing',
  displayName: 'Marketing',
  groupLabel: 'Connected drives',
  displayGroup: 'EXTERNAL_DRIVE',
  spaceKind: 'externalDrive',
  audience: 'INTERNAL',
  rootNodeId: ROOT_ID,
  quota: quota(),
  canWrite: true,
  canManage: false,
  external: facts(),
  ...overrides,
});

const ownSpace = (overrides: Partial<DriveSpaceListItem> = {}): DriveSpaceListItem => ({
  id: 3,
  displayName: 'Library',
  groupLabel: null,
  spaceKind: 'library',
  rootNodeId: 1,
  quota: quota(),
  canWrite: true,
  canManage: true,
  ...overrides,
});

const item = (overrides: Partial<DriveExternalItem> = {}): DriveExternalItem => ({
  id: 812,
  driveSpaceId: 90,
  parentNodeId: 640,
  nodeType: 'FILE',
  name: 'Budget 2026.xlsx',
  extension: 'xlsx',
  family: 'SPREADSHEET',
  contentType: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
  sizeBytes: 34816,
  updatedAt: '2026-11-20 09:15:00',
  scanStatus: 'CLEAN',
  hasPdfRendition: true,
  externalKind: 'FILE',
  webViewLink: 'https://drive.google.com/file/d/abc/view',
  canEdit: true,
  canTrash: false,
  revision: 'rev-41',
  ...overrides,
});

const folder = (id: number, name: string, parentNodeId: number | null, overrides: Partial<DriveExternalItem> = {}): DriveExternalItem =>
  item({ id, name, parentNodeId, nodeType: 'FOLDER', extension: '', family: null, contentType: 'application/vnd.google-apps.folder', sizeBytes: null, scanStatus: null, hasPdfRendition: false, externalKind: 'FOLDER', revision: null, ...overrides });

describe('an item of a connected drive as a file of the manager', () => {
  it('maps a stored file with its folder, size, revision and rendition flag, and reports it as released', () => {
    const view = externalDriveFileViewOf(item(), ROOT_ID);
    assert.equal(view.id, 812);
    assert.equal(view.areaKey, 90);
    assert.equal(view.folderId, 640);
    assert.equal(view.name, 'Budget 2026.xlsx');
    assert.equal(view.extension, 'xlsx');
    assert.equal(view.family, 'SPREADSHEET');
    assert.equal(view.sizeBytes, 34816);
    assert.equal(view.contentVersion, 'rev-41');
    assert.equal(view.hasPdfRendition, true);
    assert.equal(view.scanStatus, 'CLEAN');
    assert.equal(isFileReleased(view.scanStatus), true);
    assert.equal(filePreviewKind(view), 'pdf-rendition');
  });

  it('puts a file of the root folder into the root of the manager', () => {
    assert.equal(externalDriveFileViewOf(item({ parentNodeId: ROOT_ID }), ROOT_ID).folderId, null);
  });

  it('reports a file as released whatever state the answer names (its bytes pass the intake when they are fetched)', () => {
    assert.equal(externalDriveFileViewOf(item({ scanStatus: null }), ROOT_ID).scanStatus, 'CLEAN');
    assert.equal(externalDriveFileViewOf(item({ scanStatus: 'PENDING', hasPendingVersion: true }), ROOT_ID).scanStatus, 'CLEAN');
    assert.equal(externalDriveFileViewOf(item({ scanStatus: 'PENDING', hasPendingVersion: true }), ROOT_ID).hasPendingVersion, false);
  });

  it('maps a native document: no extension (also when its title has a dot), the server family, the PDF rendition as preview', () => {
    const document = externalDriveFileViewOf(
      item({ name: 'Plan v1.2', extension: '', family: 'DOCUMENT', contentType: 'application/vnd.google-apps.document', sizeBytes: null, externalKind: 'GOOGLE_DOC', hasPdfRendition: true }),
      ROOT_ID
    );
    assert.equal(document.extension, '');
    assert.equal(document.family, 'DOCUMENT');
    assert.equal(document.sizeBytes, 0);
    assert.equal(document.hasPdfRendition, true);
    assert.equal(filePreviewKind(document), 'pdf-rendition');

    const sheet = externalDriveFileViewOf(item({ name: 'Numbers', extension: '', family: 'SPREADSHEET', externalKind: 'GOOGLE_SHEET', sizeBytes: null }), ROOT_ID);
    assert.equal(sheet.family, 'SPREADSHEET');
    const slides = externalDriveFileViewOf(item({ name: 'Deck', extension: '', family: 'PRESENTATION', externalKind: 'GOOGLE_SLIDES', sizeBytes: null }), ROOT_ID);
    assert.equal(slides.family, 'PRESENTATION');
  });

  it('maps a native type without a view as OTHER without a rendition and without a preview', () => {
    const form = externalDriveFileViewOf(item({ name: 'Survey', extension: '', family: 'OTHER', externalKind: 'GOOGLE_OTHER', hasPdfRendition: false, sizeBytes: null }), ROOT_ID);
    assert.equal(form.family, 'OTHER');
    assert.equal(form.hasPdfRendition, undefined);
    assert.equal(filePreviewKind(form), 'none');
  });

  it('knows the native kinds and which of them the server can show or copy', () => {
    assert.equal(isNativeExternalDocument('GOOGLE_DOC'), true);
    assert.equal(isNativeExternalDocument('GOOGLE_OTHER'), true);
    assert.equal(isNativeExternalDocument('FILE'), false);
    assert.equal(hasExternalDocumentView('GOOGLE_SHEET'), true);
    assert.equal(hasExternalDocumentView('FILE'), true);
    assert.equal(hasExternalDocumentView('GOOGLE_OTHER'), false);
    assert.equal(hasExternalDocumentView('FOLDER'), false);
  });

  it('keeps the rights and the address of an item as facts for the writes and the copy targets', () => {
    assert.deepEqual(externalDriveItemFactOf(item()), {
      parentNodeId: 640,
      name: 'Budget 2026.xlsx',
      isFolder: false,
      externalKind: 'FILE',
      webViewLink: 'https://drive.google.com/file/d/abc/view',
      canEdit: true,
      canTrash: false,
      isPlaceReadOnly: false,
      revision: 'rev-41',
    });
    assert.equal(externalDriveItemFactOf(item({ canEdit: false, canTrash: false, isPlaceReadOnly: true })).isPlaceReadOnly, true);
    const readOnly = externalDriveItemFactOf(item({ canEdit: false, webViewLink: null, revision: null }));
    assert.equal(readOnly.canEdit, false);
    assert.equal(readOnly.webViewLink, null);
    assert.equal(readOnly.revision, null);
  });

  it('lists only files as rows and draws folders from the folder list, the root left out', () => {
    const items = [folder(ROOT_ID, 'Campaigns', null), folder(640, 'Reports', ROOT_ID), folder(641, '2026', 640), item()];
    assert.deepEqual(externalDriveFileItemsOf(items).map(entry => entry.id), [812]);
    assert.deepEqual(
      externalDriveFolderViewsOf(items, ROOT_ID).map(entry => [entry.id, entry.parentId, entry.name]),
      [[640, null, 'Reports'], [641, 640, '2026']]
    );
  });

  it('makes only an https address a link', () => {
    assert.equal(safeExternalLinkOf('https://docs.google.com/document/d/abc/edit'), 'https://docs.google.com/document/d/abc/edit');
    assert.equal(safeExternalLinkOf(' https://drive.google.com/x '), 'https://drive.google.com/x');
    assert.equal(safeExternalLinkOf('javascript:alert(1)'), null);
    assert.equal(safeExternalLinkOf('http://drive.google.com/x'), null);
    assert.equal(safeExternalLinkOf(null), null);
  });
});

describe('the lists of a connected drive', () => {
  it('asks the root without a parent and a folder with its id, page by page', () => {
    assert.deepEqual(externalDriveChildrenArgOf(90, 'root', ROOT_ID), { driveSpaceId: 90, limit: EXTERNAL_DRIVE_CHILDREN_PAGE_SIZE });
    assert.deepEqual(externalDriveChildrenArgOf(90, ROOT_ID, ROOT_ID), { driveSpaceId: 90, limit: EXTERNAL_DRIVE_CHILDREN_PAGE_SIZE });
    assert.deepEqual(externalDriveChildrenArgOf(90, '640', ROOT_ID, 'c2'), { driveSpaceId: 90, parentItemId: 640, cursor: 'c2', limit: EXTERNAL_DRIVE_CHILDREN_PAGE_SIZE });
  });

  it('sees when a listing names folders the folder list lacks', () => {
    const known = [folder(ROOT_ID, 'Campaigns', null), folder(640, 'Reports', ROOT_ID)];
    assert.equal(externalItemsNameUnknownFolders([folder(640, 'Reports', ROOT_ID), item({ parentNodeId: 640 })], known, ROOT_ID), false);
    assert.equal(externalItemsNameUnknownFolders([folder(641, '2026', 640)], known, ROOT_ID), true, 'a new subfolder');
    assert.equal(externalItemsNameUnknownFolders([folder(640, 'Reports 2026', ROOT_ID)], known, ROOT_ID), true, 'a renamed folder');
    assert.equal(externalItemsNameUnknownFolders([item({ parentNodeId: 777 })], known, ROOT_ID), true, 'a search hit in a folder not listed yet');
    assert.equal(externalItemsNameUnknownFolders([item({ parentNodeId: ROOT_ID })], known, ROOT_ID), false);
  });
});

describe('connected drives beside our spaces', () => {
  it('tells a connected drive by its kind and facts', () => {
    assert.equal(isExternalDriveSpace(externalSpace()), true);
    assert.equal(isExternalDriveSpace(ownSpace()), false);
    assert.equal(isExternalDriveSpace({ ...ownSpace(), spaceKind: 'externalDrive' }), false, 'no facts, no connected drive');
    assert.equal(isExternalDriveSpace(undefined), false);
  });

  it('lists them after our spaces in their own group, each space once', () => {
    const spaces = mergeDriveSpaceItems([ownSpace(), ownSpace({ id: 4, displayName: 'World · Berlin', groupLabel: 'Worlds' })], [externalSpace(), externalSpace()]);
    assert.deepEqual(spaces.map(space => space.id), [3, 4, 90]);
    const groups = groupDriveSpaces(driveAreaRefsOf(spaces, 'Verbundene Laufwerke'));
    assert.deepEqual(groups.map(group => [group.label, group.areas.map(area => area.name)]), [
      ['', ['Library']],
      ['Worlds', ['World · Berlin']],
      ['Verbundene Laufwerke', ['Marketing']],
    ]);
  });

  it('puts the connected drives after the groups the host names, before the rest', () => {
    const spaces = mergeDriveSpaceItems(
      [ownSpace({ displayGroup: 'LIBRARY' }), ownSpace({ id: 4, displayName: 'World · Berlin', groupLabel: 'Worlds', displayGroup: 'WORLD' })],
      [externalSpace()]
    );
    const groups = groupDriveSpaces(driveAreaRefsOf(spaces, 'Verbundene Laufwerke', ['LIBRARY', 'PERSONAL']));
    assert.deepEqual(groups.map(group => group.label), ['LIBRARY', 'Verbundene Laufwerke', 'Worlds']);
    // none of the named groups present: last, as without the order
    const onlyWorlds = driveAreaRefsOf(mergeDriveSpaceItems([ownSpace({ id: 4, displayGroup: 'WORLD' })], [externalSpace()]), 'X', ['LIBRARY']);
    assert.deepEqual(onlyWorlds.map(area => area.groupLabel === 'X'), [false, true]);
  });

  it('turns the manager\'s family and created range into the provider search below the open folder', () => {
    assert.equal(isExternalDriveSearch({ areaKey: 90 }), false);
    assert.equal(isExternalDriveSearch({ areaKey: 90, family: 'PDF' }), true);
    assert.deepEqual(externalDriveSearchArgOf({ areaKey: 90, q: ' Angebot ', family: 'DOCUMENT', createdFrom: '2026-11-01', folderId: 641 }, 90, 640, null, 50), {
      driveSpaceId: 90, query: 'Angebot', limit: 50, types: 'DOCUMENT,GOOGLE_DOC', createdFrom: '2026-11-01', inFolderId: 641,
    });
    assert.deepEqual(externalDriveSearchArgOf({ areaKey: 90, family: 'VIDEO', folderId: 'root' }, 90, 640, 'next', 50), { driveSpaceId: 90, query: '', limit: 50, continuation: 'next' });
  });

  it('dates a connected file and folder by the provider\'s last change', () => {
    const file = externalDriveFileViewOf(item({ createdAt: null, updatedAt: '2026-11-28T10:00:00+00:00' }), 1);
    assert.equal(file.createdAt, '2026-11-28T10:00:00+00:00');
  });

  it('adds to a space name what it does not say yet: connection, address and root, nothing twice', () => {
    // the name is the stored title: the connection's name
    assert.equal(externalDriveSpaceDetailOf(externalSpace()), 'anna@example.com · Campaigns');
    // … with the root's name when the connection has several roots
    assert.equal(externalDriveSpaceDetailOf(externalSpace({ title: 'Marketing · Campaigns', displayName: 'Marketing · Campaigns' })), 'anna@example.com');
    // two connections onto the same shared drive differ by name and address
    assert.equal(
      externalDriveSpaceDetailOf(externalSpace({ title: 'Sales', displayName: 'Sales', external: facts({ connectionName: 'Sales', accountLabel: 'ben@example.com' }) })),
      'ben@example.com · Campaigns'
    );
    // a title that is empty falls back to the root's name: the connection is named on the second line
    assert.equal(externalDriveSpaceDetailOf(externalSpace({ title: '', displayName: 'Campaigns' })), 'Marketing · anna@example.com');
    // a connection named after its address shows the address once
    assert.equal(
      externalDriveSpaceDetailOf(externalSpace({ title: 'anna@example.com', displayName: 'anna@example.com', external: facts({ connectionName: 'anna@example.com' }) })),
      'Campaigns'
    );
    assert.equal(externalDriveSpaceDetailOf(externalSpace({ external: facts({ accountLabel: null, rootName: 'Marketing' }) })), '');
  });

  it('names the connection and its address, so two connections onto one shared drive read differently', () => {
    assert.equal(externalDriveConnectionLabelOf(facts()), 'Marketing · anna@example.com');
    assert.equal(externalDriveConnectionLabelOf(facts({ accountLabel: 'ben@example.com' })), 'Marketing · ben@example.com');
    assert.equal(externalDriveConnectionLabelOf(facts({ accountLabel: null })), 'Marketing');
    assert.equal(externalDriveConnectionLabelOf(facts({ connectionName: 'anna@example.com' })), 'anna@example.com');
  });

  it('shows no quota of ours for a connected drive, only the largest upload', () => {
    assert.deepEqual(externalDriveAreaViewOf(externalSpace()), {
      areaKey: 90,
      isEnabled: true,
      quotaBytes: null,
      usedBytes: null,
      maxFileSizeBytes: 104857600,
      trashRetentionDays: null,
    });
  });

  it('names the provider', () => {
    assert.equal(externalDriveProviderNameOf('GOOGLE'), 'Google Drive');
    assert.equal(externalDriveProviderNameOf('FAKE'), 'Fake');
  });
});

describe('the rights chip of the banner', () => {
  it('reads the rights of a usable connection from the server answers', () => {
    assert.equal(externalDriveRightsOf(facts({ level: 'READ', canWrite: false, canTrash: false })), 'READ');
    assert.equal(externalDriveRightsOf(facts({ level: 'DRAFT', canWrite: false, canTrash: false })), 'READ');
    assert.equal(externalDriveRightsOf(facts({ level: 'WRITE_WITH_APPROVAL', canWrite: true, canTrash: false })), 'WRITE');
    assert.equal(externalDriveRightsOf(facts({ level: 'DELETE_WITH_APPROVAL', canWrite: true, canTrash: true })), 'WRITE_AND_TRASH');
    assert.equal(externalDriveRightsOf(facts({ level: 'SEND_BY_RULE', canWrite: true, canTrash: true })), 'WRITE_AND_TRASH');
  });

  it('never names more than the server allows, whatever the level says', () => {
    assert.equal(externalDriveRightsOf(facts({ level: 'DELETE_WITH_APPROVAL', canWrite: true, canTrash: false })), 'WRITE');
    assert.equal(externalDriveRightsOf(facts({ level: 'DELETE_WITH_APPROVAL', canWrite: false, canTrash: true })), 'READ');
  });

  it('offers no write above the level the server reports (a place set to read only)', () => {
    assert.equal(externalDriveRightsOf(facts({ level: 'READ', isPlaceReadOnly: true, canWrite: true, canTrash: true })), 'READ');
    assert.deepEqual(externalDriveSpaceRightsOf(facts({ level: 'READ', isPlaceReadOnly: true, canWrite: true, canTrash: true })), { canWrite: false, canTrash: false });
    assert.deepEqual(externalDriveSpaceRightsOf(facts({ level: 'DELETE_WITH_APPROVAL', canWrite: true, canTrash: true })), { canWrite: true, canTrash: true });
    assert.deepEqual(externalDriveSpaceRightsOf(facts({ level: 'WRITE_WITH_APPROVAL', canWrite: true, canTrash: false })), { canWrite: true, canTrash: false });
  });

  it('says why a place is read only when its owner set it so', () => {
    assert.equal(externalDriveReadOnlyNoticeOf(facts({ isPlaceReadOnly: true })), 'The owner of the connection set this place to read only: its files can be opened, but not changed.');
    assert.equal(externalDriveReadOnlyNoticeOf(facts({ level: 'READ' })), 'You may read this space, but not change it.');
  });

  it('names what the release grants while the connection is expired or paused', () => {
    assert.equal(externalDriveRightsOf(facts({ status: 'EXPIRED', level: 'DELETE_WITH_APPROVAL', canWrite: false, canTrash: false })), 'WRITE_AND_TRASH');
    assert.equal(externalDriveRightsOf(facts({ status: 'PAUSED', level: 'WRITE_WITH_APPROVAL', canWrite: false, canTrash: false })), 'WRITE');
    assert.equal(externalDriveRightsOf(facts({ status: 'EXPIRED', level: 'READ', canWrite: false, canTrash: false })), 'READ');
  });

  it('has a notice only for a connection that cannot be used', () => {
    assert.equal(externalDriveStatusNoticeOf('CONNECTED'), null);
    assert.match(externalDriveStatusNoticeOf('EXPIRED') ?? '', /expired/);
    assert.match(externalDriveStatusNoticeOf('GRANT_REVOKED') ?? '', /revoked at the provider. Reconnect/);
    assert.match(externalDriveStatusNoticeOf('PAUSED') ?? '', /paused/);
    assert.notEqual(externalDriveStatusNoticeOf('REVOKED'), null);
  });

  it('names the root and who sees the connection', () => {
    assert.equal(externalDriveRootTextOf('SHARED_DRIVE'), 'Shared drive “%name%”');
    assert.equal(externalDriveRootTextOf('FOLDER'), 'Folder “%name%”');
    assert.deepEqual(externalDriveVisibilityTextOf(facts({ visibility: 'OWNER_ONLY', ownerLabel: 'Anna Example' })), { text: 'Only for %name%', ownerName: 'Anna Example' });
    assert.deepEqual(externalDriveVisibilityTextOf(facts({ visibility: 'OWNER_ONLY' })), { text: 'Only for the owner of the connection', ownerName: null });
    assert.deepEqual(externalDriveVisibilityTextOf(facts({ visibility: 'AGENT_SPACE', ownerLabel: 'Anna Example' })), { text: 'For everyone in the space', ownerName: null });
    assert.equal(externalDriveVisibilityTextOf(facts()), null);
  });
});

describe('the origin of a file of a connected drive in the details drawer', () => {
  const context = {
    translate: (text: string, options?: { replacements?: Record<string, string | number> }) =>
      Object.entries(options?.replacements ?? {}).reduce((result, [name, value]) => result.replace(`%${name}%`, String(value)), text),
    formatDateTime: (value: string | null | undefined) => `at ${value ?? ''}`,
  };

  it('names provider, account, connection, place, path, type and the last change, with the link and the agent path', () => {
    const native = item({ externalKind: 'GOOGLE_DOC', modifiedByName: 'Jana Example', agentPath: '/drives/campaigns/2027/Offer.gdoc.md' });
    const details = externalDriveFileDetailsOf(native, externalSpace({ external: facts({ visibility: 'OWNER_ONLY', ownerLabel: 'Anna Example' }) }), '/2027/Offer', context);
    assert.deepEqual(
      details.origin?.facts.map(fact => [fact.id, fact.value, fact.hint ?? null]),
      [
        ['provider', 'Google Drive', null],
        ['account', 'anna@example.com', null],
        ['connection', 'Marketing', 'Only for Anna Example'],
        ['place', 'Shared drive “Campaigns”', null],
        ['path', 'Campaigns / 2027', null],
        ['type', 'Google Docs', 'Shown and downloaded as PDF'],
        ['changed', 'at 2026-11-20 09:15:00 by Jana Example', null],
      ]
    );
    assert.deepEqual(details.origin?.links, [{ label: 'Open in Google Drive', href: 'https://drive.google.com/file/d/abc/view' }]);
    assert.equal(details.accessLabel, 'Write');
    assert.equal(details.accessTone, 'info');
    assert.equal(details.agentPath, '/drives/campaigns/2027/Offer.gdoc.md');
    assert.equal(details.locationLabel, 'Campaigns / 2027', 'the drawer names the type and this path below the title');
  });

  it('draws a native document without a size of its own', () => {
    assert.equal(externalDriveFileViewOf(item({ externalKind: 'GOOGLE_SHEET', sizeBytes: null }), ROOT_ID).hasNoSize, true);
    assert.equal(externalDriveFileViewOf(item(), ROOT_ID).hasNoSize, undefined);
  });

  it('keeps the details of a provider file read only, names its type and who changed it last', () => {
    const native = externalDriveFileViewOf(item({ externalKind: 'GOOGLE_DOC', modifiedByName: ' Jana Example ' }), ROOT_ID);
    assert.equal(native.detailsReadOnly, true, 'no details form and no Save');
    assert.equal(native.typeLabel, 'Google Docs');
    assert.equal(native.uploadedBy, 'Jana Example', 'the card reads "date · Jana Example"');
    const plain = externalDriveFileViewOf(item(), ROOT_ID);
    assert.equal(plain.detailsReadOnly, true);
    assert.equal(plain.typeLabel, null, 'a plain file keeps its extension on the card');
    assert.equal(plain.uploadedBy, null, 'nobody named while the provider names nobody');
  });
});
