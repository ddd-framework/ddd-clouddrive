# Web: the drive screen, its places and the canvas head

The npm package `@mgamadeus/ddd-clouddrive` (same version as the Composer package; `web/README.md` is the manual).
This file covers the places navigator, the search over every place, connected drives in the screen and the file
canvas head. Version floors: `@mgamadeus/ddd-admin-ui` 0.22 (the file search's release 2 fields since 0.22, `FileManagerProps.search` since 0.21; the file manager's paste and folder intake since 0.15; the list's `FileListFailure`, the filters'
`useTypeCounts`, `fileTypeCountsOf`, `fileAreaMarkOf` and `FILE_NAVIGATOR_ROW_CLASS` since 0.13; the file manager's
`navigator`, `renderOverview`,
`renderAreaHeader`, `renderAreaLock`, `areaSearch`, the viewer's `headerContainer`, `hasNoSize`; since 0.10, and the
viewer's `headerVariant` and `eyebrow` since 0.11) and `@mgamadeus/ddd-agents` 0.17 (`useCanvasTitleSlot()` since
0.13, `useCanvasLabel()` since 0.14: the canvas imports it, an older ddd-agents breaks the `./canvas` import; `registerComposedNodeSchemaPart()` since 0.17, the npm floor; the Composer
side needs `mgamadeus/ddd-agents` 0.46.0).

## API client

`createCloudDriveApi({ baseApi, apiPrefix, audience?, externalApiPrefix? })`. With `externalApiPrefix` set (the mount of
`CloudDriveExternalControllerTrait`) the screen lists connected drives (`api.hasExternalDrives`); without it it never
asks them, and a partner never does. Hooks of 0.8:
`useFetchDriveCrossSpaceSearchMutation` (`GET …/search`) and `useFetchExternalDriveSearchMutation` (one connected
drive's search). Types: `DriveExternalConnectionListItem`, `DriveExternalUnavailableReason`, `DriveSearchFilters`,
`DriveCrossSpaceSearchArg`, `DriveCrossSpaceSearchResponse`, `DriveFileCopyOrigin`.

Hooks of 0.11: `useDriveUploadersQuery` (`GET …/spaces/{id}/uploaders`), `useDriveFamilyCountsQuery`
(`GET …/spaces/{id}/familyCounts`, `DriveFamilyCountsArg`, `DriveFamilyCount`, `DriveFamilyCountsResponse`),
`useCopyDriveNodesMutation` (`POST …/spaces/{id}/nodes/copy`, `DriveNodesCopyArg`, `DriveNodeCopyResult` with `items`
and `skippedInside`), `useCreateDriveArchiveMutation` and `useCreateExternalDriveArchiveMutation` (ZIP, `DriveArchive*`
types), `useMoveExternalDriveItemsMutation`, `useTrashExternalDriveItemsMutation`, `useCopyDriveNodesIntoExternalDriveMutation`, `useCopyExternalDriveItemsMutation`
(`DriveExternalItemsBulk*`); `useDriveSpacesQuery({ includeHiddenSpaces })`. `DriveListOrder` has 8 orders (`name`,
`created`, `updated`, `size`, `kind`, `extension`, `status`, `uploader`); `DriveListFilters` adds `families`,
`updatedFrom` / `updatedTo`, `uploadedBy`; `DriveFileFamily` has `CODE` and `AUDIO` (`.json`, `.xml`, `.yaml` are CODE; between TEXT and CODE the extension decides, so `notes.md` sniffed as `text/html` is TEXT). `DriveUploader.isDeletedAccount`: the uploader filter shows such an account as "Deleted account" (web i18n key), a host's own label as sent, never `account:<id>`.
`DriveSpaceListItem` reads `parentGroupKey`, `parentLabel`, `roleKey` (`DriveSpaceRoleKey`), `roleLabel`, `sortRank`.

## `CloudDriveScreen` props for the places

| Prop | Effect |
|---|---|
| `placeNavigator?: CloudDrivePlaceNavigatorOptions` | the places as a navigator (from `md`; below it the grouped picker): an overview while the URL names no space, the open place's head, a locked state for an unreadable place, one search over every place. Options: `ownSectionLabel`, `pinnedDisplayGroups`, `displayGroupIcons`. Without it the screen keeps the grouped picker |
| `buildReconnectHref?: (agentConnectionId) => string` | the host's reconnect flow: "Reconnect" in the banner, the navigator and the lock, shown only to whoever may (`canReconnect`) |
| `connectDriveHref?: string` | the host's page to connect another drive: the navigator's last row and the overview's empty state |
| `includeHiddenSpaces?`, `onIncludeHiddenSpacesChange?` | list the spaces the server hides (test spaces; the server allows it only where `mayListHiddenSpaces()`); with the handler a "Show test spaces" row at the navigator's foot (pass it to superadmins only), hidden spaces dimmed with a badge |
| `spaceHead?: CloudDriveSpaceHeadOptions` | the head of the open space per group and role: eyebrow, who sees it, a sentence, the tile, `switchRoles` between the spaces of one parent (Internal / Shared with partners) |
| `spaceSettings?: CloudDriveSpaceSettingsOptions` | the settings behind the head's gear (`CloudDriveSpaceSettingsDialog`): `saveTitle` for a space of its own (`POST …/spaces/{id}/title`), `titleLockOf` for a bound one |
| `placeNavigator` options of 0.11 | `roleIcons` (`CLOUD_DRIVE_DEFAULT_ROLE_ICONS`), `startDisplayGroup` (the space opened while the address names none and none was used before; the last space used wins, `recentDriveSpaces.ts`), `parentVisibleLimit` (parents before "N more …", default 4) |

```tsx
<CloudDriveScreen
  api={cloudDriveApi}
  placeNavigator={{ pinnedDisplayGroups: ['library'] }}
  buildReconnectHref={(agentConnectionId) => `/connections?connection=${agentConnectionId}&reconnect=1`}
  connectDriveHref="/connections"
/>
```

The reconnect link may use the deep link of ddd-agents' connections panel (`?connection=<id>&reconnect=1`).

## What the places show

- **Overview** (`CloudDriveOverview`): our spaces as cards (pinned, grouped) and the connected drives by connection
  with state, visibility, the reader's rights per place, "Reconnect", the empty and error states.
- **Navigator** (`cloudDriveNavigatorOf()`, pure; `cloudDrivePlacesOf()`): our spaces pinned, flat or in collapsed
  groups; each connection a node with its places and state (also without places;
  `externalDriveConnectionStatusOf()`: CONNECTED ok, EXPIRED / GRANT_REVOKED / PAUSED warning, else error; GRANT_REVOKED
  reads "Access revoked" and offers the reconnect like EXPIRED); "Connect a drive".
- **Banner** of the open place (`ExternalDriveSpaceBanner`): state with `statusSince`, "Reconnect"; "Manage connection"
  only with the prop `buildConnectionHref` and, in the overview, `canManage`.
- **Lock** (`ExternalDrivePlaceLock`): a place that cannot be read (`isExternalDrivePlaceUsable()` false) is not asked
  at all.
- **Search over every place** (`createCloudDriveAreaSearchHook(api, contextRef)`): our spaces in one `GET …/search`,
  each usable connected drive in its own request, at once; each place shows as it answers; a place not searched names
  why and its next step (`externalDriveNotSearchedReasonOf()`). Helpers `cloudDriveSearchPlanOf()`,
  `cloudDriveSearchGroupsOf()`, `driveSearchFiltersOf()`.
- **File search** (`createCloudDriveFileSearchHook(api, contextRef)`, passed as `FileManagerProps.search` of
  admin-ui's `FileSearch`, since 0.21.0, the floor is 0.22.0): one field over names,
  content and meaning, the place as tabs. The host passes the box's other options (`assistantName`, `onAsk`,
  `askLabel`, `showErrorDetails`, … of `FileSearchOptions`) as `CloudDriveScreenProps.fileSearch`; the screen sets the data hook. Only the place of the list is asked: the open folder with its subfolders and
  the open area are one ranked `GET /spaces/{id}/search` (`inContent`, `inFolderId`, `includeBelowCut`; "Show more"
  grows the page), every area of ours one `GET /search`, each connected drive its own request at once (a failing drive
  holds back nothing, its Retry stands at the list and its text is `errorDetail`, behind an admin's "Details"). The
  drives asked on the drives tab come from `connectedDrivesToSearchOf()` (every usable chosen drive, the others with
  their reason). Two or more connected drives answer as independent result sets (`CloudDriveFileSearchPlaceResult.sets`,
  `CloudDriveFileSearchResultSet`, built by `cloudDriveFileSearchResultSetsOf()` from each drive's
  `CloudDriveFileSearchSourceAnswer`): each drive its own hits, count, "Show more" and retry (the next page of that
  drive only); admin-ui 0.24.0+ draws them as sets, an older file manager the merged list as before. Pure mapping in `cloudDriveFileSearch.ts`:
  `driveFileSearchHitOf()` (rank class, `searchScore`, name / passage highlights, page / slide / sheet / line,
  `meaningMatchText` (a translated hit: its `translatedTerm`), `furtherMatches`, `isBelowCut`; the folders of the place
  path from the service's `folderNames`, else from the open space's folder list, `driveFolderNamesOf()`), `externalDriveFileSearchHitOf()`, the requests `driveFileSearchArgOf()`,
  `driveCrossSpaceFileSearchArgOf()`, `externalDriveFileSearchArgOf()` (ours ask `recognizeFilters`, `autoCorrect` (the host's admin route drops it while the query's translation is pending, from 2.12.0),
  `placeCounts`, `facets`, the reader's `timeZone` (`readerTimeZoneOf()`) and the declined filters:
  `driveSearchUnderstandingOf()`; a type or time filter without words lists its files), the answer
  `driveFileSearchAnswerOf()` (the tab's count from the service's `placeCounts` of its own place, else only for a
  complete answer; `belowCutCount` with the quality cut, `didYouMean`, `correctedQuery`, `isMeaningUncertain`,
  `recognizedFilters`, `facets.families` as `familyCounts`, `facets.recentPeriods` as `periodCounts`
  (`DRIVE_SEARCH_PERIODS_BY_FILE_SEARCH_PERIOD`: TODAY → today, LAST_7_DAYS → week, LAST_30_DAYS → month, THIS_YEAR →
  year), `unreadableFiles` as the unreadable split: null hides the counter, chip or line), the other places' counters
  `driveFileSearchOtherPlacesOf()` (`DRIVE_SEARCH_PLACES_BY_SCOPE_KIND`; a lower bound is a counter with `countIsAtLeast`, `50+`) and
  counts the service skipped under load (`skippedStages` PLACE_COUNTS / FACETS, `driveSearchSkipped()`,
  `driveSearchSkippedCounts()`) are never shown — no other-place counters, no type or period counts — and the hook asks
  them once more quietly (`driveFileSearchCountsArgOf()`: the same search, one hit) and lays them over the list's answer
  (`driveFileSearchCountsOverlayOf()`); `literalQuery` on the request ("Search for X instead") sends `literalQuery`
  without `recognizeFilters` / `autoCorrect`; a filter without words is asked in every place, connected drives
  included (`query=`); each hit carries `translatedTerm` and `meaningSimilarity`, each answer `originalQueryHadNoHits`,
  `orderedBy` and the similarities; a failure's text goes to `errorDetail` (never the screen's text), an unusable
  drive's reason stays `note`; and
  `sortCloudDriveFileSearchHits()` (best first = the service's order; changed, name, size over the loaded hits; weaker
  hits last). An answer with `queryTranslationPending` is asked again with `translateQuery: true`
  (`queryTranslationRequeryOf()`, `CloudDriveTranslationRequery`): after the host's `queryTranslationRestMilliseconds`
  (the host asked no model yet; `CLOUD_DRIVE_TRANSLATION_REST_DEFAULT_MS` 1200 when a host names none), else after
  `CLOUD_DRIVE_TRANSLATION_REQUERY_DELAY_MS` (1500, the model answers after the flagged request), at most
  `CLOUD_DRIVE_TRANSLATION_MAX_REQUERIES` (2) per request; each answer replaces the list, translated hits included.
  The flag goes only when the request is unchanged after the wait (`translationRequeryArgOf()`; a newer request
  cancels the timer), so a prefix the typing passed through never reaches the host's model. The first request of a
  query never carries it.
  The raw answers `DriveNodesResponse` and `DriveCrossSpaceSearchResponse` carry `skippedStages` and `searchTimings`
  from 2.13.0 (types only: the screen shows neither; an admin screen or a measurement reads them), and `orderedBy`
  from 2.13.1 (`MODIFIED`: a search without words, newest change first), and
  `bestMeaningSimilarity` / `meaningSimilarityAtRank5` from 2.14.0 with `meaningSimilarity` on each hit
  (`DriveNodeListItem`; the raw cosine similarity of the meaning search, drive service 3.15.0; for tuning, never drawn).
  From 2.15.0 the file search hook passes `orderedBy`, `originalQueryHadNoHits`, the similarities and each hit's
  `translatedTerm` on to the file manager: admin-ui 0.22.0 draws "Showing results for X · Search for Y instead",
  "Newest first" and "via translation: …" from them.
  From 2.16.0 the raw answers also type `meaningPendingFileCount` (hits whose meaning vectors a backlog still owes)
  and each hit's `isMeaningPending`, and `skippedStages` may hold `CONTENT` (the content index did not answer, names
  only); types only: the hook does not map them, a host screen may show "N files are still being read".
  From 2.17.0 the raw answers also type `contentIndexPendingFileCount` (files of the searched places whose index work,
  words or meaning, is still owed; drive service 3.15.3) and `contentWordsPendingFileCount` (of them, the files whose
  words are not indexed yet); types only, a host screen may say "N files are still being indexed".
  The request builders `search`, `crossSpaceSearch` and `externalSearch` take the type filter as `families` from
  2.14.0 (`DriveSearchFilters.families`, `DriveExternalSearchArg.families`); `kinds` stays.
  Helpers `driveTextRangesOf()`, `driveSpaceNameOf()`, `CLOUD_DRIVE_FILE_SEARCH_PAGE_SIZE`. The shapes
  (`CloudDriveFileSearchRequest`, `CloudDriveFileSearchHit`, `CloudDriveFileSearchPassage`,
  `CloudDriveFileSearchTextRange`, `CloudDriveFileSearchRecognizedFilter`, `CloudDriveFileSearchPlaceResult`,
  `CloudDriveFileSearchState`, `CloudDriveFileSearchPlace`, `CloudDriveFileSearchContext`) mirror the manager's
  `FileSearch*` contract structurally.
- **Details drawer** of a connected-drive file (`externalDriveFileDetailsOf()`): origin, the reader's access, the agent
  path. A native document (Google Doc, Sheet, Slides) has no size: `externalDriveFileViewOf()` sets `hasNoSize`.
- **Copy origin** of our files: `driveCopyOriginViewOf()`, `driveCopyChipLabelOf()` ([copy-origin.md](copy-origin.md)).
- **AI description** of a picture (2.22.0): the node answer's `aiDescription` (PHP `DriveNodeAiDescription` on
  `DriveNodeGetResponseDto::$aiDescription` and `DriveNodeDetails::$aiDescription`, read by
  `DriveNodesService::hydrateNodeDetails()`, from drive service 3.17.0: text, `generatedAt`, `model`,
  `isAiGenerated`, `languageCode`) becomes the drawer's `aiDescription` (`driveAiDescriptionViewOf()`,
  `CloudDriveFileAiDescriptionView`, `CloudDriveFileDetailView`); admin-ui 0.25.0 shows it as the plain-text block
  "Description (AI)", an older file manager ignores it. Search hits carry `matchedPart` (`PASSAGE` / `DESCRIPTION`), so
  admin-ui 0.25.0 shows a description match in full in the preview.
- **Parents and roles:** a group whose spaces name a parent (`parentGroupKey`) gets its own section with one collapsed
  node per parent, its spaces named by their role; the parent is the first crumb (`cloudDriveParentsOf()`,
  `orderCloudDriveParents()`: recently opened first). The groups after it follow without a heading.
- **Offered spaces:** a space the host offers before it exists (`offeredSpaces` of the list) is a navigator entry with
  the area key `offer:<key>` (`DRIVE_SPACE_OFFER_AREA_KEY_PREFIX`, `driveSpaceItemsWithOffers()`,
  `driveSpaceAreaKeyOf()`); its first selection calls `useOpenDriveSpaceOfferMutation` (`POST …/spaceOffers/{offerKey}/open`,
  creates it) and then shows the real space. `useDriveSpaceOfferOfUrl` does the same for an address that names an offer
  and a host screen can reuse it (`UseDriveSpaceOfferOfUrlOptions`; pure helpers `driveSpaceItemOfOffer()`,
  `driveSpaceOfferAreaKeyOf()`, `driveSpaceOfferKeyOfAreaKey()`, `driveSpaceOfferUrlActionOf()` answering a
  `DriveSpaceOfferUrlAction`). A failed open shows "The space could not be opened."
- **`parentAreaRoleKeys`** (option of `placeNavigator` and of `CloudDriveNavigatorOptions`): the space of such a role is
  its parent entry's own area: the row opens it, the role's icon follows the name, a chevron shows only when other
  spaces stand under the parent. Needs `@mgamadeus/ddd-admin-ui` 0.13.2 (`FileAreaGroupView.areaKey`).
- **Connected drives per account:** a connection's node is named by its account; a place by its `rootName` with an
  icon of its kind (`DriveExternalRootKind`: `MY_DRIVE`, `SHARED_DRIVE`, `SHARED_FOLDER`, `FOLDER`;
  `externalDriveRootIconKindOf()`), the account as the first crumb. The head of a connected place
  (`useCloudDriveAreaHead`) names the root, its kind, rights or connection state and "Live from … · as of …".

## Lists, ZIP, copy and bulk in the file adapters

- **Orders and filters:** the drive adapter offers every `DriveListOrder` and the filters `types` (with numbers from
  `useTypeCounts` → `familyCounts`; not for connected drives), `updated`, `uploadedBy` (`useUploaders`; no people
  filter in the shared view). In an open folder search and filters read its subtree (`filters.subtree`;
  `driveChildrenArgOf()` / `driveFamilyCountsArgOf()` send `folderNodeId` with `recursive=true`). The list remembers
  view, sort and columns under `storageKey('file-manager', 'cloud-drive')`.
- **ZIP:** both adapters implement `downloadEntries` (`driveArchiveViewOf()`).
- **Trash over every space (`useTrashOverview`, `driveTrash.ts`) and version trash (`trashVersion`):** the adapter's
  `trash.useTrashOverview` reads `useDriveTrashOverviewQuery` (`GET …/trash`: `driveSpaceId` from the area filter, a
  `limit` that grows by "more", `nextCursor`) and maps it with `driveTrashEntryViewOf()` / `driveTrashAreaViewOf()`
  (`screen/driveTrash.ts`) into the state the admin-ui file manager expects for its trash overview; `restoreDriveTrashEntries()` and
  `purgeDriveTrashEntries()` act per entry kind through `DriveTrashEntryTriggers` (files, folders, versions). Purge
  and "Empty trash" are offered with `canManage` or the space item's `canEmptyTrash` (the grant that empties the trash
  without MANAGE; `CloudDriveFileActionContext.canEmptyTrash`). The
  navigator's Trash is always there, also without an open space and in a connected drive (filter "All areas").
  Older versions go to the trash on their own: the file actions offer `trashVersion`, `restoreTrashedVersion` and
  `purgeVersions` (`useTrashDriveVersionMutation`, `useRestoreTrashedDriveVersionMutation`,
  `usePurgeDriveVersionsMutation`) only when all three triggers exist; a version's `canTrash` / `trashRefusal` come
  from `DriveFileVersionListItem::$isTrashable` / `$trashRefusalCode` (`VERSION_IS_CURRENT`, `VERSION_IS_LATEST`,
  `VERSION_IS_PENDING` → latest, `NO_WRITE_RIGHT`, `NODE_LOCKED_BY_TRANSFER`). A service without the version trash
  leaves `isTrashable` null: no action. Needs `@mgamadeus/ddd-admin-ui` 0.14.0.
- **Name question before an upload:** `useCheckDriveUploadNamesMutation` (`POST …/spaces/{id}/uploads/nameCheck`) feeds
  `actions.checkUploadNames`; per conflict the screen asks "New version" (only where the viewer may change the file),
  "Keep both" or "Skip", with "apply to all"; without the trigger a taken name is refused as before.
- **Pasted files and folders** (admin-ui 0.15.0 `FileManager`, no code of this package): ⌘ / Ctrl+V uploads pasted
  files into the open folder; a dropped folder or "Upload folder" recreates its subfolders through `actions.createFolder`
  (`useCreateDriveFolderMutation`) and uploads its files through the normal upload; no new route.
- **Move and trash of several entries:** one bulk call (`moveEntries` / `trashEntries`; connected drives at most
  `EXTERNAL_DRIVE_BULK_LIMIT` 200), answered with what was skipped (`driveEntriesResultOf()`,
  `externalDriveEntriesResultOf()`); `emptyDriveTrashFully()` keeps the skipped nodes of every call.
- **Copy to …:** our spaces `copyEntries` (≤ 500 per call, `targetDriveSpaceId` for another writable space; the
  copy name of a taken name comes from the host's route), `driveCopyEntriesResultOf()`; connected drives ≤ 200 per call
  inside the same drive, `externalDriveCopyResultOf()`.
- **Reasons:** a skipped entry is said by `driveReasonTextOf(reasonCode, reason)` (`screen/driveReasonTexts.ts`) by
  its code only; the server's English sentence is the fallback for an unknown code.
- **Refused requests:** a rename, new folder, upload or "Copy to" refused with 400 and a known `reasonCode`
  (`NAME_UNSAFE_CHARACTERS`: a control, text-direction or invisible character in a new name) shows the code's text,
  in our spaces and in connected drives: both adapters wrap their actions in `withDriveRefusalTexts()`, which puts
  `driveRefusalTextOf()` into the error's `data.error`; a refused row of a bulk copy says the same text by
  `driveReasonTextOf()`. Any other error keeps the server's sentence. The same holds for the 403 `PLACE_READ_ONLY` of
  a write into a place of a connected drive set to read only (`drivePlaceReadOnlyText()`, text key
  "This place is set to read only: …" in the context `drive-reason`).
- **A place set to read only** (ddd-agents 0.38.0; [external-drives-and-search.md](external-drives-and-search.md)):
  the server reports the lowered `level` (`READ`) and `isPlaceReadOnly` in the space facts; the screen offers no write
  above that level (`externalDriveRightsOf()`, `externalDriveSpaceRightsOf()` feed the file manager's `canWrite` and
  the adapter's space rights: upload, new folder, copy into, rename, move and trash are hidden), and the read-only
  notice names the owner's choice (`externalDriveReadOnlyNoticeOf()`). An item marked `isPlaceReadOnly` (a folder that
  is such a place, the items inside one) is refused before any request with the place's text
  (`externalDriveRefusalOf()`). A nested place inside a writable space shows on its rows only: admin-ui's file manager
  has no write flag per folder, so the upload button stays and the request is refused with that text.
- **A connected drive's failed reads:** decided by `reasonCode` (`externalDriveReasonCodeOf()`,
  `externalDriveListFailureOf()` as admin-ui's `FileListFailure`): `PROVIDER_UNAVAILABLE` (try again),
  `FOLDER_NOT_FOUND_AT_PROVIDER` (back to the root), `ACCESS_DENIED_AT_PROVIDER`; `ITEM_NOT_FOUND_AT_PROVIDER` drops
  the file (`isExternalDriveItemGone()`); a code about the place itself (`isExternalDrivePlaceReason()`) reads the places
  again (`onPlaceUnusable`), so the place's lock replaces the list.

## The file canvas head in the pane's title row

`./canvas` portals the file viewer's head (admin-ui `FileViewer` `headerContainer`) into the canvas pane's title row
(ddd-agents `useCanvasTitleSlot()`) once the row is at least `CANVAS_TITLE_ROW_MIN_WIDTH_PX` (640 px; module constant,
not exported) wide; below it the head stays in the viewer, so a phone overlay or a narrow pane never stretches the
close button over a wrapped head. The card head (`headerVariant: 'title'`) takes any measured row
(`titleSlotForRowWidth()`).

The host picks the look with `registerCloudDriveCanvases({ …, fileHeaderVariant })`: `row` (default, the head of
before with labelled buttons) or `title` (admin-ui `FileViewer` card head: large name, facts line, Edit and Download as
icon buttons with a tooltip, ⋯ menu with the version choice). With `title` "Show in the drive" is an icon button with
a tooltip too, so it never wraps. The `title` head also gets an eyebrow above the name, „File · ‹space› › ‹folder›“
(`FileViewer` `eyebrow`, `fileLocationOfDriveNode()`): the space's display name, the parent folder unless it is the
space's root, no eyebrow while the space's name (in a subfolder also the folder's name) is not loaded; the text key
is `File · %location%`. The folder's name is read through the node route the canvas already uses. The file and folder canvases report the node's name to a host frame through ddd-agents
`useCanvasLabel()` (`canvasLabelOfDriveNode()`: only the loaded node of the expected kind), e.g. as the tab title.
`titleSlotForRowWidth()`, `fileLocationOfDriveNode()` and `canvasLabelOfDriveNode()` are internal helpers of
`web/src/canvas/cloudDriveFileCanvas.ts`, not exports.

## The chat widgets `DriveFolder` and `DriveLocation`

`registerCloudDriveCanvases()` registers both renderers once (`registerCloudDriveChatWidgets()` alone). `DriveFolder`
(`showDriveFolder`) is a card that opens the folder canvas (`createDriveFolderConversationWidget({ api, renderThumbnailRow, loadFolderFacts })`, options
`DriveFolderConversationWidgetOptions`; `DriveFolderConversationWidget` is the same without an api). A block with
facts (`parseDriveFolderWidgetPayload()` → `facts`, type `DriveFolderWidgetFacts`, thumbnails
`DriveFolderWidgetThumbnail`) adds a row under the card: up to `MAX_DRIVE_FOLDER_THUMBNAILS` thumbnails (pictures of our
drive through `useDriveFileCardsQuery`, the rest as their file type; a thumbnail that fails to load — the host answered 503 with `Retry-After` while the drive was busy, e.g. during a wave of the agent's pictures — shows its file type and is tried again after 2, 5 and 10 s, then keeps the type: `THUMBNAIL_RETRY_DELAYS_MS`, `thumbnailRetryDelayMsOf()` in `web/src/canvas/thumbnailRetry.ts`, internal, not exports), a `+N` cell (`hiddenDriveFolderEntryCountOf()`,
`+N+` when the folder holds more) and the counts (text keys of context `drive-folder-card`); while its canvas is open
(`useConversationWidgetContext().canvas`, `sameCanvasIdentity`) the card wears a soft accent ring and says "Opened". A
host draws its own row with `renderThumbnailRow` (`DriveFolderThumbnailRowProps`: folder, facts, the thumbnail URLs by
reference). A block without facts (written before 0.16.0) reads them once per folder: the host's `loadFolderFacts`
(`DriveFolderFactsLoader`, cached by `loadDriveFolderFactsOnce()`, a throw kept as `null`, the answer read by
`parseDriveFolderWidgetFacts()`), else the folder's first listing page through `api` (`useDriveChildrenQuery` with
`DRIVE_FOLDER_FACTS_LISTED_ENTRIES`, after `useDriveNodeQuery` when the block names no space; a connected drive's item,
then `useExternalDriveChildrenQuery`; cached by the query cache), counted like the tool (`driveFolderFactsOfDriveNodes()`,
`driveFolderFactsOfExternalItems()`, pictures by `DRIVE_FOLDER_PICTURE_CONTENT_TYPES` and a released version). With
neither, and while they read, it is the bare launcher as before. The card is styled by the package's stylesheet
`@mgamadeus/ddd-clouddrive/styles.css` (CSS module `DriveFolderConversationWidget.module.css`, no Tailwind; roles
`--clouddrive-folder-*` over `--agents-*` over a mix of the text colour); its `data-slot` attributes
(`drive-folder-card` with `data-open`, `drive-folder-details`, `drive-folder-thumbnails`, `drive-folder-thumbnail`,
`drive-folder-more`, `drive-folder-counts`, `drive-folder-glyph`) are the hosts' styling API, the class names are not
(`web/README.md` › Styles of the chat card). A folder of a connected drive (`external/<id>`,
`externalItemIdOfCanvasReference()`) opens in the folder canvas as the compact manager of that drive
(`useExternalDriveFileAdapter`). `registerCloudDriveCanvases({ folderCanvasBody })` puts the host's own body into the
canvas kind `cloudDriveFolder` (the kind, its behaviour and its openers stay the package's; the body reads the reference
with `referenceOfCanvasInstanceId`; no `api` needed then), `renderFolderThumbnailRow` the host's row.

**Only some parts.** `registerCloudDriveCanvases({ kinds?, widgets?, storeOpener?, fileSearchResults? })` (`CloudDriveRegistrationSelection`,
resolved by the internal `resolveCloudDriveRegistrationPlan()`): `kinds` of `CloudDriveCanvasKindName` (`folder`,
`file`; default every kind the options can build: the file canvas needs `api`, the folder canvas `api` or
`folderCanvasBody`; a named kind without it throws), `widgets` `true` / `false` / names, `storeOpener` boolean. The
parts alone: `registerCloudDriveFolderCanvas()` (`RegisterCloudDriveFolderCanvasOptions`),
`registerCloudDriveFileCanvas()`, `registerCloudDriveChatWidgets()` (`RegisterCloudDriveChatWidgetsOptions`),
`registerCloudDriveStoreOpener()`, `registerCloudDriveFileSearchResults()` (ddd-agents' `FileSearchResults` widget of
`findFiles` hits, default on; a hit opens in the file canvas at its page, slide or line through the card's
`openAtLocation`, `splitCloudDriveFileCanvasReference()`). Each asks the registry of ddd-agents first (`canvasBodies[id]`,
`conversationWidgetRegistry.widgets`, `readDriveFileCanvasOpener(store)`): an entry of the host is kept, a widget name
already present skipped (the registry throws on a duplicate), the package's own entries replaced on a second call
(`markRegisteredByPackage()` / `isRegisteredByHost()`, internal). Order: the host's own registrations first, then the
package's call. Every call answers a `CloudDriveRegistrationReport` (`registered`, `kept`: `canvas:<id>`,
`widget:<name>`, `storeOpener:<store>`). The store opener is registered under the store name `clouddrive`
(`CLOUD_DRIVE_STORE_NAME`, the `store` of `DriveFiles` blocks and `CloudDriveAgentDriveStoreService::STORE_NAME`) with
`registerDriveFileCanvasOpener(store, opener, { referenceSources })` of ddd-agents: keyed by the store name, and with
ddd-agents ≥ 0.38.2 also by the reference sources `CLOUD_DRIVE_OPENER_REFERENCE_SOURCES` (`drive`, `external`), so
the files of the owner's own message (`drive/812`, `external/412`) find it; an older ddd-agents ignores the third
argument and keys by the store name only. `DriveLocation` (`showDriveLocation` only: `IS_WRITTEN_BY_TOOLS_ONLY`, the model's own block is
removed, also as a `Widget` node of a `ComposedView`) is one row with "Open" (`DriveLocationConversationWidget.tsx`,
parser `parseDriveLocationWidgetPayload()`, link rule `driveLocationLinkOf()`): the block's `adminLink` is a browser
path with the host's base path (the template is written that way) and goes out as a plain anchor (ddd-agents
`AgentsLink`, the host's `onNavigate`) — through admin-ui's router link (`useLinkComponent()`, e.g. Next `Link` with a
`basePath`) it would get the base path twice. Without `adminLink`, and always for a search (the template has no
search placeholder), the link is `buildDriveScreenHref({ space, path, search }, screenRoute)` through the router link,
with the folder's whole path (`folderPath`; `node` only without a usable path), never `file` (a folder in `file` opens
the file drawer "not found"); `search` is the file list's `q`. Every template fill leaves `{nodeId}` empty for a folder
(`DriveHostUrlsService::fillAdminLinkTemplate()`, one rule for tools, cards and node details). An `adminLink` with a control character is dropped by the parser (a browser strips tab,
line feed and carriage return into another origin). `screenRoute: null` and a search: no
"Open", the search shows as text. Every link passes ddd-agents' `safeDriveFileOpenLink()`. A block without a positive
`driveSpaceId`, or with a `driveNodeId` that is no positive id, draws nothing. Exports of `./canvas`:
`createDriveLocationConversationWidget` (options `DriveLocationConversationWidgetOptions`; `api` optional: without it the
row names the block's title or folder, else "Drive"), `parseDriveLocationWidgetPayload`
(type `DriveLocationWidgetFields`), `driveLocationLinkOf`, `DRIVE_LOCATION_WIDGET_NAME`, `CLOUD_DRIVE_CHAT_WIDGET_NAMES`
(type `CloudDriveChatWidgetName`).

The screen's `?node=<id>` deep link (`web/src/screen/driveDeepLink.ts`, internal) writes space, folder and `node`
removed in one write; the screen keeps its skeleton until the node is resolved AND the address no longer names it (the
router's write lands a tick later; a manager drawn in between would start in the space's root), and the start-space
effect writes nothing meanwhile. A node whose space is not among the reader's spaces drops the link.

## Every export

The connected-drive, navigator and search exports one by one (types, constants, builders, helpers):
[web-exports.md](web-exports.md).

## Host wiring checklist

1. `createCloudDriveApi({ …, externalApiPrefix })` once the external controller is mounted.
2. `placeNavigator`, `buildReconnectHref`, `connectDriveHref` on the screen.
3. The texts are keys of admin-ui's translation store (`i18n-keys.json` of the package; the chat card `DriveFolder`
   asks its counts through the chat's `AgentsEnvironment.texts` when set, keys `%count% file` / `%count% folder` with
   `one` / `other`); export them with the host's
   other package keys, and re-run the text export after every update of the package. The manifest is built by
   `web/scripts/build-i18n-manifest.mjs` (`pnpm i18n:manifest`; `pnpm i18n:check` fails on a stale manifest, a key
   without a hint, a hint without a key, a text call it cannot read, and a plural form whose English `text` equals its
   `one` entry's without a line in `web/i18n/english-texts.json`, the per-key English texts of the manifest:
   `%count% files`, `%count% folders`); it reads a `t()` nested in another call's
   `replacements` as a key of its own (since 0.15.0, the reader of admin-ui 0.15.2).
