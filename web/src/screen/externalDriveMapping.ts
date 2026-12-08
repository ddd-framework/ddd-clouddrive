// The payloads of a connected drive (`CloudDriveExternalControllerTrait`) as the view models of `./files`, and what
// the screen says about its connection (rights, state, root). Pure: no React, no request; the adapter hook
// (`useExternalDriveFileAdapter`), the banner and the tests use them.
import { m } from '@mgamadeus/ddd-admin-ui/i18n';
import { FILE_FAMILIES, type FileAreaRefView, type FileOriginFact, type FileAreaView, type FileFamily, type FileItemId, type FileListQuery, type FileView, type FolderView } from '@mgamadeus/ddd-admin-ui/files';
import { driveAreaRefOf, driveFamilyOf, driveFileViewOf, driveFolderViewsOf } from './driveFileMapping.ts';
import { externalDriveProviderNameOf } from './driveProviderName.ts';
import type {
  DriveExternalChildrenArg,
  DriveExternalFilesLevel,
  DriveExternalItem,
  DriveExternalKind,
  DriveExternalSearchArg,
  DriveExternalSpaceFacts,
  DriveExternalSpaceListItem,
  DriveNodeListItem,
  DriveSpaceListItem,
} from '../types.ts';

/** The kind of a space that is a connected drive (`DRIVE_EXTERNAL_SPACE_KIND` of the main entry; kept here so this file loads no api code). */
const EXTERNAL_SPACE_KIND = 'externalDrive';

/** The page size of a folder of a connected drive (the route's default). */
export const EXTERNAL_DRIVE_CHILDREN_PAGE_SIZE = 200;

/** The page size of a search in a connected drive (the route's default; the provider answers at most 100). */
export const EXTERNAL_DRIVE_SEARCH_PAGE_SIZE = 50;

/** The heading of the connected drives in the space picker. */
export const EXTERNAL_DRIVE_GROUP_LABEL = m('Connected drives');

/** A space list item that is a connected drive (its kind and the `external` facts). */
export const isExternalDriveSpace = (space: DriveSpaceListItem | null | undefined): space is DriveExternalSpaceListItem =>
  space !== null && space !== undefined && space.spaceKind === EXTERNAL_SPACE_KIND && typeof (space as Partial<DriveExternalSpaceListItem>).external === 'object' && (space as Partial<DriveExternalSpaceListItem>).external !== null;

export { externalDriveProviderNameOf } from './driveProviderName.ts';

/**
 * Which connection a connected drive belongs to: the connection's name and the connected address, so two connections
 * onto the same shared drive read differently (`Marketing · anna@example.com`).
 */
export const externalDriveConnectionLabelOf = (external: Pick<DriveExternalSpaceFacts, 'connectionName' | 'accountLabel'>): string => {
  const connectionName = external.connectionName.trim();
  const accountLabel = (external.accountLabel ?? '').trim();
  if (accountLabel === '' || accountLabel === connectionName) return connectionName;
  return connectionName === '' ? accountLabel : `${connectionName} · ${accountLabel}`;
};

/**
 * The second line of a connected drive in the space picker: what its name (the stored title: the connection's name,
 * with the root's name when the connection has several roots) does not say yet — the connection's name, the connected
 * address, the root's name. Name and line together always name the connection and its address, and nothing twice.
 */
export const externalDriveSpaceDetailOf = (space: Pick<DriveExternalSpaceListItem, 'displayName' | 'title' | 'external'>): string => {
  const separator = ' · ';
  // the name with a separator on both sides: a part of it is then always `· part ·`, a mere substring never matches
  const shown = `${separator}${(space.displayName || space.title || '').trim().toLocaleLowerCase()}${separator}`;
  const parts: string[] = [];
  for (const candidate of [space.external.connectionName, space.external.accountLabel ?? '', space.external.rootName]) {
    const part = candidate.trim();
    const known = part.toLocaleLowerCase();
    if (part === '' || shown.includes(`${separator}${known}${separator}`) || parts.some(other => other.toLocaleLowerCase() === known)) continue;
    parts.push(part);
  }
  return parts.join(separator);
};

/**
 * The spaces of the drive screen as entries of the area picker: ours as they are, the connected drives under the
 * group `externalGroupLabel` (already translated) after them; a space both lists name appears once. With
 * `externalGroupAfter` (group codes of our spaces, `displayGroup`, e.g. `['LIBRARY', 'PERSONAL']`) the group follows
 * the last of our spaces in those groups instead of coming last.
 */
export const driveAreaRefsOf = (
  spaces: readonly DriveSpaceListItem[],
  externalGroupLabel: string,
  externalGroupAfter?: readonly string[]
): FileAreaRefView[] => {
  const seen = new Set<number>();
  const own: FileAreaRefView[] = [];
  const external: FileAreaRefView[] = [];
  let insertAt = -1;
  for (const space of spaces) {
    if (seen.has(space.id)) continue;
    seen.add(space.id);
    if (isExternalDriveSpace(space)) {
      external.push({ ...driveAreaRefOf(space), groupLabel: externalGroupLabel });
      continue;
    }
    own.push(driveAreaRefOf(space));
    if (externalGroupAfter && space.displayGroup && externalGroupAfter.includes(space.displayGroup)) insertAt = own.length;
  }
  if (!externalGroupAfter || insertAt < 0) return [...own, ...external];
  return [...own.slice(0, insertAt), ...external, ...own.slice(insertAt)];
};

/** Our spaces and the connected drives as one list (ours first); a space both lists name is kept once. */
export const mergeDriveSpaceItems = (
  ownSpaces: readonly DriveSpaceListItem[],
  externalSpaces: readonly DriveExternalSpaceListItem[] | undefined
): DriveSpaceListItem[] => {
  const merged: DriveSpaceListItem[] = [];
  const seen = new Set<number>();
  for (const space of [...ownSpaces, ...(externalSpaces ?? [])]) {
    if (seen.has(space.id)) continue;
    seen.add(space.id);
    merged.push(space);
  }
  return merged;
};

/**
 * A link to the provider as a page may carry it: an `https://` address, else `null` (a link is data of the provider;
 * no other scheme ever becomes an `href`).
 */
export const safeExternalLinkOf = (link: string | null | undefined): string | null => {
  const address = (link ?? '').trim();
  return /^https:\/\/[^\s]+$/i.test(address) ? address : null;
};

/** A native document of the provider (a Google Doc, Sheet, Slides, …): no bytes of its own, opened at the provider. */
export const isNativeExternalDocument = (externalKind: DriveExternalKind | null | undefined): boolean =>
  externalKind === 'GOOGLE_DOC' || externalKind === 'GOOGLE_SHEET' || externalKind === 'GOOGLE_SLIDES' || externalKind === 'GOOGLE_OTHER';

/** A native document the server can show and copy (as PDF, Markdown or CSV); `GOOGLE_OTHER` has no view. */
export const hasExternalDocumentView = (externalKind: DriveExternalKind | null | undefined): boolean => externalKind !== 'GOOGLE_OTHER' && externalKind !== 'FOLDER';

const externalFamilyOf = (item: DriveExternalItem): FileFamily => {
  if (item.family && (FILE_FAMILIES as readonly string[]).includes(item.family)) return item.family as FileFamily;
  return driveFamilyOf({ family: null, extension: item.extension, contentType: item.contentType, name: item.name });
};

/**
 * A file of a connected drive as a `FileView`. It is reported as released (`CLEAN`): its bytes pass the intake when
 * they are fetched, so previews and copy targets are offered. A native document has no extension (its name is the
 * provider's title) and its content version is the provider's revision.
 */
export const externalDriveFileViewOf = (item: DriveExternalItem, rootNodeId: number | null | undefined): FileView => {
  const isNative = isNativeExternalDocument(item.externalKind);
  const view = driveFileViewOf({ ...item, family: null } as DriveNodeListItem, rootNodeId);
  return {
    ...view,
    extension: isNative ? '' : view.extension,
    family: externalFamilyOf(item),
    // the provider names the last change only: cards and the date column draw `createdAt`
    createdAt: view.updatedAt ?? view.createdAt,
    scanStatus: 'CLEAN',
    hasPendingVersion: false,
    newestVersionStatus: null,
    hasWorkingCopyChanges: false,
    contentVersion: item.revision ?? null,
    // a native document has no bytes of its own: no size, never "0 B"
    ...(isNative ? { hasNoSize: true } : {}),
    ...(item.agentPath ? { agentPath: item.agentPath } : {}),
    // the provider keeps name, description and facts: the drawer shows them read only
    detailsReadOnly: true,
    typeLabel: externalDriveNativeTypeNameOf(item.externalKind),
    // the card's date line names who changed the file last at the provider ("today 09:12 · Jana")
    uploadedBy: (item.modifiedByName ?? '').trim() || null,
    uploadedOnBehalfOf: null,
  };
};

/** The files of a list answer of a connected drive (folders are drawn from the folder list). */
export const externalDriveFileItemsOf = (items: readonly DriveExternalItem[] | undefined): DriveExternalItem[] => (items ?? []).filter(item => item.nodeType === 'FILE');

/** The folders of a connected drive as the tree reads them: the root itself is left out, its children hang at `null`. */
export const externalDriveFolderViewsOf = (items: readonly DriveExternalItem[], rootNodeId: number | null | undefined): FolderView[] =>
  driveFolderViewsOf(
    items.map(item => ({ ...item, createdAt: item.updatedAt ?? item.createdAt ?? null })) as readonly DriveNodeListItem[],
    rootNodeId
  );

/** What the writes and the copy targets need of a listed item and the views do not carry. */
export interface ExternalDriveItemFact {
  parentNodeId: number | null;
  name: string;
  isFolder: boolean;
  externalKind: DriveExternalKind;
  webViewLink: string | null;
  canEdit: boolean;
  canTrash: boolean;
  /** The item lies in a place set to read only, or is one (`isPlaceReadOnly`). */
  isPlaceReadOnly: boolean;
  revision: string | null;
}

export const externalDriveItemFactOf = (item: DriveExternalItem): ExternalDriveItemFact => ({
  parentNodeId: item.parentNodeId ?? null,
  name: item.name,
  isFolder: item.nodeType === 'FOLDER',
  externalKind: item.externalKind,
  webViewLink: item.webViewLink ?? null,
  canEdit: item.canEdit === true,
  canTrash: item.canTrash === true,
  isPlaceReadOnly: item.isPlaceReadOnly === true,
  revision: item.revision ?? null,
});

/** Remembers the facts of listed items, by mirror item id. */
export const rememberExternalDriveItems = (itemFacts: Map<number, ExternalDriveItemFact>, items: readonly DriveExternalItem[]): void => {
  for (const item of items) itemFacts.set(item.id, externalDriveItemFactOf(item));
};

/**
 * A connected drive as the file manager's area facts: the largest upload, no quota (the space's numbers count our
 * cached copies only, never the provider's storage) and no trash of ours.
 */
export const externalDriveAreaViewOf = (space: DriveExternalSpaceListItem): FileAreaView => ({
  areaKey: space.id,
  isEnabled: true,
  quotaBytes: null,
  usedBytes: null,
  maxFileSizeBytes: space.quota?.maxFileSizeBytes > 0 ? space.quota.maxFileSizeBytes : null,
  trashRetentionDays: null,
});

/** The `children` request of a folder of a connected drive (`'root'`, `null` or the root's own id: the root). */
export const externalDriveChildrenArgOf = (
  driveSpaceId: number,
  folderId: FileItemId | 'root' | null | undefined,
  rootNodeId: number | null | undefined,
  cursor: string | null = null
): DriveExternalChildrenArg => {
  const parentItemId = folderId === 'root' || folderId === null || folderId === undefined ? null : Number(folderId);
  return {
    driveSpaceId,
    ...(parentItemId === null || parentItemId === rootNodeId ? {} : { parentItemId }),
    ...(cursor === null ? {} : { cursor }),
    limit: EXTERNAL_DRIVE_CHILDREN_PAGE_SIZE,
  };
};

/**
 * Whether listed items name folders the folder list does not hold yet (a folder appears there once its parent was
 * listed or it was a search hit): a folder of the answer, or the folder a hit lies in. The folder list is then read again.
 */
export const externalItemsNameUnknownFolders = (
  items: readonly DriveExternalItem[],
  folderItems: readonly DriveExternalItem[],
  rootNodeId: number | null | undefined
): boolean => {
  const known = new Map<number, DriveExternalItem>();
  for (const folder of folderItems) known.set(folder.id, folder);
  for (const item of items) {
    if (item.nodeType === 'FOLDER') {
      const folder = known.get(item.id);
      if (!folder || folder.name !== item.name || (folder.parentNodeId ?? null) !== (item.parentNodeId ?? null)) return true;
    }
    const parentNodeId = item.parentNodeId ?? null;
    if (parentNodeId !== null && parentNodeId !== rootNodeId && !known.has(parentNodeId)) return true;
  }
  return false;
};

// ─── What the banner says ──────────────────────────────────────────────────────────────────────────────────────────

/** What the viewer may do in a connected drive, as the banner's chip names it. */
export type ExternalDriveRights = 'READ' | 'WRITE' | 'WRITE_AND_TRASH';

const WRITE_LEVELS: readonly DriveExternalFilesLevel[] = ['WRITE_WITH_APPROVAL', 'DELETE_WITH_APPROVAL', 'SEND_WITH_APPROVAL', 'SEND_BY_RULE'];
const TRASH_LEVELS: readonly DriveExternalFilesLevel[] = ['DELETE_WITH_APPROVAL', 'SEND_WITH_APPROVAL', 'SEND_BY_RULE'];

/**
 * The rights of the chip, and of the writes the screen offers. A usable connection: what the server answers
 * (`canWrite`, `canTrash`), never above the level it reports (`level`: `READ` in a place set to read only). A
 * connection that is expired or paused answers both as false; the chip then names what the release grants (`level`),
 * and the banner's notice says why nothing works right now.
 */
export const externalDriveRightsOf = (external: Pick<DriveExternalSpaceFacts, 'level' | 'canWrite' | 'canTrash' | 'status'>): ExternalDriveRights => {
  const isConnected = external.status === 'CONNECTED';
  const canWrite = WRITE_LEVELS.includes(external.level) && (!isConnected || external.canWrite === true);
  const canTrash = TRASH_LEVELS.includes(external.level) && (!isConnected || external.canTrash === true);
  if (!canWrite) return 'READ';
  return canTrash ? 'WRITE_AND_TRASH' : 'WRITE';
};

/** The chip's texts (translate with the context `external-drive-rights`). */
export const EXTERNAL_DRIVE_RIGHTS_LABELS: Readonly<Record<ExternalDriveRights, string>> = {
  READ: m('Read only', { context: 'external-drive-rights' }),
  WRITE: m('Write', { context: 'external-drive-rights' }),
  WRITE_AND_TRASH: m('Write and delete', { context: 'external-drive-rights' }),
};

/** The chip's tone: reading is neutral, writing informs, deleting warns. */
export const EXTERNAL_DRIVE_RIGHTS_TONES = { READ: 'neutral', WRITE: 'info', WRITE_AND_TRASH: 'warning' } as const satisfies Readonly<Record<ExternalDriveRights, string>>;

/** What the viewer may write in a connected drive by the level the server reports: the screen hides every other write. */
export const externalDriveSpaceRightsOf = (external: Pick<DriveExternalSpaceFacts, 'level' | 'canWrite' | 'canTrash' | 'status'>): { canWrite: boolean; canTrash: boolean } => {
  const rights = externalDriveRightsOf(external);
  return { canWrite: rights !== 'READ', canTrash: rights === 'WRITE_AND_TRASH' };
};

/** The notice above a connected drive the viewer may only read: a place set to read only names its owner's choice. */
export const externalDriveReadOnlyNoticeOf = (external: Pick<DriveExternalSpaceFacts, 'isPlaceReadOnly'>): string =>
  external.isPlaceReadOnly === true
    ? m('The owner of the connection set this place to read only: its files can be opened, but not changed.')
    : m('You may read this space, but not change it.');

/** The notice of a connection that cannot be used (`null`: it is connected). */
export const externalDriveStatusNoticeOf = (status: string | null | undefined): string | null => {
  if (status === 'CONNECTED') return null;
  if (status === 'EXPIRED') return m('The connection has expired. Reconnect it in the connection settings.');
  if (status === 'GRANT_REVOKED') return m('Access to the connection was revoked at the provider. Reconnect it in the connection settings.');
  if (status === 'PAUSED') return m('The connection is paused. Reconnect it in the connection settings.');
  return m('The connection cannot be used right now. Check it in the connection settings.');
};

/** The root of a connected drive as a text with `%name%`: a shared drive or a folder. */
export const externalDriveRootTextOf = (rootKind: string | null | undefined): string =>
  rootKind === 'SHARED_DRIVE'
    ? m('Shared drive “%name%”')
    : rootKind === 'MY_DRIVE'
      ? m('My Drive “%name%”')
      : rootKind === 'SHARED_FOLDER'
        ? m('Shared folder “%name%”')
        : m('Folder “%name%”');

/** Who sees the connection, as a text (`%name%` = the owner) and whether it needs the owner's name; `null`: not said. */
export const externalDriveVisibilityTextOf = (external: Pick<DriveExternalSpaceFacts, 'visibility' | 'ownerLabel'>): { text: string; ownerName: string | null } | null => {
  if (external.visibility === 'AGENT_SPACE') return { text: m('For everyone in the space'), ownerName: null };
  if (external.visibility !== 'OWNER_ONLY') return null;
  const ownerName = (external.ownerLabel ?? '').trim();
  return ownerName === '' ? { text: m('Only for the owner of the connection'), ownerName: null } : { text: m('Only for %name%'), ownerName };
};

/** The server's document types per file family of the manager's filter (a native document counts with its family). */
export const EXTERNAL_DRIVE_TYPES_BY_FAMILY: Readonly<Partial<Record<FileFamily, readonly string[]>>> = {
  PDF: ['PDF'],
  DOCUMENT: ['DOCUMENT', 'GOOGLE_DOC'],
  SPREADSHEET: ['SPREADSHEET', 'GOOGLE_SHEET'],
  PRESENTATION: ['PRESENTATION', 'GOOGLE_SLIDES'],
  TEXT: ['TEXT'],
  IMAGE: ['IMAGE'],
};

/** Whether a list query of the manager asks the provider's search (words, a family or a created range). */
export const isExternalDriveSearch = (query: FileListQuery | null | undefined): boolean =>
  (query?.q?.trim() ?? '') !== '' || query?.family !== undefined || query?.createdFrom !== undefined || query?.createdTo !== undefined;

/**
 * The search request of a list query: the words, the family as document types, the created range, the open folder
 * (below it; the root = the whole space). A family the provider has no type for answers no type filter.
 */
export const externalDriveSearchArgOf = (
  query: FileListQuery,
  driveSpaceId: number,
  rootNodeId: number | null | undefined,
  continuation: string | null,
  limit: number
): DriveExternalSearchArg => {
  const types = query.family ? EXTERNAL_DRIVE_TYPES_BY_FAMILY[query.family] : undefined;
  const folderItemId = query.folderId !== undefined && query.folderId !== 'root' ? Number(query.folderId) : null;
  return {
    driveSpaceId,
    query: query.q?.trim() ?? '',
    limit,
    ...(continuation === null ? {} : { continuation }),
    ...(types ? { types: types.join(',') } : {}),
    ...(query.createdFrom ? { createdFrom: query.createdFrom } : {}),
    ...(query.createdTo ? { createdTo: query.createdTo } : {}),
    ...(folderItemId !== null && Number.isInteger(folderItemId) && folderItemId > 0 && folderItemId !== rootNodeId ? { inFolderId: folderItemId } : {}),
  };
};

// ─── What the details drawer says about a file of a connected drive ───────────────────────────────────────────────

/** The provider's name of a native document type (product names, never translated); `null` for a plain file. */
export const externalDriveNativeTypeNameOf = (externalKind: DriveExternalKind | null | undefined): string | null => {
  if (externalKind === 'GOOGLE_DOC') return 'Google Docs';
  if (externalKind === 'GOOGLE_SHEET') return 'Google Sheets';
  if (externalKind === 'GOOGLE_SLIDES') return 'Google Slides';
  if (externalKind === 'GOOGLE_OTHER') return 'Google';
  return null;
};

/** What the reader may do with a file of a connected drive, as the drawer's "Your access" says it (translate it). */
export const EXTERNAL_DRIVE_ACCESS_NOTES: Readonly<Record<ExternalDriveRights, string>> = {
  READ: m('The level of the connection: you may read and copy this file.'),
  WRITE: m('The level of the connection: you may change this file; deleting is not released.'),
  WRITE_AND_TRASH: m('The level of the connection. Deleting moves the file into the trash of %provider%.'),
};

/** The facts of the drawer's "Origin" card and the reader's access, for `FileView` (pure: the texts come translated). */
export interface ExternalDriveFileDetailsContext {
  translate: (text: string, options?: { context?: string; replacements?: Record<string, string | number> }) => string;
  formatDateTime: (value: string | null | undefined) => string;
}

/**
 * The origin of a file of a connected drive: provider, address, connection (with who sees it), the place, the folder
 * path, the type (a native document: shown and downloaded as PDF), the last change and who made it; a link to the
 * file at the provider; the reader's access (the connection's level) and the path the agent reads it under.
 */
export const externalDriveFileDetailsOf = (
  item: DriveExternalItem,
  space: DriveExternalSpaceListItem | undefined,
  path: string | null | undefined,
  { translate, formatDateTime }: ExternalDriveFileDetailsContext
): Pick<FileView, 'origin' | 'accessLabel' | 'accessTone' | 'accessNote' | 'agentPath' | 'locationLabel'> => {
  if (!space) return item.agentPath ? { agentPath: item.agentPath } : {};
  const external = space.external;
  const provider = externalDriveProviderNameOf(external.provider);
  const facts: FileOriginFact[] = [{ id: 'provider', label: translate(m('Provider', { context: 'file-origin' }), { context: 'file-origin' }), value: provider }];
  const accountLabel = (external.accountLabel ?? '').trim();
  if (accountLabel !== '') facts.push({ id: 'account', label: translate(m('Account', { context: 'file-origin' }), { context: 'file-origin' }), value: accountLabel });
  const visibility = externalDriveVisibilityTextOf(external);
  facts.push({
    id: 'connection',
    label: translate(m('Connection', { context: 'file-origin' }), { context: 'file-origin' }),
    value: external.connectionName,
    ...(visibility ? { hint: visibility.ownerName === null ? translate(visibility.text) : translate(visibility.text, { replacements: { name: visibility.ownerName } }) } : {}),
  });
  facts.push({
    id: 'place',
    label: translate(m('Place', { context: 'file-origin' }), { context: 'file-origin' }),
    value: translate(externalDriveRootTextOf(external.rootKind), { replacements: { name: external.rootName } }),
  });
  const folders = (path ?? '').split('/').filter(segment => segment !== '').slice(0, -1);
  // the path below the place, starting at its root (`Marketing / Campaigns 2027`); also the drawer's subtitle
  const locationLabel = [external.rootName || space.displayName, ...folders].join(' / ');
  facts.push({
    id: 'path',
    label: translate(m('Path', { context: 'file-origin' }), { context: 'file-origin' }),
    value: locationLabel,
  });
  const nativeType = externalDriveNativeTypeNameOf(item.externalKind);
  if (nativeType !== null) {
    facts.push({
      id: 'type',
      label: translate(m('Type', { context: 'file-origin' }), { context: 'file-origin' }),
      value: nativeType,
      ...(hasExternalDocumentView(item.externalKind) ? { hint: translate(m('Shown and downloaded as PDF')) } : {}),
    });
  }
  const changedAt = item.updatedAt ?? item.createdAt ?? null;
  if (changedAt) {
    const by = (item.modifiedByName ?? '').trim();
    facts.push({
      id: 'changed',
      label: translate(m('Changed', { context: 'file-origin' }), { context: 'file-origin' }),
      value: by === '' ? formatDateTime(changedAt) : translate(m('%date% by %name%'), { replacements: { date: formatDateTime(changedAt), name: by } }),
    });
  }
  const link = safeExternalLinkOf(item.webViewLink);
  const rights = externalDriveRightsOf(external);
  return {
    origin: {
      facts,
      ...(link ? { links: [{ label: translate(m('Open in %provider%'), { replacements: { provider } }), href: link }] } : {}),
      note: translate(m('Versions and history of this file are kept by %provider%. Copies in our spaces have their own versions.'), { replacements: { provider } }),
    },
    accessLabel: translate(EXTERNAL_DRIVE_RIGHTS_LABELS[rights], { context: 'external-drive-rights' }),
    accessTone: rights === 'WRITE_AND_TRASH' ? 'warning' : rights === 'WRITE' ? 'info' : 'neutral',
    accessNote: translate(EXTERNAL_DRIVE_ACCESS_NOTES[rights], { replacements: { provider } }),
    locationLabel,
    ...(item.agentPath ? { agentPath: item.agentPath } : {}),
  };
};
