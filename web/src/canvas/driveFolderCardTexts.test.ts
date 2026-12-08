import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';

import { setTranslations, translateText } from '@mgamadeus/ddd-admin-ui/i18n';
import type { DriveFolderWidgetFacts } from './cloudDriveFileCanvas.ts';
import {
  buildDriveFolderCardCountsText,
  buildDriveFolderCardTranslateOfChatTexts,
  DRIVE_FOLDER_CARD_PART_SEPARATOR,
  DRIVE_FOLDER_CARD_TEXT_CONTEXT,
  type DriveFolderCardChatTexts,
  type DriveFolderCardTranslateOptions,
  selectDriveFolderCardTranslate,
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
    assert.match(source, /buildDriveFolderCardCountsText\(facts, \{ isOpen, translate: cardTranslate, formatSize: formatBytes \}\)/);
    // the default is the chat's own text function (the launcher part's source) once the chat has texts loaded
    assert.match(source, /const agentsTexts = useAgentsTexts\(\);/);
    assert.match(source, /selectDriveFolderCardTranslate\(\{ translate, chatTexts: agentsTexts === DEFAULT_AGENTS_TEXTS \? null : agentsTexts, storeTranslate: t \}\)/);
  });
});

/** A chat text function as a host sets it (`AgentsEnvironment.texts`): its dictionary keyed `<key>__<context>`, else the key. */
const chatTextsOf = (dictionary: Record<string, string>): DriveFolderCardChatTexts & { calls: [string, string | undefined][] } => {
  const calls: [string, string | undefined][] = [];
  return {
    calls,
    translate: (key, replacements, context) => {
      calls.push([key, context]);
      const text = dictionary[context ? `${key}__${context}` : key] ?? dictionary[key] ?? key;
      return text.replace(/%([A-Za-z0-9_]+)%/g, (placeholder, name: string) => (replacements && name in replacements ? String(replacements[name]) : placeholder));
    },
  };
};

const ROMANIAN_CHAT_TEXTS = {
  '%count% file__one': '%count% fișier',
  '%count% file__other': '%count% fișiere',
  '%count% folder__one': '%count% dosar',
  '%count% folder__other': '%count% dosare',
  'More than %counts%__drive-folder-card': 'Mai mult de %counts%',
  'Opened__drive-folder-card': 'Deschis',
};

describe('the default translation of the DriveFolder card', () => {
  const formatSize = () => '3 MB';

  it('speaks the chat’s language inside a chat with texts, with no host option', () => {
    const chatTexts = chatTextsOf(ROMANIAN_CHAT_TEXTS);
    // admin-ui's store holds no Romanian: the card must not go there
    const translate = selectDriveFolderCardTranslate({ translate: null, chatTexts, storeTranslate: translateText });
    assert.equal(buildDriveFolderCardCountsText(facts({ fileCount: 1, folderCount: 1 }), { isOpen: false, translate, formatSize }), '1 fișier · 1 dosar · 3 MB');
    assert.equal(
      buildDriveFolderCardCountsText(facts({ fileCount: 7, folderCount: 2, hasMoreEntries: true }), { isOpen: true, translate, formatSize }),
      'Deschis · Mai mult de 7 fișiere · 2 dosare · 3 MB'
    );
    // the chat's shape: `%count%` keys with the plural category, the card's context for the other texts
    assert.deepEqual(chatTexts.calls.slice(-4), [
      ['%count% file', 'other'],
      ['%count% folder', 'other'],
      ['More than %counts%', DRIVE_FOLDER_CARD_TEXT_CONTEXT],
      ['Opened', DRIVE_FOLDER_CARD_TEXT_CONTEXT],
    ]);
  });

  it('reads English plurals from a chat function that answers its keys unchanged', () => {
    const translate = buildDriveFolderCardTranslateOfChatTexts(chatTextsOf({}));
    assert.equal(buildDriveFolderCardCountsText(facts({ fileCount: 7, folderCount: 2 }), { isOpen: false, translate, formatSize }), '7 files · 2 folders · 3 MB');
    assert.equal(buildDriveFolderCardCountsText(facts({ fileCount: 1, folderCount: 1 }), { isOpen: false, translate, formatSize }), '1 file · 1 folder · 3 MB');
  });

  it('lets the host’s translate win over the chat’s texts', () => {
    const chatTexts = chatTextsOf(ROMANIAN_CHAT_TEXTS);
    const hostTranslate = (text: string, options: DriveFolderCardTranslateOptions) => `host:${text}:${options.count ?? ''}`;
    const translate = selectDriveFolderCardTranslate({ translate: hostTranslate, chatTexts, storeTranslate: translateText });
    assert.equal(
      buildDriveFolderCardCountsText(facts({ fileCount: 3, folderCount: 0, filesSizeBytes: 0 }), { isOpen: false, translate, formatSize }),
      'host:{count, plural, one {# file} other {# files}}:3'
    );
    assert.equal(chatTexts.calls.length, 0);
  });

  it('uses admin-ui’s store outside a chat with texts', () => {
    setTranslations('ro', 'FORMAL', {
      '{count, plural, one {# file} other {# files}}__drive-folder-card': '{count, plural, one {# fișier} few {# fișiere} other {# de fișiere}}',
    });
    try {
      const translate = selectDriveFolderCardTranslate({ translate: null, chatTexts: null, storeTranslate: translateText });
      assert.equal(buildDriveFolderCardCountsText(facts({ fileCount: 21, folderCount: 0 }), { isOpen: false, translate, formatSize }), '21 de fișiere · 3 MB');
    } finally {
      setTranslations('en', 'FORMAL', {});
    }
  });

  it('lists the chat’s counted keys in i18n-keys.json with their plural categories', () => {
    for (const key of ['%count% file__one', '%count% file__other', '%count% folder__one', '%count% folder__other']) {
      assert.ok(manifestKeys.has(key), `${key} is missing from i18n-keys.json`);
    }
  });
});
