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
  // a new name with a control, text-direction or invisible character: a refused row, or the 400 of a whole request
  NAME_UNSAFE_CHARACTERS: m('The name contains invisible or control characters. Please choose another name.', { context: 'drive-reason' }),
  // a write into a place of a connected drive its owner set to read only (403 of the file manager and of the gate)
  PLACE_READ_ONLY: m('This place is set to read only: nothing can be uploaded, created, copied into, renamed, moved or deleted here.', { context: 'drive-reason' }),
  // a file of a connected drive the drive's malware check did not release (400 of its content route)
  SCAN_PENDING: m('This file is still being checked for malware. Try again in a moment.', { context: 'drive-reason' }),
  CONTENT_INFECTED: m('This file cannot be opened: the malware check found malware in it.', { context: 'drive-reason' }),
  CONTENT_BLOCKED: m('This file cannot be opened: it was blocked by the malware check or the type rules.', { context: 'drive-reason' }),
  CONTENT_SCAN_FAILED: m('This file cannot be opened yet: its malware check could not run. It is checked again later.', { context: 'drive-reason' }),
};

/**
 * The codes of a refused request whose text the screen shows instead of the server's sentence: a name with invisible
 * characters (400; rename, new folder, upload and "Copy to" in our spaces and in connected drives), a write into a
 * place of a connected drive set to read only (403 `PLACE_READ_ONLY`: new folder, upload, copy into, rename, move,
 * trash) and a file of a connected drive the malware check did not release (400 of the content route: preview and
 * download).
 */
const DRIVE_REFUSAL_REASON_CODES: ReadonlySet<string> = new Set([
  'NAME_UNSAFE_CHARACTERS',
  'PLACE_READ_ONLY',
  'SCAN_PENDING',
  'CONTENT_INFECTED',
  'CONTENT_BLOCKED',
  'CONTENT_SCAN_FAILED',
]);

/** The text of a write into a place of a connected drive set to read only (`PLACE_READ_ONLY`), in the person's language. */
export const drivePlaceReadOnlyText = (): string => driveReasonTextOf('PLACE_READ_ONLY', null);

/** The reason of a left-out entry: the text of its code, else the server's sentence, else the code itself. */
export const driveReasonTextOf = (reasonCode: string | null | undefined, fallback: string | null | undefined): string => {
  const known = reasonCode ? DRIVE_REASON_TEXTS[reasonCode] : undefined;
  if (known) return translateText(known, { context: REASON_CONTEXT });
  return (fallback ?? '').trim() || reasonCode || '';
};

/** The text of a refused request by its `reasonCode` (RTK Query's `{ status, data: { reasonCode } }`); null for any other error. */
export const driveRefusalTextOf = (error: unknown): string | null => {
  const data = (error as { data?: unknown } | null)?.data;
  if (!data || typeof data !== 'object') return null;
  const reasonCode = (data as { reasonCode?: unknown }).reasonCode;
  if (typeof reasonCode !== 'string' || !DRIVE_REFUSAL_REASON_CODES.has(reasonCode)) return null;
  return driveReasonTextOf(reasonCode, null);
};

/**
 * A refused request with its text in the person's language as `data.error` (status and `reasonCode` kept), so every
 * reader of the error (the name dialogs, the upload tray, the notices) shows it; any other error as it is.
 */
export const withDriveRefusalText = (error: unknown): unknown => {
  const text = driveRefusalTextOf(error);
  if (text === null) return error;
  const failure = error as { data: Record<string, unknown> };
  return { ...failure, data: { ...failure.data, error: text } };
};

/** The actions of a file manager adapter whose refused requests carry the text of their `reasonCode` ({@link withDriveRefusalText}). */
export const withDriveRefusalTexts = <TActions extends object>(actions: TActions): TActions => {
  const wrapped: Record<string, unknown> = {};
  for (const [name, action] of Object.entries(actions)) {
    wrapped[name] =
      typeof action === 'function'
        ? (...args: unknown[]) => {
            let result: unknown;
            try {
              result = action(...args);
            } catch (error) {
              throw withDriveRefusalText(error);
            }
            return result instanceof Promise ? result.catch(error => Promise.reject(withDriveRefusalText(error))) : result;
          }
        : action;
  }
  return wrapped as TActions;
};
