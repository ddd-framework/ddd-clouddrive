import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import { driveReasonTextOf, driveRefusalTextOf, withDriveRefusalText, withDriveRefusalTexts } from './driveReasonTexts.ts';

const UNSAFE_NAME_TEXT = 'The name contains invisible or control characters. Please choose another name.';

const refused = (reasonCode: string) => ({
  status: 400,
  data: { error: '"rename" refused: a name cannot contain <U+202E>.', reasonCode },
});

describe('texts of refused names', () => {
  it('says a refused row with an unsafe name by its code', () => {
    assert.equal(driveReasonTextOf('NAME_UNSAFE_CHARACTERS', 'a name cannot contain <U+202E>'), UNSAFE_NAME_TEXT);
  });

  it('reads the text of a refused request by its code only', () => {
    assert.equal(driveRefusalTextOf(refused('NAME_UNSAFE_CHARACTERS')), UNSAFE_NAME_TEXT);
    assert.equal(driveRefusalTextOf(refused('NAME_TAKEN')), null);
    assert.equal(driveRefusalTextOf({ status: 400, data: { error: 'NAME_UNSAFE_CHARACTERS' } }), null);
    assert.equal(driveRefusalTextOf({ status: 'FETCH_ERROR', error: 'TypeError' }), null);
    assert.equal(driveRefusalTextOf(new Error('NAME_UNSAFE_CHARACTERS')), null);
    assert.equal(driveRefusalTextOf(null), null);
  });

  it('puts the text into the error and keeps status and code; other errors stay as they are', () => {
    assert.deepEqual(withDriveRefusalText(refused('NAME_UNSAFE_CHARACTERS')), {
      status: 400,
      data: { error: UNSAFE_NAME_TEXT, reasonCode: 'NAME_UNSAFE_CHARACTERS' },
    });
    const other = refused('ARCHIVE_EMPTY');
    assert.equal(withDriveRefusalText(other), other);
  });

  it('wraps every action: rejections and throws carry the text, results and missing actions stay', async () => {
    const actions = withDriveRefusalTexts({
      createFolder: async () => Promise.reject(refused('NAME_UNSAFE_CHARACTERS')),
      patchFile: () => {
        throw refused('NAME_UNSAFE_CHARACTERS');
      },
      moveFiles: async () => 'moved',
      trashFiles: async () => Promise.reject(refused('NAME_TAKEN')),
      checkUploadNames: undefined,
    });
    await assert.rejects(actions.createFolder(), (error: { data: { error: string } }) => error.data.error === UNSAFE_NAME_TEXT);
    assert.throws(() => actions.patchFile(), (error: { status: number; data: { error: string } }) => error.status === 400 && error.data.error === UNSAFE_NAME_TEXT);
    assert.equal(await actions.moveFiles(), 'moved');
    await assert.rejects(actions.trashFiles(), (error: { data: { error: string } }) => error.data.error.startsWith('"rename" refused'));
    assert.equal('checkUploadNames' in actions, true);
    assert.equal(actions.checkUploadNames, undefined);
  });
});
