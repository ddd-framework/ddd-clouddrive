# Knowledge check 2.5.0

Version: 2.5.0
Since: v2.4.0

## Changelog entries

- **New settings (`config/app/CloudDrive/settings.php`; a host whose file replaces the module's keeps the defaults unless it sets them):** `search.rerankDeadlineMilliseconds` `3000` (the rerank of content hits answers within it or the fused order stays; 0 = no deadline), `search.agentMinRerankScore` `0.5` (the agent's `findFiles` leaves out content hits the rerank judged below it; 0 keeps every hit). — CHANGELOG › Unreleased › "Host / operator"; `config/app/CloudDrive/settings.php` (both keys with defaults and comments); `ddd-module-clouddrive-specialist` › `references/external-drives-and-search.md` › "Deadline", "The agent's `findFiles` over a content search"; README "External drives in the file manager" (search paragraph); SKILL.md topic table
- **Beside mgamadeus/ddd-ai** the module registers `DriveSearchPassageRerankService` (gated by `CloudDriveModule::PASSAGE_RERANK_SERVICE_CLASS`): the rerank's model call runs with the deadline as its timeout. A host that set `DriveSearchService::PASSAGE_RERANK_SERVICE_CLASS` to its own class keeps it (elapsed time is still checked). — `ddd-module-clouddrive-specialist` › `references/external-drives-and-search.md` › "Deadline" (`DriveSearchPassageRerankService`, `CloudDriveModule::PASSAGE_RERANK_SERVICE_CLASS`, `DriveSearchService::DEADLINE_PASSAGE_RERANK_SERVICE_CLASS`, host hooks)
- **Drive service:** works with ddd-clouddrive-server 3.5.0 and fully with 3.5.1. The client reads `meaningSkipped` and sends call class `preview` for previews; 3.5.0 knows neither: it sends no flag (read as false) and takes `preview` as interactive, both tolerated. No other change needed. — CHANGELOG › Unreleased › "Host / operator" (server 3.5.0 tolerated, 3.5.1 full); `ddd-module-clouddrive-specialist` › `references/external-drives-and-search.md` (field table: `DriveSearchResult::$isMeaningSkipped`, `DriveNodeListPage::$isMeaningSkipped`); README "What the client is" (a service that does not know `preview` takes it as interactive)
- **nginx in x-accel mode:** a preview's response carries `X-Drive-Call-Class: preview`; pass it on in the internal location with `proxy_set_header X-Drive-Call-Class $upstream_http_x_drive_call_class;`, else the delivery runs as interactive (as before). — CHANGELOG › Unreleased › "Host / operator"; README "What the client is" (call classes, the `proxy_set_header X-Drive-Call-Class $upstream_http_x_drive_call_class;` line)
- **No breaking change. No new route, right, cron, command or schema step.** No public or protected signature changed; `DriveContentStreamsService::createDeliveryResponse()` takes an optional third parameter `?string $callClass`. — CHANGELOG only (no knowledge change needed: an optional trailing parameter); README "What the client is" names `DriveContentStreamsService::findCallClassOfToken()`
- **fix(search): the agent's `findFiles` with words answers in seconds.** Each mount searched and reranked on its own (22–60 s over a few mounts on a drive still indexing). The first mount of a call now sends the searches of every space of ours side by side (`AgentDriveServiceCallsService::requestSearchCallsSideBySide()`, at most 4 at once) and reranks all hits ONCE; each later mount takes its page from there without a call. The rerank runs within `search.rerankDeadlineMilliseconds` (screen and agent; `DriveSearchService::SETTING_RERANK_DEADLINE_MILLISECONDS`); past it the fused order stays and nothing is said. — `ddd-module-clouddrive-specialist` › `references/external-drives-and-search.md` › "The agent's `findFiles` over a content search" (One search over every space), "Deadline"; SKILL.md troubleshooting row "`findFiles` with words takes tens of seconds"; `ddd-module-clouddrive-specialist` › `references/agent-part.md` › "`findFiles` in the drive" (pointer)
- **fix(search): weak hits are left out for the agent.** A hit the rerank judged below `search.agentMinRerankScore` (`DriveNodeListItem::$rerankScore`, never serialized), or without a rerank a WORDS hit sharing only stop words with the query, is dropped; the place's line says "N weak hits left out", a mount with nothing left answers "nothing found (N weak hits left out)"; when that mount has more results the message adds "more results: <continuation> (pass it as continuation)", a findFiles continuation of that mount, so the agent can still page (ddd-agents drops the continuation of a mount that answers nothing found). The screen keeps every hit. — `ddd-module-clouddrive-specialist` › `references/external-drives-and-search.md` › "Scores", "The agent's `findFiles` over a content search" (Weak hits, Notes, paging continuation); SKILL.md troubleshooting row "nothing found (N weak hits left out)"; README "External drives in the file manager" (search paragraph)
- **fix(search): order and match lines of the agent's hits.** Passage hits first, then name hits, then hits found by their facts alone (description, tags, path), which now read `matched by its description: "…"`; descriptions of found files are cut to 160 characters (a generation prompt is never printed whole). `matchedBy` is normalized (case, spaces), so a MEANING hit reads `matched by meaning`. A skipped meaning search (`meaningSkipped`, `DriveSearchResult::$isMeaningSkipped`, `DriveNodeListPage::$isMeaningSkipped`) is named on the place's line. — `ddd-module-clouddrive-specialist` › `references/external-drives-and-search.md` › "The agent's `findFiles` over a content search" (Order, Descriptions, `matchedBy`, Notes) and the field table (`meaningSkipped`)
- **feat(content): previews are delivered as call class `preview`** (`DriveServiceClient::CALL_CLASS_PREVIEW`, `DriveContentStreamsService::findCallClassOfToken()`): THUMBNAIL, TILE, PREVIEW and thumbnail reads, on the delivery request, the streamed read and the x-accel answer, so the service keeps them apart from downloads and tool calls. A 503 for no free slot keeps its `Retry-After`. — README "What the client is" (call classes: `DriveServiceClient::CALL_CLASS_PREVIEW`, `DriveContentStreamsService::findCallClassOfToken()`, nginx line, 503 with `Retry-After`)
- **fix(agents): a path ending in a number says how to name a file by number.** When a path does not resolve and its last segment is only digits (`drivespaces/<place>/1310`), the refusal adds "A file known by its number is `drive/1310`." (`CloudDriveAgentDriveStoreService::appendNumberedFileHint()`; listFiles, the reads, saveFiles, transfers, the Management tools, `in` of findFiles). The number is never resolved to a node. — `ddd-module-clouddrive-specialist` › `references/agent-part.md` › "`findFiles` in the drive" ("A path ending in a number": `CloudDriveAgentDriveStoreService::appendNumberedFileHint()`, `MESSAGE_NUMBERED_FILE_HINT`, `MESSAGE_NO_FILE_OF_THE_DRIVE`); SKILL.md troubleshooting row; `i18n/server-messages.json`

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `AgentDriveServiceCallsService::MAX_SIDE_BY_SIDE_SEARCHES` | src/Domain/CloudDrive/Services/AI/AgentDriveServiceCallsService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `AgentDriveServiceCallsService::buildSearchSpaceCall()` | src/Domain/CloudDrive/Services/AI/AgentDriveServiceCallsService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `AgentDriveServiceCallsService::readSearchPage()` | src/Domain/CloudDrive/Services/AI/AgentDriveServiceCallsService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `AgentDriveServiceCallsService::requestSearchCallsSideBySide()` | src/Domain/CloudDrive/Services/AI/AgentDriveServiceCallsService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `CloudDriveAgentDriveFileFinderService::AGENT_DRIVE_FIND_SERVICE_CLASS` | src/Domain/CloudDrive/Services/AI/CloudDriveAgentDriveFileFinderService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `CloudDriveAgentDriveFileFinderService::DEFAULT_MIN_RERANK_SCORE` | src/Domain/CloudDrive/Services/AI/CloudDriveAgentDriveFileFinderService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `CloudDriveAgentDriveFileFinderService::FACTS_MATCH_TEXT` | src/Domain/CloudDrive/Services/AI/CloudDriveAgentDriveFileFinderService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `CloudDriveAgentDriveFileFinderService::MAX_FOUND_DESCRIPTION_CHARACTERS` | src/Domain/CloudDrive/Services/AI/CloudDriveAgentDriveFileFinderService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `CloudDriveAgentDriveFileFinderService::MEANING_SKIPPED_NOTE` | src/Domain/CloudDrive/Services/AI/CloudDriveAgentDriveFileFinderService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `CloudDriveAgentDriveFileFinderService::MORE_RESULTS_NOTE` | src/Domain/CloudDrive/Services/AI/CloudDriveAgentDriveFileFinderService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `CloudDriveAgentDriveFileFinderService::SETTING_MIN_RERANK_SCORE` | src/Domain/CloudDrive/Services/AI/CloudDriveAgentDriveFileFinderService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `CloudDriveAgentDriveFileFinderService::STOP_WORDS` | src/Domain/CloudDrive/Services/AI/CloudDriveAgentDriveFileFinderService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `CloudDriveAgentDriveFileFinderService::applyFoundDescription()` | src/Domain/CloudDrive/Services/AI/CloudDriveAgentDriveFileFinderService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `CloudDriveAgentDriveFileFinderService::applySearchNotes()` | src/Domain/CloudDrive/Services/AI/CloudDriveAgentDriveFileFinderService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `CloudDriveAgentDriveFileFinderService::buildPagingContinuationOfMount()` | src/Domain/CloudDrive/Services/AI/CloudDriveAgentDriveFileFinderService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `CloudDriveAgentDriveFileFinderService::buildPrefetchKey()` | src/Domain/CloudDrive/Services/AI/CloudDriveAgentDriveFileFinderService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `CloudDriveAgentDriveFileFinderService::buildSearchNotes()` | src/Domain/CloudDrive/Services/AI/CloudDriveAgentDriveFileFinderService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `CloudDriveAgentDriveFileFinderService::containsOneOfWords()` | src/Domain/CloudDrive/Services/AI/CloudDriveAgentDriveFileFinderService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `CloudDriveAgentDriveFileFinderService::findFoundFileTier()` | src/Domain/CloudDrive/Services/AI/CloudDriveAgentDriveFileFinderService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `CloudDriveAgentDriveFileFinderService::findSignificantWords()` | src/Domain/CloudDrive/Services/AI/CloudDriveAgentDriveFileFinderService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `CloudDriveAgentDriveFileFinderService::isSearchOfEveryMount()` | src/Domain/CloudDrive/Services/AI/CloudDriveAgentDriveFileFinderService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `CloudDriveAgentDriveFileFinderService::isWeakContentHit()` | src/Domain/CloudDrive/Services/AI/CloudDriveAgentDriveFileFinderService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `CloudDriveAgentDriveFileFinderService::orderFoundFiles()` | src/Domain/CloudDrive/Services/AI/CloudDriveAgentDriveFileFinderService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `CloudDriveAgentDriveStoreService::MESSAGE_NO_FILE_OF_THE_DRIVE` | src/Domain/CloudDrive/Services/AI/CloudDriveAgentDriveStoreService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `CloudDriveAgentDriveStoreService::MESSAGE_NUMBERED_FILE_HINT` | src/Domain/CloudDrive/Services/AI/CloudDriveAgentDriveStoreService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `CloudDriveAgentDriveStoreService::appendNumberedFileHint()` | src/Domain/CloudDrive/Services/AI/CloudDriveAgentDriveStoreService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `CloudDriveAgentDriveStoreService::findRememberedMountsOfCall()` | src/Domain/CloudDrive/Services/AI/CloudDriveAgentDriveStoreService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `CloudDriveModule::PASSAGE_RERANK_SERVICE_CLASS` | src/Modules/CloudDrive/CloudDriveModule.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveContentStreamsService::findCallClassOfToken()` | src/Domain/CloudDrive/Services/DriveContentStreamsService.php | README.md |
| `DriveNodeListItem::$rerankScore` | src/Domain/CloudDrive/Entities/Nodes/DriveNodeListItem.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveNodeListItem::findKnownMatchedBy()` | src/Domain/CloudDrive/Entities/Nodes/DriveNodeListItem.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveNodeListItem::hasPassage()` | src/Domain/CloudDrive/Entities/Nodes/DriveNodeListItem.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveNodeListItem::isFactsOnlyHit()` | src/Domain/CloudDrive/Entities/Nodes/DriveNodeListItem.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveNodeListPage::$isMeaningSkipped` | src/Domain/CloudDrive/Entities/Nodes/DriveNodeListPage.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchPassageRerankService` | src/Domain/CloudDrive/Services/Search/Rerank/DriveSearchPassageRerankService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchResult::$isMeaningSkipped` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchResult.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchService::DEADLINE_PASSAGE_RERANK_SERVICE_CLASS` | src/Domain/CloudDrive/Services/DriveSearchService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchService::DEFAULT_RERANK_DEADLINE_MILLISECONDS` | src/Domain/CloudDrive/Services/DriveSearchService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchService::RERANK_SCORE_KEPT` | src/Domain/CloudDrive/Services/DriveSearchService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchService::RERANK_SCORE_LEFT_OUT` | src/Domain/CloudDrive/Services/DriveSearchService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchService::SETTING_RERANK_DEADLINE_MILLISECONDS` | src/Domain/CloudDrive/Services/DriveSearchService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchService::isMeaningSkippedInAnswer()` | src/Domain/CloudDrive/Services/DriveSearchService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveServiceClient::CALL_CLASS_PREVIEW` | src/Domain/CloudDrive/Services/Remote/DriveServiceClient.php | README.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Skills new or updated, their `description` triggers: no new skill. `ddd-module-clouddrive-specialist` updated
  (topic table row for the content search: settings `search.rerankDeadlineMilliseconds`, `search.agentMinRerankScore`,
  side-by-side search, weak hits, `meaningSkipped`; three troubleshooting rows: slow `findFiles`, "nothing found (N
  weak hits left out)", the `drive/1310` hint). The `description` (1,006 of 1,024 characters) is unchanged: "name and
  content search" and "agent part" already route the new questions (trigger questions below); no room to add more
  without cutting an existing trigger.
- References and READMEs updated: `references/external-drives-and-search.md` (field table `meaningSkipped`;
  "Deadline", "Scores", new section "The agent's `findFiles` over a content search"); `references/agent-part.md`
  ("`findFiles` in the drive": pointer to the content-search section, "A path ending in a number"); README "What the
  client is" (call class `preview`, nginx header line) and "External drives in the file manager" (search paragraph); CHANGELOG Host /
  operator completed in this pass (server 3.5.0 tolerated / 3.5.1 full, "No breaking change").
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): the reference's "the
  agent's `findFiles` (ddd-agents) does not send `inContent` to our spaces" was removed with the feature; "no hit is
  lost" now reads "no hit is lost on the screen" (reference) and the `DriveSearchService::rerankContentHits()` doc
  names the agent's drop; README "reranks the same way" (per mount) now says the same rerank, once per call. No
  symbol was renamed or removed since v2.4.0; ddd-agents and ddd-ai docs carry no "no hit is lost" for `findFiles`.
  `ddd-standards`: no own token or link format — the paging continuation is ddd-agents' own `findFiles` continuation
  encoding (`AgentDriveFindService::encodeContinuation()`), keyed by mount, no new secret.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "The agent's findFiles takes 40 seconds over three team spaces, why?" → `ddd-module-clouddrive-specialist`
    (troubleshooting row → `external-drives-and-search.md`, side-by-side search, `search.rerankDeadlineMilliseconds`).
  - "How do I bound how long the content-hit rerank may take?" → `ddd-module-clouddrive-specialist` ("Deadline").
  - "findFiles says 'nothing found (3 weak hits left out)' though the file is there" → `ddd-module-clouddrive-specialist`
    (troubleshooting row; `search.agentMinRerankScore` 0 keeps every hit; the "more results" continuation).
  - "Why does a found picture read 'matched by its description' and its caption stop after 160 characters?" →
    `ddd-module-clouddrive-specialist` (Order, Descriptions).
  - "The drive service skipped the meaning search — where does the agent see it?" → `ddd-module-clouddrive-specialist`
    (field table `meaningSkipped`, `MEANING_SKIPPED_NOTE`).
  - "Thumbnails still count as interactive downloads behind nginx x-accel" → `ddd-module-clouddrive-specialist`
    (README "What the client is": call class `preview`, `proxy_set_header X-Drive-Call-Class …`).
  - "The agent asked for drivespaces/team/1310 and got 'not found'" → `ddd-module-clouddrive-specialist`
    (troubleshooting row, `agent-part.md` "A path ending in a number").
- Review findings of this pass (code, not knowledge; reported to the maintainer, not fixed here):
  - Without a rerank verdict (ddd-ai absent, `search.rerankContentHits` false, deadline passed, a page of one hit,
    hits beyond the rerank's candidates) the stop-word filter keeps a WORDS hit only when a query word or its prefix
    stem appears literally in name, passage, description or tags. The service matches through its own stemmer and
    unaccent, and by path: real hits are dropped as weak, e.g. query "Häuser" vs text "Haus", "Muller" vs "Müller", a
    file found by its folder path with no passage.
  - A NAME hit the rerank judged 0.0 is dropped too (`isWeakContentHit()` checks the score before `matchedBy`): a file
    named exactly like the query can disappear on the model's verdict.
  - Continuation scope and rights hold: the paging continuation is keyed by the mount's key and ddd-agents applies
    each key only to a mount of the current call; the side-by-side search runs under the call's own context, and each
    later mount still passes `requireSpace()` (READ) before it takes its prefetched page.
