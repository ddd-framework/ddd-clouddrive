// Why the drive left an entry out of a copy, a move, the trash, a restore, a final delete, a bulk action of a connected
// drive or a ZIP: decided by the
// `reasonCode` only and said in the person's language. The server's English sentence is the fallback for a code this
// client does not know yet.
import { m, translateText } from '@mgamadeus/ddd-admin-ui/i18n';

const REASON_CONTEXT = 'drive-reason';

/** The text of each reason code the drive answers (copy `DriveNodeCopyResult::REASON_*`, external bulk, archive). */
const DRIVE_REASON_TEXTS: Readonly<Record<string, string>> = {
  NOT_FOUND: m('Not found, or you may not read it.', { context: 'drive-reason' }),
  TRASHED: m('It is in the trash.', { context: 'drive-reason' }),
  NOT_RELEASED: m('Its check is still running.', { context: 'drive-reason' }),
  PENDING: m('Its check is still running.', { context: 'drive-reason' }),
  BLOCKED: m('Blocked by the malware check or the type rules.', { context: 'drive-reason' }),
  INFECTED: m('Malware was found in it.', { context: 'drive-reason' }),
  FAILED: m('Its check failed.', { context: 'drive-reason' }),
  CONTENT_MISSING: m('Its content is missing.', { context: 'drive-reason' }),
  NO_CONTENT: m('Its content is missing.', { context: 'drive-reason' }),
  INTO_ITSELF: m('Not into itself or one of its own folders.', { context: 'drive-reason' }),
  QUOTA_EXCEEDED: m('The target is full.', { context: 'drive-reason' }),
  TOO_LARGE: m('Larger than the target takes.', { context: 'drive-reason' }),
  TYPE_POLICY: m('The target does not take this file type.', { context: 'drive-reason' }),
  INVALID: m('Not possible here (a link, the name or a conflict).', { context: 'drive-reason' }),
  FORBIDDEN: m('The provider does not allow it.', { context: 'drive-reason' }),
  PROVIDER_ERROR: m('The provider did not answer.', { context: 'drive-reason' }),
  LINK: m('A link has no content of its own.', { context: 'drive-reason' }),
  EXPORT_FAILED: m('The provider could not export it.', { context: 'drive-reason' }),
  LIMIT: m('Over the limit of the archive.', { context: 'drive-reason' }),
  // move, trash, restore, purge, empty trash, transfer (`DriveNodeBulkSkip`)
  NOT_TRASHED: m('It is not in the trash.', { context: 'drive-reason' }),
  TRASHED_WITH_FOLDER: m('It came with its folder: restore or delete the folder.', { context: 'drive-reason' }),
  NAME_TAKEN: m('The name is already taken there.', { context: 'drive-reason' }),
  ROOT_FOLDER: m('The top folder of a space stays where it is.', { context: 'drive-reason' }),
  LOCKED: m('A transfer is running on it right now.', { context: 'drive-reason' }),
  HOLDS_LIVE_NODE: m('Something in this folder is still in use.', { context: 'drive-reason' }),
  TOO_MANY: m('Too many files for one transfer.', { context: 'drive-reason' }),
};

/** The reason of a left-out entry: the text of its code, else the server's sentence, else the code itself. */
export const driveReasonTextOf = (reasonCode: string | null | undefined, fallback: string | null | undefined): string => {
  const known = reasonCode ? DRIVE_REASON_TEXTS[reasonCode] : undefined;
  if (known) return translateText(known, { context: REASON_CONTEXT });
  return (fallback ?? '').trim() || reasonCode || '';
};
