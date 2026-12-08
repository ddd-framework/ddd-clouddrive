# Knowledge check 0.16.0

Version: 0.16.0
Since: v0.15.10

## Changelog entries

- **Connected drives follow the FILES level of their place** (ddd-agents 0.36.0; mount mode, the four
  `…InMount()` writes through `runOutwardStep()`, the Management tools' routing, read-only without place levels) —
  SKILL.md ("The agent part — short", troubleshooting row "the agent's write into a connected drive answers
  read-only"); references/agent-part.md ("Mode by the level of the place", "Writes through the mount", evals);
  README.md ("Connected drives writable by place", Evals).
- **`DriveFolder` card facts** (`fileCount`, `folderCount`, `filesSizeBytes`, `hasMoreEntries`, `thumbnails`; web row,
  `+N`, "Opened") — references/agent-part.md ("The composed-node schema part"); references/web-screen-and-places.md
  ("The chat widgets `DriveFolder` and `DriveLocation`"); web/README.md (block `DriveFolder`); references/web-exports.md.
- **`showDriveFolder` opens folders of connected drives** (`externalItemId`, `reference` `external/<id>`, nullable
  `driveNodeId`, `externalItemIdOfCanvasReference()`) — references/agent-part.md; references/web-screen-and-places.md;
  README.md (tool list).
- **Copy files of our drive into a connected drive** (`POST {external}/spaces/{id}/items/copyFromDrive`,
  `ExternalDriveAdminService::copyDriveNodesIntoFolder()`, `DriveExternalBulkItemResult::$driveNodeId`) — SKILL.md
  (map row "Copy to"); references/external-drives-and-search.md (route table and the `copyFromDrive` paragraph);
  web/README.md (`useCopyDriveNodesIntoExternalDriveMutation`).
- **`registerCloudDriveCanvases({ folderCanvasBody, renderFolderThumbnailRow })`** — references/web-screen-and-places.md;
  web/README.md (`./canvas` row and "a host's own folder body").
- Host steps 1–4 of `## Unreleased` — CHANGELOG.md; the same references.

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `CloudDriveExternalControllerTrait::copyDriveNodesIntoExternalDrive()` | src/Presentation/Api/Admin/CloudDrive/CloudDriveExternalControllerTrait.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveExternalBulkItemResult::$driveNodeId` | src/Domain/CloudDrive/Entities/External/DriveExternalBulkItemResult.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveExternalBulkItemResult::okForNode()` | src/Domain/CloudDrive/Entities/External/DriveExternalBulkItemResult.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveExternalBulkItemResult::skippedForNode()` | src/Domain/CloudDrive/Entities/External/DriveExternalBulkItemResult.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveExternalCopyFromDriveRequestDto` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveExternalCopyFromDriveRequestDto.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveFolderConversationWidget::$externalItemId` | src/Domain/CloudDrive/Entities/AI/Conversations/Widgets/DriveFolderConversationWidget.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `DriveFolderConversationWidget::$fileCount` | src/Domain/CloudDrive/Entities/AI/Conversations/Widgets/DriveFolderConversationWidget.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `DriveFolderConversationWidget::$filesSizeBytes` | src/Domain/CloudDrive/Entities/AI/Conversations/Widgets/DriveFolderConversationWidget.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `DriveFolderConversationWidget::$folderCount` | src/Domain/CloudDrive/Entities/AI/Conversations/Widgets/DriveFolderConversationWidget.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `DriveFolderConversationWidget::$hasMoreEntries` | src/Domain/CloudDrive/Entities/AI/Conversations/Widgets/DriveFolderConversationWidget.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `DriveFolderConversationWidget::$reference` | src/Domain/CloudDrive/Entities/AI/Conversations/Widgets/DriveFolderConversationWidget.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `DriveFolderConversationWidget::$thumbnails` | src/Domain/CloudDrive/Entities/AI/Conversations/Widgets/DriveFolderConversationWidget.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `DriveFolderConversationWidget::MAX_LISTED_ENTRIES` | src/Domain/CloudDrive/Entities/AI/Conversations/Widgets/DriveFolderConversationWidget.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `DriveFolderConversationWidget::MAX_THUMBNAILS` | src/Domain/CloudDrive/Entities/AI/Conversations/Widgets/DriveFolderConversationWidget.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `DriveFolderConversationWidget::applyFolderContents()` | src/Domain/CloudDrive/Entities/AI/Conversations/Widgets/DriveFolderConversationWidget.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `DriveFolderConversationWidget::applyFolderContentsOfDriveNodes()` | src/Domain/CloudDrive/Entities/AI/Conversations/Widgets/DriveFolderConversationWidget.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `DriveFolderConversationWidget::applyFolderContentsOfExternalItems()` | src/Domain/CloudDrive/Entities/AI/Conversations/Widgets/DriveFolderConversationWidget.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `DriveFolderConversationWidgetOptions` | web/src/canvas/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-screen-and-places.md |
| `DriveFolderThumbnail` | src/Domain/CloudDrive/Entities/AI/Conversations/Widgets/DriveFolderThumbnail.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `DriveFolderThumbnailRowProps` | web/src/canvas/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-screen-and-places.md |
| `DriveFolderThumbnails` | src/Domain/CloudDrive/Entities/AI/Conversations/Widgets/DriveFolderThumbnails.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `DriveFolderWidgetFacts` | web/src/canvas/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-screen-and-places.md |
| `DriveFolderWidgetThumbnail` | web/src/canvas/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-screen-and-places.md |
| `ExternalDriveAdminService::copyDriveNodesIntoFolder()` | src/Domain/CloudDrive/Services/AI/External/ExternalDriveAdminService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `ExternalDriveAgentStoreService::PLACE_FILES_LEVELS_SERVICE_CLASS` | src/Domain/CloudDrive/Services/AI/External/ExternalDriveAgentStoreService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `ExternalDriveAgentStoreService::PLACE_STRICTNESS_BY_LEVEL` | src/Domain/CloudDrive/Services/AI/External/ExternalDriveAgentStoreService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `ExternalDriveAgentStoreService::arePlaceFilesLevelsAvailable()` | src/Domain/CloudDrive/Services/AI/External/ExternalDriveAgentStoreService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `ExternalDriveAgentStoreService::buildAudienceDescriptionOfMode()` | src/Domain/CloudDrive/Services/AI/External/ExternalDriveAgentStoreService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `ExternalDriveAgentStoreService::buildFolderWidgetOfPath()` | src/Domain/CloudDrive/Services/AI/External/ExternalDriveAgentStoreService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `ExternalDriveAgentStoreService::buildMountModeOfFilesLevel()` | src/Domain/CloudDrive/Services/AI/External/ExternalDriveAgentStoreService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `ExternalDriveAgentStoreService::createFolderInMount()` | src/Domain/CloudDrive/Services/AI/External/ExternalDriveAgentStoreService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `ExternalDriveAgentStoreService::findEffectiveFilesLevelOfSpace()` | src/Domain/CloudDrive/Services/AI/External/ExternalDriveAgentStoreService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `ExternalDriveAgentStoreService::findPlaceFilesLevelOfSpace()` | src/Domain/CloudDrive/Services/AI/External/ExternalDriveAgentStoreService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `ExternalDriveAgentStoreService::findStrictestPlaceFilesLevel()` | src/Domain/CloudDrive/Services/AI/External/ExternalDriveAgentStoreService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `ExternalDriveAgentStoreService::moveItemInMount()` | src/Domain/CloudDrive/Services/AI/External/ExternalDriveAgentStoreService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `ExternalDriveAgentStoreService::renameItemInMount()` | src/Domain/CloudDrive/Services/AI/External/ExternalDriveAgentStoreService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `ExternalDriveAgentStoreService::trashItemInMount()` | src/Domain/CloudDrive/Services/AI/External/ExternalDriveAgentStoreService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `MAX_DRIVE_FOLDER_THUMBNAILS` | web/src/canvas/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-screen-and-places.md |
| `createDriveFolderConversationWidget` | web/src/canvas/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-screen-and-places.md |
| `externalItemIdOfCanvasReference` | web/src/canvas/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-screen-and-places.md |
| `hiddenDriveFolderEntryCountOf` | web/src/canvas/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-screen-and-places.md |

## Knowledge pass (a fresh session, not the one that built the change)

Done by a session that did not build the change, over `git diff v0.15.10..HEAD` and `## Unreleased`.

- **Skill description:** `ddd-module-clouddrive-specialist` rewritten to 1,016 characters (limit 1,024, no `#`):
  adds "connected drives as places (writable by place level, copy from our drive)", "chat folder card and canvas" and
  the triggers "the agent … cannot write a connected drive", "saving drive files into Google Drive", "a host's own
  folder canvas". To make room it drops the words "REMOTE repositories", "copy origin", "list sort and filters
  (origin)", "(stream, x-accel)", "(prefix per scope)" and the triggers "delete an old version", "a space should show
  before it holds a file" (all still in the map table and the body).
- **References and READMEs updated by the change:** references/agent-part.md, references/external-drives-and-search.md,
  references/web-screen-and-places.md, README.md, web/README.md; this pass adds the troubleshooting row in SKILL.md.
- **Stale knowledge removed in this pass:** "external drives stay read-only" in an eval (README.md › Evals,
  references/agent-part.md) — a FAKE connection's drive now mounts by its place's level, `writableMounts` does not
  apply to it; code comments that still said "one read-only mount" / "read-only, checked per call" / "read-only mount"
  (`ExternalDriveAgentStoreService` class doc and `buildMountsOfCall()`, `CloudDriveAgentDriveStoreService::findMountsOfCall()`,
  `DriveSpace::EXTERNAL_SPACE_KIND`). Checked and already current: SKILL.md agent part (no "External spaces are
  read-only mounts"), the old refusal "showDriveFolder opens folders of our drives only" (gone from the code), the
  `driveNodeId` of the block ("always" only for blocks written before), the host registering the folder canvas
  (web/README.md and the reference say the host registers no canvas kind of its own). Linked skills of ddd-agents and
  agent-sandbox name no read-only connected drive of this package; the sandbox's state line ("connected drives: not
  in /workspace") still holds (the shell never writes them).
- **ddd-standards check (copyFromDrive):** names: every copy name passes `requireNameWithoutUnsafeCharacters()`
  (refusal `NAME_UNSAFE_CHARACTERS`), card and error names through `DriveNode::escapeUnsafeNameCharacters()`; the card's
  provider names (`applyFolderContentsOfExternalItems()`) and the folder title escaped too. Sizes: at most 200 ids
  (`MAX_BULK_ITEMS`), each file refused above `min(EXTERNAL_MAXIMUM_FILE_BYTES, the space's largest file)` before the
  read, and the byte read capped by `maxBytes` on the service. Foreign bytes: our released blob passes the external
  space's intake (type policy, scan) before the upload step. Rights: each node read under the person's USER context
  (`findNodeDetails()`, 404 when not readable), only `currentVersionId` (the released head), trashed nodes and nodes of
  an EXTERNAL space refused. No own token, HMAC or secret.
- **Trigger questions** (fresh-session choice: `ddd-module-clouddrive-specialist`):
  - "The agent says the Google Drive folder is read-only although I set the place to write — why?"
  - "How does a person save files of our drive into a connected Google Drive from our screen?"
  - "Can the agent open a folder of a connected drive beside the chat, with thumbnails?"
  - "Our host has its own folder canvas — how do we plug it into the drive's `cloudDriveFolder` canvas?"
- **Checks:** `vendor/bin/phpunit` 618 tests OK (75 skipped: server-backed); integration suite against the server
  (`DDD_CLOUDDRIVE_SERVER_TEST_DB=1`, server PostgreSQL 5436 in docker, stopped afterwards) 75 tests OK; `web/`:
  `pnpm typecheck` clean, `pnpm test` 273 tests OK, `pnpm build` OK, `pnpm i18n:check` 225 keys OK;
  `ddd-knowledge-check release --since v0.15.10`: 41 of 41 new symbols named, 781 symbols and 19 links, 0 findings;
  only the version complaint before the bump.

## Review findings

Fixed in this pass:

- `fix(web)`: `parseDriveFolderWidgetPayload()` read `driveNodeId` / `externalItemId` only as JSON numbers; before
  0.16.0 `Number(driveNodeId)` also took a numeric string, so such a block drew nothing (test added).
- `fix(external)`: an empty `driveNodeIds` list was refused naming `driveExternalItemIds`
  (`requireBulkItemIds()` takes the field name; test added, also the 200 cap).

Checked, no defect:

- Every mount write path honours the level: `createDriveFolder`, `organizeDriveFiles` (rename, `moveTo`) and
  `trashDriveFiles` refuse a read-only mount (`requireWritableExternalPath()`) and otherwise end in
  `runOutwardStep()` with `itemId` / `parentFolderId`; a move takes both, so ddd-agents applies the stricter place;
  `moveTo` into another connected drive or our drive is refused (copy instead); `copyFiles` is a gated target
  (`transferIntoMount()`, no second mount consent); `saveDriveFiles` and `ensureDriveFolder` refuse an external
  target; the sandbox never mirrors connected drives. Older ddd-agents: `arePlaceFilesLevelsAvailable()` is false
  without the service class or on a failing probe (logged), every mount stays `READ_ONLY`, the write methods are never
  reached, so the classes new in 0.36.0 are never loaded.
- copyFromDrive: per-file result, one refusal never stops the others (same catch set as `copyItems()`); a name taken
  in the target or earlier in the same batch gets the host's copy name (`recordCopy()`); the uploaded blob is
  discarded when the step fails.
- Thumbnail cost: one listing per `showDriveFolder` (our drive: one page of 51 nodes, `includeSystem` false; a
  connected drive: the mirror listing the agent's `listFiles` uses); the pictures are fetched by the viewer's card
  query, never by the tool. A failed listing leaves the facts out.
- A block without facts renders the launcher exactly as before (`facts === null` returns it unchanged).

Open (not fixed here):

- **ddd-agents overrides the mount's consent decision.** `AgentDriveStoresService::applyOutwardWriteConsentDecision()`
  resets `isOutwardWriteConsentRequired` of every outward-visible `READ_WRITE` mount to `AI.drives.outwardWritesNeedConsent`
  (default true), so a SEND_BY_RULE connected drive shows "write with consent" in the mount list although
  `runOutwardStep()` writes without a yes. Harmless (stricter wording, no second card: the tools only refuse
  `READ_ONLY`, `copyFiles` skips the mount consent for a gated target), but misleading for the model. Smallest fix in
  ddd-agents: keep a decision the store already made (`isOutwardWriteConsentRequired !== null`).
- `trashDriveFiles` with several connected-drive paths at WRITE_WITH_APPROVAL asks one card per path in turn (no
  bundle key on `runMountWriteStep()`), and our-drive paths before them run again on the retry.
- copyFromDrive applies no file-flow rule to a PERSONAL file going out into a connected drive; the agent's
  `transferIntoMount()` does not either. Acceptable for a person's own step (the person could download it), a point for
  the owner if outward copies of personal folders should ask.
- The card's facts (file names of up to four thumbnails, counts) are written into the block under the agent's
  call; a reader of the conversation without the read right sees those names (the canvas and the pictures stay
  under the viewer's rights).

## Design point: copyFromDrive follows the connection's CREATE level, not the place level

ddd-agents 0.36.0 enforces the place level only in `runOutwardStep()` (the agent); `runPersonStep()` checks the
person's reach and the connection's level for the operation. copyFromDrive is consistent with every other person's
write of the screen (upload, new folder, rename, move, copy within the drive): none of them looks at the place level.
Against "the place level limits the agent; the team works with the place's level" it does **not** match: a place set
to READ ("read only here") still takes a person's upload or copy. Smallest change (not built): in ddd-agents
`runPersonStep()` apply `AgentConnectionDrivePlaceLevelsService::findPlaceFilesLevelOfOperation()` for FILES writes
with a READ place refusing (403 naming the place); WRITE_WITH_APPROVAL and SEND_BY_RULE pass for a person (their
click is the yes). In this package, `ExternalDriveAdminService::requireLevelFor()` would lower the answered level by
`AgentConnectionDriveRoot::ceilingOfPlaceFilesLevel(findPlaceFilesLevelOfSpace())` so the screen hides the write
actions of a READ place. Owner decision first.
