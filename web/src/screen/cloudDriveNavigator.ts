// The places of the drive screen for the navigator and the overview of `./files`: our spaces (pinned, flat or in their
// display groups) and the connected drives under their connections (also a connection without a released place), each
// with its state. Pure: no React, no request; the screen, the overview and the tests use it.
import { m } from '@mgamadeus/ddd-admin-ui/i18n';
import type { FileAreaGroupView, FileAreaIconKind, FileAreaRefView, FileAreaSectionView, FileAreaStatus } from '@mgamadeus/ddd-admin-ui/files';
import { driveAreaRefOf } from './driveFileMapping.ts';
import { externalDriveConnectionLabelOf, externalDriveProviderNameOf, isExternalDriveSpace } from './externalDriveMapping.ts';
import type { DriveExternalConnectionListItem, DriveExternalConnectionStatus, DriveExternalSpaceListItem, DriveSpaceListItem } from '../types.ts';

/** The navigator's section of our spaces and of the connected drives. */
export const CLOUD_DRIVE_OWN_SECTION_KEY = 'own';
export const CLOUD_DRIVE_CONNECTED_SECTION_KEY = 'connected';

/** The key of a connection's node (`connection-<agentConnectionId>`). */
export const cloudDriveConnectionGroupKeyOf = (agentConnectionId: number): string => `connection-${agentConnectionId}`;

/** The state of a connection as the navigator draws it: connected is no dot, expired and paused warn, anything else is an error. */
export const externalDriveConnectionStatusOf = (status: DriveExternalConnectionStatus | null | undefined): FileAreaStatus =>
  status === 'CONNECTED' ? 'ok' : status === 'EXPIRED' || status === 'PAUSED' ? 'warning' : 'error';

/** The state's label (translate it; `null` while connected). */
export const externalDriveConnectionStatusLabelOf = (status: DriveExternalConnectionStatus | null | undefined): string | null => {
  if (status === 'CONNECTED') return null;
  if (status === 'EXPIRED') return m('Expired', { context: 'external-drive-status' });
  if (status === 'PAUSED') return m('Paused', { context: 'external-drive-status' });
  return m('Error', { context: 'external-drive-status' });
};

/** The kind of a place's root, as its second line (translate it). */
export const externalDriveRootKindLabelOf = (rootKind: string | null | undefined): string =>
  rootKind === 'SHARED_DRIVE' ? m('Shared drive', { context: 'external-drive-root' }) : m('Folder', { context: 'external-drive-root' });

export interface CloudDriveNavigatorOptions {
  /** The heading of our spaces (already translated; a host may name them after itself). */
  ownSectionLabel: string;
  /** The heading of the connected drives (already translated). */
  connectedSectionLabel: string;
  /** Group codes (`displayGroup`) whose one space stands at the top of our section (a library, the reader's own space). */
  pinnedDisplayGroups?: readonly string[];
  /** The icon of a group code; default a folder. */
  displayGroupIcons?: Readonly<Record<string, FileAreaIconKind>>;
  /** Translates the package texts (labels of states and root kinds). */
  translate: (text: string, options?: { context?: string }) => string;
}

/** What the navigator gets: the areas (our spaces and the places), the two sections and the groups. */
export interface CloudDriveNavigatorView {
  areas: FileAreaRefView[];
  sections: FileAreaSectionView[];
  groups: FileAreaGroupView[];
}

/** One of our groups as the overview draws it: its spaces in their order. */
export interface CloudDriveOwnGroupView {
  key: string;
  label: string;
  iconKind: FileAreaIconKind;
  spaces: DriveSpaceListItem[];
}

/** A connection with the places the reader sees (none: nothing released yet). */
export interface CloudDriveConnectionView {
  connection: DriveExternalConnectionListItem;
  places: DriveExternalSpaceListItem[];
}

/** Our spaces as the overview groups them, and the connections with their places. */
export interface CloudDrivePlacesView {
  pinned: DriveSpaceListItem[];
  /** Groups with more than one space, and spaces of their own (`spaces.length === 1`, no group code). */
  own: CloudDriveOwnGroupView[];
  connections: CloudDriveConnectionView[];
}

const groupCodeOf = (space: DriveSpaceListItem): string => (space.displayGroup ?? space.groupLabel ?? '').trim();

/** The connection a place names (for a server that does not list connections yet). */
const connectionOfPlace = (place: DriveExternalSpaceListItem): DriveExternalConnectionListItem => ({
  agentConnectionId: place.external.agentConnectionId,
  provider: place.external.provider,
  connectionName: place.external.connectionName,
  accountLabel: place.external.accountLabel ?? null,
  status: place.external.status,
  statusSince: place.external.statusSince ?? null,
  visibility: place.external.visibility ?? null,
  ownerLabel: place.external.ownerLabel ?? null,
  isOwn: place.external.canReconnect === true,
  canReconnect: place.external.canReconnect === true,
  canManage: place.external.canReconnect === true,
  placeCount: 0,
});

/**
 * Our spaces and the connected drives, grouped. Our spaces: a group code in `pinnedDisplayGroups` with one space is
 * pinned; a group with one space stands as that space; a group with more is a group (in the order of its first space).
 * Connections: in the order the server lists them, then any connection only a place names; each with its places in
 * their order. A space both lists name is kept once.
 */
export const cloudDrivePlacesOf = (
  spaces: readonly DriveSpaceListItem[],
  connections: readonly DriveExternalConnectionListItem[] | null | undefined,
  pinnedDisplayGroups: readonly string[] = [],
  displayGroupIcons: Readonly<Record<string, FileAreaIconKind>> = {}
): CloudDrivePlacesView => {
  const seen = new Set<number>();
  const ownByGroup = new Map<string, DriveSpaceListItem[]>();
  const groupOrder: string[] = [];
  const ungrouped: DriveSpaceListItem[] = [];
  const placesByConnection = new Map<number, DriveExternalSpaceListItem[]>();
  const connectionById = new Map<number, DriveExternalConnectionListItem>();
  for (const connection of connections ?? []) if (!connectionById.has(connection.agentConnectionId)) connectionById.set(connection.agentConnectionId, connection);
  const connectionOrder = [...connectionById.keys()];

  for (const space of spaces) {
    if (seen.has(space.id)) continue;
    seen.add(space.id);
    if (isExternalDriveSpace(space)) {
      const connectionId = space.external.agentConnectionId;
      if (!connectionById.has(connectionId)) {
        connectionById.set(connectionId, connectionOfPlace(space));
        connectionOrder.push(connectionId);
      }
      const places = placesByConnection.get(connectionId) ?? [];
      places.push(space);
      placesByConnection.set(connectionId, places);
      continue;
    }
    const code = groupCodeOf(space);
    if (code === '') {
      ungrouped.push(space);
      continue;
    }
    if (!ownByGroup.has(code)) groupOrder.push(code);
    const members = ownByGroup.get(code) ?? [];
    members.push(space);
    ownByGroup.set(code, members);
  }

  const pinned: DriveSpaceListItem[] = [];
  const own: CloudDriveOwnGroupView[] = [];
  for (const code of groupOrder) {
    const members = ownByGroup.get(code) ?? [];
    const first = members[0];
    if (!first) continue;
    if (members.length === 1 && pinnedDisplayGroups.includes(code)) {
      pinned.push(first);
      continue;
    }
    own.push({ key: `group-${code}`, label: (first.groupLabel ?? code).trim() || code, iconKind: displayGroupIcons[code] ?? 'folder', spaces: members });
  }
  for (const space of ungrouped) own.push({ key: `space-${space.id}`, label: space.displayName || space.title || `#${space.id}`, iconKind: 'area', spaces: [space] });
  // pinned in the order of `pinnedDisplayGroups`
  pinned.sort((left, right) => pinnedDisplayGroups.indexOf(groupCodeOf(left)) - pinnedDisplayGroups.indexOf(groupCodeOf(right)));

  return {
    pinned,
    own,
    connections: connectionOrder.flatMap(connectionId => {
      const connection = connectionById.get(connectionId);
      return connection ? [{ connection, places: placesByConnection.get(connectionId) ?? [] }] : [];
    }),
  };
};

/** The navigator of the drive screen: sections, groups and areas of `cloudDrivePlacesOf`. */
export const cloudDriveNavigatorOf = (
  spaces: readonly DriveSpaceListItem[],
  connections: readonly DriveExternalConnectionListItem[] | null | undefined,
  options: CloudDriveNavigatorOptions
): CloudDriveNavigatorView => {
  const places = cloudDrivePlacesOf(spaces, connections, options.pinnedDisplayGroups, options.displayGroupIcons);
  const { translate } = options;
  const areas: FileAreaRefView[] = [];
  const groups: FileAreaGroupView[] = [];
  const groupIconOf = (space: DriveSpaceListItem): FileAreaIconKind => options.displayGroupIcons?.[groupCodeOf(space)] ?? 'area';
  for (const space of places.pinned) areas.push({ ...driveAreaRefOf(space), sectionKey: CLOUD_DRIVE_OWN_SECTION_KEY, pinned: true, iconKind: groupIconOf(space) });
  for (const group of places.own) {
    if (group.spaces.length === 1) {
      const [space] = group.spaces;
      if (space) areas.push({ ...driveAreaRefOf(space), sectionKey: CLOUD_DRIVE_OWN_SECTION_KEY, iconKind: groupIconOf(space) });
      continue;
    }
    groups.push({ key: group.key, label: group.label, kind: 'group', sectionKey: CLOUD_DRIVE_OWN_SECTION_KEY, iconKind: group.iconKind });
    for (const space of group.spaces) areas.push({ ...driveAreaRefOf(space), sectionKey: CLOUD_DRIVE_OWN_SECTION_KEY, groupKey: group.key, iconKind: group.iconKind });
  }
  for (const { connection, places: connectionPlaces } of places.connections) {
    const groupKey = cloudDriveConnectionGroupKeyOf(connection.agentConnectionId);
    const status = externalDriveConnectionStatusOf(connection.status);
    const statusLabel = externalDriveConnectionStatusLabelOf(connection.status);
    const label = connection.connectionName.trim() || (connection.accountLabel ?? '').trim() || externalDriveProviderNameOf(connection.provider);
    const address = (connection.accountLabel ?? '').trim();
    groups.push({
      key: groupKey,
      label,
      kind: 'connection',
      sectionKey: CLOUD_DRIVE_CONNECTED_SECTION_KEY,
      detail: address !== '' && address !== label ? address : externalDriveProviderNameOf(connection.provider),
      iconKind: 'connection',
      status,
      statusLabel: statusLabel === null ? null : translate(statusLabel, { context: 'external-drive-status' }),
    });
    for (const place of connectionPlaces) {
      const placeStatus = externalDriveConnectionStatusOf(place.external.status);
      const placeStatusLabel = externalDriveConnectionStatusLabelOf(place.external.status);
      areas.push({
        key: place.id,
        // under its connection a place is named by its root alone (board RB DS-02: "Marketing", not "Marius · Marketing")
        name: place.external.rootName || place.displayName || place.title || `#${place.id}`,
        groupLabel: null,
        sectionKey: CLOUD_DRIVE_CONNECTED_SECTION_KEY,
        groupKey,
        iconKind: place.external.rootKind === 'SHARED_DRIVE' ? 'sharedDrive' : 'folder',
        detail: [translate(externalDriveRootKindLabelOf(place.external.rootKind), { context: 'external-drive-root' }), externalDriveConnectionLabelOf(place.external)].join(' · '),
        status: placeStatus,
        statusLabel: placeStatusLabel === null ? null : translate(placeStatusLabel, { context: 'external-drive-status' }),
      });
    }
  }
  return {
    areas,
    sections: [
      { key: CLOUD_DRIVE_OWN_SECTION_KEY, label: options.ownSectionLabel },
      ...(places.connections.length > 0 ? [{ key: CLOUD_DRIVE_CONNECTED_SECTION_KEY, label: options.connectedSectionLabel }] : []),
    ],
    groups,
  };
};

/** Whether a place can be read right now (its connection is connected). */
export const isExternalDrivePlaceUsable = (place: DriveExternalSpaceListItem): boolean => place.external.status === 'CONNECTED';
