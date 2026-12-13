# Knowledge check 2.5.1

Version: 2.5.1
Since: v2.5.0

## Changelog entries

- **fix(search): the answer fields of a drive service's content search are declared** — `meaningSkipped` and `meaningSkippedReason` on `DriveNodesGetResponseDto` and `DriveCrossSpaceSearchGetResponseDto`, `matchedPart` on `DriveNodeListItem` (`MATCHED_PART_PASSAGE`, `MATCHED_PART_DESCRIPTION`), `DriveSearchResult::$meaningSkippedReason` (`MEANING_SKIPPED_REASON_DEADLINE`, `MEANING_SKIPPED_REASON_EMBEDDER_UNAVAILABLE`) read from the service's answer. A drive service serialises through these classes, so it answers the fields only with this release installed. All optional, false / null by default: an older service still works, nothing to change. — `ddd-module-clouddrive-specialist` › `references/external-drives-and-search.md` › "Content search of our spaces" (field table: `DriveNodeListItem::$matchedPart` with `MATCHED_PART_*`, `DriveSearchResult::$meaningSkippedReason` with `MEANING_SKIPPED_REASON_*`, the answer DTOs' `meaningSkipped` / `meaningSkippedReason`); CHANGELOG › Unreleased › "Host / operator" (with drive server 3.5.1; older servers leave them out, nothing breaks)

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `DriveCrossSpaceSearchGetResponseDto::$meaningSkipped` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveCrossSpaceSearchGetResponseDto.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveCrossSpaceSearchGetResponseDto::$meaningSkippedReason` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveCrossSpaceSearchGetResponseDto.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveNodeListItem::$matchedPart` | src/Domain/CloudDrive/Entities/Nodes/DriveNodeListItem.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveNodeListItem::MATCHED_PART_DESCRIPTION` | src/Domain/CloudDrive/Entities/Nodes/DriveNodeListItem.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveNodeListItem::MATCHED_PART_PASSAGE` | src/Domain/CloudDrive/Entities/Nodes/DriveNodeListItem.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveNodesGetResponseDto::$meaningSkipped` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveNodesGetResponseDto.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveNodesGetResponseDto::$meaningSkippedReason` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveNodesGetResponseDto.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchResult::$meaningSkippedReason` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchResult.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchResult::MEANING_SKIPPED_REASON_DEADLINE` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchResult.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchResult::MEANING_SKIPPED_REASON_EMBEDDER_UNAVAILABLE` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchResult.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Skills new or updated, their `description` triggers: no new skill. `ddd-module-clouddrive-specialist` unchanged
  in its `description`: "content search of our spaces" already routes questions about the search answer's fields
  (trigger questions below); the change adds fields to an existing answer, no new capability to surface.
- References and READMEs updated: `references/external-drives-and-search.md` field table (three new rows:
  `DriveNodeListItem::$matchedPart`, `DriveSearchResult::$meaningSkippedReason`, the answer DTOs' `meaningSkipped` /
  `meaningSkippedReason`). README needs no change: its search paragraph names the older fields only as examples and
  points to the reference. CHANGELOG: "Host / operator" added in this pass (fields with drive server 3.5.1, older
  servers leave them out, nothing breaks).
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): none found. No symbol
  renamed or removed since v2.5.0; the reference's "the answer is additive (an older service sends none of it)" still
  holds; the 2.5.0 entry "works … fully with 3.5.1" is now backed by these declarations. The host's admin search
  routes (`CloudDriveControllerTrait::searchDriveNodes()`, `searchDriveNodesAcrossSpaces()`) hydrate the answer into
  the two DTOs, so the new fields pass to the screen without further code. `ddd-standards`: nothing concerned (no
  token, link, secret or setting).
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "Why did the drive search skip the meaning part, and where does the admin answer say so?" →
    `ddd-module-clouddrive-specialist` (`external-drives-and-search.md` field table: `meaningSkipped`,
    `meaningSkippedReason` `DEADLINE` / `EMBEDDER_UNAVAILABLE`).
  - "How do I tell a hit found in a file's text from one found by its description?" →
    `ddd-module-clouddrive-specialist` (`DriveNodeListItem::$matchedPart`, `PASSAGE` / `DESCRIPTION`).
- Review findings of this pass (code, not knowledge; reported to the maintainer):
  - A drive service answers these fields only when its own installed ddd-clouddrive is 2.5.1 or later: the drive
    server's committed `composer.lock` must move to 2.5.1 before its 3.5.1 image is built, else the image answers none
    of them (see the knowledge pass of ddd-clouddrive-server 3.5.1).
