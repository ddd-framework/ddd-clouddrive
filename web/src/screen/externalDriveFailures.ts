// Why a read of a connected drive failed, by the server's `reasonCode` only (never by its sentence): the list state,
// the place's lock, a file that is gone. Pure; the adapter translates and acts.
import type { FileListFailure } from '@mgamadeus/ddd-admin-ui/files';
import { m } from '@mgamadeus/ddd-admin-ui/i18n';

/**
 * The reason codes of a refused or failed read (`GET …/external/spaces/{id}/children`, `/folders`, `/search`,
 * `/items/{id}`): 404 `FOLDER_NOT_FOUND_AT_PROVIDER`, `ITEM_NOT_FOUND_AT_PROVIDER`; 403 `ACCESS_DENIED_AT_PROVIDER`,
 * `CONNECTION_EXPIRED`, `CONNECTION_PAUSED`, `CONNECTION_ERROR`, `ROOT_GONE`; 502 `PROVIDER_UNAVAILABLE`. The body also
 * names `agentConnectionId`, `driveSpaceId` and `driveExternalItemId` (or `null`).
 */
export type ExternalDriveReadReasonCode =
  | 'FOLDER_NOT_FOUND_AT_PROVIDER'
  | 'ITEM_NOT_FOUND_AT_PROVIDER'
  | 'ACCESS_DENIED_AT_PROVIDER'
  | 'CONNECTION_EXPIRED'
  | 'CONNECTION_PAUSED'
  | 'CONNECTION_ERROR'
  | 'ROOT_GONE'
  | 'PROVIDER_UNAVAILABLE';

/** The `reasonCode` of a failed request (RTK Query's `{ status, data }`); `null` without one. */
export const externalDriveReasonCodeOf = (error: unknown): string | null => {
  if (error === null || typeof error !== 'object') return null;
  const data = (error as { data?: unknown }).data;
  if (data === null || typeof data !== 'object') return null;
  const reasonCode = (data as { reasonCode?: unknown }).reasonCode;
  return typeof reasonCode === 'string' && reasonCode !== '' ? reasonCode : null;
};

/**
 * The codes that say the place itself cannot be used (the connection expired, paused or failed, the released root is
 * gone): the screen reads the place again and its lock replaces the list, also when the code comes mid-call.
 */
export const isExternalDrivePlaceReason = (reasonCode: string | null): boolean =>
  reasonCode === 'CONNECTION_EXPIRED' || reasonCode === 'CONNECTION_PAUSED' || reasonCode === 'CONNECTION_ERROR' || reasonCode === 'ROOT_GONE';

/** A file the provider no longer has (`ITEM_NOT_FOUND_AT_PROVIDER`): it leaves the list. */
export const isExternalDriveItemGone = (reasonCode: string | null): boolean => reasonCode === 'ITEM_NOT_FOUND_AT_PROVIDER';

/** The list state of a failed list read as texts to translate with `%provider%`; `null` = the general error. */
export const externalDriveListFailureOf = (reasonCode: string | null): FileListFailure | null => {
  switch (reasonCode) {
    case 'PROVIDER_UNAVAILABLE':
      return {
        kind: 'unavailable',
        title: m('%provider% is not answering right now'),
        description: m('The list could not be loaded. Spaces of our own are not affected.'),
      };
    case 'FOLDER_NOT_FOUND_AT_PROVIDER':
      return {
        kind: 'folderMissing',
        title: m('This folder no longer exists at %provider%'),
        description: m('It was deleted, moved or taken away from the account.'),
      };
    case 'ACCESS_DENIED_AT_PROVIDER':
      return {
        kind: 'noAccess',
        title: m('No access at %provider% any more'),
        description: m('The connected account may no longer open this folder. Nothing was deleted here.'),
      };
    default:
      return null;
  }
};
