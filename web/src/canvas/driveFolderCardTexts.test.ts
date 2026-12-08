import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';

import { setTranslations, translateText } from '@mgamadeus/ddd-admin-ui/i18n';
import type { DriveFolderWidgetFacts } from './cloudDriveFileCanvas.ts';
import {
  buildDriveFolderCardCountsText,
  DRIVE_FOLDER_CARD_PART_SEPARATOR,
  DRIVE_FOLDER_CARD_TEXT_CONTEXT,
  type DriveFolderCardTranslateOptions,
} from './driveFolderCardTexts.ts';

interface ManifestEntry {
  key: string;
  text: string;
  context?: string;
}

const manifest = JSON.parse(readFileSync(new URL('../../i18n-keys.json', import.meta.url), 'utf8')) as { keys: ManifestEntry[] };
const manifestKeys = new Set(manifest.keys.map(entry => entry.key));

const facts = (fields: Partial<DriveFolderWidgetFacts> = {}): DriveFolderWidgetFacts => ({
  fileCount: 7,
  folderCount: 2,
  filesSizeBytes: 3_000_000,
  hasMoreEntries: false,
  thumbnails: [],
  ...fields,
});

const SIZE_TEXT = '2.9 MB';

/** A translation function that records every call and answers a marker no English word survives in. */
const recordingTranslate = () => {
  const calls: { text: string; options: DriveFolderCardTranslateOptions; answer: string }[] = [];
  const translate = (text: string, options: DriveFolderCardTranslateOptions): string => {
    const answer = `⟦${calls.length}⟧`;
    calls.push({ text, options, answer });
    return answer;
  };
  return { calls, translate };
};

const VARIANTS: { name: string; facts: DriveFolderWidgetFacts; isOpen: boolean }[] = [
  { name: 'files only', facts: facts({ folderCount: 0, filesSizeBytes: 0 }), isOpen: false },
  { name: 'files, folders and size', facts: facts(), isOpen: false },
  { name: 'more entries than read', facts: facts({ hasMoreEntries: true }), isOpen: false },
  { name: 'open in the canvas', facts: facts({ hasMoreEntries: true }), isOpen: true },
  { name: 'one file, one folder', facts: facts({ fileCount: 1, folderCount: 1 }), isOpen: true },
];

describe('the texts of the DriveFolder card', () => {
  for (const variant of VARIANTS) {
    it(`asks every text through the translation function with a key of i18n-keys.json (${variant.name})`, () => {
      const { calls, translate } = recordingTranslate();
      const shown = buildDriveFolderCardCountsText(variant.facts, { isOpen: variant.isOpen, translate, formatSize: () => SIZE_TEXT });
      assert.ok(calls.length > 0);
      for (const call of calls) {
        assert.equal(call.options.context, DRIVE_FOLDER_CARD_TEXT_CONTEXT);
        assert.ok(manifestKeys.has(`${call.text}__${call.options.context}`), `"${call.text}" is not in i18n-keys.json`);
        if (call.text.startsWith('{count, plural,')) assert.equal(typeof call.options.count, 'number', `"${call.text}" is asked without its count`);
      }
      // what is left once the translated answers, the size and the separators are taken out: nothing
      let rest = shown;
      for (const call of calls) rest = rest.split(call.answer).join('');
      rest = rest.split(SIZE_TEXT).join('').split(DRIVE_FOLDER_CARD_PART_SEPARATOR).join('');
      assert.equal(rest, '', `the card shows "${rest}" without translating it`);
    });
  }

  it('hands the counts to the plural texts and the joined counts to "More than"', () => {
    const { calls, translate } = recordingTranslate();
    buildDriveFolderCardCountsText(facts({ hasMoreEntries: true }), { isOpen: false, translate, formatSize: () => SIZE_TEXT });
    assert.deepEqual(
      calls.map(call => [call.text, call.options.count ?? null]),
      [
        ['{count, plural, one {# file} other {# files}}', 7],
        ['{count, plural, one {# folder} other {# folders}}', 2],
        ['More than %counts%', null],
      ]
    );
    assert.equal(calls[2]?.options.replacements?.counts, `⟦0⟧ · ⟦1⟧ · ${SIZE_TEXT}`);
  });

  it('translates the counts with their plural forms through admin-ui’s store (Romanian: one, few, other)', () => {
    setTranslations('ro', 'FORMAL', {
      '{count, plural, one {# file} other {# files}}__drive-folder-card': '{count, plural, one {# fișier} few {# fișiere} other {# de fișiere}}',
      '{count, plural, one {# folder} other {# folders}}__drive-folder-card': '{count, plural, one {# dosar} few {# dosare} other {# de dosare}}',
      'More than %counts%__drive-folder-card': 'Mai mult de %counts%',
      'Opened__drive-folder-card': 'Deschis',
    });
    try {
      const formatSize = () => '3 MB';
      assert.equal(buildDriveFolderCardCountsText(facts({ fileCount: 1, folderCount: 0 }), { isOpen: false, translate: translateText, formatSize }), '1 fișier · 3 MB');
      assert.equal(buildDriveFolderCardCountsText(facts({ fileCount: 3, folderCount: 2 }), { isOpen: false, translate: translateText, formatSize }), '3 fișiere · 2 dosare · 3 MB');
      assert.equal(
        buildDriveFolderCardCountsText(facts({ fileCount: 21, folderCount: 20, hasMoreEntries: true }), { isOpen: true, translate: translateText, formatSize }),
        'Deschis · Mai mult de 21 de fișiere · 20 de dosare · 3 MB'
      );
    } finally {
      setTranslations('en', 'FORMAL', {});
    }
  });

  it('declares the card’s keys as ICU plurals, the form of the package’s other plural keys', () => {
    for (const key of ['{count, plural, one {# file} other {# files}}__drive-folder-card', '{count, plural, one {# folder} other {# folders}}__drive-folder-card']) {
      const entry = manifest.keys.find(candidate => candidate.key === key);
      assert.ok(entry, `${key} is missing from i18n-keys.json`);
      assert.equal(entry.context, DRIVE_FOLDER_CARD_TEXT_CONTEXT);
      assert.match(entry.text, /^\{count, plural, one \{[^{}]*\} other \{[^{}]*\}\}$/);
    }
  });

  it('leaves no text of its own in the card component: its words come from buildDriveFolderCardCountsText', () => {
    // the code without its comments (a doc comment may name the translate function)
    const source = readFileSync(new URL('./DriveFolderConversationWidget.tsx', import.meta.url), 'utf8')
      .replace(/\/\*[\s\S]*?\*\//g, '')
      .replace(/^\s*\/\/.*$/gm, '');
    // no translate call and no counts text built beside the pure builder
    assert.doesNotMatch(source, /\bt\(\s*['"`]/);
    assert.doesNotMatch(source, /translateText\(/);
    assert.match(source, /buildDriveFolderCardCountsText\(facts, \{ isOpen, translate: translate \?\? t, formatSize: formatBytes \}\)/);
  });
});
