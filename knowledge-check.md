# Knowledge check 0.10.1

Version: 0.10.1
Since: v0.10.0

## Changelog entries

- **Fix:** `DriveFileVersion::$importSourceName` and `$importProvider` checked by their form
  (`DriveFileVersion::IMPORT_NAME_PATTERN`) instead of a `Choice` over the validating process's file sources and
  providers; imports from a host file source no longer end with 400 once the service runs this client —
  `references/copy-origin.md` › "Stored fields" (paragraph after the table); README › "Files of other sources: the
  source `drive` and imports" (typed-origin paragraph, added by this pass); SKILL.md › Troubleshooting (row "an import
  or copy into a drive ends with 400 …", added by this pass); doc comments of both properties and of
  `getImportSourceNames()`
- **Fix:** a 400 with `validationErrors` names the refused fields and the validator's sentences in the client
  exception's message, never the received values (`DriveServiceClient::summarizeValidationErrors()`,
  `MAX_VALIDATION_ERRORS_IN_MESSAGE`) — `references/copy-origin.md` (same paragraph); README › "Restore drill" (last
  paragraph on errors of the service, added by this pass); SKILL.md › Troubleshooting (same row)

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|

No new class, interface or trait. New public members (the report counts classes only):
`DriveFileVersion::IMPORT_NAME_PATTERN` (src/Domain/CloudDrive/Entities/Versions/DriveFileVersion.php),
`DriveServiceClient::summarizeValidationErrors()` and `DriveServiceClient::MAX_VALIDATION_ERRORS_IN_MESSAGE`
(src/Domain/CloudDrive/Services/Remote/DriveServiceClient.php) — named in `references/copy-origin.md`, README and
SKILL.md › Troubleshooting. `DriveServiceClient::listSerializedElements()` is a protected helper, not named.

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build 0.10.1; read `git diff v0.10.0..HEAD` (entity, client, both unit
  tests, copy-origin reference, changelog), SKILL.md with its Troubleshooting table, README (imports, errors of the
  service), and searched README, AGENTS.md, the skill, `docs/` and `web/README.md` for `Choice`,
  `getImportSourceNames`, `getImportProviders` and "not a valid choice" (no stale statement found).
- Skills new or updated, their `description` triggers: no new skill. `ddd-module-clouddrive-specialist`: the trigger
  "a drive call answers 401, 403, 404 or 409" now includes 400 (1022 characters, no `#`, double-quoted); a
  Troubleshooting row for the import 400 with the fix (update the service) and pointers to the pattern, the message
  summary and `references/copy-origin.md`.
- References and READMEs updated: `references/copy-origin.md` (already by the change); README › imports (the origin is
  checked by form, a service with an older client refuses host sources) and › errors of the service (a 400 names its
  refused fields).
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): none found; the
  removed `Choice` was named in no document. `getImportSourceNames()` / `getImportProviders()` remain in the source
  (the host's list), their doc comments already say the stored name is checked by its form.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "Copying a media file into the agent's drive ends with 400 Request contains invalid data: importSourceName: The
     value you selected is not a valid choice." → `ddd-module-clouddrive-specialist` (description "a drive call
     answers 400", "copying media into a drive"); SKILL.md › Troubleshooting → update the drive service;
     `references/copy-origin.md`.
  2. "A drive call answers 400 and the message does not say which field is wrong" → same skill ("answers 400");
     README › errors of the service (`summarizeValidationErrors()`, up to 5 fields, values never included).
- `ddd-knowledge-check report --since v0.10.0` / `check`: 0 new symbols, consistency 435 symbols and 18 links,
  0 findings, OK.

## Open points for the maintainer

- The fix takes effect only when the drive service (`mgamadeus/ddd-clouddrive-server`) is released and deployed with
  this client; the server's changelog or skill should say so for its operators.
- The SKILL.md `metadata.version` still reads 0.10.0 (left for the release, per the version-fields step).
- `ddd-knowledge-check report` filled its draft from the `## 0.10.0` section instead of `## Unreleased` (and titled it
  0.10.0); this file was written by hand. Worth a look in Core's `tools/Knowledge/`.
