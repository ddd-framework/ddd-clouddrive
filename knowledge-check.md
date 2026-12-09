# Knowledge check 0.17.6

Version: 0.17.6
Since: v0.17.5

## Changelog entries

- **feat(agents): `trashDriveFiles` trashes a FILE the conversation made itself without the owner's consent** (its
  delegation tree's file changes added or downloaded it: `CloudDriveAgentFileChangesService::isNodeMadeInConversationOfCall()`),
  also in a space that asks first; the answer says "(made in this conversation)". Folders, others' files and connected
  drives keep the consent step; a read-only mount still refuses. — references/agent-part.md › "The skill
  `CloudDrive.Management`" (new paragraph "One exception (0.17.6)": the exception and its limits, restorable trash,
  no recorder = every trash asks; added in this pass) and › "File changes of a call" (how the record decides "own",
  `OWN_MATERIAL_CHANGE_TYPES`, a restore counts as ADDED; added in this pass); SKILL.md › agent part bullet and the
  description trigger "the agent trashed its own file" (added in this pass).
- **`CloudDrive.Management`: own intermediate material is deleted without asking once nothing depends on it.** — the
  agent skill text itself (config/app/AI/Skills/CloudDrive/Management.md: "Own drive" and "Mounted spaces"); the
  developer reference names it in the new paragraph.

## New symbols

- `CloudDriveAgentFileChangesService::isNodeMadeInConversationOfCall()` — references/agent-part.md "File changes of a
  call", SKILL.md.
- `CloudDriveAgentFileChangesService::OWN_MATERIAL_CHANGE_TYPES` — references/agent-part.md "File changes of a call".
- `CloudDriveAgentFileChangesService::CHANGE_DOWNLOADED` — references/agent-part.md "File changes of a call" (named as
  a type the record of ddd-agents does not write yet).

## Knowledge pass (a fresh session, not the one that built the change)

Done by a session that did not build the change, over `git diff v0.17.5..HEAD` and `## Unreleased`.

- **Developer skill:** the feature commit changed only the agent skill text, the tool's docblock and summary; the
  developer skill `ddd-module-clouddrive-specialist` still said every trash of a consent mount asks. The exception,
  its limits (file only, own conversation tree only, read-only refuses, connected drives untouched, trash restorable,
  without the recorder nothing is own) and how "own" is decided are added in this pass. `metadata.version` 0.17.6.
- **Skill description:** trigger "the agent trashed its own file" added; room made by shortening "connected drives as
  places (levels, copy from our drive)" (the body and references/external-drives-and-search.md keep copy from our
  drive), "a writer empties trash", "wiring the drive for agent, browser, evals". 1,023 characters, no `#`. No new
  skill.
- **Stale knowledge removed:** `DriveFilesTrashRequestDto` still said "Only on the owner's request." (the input
  schema text the model reads); now names the own-file exception. No other "only on the owner's request" for trash in
  README, AGENTS.md, the skill or its references (`setDriveSpaceSettings` keeps its own rule, unrelated).
- **ddd-standards check:** no token, link, secret, setting or env variable added; the decision reads the existing
  file-changes record of ddd-agents.
- **Security check of the consent skip** (code read, `trashDriveFiles` and `isOwnMaterialOfConversation()`):
  - a folder never counts: `isOwnMaterialOfConversation()` returns false unless `DriveNode::isFile()`;
  - another conversation's node does not count: `AIConversationFileChangesService::findOfConversationTree()` reads only
    the rows of the call's root conversation; no conversation, no recorder or no node id → false;
  - a read-only mount refuses before the trash (own material checks `MODE_READ_ONLY` itself, everything else through
    `requireWriteAllowed()`);
  - a connected drive's item takes the external branch before the check (unchanged, its connection decides);
  - the trash is `DriveNodesService::trashNode()` as before (restorable, `DELETED` recorded, never emptied).
- **Trigger questions** (fresh-session choice: `ddd-module-clouddrive-specialist`, routed to references/agent-part.md
  "The skill `CloudDrive.Management`"):
  - "Our shared space asks the owner before every write, yet the agent trashed `logo-candidates.png` there without a
    consent card. Why, and could it trash a folder or a colleague's file the same way?" (own material by the record of
    file changes; files only, own conversation tree only, read-only refuses, restorable)
  - "How does the drive decide a file was made in this conversation?" (`isNodeMadeInConversationOfCall()` over
    `OWN_MATERIAL_CHANGE_TYPES`, root conversation's rows)

## Review findings

Non-blocking (for the builder):

- `restoreDriveFiles` records its node as ADDED, so a file the conversation restored (also someone else's, restored
  with consent) then counts as its own and a later trash asks nobody. Low harm (it returns to the trash it came from,
  restorable), but the answer then says "made in this conversation". Documented in the reference.
- `CloudDriveAgentFileChangesService::CHANGE_DOWNLOADED` matches no row today: `AIConversationFileChange` of ddd-agents
  has no DOWNLOADED type; a browser download into a space is recorded as ADDED by `recordSavedFile()`. The constant's
  docblock ("the change type DOWNLOADED of the file changes of ddd-agents") overstates it.
- No test for "a folder still asks" (the test class header claims it); `testOwnIsDecidedByTheRecordOfTheConversationsFileChanges`
  ends with a tautological `assertSame(CHANGE_DOWNLOADED, CHANGE_DOWNLOADED)`.

No blocking finding.

## Checks

- `vendor/bin/phpunit`: 645 tests OK (76 skipped, server-backed and version-bound).
- `web/`: not touched.
- `vendor/bin/ddd-knowledge-check release --since v0.17.5 --dir .` (composer.json version set to 0.17.6 for the run,
  restored after): 3 new symbols (members of classes the tag had), 3 named, 859 symbols and 21 links checked,
  0 findings, OK.
