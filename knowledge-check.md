# Knowledge check 0.17.2

Version: 0.17.2
Since: v0.17.1

## Changelog entries

- **Fix: the `other` plural entries of the chat's counts carried the English singular.** In `i18n-keys.json` (and `dist/`), `%count% file__other` and `%count% folder__other` had the `text` "%count% file" / "%count% folder" (the key is the source text of the `t()` call), and a host export takes `text` as the English value, so English screens showed "2 folder". The manifest builder now takes a per-key English text from `web/i18n/english-texts.json`; the two `other` entries carry "%count% files" / "%count% folders". `pnpm i18n:check` fails when a plural form other than `one` has the English text of its `one` entry without a line in that file (the same text there declares a word that is the same in both forms), and on an English text without a usage or with other placeholders than its source text. No other entry of the manifest was affected. — references/web-screen-and-places.md (manifest paragraph of the wiring checklist: the new check rule and `web/i18n/english-texts.json`); web/README.md ("Texts": `text` is the English value, the `other` entries' plurals, the three new check rules); SKILL.md (new troubleshooting row "an English chat shows \"2 folder\""); CHANGELOG host step 1 (re-run the export and correct the stored English value).

## New symbols

None: no public symbol is new since v0.17.1.

## Knowledge pass (a fresh session, not the one that built the change)

Done by a session that did not build the change, over `git diff v0.17.1..HEAD` and `## Unreleased`.

- **Skill description:** unchanged; it already names the npm screen and the chat widget `DriveFolder`, and the
  symptom sits in a troubleshooting row. No new skill.
- **References and READMEs updated:** references/web-screen-and-places.md and web/README.md by the change; SKILL.md
  troubleshooting row added in this pass (the symptom "2 folder" in an English chat had no row; the row of 0.17.1
  covers only a translated chat).
- **Stale knowledge removed:** none found. No symbol renamed or removed; a grep for `%count% file__other` /
  `%count% folder__other` over `.claude`, README.md and web/README.md finds no statement that their English text is
  the singular.
- **ddd-standards check:** build tooling and texts only; no token, link, secret, setting or foreign input.
- **Trigger questions** (fresh-session choice: `ddd-module-clouddrive-specialist`, routed to the troubleshooting row
  and references/web-screen-and-places.md / web/README.md "Texts"):
  - "Our English chat shows '2 folder' on the drive folder card. Where does that come from and how do we fix it?"
    (the export's stored English value of `%count% folder__other`; from 0.17.2 the manifest carries "%count% folders";
    re-run the export and correct the stored value)
  - "`pnpm i18n:check` in the clouddrive web package says a plural form has the English text of its `one` entry. What
    do I do?" (add the key's English plural to `web/i18n/english-texts.json`; the same text when the word is the same
    in both forms)

## Review findings

Fixed in this pass:

- **Non-string English text crashed the check (`fix(web)` commit):** a value other than a string in
  `english-texts.json` threw a `TypeError` in `placeholdersOf()` (the check printed a stack trace) and, without
  `--check`, would have written the value into the manifest. It is now named as a problem ("English text of … is not
  a string") and not used as the entry's text.

Checked, no defect:

- **Published manifest:** after `pnpm build`, `dist/i18n-keys.json` carries "%count% files" / "%count% folders" for
  the two `other` entries; the `one` entries keep the singular.
- **Build-only:** `english-texts.json` is read only by `scripts/build-i18n-manifest.mjs`; `copy-i18n-manifest.mjs`
  copies only `i18n-keys.json` and `i18n/hints.json` into `dist`, and `package.json` `files` ships `dist`,
  README.md and LICENSE, so it is not in the package and nothing reads it at runtime.
- **The check, tried on a scratch copy:** an empty file fails with the plural rule for both keys (and a stale
  manifest); an override without a usage, and one with other placeholders (`%n%` for `%count%`), fail with their own
  message; the real file passes. Not over-strict: the plural rule needs a `__one` sibling of the same source text with
  the same English text, so a context named `other` without a `one` form is not touched, and a word that is the same
  in both forms is declared by writing that text. Placeholders are compared as sets, so reordering them is allowed.

Open (not fixed here):

- An override of a `__one` entry is not compared with its plural forms (e.g. a `one` text set to the plural); none
  exists, and the reviewer of such a line sees it.

## Checks

- `php -l` over src, config, tests: clean; `vendor/bin/phpunit`: 628 tests OK (76 skipped, server-backed and
  version-bound); `php vendor/bin/ddd-server-messages build --check`: 89 messages, 0 problems.
- `web/`: `pnpm typecheck` clean; `pnpm test` 309 tests OK; `pnpm i18n:check` 231 keys OK (0 without a hint);
  `pnpm build` OK.
- `vendor/bin/ddd-knowledge-check release --since v0.17.1 --dir .`: 0 new symbols, 839 symbols and 21 links checked,
  0 findings; the only complaint is the version (`composer.json` still 0.17.1 before the bump).
