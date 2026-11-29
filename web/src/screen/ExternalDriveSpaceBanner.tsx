'use client';

import { Cloud, ExternalLink, Eye, Pencil, RefreshCw, Settings2, Trash2, TriangleAlert } from 'lucide-react';

import { useTranslate } from '@mgamadeus/ddd-admin-ui/i18n';
import { formatDateTime } from '@mgamadeus/ddd-admin-ui/logic';
import { StatusBadge } from '@mgamadeus/ddd-admin-ui/list';
import { Alert, AlertDescription, Button, cn, useLinkComponent } from '@mgamadeus/ddd-admin-ui/primitives';
import type { CloudDriveApi } from '../api.ts';
import {
  EXTERNAL_DRIVE_RIGHTS_LABELS,
  EXTERNAL_DRIVE_RIGHTS_TONES,
  externalDriveProviderNameOf,
  externalDriveRightsOf,
  externalDriveRootTextOf,
  externalDriveStatusNoticeOf,
  externalDriveVisibilityTextOf,
  safeExternalLinkOf,
} from './externalDriveMapping.ts';
import { externalDriveConnectionStatusLabelOf, externalDriveConnectionStatusOf } from './cloudDriveNavigator.ts';
import type { DriveExternalSpaceListItem } from '../types.ts';

const RIGHTS_ICONS = { READ: Eye, WRITE: Pencil, WRITE_AND_TRASH: Trash2 } as const;

export interface ExternalDriveProviderIconProps {
  /** The provider's code (`GOOGLE`): Google shows the Drive mark, every other provider a neutral cloud. */
  provider?: string | null;
  className?: string;
}

/** The icon of a connected drive in the picker and the banner. */
export const ExternalDriveProviderIcon = ({ provider, className }: ExternalDriveProviderIconProps) =>
  provider === 'GOOGLE' ? (
    <svg viewBox="0 0 87.3 78" aria-hidden data-provider={provider} className={cn('size-4 shrink-0', className)}>
      <path d="m6.6 66.85 3.85 6.65c.8 1.4 1.95 2.5 3.3 3.3L27.5 53H0c0 1.55.4 3.1 1.2 4.5z" fill="#0066da" />
      <path d="M43.65 25 29.9 1.2c-1.35.8-2.5 1.9-3.3 3.3L1.2 48.5A9.06 9.06 0 0 0 0 53h27.5z" fill="#00ac47" />
      <path d="M73.55 76.8c1.35-.8 2.5-1.9 3.3-3.3l1.6-2.75 7.65-13.25c.8-1.4 1.2-2.95 1.2-4.5H59.8l5.85 11.5z" fill="#ea4335" />
      <path d="M43.65 25 57.4 1.2C56.05.4 54.5 0 52.9 0H34.4c-1.6 0-3.15.45-4.5 1.2z" fill="#00832d" />
      <path d="M59.8 53H27.5L13.75 76.8c1.35.8 2.9 1.2 4.5 1.2h50.8c1.6 0 3.15-.45 4.5-1.2z" fill="#2684fc" />
      <path d="M73.4 26.5 60.7 4.5c-.8-1.4-1.95-2.5-3.3-3.3L43.65 25 59.8 53h27.45c0-1.55-.4-3.1-1.2-4.5z" fill="#ffba00" />
    </svg>
  ) : (
    <Cloud aria-hidden data-provider={provider ?? undefined} className={cn('size-4 shrink-0', className)} />
  );

/** Builds the host's link to a connection (and one of its released roots), without the host's base path. */
export type ExternalDriveConnectionHrefBuilder = (agentConnectionId: number, driveRootId?: number) => string;

/** Builds the host's link that connects a connection again (its consent flow), without the host's base path. */
export type ExternalDriveReconnectHrefBuilder = (agentConnectionId: number) => string;

export interface ExternalDriveSpaceBannerProps {
  api: CloudDriveApi;
  /** The connected drive as the space list names it. */
  space: DriveExternalSpaceListItem;
  /** The host's connection settings; without it "Manage connection" is not shown. */
  buildConnectionHref?: ExternalDriveConnectionHrefBuilder;
  /** The host's reconnect flow; shown as "Reconnect" to whoever may connect it again while it cannot be used. */
  buildReconnectHref?: ExternalDriveReconnectHrefBuilder;
  /**
   * The place's lock is shown below (navigator view): an unusable connection then gets its state as a badge and the
   * date in the facts row (board RB DS-04) instead of a second notice that repeats the lock.
   */
  hasLockBelow?: boolean;
  className?: string;
}

/**
 * What a connected drive is, above its file list: the connection and its address, the released root (a shared drive
 * or a folder, with its path when the viewer may know it), who sees the connection, what the viewer may do, a notice
 * when the connection cannot be used, the root at the provider and the host's connection settings.
 */
export const ExternalDriveSpaceBanner = ({ api, space, buildConnectionHref, buildReconnectHref, hasLockBelow = false, className }: ExternalDriveSpaceBannerProps) => {
  const { t } = useTranslate();
  const LinkComponent = useLinkComponent();
  // the same cache entries as the file manager's adapter: the space read alone is newer than the list, and the root
  // folder names its address once it was read
  const spaceQuery = api.useExternalDriveSpaceQuery({ driveSpaceId: space.id });
  const loadedSpace = spaceQuery.data?.item;
  const external = loadedSpace && loadedSpace.id === space.id && loadedSpace.external ? loadedSpace.external : space.external;
  const isConnected = external.status === 'CONNECTED';
  const foldersQuery = api.useExternalDriveFoldersQuery({ driveSpaceId: space.id }, { skip: !isConnected });
  const rootFolder = foldersQuery.data?.items.elements?.find(item => item.driveSpaceId === space.id && item.id === space.rootNodeId);

  const provider = externalDriveProviderNameOf(external.provider);
  const rights = externalDriveRightsOf(external);
  const notice = externalDriveStatusNoticeOf(external.status);
  const visibility = externalDriveVisibilityTextOf(external);
  const rootLink = safeExternalLinkOf(external.webViewLink) ?? safeExternalLinkOf(rootFolder?.webViewLink);
  // a connection named after its address shows the address once
  const accountLabel = (external.accountLabel ?? '').trim() === external.connectionName.trim() ? '' : (external.accountLabel ?? '').trim();
  const rootPath = (external.rootPath ?? '').trim();
  // an older server does not say who may manage it: the link stays for everyone, the server decides
  const mayManage = external.canReconnect !== false;
  const reconnectHref = !isConnected && external.canReconnect === true && buildReconnectHref ? buildReconnectHref(external.agentConnectionId) : null;
  const ownerName = (external.ownerLabel ?? '').trim();
  const isLockedBelow = hasLockBelow && !isConnected;
  const statusTone = externalDriveConnectionStatusOf(external.status);
  const statusLabel = externalDriveConnectionStatusLabelOf(external.status);
  const ownerOnlyText =
    !isConnected && external.canReconnect === false
      ? ownerName !== ''
        ? t('Only %name% can connect it again.', { replacements: { name: ownerName } })
        : t('Only the owner of the connection can connect it again.')
      : null;

  return (
    <div
      data-slot="external-drive-banner"
      className={cn('surface flex flex-col gap-3 rounded-2xl px-4 py-3', isLockedBelow && 'ring-1 ring-warning/40', className)}
    >
      <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-3">
        <div className="flex min-w-0 flex-1 items-start gap-3">
          <span
            className={cn(
              'flex size-9 shrink-0 items-center justify-center rounded-xl',
              isLockedBelow ? 'bg-warning/15 text-warning-emphasis' : 'bg-tint text-muted-foreground',
            )}
          >
            <ExternalDriveProviderIcon provider={external.provider} className="size-5" />
          </span>
          <div className="min-w-0 space-y-1">
            <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
              <span className="truncate text-sm font-semibold">{external.connectionName}</span>
              {accountLabel !== '' && <span className="truncate text-sm text-muted-foreground">{accountLabel}</span>}
              <StatusBadge
                tone={EXTERNAL_DRIVE_RIGHTS_TONES[rights]}
                label={t(EXTERNAL_DRIVE_RIGHTS_LABELS[rights], { context: 'external-drive-rights' })}
                icon={RIGHTS_ICONS[rights]}
                title={t('What you may do in this connected drive.')}
              />
              {isLockedBelow && statusLabel !== null && (
                <StatusBadge tone={statusTone === 'error' ? 'danger' : 'warning'} label={t(statusLabel, { context: 'external-drive-status' })} />
              )}
            </div>
            <div className="flex flex-wrap items-center gap-x-2 gap-y-0.5 text-[13px] text-muted-foreground">
              <span>{t(externalDriveRootTextOf(external.rootKind), { replacements: { name: external.rootName } })}</span>
              {rootPath !== '' && (
                <span className="max-w-full truncate" title={rootPath}>
                  {rootPath}
                </span>
              )}
              {visibility && (
                <span>
                  {visibility.ownerName === null ? t(visibility.text) : t(visibility.text, { replacements: { name: visibility.ownerName } })}
                </span>
              )}
              {isLockedBelow && external.statusSince && (
                <span className="text-warning-emphasis">{t('Since %date%.', { replacements: { date: formatDateTime(external.statusSince) } })}</span>
              )}
              {isLockedBelow && ownerOnlyText !== null && <span>{ownerOnlyText}</span>}
            </div>
          </div>
        </div>
        <div className="flex max-w-full min-w-0 flex-wrap items-center gap-2">
          {rootLink !== null && (
            <Button asChild variant="outline" size="sm">
              <a href={rootLink} target="_blank" rel="noopener noreferrer">
                <ExternalLink aria-hidden />
                {t('Open in %provider%', { replacements: { provider } })}
              </a>
            </Button>
          )}
          {reconnectHref !== null && (
            <Button asChild size="sm">
              <LinkComponent href={reconnectHref}>
                <RefreshCw aria-hidden />
                {t('Reconnect')}
              </LinkComponent>
            </Button>
          )}
          {buildConnectionHref && mayManage && (
            <Button asChild variant="outline" size="sm">
              <LinkComponent href={buildConnectionHref(external.agentConnectionId, external.driveRootId ?? undefined)}>
                <Settings2 aria-hidden />
                {t('Manage connection')}
              </LinkComponent>
            </Button>
          )}
        </div>
      </div>
      {notice !== null && !isLockedBelow && (
        <Alert variant="warning">
          <TriangleAlert aria-hidden />
          <AlertDescription>
            {t(notice)}
            {external.statusSince && <> {t('Since %date%.', { replacements: { date: formatDateTime(external.statusSince) } })}</>}
            {ownerOnlyText !== null && <> {ownerOnlyText}</>}
          </AlertDescription>
        </Alert>
      )}
    </div>
  );
};
