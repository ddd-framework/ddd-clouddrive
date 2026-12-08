#!/usr/bin/env node
// The package's text manifest (i18n-keys.json): every UI text of the drive screen with its key, context, the
// translator hint from i18n/hints.json and the files that use it. A host's text export merges it instead of scanning
// the package (the same format as @mgamadeus/ddd-admin-ui's manifest).
//
// Usage: node build-i18n-manifest.mjs [--check] [--dir <package dir>]
//   --dir    the package root (default: the repository's web folder this script belongs to); its `src/` is read
//   --check  exit 1 when the manifest on disk is missing, stale or unsorted, a key has no hint or a hint no key, or a
//            text call cannot be read (see below)
// English texts: a key's `text` is its source text, unless i18n/english-texts.json (key => English text) names another.
// A host's text export takes `text` as the English value, so a plural form asked with the source's singular as its key
// (`t('%count% folder', { context: 'other' })`) carries its English plural there ("%count% folders"). `--check` fails
// when such a text has no usage or other placeholders than its source text, and when a plural form other than `one`
// (context `zero`, `two`, `few`, `many`, `other`) has the same text as its `one` entry without a line in that file (a
// word that is the same in both forms is written there with that same text).
//
// The build copies the manifest and the hints into dist (scripts/copy-i18n-manifest.mjs); the package ships those.
//
// Scan rules (the same as the host export): string literals passed to `t()`, `translateText()` and `m()` with an
// optional `{ context }`, and `<Translate context>…</Translate>` elements; a file containing the marker
// `@translations-ignore-file` is skipped; tests are skipped. Key = text, or `${text}__${context}` with a context.
//
// The reader skips `//` and `/* */` comments (a call or a `<Translate>` in a comment is no key, a quote or brace in a
// comment does not end an options object) and regular expression literals (told from a division by the token before
// the `/`, on one line). The options object is read with balanced braces, so a call nested in the replacements of
// another call is a key of its own and only each call's top-level `context:` counts. `--check` names every call it
// cannot read: a first argument that starts like a text but is no plain literal (a template literal with a
// placeholder), a first argument that holds a text without being one (`t(flag ? 'Yes' : 'No')`), and an options
// object that does not close (a broken quote): such a text would be missing from the manifest or keyed without its
// context. The reader is the one of @mgamadeus/ddd-admin-ui's manifest script (0.15.2).
import { existsSync, readdirSync, readFileSync, statSync, writeFileSync } from 'node:fs';
import { dirname, join, relative, resolve, sep } from 'node:path';
import { fileURLToPath } from 'node:url';

const scriptDir = dirname(fileURLToPath(import.meta.url));
const dirFlag = process.argv.indexOf('--dir');
const ownPackageDir = join(scriptDir, '..');
const packageDir = resolve(dirFlag !== -1 ? process.argv[dirFlag + 1] : ownPackageDir);
const check = process.argv.includes('--check');

/** Order by code unit, never by locale: the manifest must come out the same on every machine. */
const compareKeys = (left, right) => (left < right ? -1 : left > right ? 1 : 0);

const sourceRoot = join(packageDir, 'src');
const manifestPath = join(packageDir, 'i18n-keys.json');
const hintsPath = join(packageDir, 'i18n', 'hints.json');
const englishTextsPath = join(packageDir, 'i18n', 'english-texts.json');
/** The plural categories (CLDR) besides `one`: a key with one of them as context is a plural form of its source text. */
const PLURAL_CONTEXTS_BESIDES_ONE = new Set(['zero', 'two', 'few', 'many', 'other']);
/** The placeholders of a text (`%count%`), sorted: an English text must keep those of its source text. */
const placeholdersOf = text => [...new Set(text.match(/%[A-Za-z0-9_]+%/g) ?? [])].sort().join(' ');
const metaPath = join(packageDir, 'package.json');

const LITERAL = String.raw`'(?:[^'\\\n]|\\.)*'|"(?:[^"\\\n]|\\.)*"|\x60(?:[^\x60\\$]|\\.)*\x60`;
/** The start of a call with a literal first argument; the options are read separately (they may hold nested calls). */
const CALL = new RegExp(String.raw`\b(?:t|translateText|m)\(\s*(${LITERAL})`, 'g');
/** Every text call: each must have been read by CALL, or its first argument must hold no text (the --check gate). */
const CALL_ANY = /\b(?:t|translateText|m)\(/g;
const CONTEXT = new RegExp(String.raw`^context\s*:\s*(${LITERAL})`);
const LITERAL_AT = new RegExp(`^(?:${LITERAL})`);
/** A literal that is no text (`t(label ?? '')`): an empty one. */
const EMPTY_LITERAL = /^(?:''|""|\x60\x60)$/;
const ELEMENT = /<Translate\b([^>]*)>([^<{}]+)<\/Translate>/g;
const ELEMENT_CONTEXT = /context=(?:"([^"]*)"|'([^']*)'|\{\s*['"]([^'"]*)['"]\s*\})/;
const IGNORE_MARKER = '@translations-ignore-file';

const unquote = literal =>
  literal
    .slice(1, -1)
    .replace(/\\n/g, '\n')
    .replace(/\\(.)/g, '$1');

const walk = dir =>
  readdirSync(dir).flatMap(name => {
    const path = join(dir, name);
    if (statSync(path).isDirectory()) return name === 'node_modules' ? [] : walk(path);
    return [path];
  });
const toPosix = path => path.split(sep).join('/');

/** Source files with the path the manifest names (source-relative, e.g. `screen/CloudDriveScreen.tsx`). */
const sourceFiles = () =>
  walk(sourceRoot)
    .filter(path => /\.(ts|tsx)$/.test(path) && !/\.test\.tsx?$/.test(path) && !path.endsWith('.d.ts'))
    .map(path => ({ path, name: toPosix(relative(sourceRoot, path)) }));

/** Words after which a `/` starts a regular expression, not a division. */
const REGEXP_AFTER_WORDS = new Set(['return', 'typeof', 'instanceof', 'in', 'of', 'new', 'delete', 'void', 'throw', 'case', 'do', 'else', 'yield', 'await']);
/** Characters after which a `/` starts a regular expression (`}` and `<` are left out: a block end, a JSX closing tag). */
const REGEXP_AFTER_CHARS = new Set([...'(,=:[!&|?;{+-*%~^']);

/**
 * The source with its comments and regular expression literals blanked (spaces; line breaks kept, so offsets and line
 * numbers stay). String and template literals stay as they are; the code inside `${…}` is read like any code. A quote
 * that does not close on its line (an apostrophe in JSX text) is read as a character, and a `/` is a regular expression
 * only when the token before it allows one and it closes on its line: either way the damage stays on that line.
 */
const maskCommentsAndRegExps = source => {
  const out = [...source];
  const blank = (from, to) => {
    for (let index = from; index < to; index++) if (out[index] !== '\n') out[index] = ' ';
  };
  /** `expression` marks the brace that closes a template's `${`. */
  const braces = [];
  let inTemplate = false;
  let previous = '';
  let previousWord = '';
  let index = 0;
  const skipTemplateText = () => {
    while (index < source.length) {
      const char = source[index];
      if (char === '\\') index += 2;
      else if (char === '\x60') {
        index++;
        inTemplate = false;
        previous = '\x60';
        previousWord = '';
        return;
      } else if (char === '$' && source[index + 1] === '{') {
        index += 2;
        braces.push('expression');
        inTemplate = false;
        previous = '{';
        previousWord = '';
        return;
      } else index++;
    }
  };
  while (index < source.length) {
    if (inTemplate) {
      skipTemplateText();
      continue;
    }
    const char = source[index];
    const next = source[index + 1];
    if (char === '/' && next === '/' && source[index - 1] !== ':') {
      const end = source.indexOf('\n', index);
      const stop = end === -1 ? source.length : end;
      blank(index, stop);
      index = stop;
      continue;
    }
    if (char === '/' && next === '*') {
      const end = source.indexOf('*/', index + 2);
      const stop = end === -1 ? source.length : end + 2;
      blank(index, stop);
      index = stop;
      continue;
    }
    if (char === "'" || char === '"') {
      const literal = LITERAL_AT.exec(source.slice(index));
      index += literal ? literal[0].length : 1;
      previous = literal ? char : 'a';
      previousWord = '';
      continue;
    }
    if (char === '\x60') {
      index++;
      inTemplate = true;
      continue;
    }
    if (char === '/') {
      const arrowBefore = previous === '>' && /=>\s*$/.test(source.slice(Math.max(0, index - 20), index));
      if (previous === '' || REGEXP_AFTER_CHARS.has(previous) || REGEXP_AFTER_WORDS.has(previousWord) || arrowBefore) {
        let end = index + 1;
        let inClass = false;
        let closed = false;
        while (end < source.length && source[end] !== '\n') {
          const inner = source[end];
          if (inner === '\\') end += 2;
          else if (inner === '[') (inClass = true), end++;
          else if (inner === ']') (inClass = false), end++;
          else if (inner === '/' && !inClass) {
            closed = true;
            break;
          } else end++;
        }
        if (closed) {
          end++;
          while (end < source.length && /[a-z]/.test(source[end])) end++;
          blank(index, end);
          index = end;
          previous = ')';
          previousWord = '';
          continue;
        }
      }
    }
    if (char === '{') braces.push('block');
    else if (char === '}' && braces.pop() === 'expression') {
      index++;
      inTemplate = true;
      continue;
    }
    if (/[A-Za-z0-9_$]/.test(char)) {
      const word = /^[A-Za-z0-9_$]+/.exec(source.slice(index, index + 64))[0];
      index += word.length;
      previous = 'a';
      previousWord = word;
      continue;
    }
    if (!/\s/.test(char)) {
      previous = char;
      previousWord = '';
    }
    index++;
  }
  return out.join('');
};

/**
 * The length of the string or template literal at `index` (a template with its `${…}` placeholders, nested literals
 * included), or -1 when it does not close (a quote breaks at the line end).
 */
const literalLengthAt = (source, index) => {
  if (source[index] !== '\x60') return LITERAL_AT.exec(source.slice(index, index + 4096))?.[0].length ?? -1;
  let cursor = index + 1;
  while (cursor < source.length) {
    const char = source[cursor];
    if (char === '\\') cursor += 2;
    else if (char === '\x60') return cursor + 1 - index;
    else if (char === '$' && source[cursor + 1] === '{') {
      let depth = 0;
      cursor += 2;
      while (cursor < source.length && !(source[cursor] === '}' && depth === 0)) {
        const inner = source[cursor];
        if (inner === "'" || inner === '"' || inner === '\x60') {
          const length = literalLengthAt(source, cursor);
          if (length === -1) return -1;
          cursor += length;
          continue;
        }
        if (inner === '{') depth++;
        else if (inner === '}') depth--;
        cursor++;
      }
      cursor++;
    } else cursor++;
  }
  return -1;
};

/**
 * The options object right after a call's first argument (`, { … }`), braces balanced and string literals skipped, so
 * a nested call in the replacements (`t('%files% in %folders%', { replacements: { folders: t('…', { count }) } })`)
 * neither ends the object early nor hides the inner call. Reads the masked source (no comments, no regular expressions).
 * Returns the `context:` literal of the object's top level, and `readable: false` when the object cannot be read to
 * its end (a quote that does not close): the call is then named by `--check` instead of being keyed without a context.
 */
const readContext = (source, from) => {
  const head = /^\s*,\s*\{/.exec(source.slice(from));
  if (!head) return { context: undefined, readable: true };
  let depth = 1;
  let index = from + head[0].length;
  let topLevelStart = true;
  let context;
  while (index < source.length && depth > 0) {
    const char = source[index];
    if (char === "'" || char === '"' || char === '\x60') {
      const length = literalLengthAt(source, index);
      if (length === -1) return { context: undefined, readable: false };
      index += length;
      topLevelStart = false;
      continue;
    }
    if (context === undefined && depth === 1 && topLevelStart && /[A-Za-z_]/.test(char)) {
      const match = CONTEXT.exec(source.slice(index));
      if (match) context = unquote(match[1]);
    }
    if (char === '{' || char === '(' || char === '[') depth++;
    else if (char === '}' || char === ')' || char === ']') depth--;
    topLevelStart = char === ',' || char === '{' ? true : /\s/.test(char) ? topLevelStart : false;
    index++;
  }
  return { context, readable: depth === 0 };
};

/**
 * Whether a call's first argument (from just after the `(` to its top-level `,` or `)`) holds a text at its top level
 * without being a plain literal: `t(flag ? 'Yes' : 'No')` does, `t(item.label)`, `t(label ?? '')` and
 * `t(LABELS['key'])` do not (a key in brackets or a call's argument is no text of this call).
 */
const firstArgumentHoldsText = (source, from) => {
  let depth = 0;
  let index = from;
  while (index < source.length) {
    const char = source[index];
    if (char === "'" || char === '"' || char === '\x60') {
      const length = literalLengthAt(source, index);
      if (depth === 0 && !(length !== -1 && EMPTY_LITERAL.test(source.slice(index, index + length)))) return true;
      index += length === -1 ? 1 : length;
      continue;
    }
    if (char === '(' || char === '[' || char === '{') depth++;
    else if (char === ')' || char === ']' || char === '}') {
      if (depth === 0) return false;
      depth--;
    } else if (char === ',' && depth === 0) return false;
    index++;
  }
  return false;
};

const lineOf = (source, index) => source.slice(0, index).split('\n').length;

const scan = ({ path, name }) => {
  const original = readFileSync(path, 'utf8');
  if (original.includes(IGNORE_MARKER)) return { usages: [], unread: [] };
  const source = maskCommentsAndRegExps(original);
  const usages = [];
  const unread = [];
  const readStarts = new Set();
  for (const match of source.matchAll(CALL)) {
    readStarts.add(match.index);
    const { context, readable } = readContext(source, match.index + match[0].length);
    if (!readable) {
      unread.push(`${name}:${lineOf(source, match.index)} (options object not read to its end)`);
      continue;
    }
    usages.push({ text: unquote(match[1]), context, file: name });
  }
  // JSX text may hold `//` (a URL): the element is read from the original, skipped only when it starts in a comment
  for (const match of original.matchAll(ELEMENT)) {
    if (source[match.index] !== '<') continue;
    const context = ELEMENT_CONTEXT.exec(match[1]);
    const text = match[2].replace(/\s+/g, ' ').trim();
    if (text) usages.push({ text, context: context ? (context[1] ?? context[2] ?? context[3]) : undefined, file: name });
  }
  // a call whose first argument starts like a text but was not read (a template literal with a placeholder, a broken
  // quote), or holds a text without being one (a condition), would be missing from the manifest and stay untranslated
  for (const match of source.matchAll(CALL_ANY)) {
    if (readStarts.has(match.index)) continue;
    const argumentStart = match.index + match[0].length;
    const first = /^\s*(.)/.exec(source.slice(argumentStart))?.[1];
    if (first === "'" || first === '"' || first === '\x60') unread.push(`${name}:${lineOf(source, match.index)} (no plain string literal as first argument)`);
    else if (firstArgumentHoldsText(source, argumentStart)) unread.push(`${name}:${lineOf(source, match.index)} (a text inside a computed first argument)`);
  }
  return { usages, unread };
};

const build = () => {
  const hints = existsSync(hintsPath) ? JSON.parse(readFileSync(hintsPath, 'utf8')) : {};
  const englishTextsOnDisk = existsSync(englishTextsPath) ? JSON.parse(readFileSync(englishTextsPath, 'utf8')) : {};
  const englishTextProblems = [];
  const englishTexts = {};
  for (const [key, englishText] of Object.entries(englishTextsOnDisk)) {
    if (typeof englishText === 'string') englishTexts[key] = englishText;
    else englishTextProblems.push(`English text of ${JSON.stringify(key)} is not a string`);
  }
  const meta = JSON.parse(readFileSync(metaPath, 'utf8'));
  const byKey = new Map();
  const scanned = sourceFiles().map(scan);
  const unreadCalls = scanned.flatMap(result => result.unread);
  for (const usage of scanned.flatMap(result => result.usages)) {
    const key = usage.context ? `${usage.text}__${usage.context}` : usage.text;
    const entry = byKey.get(key) ?? { key, text: usage.text, ...(usage.context ? { context: usage.context } : {}), files: new Set() };
    entry.files.add(usage.file);
    byKey.set(key, entry);
  }
  const keys = [...byKey.values()]
    .sort((left, right) => compareKeys(left.key, right.key))
    .map(entry => ({ ...entry, text: englishTexts[entry.key] ?? entry.text, hint: hints[entry.key] ?? '', files: [...entry.files].sort() }));
  const textOfKey = new Map(keys.map(entry => [entry.key, entry.text]));
  for (const [key, englishText] of Object.entries(englishTexts)) {
    const entry = byKey.get(key);
    if (!entry) englishTextProblems.push(`English text without a usage: ${JSON.stringify(key)}`);
    else if (placeholdersOf(englishText) !== placeholdersOf(entry.text)) {
      englishTextProblems.push(`English text of ${JSON.stringify(key)} has other placeholders than its source text`);
    }
  }
  for (const entry of keys) {
    if (!PLURAL_CONTEXTS_BESIDES_ONE.has(entry.context) || Object.hasOwn(englishTexts, entry.key)) continue;
    const singularKey = `${byKey.get(entry.key).text}__one`;
    if (textOfKey.has(singularKey) && textOfKey.get(singularKey) === entry.text) {
      englishTextProblems.push(
        `plural form ${JSON.stringify(entry.key)} has the English text of ${JSON.stringify(singularKey)}: name its plural in i18n/english-texts.json (the same text when the word is the same in both forms)`,
      );
    }
  }
  const missingHints = keys.filter(entry => entry.hint.trim() === '').map(entry => entry.key);
  const unusedHints = Object.keys(hints).filter(key => !byKey.has(key));
  return {
    manifest: { package: meta.name, version: meta.version, generatedBy: 'scripts/build-i18n-manifest.mjs', keys },
    missingHints,
    unusedHints,
    unreadCalls,
    englishTextProblems,
  };
};

const serialise = manifest => `${JSON.stringify(manifest, null, 2)}\n`;
const { manifest, missingHints, unusedHints, unreadCalls, englishTextProblems } = build();
const summary = `${manifest.keys.length} keys, ${missingHints.length} without a hint, ${unusedHints.length} hints without a usage`;

if (check) {
  const problems = [];
  if (!existsSync(manifestPath)) problems.push(`${toPosix(relative(packageDir, manifestPath))} missing`);
  else {
    const current = readFileSync(manifestPath, 'utf8');
    const keys = JSON.parse(current).keys ?? [];
    if (keys.some((entry, index) => index > 0 && compareKeys(keys[index - 1].key, entry.key) > 0)) problems.push('not sorted by key');
    if (current !== serialise(manifest)) problems.push('stale: differs from a fresh run');
  }
  for (const key of missingHints) problems.push(`no hint: ${JSON.stringify(key)}`);
  for (const call of unreadCalls) problems.push(`text call not read: ${call}`);
  problems.push(...englishTextProblems);
  if (unusedHints.length > 0) problems.push(`hints without a usage: ${unusedHints.map(key => JSON.stringify(key)).join(', ')}`);
  if (problems.length > 0) {
    console.log(`build-i18n-manifest: ${problems.join('; ')} (${summary})`);
    process.exit(1);
  }
  console.log(`build-i18n-manifest: ok (${summary})`);
} else {
  writeFileSync(manifestPath, serialise(manifest));
  console.log(`build-i18n-manifest: wrote ${toPosix(relative(packageDir, manifestPath))} (${summary})`);
}
