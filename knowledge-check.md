# Knowledge check 2.29.0

Version: 2.29.0
Since: v2.28.0

## Changelog entries

- **feat(agents): `commitDriveChanges` and `mine` over a changed drive version.** The conflict line tells the model to
  read the drive's version first (the side file `drive status` names, or the file in the drive; `mine` replaces it); the tool's description says the same; the
  setting `CloudDrive.settings.agentCommits.holdMineUntilConfirmed` (default false) holds a `mine` back until the call
  names the path in `confirmMine`. — skill `ddd-module-clouddrive-specialist`, `references/agent-part.md` › "The skill
  `CloudDrive.Management`" (the paragraph on `commitDriveChanges`: conflict answer,
  `CloudDriveManagementMCPPackage::SETTING_HOLD_MINE_UNTIL_CONFIRMED`, `CloudDriveManagementMCPPackage::MINE_HELD_BACK_LINE`,
  `CloudDriveManagementMCPPackage::findUnconfirmedMineResolutions()`, `CloudDriveManagementMCPPackage::isMineHeldUntilConfirmed()`,
  `confirmMine`); the package default with its comment in `config/app/CloudDrive/settings.php`; the model-facing text
  in the docblock of `CloudDriveManagementMCPPackage::commitDriveChanges()` and in `DriveCommitResult::buildSummaryLine()`.

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `CloudDriveManagementMCPPackage::MINE_HELD_BACK_LINE` | src/Presentation/Mcp/Client/CloudDrive/CloudDriveManagementMCPPackage.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `CloudDriveManagementMCPPackage::buildCommitAnswerLines()` | src/Presentation/Mcp/Client/CloudDrive/CloudDriveManagementMCPPackage.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `DriveCommitResult::CONFLICT_LINE_PREFIX` | src/Domain/CloudDrive/Entities/WorkingCopies/DriveCommitResult.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `CloudDriveManagementMCPPackage::normalizeResolvePath()` | src/Presentation/Mcp/Client/CloudDrive/CloudDriveManagementMCPPackage.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `CloudDriveManagementMCPPackage::SETTING_HOLD_MINE_UNTIL_CONFIRMED` | src/Presentation/Mcp/Client/CloudDrive/CloudDriveManagementMCPPackage.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `CloudDriveManagementMCPPackage::findUnconfirmedMineResolutions()` | src/Presentation/Mcp/Client/CloudDrive/CloudDriveManagementMCPPackage.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `CloudDriveManagementMCPPackage::isMineHeldUntilConfirmed()` | src/Presentation/Mcp/Client/CloudDrive/CloudDriveManagementMCPPackage.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `DriveChangesCommitRequestDto::$confirmMine` | src/Presentation/Mcp/Client/CloudDrive/Dtos/DriveChangesCommitRequestDto.php | left out: *RequestDto |

The one symbol left out holds its reason (`knowledge-check.json`, `*RequestDto`: "documented by their route … the MCP
tools; their fields are the route parameters"): the tool `commitDriveChanges` is documented in
`references/agent-part.md`, which names the argument `confirmMine` and when it is needed, and the field's own
docblock is the parameter description the model reads.

## Knowledge pass (a fresh session, not the one that built the change)

- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-specialist` updated
  (`references/agent-part.md` only). Description unchanged and needs no new trigger: it stands at 1,021 of 1,024
  characters (no room without trimming), and "agent part" / "wiring agent" already route agent-tool questions to this
  skill. The body's routing table (SKILL.md, row "Agent part") names no commit or conflict topic; a pointer
  "commitDriveChanges conflicts, the `mine` hold" there would make the reference easier to find inside the skill.
- References and READMEs updated: `references/agent-part.md` (with the feature). README.md and `web/README.md` need no
  change: README.md names `commitDriveChanges` only in the tool list; `web/README.md` covers the browser's own
  conflict dialog ("Load the newer version" / "Save as a copy"), which this change does not touch.
- Stale knowledge (grep -R over `.claude/skills`, README.md, `web/README.md`, plus the model-facing texts):
  - Fixed after this pass: the agent skill text `config/app/AI/Skills/CloudDrive/Management.md` › Conflicts and
    `DriveChangesCommitRequestDto::$resolve` no longer say "yours on top" / "commit on top": `mine` replaces the drive's
    version, read it first, `confirmMine` after a held-back answer. SKILL.md › rules names `resolve mine` as the one
    deliberate overwrite (with the hold); the routing row "Agent part" names commits and conflicts.
  - Fixed after this pass: the conflict line and the held-back line no longer send the agent to `drive diff` (in the
    sandbox it shows the agent's own changes against the base); they name the drive's version: the side file
    `drive status` names, or the file in the drive.
  - Fixed after this pass: a held-back `mine` of a path without conflict (committed normally) gets no "not saved" line;
    a held path's conflict line is replaced by the held-back line (`DriveCommitResult::CONFLICT_LINE_PREFIX`,
    `buildCommitAnswerLines()`); paths compare without a leading slash; the setting is read as a boolean
    (`true` / `"true"` / `1`).
  - The sandbox package (ddd-agent-sandbox, `SandboxDriveWorkspaceStoreService::CONFLICT_HINT`) says "see
    `drive status` and `drive diff <path>`, then decide with commitDriveChanges resolve <path>=mine|theirs|both".
    No contradiction (both commands exist; the side file is in `drive status`); it says nothing about what `mine`
    replaces nor about `confirmMine` (the clouddrive answers carry that).
  - No symbol renamed or removed.
- ddd-standards: conforms. The switch is a setting in the package config (`config/app/CloudDrive/settings.php`), read
  with `Config::getSetting()`, no env variable; the test sets it with `Config::overrideSettingForTest()` and resets it
  in `tearDown()`. No token, signed link, HMAC format or secret. The guard is off by default and, while off, only a
  hint is added (the owner rule for guards that block agent actions).
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "An agent resolved a drive conflict with `mine` and overwrote the owner's newer version — how do we make the agent
    stop and confirm before `mine`?" → `ddd-module-clouddrive-specialist` (`references/agent-part.md` ›
    `commitDriveChanges`: `CloudDrive.settings.agentCommits.holdMineUntilConfirmed`, `confirmMine`).
  - "What does the agent see when `commitDriveChanges` hits a file someone changed meanwhile?" →
    `ddd-module-clouddrive-specialist` (`references/agent-part.md`; the line from `DriveCommitResult::buildSummaryLine()`).
