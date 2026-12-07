import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import {
  cloudDriveHeadTextOf,
  cloudDriveHeadTitleOf,
  cloudDriveSiblingSpacesOf,
  externalDriveConnectionChipLabelOf,
  fillCloudDriveHeadText,
} from './cloudDriveHeadTexts.ts';

const OPTIONS = {
  groups: { WORLD: { eyebrow: 'World · %parent%', tile: 'world' as const }, LIBRARY: { eyebrow: 'Drive · Library', audience: 'All admins' } },
  roles: { INTERNAL: { audience: 'Admins only', audienceTone: 'neutral' as const, tile: 'internal' as const } },
  switchRoles: ['INTERNAL', 'SHARED'],
};

describe('head texts', () => {
  it('takes the group text with the role fields over it', () => {
    assert.deepEqual(cloudDriveHeadTextOf({ displayGroup: 'WORLD', roleKey: 'INTERNAL' }, OPTIONS), {
      eyebrow: 'World · %parent%',
      tile: 'internal',
      audience: 'Admins only',
      audienceTone: 'neutral',
    });
    assert.equal(cloudDriveHeadTextOf({ displayGroup: 'UNKNOWN', roleKey: null }, OPTIONS), null);
  });

  it('fills the parent and the name', () => {
    assert.equal(fillCloudDriveHeadText('World · %parent% · %name%', { parentLabel: 'Riverside Club', roleLabel: 'Internal', displayName: 'x' }), 'World · Riverside Club · Internal');
  });
});

describe('head title', () => {
  it('joins the parent and the role for a switched space', () => {
    const space = { parentLabel: 'Riverside Club', roleLabel: 'Internal', roleKey: 'INTERNAL', displayName: 'World · Riverside Club' };
    assert.equal(cloudDriveHeadTitleOf(space, OPTIONS.switchRoles), 'Riverside Club · Internal');
    assert.equal(cloudDriveHeadTitleOf({ ...space, roleKey: 'CAMPAIGN', roleLabel: 'Summer ride' }, OPTIONS.switchRoles), 'Summer ride');
    assert.equal(cloudDriveHeadTitleOf({ parentLabel: null, roleLabel: null, roleKey: null, displayName: 'Library' }), 'Library');
  });
});

describe('siblings of the switch', () => {
  it('lists the switched roles of the same parent in order', () => {
    const spaces = [
      { id: 2, parentGroupKey: 'world:7', roleKey: 'SHARED' },
      { id: 1, parentGroupKey: 'world:7', roleKey: 'INTERNAL' },
      { id: 3, parentGroupKey: 'world:7', roleKey: 'CAMPAIGN' },
      { id: 4, parentGroupKey: 'world:8', roleKey: 'INTERNAL' },
    ];
    assert.deepEqual(
      cloudDriveSiblingSpacesOf(spaces[0], spaces, OPTIONS.switchRoles).map(space => space.id),
      [1, 2]
    );
    assert.deepEqual(cloudDriveSiblingSpacesOf(spaces[2], spaces, OPTIONS.switchRoles), []);
  });
});

describe('connection chip', () => {
  it('names an unusable connection', () => {
    assert.equal(externalDriveConnectionChipLabelOf('CONNECTED'), null);
    assert.equal(externalDriveConnectionChipLabelOf('EXPIRED'), 'Connection expired');
    assert.equal(externalDriveConnectionChipLabelOf('GRANT_REVOKED'), 'Access revoked');
  });
});
