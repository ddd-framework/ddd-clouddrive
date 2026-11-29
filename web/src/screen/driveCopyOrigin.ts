import { m } from '@mgamadeus/ddd-admin-ui/i18n';
import type { FileOriginFact, FileOriginView } from '@mgamadeus/ddd-admin-ui/files';
import { externalDriveProviderNameOf } from './driveProviderName.ts';
import type { DriveFileCopyOrigin } from '../types.ts';

/** The texts of the copy origin, translated by the host (pure: no store access here). */
export interface DriveCopyOriginContext {
  translate: (text: string, options?: { context?: string; replacements?: Record<string, string | number> }) => string;
  formatDateTime: (value: string | null | undefined) => string;
}

/** The source name of a copy from a connected drive (`DriveFileVersion::IMPORT_SOURCE_NAME_EXTERNAL`). */
export const DRIVE_COPY_SOURCE_EXTERNAL = 'external';

/** Only a link of the provider's own UI is offered (https, no script or data URL). */
const safeLinkOf = (href: string | null | undefined): string | null => {
  const link = (href ?? '').trim();
  return /^https:\/\//i.test(link) ? link : null;
};

/**
 * The drawer's "Origin" card of a copy in our spaces (`DriveNodeResponse.copyOrigin`): the provider always (a
 * snapshot of the copy), the connection, its account, the original name and path and the link only while the reader
 * still reaches the connection; otherwise one note says so. A copy from another file source (no connected drive) and
 * a file without a typed origin have no card.
 */
export const driveCopyOriginViewOf = (
  copyOrigin: DriveFileCopyOrigin | null | undefined,
  { translate, formatDateTime }: DriveCopyOriginContext
): FileOriginView | null => {
  if (!copyOrigin || copyOrigin.sourceName !== DRIVE_COPY_SOURCE_EXTERNAL) return null;
  const provider = externalDriveProviderNameOf(copyOrigin.provider);
  const facts: FileOriginFact[] = [
    { id: 'provider', label: translate(m('Provider', { context: 'file-origin' }), { context: 'file-origin' }), value: provider },
  ];
  const reachable = copyOrigin.isConnectionReachable === true;
  const accountLabel = (copyOrigin.accountLabel ?? '').trim();
  if (reachable && accountLabel !== '') {
    facts.push({ id: 'account', label: translate(m('Account', { context: 'file-origin' }), { context: 'file-origin' }), value: accountLabel });
  }
  const connectionName = (copyOrigin.connectionName ?? '').trim();
  if (reachable && connectionName !== '') {
    facts.push({ id: 'connection', label: translate(m('Connection', { context: 'file-origin' }), { context: 'file-origin' }), value: connectionName });
  }
  const originalName = (copyOrigin.originalName ?? '').trim();
  if (reachable && originalName !== '') {
    facts.push({ id: 'original-name', label: translate(m('Original name', { context: 'file-origin' }), { context: 'file-origin' }), value: originalName });
  }
  const originalPath = (copyOrigin.originalPath ?? '').trim();
  if (reachable && originalPath !== '') {
    facts.push({ id: 'path', label: translate(m('Path', { context: 'file-origin' }), { context: 'file-origin' }), value: originalPath });
  }
  if (copyOrigin.copiedAt) {
    facts.push({ id: 'copied', label: translate(m('Copied', { context: 'file-origin' }), { context: 'file-origin' }), value: formatDateTime(copyOrigin.copiedAt) });
  }
  const link = reachable ? safeLinkOf(copyOrigin.webViewLink) : null;
  return {
    facts,
    ...(link ? { links: [{ label: translate(m('Open in %provider%'), { replacements: { provider } }), href: link }] } : {}),
    note: reachable
      ? translate(m('A copy from %provider%: it has its own versions here, changes at %provider% do not reach it.'), { replacements: { provider } })
      : translate(m('A copy from %provider%. The connection it came from is no longer available to you.'), { replacements: { provider } }),
  };
};

/** The chip text of a copied file in a list (`DriveNodeListItem.copyProvider`), or null for every other file. */
export const driveCopyChipLabelOf = (
  copySourceName: string | null | undefined,
  copyProvider: string | null | undefined,
  translate: DriveCopyOriginContext['translate']
): string | null =>
  copySourceName === DRIVE_COPY_SOURCE_EXTERNAL
    ? translate(m('Copy from %provider%'), { replacements: { provider: externalDriveProviderNameOf(copyProvider) } })
    : null;
