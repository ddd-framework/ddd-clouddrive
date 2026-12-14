# Knowledge check 2.21.0

Version: 2.21.0
Since: v2.20.1

## Changelog entries

- **feat: the folder roots of one Google connection are ONE provider search in `findFiles`, each root its own set.** With ddd-agents 2.26.0 (place-by-place `findFiles`, grouped finder port `AgentDriveGroupedFileFinder`) the new `ExternalDriveAgentDriveGroupedFileFinderService` searches the first pages of the folder roots of one connection with one query over the connection (`ExternalDriveAgentStoreService::findFilesOfMountsInOneSearch()`, grouped by `findFindGroupKeyOfMount()`) instead of one connection-wide query per root; every root keeps its own result and continuation. Google cannot search a folder tree recursively in one query; the choice and its conditions: (1) a shared drive as root is searched in one request of its own (`corpora=drive`) and joins no group, the kind read from the connection's root entry; (2) a hit under no released root is dropped before anything else — not counted, not stored, not shown; (3) a small root whose hits come on a later page is paged on within the deadline, else named "not searched completely" with its "more", never "nothing found"; (4) the ancestry comes from the mirror first, the rest is read in the same parallel rounds under the same deadline. The alternative, `parents` over the root and its mirrored subfolders, would miss files in folders the mirror does not know yet. `findFiles()` of an external mount is split into `buildFindPlan()` (`ExternalDriveFindPlan`) and `buildFindResultOfFoundItems()`; beside the port `CloudDriveAgentDriveFileFinderService::searchesMount()` leaves the external mounts to the new finder. Without ddd-agents 2.26 nothing changes. Host notes: move to `mgamadeus/ddd-agents` 2.26.0 or newer to get the one search per connection (place-by-place `findFiles`); no configuration. — ddd-module-clouddrive-specialist › references/agent-part.md › "The roots of one connection, one provider search" (`ExternalDriveAgentDriveGroupedFileFinderService`, `findFilesOfMountsInOneSearch()`, `findFindGroupKeyOfMount()`, `ExternalDriveFindPlan`, shared-drive roots alone, hits outside the roots dropped, sparse roots, mirror-first ancestry) and "Connected drives" in `findFiles` (pointer); references/external-drives-and-search.md › `GET /search` over our spaces (pointer); SKILL.md routing row "Agent part"
- **feat(web): the connected drives of the drive screen answer as result sets.** Two or more connected drives on the drives tab answer one set each (`CloudDriveFileSearchPlaceResult.sets`, `CloudDriveFileSearchResultSet`, `cloudDriveFileSearchResultSetsOf()`, `CloudDriveFileSearchSourceAnswer`): own hits, count, "Show more" and retry per drive, the "Show more" of one drive never pages another; the requests still go out side by side (`connectedDrivesToSearchOf()`). admin-ui 0.24.0 draws them as sets; an older file manager shows the merged list as before. Host notes: move to `@mgamadeus/ddd-admin-ui` 0.24.0 to see the sets. — ddd-module-clouddrive-specialist › references/web-screen-and-places.md › file search (`connectedDrivesToSearchOf()`, `CloudDriveFileSearchPlaceResult.sets`, `cloudDriveFileSearchResultSetsOf()`, admin-ui 0.24.0+); web/README.md › file search; references/external-drives-and-search.md › `GET /search` over our spaces; SKILL.md routing row "npm screen"
- **Host notes (2.21.0 as a whole):** `mgamadeus/ddd-agents` 2.26.0+ for the one provider search per connection; `@mgamadeus/ddd-admin-ui` 0.24.0+ to see each connected drive as its own result set; the content route of a connected drive's file answers `state` PENDING with `reasonCode` `SCAN_PENDING` and `retryAfterSeconds` while the malware scan runs (a host's own caller checks `state` before `grant`), so move the Composer and the npm package together; translate the 8 new text keys of `web/i18n-keys.json` (contexts `drive-content-check`, `drive-reason`, listed below). No schema change. — CHANGELOG; ddd-module-clouddrive-specialist › references/agent-part.md (ddd-agents 2.26+), web-screen-and-places.md (admin-ui 0.24.0+), references/external-drives-and-search.md › "Content while the scan runs" (SCAN_PENDING, `retryAfterSeconds`); web/README.md › Adapter bullet (Composer and npm package together) and texts section (`i18n-keys.json`)
- **fix: the first open of a connected drive's file is a waiting state, not an error.** With a drive service that scans in its queue, `POST …/external/items/{id}/content` threw 400 `"X.pdf" was not released by the intake (PENDING)` and every later open fetched the file from the provider again. Now the route answers 200 with `DriveExternalContentResponseDto`: `state` READY with `grant`, or PENDING with `reasonCode` SCAN_PENDING and `retryAfterSeconds` (also the `Retry-After` header). The rendition row of the first fetch is kept by item, provider revision and format while its blob is in the scan (`ExternalDriveContentService::findOrStartMaterialization()`, `DriveExternalMaterialization`), so a repeated open reads the blob's state only and never downloads the bytes again. The malware scan itself is unchanged. — ddd-module-clouddrive-specialist › references/external-drives-and-search.md › routes table (`POST /items/{id}/content` → `DriveExternalContentResponseDto`) and "Content while the scan runs" (`findOrStartMaterialization()`, `DriveExternalMaterialization`); SKILL.md troubleshooting row "was not released by the intake (PENDING)"
- **fix: a blocked file is refused with a readable reason code.** `DriveExternalContentNotReleasedException` (400, the refusal shape of connected drives plus `stateReasonCode`, `retryAfterSeconds`): `CONTENT_INFECTED`, `CONTENT_BLOCKED`, `CONTENT_SCAN_FAILED` (and `SCAN_PENDING` from `createContentGrant()` and `materializeAs()`, which keep throwing for agent reads, ZIPs and copies); the sentence never names the raw blob state. — ddd-module-clouddrive-specialist › references/external-drives-and-search.md › "Content while the scan runs" (caller table, `DriveExternalContentNotReleasedException` reason codes)
- **feat (web): the drive screen waits for the check by itself.** `getDownload` of the connected-drive adapter asks again after `retryAfterSeconds` (bounded to about two minutes, `requestExternalDriveContentGrant()`), shows a loading notice "Being checked – the preview opens by itself" / "Being checked – the download starts by itself", then opens the preview or starts the download; blocked files show their reason in the reader's language. — ddd-module-clouddrive-specialist › references/external-drives-and-search.md › "Content while the scan runs" (web paragraph); web/README.md › "Adapter" bullet
- Additive API: `ExternalDriveAdminService::requestContentGrant()`, `DriveExternalContentAnswer`, `DriveExternalContentResponseDto` (the route's return type; the OpenAPI schema gains `state`, `reasonCode`, `retryAfterSeconds`, `grant` becomes optional), web type `DriveExternalContentResponse` (the hook `useExternalDriveContentMutation` answers it; code that read `grant` directly checks `state` first), `ExternalDriveFileActionContext::announceContentCheck` / `waitForContentCheck`. — ddd-module-clouddrive-specialist › references/external-drives-and-search.md › routes table and "Content while the scan runs"; web/README.md › "Adapter" bullet (`DriveExternalContentResponse`, `useExternalDriveContentMutation` checks `state` first)
- **Host notes:** update the Composer and the npm package together (an older screen reads a PENDING answer as a missing link). New text keys to translate (`web/i18n-keys.json`, each with a translator hint): `Being checked – the preview opens by itself__drive-content-check`, `Being checked – the download starts by itself__drive-content-check`, `The check of “%name%” takes longer than usual. Try again in a few minutes.__drive-content-check`, `The drive answered without a content link.__drive-content-check`, and with context `drive-reason`: `This file is still being checked for malware. Try again in a moment.`, `This file cannot be opened: the malware check found malware in it.`, `This file cannot be opened: it was blocked by the malware check or the type rules.`, `This file cannot be opened yet: its malware check could not run. It is checked again later.` New server message texts in `i18n/server-messages.json`. No schema change. — web/README.md › "Adapter" bullet and texts section (`i18n-keys.json`, contexts `drive-content-check`, `drive-reason`); CHANGELOG

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `CloudDriveAgentDriveFileFinderService::AGENT_DRIVE_GROUPED_FILE_FINDER_CLASS` | src/Domain/CloudDrive/Services/AI/CloudDriveAgentDriveFileFinderService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `CloudDriveModule::AGENT_DRIVE_GROUPED_FILE_FINDER_CLASS` | src/Modules/CloudDrive/CloudDriveModule.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `DriveExternalContentAnswer` | src/Domain/CloudDrive/Entities/External/DriveExternalContentAnswer.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveExternalContentNotReleasedException` | src/Domain/CloudDrive/Exceptions/DriveExternalContentNotReleasedException.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveExternalContentResponseDto` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveExternalContentResponseDto.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveExternalMaterialization` | src/Domain/CloudDrive/Entities/External/DriveExternalMaterialization.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `ExternalDriveAdminService::requestContentGrant()` | src/Domain/CloudDrive/Services/AI/External/ExternalDriveAdminService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `ExternalDriveAgentDriveGroupedFileFinderService` | src/Domain/CloudDrive/Services/AI/External/GroupedFinders/ExternalDriveAgentDriveGroupedFileFinderService.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `ExternalDriveAgentStoreService::FIND_GROUP_KEY_PREFIX` | src/Domain/CloudDrive/Services/AI/External/ExternalDriveAgentStoreService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `ExternalDriveAgentStoreService::SEARCH_INSIDE_ROOTS_OF_CONNECTION_METHOD` | src/Domain/CloudDrive/Services/AI/External/ExternalDriveAgentStoreService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `ExternalDriveAgentStoreService::buildFindPlan()` | src/Domain/CloudDrive/Services/AI/External/ExternalDriveAgentStoreService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `ExternalDriveAgentStoreService::buildFindResultOfFoundItems()` | src/Domain/CloudDrive/Services/AI/External/ExternalDriveAgentStoreService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `ExternalDriveAgentStoreService::findFilesOfMountsInOneSearch()` | src/Domain/CloudDrive/Services/AI/External/ExternalDriveAgentStoreService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `ExternalDriveAgentStoreService::findFindGroupKeyOfMount()` | src/Domain/CloudDrive/Services/AI/External/ExternalDriveAgentStoreService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `ExternalDriveContentService::CONTENT_SCAN_RETRY_AFTER_SECONDS` | src/Domain/CloudDrive/Services/AI/External/ExternalDriveContentService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `ExternalDriveContentService::findOrStartMaterialization()` | src/Domain/CloudDrive/Services/AI/External/ExternalDriveContentService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `ExternalDriveFindPlan` | src/Domain/CloudDrive/Entities/AI/Search/ExternalDriveFindPlan.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |

## Knowledge pass (a fresh session, not the one that built the change)

Checked by a session that did not build the change, over `git diff v2.20.1..HEAD` (8413cba, the merge fc3d1f4 of the
2.20.2 fix 7b1ae69), `## Unreleased`, the skill `ddd-module-clouddrive-specialist` (SKILL.md, references/agent-part.md,
references/external-drives-and-search.md, references/web-screen-and-places.md, references/web-exports.md), README.md and
web/README.md, against `ExternalDriveAgentDriveGroupedFileFinderService`, `ExternalDriveAgentStoreService`
(`findFilesOfMountsInOneSearch()`, `buildFindPlan()`, `buildFindResultOfFoundItems()`),
`CloudDriveAgentDriveFileFinderService`, `web/src/screen/cloudDriveFileSearch.ts`, `useCloudDriveFileSearch.ts` and
ddd-agents 2.26.0 (grouped finder port `AgentDriveGroupedFileFinder`, place-by-place `findFiles`).

- **Version:** 2.21.0 (minor: a new optional finder service beside ddd-agents 2.26.0+, new public members, the web
  result sets; the 2.20.2 fix comes along by the merge). Nothing removed or renamed; without ddd-agents 2.26 and with
  an admin-ui before 0.24.0 the behaviour stays as before. The content route's answer changed in 2.20.2 (PENDING): the
  Composer and the npm package move together.
- Skills new or updated, their `description` triggers: no new skill, no description change (it names connected drives,
  file search and the agent part; it is at its length limit). In this pass: SKILL.md routing rows "Agent part" (the
  folder roots of one connection in one provider search, `ExternalDriveAgentDriveGroupedFileFinderService`) and "npm
  screen" (each connected drive its own result set with admin-ui 0.24+).
- References and READMEs updated: with the change, agent-part.md ("The roots of one connection, one provider search")
  and web-screen-and-places.md (result sets). In this pass: agent-part.md › "Connected drives" in `findFiles` (points to
  the grouped search, the old per-root query for an older ddd-agents); external-drives-and-search.md › `GET /search`
  over our spaces (connected drives: side by side, own result sets, the agent's one search per connection);
  web/README.md › file search ("one list best first" now names the sets) and › Adapter bullet (the PENDING content
  answer, as in the 2.20.2 pass); CHANGELOG host notes: "nothing to do" for the grouped search replaced by the
  ddd-agents 2.26.0 requirement, plus one host-notes line for 2.21.0 as a whole.
- Stale knowledge removed: web/README.md said the file search shows "one list best first" for every place (now: one
  set per connected drive with admin-ui 0.24.0+); agent-part.md described a connected drive's search only per root
  (one connection-wide query each); the web README named only a grant for `/content`. No text said the content route
  throws while the scan runs. web-exports.md needs no change: the new web helpers are internal to the screen (not
  exported from `./screen`).
- Standards: no token, signed link, secret, setting or env variable; the grouped search reuses the connection's
  provider client and the content grant stays the existing signed grant.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "findFiles over five released Google Drive folders of one connection sends five full-drive searches; can it be
    one?" → `ddd-module-clouddrive-specialist` (agent-part.md › The roots of one connection, one provider search;
    needs ddd-agents 2.26.0).
  - "Why does a shared drive root not join the grouped search, and can a hit outside the released folders show up?" →
    same skill (agent-part.md: shared drive in one `corpora=drive` request; hits under no released root dropped).
  - "The drive screen's search over two connected drives shows one mixed list with one 'Show more'; how do I get one
    set per drive?" → same skill (web-screen-and-places.md, web/README.md: admin-ui 0.24.0+,
    `CloudDriveFileSearchPlaceResult.sets`).
  - "Opening a Google Drive file fails the first time with 'was not released by the intake (PENDING)'" → same skill
    (SKILL.md troubleshooting row; external-drives-and-search.md › Content while the scan runs).
  - "What do SCAN_PENDING and retryAfterSeconds mean on POST …/external/items/{id}/content?" → same skill (routes
    table, `DriveExternalContentResponseDto`).
- Ranges for the release step (not changed in this pass): web `peerDependencies` `@mgamadeus/ddd-admin-ui`
  `>=0.23.0 <1` → `>=0.24.0 <1` and `devDependencies` `^0.23.0` → `^0.24.0` once 0.24.0 is on npm (its tarball
  answered 404 at this pass, `latest` 0.23.0); `composer.json` `require-dev` `mgamadeus/ddd-agents` `^2.13` →
  `^2.26` (to test the grouped finder) and a `suggest` clause "^2.26.0: the folder roots of one connection in one
  provider search, each place its own set"; `conflict` stays `<2.19.0` (the grouped finder registers only beside the
  port, an older ddd-agents keeps the old path).
- Review findings: none beyond the stale texts fixed above.
- Gates (versions bumped to 2.21.0 for the run, then restored): `ddd-knowledge-check release` OK (17 new symbols,
  17 named, 0 left out, 0 not named; 1522 symbols and 25 links, 0 findings); `ddd-server-messages build --check`
  94 messages, 0 problems; web `tsc -p .` and `i18n:check` clean.
