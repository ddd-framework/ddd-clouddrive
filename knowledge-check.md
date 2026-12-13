# Knowledge check 2.9.0

Version: 2.9.0
Since: v2.8.0

## Changelog entries

- **feat: `findFiles` passes the ranked answer on.** Each hit of a drive search carries its rank class and score, the matched part, page kind and line, the marked ranges of name and passage (UTF-16 code units), `isBelowCut` and the caption part of a picture (`CloudDriveAgentDriveFileFinderService::applySearchRanking()`); each place its count of weaker hits below the quality cut and what it covered (`DriveNodeListPage::$belowCutCount`, `$scopeKind`). ddd-agents shows them in its `FileSearchResults` widget. — SKILL.md (agent part bullet, this pass); README › agent part
- **Host notes:** nothing to change. Needs the next ddd-agents release (`AgentDriveFile::$rankClass`); with an older one the fields are not set and `findFiles` answers as before. — README › agent part; CHANGELOG
- **fix(web): the cards no longer wait for ever for a store.** A read of `createCloudDriveCardsSource` waited until `bindDispatch` was called; a page that never called it (the read-only view of a conversation, a screen without the agent window) showed the cards' skeleton for ever and sent no request. A read now waits at most `bindWaitMs` (default 10 s, `CLOUD_DRIVE_CARDS_BIND_WAIT_MS`), then fails with `CLOUD_DRIVE_CARDS_STORE_NOT_BOUND`; an aborted read stops waiting. — web/README.md › DriveFiles cards; skill `ddd-module-clouddrive-specialist` › `references/web-exports.md` (`./agents` row, binding added in this pass)
- **feat(web): `useStoreDispatch` option and `useSourceBinding()`.** Given the host's dispatch hook, the source binds the store itself wherever ddd-agents reads through it (ddd-agents calls `DriveFileCardsSource.useSourceBinding` in the chat, a canvas and the read-only view). — web/README.md › DriveFiles cards; `references/web-exports.md` (`./agents` row); SKILL.md step 8 (`useStoreDispatch`, this pass)
- **Host notes:** pass `useStoreDispatch: useAppDispatch` (your store's dispatch hook) to `createCloudDriveCardsSource`; an existing `bindDispatch` call may stay. Needs the next ddd-agents release for the read-only view (an older one never calls `useSourceBinding`: bind at start-up instead). — CHANGELOG › Unreleased (host notes); web/README.md › DriveFiles cards
- **Pictures without a description are now sent to your configured vision model's provider by default** (their TILE, about 960 px) once you run `app:clouddrive:captions:generate`, whenever mgamadeus/ddd-ai resolves a vision model (`AI.imageCaption.model`, else `AI.vision.defaultModel`; no model = no captions, the command says why). Switch it off without a release: on the host `CloudDrive.settings.captions.enabled` false; per tenant at the drive service `contentIndex.captions.enabled` false in that tenant's settings file (the service then lists no pictures and refuses captions). Costs are booked in the AI usage logs under `AI.IMAGE.CAPTION.TILE` / `.PREVIEW`. — `references/external-drives-and-search.md` › "Machine captions of pictures (host side)" (privacy note added in this pass); `config/app/CloudDrive/settings.php` (`captions`)
- Trigger for new pictures: run `app:clouddrive:captions:generate` as a cron every few minutes (per tenant on multi-tenant hosts). Backfill and comparisons: `--limit`, `--dryRun`, `--model`, `--input=TILE|PREVIEW`, `--nodes=1,2`, `--sample=100` (a stable sample, captioned ones again; a re-run replaces the caption). — `references/external-drives-and-search.md` › "Machine captions of pictures" (command options, cron)
- Needs mgamadeus/ddd-clouddrive-server 3.9.0+ (K19/K20) and mgamadeus/ddd-ai 4.5.0+ (`AIImageCaptionService`); with an older ddd-ai neither service nor command exists (no floor and no conflict: ddd-ai stays optional, the part is gated by that class). — `references/external-drives-and-search.md` (gate `CloudDriveModule::AI_IMAGE_CAPTION_SERVICE_CLASS`, versions named in this pass); `composer.json` suggest ^4.5
- **Steps, in order:** (1) set the vision model in your config (`AI.vision.defaultModel`, a model of `AI.models` with `hasVisionCapabilities`; the package fixes none) or leave it unset to keep captions off; (2) decide per tenant and switch off where pictures must not leave (`contentIndex.captions.enabled` false at the drive service); (3) `app:clouddrive:captions:generate --dryRun` lists what the first run would send, without a model call; (4) the backfill: the command with `--limit` in steps; (5) register the cron (e.g. `app:crons:upsert`, every 5 minutes), per tenant on multi-tenant hosts. — CHANGELOG › Unreleased › Host / operator (steps added in this pass); `references/external-drives-and-search.md`
- **feat: pictures are found by what they show.** `DriveCaptionsService` (`DDD\Domain\CloudDrive\Services\AI\Captions`) lists the pictures without description (K19), reads each TILE through E3 under a SYSTEM context, asks ddd-ai's vision caption (caption in the host's language, English keywords, visible text) and writes it back for the blob it was made from (K20; a new version meanwhile = outcome CHANGED). Settings `CloudDrive.settings.captions`: `enabled` (true), `inputKind` (TILE), `secondPassWithPreviewWhenTextVisible` (false: a TILE that showed text is read again from the PREVIEW), `languageCode` (null = the host's), `limit` (100). Value objects in `Entities/Captions/` (`DriveCaptionCandidatesPage`, `DriveCaptionRun`, …); `DriveServiceConflictException::REASON_CAPTION_BLOB_CHANGED`, `REASON_CAPTIONS_OFF`. — `references/external-drives-and-search.md` › "Machine captions of pictures"; SKILL.md topic table
- **feat: the search answer reads the service's OCR and caption fields.** `DriveNodeListItem::$isReadByOcr` (the passage comes from a scanned page read by OCR, `page` is that page), `DriveNodeListItem::$meaningMatchText` (the matched part of a picture's caption; reserved until now), `DriveSearchResult::$unreadableFileCount` (files of the scope the index cannot read; also in both admin search answers and the npm types). An older service leaves them at false / null. — `references/external-drives-and-search.md` › "Read by OCR, matched captions, unreadable files"
- **web: the file search of the drive screen** (`createCloudDriveFileSearchHook`, `cloudDriveFileSearch.ts`): the screen passes `search` to the file manager beside `areaSearch`; an admin-ui with `FileManagerProps.search` draws the new file search (one field over names, content and meaning, places as tabs: the open folder with its subfolders, the area, every area, the connected drives; one list best first, reason marks, highlights, page / slide / sheet / line, "N weaker hits hidden"), an older admin-ui ignores it and keeps the search over every place. The hook asks the place of the list only and maps the 2.8.0 answer fields; `meaningMatchText`, `unreadableFileCount` and the reserved `didYouMean`, `facets`, `recognizedFilters`, `furtherMatches` show only when the service sends them. The client types gained the reserved fields, `matchedPart`, and `includeBelowCut` / the quality-cut fields of `GET /search`. — `references/web-screen-and-places.md` › File search; `references/web-exports.md`; web/README.md (file search bullet, this pass)
- **Nothing to change.** With `@mgamadeus/ddd-admin-ui` 0.21.0+ (the file search, `FileManagerProps.search`) the drive screen switches to it by itself (the peer range `>=0.15.0 <1` already admits it); `areaSearch` stays for older ones. The place path at an own hit names its folders in the open space (other spaces show the space only: the answer carries no path); the other places' tabs show no counter (one place is asked). — `references/web-screen-and-places.md` › File search (admin-ui 0.21.0+ named in this pass)

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `CloudDriveAgentDriveFileFinderService::applySearchRanking()` | src/Domain/CloudDrive/Services/AI/CloudDriveAgentDriveFileFinderService.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveNodeListPage::$belowCutCount` | src/Domain/CloudDrive/Entities/Nodes/DriveNodeListPage.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveNodeListPage::$scopeKind` | src/Domain/CloudDrive/Entities/Nodes/DriveNodeListPage.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `CLOUD_DRIVE_FILE_SEARCH_PAGE_SIZE` | web/src/screen/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-screen-and-places.md |
| `CloudDriveFileSearchContext` | web/src/screen/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-exports.md |
| `CloudDriveFileSearchHit` | web/src/screen/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-screen-and-places.md |
| `CloudDriveFileSearchPassage` | web/src/screen/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-screen-and-places.md |
| `CloudDriveFileSearchPlace` | web/src/screen/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-screen-and-places.md |
| `CloudDriveFileSearchPlaceResult` | web/src/screen/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-screen-and-places.md |
| `CloudDriveFileSearchRecognizedFilter` | web/src/screen/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-screen-and-places.md |
| `CloudDriveFileSearchRequest` | web/src/screen/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-screen-and-places.md |
| `CloudDriveFileSearchState` | web/src/screen/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-screen-and-places.md |
| `CloudDriveFileSearchTextRange` | web/src/screen/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-screen-and-places.md |
| `CloudDriveModule::AI_IMAGE_CAPTION_SERVICE_CLASS` | src/Modules/CloudDrive/CloudDriveModule.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveCaption` | src/Domain/CloudDrive/Entities/Captions/DriveCaption.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveCaptionCandidate` | src/Domain/CloudDrive/Entities/Captions/DriveCaptionCandidate.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveCaptionCandidates` | src/Domain/CloudDrive/Entities/Captions/DriveCaptionCandidates.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveCaptionCandidatesPage` | src/Domain/CloudDrive/Entities/Captions/DriveCaptionCandidatesPage.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveCaptionRun` | src/Domain/CloudDrive/Entities/Captions/DriveCaptionRun.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveCaptionRunEntries` | src/Domain/CloudDrive/Entities/Captions/DriveCaptionRunEntries.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveCaptionRunEntry` | src/Domain/CloudDrive/Entities/Captions/DriveCaptionRunEntry.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveCaptionsGenerate` | src/Symfony/Commands/CloudDriveClient/Captions/DriveCaptionsGenerate.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveCaptionsService` | src/Domain/CloudDrive/Services/AI/Captions/DriveCaptionsService.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveNodeListItem::$isReadByOcr` | src/Domain/CloudDrive/Entities/Nodes/DriveNodeListItem.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveServiceConflictException::REASON_CAPTIONS_OFF` | src/Domain/CloudDrive/Exceptions/DriveServiceConflictException.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveServiceConflictException::REASON_CAPTION_BLOB_CHANGED` | src/Domain/CloudDrive/Exceptions/DriveServiceConflictException.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `createCloudDriveFileSearchHook` | web/src/screen/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-exports.md |
| `driveCrossSpaceFileSearchArgOf` | web/src/screen/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-screen-and-places.md |
| `driveFileSearchAnswerOf` | web/src/screen/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-screen-and-places.md |
| `driveFileSearchArgOf` | web/src/screen/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-screen-and-places.md |
| `driveFileSearchHitOf` | web/src/screen/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-screen-and-places.md |
| `driveFolderNamesOf` | web/src/screen/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-screen-and-places.md |
| `driveSpaceNameOf` | web/src/screen/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-screen-and-places.md |
| `driveTextRangesOf` | web/src/screen/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-screen-and-places.md |
| `externalDriveFileSearchArgOf` | web/src/screen/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-screen-and-places.md |
| `externalDriveFileSearchHitOf` | web/src/screen/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-screen-and-places.md |
| `sortCloudDriveFileSearchHits` | web/src/screen/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-screen-and-places.md |

## Knowledge pass (a fresh session, not the one that built the change)

Checked by a session that did not build the change, over `git diff v2.8.0..HEAD` (7faf60f, then 81f2ca1 `findFiles` ranking), `## Unreleased`, the
module skill and its references (external drives and search, web screen, web exports), README, web/README.md, against
`DriveCaptionsService`, `DriveCaptionsGenerate`, `CloudDriveModule`, the caption value objects,
`web/src/screen/cloudDriveFileSearch.ts`, `useCloudDriveFileSearch.ts`, `web/src/agents/cloudDriveCardsSource.ts`, and
the drive service's 3.9.0 K19 / K20 (`docs/api.md` 4.17 there).

- **Owner decisions stated:** captions ON wherever a vision model resolves (`captions.enabled` true); the package fixes
  no model (the model comes from ddd-ai's host settings); the default input TILE (960 px); off per host
  (`CloudDrive.settings.captions.enabled`) and per tenant (`contentIndex.captions.enabled`); the provider note stands in
  the changelog's Host / operator heading, the settings file and (this pass) as a privacy note at the top of the
  reference section.
- **Host / operator steps (this pass):** the order vision model → per-tenant decision → `--dryRun` → backfill with
  `--limit` → cron (`app:crons:upsert`, every few minutes, per tenant); the versions (drive service 3.9.0+, ddd-ai
  4.5.0+, admin-ui 0.21.0+).
- **ddd-ai floor / conflict (judged):** none. ddd-ai stays a `suggest` (raised to `^4.5`); the caption service and its
  command are gated by `AIImageCaptionService` through `getNamespacesRequiringClasses()`, so an older ddd-ai simply
  leaves captions out, and the rerank part keeps working with 4.4. A conflict would block 4.4 hosts for nothing.
- **admin-ui range (judged):** the web peer range `>=0.15.0 <1` already admits 0.21.0; the dev range `^0.15.0` cannot be
  raised and the hook cannot switch to admin-ui's `FileSearch*` types until 0.21.0 is on npm (npm latest is 0.19.0).
  Follow-up for the next release: dev range `^0.21.0`, then replace the structural `CloudDriveFileSearch*` mirrors by
  the admin-ui types.
- **ddd-standards:** settings in config (`CloudDrive.settings.captions`), no env variable, no token or secret; the
  system calls use the existing SYSTEM call context.
- **ddd-untrusted-input-specialist:** the picture bytes are capped (`MAX_PICTURE_BYTES`) and their type measured by
  ddd-ai; the model's text is cleaned and capped by ddd-ai and again by the drive service before it is stored; captions
  and `meaningMatchText` reach the screen as text, never markup.
- **Code rules:** no `private` / `final`, `declare(strict_types=1)` in every new file; collections are ObjectSets
  (`DriveCaptionCandidates`, `DriveCaptionRunEntries`); `int[]` node ids only.
- **Code bug (release blocker, reported, not fixed):** CI on `main` is red since 7faf60f: the build's package check
  `./agents loads no screen code and no ddd-agents at runtime` fails with "./agents loads react" (the cards source now
  imports `useEffect` for `useSourceBinding()`). Either the check accepts `react` for `./agents` (a peer already) or
  the binding hook moves out of that entry.
- **Gap (not blocking):** `isReadByOcr` is typed in the web client, but the file search draws no OCR mark (admin-ui's
  `FileSearchHit` has no such field); named in web/README.md.
- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-specialist` — topic row "Machine captions
  of pictures" (with the change); this pass: description names "picture captions by a vision model", "ranked content
  and file search" and the triggers "pictures not found by what they show", "captions off", "endless chat cards"
  (1,021 characters; it stood at exactly 1,024 before, so older triggers were tightened), step 8 names
  `useStoreDispatch`, the npm-screen row the file search hook.
- References and READMEs updated: `references/external-drives-and-search.md`, `references/web-screen-and-places.md`,
  `references/web-exports.md`, web/README.md (with the change and this pass), CHANGELOG.md (host steps), composer.json
  suggest.
- Stale knowledge removed: "the release after 4.4.0" / "its next release" for ddd-ai (CloudDriveModule docblock,
  composer suggest, changelog) → 4.5.0; "an admin-ui with the file search" → 0.21.0+; the reserved-field paragraph of
  the reference already moved `meaningMatchText` and `unreadableFileCount` out of "reserved" with the change.
- Tests: `vendor/bin/phpunit` 839 green (86 skipped); the 5 caption tests run only against ddd-ai 4.5.0 (with 4.4.0 from
  Packagist they skip) and pass against ddd-ai main; `ddd-server-messages build --check` 0 problems; web: typecheck,
  tests, i18n check green, build red (above).

## Trigger questions

| Question | Skill picked |
|---|---|
| "Pictures in our drive without a description are never found by search: how do we let a vision model caption them, and how do new uploads get captioned?" | `ddd-module-clouddrive-specialist` ("pictures not found by what they show" → `references/external-drives-and-search.md` › Machine captions: `app:clouddrive:captions:generate`, cron) |
| "One tenant must not send any pictures to an AI provider: how do we switch captions off for it, and for the whole host?" | `ddd-module-clouddrive-specialist` ("captions off" → `contentIndex.captions.enabled`, `CloudDrive.settings.captions.enabled`) |
| "How do I give the drive screen the new one-field file search of admin-ui, and which admin-ui version does it need?" | `ddd-module-clouddrive-specialist` ("file search" → `references/web-screen-and-places.md`: `createCloudDriveFileSearchHook`, admin-ui 0.21.0+) |
| "Why does the agent's file search widget not show why a drive file matched?" | `ddd-module-clouddrive-specialist` (agent part → `CloudDriveAgentDriveFileFinderService::applySearchRanking()`, needs ddd-agents with `AgentDriveFile::$rankClass`) |
| "The DriveFiles cards in a read-only conversation view stay a skeleton for ever: what is missing?" | `ddd-module-clouddrive-specialist` ("endless chat cards" → `useStoreDispatch` / `bindDispatch`, web/README.md) |
