# Knowledge check 0.18.0

Version: 0.18.0
Since: v0.17.6

## Changelog entries

- **Breaking (hosts): the ddd-agents floor is now 0.46.0** (Composer `conflict` `<0.46.0`). — SKILL.md › install step 9
  (floor and "update both in one step", added in this pass); README › requirements (was still "ddd-agents 0.17",
  corrected in this pass); references/agent-part.md › "Files of a conversation" (floor since 0.18.0); composer.json
  `suggest` names `^0.46.0, the floor`. The npm side keeps `@mgamadeus/ddd-agents` 0.17
  (references/web-screen-and-places.md no longer says the npm floor equals the Composer side).
- **Feature (agent): the drive's part of the conversation view of the agent's work.** — references/agent-part.md ›
  "Files of a conversation (workspace view)": the gate `CloudDriveModule::AGENT_CONVERSATION_FILES_CLASS`, the recorder,
  the scan-state provider, the outcomes; SKILL.md › agent part bullet "Conversation workspace view" (added in this
  pass); README › "Agent part" bullet (added in this pass).
  - `CloudDriveAgentConversationFilesRecorderService` (DOWNLOADED rows of source WEB, one write, a file whose space or
    node cannot be read keeps its path) — agent-part.md, SKILL.md, README.
  - `CloudDriveAgentConversationFileStatesProviderService` (reader's rights; state-only system read
    `STATE_ONLY_SYSTEM_JOB` with `AI.conversationFiles.scanStateForEveryReader`; never throws) — agent-part.md,
    SKILL.md.
  - Rows before ddd-agents' additive DDL (columns probed by ddd-agents) — ddd-agents' own knowledge; the changelog
    entry names it, the drive writes through `recordFileChangesOfOrigin()` unchanged.
  - Management write tools report outcomes (`files.moved`, `files.renamed`, `files.described`, `files.trashed`,
    `files.restored`, `files.folderCreated`, `files.saved`; counts `files` / `folders`; commit issues `CONFLICT`,
    `REFUSED`, the blob's reason code) — agent-part.md (builders added in this pass), SKILL.md.

## New symbols

- `DriveChangedNode`, `DriveChangedNodes` — agent-part.md "Files of a conversation", SKILL.md.
- `CloudDriveManagementMCPPackage::buildNodesOutcome()`, `CloudDriveManagementMCPPackage::buildExternalItemOutcome()`,
  `CloudDriveManagementMCPPackage::buildCommitOutcome()`, `CloudDriveManagementMCPPackage::findOrganizeActionKey()`,
  `CloudDriveManagementMCPPackage::isOutcomeReportingAvailable()` — agent-part.md (SKILL.md names the first one).
- `CloudDriveManagementMCPPackage::OUTCOME_UNIT_FILES`, `CloudDriveManagementMCPPackage::OUTCOME_UNIT_FOLDERS` —
  agent-part.md.
- `CloudDriveModule::AGENT_CONVERSATION_FILES_CLASS`, `CloudDriveAgentConversationFilesRecorderService`,
  `CloudDriveAgentConversationFileStatesProviderService` (incl. `STATE_ONLY_SYSTEM_JOB`) — named by the feature commit
  in agent-part.md; SKILL.md and README added in this pass.

## Knowledge pass (a fresh session, not the one that built the change)

Done by a session that did not build the change, over `git diff v0.17.6..HEAD` and `## Unreleased`.

- **Developer skill:** the feature commit added "Files of a conversation" to references/agent-part.md but named the
  ports as "the release of ddd-agents after 0.44.0" and left SKILL.md without the feature. This pass sets the floor
  (0.46.0) there and in the module constant's docblock, adds the outcome builders, `DriveChangedNodes` /
  `DriveChangedNode`, the unit constants and what a reader of the view gets; SKILL.md gets the agent part bullet and
  the floor in install step 9; README the agent part bullet. `metadata.version` 0.18.0.
- **Skill description:** trigger "no drive outcomes in the conversation view" added; room made by "agent file
  lifetimes", "erasing a record's drive", "connected drives as places" (levels stay in the body), "wiring agent,
  browser, evals". 1,021 characters, no `#`. No new skill.
- **Stale floors removed:** README "ddd-agents 0.17" (Composer requirement) → 0.46.0; web-screen-and-places.md
  "the floor of this release, together with the Composer side" → npm 0.17, Composer 0.46.0; "after 0.44.0" in
  agent-part.md and `CloudDriveModule::AGENT_CONVERSATION_FILES_CLASS` → 0.46.0. Remaining "0.16"/"0.17" mentions are
  card or npm versions of this package, not ddd-agents floors.
- **ddd-standards / untrusted input:** no token, link, secret, setting or env variable added. The recorder's source
  address is shortened without query by ddd-agents (`ToolCallOutcomeText::shortenAddress()` when it writes the row).
  The state provider reads as the READER (no reader = nothing visible); the state-only system read lifts entity rights
  only inside `try`/`finally` and returns `AgentConversationFileState::of($key, $state, false)` (no node, space,
  reason). Outcomes carry the workspace path, node id and node reference of the call's own mounts (the same paths the
  tool answers already name); opening a file stays with the state provider under the reader's rights.
- **Trigger questions** (fresh-session choice: `ddd-module-clouddrive-specialist`, routed to references/agent-part.md
  "Files of a conversation"):
  - "The conversation view shows the browser download but no scan state for the file saved into our shared space,
    and a colleague without access sees `pending`. Where does the drive answer that, and what may the colleague see?"
    (the state provider under the reader's rights; outside them state only)
  - "Which outcome does `organizeDriveFiles` report for a rename, and how do I change it in a host?"
    (`files.renamed` via `findOrganizeActionKey()`; override `buildNodesOutcome()` in a subclass)

## Review findings

Non-blocking (for the builder):

- `CloudDriveAgentConversationFileStatesProviderService`: the docblock "The states of the references into
  `$agentConversationFileStates` (runs as the reader)" sits above `STATE_ONLY_SYSTEM_JOB`, two docblocks in a row;
  it belongs to `collectFileStates()`.
- `isOutcomeReportingAvailable()` is always true under the new floor; harmless guard.
- The changelog says the ports came "after 0.45.0", the skill now says 0.46.0; consistent with the floor.

No blocking finding.

## Checks

- `vendor/bin/phpunit`: 662 tests OK (76 skipped, server-backed and version-bound).
- `web/`: not touched.
- `vendor/bin/ddd-knowledge-check release --since v0.17.6 --dir .` (composer.json version set to 0.18.0 for the run,
  restored after): 12 new symbols (8 of them members of classes the tag had), 12 named, 887 symbols and 22 links
  checked, 0 findings, OK.
