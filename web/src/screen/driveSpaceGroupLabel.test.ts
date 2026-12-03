import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import { driveSpaceGroupLabelBesideNameOf } from './driveFileMapping.ts';

describe('group label beside a space name', () => {
  it('drops a group label that only repeats the name', () => {
    assert.equal(driveSpaceGroupLabelBesideNameOf('Library', 'Library'), null);
    assert.equal(driveSpaceGroupLabelBesideNameOf('Library', ' library '), null);
  });
  it('keeps a different group label, trimmed', () => {
    assert.equal(driveSpaceGroupLabelBesideNameOf('Riverside Club', ' Clubs '), 'Clubs');
  });
  it('has none without a group label', () => {
    assert.equal(driveSpaceGroupLabelBesideNameOf('Library', null), null);
    assert.equal(driveSpaceGroupLabelBesideNameOf('Library', ''), null);
  });
});
