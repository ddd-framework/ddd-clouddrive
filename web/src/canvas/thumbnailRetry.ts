/**
 * A thumbnail that failed to load (the drive was busy: the host answered 503 with `Retry-After`) is tried again a few
 * times, its file type shown meanwhile; after the last try the type stays. An `<img>` cannot read the status, so every
 * failure waits the same schedule.
 */
export const THUMBNAIL_RETRY_DELAYS_MS: readonly number[] = [2000, 5000, 10000];

/** The wait before the next try after `failedAttempts` failures (1 = the first load failed); null = give up. */
export const thumbnailRetryDelayMsOf = (failedAttempts: number): number | null =>
  failedAttempts >= 1 ? (THUMBNAIL_RETRY_DELAYS_MS[failedAttempts - 1] ?? null) : null;
