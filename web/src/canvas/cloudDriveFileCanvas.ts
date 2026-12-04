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
  });
  return kind === 'none' ? null : reference;
};

/** The canvas that shows one drive folder beside the chat (a small file manager). Append-only: stored pointers name it. */
export const CLOUD_DRIVE_FOLDER_CANVAS_ID = 'cloudDriveFolder';

/** The wire name of the folder widget (`DriveFolderConversationWidget::WIDGET_TYPE`). */
export const DRIVE_FOLDER_WIDGET_NAME = 'DriveFolder' as const;

/** The reference the folder canvas opens for one `DriveFiles` entry: a folder of the drive; everything else `null`. */
export const cloudDriveFolderCanvasReferenceOf = (card: Pick<DriveFileCard, 'reference' | 'isFolder'>): string | null => {
  const reference = card.reference.trim();
  return card.isFolder === true && nodeIdOfDriveReference(reference) !== null ? reference : null;
};

/** What a `DriveFolder` block says: the folder (a node of the drive) and the texts of its card. */
export interface DriveFolderWidgetFields {
  /** `drive/<nodeId>` of the folder (a space's root folder is a node too). */
  reference: string;
  driveNodeId: number;
  /** The card's headline: the agent's title, else the folder's name. */
  title: string;
  /** The space and the folder's path in it, for the card's second line; `null` when the block carries none. */
  location: string | null;
}

const MAX_FOLDER_TEXT_LENGTH = 200;

const textOf = (value: unknown): string => (typeof value === 'string' ? value.trim().slice(0, MAX_FOLDER_TEXT_LENGTH) : '');

/**
 * Reads a `DriveFolder` block (JSON fields `driveNodeId`, `name`, `title`, `path`, `spaceTitle`). Text of a model:
 * anything that is no object with a positive node id answers `null`, and every text is cut.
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
  const driveNodeId = Number(record.driveNodeId);
  if (!Number.isSafeInteger(driveNodeId) || driveNodeId <= 0) return null;
  const path = textOf(record.path);
  const spaceTitle = textOf(record.spaceTitle);
  const name = textOf(record.name) || path.split('/').filter(Boolean).pop() || spaceTitle;
  const location = [spaceTitle, path === '/' ? '' : path].filter(Boolean).join(' · ');
  return {
    reference: `drive/${driveNodeId}`,
    driveNodeId,
    title: textOf(record.title) || name,
    location: location === '' ? null : location,
  };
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
