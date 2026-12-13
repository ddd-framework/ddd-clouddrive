# Knowledge check 2.13.0

Version: 2.13.0
Since: v2.12.0

## Changelog entries

- **feat: `DriveSearchResult::$skippedStages`** (`DriveSearchResult::SKIPPED_STAGE_MEANING`, `SKIPPED_STAGE_FURTHER_MATCHES`, `SKIPPED_STAGE_MEANING_SENTENCES`, `SKIPPED_STAGE_PLACE_COUNTS`, `SKIPPED_STAGE_FACETS`) and **`DriveSearchResult::$searchTimings`**, on `DriveNodesGetResponseDto` and `DriveCrossSpaceSearchGetResponseDto` too: what the drive service left out of the answer, and the stages with their milliseconds in `Server-Timing` form (the host's `translate`, `service`, `rank`, … then the service's prefixed `service-`; `CloudDriveControllerTrait::buildSearchTimings()`). The host's route need not pass the header on. — `references/external-drives-and-search.md` › "Release 2 of the search" (rows for `$skippedStages` with the five constants and `$searchTimings`, on both DTOs; build commit) and › "Slow searches" (this pass: both admin routes put `searchTimings` into the answer through `buildSearchTimings()`, the stage names, the `service-` prefix, drive service 3.13.0, the meaning of each skipped stage, ranking and cut always run); `references/web-screen-and-places.md` (this pass: `DriveNodesResponse` / `DriveCrossSpaceSearchResponse` carry both fields, types only); SKILL.md capability row and troubleshooting row "a search answer lacks some parts … or its stage times are needed" (this pass)
- **fix: the query translation prompt asks for the other languages only**, never the query's own spelling ("lernkartne" -> "lernkarten" made the typo a translation hit). A drive service from 3.13.0 also treats such a term as the correction. — `references/external-drives-and-search.md` › "Query translation by the host" (this pass: **Other languages only (from 2.13.0)** paragraph: the prompt rule, a host override of `config/app/AI/Prompts/CloudDrive/Search/QueryTranslation.md` takes the rule, drive service 3.13.0 searches a translated term within two edits as `correctedQuery` and drops a word recognised as a filter from the translations); SKILL.md troubleshooting row "a misspelt query … stays uncorrected, or a filter word is searched as a translation" (this pass). The prompt file itself carries the rule and a second example

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `CloudDriveControllerTrait::buildSearchTimings()` | src/Presentation/Api/Admin/CloudDrive/CloudDriveControllerTrait.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveCrossSpaceSearchGetResponseDto::$searchTimings` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveCrossSpaceSearchGetResponseDto.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveCrossSpaceSearchGetResponseDto::$skippedStages` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveCrossSpaceSearchGetResponseDto.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveNodesGetResponseDto::$searchTimings` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveNodesGetResponseDto.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveNodesGetResponseDto::$skippedStages` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveNodesGetResponseDto.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchResult::$searchTimings` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchResult.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchResult::$skippedStages` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchResult.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveSearchResult::SKIPPED_STAGE_FACETS` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchResult.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchResult::SKIPPED_STAGE_FURTHER_MATCHES` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchResult.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchResult::SKIPPED_STAGE_MEANING` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchResult.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchResult::SKIPPED_STAGE_MEANING_SENTENCES` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchResult.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchResult::SKIPPED_STAGE_PLACE_COUNTS` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchResult.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-specialist` updated: the capability row
  of connected drives and search names `skippedStages` and `searchTimings`; two troubleshooting rows (misspelt query
  uncorrected / filter word translated; an answer lacking parts or its stage times). The description already names
  "file search (query translation, hit widget)" and stays unchanged (no new capability area).
- References and READMEs updated: `references/external-drives-and-search.md` (build commit: the two rows of "Release 2
  of the search"; this pass: the other-languages paragraph under "Query translation by the host" with the host's prompt
  override and the drive service 3.13.0 behaviour (two-edit spelling as `correctedQuery`, filter words out of the
  translations); "Slow searches" extended by the answer's `searchTimings` / `skippedStages`);
  `references/web-screen-and-places.md` (the two optional fields of the raw answer types). README.md and web/README.md
  list neither the answer fields of the search nor the prompt rules; no change needed. The npm side (`web/`) adds only
  two optional fields to `DriveNodesResponse` and `DriveCrossSpaceSearchResponse`; no new export.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): no symbol renamed or
  removed. "Slow searches" said the service's stages come only as the `Server-Timing` header; it now adds that the
  answer carries them too, so a host route no longer needs to pass the header on (the header sentence stays true). A
  search of the skill, references, README.md and web/README.md for "lernkarten" and "own spelling" finds no statement
  that the translation may give the query's own spelling. The 2.12.0 troubleshooting row on corrections stays true.
- ddd-standards: no new setting, env variable, token or secret; `search.enrichmentBudgetMilliseconds` named in the
  docblocks is the drive service's setting. `buildSearchTimings()` takes a method-local stage => milliseconds map of
  ints (no objects, no struct) and returns a string; `skippedStages` is a flat `string[]`. No own HMAC or link format.

## Trigger questions

- "Our drive search answer has no meaning hits and no facets, how do I see what the service skipped and where the time
  went?" -> `ddd-module-clouddrive-specialist` (troubleshooting row on missing parts / stage times ->
  `references/external-drives-and-search.md` › "Slow searches").
- "Do I need to forward the drive service's Server-Timing header through my admin search route?" ->
  `ddd-module-clouddrive-specialist` (`searchTimings` in the answer, "Slow searches").
- "A typo like 'lernkartne' shows translated hits but is never corrected — what changed and do I have to touch our
  QueryTranslation prompt override?" -> `ddd-module-clouddrive-specialist` (troubleshooting row ->
  "Query translation by the host" › Other languages only).
