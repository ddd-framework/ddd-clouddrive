import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import { buildCloudDriveRequests } from '../requests.ts';

describe('copy from our drive into a connected drive ("save in Google Drive")', () => {
  it('posts the files of our drive and the target folder to the connected drive route', () => {
    const requests = buildCloudDriveRequests('/api/admin/common/cloudDrive/', '/api/admin/common/cloudDrive/external');
    assert.deepEqual(requests.externalCopyFromDrive({ driveSpaceId: 101, driveNodeIds: [901, 902], targetParentItemId: 7 }), {
      url: '/api/admin/common/cloudDrive/external/spaces/101/items/copyFromDrive',
      method: 'POST',
      body: { driveNodeIds: [901, 902], targetParentItemId: 7 },
    });
  });
});
