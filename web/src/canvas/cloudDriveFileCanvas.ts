// The file and folder canvases of the cloud drive, the pure part: which `DriveFiles` entry opens which canvas, which
// node a reference names, what a `DriveFolder` or `DriveLocation` block says. No React and no runtime import of `@mgamadeus/ddd-agents` (the body is `CloudDriveFileCanvasBody.tsx`, the
// registration `registerCloudDriveCanvases.ts`), so the tests run without a DOM.
import type { DriveFileCard } from '@mgamadeus/ddd-agents';
import { extensionOf, fileFamilyOfContentType, fileFamilyOfExtension, filePreviewKind } from '@mgamadeus/ddd-admin-ui/files';
import { buildDriveScreenHref, nodeIdOfDriveReference } from '../agents/driveScreenHref.ts';

/** The canvas that shows one drive file beside the chat. Append-only: stored canvas pointers name it. */
export const CLOUD_DRIVE_FILE_CANVAS_ID = 'cloudDriveFile';

/** The store name of the cloud drive in a `DriveFiles` block (`CloudDriveAgentDriveStoreService::STORE_NAME`). */
export const CLOUD_DRIVE_STORE_NAME = 'clouddrive';

/**
 * The reference the file canvas opens for one `DriveFiles` entry: a file the viewer of
 * `@mgamadeus/ddd-admin-ui/files` previews (a picture, a PDF, Markdown, source code, text, CSV, video, sound). A
 * folder, a file without a preview (an office file the server neither renders nor pictures, an archive) and a
 * reference of another shape answer `null`: they keep the tab, the PDF twin and the download. An office file the
 * server renders as a PDF (`hasPdfRendition`) opens, and an SVG the server shows as its sanitised picture
 * (`hasSanitizedImage`).
 */
export const cloudDriveFileCanvasReferenceOf = (
  card: Pick<DriveFileCard, 'reference' | 'name' | 'isFolder' | 'contentType' | 'thumbnailUrl'> & {
    /** The service's large picture of a picture (ddd-agents cards with `previewUrl`). */
    previewUrl?: string | null;
    hasPdfRendition?: boolean | null;
    hasSanitizedImage?: boolean | null;
  }
): string | null => {
  const reference = card.reference.trim();
  if (card.isFolder || nodeIdOfDriveReference(reference) === null) return null;
  const extension = extensionOf(card.name ?? '');
  const familyOfExtension = fileFamilyOfExtension(extension);
  const family = familyOfExtension === 'OTHER' ? (fileFamilyOfContentType(card.contentType) ?? 'OTHER') : familyOfExtension;
  const kind = filePreviewKind({
    family,
    extension,
    thumbnailUrl: card.thumbnailUrl ?? null,
    hasPdfRendition: card.hasPdfRendition === true,
    hasSanitizedImage: card.hasSanitizedImage === true,
    // the service's large picture stands in for a picture the browser cannot show (@mgamadeus/ddd-admin-ui with previewUrl)
    ...(card.previewUrl ? { previewUrl: card.previewUrl } : {}),
  });
  return kind === 'none' ? null : reference;
};

/** The canvas that shows one drive folder beside the chat (a small file manager). Append-only: stored pointers name it. */
export const CLOUD_DRIVE_FOLDER_CANVAS_ID = 'cloudDriveFolder';

/** The wire name of the folder widget (`DriveFolderConversationWidget::WIDGET_TYPE`). */
export const DRIVE_FOLDER_WIDGET_NAME = 'DriveFolder' as const;

/** The reference the folder canvas opens for one `DriveFiles` entry: a folder of the drive; everything else `null`. */
/**
 * Where a file canvas opens a file (a search hit's place: ddd-agents' `DriveFileCard.openAtLocation`): a page, a slide,
 * a sheet or a line, 1-based. The viewer of `@mgamadeus/ddd-admin-ui/files` ≥ 0.22.0 (`FileViewer` `openAt`) opens a PDF
 * at the page, a presentation's rendition at the slide and a text at the line; anything else opens at the start.
 */
export interface CloudDriveFileLocation {
  kind: 'page' | 'slide' | 'sheet' | 'line';
  number: number;
}

const FILE_LOCATION_KINDS: readonly CloudDriveFileLocation['kind'][] = ['page', 'slide', 'sheet', 'line'];

/** The segments a location adds to a file's canvas reference: `drive/812` → `drive/812/at/page-3`. */
const FILE_LOCATION_SUFFIX_PATTERN = /^(.+)\/at\/(page|slide|sheet|line)-(\d{1,9})$/;

/** A location of a card (`openAtLocation`, unknown to an older ddd-agents): the valid shape only, else null. */
export const cloudDriveFileLocationOf = (value: unknown): CloudDriveFileLocation | null => {
  if (value === null || typeof value !== 'object') return null;
  const { kind, number } = value as { kind?: unknown; number?: unknown };
  return typeof kind === 'string' && (FILE_LOCATION_KINDS as readonly string[]).includes(kind) && typeof number === 'number' && Number.isSafeInteger(number) && number > 0
    ? { kind: kind as CloudDriveFileLocation['kind'], number }
    : null;
};

/**
 * The file canvas reference with the place to open at (`drive/812/at/page-3`): one canvas per file and place, so a
 * second hit in another page of the same file opens there. Without a location the reference itself.
 */
export const cloudDriveFileCanvasReferenceAt = (reference: string, location: CloudDriveFileLocation | null): string =>
  location === null ? reference : `${reference}/at/${location.kind}-${location.number}`;

/** A file canvas reference split into the file's reference and the place to open at (none: `location` null). */
export const splitCloudDriveFileCanvasReference = (
  reference: string | null | undefined
): { reference: string | null; location: CloudDriveFileLocation | null } => {
  if (reference === null || reference === undefined) return { reference: null, location: null };
  const match = FILE_LOCATION_SUFFIX_PATTERN.exec(reference.trim());
  if (match === null) return { reference: reference.trim(), location: null };
  return { reference: match[1], location: cloudDriveFileLocationOf({ kind: match[2], number: Number(match[3]) }) };
};

export const cloudDriveFolderCanvasReferenceOf = (card: Pick<DriveFileCard, 'reference' | 'isFolder'>): string | null => {
  const reference = card.reference.trim();
  return card.isFolder === true && nodeIdOfDriveReference(reference) !== null ? reference : null;
};

/** One file of a `DriveFolder` card's thumbnail row (pictures first, at most four). */
export interface DriveFolderWidgetThumbnail {
  /** `drive/<nodeId>` (its picture is read under the viewer's rights) or `external/<itemId>` (drawn as its type). */
  reference: string;
  name: string;
  contentType: string | null;
  /** A released picture of our drive whose thumbnail may be asked for. */
  isPicture: boolean;
}

/**
 * The facts of a `DriveFolder` card, read once when the tool built the block from the folder's first listing page
 * (ddd-clouddrive ≥ 0.16.0); `null` for a block written before.
 */
export interface DriveFolderWidgetFacts {
  fileCount: number;
  folderCount: number;
  /** The sizes of those files added up; `null` when the block carries none. */
  filesSizeBytes: number | null;
  /** The folder holds more than its first page: the counts are a lower bound. */
  hasMoreEntries: boolean;
  /** At most four files, pictures first. */
  thumbnails: DriveFolderWidgetThumbnail[];
}

/** What a `DriveFolder` block says: the folder (a node of the drive or an item of a connected drive) and the texts of its card. */
export interface DriveFolderWidgetFields {
  /** `drive/<nodeId>` of a folder of our drive (a space's root folder is a node too), or `external/<itemId>` of a connected drive. */
  reference: string;
  /** The node of our drive; `null` for a folder of a connected drive. */
  driveNodeId: number | null;
  /** The item of a connected drive; `null` for our drive. */
  externalItemId: number | null;
  /** The folder's space (for a connected drive its space), `null` when the block carries none. */
  driveSpaceId: number | null;
  /** The card's headline: the agent's title, else the folder's name. */
  title: string;
  /** The space and the folder's path in it, for the card's second line; `null` when the block carries none. */
  location: string | null;
  /** The counts and the thumbnail row; `null` for a block without them (written before). */
  facts: DriveFolderWidgetFacts | null;
}

const MAX_FOLDER_TEXT_LENGTH = 200;

/** How many thumbnails a card shows at most (`DriveFolderConversationWidget::MAX_THUMBNAILS`). */
export const MAX_DRIVE_FOLDER_THUMBNAILS = 4;

const textOf = (value: unknown): string => (typeof value === 'string' ? value.trim().slice(0, MAX_FOLDER_TEXT_LENGTH) : '');

const folderIdOf = (value: unknown): number | null => {
  const id = typeof value === 'number' ? value : typeof value === 'string' && value.trim() !== '' ? Number(value) : Number.NaN;
  return Number.isSafeInteger(id) && id > 0 ? id : null;
};

const countOf = (value: unknown): number | null => (typeof value === 'number' && Number.isSafeInteger(value) && value >= 0 ? value : null);

const thumbnailsOf = (value: unknown): DriveFolderWidgetThumbnail[] => {
  if (!Array.isArray(value)) return [];
  const thumbnails: DriveFolderWidgetThumbnail[] = [];
  for (const entry of value) {
    if (entry === null || typeof entry !== 'object' || Array.isArray(entry)) continue;
    const record = entry as Record<string, unknown>;
    const reference = textOf(record.reference);
    if (!/^(drive|external)\/\d+$/.test(reference)) continue;
    const contentType = textOf(record.contentType);
    thumbnails.push({
      reference,
      name: textOf(record.name),
      contentType: contentType === '' ? null : contentType,
      // only a file of our drive has a picture the cards route answers
      isPicture: record.isPicture === true && reference.startsWith('drive/'),
    });
    if (thumbnails.length >= MAX_DRIVE_FOLDER_THUMBNAILS) break;
  }
  return thumbnails;
};

/**
 * Reads a `DriveFolder` block (JSON fields `driveNodeId` or `externalItemId` with `reference`, `driveSpaceId`, `name`,
 * `title`, `path`, `spaceTitle`, and the facts `fileCount`, `folderCount`, `filesSizeBytes`, `hasMoreEntries`,
 * `thumbnails`). Text of a model: anything that is no object naming a positive node or item id answers `null`, every
 * text is cut, a fact of the wrong shape is left out (a block without counts has no `facts`).
 */
export const parseDriveFolderWidgetPayload = (payload: string | null | undefined): DriveFolderWidgetFields | null => {
  let fields: unknown;
  try {
    fields = JSON.parse(payload ?? '');
  } catch {
    return null;
  }
  if (fields === null || typeof fields !== 'object' || Array.isArray(fields)) return null;
  const record = fields as Record<string, unknown>;
  // a numeric string names the node too, as before 0.16.0 (`Number(driveNodeId)`)
  const driveNodeId = folderIdOf(record.driveNodeId);
  const externalItemId = driveNodeId === null ? folderIdOf(record.externalItemId) : null;
  if (driveNodeId === null && externalItemId === null) return null;
  const path = textOf(record.path);
  const spaceTitle = textOf(record.spaceTitle);
  const name = textOf(record.name) || path.split('/').filter(Boolean).pop() || spaceTitle;
  const location = [spaceTitle, path === '/' ? '' : path].filter(Boolean).join(' · ');
  return {
    reference: driveNodeId !== null ? `drive/${driveNodeId}` : `external/${externalItemId}`,
    driveNodeId,
    externalItemId,
    driveSpaceId: typeof record.driveSpaceId === 'number' ? folderIdOf(record.driveSpaceId) : null,
    title: textOf(record.title) || name,
    location: location === '' ? null : location,
    facts: parseDriveFolderWidgetFacts(record),
  };
};

/**
 * Reads the facts of a `DriveFolder` card (`fileCount`, `folderCount`, `filesSizeBytes`, `hasMoreEntries`,
 * `thumbnails`) from a block's fields or from what a host's loader answered (`loadFolderFacts`): `null` without both
 * counts, a fact of the wrong shape is left out, at most {@see MAX_DRIVE_FOLDER_THUMBNAILS} thumbnails.
 */
export const parseDriveFolderWidgetFacts = (value: unknown): DriveFolderWidgetFacts | null => {
  if (value === null || typeof value !== 'object' || Array.isArray(value)) return null;
  const record = value as Record<string, unknown>;
  const fileCount = countOf(record.fileCount);
  const folderCount = countOf(record.folderCount);
  if (fileCount === null || folderCount === null) return null;
  return {
    fileCount,
    folderCount,
    filesSizeBytes: countOf(record.filesSizeBytes),
    hasMoreEntries: record.hasMoreEntries === true,
    thumbnails: thumbnailsOf(record.thumbnails),
  };
};

/**
 * The `+N` cell of a card's thumbnail row: the entries of the first page not shown as a thumbnail (folders included);
 * `null` when nothing is left. With `hasMoreEntries` the number is a lower bound (shown as `+N+`).
 */
export const hiddenDriveFolderEntryCountOf = (facts: DriveFolderWidgetFacts): number | null => {
  const hiddenEntryCount = facts.fileCount + facts.folderCount - facts.thumbnails.length;
  return hiddenEntryCount > 0 || facts.hasMoreEntries ? Math.max(hiddenEntryCount, 0) : null;
};

/** The item of a connected drive a canvas reference names (`external/412` → 412), or `null` for anything else. */
export const externalItemIdOfCanvasReference = (reference: string | null | undefined): number | null => {
  const match = reference === null || reference === undefined ? null : /^external\/(\d+)$/.exec(reference.trim());
  return match ? folderIdOf(match[1]) : null;
};

/** The wire name of the location widget (`DriveLocationConversationWidget::WIDGET_TYPE`). */
export const DRIVE_LOCATION_WIDGET_NAME = 'DriveLocation' as const;

/**
 * Every chat widget `registerCloudDriveCanvases()` registers, by wire name. The registration is keyed by this list (a
 * missing renderer is a type error) and a test holds it equal to `widgetTypes` of `composed-node-schema-part.json`.
 */
export const CLOUD_DRIVE_CHAT_WIDGET_NAMES = [DRIVE_FOLDER_WIDGET_NAME, DRIVE_LOCATION_WIDGET_NAME] as const;

/** The wire name of one chat widget of the drive. */
export type CloudDriveChatWidgetName = (typeof CLOUD_DRIVE_CHAT_WIDGET_NAMES)[number];

/** What a `DriveLocation` block says: a place in the drive screen (a space, a folder of it, a search) and its texts. */
export interface DriveLocationWidgetFields {
  driveSpaceId: number;
  /** The folder; `null` = the space's root. */
  driveNodeId: number | null;
  /** The folder's path in the space (`reports/2026`), cut for the card; `null` for the root. */
  path: string | null;
  /**
   * The folder's whole path as the drive screen's `path` value (`/reports/2026`, uncut); `null` for the root and for a
   * path the screen cannot take (control characters, longer than a link).
   */
  folderPath: string | null;
  /** The folder's name (the path's last segment); `null` for the root. */
  folderName: string | null;
  /** A search in the space, from the folder. */
  query: string | null;
  /** The agent's link text. */
  title: string | null;
  /** The host's deep link (`CloudDrive.settings.adminLinkTemplate`): a browser path or URL, checked before it is used. */
  adminLink: string | null;
}

/** The longest `adminLink` taken from a block; a longer one is no link of the template. */
const MAX_LOCATION_LINK_LENGTH = 2000;

/**
 * Control characters (C0 and DEL): a browser drops tab, line feed and carriage return from a URL before it parses it,
 * so `/\t/other.example/` would leave the app's origin. A link or path with one is not taken.
 */
const CONTROL_CHARACTER_PATTERN = /[\u0000-\u001f\u007f]/;

/** A positive id given as a number or as digits; `undefined` when absent, `null` when present but no such id. */
const positiveIdOf = (value: unknown): number | null | undefined => {
  if (value === undefined || value === null) return undefined;
  const id = typeof value === 'number' ? value : typeof value === 'string' && /^\d+$/.test(value.trim()) ? Number(value.trim()) : Number.NaN;
  return Number.isSafeInteger(id) && id > 0 ? id : null;
};

/**
 * Reads a `DriveLocation` block (JSON fields `driveSpaceId`, `driveNodeId`, `path`, `query`, `title`, `adminLink`).
 * Text of a model: no object, no positive space id, or a node id that is present but no positive id answers `null`
 * (a link must not land elsewhere than the card says); a text field of another type counts as absent, every text is
 * cut, unknown fields are ignored. An `adminLink` with a control character counts as absent (before the check of
 * `safeDriveFileOpenLink`, which does not reject them in every release of ddd-agents).
 */
export const parseDriveLocationWidgetPayload = (payload: string | null | undefined): DriveLocationWidgetFields | null => {
  let fields: unknown;
  try {
    fields = JSON.parse(payload ?? '');
  } catch {
    return null;
  }
  if (fields === null || typeof fields !== 'object' || Array.isArray(fields)) return null;
  const record = fields as Record<string, unknown>;
  const driveSpaceId = positiveIdOf(record.driveSpaceId);
  const driveNodeId = positiveIdOf(record.driveNodeId);
  if (driveSpaceId === undefined || driveSpaceId === null || driveNodeId === null) return null;
  const path = textOf(record.path).replace(/^\/+|\/+$/g, '');
  const wholePath = typeof record.path === 'string' ? record.path.trim().replace(/^\/+|\/+$/g, '') : '';
  const isWholePathUsable = wholePath !== '' && wholePath.length < MAX_LOCATION_LINK_LENGTH && !CONTROL_CHARACTER_PATTERN.test(wholePath);
  const rawAdminLink = typeof record.adminLink === 'string' ? record.adminLink : '';
  const adminLink = CONTROL_CHARACTER_PATTERN.test(rawAdminLink.trim()) ? '' : rawAdminLink.trim();
  return {
    driveSpaceId,
    driveNodeId: driveNodeId ?? null,
    path: path === '' ? null : path,
    folderPath: isWholePathUsable ? `/${wholePath}` : null,
    folderName: path.split('/').filter(Boolean).pop() ?? null,
    query: textOf(record.query) || null,
    title: textOf(record.title) || null,
    adminLink: adminLink === '' || adminLink.length > MAX_LOCATION_LINK_LENGTH ? null : adminLink,
  };
};

/**
 * Where the card of a `DriveLocation` block leads, before the caller's safety check (`safeDriveFileOpenLink`):
 *  - `document`: the host's `adminLink`, a path of the browser (with the app's base path, as the template is written)
 *    or a URL; it is followed as it is, never through the router's link (which would add the base path again),
 *  - `route`: the drive screen under `screenRoute` (a route without the base path, for the router's link) with the
 *    space, the folder as the screen's `path` (its whole path: the screen opens that folder; the node only when the
 *    block has no usable path) and the search. A folder is never put into `file` (that opens a file drawer).
 * A search always takes the route: the template carries no search, its link would open the folder without it. `null`
 * when no link says what the card says (a search without a `screenRoute`, no link at all).
 */
export const driveLocationLinkOf = (
  location: DriveLocationWidgetFields,
  screenRoute: string | null,
): { kind: 'document' | 'route'; href: string } | null => {
  if (location.query === null && location.adminLink !== null) return { kind: 'document', href: location.adminLink };
  if (screenRoute === null) return null;
  return {
    kind: 'route',
    href: buildDriveScreenHref(
      {
        space: location.driveSpaceId,
        path: location.folderPath,
        node: location.folderPath === null ? location.driveNodeId : null,
        search: location.query,
      },
      screenRoute
    ),
  };
};

/**
 * The drive node a reference names (`drive/812` → 812), or `null` for anything else (no reference, another shape, an
 * id that is no positive integer). The id only says what to ask for: the server answers the node under the viewer's
 * rights.
 */
export const driveNodeIdOfCanvasReference = (reference: string | null | undefined): number | null => {
  const nodeId = reference === null || reference === undefined ? null : nodeIdOfDriveReference(reference);
  const driveNodeId = nodeId === null ? Number.NaN : Number(nodeId);
  return Number.isSafeInteger(driveNodeId) && driveNodeId > 0 ? driveNodeId : null;
};

/**
 * The narrowest row (px) of the canvas pane's close button that takes the file viewer's head beside the button: below
 * it the head wraps into several lines and the button would stretch over them (a phone's overlay, a pane pulled narrow).
 */
export const CANVAS_TITLE_ROW_MIN_WIDTH_PX = 640;

/**
 * The title slot to portal the viewer's head into: only while the row is measured and wide enough, else none. The card
 * head (`headerVariant: 'title'`) never wraps (its name truncates), so any measured row takes it.
 */
export const titleSlotForRowWidth = <TSlot>(
  titleSlot: TSlot | null,
  rowWidth: number | null,
  headerVariant: 'row' | 'title' = 'row',
): TSlot | null =>
  titleSlot !== null && rowWidth !== null && (headerVariant === 'title' || rowWidth >= CANVAS_TITLE_ROW_MIN_WIDTH_PX) ? titleSlot : null;

/**
 * The short name a drive canvas reports for a host's tab or head (`useCanvasLabel`): the node's name once the node the
 * pointer names is loaded and of the expected kind, else none (still loading, gone, or the other kind).
 */
export const canvasLabelOfDriveNode = (
  item: { id: number; nodeType: string; name?: string | null } | null,
  driveNodeId: number | null,
  nodeType: 'FILE' | 'FOLDER',
): string | null => {
  if (item === null || driveNodeId === null || item.id !== driveNodeId || item.nodeType !== nodeType) return null;
  const name = item.name?.trim() ?? '';
  return name === '' ? null : name;
};

/**
 * Where a file lies, for the eyebrow of the file canvas' head ("File · My files › reports"): the space's name, then
 * the folder the file sits in, unless that is the space's root folder. `null` while the space's name is unknown (no
 * eyebrow rather than a half one).
 */
export const fileLocationOfDriveNode = ({
  spaceName,
  folderName,
}: {
  spaceName: string | null | undefined;
  folderName: string | null | undefined;
}): string | null => {
  const space = spaceName?.trim() ?? '';
  if (space === '') return null;
  const folder = folderName?.trim() ?? '';
  return folder === '' ? space : `${space} › ${folder}`;
};
