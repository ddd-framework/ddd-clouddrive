import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import { externalDriveListFailureOf, externalDriveReasonCodeOf, isExternalDriveItemGone, isExternalDrivePlaceReason } from './externalDriveFailures.ts';

const failed = (status: number, reasonCode: string, error = 'some sentence the client never reads') => ({
  status,
  data: { error, reasonCode, agentConnectionId: 5, driveSpaceId: 8861, driveExternalItemId: null },
});

describe('external drive read failures', () => {
  it('reads the reason code of an RTK Query error, nothing else', () => {
    assert.equal(externalDriveReasonCodeOf(failed(404, 'FOLDER_NOT_FOUND_AT_PROVIDER')), 'FOLDER_NOT_FOUND_AT_PROVIDER');
    assert.equal(externalDriveReasonCodeOf({ status: 500, data: { error: 'FOLDER_NOT_FOUND_AT_PROVIDER' } }), null);
    assert.equal(externalDriveReasonCodeOf({ status: 'FETCH_ERROR', error: 'TypeError' }), null);
    assert.equal(externalDriveReasonCodeOf(undefined), null);
  });

  it('maps the list codes to their states and leaves the rest to the general error', () => {
    assert.equal(externalDriveListFailureOf('PROVIDER_UNAVAILABLE')?.kind, 'unavailable');
    assert.equal(externalDriveListFailureOf('FOLDER_NOT_FOUND_AT_PROVIDER')?.kind, 'folderMissing');
    assert.equal(externalDriveListFailureOf('ACCESS_DENIED_AT_PROVIDER')?.kind, 'noAccess');
    assert.equal(externalDriveListFailureOf('CONNECTION_EXPIRED'), null);
    assert.equal(externalDriveListFailureOf(null), null);
  });

  it('sends the codes of the place itself to the lock and a gone file out of the list', () => {
    for (const code of ['CONNECTION_EXPIRED', 'CONNECTION_PAUSED', 'CONNECTION_ERROR', 'ROOT_GONE']) assert.equal(isExternalDrivePlaceReason(code), true, code);
    for (const code of ['ACCESS_DENIED_AT_PROVIDER', 'PROVIDER_UNAVAILABLE', 'FOLDER_NOT_FOUND_AT_PROVIDER', null]) assert.equal(isExternalDrivePlaceReason(code), false, String(code));
    assert.equal(isExternalDriveItemGone('ITEM_NOT_FOUND_AT_PROVIDER'), true);
    assert.equal(isExternalDriveItemGone('FOLDER_NOT_FOUND_AT_PROVIDER'), false);
  });
});
