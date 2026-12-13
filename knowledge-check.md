# Knowledge check 2.18.0

Version: 2.18.0
Since: v2.17.0

## Changelog entries

- **feat: the screen's searches ask the host's language model only for a query the typing rested on.** Before, every request of a short query not yet cached started a model call after the response, so "auge" typed with pauses sent "au", "aug" and "auge" to the external model (each cached for 30 days), and the prefixes of names likewise. Now the first request of a query never starts a call: it answers `queryTranslationPending` with the new `queryTranslationRestMilliseconds`, and only a request with the new query parameter `translateQuery=true` (sent by the screen after that rest time when the query is still the same) starts it. A known (cached) translation applies at once, with or without the flag. The answer of the flagged request stays pending; the screen asks once more for the translated hits (`CLOUD_DRIVE_TRANSLATION_REQUERY_DELAY_MS`). PHP: `DriveSearchUnderstandingDtoTrait::$translateQuery` (host only, never sent to the drive service: `CloudDriveControllerTrait::HOST_ONLY_SEARCH_PARAMETER_NAMES`), `queryTranslationRestMilliseconds` on `DriveNodesGetResponseDto` and `DriveCrossSpaceSearchGetResponseDto`, `DriveSearchQueryTranslationService::translateTypedQuery()`, `findRestMilliseconds()`, `countLetters()`, `translateQueryWithModelCallDecision()` (protected; `translateQuery()` keeps its signature and delegates to it), `DriveSearchQueryTranslation::$isAwaitingRestedQuery`, `CloudDriveControllerTrait::getDriveSearchQueryTranslationService()`. Web: `queryTranslationRequeryOf()`, `translationRequeryArgOf()`, `CLOUD_DRIVE_TRANSLATION_REST_DEFAULT_MS`, `CLOUD_DRIVE_TRANSLATION_MAX_REQUERIES`, type `CloudDriveTranslationRequery`, `translateQuery` on `DriveSearchArg` and `DriveCrossSpaceSearchArg`, `queryTranslationRestMilliseconds` on both answers; `shouldRequeryForQueryTranslation()` is gone (it was not exported). — `references/external-drives-and-search.md` › Query translation by the host (build commit: `translateTypedQuery()`, the flag, `HOST_ONLY_SEARCH_PARAMETER_NAMES`, `findRestMilliseconds()`, `translateQueryWithModelCallDecision()`, `isAwaitingRestedQuery`, the seam `getDriveSearchQueryTranslationService()`; this pass: `queryTranslationPending` in the answer fields no longer says "the next search is translated", the general deferral paragraph names the flag, the `translateQuery()` override signature and the `applyQueryTranslationToSearchRequestDto()` override); `references/web-screen-and-places.md` file search paragraph (build commit: the web helpers and constants); web/README.md (build commit; this pass: helper names, both packages together, an older screen triggers no model call); SKILL.md overview row and troubleshooting (this pass)
- **feat: settings `search.queryTranslation.minQueryLetters` (3) and `search.queryTranslation.restMilliseconds` (1200).** A query with fewer letters (digits and signs not counted) is never translated, by no caller and not with the flag; the rest time is how long the screen waits before it says the typing rested. — `references/external-drives-and-search.md` settings paragraph (build commit: `DEFAULT_MIN_QUERY_LETTERS`, `DEFAULT_REST_MILLISECONDS`, `countLetters()`); this pass: the agent's path is named as affected (`minQueryLetters` 0 restores it), SKILL.md overview row and the new troubleshooting row; `config/app/CloudDrive/settings.php` comment (build commit)

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `CloudDriveControllerTrait::HOST_ONLY_SEARCH_PARAMETER_NAMES` | src/Presentation/Api/Admin/CloudDrive/CloudDriveControllerTrait.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveCrossSpaceSearchGetResponseDto::$queryTranslationRestMilliseconds` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveCrossSpaceSearchGetResponseDto.php | left out: *ResponseDto |
| `DriveNodesGetResponseDto::$queryTranslationRestMilliseconds` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveNodesGetResponseDto.php | left out: *ResponseDto |
| `DriveSearchQueryTranslation::$isAwaitingRestedQuery` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchQueryTranslation.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchQueryTranslationService::DEFAULT_MIN_QUERY_LETTERS` | src/Domain/CloudDrive/Services/Search/DriveSearchQueryTranslationService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchQueryTranslationService::DEFAULT_REST_MILLISECONDS` | src/Domain/CloudDrive/Services/Search/DriveSearchQueryTranslationService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchQueryTranslationService::countLetters()` | src/Domain/CloudDrive/Services/Search/DriveSearchQueryTranslationService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchQueryTranslationService::findRestMilliseconds()` | src/Domain/CloudDrive/Services/Search/DriveSearchQueryTranslationService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchQueryTranslationService::translateTypedQuery()` | src/Domain/CloudDrive/Services/Search/DriveSearchQueryTranslationService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchUnderstandingDtoTrait::$translateQuery` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveSearchUnderstandingDtoTrait.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-specialist` (SKILL.md overview row of
  the search, troubleshooting: the 2.11.0 row points to the new behaviour, one new row "typing starts no translation
  call / short queries no longer translated"; references `external-drives-and-search.md`, `web-screen-and-places.md`).
  No new capability area: the description already names "file search (query translation …)" and sits near the length
  limit; the troubleshooting row routes the question to the reference. Unchanged.
- References and READMEs updated: `references/external-drives-and-search.md` (build commit: the settings, the rested
  query paragraph; this pass: the answer field `queryTranslationPending`, the deferral paragraph, the compatibility of
  overrides and of the agent's path); `references/web-screen-and-places.md` (build commit); web/README.md (build
  commit; this pass: the helpers by name, an older screen with a 2.18.0 host gets no model call, update both packages);
  SKILL.md (this pass); CHANGELOG host notes (this pass; then: `translateQuery()` keeps its 2.17.0 signature, the logic moved to the protected `translateQueryWithModelCallDecision()`).
  README.md (PHP side): no route list or setting of the query translation there, no change.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): SKILL.md overview row
  said a new query "is translated after the response, the screen asks again after 1.5 s" (every typed query
  translated): rewritten. The reference's answer field `queryTranslationPending` said "the next search of the query is
  translated": rewritten; its deferral paragraph said the model call runs after the response for every first query:
  qualified by the flag. web/README.md said "a host without the flag": clarified as a host before 2.18.0.
  The web helpers (`queryTranslationRequeryOf()`, `translationRequeryArgOf()`, the two constants,
  `CloudDriveTranslationRequery`) are not exported from `./screen` (hence not in the symbol table): web/README.md and
  the CHANGELOG now say so. `shouldRequeryForQueryTranslation()` was never exported and is named nowhere in the docs. Searched the skill, its
  references, README.md, web/README.md and AGENTS.md for "queryTranslation", "translated after", "1.5 s",
  "new query", "translatedTerms": no other contradiction.
- ddd-standards: two settings in the config file (`Config::getSetting()` via `readSetting()`), no env variable, token,
  link or secret; nothing to send back.

## Trigger questions

- "Since the drive update, typing a search in the drive screen no longer makes any translation call in the AI usage
  log — is query translation broken?" -> `ddd-module-clouddrive-specialist` (SKILL.md troubleshooting ->
  `references/external-drives-and-search.md` › Query translation by the host: `translateQuery`,
  `queryTranslationRestMilliseconds`, update the npm package with the Composer package).
- "How do I stop the drive search from sending every prefix of a typed word to the language model, and how long does
  the screen wait before it asks?" -> `ddd-module-clouddrive-specialist` (`references/external-drives-and-search.md`:
  `search.queryTranslation.restMilliseconds`, `minQueryLetters`; `references/web-screen-and-places.md`:
  `queryTranslationRequeryOf()`, `translationRequeryArgOf()`).
