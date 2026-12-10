# Knowledge check 1.0.2

Version: 1.0.2
Since: v1.0.1

## Changelog entries

- fix(storage-facts): when the drive service does not answer its settings, the place `describeStorage` shows says "unknown right now (the drive service did not answer its settings: HTTP 503)", with the HTTP status or else the exception's class name, no longer the exception's message (up to 200 characters). ddd-agents from 1.1.2 trusts that tool result and no longer screens it, so no text of the service reaches the model there (`CloudDriveStorageFactsProviderService::buildSettingsFailureReason()`, protected). No host change. — `ddd-module-clouddrive-specialist` › `references/agent-part.md` "Storage facts (`describeStorage`)" (the unknown place's reason); ddd-agents' CHANGELOG (trusted `describeStorage`, providers name no third-party text) agrees.
- fix(agent): `trashDriveFiles` refuses a path in a read-only mount (ours or a connected drive's) in its first pass too, with the unknown paths: a call whose later path lies in a read-only mount trashes nothing (up to 1.0.1 the paths before it were trashed already). The owner's consent is still asked path by path right before each trash. No host change. — `ddd-module-clouddrive-specialist` › `references/agent-part.md` (paragraph after the consent exception: what the first pass refuses, why consent stays per path); the tool description of `trashDriveFiles`.
- fix(agent): in an agent's evaluation run `trashDriveFiles` trashes files of the case's scratch drive only. The run is known by the scratch drive `evalScratch:<workspaceKey>` of the call's workspace key (`CloudDriveAgentDriveStoreService::findScratchDriveSpaceOfCall()`); a path in any other drive (a mount the case keeps writable with `writableMounts`, a connected drive, a `drive/<id>` of another space) refuses the whole call with "… is not in the scratch drive of this evaluation … Nothing was trashed." before anything is trashed (`CloudDriveManagementMCPPackage::isTrashAllowedInEvalRun()`, `buildEvalTrashRefusal()`). Up to 1.0.1 a writable mount of the case took the trash too. Calls of the eval harness itself (`isEvalHarnessCall`) and every run outside an evaluation are unchanged. Every path of a `trashDriveFiles` call is now resolved (and checked against the scratch drive) before the first trash, so an unknown path or one outside the scratch drive no longer leaves the paths before it trashed. An eval case that trashed in a `writableMounts` space: trash in the scratch drive, or let the harness's after steps clean up. — `ddd-module-clouddrive-specialist` (SKILL.md agent part and troubleshooting row "… is not in the scratch drive of this evaluation …") › `references/agent-part.md` "Eval scratch drives"; agent skill `CloudDrive.Management` (config/app/AI/Skills/CloudDrive/Management.md); the tool description.
- docs(agent): a file waiting for its malware scan is renamed and moved like any other. Neither `organizeDriveFiles` nor the drive service's move route refuses it: the move changes the node only, the version and its blob keep their state, no content is read, and the scan's result applies to the file under its new name and place. The tool's description and the skill `CloudDrive.Management` say so; an integration test against the drive service covers it. — `ddd-module-clouddrive-specialist` (troubleshooting row "the agent will not rename or move a file that waits for its scan") › `references/agent-part.md`; agent skill `CloudDrive.Management`; the tool description of `organizeDriveFiles`.
- test(working copies): an integration test against the real drive service writes into another space first, pulls and acknowledges a working copy, writes again and expects the next pull to find the file with the cursor at the space's sequence (`WorkingCopiesIntegrationTest`). It fails on a drive service up to 1.0.1, whose feed answered a change event id as the cursor; the fix is ddd-clouddrive-server's. Client code unchanged. — no knowledge needed (test only; the server fix is documented by ddd-clouddrive-server).

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `CloudDriveManagementMCPPackage::buildEvalTrashRefusal()` | src/Presentation/Mcp/Client/CloudDrive/CloudDriveManagementMCPPackage.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `CloudDriveManagementMCPPackage::isTrashAllowedInEvalRun()` | src/Presentation/Mcp/Client/CloudDrive/CloudDriveManagementMCPPackage.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |

## Knowledge pass (a fresh session, not the one that built the change)

Done by a session that did not build the change, over `git diff v1.0.1..HEAD` and `## Unreleased`.

- **Changes in this pass (own commits):**
  - `fix(agent)`: `trashDriveFiles` refused a read-only mount only in its trash pass, so a call `[writable path,
    read-only path]` had trashed the first path when the second refused, while the release's own entry promised that
    every path is checked before the first trash. The read-only checks (our mounts, and a connected drive's via
    `requireWritableExternalPath()`) moved into the resolve pass; both are pure checks of the mount's mode. The owner's
    consent deliberately stays in the trash pass: `requireOwnerConsentForStep()` reserves a use of the owner's row,
    which only `markConsentUsed()` / `releaseConsent()` close; reserving every path first would leave reservations open
    when a later path asks, and change the bundle card of one turn. Documented in agent-part.md. Unit test
    `TrashChecksEveryPathFirstTest` (fails on the code before the pass).
  - `fix(storage-facts)`: the known follow-up. The unknown place of a failed settings read carried the exception's
    message (up to 200 characters) into `describeStorage`, a result ddd-agents 1.1.2 no longer screens. Now a fixed
    sentence with `HTTP <status>` (`DriveServiceErrorTrait::$serviceStatus`) or the exception's short class name.
    Test `testTheUnknownPlaceNamesNoMessageOfTheService`.
- **Verification in code:**
  - Eval trash cannot be bypassed: a `drive/<id>` resolves through `requireMountOfNode()` to the mount of the node's
    own space, and `isTrashAllowedInEvalRun()` compares that mount's space with the scratch drive's id; a path's node is
    looked up inside its mount's space only (`findNodeByPath()` by space id, `..` cannot leave it). `external/<id>` and
    every connected-drive mount are caught by `findExternalPathOfArgument()` first and refused whenever a scratch drive
    exists. The drive has no symlink or shortcut nodes; a symlink in the sandbox's working copy plays no part (the tool
    resolves workspace paths through the mounts, never the file system). `findScratchDriveSpaceOfCall()` fails closed:
    only a 404 means "no evaluation", any other error of the service fails the call. The harness exception
    (`isEvalHarnessCall`) is set by ddd-agents' `AgentToolCallProvenance::forEvalHarness()`, not by a tool argument.
  - The test server's SQL helpers (`putNewestVersionBackIntoScan()`, `releaseNewestVersion()`,
    `findNewestVersionState()`, `openDatabaseConnection()`) live in `tests/Integration/Support/DriveTestServer.php`
    only; `src/` holds no PENDING/RELEASED state write and no PDO to the server's database.
  - Version fields the release must bump together: `composer.json` `version`, `web/package.json` `version` (the release
    workflow compares both with the tag), `web/i18n-keys.json` `manifest.version` (`pnpm i18n:check` in CI fails when it
    differs from `web/package.json`), and `metadata.version` of `.claude/skills/ddd-module-clouddrive-specialist/SKILL.md`
    (no gate checks it). No version constant in `src/` or `web/src/`.
- **Gates:** unit suite green (681 tests, 80 skipped: integration without its server); `ddd-knowledge-check release
  --since v1.0.1` green with the four version fields set to 1.0.2 for the run and restored afterwards; `pnpm -s
  i18n:check` green with the same temporary versions. The integration suite against the server was not run in this
  pass.
- **Skills new or updated, their `description` triggers:** `ddd-module-clouddrive-specialist` updated (agent-part.md,
  two troubleshooting rows); its description already carries "the agent trashed its own file", "agent file lifetimes"
  and "wiring agent, browser, evals", which route the trash and storage questions. No new skill.
- **References and READMEs updated:** agent-part.md (eval trash, first-pass refusals, scan-pending moves, storage facts
  reason); the agent skill `CloudDrive.Management`; the tool descriptions of `trashDriveFiles` and
  `organizeDriveFiles`. README needs no change (it names the tools only).
- **Stale knowledge removed:** agent-part.md said the storage-facts place states "the reason" without saying which; now
  it names status or class, never the message. Nothing renamed or removed.
- **ddd-standards:** no own token, link format or secret; the storage-facts fix follows the untrusted-input rule (no
  foreign text in a trusted tool result).
- **Trigger questions:**
  - "In our eval case the agent's `trashDriveFiles` answers 'is not in the scratch drive of this evaluation' for a
    space we listed in `writableMounts` — bug?" → `ddd-module-clouddrive-specialist` (troubleshooting row, agent-part.md
    "Eval scratch drives"): intended since 1.0.2.
  - "The agent trashed two of three files and then got a read-only refusal — can that still happen?" →
    `ddd-module-clouddrive-specialist` › agent-part.md: no for unknown, read-only or out-of-scratch paths; yes when a
    later path waits for the owner's consent.
  - "Can `describeStorage` leak the drive service's error text to the model?" → `ddd-module-clouddrive-specialist`
    › agent-part.md "Storage facts": no, only `HTTP <status>` or the exception class.
  - "The agent refuses to move a file still waiting for its malware scan." → `ddd-module-clouddrive-specialist`
    troubleshooting row: neither client nor service refuses it.
