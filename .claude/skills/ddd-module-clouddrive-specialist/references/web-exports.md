# Web: the exports of the connected drives, the places and the search

What `@mgamadeus/ddd-clouddrive` (root entry), `./pure`, `./agents`, `./canvas` and `./screen` export: the scoped api, the request
builders, the cards source and the payload types first, then connected drives, the places navigator and the search over
every place. How the screen uses them:
[web-screen-and-places.md](web-screen-and-places.md). A host that mounts `CloudDriveScreen` needs none of them
directly; they serve a host that builds its own file manager page, its own picker or tests.

## Root entry (API client)

| Export | What it is |
|---|---|
| `DRIVE_EXTERNAL_SPACE_KIND` | `'externalDrive'`: the kind of a space list item that is a connected drive (PHP `DriveSpace::EXTERNAL_SPACE_KIND`) |
| `defaultExternalApiPrefixOf(apiPrefix)` | where `createCloudDriveApi` expects the external routes when the host names no `externalApiPrefix`: `<apiPrefix>/external` |

## Scoped api, request builders, cards source, payload types

| Export | Entry | What it is |
|---|---|---|
| `createCloudDriveApi({ baseApi, apiPrefixOf, externalApiPrefixOf?, audience? })`, types `CreateScopedCloudDriveApiOptions<TScope>`, `ScopedCloudDriveApi<TScope>` | `.` | one injection for a prefix per scope (`/cloudDrive/locations/{locationId}`); `forScope(scope)` answers the `CloudDriveApi` of a scope, the same object for the same resolved prefixes; the resolved prefix keys the cache, the endpoints are named `…Scoped` (`web/README.md` › Prefix per scope) |
| `buildCloudDriveRequests(apiPrefix, externalApiPrefix?)`, types `CloudDriveRequests` (its answer: one builder per route), `CloudDriveRequest` (`url`, `method`, `body`) | `.` and `./pure` | the requests `createCloudDriveApi` injects, for a host that sends them itself |
| `sendDriveUpload`, `driveUploadIdempotencyKeyOf`, `DRIVE_UPLOAD_ATTEMPTS`, `DRIVE_UPLOAD_BODY_TYPE`, `formatDriveSize`, `parseDriveTime` | `./pure` (and `./screen`) | the upload sender and helpers without React, RTK or admin-ui (`web/README.md` › Without React) |
| `createCloudDriveCardsSource({ …, buildCardOpenLink?, texts?, translate? })`, types `CloudDriveCardTexts` (`pendingScan`, `blocked`, `writtenByThirdParty`, `fileNoLongerReadable`, `fileHasNoContentUrl`), `CloudDriveCardTranslate` (`(text, { context }) => string`) | `./agents` | a card's own link (default the server's `adminLink`), the host's texts and translator (default admin-ui's `translateText`). The store: `useStoreDispatch` (the host's dispatch hook; the source binds itself through `useSourceBinding()`, which ddd-agents calls where it reads cards) or `bindDispatch(store.dispatch)` at start-up; a read waits at most `bindWaitMs` (10 s) for a bound store, then fails (`web/README.md` › DriveFiles cards) |
| `CLOUD_DRIVE_SIGNAL_SOURCES_THAT_OWE_NO_WORK` | `./agents` | `['DRIVE_FILE_CHANGED_BY_PERSON']`: register it with `registerSignalSourcesThatOweNoWork(...)` of `@mgamadeus/ddd-agents/chat` (≥ 0.21.1) or `furtherSignalSourcesThatOweNoWork`, so a drive note is not shown as an unanswered message |
| `DriveNodeOrigin`, `DriveAIImageKind` | `.` (types) | `UPLOAD` \| `AGENT` \| `COPY` \| `IMPORT` \| `MIGRATED` (`DriveNode.origin`, `DriveNodeListItem.origin` / `currentVersionOrigin`, `DriveTrashEntry` the same, `DriveListFilters.origins` sent as `origin`); the AI mark (`DriveNode.aiImageKind`, `DriveNodeListItem.aiImageKind`, `DriveFileCard.aiImageKind`; the drive answers `GENERATED` / `EDITED` only) |
| `DriveExternalUnavailableReason` | `.` (type) | `CONNECTION_EXPIRED`, `CONNECTION_PAUSED`, `CONNECTION_ERROR`, `ROOT_GONE` (refused before the provider was asked), `ACCESS_DENIED_AT_PROVIDER` (403), `PROVIDER_UNAVAILABLE` (502) |
| `DriveSpaceListItem.canEmptyTrash`, `DriveFileCard.parentNodeId` | `.` (fields) | the grant that empties the trash without MANAGE (absent from an older service: read `canManage`); the folder a card's item sits in |

## Canvas registration, the folder card's fallback and styles (`./canvas`)

| Export | What it is |
|---|---|
| `registerCloudDriveCanvases(options?)`, types `RegisterCloudDriveCanvasesOptions`, `CloudDriveRegistrationSelection` (`kinds`, `widgets`, `storeOpener`, `fileSearchResults`) | everything as before without a selection; `api` optional with `folderCanvasBody` (no file canvas then); keeps what the host registered first; answers a `CloudDriveRegistrationReport` (`registered`, `kept`) |
| `registerCloudDriveFolderCanvas()` (`RegisterCloudDriveFolderCanvasOptions`: `api?`, `folderCanvasBody?`, `screenRoute?`, preview loaders), `registerCloudDriveFileCanvas()`, `registerCloudDriveChatWidgets()` (`RegisterCloudDriveChatWidgetsOptions`: `api?`, `screenRoute?`, `renderFolderThumbnailRow?`, `loadFolderFacts?`, `translateFolderCard?`, `widgets?`), `registerCloudDriveStoreOpener({ store? })`, `registerCloudDriveFileSearchResults()` (ddd-agents' `FileSearchResults` widget, `FILE_SEARCH_RESULTS_WIDGET_NAME`; nothing with a ddd-agents before 2.25.0) | the parts alone, same keep rule |
| `cloudDriveFileLocationOf(value)`, `cloudDriveFileCanvasReferenceAt(reference, location)`, `splitCloudDriveFileCanvasReference(reference)`, type `CloudDriveFileLocation` | a search hit's place (`DriveFileCard.openAtLocation`: page, slide, sheet, line) in the file canvas reference (`drive/812/at/page-3`); the body passes it to `FileViewer` `openAt` (admin-ui ≥ 0.22.0) |
| `CLOUD_DRIVE_OPENER_REFERENCE_SOURCES` | `['drive', 'external']`: the reference sources the store opener is registered for besides the store name (third argument of `registerDriveFileCanvasOpener`, ddd-agents ≥ 0.38.2; ignored by an older one) |
| `CLOUD_DRIVE_CANVAS_KIND_NAMES`, type `CloudDriveCanvasKindName` | `['folder', 'file']` (`cloudDriveFolder`, `cloudDriveFile`) |
| type `DriveFolderFactsLoader`, `loadDriveFolderFactsOnce(loader, folder)` | the host's reader of a folder's facts for a `DriveFolder` block without counts; one argument object (`DriveFolderFactsLoaderInput`); read once per folder, agent space and loader, a throw or a wrong shape is `null` |
| type `DriveFolderFactsLoaderInput`, `buildDriveFolderFactsLoaderInput(folder, agentSpaceKey)`, `driveFolderAgentSpaceKeyOf(props, payload, fieldName)` | the loader's argument: the block's `DriveFolderWidgetFields` plus `agentSpaceKey` (the block's agent space under the host's field `widgetSelfHydrationKeyFieldName`, e.g. `locationId`: the prop, else the payload field; `null` without one) and `folderId` (node or item id); a loader of 0.17 that reads only the folder's fields works unchanged |
| `buildDriveFolderCardCountsText(facts, { isOpen, translate, formatSize })`, types `DriveFolderCardTranslate`, `DriveFolderCardTranslateOptions`, `DriveFolderCardCountsOptions`, `DRIVE_FOLDER_CARD_TEXT_CONTEXT` (`drive-folder-card`), `DRIVE_FOLDER_CARD_PART_SEPARATOR` | the card's counts line; every word through `translate` with a key of `i18n-keys.json` (ICU plurals for the counts). Default of the card: the chat's own texts when `AgentsEnvironment.texts` is set (like its launcher), else admin-ui's store; the card's option `translate` (`registerCloudDriveCanvases({ translateFolderCard })`) overrides both |
| `buildDriveFolderCardTranslateOfChatTexts(chatTexts)`, type `DriveFolderCardChatTexts` | the card's translate on the chat's text function (`translate(key, replacements, context)`): the counts as `%count% file` / `%count% folder` with `one` / `other` (English plural when the answer is the bare key), the other texts with `drive-folder-card`; what the card uses by default inside a chat with texts |
| `driveFolderFactsOfDriveNodes(nodes, hasNextPage)`, `driveFolderFactsOfExternalItems(items, hasNextPage)`, `DRIVE_FOLDER_FACTS_LISTED_ENTRIES` (50), `DRIVE_FOLDER_PICTURE_CONTENT_TYPES` | the facts of a first listing page, counted like `DriveFolderConversationWidget::applyFolderContentsOfDriveNodes()` / `…OfExternalItems()` |
| `parseDriveFolderWidgetFacts(value)` | the facts of a block's fields or a loader's answer (`null` without both counts) |
| `./styles.css` | the package's stylesheet (the `DriveFolder` card; `--clouddrive-folder-*` roles, `data-slot` styling API; `web/README.md` › Styles of the chat card) |

## Connected drives in the file manager

| Export | What it is / when to use it |
|---|---|
| `createExternalDriveFileAdapter`, `useExternalDriveFileAdapter(options)` | the file manager adapter of one connected drive (`UseExternalDriveFileAdapterOptions`: `api`, `spaceId`, `initialPath` read before the list is handed out, `onOpenDriveNode` after "Copy to the drive"); `ExternalDriveFileAdapterContext` is what it reads besides the api |
| `EXTERNAL_DRIVE_FILE_CAPABILITIES` | the manager capabilities of a connected drive: no malware scan state (its files count as released), filters only family and created range (what the provider's search applies) |
| `DriveFileTransferCapabilities`, `DriveFileExportTarget`, `DriveFileExportDialogProps` | the contract of a file's "copy to" action beside admin-ui's capabilities: `exports.targets`, each with `key`, `label`, `accepts(file)` and `renderDialog`; the external adapter carries "Copy to the drive" and "Open in the provider" this way |
| `ExternalDriveCopyDialog` | "Copy to the drive": a space of ours the viewer may write, a folder, then one copy per file (`POST …/items/{id}/copyToDrive`); files the file flow rule asks about get one consent question; failures stay listed with the reason |
| `ExternalDriveOpenDialog` | "Open in <provider>": the files as links to the provider (a click opens a new tab; nothing opens by itself) |
| `copyExternalDriveItems()` | the copy loop behind the dialog: one request after the other, a failing file never stops the others, consent asked once for all files that need it, a file is never sent a third time. Types `ExternalDriveCopySource`, `ExternalDriveCopyTarget` (space and folder, `null` = its root), `ExternalDriveCopyConsentRequest`, `ExternalDriveCopy`, `ExternalDriveCopyFailure`, `ExternalDriveCopyOutcome` (`copies`, `failures`) |
| `buildExternalDriveFileActions(triggers, context)` | the manager actions of a connected drive (upload, content and part uploads, download, rename, move, trash); `ExternalDriveFileActionTriggers` are the mutation triggers, `ExternalDriveFileActionContext` the rest, `ExternalDriveSpaceRights` the space's `canWrite` / `canTrash` |
| `externalDriveRefusalOf(action, fact, spaceRights, providerName)` | the reason an `edit`, `trash` or `addInside` is refused: the space's rights first, then the provider's own `canEdit` / `canTrash` of the item; `null` when allowed |
| `externalDrivePurposeOf(options)` | the content purpose of a download request: `DOWNLOAD` where `drivePurposeOf()` answers it, everything else (preview, thumbnail, sanitised image, `disposition: 'inline'`) `INLINE` |
| `ExternalDriveItemFact` | what the writes and copy targets need of a listed item that the views do not carry |

## Mapping and labels

| Export | What it is |
|---|---|
| `isExternalDriveSpace(space)` | a space list item that is a connected drive (kind and `external` facts) |
| `mergeDriveSpaceItems()` | our spaces and the connected drives as one list, ours first, a space named by both lists kept once |
| `driveAreaRefsOf(spaces, externalGroupLabel, externalGroupAfter?)` | the picker's area references with the connected drives as one group (`EXTERNAL_DRIVE_GROUP_LABEL`, "Connected drives") placed after the named groups |
| `externalDriveAreaViewOf(space)` | a connected drive's space list item as the manager's area view |
| `externalDriveFolderViewsOf(items, rootNodeId)` | the folders of a connected drive for the tree: the root left out, its children at `null` |
| `externalDriveConnectionLabelOf(external)` | the connection's name with the account label (`Name · account`), once when both are equal |
| `externalDriveProviderNameOf(provider)`, `ExternalDriveProviderIcon` | the provider's product name (never translated; an unknown code reads as itself) and its icon |
| `externalDriveNativeTypeNameOf(kind)`, `isNativeExternalDocument(kind)`, `hasExternalDocumentView(kind)` | the provider's name of a native document type; whether an item is a native document (Doc, Sheet, Slides, other: no bytes of its own); whether the server can show and copy it (not `GOOGLE_OTHER`, not a folder) |
| `externalDriveSpaceRightsOf(external)`, `externalDriveReadOnlyNoticeOf(external)` | `{ canWrite, canTrash }` the screen offers by the reported level (a place set to read only: none); the read-only notice, naming the owner's choice for such a place (`isPlaceReadOnly`) |
| `ExternalDriveRights`, `externalDriveRightsOf(external)` | `READ`, `WRITE` or `WRITE_AND_TRASH` from the space facts, never above the reported `level`; `EXTERNAL_DRIVE_RIGHTS_LABELS` (translate with the context `external-drive-rights`), `EXTERNAL_DRIVE_RIGHTS_TONES` (neutral, info, warning), `EXTERNAL_DRIVE_ACCESS_NOTES` (the drawer's "Your access") |
| `externalDriveStatusNoticeOf(status)` | the notice of a connection that cannot be used, `null` while connected (`GRANT_REVOKED`: the access was revoked at the provider, reconnect) |
| `ExternalDriveFileDetailsContext` | the translated texts `externalDriveFileDetailsOf()` needs for the drawer's origin card and access |
| `safeExternalLinkOf(link)` | the provider link only when it is a plain `https://` address, else `null` |
| `EXTERNAL_DRIVE_CHILDREN_PAGE_SIZE` (200), `EXTERNAL_DRIVE_SEARCH_PAGE_SIZE` (50) | the page sizes of a folder and of a search in a connected drive (the routes' defaults; the provider answers at most 100 hits) |
| `ExternalDriveConnectionHrefBuilder`, `ExternalDriveReconnectHrefBuilder` | the host's link builders (connection page with an optional root; reconnect flow), without the base path |
| `DriveCopyOriginContext` | the translated texts of the copy origin chip and card ([copy-origin.md](copy-origin.md)) |

## Places navigator and overview

| Export | What it is |
|---|---|
| `CloudDriveNavigatorOptions` | `ownSectionLabel`, `connectedSectionLabel` (both translated), `pinnedDisplayGroups`, `displayGroupIcons`, `translate` |
| `CloudDriveNavigatorView` | what `cloudDriveNavigatorOf()` hands the navigator: the areas, the two sections, the groups |
| `CloudDrivePlacesView`, `CloudDriveOwnGroupView`, `CloudDriveConnectionView` | what `cloudDrivePlacesOf()` hands the overview: our spaces by group, each connection with the places the reader sees (none: nothing released yet) |
| `CLOUD_DRIVE_OWN_SECTION_KEY`, `CLOUD_DRIVE_CONNECTED_SECTION_KEY`, `cloudDriveConnectionGroupKeyOf(id)` | the navigator keys: `own`, `connected`, `connection-<agentConnectionId>` |
| `externalDriveConnectionStatusLabelOf(status)`, `externalDriveRootKindLabelOf(rootKind)` | the state label (`null` while connected; `GRANT_REVOKED` reads "Access revoked") and a place's root kind as its second line (translate both) |

## Search over every place

| Export | What it is |
|---|---|
| `CLOUD_DRIVE_SEARCH_SCOPES`, `CLOUD_DRIVE_SEARCH_SCOPE_LABELS` | `all`, `own`, `connected` and their labels (translate them) |
| `CLOUD_DRIVE_OWN_SEARCH_KEY` | the progress key of our spaces (one request for all of them) |
| `CLOUD_DRIVE_AREA_SEARCH_PAGE_SIZE` (50), `CLOUD_DRIVE_CONNECTED_SEARCH_PAGE_SIZE` (10) | the first page of our spaces; the first page per connected drive is short because a provider's fresh hits are slow, "Show more" continues with the provider's cursor |
| `CloudDriveSearchPlan` | what one request asks: our space ids, the usable places, the places not asked with their reason (`cloudDriveSearchPlanOf()`) |
| `CloudDriveSearchHit` | one hit, `{ source: 'own', item }` or `{ source: 'external', item }` |
| `CloudDriveSearchGroupContext` | the texts and links the result groups need (`cloudDriveSearchGroupsOf()`) |
| `CloudDriveAreaSearchContext` | what `createCloudDriveAreaSearchHook(api, contextRef)` reads from the screen on every render (a ref) |
| `CloudDriveFileSearchContext` | what `createCloudDriveFileSearchHook(api, contextRef)` reads from the screen on every render (the spaces); the hook is `FileManagerProps.search.useFileSearch` ([web-screen-and-places.md](web-screen-and-places.md)) |
| `externalDriveHitFolderOf(agentPath)` | the folder line of a connected-drive hit from its agent path (the mount segment dropped) |
| `searchFailureTextOf(error)` | the text of a failed place: the refusal reason of its `reasonCode`, else the server's message, else a generic line |

## Space head, navigator parents, start space, read failures (`./screen`)

| Export | What it is |
|---|---|
| `useCloudDriveAreaHead(options)`, `UseCloudDriveAreaHeadOptions` | the head of the open place as `FileManager areaHead`: the host's texts per group or role, the file count, the switch between sibling spaces under one parent entry, a connected drive's own name and state |
| `CloudDriveSpaceHeadOptions`, `CloudDriveSpaceHeadText` | the host's head texts (`CloudDriveScreenProps.spaceHead`) per group and role; English texts the screen translates, `%parent%` / `%name%` placeholders |
| `cloudDriveHeadTextOf()`, `fillCloudDriveHeadText()`, `cloudDriveHeadTitleOf()`, `cloudDriveSiblingSpacesOf()` | the group's text with the role's fields over it; its placeholders filled; the head's title (`<parent> · <role>` for a space the switch offers); the spaces the switch offers |
| `externalDriveConnectionChipLabelOf()` | the head's chip of a connection that cannot be used (`null` while connected; `GRANT_REVOKED`: "Access revoked") |
| `CloudDriveSpaceSettingsDialog`, `CloudDriveSpaceSettingsOptions` | a space's settings behind the head's gear (`CloudDriveScreenProps.spaceSettings`): its title (editable only for a space of its own) and what it is |
| `cloudDriveParentsOf()`, `orderCloudDriveParents()`, `cloudDriveParentSectionKeyOf()`, `CloudDriveParentView` | a group's spaces under their parent entries (`parentGroupKey`), ordered recent first then by name; the navigator section of such a group |
| `CLOUD_DRIVE_PARENT_VISIBLE_LIMIT`, `CLOUD_DRIVE_MORE_PARENTS_LABEL`, `CLOUD_DRIVE_OWN_AFTER_SECTION_KEY`, `CLOUD_DRIVE_HIDDEN_SPACE_BADGE` | parent entries shown before the "N more" row, that row's text, the section of our groups after a parent group, the badge of a space listed only on request |
| `CLOUD_DRIVE_DEFAULT_DISPLAY_GROUP_ICONS`, `CLOUD_DRIVE_DEFAULT_ROLE_ICONS`, `externalDriveRootIconKindOf()` | the icons of the module's group codes and of the roles under a parent entry (the host's win); the icon kind of a connected drive's root |
| `startDriveSpaceIdOf()`, `DriveStartSpaceOptions`, `withRecentDriveSpace()`, `parseRecentDriveSpaceIds()`, `RECENT_DRIVE_SPACES_LIMIT`, `RECENT_DRIVE_SPACES_STORAGE_ID` | the space the screen opens while the address names none (last used, else the start group, else the first pinned group), and the browser's list of recently opened spaces |
| `ExternalDriveReadReasonCode`, `externalDriveReasonCodeOf()`, `externalDriveListFailureOf()`, `isExternalDrivePlaceReason()`, `isExternalDriveItemGone()` | the reason codes of a connected drive's refused reads, read from a failed request, as the list's failure texts; a code about the place itself (the screen reads the places again, the lock replaces the list); a file the provider no longer has |
| `driveReasonTextOf()` | the text of a left-out entry's reason code, else the server's sentence, else the code |
| `driveRefusalTextOf()`, `withDriveRefusalText()`, `drivePlaceReadOnlyText()` | the text of a refused request by its `reasonCode` (400 `NAME_UNSAFE_CHARACTERS`, 403 `PLACE_READ_ONLY`), null for any other error; the error with that text as `data.error` (status and code kept), any other error as it is |
