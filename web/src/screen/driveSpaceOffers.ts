// Spaces offered before they exist (`offeredSpaces` of `GET /spaces/list`, e.g. the viewer's own space): the navigator
// lists them among the spaces with the area key `offer:<offerKey>`; the screen opens one through
// `POST /spaceOffers/{offerKey}/open`, which creates it, and then shows the new space. Pure: no React, no request.
import type { FileAreaKey } from '@mgamadeus/ddd-admin-ui/files';
import type { DriveSpaceListItem, DriveSpaceOfferListItem, DriveSpaceQuota } from '../types.ts';

/** The prefix of an offered space's area key (`offer:personal`): the URL's `space` may name it. */
export const DRIVE_SPACE_OFFER_AREA_KEY_PREFIX = 'offer:';

/** The area key of an offer (`offer:<offerKey>`). */
export const driveSpaceOfferAreaKeyOf = (offerKey: string): string => `${DRIVE_SPACE_OFFER_AREA_KEY_PREFIX}${offerKey}`;

/** The offer key an area key names (`offer:personal` → `personal`), else `null`. */
export const driveSpaceOfferKeyOfAreaKey = (areaKey: FileAreaKey | null | undefined): string | null => {
  if (typeof areaKey !== 'string' || !areaKey.startsWith(DRIVE_SPACE_OFFER_AREA_KEY_PREFIX)) return null;
  const offerKey = areaKey.slice(DRIVE_SPACE_OFFER_AREA_KEY_PREFIX.length);
  return /^[A-Za-z0-9_-]{1,64}$/.test(offerKey) ? offerKey : null;
};

/** The area key of a space: its id, or `offer:<offerKey>` for an offered space that does not exist yet. */
export const driveSpaceAreaKeyOf = (space: Pick<DriveSpaceListItem, 'id' | 'offerKey' | 'isOffered'>): FileAreaKey =>
  space.isOffered && space.offerKey ? driveSpaceOfferAreaKeyOf(space.offerKey) : space.id;

const EMPTY_QUOTA: DriveSpaceQuota = {
  usedBytes: 0,
  quotaBytes: 0,
  maxFileSizeBytes: 0,
  fileCount: 0,
  folderCount: 0,
  trashRetentionDays: 0,
  keptVersionCount: 0,
  versionRetentionDays: 0,
};

/** An offered space as a list item of the navigator (`id` 0, `isOffered`; empty, the viewer may write once it exists). */
export const driveSpaceItemOfOffer = (offer: DriveSpaceOfferListItem): DriveSpaceListItem => ({
  id: 0,
  displayName: offer.displayName,
  groupLabel: offer.groupLabel ?? null,
  displayGroup: offer.displayGroup ?? null,
  parentGroupKey: offer.parentGroupKey ?? null,
  parentLabel: offer.parentLabel ?? null,
  roleKey: offer.roleKey ?? null,
  roleLabel: offer.roleLabel ?? null,
  sortRank: offer.sortRank ?? 0,
  quota: EMPTY_QUOTA,
  canWrite: true,
  canManage: false,
  offerKey: offer.offerKey,
  isOffered: true,
});

/**
 * The spaces with the offered ones at their place in the server's order (`listPosition`: the number of spaces before
 * it). An offer whose space is listed already (a space with its `offerKey`) is left out.
 */
export const driveSpaceItemsWithOffers = (
  spaces: readonly DriveSpaceListItem[],
  offers: readonly DriveSpaceOfferListItem[] | null | undefined
): DriveSpaceListItem[] => {
  const listedOfferKeys = new Set(spaces.map(space => space.offerKey).filter((offerKey): offerKey is string => Boolean(offerKey)));
  const pending = (offers ?? [])
    .filter(offer => offer.offerKey && !listedOfferKeys.has(offer.offerKey))
    .map((offer, index) => ({ offer, index }))
    .sort((left, right) => left.offer.listPosition - right.offer.listPosition || left.index - right.index)
    .map(({ offer }) => offer);
  const merged: DriveSpaceListItem[] = [];
  let nextOffer = 0;
  // each offer goes before the space at its position; the rest after the last space
  const takeOffersUpTo = (position: number): void => {
    for (let offer = pending[nextOffer]; offer !== undefined && offer.listPosition <= position; offer = pending[nextOffer]) {
      merged.push(driveSpaceItemOfOffer(offer));
      nextOffer += 1;
    }
  };
  spaces.forEach((space, position) => {
    takeOffersUpTo(position);
    merged.push(space);
  });
  takeOffersUpTo(Number.POSITIVE_INFINITY);
  return merged;
};

/**
 * What the screen does with the `space` of its URL when it names an offer: `existing` (the space exists: open it by id),
 * `open` (create it, then open it), `unknown` (no such offer: forget the address), `none` (the URL names no offer).
 */
export type DriveSpaceOfferUrlAction =
  | { kind: 'none' }
  | { kind: 'existing'; driveSpaceId: number }
  | { kind: 'open'; offerKey: string }
  | { kind: 'unknown'; offerKey: string };

export const driveSpaceOfferUrlActionOf = (
  urlSpace: string | null | undefined,
  spaces: readonly DriveSpaceListItem[] | undefined,
  offers: readonly DriveSpaceOfferListItem[] | null | undefined
): DriveSpaceOfferUrlAction => {
  const offerKey = driveSpaceOfferKeyOfAreaKey(urlSpace ?? null);
  if (offerKey === null || spaces === undefined) return { kind: 'none' };
  const existing = spaces.find(space => space.offerKey === offerKey && !space.isOffered && space.id > 0);
  if (existing) return { kind: 'existing', driveSpaceId: existing.id };
  if ((offers ?? []).some(offer => offer.offerKey === offerKey)) return { kind: 'open', offerKey };
  return { kind: 'unknown', offerKey };
};
