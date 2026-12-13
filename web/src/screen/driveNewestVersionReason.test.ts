import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import { DRIVE_SCAN_LIMIT_REASON_CODE, driveNewestVersionReasonOf } from './driveFileMapping.ts';

describe('the typed reason of a newest version that is not current', () => {
  it('takes the code and the limit the service sends', () => {
    assert.deepEqual(
      driveNewestVersionReasonOf({ latestVersionStateReason: 'x', latestVersionStateReasonCode: 'SCAN_TOO_LARGE', latestVersionScanLimitBytes: 26214400 }),
      { newestVersionReasonCode: DRIVE_SCAN_LIMIT_REASON_CODE, newestVersionScanLimitBytes: 26214400 }
    );
  });

  it('reads a scan-limit reason of a service that sends no code', () => {
    assert.deepEqual(
      driveNewestVersionReasonOf({
        latestVersionStateReason: 'scan limit: too large for the malware scan (limit 26214400 bytes, file 69800000 bytes); stored and locked until a scan with a higher limit',
      }),
      { newestVersionReasonCode: DRIVE_SCAN_LIMIT_REASON_CODE, newestVersionScanLimitBytes: 26214400 }
    );
    assert.deepEqual(driveNewestVersionReasonOf({ latestVersionStateReason: 'scan limit: too large for the malware scan (file 69800000 bytes)' }), {
      newestVersionReasonCode: DRIVE_SCAN_LIMIT_REASON_CODE,
      newestVersionScanLimitBytes: null,
    });
  });

  it('leaves other reasons without a code', () => {
    assert.deepEqual(driveNewestVersionReasonOf({ latestVersionStateReason: 'refused by the type policy of the space' }), {
      newestVersionReasonCode: null,
      newestVersionScanLimitBytes: null,
    });
    assert.deepEqual(driveNewestVersionReasonOf({}), { newestVersionReasonCode: null, newestVersionScanLimitBytes: null });
  });
});
