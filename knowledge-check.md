# Knowledge check 2.8.0

Version: 2.8.0
Since: v2.7.0

## Changelog entries

- **fix(client): a tile no longer turns into a 503 when the drive has no free slot.** The delivery issue of a preview (E3, `POST /deliveries` without operation key) was never sent again, so a 429 "no free slot" of the drive server's gateway reached the browser as the host's 503 (about one tile in ten of a 20-picture folder). A refusal of the gateway itself (`DriveServiceClient::isGatewayRefusalAnswer()`: 429, 503 `GATEWAY_UNAVAILABLE`) changed nothing on the service: it is now retried and waited for (`service.maxAttempts`, `transientRefusalWaitSecondsInWebRequest`) on every call whose body can be sent again, a POST without operation key included. A 408 or 5xx of such a POST and an iterable upload are still not sent again. — README › retry paragraph (`DriveServiceClient::isGatewayRefusalAnswer()`); `ddd-module-clouddrive-specialist` retry paragraph and the 429 / 408 troubleshooting row; tests `DriveServiceClientTest`
- **feat(web): a grid tile loads the smallest picture that covers it.** `driveFileViewOf()` hands the file manager `tileSources` (the THUMBNAIL and TILE previews with their pixel sizes, `driveTileSourcesOf()`, `DRIVE_PREVIEW_LONG_EDGES`) when both are READY; `@mgamadeus/ddd-admin-ui` with `FileView.tileSources` draws them as `srcset`, so a tile of up to about 320 px at pixel density 1 takes the 320 px thumbnail instead of the 960 px tile. — web/README.md (`tileSources`, `driveTileSourcesOf()`, `DRIVE_PREVIEW_LONG_EDGES`); admin-ui 0.20.0 › files-api.md (srcset)
- test: the host's content route keeps the service's `Cache-Control: private, max-age, immutable` and `ETag` of a preview and answers its 304. — a test only (`tests/Unit/Core/PreviewDeliveryCallClassTest.php`); README names the preview cache headers (`immutable`)
- **fix: a folder of pictures lists without a call context per URL.** `DriveHostUrlsService::applyToListItems()` and `applyToFileCards()` minted every content and preview URL with its own lookup of who it is for (account, audience, on behalf of, acting account), and each lookup built the host's call context (`DriveCallContextProvider::buildCallContext()`): 3 per URL, 542 for a page of 60 pictures with THUMBNAIL, TILE and PREVIEW. A host whose provider reads the account's roles and grants paid that on every children call (about 2.8 s for one folder). The principals are now resolved once per list (3 builds, 5 for the whole children call); the tokens carry the same claims as before. Measured through the host's route with a 5 ms provider: 3.4 s before, 0.16 s after. A host class that overrides `buildContentToken()` (claims added or restricted) keeps every token, of lists too, built by its override (`isContentTokenBuildOverridden()`, by reflection): such a host keeps the old per-URL cost. To get the fast path, move the override to `buildContentTokenWithPrincipals()` (and `buildContentTokenPrincipals()` for who the token is for). — README › Downloads (list tokens; the override path written in this pass); `ddd-module-clouddrive-specialist` troubleshooting row "the children list … is slow"
- **feat: a text file's list item and card carry its first lines.** `DriveNodeListItem::$previewExcerpt` and `DriveFileCard::$previewExcerpt` pass on the excerpt of ddd-clouddrive-server 3.8.0: the first lines of a released text, code, CSV or Markdown file as plain text (at most 8 lines, 600 characters; controls written as `<U+XXXX>`), `previewState` its state, `previewKinds` empty. Foreign text: show it as text, never as markup. The web types carry it (`DriveNodeListItem.previewExcerpt`, `DriveFileCard.previewExcerpt`) and `driveFileViewOf()` hands it to the file manager (`FileView.previewExcerpt` of `@mgamadeus/ddd-admin-ui`; an older one ignores it). Office documents with pictures (the server's renditions on) need nothing here: their `tileUrl` / `previewUrl` come like a PDF's. — README › Previews (`DriveNodeListItem::$previewExcerpt`, `DriveFileCard::$previewExcerpt`); `ddd-module-clouddrive-specialist` Previews row; web/README.md (`FileView.previewExcerpt`)
- Nothing to change, nothing breaks. With ddd-clouddrive-server 3.8.0 the delivery issue of a preview also runs on the server's preview lane. — server 3.8.0 named in this pass (was "the next ddd-clouddrive-server release")
- **A host class that overrides `DriveHostUrlsService::buildContentToken()`** keeps working (every token of a list is still built by its override) but keeps the per-URL cost of the call context: move the override to `buildContentTokenWithPrincipals()` (claims) and `buildContentTokenPrincipals()` (who the token is for) to get the list's fast path. — README › Downloads (this pass); `ddd-module-clouddrive-specialist` troubleshooting row "the children list … is slow"
- **Behaviour change of the file manager's searches:** the admin search routes keep the service's order and no longer rerank content hits with a model call (below); `CloudDrive.settings.search.rerankScreenContentHits: true` restores the old order. — README › search paragraph; references/external-drives-and-search.md › "The screen keeps the service's order"
- **feat: ranked answer fields of the content search** (drive service 3.8 and later; additive, null / false / 0 from an older service). Per hit: `rankClass` (`EXACT_NAME`, `NAME_PREFIX`, `PHRASE`, `ALL_WORDS`, `MEANING`, `SOME_WORDS`, best first), `searchScore`, `nameHighlights` / `passageHighlights` (`DriveTextRanges`, UTF-16 code units; `DriveTextRanges::findWordRanges()`), `pageKind` (`PAGE`, `SLIDE`, `SHEET`), `line`, `isBelowCut`. Per answer: `isQualityCutApplied`, `belowCutCount`, `scope` (`DriveSearchScope`: `FOLDER` with subfolders, `SPACE`, `ALL_SPACES`, `CONNECTED_DRIVE`). Request: `includeBelowCut` (both search DTOs, `DriveSearchRequest`). Documented in the module skill's search reference and the OpenAPI of the admin routes. — references/external-drives-and-search.md › Ranked answer fields (table); README › search paragraph; web/README.md (answer fields)
- **feat: reserved fields** (typed, documented, null in this release): `meaningMatchText`, `furtherMatches` (`DriveSearchPassages`), `facets` (`DriveSearchFacets`), `recognizedFilters` (`DriveSearchRecognizedFilters`), `didYouMean`, `unreadableFileCount`. — references/external-drives-and-search.md › Ranked answer fields › Reserved
- **feat: the file manager's searches keep the service's order.** The admin search routes no longer rerank content hits with a model call (they cost the screen up to 3 s and showed the left-out hits anyway): new setting `CloudDrive.settings.search.rerankScreenContentHits` (default false; true = the old behaviour). The agent's `findFiles` keeps its rerank and `agentMinRerankScore`. — references/external-drives-and-search.md › "The screen keeps the service's order" (`DriveSearchService::rankScreenContentHits()`, `DriveSearchService::SETTING_RERANK_SCREEN_CONTENT_HITS`); README; `config/app/CloudDrive/settings.php`
- **feat(web): "Here" searches names, words and meaning in the open folder.** Words in the file list's search went to `/children` as a name filter; they now go to the content search of the space with the folder and its subfolders (`driveContentSearchArgOf()`, `DriveSearchArg` `inContent`, `inFolderId`, `includeBelowCut`), in the service's ranked order. Without a content index the service answers by name, as before. Types of the new answer fields: `DriveSearchRankClass`, `DriveTextRange`, `DriveSearchScope`. — web/README.md ("Here" search, `driveContentSearchArgOf()`); admin-ui 0.20.0 (the field's name)
- test: `DriveWritesUnderLoadTest` stops the workers of its `php -S` server (PHP_CLI_SERVER_WORKERS) before the parent, also from a shutdown function; they outlived every run before. — a test only

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `DRIVE_PREVIEW_LONG_EDGES` | web/src/screen/index.ts | web/README.md |
| `DriveCrossSpaceSearchGetRequestDto::$includeBelowCut` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveCrossSpaceSearchGetRequestDto.php | left out: *RequestDto |
| `DriveCrossSpaceSearchGetResponseDto::$belowCutCount` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveCrossSpaceSearchGetResponseDto.php | left out: *ResponseDto |
| `DriveCrossSpaceSearchGetResponseDto::$didYouMean` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveCrossSpaceSearchGetResponseDto.php | left out: *ResponseDto |
| `DriveCrossSpaceSearchGetResponseDto::$facets` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveCrossSpaceSearchGetResponseDto.php | left out: *ResponseDto |
| `DriveCrossSpaceSearchGetResponseDto::$isQualityCutApplied` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveCrossSpaceSearchGetResponseDto.php | left out: *ResponseDto |
| `DriveCrossSpaceSearchGetResponseDto::$recognizedFilters` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveCrossSpaceSearchGetResponseDto.php | left out: *ResponseDto |
| `DriveCrossSpaceSearchGetResponseDto::$scope` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveCrossSpaceSearchGetResponseDto.php | left out: *ResponseDto |
| `DriveCrossSpaceSearchGetResponseDto::$unreadableFileCount` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveCrossSpaceSearchGetResponseDto.php | left out: *ResponseDto |
| `DriveFileCard::$previewExcerpt` | src/Domain/CloudDrive/Entities/Content/DriveFileCard.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveNodeListItem::$furtherMatches` | src/Domain/CloudDrive/Entities/Nodes/DriveNodeListItem.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveNodeListItem::$isBelowCut` | src/Domain/CloudDrive/Entities/Nodes/DriveNodeListItem.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveNodeListItem::$line` | src/Domain/CloudDrive/Entities/Nodes/DriveNodeListItem.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveNodeListItem::$meaningMatchText` | src/Domain/CloudDrive/Entities/Nodes/DriveNodeListItem.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveNodeListItem::$nameHighlights` | src/Domain/CloudDrive/Entities/Nodes/DriveNodeListItem.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveNodeListItem::$pageKind` | src/Domain/CloudDrive/Entities/Nodes/DriveNodeListItem.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveNodeListItem::$passageHighlights` | src/Domain/CloudDrive/Entities/Nodes/DriveNodeListItem.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveNodeListItem::$previewExcerpt` | src/Domain/CloudDrive/Entities/Nodes/DriveNodeListItem.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveNodeListItem::$rankClass` | src/Domain/CloudDrive/Entities/Nodes/DriveNodeListItem.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveNodeListItem::$searchScore` | src/Domain/CloudDrive/Entities/Nodes/DriveNodeListItem.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveNodeListItem::PAGE_KIND_PAGE` | src/Domain/CloudDrive/Entities/Nodes/DriveNodeListItem.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveNodeListItem::PAGE_KIND_SHEET` | src/Domain/CloudDrive/Entities/Nodes/DriveNodeListItem.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveNodeListItem::PAGE_KIND_SLIDE` | src/Domain/CloudDrive/Entities/Nodes/DriveNodeListItem.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveNodeListItem::RANK_CLASSES` | src/Domain/CloudDrive/Entities/Nodes/DriveNodeListItem.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveNodeListItem::RANK_CLASS_ALL_WORDS` | src/Domain/CloudDrive/Entities/Nodes/DriveNodeListItem.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveNodeListItem::RANK_CLASS_EXACT_NAME` | src/Domain/CloudDrive/Entities/Nodes/DriveNodeListItem.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveNodeListItem::RANK_CLASS_MEANING` | src/Domain/CloudDrive/Entities/Nodes/DriveNodeListItem.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveNodeListItem::RANK_CLASS_NAME_PREFIX` | src/Domain/CloudDrive/Entities/Nodes/DriveNodeListItem.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveNodeListItem::RANK_CLASS_PHRASE` | src/Domain/CloudDrive/Entities/Nodes/DriveNodeListItem.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveNodeListItem::RANK_CLASS_SOME_WORDS` | src/Domain/CloudDrive/Entities/Nodes/DriveNodeListItem.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveNodesGetResponseDto::$belowCutCount` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveNodesGetResponseDto.php | left out: *ResponseDto |
| `DriveNodesGetResponseDto::$didYouMean` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveNodesGetResponseDto.php | left out: *ResponseDto |
| `DriveNodesGetResponseDto::$facets` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveNodesGetResponseDto.php | left out: *ResponseDto |
| `DriveNodesGetResponseDto::$isQualityCutApplied` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveNodesGetResponseDto.php | left out: *ResponseDto |
| `DriveNodesGetResponseDto::$recognizedFilters` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveNodesGetResponseDto.php | left out: *ResponseDto |
| `DriveNodesGetResponseDto::$scope` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveNodesGetResponseDto.php | left out: *ResponseDto |
| `DriveNodesGetResponseDto::$unreadableFileCount` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveNodesGetResponseDto.php | left out: *ResponseDto |
| `DriveSearchFacetValue` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchFacetValue.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchFacetValues` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchFacetValues.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchFacets` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchFacets.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchGetRequestDto::$includeBelowCut` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveSearchGetRequestDto.php | left out: *RequestDto |
| `DriveSearchPassage` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchPassage.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchPassages` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchPassages.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchRecognizedFilter` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchRecognizedFilter.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchRecognizedFilters` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchRecognizedFilters.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchRequest::$includeBelowCut` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchRequest.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchResult::$belowCutCount` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchResult.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchResult::$didYouMean` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchResult.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchResult::$facets` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchResult.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchResult::$isQualityCutApplied` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchResult.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchResult::$recognizedFilters` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchResult.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchResult::$scope` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchResult.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchResult::$unreadableFileCount` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchResult.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchScope` | src/Domain/CloudDrive/Entities/Nodes/DriveSearchScope.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchService::SETTING_RERANK_SCREEN_CONTENT_HITS` | src/Domain/CloudDrive/Services/DriveSearchService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchService::rankScreenContentHits()` | src/Domain/CloudDrive/Services/DriveSearchService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveTextRange` | src/Domain/CloudDrive/Entities/Nodes/DriveTextRange.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveTextRanges` | src/Domain/CloudDrive/Entities/Nodes/DriveTextRanges.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveTileSource` | web/src/screen/index.ts | web/README.md |
| `driveContentSearchArgOf` | web/src/screen/index.ts | web/README.md |
| `driveTileSourcesOf` | web/src/screen/index.ts | web/README.md |

## Knowledge pass (a fresh session, not the one that built the change)

Checked by a session that did not build the change, over `git diff v2.7.0..HEAD` (135b768), `## Unreleased`, the
module skill and its search reference, README, web/README.md, against `DriveHostUrlsService`, `DriveServiceClient`
(retry path), `DriveSearchService`, the new value objects of `Entities/Nodes/`, the admin search DTOs,
`CloudDriveControllerTrait` and `web/src/screen/driveFileMapping.ts`, and against the server's 3.8.0 answer
(`docs/api.md` 4.15 / 4.16 there).

- **Version:** 2.8.0, a minor: new answer fields, request flag and setting, `previewExcerpt`, the gateway retry, the
  list speedup. Additive on the wire (null / false / 0 from an older service). One behaviour change, named in Host /
  operator in this pass: the admin search routes no longer rerank content hits (`search.rerankScreenContentHits`,
  default false).
- Skills new or updated, their `description` triggers: no new skill. `ddd-module-clouddrive-specialist` (with the
  change: Previews row, search row, retry paragraph, troubleshooting rows for slow lists and gateway refusals). This
  pass: the description now names "ranked content search" and the trigger "slow lists" (1024 characters, strict YAML
  parse OK).
- References and READMEs updated: `references/external-drives-and-search.md` › Ranked answer fields (with the change);
  README (gateway retry, list tokens, previews, search) and web/README.md (`tileSources`, `previewExcerpt`, "Here"
  search) with the change. This pass: README › Downloads names how a host subclass keeps the fast path
  (`DriveHostUrlsService::buildContentTokenWithPrincipals()`; an override of `buildContentToken()` is honoured at the
  old cost).
- Stale knowledge removed: the changelog named "ddd-clouddrive-server (Unreleased)" and "the next ddd-clouddrive-server
  release" → 3.8.0; Host / operator said only "Nothing to change" while a `buildContentToken()` override keeps the
  slow path and the screen's search order changes: both named. Grep of README, web/README, skill and reference for
  "rerankContentHitsWhenDue" on the admin routes, "search file names" and "Unreleased": the admin routes now point to
  `DriveSearchService::rankScreenContentHits()`; nothing stale left.
- Standards (`ddd-standards`): content URLs stay Core's `JWTPayload` purpose tokens (`DriveContentTokensService`, same
  claims as before; only who they are for is resolved once per list); the new switch is a setting
  (`CloudDrive.settings.search.rerankScreenContentHits` in `config/app/CloudDrive/settings.php`), no env variable.
  `previewExcerpt` is documented as foreign text shown as text, never markup. Conventions: new classes have
  `strict_types`, no `private` / `final`; sets are `ObjectSet`s (`DriveTextRanges`, `DriveSearchPassages`,
  `DriveSearchFacetValues`, `DriveSearchRecognizedFilters`), no struct arrays on public surface.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "Grid tiles of the drive sometimes show 503 when a folder of pictures opens" → `ddd-module-clouddrive-specialist`
    (troubleshooting row for 429 / gateway refusals; README › retry; server side: `ddd-module-clouddrive-server-specialist`).
  - "Opening a folder with 60 pictures takes three seconds in our host" → same skill (troubleshooting row "the children
    list … is slow"; `buildContentTokenWithPrincipals()`).
  - "How do I show the search hit's highlighted words / why the search left hits out?" → same skill (search row;
    references/external-drives-and-search.md › Ranked answer fields: `DriveNodeListItem::$nameHighlights`,
    `DriveSearchResult::$belowCutCount`, `includeBelowCut`).
  - "The file manager's search order changed, it used to rerank" → same skill (`search.rerankScreenContentHits`).
  - "Text files in the drive grid should show their first lines" → same skill (Previews row,
    `DriveNodeListItem::$previewExcerpt`; web/README `FileView.previewExcerpt`), with `ddd-admin-ui-specialist` for the tile.
  - "Tiles load the 960 px picture even when small" → web/README (`tileSources`, `driveTileSourcesOf()`) and
    `ddd-admin-ui-specialist` (srcset).
- Review findings (reported, not changed here): none in the client's code. `DriveHostUrlsService::isContentTokenBuildOverridden()`
  reflects per URL on the override path only (cheap); the gateway retry sends a POST without operation key again only
  for 429 / 503 `GATEWAY_UNAVAILABLE`, which the gateway answers before the service reads the call.
- Gates: `vendor/bin/ddd-knowledge-check release` OK (61 new symbols: 45 named, 16 left out by the DTO patterns of
  `knowledge-check.json`); `ddd-server-messages build --check` 0 problems; phpunit 834 tests OK (86 skipped);
  web: typecheck, 318 tests, i18n check OK.
