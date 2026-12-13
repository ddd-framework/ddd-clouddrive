# Knowledge check 2.17.0

Version: 2.17.0
Since: v2.16.0

## Changelog entries

- **feat: `DriveSearchResult::$contentIndexPendingFileCount` and `DriveSearchResult::$contentWordsPendingFileCount`** (also on `DriveNodesGetResponseDto` and `DriveCrossSpaceSearchGetResponseDto`, web types): the drive service (3.15.3) counts the files of the searched places whose index work is still owed, and of them those whose words are not indexed yet. A file uploaded a minute ago and not found yet is explained, also when it is not among the hits (`meaningPendingFileCount` covers only the page's hits). Optional, null from older services; not `#[Required]`. — `references/external-drives-and-search.md` answer-fields table (build commit); this pass: SKILL.md troubleshooting row "a file uploaded a minute ago is not found at all", `references/web-screen-and-places.md` raw-answers paragraph (types only, the hook does not map them), web/README.md file search paragraph

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `DriveCrossSpaceSearchGetResponseDto::$contentIndexPendingFileCount` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveCrossSpaceSearchGetResponseDto.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveCrossSpaceSearchGetResponseDto::$contentWordsPendingFileCount` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveCrossSpaceSearchGetResponseDto.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveNodesGetResponseDto::$contentIndexPendingFileCount` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveNodesGetResponseDto.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveNodesGetResponseDto::$contentWordsPendingFileCount` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveNodesGetResponseDto.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchResult::$contentIndexPendingFileCount` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchResult.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchResult::$contentWordsPendingFileCount` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchResult.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-specialist` (SKILL.md troubleshooting,
  references `external-drives-and-search.md`, `web-screen-and-places.md`). No new capability area: the description
  already names the file search and sits at the length limit; the new troubleshooting row routes the question to the
  reference. Unchanged.
- References and READMEs updated: `references/external-drives-and-search.md` (build commit: the
  `contentIndexPendingFileCount` / `contentWordsPendingFileCount` row); `references/web-screen-and-places.md` (this pass:
  the 2.17.0 raw-answer types); SKILL.md troubleshooting (this pass: one new row, distinct from the
  `meaningPendingFileCount` row, which covers only the page's hits); web/README.md (this pass: the 2.17.0 types).
  README.md (PHP side) and the other references: no change, no route or setting changed.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): no symbol renamed or
  removed. Searched the skill, its references, README.md, web/README.md and AGENTS.md for `PendingFileCount`,
  "after upload", "not found yet", "being indexed", "index work": no contradiction; the `meaningPendingFileCount`
  texts stay correct (hits of the page only).
- ddd-standards: no setting, env variable, token, link or secret; nothing to send back.

## Trigger questions

- "A file I uploaded a minute ago does not show up in the drive search at all — is the upload broken?" ->
  `ddd-module-clouddrive-specialist` (SKILL.md troubleshooting -> `references/external-drives-and-search.md`:
  `contentIndexPendingFileCount`, `contentWordsPendingFileCount`, drive service 3.15.3).
- "How can the drive screen say 'N files are still being indexed' after a search?" ->
  `ddd-module-clouddrive-specialist` (`references/web-screen-and-places.md` raw-answers paragraph, web/README.md: the
  2.17.0 web types on `DriveNodesResponse` / `DriveCrossSpaceSearchResponse`).
