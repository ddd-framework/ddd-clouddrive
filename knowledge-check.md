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

- `DriveNode::UNSAFE_NAME_CHARACTERS_PATTERN`, `DriveNode::JOINERS_ONLY_NAME_PATTERN`,
  `DriveNode::ESCAPED_NAME_CHARACTERS_PATTERN`, `DriveNode::findUnsafeNameCharactersReason()`,
  `DriveNode::escapeUnsafeNameCharacters()` — references/agent-part.md, SKILL.md, CHANGELOG.md; the list mirrors the
  drive service's (clouddrive-server 0.5.3, its docs/api.md 4.14).
- `CloudDriveManagementMCPPackage::requireValidNewNodeName()`, `CloudDriveManagementMCPPackage::buildDisplaySafeConsentLine()`
  (public static) — references/agent-part.md, SKILL.md, CHANGELOG.md.
- Test class `UnsafeNodeNameConsentTest` below `tests/` is no public surface.

## Knowledge pass (a fresh session, not the one that built the change)

Done by a session that did not build the change, against ddd-agents 0.28.1: full suite 589 tests OK, 75 skipped (the
server-backed integration tests); `ddd-knowledge-check release --since v0.15.7` (coverage 5 of 5 named, consistency 0
findings).

- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-specialist` description gained "a
  spoofed name" (1,022 characters, under the limit); agent-part bullet "Names" and the troubleshooting row "`rename`
  refused, nothing was changed" checked against the code.
- References and READMEs updated: `references/agent-part.md` "Names on the card" checked (order: the name rule before
  `requireNodeOfArgument()` for `rename`, after the slash check for `createDriveFolder`; both before
  `requireWriteAllowed()`).
- Stale knowledge removed: the 0.15.7 open points "a `rename` is checked only in `moveNode()`, after the consent
  request" and "Unicode format characters … are valid in a name and shown as they are" are gone from this file and
  from the skill (searched: no other mention). `findInvalidNameReason()` unchanged.
- Review (adversarial, consent cards): **not blocking.** Checked:
  - Parity: `UNSAFE_NAME_CHARACTERS_PATTERN`, `findUnsafeNameCharactersReason()` and `escapeUnsafeNameCharacters()`
    are byte-identical to the drive service's copy (clouddrive-server 0.5.3, compared). `testTheRuleMatchesTheServiceList`
    repeats code points by hand; no test reads the other copy, so a drift is not caught (see open points).
  - `/u` and invalid UTF-8: refused ("must be valid UTF-8"); the escape falls back to `mb_convert_encoding()`.
  - Lines hash: `escapeUnsafeNameCharacters()` returns the same string when nothing matches, and
    `buildDisplaySafeConsentLine()` returns the same `OwnerConsentLine` object when no replacement changed; ddd-agents
    hashes the rendered English (`OwnerConsentLine::render()`), so a clean line keeps its hash
    (`testCleanLinesStayAsTheyWere`). The click rebuilds the lines through the same escape, so a step stored with
    0.15.8 matches on the click.
  - Every consent card of the package goes through the escape: `requireWriteAllowed()` (organize, create folder,
    trash, restore: target and consequence lines) and `setDriveSpaceSettings` (space title). The target key is the
    node (unchanged).
  - Connected-drive renames (`ExternalDriveAdminService::requireValidName()`): **not blocking.** Its callers
    (`createFolder()`, the rename in the item update, the upload completion) run as `runPersonStep()`: the person's own
    request from the host screen, no owner consent card, the name typed by that person. The agent's management tools
    refuse items of a connected drive (`buildExternalItemRefusal()`), and the `rename` check runs before the node is
    resolved, so it holds there too.
  - Host-screen routes: **not blocking.** They reach the drive service, which refuses with 400
    `NAME_UNSAFE_CHARACTERS` from clouddrive-server 0.5.3 and writes the characters as `<U+…>` in its message; against
    an older service a host-screen rename is not checked (the host updates both).
- Review findings (non-blocking, no code changed):
  1. A spoofed name can reach a different card: the agent's copy into a connected drive
     (`ExternalDriveAgentStoreService::transferIntoMount()`, step `STEP_COPY_BATCH`) builds the connection's approval
     texts (`approvalSummary`, `approvalContent`) from the agent's target path (its missing folders are created by the
     step at the provider) and the source names, without the escape or the name rule. Existed before 0.15.8; the
     provider writes the name. Candidate: the name rule on the missing folder segments and
     `DriveNode::escapeUnsafeNameCharacters()` on both texts (ddd-agents' approval cards escape nothing either).
  2. Imports from a connected drive (`copyItemIntoDrive()`) carry the provider's name; one with such a character is
     now refused by the drive service (a new name) instead of being written with `_` like a ZIP entry.
  3. The character list (same as the service): tag characters U+E0000–U+E007F and U+2028 / U+2029 should be refused
     next (invisible text for the model, a paragraph separator that ends bidi embeddings); U+2061–U+2064,
     U+206A–U+206F, U+00AD, U+034F, U+115F, U+1160, U+3164, U+FFA0 are advisable; U+FE0E / U+FE0F must stay allowed.
     U+200C and U+200D are refused although Persian, Indic scripts and emoji sequences need them in ordinary names.
     Both copies change together.
- Tests: `php -d apc.enable_cli=0 vendor/bin/phpunit` 589 tests OK, 75 skipped.
- Adjusted after the pass: ZWJ/ZWNJ allowed, tag characters and U+2028/2029 refused (review finding 3: U+200C / U+200D
  allowed inside a name, a name of joiners and blanks only refused; the escape set `ESCAPED_NAME_CHARACTERS_PATTERN`
  keeps the joiners, so card lines of names stored with one read and hash as before; U+FE0E / U+FE0F and the advisable
  code points stay allowed; same change in the drive service's copy). Tests after the adjustment: 591 OK, 75 skipped.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "The agent's rename answers '`rename` refused, nothing was changed … <U+202E>'" → `ddd-module-clouddrive-specialist`
     (troubleshooting row; references/agent-part.md "Names on the card").
  2. "An owner's consent card shows `<U+200B>` inside a file name" → `ddd-module-clouddrive-specialist` (a stored name
     with an invisible character, written visibly; references/agent-part.md).

## Open points

- `ExternalDriveAdminService::requireValidName()` (renames and new folders in connected drives) checks only
  `findInvalidNameReason()`; the provider's own rules apply there. Candidate follow-up: the same character rule. Person
  steps only (no consent card); the agent's copy into a connected drive is the card that still shows such names
  (review finding 1).
- The host screen's rename and new-folder routes (`DriveNodesService` of the client) rely on the drive service's 400
  `NAME_UNSAFE_CHARACTERS` (clouddrive-server 0.5.3); a client-side check before the call would answer earlier.
- C0 and C1 controls in a JSON body are dropped by Core's request layer before the service sees them; the rule still
  refuses them for callers outside that layer (PHP callers, query strings).
- No test fails when the two copies of the rule drift (this package and the drive service); the drive service's
  `DriveNode` extends this one, so a test there can compare the two constants once its floor reaches 0.15.8.
