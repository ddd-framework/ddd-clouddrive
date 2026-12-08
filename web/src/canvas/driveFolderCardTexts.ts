// The texts of the `DriveFolder` card, the pure part: every word the card shows besides the folder's name and place
// (data, never translated) goes through one translation function with a key of the package's text manifest
// (`i18n-keys.json`, context `drive-folder-card`): the counts as ICU plurals (`{count, plural, one {# file} other
// {# files}}`, the form of the package's other plural keys), "More than %counts%" and "Opened". No React and no
// runtime import of `@mgamadeus/ddd-admin-ui` or `@mgamadeus/ddd-agents`, so the tests run without a DOM.
import type { DriveFolderWidgetFacts } from './cloudDriveFileCanvas.ts';

/** The options the card hands the translation function: the key's context, the count of a plural, the placeholders. */
export interface DriveFolderCardTranslateOptions {
  /** Always `drive-folder-card` (the key in the manifest is `<text>__drive-folder-card`). */
  context: string;
  /** The number an ICU plural text (`{count, plural, …}`) picks its form by; `#` in the form is that number. */
  count?: number;
  /** The `%name%` placeholders of the text. */
  replacements?: Record<string, string | number>;
}

/**
 * Translates the card's English texts: the shape of admin-ui's `translateText(text, { context, count, replacements })`
 * (the default), so it picks the plural form of an ICU text by `count` in the viewer's language and fills `#` and the
 * `%name%` placeholders. A host's own function answers the finished text.
 */
export type DriveFolderCardTranslate = (text: string, options: DriveFolderCardTranslateOptions) => string;

/** The context of every key of the card (`<text>__drive-folder-card` in `i18n-keys.json`). */
export const DRIVE_FOLDER_CARD_TEXT_CONTEXT = 'drive-folder-card';

/** What the card's counts line is built from besides the facts. */
export interface DriveFolderCardCountsOptions {
  /** The card's folder is open in the canvas: the line starts with "Opened". */
  isOpen: boolean;
  /** The translation function (admin-ui's `translateText` or the host's `translate`). */
  translate: DriveFolderCardTranslate;
  /** The files' size as the viewer reads it (admin-ui's `formatBytes`: number and unit, no words). */
  formatSize: (sizeBytes: number) => string;
}

/** The separator between the parts of the counts line (punctuation, not a word). */
export const DRIVE_FOLDER_CARD_PART_SEPARATOR = ' · ';

/**
 * The counts line of a `DriveFolder` card: "7 files · 2 folders · 3 MB", "More than …" when the folder holds more
 * than the card read, "Opened · …" while its canvas is open. Every word comes from `translate`; the folder count only
 * when the folder holds subfolders, the size only when it is above zero.
 */
export const buildDriveFolderCardCountsText = (facts: DriveFolderWidgetFacts, { isOpen, translate, formatSize }: DriveFolderCardCountsOptions): string => {
  // named `t` so the package's text manifest reads every key of the card from this file
  const t = translate;
  const countParts = [
    t('{count, plural, one {# file} other {# files}}', { count: facts.fileCount, context: 'drive-folder-card' }),
    facts.folderCount > 0 ? t('{count, plural, one {# folder} other {# folders}}', { count: facts.folderCount, context: 'drive-folder-card' }) : null,
    facts.filesSizeBytes !== null && facts.filesSizeBytes > 0 ? formatSize(facts.filesSizeBytes) : null,
  ].filter((part): part is string => part !== null);
  const counts = countParts.join(DRIVE_FOLDER_CARD_PART_SEPARATOR);
  const countsText = facts.hasMoreEntries ? t('More than %counts%', { replacements: { counts }, context: 'drive-folder-card' }) : counts;
  return isOpen ? `${t('Opened', { context: 'drive-folder-card' })}${DRIVE_FOLDER_CARD_PART_SEPARATOR}${countsText}` : countsText;
};

/**
 * The chat's text function (`AgentsEnvironment.texts` of `@mgamadeus/ddd-agents`, read with `useAgentsTexts()`): the
 * source the card's launcher part translates through. Its shape is `translate(key, replacements, context)`; a counted
 * text is a `%count%` key asked with its plural category (`one` / `other`) as the context, no ICU plural.
 */
export interface DriveFolderCardChatTexts {
  translate: (key: string, replacements?: Record<string, string | number>, context?: string) => string;
}

const FILE_COUNT_TEXT = '{count, plural, one {# file} other {# files}}';
const FOLDER_COUNT_TEXT = '{count, plural, one {# folder} other {# folders}}';

const fillCount = (text: string, count: number): string => text.split('%count%').join(String(count));

/**
 * The card's translation function on the chat's text function — the one place the two shapes meet. The ICU count
 * texts become the chat's counted keys `%count% file` / `%count% folder` (the key ddd-agents itself asks for file
 * counts), asked with `one` for a count of one and `other` else; a host function that answers the bare key for `other`
 * (no text of its own) gets the English plural. "More than %counts%" and "Opened" keep their context
 * `drive-folder-card`.
 */
export const buildDriveFolderCardTranslateOfChatTexts = (chatTexts: DriveFolderCardChatTexts): DriveFolderCardTranslate => {
  // named `t` so the package's text manifest reads the chat's keys with their contexts from this file
  const t = (text: string, options: DriveFolderCardTranslateOptions): string => chatTexts.translate(text, options.replacements, options.context);
  const pluralOrEnglish = (answer: string, singularKey: string, englishPlural: string, count: number): string =>
    answer === fillCount(singularKey, count) ? fillCount(englishPlural, count) : answer;
  return (text, options) => {
    const count = options.count ?? 0;
    const replacements = { ...options.replacements, count };
    if (text === FILE_COUNT_TEXT) {
      return count === 1
        ? t('%count% file', { replacements, context: 'one' })
        : pluralOrEnglish(t('%count% file', { replacements, context: 'other' }), '%count% file', '%count% files', count);
    }
    if (text === FOLDER_COUNT_TEXT) {
      return count === 1
        ? t('%count% folder', { replacements, context: 'one' })
        : pluralOrEnglish(t('%count% folder', { replacements, context: 'other' }), '%count% folder', '%count% folders', count);
    }
    return chatTexts.translate(text, options.replacements, options.context);
  };
};

/** What decides the card's translation function (`selectDriveFolderCardTranslate`). */
export interface DriveFolderCardTranslateSources {
  /** The host's explicit function (`translate` / `translateFolderCard`): wins over both defaults. */
  translate?: DriveFolderCardTranslate | null;
  /** The chat's text function when the chat has texts loaded (`useAgentsTexts()` other than ddd-agents' default), else `null`. */
  chatTexts: DriveFolderCardChatTexts | null;
  /** admin-ui's translation store (`useTranslate().t`): the default outside a chat with texts. */
  storeTranslate: DriveFolderCardTranslate;
}

/**
 * The card's translation function: the host's `translate`, else the chat's own text function (the launcher part's
 * source, so the card speaks the chat's language with no host step), else admin-ui's store.
 */
export const selectDriveFolderCardTranslate = ({ translate, chatTexts, storeTranslate }: DriveFolderCardTranslateSources): DriveFolderCardTranslate =>
  translate ?? (chatTexts !== null ? buildDriveFolderCardTranslateOfChatTexts(chatTexts) : storeTranslate);
