// The content link of a connected drive's file while the drive's malware check of its bytes still runs: the server
// answers `state: 'PENDING'` (`reasonCode` `SCAN_PENDING`) with `retryAfterSeconds` instead of an error, and fetches
// nothing from the provider again while it asks. This asks again after that time (bounded), says in the reader's
// language what is happening, and answers the grant once the check released the file. The rendition route (the PDF of
// an Office or native document) answers a running check the same way (ddd-clouddrive ≥ 2.22.1) and is waited for
// alike. Pure: no React; the adapter passes the announcement (a loading notice) and the tests a wait that returns at once.
import { m, translateText } from '@mgamadeus/ddd-admin-ui/i18n';
import type { DriveContentGrant, DriveExternalContentArg, DriveExternalContentResponse, DriveExternalItemIdArg, DriveExternalItemResponse, DriveRenditionResponse } from '../types.ts';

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
const UPLOAD_CHECK_TEXT = m('Being checked – the upload finishes by itself', { context: 'drive-content-check' });
const CHECK_TAKES_LONG_TEXT = m('The check of “%name%” takes longer than usual. Try again in a few minutes.', { context: 'drive-content-check' });
const NO_CONTENT_LINK_TEXT = m('The drive answered without a content link.', { context: 'drive-content-check' });

/** What the screen shows while a check runs: called once at the first PENDING answer; the answer ends it. */
export type ExternalContentCheckAnnouncer = (notice: ExternalContentCheckNotice) => () => void;

export interface ExternalContentCheckNotice {
  /** The file's item; for an upload the folder it goes into (or the file it replaces). */
  driveExternalItemId: number;
  /** `UPLOAD`: a completed upload whose check runs before it reaches the provider (ddd-clouddrive ≥ 2.32.0). */
  purpose: 'DOWNLOAD' | 'INLINE' | 'UPLOAD';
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
export const externalContentCheckTextOf = (purpose: 'DOWNLOAD' | 'INLINE' | 'UPLOAD'): string =>
  purpose === 'DOWNLOAD'
    ? translateText(DOWNLOAD_CHECK_TEXT, { context: CONTENT_CHECK_CONTEXT })
    : purpose === 'UPLOAD'
      ? translateText(UPLOAD_CHECK_TEXT, { context: CONTENT_CHECK_CONTEXT })
      : translateText(PREVIEW_CHECK_TEXT, { context: CONTENT_CHECK_CONTEXT });

/** The pause before the next question, from the server's `retryAfterSeconds` (bounded). */
export const externalContentRetryDelayMsOf = (retryAfterSeconds: number | null | undefined): number => {
  const seconds = typeof retryAfterSeconds === 'number' && Number.isFinite(retryAfterSeconds) ? retryAfterSeconds : EXTERNAL_CONTENT_CHECK_DEFAULT_RETRY_SECONDS;
  return Math.min(EXTERNAL_CONTENT_CHECK_MAX_RETRY_SECONDS, Math.max(EXTERNAL_CONTENT_CHECK_MIN_RETRY_SECONDS, seconds)) * 1000;
};

/** The answer says the check still runs (a server before 2.20.2 never says so: it answers the grant or an error). */
export const isExternalContentPending = (response: DriveExternalContentResponse): boolean => response.state === 'PENDING';

const waitWithTimer = (ms: number): Promise<void> => new Promise(resolve => setTimeout(resolve, ms));

/**
 * A rendition answer that waits for the malware check (not for the conversion or the deferred fetch of a large file,
 * `FETCH_PENDING`, which the file manager polls itself like the conversion).
 */
export const isExternalRenditionScanPending = (response: DriveRenditionResponse): boolean =>
  response.state === 'PENDING' && response.reasonCode === 'SCAN_PENDING';

interface ScanWait<TResponse> {
  ask: () => Promise<TResponse>;
  isScanPending: (response: TResponse) => boolean;
  retryAfterSecondsOf: (response: TResponse) => number | null | undefined;
  /** The notice shown from the first pending answer on (built from that answer). */
  noticeOf: (response: TResponse) => ExternalContentCheckNotice;
  announce?: ExternalContentCheckAnnouncer;
  wait: (ms: number) => Promise<void>;
  maxWaitMs: number;
}

/**
 * Asks while the answer says the malware check still runs, after the server's `retryAfterSeconds` (bounded, at most
 * `maxWaitMs` in all), with one notice for the whole wait; answers the first other answer. Past the limit: the
 * "takes longer than usual" sentence as an error.
 */
const askWhileScanPending = async <TResponse>({ ask, isScanPending, retryAfterSecondsOf, noticeOf, announce, wait, maxWaitMs }: ScanWait<TResponse>): Promise<TResponse> => {
  let endNotice: (() => void) | null = null;
  let waitedMs = 0;
  try {
    for (;;) {
      const response = await ask();
      if (!isScanPending(response)) return response;
      const delayMs = externalContentRetryDelayMsOf(retryAfterSecondsOf(response));
      const notice = noticeOf(response);
      if (waitedMs + delayMs > maxWaitMs) {
        throw new Error(translateText(CHECK_TAKES_LONG_TEXT, { context: CONTENT_CHECK_CONTEXT, replacements: { name: notice.fileName } }));
      }
      if (endNotice === null && announce) endNotice = announce(notice);
      await wait(delayMs);
      waitedMs += delayMs;
    }
  } finally {
    endNotice?.();
  }
};

/**
 * The content link of a file: asks the route, and while it answers PENDING asks again after its `retryAfterSeconds`
 * (at most {@link EXTERNAL_CONTENT_CHECK_MAX_WAIT_MS} in all), showing the check's line meanwhile. A refusal (a
 * blocked file: 400 with its `reasonCode`) is handed on as it came.
 */
export const requestExternalDriveContentGrant = async ({ request, arg, fileName, announce, wait = waitWithTimer, maxWaitMs = EXTERNAL_CONTENT_CHECK_MAX_WAIT_MS }: ExternalContentGrantRequest): Promise<DriveContentGrant> => {
  const response = await askWhileScanPending({
    ask: () => request(arg),
    isScanPending: isExternalContentPending,
    retryAfterSecondsOf: answer => answer.retryAfterSeconds,
    noticeOf: () => ({ driveExternalItemId: arg.driveExternalItemId, purpose: arg.purpose, fileName, text: externalContentCheckTextOf(arg.purpose) }),
    announce,
    wait,
    maxWaitMs,
  });
  if (!response.grant) throw new Error(translateText(NO_CONTENT_LINK_TEXT, { context: CONTENT_CHECK_CONTEXT }));
  return response.grant;
};

export interface ExternalRenditionRequest {
  /** The rendition route (the mutation trigger, unwrapped). */
  request: (arg: DriveExternalItemIdArg) => Promise<DriveRenditionResponse>;
  arg: DriveExternalItemIdArg;
  /** The file's name for the texts. */
  fileName: string;
  announce?: ExternalContentCheckAnnouncer;
  /** Waits `ms` milliseconds (default: a timer). */
  wait?: (ms: number) => Promise<void>;
  /** Default {@link EXTERNAL_CONTENT_CHECK_MAX_WAIT_MS}. */
  maxWaitMs?: number;
}

/**
 * The rendition of a file (the preview's PDF): while the route answers PENDING with `reasonCode` `SCAN_PENDING` it
 * asks again after `retryAfterSeconds` like {@link requestExternalDriveContentGrant}, showing the preview's line
 * ("Being checked – the preview opens by itself"); then answers what the route said (READY, FAILED, or PENDING while
 * the server converts the document — the file manager asks again for that itself). A refusal is handed on as it came.
 */
export const requestExternalDriveRendition = ({ request, arg, fileName, announce, wait = waitWithTimer, maxWaitMs = EXTERNAL_CONTENT_CHECK_MAX_WAIT_MS }: ExternalRenditionRequest): Promise<DriveRenditionResponse> =>
  askWhileScanPending({
    ask: () => request(arg),
    isScanPending: isExternalRenditionScanPending,
    retryAfterSecondsOf: answer => answer.retryAfterSeconds,
    noticeOf: () => ({ driveExternalItemId: arg.driveExternalItemId, purpose: 'INLINE', fileName, text: externalContentCheckTextOf('INLINE') }),
    announce,
    wait,
    maxWaitMs,
  });

/** A completed upload whose malware check still runs: nothing reached the provider, the upload is kept (ddd-clouddrive ≥ 2.32.0). */
export const isExternalUploadScanPending = (response: DriveExternalItemResponse): boolean => response.uploadState === 'PENDING';

export interface ExternalUploadCompletion {
  /** Sends the completion (the same body every time; the mutation trigger, unwrapped). */
  complete: () => Promise<DriveExternalItemResponse>;
  /** The file's name for the texts. */
  fileName: string;
  announce?: ExternalContentCheckAnnouncer;
  /** Waits `ms` milliseconds (default: a timer). */
  wait?: (ms: number) => Promise<void>;
  /** Default {@link EXTERNAL_CONTENT_CHECK_MAX_WAIT_MS}. */
  maxWaitMs?: number;
}

/**
 * Completes an upload into a connected drive: while the answer says the drive still checks the bytes (`uploadState`
 * PENDING, `reasonCode` SCAN_PENDING) the same completion is sent again after `retryAfterSeconds` (at most
 * {@link EXTERNAL_CONTENT_CHECK_MAX_WAIT_MS} in all), with the line "Being checked – the upload finishes by itself";
 * then answers what the route said (the file, a conflict). A refusal (blocked bytes: 400) is handed on as it came.
 */
export const completeExternalDriveUploadAfterCheck = ({ complete, fileName, announce, wait = waitWithTimer, maxWaitMs = EXTERNAL_CONTENT_CHECK_MAX_WAIT_MS }: ExternalUploadCompletion): Promise<DriveExternalItemResponse> =>
  askWhileScanPending({
    ask: complete,
    isScanPending: isExternalUploadScanPending,
    retryAfterSecondsOf: answer => answer.retryAfterSeconds,
    noticeOf: answer => ({ driveExternalItemId: answer.item.id, purpose: 'UPLOAD', fileName, text: externalContentCheckTextOf('UPLOAD') }),
    announce,
    wait,
    maxWaitMs,
  });
