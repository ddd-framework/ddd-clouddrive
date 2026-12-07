// The places of the drive screen for the navigator and the overview of `./files`: our spaces (pinned, flat or in their
// display groups) and the connected drives under their connections (also a connection without a released place), each
// with its state. Pure: no React, no request; the screen, the overview and the tests use it.
import { m } from '@mgamadeus/ddd-admin-ui/i18n';
import { fileAreaMarkOf, type FileAreaGroupView, type FileAreaIconKind, type FileAreaRefView, type FileAreaSectionView, type FileAreaStatus } from '@mgamadeus/ddd-admin-ui/files';
import { driveAreaRefOf } from './driveFileMapping.ts';
import { driveSpaceAreaKeyOf } from './driveSpaceOffers.ts';
import { externalDriveConnectionLabelOf, externalDriveProviderNameOf, isExternalDriveSpace } from './externalDriveMapping.ts';
import type { DriveExternalConnectionListItem, DriveExternalConnectionStatus, DriveExternalSpaceListItem, DriveSpaceListItem } from '../types.ts';

/** The navigator's section of our spaces and of the connected drives. */
export const CLOUD_DRIVE_OWN_SECTION_KEY = 'own';
export const CLOUD_DRIVE_CONNECTED_SECTION_KEY = 'connected';

/** The key of a connection's node (`connection-<agentConnectionId>`). */
export const cloudDriveConnectionGroupKeyOf = (agentConnectionId: number): string => `connection-${agentConnectionId}`;

/** The state of a connection as the navigator draws it: connected is no dot, expired, revoked grant and paused warn, anything else is an error. */
export const externalDriveConnectionStatusOf = (status: DriveExternalConnectionStatus | null | undefined): FileAreaStatus =>
  status === 'CONNECTED' ? 'ok' : status === 'EXPIRED' || status === 'GRANT_REVOKED' || status === 'PAUSED' ? 'warning' : 'error';

/** The state's label (translate it; `null` while connected). */
export const externalDriveConnectionStatusLabelOf = (status: DriveExternalConnectionStatus | null | undefined): string | null => {
  if (status === 'CONNECTED') return null;
  if (status === 'EXPIRED') return m('Expired', { context: 'external-drive-status' });
  if (status === 'GRANT_REVOKED') return m('Access revoked', { context: 'external-drive-status' });
  if (status === 'PAUSED') return m('Paused', { context: 'external-drive-status' });
  return m('Error', { context: 'external-drive-status' });
};

/** The kind of a place's root, as its second line (translate it); an unknown kind is a folder. */
export const externalDriveRootKindLabelOf = (rootKind: string | null | undefined): string =>
  rootKind === 'SHARED_DRIVE'
    ? m('Shared drive', { context: 'external-drive-root' })
    : rootKind === 'MY_DRIVE'
      ? m('My Drive', { context: 'external-drive-root' })
      : rootKind === 'SHARED_FOLDER'
        ? m('Shared folder', { context: 'external-drive-root' })
        : m('Folder', { context: 'external-drive-root' });

/** The navigator's icon of a place's root: a drive, a provider's shared drive, a shared folder, a folder (also for an unknown kind). */
export const externalDriveRootIconKindOf = (rootKind: string | null | undefined): FileAreaIconKind =>
  rootKind === 'SHARED_DRIVE' ? 'teamDrive' : rootKind === 'MY_DRIVE' ? 'myDrive' : rootKind === 'SHARED_FOLDER' ? 'sharedFolder' : 'folder';

export interface CloudDriveNavigatorOptions {
  /**
   * The name of our spaces (already translated; a host may name them after itself): the search scope and the overview
   * use it; the navigator draws our section without a heading.
   */
  ownSectionLabel: string;
  /** The heading of the connected drives (already translated). */
  connectedSectionLabel: string;
  /** Group codes (`displayGroup`) whose one space stands at the top of our section (a library, the reader's own space). */
  pinnedDisplayGroups?: readonly string[];
  /** The icon of a group code; default a folder. */
  displayGroupIcons?: Readonly<Record<string, FileAreaIconKind>>;
  /**
   * The icon of a space by its role under a parent entry (`roleKey`); defaults `INTERNAL` a lock, `SHARED` a
   * handshake, `CAMPAIGN` a campaign; another role takes its group's icon.
   */
  roleIcons?: Readonly<Record<string, FileAreaIconKind>>;
  /**
   * The roles (`roleKey`) whose space is its parent entry's own area: the entry's row opens that space (it is not
   * listed again below), the role's icon follows the entry's name with the role's label as its tooltip, and the
   * entry has a chevron only when other spaces stand under it (e.g. `['SHARED']`: a parent record's row opens its
   * shared space, the spaces of its child records below). Default none: every entry only expands.
   */
  parentAreaRoleKeys?: readonly string[];
  /** Translates the package texts (labels of states and root kinds). */
  translate: (text: string, options?: { context?: string }) => string;
  /**
   * The spaces the server lists only on request (`includeHiddenSpaces`: test spaces): drawn dimmed with the badge
   * "Test", after the other rows of their section (a pinned group's: indented below its pinned space).
   */
  hiddenSpaceIds?: ReadonlySet<number>;
  /** The spaces opened last, most recent first: their parent entries (Worlds) lead, the others follow alphabetically. */
  recentSpaceIds?: readonly number[];
  /** How many parent entries (Worlds) show before the row "N more Worlds"; default 4, `null` = all. */
  parentVisibleLimit?: number | null;
}

/** What the navigator gets: the areas (our spaces and the places), the two sections and the groups. */
export interface CloudDriveNavigatorView {
  areas: FileAreaRefView[];
  sections: FileAreaSectionView[];
  groups: FileAreaGroupView[];
  /** The provider of each connection's node (`connection-<id>` → `GOOGLE`): the screen draws its logo. */
  providerByGroupKey: Readonly<Record<string, string>>;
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
  /** The hidden spaces (`hiddenSpaceIds`) of a pinned group, by the pinned space's id: listed below it. */
  pinnedHidden?: ReadonlyMap<number, DriveSpaceListItem[]>;
  /** Groups with more than one space, and spaces of their own (`spaces.length === 1`, no group code). */
  own: CloudDriveOwnGroupView[];
  connections: CloudDriveConnectionView[];
}

const groupCodeOf = (space: DriveSpaceListItem): string => (space.displayGroup ?? space.groupLabel ?? '').trim();

/** The navigator's section of a group whose spaces stand under parent entries (`group-WORLD`: "Worlds"). */
export const cloudDriveParentSectionKeyOf = (groupCode: string): string => `group-${groupCode}`;
/** The section of our groups after such a group (no heading of its own). */
export const CLOUD_DRIVE_OWN_AFTER_SECTION_KEY = 'own-after';

/** The icons of the roles a space has under its parent entry (`roleKey`): staff only, shared with partners, a campaign. */
export const CLOUD_DRIVE_DEFAULT_ROLE_ICONS: Readonly<Record<string, FileAreaIconKind>> = {
  INTERNAL: 'internal',
  SHARED: 'shared',
  CAMPAIGN: 'campaign',
};

/** The icons of the module's own group codes (`UNASSIGNED`, `TESTS`); the host's `displayGroupIcons` win. */
export const CLOUD_DRIVE_DEFAULT_DISPLAY_GROUP_ICONS: Readonly<Record<string, FileAreaIconKind>> = {
  UNASSIGNED: 'inbox',
  TESTS: 'test',
};

/** Parent entries (Worlds) shown before the row "N more Worlds". */
export const CLOUD_DRIVE_PARENT_VISIBLE_LIMIT = 4;

/** The badge of a space listed only on request (translate it). */
export const CLOUD_DRIVE_HIDDEN_SPACE_BADGE = m('Test', { context: 'drive-places' });

/** The row that opens the other parent entries of a group, `%group%` its name (`%count% more Worlds`; translate it). */
export const CLOUD_DRIVE_MORE_PARENTS_LABEL = m('%count% more %group%', { context: 'drive-places' });

/**
 * The parent entries in the navigator's order: those holding a recently opened space first (most recent first), then
 * the others alphabetically by name.
 */
export const orderCloudDriveParents = (parents: readonly CloudDriveParentView[], recentSpaceIds: readonly number[] = []): CloudDriveParentView[] => {
  // the position of the parent's most recent space in the list; parents without one share the last rank
  const rankOf = (parent: CloudDriveParentView): number => {
    const ranks = parent.spaces.map(space => recentSpaceIds.indexOf(space.id)).filter(rank => rank >= 0);
    return ranks.length > 0 ? Math.min(...ranks) : recentSpaceIds.length;
  };
  return [...parents].sort(
    (left, right) => rankOf(left) - rankOf(right) || left.label.localeCompare(right.label, undefined, { sensitivity: 'base', numeric: true })
  );
};

/** The name of a space below its pinned sibling: its own part (`Personal · API Test Admin` → `API Test Admin`). */
const nameBelowPinned = (space: DriveSpaceListItem, pinned: DriveSpaceListItem): string => {
  const name = space.displayName || space.title || `#${space.id}`;
  const prefix = `${(pinned.displayName ?? '').split(' · ')[0] ?? ''} · `;
  return prefix.length > 3 && name.startsWith(prefix) ? name.slice(prefix.length) : name;
};

/** One parent entry of a group (a World) with its spaces in the server's order (internal, shared, campaigns). */
export interface CloudDriveParentView {
  /** `parentGroupKey` (`world:12`). */
  key: string;
  /** The parent's name (the World's name). */
  label: string;
  spaces: DriveSpaceListItem[];
}

/**
 * A group's spaces under their parent entries (`parentGroupKey`), in the order their first space is listed; the
 * spaces without a parent stay in `direct`. A group none of whose spaces names a parent has no `parents`.
 */
export const cloudDriveParentsOf = (spaces: readonly DriveSpaceListItem[]): { parents: CloudDriveParentView[]; direct: DriveSpaceListItem[] } => {
  const byKey = new Map<string, CloudDriveParentView>();
  const direct: DriveSpaceListItem[] = [];
  for (const space of spaces) {
    const key = (space.parentGroupKey ?? '').trim();
    if (key === '') {
      direct.push(space);
      continue;
    }
    const parent = byKey.get(key) ?? { key, label: (space.parentLabel ?? '').trim() || key, spaces: [] };
    parent.spaces.push(space);
    byKey.set(key, parent);
  }
  // the server lists them in order; `sortRank` only settles a list that is not
  for (const parent of byKey.values()) parent.spaces.sort((left, right) => (left.sortRank ?? 0) - (right.sortRank ?? 0));
  return { parents: [...byKey.values()], direct };
};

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
  displayGroupIcons: Readonly<Record<string, FileAreaIconKind>> = {},
  hiddenSpaceIds: ReadonlySet<number> = new Set()
): CloudDrivePlacesView => {
  // by area key: an offered space (id 0) is `offer:<key>`
  const seen = new Set<string>();
  const ownByGroup = new Map<string, DriveSpaceListItem[]>();
  const groupOrder: string[] = [];
  const ungrouped: DriveSpaceListItem[] = [];
  const placesByConnection = new Map<number, DriveExternalSpaceListItem[]>();
  const connectionById = new Map<number, DriveExternalConnectionListItem>();
  for (const connection of connections ?? []) if (!connectionById.has(connection.agentConnectionId)) connectionById.set(connection.agentConnectionId, connection);
  const connectionOrder = [...connectionById.keys()];

  for (const space of spaces) {
    const areaKey = String(driveSpaceAreaKeyOf(space));
    if (seen.has(areaKey)) continue;
    seen.add(areaKey);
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
  const pinnedHidden = new Map<number, DriveSpaceListItem[]>();
  const own: CloudDriveOwnGroupView[] = [];
  const iconOf = (code: string): FileAreaIconKind => displayGroupIcons[code] ?? CLOUD_DRIVE_DEFAULT_DISPLAY_GROUP_ICONS[code] ?? 'folder';
  for (const code of groupOrder) {
    const members = ownByGroup.get(code) ?? [];
    const first = members[0];
    if (!first) continue;
    // a pinned group stays pinned while one space of it is listed by default; the hidden ones go below it
    const shown = members.filter(space => !hiddenSpaceIds.has(space.id));
    const [onlyShown] = shown;
    if (shown.length === 1 && onlyShown && pinnedDisplayGroups.includes(code)) {
      pinned.push(onlyShown);
      const hidden = members.filter(space => hiddenSpaceIds.has(space.id));
      if (hidden.length > 0) pinnedHidden.set(onlyShown.id, hidden);
      continue;
    }
    own.push({ key: `group-${code}`, label: (first.groupLabel ?? code).trim() || code, iconKind: iconOf(code), spaces: members });
  }
  for (const space of ungrouped) own.push({ key: `space-${space.id}`, label: space.displayName || space.title || `#${space.id}`, iconKind: 'area', spaces: [space] });
  // pinned in the order of `pinnedDisplayGroups`
  pinned.sort((left, right) => pinnedDisplayGroups.indexOf(groupCodeOf(left)) - pinnedDisplayGroups.indexOf(groupCodeOf(right)));

  return {
    pinned,
    ...(pinnedHidden.size > 0 ? { pinnedHidden } : {}),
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
  const hiddenSpaceIds = options.hiddenSpaceIds ?? new Set<number>();
  const places = cloudDrivePlacesOf(spaces, connections, options.pinnedDisplayGroups, options.displayGroupIcons, hiddenSpaceIds);
  const { translate } = options;
  const isHidden = (space: DriveSpaceListItem): boolean => hiddenSpaceIds.has(space.id);
  const testBadge = translate(CLOUD_DRIVE_HIDDEN_SPACE_BADGE, { context: 'drive-places' });
  // a space listed only on request: dimmed, with its badge
  const hiddenMarks = (hidden: boolean): Pick<FileAreaRefView, 'dimmed' | 'badge'> => (hidden ? { dimmed: true, badge: testBadge } : {});
  const areas: FileAreaRefView[] = [];
  const groups: FileAreaGroupView[] = [];
  const providerByGroupKey: Record<string, string> = {};
  const groupIconOf = (space: DriveSpaceListItem): FileAreaIconKind => {
    const code = groupCodeOf(space);
    return options.displayGroupIcons?.[code] ?? CLOUD_DRIVE_DEFAULT_DISPLAY_GROUP_ICONS[code] ?? 'area';
  };
  for (const space of places.pinned) {
    areas.push({ ...driveAreaRefOf(space), sectionKey: CLOUD_DRIVE_OWN_SECTION_KEY, pinned: true, iconKind: groupIconOf(space) });
    for (const hidden of places.pinnedHidden?.get(space.id) ?? []) {
      areas.push({
        ...driveAreaRefOf(hidden),
        name: nameBelowPinned(hidden, space),
        tooltip: hidden.displayName || null,
        sectionKey: CLOUD_DRIVE_OWN_SECTION_KEY,
        pinned: true,
        depth: 1,
        iconKind: groupIconOf(hidden),
        ...hiddenMarks(true),
      });
    }
  }
  const roleIcons = { ...CLOUD_DRIVE_DEFAULT_ROLE_ICONS, ...options.roleIcons };
  const parentAreaRoleKeys = options.parentAreaRoleKeys ?? [];
  const parentVisibleLimit = options.parentVisibleLimit === undefined ? CLOUD_DRIVE_PARENT_VISIBLE_LIMIT : options.parentVisibleLimit;
  // our section has no heading: the pinned spaces stand at the top of the card
  const ownSections: FileAreaSectionView[] = [{ key: CLOUD_DRIVE_OWN_SECTION_KEY, label: '' }];
  // our groups go into the own section until a group with parent entries (the Worlds) opens a section of its own; the
  // groups after it follow in a section without a heading
  let ownSectionKey = CLOUD_DRIVE_OWN_SECTION_KEY;
  for (const group of places.own) {
    const { parents, direct } = cloudDriveParentsOf(group.spaces);
    const first = group.spaces[0];
    if (parents.length > 0 && first) {
      const code = groupCodeOf(first);
      const sectionKey = cloudDriveParentSectionKeyOf(code);
      ownSections.push({
        key: sectionKey,
        label: group.label,
        showCount: true,
        ...(parentVisibleLimit === null ? {} : { visibleLimit: parentVisibleLimit }),
        moreLabel: translate(CLOUD_DRIVE_MORE_PARENTS_LABEL, { context: 'drive-places' }).replace('%group%', group.label),
      });
      for (const parent of orderCloudDriveParents(parents, options.recentSpaceIds)) {
        const groupKey = `parent-${parent.key}`;
        const parentHidden = parent.spaces.every(isHidden);
        // the entry's own space (e.g. a parent record's shared space): the entry's row opens it
        const parentAreaSpace = parent.spaces.find(space => space.roleKey && parentAreaRoleKeys.includes(space.roleKey)) ?? null;
        const parentAreaRole = parentAreaSpace?.roleKey ?? null;
        groups.push({
          key: groupKey,
          label: parent.label,
          kind: 'group',
          sectionKey,
          iconKind: group.iconKind,
          mark: fileAreaMarkOf(parent.label) || null,
          showCount: false,
          startsCollapsed: true,
          tooltip: parent.label,
          ...hiddenMarks(parentHidden),
          ...(parentAreaSpace
            ? {
                areaKey: driveSpaceAreaKeyOf(parentAreaSpace),
                accessIconKind: (parentAreaRole ? roleIcons[parentAreaRole] : undefined) ?? null,
                accessLabel: (parentAreaSpace.roleLabel ?? '').trim() || null,
              }
            : {}),
        });
        for (const space of parent.spaces) {
          if (space === parentAreaSpace) {
            // named by its entry: the folder bar starts with the World alone ("Berlin › …")
            areas.push({
              ...driveAreaRefOf(space),
              name: parent.label,
              groupLabel: null,
              sectionKey,
              groupKey,
              iconKind: group.iconKind,
              tooltip: space.displayName || null,
              ...(parentHidden ? { dimmed: true } : hiddenMarks(isHidden(space))),
            });
            continue;
          }
          areas.push({
            ...driveAreaRefOf(space),
            // under its World a space is named by its role ("Internal", "Shared with partners", the campaign)
            name: (space.roleLabel ?? '').trim() || space.displayName || space.title || `#${space.id}`,
            groupLabel: null,
            sectionKey,
            groupKey,
            iconKind: (space.roleKey ? roleIcons[space.roleKey] : undefined) ?? group.iconKind,
            tooltip: space.displayName || null,
            // the folder bar starts with the World: "Berlin › Internal › …"
            leadingCrumbs: [parent.label],
            // inside a test World every row is a test row: the World carries the badge
            ...(parentHidden ? { dimmed: true } : hiddenMarks(isHidden(space))),
          });
        }
      }
      for (const space of direct) areas.push({ ...driveAreaRefOf(space), sectionKey, iconKind: group.iconKind, ...hiddenMarks(isHidden(space)) });
      ownSectionKey = CLOUD_DRIVE_OWN_AFTER_SECTION_KEY;
      continue;
    }
    if (ownSectionKey === CLOUD_DRIVE_OWN_AFTER_SECTION_KEY && !ownSections.some(section => section.key === ownSectionKey)) ownSections.push({ key: ownSectionKey, label: '' });
    if (group.spaces.length === 1) {
      const [space] = group.spaces;
      if (space) areas.push({ ...driveAreaRefOf(space), sectionKey: ownSectionKey, iconKind: groupIconOf(space), ...hiddenMarks(isHidden(space)) });
      continue;
    }
    const groupHidden = group.spaces.every(isHidden);
    groups.push({ key: group.key, label: group.label, kind: 'group', sectionKey: ownSectionKey, iconKind: group.iconKind, ...hiddenMarks(groupHidden) });
    for (const space of group.spaces) {
      areas.push({
        ...driveAreaRefOf(space),
        sectionKey: ownSectionKey,
        groupKey: group.key,
        iconKind: group.iconKind,
        ...(groupHidden ? { dimmed: true } : hiddenMarks(isHidden(space))),
      });
    }
  }
  for (const { connection, places: connectionPlaces } of places.connections) {
    const groupKey = cloudDriveConnectionGroupKeyOf(connection.agentConnectionId);
    providerByGroupKey[groupKey] = connection.provider;
    const status = externalDriveConnectionStatusOf(connection.status);
    const statusLabel = externalDriveConnectionStatusLabelOf(connection.status);
    // the account is what people recognise a connection by: its address first, the connection's name below it
    const address = (connection.accountLabel ?? '').trim();
    const connectionName = connection.connectionName.trim();
    const label = address || connectionName || externalDriveProviderNameOf(connection.provider);
    groups.push({
      key: groupKey,
      label,
      kind: 'connection',
      sectionKey: CLOUD_DRIVE_CONNECTED_SECTION_KEY,
      detail: connectionName !== '' && connectionName !== label ? connectionName : externalDriveProviderNameOf(connection.provider),
      tooltip: [label, connectionName !== label ? connectionName : null, externalDriveProviderNameOf(connection.provider)].filter(Boolean).join(' · '),
      iconKind: 'connection',
      status,
      statusLabel: statusLabel === null ? null : translate(statusLabel, { context: 'external-drive-status' }),
    });
    for (const place of connectionPlaces) {
      const placeStatus = externalDriveConnectionStatusOf(place.external.status);
      const placeStatusLabel = externalDriveConnectionStatusLabelOf(place.external.status);
      const rootName = place.external.rootName || place.displayName || place.title || `#${place.id}`;
      const kindLabel = translate(externalDriveRootKindLabelOf(place.external.rootKind), { context: 'external-drive-root' });
      const account = (place.external.accountLabel ?? '').trim() || label;
      areas.push({
        key: place.id,
        // under its connection a place is named by its root alone ("Marketing", not "Alex · Marketing")
        name: rootName,
        groupLabel: null,
        sectionKey: CLOUD_DRIVE_CONNECTED_SECTION_KEY,
        groupKey,
        iconKind: externalDriveRootIconKindOf(place.external.rootKind),
        detail: [kindLabel, externalDriveConnectionLabelOf(place.external)].join(' · '),
        // the full name (the path where the reader may see it), the kind and the account
        tooltip: [(place.external.rootPath ?? '').trim() || rootName, kindLabel, account].join(' · '),
        // the folder bar starts with the account: "alex@example.com › Team-Docs › …"
        leadingCrumbs: [account],
        // the account's dot names the connection's state; a root shows its own only when it differs
        ...(placeStatus === status
          ? {}
          : { status: placeStatus, statusLabel: placeStatusLabel === null ? null : translate(placeStatusLabel, { context: 'external-drive-status' }) }),
      });
    }
  }
  return {
    areas,
    sections: [
      ...ownSections,
      ...(places.connections.length > 0 ? [{ key: CLOUD_DRIVE_CONNECTED_SECTION_KEY, label: options.connectedSectionLabel }] : []),
    ],
    groups,
    providerByGroupKey,
  };
};

/** Whether a place can be read right now (its connection is connected). */
export const isExternalDrivePlaceUsable = (place: DriveExternalSpaceListItem): boolean => place.external.status === 'CONNECTED';
