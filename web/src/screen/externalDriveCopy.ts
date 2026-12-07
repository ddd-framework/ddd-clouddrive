// "Copy to the drive" of a connected drive, without React: one copy request per file, and one question for all the
// files the file flow rule wants the owner's yes for. `ExternalDriveCopyDialog` binds the mutation and the
// confirmation, the tests pass fakes.
import { translateText } from '@mgamadeus/ddd-admin-ui/i18n';
import { driveRefusalTextOf } from './driveReasonTexts.ts';
import type { DriveExternalCopyToDriveArg, DriveExternalCopyToDriveResponse } from '../types.ts';

/** A file of the connected drive to copy. */
export interface ExternalDriveCopySource {
  driveExternalItemId: number;
  name: string;
}

/** Where the copies go: a space of our drive and a folder of it (`null` = its root). */
export interface ExternalDriveCopyTarget {
  targetDriveSpaceId: number;
  targetFolderNodeId: number | null;
}

/** A copy that exists now (or existed already with the same content). */
export interface ExternalDriveCopy {
  name: string;
  driveNodeId: number;
  path: string;
  isUnchanged: boolean;
}

/** A file that was not copied, with the reason. */
export interface ExternalDriveCopyFailure {
  name: string;
  message: string;
}

/** A file the rule asks the owner about before it is copied. */
export interface ExternalDriveCopyConsentRequest {
  name: string;
  /** The rule's sentence (`refusalReason`), when the server gave one. */
  reason: string | null;
}

export interface ExternalDriveCopyOutcome {
  copies: ExternalDriveCopy[];
  failures: ExternalDriveCopyFailure[];
}

/** The message of a failed request, when it carries one: a known refusal by its `reasonCode`, else the server's sentence. */
export const externalDriveRequestMessageOf = (error: unknown): string | null => {
  const refusal = driveRefusalTextOf(error);
  if (refusal !== null) return refusal;
  const failure = error as { data?: { error?: unknown; message?: unknown } | null; message?: unknown } | null;
  for (const candidate of [failure?.data?.error, failure?.data?.message, failure?.message]) {
    if (typeof candidate === 'string' && candidate.trim() !== '') return candidate.trim();
  }
  return null;
};

const reasonOf = (response: DriveExternalCopyToDriveResponse): string | null => {
  const reason = (response.refusalReason ?? '').trim();
  return reason === '' ? null : reason;
};

/**
 * Copies the files into the target, one request after the other; a file that fails never stops the others. Files the
 * answer marks with `needsOwnerConsent` are collected and asked about ONCE (`askConsent`, all of them in one
 * question); after a yes each is sent again with `hasOwnerConsent`, after a no they are listed as not copied with the
 * rule's reason. A file is never sent a third time.
 */
export const copyExternalDriveItems = async (
  sources: readonly ExternalDriveCopySource[],
  target: ExternalDriveCopyTarget,
  copy: (arg: DriveExternalCopyToDriveArg) => Promise<DriveExternalCopyToDriveResponse>,
  askConsent: (requests: readonly ExternalDriveCopyConsentRequest[]) => Promise<boolean>
): Promise<ExternalDriveCopyOutcome> => {
  const copies: ExternalDriveCopy[] = [];
  const failures: ExternalDriveCopyFailure[] = [];
  const notCopied = (): string => translateText('The file was not copied.');
  /** One request. `false`: settled (copied or failed); else the answer asks for the owner's yes (its reason or `null`). */
  const send = async (source: ExternalDriveCopySource, hasOwnerConsent: boolean): Promise<string | null | false> => {
    try {
      const response = await copy({
        driveExternalItemId: source.driveExternalItemId,
        targetDriveSpaceId: target.targetDriveSpaceId,
        targetFolderNodeId: target.targetFolderNodeId,
        ...(hasOwnerConsent ? { hasOwnerConsent: true } : {}),
      });
      if (response.driveNode) {
        copies.push({ name: source.name, driveNodeId: response.driveNode.id, path: response.path ?? `/${source.name}`, isUnchanged: response.isUnchanged === true });
        return false;
      }
      if (response.needsOwnerConsent === true && !hasOwnerConsent) return reasonOf(response);
      failures.push({ name: source.name, message: reasonOf(response) ?? notCopied() });
    } catch (error) {
      failures.push({ name: source.name, message: externalDriveRequestMessageOf(error) ?? notCopied() });
    }
    return false;
  };

  const waiting: { source: ExternalDriveCopySource; reason: string | null }[] = [];
  for (const source of sources) {
    const consentReason = await send(source, false);
    if (consentReason !== false) waiting.push({ source, reason: consentReason });
  }
  if (waiting.length === 0) return { copies, failures };

  const hasConsent = await askConsent(waiting.map(entry => ({ name: entry.source.name, reason: entry.reason })));
  for (const entry of waiting) {
    if (hasConsent) await send(entry.source, true);
    else failures.push({ name: entry.source.name, message: entry.reason ?? notCopied() });
  }
  return { copies, failures };
};
