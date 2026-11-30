# Web: the exports of the connected drives, the places and the search

What `@mgamadeus/ddd-clouddrive` (root entry) and `@mgamadeus/ddd-clouddrive/screen` export for connected drives,
the places navigator and the search over every place. How the screen uses them:
[web-screen-and-places.md](web-screen-and-places.md). A host that mounts `CloudDriveScreen` needs none of them
directly; they serve a host that builds its own file manager page, its own picker or tests.

## Root entry (API client)

| Export | What it is |
|---|---|
| `DRIVE_EXTERNAL_SPACE_KIND` | `'externalDrive'`: the kind of a space list item that is a connected drive (PHP `DriveSpace::EXTERNAL_SPACE_KIND`) |
| `defaultExternalApiPrefixOf(apiPrefix)` | where `createCloudDriveApi` expects the external routes when the host names no `externalApiPrefix`: `<apiPrefix>/external` |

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
| `ExternalDriveRights`, `externalDriveRightsOf(external)` | `READ`, `WRITE` or `WRITE_AND_TRASH` from the space facts; `EXTERNAL_DRIVE_RIGHTS_LABELS` (translate with the context `external-drive-rights`), `EXTERNAL_DRIVE_RIGHTS_TONES` (neutral, info, warning), `EXTERNAL_DRIVE_ACCESS_NOTES` (the drawer's "Your access") |
| `externalDriveStatusNoticeOf(status)` | the notice of a connection that cannot be used, `null` while connected |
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
| `externalDriveConnectionStatusLabelOf(status)`, `externalDriveRootKindLabelOf(rootKind)` | the state label (`null` while connected) and a place's root kind as its second line (translate both) |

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
| `externalDriveHitFolderOf(agentPath)` | the folder line of a connected-drive hit from its agent path (the mount segment dropped) |
| `searchFailureTextOf(error)` | the text of a failed place: the refusal reason of its `reasonCode`, else the server's message, else a generic line |
