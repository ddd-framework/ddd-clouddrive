// The content link of a connected drive's file while the drive's malware check of its bytes still runs: the server
// answers `state: 'PENDING'` (`reasonCode` `SCAN_PENDING`) with `retryAfterSeconds` instead of an error, and fetches
// nothing from the provider again while it asks. This asks again after that time (bounded), says in the reader's
// language what is happening, and answers the grant once the check released the file. Pure: no React; the adapter
// passes the announcement (a loading notice) and the tests a wait that returns at once.
import { m, translateText } from '@mgamadeus/ddd-admin-ui/i18n';
import type { DriveContentGrant, DriveExternalContentArg, DriveExternalContentResponse } from '../types.ts';

const CONTENT_CHECK_CONTEXT = 'drive-content-check';

/** The longest the screen waits for a check before it gives up with a sentence (about two minutes). */
export const EXTERNAL_CONTENT_CHECK_MAX_WAIT_MS = 120_000;
/** The pause when the server names none. */
export const EXTERNAL_CONTENT_CHECK_DEFAULT_RETRY_SECONDS = 3;
/** The bounds of the pause the server names (a broken value never makes the screen hammer or sleep for minutes). */
export const EXTERNAL_CONTENT_CHECK_MIN_RETRY_SECONDS = 1;
export const EXTERNAL_CONTENT_CHECK_MAX_RETRY_SECONDS = 15;

const PREVIEW_CHECK_TEXT = m('Being checked – the preview opens by itself', { context: 'drive-content-check' });
const DOWNLOAD_CHECK_TEXT = m('Being checked – the download starts by itself', { context: 'drive-content-check' });
const CHECK_TAKES_LONG_TEXT = m('The check of “%name%” takes longer than usual. Try again in a few minutes.', { context: 'drive-content-check' });
const NO_CONTENT_LINK_TEXT = m('The drive answered without a content link.', { context: 'drive-content-check' });

/** What the screen shows while a check runs: called once at the first PENDING answer; the answer ends it. */
export type ExternalContentCheckAnnouncer = (notice: ExternalContentCheckNotice) => () => void;

export interface ExternalContentCheckNotice {
  driveExternalItemId: number;
  purpose: 'DOWNLOAD' | 'INLINE';
  fileName: string;
  /** The line in the reader's language ("Being checked – the preview opens by itself"). */
  text: string;
}

export interface ExternalContentGrantRequest {
  /** The content route (the mutation trigger, unwrapped). */
  request: (arg: DriveExternalContentArg) => Promise<DriveExternalContentResponse>;
  arg: DriveExternalContentArg & { purpose: 'DOWNLOAD' | 'INLINE' };
  /** The file's name for the texts. */
  fileName: string;
  announce?: ExternalContentCheckAnnouncer;
  /** Waits `ms` milliseconds (default: a timer). */
  wait?: (ms: number) => Promise<void>;
  /** Default {@link EXTERNAL_CONTENT_CHECK_MAX_WAIT_MS}. */
  maxWaitMs?: number;
}

/** The line shown while the check of a file runs, by purpose, in the reader's language. */
export const externalContentCheckTextOf = (purpose: 'DOWNLOAD' | 'INLINE'): string =>
  purpose === 'DOWNLOAD' ? translateText(DOWNLOAD_CHECK_TEXT, { context: CONTENT_CHECK_CONTEXT }) : translateText(PREVIEW_CHECK_TEXT, { context: CONTENT_CHECK_CONTEXT });

/** The pause before the next question, from the server's `retryAfterSeconds` (bounded). */
export const externalContentRetryDelayMsOf = (retryAfterSeconds: number | null | undefined): number => {
  const seconds = typeof retryAfterSeconds === 'number' && Number.isFinite(retryAfterSeconds) ? retryAfterSeconds : EXTERNAL_CONTENT_CHECK_DEFAULT_RETRY_SECONDS;
  return Math.min(EXTERNAL_CONTENT_CHECK_MAX_RETRY_SECONDS, Math.max(EXTERNAL_CONTENT_CHECK_MIN_RETRY_SECONDS, seconds)) * 1000;
};

/** The answer says the check still runs (a server before 2.20.2 never says so: it answers the grant or an error). */
export const isExternalContentPending = (response: DriveExternalContentResponse): boolean => response.state === 'PENDING';

const waitWithTimer = (ms: number): Promise<void> => new Promise(resolve => setTimeout(resolve, ms));

/**
 * The content link of a file: asks the route, and while it answers PENDING asks again after its `retryAfterSeconds`
 * (at most {@link EXTERNAL_CONTENT_CHECK_MAX_WAIT_MS} in all), showing the check's line meanwhile. A refusal (a
 * blocked file: 400 with its `reasonCode`) is handed on as it came.
 */
export const requestExternalDriveContentGrant = async ({ request, arg, fileName, announce, wait = waitWithTimer, maxWaitMs = EXTERNAL_CONTENT_CHECK_MAX_WAIT_MS }: ExternalContentGrantRequest): Promise<DriveContentGrant> => {
  let endNotice: (() => void) | null = null;
  let waitedMs = 0;
  try {
    for (;;) {
      const response = await request(arg);
      if (!isExternalContentPending(response)) {
        if (!response.grant) throw new Error(translateText(NO_CONTENT_LINK_TEXT, { context: CONTENT_CHECK_CONTEXT }));
        return response.grant;
      }
      const delayMs = externalContentRetryDelayMsOf(response.retryAfterSeconds);
      if (waitedMs + delayMs > maxWaitMs) {
        throw new Error(translateText(CHECK_TAKES_LONG_TEXT, { context: CONTENT_CHECK_CONTEXT, replacements: { name: fileName } }));
      }
      if (endNotice === null && announce) {
        endNotice = announce({ driveExternalItemId: arg.driveExternalItemId, purpose: arg.purpose, fileName, text: externalContentCheckTextOf(arg.purpose) });
      }
      await wait(delayMs);
      waitedMs += delayMs;
    }
  } finally {
    endNotice?.();
  }
};
