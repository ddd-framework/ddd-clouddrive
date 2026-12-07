# Knowledge check 0.15.10

Version: 0.15.10
Since: v0.15.9

## Changelog entries

- **Fixed: a refused name read as the server's English sentence on the drive screen** (the reason text
  `NAME_UNSAFE_CHARACTERS` in `web/src/screen/driveReasonTexts.ts`, used by `driveReasonTextOf()` for skipped rows
  and by `driveRefusalTextOf()` / `withDriveRefusalText()` for refused requests; both adapters wrap their actions,
  `externalDriveCopy.ts` reads it first) — CHANGELOG.md; references/web-screen-and-places.md ("Refused requests");
  references/web-exports.md (the row of `driveRefusalTextOf()`, `withDriveRefusalText()`)
- Host step: none (CHANGELOG.md says so; the host's text export picks up the new key from `web/i18n-keys.json`)

## New symbols

- `driveRefusalTextOf()`, `withDriveRefusalText()` (exports of `@mgamadeus/ddd-clouddrive/screen`) —
  CHANGELOG.md, references/web-exports.md, references/web-screen-and-places.md.
- `withDriveRefusalTexts()` is internal to `screen/driveReasonTexts.ts` (not exported), named in
  references/web-screen-and-places.md.
- i18n key `The name contains invisible or control characters. Please choose another name.__drive-reason` with its
  hint (German default in the hint) in `web/i18n/hints.json`; `web/i18n-keys.json` regenerated (221 keys).

## Knowledge pass (a fresh session, not the one that built the change)

Done by a session that did not build the change: `pnpm typecheck` (clean) and `pnpm test` in `web/` (`node --test`,
269 tests in 69 suites, 0 failures; the new cases in `driveReasonTexts.test.ts`, `driveFileActions.test.ts` and
`externalDriveActions.test.ts` run), `pnpm i18n:check` (221 keys, 0 without a hint, 0 hints without a usage),
`php -d apc.enable_cli=0 vendor/bin/phpunit` (600 tests OK, 75 skipped: the server-backed integration tests; no PHP
change), `ddd-knowledge-check release --since v0.15.9` (coverage 2 of 2 named, consistency 738 symbols and 19 links,
0 findings; only the version complaint before the bump). No application name and no local path in the diff.

- Skills and references checked against the code: `references/web-exports.md` (the row of `driveRefusalTextOf()`,
  `withDriveRefusalText()`), `references/web-screen-and-places.md` ("Refused requests", "Reasons"). The skill
  description needs no new trigger (a web-only text of a known reason code).
- Review (adversarial): **not blocking.** Checked:
  - Only this code: `driveRefusalTextOf()` answers only for `data.reasonCode` in `DRIVE_REFUSAL_REASON_CODES`
    (`NAME_UNSAFE_CHARACTERS`, the value of `DriveNode::UNSAFE_NAME_CHARACTERS_REASON_CODE` and
    `DriveExternalBulkItemResult::REASON_NAME_UNSAFE_CHARACTERS`); another code, no code, the code only in the text, a
    `FETCH_ERROR`, a thrown `Error` and null give null. Status and `reasonCode` stay on the error.
  - No swallowing, no mutation: `withDriveRefusalTexts()` rethrows a synchronous throw and re-rejects a rejected
    promise; a non-matching error passes through by identity (same object, same prototype: an `UploadError` or an
    `AbortError` keeps its type). A matching error is a new object (`{ ...error, data: { ...data, error } }`); the
    original and its `data` are not mutated. Translating twice gives the same text (the code is kept).
    `normalizeDddError()` (ddd-web) reads `data.error` before `data.message`, so the name dialogs and the upload tray
    (`uploadErrorMessage()`) show the text; `failureMessageOf()` (multi-item summary of a connected drive) and
    `externalDriveRequestMessageOf()` (copy into our drive) read the code first.
  - Coverage: both adapters return the wrapped object, so every action of `FileManagerActions` (all of them arrow
    functions, no `this`; memoised in the hooks around the build) is covered: new folder, rename (`patchFile`,
    `patchFolder`), upload, upload of a version, copy as text, "Copy to" / move (`copyEntries`, `moveEntries`), in
    our spaces and in connected drives; bulk rows by `driveReasonTextOf()` in `driveEntriesResultOf()` and
    `externalDriveEntriesResultOf()`; the copy from a connected drive into our drive (`ExternalDriveCopyDialog`) by
    `externalDriveRequestMessageOf()`. No other screen code calls a name-creating mutation outside these paths.
  - i18n: key `<text>__drive-reason` like the other reason texts, the hint carries the German default (du form, as
    the other drive hints), manifest entry with file `screen/driveReasonTexts.ts`.
- Findings (none blocking):
  - A matching error that is a class instance (an `Error` with a `data` property) would come back as a plain object
    (prototype, `message`, stack dropped). No path of the two adapters produces one today (RTK's `unwrap()` rejects
    with a plain `{ status, data }`); worth keeping in mind if a thrown error class ever carries `data.reasonCode`.
  - Not covered by a test: the refusal text in `externalDriveRequestMessageOf()` (copy into our drive), the rename and
    new folder of the connected-drive adapter, and its multi-item summary (`failureMessageOf()`); the code paths are
    the same helper as the tested ones.

## Open points

- Only `NAME_UNSAFE_CHARACTERS` is a request refusal shown by code (`DRIVE_REFUSAL_REASON_CODES`); other 400 codes of
  whole requests keep the server's sentence until they get a text of their own.
