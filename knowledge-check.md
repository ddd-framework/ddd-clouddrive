# Knowledge check 2.27.0

Version: 2.27.0
Since: v2.26.0

## Changelog entries

- **Release pairing and host steps.** Pairs with **mgamadeus/ddd-agents 3.3.0** (its `showFiles` reads these cards before it writes a file widget; its `findFiles` sums the place totals) and **mgamadeus/ddd-ai 4.7.0** (the floor of ddd-agents 3.3.0). A host moves them in one update (`composer require mgamadeus/ddd-clouddrive:2.27.0 mgamadeus/ddd-agents:3.3.0 mgamadeus/ddd-ai:4.7.0 -W`, the npm packages `@mgamadeus/ddd-clouddrive` and `@mgamadeus/ddd-agents` to the same versions). With ddd-agents 3.0–3.2 everything works, without the totals and without the place line and provider button on the card. Host steps: 1. **Decision model (from ddd-agents 3.3.0, not this package):** every decision site moves to Jev 1.16; its thresholds were fitted on 1.13 and are not re-measured. Stay on 1.13 with `'model' => 'TYPESAFE.JEV_1_13'` in `config/app/AI/decisionModel.php`; the fixture commands are in ddd-agents' 3.3.0 entry. 2. **Widget docs folder (ddd-agents 3.3.0):** the opt-in widgets' docs ship below `dist/files/admin-chat-widgets/`. 3. **Store port duty:** `CloudDriveAgentDriveStoreService::findFileCards()` and `POST /cards` now answer every showable reference, `external/<id>` included, as ddd-agents 3.3.0's `AgentDriveStore::findFileCards()` requires. A host that overrides the store's or the route's card read keeps answering both kinds, or `showFiles` names the connected drive's files instead of showing them. 4. **Text keys:** no new key in this package (`web/i18n-keys.json` unchanged, the server messages only changed an origin). The new keys of the card (`Open %name% in %provider%`, `Open %name% in its drive`) come with ddd-agents 3.3.0's manifest. No DDL, no setting. — `ddd-module-clouddrive-specialist` › references/agent-part.md (the store's `findFileCards()` duty, this pass) and references/external-drives-and-search.md › "File cards of a connected drive's files"; composer.json `suggest` names ddd-agents ^3.3.0 (this pass); the decision-model and widget-docs steps are ddd-agents' knowledge (its decisions and widgets skills)
- **fix(cards): file cards of a connected drive's files, with ddd-agents 3.3.0.** `POST /cards` sent every reference to the drive service, which answers `drive/<id>` only: a `DriveFiles` card of `external/<id>` files (a connected Google Drive) stayed empty ("no file to show") although `showFiles` had reported them as shown. Now `CloudDriveControllerTrait::findDriveFileCards()` answers `external/<id>` through `ExternalDriveAdminService::findFileCards()`: each item read fresh at the provider and proved inside the released roots under the viewer's reach, with name, type, size, date, `DriveFileCard::$placeLabel`, `DriveFileCard::$providerName` and the provider's https link `DriveFileCard::$providerOpenLink` (`ExternalDriveAdminService::findSafeProviderOpenLink()`); unreadable items are left out like unknown ids. The request takes the widget's agent space (`DriveFileCardsRequestDto::$agentSpaceId`): a folder restricted to agent spaces is read under the release to the conversation's space (`ExternalDriveSpacesService::requireReachOfSpaceForPersonInAgentSpace()`). `CloudDriveAgentDriveStoreService::findFileCards()` answers both kinds too (ddd-agents 3.3.0's `showFiles` checks them before it writes a card). Web: the cards source sends `agentSpaceId`, opens a connected drive's file through the external content route (waiting while the scan runs) instead of reading its cards again, passes place, provider and link through, and gives it no drive screen link (it pointed at a node of the same number). **Hosts:** nothing to change; with ddd-agents before 3.3.0 the cards show, without the place line and the "Open in Google Drive" button. — `ddd-module-clouddrive-specialist` › references/external-drives-and-search.md › "File cards of a connected drive's files" (in the change), references/agent-part.md (store duty, this pass), SKILL.md troubleshooting row (this pass); README.md › `POST /cards`; web/README.md (cards source, `agentSpaceId`, provider fields)
- **feat(search): `findFiles` states the total of a place of ours, with ddd-agents 3.3.0.** The first page of a mount asks the drive service for its place counts (`placeCounts=true`, `CloudDriveAgentDriveFileFinderService::buildSearchPlan()`; a continued group of spaces asks too, a space's own continued page, the stem candidates and the quick search by name do not). The count of the searched place (FOLDER below a folder, else SPACE; ALL_SPACES of a search across spaces) becomes `DriveNodeListPage::$totalHitCount` / `DriveNodeListPage::$isTotalHitCountAtLeast` (`DriveSearchService::findPlaceCountOfAnswer()`, `AgentDriveServiceCallsService::readSearchPage()`); a grouped search puts the joint count on its first space's page and 0 on the others (`CloudDriveAgentDriveGroupedMountSearchLoaderService::splitCrossSpaceAnswerIntoPages()`), so ddd-agents' sum per place is right. The result's `AgentDriveFindResult::$totalHitCount` / `$isTotalHitCountAtLeast` are set through `CloudDriveAgentDriveFileFinderService::applyTotalHitCount()` only when the installed ddd-agents declares them (3.0–3.2: nothing, no error; no Composer change) and only when the hits are not filtered here beyond the service's count (`CloudDriveAgentDriveFileFinderService::isHitCountOfService()`: tags, `*.<extension>` words, kinds the service did not filter; merged stem matches). The heading then reads "2 of 352 hits, more exist" or "2 of at least 400 hits" instead of "total unknown". Cost: a single-space search makes the service count every readable space once more; the counts run inside its enrichment budget and the request's deadline, and a count it skipped (`skippedStages` `PLACE_COUNTS`) leaves the total unknown. Connected drives (Google) give no total. **Hosts:** nothing to change. — `ddd-module-clouddrive-specialist` › references/agent-part.md › "The total of a place" and the agent-part map row of SKILL.md (in the change); SKILL.md troubleshooting row "total unknown" (this pass)

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `CloudDriveAgentDriveFileFinderService::applyTotalHitCount()` | src/Domain/CloudDrive/Services/AI/CloudDriveAgentDriveFileFinderService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `CloudDriveAgentDriveFileFinderService::isHitCountOfService()` | src/Domain/CloudDrive/Services/AI/CloudDriveAgentDriveFileFinderService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `DriveFileCard::$placeLabel` | src/Domain/CloudDrive/Entities/Content/DriveFileCard.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveFileCard::$providerName` | src/Domain/CloudDrive/Entities/Content/DriveFileCard.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveFileCard::$providerOpenLink` | src/Domain/CloudDrive/Entities/Content/DriveFileCard.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveFileCards::EXTERNAL_REFERENCE_PATTERN` | src/Domain/CloudDrive/Entities/Content/DriveFileCards.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveFileCards::fromCardSetsInOrderOfReferences()` | src/Domain/CloudDrive/Entities/Content/DriveFileCards.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveFileCardsRequestDto::$agentSpaceId` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveFileCardsRequestDto.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveNodeListPage::$isTotalHitCountAtLeast` | src/Domain/CloudDrive/Entities/Nodes/DriveNodeListPage.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `DriveNodeListPage::$totalHitCount` | src/Domain/CloudDrive/Entities/Nodes/DriveNodeListPage.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveSearchService::findPlaceCountOfAnswer()` | src/Domain/CloudDrive/Services/DriveSearchService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `ExternalDriveAdminService::MAX_FILE_CARDS` | src/Domain/CloudDrive/Services/AI/External/ExternalDriveAdminService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `ExternalDriveAdminService::MAX_PROVIDER_OPEN_LINK_LENGTH` | src/Domain/CloudDrive/Services/AI/External/ExternalDriveAdminService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `ExternalDriveAdminService::findFileCards()` | src/Domain/CloudDrive/Services/AI/External/ExternalDriveAdminService.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `ExternalDriveAdminService::findSafeProviderOpenLink()` | src/Domain/CloudDrive/Services/AI/External/ExternalDriveAdminService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `ExternalDriveSpacesService::requireReachOfSpaceForPersonInAgentSpace()` | src/Domain/CloudDrive/Services/AI/External/ExternalDriveSpacesService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build the change. `git log v2.26.0..HEAD`: 0a95577 (place totals from the
  service's place counts), 1deebf9 (file cards for `external/<id>`, `agentSpaceId` on the cards request, web adapter).
  Loaded `ddd-composer-update-version` (Step 5a); read `## Unreleased` and the net diff `v2.26.0..HEAD` (28 files).
  Vendor re-resolved (no lock tracked): mgamadeus/ddd 4.7.5, ddd-ai 4.7.0, ddd-agents 3.2.0 (the newest released;
  the totals are set only when the installed ddd-agents declares the fields, so 3.2 runs without them).
- Verified against code: `CloudDriveControllerTrait::findDriveFileCards()` splits `external/<id>` from the service's
  references and answers them through `ExternalDriveAdminService::findFileCards()` in the asked order;
  `findSafeProviderOpenLink()` keeps only plain https links up to `MAX_PROVIDER_OPEN_LINK_LENGTH`; at most
  `MAX_FILE_CARDS` references; with `agentSpaceId` the reach is `requireReachOfSpaceForPersonInAgentSpace()`;
  `CloudDriveAgentDriveStoreService::findFileCards()` answers both kinds; `applyTotalHitCount()` checks the property
  exists on the installed `AgentDriveFindResult` before it sets it. The renamed method
  `requireReachOfSpaceThroughReach()` → `requireReachOfSpaceWithConnectionReach()` is protected; the server-messages
  manifest names the new origin; no knowledge named the old one.
- CHANGELOG checked: both entries name ddd-agents 3.3.0. Gap fixed: a lead entry "Release pairing and host steps"
  names the pairing (ddd-clouddrive 2.27.0 with ddd-agents 3.3.0 and ddd-ai 4.7.0, one composer command, what an older
  ddd-agents gets) and the host steps: the Jev 1.16 default of ddd-agents with the 1.13 opt-out, the widget docs folder,
  the store port duty (an override of the card read keeps answering both kinds), the text keys (none new here).
- Gaps fixed (knowledge): (1) references/agent-part.md did not say the store's `findFileCards()` answers connected
  drive references nor the port duty behind it — added under the store bullet; (2) no troubleshooting row for an empty
  card of Google Drive files or a "total unknown" heading — two rows in SKILL.md › Troubleshooting; (3) composer.json
  `suggest` for ddd-agents stopped at ^2.28.0 — names ^3.3.0 now.
- Skills new or updated, their `description` triggers: no new skill; `ddd-module-clouddrive-specialist` updated
  (troubleshooting rows; the agent-part map row came with the change). Description unchanged (at the 1,024-character
  limit): "connected drives", "chat card", "agent part", "unstyled/endless chat cards" route the questions below.
- References and READMEs updated: external-drives-and-search.md, agent-part.md, README.md, web/README.md (in the
  change); agent-part.md, SKILL.md (this pass).
- Stale knowledge removed: searched skills, references, READMEs and AGENTS.md for "/cards", "findFileCards", "total
  unknown", "requireReachOfSpaceThroughReach", "drive/<id> only"; nothing says the cards answer only `drive/<id>`
  any more (the reference keeps the "before this" sentence as history). Packages that link here: ddd-agents 3.3.0's
  tools reference names this release as the pair.
- Standards (`ddd-standards`): no new setting or env variable; no token or signed link (the external content opens
  through the existing content grant route); the provider link is checked as plain https; names are foreign and
  written `<U+XXXX>` for control characters (untrusted-input rule).
- Server messages: only an origin renamed; see Gate.

## Trigger questions

This session, given only the skill descriptions (and the SKILL.md routing tables), picked:

| Question | Picked | Expected |
|---|---|---|
| The chat's file card for two files of a connected Google Drive says "no file to show"; what must the host update? | ddd-module-clouddrive-specialist | same (troubleshooting row → external-drives-and-search.md › "File cards of a connected drive's files") |
| Our own store overrides the card read; what must it answer for ddd-agents 3.3.0? | ddd-module-clouddrive-specialist | same (agent-part.md store bullet; ddd-agents' tools skill for the port) |
| findFiles over our drive says "more exist, total unknown"; why no total? | ddd-module-clouddrive-specialist | same (troubleshooting row → agent-part.md › "The total of a place") |

## Gate

Run with `composer.json`, `web/package.json` and `web/i18n-keys.json` temporarily at 2.27.0 (reverted; the release
commit bumps them):

- `vendor/bin/ddd-knowledge-check release`: coverage since v2.26.0: 16 new symbols, 16 named by the knowledge, 0 left out, 0 not named; consistency: 1696 symbols and 25 links checked, 0 findings; OK.
- `vendor/bin/ddd-server-messages build --check`: 94 server messages, 0 problems.
- `vendor/bin/phpunit` (ddd 4.7.5, ddd-ai 4.7.0, ddd-agents 3.2.0): 965 tests, 5393 assertions, 87 skipped, OK.
- web: `pnpm typecheck` clean, `pnpm test` 378 of 378 pass, `pnpm i18n:check` ok (241 keys).
