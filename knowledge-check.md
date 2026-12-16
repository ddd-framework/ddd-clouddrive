# Knowledge check 2.26.0

Version: 2.26.0
Since: v2.25.0

## Changelog entries

- **feat(search): the drive service's own stages reach the client's search timings.** The pages of a single-space search (`AgentDriveServiceCallsService::readSearchPage()`, `DriveNodesService::buildListPageOfAnswer()`) and of a grouped cross-space search (`CloudDriveAgentDriveGroupedMountSearchLoaderService::splitCrossSpaceAnswerIntoPages()`, the joint search's stages on the first place only) add the service's stages to `DriveNodeListPage::$searchTimings`, prefixed `service-` (`DriveNodeListPage::SERVICE_SEARCH_TIMING_PREFIX`, `DriveNodeListPage::addServiceSearchTimings()`): `service-understand`, `service-spaces`, `service-run`, `service-spelling`, `service-folders`, `service-placeCounts`, `service-facets`, `service-total`, `service-content-names`, `service-content-embed`, `service-content-index`, `service-content-translated`, `service-content-accept`, `service-content-rank`, `service-content-passages`, `service-content-further`, `service-content-sentences`. ddd-agents' `findFiles` keeps and logs them unchanged as `search-place<n>-service-<stage>` (no ddd-agents change). The stages are read from the answer's `searchTimings`, else from its `Server-Timing` header (`DriveSearchService::findServiceSearchTimingsOfAnswer()`); the admin search routes and `DriveSearchService::searchReadableSpaces()` take the header too when the body lacks the field. A service that answers no stages changes nothing. Partner: drive server 3.20.1 makes the stage `content-further` cheap; a long `service-content-further` points to an older drive server. The npm side is unchanged. — ddd-module-clouddrive-specialist: SKILL.md troubleshooting row "`findFiles` over our spaces is slow … or where its time goes"; references/external-drives-and-search.md › agent search "The drive service's own stages", the `searchTimings` row of the answer fields and "Slow searches" (header fallback of the admin routes)

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `DriveNodeListPage::SERVICE_SEARCH_TIMING_PREFIX` | src/Domain/CloudDrive/Entities/Nodes/DriveNodeListPage.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveNodeListPage::addServiceSearchTimings()` | src/Domain/CloudDrive/Entities/Nodes/DriveNodeListPage.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveSearchService::findServiceSearchTimingsOfAnswer()` | src/Domain/CloudDrive/Services/DriveSearchService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build the change. `git log v2.25.0..HEAD`: `27de433` feat(search). Read
  the `## Unreleased` entry and the net diff (5 services/entities, the admin trait, 1 test, skill, reference); web/
  unchanged.
- Verified against code: `findServiceSearchTimingsOfAnswer()` returns the trimmed body field, else the trimmed
  `Server-Timing` header, else null. `addServiceSearchTimings()` prefixes each comma-separated stage with
  `SERVICE_SEARCH_TIMING_PREFIX` and adds nothing for null or empty. The grouped loader adds them only while
  `$isFirstPage`. The admin routes' `hydrateDriveResponseDto()` fills `searchTimings` from the header only when the
  DTO has the property and the body left it null; `buildSearchTimings()` now uses the constant instead of the literal
  `service-` (same output). The test covers body, header fallback, grouped first place only, older service (null).
- Signatures (`git diff v2.25.0 -- src`): only additions (1 public constant, 2 public methods); no signature changed.
- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-specialist` updated by the change (the
  troubleshooting row on slow `findFiles` / where its time goes). Description unchanged (1,021 characters, limit
  1,024): "slow lists" and the file search already route the timing questions (trigger questions below). Gaps fixed in
  this pass: the row and the reference now say "from 2.26.0", and both name the partner (drive server 3.20.1 makes
  `content-further` cheap); the reference says the service's stages stand in front of the host's stages of the page.
- References and READMEs updated: references/external-drives-and-search.md (by the change; version and partner, this
  pass). README needs no change (it does not describe the search timings); web-screen-and-places.md describes the raw
  npm answer types, unchanged.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): none found. No symbol
  renamed or removed; the existing `search-place<n>-<stage>` wording stays true. ddd-agents' skill describes
  `searchTimings` generically and needs no change (it keeps the strings unchanged).
- Changelog: names the partner drive server 3.20.1 (`content-further` cheap) and that the npm side is unchanged.
- Standards (`ddd-standards`): no token, signed link, HMAC, secret, setting or env variable added; the header is read
  as a timing string only, nothing of it is executed or interpreted beyond splitting at commas.
- Server messages: no new exception or client-facing message.

## Trigger questions

A session given only the skill descriptions; the skill it picked:

| Question | Picked | Expected |
|---|---|---|
| Where do the drive server's 2.5 s go in a `findFiles` call over our spaces? | ddd-module-clouddrive-specialist | ddd-module-clouddrive-specialist |
| The stored `findFiles` timings show a long `search-place1-service-content-further`; what does that stage mean and how do we make it cheap? | ddd-module-clouddrive-specialist | ddd-module-clouddrive-specialist |
