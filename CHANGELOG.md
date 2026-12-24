# Changelog

## 2.32.0 (2026-12-24)

- **fix(agents): an upload into a connected drive waits for the malware scan of a multi-tenant drive service.** The
  completion called K11 without `scanWaitSeconds`, and a multi-tenant service then answers PENDING at once (it scans
  in its queue, ~1 s); the intake retried only a scan that could not run, so nearly every upload was purged and
  refused with "the malware scan did not end within the wait; upload it again in a minute". Now the intake asks K11
  to wait (the service caps one call at 10 s), then reads the blob again (K10, every 0.5 s, no second scan is queued)
  until the verdict or the end of the wait (`DriveImportsService::DEFAULT_SCAN_WAIT_SECONDS`, 20 s):
  `ExternalDriveBlobsService::ingestBlobWaitingForVerdict()`, `ExternalDriveBlobsService::waitForVerdictOfBlob()`,
  `ExternalDriveBlobsService::storeThroughIntakeWaitingForVerdict()` (intervals
  `ExternalDriveBlobsService::VERDICT_WAIT_SECONDS`, `ExternalDriveBlobsService::VERDICT_POLL_MICROSECONDS`,
  `ExternalDriveBlobsService::SCAN_RETRY_MICROSECONDS`). The same wait applies to the agent's copy of a file into a
  connected drive (`ExternalDriveAgentStoreService`, both from another connection and from our drive), which had the
  same fault. `ExternalDriveAdminService::SCAN_RETRY_MICROSECONDS` is deprecated (unused).
- **fix(agents): a person's upload whose scan takes longer than the wait is kept.** Instead of purging it,
  `POST …/external/uploads/{driveBlobId}/complete` answers 200 with the new fields of `DriveExternalItemGetResponseDto`:
  - `uploadState`: `PENDING` (`DriveExternalItemDetails::UPLOAD_STATE_PENDING`) while the scan runs, null otherwise;
  - `reasonCode`: `SCAN_PENDING`;
  - `retryAfterSeconds`: when to send the same completion again (`ExternalDriveContentService::CONTENT_SCAN_RETRY_AFTER_SECONDS`).

  `item`, `path` and `ancestors` then show the target folder (or the file the upload replaces). Nothing reaches the
  provider. The client sends the SAME completion again (same `driveBlobId`, name, `expectedRevision` /
  `replaceExisting`): it reads the upload's state (no second scan is queued), answers PENDING again while the scan
  runs, writes the file once it is released, and answers 400 with the intake's reason (the upload purged) when the
  verdict refuses the bytes. A completion sent once more after the write answers the file as before. Also on
  `DriveExternalItemDetails` (`$uploadState`, `$reasonCode`, `$retryAfterSeconds`).
- **npm:** the file manager's upload into a connected drive sends the completion again while it answers PENDING
  (after `retryAfterSeconds`, at most two minutes, the notice "Being checked – the upload finishes by itself" through
  `announceContentCheck`; the notice's `purpose` is `UPLOAD`, so a host announcer that switches over the purpose handles
  it). `DriveExternalItemResponse` has `uploadState`, `reasonCode`, `retryAfterSeconds`.
- Host step: a client of its own that completes uploads into a connected drive treats `uploadState` PENDING as "being
  checked" and repeats the same completion after `retryAfterSeconds`. A client that does not know the fields reads a
  200 whose `item` is the folder: it must not report the upload as done.
- A copy from our drive into a connected drive by a person (`copyDriveNodesIntoFolder()`) waits the same way and keeps
  refusing a file whose scan has not ended within the wait.

## 2.31.0 (2026-12-22)

- **feat(agents): `app:clouddrive:external:repair-stale-bindings [--connection=<id>] [--dryRun]`** repairs the
  bindings 2.30.0 recognises as stale (`DriveRepairStaleExternalBindings`,
  `ExternalDriveSpacesService::findStaleBindingsOfConnection()`, `ExternalDriveSpacesService::findConnectionIdsWithBindings()`).
  A sync runs only when a connection's roots change, so a connection whose binding names another space kept it, and
  its place stayed missing from the list. The command syncs exactly the connections with a stale binding (binding and
  host mirror rows go, no erase; each root still released gets its own space again); `--dryRun` lists them.
  Host step after a drive service moved to a new database: run it with `--dryRun`, then without.

## 2.30.0 (2026-12-22)

- **fix(agents): a connected drive's binding never works on a space that is not its own (data safety).** A binding
  keeps the drive space's id; after the drive service moved to a new database its ids were given anew, and a binding's
  id named another space (an agent space's own drive). Disconnecting the connection would have erased that space, a
  sync renamed it to the connection's title, and the list of external drives answered 404 for every place. Now a
  space is the binding's only when it is EXTERNAL and carries the key `external:<connectionId>:<rootItemId>`
  (`ExternalDriveSpacesService::isSpaceOfBinding()`, applied when the spaces of bindings are read): anything else is
  treated like an erased space (binding and mirror rows deleted, no erase; a root still released gets its own space
  again; reach checks, the mirror follow, own-drive file reads and copies check the same way,
  `ExternalDriveSpacesService::findBindingOfDriveSpace()`, `ExternalDriveSpacesService::findCheckedBindingOfSpaceId()`). A
  new space whose id a stale binding still holds is bound to its own root. One place that cannot be drawn no longer
  fails the whole list of external drives (logged, left out). The revoke's erase names that key (`DriveOutboxService::enqueueSpaceEraseOfKey()`, body
  `expectedSpaceKey`); ddd-clouddrive-server 3.21.2 refuses a space of another key, an older server ignores the field.
- Host rows outside the mirror that keep drive ids from before a new service database (file changes of
  conversations, outbox entries) are not checked by this release.

## 2.29.0 (2026-12-22)

- **feat(agents): `commitDriveChanges` and `mine` over a changed drive version.** A conflict line now tells the model
  to read the drive's version first (the side file `drive status` names, or the file in the drive): `mine` replaces it, so changes only that version holds are
  lost from the current version (kept in its history). The tool's description says the same. A host that wants a stop
  sets `CloudDrive.settings.agentCommits.holdMineUntilConfirmed` to true
  (`CloudDriveManagementMCPPackage::SETTING_HOLD_MINE_UNTIL_CONFIRMED`, default false): a `mine` resolution is then held
  back, nothing is saved for that path while it is a conflict, and its conflict line asks to read the drive's
  version and for a second call with the path in the new
  argument `confirmMine` (`DriveChangesCommitRequestDto::$confirmMine`).

## 2.28.0 (2026-12-17)

- **feat(agents): a connected-drive file is copied into our drive inside a host write slot (pairs with ddd-agents'
  background `copyFiles` with parallel slices, same Unreleased).** ddd-agents now copies a large `copyFiles` in a
  background job, several slices of files side by side, each slice one `saveDriveFiles()` call in a process of its own.
  Each `external/<id>` source is now copied inside one of the host's write slots
  (`CloudDriveAgentDriveStoreService::copyExternalItemIntoDriveInWriteSlot()`, `CloudDrive.settings.agentFileSink.maxConcurrentWrites`,
  default 4; the slot is given back also after a refusal), so the slices together stay within the drive service's write
  budget; without a slot limit (0, or no cache that holds locks) nothing changes. The per-file flow and the scan are
  unchanged by the slot (the entry below changes the flow and the scan). Where a large copy spends its time: skill
  reference `agent-part.md`, "External drives for the agent". **Hosts:** nothing to change for the slot.

- **feat(scan): the malware scan is asynchronous on every path into the drive, and a copy from a connected drive
  whose provider checks files itself is no longer scanned by the drive (security change).** No write waits for the
  scan any more: the browser upload (the host's route drops a client's `scanWaitSeconds`), the agent's save and copy,
  imports from file sources (`DriveImportsService` waited up to 20 s per file; `DriveImportOptions::$scanWaitSeconds`
  is ignored), copies from a connected drive (they no longer go through the connected drive's intake), the browser
  sink (the logo and design tokens waited up to 45 s) and files of tools (`AgentFileToStore::$scanWaitSeconds` is
  ignored). A file is PENDING (being checked, no content for anyone) until released. A refusal is reported afterwards:
  to the agent conversation that wrote it (as before) and, new, to the host's `DriveRefusedFileListenerInterface`s (tag
  `clouddrive.refused_file_listener`, a `DriveRefusedFile` with the owner to tell). What is no longer scanned and why:
  a copy from a connected drive whose provider adapter declares its own malware check
  (`DriveProviderMalwareScanDeclaringAdapterInterface`; ddd-agents' Google Drive adapter: files up to 100 MB,
  downloaded without `acknowledgeAbuse`, so Google refuses every file it flagged) is released on the provider's
  verdict, default and without a host switch, when the provider's size and the bytes read are within the limit and
  the file is no archive (zip, 7z, rar, tar, gz, …); Google's exports of native documents count as checked. Larger
  files, archives, adapters without a declaration (FAKE, a provider added later) and every other write keep our
  scan; the type policy runs for every file. The drive service decides it again from the bytes and answers D5
  `scanVerdictOrigin` `PROVIDER` / `OWN_SCAN` (`DriveFileVersionState::$scanVerdictOrigin`). Needs the drive service
  release with L2 `providerScanVerdictEnabled` (roll it out first); against an older service nothing is claimed and
  every copy is scanned as before. This changes the earlier rule that a copy from a connected drive into our drive is
  always scanned. A copy of a connected-drive file now costs one provider download, one upload and at most one queued
  scan (the entry above named two uploads, a download from the service and two scans: the flow before this change).
  **Pairing and rollout:** `mgamadeus/ddd-clouddrive-server` 3.21.0 first (it announces the verdict in L2), then this
  release together with `mgamadeus/ddd-agents` 3.4.0. **Hosts:** to tell an owner about a file the scan refused after
  the write, implement `DriveRefusedFileListenerInterface` (autoconfigured by its tag `clouddrive.refused_file_listener`,
  `onFileRefused(DriveRefusedFile)`, at least once: key on the version id); without one, only the writing agent's
  conversation hears of it. A client that sent `scanWaitSeconds` to the host's upload route gets PENDING at once and
  shows "being checked". **Security note:** copies from a connected drive whose provider checks files (Google Drive,
  up to 100 MB, no archive) skip our own scan; an audit finds them by D5 `scanVerdictOrigin` `PROVIDER` (server:
  `stateReasonCode` `PROVIDER_SCANNED`). No setting turns it off; a host that wants our scan for every copy overrides
  `ExternalDriveProviderMalwareScansService::findProviderMalwareScanOfAdapter()` to answer null (an adapter without
  the declaration keeps our scan anyway).

## 2.27.0 (2026-12-17)

- **Release pairing and host steps.** Pairs with **mgamadeus/ddd-agents 3.3.0** (its `showFiles` reads these cards
  before it writes a file widget; its `findFiles` sums the place totals) and **mgamadeus/ddd-ai 4.7.0** (the floor of
  ddd-agents 3.3.0). A host moves them in one update (`composer require mgamadeus/ddd-clouddrive:2.27.0
  mgamadeus/ddd-agents:3.3.0 mgamadeus/ddd-ai:4.7.0 -W`, the npm packages `@mgamadeus/ddd-clouddrive` and
  `@mgamadeus/ddd-agents` to the same versions). With ddd-agents 3.0–3.2 everything works, without the totals and
  without the place line and provider button on the card. Host steps:
  1. **Decision model (from ddd-agents 3.3.0, not this package):** every decision site moves to Jev 1.16; its
     thresholds were fitted on 1.13 and are not re-measured. Stay on 1.13 with `'model' => 'TYPESAFE.JEV_1_13'` in
     `config/app/AI/decisionModel.php`; the fixture commands are in ddd-agents' 3.3.0 entry.
  2. **Widget docs folder (ddd-agents 3.3.0):** the opt-in widgets' docs ship below `dist/files/admin-chat-widgets/`.
  3. **Store port duty:** `CloudDriveAgentDriveStoreService::findFileCards()` and `POST /cards` now answer every
     showable reference, `external/<id>` included, as ddd-agents 3.3.0's `AgentDriveStore::findFileCards()` requires.
     A host that overrides the store's or the route's card read keeps answering both kinds, or `showFiles` names the
     connected drive's files instead of showing them.
  4. **Text keys:** no new key in this package (`web/i18n-keys.json` unchanged, the server messages only changed an
     origin). The new keys of the card (`Open %name% in %provider%`, `Open %name% in its drive`) come with ddd-agents
     3.3.0's manifest.
  No DDL, no setting.

- **fix(cards): file cards of a connected drive's files, with ddd-agents 3.3.0.** `POST /cards` sent every reference to
  the drive service, which answers `drive/<id>` only: a `DriveFiles` card of `external/<id>` files (a connected Google
  Drive) stayed empty ("no file to show") although `showFiles` had reported them as shown. Now
  `CloudDriveControllerTrait::findDriveFileCards()` answers `external/<id>` through
  `ExternalDriveAdminService::findFileCards()`: each item read fresh at the provider and proved inside the released
  roots under the viewer's reach, with name, type, size, date, `DriveFileCard::$placeLabel`,
  `DriveFileCard::$providerName` and the provider's https link `DriveFileCard::$providerOpenLink`
  (`ExternalDriveAdminService::findSafeProviderOpenLink()`); unreadable items are left out like unknown ids. The request
  takes the widget's agent space (`DriveFileCardsRequestDto::$agentSpaceId`): a folder restricted to agent spaces is read
  under the release to the conversation's space (`ExternalDriveSpacesService::requireReachOfSpaceForPersonInAgentSpace()`).
  `CloudDriveAgentDriveStoreService::findFileCards()` answers both kinds too (ddd-agents 3.3.0's `showFiles` checks
  them before it writes a card). Web: the cards source sends `agentSpaceId`, opens a connected drive's file through
  the external content route (waiting while the scan runs) instead of reading its cards again, passes place, provider
  and link through, and gives it no drive screen link (it pointed at a node of the same number). **Hosts:** nothing to
  change; with ddd-agents before 3.3.0 the cards show, without the place line and the "Open in Google Drive" button.

- **feat(search): `findFiles` states the total of a place of ours, with ddd-agents 3.3.0.** The first page of a mount
  asks the drive service for its place counts (`placeCounts=true`, `CloudDriveAgentDriveFileFinderService::buildSearchPlan()`;
  a continued group of spaces asks too, a space's own continued page, the stem candidates and the quick search by name
  do not). The count of the searched place (FOLDER below a folder, else SPACE; ALL_SPACES of a search across spaces)
  becomes `DriveNodeListPage::$totalHitCount` / `DriveNodeListPage::$isTotalHitCountAtLeast` (`DriveSearchService::findPlaceCountOfAnswer()`,
  `AgentDriveServiceCallsService::readSearchPage()`); a grouped search puts the joint count on its first space's page and 0
  on the others (`CloudDriveAgentDriveGroupedMountSearchLoaderService::splitCrossSpaceAnswerIntoPages()`), so ddd-agents'
  sum per place is right. The result's `AgentDriveFindResult::$totalHitCount` / `$isTotalHitCountAtLeast` are set
  through `CloudDriveAgentDriveFileFinderService::applyTotalHitCount()` only when the installed ddd-agents declares them
  (3.0–3.2: nothing, no error; no Composer change) and only when the hits are not filtered here beyond the service's
  count (`CloudDriveAgentDriveFileFinderService::isHitCountOfService()`: tags, `*.<extension>` words, kinds the service
  did not filter; merged stem matches). The heading then reads "2 of 352 hits, more exist" or "2 of at least 400 hits"
  instead of "total unknown". Cost: a single-space search makes the service count every readable space once more; the
  counts run inside its enrichment budget and the request's deadline, and a count it skipped (`skippedStages`
  `PLACE_COUNTS`) leaves the total unknown. Connected drives (Google) give no total. **Hosts:** nothing to change.

## 2.26.0 (2026-12-16)

- **feat(search): the drive service's own stages reach the client's search timings.** The pages of a single-space
  search (`AgentDriveServiceCallsService::readSearchPage()`, `DriveNodesService::buildListPageOfAnswer()`) and of a
  grouped cross-space search (`CloudDriveAgentDriveGroupedMountSearchLoaderService::splitCrossSpaceAnswerIntoPages()`,
  the joint search's stages on the first place only) add the service's stages to `DriveNodeListPage::$searchTimings`,
  prefixed `service-` (`DriveNodeListPage::SERVICE_SEARCH_TIMING_PREFIX`, `DriveNodeListPage::addServiceSearchTimings()`):
  `service-understand`, `service-spaces`, `service-run`, `service-spelling`, `service-folders`, `service-placeCounts`,
  `service-facets`, `service-total`, `service-content-names`, `service-content-embed`, `service-content-index`,
  `service-content-translated`, `service-content-accept`, `service-content-rank`, `service-content-passages`,
  `service-content-further`, `service-content-sentences`. ddd-agents' `findFiles` keeps and logs them unchanged as
  `search-place<n>-service-<stage>` (no ddd-agents change). The stages are read from the answer's `searchTimings`, else
  from its `Server-Timing` header (`DriveSearchService::findServiceSearchTimingsOfAnswer()`); the admin search routes
  and `DriveSearchService::searchReadableSpaces()` take the header too when the body lacks the field. A service that
  answers no stages changes nothing. Partner: drive server 3.20.1 makes the stage `content-further` cheap; a long
  `service-content-further` points to an older drive server. The npm side is unchanged.

## 2.25.0 (2026-12-16)

- **fix(ai): the drive's model calls outside an agent turn run in an AI usage envelope of their own.** A host whose
  `AIModelCallGateService::refuseModelCallWithoutUsageScopeOrEnvelope()` (mgamadeus/ddd-ai) refuses calls without an
  open envelope failed every picture of `app:clouddrive:captions:generate` ("requires an envelope context") and
  searched the screen's queries untranslated (the refusal was cached as a failed translation). The caption run, the
  query translation (screen search, the call after the response, commands) and the rerank of content hits now open an
  envelope through ddd-ai's `AIUsageEnvelopesService` when none is open
  (`DriveAIUsageEnvelopesService::runInEnvelopeUnlessOneIsOpen()`); inside an open envelope (an agent turn) they keep
  using it. Scopes, public constants of `DriveAIUsageScope`: `ENVELOPE.CLOUDDRIVE.CAPTIONS`,
  `ENVELOPE.CLOUDDRIVE.SEARCH.QUERY_TRANSLATION`, `ENVELOPE.CLOUDDRIVE.SEARCH.RERANK` (`ENVELOPE_SCOPES`), plus the
  model scope `CLOUDDRIVE.SEARCH.QUERY_TRANSLATION`. The envelopes bill no account (tenant-wide infrastructure;
  overridable: `findBilledAccountIdOfEnvelope()`). A refusal by ddd-ai's gate is no longer cached as a failed
  translation (`DriveSearchQueryTranslationService::MODEL_CALL_REFUSAL_EXCEPTION_CLASSES`, `isModelCallRefusal()`): the
  next search asks again. **Host:** register `DriveAIUsageScope::ENVELOPE_SCOPES` where the gate or the usage log
  checks scopes (README "Install" 10). No ddd-ai floor change: the envelope API (`AIUsageEnvelopesService`, the gate's
  exceptions) exists since ddd-ai 3.2.0; the suggested `^4.6` stays. The npm side is unchanged.

## 2.24.1 (2026-12-16)

- **fix(web): the npm package admits `@mgamadeus/ddd-agents` 3.x.** The optional peer is now `>=0.17.0 <4` (was
  `<3`), so a host on ddd-agents 3.0.0 installs the drive's web package without a peer conflict. The PHP side already
  admitted 3.x (`conflict` `<2.19.0`); `require-dev` names `^3.0` beside `^2.26`. ddd-agents 3.0.0 removes the
  optimisation goals; the drive used none of what it removes: the PHP suite, the web typecheck, tests and build pass
  against it. Host: nothing to change; update ddd-agents (Composer and npm) and the drive in one step.

## 2.24.0 (2026-12-16)

- **perf(agent): `findFiles` reads no node for a hit's path and no space before its search.** A search answer carries
  the breadcrumb of each hit (`folderNames`, drive service 3.10+); the finder builds the path from it and the name
  (`DriveNodeListItem::findPathInSpaceOfSearchHit()`, `DriveNodeListPage::$hasFolderNames` set by
  `DriveSearchService::isFolderNamesInAnswer()`, `CloudDriveAgentDriveFileFinderService::findPathsInSpaceOfSearchHits()`,
  `CloudDriveAgentDriveStoreService::buildAgentDriveFileAtPathInSpace()`), so the stage `nodeReads` (one C7 per hit,
  850–950 ms for 20 hits of a continued page in the field) reads only hits without a breadcrumb (an older service).
  A search plan reads its space only to resolve a folder of `in`: a search of a whole space names it by the mount's
  key and the service applies the caller's rights (C3 404, the search across spaces leaves it out), so a refused space
  answers the service's 404 / 403 text instead of "Drive space <id> not found." (the stage `prepare`: no read of every
  mounted space). `listFiles` builds the entries of a folder with the folder's path (one C7 per entry for its open link
  before, which `findFiles`' expansion of folder hits paid in its stage `actionLines`). A host that overrides
  `CloudDriveAgentDriveStoreService::buildAgentDriveFile()` overrides `buildAgentDriveFileAtPathInSpace()` too.
  Partners: the breadcrumbs come from drive server 3.10.0 on (an older one: the hits are read as before); a continued
  page gets its passages in time with drive server 3.19.0 (stored-text reads over HTTP/1.1); ddd-agents 2.28.1 lists
  the folder hits with the call's mounts, so `findFiles` resolves its mounts once.

- **fix: the first preview of a large file of a connected drive answers at once.** The rendition route fetched the
  whole file from the provider and passed it through the intake before its first answer (a 45 MB presentation: 13.4 s
  with an empty preview box). A file larger than `CloudDrive.settings.connectedDriveViewing.deferFetchAboveBytes`
  (new, default 8388608 bytes, 8 MB; 0 = off) is now fetched after the response: the route answers `state` PENDING
  with `reasonCode` FETCH_PENDING and `retryAfterSeconds` (and `Retry-After`) at once, and the next calls answer as
  before (SCAN_PENDING for a file above the scan skip limit, the conversion's PENDING, READY, a refusal). A fetch that
  runs is not started twice; one that failed is repeated inside the next request, which answers its error
  (`ExternalDriveAdminService::requestRenditionDeferringFetch()`, `ExternalDriveContentService::findOrDeferViewMaterialization()`,
  `DriveOfficeRendition::fetchPending()`). `requestRendition()` is unchanged. Nothing to adopt; the web adapter and
  admin-ui poll a PENDING without SCAN_PENDING already; admin-ui 0.25.2 shows its waiting box meanwhile (0.25.1 and
  older: its loading placeholder). The npm package's `DriveRenditionResponse.reasonCode` names `SCAN_PENDING` and
  `FETCH_PENDING`; `getDownload` hands FETCH_PENDING to the file manager as `pending` without the malware-check line.

## 2.23.0 (2026-12-16)

- **feat: a connected drive's file is shown without our malware scan (a deliberate loosening, on by default).** The
  preview, the PDF rendition and the content route (inline and download) of a file of a connected drive (an external
  connection such as Google Drive, not a drive of ours) no longer wait for our malware scan when the file is at most
  `CloudDrive.settings.connectedDriveViewing.skipMalwareScanUpToBytes` large (default 104857600 bytes, 100 MB): the
  provider scans files up to that size itself, so the preview opens at once instead of after the queued scan
  (`ExternalDriveContentService::findOrStartViewMaterialization()`, K11 with `isScanned` false). The type policy still
  refuses executable types. Still scanned by us: files above the limit, every read of the agent and the sandbox, ZIP
  downloads, and every copy or import into our drive (they read bytes kept apart from the viewed ones,
  `DriveExternalRendition::UNSCANNED_VIEW_FORMATS`); bytes our scan already blocked stay blocked. The waiting state
  (`state` PENDING, `reasonCode` SCAN_PENDING, `Retry-After`) stays for every case that still scans.
  **To switch it back** (every view scanned, as up to 2.22.2): set `'connectedDriveViewing' => ['skipMalwareScan' =>
  false]` in the host's `config/app/CloudDrive/settings.php`. Needs `mgamadeus/ddd-clouddrive-server` 3.18.0 for the
  unscanned intake; an older drive service ignores the field and scans as before.
- **perf: the next page of our drive is one request.** Every space of a grouped `findFiles` page now gets the same
  continuation (`DriveCrossSpaceContinuation`: the joint search's `nextContinuation` and the hits each space showed),
  and the grouped loader says it groups it (`isGroupableContinuation()`), so ddd-agents 2.28.0 (it asks that method)
  sends the continued page of all spaces as ONE `GET /search` with the joint continuation (before: one request per
  space at once, which a drive service with few slots refused with 429 for most spaces; those were then searched one
  after another). Its hits are reranked once together
  (`CloudDriveAgentDriveFileFinderService::acceptReceivedPagesRankedTogether()`), not once per mount. A space that goes
  on alone searches from its own offset, as before; with a ddd-agents before 2.28.0 every space goes on alone so (one
  request per space, as up to 2.22.2).
- **fix: a first page only a person reads is no longer searched again space by space.** The grouped first page of the
  widget's "Search again" went to the joint prefetch (with a model rerank), which such a mount does not read: every
  space was then searched once more, one after another. Now it is handed over as received pages, without any rerank
  (`DriveMountSearchPlan::$isReadByPersonOnly`).
- **perf: searches refused before any work are sent again at once.** A space's search answered 429 / 502 / 503 / 504
  is searched again side by side in windows (stage `retry`); a refused grouped request once more through the client.
- **perf: the spaces of a search over several mounts are read side by side** (`DriveSpacesService::prefetchSpaces()`)
  before the plans check them: 35 spaces at 60 ms round trip took 2.3 s one after another, 0.7 s now (measured against
  a local fake drive service).
- New stage `jointRerank` (the one rerank of a group's hits) in `DriveNodeListPage::$searchTimings`.

Host notes: move the drive service to `mgamadeus/ddd-clouddrive-server` 3.18.0 for the views without our scan (an
older one keeps scanning every view) and to `mgamadeus/ddd-agents` 2.28.0 for the next page as one request (an older
2.x keeps one request per space). Nothing to configure; `connectedDriveViewing.skipMalwareScan` false keeps every view
scanned.

## 2.22.2 (2026-12-15)

- **fix(web): one waiting line for a connected drive's file, not two.** While a file waits for the drive's malware
  check, the adapter raised the host's loading notice ("Being checked – the preview opens by itself") although the
  file manager already showed the same line in the preview box (or the spinner on the drawer's Download), and the
  notice covered the drawer's head with the file name. `externalContentCheckAnnouncerWithWaiting()` now calls only
  `onWaiting` when the file manager listens; the loading notice (`announceContentCheck`) stays for a host or
  `@mgamadeus/ddd-admin-ui` version without `onWaiting`.

- **perf: the agent's `findFiles` in a space of ours reads the paths of its hits side by side.** Every kept hit
  needed its path (`GET /nodes/{id}`, for the card and the open link), read one after another while the files were
  built: 20 hits at 60 ms round trip cost 1.3 s. `buildFindResultOfPlan()` now reads them in windows of
  `DriveNodesService::MAX_SIDE_BY_SIDE_NODE_READS` first (`DriveNodesService::prefetchNodeDetails()`), and the files are
  built from the client's read memo (about 0.3 s). `DriveServiceClient::requestJsonSideBySide()` answers a GET of a
  memo route from the read memo and keeps its answer there, like `requestJson()`.
- **perf: no model rerank on a page only the file search widget shows.** With ddd-agents 2.27.1+
  (`AgentDriveFindRequest::$isReadByPersonOnly`, set for the widget's next page of a place and "Search again") the
  page keeps the service's order, as the drive screen does: no model call (up to
  `CloudDrive.settings.search.rerankDeadlineMilliseconds`, 3 s) and no hit left out as weak. The agent's pages are
  reranked as before.
- **feat: the stages of a mount's search** (`plan`, `search` or `prefetch`, `rerank`, `nodeReads`, `files`) in
  `DriveNodeListPage::$searchTimings`, handed to ddd-agents 2.27.1+ as `AgentDriveFindResult::$searchTimings`.

Host notes: nothing to configure. With admin-ui 0.25.0 / 0.25.1 the wait shows in the drawer only. Move to ddd-agents
2.27.1 together with this version: the widget's pages without a rerank and the stages need it (the side-by-side path
reads work with any ddd-agents 2.x, and an older ddd-agents is not broken by this version).

## 2.22.1 (2026-12-15)

- **fix: the rendition route of a connected drive's file answers a running malware scan as a state.**
  `GET …/external/items/{id}/rendition` (`ExternalDriveAdminService::requestRendition()`) answered the queued scan of
  the fetched bytes of an Office file (and of a Google Doc's PDF export) with 400 `SCAN_PENDING`, so the drawer's
  preview showed a static "Try again in a moment" and never opened. It now answers like the content route since
  2.20.2: 200 `state` PENDING with `reasonCode` SCAN_PENDING, `retryAfterSeconds` and a `Retry-After` header
  (`DriveOfficeRendition::scanPending()`, `DriveOfficeRendition::$reasonCode` / `$retryAfterSeconds`,
  `DriveRenditionResponseDto::fromRendition()` and its new optional `reasonCode` / `retryAfterSeconds`); a poll reads
  the blob's state only (no new provider download, no conversion request before the release); on release it answers
  the rendition as before. Blocked, infected and unscanned bytes stay a 400 with their reason codes. A conversion that
  runs keeps its old answer (PENDING without `reasonCode`).
- **fix(web): the drawer's preview of a connected drive's document waits and opens by itself.** `getDownload` with
  `PDF_RENDITION` asks the rendition route through the new `requestExternalDriveRendition()` (`isExternalRenditionScanPending()`):
  while it answers `SCAN_PENDING` it asks again after `retryAfterSeconds` (1–15 s, at most about 2 minutes), shows the
  loading notice and calls the file manager's `onWaiting`, then hands on the rendition; past the limit the "takes
  longer than usual" sentence. `DriveRenditionResponse` gains `reasonCode` and `retryAfterSeconds`.

Host notes: nothing to configure, no schema change, no new text key. Move the Composer and the npm package together.
With `@mgamadeus/ddd-admin-ui` 0.25.1 the preview box shows a spinner and "Being checked – the preview opens by itself"
(`FilePreviewWaiting`) while it waits; with 0.24.0 / 0.25.0 the box shows its loading placeholder and the loading
notice says the same, and it still opens by itself. A host that calls the rendition route itself reads
`reasonCode` SCAN_PENDING as "ask again after `retryAfterSeconds`", not as a failure.

## 2.22.0 (2026-12-15)

- **feat: the node answer carries the picture's AI description.** `DriveNodeGetResponseDto::$aiDescription` and
  `DriveNodeDetails::$aiDescription` (`DriveNodeAiDescription`: `text`, `generatedAt`, `model`, `isAiGenerated`,
  `languageCode`) hold the machine caption drive service 3.17.0 answers on `GET …/nodes/{id}` for a captioned picture;
  absent (null) otherwise and with an older service. The admin route forwards it, `DriveNodesService::hydrateNodeDetails()`
  reads it. Model output: show it as plain text only.
- **feat(web): the drawer gets the AI description, the search the matched part.** `DriveNodeResponse.aiDescription`
  (`DriveNodeAiDescription`) is mapped by `driveAiDescriptionViewOf()` into the file detail's `aiDescription`
  (`CloudDriveFileDetailView`, `CloudDriveFileAiDescriptionView`; admin-ui 0.25.0 shows the block "Description (AI)"
  with its AI mark and date, an older file manager ignores the field). A search hit carries `matchedPart`
  (`CloudDriveFileSearchHit.matchedPart`), so admin-ui 0.25.0 shows a description or caption match in full in the
  preview instead of two lines.

- **feat(web): the drawer's Download waits for a connected drive's malware check.** While the content route of a
  connected drive's file answers PENDING (`SCAN_PENDING`), `getDownload` also tells the file manager
  (`FileDownloadOptions.onWaiting` of admin-ui 0.25.0, `externalContentCheckAnnouncerWithWaiting()`): the drawer's
  Download is disabled with a spinner until the download starts (closes the gap left in 2.21.0). The loading notice
  stays. An older file manager sends no `onWaiting`: unchanged.

Host notes: nothing to configure, no schema change, no new text key. 2.22.0 pairs with drive server 3.17.0 (the
`aiDescription` of the node read; an older server answers none and the drawer shows no block) and with
`@mgamadeus/ddd-admin-ui` 0.25.0 (the drawer's "Description (AI)" block, a description match in full in the preview,
the Download that waits for the malware check). The peer range stays `>=0.24.0`: with admin-ui 0.24.0 the new fields
are ignored. Move the Composer and the npm package together.

## 2.21.1 (2026-12-15)

- **fix: a content hit whose passage the drive service left out keeps its rank.** `DriveNodeListItem::isFactsOnlyHit()`
  no longer counts a hit with `passageOmittedReason` (read too late, past the read cap, past the page's passage hits)
  as found by its facts alone: `findFiles` no longer sorts it last or names it a description match.

- **fix(agent): `findFiles` over our spaces keeps its hits when the drive service is slow.** The grouped request (and
  the search of one space) sends what is left of the call's deadline as `deadlineMilliseconds`
  (`CloudDriveAgentDriveFileFinderService::findServiceDeadlineMilliseconds()`, less a second for the way back): drive
  server 3.16.1 then answers in time with the passages that came, instead of 8 s of "not searched in time" with 0 hits.
  Hits whose passages came too late (`DriveNodeListItem::$passageOmittedReason` BUDGET) stay, are never judged weak by
  a rerank of their name, and are named ("content passages not loaded in time"; `AgentDriveFindResult::$partialReason`
  with ddd-agents 2.26.1).
- **feat(agent): a search that still passes the deadline is answered by name** (ddd-agents 2.26.1,
  `AgentDriveTimedOutMountSearchCompleter`): `CloudDriveAgentDriveQuickAnsweringMountSearchLoaderService` sends ONE
  search by name over the same spaces (one attempt within 2 s, `DriveServiceClient::requestJsonOnceWithin()`); the
  place's set carries those hits marked NAMES_ONLY ("content not searched in time") and no continuation. When that
  fails too the place stays timed out as before. With an older server or ddd-agents nothing changes but the deadline
  parameter, which an older server ignores.
- **feat(search): `DriveSearchRequest::$deadlineMilliseconds`** is sent with the screen's search too, and
  `DriveNodeListItem::$passageOmittedReason`, `DriveSearchResult::SKIPPED_STAGE_PASSAGES` read the server's answer.

Host notes: nothing to configure. The answer by name after the deadline needs mgamadeus/ddd-agents 2.26.1 (with
2.26.0 the place stays "not searched in time" when the service passes the deadline); the bounded answer with the
passages that came needs drive server 3.16.1 (an older server ignores the deadline). The web package is unchanged.

## 2.21.0 (2026-12-14)

- **feat: the folder roots of one Google connection are ONE provider search in `findFiles`, each root its own set.**
  With ddd-agents 2.26.0 (place-by-place `findFiles`, grouped finder port `AgentDriveGroupedFileFinder`) the new
  `ExternalDriveAgentDriveGroupedFileFinderService` searches the first pages of the folder roots of one connection with
  one query over the connection (`ExternalDriveAgentStoreService::findFilesOfMountsInOneSearch()`, grouped by
  `findFindGroupKeyOfMount()`) instead of one connection-wide query per root; every root keeps its own result and
  continuation. Google cannot search a folder tree recursively in one query; the choice and its conditions: (1) a
  shared drive as root is searched in one request of its own (`corpora=drive`) and joins no group, the kind read from
  the connection's root entry; (2) a hit under no released root is dropped before anything else — not counted, not
  stored, not shown; (3) a small root whose hits come on a later page is paged on within the deadline, else named "not
  searched completely" with its "more", never "nothing found"; (4) the ancestry comes from the mirror first, the rest
  is read in the same parallel rounds under the same deadline. The alternative, `parents` over the root and its
  mirrored subfolders, would miss files in folders the mirror does not know yet. `findFiles()` of an external mount is
  split into `buildFindPlan()` (`ExternalDriveFindPlan`) and `buildFindResultOfFoundItems()`; beside the port
  `CloudDriveAgentDriveFileFinderService::searchesMount()` leaves the external mounts to the new finder. Without
  ddd-agents 2.26 nothing changes. Host notes: move to `mgamadeus/ddd-agents` 2.26.0 or newer to get the one search
  per connection (place-by-place `findFiles`); no configuration.
- **feat(web): the connected drives of the drive screen answer as result sets.** Two or more connected drives on the
  drives tab answer one set each (`CloudDriveFileSearchPlaceResult.sets`, `CloudDriveFileSearchResultSet`,
  `cloudDriveFileSearchResultSetsOf()`, `CloudDriveFileSearchSourceAnswer`): own hits, count, "Show more" and retry per
  drive, the "Show more" of one drive never pages another; the requests still go out side by side
  (`connectedDrivesToSearchOf()`). admin-ui 0.24.0 draws them as sets; an older file manager shows the merged list as
  before. Host notes: move to `@mgamadeus/ddd-admin-ui` 0.24.0 to see the sets.
- **Host notes (2.21.0 as a whole):** `mgamadeus/ddd-agents` 2.26.0+ for the one provider search per connection;
  `@mgamadeus/ddd-admin-ui` 0.24.0+ to see each connected drive as its own result set; the content route of a connected
  drive's file answers `state` PENDING with `reasonCode` `SCAN_PENDING` and `retryAfterSeconds` while the malware scan
  runs (a host's own caller checks `state` before `grant`), so move the Composer and the npm package together; translate
  the 8 new text keys of `web/i18n-keys.json` (contexts `drive-content-check`, `drive-reason`, listed below). No schema
  change.

## 2.20.2 (2026-12-14)

- **fix: the first open of a connected drive's file is a waiting state, not an error.** With a drive service that
  scans in its queue, `POST …/external/items/{id}/content` threw 400 `"X.pdf" was not released by the intake
  (PENDING)` and every later open fetched the file from the provider again. Now the route answers 200 with
  `DriveExternalContentResponseDto`: `state` READY with `grant`, or PENDING with `reasonCode` SCAN_PENDING and
  `retryAfterSeconds` (also the `Retry-After` header). The rendition row of the first fetch is kept by item, provider
  revision and format while its blob is in the scan (`ExternalDriveContentService::findOrStartMaterialization()`,
  `DriveExternalMaterialization`), so a repeated open reads the blob's state only and never downloads the bytes again.
  The malware scan itself is unchanged.
- **fix: a blocked file is refused with a readable reason code.** `DriveExternalContentNotReleasedException` (400,
  the refusal shape of connected drives plus `stateReasonCode`, `retryAfterSeconds`): `CONTENT_INFECTED`,
  `CONTENT_BLOCKED`, `CONTENT_SCAN_FAILED` (and `SCAN_PENDING` from `createContentGrant()` and `materializeAs()`, which
  keep throwing for agent reads, ZIPs and copies); the sentence never names the raw blob state.
- **feat (web): the drive screen waits for the check by itself.** `getDownload` of the connected-drive adapter asks
  again after `retryAfterSeconds` (bounded to about two minutes, `requestExternalDriveContentGrant()`), shows a
  loading notice "Being checked – the preview opens by itself" / "Being checked – the download starts by itself",
  then opens the preview or starts the download; blocked files show their reason in the reader's language.
- Additive API: `ExternalDriveAdminService::requestContentGrant()`, `DriveExternalContentAnswer`,
  `DriveExternalContentResponseDto` (the route's return type; the OpenAPI schema gains `state`, `reasonCode`,
  `retryAfterSeconds`, `grant` becomes optional), web type `DriveExternalContentResponse` (the hook
  `useExternalDriveContentMutation` answers it; code that read `grant` directly checks `state` first),
  `ExternalDriveFileActionContext::announceContentCheck` / `waitForContentCheck`.
- **Host notes:** update the Composer and the npm package together (an older screen reads a PENDING answer as a
  missing link). New text keys to translate (`web/i18n-keys.json`, each with a translator hint):
  `Being checked – the preview opens by itself__drive-content-check`,
  `Being checked – the download starts by itself__drive-content-check`,
  `The check of “%name%” takes longer than usual. Try again in a few minutes.__drive-content-check`,
  `The drive answered without a content link.__drive-content-check`, and with context `drive-reason`:
  `This file is still being checked for malware. Try again in a moment.`,
  `This file cannot be opened: the malware check found malware in it.`,
  `This file cannot be opened: it was blocked by the malware check or the type rules.`,
  `This file cannot be opened yet: its malware check could not run. It is checked again later.` New server message
  texts in `i18n/server-messages.json`. No schema change.

## 2.20.1 (2026-12-14)

- **feat: `findFiles` over many spaces of ours sends ONE request.** With ddd-agents 2.25.2+ (port
  `AgentDriveGroupedMountSearchLoader`) the new `CloudDriveAgentDriveGroupedMountSearchLoaderService` sends the first
  page of every space as one search across the spaces (`GET /search` with `spaceIds`) instead of one search per space
  (36 spaces: one request instead of 36) and splits the answer into the spaces' pages, so each place keeps its hits.
  An older ddd-agents keeps the per-space requests.
- **fix: a space with only weak hits is searched, not refused.** With ddd-agents 2.25.2+ the finder answers
  `AgentDriveFindResult::$nothingFoundNote` ("searched, nothing found (1 weak hit left out)") instead of throwing.
- **fix: a connected drive's search ends at the deadline of `findFiles`.** Mirroring the hits (provider reads of
  their folders) stops at the search's deadline; the place is named as partial and goes on at the first hit not
  mirrored (`ExternalDriveAgentStoreService::isFindDeadlinePassed()`, ddd-agents'
  `AgentConnectionDriveItems::$continuationTokensBeforeItems`).
- **feat: connected mounts name their provider and connection** (`AgentDriveMount::$connectionProvider`,
  `$connectionProviderName`, `$connectionTitle`; `ExternalDriveAgentStoreService::buildDriveNameOfProvider()`), so
  `sources: ["google"]` reaches every mounted Google Drive root and the model's mount lines say which connection a root
  belongs to. Host notes: nothing to do; the new behaviour needs ddd-agents 2.25.2.

## 2.20.0 (2026-12-14)

### findFiles over several places side by side, filters, connected-drive kinds

- **feat: the search of a mount of ours goes out through Argus beside the other places** when ddd-agents' `findFiles`
  searches several places (ddd-agents with the port `AgentDriveMountSearchLoader`):
  `CloudDriveAgentDriveMountSearchLoaderService` prepares the C3 call (`DriveServiceClient::prepareJsonRequest()`,
  `DrivePreparedRequest`: credential, a fresh call context, extra headers, timeout, client certificate) and reads the
  answer back (`buildJsonResponseOfAttemptAnswer()`); the pages of a first search by words over every mount are ranked
  together once, a failed answer is searched again the client's way. The finder is split into a plan and a result
  (`CloudDriveAgentDriveFileFinderService::buildSearchPlan()`, `DriveMountSearchPlan`, `buildFindResultOfPlan()`).
- **feat: `findFiles` filters by created window, uploader and origin** (`createdSince`/`createdUntil` → `createdFrom`/
  `createdTo`, `uploadedBy` `me` = the acting account's `account:<id>`, `origins` → `origin`) and searches names only
  with `inContent` false.
- **fix: `kinds` applies on a connected drive with our file families** (`ExternalDriveAgentStoreService::matchesKindsOfItem()`):
  `TEXT` no longer answers SVG pictures (family VECTOR) of a Google Drive; a native Google Doc counts as a DOCUMENT.
  A connected drive names `uploadedBy` and `origins` as not applied, passes the created window to the provider, marks
  its mounts `isConnectedDrive` and stops its walk at the deadline of a search over several places (the answer names
  the place as not searched completely).
- **feat: the cross-space `GET /search` takes `createdFrom`, `createdTo`, `uploadedBy`, `createdByMe` and `origin`**
  (passed to the drive server; one with the created window, uploader and origin in its cross-space and content search
  applies them).
- **feat(web): the drive screen's file search filters by source, space, uploader, created range and origin.** With an
  admin-ui that has `FileSearchOptions.filters` (0.23.0 or later; an older one ignores them) the screen turns
  them on: own drive, each connected drive or all; one, several or every space; "Uploaded by" (the space's uploaders) and
  "Me"; created; origin. Only the chosen sources are asked (side by side; one source is one request); a connected drive
  gets only the created window and the line above the list names what a source did not apply
  (`createCloudDriveUploadersHook()`, `driveFileSearchFilterArgsOf()`, `driveCrossSpaceIdsOf()`,
  `driveFileSearchUnappliedFiltersOf()`, `EXTERNAL_DRIVE_UNSUPPORTED_FILTERS`). New i18n key `Own drive`.
- Host notes: no new setting here; the agent's settings are in ddd-agents (`AI.drives.findFiles.defaultSources`,
  `AI.drives.findFiles.mountDeadlineSeconds`). A content hit's line now comes with the line of the found word
  (ddd-agents reads `matchedLine` and the passage's marks, which this client already passes on).
- Host notes: the full filter set needs the drive server ≥ 3.16.0 (created window, uploader and origin in its
  cross-space and content search; an older one names them in `unsupportedFilters` or ignores them), ddd-agents ≥ 2.25.0
  (the side-by-side `findFiles` with `sources`, `spaces` and the filters; with an older one the drive is searched in
  process as before) and `@mgamadeus/ddd-admin-ui` ≥ 0.23.0 (the screen's filter buttons; an older one shows none).

## 2.19.0 (2026-12-14)

### Added

- **feat: `CloudDrive.settings.search.queryTranslation.reasoningEffort`** (default null): the reasoning effort of the
  query translation's model (`none`, `minimal`, `low`, `medium`, `high`, `xhigh`;
  `ArgusDriveQueryTranslation::REASONING_EFFORT_SETTING_PATH`). Null keeps the model's default; an unknown value is
  logged once and ignored, never failing the search. Read through the effort hook of `mgamadeus/ddd-ai` 4.6.0
  (suggested version raised to ^4.6); with an older ddd-ai the setting has no effect.

### Host / operator

- Nothing changes by default. A host that translates with a reasoning model sets e.g. `'model' => 'OPENAI.GPT6_LUNA'`
  and `'reasoningEffort' => 'none'` under `search.queryTranslation` in its `config/app/CloudDrive/settings.php` (or a
  stage file), and updates `mgamadeus/ddd-ai` to 4.6.0 or later. No code, no subclass.

## 2.18.0 (2026-12-14)

### Query translation only for a query the typing rested on

- **feat: the screen's searches ask the host's language model only for a query the typing rested on.** Before, every
  request of a short query not yet cached started a model call after the response, so "auge" typed with pauses sent
  "au", "aug" and "auge" to the external model (each cached for 30 days), and the prefixes of names likewise. Now the
  first request of a query never starts a call: it answers `queryTranslationPending` with the new
  `queryTranslationRestMilliseconds`, and only a request with the new query parameter `translateQuery=true` (sent by
  the screen after that rest time when the query is still the same) starts it. A known (cached) translation applies
  at once, with or without the flag. The answer of the flagged request stays pending; the screen asks once more for
  the translated hits (`CLOUD_DRIVE_TRANSLATION_REQUERY_DELAY_MS`).
  PHP: `DriveSearchUnderstandingDtoTrait::$translateQuery` (host only, never sent to the drive service:
  `CloudDriveControllerTrait::HOST_ONLY_SEARCH_PARAMETER_NAMES`), `queryTranslationRestMilliseconds` on
  `DriveNodesGetResponseDto` and `DriveCrossSpaceSearchGetResponseDto`,
  `DriveSearchQueryTranslationService::translateTypedQuery()`, `findRestMilliseconds()`, `countLetters()`, the third
  `translateQueryWithModelCallDecision()` (protected; `translateQuery()` keeps its signature and delegates to it), `DriveSearchQueryTranslation::$isAwaitingRestedQuery`,
  `CloudDriveControllerTrait::getDriveSearchQueryTranslationService()`.
  Web: `queryTranslationRequeryOf()`, `translationRequeryArgOf()`, `CLOUD_DRIVE_TRANSLATION_REST_DEFAULT_MS`,
  `CLOUD_DRIVE_TRANSLATION_MAX_REQUERIES`, type `CloudDriveTranslationRequery` (internal to the screen's search hook,
  not package exports), `translateQuery` on `DriveSearchArg`
  and `DriveCrossSpaceSearchArg`, `queryTranslationRestMilliseconds` on both answers; `shouldRequeryForQueryTranslation()`
  is gone (it was not exported).
- **feat: settings `search.queryTranslation.minQueryLetters` (3) and `search.queryTranslation.restMilliseconds`
  (1200).** A query with fewer letters (digits and signs not counted) is never translated, by no caller and not with
  the flag; the rest time is how long the screen waits before it says the typing rested.

  Host notes: update the Composer package and the npm package together. A screen that does not send `translateQuery`
  (the web package before this release) gets no model call from typing at all: intended, typing alone never reaches
  the model. The agent's `findFiles`, commands and `applyToRequest()` are not typed by a person and translate at once
  as before. A host that overrides `applyQueryTranslationToSearchRequestDto()` calls `translateTypedQuery()` with the
  request's flag. `DriveSearchQueryTranslationService::translateQuery()` keeps its signature (an override stays
  valid); the decision whether a request may start the model call lives in the new protected
  `translateQueryWithModelCallDecision()`, which `translateQuery()` and `translateTypedQuery()` call. A query of one or two letters is no longer translated (also on the agent's path); set
  `minQueryLetters` to 0 for the old behaviour.

## 2.17.0 (2026-12-14)

### Owed index work of the searched places

- **feat: `DriveSearchResult::$contentIndexPendingFileCount` and `DriveSearchResult::$contentWordsPendingFileCount`**
  (also on `DriveNodesGetResponseDto` and `DriveCrossSpaceSearchGetResponseDto`, web types): the drive service
  (3.15.3) counts the files of the searched places whose index work is still owed, and of them those whose words are
  not indexed yet. A file uploaded a minute ago and not found yet is explained, also when it is not among the hits
  (`meaningPendingFileCount` covers only the page's hits). Optional, null from older services; not `#[Required]`.

  Host notes: nothing to change; a screen may say "N files are still being indexed".

## 2.16.0 (2026-12-13)

### The host sets the file search box's options

- **feat: `CloudDriveScreenProps.fileSearch`** (`Omit<FileSearchOptions, 'useFileSearch'>`): `assistantName` (the button reads "Ask Mia"), `onAsk`, `askLabel`, `showErrorDetails` and the other options of admin-ui's file search box reach it through the drive screen; the screen keeps setting the data hook and the connected drives.

### Owed meaning and an unavailable content index on the search answer

- **feat: `DriveSearchResult::$meaningPendingFileCount`** (also on `DriveNodesGetResponseDto` and
  `DriveCrossSpaceSearchGetResponseDto`) **and `DriveNodeListItem::$isMeaningPending`**: the drive service (3.15.2)
  says which hits still wait for the meaning vectors of their text (a backlog after an upload), so a low meaning
  rank right after an upload is not read as a bad match. Optional, null from older services; not `#[Required]`.
- **feat: `DriveSearchResult::MEANING_SKIPPED_REASON_INDEX_UNAVAILABLE` and `DriveSearchResult::SKIPPED_STAGE_CONTENT`**:
  the service's content index did not answer and the hits are by name only. Web types: `'CONTENT'` in `skippedStages`,
  `meaningPendingFileCount`, `isMeaningPending`.

  Host notes: nothing to change; a screen may show the count of files still being read.

## 2.15.0 (2026-12-13)

### Search parts are required in the API schema

- **fix: `DriveTextRange::$start`, `DriveTextRange::$length` and `DriveSearchPassage::$passage` carry `#[Required]`**: they are always sent, so a TypeScript SDK generated from the OpenAPI document types them as required and its rows fit the drive screen's own types without a mapper.

### `isReadByOcr` is not known past the passage limit

- **fix: `DriveNodeListItem::$isReadByOcr` is `?bool`, null by default**: false said "not read by OCR" also for a hit
  whose text the service did not read (past its passage limit), so a scan found by OCR words showed as no scan. null
  is "not known"; false only when the service read the text. The web type was `boolean | null` already.

  Host notes: code reading `isReadByOcr === false` as "no scan" treats null as not known.

### File search screen: release 2 fields, skipped counts, filter-only drives

- The screen hook passes the search answer's `originalQueryHadNoHits`, `orderedBy`, `bestMeaningSimilarity` /
  `meaningSimilarityAtRank5`, and each hit's `translatedTerm` and `meaningSimilarity` (the file manager draws
  "Showing results for X · Search for Y instead", "Newest first" and "via translation: eye" from admin-ui 0.22.0).
- `literalQuery` on the request ("Search for X instead") sends `literalQuery` without `recognizeFilters` and with
  `autoCorrect=false`.
- Counts the service skipped under load (`skippedStages` PLACE_COUNTS / FACETS) are never shown; the hook asks them
  once more quietly (one hit) and lays them over the answer (`driveSearchSkipped()`, `driveSearchSkippedCounts()`,
  `driveFileSearchCountsArgOf()`, `driveFileSearchCountsOverlayOf()`). A lower bound of another place is now a
  counter with `countIsAtLeast` (`50+`).
- A type or time filter without words is asked on the connected drives too (`query=`); before, that tab never
  answered.
- A failed search's text goes to `errorDetail` (shown only behind an admin's "Details"), no longer to `note`.

## 2.14.1 (2026-12-13)

### Preview deliveries: the nginx line and external thumbnails

- **fix: the documented nginx line of x-accel hosts forwarded nothing.** `proxy_set_header X-Drive-Call-Class
  $upstream_http_x_drive_call_class;` sends an empty header: inside `proxy_set_header` the variable already names the
  new upstream of the internal location. The value is copied in the rewrite phase first (README,
  `DriveContentStreamsService::createDeliveryResponse()`); thumbnails then go to the drive service's preview lane
  instead of its main slots (in the field 14 of 45 tile reads answered 429 before, 0 after).
- **fix: a connected drive's thumbnail read goes as call class `preview`** (`DriveContentStreamsService::findCallClassOfExternalToken()`);
  it went as the process's class. ZIP downloads stay on it.
- A drive service from 3.15.0 answers a preview's delivery as `/drive-content/deliveries/preview?token=…`; the
  X-Accel-Redirect keeps that path (internal prefix + the path after `/drive-content`), so the lane no longer depends
  on the header (tested).

Host notes: every x-accel host replaces the one-line form in its internal location by
`set $drive_call_class $upstream_http_x_drive_call_class;` and `proxy_set_header X-Drive-Call-Class $drive_call_class;`.
With a drive service from 3.15.0 the lane comes from the path anyway; the header stays the fallback for older services.

## 2.14.0 (2026-12-13)

### Meaning similarities on search answers

- **feat: the raw cosine similarity of the meaning search on every answer**: `DriveNodeListItem::$meaningSimilarity`
  on each hit the meaning search found (a MEANING hit, and any other hit that also matched by meaning), and
  `DriveSearchResult::$bestMeaningSimilarity` / `DriveSearchResult::$meaningSimilarityAtRank5` (the best and the fifth
  best of the search's candidates), on `DriveNodesGetResponseDto` and `DriveCrossSpaceSearchGetResponseDto` and the web
  types too. `searchScore` stays the fused rank score. A drive service from 3.15.0 sends them; older ones answer null.

- **fix: every search route takes the type filter as `families`** (`family` adds one), as the space route did: the
  all-areas route ignored it and answered "A search needs words or a filter" to `families=PDF`.
  `DriveSearchRequest::$families` (`DriveSearchRequest::FILTER_FAMILIES`, `DriveSearchRequest::parseFamilies()`, an
  unknown family answers 400 naming it) is sent to the drive service (3.15.0 applies it across spaces); on a connected
  drive a family that is a kind (PDF, DOCUMENT, SPREADSHEET, PRESENTATION, IMAGE, TEXT) applies as that kind, the others
  come back in `unsupportedFilters`. `families` is the name of the docs and the web requests (`crossSpaceSearch` and
  `externalSearch` take `families` like `search`); `kinds` stays accepted on every route (folders, the kinds of
  connected drives).
- **fix: the file search screen sends the chosen type as `families` on the all-areas and the connected-drive tab**
  (`driveCrossSpaceFileSearchArgOf()`, `externalDriveFileSearchArgOf()`): CODE, VIDEO, AUDIO, ARCHIVE, VECTOR and
  OTHER went as `kinds` and answered 400 "Unknown kind". All areas: `families` plus the nearest kinds
  (`driveKindOfFamily()`: the kind itself, TEXT for CODE, FILE for the rest), so a drive service before 3.15.0 still
  answers (with the wider kind); from 3.15.0 both filters apply and the family decides. Connected drive: the families
  that are kinds as `kinds`, the others as `families` (named in `unsupportedFilters`).

Host notes: nothing to change; a screen or a tuning script may read the values.

## 2.13.1 (2026-12-13)

### Filter-only search in every scope

- **fix: a search with a filter and no words no longer answers 400 "Property "query" is missing"** for one space, a
  folder and a connected drive: `query` is optional on `DriveSearchGetRequestDto` and `DriveExternalSearchGetRequestDto`
  (as on `DriveCrossSpaceSearchGetRequestDto`; the screen leaves an empty query out). Without words and without any
  filter the routes refuse with `DriveSearchRequest::WORDS_OR_FILTER_REQUIRED_MESSAGE` (400, a sentence for people;
  `DriveSearchGetRequestDto::requireWordsOrFilter()`, `DriveExternalSearchGetRequestDto::requireWordsOrFilter()`).
  A filter-only search is never translated.
- **feat: `DriveSearchResult::$orderedBy`** (`DriveSearchResult::ORDERED_BY_MODIFIED`), on `DriveNodesGetResponseDto`
  and `DriveCrossSpaceSearchGetResponseDto` and the web types: a drive service from 3.13.1 answers `MODIFIED` for a
  search without words (every match, newest change first), so a screen can say so. A connected drive's search keeps
  the provider's order.

Host notes: nothing to change.

## 2.13.0 (2026-12-13)

### Search answers: skipped stages and timings, translation prompt

- **feat: `DriveSearchResult::$skippedStages`** (`DriveSearchResult::SKIPPED_STAGE_MEANING`, `SKIPPED_STAGE_FURTHER_MATCHES`,
  `SKIPPED_STAGE_MEANING_SENTENCES`, `SKIPPED_STAGE_PLACE_COUNTS`, `SKIPPED_STAGE_FACETS`) and
  **`DriveSearchResult::$searchTimings`**, on `DriveNodesGetResponseDto` and `DriveCrossSpaceSearchGetResponseDto` too:
  what the drive service left out of the answer, and the stages with their milliseconds in `Server-Timing` form (the
  host's `translate`, `service`, `rank`, … then the service's prefixed `service-`;
  `CloudDriveControllerTrait::buildSearchTimings()`). The host's route need not pass the header on.
- **fix: the query translation prompt asks for the other languages only**, never the query's own spelling ("lernkartne"
  -> "lernkarten" made the typo a translation hit). A drive service from 3.13.0 also treats such a term as the
  correction.

Host notes: nothing to change; a prompt override in the app (`AI/Prompts/CloudDrive/Search/QueryTranslation.md`)
should take the new rule.

## 2.12.0 (2026-12-13)

### Query translation and corrections

- **fix: no correction while the translation is pending.** A request whose translation is still pending goes without
  `autoCorrect`: the service offers `didYouMean` only, the screen's second request (translated) corrects when the
  query and its translations find nothing. "zahn" was searched as "zahl".
- **fix: a correction's translation is never cached under the typed query.** Only a correction the service applied
  (`correctedQuery`) is translated, under its own key (`DriveSearchQueryTranslationService::deferTranslationOfCorrection()`);
  never a `didYouMean`. The second parameter of `deferTranslation()` and `translateAfterResponse()`
  (`$translatedQuery`) is kept for existing overrides but ignored and deprecated: the typed query itself is translated.
- **fix: answers cached under older rules are not read** (`DriveSearchQueryTranslationService::CACHE_VERSION`, v2: the
  cache key prefix changed, "lernkraten" -> "learning cards|Lernkarten" from 2.10.0 is gone), and cached terms are
  filtered again when read (`DriveSearchQueryTranslationService::filterTranslatedTerms()`: no term equal to the query).

### Caption command for comparisons and backfills, search stage log

- **feat: `app:clouddrive:captions:generate --output=json`** prints the whole run as one JSON object with the full
  caption text, model, input kind, second pass, tokens and cost per picture (`DriveCaptionsGenerate::buildJson()`), so
  two models can be compared on the whole text; the table still cuts at 120 characters.
- **feat: `--concurrency=N`** (default 1, at most 8): the pictures of the run are listed first and split over N
  processes of the same command (`DriveCaptionsGenerate::splitNodeIdsIntoGroups()`, `addEntriesFromJson()`); a failing
  process gives its pictures FAILED with its error output.
- **feat: a screen search of `DriveSearchService::SLOW_SCREEN_SEARCH_MILLISECONDS` (1000) or more logs its stages**
  (`[CloudDrive] screen search /search took … ms: translate=… service=… rank=… hostSteps=…`); the drive service answers
  its own stages as `Server-Timing` (ddd-clouddrive-server 3.12.0).

Host notes: no action needed. A large caption backfill fills the drive service's CHANGE lane of the content index
(every caption queues its files at change priority): fresh uploads wait behind it. Run backfills off-hours or at a low
concurrency.

## 2.11.1 (2026-12-13)

### Fixed

- **Query translation after the response never started (2.11.0).** The cache answers a missing key with `false`, which
  the in-flight check read as "another request asks the model": every new query stayed `queryTranslationPending`, the
  model was never asked and each search waited `deadlineMilliseconds`. `DriveSearchQueryTranslationService` now reads
  a miss as null; the test double answers a miss with `false` like the real cache.

## 2.11.0 (2026-12-13)

### Query translation after the response

- **fix: a search no longer waits for the translation model.** 2.10.0 bounded the model call by
  `deadlineMilliseconds` (300) and aborted it: in the field no model answered within it (0.55 to 1.7 s for a new
  word), so nothing was ever translated or cached; the claim that 300 ms suffices was wrong. Now a query met for the
  first time is searched at once without translations and the answer says `queryTranslationPending: true`
  (`DriveSearchResult`, both admin search responses, `web/` types); the model call runs after the response
  (`kernel.terminate`) with its own timeout `modelTimeoutMilliseconds` (8000) and fills the cache.
  `deadlineMilliseconds` now bounds only the wait for a call another request started. The agent's search makes the
  call at once.
- **feat: the screen asks a pending translation once more** after 1.5 s (`useCloudDriveFileSearch`,
  `shouldRequeryForQueryTranslation()`, `CLOUD_DRIVE_TRANSLATION_REQUERY_DELAY_MS`); the second answer holds the
  translated hits.
- **fix: a failed or empty answer is cached for `failureCacheTtlSeconds` (300)**, so the model is not asked on every
  search.
- **fix: no translation of file-name-like queries** (`english-body-emotion-cards`, `report_2024`, `notes.md`; one
  hyphen stays a word), **no term equal to the query but for case, spaces and hyphens** (`E-Bike-Leasing`), and **a
  misspelt query is translated as the service's correction** (`lernkraten` as `lernkarten`).

Host notes: no action needed; a host that set `deadlineMilliseconds` to 2000 as a workaround may set it back (it now
only bounds the wait for a call in flight). The cache must be shared by the host's web workers (APCu per pod or
Redis) for the in-flight mark to save calls; without it a query may be translated twice. Needs ddd-clouddrive-server
3.11.0 for the whole-word translation matching and the cuts; an older service ignores nothing new.

## 2.10.0 (2026-12-13)

### Search release 2: the fields of the new file search, query translation by the host

- **feat: request fields** (`DriveSearchRequest`, the admin search DTOs through `DriveSearchUnderstandingDtoTrait`,
  `DriveSearchArg` / `DriveCrossSpaceSearchArg` in `web/`): `recognizeFilters`, `declinedRecognizedFilters`,
  `autoCorrect`, `literalQuery`, `placeCounts`, `facets`, `timeZone`, `unreadable`, `translatedTerms`.
- **feat: answer fields** (all null / false from an older drive service): `DriveSearchResult::$placeCounts`
  (`DriveSearchPlaceCounts`), `$unreadableFiles` (`DriveSearchUnreadableFiles`), `$correctedQuery`,
  `$originalQueryHadNoHits`, `$isMeaningUncertain`, `$queryTranslationSkippedReason`; `DriveSearchFacets::$recentPeriods`;
  `DriveSearchRecognizedFilter::$recognizedAs`; `DriveNodeListItem::$folderNames`, `$meaningMatchRange`,
  `$translatedTerm`, rank classes `RANK_CLASS_TRANSLATED_WORDS` and `RANK_CLASS_DESCRIPTION_WORDS`, `MATCHED_BY_TRANSLATION`.
  `facets`, `recognizedFilters`, `didYouMean` and `furtherMatches` are answered now (drive service with search release 2).
- **feat: query translation** (`DriveSearchQueryTranslationService`): a content query of at most three words is
  translated into the index languages by the host's model (ddd-ai, `ArgusDriveQueryTranslation`, prompt
  `CloudDrive.Search.QueryTranslation`, usage scope `CLOUDDRIVE.SEARCH.QUERY_TRANSLATION`) within 300 ms, cached 30
  days per query, model and languages; the admin search routes and the agent's search send the terms as
  `translatedTerms`; past the deadline or on a failure the search runs without them and says so.
- **feat(web): the file search hook asks the new fields** (`driveSearchUnderstandingOf()`, `readerTimeZoneOf()`):
  counts of the other places from one request (`driveFileSearchOtherPlacesOf()`), period counts, the unreadable
  split, `correctedQuery`, `isMeaningUncertain`, the service's folders of a hit, a translated hit's term as its
  matched text; a type or time filter without words lists its files.

### Host notes (search release 2)

- **Query translation is off** until `CloudDrive.settings.search.queryTranslation.model` names an AI model of
  mgamadeus/ddd-ai (a cheap, fast one); `languages` (de, en), `maxQueryWords` (3), `deadlineMilliseconds` (300),
  `cacheTtlSeconds` (2592000) in the same block. Without ddd-ai nothing is registered.
- The new answers need the drive service with search release 2 (ddd-clouddrive-server 3.10.0 or later); against an older
  service every new field stays null / false and the screen shows what it did before.
- admin-ui: `correctedQuery`, `isMeaningUncertain`, `translatedTerm` and the two new rank classes have no place in
  `FileSearch` 0.21.0 yet; the mapping carries them as extra fields (a translated term as `meaningMatchText`).

### Agents: the agent file sink is faster per picture

- **perf: the scan wait reads early and backs off.** The sink slept a full second before every read of a written
  file's scan state; it now reads after 100 ms and doubles the pause up to one second (100, 200, 400, 800, 1000 …
  ms, `CloudDriveAgentFileSinkService::FIRST_SCAN_POLL_MILLISECONDS`), within the same `scanWaitSeconds`. A picture
  scanned in under 0.7 s is seen at the third read at the latest instead of after one second; the written node is
  read without a path lookup.
- **perf: seven drive calls per picture instead of ten.** The folder's node id and whether the workspace has an eval
  scratch drive are kept 30 s in the process (`FOLDER_MEMO_SECONDS`, `SCRATCH_SPACE_MEMO_SECONDS`; emptied on a scope
  switch and per job), the file's state is read from the list item of the metadata answer
  (`DriveNodeWriteAnswer::$item`, `DriveNodesService::updateMetadataWithWriteAnswer()`) instead of a blob read.
  Measured against the reference server with 50 ms per call: 1.11 s → 0.82 s per picture in the sink.
- **feat: the version comment holds up to 2000 characters** (`MAX_COMMENT_CHARACTERS`, was 500): ddd-agents keeps an
  AI picture's provenance there (model, kind, whole prompt), not in the searched description.
- **Host notes:** nothing to change.

### Agents: the file search widget in the drive canvases

- **feat(web): `registerCloudDriveCanvases` registers ddd-agents' `FileSearchResults` widget** (the hits of
  `findFiles`; `registerCloudDriveFileSearchResults()` alone; option `fileSearchResults`, default `true`): a host that
  shows the drive in the canvas shows the hits without a call of its own. A widget of that name already registered is
  kept; a ddd-agents before 2.25.0 registers nothing.
- **feat(web): a search hit opens at its place.** The store opener reads `DriveFileCard.openAtLocation` into the file
  canvas reference (`drive/812/at/page-3`; `cloudDriveFileCanvasReferenceAt()`, `splitCloudDriveFileCanvasReference()`,
  `cloudDriveFileLocationOf()`, type `CloudDriveFileLocation`) and the file canvas passes it to `FileViewer` `openAt`:
  a PDF at the page, a presentation at the slide, a text at the line; a sheet, and every file with an admin-ui before
  0.22.0, at the start.
  **Host notes:** nothing to change. The widget needs ddd-agents ≥ 2.25.0 and `@mgamadeus/ddd-admin-ui` ≥ 0.21.0
  (a host that does not want it passes `fileSearchResults: false`); opening at the place needs admin-ui ≥ 0.22.0.

## 2.9.0 (2026-12-13)

### Agents: the file search widget reads why each hit matched

- **feat: `findFiles` passes the ranked answer on.** Each hit of a drive search carries its rank class and score, the
  matched part, page kind and line, the marked ranges of name and passage (UTF-16 code units), `isBelowCut` and the
  caption part of a picture (`CloudDriveAgentDriveFileFinderService::applySearchRanking()`); each place its count of
  weaker hits below the quality cut and what it covered (`DriveNodeListPage::$belowCutCount`, `$scopeKind`). ddd-agents
  shows them in its `FileSearchResults` widget.
- **Host notes:** nothing to change. Needs the next ddd-agents release (`AgentDriveFile::$rankClass`); with an older
  one the fields are not set and `findFiles` answers as before.

### Agents: DriveFiles cards outside the agent window

- **fix(web): the cards no longer wait for ever for a store.** A read of `createCloudDriveCardsSource` waited until
  `bindDispatch` was called; a page that never called it (the read-only view of a conversation, a screen without the
  agent window) showed the cards' skeleton for ever and sent no request. A read now waits at most `bindWaitMs`
  (default 10 s, `CLOUD_DRIVE_CARDS_BIND_WAIT_MS`), then fails with `CLOUD_DRIVE_CARDS_STORE_NOT_BOUND`; an aborted
  read stops waiting.
- **feat(web): `useStoreDispatch` option and `useSourceBinding()`.** Given the host's dispatch hook, the source binds
  the store itself wherever ddd-agents reads through it (ddd-agents calls `DriveFileCardsSource.useSourceBinding` in
  the chat, a canvas and the read-only view).
- **Host notes:** pass `useStoreDispatch: useAppDispatch` (your store's dispatch hook) to `createCloudDriveCardsSource`;
  an existing `bindDispatch` call may stay. Needs the next ddd-agents release for the read-only view (an older one
  never calls `useSourceBinding`: bind at start-up instead).

### Host / operator: machine captions are ON by default

- **Pictures without a description are now sent to your configured vision model's provider by default** (their TILE,
  about 960 px) once you run `app:clouddrive:captions:generate`, whenever mgamadeus/ddd-ai resolves a vision model
  (`AI.imageCaption.model`, else `AI.vision.defaultModel`; no model = no captions, the command says why). Switch it off
  without a release: on the host `CloudDrive.settings.captions.enabled` false; per tenant at the drive service
  `contentIndex.captions.enabled` false in that tenant's settings file (the service then lists no pictures and refuses
  captions). Costs are booked in the AI usage logs under `AI.IMAGE.CAPTION.TILE` / `.PREVIEW`.
- Trigger for new pictures: run `app:clouddrive:captions:generate` as a cron every few minutes (per tenant on
  multi-tenant hosts). Backfill and comparisons: `--limit`, `--dryRun`, `--model`, `--input=TILE|PREVIEW`,
  `--nodes=1,2`, `--sample=100` (a stable sample, captioned ones again; a re-run replaces the caption).
- Needs mgamadeus/ddd-clouddrive-server 3.9.0+ (K19/K20) and mgamadeus/ddd-ai 4.5.0+ (`AIImageCaptionService`); with an
  older ddd-ai neither service nor command exists (no floor and no conflict: ddd-ai stays optional, the part is gated by
  that class).
- **Steps, in order:** (1) set the vision model in your config (`AI.vision.defaultModel`, a model of `AI.models` with
  `hasVisionCapabilities`; the package fixes none) or leave it unset to keep captions off; (2) decide per tenant and
  switch off where pictures must not leave (`contentIndex.captions.enabled` false at the drive service); (3)
  `app:clouddrive:captions:generate --dryRun` lists what the first run would send, without a model call; (4) the
  backfill: the command with `--limit` in steps; (5) register the cron (e.g. `app:crons:upsert`, every 5 minutes), per
  tenant on multi-tenant hosts.

### Search

- **feat: pictures are found by what they show.** `DriveCaptionsService` (`DDD\Domain\CloudDrive\Services\AI\Captions`)
  lists the pictures without description (K19), reads each TILE through E3 under a SYSTEM context, asks ddd-ai's vision
  caption (caption in the host's language, English keywords, visible text) and writes it back for the blob it was made
  from (K20; a new version meanwhile = outcome CHANGED). Settings `CloudDrive.settings.captions`: `enabled` (true),
  `inputKind` (TILE), `secondPassWithPreviewWhenTextVisible` (false: a TILE that showed text is read again from the
  PREVIEW), `languageCode` (null = the host's), `limit` (100). Value objects in `Entities/Captions/`
  (`DriveCaptionCandidatesPage`, `DriveCaptionRun`, …); `DriveServiceConflictException::REASON_CAPTION_BLOB_CHANGED`,
  `REASON_CAPTIONS_OFF`.
- **feat: the search answer reads the service's OCR and caption fields.** `DriveNodeListItem::$isReadByOcr` (the
  passage comes from a scanned page read by OCR, `page` is that page), `DriveNodeListItem::$meaningMatchText` (the
  matched part of a picture's caption; reserved until now), `DriveSearchResult::$unreadableFileCount` (files of the
  scope the index cannot read; also in both admin search answers and the npm types). An older service leaves them at
  false / null.

### Added

- **web: the file search of the drive screen** (`createCloudDriveFileSearchHook`, `cloudDriveFileSearch.ts`): the
  screen passes `search` to the file manager beside `areaSearch`; an admin-ui with `FileManagerProps.search` draws the
  new file search (one field over names, content and meaning, places as tabs: the open folder with its subfolders,
  the area, every area, the connected drives; one list best first, reason marks, highlights, page / slide / sheet /
  line, "N weaker hits hidden"), an older admin-ui ignores it and keeps the search over every place. The hook asks the
  place of the list only and maps the 2.8.0 answer fields; `meaningMatchText`, `unreadableFileCount` and the reserved
  `didYouMean`, `facets`, `recognizedFilters`, `furtherMatches` show only when the service sends them. The client
  types gained the reserved fields, `matchedPart`, and `includeBelowCut` / the quality-cut fields of `GET /search`.

### Host / operator

- **Nothing to change.** With `@mgamadeus/ddd-admin-ui` 0.21.0+ (the file search, `FileManagerProps.search`) the drive
  screen switches to it by itself (the peer range `>=0.15.0 <1` already admits it);
  `areaSearch` stays for older ones. The place path at an own hit names its folders in the open space (other spaces
  show the space only: the answer carries no path); the other places' tabs show no counter (one place is asked).

## 2.8.0 (2026-12-13)

### Picture grid

- **fix(client): a tile no longer turns into a 503 when the drive has no free slot.** The delivery issue of a preview
  (E3, `POST /deliveries` without operation key) was never sent again, so a 429 "no free slot" of the drive server's
  gateway reached the browser as the host's 503 (about one tile in ten of a 20-picture folder). A refusal of the gateway
  itself (`DriveServiceClient::isGatewayRefusalAnswer()`: 429, 503 `GATEWAY_UNAVAILABLE`) changed nothing on the service:
  it is now retried and waited for (`service.maxAttempts`, `transientRefusalWaitSecondsInWebRequest`) on every call whose
  body can be sent again, a POST without operation key included. A 408 or 5xx of such a POST and an iterable upload are
  still not sent again.
- **feat(web): a grid tile loads the smallest picture that covers it.** `driveFileViewOf()` hands the file manager
  `tileSources` (the THUMBNAIL and TILE previews with their pixel sizes, `driveTileSourcesOf()`,
  `DRIVE_PREVIEW_LONG_EDGES`) when both are READY; `@mgamadeus/ddd-admin-ui` with `FileView.tileSources` draws them as
  `srcset`, so a tile of up to about 320 px at pixel density 1 takes the 320 px thumbnail instead of the 960 px tile.
- test: the host's content route keeps the service's `Cache-Control: private, max-age, immutable` and `ETag` of a
  preview and answers its 304.
- **fix: a folder of pictures lists without a call context per URL.** `DriveHostUrlsService::applyToListItems()` and
  `applyToFileCards()` minted every content and preview URL with its own lookup of who it is for (account, audience,
  on behalf of, acting account), and each lookup built the host's call context
  (`DriveCallContextProvider::buildCallContext()`): 3 per URL, 542 for a page of 60 pictures with THUMBNAIL, TILE and
  PREVIEW. A host whose provider reads the account's roles and grants paid that on every children call (about 2.8 s
  for one folder). The principals are now resolved once per list (3 builds, 5 for the whole children call); the tokens
  carry the same claims as before. Measured through the host's route with a 5 ms provider: 3.4 s before, 0.16 s after.
  A host class that overrides `buildContentToken()` (claims added or restricted) keeps every token, of lists too, built
  by its override (`isContentTokenBuildOverridden()`, by reflection): such a host keeps the old per-URL cost. To get the
  fast path, move the override to `buildContentTokenWithPrincipals()` (and `buildContentTokenPrincipals()` for who the
  token is for).

### Document previews

- **feat: a text file's list item and card carry its first lines.** `DriveNodeListItem::$previewExcerpt` and
  `DriveFileCard::$previewExcerpt` pass on the excerpt of ddd-clouddrive-server 3.8.0: the first lines of a
  released text, code, CSV or Markdown file as plain text (at most 8 lines, 600 characters; controls written as
  `<U+XXXX>`), `previewState` its state, `previewKinds` empty. Foreign text: show it as text, never as markup. The web
  types carry it (`DriveNodeListItem.previewExcerpt`, `DriveFileCard.previewExcerpt`) and `driveFileViewOf()` hands it
  to the file manager (`FileView.previewExcerpt` of `@mgamadeus/ddd-admin-ui`; an older one ignores it). Office
  documents with pictures (the server's renditions on) need nothing here: their `tileUrl` / `previewUrl` come like a
  PDF's.

### Host / operator

- Nothing to change, nothing breaks. With ddd-clouddrive-server 3.8.0 the delivery issue of a preview also runs on
  the server's preview lane.
- **A host class that overrides `DriveHostUrlsService::buildContentToken()`** keeps working (every token of a list is
  still built by its override) but keeps the per-URL cost of the call context: move the override to
  `buildContentTokenWithPrincipals()` (claims) and `buildContentTokenPrincipals()` (who the token is for) to get the
  list's fast path.
- **Behaviour change of the file manager's searches:** the admin search routes keep the service's order and no longer
  rerank content hits with a model call (below); `CloudDrive.settings.search.rerankScreenContentHits: true` restores
  the old order.

### Search answer fields

- **feat: ranked answer fields of the content search** (drive service 3.8 and later; additive, null / false / 0 from
  an older service). Per hit: `rankClass` (`EXACT_NAME`, `NAME_PREFIX`, `PHRASE`, `ALL_WORDS`, `MEANING`,
  `SOME_WORDS`, best first), `searchScore`, `nameHighlights` / `passageHighlights` (`DriveTextRanges`, UTF-16 code
  units; `DriveTextRanges::findWordRanges()`), `pageKind` (`PAGE`, `SLIDE`, `SHEET`), `line`, `isBelowCut`. Per answer:
  `isQualityCutApplied`, `belowCutCount`, `scope` (`DriveSearchScope`: `FOLDER` with subfolders, `SPACE`,
  `ALL_SPACES`, `CONNECTED_DRIVE`). Request: `includeBelowCut` (both search DTOs, `DriveSearchRequest`). Documented in
  the module skill's search reference and the OpenAPI of the admin routes.
- **feat: reserved fields** (typed, documented, null in this release): `meaningMatchText`, `furtherMatches`
  (`DriveSearchPassages`), `facets` (`DriveSearchFacets`), `recognizedFilters` (`DriveSearchRecognizedFilters`),
  `didYouMean`, `unreadableFileCount`.
- **feat: the file manager's searches keep the service's order.** The admin search routes no longer rerank content hits
  with a model call (they cost the screen up to 3 s and showed the left-out hits anyway): new setting
  `CloudDrive.settings.search.rerankScreenContentHits` (default false; true = the old behaviour). The agent's
  `findFiles` keeps its rerank and `agentMinRerankScore`.

- **feat(web): "Here" searches names, words and meaning in the open folder.** Words in the file list's search went to
  `/children` as a name filter; they now go to the content search of the space with the folder and its subfolders
  (`driveContentSearchArgOf()`, `DriveSearchArg` `inContent`, `inFolderId`, `includeBelowCut`), in the service's ranked
  order. Without a content index the service answers by name, as before. Types of the new answer fields:
  `DriveSearchRankClass`, `DriveTextRange`, `DriveSearchScope`.

**Host notes:** nothing to change. A host that wants the screen rerank back sets
`CloudDrive.settings.search.rerankScreenContentHits` to true.


### Tests

- test: `DriveWritesUnderLoadTest` stops the workers of its `php -S` server (PHP_CLI_SERVER_WORKERS) before the parent, also
  from a shutdown function; they outlived every run before.

## 2.7.0

### Agent step drive calls

- **feat: fewer drive calls per agent step.** One step of an agent conversation (the mounts of its context, a
  listing, a read, the cards of three files, a copy, the file states of the results) made 55–59 drive calls; it makes
  27 now, 35 in the step that creates the conversation's working copy (`tests/Unit/Agents/AgentStepDriveCallsTest.php`,
  `DRIVE_STEP_REPORT=1` prints the table per step):
  - **Read memo of the client:** `DriveServiceClient` answers a repeated read of `GET /spaces/{id}`,
    `POST /spaces/query` and `GET /system/spaces/keys/{key}` (a missing key too: the fact is kept, every hit throws a
    fresh exception for its caller) from the process for 10 s, `GET /nodes/{id}` and `GET /spaces/{id}/resolve` for
    3 s (`DriveServiceClient::DEFAULT_READ_MEMO_SECONDS_BY_ROUTE`). Working copies are never kept
    (`DriveServiceClient::NEVER_MEMOIZED_ROUTE_PREFIXES`, whatever the settings say: the sandbox runner changes them
    directly). The key holds the tenant (URL and credential), the database scope and the call context's claims
    (principal, audience, grants): an answer is never reused for another caller. Every write of the client (anything
    but GET, HEAD and the query POSTs of `DriveServiceClient::READ_ONLY_POST_ROUTES`) empties it; the find-or-create
    of a working copy (`DriveServiceClient::WORKING_COPY_ENSURE_ROUTE`) only when it answers a working copy this process
    has not seen (`DriveServiceClient::MAX_SEEN_WORKING_COPIES`). A new worker job (`WorkerStateResetterInterface`), a
    new request of a long-running runtime and every consumed message (`kernel.reset`) and a switch of the database
    scope (`ScopeBoundServiceStateInterface`) empty it too.
  - **Emptied when the agent's tools may have written elsewhere** (ddd-agents 2.19.0+,
    `CloudDriveProcessReadCachesInvalidatorService`): at the start of every step of a turn and after the parallel
    tool calls of a step joined from their child processes, so the model never reads its own write stale.
  - **Paths of the file states by C6 alone** (`DriveNodesService::findNodeIdByPath()`): the states come from the one
    C1 batch by node ids after it, no `GET /nodes/{id}` per path.
  - **A read commits its uncommitted source with one read of the entries** (`commitUncommittedSources()`, as the
    cards and copies do), not two.
- **feat: the drive's calls are counted by route:** `DriveServiceClient::findCallCountsOfProcess()`
  (`DriveRouteCallCounts`: sent attempts and memo hits per route since the process started). With ddd-agents 2.19.0
  or later the turn's `turnEnd` event carries them as `outboundCalls.clouddrive` (`CloudDriveOutboundCallCountsProviderService`),
  printed per turn by `app:agent:inspect <id> --outbound-calls`.

### Host / operator

- **Requires `mgamadeus/ddd-agents` 2.19.0 or newer when ddd-agents is installed** (`conflict` `<2.19.0`): only from
  2.19.0 on does the agent empty the read memo at every step start and after its forked tool calls, so an agent never
  reads its own write of a parallel tool call stale. A host without ddd-agents is unaffected.
- **The read memo is on by default.** A read of the same caller within its seconds no longer reaches the service: a
  space, a node or a path another party changed is seen after at most 10 s (spaces), 3 s (nodes, paths), or at once
  after any write of this process. Settings (`CloudDrive.settings.service`): `readMemoEnabled` (true; false switches it
  off) and `readMemoSecondsByRoute` (route template → seconds; 0 removes a route). A host that knows of a change
  made elsewhere calls `DriveServiceClient::forgetReadMemo()`. Beside ddd-agents 2.19.0 the memo is emptied at every
  step start and after each fork join, so the parallel tool calls a step ran in child processes are read fresh; with
  ddd-agents 2.18.x (no such hook) a file a child moved, renamed or deleted can still resolve to its old node in the
  turn worker until the next write of this process or for up to 3 s: set `readMemoEnabled` false there, or move
  ddd-agents along.
- **Rights in the read memo:** a grant or right revoked by another process (another pod, the admin screen of another
  host process, the service itself) can still answer from the memo for up to 3 s (nodes, paths) or 10 s (spaces, space
  queries, space keys), at most until the next step start of an agent turn, and only to the same principal with the same audience and grants it was read
  for: the memo never answers another principal, tenant or database scope. A revoke made through this process empties
  the memo at once. A host that needs every read checked against the service's current rights sets
  `CloudDrive.settings.service.readMemoEnabled` to `false` (the strict mode); `readMemoSecondsByRoute` shortens single
  routes.
- **Process state reset on a scope switch and per job:** a worker that switches database scopes (Core's
  `EntityManagerFactory::setActiveScope()`) now empties the drive caches keyed by ids of the scope database or of the
  tenant's drive (own drives by agent space, operator contexts and mount names by account, scan wait budgets, upload
  reservations, the call contexts and the operator behind an agent, the drive service's settings, space labels and
  offers, the agent's prefetched pages and remembered mounts); before, they could answer the next tenant's job with
  the same ids. The same caches are emptied per Messenger job: the client's read memo, the call contexts, the own
  drives, upload reservations, mount names and space labels before a consumed job whose handler resets the worker
  state (`WorkerStateResetterInterface`; Core's default, an `AppMessageHandler` with `RESET_WORKER_STATE_BEFORE_JOB`
  false keeps them), the agent's prefetched pages, remembered mounts, operator contexts and scan wait budgets after
  every consumed message (Symfony's `kernel.reset`). Classified in
  `config/process-state-classification.php`, enforced by `tests/ProcessStateInventoryTest.php`.
- **No floor on ddd-agents:** the provider registers only where ddd-agents' `AgentOutboundCallCountsProvider` exists
  (`CloudDriveModule::AGENT_OUTBOUND_CALL_COUNTS_PROVIDER_CLASS`, below `Services\AI\CallCounts\`), the read memo's
  invalidator only where `AgentProcessReadCachesInvalidator` exists
  (`CloudDriveModule::AGENT_PROCESS_READ_CACHES_INVALIDATOR_CLASS`, below `Services\AI\ReadCaches\`); with ddd-agents
  2.18.x (or without it) the classes are neither services nor loaded. `require` and `conflict` stay.
- **No public or protected signature changed** (`git diff v2.6.0..HEAD -- src web`: additions only). Eleven services
  gained interfaces (`ScopeBoundServiceStateInterface`, and `WorkerStateResetterInterface` or Symfony's
  `ResetInterface`): a host subclass of one of them that declares its own `reset()`, `resetStateForScopeChange()` or
  `resetWorkerStateForNewJob()` now has it called on a scope switch or per job; keep it idempotent and call the parent.
- **Route template of a working copy by key:** `DriveServiceClient::buildRouteTemplate()` names
  `PUT /spaces/{id}/workingCopies/<key>` as `PUT /spaces/{id}/workingCopies/{key}` (the request budget's message and
  the counts).

- **Narrow `previewState` / `previewKinds` when spreading generated rows into `DriveNodeListItem`:** a host whose
  generated API types give a drive row's `previewState` as `string` and `previewKinds` as `string[]` cannot spread
  such a row into the package's `DriveNodeListItem` as is, which types them as the unions `DrivePreviewState` and
  `DrivePreviewKind[]`. Map both fields to the union values (and drop unknown ones) before the spread.

## 2.6.0

### Host / operator

- **Needs `mgamadeus/ddd` 4.6:** the floor is `^4.6` (Core's `ReadyImagePreviewFileSourceInterface`); move Core with
  this release (`composer update mgamadeus/ddd-clouddrive mgamadeus/ddd -W`).
- **Chat pictures now come from the drive's derivatives:** every picture Core's file route serves for a `drive/<id>`
  reference with `variant=THUMBNAIL`, `TILE` or `PREVIEW` (the agents' image gallery, the attached files of a message,
  the viewer) is the service's READY WebP of the current released version, no longer a picture the host renders from
  the original on each request. While a derivative is pending, failed or larger than 4 MB, the host renders as before.
- **The call class `preview` needs drive server 3.5.1 for its own lane:** these reads go as `X-Drive-Call-Class:
  preview`; a drive service before 3.5.1 takes them as interactive (no own slot reserve), which works unchanged.
- **Nothing breaks:** no setting, route, right, env value or schema step; the bytes route and the drive's own preview
  URLs are unchanged.

### Added

- **The drive's previews for Core's file route:** the file source `drive` implements Core's
  `ReadyImagePreviewFileSourceInterface` (needs `mgamadeus/ddd` ^4.6, the floor is raised). `variant=THUMBNAIL`, `TILE`
  and `PREVIEW` of `/{source}/{id}/content` now answer the service's READY WebP derivative of the file's current
  released version (read through E3 and the delivery as call class `preview`, same rights and release checks as the
  bytes) instead of a picture Core renders from the original on every request; while a derivative is pending or
  absent, Core renders as before. `DriveContentStreamsService::readDerivativeContent()`. Nothing to do for a host
  beyond `composer update`.

## 2.5.1

### Host / operator

- **The fields come with drive server 3.5.1:** a ddd-clouddrive-server 3.5.1 that runs this release answers
  `meaningSkipped`, `meaningSkippedReason` and `matchedPart`; an older server leaves them out, the client reads them as
  false / null and works as before. Nothing breaks, no setting, route, right or schema step.

### Fixed

- **fix(search): the answer fields of a drive service's content search are declared** — `meaningSkipped` and
  `meaningSkippedReason` on `DriveNodesGetResponseDto` and `DriveCrossSpaceSearchGetResponseDto`, `matchedPart` on
  `DriveNodeListItem` (`MATCHED_PART_PASSAGE`, `MATCHED_PART_DESCRIPTION`), `DriveSearchResult::$meaningSkippedReason`
  (`MEANING_SKIPPED_REASON_DEADLINE`, `MEANING_SKIPPED_REASON_EMBEDDER_UNAVAILABLE`) read from the service's answer. A
  drive service serialises through these classes, so it answers the fields only with this release installed. All
  optional, false / null by default: an older service still works, nothing to change.

## 2.5.0

### Host / operator

- **New settings (`config/app/CloudDrive/settings.php`; a host whose file replaces the module's keeps the defaults
  unless it sets them):** `search.rerankDeadlineMilliseconds` `3000` (the rerank of content hits answers within it or
  the fused order stays; 0 = no deadline), `search.agentMinRerankScore` `0.5` (the agent's `findFiles` leaves out
  content hits the rerank judged below it; 0 keeps every hit).
- **Beside mgamadeus/ddd-ai** the module registers `DriveSearchPassageRerankService` (gated by
  `CloudDriveModule::PASSAGE_RERANK_SERVICE_CLASS`): the rerank's model call runs with the deadline as its timeout.
  A host that set `DriveSearchService::PASSAGE_RERANK_SERVICE_CLASS` to its own class keeps it (elapsed time is still
  checked).
- **Drive service:** works with ddd-clouddrive-server 3.5.0 and fully with 3.5.1. The client reads `meaningSkipped`
  and sends call class `preview` for previews; 3.5.0 knows neither: it sends no flag (read as false) and takes
  `preview` as interactive, both tolerated. No other change needed.
- **nginx in x-accel mode:** a preview's response carries `X-Drive-Call-Class: preview`; pass it on in the internal
  location with `proxy_set_header X-Drive-Call-Class $upstream_http_x_drive_call_class;`, else the delivery runs as
  interactive (as before).
- **No breaking change. No new route, right, cron, command or schema step.** No public or protected signature changed;
  `DriveContentStreamsService::createDeliveryResponse()` takes an optional third parameter `?string $callClass`.

- **fix(search): the agent's `findFiles` with words answers in seconds.** Each mount searched and reranked on its own
  (22–60 s over a few mounts on a drive still indexing). The first mount of a call now sends the searches of every
  space of ours side by side (`AgentDriveServiceCallsService::requestSearchCallsSideBySide()`, at most 4 at once) and
  reranks all hits ONCE; each later mount takes its page from there without a call. The rerank runs within
  `search.rerankDeadlineMilliseconds` (screen and agent; `DriveSearchService::SETTING_RERANK_DEADLINE_MILLISECONDS`);
  past it the fused order stays and nothing is said.
- **fix(search): weak hits are left out for the agent.** A content or description hit (WORDS, MEANING) the rerank judged
  below `search.agentMinRerankScore` (`DriveNodeListItem::$rerankScore`, never serialized) is dropped. A NAME hit is
  never dropped (a low score only orders it lower), and a hit without a rerank score (no ddd-ai, the rerank off or past
  its deadline, a page of one hit, beyond the rerank's candidates) always stays: the service's stemming, accent folding
  and path match stand; the place's line says "N weak hits left out", a mount with nothing left answers
  "nothing found (N weak hits left out)"; when that mount has more results the message adds "more results:
  <continuation> (pass it as continuation)", a findFiles continuation of that mount, so the agent can still page
  (ddd-agents drops the continuation of a mount that answers nothing found). The screen keeps every hit.
- **fix(search): order and match lines of the agent's hits.** Passage hits first, then name hits, then hits found by
  their facts alone (description, tags, path), which now read `matched by its description: "…"`; descriptions of found
  files are cut to 160 characters (a generation prompt is never printed whole). `matchedBy` is normalized (case,
  spaces), so a MEANING hit reads `matched by meaning`. A skipped meaning search (`meaningSkipped`,
  `DriveSearchResult::$isMeaningSkipped`, `DriveNodeListPage::$isMeaningSkipped`) is named on the place's line.
- **feat(content): previews are delivered as call class `preview`** (`DriveServiceClient::CALL_CLASS_PREVIEW`,
  `DriveContentStreamsService::findCallClassOfToken()`): THUMBNAIL, TILE, PREVIEW and thumbnail reads, on the delivery
  request, the streamed read and the x-accel answer, so the service keeps them apart from downloads and tool calls.
  A 503 for no free slot keeps its `Retry-After`.
- **fix(agents): a path ending in a number says how to name a file by number.** When a path does not resolve and its
  last segment is only digits (`drivespaces/<place>/1310`), the refusal adds "A file known by its number is
  `drive/1310`." (`CloudDriveAgentDriveStoreService::appendNumberedFileHint()`; listFiles, the reads, saveFiles,
  transfers, the Management tools, `in` of findFiles). The number is never resolved to a node.

## 2.4.0

### Host / operator

- **Floors:** `mgamadeus/ddd` `^4.4` (was `^4.3.1`); `mgamadeus/ddd-agents` `^2.13` (dev and suggest; conflict
  `<2.13.0`, was `<0.46.0`): the agent part needs `AgentDriveFile::$matchedPassage` and the match line for content
  hits, `AgentDriveFile::STATE_ABOVE_SCAN_LIMIT` and `ConversationSignalSource::keepsEachTextWhileWaiting()`. A host
  with ddd-agents moves it to 2.13 with this release. `mgamadeus/ddd-ai` `^4.4` stays suggested (the rerank of content
  hits; without it the service's order stays).
- **Drive service:** the content search (`inContent`, passages, `isContentSearchAvailable`), the previews and
  `maxScannableFileBytes` come with ddd-clouddrive-server 3.4.0 (its content index switched on); four copies side by
  side need the release after 3.4.0 (the folder lock of writes into one folder; content search below a folder too).
  Against an older service every new field stays at its default, `inContent` lands in `unsupportedFilters`, and
  `copyFiles` degrades to one copy at a time after a deadlock 500; or set `agentCopies.maxSideBySideCopies` to 1.
- **New settings (`config/app/CloudDrive/settings.php`, a host whose file replaces the module's keeps the defaults
  unless it sets them):** `agentCopies.maxSideBySideCopies` `4` (1 to 8; 1 = one copy after the other),
  `search.rerankContentHits` `true` (false keeps the service's order), `content.previewUrlWindowSeconds` `3600`.
- **No new route, right, cron, command or schema step.** The search routes take `inContent=true` and answer
  `isContentSearchAvailable` / `isMeaningSearchAvailable` and the hit fields `passage`, `page`, `matchedBy`; list items
  and file cards carry the preview fields, `tileUrl`, `previewUrl`, `latestVersionStateReasonCode` and
  `latestVersionScanLimitBytes` (the content route serves the previews). `DRIVE_VERSION_LOCKED` reaches the
  conversations only while the host runs the feed consumer, as before.
- **Breaking for direct callers of the tool:** `rescanDriveFileVersion` takes the file (`path`, a workspace path or
  `drive/<id>`) and `versionNumber`; a call with only `versionId` is refused, a `versionId` is taken only when it is a
  version of that file. `DriveFileVersionRescanRequestDto::$versionId` is now `?int` (was `int`, required), `$path` is
  required; the method `rescanDriveFileVersion()` keeps its parameters and runs only inside an agent tool call
  (`findRunningToolCallProvenance()`). No other public or protected signature changed;
  `CloudDriveAgentDriveStoreService::commitUncommittedSource()` is deprecated (kept for subclasses).
- **Web:** no peer change. The scan-limit state and the tile / preview pictures of the file manager need a release of
  `@mgamadeus/ddd-admin-ui` that reads `newestVersionReasonCode`, `newestVersionScanLimitBytes`, `tileUrl` and
  `previewUrl` (not in 0.17.0); an older one ignores them.

- **fix: a file the agent file sink writes reaches the sandbox in the same turn.** The sink (pictures of a single
  `generateImages` with `folder`, other tool-made files) never marked the sandbox's working copy for a pull, so only
  the next turn pulled them: a build script of the same turn failed with "missing picture" (a set's pictures came
  in because its end starts a new turn). A written file now marks the working copy of the context's workspace (else
  the space's newest) for a pull (`CloudDriveAgentFileSinkService::requestPullOfWorkingCopy()`), as copies and browser
  downloads did; the shell's next call pulls it, also into a folder the sink created.

- **feat: the agent's findFiles searches the content of our spaces.** With words it sends `inContent`; on a drive
  service with its content index the hits come by name, words and meaning, reranked like the screen's
  (`DriveSearchService::rerankContentHitsWhenDue()`), each hit's line ending with how it matched, its page and passage
  (`CloudDriveAgentDriveFileFinderService::applyContentMatches()`; ddd-agents with `AgentDriveFile::$matchedPassage`).
  `AgentDriveServiceCallsService::searchSpace()` reads the items and the flags `isContentSearchAvailable` /
  `isMeaningSearchAvailable`. A service without the index answers by name as before. The web types carry `passage`,
  `page`, `matchedBy` (`DriveNodeMatchedBy`) on `DriveNodeListItem` and the two flags on the search answers; the
  search screen shows the passage (`p. 3: …`) as the hit's snippet (`contentSnippetOf()`, i18n key `p. %page%: %passage%`).
- **perf: `copyFiles` sends up to 4 copies side by side by default** (`agentCopies.maxSideBySideCopies` 1 → 4,
  `CloudDriveAgentDriveStoreService::DEFAULT_SIDE_BY_SIDE_COPIES`). Needs the drive server whose writes into one folder
  lock the folder first and retry a lost deadlock (ddd-clouddrive-server, the release after 3.4.0): an older server
  answers the losing copy of parallel writes into one folder with a deadlock 500. Against it the client degrades: a
  first attempt answered 500 is sent again alone and the rest of the call goes one at a time
  (`DriveServiceClient::SIDE_BY_SIDE_DEGRADE_STATUS_CODE`).

- **fix(security): `rescanDriveFileVersion` acts only on a version of the file the call names.** It took a bare
  `versionId` that getDriveFile never showed; a model passed the version NUMBER and the tool ran the scan of, and
  answered the state of, the version with that database id of another file. It now takes the file (`path` or
  `drive/<id>`, resolved like every file tool) and `versionNumber` (none: the newest) and finds the version only among
  that file's versions (D1, under the caller's read right); an old `versionId` is taken only when it is one of them,
  any other is refused without a word about it. The answer names the file and its `vN`. The method keeps its
  parameters; the call's mounts come from the running tool call
  (`CloudDriveManagementMCPPackage::findRunningToolCallProvenance()`, overridable), outside a tool call it refuses.
- **fix: one state, one wording in getDriveFile.** The version lines come from the file's version list (D1, one call
  instead of two) and read the newest unreleased version in the head line's words (no longer `pending scan` beside
  `blocked by the scan, will not be available`; the scan-limit sentence where that is the reason); a failed scan reads
  `scan failed: rescanDriveFileVersion runs it again`, a blocked or quarantined older version says so.

- **perf: `copyFiles` sends its Drive→Drive copies as one batch.** The copies are checked one after the other, then
  sent through `DriveServiceClient::requestJsonSideBySide()` (new, with `DriveServiceCall` / `DriveServiceCalls`) and
  the versions of their records are read in ONE call instead of two per file. Side by side only up to
  `CloudDrive.settings.agentCopies.maxSideBySideCopies` (default 4 since the entry above), each copy holding a write slot of the agent file
  sink (`CloudDriveAgentFileSinkService::acquireFreeWriteSlot()`). Measured against the test server, 12 files: 104 → 81
  drive calls, 9.2 s → 6.5 s; 33 files: 272 → 207 calls. Parallel copies into one folder deadlock in the current drive
  service before its folder lock (PostgreSQL 40P01 on the folder's row, answered 500): the client then degrades to one
  copy at a time (see the entry above).
- **feat: a version above the drive's scan limit is named at save.** With a service that sends `maxScannableFileBytes`
  on `/settings`, a commit lists `lockedLines` (`path vN: 66.6 MB is above the scan limit of 25 MB: this version stays
  locked and the owner keeps seeing v1. Make the file smaller …`, also in `buildSummaryLine()`), the agent file sink
  refuses with that sentence, and the drive store reads `above the scan limit` (ddd-agents with
  `AgentDriveFile::STATE_ABOVE_SCAN_LIMIT`). `DriveScanLimitBreach`, `DriveServiceSettingsService::findScanLimitBreach()`.
  No limit known (older service): unchanged. The list item carries `latestVersionStateReasonCode` and
  `latestVersionScanLimitBytes`.
- **feat: a locked version reaches the conversation that wrote it.** The feed's `BLOCKED` event becomes one signal
  `DRIVE_VERSION_LOCKED` (owes work) in each conversation whose file changes name the version, exactly once per
  conversation and version (`DriveAgentVersionLocksService`). Host: nothing to do beyond running the feed consumer;
  `DRIVE_VERSION_LOCKED` is NOT in `CLOUD_DRIVE_SIGNAL_SOURCES_THAT_OWE_NO_WORK`. Each locked version waits in its own
  row while a turn runs (`CloudDriveConversationSignalSource::keepsEachTextWhileWaiting()`, ddd-agents 2.13): before,
  a second version locked during a turn replaced the first one's note, which then never reached the model.

- **perf: `showFiles` and `copyFiles` commit the sandbox's saved changes once per call.** `findDriveFiles()` and
  `saveDriveFiles()` flushed the live sandbox and committed once per own-drive path (two flushes and a commit per
  file); now `CloudDriveAgentDriveStoreService::commitUncommittedSources()` flushes once and commits all named paths
  with a saved change in one commit, and the spaces of the mounts are read once per call. Measured against the test
  server with 12 uncommitted pictures and a 0.3 s sandbox flush: `showFiles` 16.7 s → 5.8 s (24 → 2 flushes, 96 → 41
  drive calls), `copyFiles` 17.6 s → 12.3 s (148 → 104 drive calls). The commit never waited for the virus check
  (asynchronous ingest): the cards show `pending scan` and follow the check as before. A conflict or refusal of the
  commit still refuses that one copy. `commitUncommittedSource()` is deprecated (kept for subclasses).
- **feat: content search of our spaces.** With a drive service that has the content index, `inContent=true` on
  `GET /spaces/{id}/search` and `GET /search` searches the files' text. Each hit (`DriveNodeListItem`) carries
  `passage` (the text around the hit, foreign text), `page` (1-based, null when unknown) and `matchedBy`
  (`MATCHED_BY_MEANING`, `MATCHED_BY_WORDS`, `MATCHED_BY_NAME`); the answer carries `isContentSearchAvailable` and
  `isMeaningSearchAvailable` (`DriveSearchResult`, `DriveNodeListPage`, `DriveCrossSpaceSearchGetResponseDto`,
  `DriveNodesGetResponseDto`; default false). An older service sends none of it and keeps `inContent` in
  `unsupportedFilters`.
- **feat: rerank of content hits.** The service answers content hits in fused order; the client reranks the whole page
  with mgamadeus/ddd-ai's `AIPassageRerankService::rerankPassageIndices()` when installed
  (`DriveSearchService::rerankContentHitsWhenDue()`, used by `searchReadableSpaces()` and both admin search routes;
  the per-space route orders `driveNodes` alike, `orderNodesLikeItems()`). Only for `inContent=true`, a content
  answer and at least 2 hits; hits the rerank leaves out keep their fused order after the ranked ones, a failure
  keeps the fused order, nothing throws. Host hooks: `rerankContentHits()`, `buildRerankPassageText()`,
  `findRerankedPassageIndices()`, `getPassageRerankService()`, `isContentHitRerankEnabled()`.
- feat(web): **the drive screen shows a version above the size limit of the malware check as its own state**, not as
  "New version refused: type not allowed" with the raw English reason. `driveFileViewOf()` fills the file manager's
  `newestVersionReasonCode` and `newestVersionScanLimitBytes` (`@mgamadeus/ddd-admin-ui` 0.18: badge "New version
  locked: too large for the malware check", a calm sentence and "Limit of the malware check: <size>") from the list
  item's `latestVersionStateReasonCode` / `latestVersionScanLimitBytes` when the service sends them, else from the
  readable reason `scan limit: … (limit <n> bytes, …)` (`driveNewestVersionReasonOf()`). An older file manager ignores
  the two fields.
- **feat: previews of pictures.** With a drive service that makes previews, a list item of a released picture carries
  `previewState`, `previewKinds`, `previewVersionId`, `previewPlaceholder`, `previewWidth`, `previewHeight`; with READY
  previews its `thumbnailUrl` is the 320 px WebP preview (JPEG, PNG, GIF, WebP; a HEIC or SVG picture gets no thumbnail,
  as before, since a screen would open its original inline) and the new `tileUrl` / `previewUrl` the 960 / 2048 px ones
  (`DriveHostUrlsService::applyPreviewUrlsToListItem()`, `DriveHostUrlsService::mintPreviewUrl()`). A preview URL's token carries the
  kind (`DriveContentToken::$derivativeKind`, claim `d`) and stays the same for half of `content.previewUrlWindowSeconds`
  (default 3600), valid at least that long; the fetch sends `derivative` and `cacheUntil` to E3, so the browser keeps the
  picture for the window. Items without READY previews keep the thumbnail of the original. Web types:
  `DrivePreviewState`, `DrivePreviewKind` and the new fields of `DriveNodeListItem`.

  File cards (`DriveFileCard`) carry the same preview fields and get `tileUrl` / `previewUrl` too
  (`DriveHostUrlsService::applyPreviewUrlsToFileCard()`). The web parts hand `tileUrl` / `previewUrl` on to the file
  manager (`@mgamadeus/ddd-admin-ui` with tile and preview pictures draws them), to the agents' `DriveFiles` cards, to
  the folder card's thumbnail row and to the file canvas.

  A screen shows `previewPlaceholder` while the thumbnail loads and reserves the tile's aspect from `previewWidth` /
  `previewHeight`.

## 2.3.0

- **fix: the minute's request budget is told apart from no free slot, and one process cannot burn it in a loop.** A
  sandbox claim that read a blob and a grant per file sent about 20 calls a second for minutes and used up the
  tenant's `requestsPerMinute` (1,200 per pod) for every process of the host; its refusals read as "no free slot"
  and were retried for 20 s, which cannot help within the minute. Now a 429 with `X-Drive-Refusal: rate` or
  `REQUEST_RATE_EXCEEDED` (ddd-clouddrive-server 3.4+, `DriveServiceClient::isRequestRateAnswer()`) says "The drive's
  request budget for this minute is used up; nothing was changed. Retry in about N s" with the server's `Retry-After`
  (`DriveServiceUnavailableException::REASON_REQUEST_RATE_EXCEEDED`, `DriveServiceUnavailableException::isRequestRateRefusal()`)
  and is waited for once only when the minute ends within the wait budget. A process sends at most
  `service.requestBudgetPerMinute` calls per minute (600, 0 = none); the next is refused before it is sent with
  `DriveServiceUnavailableException::REASON_REQUEST_BUDGET_EXCEEDED`, naming its most frequent routes ("GET
  /system/blobs/{id} ×412 …"); an operation caps itself with `DriveServiceClient::runWithRequestCeiling()`. Both are
  transient refusals with a retry hint, so ddd-agents answers the tool call "busy, retry in N s".
- **feat: restore grants of many blobs in one call** (`DriveContentGrantsService::createWorkspaceRestoreGrants()`,
  `DriveRestoreGrants`; I14B of ddd-clouddrive-server 3.4+, up to 1000 blobs per call; against an older server one I14
  call per blob, remembered per process). The sandbox's drive store uses it for claims, pulls and `drive get`.
- **Host / operator:**
  - New setting `service.requestBudgetPerMinute` in `config/app/CloudDrive/settings.php` (600; 0 = none): the drive
    calls one process may send per minute. A host whose settings file replaces the module's keeps the default unless
    it sets it. Raise it for a process that legitimately sends more (a bulk import command); keep it below the
    tenant's `limits.requestsPerMinute` on the service (per pod; a tenant without it has no limit) so one process
    cannot use up the minute for every process of the host.
  - With ddd-clouddrive-server 3.4.0+: a rate refusal (`X-Drive-Refusal: rate`) is told apart from no free slot and
    not retried within the minute; claims and pulls of a sandbox use I14B (one call per 1,000 blobs). Against an older
    server: I14B is an unknown route, the client falls back to one I14 call per blob (remembered per process), and a
    rate refusal still looks like no free slot (waited for within `transientRefusalWaitSeconds`). Update the server
    first for the full effect; the order is free.
  - The server's own nginx configuration must carry the `rate` branch (server 3.4.0 › Rollout / Upgrade), else a rate
    refusal arrives as 403.

## 2.2.0

- **fix: a busy drive is waited for, and its refusal reads as "busy, retry in N s", not as an internal error.** A wave
  of an agent's tool runs storing pictures (12 at once) beside the person's tile reads used up the drive service's
  slots; the agent's shell then failed three times as "an internal error occurred … will most likely fail again", the
  model gave up, and `app:clouddrive:feed:consume` logged CRITICAL for two minutes.
  - `DriveServiceClient` waits for a busy or restarting service past `maxAttempts` (429 no free slot, 502, 503 but
    `TENANT_UNAVAILABLE`, 504: `DriveServiceClient::WAIT_BUDGET_STATUS_CODES`, `isWaitedForPastMaxAttempts()`) with the
    doubled pause, at least the service's `Retry-After`, ±20 % jitter (`computeTransientRefusalDelayMilliseconds()`),
    up to `service.transientRefusalWaitSeconds` (20) in a worker or command and `transientRefusalWaitSecondsInWebRequest`
    (2) in a web request (`getTransientRefusalWaitBudgetMilliseconds()`). A seekable stream body is sent again from
    where it started (`findRewindPositionOfContent()`): the agent file sink's PUT is retried now; an iterable still is
    not.
  - A transient refusal (`isTransientRefusalAnswer()`, `isGatewayRefusalAnswer()`) always carries a retry hint
    (`DriveServiceUnavailableException::$retryAfterSeconds`; the service's `Retry-After`, else
    `service.transientRefusalRetryAfterSeconds`, 5; also when the service is not reachable) and says so to its caller:
    "The drive is busy right now (no free slot for this call, still after waiting 20 s); nothing was changed. Retry
    this call in about 5 s." (`describeTransientRefusalForCaller()`); a 502/504/other 503 keeps the service's text and
    gets the hint. `DriveServiceUnavailableException::isTransientRefusal()` tells it from a refusal that needs a fix
    (not configured, transfer credential, 401, 411, 415: no hint). The host's routes answer it as 503 with
    `Retry-After`; ddd-agents answers a tool call that ends in it as a temporary refusal with that hint (ddd-agents'
    own change).
  - Every call names its class for the service's gateway: `X-Drive-Call-Class: interactive` from a web request,
    `background` from a worker or command (`DriveServiceClient::HEADER_CALL_CLASS`, `findCallClass()`); with
    ddd-clouddrive-server 3.3.0+ each class keeps a reserve of the slots the other class cannot take, so tool runs and
    the person's tile reads never starve each other. An older server ignores the header.
  - The agent file sink takes one of the host's write slots before it writes
    (`agentFileSink.maxConcurrentWrites`, 4; waits up to `agentFileSink.writeSlotWaitSeconds`, 60, then writes without
    one; cache locks across the host's processes: `CloudDriveAgentFileSinkService::acquireWriteSlot()`,
    `releaseWriteSlot()`, `DriveAgentFileSinkWriteSlot`). The slot covers only the write's short calls: the complete
    no longer waits for the scan inside the call (which held a service slot for up to `scanWaitSeconds`); the sink
    reads the scan state afterwards, outside the slot, every second up to `scanWaitSeconds`
    (`waitForScanOfStoredFile()`), so a slot turns over in seconds. Waiting stores look again after a growing pause
    (250 ms more per look, at most 1 s). Sized and tested for a host with dozens of turn workers: a wave of 34
    concurrent writer processes all get a slot within the default wait, never more than 4 at once; 20 concurrent
    callers get through a drive that takes 4 calls at once within the client's wait budget
    (`tests/Unit/Concurrency/DriveWritesUnderLoadTest.php`).
  - `app:clouddrive:feed:consume`: a busy service is a warning, no uncaught exception (the console logged CRITICAL): a
    single run fails and says so, a worker says so once and waits with a growing pause
    (`DriveFeedConsume::computeBusyServicePauseSeconds()`, `MIN_BUSY_SERVICE_SLEEP_SECONDS`,
    `MAX_BUSY_SERVICE_SLEEP_SECONDS`). An event whose handler meets a busy drive counts no attempt and is never
    dead-lettered for it.
  - web: a folder card's thumbnail that failed to load is tried again after 2, 5 and 10 s, its file type shown meanwhile
    (`THUMBNAIL_RETRY_DELAYS_MS`, `thumbnailRetryDelayMsOf()`).
- **Host / operator:**
  - Steps: none. New settings in `config/app/CloudDrive/settings.php` (a host whose settings file replaces the
    module's keeps their defaults unless it sets them): `service.transientRefusalWaitSeconds` (20; 0 restores the old
    retries, `maxAttempts` only), `service.transientRefusalWaitSecondsInWebRequest` (2),
    `service.transientRefusalRetryAfterSeconds` (5), `agentFileSink.maxConcurrentWrites` (4, 0 = no limit; keep it
    well below the service's background slots) and `agentFileSink.writeSlotWaitSeconds` (60). The write slots need a
    cache that holds locks (Redis, else APCu); without one there is no limit.
  - New request header `X-Drive-Call-Class: interactive|background` on every call to the drive service. A gateway or
    proxy in front of the service must pass it through. ddd-clouddrive-server 3.3.0+ keeps a slot reserve per class;
    an older server ignores the header and works as before (no reserves, every other change of this release applies).
  - Busy refusals reach the host's routes as 503 with `Retry-After`; the feed consumer logs a warning, not CRITICAL.

## 2.1.0

- **feat: the drive's sink of files the agent's tools make** (`CloudDriveAgentFileSinkService`, ddd-agents'
  `AgentFileSink`, registered only beside that port: `CloudDriveModule::AGENT_FILE_SINK_CLASS`). The file lands in the
  own drive of the call's agent space (an eval case's scratch drive) in the visible folder it names, under a free name,
  origin AGENT, the drive's scan waited for up to `scanWaitSeconds`, description and tags set; hidden folders and `..`
  are refused. USER as the operator, SYSTEM `system:agent-file-sink` for a scratch drive. First user: ddd-agents' image
  tools (`Agent.ImageGeneration`, needs the ddd-agents release with the `AgentFileSink` port); with an older ddd-agents
  the sink is not registered and nothing changes.
- Host steps: none for the drive; the image tools' own steps (skill binding, right `useImageGeneration`, folder
  setting `AI.agentImageGeneration.folderName`, default `AI images`) are in ddd-agents' changelog.
- Not yet supported: the AI mark of a picture that carries a provider's C2PA manifest (the ingest reads XMP, not C2PA:
  `aiImageKind` stays null for OpenAI's PNGs; tags and description mark them), recording these writes as the
  conversation's file changes.
- docs: knowledge check exception for `AgentsLink` (a component of `@mgamadeus/ddd-agents`).

## 2.0.0

- **fix(client)!: `DriveServiceUnavailableException` is a 503, not a 500.** It now extends Core's
  `ServiceUnavailableException` (was `InternalErrorException`); requires `mgamadeus/ddd` `^4.3.1`. Class name,
  `reasonCode` and the `REASON_*` constants are unchanged; `DriveTenantUnavailableException` stays its subclass.
  - Every unavailable case answers 503 on the host's routes: no answer (`SERVICE_UNREACHABLE`), 5xx, a gateway's 429 /
    408, 401, 403 `TRANSFER_CREDENTIAL`, 503 `TENANT_UNAVAILABLE` and a missing configuration of this host
    (`SERVICE_NOT_CONFIGURED`). `Retry-After` is passed on when the service sent one with a 429 or 503
    (`DriveServiceUnavailableException::$retryAfterSeconds`, moved up from `DriveTenantUnavailableException`, still
    public); a missing configuration and a transfer credential carry none (they need a fix, not time).
  - A missing configuration (`CLOUDDRIVE_SERVER_URL`, `CLOUDDRIVE_SERVER_API_KEY`, `CLOUDDRIVE_CONTEXT_PRIVATE_KEY`, the
    extra headers) is a setup step: written to the issues log once per process and message at WARNING and marked as
    logged, so the issues capture no longer records a CRITICAL issue per request
    (`DriveServiceUnavailableException::isServiceNotConfigured()`).
  - **Host step:** code that catches `InternalErrorException` to handle a drive outage catches
    `DriveServiceUnavailableException` (or Core's `ServiceUnavailableException`) instead. A host whose access hook
    (`throwForbiddenUnlessCloudDriveAccessAllowed()`) or controller answers its own "drive not configured" can drop
    it: the routes answer 503 `SERVICE_NOT_CONFIGURED` by themselves.
- **docs(web):** the file screen imports the lucide icon `FolderUser`: hosts need `lucide-react` within the peer range
  `>=1.57.0 <2` (a host on lucide-react 0.x fails to build the screen).

## 1.1.0

- **feat(client): multi-tenant drive service** (`mgamadeus/ddd-clouddrive-server` 3.0); works against single-tenant
  servers 2.x unchanged; no new setting or env variable. No host step.
  - A 503 `TENANT_UNAVAILABLE` is the new `DriveTenantUnavailableException` (subclass of
    `DriveServiceUnavailableException`, `retryAfterSeconds`, HTTP 503 on the host's routes), never retried inside the
    call (`DriveServiceClient::isRetriedWithinTheCall()`); the outbox stops its run after the first such answer and
    waits for `Retry-After` (`DriveOutboxSendResult::$isTenantUnavailable`); the feed consumer's cron run fails naming
    it, a worker waits and reads on (`DriveFeedConsume::MIN_TENANT_UNAVAILABLE_SLEEP_SECONDS`).
    `DriveServiceUnavailableException::REASON_SERVICE_NOT_CONFIGURED` / `REASON_SERVICE_UNREACHABLE` name the existing
    codes.
  - The context registration (A1) keeps the `Retry-After` of its 503 `TENANT_UNAVAILABLE` (and reads a gateway refusal
    behind a 403 as that refusal) like every other call.
  - A 403 `TRANSFER_CREDENTIAL` (the host was given the broker's `TRANSFER` credential) is a configuration error of the
    host: `DriveServiceUnavailableException` with `DriveServiceUnavailableException::REASON_TRANSFER_CREDENTIAL`
    (`DriveServiceClient::isTransferCredentialAnswer()`), 500 on the host's routes, the message naming
    `CLOUDDRIVE_SERVER_API_KEY`; not a `DriveServiceForbiddenException` as if the caller lacked a right.
  - Outcome-only scan verdicts: `DriveBlob::findReadableStateReason()` / `buildReadableStateReason()`
    (`STATE_REASON_TEXTS_BY_CODE`) for an answer without the scanner's finding; the browser sink says "found malware",
    connected-drive intake refusals no longer end in an empty reason.
  - A queued rescan reads as PENDING (`DriveBlob::findStateOfRescanAnswer()`); `rescanDriveFileVersion` says the result
    comes later.

- **fix(outbox):** a 403 `TRANSFER_CREDENTIAL` is retried like a 401 (`DriveOutboxService::isRetryable()`): an entry
  (a connected drive's erase included) waits for the host's credential fix instead of being given up at once.

## 1.0.7

- **Compatibility:** works beside `mgamadeus/ddd-agents` 2.0 (Composer dev range `^1.0 || ^2.0`, npm peer range of
  `@mgamadeus/ddd-agents` `>=0.17.0 <3`); the drive uses nothing 2.0 removed. No host step.
- **docs:** README and skill `ddd-module-clouddrive-specialist` (installation step 8) name the npm range of
  `@mgamadeus/ddd-agents` 0.17 up to 2.x. No host step.

## 1.0.6

- **fix(cache):** the client's cache keys and locks of database data carry the active database scope
  (`EntityManagerFactory::getActiveScopeCacheKeyPrefix()`, 16 hex characters of its hash): the cached root path and
  root ancestors of an external drive, the completion lock of an external upload, the `clouddrive_outbox_send` lock and
  the `clouddrive_feed_consume_<consumer>` locks. A process that switches tenant databases never reads another
  tenant's cached path, and one tenant's sender or consumer no longer blocks another's. Without an active scope every
  key is byte-identical to before. Requires `mgamadeus/ddd` ^4.1.0. No host step.

## 1.0.5

- chore: re-release of 1.0.4 without changes. The tag push of v1.0.4 did not start the release workflow, so 1.0.4 is on Packagist only, not on npm.

## 1.0.4

- fix(client): direct calls retry the refusals of the drive server's web gateway (1.1.0): 429 (over a limit, no free
  slot) and 408 (a body too slow), like 502/503/504, with `service.maxAttempts` and `Retry-After` in seconds (at most
  10 s, `DriveServiceClient::MAX_RETRY_DELAY_MILLISECONDS`); `DriveServiceClient::RETRYABLE_STATUS_CODES`. Only calls
  that may be sent again: GET, HEAD, a call with an operation key, a PUT of a body in memory. A streamed body (a
  resource or an iterable) is never sent again, also not on 502–504 when the call carries an operation key. The
  browser file sink sends a part again on 429 and 408 too (`CloudDriveBrowserFileSinkService::RETRYABLE_GATEWAY_STATUSES`).
  A 403 with the gateway's `X-Drive-Refusal: 429` / `503` counts as that status (`DriveServiceClient::HEADER_REFUSAL`,
  `findEffectiveStatusCode()`); the server's nginx maps it, so a caller sees it only past that nginx.
- fix(outbox): a 4xx that no retry changes gives the entry up at once and reports it to the issue log: every 4xx other
  than 401, 408, 409 `OPERATION_IN_PROGRESS`, 425 and 429 (`DriveOutboxService::RETRYABLE_CLIENT_ERROR_STATUSES`,
  `isPermanentClientErrorStatus()`). **Behaviour change:** up to 1.0.3 a 410, 411, 415, 422 (every 4xx the client
  raises as `DriveServiceUnavailableException`, i.e. without an exception of its own) was retried for 24 hours; from
  1.0.4 such an entry is `GAVE_UP` on its first attempt and logged at once. 400, 403, 404 and a 409 of another reason
  gave up at once already. Still backed off for up to 24 hours: no answer, 5xx, 429, 408, 425, 409
  `OPERATION_IN_PROGRESS`, an unknown route or method (a release skew), and 401 (the host's credential or context key
  refused: a configuration fix or a finished key rotation ends it, so a revoke's erase is not lost). Host steps: none;
  a host that watched for entries failing over 24 h sees a permanent 4xx in the issue log right away.
- fix(client): a huge or infinite `Retry-After` (`1e400`, twenty digits) waits the 10 s cap; up to the candidate it
  wrapped around in the cast to int and the retry was sent at once
  (`DriveServiceClient::computeRetryDelayMilliseconds()`).

## 1.0.3

- fix(web): the optional peer range of `@mgamadeus/ddd-agents` admits the 1.x line (`>=0.17.0 <2`); with ddd-agents 1.x installed, npm refused the old `<1` range. Host steps: none.

## 1.0.2

- fix(storage-facts): when the drive service does not answer its settings, the place `describeStorage` shows says
  "unknown right now (the drive service did not answer its settings: HTTP 503)", with the HTTP status or else the
  exception's class name, no longer the exception's message (up to 200 characters). ddd-agents from 1.1.2 trusts that
  tool result and no longer screens it, so no text of the service reaches the model there
  (`CloudDriveStorageFactsProviderService::buildSettingsFailureReason()`, protected). No host change.
- fix(agent): `trashDriveFiles` refuses a path in a read-only mount (ours or a connected drive's) in its first pass too,
  with the unknown paths: a call whose later path lies in a read-only mount trashes nothing (up to 1.0.1 the paths
  before it were trashed already). The owner's consent is still asked path by path right before each trash. No host
  change.
- fix(agent): in an agent's evaluation run `trashDriveFiles` trashes files of the case's scratch drive only. The run
  is known by the scratch drive `evalScratch:<workspaceKey>` of the call's workspace key
  (`CloudDriveAgentDriveStoreService::findScratchDriveSpaceOfCall()`); a path in any other drive (a mount the case keeps
  writable with `writableMounts`, a connected drive, a `drive/<id>` of another space) refuses the whole call with
  "… is not in the scratch drive of this evaluation … Nothing was trashed." before anything is trashed
  (`CloudDriveManagementMCPPackage::isTrashAllowedInEvalRun()`, `buildEvalTrashRefusal()`). Up to 1.0.1 a writable
  mount of the case took the trash too. Calls of the eval harness itself (`isEvalHarnessCall`) and every run outside an
  evaluation are unchanged. Every path of a `trashDriveFiles` call is now resolved (and checked against the scratch
  drive) before the first trash, so an unknown path or one outside the scratch drive no longer leaves the paths before
  it trashed. An eval case that trashed in a `writableMounts`
  space: trash in the scratch drive, or let the harness's after steps clean up.
- docs(agent): a file waiting for its malware scan is renamed and moved like any other. Neither `organizeDriveFiles`
  nor the drive service's move route refuses it: the move changes the node only, the version and its blob keep their
  state, no content is read, and the scan's result applies to the file under its new name and place. The tool's
  description and the skill `CloudDrive.Management` say so; an integration test against the drive service covers it.
- test(working copies): an integration test against the real drive service writes into another space first, pulls and
  acknowledges a working copy, writes again and expects the next pull to find the file with the cursor at the space's
  sequence (`WorkingCopiesIntegrationTest`). It fails on a drive service up to 1.0.1, whose feed answered a change event
  id as the cursor; the fix is ddd-clouddrive-server's. Client code unchanged.

## 1.0.1

- fix(agent): a `copyFiles` copy into the own drive reaches the sandbox in the same turn. The copy was written with
  the working copy key of the call's sandbox, and the drive's change feed leaves out what a working copy wrote itself
  (its runner holds those files), so the sandbox never got the copy (`drive get`: `no drive file at this path`) until
  a new claim; nor was its working copy marked for a pull. A copy now carries no working copy key
  (`CloudDriveAgentDriveStoreService::buildCopyWriteFields()` keeps its signature; its second parameter is deprecated
  and ignored, the store passes null; callers and overrides need no change), and after the copies the call's working
  copy is marked for a pull
  (`CloudDriveAgentDriveStoreService::requestPullOfOwnWorkingCopyOfCall()`). A web download of the browser sink needs
  ddd-agent-sandbox's pull fix of the same day (the content released during the pull went out without its sha256).

## 1.0.0

**BREAKING: major release 1.0.0.** Every environment variable of the drive client has a new name, and no setting is
read from the environment any more. Old names are not read beside the new ones: no alias, no fallback. Requires
`mgamadeus/ddd` 4.0 (its own env renames: Core's CHANGELOG) and the drive service `mgamadeus/ddd-clouddrive-server`
1.0 (its side of the same keys is renamed too). The renames ship in `renames.json` (kind `envVar`);
`vendor/bin/ddd-renames` finds and rewrites them in an application.

- **Renamed env variables** (secrets and platform values, read from the environment only):

  | Old | New |
  |---|---|
  | `CLOUDDRIVE_SERVER_BASE_URL` | `CLOUDDRIVE_SERVER_URL` |
  | `CLOUDDRIVE_SERVER_CREDENTIAL` | `CLOUDDRIVE_SERVER_API_KEY` (also the variable the host's nginx reads in `x-accel` mode) |
  | `CLOUDDRIVE_CONTEXT_SIGNING_KEY` | `CLOUDDRIVE_CONTEXT_PRIVATE_KEY` |
  | `CLOUDDRIVE_RUNNER_BASE_URL` | `CLOUDDRIVE_RUNNER_URL` |
  | `CLOUDDRIVE_SERVER_CLIENT_CERT` | `CLOUDDRIVE_SERVER_CLIENT_CERT_FILE` |
  | `CLOUDDRIVE_SERVER_CLIENT_KEY` | `CLOUDDRIVE_SERVER_CLIENT_KEY_FILE` |

  Unchanged: `CLOUDDRIVE_CONTEXT_KEY_ID` (the `kid` is replaced together with the private key, so it stays an env key
  beside it).
- **Env only, the config keys are gone:** `CloudDrive.settings.service` `url`, `credential`, `contextKeyId`,
  `contextSigningKey`, `runnerBaseUrl`, `clientCertificatePath`, `clientKeyPath` are no longer read from the config
  file; `DriveServiceClient::getSetting()` reads them from `DriveServiceClient::ENVIRONMENT_VARIABLES` only (an empty
  variable counts as not set). `DriveServiceClient::setSettings()` still replaces everything, these names included
  (tests, a second service).
- **Settings only, the env overrides are gone:** `CLOUDDRIVE_HOST_ID` (now `CloudDrive.settings.service.hostId` only),
  `CLOUDDRIVE_SERVER_EXTRA_HEADERS` (`service.extraHeaders` only), `CLOUDDRIVE_DELIVERY_MODE`
  (`content.deliveryMode`), `CLOUDDRIVE_ACCEL_INTERNAL_PREFIX` (`content.accelInternalPrefix`). Removed with them:
  `DriveContentStreamsService::DELIVERY_MODE_ENVIRONMENT_VARIABLE` and `::ACCEL_INTERNAL_PREFIX_ENVIRONMENT_VARIABLE`,
  and the entries `hostId` and `extraHeaders` of `DriveServiceClient::ENVIRONMENT_VARIABLES`.
- **Added (`CloudDrive.settings.service.extraHeaderEnvironmentVariables`):** header name → the environment variable that
  holds its value, for a secret header such as a gateway token (a config file never holds a secret). A named variable
  that is unset or empty fails the call with `SERVICE_NOT_CONFIGURED`.
- **Tests:** the suite no longer sets `LAZYLOAD_DEFAULT_REPO_TYPE` (Core 4 defaults to `DB`); the integration harness
  starts the drive service with its 1.0 env names and `APP_STAGE=test` (the service's stage files of the suites).

Host steps:

1. **Rename the env variables** in `.env`, `.env.local`, CI and container values and the secret manager entries after
   the table (`vendor/bin/ddd-renames` lists the hits in the repository, `--apply` writes them; the cluster and the
   secret manager by hand). The host's nginx location of `x-accel` mode reads `CLOUDDRIVE_SERVER_API_KEY` now.
2. **Move the secrets and platform values out of `config/app/CloudDrive/settings.php`:** a committed `url`,
   `credential`, `contextKeyId`, `contextSigningKey`, `runnerBaseUrl`, `clientCertificatePath` or `clientKeyPath` is
   no longer read; set `CLOUDDRIVE_SERVER_URL`, `CLOUDDRIVE_SERVER_API_KEY`, `CLOUDDRIVE_CONTEXT_KEY_ID`,
   `CLOUDDRIVE_CONTEXT_PRIVATE_KEY` (and `CLOUDDRIVE_RUNNER_URL`, the client certificate files where used) instead.
3. **Move the settings that lived only in the environment into config:** `CLOUDDRIVE_HOST_ID` →
   `service.hostId`, `CLOUDDRIVE_SERVER_EXTRA_HEADERS` → `service.extraHeaders` (a secret header value →
   `service.extraHeaderEnvironmentVariables`), `CLOUDDRIVE_DELIVERY_MODE` / `CLOUDDRIVE_ACCEL_INTERNAL_PREFIX` →
   `content.deliveryMode` / `content.accelInternalPrefix` (a stage file for a value per stage), then delete the env
   lines.
4. **Update the drive service to 1.0 in the same step** (its env names: its CHANGELOG): the key pair and the API key
   keep their values, only the names change.
5. **Leave no renamed key empty:** an empty value counts as not set; the first drive call answers
   `SERVICE_NOT_CONFIGURED` naming the missing variable.

## 0.18.2

- fix(agent): own material reads the same in every tool. `getDriveFile` and the result of `copyFiles` (a copy into a
  space of this store, `CloudDriveAgentDriveStoreService::saveDriveFiles()`) now mark the conversation's own download or
  copy like `listFiles` and `findFiles` (`CloudDriveAgentDriveStoreService::markOwnMaterialOfCall()`). Before,
  `getDriveFile` said `written by a third party` for the agent's own web download, and a copy said `written by a third
  party` in its own result but `yours, made in this conversation …` in the next listing.

## 0.18.1

- **Feature (agent): own material in listings.** `listFiles` and `findFiles` mark a file `written by a third party`
  that the conversation itself downloaded or added (the record of its file changes) as its own:
  `your web download of this conversation (content from the web)` for a web download, else `yours, made in this
  conversation (content written by a third party)` (`CloudDriveAgentDriveStoreService::markOwnMaterialOfCall()`, the
  record read once per page via `CloudDriveAgentFileChangesService::findOwnMaterialSourcesOfConversationOfCall()`).
  Uses the ddd-agents constants where they exist (0.50.x), the same texts before.

## 0.18.0

- **Breaking (hosts):** the ddd-agents floor is now 0.46.0 (Composer `conflict` `<0.46.0`): the drive tools report
  their outcomes through ddd-agents 0.46. A host updates ddd-agents in the same step.
- **Feature (agent): the drive's part of the conversation view of the agent's work.** Needs the release of ddd-agents
  after 0.45.0 with the conversation files ports; below it nothing registers (`…\ConversationFiles\`,
  `CloudDriveModule::AGENT_CONVERSATION_FILES_CLASS`).
  - `CloudDriveAgentConversationFilesRecorderService` (`AgentConversationFilesRecorder`): the files of one download
    slice become `DOWNLOADED` changes of source `WEB` with mount kind, space and node of each stored path (read as the
    download's operator), source address, background job, file role, size, hash and type, written in one call through
    `AIConversationFileChangesService::recordFileChangesOfOrigin()`. A file whose space or node cannot be read keeps its
    path; it is never dropped.
  - `CloudDriveAgentConversationFileStatesProviderService` (`AgentConversationFileStatesProvider`): the scan states of
    a conversation's files for the signed-in reader under the reader's own drive rights (RELEASED, PENDING_SCAN,
    BLOCKED, QUARANTINED, MISSING, with reason, node and space); one rights call and one node list per readable space
    per page. A file outside the reader's rights is answered as not visible; with ddd-agents'
    `AI.conversationFiles.scanStateForEveryReader` on (its default) such a file gets ONLY its scan state by a
    state-only system read (`STATE_ONLY_SYSTEM_JOB`, entity rights restored in `finally`): no node, no space, no
    reason, so no link, preview or download. Never throws.
  - Before the host ran ddd-agents' additive DDL of the file changes the recorder still writes every row, without
    source address, background job and role (ddd-agents probes the columns).
  - The Management write tools (organize, trash, restore, create folder, commit) report an outcome (`files.<verb>`,
    target FILE/FOLDER, counts `files`/`folders`, file references; a commit's conflicts, refusals and unreleased
    versions as issues). The model's answer is unchanged.

## 0.17.6

- feat(agents): `trashDriveFiles` trashes a FILE the conversation made itself (its delegation tree's file changes
  added or downloaded it: `CloudDriveAgentFileChangesService::isNodeMadeInConversationOfCall()`) without the owner's
  consent, also in a space that asks first; the answer says "(made in this conversation)". Folders, others' files and
  connected drives keep the consent step; a read-only mount still refuses. `CloudDrive.Management`: own intermediate
  material is deleted without asking once nothing depends on it.

## 0.17.5

- feat(storage): beside ddd-agents with the storage port (0.45.0 and later), the drive states its places for
  `describeStorage` (`CloudDriveStorageFactsProviderService`) LIVE from the drive service's settings: normal folders
  (kept until someone deletes them), each system folder of `systemFolders` (hidden, its `expiryDays` and `scan`;
  `.agent` without expiry is said to be kept and cleaned up by nobody), the trash and older versions of the own
  drive's space kind, mounted spaces and connected drives; a service that does not answer is stated as unknown.
- docs(skill): `CloudDrive.Management` no longer names `work/`'s 7 days; it names `.agent/` and `describeStorage`.

## 0.17.4

- **Fix (agent): a file the scan refused is no longer shown to the agent as waiting for its scan.**
  `CloudDriveAgentDriveStoreService::buildAgentDriveFile()` sets `AgentDriveFile::$state` from the constants of
  ddd-agents 0.40.0: an unreleased newest version is `STATE_QUARANTINED` when the malware scan found something,
  `STATE_BLOCKED` when the type policy or the scanner's size limit refused it, else `STATE_PENDING_SCAN`; content of a
  third party is `STATE_WRITTEN_BY_THIRD_PARTY`. The model reads "blocked by the scan, will not be available" instead of
  "pending scan" and stops waiting for such a file. The scan state is read from the drive service (one call per listed
  page, one per file elsewhere, only for files with an unreleased newest version); a failed lookup keeps
  `pending scan`. With a ddd-agents before 0.40.0 nothing changes: `pending scan` for every unreleased version, no
  extra call.
- **Chore:** develops against ddd-agents 0.41.0 (require-dev).

## 0.17.3

- **Fix (agent): the browser's file sink names each stored file's drive reference.** `CloudDriveBrowserFileSinkService`
  sets `BrowserStoredFile::$reference` to `drive/<id>` (the form of the Agent.Files tools) on every file that is
  `stored` or `scanPending`: after a write, for content the drive holds already (`findStoredFiles()`) and for the later
  states (`findFileStates()`). ddd-agent-browser 0.10.0 names it beside the path in its save answers and shows the logo
  contact sheet as an ImageGallery. Browser versions whose stored file has no `reference` (0.9.x) get nothing and work
  as before (`property_exists` guard). Pixel sizes are not the sink's: the browser takes them from the renderer.
- **Docs (web):** the text manifest's key is the entry's `key`; `text` is only the English value. An export that builds the key from `text` creates a wrong key (`%count% folders__other`).

## 0.17.2

Host steps:

1. **Re-run the text export and correct the stored English value** of the keys `%count% file__other` and
   `%count% folder__other` (contexts unchanged, so existing translations still match): it is now "%count% files" /
   "%count% folders". A host whose export already stored the singular keeps showing "2 folder" in English until the
   stored value is corrected; an export that only adds missing keys does not overwrite it.

- **Fix: the `other` plural entries of the chat's counts carried the English singular.** In `i18n-keys.json` (and
  `dist/`), `%count% file__other` and `%count% folder__other` had the `text` "%count% file" / "%count% folder" (the key
  is the source text of the `t()` call), and a host export takes `text` as the English value, so English screens showed
  "2 folder". The manifest builder now takes a per-key English text from `web/i18n/english-texts.json`; the two `other`
  entries carry "%count% files" / "%count% folders". `pnpm i18n:check` fails when a plural form other than `one` has the
  English text of its `one` entry without a line in that file (the same text there declares a word that is the same in
  both forms), and on an English text without a usage or with other placeholders than its source text. No other entry
  of the manifest was affected.

## 0.17.1

Host steps (optional, nothing breaks):

1. **Nothing to do for the `DriveFolder` card's language** when the chat's texts are loaded (`AgentsEnvironment.texts`
   set): the card now translates through the chat's own text function, as its launcher part does. Re-run the text
   export: the chat path asks the keys `%count% file` (the key ddd-agents asks for file counts) and `%count% folder`,
   each with the plural category `one` / `other` as context; "More than %counts%" and "Opened" keep the context
   `drive-folder-card`. A chat without texts keeps admin-ui's store (the ICU plural keys of context
   `drive-folder-card`, every plural form of the language). `registerCloudDriveCanvases({ translateFolderCard })` (or
   `registerCloudDriveChatWidgets` / `createDriveFolderConversationWidget({ translate })`, type
   `DriveFolderCardTranslate` in the shape of admin-ui's `translateText(text, { context, count, replacements })`) stays
   an explicit override with priority over both.
2. **A host with one `loadFolderFacts` per location** can use one: the loader's argument now carries the block's agent
   space (`agentSpaceKey`) and the folder's id (`folderId`). A loader that reads only the folder's fields keeps working.

- **Fix: the `DriveFolder` card's counts stayed English in a translated chat.** The card is drawn among ddd-agents'
  widgets, which translate through `AgentsEnvironment.texts.translate`, while its count texts went only through
  admin-ui's translation store (`useTranslate`) with no hook for the host; a chat that does not fill that store in the
  viewer's language showed "7 files" in English beside a translated launcher. Every word of the card now comes from
  `buildDriveFolderCardCountsText()` through one translation function (the host's `translate`, else the chat's texts,
  else admin-ui's store: next entry), each with a key of `i18n-keys.json` (the counts as ICU plurals, the form of the package's other plural keys);
  a test holds it. The hints of the two plural keys now name them as ICU plurals with every plural form of the language.
- **The `DriveFolder` card's default translation is the chat's own text function.** Inside a chat whose
  `AgentsEnvironment.texts` is set (`useAgentsTexts()` other than ddd-agents' default) the card translates through it,
  the source of its launcher part, so a translated chat needs no host option; otherwise admin-ui's store as before; a
  host's `translate` / `translateFolderCard` wins over both. The chat's shape (`translate(key, replacements, context)`,
  plural category as context, no ICU) is adapted in one place, `buildDriveFolderCardTranslateOfChatTexts()` (type
  `DriveFolderCardChatTexts`): the count texts become `%count% file` / `%count% folder` with `one` / `other`, and a
  host function that answers the bare key for `other` gets the English plural.
- **`DriveFolderFactsLoader` gets the block's agent space:** one argument object, `DriveFolderFactsLoaderInput` — the
  block's `DriveFolderWidgetFields` plus `agentSpaceKey` (the block field the host declares as
  `widgetSelfHydrationKeyFieldName`, e.g. `locationId`; the prop, else the payload field, `driveFolderAgentSpaceKeyOf()`)
  and `folderId`; `loadDriveFolderFactsOnce()` caches per folder, agent space and loader, and still takes a bare folder
  (then `agentSpaceKey: null`). New exports of `./canvas`: `buildDriveFolderCardCountsText`,
  `DRIVE_FOLDER_CARD_TEXT_CONTEXT`, `DRIVE_FOLDER_CARD_PART_SEPARATOR`, `buildDriveFolderFactsLoaderInput`,
  `driveFolderAgentSpaceKeyOf`, types `DriveFolderCardTranslate`, `DriveFolderCardTranslateOptions`,
  `DriveFolderCardCountsOptions`, `DriveFolderFactsLoaderInput`; options `translate` / `translateFolderCard`.

## 0.17.0

Host steps:

1. **Import the package's stylesheet** in the chat app once: `import '@mgamadeus/ddd-clouddrive/styles.css'` (or
   `@import` it in the app's CSS, next to `@mgamadeus/ddd-agents/styles.css`). The `DriveFolder` card no longer uses
   Tailwind classes; without the import it shows its launcher and counts unstyled. This required import is why the
   release is a minor. Nothing else changes for a host with Tailwind; the drive screen, the canvas bodies and the
   `DriveLocation` row still use admin-ui's Tailwind blocks and the `@source` line.
2. **Optional, hosts with their own routes:** register only the canvas parts you want
   (`registerCloudDriveCanvases({ kinds, widgets, storeOpener })`, or `registerCloudDriveFolderCanvas`,
   `registerCloudDriveFileCanvas`, `registerCloudDriveChatWidgets`, `registerCloudDriveStoreOpener`). Register your own
   canvas kinds, widgets and store opener FIRST: the package keeps them instead of overwriting them (a widget name
   already registered is skipped, so no duplicate error). A call without the new options registers what it did before.
3. **Optional:** `loadFolderFacts` gives the `DriveFolder` card of a block written before 0.16.0 its counts and
   thumbnails from the host's own reader; with `api` and no loader the card reads the folder's first page itself.

- **The `DriveFolder` card is styled by the package** (CSS module `DriveFolderConversationWidget.module.css`, shipped as
  `./styles.css`; `sideEffects` now names `**/*.css`): no hard-coded colour, every colour a role
  (`--clouddrive-folder-card-open-ring`, `--clouddrive-folder-thumbnail-fill`, `--clouddrive-folder-thumbnail-fg`,
  `--clouddrive-folder-counts-fg`, with `-card-radius`, `-thumbnail-radius`, `-thumbnail-size`) over the chat's
  `--agents-*` roles over a mix of the text colour. The `data-slot` attributes are the documented styling API
  (`drive-folder-card` with `data-open`, `drive-folder-details` new, `drive-folder-thumbnails`,
  `drive-folder-thumbnail` new, `drive-folder-more` new, `drive-folder-counts`, `drive-folder-glyph`).
- **`registerCloudDriveCanvases` registers only what the host asks for:** options `kinds` (`'folder'`, `'file'`),
  `widgets` (boolean or names), `storeOpener`; `api` is optional whenever no part needs it (a host's
  `folderCanvasBody` alone registers the folder canvas, the file canvas is then left out); a kind named without what it
  needs throws at start-up. The parts as functions of their own; each checks the ddd-agents registry first
  (`canvasBodies`, `conversationWidgetRegistry`, `readDriveFileCanvasOpener`) and keeps the host's entry, and every call
  answers a `CloudDriveRegistrationReport` (`registered`, `kept`) instead of nothing.
- **An old `DriveFolder` block shows its folder's facts:** a block without counts reads them once per folder through
  the host's `loadFolderFacts` (`DriveFolderFactsLoader`, `loadDriveFolderFactsOnce()`), else through `api` (the first
  listing page, `includeSystem=false`; for a connected drive its item, then its children), counted like the tool
  (`driveFolderFactsOfDriveNodes()`, `driveFolderFactsOfExternalItems()`, `parseDriveFolderWidgetFacts()`). Without both
  the card stays the bare launcher.
- **The store opener serves the references of the owner's own message:** `registerCloudDriveStoreOpener` passes
  `{ referenceSources: ['drive', 'external'] }` (`CLOUD_DRIVE_OPENER_REFERENCE_SOURCES`) as the third argument of
  ddd-agents' `registerDriveFileCanvasOpener`, so a file of the owner's message (`drive/812`, `external/412`) opens in
  the drive's canvas with ddd-agents ≥ 0.38.2. An older ddd-agents ignores the argument (its types name two
  parameters; the package calls it through a local type with the optional third).
- **`createDriveLocationConversationWidget`** takes `api` as optional (without it the row names the block's title or
  folder, else "Drive").

## 0.16.1

Host steps (all optional; nothing breaks without them):

1. **A place set to READ is read only for people too** with ddd-agents ^0.38.0 (develop against it; the range of
   `suggest` stays). Nothing to configure. With an older ddd-agents, or before its column of place levels exists, the
   file manager behaves exactly as in 0.16.0.
2. **A subclass that overrides `ExternalDriveAdminService::findLevel()` or `requireLevelFor()`** adds their new optional
   trailing parameters (`?DriveSpace $driveSpace = null`, `?DriveExternalItem $placeItem = null`, and for
   `requireLevelFor()` `?DriveExternalItem $targetFolderItem = null`).
3. **Text export:** two new keys of the drive screen (`i18n-keys.json`: the refusal `PLACE_READ_ONLY` in the context
   `drive-reason`, the read-only notice of such a place).

- **A place of a connected drive set to READ is read only in the file manager** (ddd-agents 0.38.0 refuses a person's
  write there with 403 `AgentConnectionPlaceReadOnlyException`, `reasonCode` `PLACE_READ_ONLY`, the owner included).
  The level a person sees is the connection's level lowered by the place
  (`AgentConnectionPermission::lowerLevel()` with `AgentConnectionDriveRoot::personCeilingOfPlaceFilesLevel()`): the
  space's own place, a stricter place inside the space and a place above its root
  (`ExternalDriveAdminService::findReadOnlyPlaceOfPerson()`; the provider is read only while such a place lies on the
  path, `AgentConnectionDrivePlaceLevelsService::findPlaceFilesLevelOfItem()`). Space facts and lists carry the
  lowered `level`, `canWrite` / `canEdit` / `canTrash` and the new `isPlaceReadOnly`
  (`DriveExternalSpaceFacts::$isPlaceReadOnly`, `DriveExternalNodeListItem::$isPlaceReadOnly`).
- **Writes into such a place refuse before any work:** new folder, rename, move (item and target), trash, upload
  (reserve and bytes by the space's place, the completion by the folder's before the intake scans), copy inside the
  drive and copy from our drive (`copyFromDrive`, before a file is read) answer the 403 `PLACE_READ_ONLY` with
  ddd-agents' own text and `agentConnectionDriveRootId` (`ExternalDriveAdminService::requireLevelFor()`,
  `ExternalDriveAdminService::requirePlaceAllowsPersonWrite()`).
- **Web:** the 403 `PLACE_READ_ONLY` is said in the person's language (`drivePlaceReadOnlyText()`, also for a bulk
  row); the writes follow the reported level (`externalDriveRightsOf()` never above `level`,
  `externalDriveSpaceRightsOf()` for the file manager's `canWrite` and the adapter), so upload, new folder, copy into,
  rename, move and trash are hidden in a READ place; an item marked `isPlaceReadOnly` is refused before a request; the
  read-only notice names the owner's choice (`externalDriveReadOnlyNoticeOf()`). A stricter place nested inside a
  writable space shows on its own rows only: admin-ui's file manager has no write flag per folder, so the upload button
  stays visible there and the upload is refused with the place's text.
- **A bulk move or trash row refused by such a place** answers `reasonCode` `PLACE_READ_ONLY`
  (`DriveExternalBulkItemResult::REASON_PLACE_READ_ONLY`) instead of `FORBIDDEN`, so the row says the place's text, not
  "The provider does not allow it."

## 0.16.0

Host steps (all optional; nothing breaks without them):

1. **Writable connected drives for the agent** need ddd-agents ^0.36.0 and its schema (the FILES level per drive place,
   `AgentConnectionDriveRoot::$filesLevel`). Without them every connected drive stays a read-only mount, as before.
2. **A host that registered its own folder canvas** (`registerCanvasKind({ canvasId: 'cloudDriveFolder', … })`) and its
   own `DriveFolder` card drops both and passes its body instead: `registerCloudDriveCanvases({ …, folderCanvasBody })`;
   an own thumbnail row goes in `renderFolderThumbnailRow`. Its payload parser should accept a block without
   `driveNodeId` (a folder of a connected drive names `externalItemId` and `reference` `external/<id>`).
3. **Text export:** four new keys of the chat card (`i18n-keys.json`, context `drive-folder-card`).
4. **"Save in Google Drive" from the drive screen or a host screen:** `useCopyDriveNodesIntoExternalDriveMutation`
   (`POST {external}/spaces/{id}/items/copyFromDrive`).

- **Connected drives follow the FILES level of their place** (ddd-agents 0.36.0). `ExternalDriveAgentStoreService`
  mounts a connected drive by the effective level of its place (the connection's level lowered by the strictest place
  that holds the space's root): READ read-only, WRITE_WITH_APPROVAL with the owner's consent, SEND_BY_RULE writable.
  Every write through the mount is one outward step of the connection naming the item and folder (`itemId`,
  `parentFolderId`), so the gate applies the place's level: `createFolderInMount()`, `renameItemInMount()`,
  `moveItemInMount()`, `trashItemInMount()`; `copyFiles` into the mount already was one (`transferIntoMount()`). The
  Management tools `organizeDriveFiles` (rename, `moveTo`), `createDriveFolder` and `trashDriveFiles` route a path of a
  connected drive there; a read-only mount keeps the old refusal. Place and state lines say the mode. Older ddd-agents
  or no place levels: read-only, no error.
- **`DriveFolder` card facts.** `showDriveFolder` reads the folder's first listing page (at most 50 entries) when it
  builds the block: `fileCount`, `folderCount`, `filesSizeBytes`, `hasMoreEntries` and up to four `thumbnails`
  (references, pictures first; `DriveFolderThumbnail`, `DriveFolderThumbnails`). The web card shows them as a thumbnail
  row with `+N` and the counts and wears an accent ring with "Opened" while its canvas is open
  (`createDriveFolderConversationWidget({ api, renderThumbnailRow })`). A block without facts renders as before.
- **`showDriveFolder` opens folders of connected drives** (`drivespaces/<name>/…`, `external/<id>`): the block names
  `externalItemId` and `reference` `external/<id>`; `driveNodeId` is now nullable (absent for those). The folder canvas
  opens them in the connected drive's compact manager (`externalItemIdOfCanvasReference()`).
- **Copy files of our drive into a connected drive:** `POST {external}/spaces/{id}/items/copyFromDrive`
  (`driveNodeIds` ≤ 200, `targetParentItemId`; `ExternalDriveAdminService::copyDriveNodesIntoFolder()`): each file read
  under the person's rights, through the connected drive's intake, uploaded as one person's step under a free copy
  name; a result per file (`DriveExternalBulkItemResult::$driveNodeId`). Folders, files without released content and
  names with invisible characters are skipped with their reason. Level CREATE of the connection; a person's step is no
  agent write, so the place level does not apply.
- **`registerCloudDriveCanvases({ folderCanvasBody, renderFolderThumbnailRow })`**: a host's own body of the folder
  canvas and its own thumbnail row; the package keeps the canvas kind and its openers.

## 0.15.10

No host step: no schema, configuration or PHP change. A host's text export picks up one new key of the drive screen
(`i18n-keys.json`, context `drive-reason`).

- **Fixed: a refused name read as the server's English sentence on the drive screen.** A rename, new folder, upload or
  "Copy to" refused with 400 `NAME_UNSAFE_CHARACTERS` (a control, text-direction or invisible character in a new name,
  since 0.15.8 / 0.15.9) and a skipped row of a bulk copy with that code now show "The name contains invisible or
  control characters. Please choose another name." in the person's language, in our spaces and in connected drives.
  The text is the reason code's entry in `screen/driveReasonTexts.ts` (`driveReasonTextOf()`); both file manager
  adapters (`buildCloudDriveFileActions()`, `buildExternalDriveFileActions()`) put it into the error of a refused
  request as `data.error`, status and `reasonCode` kept, and the copy into our drive of a connected drive says it too.
  New exports of `./screen`: `driveRefusalTextOf()`, `withDriveRefusalText()`. Any other error keeps the server's
  sentence.

## 0.15.9

No host step: no schema, configuration or API change of the host. A screen that decides bulk results by `reasonCode`
meets one more code, `NAME_UNSAFE_CHARACTERS` (the web screen shows the server's sentence for it).

- **Fixed: the agent's copy into a connected drive showed and created spoofed names.** `copyFiles` into an external
  mount (`ExternalDriveAgentStoreService::transferIntoMount()`) put the target path and the source names on the
  owner's card unescaped, and the provider created them: `Invoice<U+202E>fdp.exe` could read as `Invoiceexe.pdf` on
  the card and be created so. Every name the step would create now meets the drive service's rule of new names before
  the card (`ExternalDriveAgentStoreService::findUnsafeNewPathReason()`, `DriveNode::findUnsafeNameCharactersReason()`):
  a missing folder of the target path refuses the whole copy (400 `DriveUnsafeNodeNameException`, `reasonCode`
  `NAME_UNSAFE_CHARACTERS`, `DriveNode::UNSAFE_NAME_CHARACTERS_REASON_CODE`); a file whose copy would carry such a name
  (its stored name, a rendition's name, a source folder below the target) and an empty folder of the plan are refused
  lines, checked before a snapshot is made or a provider file is read. A file stored under such a name is not refused
  as a source, only its copy (as the drive service does for copies in our spaces). The card's summary and content
  line and every refused line write names as `<U+202E>` (`DriveNode::escapeUnsafeNameCharacters()`); a line without
  such characters keeps its bytes, so its hash does not change.
- **Fixed: new names in a connected drive were checked only for emptiness, slashes and length.** New folder, rename,
  upload and "Copy to" of the file manager refuse a control, text-direction or invisible character before any provider
  call (`ExternalDriveAdminService::requireValidName()` with the stored name, `ExternalDriveAdminService::requireNameWithoutUnsafeCharacters()`;
  400 `DriveUnsafeNodeNameException`, `reasonCode` `NAME_UNSAFE_CHARACTERS`). A name equal to the stored one is no new
  name: a move that keeps it and an upload that replaces the content of a file stored under it work. "Copy to" skips
  such an item with `DriveExternalBulkItemResult::REASON_NAME_UNSAFE_CHARACTERS` and lists such a file or folder below
  a copied folder as a refused line `<path>: not copied, …`.
- **Fixed: names of a connected drive reached the model and refusals unescaped.** The mirror's filesystem name of a
  name the rule refuses writes those characters as `<U+202E>` (`ExternalDriveContentService`; the paths the agent
  lists, reads and names back, `agentPath` of the screen's items; the provider's `name` stays as it is), as do the
  mount title, the place line, the omission notes and the refusal sentences that name a stored item. A mirror row
  takes the new filesystem name on its next refresh.

## 0.15.8

No host step: no schema, configuration or API change of the host.

- **Fixed: a name with text-direction or invisible characters reached the owner's consent card.** `organizeDriveFiles`
  (`rename`) and `createDriveFolder` (`name`) now check the name by the drive service's rule before the write gate
  (`CloudDriveManagementMCPPackage::requireValidNewNodeName()`): a control, text-direction or invisible character
  (`DriveNode::UNSAFE_NAME_CHARACTERS_PATTERN`, `DriveNode::findUnsafeNameCharactersReason()`: C0/C1 controls,
  U+200E, U+200F, U+061C, U+202A–U+202E, U+2066–U+2069, U+2028, U+2029, U+200B, U+2060, U+FEFF, U+180E, the tag
  characters U+E0000–U+E007F, and a name of only the joiners U+200C / U+200D and blanks
  (`DriveNode::JOINERS_ONLY_NAME_PATTERN`); the joiners inside a name (Persian and Indic names, emoji sequences) and
  the emoji variation selectors U+FE0E / U+FE0F are allowed; the list of the drive service's `NAME_UNSAFE_CHARACTERS`
  from clouddrive-server 0.5.3), and also empty, `.`, `..`, a slash or more than 255
  characters (`DriveNode::findInvalidNameReason()`, before only checked by the move after the card). The tool answers
  "`rename` refused, nothing was changed: …" with the characters written as `<U+202E>`; no consent is asked, so the
  owner never sees `Invoice<U+202E>fdp.exe` rendered as `Invoiceexe.pdf`.
- **Fixed: stored names with such characters rendered invisibly on the card.** The target and consequence lines of
  every drive write's consent step (organize, create folder, trash, restore, and the space title of
  `setDriveSpaceSettings`) write those characters visibly as `<U+202E>`
  (`CloudDriveManagementMCPPackage::buildDisplaySafeConsentLine()`, `DriveNode::escapeUnsafeNameCharacters()` over
  `DriveNode::ESCAPED_NAME_CHARACTERS_PATTERN`: the refused characters and the joiners U+200C / U+200D, which are
  allowed in a name but still written as `<U+200D>` on a card; a text key keeps its template and escapes its values). A line without them is unchanged, so its lines hash is too. Only a
  step on a stored name or path that holds such a character reads differently: one stored before 0.15.8 fails closed on
  the click and is asked again. `DriveNode::findInvalidNameReason()` is unchanged: stored names stay usable.

## 0.15.7

- **Changed (Composer):** require-dev ddd-agents `^0.28.1`; the bundle replacement of the organize steps needs ddd-agents 0.28.1 or later.

- **Fixed: the owner's card of `organizeDriveFiles` did not show where a file moves or its new name.** The consent
  step's consequence line now names the destination folder (`moveTo`, as the folder's workspace path, also when the
  call names it by `drive/<id>`) and the new name (`rename`), then who sees the change
  (`CloudDriveManagementMCPPackage::buildOrganizeConsentConsequenceLine()`, text keys of
  `DriveOrganizeConsentStepTexts`, listed in `i18n/server-messages.json`); a step that only tags or describes keeps the
  mount's line. The target line names the file's path also when the call names it by reference (organize and trash).
- **Fixed: one file named two ways was two consent targets.** The target key of `organizeDriveFiles`,
  `trashDriveFiles` and `restoreDriveFiles` is the resolved node, `<tool>|<space id>:<node id>`
  (`CloudDriveManagementMCPPackage::buildNodeTargetKey()`), no longer the path argument: a path and a `drive/<id>`
  reference of the same file are one target, so with ddd-agents 0.28.1 a newer step replaces the open one inside a
  bundle. A node without ids keeps the old form `<tool>|<argument>`. `createDriveFolder` keeps its key (a new folder
  has no node yet).
- **Changed: a rename and a move of one file in two calls are two steps.** The organize key carries the kind of change
  (`|move`, `|rename`, `|metadata`, joined by `+` for one call that does several;
  `CloudDriveManagementMCPPackage::findOrganizeChangeKind()`), so both stay on the card with their own lines instead of
  the newer one dropping the older; a second move of the same file replaces the first. The tool description asks for
  a rename and a move of one file in ONE call (one step; a second call by the old path would no longer find the file
  after the first ran).
- Host step: none for the code. Organize, trash and restore steps stored before the update read differently now (new
  target key, for organize a new consequence line, for trash a target line by path): a click on such a step fails
  closed ("step changed") and the owner is asked again. Steps are short-lived, so only cards open during the update
  are affected. A host that pins its agent surface (`AgentSurfaceSnapshotTestCase`) regenerates it: the description of
  `organizeDriveFiles` changed (one sentence, one example).

## 0.15.6

- **Added: the gated drive writes of one turn into one space share one owner card** (ddd-agents 0.28.0 bundles).
  Ten `createDriveFolder` calls into a consent space were ten cards. `organizeDriveFiles`, `createDriveFolder`,
  `trashDriveFiles` and `restoreDriveFiles` now put the bundle key of the mount's space on their consent request
  (`CloudDriveManagementMCPPackage::applyWriteConsentBundleKey()`, key from
  `CloudDriveManagementMCPPackage::buildWriteConsentBundleKey()` = `AgentDriveMount::buildWriteBundleKey()`): with the
  click to confirm they join one card (at most 25 steps, one turn), the owner's click runs every step, a discard runs
  none. Each step keeps its own lines hash and runs only as stored; a bulk restore's further targets still fail closed
  per target. `setDriveSpaceSettings` stays unbundled (a settings change is a card of its own). With a ddd-agents before
  0.28.0 the request carries no key: one card per step, as before. `require-dev` ddd-agents ^0.28.0; the `suggest`
  text names ^0.28.0. Host step: none (the tools' descriptions and schemas are unchanged; the "added to step #N"
  answer comes from ddd-agents 0.28.0, whose own host step regenerates the surface snapshot).

## 0.15.5

- **Security: restore asked no consent on a WRITE_WITH_CONSENT mount (since 0.1.0).** `restoreDriveFiles` refused
  only a read-only mount: a trashed file of a shared space came back, visible to the space's audience again, without
  the owner's yes. It is now gated like `trashDriveFiles`, `organizeDriveFiles` and `createDriveFolder`
  (`requireWriteAllowed()` on the effective write mode, `#[MCPToolRequiresOwnerConfirmation]`): a consent mount asks
  the owner (target `<name> (drive/<id>)` in the space, `CloudDriveManagementMCPPackage::buildRestoreTargetPath()`;
  the consequence line of the mount), the owner's click on the stored step runs it, and ddd-agents' setting
  `AI.drives.outwardWritesNeedConsent` and its hook apply as for the other write tools. The tool takes
  `OwnerConsentsService` as a new last, optional argument (fetched from the container when not given), so a direct
  caller keeps working. Checked the other write tools:
  `setDriveSpaceSettings` always asks; `commitDriveChanges` writes only the own drive; `rescanDriveFileVersion` asks
  none on purpose (it re-runs a failed scan and changes no content, place or audience). Host step: none; a host test
  that freezes the set of tools marked `MCPToolRequiresOwnerConfirmation` adds `restoreDriveFiles`.
- **Fixed: ddd-agents' setting `AI.drives.outwardWritesNeedConsent` takes effect for shared spaces.** The agent store
  handed a writable shared space out as an explicit `WRITE_WITH_CONSENT` mount, which ddd-agents' setting leaves as it
  is. `CloudDriveAgentDriveStoreService::buildMount()` now keeps the granted mode (`READ_WRITE`) with
  `isOutwardVisible`, so ddd-agents decides through `AgentDriveMount::getEffectiveWriteMode()`: consent by default and
  with every ddd-agents before 0.27.2 (they always ask for a `READ_WRITE` outward-visible mount), none with the setting
  false or the hook `isOutwardWriteConsentRequired()` saying no. An explicit `WRITE_WITH_CONSENT` a host grants stays;
  mounts the store builds for a reference (`findMountsOfReference()`) are not decided by the registry and keep asking.
  With the setting false the import's `hasOwnerConsent` is false as well: a file the application's flow rule lets
  through only with consent is refused instead of being covered by the card.
- **Changed: the consequence line of a drive write step is a text key** with ddd-agents 0.27.2
  (`CloudDriveManagementMCPPackage::buildWriteConsentConsequenceLine()` passes
  `AgentDriveMount::buildWriteConsentConsequenceLine()`, translated on the owner's screen; older ddd-agents: the fixed
  English line). The English line is unchanged for a described audience, so stored steps still run; an empty audience
  description now reads "(outside the staff)" instead of "()".
- Host step: none. A host that set `outwardWritesNeedConsent` to false gets writes into shared spaces without a card.

## 0.15.4

- **Fixed: SIGQUIT hands the lock over too.** The official PHP images set `STOPSIGNAL SIGQUIT`, so a container runtime stops `app:clouddrive:feed:consume` / `app:clouddrive:outbox:send` started as the container command (no shell in front) with SIGQUIT, not SIGTERM. Both now treat SIGQUIT like SIGTERM: finish the current page / entry, release the lock, exit `128 + 3`. Host step: none; a grace period (`terminationGracePeriodSeconds`) at least as long as one page / entry still applies.

## 0.15.3

- **Fixed: the feed consumer and the outbox sender hand their lock over on shutdown.** After a rollout,
  `app:clouddrive:feed:consume` (and `app:clouddrive:outbox:send`) of the new pod answered "runs elsewhere; nothing
  done" until the old pod's cache lock expired (300 s): the console exited on SIGTERM without running the command's
  `finally`. Both commands now implement `SignalableCommandInterface` (`StopsOnShutdownSignalTrait`): on SIGTERM,
  SIGINT or SIGHUP the run finishes the current page / entry, takes no new work, releases its lock with its own token
  (compare-and-delete: a lock another run holds is never released) and exits with `128 + signal`; a second signal
  releases the lock and exits at once. Normal exit and exceptions release it in `finally` as before. Without pcntl
  nothing is subscribed and the lock expires by its TTL as before.
- **Changed: the outbox sender's lock lives 120 s** (`DriveOutboxSend::LOCK_SECONDS`, was 300 s), re-armed after
  every entry; one entry usually ends within the default `maxAttempts` × `timeoutSeconds` plus the waits between
  attempts (up to about 110 s with a `Retry-After` of 10 s). `timeoutSeconds` is an idle timeout: only the service
  setting `maxDurationSeconds` (default 0, unlimited) bounds a slowly answered call. An entry that outlives the lock
  can be sent once more by the next sender with the same operation key, which the service replays (or answers 409
  `OPERATION_IN_PROGRESS`, retried); nothing is done twice. A sender killed without a signal (SIGKILL) blocks the next
  one for at most 120 s. The feed keeps 300 s: its heartbeat runs per page
  (up to `--pageSize` events through the host's listeners), and a shorter lock could let two consumers read one page.
  A worker's pauses (`--sleepSeconds`, `--haltedSleepSeconds`) are capped at half the lock's lifetime
  (`getMaxPauseSeconds()`), so the lock never expires while it waits.
- **Changed: a cache that cannot hold locks ends either run with failure** and names the setting (no `redis` cache
  group and APCu off on the CLI), with Core 3.61+ (`canHoldLocks()`, asked through a `method_exists()` guard; Core
  3.59 and 3.60 cannot tell). Before, Core 3.61's `CacheCapabilityUnavailableException` ended the run with a trace.
- New protected hooks of both commands: `getLockCache()`, `releaseHeldLock()`; the outbox command also
  `getDriveOutboxService()`, `canHoldSenderLock()`, `acquireSenderLock()`, `releaseSenderLock()`, `continueAfterEntry()`; the feed command
  `canHoldConsumerLock()`, `continueAfterPage()`, the public static `buildLockUnavailableMessage()`.
- Host step: none; the next rollout hands over at once when the signal reaches the PHP process (the command is the
  container's process, or its supervisor forwards SIGTERM) and the grace period before SIGKILL
  (`terminationGracePeriodSeconds`, 30 s by default) outlasts one page or entry; else the lock expires by its TTL as
  before. Run by Core's cron tick, a stopped tick gives the command only a few seconds.

## 0.15.2

- **Fixed: a connection whose grant the provider revoked is locked like an expired one (ddd-agents 0.25).** ddd-agents
  0.25.0 marks a refused refresh `GRANT_REVOKED` instead of `EXPIRED`. `ExternalDriveAdminService::findUnavailableReasonCode()`
  mapped only `EXPIRED`, so such a place got no reason before the provider call. Both states now answer 403
  `CONNECTION_EXPIRED` before any provider call (the reconnect reason; no new reason code), the sentence says "was revoked at the
  provider" for `GRANT_REVOKED`; a refusal during the call (`AgentConnectionGrantRevokedException`) answers the same.
  New public static checks `doesConnectionNeedReconnect()` (ddd-agents' `needsReconnect()`, with an older ddd-agents
  `EXPIRED` only) and `isConnectionGrantRevoked()`. The space facts' identity line reads "connection grant revoked".
  Works beside ddd-agents 0.17 to 0.25 (no new minimum; before 0.25 both checks read `EXPIRED` only). The space and
  connection lists keep such a connection listed through ddd-agents 0.25's listed statuses (no change here). Nothing
  to change for a host; a host that compared the connection status with `EXPIRED` itself uses
  `doesConnectionNeedReconnect()`. A web screen before 0.15.2 draws `GRANT_REVOKED` as an error ("Connection failed",
  "Error") and still locks the place.
- **Changed (web): `GRANT_REVOKED` is a known connection status** (`DriveExternalConnectionStatus`): chip and
  navigator label "Access revoked", warning tone like an expired connection, the banner notice and the search's
  "not searched" reason name the revoked access; new texts with hints in `i18n/hints.json` and `i18n-keys.json`.
- **Changed (Composer):** require-dev ddd-agents `^0.25.0`; the suggest names what 0.25 adds.

## 0.15.1

- **Changed (Composer):** require-dev ddd-agents moves to `^0.24.0`; the client runs unchanged beside ddd-agents 0.24 (a `MY_DRIVE` rule root fans out into one space for My Drive through the existing rule-root path).

- **Fixed: the admin search over every space and the admin lists hid no system nodes when `includeSystem` was not
  given.** `GET /search` (`CloudDriveControllerTrait::searchDriveNodesAcrossSpaces()`) and the lists `…/children`
  (`listDriveChildren()`), `…/familyCounts` (`getDriveFamilyCounts()`) and `…/folders` (`listDriveFolders()`)
  forwarded the request's parameters and left `includeSystem` out when it was null, so drive service 0.5.0 applied its
  own rule and showed `work/` / `.agent/` and the files inside them to a caller with MANAGE. These routes now always
  send it, false when not given, like `…/spaces/{id}/search`, `…/uploaders` and `…/archives` (0.15.0 promised hidden
  by default; `DriveCrossSpaceSearchGetRequestDto::buildSearchRequest()` had the default, the route did not use it).
  The web request builders `search`, `crossSpaceSearch`, `children`, `familyCounts`, `folders` and `uploaders` send
  `includeSystem=false` when the caller gives none (before: only when given; the drive screen already sent false
  everywhere, so it shows nothing new). The parameter descriptions of the request DTOs say so. What changes for a
  caller: a manager's own call of these routes (a host client, the generated SDK) that left the flag out and relied
  on seeing `work/` / `.agent/` now sends `includeSystem=true`.
- **Docs: two seams for a further drive a host mounts for the call** (e.g. the person's own drive, read-only), by who
  may see what the agent finds there. `addSpaceMountsOfCall()` (or `findMountsOfCall()`): the mount is listed and
  searched without `in` (ddd-agents' `findFiles`, `listFiles drivespaces`, the mount list) and references resolve into
  it. `findMountsOfReference()`: the mount is read only when someone names a node of it (`drive/<id>`); unscoped
  searches never reach it, the right choice for personal drives in a shared space, whose answers all members see. Both
  build the mount with `buildSpaceMountOfCall()` after calling the parent; the rights are the same (the node of a
  reference is read under the call's audience, the mode rules apply). Nothing to change for a host. Covered by
  `CloudDriveFurtherMountsOfCallTest`; references/agent-part.md and the seams' class documentation.

## 0.15.0

- **Changed (breaking for a host that relies on it): `DriveNodesService::findChildren()` hides system nodes by
  default.** `$includeSystem` defaults to `false` (was `true`); no caller in this package relied on true (the
  management tools pass false). A host that calls `findChildren($folderNode)` without the argument and wants
  `work/` / `.agent/` listed passes `true`. What a host must change: every own call of `findChildren()` that should
  list system folders (a maintenance or export walk over a whole drive) passes `$includeSystem: true`; a call that
  lists for a person changes nothing. `searchNodesByName()` and `DriveNodeListQuery::$includeSystem` already defaulted
  to false.
- **Changed (breaking for a host that relies on it): the searches hide system nodes unless asked.**
  `DriveSearchRequest::$includeSystem` is a `bool`, default `false`, and `DriveSearchService::searchReadableSpaces()`
  always sends it; the admin routes `GET /search` and `…/spaces/{id}/search` take `includeSystem`
  (`DriveCrossSpaceSearchGetRequestDto`, `DriveSearchGetRequestDto`) and send false when it is not given.
  `searchNodesByName()` and the search route of `findNodeListPage()` always send their choice (`includeSystem` /
  `DriveNodeListQuery::$includeSystem`, default false). Drive service 0.5.0 shows system nodes to a caller with MANAGE
  when the parameter is missing (the rule of the lists); no search of this client leaves it to that rule any more, so a
  host's own `DriveSearchRequest` hides them like `findChildren()`. An older service never answers them and ignores
  the parameter. What a host must change: a search that should find `work/` / `.agent/` sets
  `$driveSearchRequest->includeSystem = true` (or sends `includeSystem=true` to the routes); a host that assigned
  `null` assigns `false`; a caller of the routes that relied on a manager seeing system nodes without the parameter
  sends `true`.
- **Changed: the agent never finds system folders unless it names one.** `findFiles` sends `includeSystem` false for
  a whole mount or an ordinary folder and true when `in` is a folder inside `work/` or `.agent/`
  (`CloudDriveAgentDriveFileFinderService::includesSystemNodesBelow()`); `listFiles` lists the inside of a system
  folder it names in the own drive (the root still hides them). Choice: the agent's own scratch in `work/` is not
  found by a plain search (it would list the scratch of every conversation; the shell sees its own folder); naming
  `work/<conversation>` finds it. `listFiles` follows the same rule in every mount: the root of a mounted space hides
  its system folders too (before, it showed them while `findFiles` over the same mount hid them), and a system folder
  named by path or reference is listed.
- **Changed: the drive screen's search over our spaces sends `includeSystem: false`** (web `DriveCrossSpaceSearchArg`
  and `DriveSearchArg` take `includeSystem`), as its lists do.
- **Fixed: the list calls send `includeSystem=false` explicitly.** `DriveNodesService::findNodeListPage()` /
  `findNodesByListQuery()` on the children route, `findFolderItemsOfSpace()` / `findFoldersOfSpace()`,
  `isFolderTreeTruncated()`, `findUploaderPage()` / `findUploaders()` and `DriveArchivesService::prepareNodeArchive()`
  sent nothing for false, so drive service 0.5.0 showed system folders to a caller with MANAGE (and put them into an
  archive). The drive screen's uploader filter sends `includeSystem: false` like its other calls (before, a manager
  saw the uploaders of `work/` files). No host change.
- **Fixed: `listFiles` at a space's root never counts hidden system folders.** The listing's `totalCount` was the root's
  `childCount`, which counts `work/` and `.agent/`, so ddd-agents announced "+N more" entries no page answers. At a
  root that hides them the count is the page's entries when the page is the only one, else unknown (null; the cursor
  still says that more follow); elsewhere `childCount` as before
  (`CloudDriveAgentDriveStoreService::buildListingTotalCount()`).
- **Fixed: the browser sink keeps folders below a dot folder.** `CloudDriveBrowserFileSinkService::isSafeFolder()`
  accepts a segment starting with a dot (`FOLDER_SEGMENT_PATTERN`), still refusing `.`, `..`, empty and other unsafe
  segments, and `buildTargetFolder()` ignores a trailing slash: with ddd-agent-browser's
  `AI.Browser.downloads.rootFolder` = `.agent/web`, a page's files go to `.agent/web/<domain>/pages/<page>/` instead of
  falling back flat into the domain folder. Files there are system files of the service: hidden, and malware-scanned
  (drive service 0.5.0 scans each system folder by its own `scan` option, `.agent` on, `work` off); the sink's class
  documentation and `references/browser-file-sink.md` state the rule.
- **Security: the browser sink never writes web files into an unscanned system folder.** A target folder whose first
  segment is a system folder the drive releases without a malware scan is refused with a reason
  (`CloudDriveBrowserFileSinkService::findUnscannedSystemFolderReason()`, state `refused`, nothing reserved or
  written), the browser's `folder` argument (`work/<x>`) and the `web/<domain>` fallback alike; the browser reports the
  refusal on the file. Before, `work/<x>` put foreign web files into `work/`, which drive service 0.5.0 releases
  unscanned. The folders come from the service's settings (`DriveServiceSettingsService::getUnscannedSystemFolderNames()`,
  new `DriveSystemFolderSettings::$scan`): `scan` false; without `scan` (a service before 0.5.0) every system folder
  except `.agent`; `work` always unless the service names it scanned; settings that cannot be read (a refresh after the
  600 s cache included): the last list the process read, `work` only when it never read one, asked again after 30 s. No host change; a downloads root (`AI.Browser.downloads.rootFolder`) below `work/` now refuses every
  file: move it (default `web`, or `.agent/web`).
- **Fixed: a folder segment of the browser sink never ends with a dot or a space.** `FOLDER_SEGMENT_PATTERN` follows
  ddd-agent-browser's web root rule (one leading dot, last character a letter, digit, dash or underscore, at most 120
  characters); `example.com.` or a segment ending in a space falls back to `web/<domain>` like any unsafe folder.
- **Fixed: the text manifest (`web/i18n-keys.json`) reads a `t()` nested in another call's options.** The generator
  `web/scripts/build-i18n-manifest.mjs` read a call's options object only up to the first `}`, so a text call inside
  another call's `replacements` was missed and a later `context:` was lost. It now reads the options with balanced
  braces, skips comments and regular expression literals (a call in a comment is no key), and `--check` fails on a
  text call it cannot read (a template literal with a placeholder, a text inside a computed first argument, an options
  object that does not close). The reader is the one of `@mgamadeus/ddd-admin-ui` 0.15.2. The regenerated manifest of
  this release has no new key (217 keys, unchanged); host step: re-run the text export after the update.
- **Upgrade order:** release and roll out this client (0.15.0) to every host BEFORE drive service 0.5.0, so every
  search names its `includeSystem`; with an older client a manager's search and the agent's `findFiles` show `work/`
  scratch on 0.5.0. With service 0.5.0 a file the agent moves out of `work/` or `.agent/` becomes an ordinary file
  again (shown, not expired); what was never scanned is scanned first and is `scanPending` until then. With this
  client on a service before 0.5.0, `findFiles` with `in` = a system folder finds nothing (the old service never
  searches system nodes); `listFiles` of the folder works on both. The browser sink refuses `work/` on both (on an
  older service from its settings without `scan`). `includeSystem` true is answered to any reader of
  the space (visibility, not a right), as on the lists.

## 0.14.2

### Fixed

- **`findFiles` with `in` = a folder reference (`drive/<id>`) searches the folder's own space.** The reference arrives
  with the own drive's mount, and the search ran there: every folder outside the own drive (a mounted space, a further
  drive of a host store) was "no folder of this drive", while `listFiles` and `readDocument` read the same reference.
  `CloudDriveAgentDriveFileFinderService` now resolves the folder like they do (new public
  `CloudDriveAgentDriveStoreService::findNodeOfReference()` and `requireMountOfNodeOfCall()`, which the other tools
  use too) and searches in that mount: its space's read right, its paths in the hits, its place line. An unknown,
  unreadable or unmounted reference is not found; a file reference is refused as no folder. A path `in` is unchanged
  (a multi-part path below a folder named `drive`, e.g. `drive/Offers/2027`, is now a path, not a broken reference; a
  one-part `drive/<name>` stays a reference, the rule of ddd-agents' `resolveDrivePath()`, public as
  `CloudDriveAgentDriveFileFinderService::isReference()`). No host change needed; a subclass that overrides
  `requireMountOfNode()` still applies to every tool, `requireMountOfNodeOfCall()` delegates to it.

## 0.14.1

- **Changed: the drive screen takes pasted files and whole folders** through `@mgamadeus/ddd-admin-ui`'s `FileManager`
  (paste with ⌘ / Ctrl+V, a dropped folder with its subfolders, "Upload folder"). No code of this package changes; the
  peer floor of `@mgamadeus/ddd-admin-ui` moves to the release that carries the feature. Folders are created through
  the existing `createFolder` of the drive adapter, files through the existing upload.
- **Changed: `@mgamadeus/ddd-admin-ui` floor** (`web/package.json`): the peer range is `>=0.15.0 <1` (was `>=0.14.0 <1`)
  and the devDependency `^0.15.0` (was `^0.14.0`): 0.15.0 carries the paste and folder intake of `FileManager`. A host
  updates `@mgamadeus/ddd-admin-ui` to 0.15.0 or newer together with this package.
- **Tests:** three integration tests follow the current APIs (no code change): the eval scope carries its owner
  account (`AgentEvalScope::forAgentSpace()`), `listDriveSpaces()` takes its `DriveSpacesListGetRequestDto`, and the
  feed epoch has three parts (`<system identifier>.<timeline>.<restore generation>`, drive server 0.4.0).

## 0.14.0

- **Breaking: content URLs are purpose JWTs of Core's `JWTPayload`.** The host's content URLs (files, external items,
  ZIP downloads) are JWTs with the purposes `clouddrive.content`, `clouddrive.external`, `clouddrive.archive` (HS256,
  a key derived per purpose from `JWT_HASH_KEY`; a content token never passes as a login token or as another kind).
  `CLOUDDRIVE_CONTENT_TOKEN_SECRET` is no longer read. A host must:
  1. update `mgamadeus/ddd` to 3.59.0 or newer (`composer update mgamadeus/ddd mgamadeus/ddd-clouddrive -W`);
  2. make sure `JWT_HASH_KEY` is set in every environment that mints or serves content URLs (web pods, workers,
     the agent): at least 16 characters, the same value on every pod, and a secret (an HMAC secret or the private
     key). A public key or certificate is refused: a host that only verifies RS256 logins with a public key needs a
     secret there first. Without a valid key, minting or reading a content URL throws (no `APP_SECRET` fallback);
  3. remove `CLOUDDRIVE_CONTENT_TOKEN_SECRET` from its env files and secret store;
  4. expect content URLs minted before the deploy to answer 403 `TOKEN_INVALID` once (at most one
     `transfer.tokenLifetimeSeconds`, 10 minutes by default); opening the file again mints a new one.
     Rotating `JWT_HASH_KEY` later has the same effect and also ends the logins.
  An expired link still answers 403 `TOKEN_EXPIRED` and a forged one `TOKEN_INVALID`. A custom route requirement of
  `{contentToken}` must allow three dot-separated base64url segments (the package's own does). Removed:
  `DriveContentTokensService::SECRET_ENV_NAME`, `KEY_CONTEXT`, `MIN_SECRET_LENGTH`; added `PURPOSE_CONTENT`,
  `PURPOSE_EXTERNAL`, `PURPOSE_ARCHIVE`; `MAX_TOKEN_LENGTH` is 2048; `setSecret()` is deprecated (a test hook that
  replaces `JWT_HASH_KEY` of the whole process).

## 0.13.1

- **Fixed:** 0.13.0 mounted nothing of the drive in a debug kernel ("(no drive mounted)"): `CloudDriveAgentDriveStoreService::addSpaceMountsOfCall()` passed a call result to `ObjectSet::add()`, which takes its elements by reference; the notice became an exception and the agent's store registry left the whole store out. Production kernels only logged a notice. A source test now refuses a call result or a `new` expression as an argument of `->add(`.

## 0.13.0

- **Host steps.** Nothing breaks for a host that does none of these; each one adopts a feature:
  - **Composer:** `mgamadeus/ddd` `^3.58.0`. The fields below arrive from `mgamadeus/ddd-clouddrive-server` 0.4.0 on
    (picture facts, origins and the `origin` filter, `canEmptyTrash`, a card's `parentNodeId` / `aiImageKind`); with an
    older service they stay null and emptying the trash keeps needing MANAGE.
  - **Emptying the trash without MANAGE:** the host's `DriveCallContextProviderService` gives the grant per scope key,
    `DriveScopeGrant::create([$scopeKey], [DriveScopeGrant::RIGHT_WRITE], canEmptyTrash: true)`; the default provider
    does not.
  - **A space the agent names:** the host's `CloudDriveAgentDriveStoreService` overrides
    `findNamedDriveSpaceMountOfCall()` to open a record's space by `drivespaces/<name>/` (needs ddd-agents 0.22.0). A
    host that overrode `addSpaceMountsOfCall()` to scan the call's arguments for `drivespaces/<name>` moves that logic
    into the hook.
  - **`resolveDrivePath()` overrides:** a host subclass of ddd-agents' `AgentDriveStoresService` that overrides
    `resolveDrivePath()` adds the third parameter `?AgentToolCallProvenance $callProvenance = null` (ddd-agents
    0.22.0); the drive tools now pass the call.
  - **Chat app:** register `CLOUD_DRIVE_SIGNAL_SOURCES_THAT_OWE_NO_WORK` (`@mgamadeus/ddd-clouddrive/agents`) with
    `registerSignalSourcesThatOweNoWork(...)` of `@mgamadeus/ddd-agents/chat` (≥ 0.21.1), so a drive note is not shown as
    an unanswered message.
  - **Browser uploads:** a host whose frontend sent `fileWrite.origin` on `…/uploads/{id}/complete` gets `UPLOAD` now;
    it overrides `CloudDriveControllerTrait::findOriginOfPersonUpload()` where another value must stay.
  - Optional: `CloudDrive.settings.maxImportSourcePixels` (default 50 megapixels).

- **Added: a space the agent names opens through a host hook.** `CloudDriveAgentDriveStoreService::findNamedMountOfCall()`
  answers ddd-agents' named-mount port (`AgentDriveNamedMountFinder`, ddd-agents 0.22.0; an older ddd-agents never asks): it asks the new
  protected hook `findNamedDriveSpaceMountOfCall($callProvenance, $agentSpace, $mountName): ?DriveSpaceMount`, null by
  default (nothing opens). A host decides rights and opening (e.g. its offer of the record's space, then
  `DriveSpacesService::openOfferedSpace()`). The mount is built like every further space mount by the new protected
  `buildSpaceMountOfCall()` (eval `writableMounts`, the audience write lock, consent for a shared space), which
  `addSpaceMountsOfCall()` now uses too. An own or scratch drive answered by the hook is ignored;
  `ExternalDriveAgentStoreService::findNamedMountOfCall()` answers null (a connected drive never opens by name). The
  Management tools pass the call to `resolveDrivePath()` and `requireMountOfSpaceArgument()` asks the port beside a
  ddd-agents that has it. A host that overrode `addSpaceMountsOfCall()` to scan the call's arguments for
  `drivespaces/<name>` moves that logic into the hook.

- **Changed:** the browser upload route (`POST …/uploads/{id}/complete`) records every version as `UPLOAD`: the `fileWrite.origin` a client names is ignored, so a browser cannot label its own upload AGENT, COPY, IMPORT or MIGRATED (those come from server-side writers only). A host that needs another value overrides `CloudDriveControllerTrait::findOriginOfPersonUpload()`.
- **Added: file origins on list items, and an `origin` filter.** `DriveNodeListItem::$origin` (the file's
  `DriveNode::ORIGIN_*`, set by its first write) and `$currentVersionOrigin` (the shown version's), the same on
  `DriveTrashEntry` (copied by `DriveTrashOverviewService::addNodeEntries()`); null for folders, links, connected
  drives and from a service of 0.3.2 or older. `DriveNodeListQuery::$origins` (`ORIGINS`) and the query parameter
  `origin` of `…/children` and `…/search` (`DriveChildrenGetRequestDto`, `DriveSearchGetRequestDto`; forwarded as is,
  sent by `DriveNodesService::findNodeListPage()`): a comma list of UPLOAD, AGENT, COPY, IMPORT, MIGRATED, 400 on an
  unknown value, a recursive list then holds files only. Web: `DriveNodeOrigin`, `origin` on `DriveNode`,
  `origin` / `currentVersionOrigin` on `DriveNodeListItem` and `DriveTrashEntry`, `DriveListFilters.origins` (sent as
  `origin` by `children` and `search`). Needs clouddrive-server 0.4.0 (an older one ignores the parameter).
- **Added: emptying the trash without MANAGE.** `DriveScopeGrant::$canEmptyTrash` (`create($scopeKeys, $rights,
  canEmptyTrash: true)`, or `RIGHT_EMPTY_TRASH` in the rights, which implies WRITE; claim key `canEmptyTrash` only when
  it adds to WRITE), `DriveScopeGrant::grantsEmptyTrash()`, `DriveCallContext::holdsRight(…, RIGHT_EMPTY_TRASH)`. A
  host gives it per scope key in its `DriveCallContextProviderService`; the default provider does not (emptying stays
  MANAGE). `DriveSpaceListItem::$canEmptyTrash` and `canEmptyTrash()` (also true with `canManage`, so an older
  service keeps working); the trash overview's `canEmpty` / `canPurge` follow it. Web: `DriveSpaceListItem.canEmptyTrash`,
  `CloudDriveFileActionContext.canEmptyTrash` (purge and "Empty trash" offered with it). Needs clouddrive-server
  0.4.0; an older service ignores the key and keeps needing MANAGE.
- **Fixed:** a saved browser download is written with the origin AGENT (`CloudDriveBrowserFileSinkService`; it was
  UPLOAD, as if a person had uploaded it).
- **Added (web):** `CLOUD_DRIVE_SIGNAL_SOURCES_THAT_OWE_NO_WORK` from `./agents` (`DRIVE_FILE_CHANGED_BY_PERSON`): a host registers it with `registerSignalSourcesThatOweNoWork(...)` of `@mgamadeus/ddd-agents/chat` (≥ 0.21.1) or `furtherSignalSourcesThatOweNoWork`, so a drive note is not shown as an unanswered message.
- **Added:** `DriveFileCard::$parentNodeId` and `$aiImageKind` (PHP and web `DriveFileCard`): the folder of a card and a picture's AI mark, filled by clouddrive-server from 0.4.0 on (null from an older server).
- **Changed:** the refusal of a drive management tool for an item of a connected external drive names only the connection's write tools its FILES level allows for the call (READ: none, and that the owner raises the level; WRITE_WITH_APPROVAL: no `trashDriveItem`). New `ExternalDriveAgentStoreService::findFilesLevelOfMount()`, `ExternalDriveSpacesService::findFilesLevelOfSpace()`; `buildExternalItemRefusal()` takes the level as an optional third argument.
- **Fixed (web):** `DriveExternalUnavailableReason` names the two codes the backend also answers: `ACCESS_DENIED_AT_PROVIDER` (403) and `PROVIDER_UNAVAILABLE` (502).
- **Added (web):** `createCloudDriveApi({ baseApi, apiPrefixOf, externalApiPrefixOf?, audience? })` — one injection for a prefix per scope (`/cloudDrive/locations/{locationId}`); `forScope(scope)` answers that scope's `CloudDriveApi` (stable per resolved prefix), the resolved prefix is part of every cache key, scoped endpoints have their own names (`…Scoped`) so they live beside a fixed-prefix api. Cache tags are shared across scopes (a write refetches the mounted drive queries of every scope). `createCloudDriveApi({ apiPrefix })` is unchanged. Types `CreateScopedCloudDriveApiOptions`, `ScopedCloudDriveApi`.
- **Added (web):** `createCloudDriveCardsSource` takes `buildCardOpenLink(card)` (default the server's `adminLink`), `texts` (`pendingScan`, `blocked`, `writtenByThirdParty`, `fileNoLongerReadable`, `fileHasNoContentUrl`) and `translate(text, { context })` (default admin-ui's `translateText`); without them nothing changes. Types `CloudDriveCardTexts`, `CloudDriveCardTranslate`.
- **Added (web):** entry `@mgamadeus/ddd-clouddrive/pure` — `buildCloudDriveRequests`, `defaultExternalApiPrefixOf`, `sendDriveUpload`, `driveUploadIdempotencyKeyOf`, `DRIVE_UPLOAD_ATTEMPTS`, `DRIVE_UPLOAD_BODY_TYPE`, `formatDriveSize`, `parseDriveTime` and the payload types, importing no package (no React, no RTK, no admin-ui); `.` exports the same request builders, now with the type `CloudDriveRequest`. Like every built file it starts with `'use client'`.
- **Added:** a conversation others read names the account's own drive connections set "Only for me" that it leaves out (`ExternalDriveSpacesService::findOwnConnectionsLeftOutOfConversation()`, `ExternalDriveAgentStoreService::addOmissionNotesOfOwnConnections()`): the agent tells the owner why the drive is missing and what helps (continue in their personal space, or set the connection to "For the space") instead of saying nothing. Needs ddd-agents 0.21.6 (omission notes on mounts); with an older one nothing changes.
- **Added: picture facts on the drive.** `DriveNode` carries `imageWidth`, `imageHeight` and `aiImageKind` (the AI mark,
  `AIImageKind::GENERATED` / `EDITED`) of its newest version, measured by the drive service at the ingest; `DriveBlob`
  the same three; `DriveNodeListItem::$aiImageKind` lets a Files screen show the AI badge without reading bytes. The
  file source `drive` hands them to Core (`FileFacts::$width`, `$height`, `$aiImageKind`) while the newest version is
  the released one (`CloudDriveFileSourceService::isNewestVersionShown()`), so Core's pixel cap
  (`FileSourcesService::readFileContent(…, $maxSourcePixels)`) refuses a huge drive picture before its bytes are read.
  Web: `DriveNode.imageWidth` / `imageHeight` / `aiImageKind`, `DriveNodeListItem.aiImageKind`, type `DriveAIImageKind`.
  Needs a drive service with picture facts (`mgamadeus/ddd-clouddrive-server` 0.4.0); with an older
  one the fields stay null and nothing changes. Files written before stay null (no backfill).
- **Changed: an import that removes a picture's metadata caps its pixels.** `DriveImportsService::importFiles()` passes
  `getMaxImportSourcePixels()` (`CloudDrive.settings.maxImportSourcePixels`, default Core's
  `FileSourcesService::PREVIEW_SOURCE_MAX_PIXELS`, 50 megapixels) to `readFileContent()` when the flow decision strips
  metadata (the picture is decoded): a picture whose facts name more pixels is a refused line before its bytes are read.
  A plain copy of the bytes stays uncapped.
- **Changed:** needs `mgamadeus/ddd` `^3.58.0` (`FileFacts::$aiImageKind`).

## 0.12.5

- **Fixed:** the npm peer range of `lucide-react` started at 0.550.0, but the screen imports `FolderUser`, which lucide-react exports only from 1.57.0: a host inside the old range failed its build (`"FolderUser" is not exported by lucide-react`). The range is now `>=1.57.0 <2`.
- **Added:** `DriveSpacesService::findSpacesByScopeKeys()` — the spaces that carry one of these scope keys (whole key, case and accents ignored; SYSTEM calls only, K5), so an erasure finds the drive of a record whose host row is already gone and erases it (`enqueueSpaceErase()`). Needs clouddrive-server 0.3.2 (an older server answers 400).

## 0.12.4

- **Added: an eval case keeps the mounts it names writable.** In a case's own workspace every further mount was
  read-only, so a copy into a host space the eval world owns failed. The case key `writableMounts` of ddd-agents
  0.21.2 (mount name or space key, `*` wildcard) now keeps those mounts writable
  (`CloudDriveAgentDriveStoreService::isMountWritableInEvalCase()`); the audience's write lock still applies, and
  external drives stay read-only and FAKE-only in an eval.
- **Fixed: a conversation without an agent space mounted no drive at all.** `findMountsOfCall()` returned before the
  external drives of the acting account; they now mount without an agent space too (no own drive there; the space
  part is the seam `addSpaceMountsOfCall()`).

## 0.12.3

- **Fixed: an eval case's scratch drive was unreachable for an eval owner without unrestricted rights.** The scratch
  space was created without scope keys; the agent's file tools call the drive as the conversation's account, so since
  0.12.2 (only SUPERADMIN or ADMIN hold every right) `listFiles` answered "Drive space … not found" and `findFiles`
  found nothing. The space now gets the scope keys of the agent space's own drive
  (`DriveSpaceMountResolverService::findOwnDriveScopeKeysOfAgentSpace()`, a host's `buildOwnDriveScopeKeys()` override
  included) and the own-drive key of the eval owner (seam `CloudDriveEvalWorkspaceParticipantService::buildScratchSpaceScopeKeys()`).

## 0.12.2

- **Fixed (security): the default call context provider no longer gives every admin role every drive.** It asked
  `roles->isAdmin()`, which counts every role but the login role, so a tenant's own admin role (an agency's, a
  partner's) held READ, WRITE and MANAGE on every space of every tenant. It now asks
  `Account::isAdminWithAccessToAllResources()` (SUPERADMIN, or ADMIN); `maySeeServiceInternals()` follows. **For
  applications:** a host that relies on the default provider and gives its own admins a role other than ADMIN or
  SUPERADMIN overrides `isAdminAccount()` at the same path; a host with its own provider is unchanged.
- **Fixed: a space created through the agent part gets its limits in the same call.** `buildSpaceEnsureBody()` sends
  the template's `quotaBytes`, `maxFileSizeBytes` and `isAudienceWriteLocked` (K1 sets them on a space it creates; an
  existing space keeps its own, K4 changes them). A second SYSTEM call after the creation is no longer needed.

## 0.12.1

- **Fixed: renaming a record that names drive spaces threw after the save.** `DriveSpaceTitlesService::dispatchTitleRefresh()`
  fetched the bus as `MessageBusInterface`, an alias that is private in an application's compiled container, so the
  save of a campaign, World or person whose label columns changed ended in `ServiceNotFoundException` (the record was
  stored, the caller saw an error, no title refresh was sent). It now dispatches on `messenger.default_bus`
  (`DriveSpaceTitlesService::MESSAGE_BUS_SERVICE_ID`, the bus `AppMessage::dispatch()` uses; seam `getMessageBus()`).
  An application that added a public alias for `MessageBusInterface` as a workaround can remove it.
- **Fixed: a save that only wrote a Translatable name back in another key order counted as a rename.**
  `readLabelColumnsOfRecord()` compares JSON values by content (`buildComparableLabelColumns()`, keys sorted at every
  level), so a status change of a record no longer sends a title refresh.

## 0.12.0

Needs `mgamadeus/ddd` ^3.54.0 and, beside ddd-agents, `mgamadeus/ddd-agents` 0.17.0 (Composer `conflict` `<0.17.0`; the web
peer `@mgamadeus/ddd-agents` `>=0.17.0`, which `registerCloudDriveCanvases()` imports `registerComposedNodeSchemaPart`
from). After the deploy run `app:mcp:clear-cache --onlyPackageCaches` (tool descriptions changed).

- **Fixed:** the upload byte routes of the host (`PUT …/uploads/{driveBlobId}/content` and
  `…/uploads/{driveBlobId}/parts/{partNumber}`, own drives and connected drives) read a body sent without
  `Content-Type: application/octet-stream` as JSON: a file holding only a JSON number or `true` answered 500, and a
  JSON object naming `driveBlobId` or `partNumber` overrode the path. `DriveUploadContentPutRequestDto` and
  `DriveUploadPartPutRequestDto` carry Core's `#[RawRequestBody]`: the body is the file's bytes whatever type arrives.
  Needs `mgamadeus/ddd` 3.54.0 (the require floor is `^3.54.0`).

- **Fixed:** the chat widget `DriveLocation` of `showDriveLocation` had no renderer in the npm package, so the chat
  dropped it and the owner saw nothing although the tool said the link was shown. `registerCloudDriveCanvases()` now
  registers it: one row with the place (the agent's title, else the folder's name, else the space's name), the space
  and path, the search when there is one, and "Open". The link is the block's `adminLink` as a plain anchor (it already
  carries the host's base path; the router link would add it twice), else the drive screen under `screenRoute`
  (`buildDriveScreenHref`). A search always takes the screen route, since `adminLinkTemplate` carries no search; with
  `screenRoute: null` the row then has no "Open". Every link passes `safeDriveFileOpenLink`. New exports of `./canvas`:
  `createDriveLocationConversationWidget`, `parseDriveLocationWidgetPayload`, `driveLocationLinkOf`,
  `DRIVE_LOCATION_WIDGET_NAME`, `CLOUD_DRIVE_CHAT_WIDGET_NAMES`, types `DriveLocationWidgetFields`,
  `DriveLocationConversationWidgetOptions`, `CloudDriveChatWidgetName`. An `adminLink` with a control character (tab,
  line feed, carriage return: a browser strips them, `/\t/host/…` would leave the origin) is dropped by the parser.
- **Changed:** `DriveLocation` is written by `showDriveLocation` only (`IS_WRITTEN_BY_TOOLS_ONLY`): title and path are
  display only, node and `adminLink` decide the target, and only the tool couples them. A block of it in the model's own
  text, also as a `Widget` node of a `ComposedView`, is removed before the row is stored; the tool's widget row is not
  touched (`DriveLocationWidgetTest`).
- **Fixed:** every deep link of a FOLDER opened the drive screen's file drawer "not found": `{nodeId}` of
  `adminLinkTemplate` was filled with the folder (`file=<folder>`) — the `DriveLocation` link, the `adminLink` of the
  `DriveFolder` block, the cards (`applyToFileCard()`), the node details of the screen (`buildAdminLinkOfListItem()`),
  the `DriveFiles` cards of the agent and the file facts of the file source. One rule fills every template now,
  `DriveHostUrlsService::fillAdminLinkTemplate()`: a folder (its node is its own folder) fills `{nodeId}` empty and is
  reached by `{path}` / `{folderNodeId}`; a file is linked as before. New `DriveHostUrlsService::buildAdminLinkOfNode()`;
  `DriveNodesService::fillAdminLinkTemplate()` delegates to the rule. The web route without `adminLink` opens the folder
  by its whole path (`path=/reports/2026`, `node` only without a usable path), never `file`.
- **Fixed:** a deep link by node (`?node=<folder>`) could open the space's root instead of the folder: the screen drew
  the file manager as soon as the node was read, before the address carried the written place (the router's write
  lands a tick later), and the manager started in the root. The screen now waits (the same skeleton as before) until
  the node is resolved AND the address no longer names it; meanwhile the start-space effect writes nothing. A node
  whose space is not among the reader's spaces drops the link instead of waiting.
- **Changed:** `showDriveLocation` (tool description, `WHEN_TO_USE`, skill `CloudDrive.Management`) names it the tool
  for a link to a place (a folder, a space, a search); single files as cards stay `showFiles`.
- **Added:** `buildDriveScreenHref({ …, search })` writes the file list's search `q` of the drive screen.
- **Added:** the package's part of the `ComposedView` node schema, `web/src/composed-node-schema-part.json` (widget
  types `DriveFolder` and `DriveLocation`), pinned by `tests/Unit/Agents/ComposedNodeSchemaTest.php` (a
  `ComposedNodeSchemaTestCase` of ddd-agents; rewrite with `REGENERATE_COMPOSED_NODE_SCHEMA=1` and that test). A host's
  `app:agent:export-composed-view-node-schema --check` compares it and no longer fails on the drive's widget types.
  Needs the ddd-agents release with `ComposedViewNodeSchemaParts::buildPackageSchemaPart()` and
  `ComposedNodeSchemaTestCase`, 0.17.0 (require-dev floor and `conflict` `<0.17.0`).
  On the web, `registerCloudDriveCanvases()` registers the part with `registerComposedNodeSchemaPart()` of
  `@mgamadeus/ddd-agents/renderer` (the JSON is bundled into `./canvas`), so a `Widget` node `DriveFolder` inside a
  `ComposedView` is drawn instead of dropped. `DriveLocation` stays in the part (ddd-agents keeps its tool-only widgets
  in the schema too), but the model cannot place it as a `Widget` node: the server removes it. A node test holds the
  part's `widgetTypes` equal to the widgets the package registers (`CLOUD_DRIVE_CHAT_WIDGET_NAMES`), both ways. Needs `@mgamadeus/ddd-agents` 0.17.0 with that export (peer `>=0.17.0`).

## 0.11.4

- **Changed: `CloudDrive.Management` decision criteria** are one line of at most 200 characters (a test holds the
  limit). Kept: file facts and versions, also of a file named only by its number, folders, trash, quota, a failed scan,
  a folder opened beside the chat, and the pointer of a connected Google Drive (`drivespaces/<name>`) to
  `Agent.Connections.Files`; commit, organize, history and write lock stay in the skill's description.

## 0.11.3

- **Changed:** the npm package needs `@mgamadeus/ddd-admin-ui` 0.14.0 or newer (peer `>=0.14.0 <1`): the upload
  name question, the trash overview and the version trash draw with its file manager.
- **Added:** the upload's name question before any byte is sent. `POST …/spaces/{id}/uploads/nameCheck`
  (`DriveUploadNameChecksService`, `DriveUploadNameCheck(s)`, at most 100 names per call, a read: nothing is written)
  answers per name whether it is taken in the folder, the "keep both" name (`name (2).ext`), a folder of that name, and
  the existing file with its newest version where the caller may write the upload as its next version. The npm screen
  asks per conflict "New version" / "Keep both" / "Skip" (with "apply to all"), also for drag and drop and many files;
  "New version" only where the viewer may change the file (same for the partner view). The existing entry carries
  names as the audience sees them (`DriveActorNamesService::fillNames()`; a partner gets no principal keys).
- **Added:** older versions into the trash on their own (needs ddd-clouddrive-server with the version trash, see its
  CHANGELOG; schema: two additive columns on the versions table). `DriveFileVersion::$trashedAt`,
  `$trashedByPrincipalKey`, `isTrashed()`; `DriveFileVersionListItem::$isTrashable` (null from an older service) and
  `$trashRefusalCode` (`VERSION_IS_CURRENT`, `VERSION_IS_LATEST`, `VERSION_IS_PENDING` — newer than the shown
  version, still to be released —, `NO_WRITE_RIGHT`, `NODE_LOCKED_BY_TRANSFER`);
  `DriveChangeEvent::EVENT_VERSION_TRASHED`, `EVENT_VERSION_RESTORED`, `EVENT_VERSION_PURGED`;
  `DriveNodeBulkResult::$versionCount`; `DriveServiceSettings::$versionTrashEnabled` (false from an older service).
  Forwarding routes `POST …/nodes/{id}/versions/{versionId}/trash`, `…/trash/restore` (the write right, like trashing
  the file) and `POST …/spaces/{id}/versions/purge` (the manage right, like the final delete of files). The current and
  the newest version are never trashable on their own.
- **Added:** one trash over every space: `GET …/trash` (`DriveTrashOverviewService`, `DriveTrashEntry/Entries`,
  `DriveTrashArea/Areas`, `DriveTrashedVersion(s)`) lists what was trashed on its own in every space the caller reads
  (connected drives excepted): files, folders and, with a service that trashes versions, older versions, each with its
  original place (folder path, `isOriginFolderGone` when the folder is gone: a restore goes to the space's root), who
  and when, `purgeAfter`, and per space `canRestore` / `canEmpty`. Trashed-by names as the audience sees them (staff
  under the host's name for SHARED). Query `driveSpaceId` (one space; the areas stay all), `limit` (default 100,
  at most `DriveTrashOverviewService::MAX_PAGE_LIMIT` 1000), `cursor` → `nextCursor`, `isCut` (more readable spaces than the service's 500). With a service that says
  `DriveServiceSettings::$trashAcrossSpacesEnabled` (C20 `GET /trash` of ddd-clouddrive-server) it is one call over
  the listed spaces (`spaceIds`), newest first, paged on the service (`mergeServiceAreas()`, `labelServiceEntries()`);
  an older service is asked per space (the flag is false there). The npm screen shows it as the Trash of the
  navigator, always there (also without an open space and in a connected drive: then filter "All areas", no start
  space for `tab=trash`), with an area filter and "more" pages; the admin-ui `FileTrashOverview` draws it.
- **Changed (npm):** `actions.emptyTrash` is also offered without the manage right of the open space when the trash
  over every space is wired: "Empty" acts per space where that space says `canEmpty` (the drive refuses the rest).
- **Added:** `DriveSpaceTitlesService::alignAccessOfAnchor(string $anchorKind, int $anchorId)`: aligns the access of
  the spaces a record names at once, for a host to call in the save of a record that moved between scopes (the title
  refresh stays asynchronous; until now access followed only with it). Errors of the drive service reach the caller.
- **Changed (docs):** the docblocks of the space offers and the access hooks name neutral examples (a child record
  under a parent record) instead of host terms.

## 0.11.2

- **Requires:** npm peer `@mgamadeus/ddd-admin-ui` 0.13.2 or newer (`FileAreaGroupView.areaKey` for `parentAreaRoleKeys`).
- **Added:** space offers — spaces listed before they exist and created on their first open. Host hooks
  `DriveSpaceAnchorsService::findSpaceOffers(string $audience): DriveSpaceOffers` (default none) and
  `createOfferedSpace(DriveSpaceOffer $driveSpaceOffer): DriveSpace` (idempotent; default 404). New value objects
  `DriveSpaceOffer` (`create()`, `nestUnder()`: parent entry, role, rank), `DriveSpaceOffers`, `DriveSpaceOfferListItem(s)`.
  `GET …/spaces/list` answers `offeredSpaces` (the offers whose space is not listed, at their `listPosition`; listing
  never creates) and names an existing space of an offer by the offer (`DriveSpaceListItem::$offerKey`, label, group,
  nesting; first in its group). New route `POST …/spaceOffers/{offerKey}/open` (`DriveSpacesService::openOfferedSpace()`,
  404 for a key the caller is not offered). Offers are read once per request (reset per worker job).
- **Added:** `DriveSpaceAnchorsService::findSpaceOfferOfKey(string $audience, string $offerKey): ?DriveSpaceOffer`
  (default null): one offer the list leaves out (e.g. the space of an ended record opened from its own page), asked by
  `openOfferedSpace()` only when the list has no offer of the key; an answer with another key or a blank label is
  refused (404).
- **Added:** access of a moved record's spaces follows the record. `DriveSpaceAnchorsService::findScopeKeysOfAnchoredSpace(DriveSpace): ?array`
  and `findAudienceWriteLockOfAnchoredSpace(DriveSpace): ?bool` (default null = leave as is);
  `DriveSpaceTitlesService::refreshTitlesOfAnchor()` (not on a dry run) calls the new public
  `alignAccessOfSpaces(DriveSpaces)`, which asks both hooks with rights off and writes as SYSTEM only what differs
  (`replaceScopeKeys`, keys compared as sets; `updateSpaceLimits` for the audience write lock).
- **Added (npm):** `useOpenDriveSpaceOfferMutation`; `./screen` lists offers in the navigator (area key `offer:<key>`)
  and opens one on its first selection (`useDriveSpaceOfferOfUrl`, reusable by a host screen;
  `driveSpaceItemsWithOffers`, `driveSpaceAreaKeyOf`, …); `CloudDrivePlaceNavigatorOptions.parentAreaRoleKeys` /
  `CloudDriveNavigatorOptions.parentAreaRoleKeys`: the space of such a role is its parent entry's own area (the row
  opens it, the role's icon after the name, a chevron only when other spaces stand under it). Needs
  @mgamadeus/ddd-admin-ui with `FileAreaGroupView.areaKey`. Web i18n key "The space could not be opened." (drive-places).

## 0.11.1

- **Fixed:** the uploader filter (`GET …/spaces/{id}/uploaders`, `DriveNodesService::findUploaderPage()`, the npm
  screen's "Uploaded by") showed an account whose name no longer resolves (a deleted account) as its raw
  `account:<id>`. Such an uploader is now `DriveUploader::$isDeletedAccount` and named by the new host hook
  `DriveNodesService::buildDeletedUploaderLabel(DriveUploader $driveUploader): string` (default
  `LABEL_DELETED_UPLOADER`, "Deleted account"; an empty answer keeps the default); the npm screen translates the
  default label (web i18n key "Deleted account") and never shows a principal key `account:<id>`. Order: named
  creators by name, then deleted accounts (`compareUploaders()`, `findUploaderRank()`), then unnamed such as system
  jobs. The SHARED audience now receives every uploader (before, removing the keys left only one in the set).
- **Fixed:** `DriveFileFamily::findFamily()` put `.md`, `.txt` and other text files whose sniffed content type is a
  code type (`text/html`, `text/x-shellscript`, `text/x-c`, `application/json` …) into CODE. As in the drive service,
  between the textual families TEXT and CODE the extension now decides: a content type of TEXT or CODE (exact or by
  prefix) with an extension of TEXT or CODE gives the extension's family (`DriveFileFamily::TEXTUAL_FAMILIES`,
  `findTextualContentTypes()`, `findTextualContentTypePrefixes()`, `findTextualExtensions()`). Everything else is
  unchanged (`notes.md` as `application/pdf` stays PDF, `.json` as `text/plain` stays CODE, no extension: the type
  decides).
- **Fixed:** the space picker of the npm screen showed a space's group label beside its name even when both are the
  same ("Library · Library"); a group label that only repeats the name (trimmed, case ignored) is left out
  (`driveSpaceGroupLabelBesideNameOf()` in `web/src/screen/driveFileMapping.ts`).

## 0.11.0

- **Requires (raised floors):** the drive service `mgamadeus/ddd-clouddrive-server` 0.2.0 or newer (C18 list
  parameters, C19 family counts, E5–E7 and K18 archives, G6 copy); its lists need its `drive_natural` collation.
  `mgamadeus/ddd-agents` ^0.15.0 (`require-dev`, `conflict` `<0.15.0`); npm peers `@mgamadeus/ddd-admin-ui` >=0.13.0
  and `@mgamadeus/ddd-agents` >=0.15.0. An application updates the service first, then this package and both npm peers
  together.
- **BREAKING — `DriveFileFamily`:** `.json`, `.xml` and `.yaml` files are `CODE` now, no longer `TEXT`. An application
  that filters or counts by the family `TEXT` and means these files adds `CODE` (`families=TEXT,CODE`); the kind
  `TEXT` of a search and of the agent's `findFiles` already takes both.
- **BREAKING — host hook `DriveSpaceAnchorsService::getDeletedLabelTemplate(string $anchorKind)`** returns a
  `DriveDeletedLabelTemplate` (an English `template` with `%name%` and its `placeholders`), not an array: a host
  override, also one wired from a copy before this release, declares the return type and answers
  `DriveDeletedLabelTemplate::create($template, $placeholders)`. The other new results of this release are value
  objects and sets as well (`DriveExternalCopyRun`, `DriveExternalCopyPlan`, `DriveExternalArchiveFiles`,
  `DriveExtensionQuery`, `DriveUploadersPage`, `DriveCopyNameTemplates`, `DriveSpaceLabel` / `DriveSpaceNesting`,
  `DriveOrphanSpaceDecision(s)`, `DriveSpaceTitleChange(s)`).
- **Connected drives, root kinds:** `DriveExternalSpaceFacts::ROOT_KIND_MY_DRIVE` and `ROOT_KIND_SHARED_FOLDER` beside
  SHARED_DRIVE and FOLDER (synthetic root types on the root's mirror row, no DDL; a root without current facts is read
  once more; `rootPath` for FOLDER and SHARED_FOLDER). Reads `ownedByMe` of ddd-agents' drive item.
- **Spaces list: nesting and hidden spaces.** `DriveSpaceListItem` gains `parentGroupKey`, `parentLabel`, `roleKey`,
  `roleLabel`, `sortRank`; `spaces/list?includeHiddenSpaces=true` (only when `mayListHiddenSpaces()`); one order
  (`DriveSpacesService::compareSpaceListItems()`).
- **Anchored spaces:** `DriveSpaceAnchor` and the host hooks `Services/Anchors/DriveSpaceAnchorsService` (labels,
  groups, nesting, "Deleted … · <name>"); stored titles in the host's language, `POST /spaces/{id}/title` for spaces no
  record names, `DriveSpaceTitlesService` (refresh on a record's rename via `RefreshDriveSpaceTitlesMessage`, backfill),
  `DriveOrphanSpacesService`, commands `DriveBackfillSpaceTitles` and `DrivePurgeOrphanSpaces`. Eval scratch spaces
  are hidden by default.
- **Fixed:** the last place of a connection with several roots lost its root's name in the title
  (`ExternalDriveSpacesService::syncSpacesOfConnection()` counted the roots inside the loop).
- **Lists:** `…/children` and `…/search` take `orderBy` `updated`, `kind`, `extension`, `status`, `uploader` (the
  client sends the service `uploaderOrder`, the creators in the order of their names), `families` (several; CODE split
  from TEXT, AUDIO, OTHER), `updatedFrom` / `updatedTo`, `uploadedBy`; `name` sorts naturally. New route
  `GET /spaces/{id}/uploaders` (`DriveNodesService::findUploaderPage()`). `DriveFileFamily` gains CODE and AUDIO and
  the rule for weak types (`text/plain` with a family's extension); `.json`, `.xml`, `.yaml` are CODE now, no longer
  TEXT. Web: `DriveListFilters` (`families`, `updatedFrom`, `updatedTo`, `uploadedBy`), `DriveListOrder` with 8 orders,
  `useDriveUploadersQuery`. Needs a drive service with C18 and the list parameters.
- **ZIP downloads:** `POST /spaces/{id}/archives` (`DriveArchivesService`, `DriveArchive` with the host's
  `downloadUrl`); the content route serves the archive token as its third kind (`DriveArchiveContentToken`, a fresh E6
  delivery per request, `stream` or `x-accel`). Connected drives: `POST {external}/spaces/{id}/archives`
  (`ExternalDriveAdminService::prepareArchive()`, Google Docs as PDF, the service's K18), settings
  `CloudDrive.settings.archives.externalMaxFiles` / `externalMaxBytes`. Web: `useCreateDriveArchiveMutation`,
  `useCreateExternalDriveArchiveMutation`. Needs a drive service with E5–E7 and K18.
- **Connected drives, bulk:** `POST {external}/spaces/{id}/items/move` and `…/items/trash`, a result per item
  (`DriveExternalBulkItemResults`); web `useMoveExternalDriveItemsMutation`, `useTrashExternalDriveItemsMutation`.
- **Counts per family:** `GET /spaces/{id}/familyCounts` (the parameters of `…/children`; per family the files of the
  list under every filter except the families, `fileCount`, `folderCount` beside `items`; `DriveFamilyCount(s)`). Web
  `useDriveFamilyCountsQuery`. Needs a drive service with C19.
- **Copy to:** `POST /spaces/{id}/nodes/copy` (the service's G6; `DriveNodesCopyRequestDto`,
  `DriveNodeCopyResult` with `items` and `skippedInside`) and, for connected drives, `POST {external}/spaces/{id}/items/copy`
  (`ExternalDriveAdminService::copyItems()`, ddd-agents' `COPY_BATCH`; `DriveExternalBulkItemResult::$copiedFileCount`,
  `$refusedLines`, summed in `DriveExternalItemsBulkResponseDto`). Copy names in the host's language:
  `DriveSpacesService::LABEL_COPY_NAME`, `LABEL_COPY_NAME_NUMBERED`, `buildCopyNameTemplates()`, `findFreeCopyName()`.
  Needs a drive service with G6.
- **Lists:** `recursive` with `folderNodeId` (`…/children`, `…/familyCounts`) is the folder's subtree (the service's
  C1/C19 since the release with G6); without `folderNodeId` still the whole space.
- **Copies keep empty folders:** `items/copy` of a connected drive makes the empty folders below a copied folder (folder
  parts `isFolder` of the same `COPY_BATCH`; before, only folders holding a file were made). The agent's `copyFiles`
  between our spaces and connected drives, in both directions: `CloudDriveAgentDriveStoreService` implements
  `AgentDriveFolderTarget::ensureDriveFolder()` (our spaces, the write right), `ExternalDriveAgentStoreService::transferIntoMount()`
  sends the plan's `emptyFolderPaths` as folder parts of its one gated step (`DriveExternalCopyPart::ofFolder()`) and
  answers them as `createdFolderPaths`. Needs `mgamadeus/ddd-agents` with folder parts (`AgentDriveFolderTarget`,
  `AgentConnectionSendResult::$folderLines`).
- **Bulk skips with a code:** `DriveNodeBulkSkip::$reasonCode` (nullable; `REASON_*` constants: `NOT_FOUND`, `TRASHED`,
  `NOT_TRASHED`, `TRASHED_WITH_FOLDER`, `INTO_ITSELF`, `NAME_TAKEN`, `ROOT_FOLDER`, `LOCKED`, `HOLDS_LIVE_NODE`,
  `NOT_RELEASED`, `BLOCKED`, `CONTENT_MISSING`, `QUOTA_EXCEEDED`, `TOO_LARGE`, `TYPE_POLICY`, `TOO_MANY`, `INVALID`)
  beside `reason`, for move, trash, restore, purge, empty trash, copy and transfers; `addSkip()` of `DriveNodeBulkResult`
  and `DriveSpaceTransferResult` take an optional code. Null from a service without codes.
- **Agent `findFiles` in our spaces and connected drives:** `*.json` words are an extension search (several allowed,
  `angebot *.pdf *.docx`): the rest of the words is the name, one extension alone narrows the name search to `.json`,
  the exact ending is checked (`DriveNameQuery::extractExtensions()`, `hasOneOfExtensions()`). A search without words
  but with kinds (`kinds: ["FILE"]`) or other filters now lists the space or folder under them (the kinds go to the
  service) instead of finding nothing.
- **Connected drives, error codes:** the reads of a place (children, folders, search, item) answer one shape with
  `reasonCode` `FOLDER_NOT_FOUND_AT_PROVIDER` / `ITEM_NOT_FOUND_AT_PROVIDER` (404), `ACCESS_DENIED_AT_PROVIDER` (403),
  `CONNECTION_EXPIRED` (also when the call expired the connection) and the other unavailable reasons (403),
  `PROVIDER_UNAVAILABLE` (502), plus `agentConnectionId`, `driveSpaceId`, `driveExternalItemId`
  (`DriveExternalRefusalTrait`, `ExternalDriveAdminService::runPlaceRead()`). Decided by the provider's typed status:
  needs ddd-agents with `AgentConnectionProviderStatusTrait`.
- **Error answers by audience:** the service's release, `serviceStatus`, `serviceRelease`, `epoch` and ids in the
  service's sentence reach only an administrator in the INTERNAL audience (`DriveCallContextsService::mayExposeServiceInternals()`,
  hook `DriveCallContextProviderService::maySeeServiceInternals()`); partners and client APIs get the sentence without
  them. The exception's message (logs) is unchanged.
- **Changed:** `DriveSearchRequest::FAMILIES_BY_KIND` maps a kind to a list of families (`findFamiliesOfKind()`); the
  kind `TEXT` takes TEXT and CODE, like the agent's `findFiles` (`CloudDriveAgentDriveFileFinderService::FAMILIES_BY_KIND`).
- **Web: bulk reason codes** (`DriveNodeBulkSkip.reasonCode`, ddd-clouddrive-server ≥ 0.2.0). Move, trash, restore, purge and
  empty trash answer a `FileEntriesResult`; skipped nodes are said by `driveReasonTextOf` (7 more codes:
  `NOT_TRASHED`, `TRASHED_WITH_FOLDER`, `NAME_TAKEN`, `ROOT_FOLDER`, `LOCKED`, `HOLDS_LIVE_NODE`, `TOO_MANY`);
  `emptyDriveTrashFully` keeps the skipped nodes of every call.

- **Web: reasons of left-out entries in the person's language** (copy, bulk of a connected drive, ZIP).
  `driveReasonTextOf(reasonCode, reason)` (`screen/driveReasonTexts.ts`, keys `…__drive-reason`) decides by the
  `reasonCode` only; the server's English sentence is the fallback for a code the client does not know.

- **Web: search and filters in a folder look into its subtree** (ddd-clouddrive-server ≥ 0.2.0). The
  drive adapter sets `filters.subtree`; `driveChildrenArgOf` and `driveFamilyCountsArgOf` send the open folder with
  `recursive=true` (the whole space only without a folder).

- **Web: "Copy to …" in both drives**. Own spaces: `useCopyDriveNodesMutation`
  (`POST /spaces/{id}/nodes/copy`, `DriveNodesCopyArg`, `DriveNodeCopyResult` with `items` and `skippedInside`), adapter
  `copyEntries` (≤ 500 per call, `targetDriveSpaceId` for another space; the copy name of a taken name comes from the
  host's route, the client sends none), `driveCopyEntriesResultOf` (skipped once each, inner ones by path, a notice for copies
  waiting for their scan), copy targets `copyAcrossAreas` (writable spaces of our drive). Connected drives:
  `useCopyExternalDriveItemsMutation` (`POST {external}/spaces/{id}/items/copy`, ≤ 200 per call, same drive only, asked
  once, `refusedLines` named), `externalDriveCopyResultOf`.

- **Web: a connected drive's read failures by reason code**. `children`, `folders`, `search`
  and `items/{id}` decide by `reasonCode` only: `PROVIDER_UNAVAILABLE` → "%provider% is not answering right now" with
  Try again; `FOLDER_NOT_FOUND_AT_PROVIDER` → "This folder no longer exists at %provider%" with Check again and back to
  the root; `ACCESS_DENIED_AT_PROVIDER` → "No access at %provider% any more"; `ITEM_NOT_FOUND_AT_PROVIDER` takes the
  file out of the list; `CONNECTION_EXPIRED` / `…_PAUSED` / `…_ERROR` / `ROOT_GONE`, also mid-call, read the places
  again (`UseExternalDriveFileAdapterOptions.onPlaceUnusable`), so the place's lock replaces the list. The search over
  all places names the two new provider reasons. Pure `externalDriveReasonCodeOf`, `externalDriveListFailureOf`,
  `isExternalDrivePlaceReason`, `isExternalDriveItemGone`. Needs `@mgamadeus/ddd-admin-ui` with `FileListFailure`.
- **Web: numbers in the type menu**. `useDriveFamilyCountsQuery` (`GET /spaces/{id}/familyCounts`,
  `DriveFamilyCountsArg`, `DriveFamilyCount`, `DriveFamilyCountsResponse`, static `familyCounts`) and the adapter's
  `useTypeCounts` (own spaces and the shared view; connected drives show none); `driveFamilyCountsArgOf`. Needs
  `@mgamadeus/ddd-admin-ui` with `FileFiltersCapability.useTypeCounts`.
- **Web: "Connect a drive" and "Show test spaces" as navigator rows** (`FILE_NAVIGATOR_ROW_CLASS`, the icon on the rows'
  left edge, rows as in the main menu).

- **Web: the area head per place and its settings**. `CloudDriveScreen spaceHead`
  (`CloudDriveSpaceHeadOptions`: eyebrow, sentence, audience chip and tile per group or role, `switchRoles` for the
  switch between a parent's roles, e.g. Internal / Shared with partners) and `spaceSettings`
  (`CloudDriveSpaceSettingsOptions`: save the title, lock it with a reason and a link); connected drives head with the
  root's own name, kind, rights or connection state, account crumb, "Live from … · as of …" and reload
  (`useCloudDriveAreaHead`, `CloudDriveSpaceSettingsDialog`, `cloudDriveHeadTextOf`, `cloudDriveHeadTitleOf`,
  `cloudDriveSiblingSpacesOf`, `fillCloudDriveHeadText`, `externalDriveConnectionChipLabelOf`).
- **Web: navigator.** Worlds: count, the first ones, "N more Worlds", marks with initials, recently
  opened first (`orderCloudDriveParents`, `parentVisibleLimit`, `recentSpaceIds`); hidden (test) spaces dimmed with a
  badge (`hiddenSpaceIds`; the screen lists them only with `includeHiddenSpaces`, switch `onIncludeHiddenSpacesChange`
  in the foot); no place in the URL opens the place used last, else `startDisplayGroup` (`recentDriveSpaces.ts`:
  `parseRecentDriveSpaceIds`, `withRecentDriveSpace`, `startDriveSpaceIdOf`); icon defaults for UNASSIGNED / TESTS
  (`CLOUD_DRIVE_DEFAULT_DISPLAY_GROUP_ICONS`), roles Internal / Shared with their own icons; "Connect a drive" as a row.
- **Web: ZIP and bulk.** `useCreateDriveArchiveMutation` (`POST /spaces/{id}/archives`),
  `useCreateExternalDriveArchiveMutation`, `useMoveExternalDriveItemsMutation`, `useTrashExternalDriveItemsMutation`
  (types `DriveArchive*`, `DriveExternalItemsBulk*`); both file adapters implement `downloadEntries` and answer
  `moveEntries` / `trashEntries` with what they skipped (`driveArchiveViewOf`, `driveEntriesResultOf`,
  `externalDriveEntriesResultOf`, `EXTERNAL_DRIVE_BULK_LIMIT` 200); in a connected drive `moveFiles` / `trashFiles` of
  several files use the bulk calls too (no request per file; a skipped item fails the call with its reason). A link
  to a space of a connected drive (`?space=`) is no longer replaced by the start space while the drives still load;
  the connected-drive adapter asks nothing about a space of ours named for one render (`isOwnSpace`, no 404 of
  `external/spaces/{id}` when switching from a connected drive to a space of ours). Family `AUDIO` (the drive sends it; no mapping to
  `OTHER` any more). The list remembers view, sort and columns under `storageKey('file-manager', 'cloud-drive')`.
- **Web: places of a group under parent entries.** `DriveSpaceListItem` reads `parentGroupKey`, `parentLabel`,
  `roleKey` (`DriveSpaceRoleKey`), `roleLabel`, `sortRank`; `cloudDriveNavigatorOf` puts a group whose spaces name a
  parent (the Worlds) into its own section with one collapsed node per parent, its spaces named by their role
  ("Internal", "Shared with partners", a campaign) with `roleIcons` (`CLOUD_DRIVE_DEFAULT_ROLE_ICONS`) and the parent as
  the first crumb; the groups after it follow without a heading (`cloudDriveParentsOf`, `cloudDriveParentSectionKeyOf`,
  `CLOUD_DRIVE_OWN_AFTER_SECTION_KEY`). `useDriveSpacesQuery({ includeHiddenSpaces })`, `CloudDriveScreen
  includeHiddenSpaces` (test spaces, superadmins).
- **Web: connected drives per account.** A connection's node is named by its account (address first, connection name
  below); a place by its `rootName` with an icon of its kind (`DriveExternalRootKind`: `MY_DRIVE`, `SHARED_DRIVE`,
  `SHARED_FOLDER`, `FOLDER`; unknown = folder; `externalDriveRootIconKindOf`), a tooltip of path, kind and account, and
  the account as the first crumb.
- **Web: every order and filter of the drive.** `DriveListOrder` gains `updated`, `kind`, `extension`, `status`,
  `uploader`; `DriveListFilters` gains `families`, `updatedFrom` / `updatedTo`, `uploadedBy`; `useDriveUploadersQuery`
  (`GET /spaces/{id}/uploaders`); the file adapter offers them all (`types`, `updated`, `uploadedBy` with
  `useUploaders`; no people filter in the shared view), and `moveEntries` / `trashEntries` (one bulk call for files and
  folders). Family `CODE` and `OTHER` in `DriveFileFamily`.

## 0.10.2

- **Changed: a halted feed worker stays up.** `app:clouddrive:feed:consume --loopSeconds` with a halted consumer
  (`CURSOR_FROM_OTHER_EPOCH`) no longer exits with failure (a process manager restarted it in a loop): it says so once,
  looks again every `--haltedSleepSeconds` (default 60, `DriveFeedConsume::DEFAULT_HALTED_SLEEP_SECONDS`) and reads on
  after `app:clouddrive:feed:reset-cursor`. A single run (a cron) still ends with failure; the issue-log entry at
  CRITICAL is unchanged.

## 0.10.1

- **Fix:** `DriveFileVersion::$importSourceName` and `$importProvider` are checked by their form
  (`DriveFileVersion::IMPORT_NAME_PATTERN`) instead of a `Choice` over the file sources and connection providers of the
  validating process. The drive service validates the entity and knows neither the host's file sources nor ddd-agents,
  so every import from a host file source (e.g. `media/<id>` into an agent's drive) and every import with a provider
  was refused with 400 "Request contains invalid data". Takes effect once the service runs with this client.
- **Fix:** a 400 of the service with `validationErrors` names the refused fields in the client exception's message
  (`Request contains invalid data: importSourceName: The value you selected is not a valid choice.`), property names
  and the validator's sentences only, never the received values (`DriveServiceClient::summarizeValidationErrors()`).

## 0.10.0

Breaking: the package becomes the client of the drive service `mgamadeus/ddd-clouddrive-server`.
It owns no drive tables, workers, object store or scanner any more; every drive call goes over HTTP to the service.
Needs `mgamadeus/ddd` 3.53.0 (`LazyLoadRepo::REMOTE`; until the host pins it the client keeps
`DriveRemoteRepo::TYPE = 'REMOTE'`), `ext-sodium` and `symfony/http-client`. A host drops the drive's tables, message
transports, workers and drive crons and adds the two host tables `DriveOutboxEntries`, `DriveFeedConsumerCursors` with
the crons `app:clouddrive:feed:consume` and `app:clouddrive:outbox:send`. A host that had connected drives with 0.9
runs one destructive schema step with the schema-diff tools right after the code deploy, before a connected drive is
used and before it removes rows from or drops its old DriveSpaces table: DriveExternalSpaces, DriveExternalItems and
DriveExternalRenditions lose their foreign key to DriveSpaces, and DriveExternalRenditions drops the column and index
`storageKey`. The package ships no SQL. Until then, a mirror row with a space id of the service fails on the old
foreign key. Upgrade notes: README, scope:
`docs/client-scope-ledger.md`.

- feat(remote): `DriveServiceClient` (credential, EdDSA-signed call context per call with `cb`, context registration
  from 6 KiB, operation keys stable across retries, retries on 502/503/504 and `OPERATION_IN_PROGRESS`, refusals as
  `DriveService*Exception` with `reasonCode`), remote repositories `Repo/Remote/*` bound with `isDefault: true`.
  Environment `CLOUDDRIVE_SERVER_BASE_URL`, `CLOUDDRIVE_SERVER_CREDENTIAL`, `CLOUDDRIVE_HOST_ID`,
  `CLOUDDRIVE_CONTEXT_KEY_ID`, `CLOUDDRIVE_CONTEXT_SIGNING_KEY` (Ed25519 seed, standard base64).
- feat(rights): `DriveCallContextProvider` with the default `DriveCallContextProviderService` and
  `Testing/DriveCallContextProviderContractTestCase`; `DriveCallContextsService` (`runAsSystem`, `runWithContext`,
  innermost wins, `runWithAudience`). Rights extensions and `DriveSpaceRightsContractTestCase` removed; host overrides
  work with principal keys instead of account ids.
- refactor(core): the client services keep their method names and call the service routes B–L; space kinds and labels
  from L2 (`DriveServiceSettingsService`), status from L1 (`DriveServiceStatusService`); `spaceKinds.php`,
  `typePolicies.php`, message handlers, `app:drive:*` commands, scanners, SVG sanitiser, text merge, renditions and the
  activity recording moved to the server.
- feat(content): bytes always pass the host. Downloads: host content URL, a fresh E3 token per request, then
  `CloudDrive.settings.content.deliveryMode` `stream` (E4 streamed, Range/ETag/206/304/416) or `x-accel`
  (`X-Accel-Redirect: <accelInternalPrefix>/deliveries?token=…`; Cache-Control, Referrer-Policy, nosniff are the
  service's); env `CLOUDDRIVE_DELIVERY_MODE`, `CLOUDDRIVE_ACCEL_INTERNAL_PREFIX`. Uploads: the host routes stream to
  F3/F4 with credential and token; no upload URL or token reaches the browser. `CLOUDDRIVE_CONTENT_TOKEN_SECRET` without
  fallback. Working-copy byte paths answered absolute on `CLOUDDRIVE_SERVER_BASE_URL`.
- refactor(agents): the agent drive store, finder, browser sink, eval participant, file source and management tools
  call the drive service; own drives by space key `agentSpace:<id>`; `AgentSpaceDriveSpaces` and
  `AgentOwnDriveSpaceRightsExtensionService` removed.
- feat(external): connected drives keep their mirror tables under `Repo\DB\External\` without foreign keys; bytes in the
  service under `external:<agentConnectionId>:<rootProviderItemId>` (SYSTEM only); host outbox (24 h retry) and feed
  consumer (`PURGED`, `SPACE_ERASED`, `TRANSFER_PREPARED`).
- feat(web): `@mgamadeus/ddd-clouddrive` types carry principal keys and `spaceKey`, `ownerPrincipalKey`, `changeSeq`;
  upload paths unchanged (minor).
- fix(remote): `DriveCallContextSigner` and `DriveServiceResponse` carry `#[Exclude]`: they are value objects in a
  `Services` namespace with scalar constructor arguments, so a host's autowiring failed on them (`lint:container`:
  "Cannot autowire service DriveCallContextSigner: argument $hostId").
- fix(feed): one bad event no longer stops the feed. Every event (a run of `PURGED`: one unit) runs in its own
  savepoint (`DriveHostTransactionsService::runInSavepoint()`); a failing one keeps the events before it, the cursor
  stays before it with an error count (`DriveFeedConsumerCursor::$failingEventCursor`, `$failedAttempts`) and after
  `DriveFeedConsumerService::MAX_EVENT_ATTEMPTS` (5) it is reported to the issue log and passed over. The purge port
  runs each `DriveNodeLifecycleListener` in its own savepoint (a database error on PostgreSQL no longer aborts the
  page) and throws the first failure after all ran (was: a logged warning). The cursor only moves forward
  (`compareCursors()`; a `nextCursor` before the stored one is refused).
- feat(feed): feed epoch (J1 `epoch`). The cursor row keeps the feed's epoch (`DriveFeedConsumerCursor::$epoch`) and
  sends it with every page; a row without one (the first page after the update, or after a reset) takes the page's. A
  409 `CURSOR_FROM_OTHER_EPOCH` (the body's current `epoch` in the log) or a page of another epoch halts the consumer
  (`$haltReasonCode`, `$haltedAt`; one issue-log entry at CRITICAL; the command ends with failure; nothing read) until
  `app:clouddrive:feed:reset-cursor [--consumer=…] --to-start` (`resetCursorOfConsumer()`: cursor and epoch reset,
  halt and error count cleared; without `--to-start` it shows the state). README › Restore drill. Schema: five nullable
  columns on `DriveFeedConsumerCursors` (`epoch`, `failingEventCursor`, `failedAttempts`, `haltReasonCode`,
  `haltedAt`).
- feat(remote): the 409 reasons `FOLDER_TRASHED`, `BLOB_PURGED`, `NODE_LOCKED_BY_TRANSFER`, `CURSOR_FROM_OTHER_EPOCH`
  as `DriveServiceConflictException::REASON_*` constants (the sandbox matches them).
- fix(remote): an unknown route (404 with the service's route sentence or reason `ROUTE_NOT_FOUND`, or a 404 that is
  no JSON object of the service) and a 405 are `DriveServiceProtocolException` (`REASON_ROUTE_NOT_FOUND`,
  `REASON_METHOD_NOT_ALLOWED`), never a node's `DriveServiceNotFoundException`; the outbox retries them (release skew
  during a rollout).
- feat(remote): every refusal carries the service's release (`X-App-Release`, plain version strings only) in
  `$serviceRelease` and its message; issue-log entries of the outbox and the feed name it (`serviceRelease`).
- refactor(host transactions): `DriveHostTransactionsService::runInTransaction()` and `runInSavepoint()` forward
  `mixed ...$arguments` to the callback: pass `$this->method(...)` with its arguments instead of a closure. Overrides
  of `runInTransaction()` must add the parameter.
- fix(transfers): the synchronous transfer runs the `DriveSpaceTransferListener::onNodesTransferred()` re-links in one
  host transaction without swallowing a throw: a failing listener rolls the re-links back, H4 is not sent, the transfer
  stays PREPARED and the error is thrown (was: a warning, links lost).
- fix(remote): no exception, issue-log entry or outbox `lastError` carries a URL or a query
  (`DriveServiceClient::removeUrlsFromMessage()`, `DriveOutboxService::buildLastError()`); a transport error is not
  chained.
- fix(remote): URLs handed out (staged uploads, restore grants) and sent back resolve to the service path again
  (`resolveServicePath()`): a service URL with a base path no longer gets the path twice.
- feat(remote): `service.runnerBaseUrl` (`CLOUDDRIVE_RUNNER_BASE_URL`, default `url`) for the URLs handed to the
  sandbox runner (`buildRunnerUrl()`, `getRunnerBaseUrl()`); `service.extraHeaders` (`CLOUDDRIVE_SERVER_EXTRA_HEADERS`,
  JSON object, values never logged) and `service.clientCertificatePath`/`clientKeyPath`
  (`CLOUDDRIVE_SERVER_CLIENT_CERT`/`_KEY` → `local_cert`/`local_pk`) for a gateway in front of the service
  (`buildHttpClientOptions()`).
- fix(locks): `app:clouddrive:feed:consume` refreshes its lock after every page, `app:clouddrive:outbox:send` after
  every entry (`consume(…, $heartbeat)`, `sendDueEntries(…, $heartbeat)`); a lost lock stops the run.
- fix(outbox): entries of the same path keep their order: one waits while an older one of its path is pending
  (`heldBackCount`), so `UNLINKED` never overtakes a `LINKED` that waits for its retry.
- fix(rights): a SHARED audience the host's provider gives an account (a partner login) is never lifted: no mount,
  `setCurrentAudience()`, `runAsSystem()`, rights switch, outbox entry or content token turns it into INTERNAL, so the
  service applies an area's write lock to every call of that account (`DriveCallContextsService::resolveAudience()`).
- fix(rights): the provider's impersonation (`onBehalfOfPrincipalKey` of a staff member acting for an account) reaches
  the call context, the outbox claims, the history and content tokens: token key `g` = the acting account
  (`DriveContentToken::$actingAccountId`), its fetch acts as that principal on behalf of the token's account
  (`DriveCallContext::ANONYMOUS_PRINCIPAL_KEY` marks nobody).
- fix(agents): `CloudDriveBrowserFileSinkService::buildOperatorContext()` refuses an operator that does not resolve
  (`ForbiddenException`): the sink never writes as nobody.
- test: unit suite without a server; integration suite against the real server (`DDD_CLOUDDRIVE_SERVER_TEST_DB=1`).
- feat(remote): `DriveServiceConflictException::REASON_UPLOAD_COMPLETED` (`UPLOAD_COMPLETED`): a single PUT (F3, I16)
  on a blob that is no longer UPLOADING is refused with 409; read the blob instead of sending again.
- fix(content): a PUT on an upload that is already completed answers 409 `UPLOAD_COMPLETED` with its `reasonCode`
  (was 400 "not open for bytes"): the host reads the completed state from F2 (`isContentKnown`, no token).
- fix(content): the `x-accel` answer carries `Content-Type: application/octet-stream`
  (`DriveContentStreamsService::ACCEL_CONTENT_TYPE`) instead of the kernel's default `text/html; charset=UTF-8`.
  nginx kept that charset on the internal redirect, so a binary delivery went out as `image/png; charset=UTF-8`.
- test: the suite removes `CLOUDDRIVE_*` from the process environment in its bootstrap. A host's pod with real values
  no longer overrides the suite's own settings.
- refactor(working copies): `DriveWorkingCopiesService::completeStagedBlob()` takes Core's
  `ObjectStorageUploadedParts` instead of `array{partNumber, etag}` rows (`buildPartsBody()` sends them sorted by part
  number). Callers pass the typed set.
- refactor: tuples on service and entity surfaces became value objects: `DriveUploadPartRange(s)`
  (`DriveBlobsService::buildPartRanges()`), `DriveUploadTarget` (`DriveUploadBytesService::findUploadTarget*()`),
  `DriveFilePath` (`DriveVersionsService::splitFilePath()`), `DriveSpaceAnswer` / `DriveSpacesAnswer`
  (`DriveSpacesService::findSpaceAndItem()`, `listSpaces()`, `querySpaces()`), `DriveNodeWriteAnswer`,
  `DriveReleasedBlob` and `DriveNodeListPage` (`AgentDriveServiceCallsService`), `DriveServiceRequestParts`
  (`CloudDriveControllerTrait::buildDriveServiceRequestParts()`). Overrides of these methods change their return type.
- refactor: no closures in regular methods: `DriveServiceCallsTrait::runAsSystem()` and
  `DriveBlobsService::runSystemRoute()` forward `mixed ...$arguments` like the other runners; shared helpers
  `DriveServiceClient::removeNullValues()`, `removeNullAndEmptyValues()`, `normalizePositiveIds()`,
  `findObjectElements()`.

## 0.9.0

- **Card head for the file canvas** (`./canvas`): `registerCloudDriveCanvases({ fileHeaderVariant: 'title' })` hands
  admin-ui `FileViewer` `headerVariant: 'title'` (large name, icon buttons with a tooltip, ⋯ menu) and shows "Show in
  the drive" as an icon button; the card head takes the pane's title row at any width. Default `row` unchanged.
- **Where the file lies, above its name** (`./canvas`, `title` head only): the file canvas hands `FileViewer` an
  `eyebrow` „File · ‹space› › ‹folder›“ (text key `File · %location%`; the folder only when it is not the space's root,
  read through the node route the canvas already uses; nothing while the space's name is unknown;
  `fileLocationOfDriveNode()`). Needs @mgamadeus/ddd-admin-ui 0.11 (`FileViewer` `eyebrow`).
- **The drive canvases name themselves** for a host frame: file and folder canvas report the node's name through
  ddd-agents `useCanvasLabel()` (`canvasLabelOfDriveNode()`). Breaking for `./canvas`: the web peers rise to
  @mgamadeus/ddd-agents 0.14 (`useCanvasLabel`) and @mgamadeus/ddd-admin-ui 0.11 (`FileViewer` `headerVariant`); adopt
  the three releases together.
- docs: the skill covers 0.7.0 and 0.8.0 (`knowledge-check.json`, gate `check --since v0.6.1` green): new references
  for the scanners and clamd, the reason codes, ingest and the bulk transport, connected drives and the search over
  every space, the copy origin, the browser file sink, the screen with its places and every web export, the agent
  part; README: the removed rendition hook sentence is gone.

## 0.8.0

Breaking: needs `mgamadeus/ddd-agents` 0.13 and `mgamadeus/ddd` 3.49.3; with the browser `mgamadeus/ddd-agent-browser`
0.7. New columns on `DriveBlobs` (`stateReasonCode`, `scanLimitBytes`, `ingestDispatchedAt`, `ingestHandledAt`),
`DriveFileVersions` (`importSourceName`, `importSourceReference`, `importAgentConnectionId`, `importProvider`) and
`DriveExternalItems` (`modifiedByName`): apply the schema diff before the new code runs.

- **Scan limit as a typed reason.** `DriveBlob::$stateReasonCode` (SCAN_INFECTED, SCAN_TOO_LARGE, SCAN_TIME_LIMIT,
  SCAN_NO_LOCAL_ROOM, SCAN_FAILED, TYPE_POLICY, STORE_OBJECT_MISSING, CONTENT_MISMATCH) and `$scanLimitBytes`. A file
  above the scanner's limit is hashed from the store and BLOCKED with SCAN_TOO_LARGE without a download (scan status
  BLOCKED, not INFECTED); a file that needs more local room than `ingest.localScratchBytes` / the free space is
  SCAN_FAILED before the download; the maintenance rescans SCAN_TOO_LARGE blobs once the limit allows their size.
  Scanners may implement `DriveSizeLimitedMalwareScanner`. Old BLOCKED rows get their code from a one-time data
  update of the schema change, never from parsing the text.
- **clamd scanner.** `malwareScanner: clamd` (settings block `clamd`) streams each file from the store through
  INSTREAM: no local copy, no signature load per file; fails closed. A scan stopped by MaxScanTime is SCAN_TIME_LIMIT
  (a failed scan, rescanned). `DriveStreamingMalwareScanner` for host scanners that take chunks.
- **Bulk ingests on their own transport.** `DriveIngestVersionMessage::$isBulk`, `DriveVersionsService::ingestVersion(…,
  $isBulk)`: with `bulkIngestTransport` on, maintenance and job ingests go to `drive_ingest_bulk` (define the transport
  and a consumer first). No repeated ingest message: `DriveBlob::$ingestDispatchedAt` / `$ingestHandledAt`; the
  maintenance sends a waiting blob again only after its message was handled or `ingestLostMessageHours` passed.
- **Where a copy came from.** `DriveFileVersion` keeps the typed import origin (set by the import;
  `DriveImportsService::importFileContent()` takes `?DriveImportOptions`). `GET …/nodes/{id}` answers `copyOrigin`
  (`DriveFileCopyOrigin`; connection, account, original name, path and link only while the reader reaches the
  connection; never for partners), list items `copySourceName` / `copyProvider` (`DriveFileCopyOrigins`). No backfill.
- **File canvas head in the pane's title row** from 640 px (`CANVAS_TITLE_ROW_MIN_WIDTH_PX`).
- **Browser sink** (`CloudDriveBrowserFileSinkService`): no type refusals (HTML, SVG, PDF and programs are stored and
  readable as attachment only), large files in parts, safe folders, tag `web-download`, states `scanPending`, `locked`
  and `quarantined`, `findStoredFiles()` and `findFileStates()`.
- **Agent search and mirror.** findFiles in our spaces also finds a name by its stem; the mirror of a connected drive
  follows a rename, move or trash of the connection tools without a provider call; mounts resolve a bare provider item
  id; the place line and the refusal of a connected drive name the connection tools; `CloudDrive.Management` leaves
  connected drives to `Agent.Connections.Files`.
- **Web: the places as a navigator** (`CloudDriveScreen` `placeNavigator`, needs `@mgamadeus/ddd-admin-ui` with the
  file manager's `navigator`, `renderOverview`, `renderAreaHeader`, `renderAreaLock` and `areaSearch`). An overview while
  the URL names no space (`CloudDriveOverview`: our spaces as cards, pinned and grouped; the connected drives by
  connection with state, visibility, the reader's rights per place, "Reconnect" and the empty and error states); a
  navigator from `md` (`cloudDriveNavigatorOf`: our spaces pinned, flat or in collapsed groups; each connection a node
  with its places and state, also without places; "Connect a drive"); the banner in the open place's head with
  `statusSince` and "Reconnect" (`buildReconnectHref`, shown to whoever may), "Manage connection" only for them; a place
  that cannot be read shows `ExternalDrivePlaceLock` and is not asked. One search over every place
  (`createCloudDriveAreaSearchHook`: our spaces in one `GET …/search`, each usable connected drive in its own, at once;
  each place shows as it answers, a place not searched names why and its next step). The details drawer of a file of a
  connected drive shows its origin, the reader's access and the agent path (`externalDriveFileDetailsOf`); a native
  document has no size (`hasNoSize`). New hooks `useFetchDriveCrossSpaceSearchMutation`,
  `useFetchExternalDriveSearchMutation`; types `DriveExternalConnectionListItem`, `DriveSearchFilters`,
  `DriveCrossSpaceSearchArg`, `DriveCrossSpaceSearchResponse`, `DriveExternalUnavailableReason`. Hosts:
  `buildReconnectHref`, `connectDriveHref`.
- **New: connected drives as places of the file manager.** `GET …/external/spaces/list` also answers `connections`
  (`DriveExternalConnectionListItems`: every drive connection the account reaches, also one without a released root
  or expired, with state, `statusSince`, visibility, owner, `isOwn`, `canReconnect`, `canManage`, `placeCount`; no
  provider call; another account's private connection never). `DriveExternalSpaceFacts` gains `statusSince`,
  `canReconnect`, `agentMountName`; `DriveExternalItemDetails` and every `DriveExternalNodeListItem` gain `agentPath`
  (`drivespaces/<mount>/…`) and the list item `modifiedByName`.
- **New: an unusable connection is refused before any provider call** with `DriveExternalSpaceUnavailableException`
  (403, `reasonCode` `CONNECTION_EXPIRED`, `CONNECTION_PAUSED`, `CONNECTION_ERROR`, `ROOT_GONE`, plus
  `agentConnectionId`, `driveSpaceId`).
- **New: `GET …/search` (`searchDriveNodesAcrossSpaces`, `DriveSearchService`):** one search over every space of ours
  the caller reads, external spaces never; `spaceIds` narrows it.
- **New: one request shape for every search** (`DriveSearchRequest`: `query`, `kinds`, `changedSince`, `changedUntil`,
  `minSizeBytes`, `maxSizeBytes`, `inContent`, `continuation`, `limit`) on both per-space search routes and the new
  route; the older field names stay valid. Answers name `unsupportedFilters` and `isCut`; an external search no longer
  refuses a filter the provider cannot apply, it names it. `DriveNodeListQuery::$kinds`,
  `DriveNodesService::findNodesOfSpacesByListQuery()`, `applyKindsFilter()`, `buildFamilyCondition()`.
- **Schema:** `DriveExternalItems.modifiedByName` (nullable `VARCHAR(255)`), filled from the provider item's
  `modifiedByName` when the adapter delivers it. An application applies its schema diff.

What an application changes: apply the schema diff (the columns above); define `drive_ingest_bulk` and a consumer
before switching `bulkIngestTransport` on; the web screen needs `@mgamadeus/ddd-admin-ui` 0.10 and
`@mgamadeus/ddd-agents` 0.13.

## 0.7.0

Breaking: needs `mgamadeus/ddd-agents` 0.12. The skill and its tool package are renamed.

- **External drives as a second admin surface.** `CloudDriveExternalControllerTrait`: spaces, a space's facts, children,
  search, an item's details, folders, create a folder, move, trash, content, upload and copy into the own drive (the
  DTOs `DriveExternal*`). `ExternalDriveAdminService` serves them; lists are object sets
  (`DriveExternalItems`, `DriveExternalNodeListItems`, `DriveExternalSpaceListItems`).
- **Google Drive roots.** Shared drives and rule roots of a connection are mounted as external drives; the search
  takes the filters of `AgentConnectionDriveSearchFilters`.
- **Agent.Files over the drive.** `CloudDriveAgentDriveFileFinderService` answers `findFiles` for the own drive and
  mounted spaces; `CloudDriveAgentFileChangesService` records the file changes of a call; copies between an external
  drive and the own drive through `ExternalDriveStepContentSourceService` and the transfer value objects
  (`DriveExternalCopyParts`, `DriveExternalTargetFolder`, `DriveTransferSource`).
- **CloudDrive.Management.** The skill manages the drive (facts, versions, history, commit, organize, folders, trash,
  quota, write lock, malware rescan, a folder beside the chat); finding, listing, reading, copying and showing files
  are Agent.Files of ddd-agents. It refuses `external/<id>` items.

### What an application changes

- `mgamadeus/ddd-agents` ^0.12.0 (older versions conflict).
- Skill `CloudDrive.Files` → `CloudDrive.Management`, package id `clouddrive.files` → `cloudDrive.management`,
  class `CloudDriveMCPPackage` → `CloudDriveManagementMCPPackage` (`renames.json`). The tool `findDriveFiles` of this
  package is gone (its request DTO `DriveFilesFindRequestDto` too); `findFiles` of Agent.Files replaces it.
- Mount the external drive admin endpoints with a controller of the application that uses
  `CloudDriveExternalControllerTrait`, if the admin screen shows external drives.

## 0.6.1

- Release of 0.6.0 on npm as well: the tag v0.6.0 did not publish `@mgamadeus/ddd-clouddrive` (its `web/package.json`
  still named 0.5.5). No code change; `mgamadeus/ddd-clouddrive` 0.6.0 and 0.6.1 are the same code.

## 0.6.0

- **New (with AgentConnections of ddd-agents): external drives.** A root of a drive connection (capability FILES) is a
  space of kind `externalDrive`, bound by a `DriveExternalSpace` row (new table `DriveExternalSpaces`); a metadata
  mirror (`DriveExternalItems`) and materialised renditions (`DriveExternalRenditions`) serve the agent's read-only
  mount and document reads. Authorized only through the connection (`ExternalDriveSpacesService::requireReachOfSpace`,
  per agent space); the drive's own rights never reach an external space, not even for an unrestricted caller.
  Registered only beside AgentConnections (`CloudDriveModule::AGENT_CONNECTIONS_CLASS`); needs the ddd-agents release
  that ships AgentConnections. `DriveSpaces` gets no new column.
- Installation check: the external drive tables are required only while the drive and AgentConnections are enabled.

## 0.5.5

- **Removed: the media library bridge and the tool `importDriveFileToMediaLibrary`.** A file of the drive goes into a
  host's media library through the host's own sink over Core's file sources (`drive/<id>`); the drive needs no port for
  it. Gone: `DriveMediaLibraryBridgeService`, `DriveMediaImport`, `DriveMediaImportResult`,
  `DriveFileMediaImportRequestDto`, the tool and its lines in the package description, the skill `CloudDrive.Files`
  and the README. A host that overrode the bridge or redeclared the tool removes its override with this version. The
  host event type `IMPORTED_TO_MEDIA_LIBRARY` stays valid (`HOST_EVENT_TYPE_PATTERN`): a host's import records it.

## 0.5.4

- **Fixed: an imported picture whose metadata is removed keeps a name and type that fit its bytes.** The strip writes
  a HEIC picture as JPEG; the copy kept the source's name (`.heic`) and content type. Now the content type is read from
  the stripped bytes and the name's extension follows it (`photo.heic` → `photo.jpg`; a fitting extension such as
  `.jpeg` stays). `DriveImportsService::adaptNameAndTypeToBytes()`.
- **New: `DriveImportsService::findImportRefusals()`** — the refusals of the checks before the bytes (write right, the
  source's facts, the flow rule, a consent it asks for) without reading or writing anything;
  `DriveImportResult::$refusedFileReferences` and `addRefusal()`. `buildImportFlowTarget()` is public.
- **New (with ddd-agents ≥ 0.7.9): `CloudDriveAgentDriveSavePrecheckService`**, the drive's `AgentDriveSavePrecheck`:
  `saveDriveFile` into a consent mount no longer asks the owner for a file of another source that the flow rule refuses
  anyway (e.g. a person's own file into a shared space); the consent names only the files that can be copied. The
  mount consent itself is unchanged. Registered only beside the port (`CloudDriveModule::AGENTS_SAVE_PRECHECK_CLASS`).
- Skill and README corrected: the caller's working copy IS marked for a pull; a decision that asks for consent is met
  by the agent only through a `WRITE_WITH_CONSENT` mount.

## 0.5.3

- Skill `ddd-module-clouddrive-specialist`: host duties (rights extension, personal folders, the admin and content
  routes, the partner audience, the npm screen, canvas viewer and cards source), the admin endpoints in short,
  `findAudienceOfPath()`, the import chain per file (`buildFileName()`, `buildSourceLabel()`, the caps) with example
  answers, and `importFilesOfOtherSources()` (how the agent's mount sets the import options). Documentation only.

## 0.5.2

- New agent skill for developers: `.claude/skills/ddd-module-clouddrive-specialist` (a map of the drive's topics to the
  README, the rules that bite, the source `drive`, `DriveImportsService::importFiles()`, the switch
  `isDerivedObjectWriteAllowed()`, the agent part, troubleshooting). Linked into applications by `ddd-link-skills`.
  Documentation only.

## 0.5.1

- README: section "Files of other sources" (the source `drive`, its audiences and `personalFolders`, and
  `DriveImportsService::importFiles()` with its order of checks, options, result and refusals). Documentation only.

## 0.5.0

**The drive is a file source, and takes files of other sources.** Requires `mgamadeus/ddd` ^3.48.0 (the `FileSource`
port). No table change; the npm package is unchanged apart from its version.

- **New `CloudDriveFileSourceService`** (source `drive`, reference `drive/<nodeId>`): facts and bytes of a file node
  under the reader's rights, the released current version only (a file in the scan, blocked or in the trash has no
  content), read through `resolveContentDelivery()` and the object storage on the server. Audience: PERSONAL below a
  personal root folder (`CloudDrive.settings.personalFolders`, none by default: a host that keeps people's own data in
  root folders names them, e.g. `['customer-files']`), SHARED in a shared space, else INTERNAL. Objects of the blob store that are no drive file (other prefixes of the same bucket) are never
  reachable: the source reads node → version → blob only.
- **New `DriveImportsService::importFiles(FileReferences $fileReferences, DriveSpace $driveSpace, string $folderPath,
  ?DriveImportOptions $driveImportOptions = null): DriveImportResult`**: copies files of any `FileSource` into a
  folder. Per file: the write right of the space, the application's flow rule
  (`FileFlowPolicyService::decideFileFlow()` with `FileFlowTarget::forStore('drive', …)`; a refusal becomes a line of
  the result, a needed consent stops the file until `DriveImportOptions::$hasOwnerConsent`), the bytes read capped
  (`CloudDrive.settings.maxImportBytes`, default 50 MB), metadata removed when the rule says so, then the drive's own
  write path (version, ingest and scan as every upload; origin `IMPORT`, comment `imported from <label>
  (<reference>)`). The history shows `IMPORTED from <label> (<reference>)` (a host event, no schema change);
  `expiresAfterDays` of the decision is set on the node. At most 50 files per call. Working copies are asked to pull.
- **`CloudDriveAgentDriveStoreService::saveDriveFiles()` copies across stores**: a source that is a reference of
  another file source (ddd-agents ≥ 0.7.0 hands it over with the mount store `files`) goes through
  `DriveImportsService`; the owner's consent of a `WRITE_WITH_CONSENT` mount counts as the consent of the flow rule.
- New `DriveNode::ORIGIN_IMPORT`.
- **Removed (deprecated since 0.4.1): `DriveOfficeRenditionsService::isConversionStartAllowed()`.** The rendition route
  and the installation check `driveRenditions` ask `DriveBlobsService::isDerivedObjectWriteAllowed()`, the one switch for
  every derived object. A host's same-path override of the removed method no longer decides anything: move it to the
  switch.
- **Fix: `DriveWorkingCopiesService::findNewestWorkingCopy()` threw a DQL syntax error** (`ORDER BY COALESCE(…)`:
  DQL orders by a selected value only). The last change is a hidden select now. The lookup was reached only by a
  caller without a working copy key (a sandbox that named none, the browser file sink, and now the import).
- Tests: the source (rights, audiences, unreleased and trashed files, foreign objects of the bucket never read), the
  import (rights, refusal, consent, cap, metadata, expiry, history), the agent store's cross-store save.


## 0.4.2

The drive takes part in `app:agent:check-installation` of `mgamadeus/ddd-agents` ≥ 0.5.0 (registered only beside it,
`Services\Installation\` keyed to its port `AgentFeatureTableConditionProvider`). No table change, PHP API otherwise
unchanged; the npm package is unchanged apart from its version.

- **Check `driveRenditions`** (`DriveRenditionsInstallationCheckService`): `officeRenditions.enabled` is on but
  `DriveOfficeRenditionMessage` is routed to no transport a worker consumes — the sentence of
  `DriveOfficeRenditionsService::findRenditionRoutingProblem()`. BLOCKING, since the rendition route then answers
  `FAILED` (`NOT_ROUTED_TO_WORKER`) for every file without a stored PDF; a WARNING where this environment starts no
  conversion (the switch for derived objects, or the deprecated `isConversionStartAllowed()`, answers false). Nothing
  is reported with renditions off or routed to a worker.
- **Tables only while the drive is enabled** (`DriveFeatureTableConditionProviderService`): `missingTables` requires
  the drive's tables (every DB entity of the package, `DRIVE_TABLE_ENTITY_CLASSES`) only while the drive's object
  store (`CloudDrive.settings.objectStorageName`) is configured; a store whose configuration throws counts as enabled.
  Before, every drive table was required on every host with the check (ddd-agents ≥ 0.4.0).
- `DriveBlobsService::getObjectStorageName()` and `DEFAULT_OBJECT_STORAGE_NAME`.
- `mgamadeus/ddd-agents` ^0.5.5 as dev version (the suite runs against it); the conflict stays `<0.3.13`, so 0.3.14
  up to 0.5.x install. `isConversionStartAllowed()` stays deprecated and is removed in 0.5.0.

## 0.4.1

Needs `@mgamadeus/ddd-admin-ui` ≥ 0.8.1 for the picture of an SVG. No table change.

- **Deprecated, still honoured, removed in 0.5.0:** `DriveOfficeRenditionsService::isConversionStartAllowed()`. The
  rendition route still asks it, and its default now answers `DriveBlobsService::isDerivedObjectWriteAllowed()`, so a
  host's 0.4.0 same-path override keeps deciding for the rendition. The sanitised SVG copy asks only the new switch.
  Move the override to `DriveBlobsService::isDerivedObjectWriteAllowed()` (a same-path subclass of the blobs service,
  with its service alias) before 0.5.0.
- **A conversion never runs inside a web request.** With `officeRenditions.enabled` on and
  `DriveOfficeRenditionMessage` routed to no asynchronous transport (no routing entry, or a `sync://` /
  `in-memory://` transport), Messenger would convert inside the request. The rendition route of a web request then
  answers a stored state (a PDF that exists stays READY) and otherwise `FAILED` with the reason code
  `NOT_ROUTED_TO_WORKER` ("This file has no PDF preview yet: PDF previews are not set up to be created in the
  background here."), writes no marker and dispatches nothing; the issues log gets one warning per process. The
  routing is read from the compiled container (Core's `WorkerTransportsService`, matched as Messenger's senders
  locator matches: the class, a parent class, an interface, `*`). The command line (a console command, a worker)
  still converts in-process. `DriveOfficeRenditionsService::isRenditionMessageRoutedToWorker()` and
  `findRenditionRoutingProblem()` (a sentence, or null) are public for a host's installation or health check.
- `DriveBlobsService::isDerivedObjectWriteAllowed()` (default true) is the host's one switch for an environment whose
  reads must leave store and queue untouched (a workspace on another environment's data). It covers every object the
  drive derives from a blob while a file is only read: there the rendition route only serves a stored PDF (`FAILED`
  otherwise, nothing dispatched, no marker), and an SVG is served as its sanitised copy only when the copy exists
  (none is made; the SVG stays an attachment).
- **An SVG as a picture in the viewer:** `hasSanitizedImage` on `DriveNodeListItem` (the server offers the picture: a
  sanitiser is registered, the released SVG is within 2 MB) and on `DriveFileCard` (its `inlineUrl` is the sanitised
  copy); `DriveContentGrantsService::isSanitizedImageOffered()`. The content route is unchanged: an INLINE grant of an
  SVG serves the sanitised copy as `image/svg+xml`, inline, `nosniff`, with the sandbox CSP, and a download the
  uploaded file as an opaque attachment. The copy is made at the first such grant of a blob and kept next to it, so
  files uploaded before get their picture too. Web: the adapter answers `getDownload` variant `SANITIZED_IMAGE` with
  the grant's URL only when the grant is inline and `image/svg+xml` (`isSanitizedImageGrant`), otherwise `failed` —
  the viewer of `@mgamadeus/ddd-admin-ui` ≥ 0.8.1 then draws it in an `<img>` with zoom, in the drawer, the file
  canvas and the folder canvas; a `DriveFiles` card of such a file opens the file canvas. `DriveContentGrant.isInline`
  in the web types.

## 0.4.0

Needs `@mgamadeus/ddd-admin-ui` ≥ 0.8.0 and, for the canvases, `mgamadeus/ddd-agents` / `@mgamadeus/ddd-agents` ≥ 0.3.14.
No table change.

**Behaviour change — the agent no longer overwrites blindly.** `saveDriveFile` and the browser file sink used to write
on top of whatever version was newest. Now they compare and swap on the newest version they read, and `saveDriveFile`
refuses a copy made from an older version of the target than its newest; the agent gets a refused line that says how
to go on (read the target's newest version, take its changes, save again, or save under another name). A host whose
flows relied on "the agent always overwrites" sees these refusals; nothing is written over a version a person saved
meanwhile.

**Upgrade steps for a host:**
- Office renditions stay off until `CloudDrive.settings.officeRenditions.enabled` is set. Before switching them on:
  route `DDD\Domain\CloudDrive\MessageHandlers\DriveOfficeRenditionMessage` to a transport `drive_render`, add its
  consumer to the worker list (`config/system/workers.yaml`, only together with the transport), give that worker an
  image with LibreOffice, fonts, `timeout` and `prlimit`, and no network beyond the object store, database and broker.
- An environment that must not start conversions (a workspace on another environment's data) overrides
  `DriveOfficeRenditionsService::isConversionStartAllowed()` in a same-path subclass (with its service alias).
- `GET …/nodes/{driveNodeId}/rendition` is a read for the viewer (it may dispatch a conversion and write marker
  objects next to the blob, never a table row): a host that classifies routes by effect lists it as a read.
- A host that overrides the skill file `CloudDrive.Files` adds `DriveFolder` to `providesWidgetTypes` and the lines
  on `showDriveFolder` and on the owner's edits.
- Web: `registerCloudDriveCanvases(…)` once per page load next to `registerDriveFileCardsSource`; hand
  `loadCodeHighlighter` and `renderMarkdown` (`MarkdownPreview untrusted`) to the drive screen and the canvases.

- **Files and folders open in the canvas beside the agent chat.** `registerCloudDriveCanvases({ api, screenRoute?,
  loadPdfJs?, loadCodeHighlighter?, renderMarkdown?, store? })` (new entry `@mgamadeus/ddd-clouddrive/canvas`) registers
  on `@mgamadeus/ddd-agents`: the canvas kind `cloudDriveFile` (a file of a `DriveFiles` block with a preview opens in
  `FileViewer` of `@mgamadeus/ddd-admin-ui/files`: preview, choice of a stored version, download, "Show in the drive"),
  the canvas kind `cloudDriveFolder` (a folder opens as the compact `FileManager`: walk into folders, open a file in
  place, download; upload, new folder, rename, move and trash only for a viewer who may write in the space), the block
  `DriveFolder` and the canvas opener of the store `clouddrive`. A pointer carries the reference only; node, versions
  and content are read through the drive routes under the viewer's rights, every byte through the content route.
  Hosts that do not call it see no change; `.` and `./agents` still load neither the screen nor ddd-agents at runtime.
  `cloudDriveFileCanvasReferenceOf`, `cloudDriveFolderCanvasReferenceOf`, `driveNodeIdOfCanvasReference`,
  `parseDriveFolderWidgetPayload`, `CloudDriveFileCanvas`, `CloudDriveFolderCanvas`, `createCloudDriveFileCanvasBody`,
  `createCloudDriveFolderCanvasBody`, `DriveFolderConversationWidget`, `CLOUD_DRIVE_FILE_CANVAS_ID`,
  `CLOUD_DRIVE_FOLDER_CANVAS_ID`, `DRIVE_FOLDER_WIDGET_NAME`, `CLOUD_DRIVE_STORE_NAME`.
- **Tool `showDriveFolder` and widget `DriveFolder`** (`CloudDriveMCPPackage`, `DriveFolderConversationWidget`): the
  agent opens a folder for the owner beside the chat. `showDriveLocation` / `DriveLocation` stay (a link into the drive
  screen, a search). The skill `CloudDrive.Files` names both; a host that overrides the skill file adds `DriveFolder`
  to `providesWidgetTypes` and the "Showing" lines.
- **Text files are edited in place** (web): the adapter of the drive screen has `saveText` and `saveTextAsCopy`
  (`createDriveFileManagerActions`), so `FileViewer` offers "Edit" for Markdown, text, CSV, JSON, YAML and source files
  to a viewer who may write. Save writes a new version through the upload routes with `expectedLatestVersionId` = the
  version the editor loaded; a version written meanwhile answers a conflict, nothing is overwritten, and the viewer
  loads the newer version or saves a copy beside the file (`nextDriveCopyName`). `driveTextContentTypeOf`.
- **The agent learns that a person wrote a version:** `POST …/uploads/{id}/complete` takes `agentConversationId` (sent
  by the canvas). With ddd-agents the server notes the version in that conversation as the signal
  `DRIVE_FILE_CHANGED_BY_PERSON` (`CloudDriveConversationSignalSource`, `DriveAgentConversationNotesService`): the file
  by path and reference, "version 3 → 4", "read it again". Only a conversation the caller may read gets the note; it
  starts no turn; the file's name is marked as written by people.
- **The agent's direct writes carry their base version:** `saveDriveFile` (`CloudDriveAgentDriveStoreService::saveDriveFiles`)
  and the browser file sink no longer write over whatever version is newest. They compare and swap on the newest
  version they read, and `saveDriveFile` refuses a copy that was made from an older version of the target than its
  newest (`findStaleBaseRefusal()`: the copy's origin, versions copied onto it since, the agent's own last save),
  with the way out in the refused line. **Behaviour change** for a host that relied on the overwrite.
- **PDF renditions of Office files** (off by default, `CloudDrive.settings.officeRenditions`): new route
  `GET …/nodes/{driveNodeId}/rendition` answers `READY` (with a grant), `PENDING` or `FAILED` (with a reason) for docx,
  xlsx, pptx, odt, ods and odp; `hasPdfRendition` on `DriveNodeListItem` and `DriveFileCard`; new content purpose
  `RENDITION` (inline `application/pdf`, recorded as VIEWED). The conversion is a `DriveOfficeRenditionMessage` on the
  transport `drive_render` and runs LibreOffice as an isolated process with a throwaway profile; the PDF is stored next
  to the blob and purged with it. Hosts: route the message, give `drive_render` a consumer with LibreOffice and fonts,
  and isolate its egress (README › "Office renditions"). Web: `useDriveRenditionMutation`, the viewer asks until the
  rendition is there.
  `DriveOfficeRenditionsService::isConversionStartAllowed()` (default true) is the host's switch for an environment
  whose requests must leave store and queue untouched: there the route only serves a stored PDF.
- `DriveContentGrantsService`: `resolveReadableVersion()`, `resolveReadableBlobOfVersion()` and
  `createContentGrantOfDelivery()` are public parts of `resolveContentDelivery()` / `createContentGrant()`;
  `DriveBlobsService::deleteDerivedObjects()`; `DriveContentDelivery::$etag`. The refusal of an unknown purpose now reads
  "Content for people is granted for DOWNLOAD, INLINE, THUMBNAIL or RENDITION." 3 new server messages.
- **Drive screen:** `CloudDriveScreen` takes `loadCodeHighlighter` and `renderMarkdown` beside `loadPdfJs` and hands
  them to the file manager: the details drawer then shows Markdown as "Preview" / "Source", coloured source files,
  picture zoom and a player for video and sound (the shared viewer of admin-ui 0.8.0; the canvas shows the same).
- Peers: `@mgamadeus/ddd-admin-ui` ≥ 0.8.0, `@mgamadeus/ddd-agents` ≥ 0.3.14 (optional, for `./agents` and `./canvas`);
  Composer: `mgamadeus/ddd-agents` ^0.3.14 suggested. 4 new UI texts.
- The rendition markers are a value object (`DriveOfficeRenditionMarker`, same stored JSON); the tool examples
  are English.

## 0.3.4

- `app:drive:maintain` no longer scans in its own process: failed scans and lost ingests are dispatched as one
  `DriveIngestVersionMessage` per version to the transport `drive_ingest` (`DriveMaintenanceService::dispatchIngestOfVersions()`);
  the output counts the dispatched, already queued and failed messages. A version dispatched within
  `ingestDispatchLockMinutes` (new setting, 60) is not dispatched again (a cache lock per version; a cache without locks
  dispatches every run). A failing dispatch is reported and does not stop the batch. The cron keeps the housekeeping
  (expiry, trash, versions, blob sweep, multipart abort, access retention) and needs no ClamAV and little memory.
  Hosts: give `drive_ingest` a consumer also with `asyncIngest: false`; a synchronous routing stays correct but runs
  the scans in the maintenance process again (README, host step 5).
- `DriveVersionsService::findVersionsOfBlob()`.

## 0.3.3

- The agent reads documents of the drive: `CloudDriveAgentDriveStoreService` implements ddd-agents'
  `AgentDriveFileContentReader`, so `readDriveDocument` (text page by page: PDF, Word, Excel, PowerPoint,
  OpenDocument, plain text) and `viewDriveDocumentPages` (PDF pages as images) of `agent.drive` work on every mount.
  The bytes of the released version are read from the store by the backend under the caller's download checks (read
  right, trash rule, scan state), never through a URL; a file over `AI.documents` `maxDocumentBytes` and a folder are
  refused. A file of the own drive the sandbox just wrote is committed first.
- The skill `CloudDrive.Files` names the two tools.
- Requires ddd-agents 0.3.13 with the agent part (`conflict: <0.3.13`): the store implements its new interface.

## 0.3.2

- Resume after a cancel or a reload: the web client reserves with an idempotency key of the file (space, folder, name,
  size, last change) and its name; a reserve with a known key answers the open upload with `uploadedPartNumbers`, so
  only the missing parts are sent. The server resumes only a blob of the same size that is neither failed, being
  purged nor an expired unfinished upload, else it starts a new one (the newest blob of a key wins).
- Type check before the first byte: the web client sends `fileName` with the reservation, so a restricted space
  refuses a type (declared content type and extension) at the reserve; completion still checks the real bytes.
- The file list refreshes on its own while files of it are being checked (every 4 s in the first minute, then every
  15 s, then every minute, none after 15 minutes; `driveListPollingIntervalOf`).
- The state line of the agent's file cards ('pending scan', 'blocked', 'written by a third party') is a text of the
  package (`translateDriveCardState`, keys `Being checked__drive-card-state` …, de/en through the host's translations).
- OpenAPI: `uploadRequest` / `partRequests` of `DriveUploadReservation` are left out of the schema (`#[Ignore]`); the
  runner of a working copy keeps them server side.

## 0.3.1

- The release of 0.3.0 stopped before npm (the web text manifest still named 0.2.2): 0.3.1 is the first npm version
  with the backend transfers; the PHP package is the same as 0.3.0. Use 0.3.1 for both.

## 0.3.0

Every byte goes through the backend; no presigned URL reaches a client any more (no compatibility mode).

- Downloads, previews, thumbnails: the grant (`GET …/nodes/{id}/content`, file cards, list thumbnails) answers a
  backend URL with a signed token (HMAC over node, version, purpose, account, audience and expiry;
  `CLOUDDRIVE_CONTENT_TOKEN_SECRET`, else `APP_SECRET`). The new `CloudDriveContentControllerTrait` serves it, streamed
  from the store (Range/206/416, ETag/304, `X-Accel-Buffering: no`), and checks the rights, the variant rule and the
  scan state again on every fetch (revoked → 403). The access (VIEWED / DOWNLOADED, deduplicated) is recorded at the
  fetch, no longer at the grant.
- Uploads: `PUT …/uploads/{id}/content` (up to `transfer.singlePartMaxBytes`) and `PUT …/uploads/{id}/parts/{n}`
  (above, parts of `transfer.partBytes`, a part sent again replaces it), streamed from the request body into the store;
  `POST …/uploads/{id}/parts` now answers `uploadedPartNumbers` (resume) instead of presigned requests. The
  reservation no longer carries `uploadRequest` / `partRequests` for clients (only a working copy's runner on the
  server still gets presigned requests). Quota reservation, MD5 / size checks, completion and ingest are unchanged.
- `CloudDrive.settings.transfer`: `partBytes`, `singlePartMaxBytes`, `tokenLifetimeSeconds`, `streamChunkBytes`,
  `contentUrlPrefix` (defaults in code; `multipartPartBytes` and `downloadUrlLifetimeSeconds` are still read when
  `transfer` does not set the value; `multipartThresholdBytes` is gone — above `singlePartMaxBytes`, 16 MB, an upload
  goes in parts).
- `app:drive:maintain` aborts multipart uploads of the store unfinished beyond `unfinishedUploadExpiryHours`.
- npm `@mgamadeus/ddd-clouddrive` 0.3.0: `sendDriveUpload(reservation, file, sender, onProgress, signal)` sends to the
  backend (one part in flight, stored parts skipped, a failed part retried), new hooks
  `usePutDriveUploadContentMutation`, `usePutDriveUploadPartMutation`, `useDriveUploadStateMutation`; the types
  `DrivePresignedRequest` / `DriveUploadPartRequest` are gone.
- Hosts: mount `CloudDriveContentControllerTrait` on a path without authentication (default
  `/api/public/drive/content`), set the secret, apply the limits of README › "Host requirements" (nginx, PHP-FPM,
  proxy), remove the bucket's CORS and multipart lifecycle rules if you like. Requires mgamadeus/ddd ^3.43.0.

## 0.2.2

- Server messages for a host's text export: `i18n/server-messages.json` lists the 40 messages the drive endpoints answer
  with, with hints (built and checked by `ddd-server-messages` of mgamadeus/ddd 3.42; CI runs `build --check`). A host
  merges it with `ddd-server-messages collect` and must not prune these keys. Requires mgamadeus/ddd ^3.42.0.
- The audience of a file access ("· Staff") is translated by `@mgamadeus/ddd-admin-ui` 0.7.2 (`./files`); a host
  updates that package.

## 0.2.1

- A reference `drive/<id>` takes the mount of the node's own space: `organizeDriveFiles` (move, rename, tag,
  describe), `getDriveFile`, `listDriveFiles`, `findDriveFiles` and the source of `saveDriveFile` resolved a reference
  against the own drive, so a write by reference skipped the read-only mode and the owner consent of a shared space
  (and a copy by reference did not mark shared content as third-party). Now a write by reference into a read-only
  space refuses like one by path, a write into a space outside the staff asks the owner, and a reference to a node of
  no mounted space answers "not in a mounted drive" (`CloudDriveAgentDriveStoreService::requireMountOfNode()`).
- Evaluations: with a scratch drive every space but the own drive stays read-only — now for every write tool alike
  (restore and create folder refused while move and rename by reference passed). The refusal says the run is an
  evaluation and to copy the file into the own drive (`isScratchDriveCall()`).

Host: nothing to change. An eval case that moved or renamed shared files by reference now gets the read-only refusal:
let it work on a copy in its own drive.

## 0.2.0

Breaking for hosts with ddd-agents (a host's `^0.1` constraint does not pull it). What a host renames:

| Before | Now |
|---|---|
| `DDD\Domain\CloudDrive\Services\Agents\CloudDriveAgentDriveStoreService` | `DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveStoreService` |
| `DDD\Domain\CloudDrive\Services\Agents\DriveSpaceMountResolverService` (and a host's same-path subclass `…\Services\Agents\DriveSpaceMountResolverService`) | `DDD\Domain\CloudDrive\Services\AI\DriveSpaceMountResolverService` (the subclass moves to `…\Services\AI\`) |
| `DDD\Domain\CloudDrive\Services\Agents\Eval\CloudDriveEvalWorkspaceParticipantService` | `DDD\Domain\CloudDrive\Services\AI\Eval\CloudDriveEvalWorkspaceParticipantService` |
| skill `Assistant.Drive` (`config/app/AI/Skills/Assistant/Drive.md`; a host override at that path) | skill `CloudDrive.Files` (`config/app/AI/Skills/CloudDrive/Files.md`; move the override) |
| package id `clouddrive` | `clouddrive.files`; bind by class: `'CloudDrive.Files' => [CloudDriveMCPPackage::class, 'agent.drive']` |
| `Assistant.Drive` in `skillRequirements.php`, `parentSkillNames`, `preloadSkills`, eval fixtures and file names | `CloudDrive.Files` |

No alias: the old names are gone. The drive store's name `clouddrive` in stored widget payloads is unchanged.

- Own drive by default: `DriveSpaceMountResolverService::findOrCreateOwnDriveSpace()` creates one own drive per agent
  space at its first use (`spaceKind` `agentSpace`, staff audience, owned by the agent space's account) and links it
  in the new table `AgentSpaceDriveSpaces` (`AgentSpaceDriveSpace`, `AgentSpaceDriveSpacesService`; unique on
  `agentSpaceId` and on `driveSpaceId`, cascades from both). `findOwnDriveSpace()` finds without creating. Concurrent
  first calls create one space (a cache lock). Without the table (code before schema) agent spaces get no own drive,
  nothing fails, the missing table is logged once per process. The agent space's account holds READ, WRITE and MANAGE
  on its own drives (`AgentOwnDriveSpaceRightsExtensionService`; override at the same path to switch it off). Kind
  `agentSpace` in `CloudDrive.spaceKinds` (label "Agent drives"). A host whose resolver already links own drives in a
  table `AgentSpaceDriveSpaces` with these columns drops its own entity, repository and model: the package's reads
  the same rows.
- Pull mark: `DriveWorkingCopiesService::requestPull()` marks a working copy for a pull at the sandbox's next call,
  `isPullRequested()` reads and `consumePullRequest()` takes the mark (cache, redis group, one day; the process keeps
  its own marks as well). For writers outside the sandbox: the change feed alone does not do, a file in the scan holds
  the cursor back.
- `DriveChangesService::findChangesOfWorkingCopy(DriveWorkingCopy, ?eventTypes, limit)`: the changes one working copy
  made, newest first (e.g. the nodes it created, to clean up a throwaway working copy) — the query a sandbox's drive
  store built itself.
- Browser file sink: `CloudDriveBrowserFileSinkService` implements `BrowserFileSink` of ddd-agent-browser ≥ 0.2.0
  (registers only beside it and ddd-agents). Files land in the own drive of the call's agent space (an eval case's
  scratch drive) in `web/<domain>/` under the renderer's names, through the upload intake: type from the bytes, an
  allow-list per kind (design tokens JSON; logo PNG, JPEG, GIF, WebP, SVG; stylesheets CSS; screenshots PNG, JPEG,
  WebP; fonts WOFF2, WOFF, TTF, OTF), executable and active content refused (programs, PDF, PostScript, Office and ODF
  containers, HTML, scripts, SVG with scripts or handlers, CSS with script URLs, expressions or bindings), a name that
  does not fit its bytes refused, SVG stored only through the host's `DriveSvgSanitizer` (refused without one), stored
  as an upload marked untrusted with its source in the version comment, the token file and the logo wait up to 45 s
  per call for the scan (a blocked file is refused), then the working copy is marked for a pull. It writes as the
  signed-in account of the tool call. A host with its own sink overrides the class at the same path.
- Tools of `clouddrive.files` for a space's file area (what a partner file area skill did): `getDriveSpace` (write
  lock, quota and use, counts, top-level folders), `listDriveFileEvents` (history of a file or folder),
  `createDriveFolder`, `rescanDriveFileVersion` (a failed scan again), `setDriveSpaceSettings` (audience write lock,
  quota, largest file; manage right, asks the owner; `DriveSpacesService::updateSpaceSettings()`). A partner's file area
  folds into `CloudDrive.Files`: the host mounts its space and names it in its skill override.
- Media library bridge: `DriveMediaLibraryBridgeService` (a port; Core has no media library logic yet): the default has
  no library; a host overrides `isMediaLibraryAvailable()` and `importFileIntoMediaLibrary(DriveNode, DriveMediaImport):
  DriveMediaImportResult` at the same path and reads the bytes with `saveReleasedContentToFile()` (released raster
  images only, `findImportRefusalReason()`). Tool `importDriveFileToMediaLibrary` (refuses without a library). Media
  never stores on the drive's object store.
- `CloudDriveAccountRights::USE_DRIVE` (`useDrive`): the package's right constant for gating `CloudDrive.Files`; nothing
  checks it in this package yet.
- Composer: `conflict` with `mgamadeus/ddd-agents <0.1.26` and `mgamadeus/ddd-agent-browser <0.2.0`.

What a host does: apply the schema diff (table `AgentSpaceDriveSpaces`), make the renames above, rebind the skill by
class, decide on the default own drive (keep it, or override `findOrCreateOwnDriveSpace()`), drop a browser sink of its
own that does what the package's does, implement the media bridge where it has a media library.

## 0.1.3

- Every passive text type libmagic names is text: `text/x-objective-c`, `text/x-c`, … (a markup or config file it
  misreads as code) are refined by the known text extensions like `text/plain`, else kept when the drive serves them
  as text, else stored as `text/plain` — so they open inline as text. Active text (HTML, XML, JavaScript) is unchanged.
- An unrefined `text/x-*` guess stored by an older write counts as unknown: it is read again from the bytes when it is
  served, and `app:drive:backfill-content-types` picks it up (`DriveBlobsService::isPassiveTextContentType()`,
  `isServedAsTextContentType()`).

## 0.1.2

- Content types from the bytes on every write path: the ingest (uploads, working-copy and sandbox commits, agent
  writes, `writeFileContent()`, copies) stores the type libmagic reads from the bytes (`DriveBlobsService::
  detectContentTypeOfFile()`, `detectContentTypeOfBytes()` for content in memory). A PDF, text or office file written
  without a content type was stored as `application/octet-stream` and offered only as a download. The name refines
  plain text (`.md` → `text/markdown`, `.csv`, `.json`, …) and office formats of a ZIP (`.docx`, `.pptx`, …), never
  makes bytes a PDF, an image or active content; a writer's claim counts only for bytes libmagic cannot name (an
  `application/*` type that is no PDF and no text). HTML bytes are stored as `text/html` whatever was claimed (still
  only an attachment). The release copies the detected type onto the version and the file.
- A blob stored without a telling type (missing or `application/octet-stream`) gets its type from its first 8 KB
  when it is first served (`DriveBlobsService::detectAndStoreContentTypeOfStoredBlob()`), and keeps it on the blob,
  its versions and files: an agent's PDF opens inline.
- New command `app:drive:backfill-content-types [--dryRun] [--limit=1000] [--driveSpaceId=]`: the same for all such
  blobs at once, every space, with counts per detected type; repeat while it reports more. Run it once after the
  update (dry run first).
- A host's own commit path that stages, uploads and commits through `DriveWorkingCopiesService` gets the detection
  without a change (it happens in `DriveBlobsService::ingestBlob()`).

## 0.1.1

- Content: "open" works for PDF and plain texts. The INLINE purpose serves JPEG, PNG, GIF, WebP and PDF in their own
  type and plain texts (Markdown, CSV, JSON, YAML, plain text) as `text/plain; charset=utf-8`, inline; HTML, SVG (only
  through its sanitised copy), XML, JavaScript, Office files and archives stay attachments
  (`DriveContentGrantsService::resolveInlineContentType()`, overridable). Content is served from the object store's
  origin by presigned URLs, never from the application's, so an opened PDF reaches no application session; the store
  endpoint must not share the application's origin. A file card's `thumbnailUrl` stays raster-only. An office file's
  PDF twin now opens in the browser.
- npm package: ships its text manifest `i18n-keys.json` (export `@mgamadeus/ddd-clouddrive/i18n-keys.json`, the
  format of `@mgamadeus/ddd-admin-ui`'s manifest, translator hints in `i18n/hints.json`, checked in CI with
  `pnpm i18n:check`) for the drive screen's 20 texts, so a host's text export picks them up.

## 0.1.0

- First regular release (no more release candidates): Composer and npm `@mgamadeus/ddd-clouddrive` in lockstep, npm
  dist-tag `latest`. Content as 0.1.0-rc.22. From here on: patch for fixes, minor for features and, before 1.0,
  breaking changes.

## 0.1.0-rc.22

- First npm publication of `@mgamadeus/ddd-clouddrive` through trusted publishing (rc.21 reached Packagist only); no
  content change.

## 0.1.0-rc.21

- New npm package `@mgamadeus/ddd-clouddrive` from `web/` of this repository, released with the same tag and version
  as the Composer package (`.github/workflows/release.yml`, trusted publishing):
  - `.`: `createCloudDriveApi` (the drive routes on the host's RTK Query api) and the payload types;
  - `./screen`: the drive screen (`CloudDriveScreen`, `CloudDriveSpacePicker`, `useCloudDriveFileAdapter`, file
    actions, mapping), moved unchanged from `@mgamadeus/ddd-admin-ui/clouddrive` (which drops the entry);
  - `./agents`: `createCloudDriveCardsSource()` — the `DriveFileCardsSource` of `@mgamadeus/ddd-agents` ≥ 0.1.38 on
    `POST …/cards` and the content route — and `buildDriveScreenHref()`.
- Migration of a host: imports from `@mgamadeus/ddd-admin-ui/clouddrive` move to `@mgamadeus/ddd-clouddrive`
  (client, types) and `@mgamadeus/ddd-clouddrive/screen` (screen, adapter, helpers); an own `DriveFiles` widget and
  its cards source give way to `@mgamadeus/ddd-agents`' widget with `createCloudDriveCardsSource()`.

## 0.1.0-rc.20

- Added (actors): `DriveChangesService::findActingAccountIdOfCurrentCaller()` beside
  `findOnBehalfOfAccountIdOfCurrentCaller()`. One hook pair for every write path: the creator of files and folders, the
  author and `onBehalfOfAccountId` of every version (upload, restore, transfer between spaces, agent copy, working copy
  commit; before, the author was the signed-in account and the version's on-behalf column stayed empty), the actor of
  changes, accesses and host events. A host with impersonation overrides both (staff acts, the impersonated account is
  acted for) and can drop an app-side bridge of the version author.
- Fixed (scan release): RELEASED and BLOCKED name the version's author and account acted for, also when the ingest runs
  in a worker without the person (before: the worker's empty or the impersonated account). Old messages work unchanged
  (the version carries both).
- Added (answers): `DriveNodeListItem::createdOnBehalfOfAccountId` / `createdOnBehalfOfName` (from the node's CREATED or
  COPIED_IN change context; null without the activity table) and `DriveFileVersionListItem::onBehalfOfAccountId` /
  `onBehalfOfName`; `createdByName` and `authorName` go through `DriveActorNamesService::buildActorDisplayName()` with
  the account acted for, like the history. No new column.
- `recordChange()` takes an optional `$actorAccountId` (default: the acting account).

## 0.1.0-rc.19

- Changed (version history): the notes the drive writes on a version come as a code with parameters on
  `DriveFileVersionListItem` — `commentCode` (`RESTORED_FROM_VERSION`, `TRANSFERRED_FROM_SPACE`, `COPIED_FROM_PATH`;
  `COMMENT_CODES`) and `commentParameters` (`DriveFileVersionCommentParameters`: `versionNumber`,
  `sourceSpaceDisplayName`, `sourcePath`) — and `comment` is null for them, so a client renders them in its own
  language and no internal id reaches it. The source space (by display name) and the source path go to INTERNAL
  callers only. The stored text is unchanged; existing rows map the same way. A note is recognised only with the
  version's own marker (restored-from version; origin COPY), so free text that reads the same stays free text.

## 0.1.0-rc.18

- Fixed (rights): the `$parameterPrefix` handed to a `DriveSpaceRightsExtension` is unique per application of the
  rights (`{alias}_rightsExtension{n}_{right}_{extension}_`). The module applies READ and then WRITE to one query; an
  extension with a fixed subquery alias built from the prefix failed with "alias already defined". Extensions keep
  building their parameter and subquery alias names from the prefix and need no counter of their own.
- Added (contract test): `DriveSpaceRightsContractTestCase::testReadAndWriteAppliedToOneQueryRunWithoutAliasCollisions()`.

## 0.1.0-rc.17

- Fixed (API schema): `DriveSpace::$account` carries `HideProperty` and the OpenAPI `Ignore`, so the host's Account
  entity no longer enters a drive response or the generated schema (`accountId` stays). It used to pull the host's full
  account schema into every API that returns a space or a node with its space. A test keeps every lazy relation of a
  drive entity to a non-drive entity hidden and ignored.
- Docs: the `DriveSpace` class comment no longer describes the unsupported same-path subclass.

## 0.1.0-rc.16

- Added (rights): `DriveSpaceRightsExtension` (tag `clouddrive.space_rights_extension`, autoconfigured, any number),
  composed by `DriveSpaceRightsExtensionsService` into `DBDriveSpace::applyRightsToSpaceQuery()`:
  `isCallerUnrestricted(?Account, string $right): ?bool` (one false restricts — also an admin; else one true
  unrestricts; else the default: admins everything) and `buildSpaceRightsCondition(DoctrineQueryBuilder, string
  $spaceAlias, string $right, ?Account, string $parameterPrefix): ?string` (OR-composed grants; none = no space). Every
  drive table and every service right check uses it. A throwing extension grants nothing (logged).
- Changed (docs): subclassing `DriveSpace` / `DBDriveSpace` / `DBDriveSpaceModel` is unsupported (two Doctrine models on
  one table break the module's relations). Hosts with such a subclass move its rights into an extension, its labels
  into the `DriveSpacesService` hooks and its anchor (e.g. an owning record id) into a host table holding
  `driveSpaceId`, then delete the subclass, regenerate the models and run the schema diff (it must show no change on
  `DriveSpaces` unless the subclass had added columns — drop those only with the owner's go).
- `DriveSpaceRightsContractTestCase`: `testManageImpliesWriteAndWriteDoesNotImplyManage()` (with the optional
  `createWriterWithoutManageAccount()`) and `testTheSpaceIsNotSubclassedByTheHost()`.

## 0.1.0-rc.15

- Added: the agent's file cards (`DriveFiles` widget, hydrated through ddd-agents' `POST …/driveFiles/cards`) carry the
  host's deep link as `AgentDriveFile::$openLink`, built from `CloudDrive.settings.adminLinkTemplate` (null without a
  template). Needs ddd-agents 0.1.33; with an older ddd-agents nothing changes (the field is set only when it exists).

## 0.1.0-rc.14

- Added (locations): `GET …/spaces/{driveSpaceId}/resolve?path=` resolves a pasted location under the caller's
  rights: a path in the space (`/Templates/Typst/letter.typ`, without or with a leading slash), a reference
  `drive/<id>` (any readable space; a trashed node only for INTERNAL), a mount path `drivespaces/<mount>/…` and an
  agent sandbox path `/workspace/drive/<mount>/…` or `/workspace/drive/<folder>/…` (the requested space when the name
  is no mount). Answer `{driveSpaceId, item, ancestors, path, adminLink}`; `driveSpaceId` differs from the requested
  one for a mount path or a reference. Not found: 404 with `missingSegment`, `path`, `driveSpaceId` and
  `deepestFolder` (`DriveLocationNotFoundException`). `..` answers 400. Service: `DriveNodesService::resolveLocation()`
  (`DriveLocationReference`, `DriveLocationResolution`); mount names → spaces through the hook
  `DriveSpacesService::findReadableSpaceByMountName()` (default `library` / `space-<id>` = `DriveSpace::buildMountName()`).
- Added (deep links): `CloudDrive.settings.adminLinkTemplate` (default null) with `{spaceId}`, `{nodeId}`,
  `{folderNodeId}` (a file's folder) and `{path}` (leading slash, URL-encoded). When set, `DriveFileCard::$adminLink`
  (`POST …/cards`), `DriveLocationConversationWidget::$adminLink` (`showDriveLocation`) and the resolve answer carry the
  link; `DriveNodesService::buildAdminLink()` / `fillAdminLinkTemplate()` build it.

## 0.1.0-rc.13

- Added (retention): `CloudDrive.settings.accessEventRetentionDays` (default 0 = unlimited). Above 0, `app:drive:maintain`
  deletes accesses older than that many days where they are stored: `READ_BY_AGENT` from the change feed (with its
  context rows), `VIEWED` / `DOWNLOADED` from `DriveActivityEvents` (skipped without the table); at most
  `DriveMaintenanceService::MAX_ACCESS_EVENT_PURGE_BATCHES` × `BATCH_SIZE` (20 × 500) rows per table and run, one line
  with the counts (`--dryRun` counts). Changes of every other type are never deleted by age (only with their space).
  Hook: `DriveMaintenanceService::getAccessEventRetentionDays()`.
- Added (accesses): the client's public IP of a VIEWED / DOWNLOADED in the new nullable column
  `DriveActivityEvents.clientIp` (VARCHAR(45), IPv4 or IPv6) from Symfony's `Request::getClientIp()` under the host's
  trusted proxies (a forwarding header is never read raw; hook `DriveActivityEventsService::findClientIpOfCurrentRequest()`);
  null for agent reads and the console. The dedup key stays actor + node + version + type: the first IP of the window
  is kept. History items carry `clientIp` only for the INTERNAL audience, never in a SHARED answer.
- Schema: the host's schema diff adds `DriveActivityEvents.clientIp` (`VARCHAR(45) DEFAULT NULL`). Until then the
  column is neither written nor read (checked once per process like the table; restart the workers after adding it)
  and everything else keeps working.

## 0.1.0-rc.12

- Added (space list): `DriveSpaceListItem::$displayGroup` (a group code for ordering and icons) from the host hook
  `DriveSpacesService::buildSpaceDisplayGroup()` (default the kind in upper case); `spaces/list` is ordered by
  `compareSpaceListItems()` — `getSpaceDisplayGroupRank()` of the code (default the order of the kinds in
  `spaceKinds.php`, no group last), the code, the display name (case-insensitive), the id. An application with its own
  labels and order overrides these hooks (same-path subclass); no own list building needed.
- Added (usage): `DriveSpaceQuota` gains `effectiveQuotaBytes` (= `quotaBytes`) and the split of `usedBytes` into
  `currentVersionBytes`, `olderVersionBytes`, `trashedBytes` (released blobs, each counted once: current version of a
  live file, else trash, else older version or awaiting the sweep) and `pendingBytes` (the rest of the counter:
  uploads in flight, waiting for or refused by the scan, marked for purge). One grouped query per list
  (`DriveBlobsService::findSpaceUsages()`).
- Added (list items): `latestVersionNumber`, `latestVersionScanStatus`, `latestVersionStateReason` when the newest
  version is not the current one. The scan status `BLOCKED` names a type-policy refusal (a malware finding stays
  `INFECTED`); the download refusal says which.
- Fixed: an ingest message without an account was dropped silently (the version lookup ran under rights). The ingest
  handler runs as a system job without rights restrictions and logs a version that does not exist.
- Fixed: blobs rc.1 stored BLOCKED after a failed scan (reason `scan failed …`) were never scanned again.
  `app:drive:maintain` puts them back to SCAN_FAILED (compare-and-set, idempotent, listed with a count, `--dryRun`)
  before the rescan step, which releases their versions when clean. Malware findings and type-policy refusals are not
  touched.

## 0.1.0-rc.11

- Added (audience): the caller acts as INTERNAL (staff, default) or SHARED (`DriveSpacesService::getCurrentAudience()`,
  `enableAudience()` / `restoreAudience()`, reset to INTERNAL between requests and Messenger jobs). Every WRITE / MANAGE
  check goes through `isRightAllowedForAudience()`: SHARED never manages, and writes only where
  `isWriteAllowedForAudience(DriveSpace, string $audience)` allows it (default: not while `isAudienceWriteLocked`;
  override at the same path). `CloudDriveControllerTrait::getDriveAudience()` (default INTERNAL): a second controller
  with its own path, access hook and SHARED mounts the actions for partners (purge, empty trash and other manage
  actions answer 403).
- Added (type policy): `DriveTypePolicy` per space kind and audience from `config/app/CloudDrive/typePolicies.php`
  (`allowedFamilies`, `allowedExtensions`, `allowedContentTypes`, `maxFileSizeBytes`, `refusesContentMismatch`,
  a `shared` block for SHARED), host hook `DriveTypePoliciesService::buildTypePolicyForSpace(DriveSpace, string $audience)`.
  Checked at the reservation (new optional `fileName`, the announced type, the size), at every write (uploads, commits,
  copies, transfers) and at the ingest (the bytes libmagic reads must fit the name's family, programs are refused; a
  refused content is BLOCKED with the reason `type policy: …`). A restricted policy sanitises uploaded names
  (`DriveTypePolicy::sanitizeFileName()`). The default `default => []` restricts nothing.
- Added (variants): `DriveContentGrant::PURPOSE_THUMBNAIL` beside DOWNLOAD and INLINE; the variant rule
  `DriveContentGrantsService::isVariantAllowed(DriveNode, string $variant, string $audience)` (default: a trashed file
  only as the staff's DOWNLOAD). Grants name `driveNodeId`, `driveFileVersionId`, `isInline`. An SVG is shown inline only
  through a host's `DriveSvgSanitizer` (tag `clouddrive.svg_sanitizer`): its sanitised copy is stored next to the blob
  and served as `image/svg+xml`.
- Added (transfers): `DriveSpaceTransfersService::previewTransfer(DriveNodes, DriveSpace $target, ?DriveNode $folder)`
  (`DriveSpaceTransferPreview`: counts, bytes, target quota, taken names, refused files, lost links) and
  `transferNodes(…, ?bool $async)` (`DriveSpaceTransferResult`: source → target ids, skips); routes
  `POST …/spaces/{id}/nodes/transfer/preview` and `…/nodes/transfer`. A copy in the store per file's current version, the
  target's ingest, then the moved source nodes purged. Host contract `DriveSpaceTransferListener` (tag
  `clouddrive.space_transfer_listener`): `findLinksLostOnTransfer()`, `onNodesTransferred()`. As a job with
  `asyncTransfer` (`DriveSpaceTransferMessage` on the transport `drive_ingest`).
- Added (lists): `driveNodeIds` (comma-separated, at most 500) on `…/children` and `…/search`; `approximateTotalCount` on
  unfiltered lists (from counters).
- Added (purge): `DriveNodeLifecycleListener` (tag `clouddrive.node_lifecycle_listener`) `onNodesPurged(DriveSpace,
  int[] $driveNodeIds)` after every purge (purge, empty trash, trash retention, a transfer's source, the erase of a
  space).
- Added (activity): new table `DriveActivityEvents` (`DriveActivityEvent`): accesses `VIEWED` (INLINE) and `DOWNLOADED`
  (DOWNLOAD) recorded by `GET …/nodes/{id}/content` when the URL is granted (THUMBNAIL and the drive tools' cards are
  never recorded; the same person, file, version and kind within `accessEventDedupSeconds`, default 600, once); host
  events `DriveChangesService::recordHostEvent(DriveNode, string $eventType, ?string $detail, ?int $actorAccountId,
  ?int $onBehalfOfAccountId)`; the context of a change (on behalf of whom, as which audience;
  `recordChange(…, onBehalfOfAccountId:)`, hook `findOnBehalfOfAccountIdOfCurrentCaller()`). `GET …/nodes/{id}/events`
  merges them with the changes (`eventSource`, `onBehalfOfAccountId`, `onBehalfOfName`, `audience`, `contentVariant`,
  `detail`) and takes `eventTypes` and `eventGroup` (`changes` / `accesses`).
- Added (names): `DriveActorNamesService::buildActorDisplayName(?int $actorAccountId, ?int $onBehalfOfAccountId, string
  $audience)` / `findActorDisplayNames()`; every name of the lists, versions and history goes through it
  (default: `DriveNodesService::findAccountDisplayNames()`).
- Added (agent): `DriveSpaceMountResolverService::findAgentAudienceOfCall()` (default INTERNAL): the drive tools act
  as that audience; a space write-locked for it is mounted read-only.
- Schema: one new table, `DriveActivityEvents` (apply the schema diff). Without it nothing is recorded and the history
  shows the changes only (checked once per process: a table added later is noticed after the workers' restart). No
  other table changes.

## 0.1.0-rc.10

- Added (file manager backend, all on `CloudDriveControllerTrait`, same access hook and space rights):
  - `items` beside the entities on every list (`DriveNodeListItem`: family, extension, scan status of what the file
    shows, `hasPendingVersion`, `hasWorkingCopyChanges`, creator / trasher names, thumbnail URL of a released JPEG,
    PNG, GIF or WebP, `purgeAfter` in the trash); `item` on the node answer.
  - List filters on `GET …/spaces/{id}/children` and `…/search`: `recursive`, `query`, `family` (`DriveFileFamily`:
    PDF, SPREADSHEET, DOCUMENT, PRESENTATION, TEXT, IMAGE, VECTOR, VIDEO, ARCHIVE), `createdFrom` / `createdTo`
    (`Y-m-d`), `createdByMe`, `orderBy` (`name`, `created`, `size`), `orderDirection`; a filtered or reordered list
    pages with an offset cursor (`o:<n>`). Without them both answer as before.
  - `GET …/spaces/{id}/folders` (every live folder flat, at most 5000, `isTruncated`), `GET …/spaces/{id}/trash`
    (nodes trashed on their own, newest first), `GET …/nodes/{id}/versions` (`DriveFileVersionListItem`: scan status,
    author, `isCurrent`, `isLatest`, `isRestorable`), `GET …/nodes/{id}/events` (the node's history, newest 20).
  - `POST …/nodes/{id}/versions/{versionId}/restore`: the old version's released content becomes the newest version
    (`Restored from v<n>`, no bytes copied, the blob is shared); blocked or unscanned content is refused.
  - Bulk `POST …/spaces/{id}/nodes/move`, `…/trash`, `…/restore` (`driveNodeIds`, at most 200, one transaction;
    `DriveNodeBulkResult` with counts and skipped nodes with reasons).
  - `POST …/spaces/{id}/nodes/purge` and `…/spaces/{id}/trash/empty` (manage right): trashed nodes are deleted for
    good now (subtree, versions, a PURGED change), their unreferenced blobs are deleted from the store and their bytes
    given back to the quota; emptying purges 200 per call (`hasMore`).
  - Spaces: `items` on the list and `item` on one space (`DriveSpaceListItem`: `displayName`, `groupLabel`,
    `DriveSpaceQuota`, `canWrite`, `canManage`). Hooks for hosts: `DriveSpacesService::buildSpaceDisplayName()`,
    `buildSpaceGroupLabel()` (default: the title, the kind's `label` setting), `DriveNodesService::findAccountDisplayNames()`
    (default: none).
- Fixed: a folder listing put files before folders (it ordered by the node type's name); folders come first now, the
  page cursor of older clients keeps working.
- No schema change.

## 0.1.0-rc.9

- Changed (untrusted input, needs mgamadeus/ddd ^3.40.0): the malware scan is a scanner contract that fails closed.
  `DriveMalwareScanner` (tag `clouddrive.malware_scanner`, autoconfigured), selected by the setting `malwareScanner`
  (default `clamscan`; `none` releases unscanned, development only). The module's `ClamscanDriveMalwareScannerService`
  runs `clamscan` as an isolated process (argument array, no shell, stripped environment, timeout) with the limits of
  the `clamscan` block (defaults: `maxFileSize` 2000M, `maxScanSize` 4000M, `maxRecursion` 16, `maxFiles` 10000,
  `alertExceedsMax` and `alertEncrypted` true, `timeoutSeconds` 600, `databaseDirectory` null). An unknown or empty
  scanner name, a missing scanner, missing signatures or a timeout leave the blob `SCAN_FAILED`; before, an empty
  command meant CLEAN and a scan ran through a shell string.
- Deprecated: `malwareScannerCommand`. A host that still sets it keeps working: the string is split into words and run
  by the clamscan scanner without a shell. An empty value no longer switches the scan off (use `malwareScanner: none`).
- Changed: the ingest takes a blob's content type from its bytes (JPEG, PNG, GIF, WebP, HEIC by their magic bytes;
  bytes that only claim an image type become `application/octet-stream`). Inline previews only for JPEG, PNG, GIF and
  WebP (an allow-list, before an exact-match deny-list that `text/html; charset=utf-8` passed); downloads of HTML,
  SVG, XML and JavaScript go out as `application/octet-stream` attachments with an RFC 6266 file name.
- Changed: `DriveTextMergeService` runs `git merge-file` as an isolated process (stripped environment, 30 s timeout).
- Added: the sink scan test (`tests/UntrustedSinkScanTest.php`, `config/untrusted-sinks-allowlist.php`).

## 0.1.0-rc.8

- Fixed: the maintenance measured a waiting blob's age (lost ingest) and a system-folder file's age (expiry) by
  `updated`, which partial writes never stamp: such rows never matched, so a lost ingest stayed "pending scan" forever.
  Both now use `COALESCE(updated, created)`; the newest working copy is chosen the same way.

## 0.1.0-rc.7

- Added: async ingest. Every write path (upload completion, working copy commit, copy into a space) goes through
  `DriveVersionsService::ingestVersion(version, isScanned, workingCopyKey, ?async)`: with the setting
  `CloudDrive.settings.asyncIngest` (default false) it dispatches `DriveIngestVersionMessage` to the transport
  `drive_ingest` (`DriveIngestVersionHandler`; the host routes it and gives it a consumer), else it ingests inline. A
  seed (`writeFileContent()`) always ingests inline.
- Added: `app:drive:maintain` redoes the ingest of versions whose blob waits PENDING or STAGED longer than
  `staleIngestMinutes` (default 15): a lost worker run (`DriveMaintenanceService::reingestStaleVersions()`).

## 0.1.0-rc.6

- Added: `DriveWorkingCopyListener` (tag `clouddrive.working_copy_listener`) for a host with a live sandbox:
  `beforeWorkingCopyRead()` before a status, a commit, the commit before a copy and before a card of an own-drive file
  (flush the sandbox's unsaved changes with `stageChanges()`), `afterWorkingCopyCommitted(wc, result, resolutions)`
  after every commit (move the sandbox's base, apply theirs / both). A listener that throws is logged and skipped
  (`DriveWorkingCopyListenersService`). `DriveWorkingCopiesService::findCurrentEntries()` flushes, then reads.
- Changed: `showDriveFiles` (the store's `findDriveFiles()`) commits a saved change of an own-drive file first, so the
  card shows what the sandbox holds.

## 0.1.0-rc.5

- Added: eval isolation as standard (with mgamadeus/ddd-agents ≥ 0.1.29): every eval case gets a throwaway own drive
  space keyed on its workspace key (`DriveSpace::$scratchKey`, kind `evalScratch`), seeded from the case's
  `scratchFiles`; while the case runs, that space is the agent's own drive and every further mount is read-only; at the
  case's end it is erased (kept with `app:ai-agent:eval-tools --keepWorkspace`). `CloudDriveEvalWorkspaceParticipantService`.
- Added: `DriveVersionsService::writeFileContent()` (a file from content the server holds), `DriveMaintenanceService::eraseSpace()`,
  `DriveSpacesService::findSpaceByScratchKey()`. New column `DriveSpaces.scratchKey`: apply the schema diff.

## 0.1.0-rc.4

- Fixed: the agent tools find the own drive's working copy without a workspace key on the call:
  `DriveSpaceMountResolverService::findWorkingCopyKeyOfCall()` (default: the call's key), else the space's newest
  working copy (`DriveWorkingCopiesService::findNewestWorkingCopy()`); `CloudDriveAgentDriveStoreService::findOwnWorkingCopyOfCall()`.
- Fixed: `commitDriveChanges` without paths commits the changes of the delegation tree's root conversation
  (`getTreeRootConversationId()`), not of a child's own id.
- Fixed: a source of the own drive whose saved change cannot be committed before a copy is refused with the reason in
  the tool result (before: logged and copied in its older version).
- Fixed: `createWorkspaceRestoreGrant()` refuses a BLOCKED blob; SCAN_FAILED stays restorable into the sandbox only.
- Fixed: `DriveSpaceRightsContractTestCase` signs the account out after each test, so it runs beside other tests.

## 0.1.0-rc.3

- Added: `GET …/nodes/{id}` answers `ancestors` (the folders above the node, root first) for breadcrumbs and deep
  links; `DriveNodesService::findAncestors()`.
- Docs: `POST …/cards` only reads (a host write guard by method lets it through).

## 0.1.0-rc.2

- Fixed: `DriveSpaceRightsContractTestCase` passed a call result into the by-reference `AuthService::setAccount()`
  ("Only variables should be passed by reference"); a host can run it now.
- Changed: a scanner that cannot run (exit other than 0 or 1: missing, no signatures) leaves the blob in the new state
  `SCAN_FAILED` instead of `BLOCKED`: not readable by people, scanned again by `app:drive:maintain` (versions are
  released when clean). `BLOCKED` stays the state of a finding. `DriveBlobsService::scanFile()` answers a
  `DriveScanResult` (CLEAN, INFECTED, FAILED). The setting `malwareScannerCommand` names `--database=<dir>` for
  signatures outside clamscan's default place.
- Changed: every id reference column that is no foreign key (`driveSpaceId` of versions, blobs, events and entries,
  the node and version references) is BIGINT like the ids; apply the schema diff.

## 0.1.0-rc.1

- First release candidate: spaces with host rights, folders, files, versions, blobs with write-once presigned uploads
  (single and multipart), the ingest (SHA-256, scan, dedup), content grants and file cards, trash and restore, tags,
  the change feed, working copies (stage, commit with compare and swap, conflicts with mine / theirs / both, pull),
  three-way text merge, maintenance (`app:drive:maintain`), the REST trait, and the agent part (drive store, mount
  resolver, tool package `clouddrive`, widget `DriveLocation`, skill `Assistant.Drive`).
- Not yet: fulltext and semantic search layers, link nodes, saved views, ZIP export, the processing pipeline (derive,
  enrich) and a standalone kernel.
