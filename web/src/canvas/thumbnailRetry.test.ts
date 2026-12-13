import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import { THUMBNAIL_RETRY_DELAYS_MS, thumbnailRetryDelayMsOf } from './thumbnailRetry.ts';

describe('thumbnailRetryDelayMsOf', () => {
  it('waits longer after each failure and gives up after the last try', () => {
    assert.equal(thumbnailRetryDelayMsOf(0), null);
    assert.deepEqual([1, 2, 3].map(thumbnailRetryDelayMsOf), [...THUMBNAIL_RETRY_DELAYS_MS]);
    assert.equal(thumbnailRetryDelayMsOf(THUMBNAIL_RETRY_DELAYS_MS.length + 1), null);
    assert.ok(THUMBNAIL_RETRY_DELAYS_MS.every((delayMs, index) => index === 0 || delayMs > THUMBNAIL_RETRY_DELAYS_MS[index - 1]!));
  });
});
