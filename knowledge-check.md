# Knowledge check 0.15.8

Version: 0.15.8
Since: v0.15.7

## Changelog entries

- **Fixed: a name with text-direction or invisible characters reached the owner's consent card** (`rename` of
  `organizeDriveFiles` and `name` of `createDriveFolder` checked before the write gate by
  `CloudDriveManagementMCPPackage::requireValidNewNodeName()`: `DriveNode::findUnsafeNameCharactersReason()`, then
  `DriveNode::findInvalidNameReason()`) — CHANGELOG.md; SKILL.md (agent part "Names", troubleshooting row "`rename`
  refused, nothing was changed", description trigger "a spoofed name"); references/agent-part.md ("Names on the card")
- **Fixed: stored names with such characters rendered invisibly on the card** (target and consequence lines escaped as
  `<U+202E>`: `CloudDriveManagementMCPPackage::buildDisplaySafeConsentLine()`, `DriveNode::escapeUnsafeNameCharacters()`;
  the lines hash changes only for such names, a step stored before fails closed) — CHANGELOG.md; SKILL.md;
  references/agent-part.md ("Names on the card")
- Host step: none (CHANGELOG.md says so)

## New symbols

- `DriveNode::UNSAFE_NAME_CHARACTERS_PATTERN`, `DriveNode::findUnsafeNameCharactersReason()`,
  `DriveNode::escapeUnsafeNameCharacters()` — references/agent-part.md, SKILL.md, CHANGELOG.md; the list mirrors the
  drive service's (clouddrive-server 0.5.3, its docs/api.md 4.14).
- `CloudDriveManagementMCPPackage::requireValidNewNodeName()`, `CloudDriveManagementMCPPackage::buildDisplaySafeConsentLine()`
  (public static) — references/agent-part.md, SKILL.md, CHANGELOG.md.
- Test class `UnsafeNodeNameConsentTest` below `tests/` is no public surface.

## Knowledge pass (a fresh session, not the one that built the change)

Pending: to be filled in by a session that did not build the change, before the tag.

- Skills new or updated, their `description` triggers: pending
- References and READMEs updated: pending
- Stale knowledge removed: pending (the 0.15.7 open points "a `rename` is checked only in `moveNode()`, after the
  consent request" and "Unicode format characters … are valid in a name and shown as they are" are what this version
  fixes)
- Review: pending
- Tests (builder's run, for the pass to repeat): `php -d apc.enable_cli=0 vendor/bin/phpunit` 589 tests OK, 75 skipped
  (the server-backed integration tests); those 75 OK against the drive service with this change
  (`DDD_CLOUDDRIVE_SERVER_TEST_DB=1`, a throwaway PostgreSQL).
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "The agent's rename answers '`rename` refused, nothing was changed … <U+202E>'" → `ddd-module-clouddrive-specialist`
     (troubleshooting row; references/agent-part.md "Names on the card").
  2. "An owner's consent card shows `<U+200B>` inside a file name" → `ddd-module-clouddrive-specialist` (a stored name
     with an invisible character, written visibly; references/agent-part.md).

## Open points

- `ExternalDriveAdminService::requireValidName()` (renames and new folders in connected drives) checks only
  `findInvalidNameReason()`; the provider's own rules apply there. Candidate follow-up: the same character rule.
- The host screen's rename and new-folder routes (`DriveNodesService` of the client) rely on the drive service's 400
  `NAME_UNSAFE_CHARACTERS` (clouddrive-server 0.5.3); a client-side check before the call would answer earlier.
- C0 and C1 controls in a JSON body are dropped by Core's request layer before the service sees them; the rule still
  refuses them for callers outside that layer (PHP callers, query strings).
