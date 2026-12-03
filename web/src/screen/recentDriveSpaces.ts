// The spaces a reader opened last (the browser remembers them) and the space the drive screen opens when the address
// names none (the last one used, else the host's start group, else the first pinned
// space; no overview). Pure: the screen reads and writes the storage.
import type { DriveSpaceListItem } from '../types.ts';

/** How many opened spaces are remembered. */
export const RECENT_DRIVE_SPACES_LIMIT = 12;

/** The storage id of the list (`AdminUiProvider storageKey('file-manager', …)`). */
export const RECENT_DRIVE_SPACES_STORAGE_ID = 'cloud-drive.recent-spaces';

/** The stored list (a JSON array of space ids, most recent first); anything else is an empty list. */
export const parseRecentDriveSpaceIds = (stored: string | null | undefined): number[] => {
  if (!stored) return [];
  let parsed: unknown;
  try {
    parsed = JSON.parse(stored);
  } catch {
    return [];
  }
  if (!Array.isArray(parsed)) return [];
  const ids: number[] = [];
  for (const value of parsed) if (typeof value === 'number' && Number.isInteger(value) && value > 0 && !ids.includes(value)) ids.push(value);
  return ids.slice(0, RECENT_DRIVE_SPACES_LIMIT);
};

/** The list after opening `spaceId`: it leads, a former entry of it is dropped, the oldest fall off. */
export const withRecentDriveSpace = (recentIds: readonly number[], spaceId: number, limit = RECENT_DRIVE_SPACES_LIMIT): number[] =>
  [spaceId, ...recentIds.filter(id => id !== spaceId)].slice(0, limit);

export interface DriveStartSpaceOptions {
  /** The group code (`displayGroup`) whose first space opens when nothing was used yet (`ADMIN_TEAM`). */
  startDisplayGroup?: string | null;
  /** The pinned group codes in their order: the first one with a space opens when the start group has none. */
  pinnedDisplayGroups?: readonly string[];
}

/**
 * The space to open while the address names none: the most recent one the reader still has, else the first space of
 * `startDisplayGroup`, else the first space of the first pinned group that has one; `null` when none of them exists
 * (the screen then shows its overview).
 */
export const startDriveSpaceIdOf = (spaces: readonly DriveSpaceListItem[], recentIds: readonly number[], options: DriveStartSpaceOptions = {}): number | null => {
  const known = new Set(spaces.map(space => space.id));
  const recent = recentIds.find(id => known.has(id));
  if (recent !== undefined) return recent;
  const groupCodes = [...(options.startDisplayGroup ? [options.startDisplayGroup] : []), ...(options.pinnedDisplayGroups ?? [])];
  for (const code of groupCodes) {
    const space = spaces.find(candidate => (candidate.displayGroup ?? candidate.groupLabel ?? '').trim() === code);
    if (space) return space.id;
  }
  return null;
};
