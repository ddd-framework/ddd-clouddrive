# Knowledge check 2.10.0

Version: 2.10.0
Since: v2.9.0

## Changelog entries

- **feat: request fields** (`DriveSearchRequest`, the admin search DTOs through `DriveSearchUnderstandingDtoTrait`, `DriveSearchArg` / `DriveCrossSpaceSearchArg` in `web/`): `recognizeFilters`, `declinedRecognizedFilters`, `autoCorrect`, `literalQuery`, `placeCounts`, `facets`, `timeZone`, `unreadable`, `translatedTerms`. — `references/external-drives-and-search.md` › "Release 2 of the search" (request table); SKILL.md topic row (this pass)
- **feat: answer fields** (all null / false from an older drive service): `DriveSearchResult::$placeCounts` (`DriveSearchPlaceCounts`), `$unreadableFiles` (`DriveSearchUnreadableFiles`), `$correctedQuery`, `$originalQueryHadNoHits`, `$isMeaningUncertain`, `$queryTranslationSkippedReason`; `DriveSearchFacets::$recentPeriods`; `DriveSearchRecognizedFilter::$recognizedAs`; `DriveNodeListItem::$folderNames`, `$meaningMatchRange`, `$translatedTerm`, rank classes `RANK_CLASS_TRANSLATED_WORDS` and `RANK_CLASS_DESCRIPTION_WORDS`, `MATCHED_BY_TRANSLATION`. `facets`, `recognizedFilters`, `didYouMean` and `furtherMatches` are answered now (drive service with search release 2). — `references/external-drives-and-search.md` › "Release 2 of the search" (answer table, further fields, two rank classes; the "Reserved" paragraph replaced with the change)
- **feat: query translation** (`DriveSearchQueryTranslationService`): a content query of at most three words is translated into the index languages by the host's model (ddd-ai, `ArgusDriveQueryTranslation`, prompt `CloudDrive.Search.QueryTranslation`, usage scope `CLOUDDRIVE.SEARCH.QUERY_TRANSLATION`) within 300 ms, cached 30 days per query, model and languages; the admin search routes and the agent's search send the terms as `translatedTerms`; past the deadline or on a failure the search runs without them and says so. — `references/external-drives-and-search.md` › "Query translation by the host"; `config/app/CloudDrive/settings.php` (`search.queryTranslation`); SKILL.md topic row and description "query translation" (this pass)
- **feat(web): the file search hook asks the new fields** (`driveSearchUnderstandingOf()`, `readerTimeZoneOf()`): counts of the other places from one request (`driveFileSearchOtherPlacesOf()`), period counts, the unreadable split, `correctedQuery`, `isMeaningUncertain`, the service's folders of a hit, a translated hit's term as its matched text; a type or time filter without words lists its files. — `references/web-screen-and-places.md` › File search (`driveSearchUnderstandingOf()`, `readerTimeZoneOf()`, `driveFileSearchOtherPlacesOf()`, period map)
- **Query translation is off** until `CloudDrive.settings.search.queryTranslation.model` names an AI model of mgamadeus/ddd-ai (a cheap, fast one); `languages` (de, en), `maxQueryWords` (3), `deadlineMilliseconds` (300), `cacheTtlSeconds` (2592000) in the same block. Without ddd-ai nothing is registered. — `references/external-drives-and-search.md` › "Query translation by the host" (`model` null = off, defaults, gate `CloudDriveModule::AI_LANGUAGE_MODEL_ATTRIBUTE_CLASS`); settings file comment
- The new answers need the drive service with search release 2 (ddd-clouddrive-server 3.10.0 or later); against an older service every new field stays null / false and the screen shows what it did before. — `references/external-drives-and-search.md` › heading "Release 2 of the search (drive service 3.10 and later)" (corrected from 3.11 in this pass); CHANGELOG corrected to 3.10.0
- admin-ui: `correctedQuery`, `isMeaningUncertain`, `translatedTerm` and the two new rank classes have no place in `FileSearch` 0.21.0 yet; the mapping carries them as extra fields (a translated term as `meaningMatchText`). — `references/web-screen-and-places.md` › File search (a translated hit's `translatedTerm` as `meaningMatchText`); CHANGELOG host notes
- **perf: the scan wait reads early and backs off.** The sink slept a full second before every read of a written file's scan state; it now reads after 100 ms and doubles the pause up to one second (100, 200, 400, 800, 1000 … ms, `CloudDriveAgentFileSinkService::FIRST_SCAN_POLL_MILLISECONDS`), within the same `scanWaitSeconds`. A picture scanned in under 0.7 s is seen at the third read at the latest instead of after one second; the written node is read without a path lookup. — `references/agent-file-sink.md` › write slots (`FIRST_SCAN_POLL_MILLISECONDS`, backoff 100 … 1000 ms, written node without path lookup)
- **perf: seven drive calls per picture instead of ten.** The folder's node id and whether the workspace has an eval scratch drive are kept 30 s in the process (`FOLDER_MEMO_SECONDS`, `SCRATCH_SPACE_MEMO_SECONDS`; emptied on a scope switch and per job), the file's state is read from the list item of the metadata answer (`DriveNodeWriteAnswer::$item`, `DriveNodesService::updateMetadataWithWriteAnswer()`) instead of a blob read. Measured against the reference server with 50 ms per call: 1.11 s → 0.82 s per picture in the sink. — `references/agent-file-sink.md` › "Calls per file" (folder / scratch-space memos, `forgetProcessMemos()`, `DriveNodeWriteAnswer::$item`, `DriveNodesService::updateMetadataWithWriteAnswer()`, seven calls)
- **feat: the version comment holds up to 2000 characters** (`MAX_COMMENT_CHARACTERS`, was 500): ddd-agents keeps an AI picture's provenance there (model, kind, whole prompt), not in the searched description. — `references/agent-file-sink.md` › write (version comment = provenance up to `MAX_COMMENT_CHARACTERS` 2000, description = what the picture shows; AI-mark paragraph corrected in this pass)
- **Host notes:** nothing to change. — CHANGELOG; `references/agent-file-sink.md` (no host step)
- **feat(web): `registerCloudDriveCanvases` registers ddd-agents' `FileSearchResults` widget** (the hits of `findFiles`; `registerCloudDriveFileSearchResults()` alone; option `fileSearchResults`, default `true`): a host that shows the drive in the canvas shows the hits without a call of its own. A widget of that name already registered is kept; a ddd-agents before 2.25.0 registers nothing. — `web/README.md` › registerCloudDriveCanvases ("The file search widget comes along", option `fileSearchResults`); `references/web-exports.md`; `references/web-screen-and-places.md` › Only some parts; SKILL.md step 8 and npm-screen row (this pass)
- **feat(web): a search hit opens at its place.** The store opener reads `DriveFileCard.openAtLocation` into the file canvas reference (`drive/812/at/page-3`; `cloudDriveFileCanvasReferenceAt()`, `splitCloudDriveFileCanvasReference()`, `cloudDriveFileLocationOf()`, type `CloudDriveFileLocation`) and the file canvas passes it to `FileViewer` `openAt`: a PDF at the page, a presentation at the slide, a text at the line; a sheet, and every file with an admin-ui before 0.22.0, at the start. **Host notes:** nothing to change. The widget needs ddd-agents ≥ 2.25.0 and `@mgamadeus/ddd-admin-ui` ≥ 0.21.0 (a host that does not want it passes `fileSearchResults: false`); opening at the place needs admin-ui ≥ 0.22.0. — `web/README.md` (same section: `openAtLocation`, `cloudDriveFileCanvasReferenceAt()`, `splitCloudDriveFileCanvasReference()`, `CloudDriveFileLocation`); `references/web-exports.md` (`cloudDriveFileLocationOf()` row); versions ddd-agents 2.25.0, admin-ui 0.21.0 / 0.22.0 named there

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `ArgusDriveQueryTranslation` | src/Domain/CloudDrive/Repo/Argus/Search/QueryTranslation/ArgusDriveQueryTranslation.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `CloudDriveAgentFileSinkService::FIRST_SCAN_POLL_MILLISECONDS` | src/Domain/CloudDrive/Services/AI/FileSink/CloudDriveAgentFileSinkService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-file-sink.md |
| `CloudDriveAgentFileSinkService::FOLDER_MEMO_SECONDS` | src/Domain/CloudDrive/Services/AI/FileSink/CloudDriveAgentFileSinkService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-file-sink.md |
| `CloudDriveAgentFileSinkService::SCRATCH_SPACE_MEMO_SECONDS` | src/Domain/CloudDrive/Services/AI/FileSink/CloudDriveAgentFileSinkService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-file-sink.md |
| `CloudDriveAgentFileSinkService::buildBlobOfWriteAnswer()` | src/Domain/CloudDrive/Services/AI/FileSink/CloudDriveAgentFileSinkService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-file-sink.md |
| `CloudDriveAgentFileSinkService::buildFolderKey()` | src/Domain/CloudDrive/Services/AI/FileSink/CloudDriveAgentFileSinkService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-file-sink.md |
| `CloudDriveAgentFileSinkService::buildFolderNodeOfId()` | src/Domain/CloudDrive/Services/AI/FileSink/CloudDriveAgentFileSinkService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-file-sink.md |
| `CloudDriveAgentFileSinkService::findFreeNameInFolder()` | src/Domain/CloudDrive/Services/AI/FileSink/CloudDriveAgentFileSinkService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-file-sink.md |
| `CloudDriveAgentFileSinkService::findMemoizedFolderNodeId()` | src/Domain/CloudDrive/Services/AI/FileSink/CloudDriveAgentFileSinkService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-file-sink.md |
| `CloudDriveAgentFileSinkService::forgetProcessMemos()` | src/Domain/CloudDrive/Services/AI/FileSink/CloudDriveAgentFileSinkService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-file-sink.md |
| `CloudDriveAgentFileSinkService::writeFileWithAnswer()` | src/Domain/CloudDrive/Services/AI/FileSink/CloudDriveAgentFileSinkService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-file-sink.md |
| `CloudDriveFileLocation` | web/src/canvas/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-exports.md |
| `CloudDriveModule::AI_LANGUAGE_MODEL_ATTRIBUTE_CLASS` | src/Modules/CloudDrive/CloudDriveModule.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveAgentFileSinkWrite` | src/Domain/CloudDrive/Entities/AI/FileSink/DriveAgentFileSinkWrite.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-file-sink.md |
| `DriveCrossSpaceSearchGetResponseDto::$correctedQuery` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveCrossSpaceSearchGetResponseDto.php | left out: *ResponseDto |
| `DriveCrossSpaceSearchGetResponseDto::$isMeaningUncertain` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveCrossSpaceSearchGetResponseDto.php | left out: *ResponseDto |
| `DriveCrossSpaceSearchGetResponseDto::$originalQueryHadNoHits` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveCrossSpaceSearchGetResponseDto.php | left out: *ResponseDto |
| `DriveCrossSpaceSearchGetResponseDto::$placeCounts` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveCrossSpaceSearchGetResponseDto.php | left out: *ResponseDto |
| `DriveCrossSpaceSearchGetResponseDto::$queryTranslationSkippedReason` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveCrossSpaceSearchGetResponseDto.php | left out: *ResponseDto |
| `DriveCrossSpaceSearchGetResponseDto::$unreadableFiles` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveCrossSpaceSearchGetResponseDto.php | left out: *ResponseDto |
| `DriveNodeListItem::$folderNames` | src/Domain/CloudDrive/Entities/Nodes/DriveNodeListItem.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveNodeListItem::$meaningMatchRange` | src/Domain/CloudDrive/Entities/Nodes/DriveNodeListItem.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveNodeListItem::$translatedTerm` | src/Domain/CloudDrive/Entities/Nodes/DriveNodeListItem.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveNodeListItem::MATCHED_BY_TRANSLATION` | src/Domain/CloudDrive/Entities/Nodes/DriveNodeListItem.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveNodeListItem::RANK_CLASS_DESCRIPTION_WORDS` | src/Domain/CloudDrive/Entities/Nodes/DriveNodeListItem.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveNodeListItem::RANK_CLASS_TRANSLATED_WORDS` | src/Domain/CloudDrive/Entities/Nodes/DriveNodeListItem.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveNodeWriteAnswer::$item` | src/Domain/CloudDrive/Entities/Versions/DriveNodeWriteAnswer.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-file-sink.md |
| `DriveNodesGetResponseDto::$correctedQuery` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveNodesGetResponseDto.php | left out: *ResponseDto |
| `DriveNodesGetResponseDto::$isMeaningUncertain` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveNodesGetResponseDto.php | left out: *ResponseDto |
| `DriveNodesGetResponseDto::$originalQueryHadNoHits` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveNodesGetResponseDto.php | left out: *ResponseDto |
| `DriveNodesGetResponseDto::$placeCounts` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveNodesGetResponseDto.php | left out: *ResponseDto |
| `DriveNodesGetResponseDto::$queryTranslationSkippedReason` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveNodesGetResponseDto.php | left out: *ResponseDto |
| `DriveNodesGetResponseDto::$unreadableFiles` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveNodesGetResponseDto.php | left out: *ResponseDto |
| `DriveNodesService::updateMetadataWithWriteAnswer()` | src/Domain/CloudDrive/Services/DriveNodesService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-file-sink.md |
| `DriveSearchFacets::$recentPeriods` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchFacets.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchFacets::PERIOD_LAST_30_DAYS` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchFacets.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchFacets::PERIOD_LAST_7_DAYS` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchFacets.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchFacets::PERIOD_THIS_YEAR` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchFacets.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchFacets::PERIOD_TODAY` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchFacets.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchFacets::RECENT_PERIODS` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchFacets.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchPlaceCount` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchPlaceCount.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchPlaceCounts` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchPlaceCounts.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchQueryTranslation` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchQueryTranslation.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchQueryTranslationModelService` | src/Domain/CloudDrive/Services/Search/QueryTranslation/DriveSearchQueryTranslationModelService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchQueryTranslationService` | src/Domain/CloudDrive/Services/Search/DriveSearchQueryTranslationService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchRecognizedFilter::$recognizedAs` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchRecognizedFilter.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchRecognizedFilter::FILTER_CHANGED` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchRecognizedFilter.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchRecognizedFilter::RECOGNIZED_AS_TIME_WORD` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchRecognizedFilter.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchRecognizedFilter::RECOGNIZED_AS_TYPE_WORD` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchRecognizedFilter.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchRecognizedFilter::RECOGNIZED_AS_WILDCARD` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchRecognizedFilter.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchRecognizedFilter::buildDeclineKey()` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchRecognizedFilter.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchRecognizedFilter::create()` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchRecognizedFilter.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchRequest::$autoCorrect` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchRequest.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchRequest::$declinedRecognizedFilters` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchRequest.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchRequest::$facets` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchRequest.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchRequest::$literalQuery` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchRequest.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchRequest::$placeCounts` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchRequest.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchRequest::$recognizeFilters` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchRequest.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchRequest::$timeZone` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchRequest.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchRequest::$translatedTerms` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchRequest.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchRequest::$unreadable` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchRequest.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchRequest::parseDeclinedRecognizedFilters()` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchRequest.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchRequest::parseTimeZone()` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchRequest.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchRequest::parseTranslatedTerms()` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchRequest.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchResult::$correctedQuery` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchResult.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchResult::$isMeaningUncertain` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchResult.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchResult::$originalQueryHadNoHits` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchResult.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchResult::$placeCounts` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchResult.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchResult::$queryTranslationSkippedReason` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchResult.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchResult::$unreadableFiles` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchResult.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchResult::QUERY_TRANSLATION_SKIPPED_DEADLINE` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchResult.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchResult::QUERY_TRANSLATION_SKIPPED_FAILED` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchResult.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchUnderstandingDtoTrait` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveSearchUnderstandingDtoTrait.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchUnreadableFiles` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchUnreadableFiles.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `FILE_SEARCH_RESULTS_WIDGET_NAME` | web/src/canvas/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-exports.md |
| `cloudDriveFileCanvasReferenceAt` | web/src/canvas/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-exports.md |
| `cloudDriveFileLocationOf` | web/src/canvas/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-exports.md |
| `registerCloudDriveFileSearchResults` | web/src/canvas/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-exports.md |
| `splitCloudDriveFileCanvasReference` | web/src/canvas/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-exports.md |

## Knowledge pass (a fresh session, not the one that built the change)

Checked by a session that did not build the change, over `git diff v2.9.0..HEAD` (b456998 sink backoff, 5d41fc3 read
memo test, e65f871 file search widget, 68add24 search release 2, e8defcd docs), `## Unreleased`, the module skill and
its references (external drives and search, agent file sink, web screen, web exports), README, web/README.md, against
`DriveSearchQueryTranslationService`, `CloudDriveAgentFileSinkService`, `DriveSearchRequest`, `DriveSearchResult`,
`web/src/canvas/registerCloudDriveCanvases.ts`, `cloudDriveFileCanvas.ts` and `web/src/screen/cloudDriveFileSearch.ts`.

- **Server version:** the matching drive service is ddd-clouddrive-server 3.10.0; the changelog and the reference
  heading said 3.11 and are corrected in this pass.
- **ddd-standards:** the query translation's settings live in config (`CloudDrive.settings.search.queryTranslation`,
  read with `Config::getSetting()` in `DriveSearchQueryTranslationService::readSetting()`); no env variable, no own
  token or HMAC format, no secret. The model call goes through ddd-ai (Argus, usage scope logged).
- **Untrusted input:** the model's terms are capped by the drive service (at most 6, 60 characters each,
  `DriveSearchRequest::parseTranslatedTerms()`) and reach the screen as text.
- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-specialist` — this pass: description
  names "file search (query translation, hit widget)" and "vision captions" (1,015 characters, under the limit); topic
  row of the search lists search release 2 and the query translation setting instead of "reserved facets /
  did-you-mean fields"; npm-screen row and step 8 name the `FileSearchResults` widget, `fileSearchResults` and
  `openAtLocation`.
- References and READMEs updated: `references/external-drives-and-search.md` (release 2, query translation),
  `references/agent-file-sink.md` (backoff, calls per file, version comment), `references/web-screen-and-places.md`,
  `references/web-exports.md`, web/README.md (with the change); CHANGELOG server version (this pass).
- Stale knowledge removed: "reserved facets / did-you-mean fields" in SKILL.md (answered now); the AI-mark paragraph
  of `references/agent-file-sink.md` said the description marks an AI picture (now the tags and the version comment;
  the description holds only what the picture shows); "generation prompt" in the description named as the case of older
  AI pictures in `references/external-drives-and-search.md`; "drive service 3.11" → 3.10. The sink's class docblock
  still says the picture is "marked by its tags and description" (code, left for the next code change).
- Not covered by knowledge, judged fine: the read-memo test fix (5d41fc3) is a test only.

## Trigger questions

| Question | Skill picked |
|---|---|
| "Searching the drive for \"auge\" does not find body-eye.png: how do I make short queries also match English file names?" | `ddd-module-clouddrive-specialist` ("query translation" → `references/external-drives-and-search.md` › Query translation by the host: `CloudDrive.settings.search.queryTranslation.model`) |
| "The drive search never shows did-you-mean, facets or counts of the other places: what does the host need?" | `ddd-module-clouddrive-specialist` ("file search" → Release 2 of the search: drive service 3.10.0+, `placeCounts`, `facets`, `autoCorrect`) |
| "Why does the agent take about a second per generated picture before it answers, and where is the image prompt kept?" | `ddd-module-clouddrive-specialist` ("image sink" → `references/agent-file-sink.md`: scan wait backoff, calls per file, version comment 2000 characters) |
| "The agent's findFiles hits show no widget in our drive canvas host: what must we register?" | `ddd-module-clouddrive-specialist` ("hit widget" → web/README.md › registerCloudDriveCanvases: `FileSearchResults`, ddd-agents 2.25.0+, `fileSearchResults`) |
| "A search hit in a PDF opens at page 1 instead of the matched page: what is needed?" | `ddd-module-clouddrive-specialist` (canvas → `openAtLocation`, `cloudDriveFileCanvasReferenceAt()`, admin-ui 0.22.0+) |
