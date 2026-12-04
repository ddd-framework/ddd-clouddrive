// The deep link of the drive screen by node id (`?node=<id>`), the pure part: what the address says once the node is
// known, and while when the screen still waits for it. No React, so the tests run without a DOM.
import { driveFolderIdOf } from './driveFileMapping.ts';

/** What the screen writes for a resolved deep link: the list's address (space, folder, `node` removed) and the drawer's file. */
export interface DriveDeepLinkWrites {
  /** `space` and `path` (the folder's id, `null` for the space's root) of the list, `node` removed — in one write. */
  list: { node: null; space: string; path: string | null };
  /** The file the details drawer opens; `null` for a folder (a folder never opens the drawer). */
  file: string | null;
}

/**
 * The address of a resolved node: a folder opens as the open folder (its own id, the root as no folder) without a file
 * drawer; a file opens its folder and the drawer.
 */
export const driveDeepLinkWritesOf = (
  driveNode: { id: number; driveSpaceId: number; nodeType: string; parentNodeId?: number | null },
  rootNodeId: number | null | undefined,
): DriveDeepLinkWrites => {
  const isFolder = driveNode.nodeType === 'FOLDER';
  const folderId = isFolder ? driveFolderIdOf(driveNode.id, rootNodeId) : driveFolderIdOf(driveNode.parentNodeId ?? null, rootNodeId);
  return {
    list: { node: null, space: String(driveNode.driveSpaceId), path: folderId === null ? null : String(folderId) },
    file: isFolder ? null : String(driveNode.id),
  };
};

/**
 * Whether the screen still waits for a deep link: the node is not resolved yet, or it is but the address still names
 * it (`node` and the place go out in one write; until the address carries that write, no file manager is drawn and no
 * other effect writes a space or folder — the router's write lands a tick later, and a manager drawn in between
 * would start in the root and keep it).
 */
export const isDriveDeepLinkPending = (deepLinkNodeId: number | undefined, appliedNodeId: number | null, urlNodeId: number | null): boolean =>
  deepLinkNodeId !== undefined && (appliedNodeId !== deepLinkNodeId || urlNodeId === deepLinkNodeId);
