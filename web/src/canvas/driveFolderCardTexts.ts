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
