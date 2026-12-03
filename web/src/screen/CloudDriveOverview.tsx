'use client';

import { Check, ChevronDown, ChevronRight, CloudOff, ExternalLink, Eye, FlaskRound, FolderOpen, FolderUser, Globe, Handshake, HardDrive, Inbox, Layers, Library, Lock, Pencil, Plug, RefreshCw, Settings2, Trash2, TriangleAlert, User, UsersRound } from 'lucide-react';
import { type ReactNode, useState } from 'react';

import type { FileAreaIconKind, FileAreaKey } from '@mgamadeus/ddd-admin-ui/files';
import { FileStateNotice, formatBytes } from '@mgamadeus/ddd-admin-ui/files';
import { useTranslate } from '@mgamadeus/ddd-admin-ui/i18n';
import { StatusBadge } from '@mgamadeus/ddd-admin-ui/list';
import { formatDateTime } from '@mgamadeus/ddd-admin-ui/logic';
import { Alert, AlertDescription, Button, cn, Skeleton, useLinkComponent } from '@mgamadeus/ddd-admin-ui/primitives';
import { type CloudDriveConnectionView, type CloudDrivePlacesView, externalDriveConnectionStatusLabelOf, externalDriveConnectionStatusOf, externalDriveRootIconKindOf, externalDriveRootKindLabelOf } from './cloudDriveNavigator.ts';
import {
  EXTERNAL_DRIVE_RIGHTS_LABELS,
  EXTERNAL_DRIVE_RIGHTS_TONES,
  externalDriveProviderNameOf,
  externalDriveRightsOf,
  externalDriveStatusNoticeOf,
  externalDriveVisibilityTextOf,
  safeExternalLinkOf,
} from './externalDriveMapping.ts';
import { driveSpaceAreaKeyOf } from './driveSpaceOffers.ts';
import { type ExternalDriveConnectionHrefBuilder, ExternalDriveProviderIcon, type ExternalDriveReconnectHrefBuilder } from './ExternalDriveSpaceBanner.tsx';
import type { DriveExternalSpaceListItem, DriveSpaceListItem } from '../types.ts';

const RIGHTS_ICONS = { READ: Eye, WRITE: Pencil, WRITE_AND_TRASH: Trash2 } as const;
const OWN_ICONS: Readonly<Record<FileAreaIconKind, typeof Library>> = {
  library: Library,
  personal: User,
  world: Globe,
  campaign: Layers,
  folder: FolderOpen,
  sharedDrive: UsersRound,
  teamDrive: HardDrive,
  sharedFolder: FolderUser,
  myDrive: HardDrive,
  drive: HardDrive,
  connection: Plug,
  team: UsersRound,
  internal: Lock,
  shared: Handshake,
  inbox: Inbox,
  test: FlaskRound,
  area: HardDrive,
};

export interface CloudDriveOverviewProps {
  places: CloudDrivePlacesView;
  /** The heading of our spaces and of the connected drives (already translated). */
  ownLabel: string;
  connectedLabel: string;
  /** The icon of a group code (`displayGroup`). */
  displayGroupIcons?: Readonly<Record<string, FileAreaIconKind>>;
  onSelectArea: (areaKey: FileAreaKey) => void;
  /** The connected drives are listed (the host mounts their routes). */
  listsExternalDrives: boolean;
  isExternalLoading?: boolean;
  isExternalError?: boolean;
  onRetryExternal?: () => void;
  buildConnectionHref?: ExternalDriveConnectionHrefBuilder;
  buildReconnectHref?: ExternalDriveReconnectHrefBuilder;
  /** The host's page to connect another drive. */
  connectDriveHref?: string;
}

const iconOf = (kind: FileAreaIconKind | undefined) => {
  const Icon = OWN_ICONS[kind ?? 'area'] ?? HardDrive;
  return <Icon aria-hidden className="size-4" />;
};

const Tile = ({ children, tone = 'brand' }: { children: ReactNode; tone?: 'brand' | 'muted' }) => (
  <span className={cn('flex size-9 shrink-0 items-center justify-center rounded-xl', tone === 'brand' ? 'bg-accent text-primary-emphasis' : 'bg-muted text-muted-foreground')}>{children}</span>
);

const SectionHead = ({ title, detail, action }: { title: string; detail?: string; action?: ReactNode }) => (
  <div className="flex flex-wrap items-baseline gap-x-3 gap-y-1 pt-1">
    <h2 className="text-[16px] font-semibold">{title}</h2>
    {detail && <span className="text-[12.5px] text-muted-foreground">{detail}</span>}
    {action && <span className="ml-auto self-center">{action}</span>}
  </div>
);

/**
 * The drive screen while no place is open: our spaces as cards (pinned spaces, groups with their spaces), then the
 * connected drives by connection with their state, who sees them, the reader's rights per place, the next step of
 * an expired connection, and the empty and error states.
 */
export const CloudDriveOverview = ({
  places,
  ownLabel,
  connectedLabel,
  displayGroupIcons = {},
  onSelectArea,
  listsExternalDrives,
  isExternalLoading = false,
  isExternalError = false,
  onRetryExternal,
  buildConnectionHref,
  buildReconnectHref,
  connectDriveHref,
}: CloudDriveOverviewProps) => {
  const { t } = useTranslate();
  const LinkComponent = useLinkComponent();
  const [openGroup, setOpenGroup] = useState<string | null>(null);
  const ownCount = places.pinned.length + places.own.reduce((sum, group) => sum + group.spaces.length, 0);
  const placeCount = places.connections.reduce((sum, entry) => sum + entry.places.length, 0);

  const spaceCard = (space: DriveSpaceListItem, iconKind: FileAreaIconKind | undefined) => (
    <button
      key={String(driveSpaceAreaKeyOf(space))}
      type="button"
      onClick={() => onSelectArea(driveSpaceAreaKeyOf(space))}
      className="surface flex min-w-0 items-center gap-3 rounded-2xl p-3 text-left hover:bg-foreground/5 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
    >
      <Tile>{iconOf(iconKind)}</Tile>
      <span className="flex min-w-0 flex-col">
        <span className="truncate text-[14px] font-semibold">{space.displayName || space.title || `#${space.id}`}</span>
        <span className="truncate text-[12.5px] text-muted-foreground">
          {t('{count, plural, one {# file} other {# files}}', { count: space.quota?.fileCount ?? 0, context: 'drive-overview' })} · {formatBytes(space.quota?.usedBytes ?? 0)}
        </span>
      </span>
    </button>
  );

  const connectionBlock = ({ connection, places: connectionPlaces }: CloudDriveConnectionView) => {
    const status = externalDriveConnectionStatusOf(connection.status);
    const statusLabel = externalDriveConnectionStatusLabelOf(connection.status);
    const visibility = externalDriveVisibilityTextOf({ visibility: connection.visibility as DriveExternalSpaceListItem['external']['visibility'], ownerLabel: connection.ownerLabel });
    const address = (connection.accountLabel ?? '').trim();
    const provider = externalDriveProviderNameOf(connection.provider);
    const notice = status === 'ok' ? null : externalDriveStatusNoticeOf(connection.status);
    const reconnectHref = status !== 'ok' && connection.canReconnect && buildReconnectHref ? buildReconnectHref(connection.agentConnectionId) : null;
    const ownerName = (connection.ownerLabel ?? '').trim();
    return (
      <section
        key={connection.agentConnectionId}
        aria-label={connection.connectionName}
        className={cn('surface flex flex-col gap-2 rounded-2xl p-3', status !== 'ok' && 'ring-1 ring-warning/40')}
        data-connection-id={connection.agentConnectionId}
      >
        <div className="flex flex-wrap items-center gap-3">
          <span className="flex size-9 shrink-0 items-center justify-center rounded-xl bg-tint">
            <ExternalDriveProviderIcon provider={connection.provider} className="size-5" />
          </span>
          {/* the name keeps at least 12rem: on a phone the state chips and "Manage connection" wrap below it */}
          <span className="flex min-w-[12rem] flex-1 flex-col">
            <span className="truncate text-[14px] font-semibold">{connection.connectionName}</span>
            <span className="truncate text-[12.5px] text-muted-foreground">{address !== '' ? `${provider} · ${address}` : provider}</span>
          </span>
          {visibility && (
            <StatusBadge tone="neutral" label={visibility.ownerName === null ? t(visibility.text) : t(visibility.text, { replacements: { name: visibility.ownerName } })} />
          )}
          {statusLabel === null ? (
            <StatusBadge tone="success" label={t('Connected', { context: 'external-drive-status' })} />
          ) : (
            <StatusBadge tone={status === 'error' ? 'danger' : 'warning'} label={t(statusLabel, { context: 'external-drive-status' })} />
          )}
          {connection.canManage && buildConnectionHref && (
            <Button asChild variant="ghost" size="sm">
              <LinkComponent href={buildConnectionHref(connection.agentConnectionId)}>
                <Settings2 aria-hidden />
                {t('Manage connection')}
              </LinkComponent>
            </Button>
          )}
        </div>
        {notice !== null && (
          <Alert variant="warning">
            <TriangleAlert aria-hidden />
            <AlertDescription className="flex flex-wrap items-center gap-2">
              {/* the whole row for the text on a phone: "Reconnect" goes below it instead of squeezing it */}
              <span className="min-w-0 basis-full sm:basis-0 sm:flex-1">
                {t(notice)}
                {connection.statusSince && <> {t('Since %date%.', { replacements: { date: formatDateTime(connection.statusSince) } })}</>}{' '}
                {t('The files stay at %provider%; nothing was deleted here.', { replacements: { provider } })}
                {!connection.canReconnect && (
                  <> {ownerName !== '' ? t('Only %name% can connect it again.', { replacements: { name: ownerName } }) : t('Only the owner of the connection can connect it again.')}</>
                )}
              </span>
              {reconnectHref !== null && (
                <Button asChild size="sm" variant="outline">
                  <LinkComponent href={reconnectHref}>
                    <RefreshCw aria-hidden />
                    {t('Reconnect')}
                  </LinkComponent>
                </Button>
              )}
            </AlertDescription>
          </Alert>
        )}
        {connectionPlaces.length === 0 ? (
          <div className="flex flex-wrap items-center gap-3 rounded-xl bg-muted/50 px-3 py-2.5 text-[13px]">
            <FolderOpen aria-hidden className="size-4 text-muted-foreground" />
            <span className="min-w-0 flex-1">
              <b>{t('No folder released yet')}</b>{' '}
              <span className="text-muted-foreground">{t('Release a shared drive or a folder of this connection, then it appears here.')}</span>
            </span>
            {connection.canManage && buildConnectionHref && (
              <Button asChild variant="outline" size="sm">
                <LinkComponent href={buildConnectionHref(connection.agentConnectionId)}>{t('Release folders')}</LinkComponent>
              </Button>
            )}
          </div>
        ) : (
          <ul className="flex flex-col">
            {connectionPlaces.map(place => {
              const rights = externalDriveRightsOf(place.external);
              const isUsable = place.external.status === 'CONNECTED';
              const rootPath = (place.external.rootPath ?? '').trim();
              const kind = t(externalDriveRootKindLabelOf(place.external.rootKind), { context: 'external-drive-root' });
              return (
                <li key={place.id}>
                  <button
                    type="button"
                    onClick={() => onSelectArea(place.id)}
                    className={cn('flex w-full min-w-0 items-center gap-3 rounded-xl px-2 py-2 text-left hover:bg-foreground/5 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none', !isUsable && 'opacity-60')}
                  >
                    <Tile tone={isUsable ? 'brand' : 'muted'}>{iconOf(externalDriveRootIconKindOf(place.external.rootKind))}</Tile>
                    <span className="flex min-w-0 flex-1 flex-col">
                      <span className="truncate text-[13.5px] font-semibold">{place.external.rootName || place.displayName}</span>
                      <span className="truncate text-[12px] text-muted-foreground">
                        {[kind, rootPath, isUsable ? null : t('not reachable', { context: 'external-drive-status' })].filter(Boolean).join(' · ')}
                      </span>
                      {/* on a phone the level stands below the name, so the name keeps the row */}
                      <span className="mt-1 sm:hidden">
                        <StatusBadge tone={EXTERNAL_DRIVE_RIGHTS_TONES[rights]} label={t(EXTERNAL_DRIVE_RIGHTS_LABELS[rights], { context: 'external-drive-rights' })} icon={RIGHTS_ICONS[rights]} />
                      </span>
                    </span>
                    <span className="hidden sm:flex">
                      <StatusBadge tone={EXTERNAL_DRIVE_RIGHTS_TONES[rights]} label={t(EXTERNAL_DRIVE_RIGHTS_LABELS[rights], { context: 'external-drive-rights' })} icon={RIGHTS_ICONS[rights]} />
                    </span>
                    <ChevronRight aria-hidden className="size-4 shrink-0 text-muted-foreground" />
                  </button>
                </li>
              );
            })}
          </ul>
        )}
      </section>
    );
  };

  return (
    <div className="flex flex-col gap-4" data-slot="drive-overview">
      <SectionHead title={ownLabel} detail={t('{count, plural, one {# space you may read} other {# spaces you may read}}', { count: ownCount, context: 'drive-overview' })} />
      <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
        {places.pinned.map(space => spaceCard(space, displayGroupIcons[(space.displayGroup ?? '').trim()]))}
        {places.own.map(group => {
          const [single] = group.spaces;
          if (group.spaces.length === 1 && single) return spaceCard(single, group.iconKind);
          const isOpen = openGroup === group.key;
          return (
            <div key={group.key} className={cn('surface flex min-w-0 flex-col rounded-2xl', isOpen && 'sm:col-span-2 xl:col-span-4')}>
              <button
                type="button"
                aria-expanded={isOpen}
                onClick={() => setOpenGroup(isOpen ? null : group.key)}
                className="flex min-w-0 items-center gap-3 rounded-2xl p-3 text-left hover:bg-foreground/5 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
              >
                <Tile>{iconOf(group.iconKind)}</Tile>
                <span className="flex min-w-0 flex-1 flex-col">
                  <span className="truncate text-[14px] font-semibold">{group.label}</span>
                  <span className="truncate text-[12.5px] text-muted-foreground">{t('{count, plural, one {# file space} other {# file spaces}}', { count: group.spaces.length, context: 'drive-overview' })}</span>
                </span>
                {isOpen ? <ChevronDown aria-hidden className="size-4 shrink-0" /> : <ChevronRight aria-hidden className="size-4 shrink-0" />}
              </button>
              {isOpen && (
                <ul className="grid max-h-80 gap-1 overflow-y-auto border-t p-2 sm:grid-cols-2 xl:grid-cols-3">
                  {group.spaces.map(space => (
                    <li key={String(driveSpaceAreaKeyOf(space))}>
                      <button type="button" onClick={() => onSelectArea(driveSpaceAreaKeyOf(space))} className="flex w-full min-w-0 items-center gap-2 rounded-lg px-2 py-1.5 text-left text-[13px] hover:bg-foreground/5">
                        {iconOf(group.iconKind)}
                        <span className="truncate">{space.displayName || space.title || `#${space.id}`}</span>
                      </button>
                    </li>
                  ))}
                </ul>
              )}
            </div>
          );
        })}
      </div>

      {listsExternalDrives && (
        <>
          <SectionHead
            title={connectedLabel}
            detail={
              places.connections.length > 0
                ? t('%places% places from %connections% connections · live from the provider', {
                    context: 'drive-overview',
                    replacements: { places: placeCount, connections: places.connections.length },
                  })
                : undefined
            }
            // "Connect a drive" beside the heading while drives are connected; the empty state has its own
            action={
              connectDriveHref && places.connections.length > 0 ? (
                <Button asChild size="sm" variant="outline">
                  <LinkComponent href={connectDriveHref}>
                    <Plug aria-hidden />
                    {t('Connect a drive')}
                  </LinkComponent>
                </Button>
              ) : undefined
            }
          />
          {isExternalLoading ? (
            <div className="space-y-2" aria-hidden>
              <Skeleton className="h-20 w-full" />
              <Skeleton className="h-20 w-full" />
            </div>
          ) : isExternalError ? (
            <div className="surface flex flex-col items-center gap-2 rounded-2xl px-4 py-8 text-center">
              <CloudOff aria-hidden className="size-8 text-muted-foreground" />
              <b className="text-[14px]">{t('The connected drives could not be loaded')}</b>
              <p className="text-[13px] text-muted-foreground">{t('The list could not be loaded. Our own spaces are not affected.')}</p>
              {onRetryExternal && (
                <Button type="button" size="sm" onClick={onRetryExternal}>
                  <RefreshCw aria-hidden />
                  {t('Try again')}
                </Button>
              )}
            </div>
          ) : places.connections.length === 0 ? (
            <div className="surface flex flex-col items-center gap-2 rounded-2xl px-4 py-8 text-center">
              <Plug aria-hidden className="size-8 text-primary-emphasis" />
              <b className="text-[14px]">{t('No drive connected yet')}</b>
              <p className="max-w-md text-[13px] text-muted-foreground">{t('Connect a drive, then the folders you release appear here next to our spaces.')}</p>
              {connectDriveHref && (
                <Button asChild size="sm">
                  <LinkComponent href={connectDriveHref}>
                    <Plug aria-hidden />
                    {t('Connect a drive')}
                  </LinkComponent>
                </Button>
              )}
            </div>
          ) : (
            places.connections.map(connectionBlock)
          )}
        </>
      )}
    </div>
  );
};

export interface ExternalDrivePlaceLockProps {
  place: DriveExternalSpaceListItem;
  buildReconnectHref?: ExternalDriveReconnectHrefBuilder;
}

/** The content of a place whose connection cannot be used: what happened, what stays, the next step. */
export const ExternalDrivePlaceLock = ({ place, buildReconnectHref }: ExternalDrivePlaceLockProps) => {
  const { t } = useTranslate();
  const LinkComponent = useLinkComponent();
  const { external } = place;
  const provider = externalDriveProviderNameOf(external.provider);
  const reconnectHref = external.canReconnect === true && buildReconnectHref ? buildReconnectHref(external.agentConnectionId) : null;
  const rootLink = safeExternalLinkOf(external.webViewLink);
  const ownerName = (external.ownerLabel ?? '').trim();
  // the place's own name (the released root: "TEAM-DOCS", "Vertrieb"), as its head shows it
  const title = external.rootName || place.displayName;
  return (
    // the lock sits where the list card stands: the cause in one sentence, nothing deleted, the next step
    <section data-slot="external-drive-lock" className="surface flex flex-col items-center rounded-(--surface-radius)">
      <FileStateNotice
        tone="warning"
        role="status"
        icon={<CloudOff />}
        title={t('%name% cannot be reached right now', { replacements: { name: title } })}
        description={
          <>
            {external.statusSince
              ? t('%provider% ended the access on %date%.', { replacements: { provider, date: formatDateTime(external.statusSince) } })
              : t(externalDriveStatusNoticeOf(external.status) ?? '')}{' '}
            {t('The files stay at %provider%; nothing was deleted here. After reconnecting, the folder is back under the same link.', { replacements: { provider } })}
          </>
        }
        actions={
          <>
            {reconnectHref !== null ? (
              <Button asChild variant="cta">
                <LinkComponent href={reconnectHref}>
                  <RefreshCw aria-hidden />
                  {t('Reconnect')}
                </LinkComponent>
              </Button>
            ) : (
              <p className="text-[13px] text-muted-foreground">
                {ownerName !== '' ? t('Only %name% can connect it again.', { replacements: { name: ownerName } }) : t('Only the owner of the connection can connect it again.')}
              </p>
            )}
            {rootLink !== null && (
              <Button asChild variant="secondary">
                <a href={rootLink} target="_blank" rel="noopener noreferrer">
                  <ExternalLink aria-hidden />
                  {t('Open in %provider%', { replacements: { provider } })}
                </a>
              </Button>
            )}
          </>
        }
      >
        <ul className="mt-4 flex flex-col gap-2 text-left text-[13px] font-normal text-muted-foreground">
          {[t('Copies in our spaces stay usable.'), t('The agent cannot read this place either until it is connected again.'), t('Your releases and levels stay as they are.')].map(line => (
            <li key={line} className="flex items-center gap-2">
              <Check aria-hidden className="size-3.5 shrink-0" />
              {line}
            </li>
          ))}
        </ul>
      </FileStateNotice>
    </section>
  );
};
