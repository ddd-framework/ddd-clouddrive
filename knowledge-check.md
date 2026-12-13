# Knowledge check 2.13.1

Version: 2.13.1
Since: v2.13.0

## Changelog entries

- **fix: a search with a filter and no words no longer answers 400 "Property "query" is missing"** for one space, a folder and a connected drive: `query` is optional on `DriveSearchGetRequestDto` and `DriveExternalSearchGetRequestDto` (as on `DriveCrossSpaceSearchGetRequestDto`; the screen leaves an empty query out). Without words and without any filter the routes refuse with `DriveSearchRequest::WORDS_OR_FILTER_REQUIRED_MESSAGE` (400, a sentence for people; `DriveSearchGetRequestDto::requireWordsOrFilter()`, `DriveExternalSearchGetRequestDto::requireWordsOrFilter()`). A filter-only search is never translated. — `references/external-drives-and-search.md` › "Content search of our spaces" table (build commit: row for both `requireWordsOrFilter()` and `WORDS_OR_FILTER_REQUIRED_MESSAGE`), › "One request shape for every search" (this pass: `query` optional on all three routes, the 400 before 2.13.1 and the 400 without words and filters, filter-only order, never translated) and › "Query translation by the host" (this pass: a filter-only search is never translated); SKILL.md troubleshooting row "a search with a filter and no words answers 400 …" (this pass); README.md "One request shape for every search" (this pass)
- **feat: `DriveSearchResult::$orderedBy`** (`DriveSearchResult::ORDERED_BY_MODIFIED`), on `DriveNodesGetResponseDto` and `DriveCrossSpaceSearchGetResponseDto` and the web types: a drive service from 3.13.1 answers `MODIFIED` for a search without words (every match, newest change first), so a screen can say so. A connected drive's search keeps the provider's order. — `references/external-drives-and-search.md` › "Content search of our spaces" table (build commit: row for `$orderedBy` on the result and both DTOs) and › "One request shape for every search" (this pass: drive service 3.13.1, the provider's order on a connected drive); `references/web-screen-and-places.md` (this pass: `orderedBy` on `DriveNodesResponse` / `DriveCrossSpaceSearchResponse`, types only); SKILL.md capability row of connected drives and search (this pass); README.md (this pass)

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `DriveCrossSpaceSearchGetResponseDto::$orderedBy` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveCrossSpaceSearchGetResponseDto.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveExternalSearchGetRequestDto::requireWordsOrFilter()` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveExternalSearchGetRequestDto.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveNodesGetResponseDto::$orderedBy` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveNodesGetResponseDto.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchGetRequestDto::requireWordsOrFilter()` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveSearchGetRequestDto.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchRequest::WORDS_OR_FILTER_REQUIRED_MESSAGE` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchRequest.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchResult::$orderedBy` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchResult.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchResult::ORDERED_BY_MODIFIED` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchResult.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-specialist` updated: the capability row
  of connected drives and search names filter-only searches in every scope and `orderedBy` `MODIFIED`; a new
  troubleshooting row for the 400 Property "query" is missing (before 2.13.1) and the intended 400 without words and
  filters. The description (1015 of 1024 characters) already names "file search" and "a drive call answers 4xx"; no new
  capability area, unchanged.
- References and READMEs updated: `references/external-drives-and-search.md` (build commit: two table rows; this pass:
  "One request shape for every search" says `query` is optional on all three routes, the filter-only order, no
  translation and the 400; "Query translation by the host" excludes filter-only searches);
  `references/web-screen-and-places.md` (`orderedBy` on the raw answer types); README.md "One request shape for every
  search" (optional `query`, the order, the 400). web/README.md describes the screen's own requests ("filters without
  words keep listing `/children`" is the screen's choice, still true; the npm side adds only one optional field to two
  answer types, no new export): no change.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): no symbol renamed or
  removed. A search of the skill, its references, README.md and web/README.md for "required", "is missing", "without
  words", "filter-only", "all spaces only" and "needs words" finds no statement that `query` is required or that a
  filter-only search works across all spaces only; "No words and no filter is a 400" under `GET /search` stays true.
  `i18n/server-messages.json` (build commit) moved the origin `DriveSearchService::searchReadableSpaces` to the new
  sentence; the short "A search needs words or a filter." stays for `ExternalDriveAdminService::readSearchPage`, which
  still throws it.
- ddd-standards: no new setting, env variable, token, link or secret. `requireWordsOrFilter()` checks a method-local
  list of the DTO's own filter values and returns nothing; `orderedBy` is a nullable string with a typed constant. No
  struct-shaped array on public surface, no `private`.

## Trigger questions

- "Searching one space with only a type filter and an empty search field answers 400 Property "query" is missing —
  how do I search by filter alone?" -> `ddd-module-clouddrive-specialist` (troubleshooting row ->
  `references/external-drives-and-search.md` › "One request shape for every search").
- "Our drive search without words returns hits in an odd order — can the screen tell it is newest first rather than
  ranked?" -> `ddd-module-clouddrive-specialist` (capability row, `orderedBy` `MODIFIED` ->
  `references/external-drives-and-search.md`, `references/web-screen-and-places.md`).
