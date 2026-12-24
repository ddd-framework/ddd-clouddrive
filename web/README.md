# @mgamadeus/ddd-clouddrive

The React frontend of the cloud drive for backends built with [mgamadeus/ddd](https://github.com/ddd-framework/ddd) and
the Composer package `mgamadeus/ddd-clouddrive` (same repository, same version, one tag publishes both).

| Entry | What it holds | Peers |
|---|---|---|
| `@mgamadeus/ddd-clouddrive` | `createCloudDriveApi({ baseApi, apiPrefix, audience?, externalApiPrefix? })` — the drive routes of `CloudDriveControllerTrait` (and, with `externalApiPrefix`, of `CloudDriveExternalControllerTrait`) injected into the host's RTK Query api; `createCloudDriveApi({ baseApi, apiPrefixOf, externalApiPrefixOf?, audience? })` — one injection for a prefix per scope, `forScope(scope)` answers each scope's api ([Prefix per scope](#prefix-per-scope)) — and the payload types | `@mgamadeus/ddd-admin-ui` |
| `@mgamadeus/ddd-clouddrive/screen` | `CloudDriveScreen` (the file manager of `@mgamadeus/ddd-admin-ui/files` bound to the drive: spaces, folders, upload, versions, trash, activity, accesses, URL state, path bar), `CloudDriveSpacePicker`, `useCloudDriveFileAdapter`, the file actions and the mapping helpers | `@mgamadeus/ddd-admin-ui` ≥ 0.22.0, `react`, `lucide-react` ≥ 1.57.0 |
| `@mgamadeus/ddd-clouddrive/agents` | `createCloudDriveCardsSource({ baseApi, apiPrefix, screenRoute?, buildDriveScreenHref?, buildCardOpenLink?, texts?, translate? })` — the store behind the `DriveFiles` cards of `@mgamadeus/ddd-agents` — and `buildDriveScreenHref()` | `@mgamadeus/ddd-agents` (optional) |
| `@mgamadeus/ddd-clouddrive/canvas` | `registerCloudDriveCanvases({ api?, screenRoute?, fileHeaderVariant?, folderCanvasBody?, renderFolderThumbnailRow?, loadFolderFacts?, translateFolderCard?, kinds?, widgets?, storeOpener?, loadPdfJs?, loadCodeHighlighter?, renderMarkdown? })` (or the parts alone: `registerCloudDriveFolderCanvas`, `registerCloudDriveFileCanvas`, `registerCloudDriveChatWidgets`, `registerCloudDriveStoreOpener`) — a file of a `DriveFiles` block opens in the canvas beside the agent chat (the file viewer of `@mgamadeus/ddd-admin-ui/files`, a text file can be edited there), a folder as a compact file manager; the `DriveFolder` block of `showDriveFolder` and the `DriveLocation` block of `showDriveLocation` | `@mgamadeus/ddd-agents` ≥ 0.17.0, `@mgamadeus/ddd-admin-ui` ≥ 0.22.0, `react`, `lucide-react` ≥ 1.57.0 |
| `@mgamadeus/ddd-clouddrive/styles.css` | the package's own stylesheet (the `DriveFolder` card; plain CSS, no Tailwind): import it once in the chat app | none |
| `@mgamadeus/ddd-clouddrive/pure` | the request builders of every route (`buildCloudDriveRequests(apiPrefix, externalApiPrefix?)`, `defaultExternalApiPrefixOf`, type `CloudDriveRequest`), the upload sender (`sendDriveUpload`, `driveUploadIdempotencyKeyOf`, `DRIVE_UPLOAD_ATTEMPTS`, `DRIVE_UPLOAD_BODY_TYPE`, types `DriveUploadSender`, `DriveUploadProgress`, `DriveUploadIdentity`), `formatDriveSize`, `parseDriveTime` and the payload types — for a host that sends the requests itself ([Without React](#without-react-pure)) | none (no React, no RTK, no `@mgamadeus/ddd-admin-ui`) |

## Drive screen

```tsx
import { createCloudDriveApi } from '@mgamadeus/ddd-clouddrive';
import { CloudDriveScreen } from '@mgamadeus/ddd-clouddrive/screen';
import { useNextDrawerUrlAdapter, useNextUrlStateAdapter } from '@mgamadeus/ddd-admin-ui/next';

export const cloudDriveApi = createCloudDriveApi({ baseApi: adminApi, apiPrefix: '/api/admin/common/cloudDrive' });

<CloudDriveScreen
  api={cloudDriveApi}
  urlStateAdapter={useNextUrlStateAdapter({ listId: 'drive' })}
  drawerUrlAdapter={useNextDrawerUrlAdapter()}
  loadPdfJs={loadPdfJs}
  loadCodeHighlighter={loadCodeHighlighter}
  renderMarkdown={source => <MarkdownPreview source={source} untrusted />}
/>
```

- The screen's state lives in the URL (`CLOUD_DRIVE_URL_KEYS`: `space`, `path`, `file`, `fileTab`, `tab`, `view`, `q`,
  filters, `sort`; `?node=<id>` opens a node by id: a folder as the open folder, a file in its folder with the details
  drawer; the screen shows its skeleton until the node is read and the address carries the written place, and drops
  the link when the node's space is not among the reader's spaces).
- Uploads, previews and downloads go through the backend only (`PUT …/uploads/{id}/content|parts/{n}`, content URLs
  with a signed token of the host): no URL or token of the drive service or its object store reaches the browser and
  no bucket needs a CORS rule. Text and
  PDF previews fetch the content URL (same origin as the API, or the host's absolute `transfer.contentUrlPrefix`;
  no credentials needed). PDF needs the host's `loadPdfJs`; source files are coloured by `loadCodeHighlighter`
  (`() => import('highlight.js/lib/common').then(module => codeHighlighterFromHighlightJs(module.default))`, read as
  tokens and drawn as text); a Markdown file shows "Preview" and "Source" with `renderMarkdown` (`MarkdownPreview
  untrusted` of `@mgamadeus/ddd-admin-ui/markdown`: no raw HTML, no pictures loaded) and its source alone without it.
  Pictures zoom, MP4 / WebM / MP3 … play in the browser's player. All three loaders are optional.
- The drawer's AI description of a picture (from 2.22.0, drive service 3.17.0, admin-ui 0.25.0): the node answer's
  `aiDescription` (`DriveNodeAiDescription`: `text`, `generatedAt`, `model`, `isAiGenerated`, `languageCode`) becomes
  the file detail's `aiDescription` (`driveAiDescriptionViewOf()`, `CloudDriveFileAiDescriptionView`,
  `CloudDriveFileDetailView`), shown as the plain-text block "Description (AI)" with its AI mark and date. Model output:
  never rendered as HTML or markdown. Absent with an older drive service, for a picture without caption and for every
  other file; an older file manager ignores the field.
- Pasted files and whole folders (since 0.14.1, admin-ui's `FileManager` ≥ 0.15.0): ⌘ / Ctrl+V in the screen uploads
  the pasted files into the open folder; a dropped folder and "Upload folder" bring its subfolders along. Folders are
  created with the adapter's `createFolder` (`useCreateDriveFolderMutation`), files through the normal upload; no new
  route. Folders are refused in a link tab, in a filtered list and beyond `maxFolderDepth`.
- A content search (a drive service with its content index): the search shows a hit's passage as its snippet
  (`p. 3: …` when the page is known, `contentSnippetOf()`), the hit carries `passage`, `page` and `matchedBy`
  (`DriveNodeMatchedBy`), from drive service 3.8 also `rankClass` (`DriveSearchRankClass`), `searchScore`,
  `nameHighlights` / `passageHighlights` (`DriveTextRange`, UTF-16 units; `start`, `length` and a further match's
  `passage` are required in the generated types since 2.15.0), `pageKind`, `line`, `isBelowCut`; the
  answer `isQualityCutApplied`, `belowCutCount` and `scope` (`DriveSearchScope`).
- Words in the file list's search ("Here") search names, words and meaning of the files in the open folder and every
  folder below it: `driveContentSearchArgOf()` builds `GET /spaces/{id}/search?inContent=true&inFolderId=…` (the
  space's root: the whole space), ranked by the service, paged by continuation; filters without words keep listing
  `/children`.
- The file search (`FileManagerProps.search` of `@mgamadeus/ddd-admin-ui`, since 0.21.0; the peer floor is 0.22.0): the screen passes
  `createCloudDriveFileSearchHook(api, contextRef)` as `search`; one field over names, content and meaning, the place
  as tabs (this folder with subfolders, the area, every area, each connected drive), one list best first; from 2.21.0
  two or more connected drives on the drives tab answer one result set each (own hits, count, "Show more", retry;
  `CloudDriveFileSearchPlaceResult.sets`), drawn as sets by admin-ui 0.24.0+, as the merged list by an older one. From drive
  service 3.9 a hit also carries `isReadByOcr` (a scanned page read by OCR; null when not known, e.g. past the service's
  passage limit, so only false means "no scan"; typed, the file search draws no mark for it yet), `meaningMatchText` (the matched part of a picture's machine caption) and the answer `unreadableFileCount`.
  From 2.15.0 the hook also passes `orderedBy`, `originalQueryHadNoHits` and each hit's `translatedTerm` (admin-ui
  0.22.0 draws "Search for X instead", "Newest first", "via translation"), sends `literalQuery` for "Search for X
  instead", asks counts the service skipped under load once more quietly, asks a filter without words on connected
  drives too, and puts a failure's text into `errorDetail`. Mapping helpers in `cloudDriveFileSearch.ts` (skill
  reference `web-screen-and-places.md`).
  From 2.16.0 (drive service 3.15.2) the raw answers type `meaningPendingFileCount` and a hit's `isMeaningPending`
  (its meaning vectors are still owed by a backlog, so it may rank lower by meaning than it will), and `skippedStages`
  may hold `CONTENT` (the content index did not answer: names only). Types only; the hook does not map them.
  From 2.17.0 (drive service 3.15.3) the raw answers also type `contentIndexPendingFileCount` (files of the searched
  places whose index work, words or meaning, is still owed) and `contentWordsPendingFileCount` (of them, those whose
  words are not indexed yet): a fresh upload not found yet is explained even when it is not a hit. Types only.
  2.21.1 changes nothing here: a hit's `passageOmittedReason` (drive service 3.16.1: why a content hit comes without
  its passage) is not typed yet, and `skippedStages` may hold `PASSAGES` (typed as a string); the screen's search sends
  no `deadlineMilliseconds`.
  From 2.22.0 each hit carries `matchedPart` (`CloudDriveFileSearchHit.matchedPart`: `PASSAGE`, or `DESCRIPTION` for a
  match in the facts: description, tags, a picture's machine caption; null for a name hit), so admin-ui 0.25.0 shows a
  description or caption match in full in the preview instead of two lines; an older file manager ignores it.
- Query translation and typing: the host asks its language model only for a query the typing rested on. The first
  search of a new query goes without `translateQuery`; an answer with `queryTranslationPending` is asked again after the
  host's `queryTranslationRestMilliseconds` (setting `search.queryTranslation.restMilliseconds`, 1200 when the host names
  none) with `translateQuery: true`, only while the query is unchanged, and once more after
  `CLOUD_DRIVE_TRANSLATION_REQUERY_DELAY_MS` for the model's answer; the translated hits then replace the list. A
  known translation applies at once. Nothing to configure on the screen; a host before 2.18.0 ignores the flag and translates
  as before. Update both packages together: a web screen before 2.18.0 never sends `translateQuery`, so with a 2.18.0
  host its typing starts no model call at all. The screen's search hook does this with `queryTranslationRequeryOf()`,
  `translationRequeryArgOf()`, `CLOUD_DRIVE_TRANSLATION_REST_DEFAULT_MS`, `CLOUD_DRIVE_TRANSLATION_MAX_REQUERIES` and
  `CloudDriveTranslationRequery` (internal to the hook, not package exports); a host's own search UI sends
  `translateQuery: true` on `DriveSearchArg` / `DriveCrossSpaceSearchArg` the same way.
- `CloudDriveScreenProps.fileSearch`: the file search box's options besides its data hook (`assistantName` → "Ask Mia",
  `onAsk`, `askLabel`, `showErrorDetails`, … of admin-ui's `FileSearchOptions`); keep the object stable.
- The filters of the file search (admin-ui 0.23.0 or later, `FileSearchOptions.filters`; an older one
  ignores them): the screen turns on the source filter (own drive, each connected drive, all; with connected drives),
  the space filter, "Uploaded by" with "Me" (choices from `createCloudDriveUploadersHook()`: the open space, or the one
  space of the space filter; `uploadersSpaceIdOf()`), the created range and the origin. Only the chosen sources are
  asked, side by side (our spaces in one `GET /search` narrowed to `spaceIds`, each connected drive on its own route);
  one source is one request. The filters go out as `createdFrom`, `createdTo`, `uploadedBy`, `createdByMe`, `origin`
  (`driveFileSearchFilterArgsOf()`; `driveCrossSpaceIdsOf()` narrows, never widens); a connected drive gets the created
  window only (`EXTERNAL_DRIVE_UNSUPPORTED_FILTERS`), and every filter a source did not apply (its `unsupportedFilters`)
  is named above the list (`unappliedFilters`, `driveFileSearchUnappliedFiltersOf()`). A host's `fileSearch.filters`
  wins key by key. Size has no button.
- A newest version above the size limit of the malware check reads as its own state, never the raw reason:
  `driveFileViewOf()` fills the file manager's `newestVersionReasonCode` and `newestVersionScanLimitBytes` from the
  list item's `latestVersionStateReasonCode` / `latestVersionScanLimitBytes`, else from the readable reason
  (`driveNewestVersionReasonOf()`). Pictures with READY previews hand `tileUrl` / `previewUrl` (`DrivePreviewState`)
  on to the file manager, and with READY THUMBNAIL and TILE previews also their sizes as `tileSources`
  (`driveTileSourcesOf()` → `DriveTileSource[]`: pixel sizes from `previewWidth` x `previewHeight` and `DRIVE_PREVIEW_LONG_EDGES`, 320 and
  960), so a grid tile draws `srcset` and a small tile loads the thumbnail (`@mgamadeus/ddd-admin-ui` with
  `FileView.tileSources`). A text file's `previewExcerpt` (its first lines as plain text) goes on as
  `FileView.previewExcerpt` for a monospace tile, never rendered as markup. A file manager that does not read these
  fields yet ignores them.
- A partner mount: `createCloudDriveApi({ baseApi, apiPrefix: <partner prefix>, audience: 'shared' })`.
- Since 0.10 the backend is the client of the drive service: answers name people by principal keys
  (`createdByPrincipalKey`, `authorPrincipalKey`, `onBehalfOfPrincipalKey`, … as `account:<id>` / `system:<job>`)
  beside the names the host fills, and `DriveSpace` carries `spaceKey`, `ownerPrincipalKey` and `changeSeq`. Paths
  of uploads, downloads and the screen's routes are unchanged; a host that read account ids from these answers reads
  the principal keys instead.
- The texts are the keys of `@mgamadeus/ddd-admin-ui`'s translation store (English keys, the host translates).
- Tailwind scans the class names in `dist`: add the package to the host's sources
  (`@source "../node_modules/@mgamadeus/ddd-clouddrive/dist";`) next to `@mgamadeus/ddd-admin-ui`. The screen is
  built on admin-ui's Tailwind blocks, and so are the canvas bodies and the `DriveLocation` row of `./canvas` (keep the
  line for them); the chat card `DriveFolder` is not: its styles are the package's
  stylesheet `@mgamadeus/ddd-clouddrive/styles.css` ([Styles of the chat card](#styles-of-the-chat-card)).

## Prefix per scope

A host whose drive routes sit under a path parameter (`/api/cloudDrive/locations/{locationId}`) keeps one RTK store
for every location: `apiPrefixOf` instead of `apiPrefix` injects the operations once, and `forScope(scope)` answers the
`CloudDriveApi` of one scope.

```tsx
import { createCloudDriveApi } from '@mgamadeus/ddd-clouddrive';

export const locationDriveApi = createCloudDriveApi({
  baseApi: appApi,
  apiPrefixOf: ({ locationId }: { locationId: number }) => `/api/cloudDrive/locations/${locationId}`,
  externalApiPrefixOf: ({ locationId }) => `/api/cloudDrive/locations/${locationId}/external`, // optional
});

<CloudDriveScreen api={locationDriveApi.forScope({ locationId })} {/* … */} />
```

- Every hook of a scope hands the resolved prefixes to the operation with its argument (`{ cloudDriveScope: {
  apiPrefix, externalApiPrefix }, arg }`), so RTK Query keys the cache by the resolved prefix: two locations never share
  an entry, the same location twice shares one.
- `forScope()` answers the same object for the same resolved prefixes (stable hooks across renders); its mutation
  triggers are stable as RTK's are.
- The scoped operations have endpoint names of their own (`…Scoped`): a fixed-prefix api and a scoped api live on one
  host api. The cache tags are shared: a write in one location refetches the mounted drive queries of every location.
- `apiPrefix` keeps working unchanged; `apiPrefix` and `apiPrefixOf` exclude each other. `createCloudDriveCardsSource`
  and `registerCloudDriveCanvases` take an api of one prefix (`forScope(…)` for the canvas).
- Types: `CreateScopedCloudDriveApiOptions<TScope>` (`baseApi`, `apiPrefixOf`, `externalApiPrefixOf?`, `audience?`) is
  the argument, `ScopedCloudDriveApi<TScope>` (`forScope(scope): CloudDriveApi`) the answer.

## Connected drives (a drive of another provider)

Where the backend mounts `CloudDriveExternalControllerTrait` (the drives of AgentConnections, e.g. Google Drive), the
host switches them on with one option and may name its connection settings:

```tsx
export const cloudDriveApi = createCloudDriveApi({
  baseApi: adminApi,
  apiPrefix: '/api/admin/common/cloudDrive',
  externalApiPrefix: '/api/admin/common/cloudDrive/external', // set = connected drives are listed
});

<CloudDriveScreen
  api={cloudDriveApi}
  buildConnectionHref={(agentConnectionId, driveRootId) => `/agent/connections?connection=${agentConnectionId}`}
  {/* … */}
/>
```

- **Client.** The external routes are endpoints of the same api (`useExternalDriveSpacesQuery`, `…SpaceQuery`,
  `…ChildrenQuery`, `…FoldersQuery`, `…SearchQuery`, `…ItemQuery`, content / rendition / upload / move / trash /
  `useCopyExternalDriveItemToDriveMutation`), types `DriveExternalSpaceListItem`, `DriveExternalSpaceFacts`,
  `DriveExternalItem`. Without `externalApiPrefix` the screen never asks them (`api.hasExternalDrives`); a partner
  mount (`audience: 'shared'`) never does.
- **Screen.** Connected drives stand in the space picker in their own group ("Connected drives"): the space's name
  (the stored title: the connection's name, with the root's name when the connection has several roots) and, on a
  second line, what the name leaves out of connection, address and root (`externalDriveSpaceDetailOf`). Such a space
  (`spaceKind === 'externalDrive'`) runs on `useExternalDriveFileAdapter`. Above the
  list `ExternalDriveSpaceBanner` names the connection, the released root (a shared drive or a folder, its path when
  the server names it), who sees the connection, the viewer's rights, a warning while the connection is not
  `CONNECTED`, the root at the provider (a link in a new tab) and, with `buildConnectionHref`, "Manage connection"
  (a path without the host's base path, rendered with the provider's link component; `driveRootId` is passed only
  when the server names an active root row, so the builder must answer for the connection alone too).
- **Adapter** (`createExternalDriveFileAdapter` / `useExternalDriveFileAdapter({ api, spaceId, initialPath?,
  onOpenDriveNode? })`): folders from `/folders` (the list grows as folders are listed; it is read again when a
  listing names folders it lacks), files from `/children` by cursor, a name search from `/search` by continuation,
  download and preview through `/content` and `/rendition` (a native document of the provider previews as PDF).
  `/content` answers `DriveExternalContentResponse` (from 2.20.2): `state` READY with `grant`, or PENDING
  (`reasonCode` `SCAN_PENDING`, `retryAfterSeconds`) while the drive's malware check of the bytes fetched at the first
  open runs; `getDownload` then asks again by itself (`requestExternalDriveContentGrant()`, at most about two minutes),
  shows the loading notice "Being checked – the preview opens by itself" / "… the download starts by itself" and opens
  the preview or starts the download. A blocked file (`CONTENT_INFECTED`, `CONTENT_BLOCKED`, `CONTENT_SCAN_FAILED`)
  shows its reason. Code that calls `useExternalDriveContentMutation` itself checks `state` before it reads `grant`;
  an npm package before 2.20.2 reads a PENDING answer as a missing link, so move it with the Composer package.
  From 2.22.0 the wait also reaches the file manager: `getDownload` calls `FileDownloadOptions.onWaiting` (admin-ui
  0.25.0) at the first PENDING answer and ends it with the answer (`externalContentCheckAnnouncerWithWaiting()`), so the
  drawer's Download stays disabled with a spinner until the download starts. From 2.22.2 the loading notice comes only
  when the file manager does not listen to `onWaiting` (with it, the preview box or the drawer's Download shows the
  line, and the notice would cover the drawer's head). An older file manager sends no `onWaiting`: the notice shows as
  before.
  From 2.22.1 the preview of an Office file or a native document waits the same way: `/rendition` answers
  `DriveRenditionResponse` with `state` PENDING, `reasonCode` `SCAN_PENDING` and `retryAfterSeconds` while the check
  runs (a server before 2.22.1 answered 400, and the preview showed the static "Try again in a moment" line);
  `getDownload` with `PDF_RENDITION` asks again by itself (`requestExternalDriveRendition()`, same pause and limit),
  calls `onWaiting` (admin-ui 0.25.1 shows a spinner and "Being checked – the preview opens by itself" in the preview
  box, an older file manager its loading placeholder) and opens the PDF. A PENDING without `reasonCode` is the
  conversion, polled by the file manager as before. Move the Composer and the npm package together.
  From 2.24.0 the first preview of a large file (above `connectedDriveViewing.deferFetchAboveBytes`, 8 MB) answers at
  once with `state` PENDING, `reasonCode` `FETCH_PENDING` and `retryAfterSeconds` while the server fetches the bytes
  after the response; `getDownload` hands it to the file manager as `pending` like the conversion (no malware-check
  line), and the file manager asks again (admin-ui 0.25.2 shows its waiting box meanwhile). The next answers are
  SCAN_PENDING, the conversion's PENDING or READY.
  Files count as released. No trash view, versions, activity, working copy, links, filters or location lookup.
  Rename and move ask once (`useConfirm()`) and say that the change is made at the provider; delete moves to the
  provider's trash (the screen words the file manager's own confirmation, `externalDriveDeleteConfirmOf`); an upload
  onto an existing name asks "Replace the file?" and completes again with the revision it saw (once: a refusal of
  that second call is shown, the person uploads again). While the drive's malware check of the uploaded bytes runs, the
  completion answers `uploadState` PENDING (`reasonCode` `SCAN_PENDING`, `retryAfterSeconds`; from 2.32.0) and nothing
  is written yet: the adapter sends the same completion again by itself (at most about two minutes, the notice "Being
  checked – the upload finishes by itself", `purpose` `UPLOAD`). Code that calls `useCompleteExternalDriveUploadMutation`
  itself checks `uploadState` before it treats the answer as the written file. A write the space or the provider does not allow is refused
  with a sentence before any request. Every external route counts as a write for a host's write guard, the reads
  included: a refused read shows the file manager's error state.
- **File actions** "Open in <provider>" (a dialog with links the person clicks) and "Copy to the drive" (a writable
  space of ours and a folder, `POST …/items/{id}/copyToDrive`; files the file flow rule wants the owner's yes for
  — `needsOwnerConsent` — are asked about once with the rule's reason and sent again with `hasOwnerConsent`,
  `copyExternalDriveItems`) are copy targets of the file manager
  (`capabilities.exports`): they need `@mgamadeus/ddd-admin-ui` ≥ 0.9.0 in the host; an older file manager ignores
  them. A host's own copy sources and targets (`FileTransfersProvider`) do not apply inside a connected drive.
- **URL state.** `space`, `path` and `file` work as for our spaces; a deep link's `path` is resolved by reading the
  folders along it. `?node=<id>` names a node of our drive only (an item of a connected drive has another id space).

## DriveFiles cards in the agent chat

```ts
import { registerDriveFileCardsSource } from '@mgamadeus/ddd-agents';
import { createCloudDriveCardsSource } from '@mgamadeus/ddd-clouddrive/agents';

export const driveCardsSource = createCloudDriveCardsSource({
  baseApi: adminApi,
  apiPrefix: '/api/admin/common/cloudDrive',
  screenRoute: '/drive', // where the host mounted CloudDriveScreen (the default link of a card without adminLink)
  useStoreDispatch: useAppDispatch, // the host's hook of its store's dispatch
});
registerDriveFileCardsSource(driveCardsSource);
```

The cards need the host's store to read. With `useStoreDispatch` the source binds it itself wherever the agents read
through it (`useSourceBinding`, called by ddd-agents ≥ the release after 2.24.0 in the chat, a canvas and the read-only
view of a conversation). Without the option, bind it where the store is known:
`driveCardsSource.bindDispatch(store.dispatch)` at start-up. A read waits at most `bindWaitMs` (default 10 s,
`CLOUD_DRIVE_CARDS_BIND_WAIT_MS`) for a bound store, then fails with `CLOUD_DRIVE_CARDS_STORE_NOT_BOUND`; an abort of
the read ends the wait. Before, a page that bound no store (a screen without the agent window) left the cards loading
for ever without a request.

The cards are read through `POST {apiPrefix}/cards` under the viewer's rights, with the block's `agentSpaceId`
(`DriveFileCardsArg.agentSpaceId`: a connected drive's file is read under the release to the conversation's space);
open and download use the card's short-lived URLs (read again when they expired) or
`GET {apiPrefix}/nodes/{id}/content`. A connected drive's file (`external/<id>`) carries no content URL: it opens and
downloads through the external content route (`requestExternalDriveContentGrant`, waiting while the scan runs), carries
`placeLabel`, `providerName` and `providerOpenLink` (ddd-agents 3.3.0 shows the place and "Open in Google Drive") and
gets no drive screen link. A card's `adminLink`
(`CloudDrive.settings.adminLinkTemplate` on the server) becomes its link into the drive screen.
`buildDriveScreenHref({ space, path, file, node, search }, route)` writes the screen's URL keys; `search` becomes the
file list's search `q`, which the screen opens from the folder the link names.

A host whose drive screen is not the admin screen the server links to, or that brings its own texts:

```ts
createCloudDriveCardsSource({
  baseApi: appApi,
  apiPrefix: '/api/cloudDrive/locations/9',
  // the card's own link (default: the server's adminLink); null = none, the agents then ask buildDriveScreenHref
  buildCardOpenLink: card => `/locations/9/files?node=${card.reference.replace('drive/', '')}`,
  screenRoute: '/locations/9/files', // or buildDriveScreenHref: card => … | null
  texts: { pendingScan: 'Wird geprüft' }, // pendingScan, blocked, writtenByThirdParty, fileNoLongerReadable, fileHasNoContentUrl
  translate: (text, { context }) => i18n.t(text, { context }), // default: translateText of @mgamadeus/ddd-admin-ui/i18n
});
```

A text in `texts` is used as it is; the others are the package's English texts through `translate` (the state lines,
context `drive-card-state`; the two error texts stay English unless `texts` names them). Without these options the
source behaves as before. Types: `CloudDriveCardTexts` (the five texts, each optional in `texts`), `CloudDriveCardTranslate`
(`(text, { context }) => string`).

## Files and folders in the canvas beside the agent chat

```ts
import { registerCloudDriveCanvases } from '@mgamadeus/ddd-clouddrive/canvas';
import '@mgamadeus/ddd-clouddrive/styles.css'; // the DriveFolder card's styles (or @import it in the app's CSS)

registerCloudDriveCanvases({
  api: cloudDriveApi,          // the createCloudDriveApi(…) of the drive screen
  screenRoute: '/drive',       // "Show in the drive"; null = no link
  fileHeaderVariant: 'title',  // the file viewer's card head; default 'row'
  loadPdfJs,
  loadCodeHighlighter,
  renderMarkdown: source => <MarkdownPreview source={source} untrusted />,
});
```

Call it once, outside React, before the first chat (next to `registerDriveFileCardsSource`). It registers, on
`@mgamadeus/ddd-agents` ≥ 0.17.0 (`registerCanvasKind`, `registerConversationWidgets`, `registerDriveFileCanvasOpener`,
`registerComposedNodeSchemaPart`;
`useCanvasTitleSlot`, `useCanvasLabel`), each part unless the host registered it itself first (see
[Only some parts](#only-some-parts-hosts-with-their-own-routes)):

- **the canvas kind `cloudDriveFile`**: a file of a `DriveFiles` block that has a preview (a picture, a PDF, Markdown,
  source code, text, CSV, video, sound, and an Office document the server renders as PDF) opens beside the chat in
  `FileViewer` of `@mgamadeus/ddd-admin-ui/files` (≥ 0.13.0) — preview, choice of a stored version, download, "Show in
  the drive". Files without a preview keep the tab and the download.
  `fileHeaderVariant` picks the viewer's head: `row` (default; the compact row with labelled buttons) or `title` (the
  card head: large name, facts line, icon buttons with a tooltip, ⋯ menu; "Show in the drive" becomes an icon button
  too). The `title` head carries an eyebrow above the name, "File · ‹space› › ‹folder›" (text key `File · %location%`;
  the folder only when it is not the space's root; none until the space's name, in a subfolder also the folder's
  name, is loaded). The head moves into the canvas pane's title row when there is one (`row` from 640 px, `title` at
  any width).
- **the canvas kind `cloudDriveFolder`**: a folder opens as the compact `FileManager` of admin-ui (no tree, no quota;
  walk into folders with the path bar, open a file in place with a back button, download). Upload, new folder, rename,
  move and trash appear only when the viewer may write in the space (`canWrite` of `GET {apiPrefix}/spaces/{id}`); the
  server checks every action again.
- **the block `DriveFolder`** (written by the tool `showDriveFolder`): a card that opens the folder canvas; a block that
  just arrived opens it by itself. A block with facts (ddd-clouddrive ≥ 0.16.0) adds up to four thumbnails (pictures
  through `POST {apiPrefix}/cards`, else the file type), `+N` and the counts; while its canvas is open the card wears an
  accent ring and says "Opened". A host draws its own row with `renderFolderThumbnailRow`, or renders the card itself
  with `createDriveFolderConversationWidget({ api, renderThumbnailRow, loadFolderFacts, translate })`. A block without
  facts (written before 0.16.0) reads them once per folder: through the host's `loadFolderFacts` (type
  `DriveFolderFactsLoader`: one argument object in, `DriveFolderWidgetFacts` or `null` out; the object,
  `DriveFolderFactsLoaderInput`, is the parsed block (`reference`, `driveNodeId`, `externalItemId`, `driveSpaceId`,
  `title`, `location`, `facts`) plus `agentSpaceKey` — the block's agent space under the field the host declares
  (`AgentsEnvironment.widgetSelfHydrationKeyFieldName`, e.g. `locationId`; a prop of the block, else a field of its
  payload, `driveFolderAgentSpaceKeyOf()`; `null` when it names none) — and `folderId` (the node or item id), so one
  loader serves every location; a loader written for 0.17 that reads only the block's fields works unchanged;
  `loadDriveFolderFactsOnce()` caches it per folder, agent space and loader, a throw is kept as `null`), else through
  `api` — the folder's first listing page
  (`GET {apiPrefix}/spaces/{id}/children`, `DRIVE_FOLDER_FACTS_LISTED_ENTRIES` entries, `includeSystem=false`; the node
  first when the block names no space; for a connected drive its item, then `GET {externalApiPrefix}/spaces/{id}/children`),
  cached per folder by the api's query cache and counted like the tool (`driveFolderFactsOfDriveNodes()`,
  `driveFolderFactsOfExternalItems()`, pictures `DRIVE_FOLDER_PICTURE_CONTENT_TYPES`; `parseDriveFolderWidgetFacts()`
  reads a loader's answer). Without a loader and an api, and while they read, the card is the bare launcher as
  before. A folder of a connected drive (`external/<id>`) opens in that drive's compact manager. The card's words (the
  counts as ICU plurals `{count, plural, one {# file} other {# files}}` and `… {# folder} … {# folders}`, "More than
  %counts%", "Opened"; context `drive-folder-card`) all go through one translation function
  (`buildDriveFolderCardCountsText()`). Default: inside a chat whose `AgentsEnvironment.texts` is set, the chat's own
  text function — the source of the card's launcher part, so a translated chat needs no host step; the chat's shape
  (`translate(key, replacements, context)`, the plural category as context) is met by
  `buildDriveFolderCardTranslateOfChatTexts()` (type `DriveFolderCardChatTexts`): the counts are asked as
  `%count% file` / `%count% folder` with `one` / `other` (a host function that answers the bare key for `other` gets
  the English plural), the other texts with `drive-folder-card`. Without chat texts: admin-ui's translation store. The
  host's `translate` (`registerCloudDriveCanvases({ translateFolderCard })`, type `DriveFolderCardTranslate`, the
  shape of admin-ui's `translateText(text, { context, count, replacements })`: it picks the plural form by `count` and
  answers the finished text) wins over both.
- **a host's own folder body**: `registerCloudDriveCanvases({ …, folderCanvasBody })` puts the host's component into the
  canvas kind `cloudDriveFolder` (the kind, its behaviour and its openers stay the package's): the host registers no
  canvas kind of its own, and needs no `api` for it.
- **the block `DriveLocation`** (written by the tool `showDriveLocation` only; a block the model types is removed by
  the server): one row with the place (the agent's title,
  else the folder's name, else the space's name read through `GET {apiPrefix}/spaces/{id}`), the space and path, the
  search when there is one, and "Open". The link is the block's `adminLink` (`CloudDrive.settings.adminLinkTemplate`, a
  browser path with the app's base path: a plain anchor through ddd-agents' `onNavigate`, never the router link, which
  would add the base path a second time; the server fills a folder's link without `{nodeId}`, so no file drawer
  opens), else the drive screen under `screenRoute` through the router link (`buildDriveScreenHref({ space, path,
  search })` with the folder's whole path, `node` only when the block has no usable path; never `file`).
  An `adminLink` with a control character is dropped by the parser. A search always takes `screenRoute` — the
  template carries no search — and with `screenRoute: null` such a row has no "Open". Both links pass ddd-agents'
  `safeDriveFileOpenLink` (a path of this origin or a URL of it). `parseDriveLocationWidgetPayload()` and
  `driveLocationLinkOf()` are the pure parts (types `DriveLocationWidgetFields`, the parsed block), and
  `createDriveLocationConversationWidget({ api?, screenRoute })` the component (`DriveLocationConversationWidgetOptions`;
  without `api` the row names the block's title or folder, else "Drive");
  `DRIVE_LOCATION_WIDGET_NAME` is `'DriveLocation'`.
- **the package's part of the ComposedView node schema** (`src/composed-node-schema-part.json`, generated by the
  backend's test, bundled into `./canvas`) through `registerComposedNodeSchemaPart()` of ddd-agents: a `Widget` node
  `DriveFolder` inside a `ComposedView` is drawn instead of dropped. `DriveLocation` is in the part too (the readers
  know the type), but as a widget only the tool writes, a `Widget` node of it in the model's text is removed by the
  server. `CLOUD_DRIVE_CHAT_WIDGET_NAMES` lists the registered widgets (type `CloudDriveChatWidgetName`); a test holds it
  equal to the part's `widgetTypes`.
- **the canvas opener of the store `clouddrive`**: decides per `DriveFiles` row — folder → folder canvas, file with a
  preview → file canvas, else none. It is registered with `{ referenceSources: CLOUD_DRIVE_OPENER_REFERENCE_SOURCES }`
  (`drive`, `external`): with `@mgamadeus/ddd-agents` ≥ 0.38.2 the files of the owner's own message (`drive/812`,
  `external/412`) open there too; an older ddd-agents ignores it.

### Only some parts (hosts with their own routes)

Every option of the selection is optional; without them the call registers what it did before.

| Option | Default | Effect |
|---|---|---|
| `kinds` | every canvas the options can build | `['folder']`, `['file']`, `[]`: the canvas kinds (`CloudDriveCanvasKindName`, `CLOUD_DRIVE_CANVAS_KIND_NAMES`). The file canvas needs `api`; the folder canvas `api` or `folderCanvasBody`. Without `api` the file canvas is left out; named in `kinds` without what it needs, the call throws |
| `widgets` | `true` | `false`, or a list of `CloudDriveChatWidgetName` (`['DriveFolder']`) |
| `storeOpener` | `true` | `false`: the rows of `DriveFiles` blocks keep their tab and download (or the host's own opener) |
| `fileSearchResults` | `true` | `false`: ddd-agents' `FileSearchResults` widget (the hits of `findFiles`) is not registered here (the host registers it itself, or shows none) |

**The file search widget comes along.** With ddd-agents ≥ 2.25.0 the call also registers its `FileSearchResults`
widget (`registerFileSearchResultsWidget` of `@mgamadeus/ddd-agents/admin/chat-widgets`; rows of
`@mgamadeus/ddd-admin-ui` ≥ 0.21.0), so a host that shows the drive in the canvas shows `findFiles` hits without a call
of its own (`registerCloudDriveFileSearchResults()` alone; an older ddd-agents registers nothing). A hit opens in the
file canvas at its place: the store opener reads the card's `openAtLocation` into the canvas reference
(`drive/812/at/page-3`, `cloudDriveFileCanvasReferenceAt()` / `splitCloudDriveFileCanvasReference()`, type
`CloudDriveFileLocation`) and the viewer opens a PDF at the page, a presentation at the slide, a text at the line
(`FileViewer` `openAt`, `@mgamadeus/ddd-admin-ui` ≥ 0.22.0; an older viewer and a sheet open at the start).

`api` is optional whenever no part needs it: `registerCloudDriveCanvases({ folderCanvasBody, renderFolderThumbnailRow })`
registers the folder canvas with the host's body, both chat widgets and the store opener, no file canvas. The parts
alone, each with its own options and the same rule: `registerCloudDriveFolderCanvas({ folderCanvasBody } | { api, … })`
(`RegisterCloudDriveFolderCanvasOptions`), `registerCloudDriveFileCanvas({ api, … })`,
`registerCloudDriveChatWidgets({ api?, screenRoute?, renderFolderThumbnailRow?, loadFolderFacts?, translateFolderCard?, widgets? })`
(`RegisterCloudDriveChatWidgetsOptions`; also registers the node schema part), `registerCloudDriveStoreOpener({ store? })`,
`registerCloudDriveFileSearchResults()`.

**Existing registrations are kept, never overwritten or doubled.** Before each part the package asks the registry of
ddd-agents: a canvas body under the id (`canvasBodies[canvasId]`), a widget of the name
(`conversationWidgetRegistry.widgets`), an opener of the store (`readDriveFileCanvasOpener(store)`). One the host
registered is kept; a widget name already present is skipped (the widget registry throws on a duplicate); the
package's own earlier registrations are replaced (a hot reload calls again). So the **order** is: the host registers
its own canvas kinds, widgets and opener FIRST, then calls `registerCloudDriveCanvases` (or the parts). The answer
(`CloudDriveRegistrationReport`) lists `registered` and `kept` (`canvas:<id>`, `widget:<name>`, `storeOpener:<store>`).
A host that registers its own `DriveFolder` after the package still meets the registry's duplicate error: register it
first, or pass `widgets: ['DriveLocation']`.

### Styles of the chat card

The `DriveFolder` card is styled by the package's stylesheet, plain CSS from a CSS module (scoped class names), no
Tailwind: import `@mgamadeus/ddd-clouddrive/styles.css` once (like `@mgamadeus/ddd-agents/styles.css`). Every colour is
a role with a neutral default: the package's `--clouddrive-*` variable, else the chat's `--agents-*` role, else a mix
of the text colour.

| Role | Default | What |
|---|---|---|
| `--clouddrive-folder-card-radius` | `--agents-card-radius`, 16px | corner of the open ring |
| `--clouddrive-folder-card-open-ring` | 35 % of `--agents-fg-cta`, else of the text | the ring while the card's canvas is open |
| `--clouddrive-folder-thumbnail-fill` | `--agents-bg-var`, else 6 % of the text | ground of a thumbnail and of `+N` |
| `--clouddrive-folder-thumbnail-fg` | `--agents-fg-light`, else 65 % of the text | the file type icon and `+N` |
| `--clouddrive-folder-thumbnail-radius` | 6px | corner of a thumbnail |
| `--clouddrive-folder-thumbnail-size` | 40px | edge of a thumbnail |
| `--clouddrive-folder-counts-fg` | `--agents-fg-light`, else 65 % of the text | the counts line |

The `data-slot` attributes are the styling API for more (stable across releases): `drive-folder-card`
(`data-open="true"` while its canvas is open), `drive-folder-details` (the row under the launcher),
`drive-folder-thumbnails`, `drive-folder-thumbnail`, `drive-folder-more` (`+N`), `drive-folder-counts`,
`drive-folder-glyph` (the folder glyph of the launcher). The class names are no API.

Both canvases report the node's name through `useCanvasLabel()` of ddd-agents (once the node is loaded and of the
expected kind), so a host frame can show it, e.g. as the tab title.

**Edit in place.** A text file (Markdown, text, CSV, JSON, YAML, source code; UTF-8, at most 1 MB) gets "Edit" when the
viewer may write in the space and looks at the newest version. Saving writes a new drive version through the upload
routes with `expectedLatestVersionId` = the version the editor loaded: when someone wrote a version meanwhile the
server answers a conflict, nothing is overwritten, and the viewer chooses "Load the newer version" or "Save as a copy"
(a new file beside it, `name (copy).ext`, then `(copy 2)` …). The same actions exist on the adapter of the drive
screen (`saveText`, `saveTextAsCopy` of `createDriveFileManagerActions`).

**The agent learns of it.** The canvas sends the conversation's id with the save (`agentConversationId` of
`POST {apiPrefix}/uploads/{id}/complete`); the server writes the note `DRIVE_FILE_CHANGED_BY_PERSON` into that
conversation when the caller may read it ("version 3 → 4, read it again"). The client never writes the note itself.
The note owes the agent no answer: register it once in the chat app so the chat does not show it as an unanswered
message — `registerSignalSourcesThatOweNoWork(...CLOUD_DRIVE_SIGNAL_SOURCES_THAT_OWE_NO_WORK)` (the constant from
`@mgamadeus/ddd-clouddrive/agents`, the function from `@mgamadeus/ddd-agents/chat` ≥ 0.21.1).

**Office documents.** With Office renditions switched on in the drive service (its `CloudDrive.Server.settings`) the list item and the card carry
`hasPdfRendition`; the viewer asks `GET {apiPrefix}/nodes/{id}/rendition` (`useDriveRenditionMutation`), shows
"is being prepared" while the answer is `PENDING` (asked again every 3 s, at most 3 minutes), the reason on `FAILED`
and the PDF of the grant on `READY`.

A canvas pointer carries the reference only (`cloudDriveFile:reference:drive/812`); the node, its versions and its
content are read through the drive routes under the viewer's rights, every byte through the content route — never an
object-store URL. Markdown is rendered by the host's `renderMarkdown` (pass the untrusted mode), source is coloured
text, an SVG is drawn in an `<img>` from the copy the server sanitised (`hasSanitizedImage`; the adapter hands over
the URL only of an inline `image/svg+xml` grant, and a file without such a copy has no preview); nothing a file
contains is executed. The canvases stay through the conversation
(`pinned`) and come back after a reload. The canvas bodies run inside the host's Redux provider (the api's hooks) and
inside `AdminUiProvider` (links, texts). Without the call nothing changes.

## Without React (`./pure`)

```ts
import { buildCloudDriveRequests, sendDriveUpload } from '@mgamadeus/ddd-clouddrive/pure';

const requests = buildCloudDriveRequests('/api/admin/common/cloudDrive');
const { url, method, body } = requests.reserveUpload({ driveSpaceId: 3, fileName: 'Logo.svg', sizeBytes: file.size });
// … send it with the host's own client, then:
await sendDriveUpload(reservation, file, {
  putContent: (driveBlobId, content, signal) => send(requests.putUploadContent({ driveBlobId, body: content }), signal),
  putPart: (driveBlobId, partNumber, content, signal) => send(requests.putUploadPart({ driveBlobId, partNumber, body: content }), signal),
});
```

The entry imports no package: no React, no RTK, no `@mgamadeus/ddd-admin-ui` (a test and `scripts/check-package.mjs`
hold it so). The requests are the ones `createCloudDriveApi` injects; `.` exports the same `buildCloudDriveRequests`.
`CloudDriveRequests` is the type of its answer (one builder per route), `CloudDriveRequest` one request (`url` with
the query string, `method`, `body`).

## Texts

Every text of the drive screen goes through `@mgamadeus/ddd-admin-ui/i18n` (`t()`, `m()`, `translateText()`). The
package ships its text manifest `@mgamadeus/ddd-clouddrive/i18n-keys.json` (keys, contexts, translator hints, the
files that use them; the format of `@mgamadeus/ddd-admin-ui/i18n-keys.json`): a host's text export merges it next to
admin-ui's. The package ships no translations; the host adds them to its translation store. A plural text is one ICU
key (`{count, plural, one {# file} other {# files}}`, context e.g. `drive-folder-card`): the host translates it with
every plural form of the language (Romanian `one`, `few`, `other`) in the same syntax; `translateText(text, { count })`
picks the form. The chat card `DriveFolder` asks these ICU keys only outside a chat with texts (or through the host's
`translateFolderCard`); inside one it asks the chat's keys `%count% file` / `%count% folder` with the plural category
`one` / `other` (in the manifest as `…__one`, `…__other`; a test holds that every word of the card is a key). A
host's export takes an entry's `text` as the English value: the `other` entries carry the English plural
(`%count% files`, `%count% folders`) from `i18n/english-texts.json` (key => English text), while their keys stay the
singular source text. **The key is the entry's `key`; `text` is only the English value.** An export that builds the
key from `text` (or from `text` plus `context`) creates a wrong key such as `%count% folders__other`, which no call
asks for.

The manifest is built from `src/` by `scripts/build-i18n-manifest.mjs` (`pnpm i18n:manifest`; `pnpm i18n:check`
fails on a stale manifest, a key without a hint, a hint without a key, and a text call it cannot read: a template
literal with a placeholder, a text inside a computed first argument, an options object that does not close), on an
English text of `i18n/english-texts.json` without a usage or with other placeholders than its source text, and on a
plural form (`other`, `few`, …) whose English text equals its `one` entry's without a line in that file (a word that
is the same in both forms is written there with that same text). It skips
comments and reads a call's options with balanced braces, so a `t()` nested in another call's `replacements` is a key
of its own. After an update of the package, re-run the host's text export.

## Development

```bash
pnpm install
pnpm typecheck && pnpm test && pnpm build
test/consumer/run.sh "$(ls ../*.tgz)" npm /tmp/consumer   # after pnpm pack --pack-destination ..
```
