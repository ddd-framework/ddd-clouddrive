# Knowledge check 1.0.1

Version: 1.0.1
Since: v1.0.0

## Changelog entries

- **fix(agent): a `copyFiles` copy into the own drive reaches the sandbox in the same turn**
  (`CloudDriveAgentDriveStoreService::buildCopyWriteFields()` writes no working copy key, its second parameter is
  deprecated and ignored; `CloudDriveAgentDriveStoreService::requestPullOfOwnWorkingCopyOfCall()` marks the call's
  working copy) — `ddd-module-clouddrive-specialist` › `references/agent-part.md` (imports: the key only picks the
  working copy; the copy paragraph); README › the change-feed paragraph before "Host requirements".

## New symbols

None: no public symbol is new since v1.0.0 (`requestPullOfOwnWorkingCopyOfCall()` is protected, named in README and
agent-part.md).

## Knowledge pass (a fresh session, not the one that built the change)

Done by a session that did not build the change, over `git diff v1.0.0..HEAD` and `## Unreleased`.

- **Change in this pass:** the feature commit had removed the second parameter of the public static
  `buildCopyWriteFields()`; an override with the 1.0.0 signature would no longer load in a patch release. The
  parameter is back with the 1.0.0 signature (`?string $workingCopyKey`, required, `@deprecated`, ignored; the store
  passes null). Not optional: PHP refuses an override that declares a parameter required when the parent's is
  optional, so an optional one would break the same overrides. CHANGELOG entry reworded (no host change); unit test
  `testAnOverrideOfTheCopyWriteFieldsWithTheOneZeroZeroSignatureStillWorks` added.
- **Verification in code:**
  - Pull mark: `requestPullOfOwnWorkingCopyOfCall()` looks up the working copy of the call's key with
    `findWorkingCopy()` (never `findOrCreateWorkingCopy()`), else the own drive's newest; no working copy is created.
    It runs only for a target that is the own drive and when at least one file was saved; a failure is logged. Note:
    a call whose key has no working copy yet falls back to the newest working copy of the own drive (as the browser
    file sink and imports do); that marks another workspace's copy for an extra pull, harmless (the copy is in every
    working copy's feed, since it carries no key).
  - Provenance: `recordSavedFile()` and `markOwnMaterialOfCall()` take the call's provenance and the saved node,
    never the write's working copy key; the copy keeps both.
- **Gates:** unit suite 669 tests green (77 skipped: integration without its database); integration suite against
  the server (`DDD_CLOUDDRIVE_SERVER_TEST_DB=1`, server test PostgreSQL on 5436) 76 tests green, including the new
  same-turn feed test; `ddd-knowledge-check release --since v1.0.0` green with the version set to 1.0.1 for the run.
- **Skills new or updated, their `description` triggers:** none needed; the symptom ("drive changes miss the
  sandbox") is a trigger of `ddd-module-agent-sandbox-specialist`, whose troubleshooting row names this package's fix.
- **References and READMEs updated:** none beyond the feature commit and the CHANGELOG rewording.
- **Stale knowledge removed:** agent-part.md no longer says the copy carries the working copy key; ddd-agents'
  `file-sources-in-the-drive-tools.md` (`DriveImportOptions` with the sandbox's key) still holds: the key only picks
  the working copy to pull.
- **ddd-standards:** no own token, link format or secret.
- **Trigger questions:**
  - "After `copyFiles` into the own drive the sandbox shell does not see the file until the next conversation — why?"
    → `ddd-module-agent-sandbox-specialist` (row "a file saved in this turn", which names ddd-clouddrive's copy
    without the working copy key) and from there `ddd-module-clouddrive-specialist` › agent-part.md.
  - "Our host overrides `buildCopyWriteFields()`; does 1.0.1 change anything for us?" →
    `ddd-module-clouddrive-specialist` (agent-part.md, CHANGELOG): no, the key is ignored.
