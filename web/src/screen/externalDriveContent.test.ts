import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import {
  EXTERNAL_CONTENT_CHECK_MAX_WAIT_MS,
  externalContentCheckTextOf,
  externalContentRetryDelayMsOf,
  isExternalContentPending,
  requestExternalDriveContentGrant,
} from './externalDriveContent.ts';
import type { DriveExternalContentArg, DriveExternalContentResponse } from '../types.ts';

describe('the content of a connected drive while its malware check runs', () => {
  it('waits the time the server names, within bounds', () => {
    assert.equal(externalContentRetryDelayMsOf(3), 3000);
    assert.equal(externalContentRetryDelayMsOf(null), 3000, 'none named: three seconds');
    assert.equal(externalContentRetryDelayMsOf(0), 1000, 'never hammers');
    assert.equal(externalContentRetryDelayMsOf(600), 15000, 'never sleeps for minutes');
    assert.equal(externalContentRetryDelayMsOf(Number.NaN), 3000);
  });

  it('reads PENDING as the waiting state and a grant without state as ready', () => {
    assert.equal(isExternalContentPending({ state: 'PENDING', reasonCode: 'SCAN_PENDING', retryAfterSeconds: 3 }), true);
    assert.equal(isExternalContentPending({ state: 'READY', grant: { purpose: 'INLINE', url: '/x', fileName: 'a' } }), false);
    assert.equal(isExternalContentPending({ grant: { purpose: 'INLINE', url: '/x', fileName: 'a' } }), false);
  });

  it('says what happens in plain words, by purpose', () => {
    assert.equal(externalContentCheckTextOf('INLINE'), 'Being checked – the preview opens by itself');
    assert.equal(externalContentCheckTextOf('DOWNLOAD'), 'Being checked – the download starts by itself');
  });

  it('asks again until the grant comes, without a waiting line when the first answer is ready', async () => {
    const answers: DriveExternalContentResponse[] = [{ state: 'READY', grant: { purpose: 'DOWNLOAD', url: '/drive/content/t', fileName: 'Report.pdf' } }];
    const requests: DriveExternalContentArg[] = [];
    let announced = 0;
    const grant = await requestExternalDriveContentGrant({
      request: async arg => {
        requests.push(arg);
        return answers[requests.length - 1] as DriveExternalContentResponse;
      },
      arg: { driveExternalItemId: 7, purpose: 'DOWNLOAD' },
      fileName: 'Report.pdf',
      announce: () => {
        announced += 1;
        return () => undefined;
      },
      wait: async () => undefined,
    });
    assert.equal(grant.url, '/drive/content/t');
    assert.equal(requests.length, 1);
    assert.equal(announced, 0, 'nothing to wait for, nothing shown');
  });

  it('stops at the bound of about two minutes', async () => {
    let waitedMs = 0;
    await assert.rejects(
      requestExternalDriveContentGrant({
        request: async () => ({ state: 'PENDING', reasonCode: 'SCAN_PENDING', retryAfterSeconds: 7 }),
        arg: { driveExternalItemId: 7, purpose: 'INLINE' },
        fileName: 'Report.pdf',
        wait: async ms => {
          waitedMs += ms;
        },
      }),
      /takes longer than usual/
    );
    assert.ok(waitedMs <= EXTERNAL_CONTENT_CHECK_MAX_WAIT_MS);
    assert.ok(waitedMs > EXTERNAL_CONTENT_CHECK_MAX_WAIT_MS - 7000);
  });
});
