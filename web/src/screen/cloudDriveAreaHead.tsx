'use client';

import { ExternalLink, Handshake, Lock, Plug, RefreshCw, UsersRound } from 'lucide-react';
import { type ReactNode, useCallback, useEffect, useMemo, useState } from 'react';

import type { FileAreaHeaderSlotProps, FileAreaHeadView, FileAreaTileKind } from '@mgamadeus/ddd-admin-ui/files';
import { useTranslate } from '@mgamadeus/ddd-admin-ui/i18n';
import { StatusBadge } from '@mgamadeus/ddd-admin-ui/list';
import { formatDateTime } from '@mgamadeus/ddd-admin-ui/logic';
import { Badge, Button, cn, SegmentedControl, useLinkComponent } from '@mgamadeus/ddd-admin-ui/primitives';
import type { CloudDriveApi } from '../api.ts';
import type { DriveExternalSpaceListItem, DriveSpaceListItem } from '../types.ts';
import { externalDriveConnectionStatusOf, externalDriveRootIconKindOf, externalDriveRootKindLabelOf } from './cloudDriveNavigator.ts';
import {
  EXTERNAL_DRIVE_RIGHTS_LABELS,
  EXTERNAL_DRIVE_RIGHTS_TONES,
  externalDriveProviderNameOf,
  externalDriveRightsOf,
  externalDriveVisibilityTextOf,
  isExternalDriveSpace,
  safeExternalLinkOf,
} from './externalDriveMapping.ts';
import { type ExternalDriveConnectionHrefBuilder, ExternalDriveProviderIcon, type ExternalDriveReconnectHrefBuilder } from './ExternalDriveSpaceBanner.tsx';
import {
  cloudDriveHeadTextOf,
  cloudDriveHeadTitleOf,
  cloudDriveSiblingSpacesOf,
  type CloudDriveSpaceHeadOptions,
  externalDriveConnectionChipLabelOf,
  fillCloudDriveHeadText,
} from './cloudDriveHeadTexts.ts';

/** The look of a head's audience chip. */
const AUDIENCE_CLASS = {
  brand: 'bg-surface-brand text-brand-ink',
  neutral: 'bg-tint-strong text-muted-foreground',
  highlight: 'bg-surface-highlight text-surface-highlight-foreground',
} as const;

const AUDIENCE_ICONS = { brand: UsersRound, neutral: Lock, highlight: Handshake } as const;

/** The switch's icon of a role (`INTERNAL` a lock, `SHARED` a handshake). */
const ROLE_ICONS: Readonly<Record<string, ReactNode>> = { INTERNAL: <Lock />, SHARED: <Handshake /> };

/** `09:41` today, else the date and time. */
const asOfText = (at: Date): string => {
  const now = new Date();
  return at.toDateString() === now.toDateString()
    ? at.toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit' })
    : formatDateTime(at.toISOString());
};

export interface UseCloudDriveAreaHeadOptions {
  api: CloudDriveApi;
  /** Every space the screen lists (ours and the connected drives). */
  spaces: readonly DriveSpaceListItem[];
  /** The open space. */
  space: DriveSpaceListItem | undefined;
  /** The host's texts per group and role. */
  texts?: CloudDriveSpaceHeadOptions;
  /** The tile of a space the host's texts name none for (the navigator's icon of the space). */
  fallbackTileOf?: (space: DriveSpaceListItem) => FileAreaTileKind | null | undefined;
  /** Opens another space (the switch between the spaces of one parent). */
  onSelectSpace: (spaceId: number) => void;
  buildConnectionHref?: ExternalDriveConnectionHrefBuilder;
  buildReconnectHref?: ExternalDriveReconnectHrefBuilder;
}

/**
 * The head of the open place as `FileManager areaHead`: for our spaces the host's
 * eyebrow, audience and sentence per group or role, the file count and, for a space under a parent (a World), the
 * switch between its siblings (Internal / Shared with partners); for a connected drive the provider's tile, the rights
 * (or the connection's state), the connection, who sees it, the actions at the provider and "Live from … · as of".
 */
export const useCloudDriveAreaHead = ({ api, spaces, space, texts, fallbackTileOf, onSelectSpace, buildConnectionHref, buildReconnectHref }: UseCloudDriveAreaHeadOptions) => {
  const { t } = useTranslate();
  const LinkComponent = useLinkComponent();
  const external: DriveExternalSpaceListItem | null = isExternalDriveSpace(space) ? space : null;
  // the same cache entries as the drive's adapter: the space read alone is newer than the list; the root folder names
  // its address once it was read
  const externalSpaceQuery = api.useExternalDriveSpaceQuery({ driveSpaceId: external?.id ?? 0 }, { skip: external === null });
  const loaded = externalSpaceQuery.data?.item;
  const facts = external && loaded && loaded.id === external.id && loaded.external ? loaded.external : external?.external;
  const isConnected = facts?.status === 'CONNECTED';
  const foldersQuery = api.useExternalDriveFoldersQuery({ driveSpaceId: external?.id ?? 0 }, { skip: external === null || !isConnected });
  const rootFolder = foldersQuery.data?.items.elements?.find(item => item.driveSpaceId === external?.id && item.id === external?.rootNodeId);
  // "as of": when the place was read last (the space or its folders answered)
  const [asOf, setAsOf] = useState<Date | null>(null);
  const answeredAt = `${externalSpaceQuery.isFetching ? 'fetching' : String(externalSpaceQuery.data !== undefined)}|${foldersQuery.isFetching ? 'fetching' : String(foldersQuery.data !== undefined)}`;
  useEffect(() => {
    if (!answeredAt.includes('fetching') && answeredAt !== 'false|false') setAsOf(new Date());
  }, [answeredAt]);
  const refetchExternal = useCallback(() => {
    externalSpaceQuery.refetch();
    foldersQuery.refetch();
  }, [externalSpaceQuery, foldersQuery]);

  const head = useMemo(() => {
    if (!space) return null;
    return ({ refresh }: FileAreaHeaderSlotProps): FileAreaHeadView | null => {
      if (external && facts) {
        const provider = externalDriveProviderNameOf(facts.provider);
        const providerIcon = <ExternalDriveProviderIcon provider={facts.provider} className="size-3.5" />;
        const rights = externalDriveRightsOf(facts);
        const statusLabel = externalDriveConnectionChipLabelOf(facts.status);
        const visibility = externalDriveVisibilityTextOf(facts);
        const rootLink = safeExternalLinkOf(facts.webViewLink) ?? safeExternalLinkOf(rootFolder?.webViewLink);
        const reconnectHref = !isConnected && facts.canReconnect === true && buildReconnectHref ? buildReconnectHref(facts.agentConnectionId) : null;
        const mayManage = facts.canReconnect !== false;
        const account = (facts.accountLabel ?? '').trim() || facts.connectionName;
        const rootKindLabel = t(externalDriveRootKindLabelOf(facts.rootKind), { context: 'external-drive-root' });
        // the folders above a folder root in the account (`My Drive/Clients/Reports` → My Drive, Clients)
        const rootPathParents = (facts.rootPath ?? '').split('/').map(part => part.trim()).filter(part => part !== '').slice(0, -1);
        return {
          tile: { kind: externalDriveRootIconKindOf(facts.rootKind), tone: 'drive', badge: <ExternalDriveProviderIcon provider={facts.provider} /> },
          eyebrow: t('Connected drive · %kind%', { replacements: { kind: rootKindLabel } }),
          // the root's own name, never the mirror row's "connection · root"
          title: (facts.rootName ?? '').trim() || space.displayName,
          chips:
            !isConnected && statusLabel !== null ? (
              <StatusBadge
                tone={externalDriveConnectionStatusOf(facts.status) === 'error' ? 'danger' : 'warning'}
                label={t(statusLabel, { context: 'external-drive-status' })}
              />
            ) : (
              <StatusBadge
                tone={EXTERNAL_DRIVE_RIGHTS_TONES[rights]}
                label={t(EXTERNAL_DRIVE_RIGHTS_LABELS[rights], { context: 'external-drive-rights' })}
                title={t('What you may do in this connected drive.')}
              />
            ),
          facts: [
            <>
              {providerIcon}
              {provider}
            </>,
            t('Connection “%name%”', { replacements: { name: facts.connectionName } }),
            !isConnected && facts.statusSince
              ? t('Access ended on %date%', { replacements: { date: formatDateTime(facts.statusSince) } })
              : visibility
                ? visibility.ownerName === null
                  ? t(visibility.text)
                  : t(visibility.text, { replacements: { name: visibility.ownerName } })
                : null,
          ],
          areaActions: (
            <>
              {reconnectHref !== null && (
                <Button asChild variant="secondary" size="sm" rounded="full">
                  <LinkComponent href={reconnectHref}>
                    <RefreshCw aria-hidden />
                    {t('Reconnect')}
                  </LinkComponent>
                </Button>
              )}
              {rootLink !== null && isConnected && (
                <Button asChild variant="secondary" size="sm" rounded="full">
                  <a href={rootLink} target="_blank" rel="noopener noreferrer">
                    <ExternalLink aria-hidden />
                    {t('Open in %provider%', { replacements: { provider } })}
                  </a>
                </Button>
              )}
              {buildConnectionHref && mayManage && (
                <Button asChild variant="secondary" size="sm" rounded="full">
                  <LinkComponent href={buildConnectionHref(facts.agentConnectionId, facts.driveRootId ?? undefined)}>
                    <Plug aria-hidden />
                    {t('Manage connection')}
                  </LinkComponent>
                </Button>
              )}
            </>
          ),
          pathLeading: [account, ...rootPathParents],
          pathIcon: providerIcon,
          meta: isConnected ? (
            <span className="inline-flex items-center gap-1 text-[12.5px] text-muted-foreground">
              {asOf
                ? t('Live from %provider% · as of %time%', { replacements: { provider, time: asOfText(asOf) } })
                : t('Live from %provider%', { replacements: { provider } })}
              <Button
                type="button"
                variant="ghost"
                size="icon-sm"
                rounded="full"
                className="text-muted-foreground"
                aria-label={t('Load again from %provider%', { replacements: { provider } })}
                title={t('Load again from %provider%', { replacements: { provider } })}
                onClick={() => {
                  refetchExternal();
                  refresh?.();
                }}
              >
                <RefreshCw className="size-4" />
              </Button>
            </span>
          ) : null,
          hideUsage: true,
          writeLockReason: !isConnected ? t('The connection cannot be used right now.') : rights === 'READ' ? t('This connection may only read.') : null,
          readOnlyChip: false,
        };
      }

      // our spaces: the host's texts per group or role
      const text = cloudDriveHeadTextOf(space, texts);
      const fill = (value: string | undefined) => (value ? fillCloudDriveHeadText(t(value), space) : undefined);
      const audienceTone = text?.audienceTone ?? 'brand';
      const AudienceIcon = AUDIENCE_ICONS[audienceTone];
      const siblings = cloudDriveSiblingSpacesOf(space, spaces, texts?.switchRoles);
      const tileKind: FileAreaTileKind | null | undefined = text?.tile ?? fallbackTileOf?.(space);
      const fileCount = space.quota?.fileCount;
      return {
        tile: { kind: tileKind ?? 'area' },
        eyebrow: fill(text?.eyebrow) ?? (space.groupLabel ? `${t('Drive')} · ${space.groupLabel}` : t('Drive')),
        title: cloudDriveHeadTitleOf(space, texts?.switchRoles),
        chips: text?.audience ? (
          <Badge variant="neutral" className={cn('h-[22px] gap-1.5 px-[9px] text-xs font-semibold', AUDIENCE_CLASS[audienceTone])}>
            <AudienceIcon aria-hidden />
            {fill(text.audience)}
          </Badge>
        ) : undefined,
        facts: [
          fill(text?.description),
          typeof fileCount === 'number' ? <b>{t('{count, plural, one {# file} other {# files}}', { count: fileCount })}</b> : null,
        ],
        areaActions:
          siblings.length > 1 ? (
            <SegmentedControl<string>
              aria-label={t('Area of %name%', { replacements: { name: space.parentLabel ?? '' } })}
              value={String(space.id)}
              onValueChange={value => onSelectSpace(Number(value))}
              height={32}
              translate={false}
              options={siblings.map(sibling => ({
                value: String(sibling.id),
                label: (sibling.roleLabel ?? '').trim() || sibling.displayName,
                icon: ROLE_ICONS[sibling.roleKey ?? ''],
              }))}
            />
          ) : undefined,
        pathLeading: (space.parentLabel ?? '').trim() !== '' ? [(space.parentLabel ?? '').trim()] : null,
      };
    };
  }, [
    space,
    external,
    facts,
    isConnected,
    rootFolder,
    texts,
    fallbackTileOf,
    spaces,
    asOf,
    t,
    LinkComponent,
    buildConnectionHref,
    buildReconnectHref,
    onSelectSpace,
    refetchExternal,
  ]);
  return head;
};
