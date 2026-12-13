# Knowledge check 2.14.0

Version: 2.14.0
Since: v2.13.1

## Changelog entries

- **feat: the raw cosine similarity of the meaning search on every answer**: `DriveNodeListItem::$meaningSimilarity` on each hit the meaning search found (a MEANING hit, and any other hit that also matched by meaning), and `DriveSearchResult::$bestMeaningSimilarity` / `DriveSearchResult::$meaningSimilarityAtRank5` (the best and the fifth best of the search's candidates), on `DriveNodesGetResponseDto` and `DriveCrossSpaceSearchGetResponseDto` and the web types too. `searchScore` stays the fused rank score. A drive service from 3.15.0 sends them; older ones answer null. — `references/external-drives-and-search.md` › "Content search of our spaces" table (build commit: row for the three properties, `searchScore` as the fused rank score); `references/web-screen-and-places.md` (this pass: the raw answer types `DriveNodesResponse` / `DriveCrossSpaceSearchResponse` and `DriveNodeListItem`, types only); SKILL.md capability row of connected drives and search and a troubleshooting row "… always null" (this pass); README.md content search paragraph (this pass)
- **fix: every search route takes the type filter as `families`** (`family` adds one), as the space route did: the all-areas route ignored it and answered "A search needs words or a filter" to `families=PDF`. `DriveSearchRequest::$families` (`DriveSearchRequest::FILTER_FAMILIES`, `DriveSearchRequest::parseFamilies()`, an unknown family answers 400 naming it) is sent to the drive service (3.15.0 applies it across spaces); on a connected drive a family that is a kind (PDF, DOCUMENT, SPREADSHEET, PRESENTATION, IMAGE, TEXT) applies as that kind, the others come back in `unsupportedFilters`. `families` is the name of the docs and the web requests (`crossSpaceSearch` and `externalSearch` take `families` like `search`); `kinds` stays accepted on every route (folders, the kinds of connected drives). — `references/external-drives-and-search.md` › "Content search of our spaces" table (build commit: row for `DriveSearchRequest::$families`, `FILTER_FAMILIES`, `parseFamilies()`) and › "One request shape for every search" (this pass: `families` in the shape on every route, 400 on an unknown family, drive service 3.15.0 across spaces, kinds vs `unsupportedFilters` on a connected drive, `family` on `GET /search` too, `kinds` stays); `references/web-screen-and-places.md` (this pass: the builders `search` / `crossSpaceSearch` / `externalSearch` take `families`); SKILL.md capability row and a troubleshooting row for the 400 on `GET /search` with `families=PDF` (this pass); README.md "One request shape for every search" (this pass)

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `DriveCrossSpaceSearchGetRequestDto::$families` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveCrossSpaceSearchGetRequestDto.php | left out: *RequestDto |
| `DriveCrossSpaceSearchGetRequestDto::$family` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveCrossSpaceSearchGetRequestDto.php | left out: *RequestDto |
| `DriveCrossSpaceSearchGetResponseDto::$bestMeaningSimilarity` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveCrossSpaceSearchGetResponseDto.php | left out: *ResponseDto |
| `DriveCrossSpaceSearchGetResponseDto::$meaningSimilarityAtRank5` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveCrossSpaceSearchGetResponseDto.php | left out: *ResponseDto |
| `DriveExternalSearchGetRequestDto::$families` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveExternalSearchGetRequestDto.php | left out: *RequestDto |
| `DriveNodeListItem::$meaningSimilarity` | src/Domain/CloudDrive/Entities/Nodes/DriveNodeListItem.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveNodesGetResponseDto::$bestMeaningSimilarity` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveNodesGetResponseDto.php | left out: *ResponseDto |
| `DriveNodesGetResponseDto::$meaningSimilarityAtRank5` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveNodesGetResponseDto.php | left out: *ResponseDto |
| `DriveSearchRequest::$families` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchRequest.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveSearchRequest::FILTER_FAMILIES` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchRequest.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchRequest::parseFamilies()` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchRequest.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchResult::$bestMeaningSimilarity` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchResult.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchResult::$meaningSimilarityAtRank5` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchResult.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-specialist` updated: the capability row
  of connected drives and search names `families` on every search route and the raw meaning similarities; two new
  troubleshooting rows (the 400 / ignored type filter on `GET /search` before 2.14.0 and families a connected drive
  answers in `unsupportedFilters`; similarities always null). The description (1015 of 1024 characters) already names
  "file search" and "a drive call answers 4xx"; no new capability area, unchanged.
- References and READMEs updated: `references/external-drives-and-search.md` (build commit: two table rows; this pass:
  "One request shape for every search"); `references/web-screen-and-places.md` (the new answer types and the builders'
  `families`); README.md "One request shape for every search" (`families` in the shape and its rules) and the content
  search paragraph (the similarities from drive service 3.15.0). web/README.md names no request filter and no answer
  field of the raw types touched here (its content search list is the screen's drawing): no change.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): no symbol renamed or
  removed. "One request shape for every search" listed `kinds` as the type filter and named `family` an older name of
  the space route only, with `GET /search` taking no other names: rewritten (`families` on every route, `family` on
  both routes of our spaces, `kinds` kept). A search of the skill, its references, README.md and web/README.md for
  "families", "kinds", "family", "cross-space", "all areas" and "similarit" finds no other statement that families
  work on the space route only or that `GET /search` filters by `kinds` alone; agent-part.md (the agent's
  `searchSpace` sends kinds as `families`) stays true.
- ddd-standards: no new setting, env variable, token, link or secret; `parseFamilies()` refuses foreign values with a
  400 naming them (the pattern of `parseKinds()`), the similarities are read as numbers only. Nothing to send back.
- Finding for the maintainer, fixed before the tag (946c29f): the screen's file search
  (`web/src/screen/cloudDriveFileSearch.ts`, `driveCrossSpaceFileSearchArgOf()` and `externalDriveFileSearchArgOf()`)
  sent the chosen families as `kinds`, so a family that is no kind answered 400 "Unknown kind". It now sends
  `families` (all areas: plus the nearest kinds for a drive service before 3.15.0, which then answers wider; a
  connected drive: families that are kinds as `kinds`, the rest in `unsupportedFilters`), as the CHANGELOG entry says.

## Trigger questions

- "Filtering the all-areas drive search by PDF with no words answers 400 'A search needs words or a filter' — how do I
  filter by type across spaces?" -> `ddd-module-clouddrive-specialist` (troubleshooting row ->
  `references/external-drives-and-search.md` › "One request shape for every search").
- "A connected Google drive search with families=CODE comes back with CODE in unsupportedFilters — bug?" ->
  `ddd-module-clouddrive-specialist` (same troubleshooting row: only families that are kinds apply).
- "I want to tune the meaning-search threshold — where do I get the raw cosine similarity of a hit, not the fused
  searchScore?" -> `ddd-module-clouddrive-specialist` (capability row -> `references/external-drives-and-search.md`
  › "Content search of our spaces" table, `references/web-screen-and-places.md` for the web types).
