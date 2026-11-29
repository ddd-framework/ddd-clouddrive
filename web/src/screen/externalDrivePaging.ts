// How the lists of a connected drive grow and how a deep link's path is found. A folder is read page by page with
// the route's `cursor`, a search with the provider's `continuation`; the folder list of a connected drive holds only
// what was listed so far, so a path of a link is walked folder by folder first. Pure: no React, no request.
import type { DriveExternalItem } from '../types.ts';

/** One page of a list: its items and the token of the next page (`null` = the end). */
export interface ExternalDrivePage {
  items: readonly DriveExternalItem[];
  next: string | null;
}

/**
 * The pages after the first one of a list. `stamp` is the first page (and the adapter's writes) the pages continue:
 * another stamp makes the tokens stale, the pages are read again up to `wanted`.
 */
export interface ExternalDrivePageChain {
  key: string;
  stamp: unknown;
  pages: readonly ExternalDrivePage[];
  /** How many pages after the first the reader asked for. */
  wanted: number;
}

const NO_PAGES: readonly ExternalDrivePage[] = [];

export const emptyExternalDrivePageChain = (key: string, stamp: unknown = null): ExternalDrivePageChain => ({ key, stamp, pages: NO_PAGES, wanted: 0 });

/**
 * The chain that belongs to a list now: the same list and first page keeps it; a new first page (a refetch, a write)
 * drops the pages and keeps how many were wanted (they are read again); another list starts empty.
 */
export const externalDrivePageChainFor = (chain: ExternalDrivePageChain, key: string, stamp: unknown): ExternalDrivePageChain => {
  if (chain.key !== key) return emptyExternalDrivePageChain(key, stamp);
  if (chain.stamp !== stamp) return { key, stamp, pages: NO_PAGES, wanted: chain.wanted };
  return chain;
};

const lastPageOf = (firstPage: ExternalDrivePage, chain: ExternalDrivePageChain): ExternalDrivePage => chain.pages.at(-1) ?? firstPage;

/** The token of the page to read next, or `null`: every wanted page is there, or the list ended. */
export const nextExternalDrivePageToken = (firstPage: ExternalDrivePage | undefined, chain: ExternalDrivePageChain): string | null => {
  if (firstPage === undefined || chain.pages.length >= chain.wanted) return null;
  return lastPageOf(firstPage, chain).next;
};

/** Whether the list has a page beyond the ones read. */
export const hasMoreExternalDrivePages = (firstPage: ExternalDrivePage | undefined, chain: ExternalDrivePageChain): boolean =>
  firstPage !== undefined && lastPageOf(firstPage, chain).next !== null;

/** One page more is wanted (nothing changes when the list ended or a page is still being read). */
export const withExternalDrivePageWanted = (firstPage: ExternalDrivePage | undefined, chain: ExternalDrivePageChain): ExternalDrivePageChain =>
  !hasMoreExternalDrivePages(firstPage, chain) || chain.pages.length < chain.wanted ? chain : { ...chain, wanted: chain.pages.length + 1 };

/** The page read with `token` joins the chain; a page of another token (an answer that came late) is dropped. */
export const withExternalDrivePage = (
  firstPage: ExternalDrivePage | undefined,
  chain: ExternalDrivePageChain,
  token: string,
  page: ExternalDrivePage
): ExternalDrivePageChain => (nextExternalDrivePageToken(firstPage, chain) === token ? { ...chain, pages: [...chain.pages, page] } : chain);

/** A page could not be read: nothing more is wanted until the reader asks again. */
export const withExternalDrivePagesStopped = (chain: ExternalDrivePageChain): ExternalDrivePageChain =>
  chain.wanted === chain.pages.length ? chain : { ...chain, wanted: chain.pages.length };

/** The items of the first page and the pages after it, in order; an item two pages name is kept once. */
export const externalDrivePagedItemsOf = (firstPage: ExternalDrivePage | undefined, chain: ExternalDrivePageChain): DriveExternalItem[] => {
  if (firstPage === undefined) return [];
  const seen = new Set<number>();
  const items: DriveExternalItem[] = [];
  for (const page of [firstPage, ...chain.pages]) {
    for (const item of page.items) {
      if (seen.has(item.id)) continue;
      seen.add(item.id);
      items.push(item);
    }
  }
  return items;
};

// ─── The path of a deep link ───────────────────────────────────────────────────────────────────────────────────────

/**
 * The walk along a path (`/Reports/2026`) through folders the folder list does not hold yet: `parentItemId` is the
 * folder whose children are read next (`null` = the root), `index` the name looked for among them.
 */
export interface ExternalDrivePathWalk {
  segments: readonly string[];
  index: number;
  parentItemId: number | null;
  cursor: string | null;
  /** `walking`: a folder is to be read; `done`: every name was found; `missed`: a name is no folder there. */
  status: 'walking' | 'done' | 'missed';
  /** How many folders were read (0: the folder list held the whole path already). */
  requests: number;
}

/** The names of a path (`/a//b/` → `['a', 'b']`). */
export const externalDrivePathSegmentsOf = (path: string | null | undefined): string[] =>
  (path ?? '')
    .split('/')
    .map(segment => segment.trim())
    .filter(segment => segment !== '' && segment !== '.');

const folderNamedIn = (items: readonly DriveExternalItem[], name: string, parentItemId: number | null, rootNodeId: number | null | undefined): DriveExternalItem | undefined => {
  const isChild = (item: DriveExternalItem): boolean => {
    if (item.nodeType !== 'FOLDER') return false;
    const itemParent = item.parentNodeId ?? null;
    if (itemParent === null) return false;
    return parentItemId === null ? itemParent === rootNodeId : itemParent === parentItemId;
  };
  const children = items.filter(isChild);
  return children.find(item => item.name === name) ?? children.find(item => item.name.toLowerCase() === name.toLowerCase());
};

/**
 * Starts the walk: the leading names the folder list holds already are taken from it, the walk begins at the first
 * name it does not hold. An empty path, or a path the list holds whole, is `done` without a request.
 */
export const startExternalDrivePathWalk = (
  path: string | null | undefined,
  knownFolders: readonly DriveExternalItem[],
  rootNodeId: number | null | undefined
): ExternalDrivePathWalk => {
  const segments = externalDrivePathSegmentsOf(path);
  let parentItemId: number | null = null;
  let index = 0;
  while (index < segments.length) {
    const folder = folderNamedIn(knownFolders, segments[index] ?? '', parentItemId, rootNodeId);
    if (!folder) break;
    parentItemId = folder.id;
    index += 1;
  }
  return { segments, index, parentItemId, cursor: null, status: index >= segments.length ? 'done' : 'walking', requests: 0 };
};

/**
 * One read folder further: the name looked for is a folder among `items` → the walk goes on inside it (or is `done`
 * at the last name); it is not, and the folder has more pages → the next page; else the walk `missed`.
 */
export const advanceExternalDrivePathWalk = (
  walk: ExternalDrivePathWalk,
  items: readonly DriveExternalItem[],
  nextCursor: string | null,
  rootNodeId: number | null | undefined
): ExternalDrivePathWalk => {
  if (walk.status !== 'walking') return walk;
  const requests = walk.requests + 1;
  // the children of the read folder: an answer names them with that folder as parent (the root's by the root's id)
  const folder = folderNamedIn(items, walk.segments[walk.index] ?? '', walk.parentItemId, rootNodeId);
  if (folder) {
    const index = walk.index + 1;
    return { ...walk, index, parentItemId: folder.id, cursor: null, status: index >= walk.segments.length ? 'done' : 'walking', requests };
  }
  if (nextCursor !== null) return { ...walk, cursor: nextCursor, requests };
  return { ...walk, cursor: null, status: 'missed', requests };
};
