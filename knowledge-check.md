# Knowledge check 2.11.0

Version: 2.11.0
Since: v2.10.0

## Changelog entries

- **fix: a search no longer waits for the translation model.** 2.10.0 bounded the model call by `deadlineMilliseconds` (300) and aborted it: in the field no model answered within it (0.55 to 1.7 s for a new word), so nothing was ever translated or cached; the claim that 300 ms suffices was wrong. Now a query met for the first time is searched at once without translations and the answer says `queryTranslationPending: true` (`DriveSearchResult`, both admin search responses, `web/` types); the model call runs after the response (`kernel.terminate`) with its own timeout `modelTimeoutMilliseconds` (8000) and fills the cache. `deadlineMilliseconds` now bounds only the wait for a call another request started. The agent's search makes the call at once. — `references/external-drives-and-search.md` › "Query translation by the host" (no model answers within what a search may wait; `queryTranslationPending`, `deferTranslation()` on `kernel.terminate`, `translateAfterResponse()`, `modelTimeoutMilliseconds` 8000, `deadlineMilliseconds` = wait for a call in flight elsewhere, `IN_FLIGHT_KEY_SUFFIX`, `IN_FLIGHT_POLL_MILLISECONDS`, agent path `searchReadableSpaces()` at once) and "Release 2 of the search" (`DriveSearchResult::$queryTranslationPending`, `DEADLINE` only from older releases); `config/app/CloudDrive/settings.php` comment; SKILL.md topic row and troubleshooting row "no translated hits" (this pass)
- **feat: the screen asks a pending translation once more** after 1.5 s (`useCloudDriveFileSearch`, `shouldRequeryForQueryTranslation()`, `CLOUD_DRIVE_TRANSLATION_REQUERY_DELAY_MS`); the second answer holds the translated hits. — `references/web-screen-and-places.md` › File search (`CLOUD_DRIVE_TRANSLATION_REQUERY_DELAY_MS` 1500, `shouldRequeryForQueryTranslation()`, once per request); SKILL.md topic row (this pass)
- **fix: a failed or empty answer is cached for `failureCacheTtlSeconds` (300)**, so the model is not asked on every search. — `references/external-drives-and-search.md` › "Query translation by the host" (`CACHED_FAILURE`, `failureCacheTtlSeconds`, `DEFAULT_FAILURE_CACHE_TTL_SECONDS`); settings file; SKILL.md troubleshooting row
- **fix: no translation of file-name-like queries** (`english-body-emotion-cards`, `report_2024`, `notes.md`; one hyphen stays a word), **no term equal to the query but for case, spaces and hyphens** (`E-Bike-Leasing`), and **a misspelt query is translated as the service's correction** (`lernkraten` as `lernkarten`). — `references/external-drives-and-search.md` › "Query translation by the host" ("Not translated": `looksLikeFileName()`, `foldTermWithoutSeparators()`; correction from `correctedQuery` / `didYouMean`, cached under the typed query)

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `DriveCrossSpaceSearchGetResponseDto::$queryTranslationPending` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveCrossSpaceSearchGetResponseDto.php | left out: *ResponseDto |
| `DriveNodesGetResponseDto::$queryTranslationPending` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveNodesGetResponseDto.php | left out: *ResponseDto |
| `DriveSearchQueryTranslation::$isInFlightElsewhere` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchQueryTranslation.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchQueryTranslation::$isPending` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchQueryTranslation.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchQueryTranslationService::CACHED_FAILURE` | src/Domain/CloudDrive/Services/Search/DriveSearchQueryTranslationService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchQueryTranslationService::DEFAULT_FAILURE_CACHE_TTL_SECONDS` | src/Domain/CloudDrive/Services/Search/DriveSearchQueryTranslationService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchQueryTranslationService::DEFAULT_MODEL_TIMEOUT_MILLISECONDS` | src/Domain/CloudDrive/Services/Search/DriveSearchQueryTranslationService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchQueryTranslationService::IN_FLIGHT_KEY_SUFFIX` | src/Domain/CloudDrive/Services/Search/DriveSearchQueryTranslationService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchQueryTranslationService::IN_FLIGHT_POLL_MILLISECONDS` | src/Domain/CloudDrive/Services/Search/DriveSearchQueryTranslationService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchQueryTranslationService::applyQueryTranslationToRequest()` | src/Domain/CloudDrive/Services/Search/DriveSearchQueryTranslationService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchQueryTranslationService::deferTranslation()` | src/Domain/CloudDrive/Services/Search/DriveSearchQueryTranslationService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchQueryTranslationService::foldTermWithoutSeparators()` | src/Domain/CloudDrive/Services/Search/DriveSearchQueryTranslationService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchQueryTranslationService::looksLikeFileName()` | src/Domain/CloudDrive/Services/Search/DriveSearchQueryTranslationService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchQueryTranslationService::translateAfterResponse()` | src/Domain/CloudDrive/Services/Search/DriveSearchQueryTranslationService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchResult::$queryTranslationPending` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchResult.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Host notes of the changelog (no action; `deadlineMilliseconds` may go back to 300; the cache shared by the web
  workers for the in-flight mark; ddd-clouddrive-server 3.11.0 for the whole-word matching) — `references/external-drives-and-search.md`
  › Query translation by the host (shared cache and server 3.11.0 added in this pass); SKILL.md troubleshooting rows
  "no translated hits" and "translated twice" (this pass).
- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-specialist` updated; the description
  already names "file search (query translation, …)" and stays unchanged (at its length limit). Topic row of the
  search names the pending translation, the 1.5 s re-query and the file-name rule; two troubleshooting rows added.
- References and READMEs updated: `references/external-drives-and-search.md` (Query translation by the host rewritten
  with the change; shared cache and server version added in this pass), `references/web-screen-and-places.md` (File
  search: the re-query), `config/app/CloudDrive/settings.php` (comment and the two new keys). README.md and
  web/README.md do not describe the query translation; no change needed.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): the 2.10.0 claims
  that the model answers within 300 ms, that the search waits for it up to `deadlineMilliseconds`, that past it the
  answer says `DEADLINE`, and that a failure is not cached are gone from the reference, the settings comment, the
  `web/` types and the `DriveSearchResult` doc (DEADLINE kept only as a value of older releases);
  `translateQueryWithinDeadline()` still exists and is now named with `modelTimeoutMilliseconds` as its timeout; the
  seams list names `runAfterResponse()`, `readCachedValue()`, `storeCachedValue()`, `deleteCachedValue()` (the
  2.10.0 names `readCachedTerms()` / `storeCachedTerms()` are gone from code and docs). No other package links to
  these sections. The 2.10.0 changelog entry stays as history.
- ddd-standards: every new value is a setting in config (`CloudDrive.settings.search.queryTranslation.modelTimeoutMilliseconds`,
  `failureCacheTtlSeconds`), read with `Config::getSetting()` in `DriveSearchQueryTranslationService::readSetting()`;
  no env variable, no token or link format, no secret. The cache is the framework `Cache`; the deferred call uses
  the Symfony `kernel.terminate` event, no own worker. The model's terms are foreign input: they are sent as search
  terms only and shown as text.

## Trigger questions

| Question | Skill picked |
|---|---|
| "Query translation is configured, but searching \"auge\" never finds body-eye.png and the AI log shows translation calls: why?" | `ddd-module-clouddrive-specialist` ("query translation" → SKILL.md troubleshooting row → `references/external-drives-and-search.md` › Query translation by the host: pending translation, `modelTimeoutMilliseconds`) |
| "What does `queryTranslationPending` in the drive search answer mean, and should my own screen search again?" | `ddd-module-clouddrive-specialist` (`references/web-screen-and-places.md` › File search: `shouldRequeryForQueryTranslation()`, 1.5 s) |
| "Why is a search for report_2024 or english-body-emotion-cards not translated?" | `ddd-module-clouddrive-specialist` (`references/external-drives-and-search.md` › Query translation by the host › Not translated: `looksLikeFileName()`) |
| "The same short query is translated twice by the model; how do I avoid the second call?" | `ddd-module-clouddrive-specialist` (SKILL.md troubleshooting row: shared cache for the in-flight mark) |
