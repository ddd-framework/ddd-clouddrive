// The texts of a space's head: what the host says per group and role, the title, the
// siblings of the switch. Pure: no React, no translation (the screen translates the host's texts).
import { m } from '@mgamadeus/ddd-admin-ui/i18n';
import type { FileAreaTileKind } from '@mgamadeus/ddd-admin-ui/files';

import type { DriveExternalConnectionStatus, DriveSpaceListItem } from '../types.ts';

/**
 * What the head says about a space of one group or role. Texts are English UI texts the screen translates (mark them
 * with `m()`); `%parent%` is the parent entry's name (the World), `%name%` the space's name.
 */
export interface CloudDriveSpaceHeadText {
  /** The small line over the title (`Drive · Library`, `World · %parent%`). */
  eyebrow?: string;
  /** The first fact: what the space is (`The shared folder of every admin and of the agent`). */
  description?: string;
  /** A chip after the title: who sees the space (`All admins`, `Admins only`, `Partners see this`). */
  audience?: string;
  /** The chip's look: `brand` (default, people), `neutral` (a lock), `highlight` (shared with outside people). */
  audienceTone?: 'brand' | 'neutral' | 'highlight';
  /** The type tile. */
  tile?: FileAreaTileKind;
}

/** The host's head texts (`CloudDriveScreenProps.spaceHead`). Keep the object stable (module scope). */
export interface CloudDriveSpaceHeadOptions {
  /** By group code (`displayGroup`: `LIBRARY`, `PERSONAL`, …). */
  groups?: Readonly<Record<string, CloudDriveSpaceHeadText>>;
  /** By role under a parent entry (`roleKey`: `INTERNAL`, `SHARED`, `CAMPAIGN`); its fields win over the group's. */
  roles?: Readonly<Record<string, CloudDriveSpaceHeadText>>;
  /**
   * The roles the head switches between inside one parent entry (a World's `['INTERNAL', 'SHARED']`), in this order;
   * such a space is titled `<parent> · <role>`. Default none.
   */
  switchRoles?: readonly string[];
}

/** The group's text with the role's fields over it; `null` when the host says nothing about the space. */
export const cloudDriveHeadTextOf = (
  space: Pick<DriveSpaceListItem, 'displayGroup' | 'groupLabel' | 'roleKey'>,
  options: CloudDriveSpaceHeadOptions | undefined
): CloudDriveSpaceHeadText | null => {
  const group = space.displayGroup ? options?.groups?.[space.displayGroup] : undefined;
  const role = space.roleKey ? options?.roles?.[space.roleKey] : undefined;
  if (!group && !role) return null;
  return { ...group, ...role };
};

/** `%parent%` and `%name%` of a (translated) head text. */
export const fillCloudDriveHeadText = (text: string, space: Pick<DriveSpaceListItem, 'parentLabel' | 'displayName' | 'roleLabel'>): string =>
  text
    .split('%parent%')
    .join((space.parentLabel ?? '').trim())
    .split('%name%')
    .join(((space.roleLabel ?? '').trim() || space.displayName).trim());

/**
 * The head's title: `<parent> · <role>` for a space the switch offers (`Riverside Club · Internal`), the role's name for
 * another space under a parent (a campaign), else the space's name.
 */
export const cloudDriveHeadTitleOf = (
  space: Pick<DriveSpaceListItem, 'parentLabel' | 'roleLabel' | 'roleKey' | 'displayName'>,
  switchRoles: readonly string[] = []
): string => {
  const parent = (space.parentLabel ?? '').trim();
  const role = (space.roleLabel ?? '').trim();
  if (parent !== '' && role !== '' && space.roleKey && switchRoles.includes(space.roleKey)) return `${parent} · ${role}`;
  return role !== '' && parent !== '' ? role : space.displayName;
};

/** The spaces the head's switch offers for `space`: the same parent entry, a role of `switchRoles`, in its order. */
export const cloudDriveSiblingSpacesOf = <T extends Pick<DriveSpaceListItem, 'id' | 'parentGroupKey' | 'roleKey'>>(
  space: T,
  spaces: readonly T[],
  switchRoles: readonly string[] = []
): T[] => {
  if (!space.parentGroupKey || !space.roleKey || !switchRoles.includes(space.roleKey)) return [];
  return switchRoles.flatMap(role => spaces.filter(candidate => candidate.parentGroupKey === space.parentGroupKey && candidate.roleKey === role).slice(0, 1));
};

/** The head's chip of a connection that cannot be used (`null` while connected). */
export const externalDriveConnectionChipLabelOf = (status: DriveExternalConnectionStatus | null | undefined): string | null => {
  if (status === 'CONNECTED') return null;
  if (status === 'EXPIRED') return m('Connection expired', { context: 'external-drive-status' });
  if (status === 'GRANT_REVOKED') return m('Access revoked', { context: 'external-drive-status' });
  if (status === 'PAUSED') return m('Connection paused', { context: 'external-drive-status' });
  return m('Connection failed', { context: 'external-drive-status' });
};
