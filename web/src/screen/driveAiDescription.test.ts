import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import { driveAiDescriptionViewOf } from './driveAiDescription.ts';

describe('driveAiDescriptionViewOf', () => {
  it('maps the answer: text, date, model and language', () => {
    assert.deepEqual(
      driveAiDescriptionViewOf({
        text: '  A realistic watercolour shows a face in close-up.  ',
        generatedAt: '2026-12-14 09:30:00',
        model: 'TEST.VISION_MODEL',
        isAiGenerated: true,
        languageCode: 'en',
      }),
      { text: 'A realistic watercolour shows a face in close-up.', generatedAt: '2026-12-14 09:30:00', model: 'TEST.VISION_MODEL', languageCode: 'en' }
    );
  });

  it('keeps markup as plain text (the drawer renders text, never HTML)', () => {
    assert.equal(driveAiDescriptionViewOf({ text: '<img src=x onerror=alert(1)> **bold**' })?.text, '<img src=x onerror=alert(1)> **bold**');
  });

  it('answers null without a description, without text or for a broken value', () => {
    assert.equal(driveAiDescriptionViewOf(undefined), null);
    assert.equal(driveAiDescriptionViewOf(null), null);
    assert.equal(driveAiDescriptionViewOf({ text: '   ' }), null);
    assert.equal(driveAiDescriptionViewOf({ text: 42 as unknown as string }), null);
    assert.deepEqual(driveAiDescriptionViewOf({ text: 'A bicycle.', generatedAt: '', model: null }), { text: 'A bicycle.', generatedAt: null, model: null, languageCode: null });
  });
});
