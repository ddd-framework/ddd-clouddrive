# Knowledge check 2.12.0

Version: 2.12.0
Since: v2.11.1

## Changelog entries

- **fix: no correction while the translation is pending.** A request whose translation is still pending goes without `autoCorrect`: the service offers `didYouMean` only, the screen's second request (translated) corrects when the query and its translations find nothing. "zahn" was searched as "zahl". — `references/external-drives-and-search.md` › "Query translation by the host" (**Corrections:** paragraph) and the `DriveSearchRequest::$autoCorrect` row of "Release 2 of the search" (corrects only when the query and its translations found no file by a word); `references/web-screen-and-places.md` (the screen asks `autoCorrect`, the host route drops it while pending); SKILL.md troubleshooting row "a real word is searched as a similar word" (this pass)
- **fix: a correction's translation is never cached under the typed query.** Only a correction the service applied (`correctedQuery`) is translated, under its own key (`DriveSearchQueryTranslationService::deferTranslationOfCorrection()`); never a `didYouMean`. The second parameter of `deferTranslation()` and `translateAfterResponse()` (`$translatedQuery`) is kept for existing overrides but ignored and deprecated: the typed query itself is translated. — `references/external-drives-and-search.md` › "Query translation by the host" (**Corrections:** paragraph: `deferTranslationOfCorrection()`, never a `didYouMean`; seams list: the deprecated, ignored `$translatedQuery` of `deferTranslation()` / `translateAfterResponse()`, this pass); SKILL.md troubleshooting row (this pass)
- **fix: answers cached under older rules are not read** (`DriveSearchQueryTranslationService::CACHE_VERSION`, v2: the cache key prefix changed, "lernkraten" -> "learning cards|Lernkarten" from 2.10.0 is gone), and cached terms are filtered again when read (`DriveSearchQueryTranslationService::filterTranslatedTerms()`: no term equal to the query). — `references/external-drives-and-search.md` › "Query translation by the host" (`CACHE_VERSION`, `filterTranslatedTerms()` on read; seams list: `CACHE_KEY_PREFIX` carries the version, use the constant, this pass)
- **feat: `app:clouddrive:captions:generate --output=json`** prints the whole run as one JSON object with the full caption text, model, input kind, second pass, tokens and cost per picture (`DriveCaptionsGenerate::buildJson()`), so two models can be compared on the whole text; the table still cuts at 120 characters. — `references/external-drives-and-search.md` › "Machine captions of pictures (host side)" (command options: `--output=json`, `buildJson()`, `OUTPUT_TABLE` / `OUTPUT_JSON`, `TABLE_CAPTION_LENGTH`); SKILL.md troubleshooting row on caption backfills names it for model comparisons (this pass)
- **feat: `--concurrency=N`** (default 1, at most 8): the pictures of the run are listed first and split over N processes of the same command (`DriveCaptionsGenerate::splitNodeIdsIntoGroups()`, `addEntriesFromJson()`); a failing process gives its pictures FAILED with its error output. — `references/external-drives-and-search.md` › "Machine captions of pictures (host side)" (`--concurrency`, `MAX_CONCURRENCY`, `splitNodeIdsIntoGroups()`, `addEntriesFromJson()`, the CHANGE-lane warning); SKILL.md troubleshooting row on backfills (this pass). The process start is the sink-scan allowlist entry in `config/untrusted-sinks-allowlist.php` (an argument list of the same command, no shell, no foreign text)
- **feat: a screen search of `DriveSearchService::SLOW_SCREEN_SEARCH_MILLISECONDS` (1000) or more logs its stages** (`[CloudDrive] screen search /search took … ms: translate=… service=… rank=… hostSteps=…`); the drive service answers its own stages as `Server-Timing` (ddd-clouddrive-server 3.12.0). — `references/external-drives-and-search.md` › "Slow searches" (names server 3.12.0, this pass); SKILL.md troubleshooting row "a screen search is slow" (this pass)

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `DriveCaptionsGenerate::MAX_CONCURRENCY` | src/Symfony/Commands/CloudDriveClient/Captions/DriveCaptionsGenerate.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveCaptionsGenerate::OUTPUT_JSON` | src/Symfony/Commands/CloudDriveClient/Captions/DriveCaptionsGenerate.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveCaptionsGenerate::OUTPUT_TABLE` | src/Symfony/Commands/CloudDriveClient/Captions/DriveCaptionsGenerate.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveCaptionsGenerate::TABLE_CAPTION_LENGTH` | src/Symfony/Commands/CloudDriveClient/Captions/DriveCaptionsGenerate.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveCaptionsGenerate::addEntriesFromJson()` | src/Symfony/Commands/CloudDriveClient/Captions/DriveCaptionsGenerate.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveCaptionsGenerate::buildJson()` | src/Symfony/Commands/CloudDriveClient/Captions/DriveCaptionsGenerate.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveCaptionsGenerate::splitNodeIdsIntoGroups()` | src/Symfony/Commands/CloudDriveClient/Captions/DriveCaptionsGenerate.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchQueryTranslationService::CACHE_VERSION` | src/Domain/CloudDrive/Services/Search/DriveSearchQueryTranslationService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchQueryTranslationService::deferTranslationOfCorrection()` | src/Domain/CloudDrive/Services/Search/DriveSearchQueryTranslationService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchQueryTranslationService::filterTranslatedTerms()` | src/Domain/CloudDrive/Services/Search/DriveSearchQueryTranslationService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchService::SLOW_SCREEN_SEARCH_MILLISECONDS` | src/Domain/CloudDrive/Services/DriveSearchService.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-specialist` updated (three troubleshooting
  rows: correction of a real word / a correction's hits, slow screen search, caption backfill vs fresh uploads). The
  description already names "vision captions" and "file search (query translation, …)" and stays unchanged (no new
  capability area).
- References and READMEs updated: `references/external-drives-and-search.md` (the build commits: corrections, the
  `autoCorrect` row, slow searches, caption options; this pass: seams list with the deprecated `$translatedQuery` and the
  versioned `CACHE_KEY_PREFIX`, server 3.12.0 named for `Server-Timing`); `references/web-screen-and-places.md` (the
  host drops `autoCorrect` while pending). CHANGELOG: "the drive service release after 3.11.x" replaced by
  ddd-clouddrive-server 3.12.0. README.md and web/README.md describe neither the correction rule nor the caption command
  options; no change needed. The npm side (`web/`) has no code change in this release; its types (`correctedQuery`,
  `didYouMean`) hold.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): the reference's "when
  the service answers a correction (`correctedQuery`, `didYouMean`), the correction is translated, cached under the
  typed query ('lernkraten' as 'lernkarten')" was replaced in the build commit, the old docblock of `deferTranslation()`
  likewise. A search of the skill, references, README.md, web/README.md and web/src for "lernkarten", "correction" and
  "misspelt" finds no other statement of the old rule. No symbol renamed or removed (`CACHE_KEY_PREFIX` keeps its name,
  its value changed: noted in the seams list).
- ddd-standards: no new setting, env variable, token or secret. `SLOW_SCREEN_SEARCH_MILLISECONDS` and `MAX_CONCURRENCY`
  are constants (a log threshold and a hard cap), not settings; `--concurrency` / `--output` are command options. The
  translation cache is the framework `Cache`. The caption processes use `proc_open` with an argument list, recorded in
  the sink-scan allowlist with its reason.

## Trigger questions

| Question | Skill picked |
|---|---|
| "In the drive search a user typed 'zahn' and got results for 'zahl'; the English translation 'tooth' would have found the files. Why, and what changed?" | `ddd-module-clouddrive-specialist` ("file search (query translation …)" → SKILL.md troubleshooting row → fixed in 2.12.0; `references/external-drives-and-search.md` › Query translation by the host, Corrections) |
| "Our override of `DriveSearchQueryTranslationService::deferTranslation()` passes the corrected query as the second argument; is it still used, and how is a correction translated now?" | `ddd-module-clouddrive-specialist` (reference seams list: `$translatedQuery` deprecated and ignored; `deferTranslationOfCorrection()`) |
| "I want to compare two vision models on the full caption text of the same 50 pictures and run it faster: which options of the caption command?" | `ddd-module-clouddrive-specialist` ("vision captions" → `references/external-drives-and-search.md` › Machine captions of pictures: `--sample=50 --output=json --concurrency=4`) |
| "After starting a caption backfill, freshly uploaded files take ages to become searchable by content: why?" | `ddd-module-clouddrive-specialist` (SKILL.md troubleshooting row: the CHANGE lane; off-hours or concurrency 1–2) |
| "The drive search on the admin screen sometimes takes over a second; how do I see whether the translation, the drive service or the ranking is slow?" | `ddd-module-clouddrive-specialist` (SKILL.md troubleshooting row → reference "Slow searches": the `[CloudDrive] screen search` log line and the service's `Server-Timing`, server 3.12.0) |
