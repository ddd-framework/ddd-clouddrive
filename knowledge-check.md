# Knowledge check 2.16.0

Version: 2.16.0
Since: v2.15.0

## Changelog entries

- **feat: `CloudDriveScreenProps.fileSearch`** (`Omit<FileSearchOptions, 'useFileSearch'>`): `assistantName` (the button reads "Ask Mia"), `onAsk`, `askLabel`, `showErrorDetails` and the other options of admin-ui's file search box reach it through the drive screen; the screen keeps setting the data hook and the connected drives. — `references/web-screen-and-places.md` file search bullet and web/README.md file search list (build commit: `CloudDriveScreenProps.fileSearch`, the screen sets the data hook); no change in this pass
- **feat: `DriveSearchResult::$meaningPendingFileCount`** (also on `DriveNodesGetResponseDto` and `DriveCrossSpaceSearchGetResponseDto`) **and `DriveNodeListItem::$isMeaningPending`**: the drive service (3.15.2) says which hits still wait for the meaning vectors of their text (a backlog after an upload), so a low meaning rank right after an upload is not read as a bad match. Optional, null from older services; not `#[Required]`. — `references/external-drives-and-search.md` answer-fields table (build commit); this pass: SKILL.md troubleshooting row "a file found right after its upload ranks low by meaning", `references/web-screen-and-places.md` raw-answers paragraph (types only, the hook does not map them), web/README.md file search paragraph
- **feat: `DriveSearchResult::MEANING_SKIPPED_REASON_INDEX_UNAVAILABLE` and `DriveSearchResult::SKIPPED_STAGE_CONTENT`**: the service's content index did not answer and the hits are by name only. Web types: `'CONTENT'` in `skippedStages`, `meaningPendingFileCount`, `isMeaningPending`. — `references/external-drives-and-search.md` `meaningSkippedReason` row (build commit); this pass: the `skippedStages` row of the same table and its "Slow searches" paragraph name `SKIPPED_STAGE_CONTENT` (the stage is a failed part, not only a budget cut), SKILL.md troubleshooting row "a search answer lacks some parts", `references/web-screen-and-places.md` and web/README.md (`'CONTENT'` in the web types)

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `DriveCrossSpaceSearchGetResponseDto::$meaningPendingFileCount` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveCrossSpaceSearchGetResponseDto.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveNodeListItem::$isMeaningPending` | src/Domain/CloudDrive/Entities/Nodes/DriveNodeListItem.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveNodesGetResponseDto::$meaningPendingFileCount` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveNodesGetResponseDto.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchResult::$meaningPendingFileCount` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchResult.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchResult::MEANING_SKIPPED_REASON_INDEX_UNAVAILABLE` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchResult.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchResult::SKIPPED_STAGE_CONTENT` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchResult.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-specialist` (SKILL.md troubleshooting,
  references `external-drives-and-search.md`, `web-screen-and-places.md`). No new capability area: the description
  already names the file search and the search answer and sits at the length limit; the troubleshooting rows route the
  new questions to the reference. Unchanged.
- References and READMEs updated: `references/external-drives-and-search.md` (build commit: `meaningPendingFileCount`
  row, `INDEX_UNAVAILABLE` in the reason row; this pass: `SKIPPED_STAGE_CONTENT` in the `skippedStages` row and in
  "Slow searches"); `references/web-screen-and-places.md` (build commit: `CloudDriveScreenProps.fileSearch`; this pass:
  the 2.16.0 raw-answer types); SKILL.md troubleshooting (this pass: one new row, `CONTENT` in the skipped-parts row);
  web/README.md (build commit: `fileSearch`; this pass: the 2.16.0 types). README.md (PHP side) and the other
  references: no change, no route or setting changed.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): no symbol renamed or
  removed. Searched the skill, its references, README.md, web/README.md and AGENTS.md for `skippedStages`,
  `meaningSkippedReason`, `INDEX_UNAVAILABLE`, `meaningPending`, `fileSearch`, `older admin-ui`. Stale and fixed: the
  `skippedStages` row and "Slow searches" listed the stages as complete without `CONTENT` and said only "to stay
  fast"; SKILL.md's skipped-parts row listed the stages without `CONTENT`; "an older admin-ui ignores them" in
  `web-screen-and-places.md` (impossible under the peer range `>=0.22.0 <1`, removed).
- ddd-standards: no setting, env variable, token, link or secret; nothing to send back.

## Trigger questions

- "The drive screen's file search should read 'Ask <assistant>' and open our agent on click — how does the host pass
  the search box's options?" -> `ddd-module-clouddrive-specialist` (`references/web-screen-and-places.md` file search
  bullet: `CloudDriveScreenProps.fileSearch`, the screen sets the data hook).
- "A PDF uploaded a minute ago is found but ranks far down by meaning — is the match bad?" ->
  `ddd-module-clouddrive-specialist` (SKILL.md troubleshooting -> `references/external-drives-and-search.md`:
  `meaningPendingFileCount`, `isMeaningPending`, drive service 3.15.2).
- "A search answers only name hits and `skippedStages` holds `CONTENT` — what happened?" ->
  `ddd-module-clouddrive-specialist` (SKILL.md skipped-parts row, `references/external-drives-and-search.md`:
  `SKIPPED_STAGE_CONTENT`, `MEANING_SKIPPED_REASON_INDEX_UNAVAILABLE`: the content index did not answer).
