# Knowledge check 0.18.1

Version: 0.18.1
Since: v0.18.0

## Changelog entries

- **Feature (agent): own material in listings.** `listFiles` and `findFiles` mark a file `written by a third party` that the conversation itself downloaded or added (the record of its file changes) as its own: `your web download of this conversation (content from the web)` for a web download, else `yours, made in this conversation (content written by a third party)` (`CloudDriveAgentDriveStoreService::markOwnMaterialOfCall()`, the record read once per page via `CloudDriveAgentFileChangesService::findOwnMaterialSourcesOfConversationOfCall()`). Uses the ddd-agents constants where they exist (0.50.x), the same texts before. — `ddd-module-clouddrive-specialist` › references/agent-part.md, "File changes of a call" (the paragraph "The listings say it, too"; this pass: content stays untrusted, only the calling tree, the trash rule reads the same map).

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `CloudDriveAgentDriveStoreService::OWN_THIRD_PARTY_CONTENT_STATE` | src/Domain/CloudDrive/Services/AI/CloudDriveAgentDriveStoreService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `CloudDriveAgentDriveStoreService::OWN_WEB_DOWNLOAD_STATE` | src/Domain/CloudDrive/Services/AI/CloudDriveAgentDriveStoreService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `CloudDriveAgentDriveStoreService::WEB_CHANGE_SOURCE` | src/Domain/CloudDrive/Services/AI/CloudDriveAgentDriveStoreService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `CloudDriveAgentDriveStoreService::WRITTEN_BY_THIRD_PARTY_STATE` | src/Domain/CloudDrive/Services/AI/CloudDriveAgentDriveStoreService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `CloudDriveAgentDriveStoreService::buildOwnMaterialState()` | src/Domain/CloudDrive/Services/AI/CloudDriveAgentDriveStoreService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `CloudDriveAgentDriveStoreService::findNodeIdOfReference()` | src/Domain/CloudDrive/Services/AI/CloudDriveAgentDriveStoreService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `CloudDriveAgentDriveStoreService::markOwnMaterialOfCall()` | src/Domain/CloudDrive/Services/AI/CloudDriveAgentDriveStoreService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `CloudDriveAgentFileChangesService::findOwnMaterialSourcesOfConversationOfCall()` | src/Domain/CloudDrive/Services/AI/FileChanges/CloudDriveAgentFileChangesService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Skills new or updated, their `description` triggers: no new skill, no description change; `ddd-module-clouddrive-specialist`
  already routes the agent part (the drive store of ddd-agents, file states, own material).
- References updated in this pass: agent-part.md (the relabel changes only the state text, never
  `DriveNode::$isContentUntrusted`; only the calling conversation's tree counts; `isNodeMadeInConversationOfCall()`
  shares the map with the listing).
- Stale knowledge removed: none found; `isNodeMadeInConversationOfCall()` keeps its documented meaning (the first own
  change per node, same change types). The ddd-agents reference names the clouddrive side; both agree on the texts.
- `ddd-standards` / untrusted input: no token, link, secret, env variable or setting; no new sink.
- Trigger questions:
  - "The agent's `listFiles` shows `your web download of this conversation (content from the web)` on a file in
    `.agent/web/`; where does that come from and may it delete the file?" → `ddd-module-clouddrive-specialist`
    (agent-part.md, "File changes of a call").
  - "Does listing a big folder now hit the file-change record once per file?" → `ddd-module-clouddrive-specialist`
    (agent-part.md: once per page, only with content of a third party on it).

## Review findings

- (a) holds: `markOwnMaterialOfCall()` touches only `AgentDriveFile::$state` of files whose state is exactly
  `written by a third party` (src/Domain/CloudDrive/Services/AI/CloudDriveAgentDriveStoreService.php:831); both new
  texts keep "content from the web" / "content written by a third party". The content read
  (`readDriveFileContent()`) and the copy path (`isContentUntrusted` carried at :405) do not read the state.
- (b) holds: the map comes from `AIConversationFileChangesService::findOfConversationTree()`, one query filtered by
  `rootConversationId` of the call's conversation; a node another tree made is not in it and keeps its label (test
  `drive/24301`). Within one tree a delegated conversation's file counts as own, as the trash rule already did.
- (c) holds: one record read per page (`markOwnMaterialOfCall()` once per `listDriveFiles()` return path, :246 / :271,
  and once per `findFiles` page in CloudDriveAgentDriveFileFinderService.php:158), skipped when no listed file of a
  `drive/<id>` reference carries the third-party state (tests: `recordReadCount` 1 and 0). The read loads every file
  change of the tree (no limit); fine at today's sizes, worth a filter by node ids if trees grow large.
- (e) holds: the `## Unreleased` entry names the labels, the two methods and the fallback before ddd-agents 0.50; no
  host action, the floor (`conflict <0.46.0`) is unchanged.
- Public repository: the new test used a real third-party domain and an internal scenario id; replaced by
  `example.org` in this pass.
- Note (not blocking): `findOwnMaterialSourcesOfConversationOfCall()` returns `array<int, string|null>` (a flat id →
  source map of scalars, not a struct or object map).
