# The agent part (with mgamadeus/ddd-agents)

Contents: the drive store and mounts · eval scratch drives · findFiles in the drive (stem search) · imports for the agent · the save
precheck · file changes of a call · storage facts (describeStorage) · external drives for the agent · the bytes of a connection step · the Management
skill · traps.

Classes below `Services\AI\` register only beside ddd-agents (`CloudDriveModule::getNamespacesRequiringClasses()`);
`…\External\` additionally needs AgentConnections, `…\FileChanges\` the file-changes recorder, `…\Storage\` the
storage facts port (ddd-agents 0.45.0), `…\ConversationFiles\` the conversation files ports
(ddd-agents 0.46.0, `CloudDriveModule::AGENT_CONVERSATION_FILES_CLASS`), `…\Browser\` the browser's sink port. Since 0.10 every call goes to the drive service: tools run under the USER context of the account
the call acts for (the operator as `onBehalfOfPrincipalKey`); own drives and scratch drives are found and created by
their space key in SYSTEM (`system:agent-drive`, `system:eval`). The route calls no general client service takes are in
`AgentDriveServiceCallsService`.

## Drive store and mounts

- `CloudDriveAgentDriveStoreService` is the drive store behind the base skill `Agent.Files` of ddd-agents (`listFiles`,
  `readDocument`, `readDocuments`, `viewDocumentPages`, `showFiles`, `copyFiles`) and the content reader of the
  document tools. `saveDriveFiles()` copies a source that is a reference of another file source through
  `DriveImportsService`; the owner's consent of a mount whose effective write mode is `WRITE_WITH_CONSENT` counts as
  the flow rule's consent. `findFileCards()` answers our `drive/<id>` and a connected drive's `external/<id>` (from
  2.27.0, the port duty of ddd-agents 3.3.0: `showFiles` puts only answered files on its card); an override keeps
  answering both ([external-drives-and-search.md](external-drives-and-search.md) › "File cards of a connected drive's
  files").
- **File states** (`AgentDriveFile::$state`, built by `buildAgentDriveFile()` through the protected
  `findAgentDriveFileStateOfNode()`): a file whose newest version is not its current one gets the state of that
  version's blob scan (`DriveBlob::findScanStatus()`, read with D5 `findVersionStates()`): INFECTED is
  `AgentDriveFile::STATE_QUARANTINED`, BLOCKED (type policy, above the scanner's limit) `AgentDriveFile::STATE_BLOCKED`,
  anything else (waiting, a failed scan that runs again, no answer) `AgentDriveFile::STATE_PENDING_SCAN`; ddd-agents
  words the refused ones "… by the scan, will not be available" (`AgentDriveFile::buildStateText()`). Otherwise content
  of a third party is `AgentDriveFile::STATE_WRITTEN_BY_THIRD_PARTY`. `listDriveFiles()` reads the scan states of a
  page in one call (`prefetchScanStatusesOfNewestVersions()`); `findFiles`, `findDriveFiles()` and the file lines after
  a write ask once per file with an unreleased newest version (released files ask nothing); a refused or failed lookup
  (any status, the service unreachable) keeps `pending scan` and never fails the listing. The constants come with ddd-agents 0.40.0: before it (`hasAgentDriveFileStateConstants()`
  false) every unreleased newest version stays `pending scan` and the service is not asked. A file card keeps the
  state the drive service gave it (`buildAgentDriveFileOfCard()`).
- Mounts: `DriveSpaceMountResolverService` (a host overrides it at the same path); by default one own drive per agent
  space at `spaceKey` `agentSpace:<agentSpaceId>` (`buildOwnDriveSpaceKey()`, kind `agentSpace`, owner `account:<id>`
  of the agent space), created on first use (`findOrCreateOwnDriveSpace()`, the service's unique key decides between
  concurrent creations) with the scope key of `DriveCallContextProvider::buildOwnDriveScopeKey()` for that account
  (default `agentDrive:account:<id>`, which the default provider grants READ and WRITE). Every library space
  (`spaceKind` `library`) the caller may read is mounted read-only (`findMountsOfAgentSpace()`). Further spaces appear
  below `drivespaces/<name>/`. `AgentSpaceDriveSpacesService` reads the agent space of a drive from its key (the 0.9
  link table and the own-drive rights extension are gone). Override points: `findOrCreateOwnDriveSpace()`,
  `buildOwnDriveScopeKeys()` (e.g. a team's drive under `agentDrive:team:<id>`), `findAgentAudienceOfCall()`,
  `findWorkingCopyKeyOfCall()`. `findOwnDriveScopeKeysOfAgentSpace()` answers the scope keys an own drive of an agent
  space gets (through `buildOwnDriveScopeKeys()`, a host's override included), for another space the same callers
  must reach (an eval case's scratch drive).
- `findMountsOfCall()` builds the mounts of a call: the space part (`addSpaceMountsOfCall()`, protected seam: sets the
  agent's audience, the own drive or the eval case's scratch drive, the agent space's further mounts) runs only with
  an agent space; the external drives of the acting account mount with or without one (a call without an agent space
  has no own drive).
- **A further drive for the call** (e.g. the acting person's own drive, read-only beside the agent's): two valid
  choices, by who may see what the agent finds there.
  - **Listed and searched: `addSpaceMountsOfCall()`** (or `findMountsOfCall()`). Call the parent and add the mount
    built with `buildSpaceMountOfCall()`. The mount is one of the mounts of the call: ddd-agents' `findFiles` without
    `in` searches it (`AgentDriveFindService::findSearchedMounts()`), `listFiles drivespaces` and the mount list show
    it, its paths `drivespaces/<name>/…` resolve, and references (`drive/<id>`) resolve into it.
  - **Read only when named: `findMountsOfReference()`.** Call the parent and add the mount built with
    `buildSpaceMountOfCall()`. The mount is read only when someone names a node of it by its reference (`drive/<id>`,
    also as `in` of `findFiles`); unscoped searches, `listFiles drivespaces` and the mount list never reach it. The
    right choice for personal drives in a shared space (a team's agent space): the answers there are visible to all
    members, so an unscoped search must not reach into one person's drive. The paths the tools answer for it
    (`drivespaces/<name>/…`) resolve in a later call only when `findNamedDriveSpaceMountOfCall()` answers that name;
    the references always do.
  - Rights stay the same in both: the node of a reference is read under the call's audience
    (`findNodeOfReference()`, any space that audience may read), the hook only decides which of those spaces count as
    mounted, and `buildSpaceMountOfCall()` applies the mode rules (read-only in an eval case, the audience write lock,
    a shared space outward-visible). Calling the parent first sets the call's audience. Covered by
    `CloudDriveFurtherMountsOfCallTest`.
- An unbounded set of spaces (a record's space opened on demand) is a named mount instead (below).
- A further space mount runs through `buildSpaceMountOfCall()` (protected): in an eval case with a scratch drive
  read-only unless `writableMounts` name it, read-only for an audience the space is write-locked for, a shared space
  outward-visible (`buildMount()`). `addSpaceMountsOfCall()` and the named mounts below use it; a host override of
  `addSpaceMountsOfCall()` calls it for its own mounts.
- **Writes into a shared space (0.15.5):** `buildMount()` keeps the mode granted (a writable shared space stays
  `READ_WRITE`) and sets `isOutwardVisible`; ddd-agents decides whether such a write asks the owner first
  (`AgentDriveMount::getEffectiveWriteMode()`, the setting `AI.drives.outwardWritesNeedConsent` and the hook
  `AgentDriveStoresService::isOutwardWriteConsentRequired()` of ddd-agents 0.27.2; skill
  `ddd-module-agents-tools-specialist`). Default: consent, as before. Not decided (null, every ddd-agents before
  0.27.2, and the mounts of `findMountsOfReference()`, which the store builds without the registry): consent. An
  explicit `WRITE_WITH_CONSENT` a host grants stays as it is. The drive code reads only `getEffectiveWriteMode()`, never
  `mode`. With the setting false the import's `hasOwnerConsent` is false too: a file the application's flow rule
  lets through only with consent is refused (`needsOwnerConsent`) instead of being covered by a card. The write tools
  of `CloudDrive.Management` pass `CloudDriveManagementMCPPackage::buildWriteConsentConsequenceLine()` as the step's
  consequence: the text key of `AgentDriveMount::buildWriteConsentConsequenceLine()` (translated on the owner's screen),
  else the fixed English line; the English is the same for a described audience (an empty description now reads
  "outside the staff").
- **Named mounts:** a call that names `drivespaces/<name>/…` the agent space does not mount (a record's space never
  opened, one beyond what the host mounts wholesale) reaches `findNamedMountOfCall()` (ddd-agents'
  `AgentDriveNamedMountFinder`, asked by `AgentDriveStoresService::resolveDrivePath()` before it refuses the name; a
  ddd-agents without it never asks, the store implements the method without naming the interface so it loads beside
  any ddd-agents). It sets the call's audience, asks the host hook `findNamedDriveSpaceMountOfCall($callProvenance,
  $agentSpace, $mountName): ?DriveSpaceMount` (protected, **null by default: nothing opens**) and builds the answer with
  `buildSpaceMountOfCall()`, so title, mode, audience and `isOutwardVisible` match the other space mounts. An own
  drive or a scratch drive answered there is ignored. A host decides rights and opening, e.g. checks the acting
  account's offer of the record's space and opens it with `DriveSpacesService::openOfferedSpace($offerKey)` (created on
  first use; `NotFoundException` when not offered → answer null), then returns a `DriveSpaceMount` with the space, the
  mode it grants and `audienceDescription` (the mount name may stay empty: the name asked for is used). The mount
  holds for the rest of the tool call; the next call asks again. A connected drive is never opened by name
  (`ExternalDriveAgentStoreService::findNamedMountOfCall()` answers null). The Management tools that take a `space`
  (`requireMountOfSpaceArgument()`) ask it too, beside a ddd-agents that has it. This replaces a host override of
  `addSpaceMountsOfCall()` that scanned the call's arguments for `drivespaces/<name>`. Needs ddd-agents 0.22.0; a host subclass
  that overrides `AgentDriveStoresService::resolveDrivePath()` adds its third parameter
  `?AgentToolCallProvenance $callProvenance = null` (the drive tools pass the call).
- A version a person saves beside a conversation is noted to the agent (`DRIVE_FILE_CHANGED_BY_PERSON`). The web app registers it as owing no work: `registerSignalSourcesThatOweNoWork(...CLOUD_DRIVE_SIGNAL_SOURCES_THAT_OWE_NO_WORK)` (`./agents` of the web package).
- **Scan limit, known at save.** The service's `/settings` names `maxScannableFileBytes` (`DriveServiceSettings::$maxScannableFileBytes`,
  `DriveServiceSettingsService::findMaxScannableFileBytes()`, null: no limit known, nothing changes). A version above it
  stays locked until a scan with a higher limit (the service rescans by itself); the client says so at once from the
  size (`DriveServiceSettingsService::findScanLimitBreach()`, the value object `DriveScanLimitBreach` with
  `DriveScanLimitBreach::buildText()` and `DriveScanLimitBreach::formatMegabytes()`; files below an unscanned system
  folder such as `work/` never breach it): the commit's `DriveCommitResult::$lockedLines`
  (`DriveWorkingCopiesService::buildLockedLinesOfCommit()`, also in `buildSummaryLine()` as `locked: …`), the agent
  file sink's refusal, and the drive store's state `above the scan limit` with the sentence (ddd-agents with
  `AgentDriveFile::STATE_ABOVE_SCAN_LIMIT`; older ones keep `pending scan`). The list item carries
  `DriveNodeListItem::$latestVersionStateReasonCode` and `DriveNodeListItem::$latestVersionScanLimitBytes` for the drive screen.
- **A locked version is work in the conversation that wrote it.** The feed consumer hands every `BLOCKED` event to
  `DriveAgentVersionLocksService::noteLockedVersionsOfEvents()` (before the page's transaction, never failing it): each
  root conversation whose recorded file changes name the version
  (`DriveAgentVersionLocksService::findConversationIdsThatWroteVersion()`) gets ONE signal `CloudDriveConversationSignalSource::DRIVE_VERSION_LOCKED`
  (owes work; a running turn takes it over, `CloudDriveConversationSignalSource::isPickedUpByRunningTurn()`; idle it
  starts one; each locked version waits in its own row, `CloudDriveConversationSignalSource::keepsEachTextWhileWaiting()`
  with ddd-agents 2.13, so a second version locked during a turn never replaces the first one's note) built by
  `DriveAgentVersionLocksService::buildLockedVersionNote()`: file, version, why (scan limit with both sizes, type rules,
  malware), what the owner keeps seeing, the repair. Exactly once per conversation and version through the marker
  `DriveAgentVersionLocksService::buildVersionMarker()` (`DriveAgentVersionLocksService::hasNoteOfVersion()`); a
  repeated feed page notes nothing new. Needs ddd-agents' record of file changes
  (`DriveAgentVersionLocksService::isAvailable()`); `DriveAgentVersionLocksService::noteLockedVersion()` notes one event.

## Eval scratch drives

`CloudDriveEvalWorkspaceParticipantService` (port `AgentEvalWorkspaceParticipant` of ddd-agents) gives every eval case
a throwaway own drive `evalScratch:<workspaceKey>` (`DriveSpaceMountResolverService::buildScratchSpaceKey()`), created
and seeded with the case's `scratchFiles` as SYSTEM `system:eval`; further mounts are read-only during the case, except
those the case names in `writableMounts` (ddd-agents ≥ 0.21.2,
`AgentToolCallProvenance::isMountWritableInEvalWorkspace()`: the mount name or the space key, `*` as wildcard, case
ignored; seam `isMountWritableInEvalCase()` of `CloudDriveAgentDriveStoreService`, `false` on an older ddd-agents).
Such a mount keeps its own mode: a library mount stays read-only, a space write-locked for the agent's audience too.
Only FAKE connections mount in an eval; their drives keep the mode of their place's level (`writableMounts` does not apply to them). Writes into a writable mount are real and
stay after the case. The scratch space is erased at the case's end (`--keepWorkspace` keeps it). The agent's file tools call the scratch drive as the
conversation's account (USER), so the space gets scope keys (`buildScratchSpaceScopeKeys()`, protected seam): those
of the agent space's own drive (`findOwnDriveScopeKeysOfAgentSpace()`) and the own-drive key of the eval's owner
account (`buildOwnDriveScopeKey()` of the provider). A host whose own drives are reached through other grants
overrides `buildOwnDriveScopeKeys()` (both spaces follow) or the seam.

Trash in an eval run: `trashDriveFiles` trashes files of the case's scratch drive only. A call counts as the
agent's eval run when `CloudDriveAgentDriveStoreService::findScratchDriveSpaceOfCall()` finds the space
`evalScratch:<workspaceKey>` of the call's workspace key (the eval marker ddd-agents sets on the conversation's run
settings); a path in any other drive (a mount the case keeps writable with `writableMounts`, a connected drive, a
`drive/<id>` of another space) refuses the whole call before anything is trashed (`ForbiddenException`, text
`CloudDriveManagementMCPPackage::buildEvalTrashRefusal()`; the rule `isTrashAllowedInEvalRun()`). A call of the eval
harness itself (`AgentToolCallProvenance::$isEvalHarnessCall`: setup, capture, restore) is no agent run and keeps the
mount's rules, as does every call outside an evaluation. Up to 1.0.1 a writable mount of the case took the trash too.

## `findFiles` in the drive

A content search with words is cut for the model (weak hits left out and counted, passage hits first, short
descriptions, one search over every space of ours reranked once per call): skill reference
[external-drives-and-search.md](external-drives-and-search.md), "The agent's `findFiles` over a content search".

**A path ending in a number.** A model asked for "file 1310" may build `drivespaces/<place>/1310`. Every drive tool
that takes `path` (listFiles, readDocument and the other reads, saveFiles, the Management tools, `in` of findFiles)
refuses a path that does not resolve as before and, when its last segment is only digits, adds
`CloudDriveAgentDriveStoreService::MESSAGE_NUMBERED_FILE_HINT` ("A file known by its number is `drive/1310`."):
`CloudDriveAgentDriveStoreService::appendNumberedFileHint()`. The number is never resolved to a node: a rescan or a
write stays scoped exactly to what the model names. The refusal of a transfer source is
`CloudDriveAgentDriveStoreService::MESSAGE_NO_FILE_OF_THE_DRIVE` plus the hint.

`CloudDriveAgentDriveFileFinderService` (port `AgentDriveFileFinder`) answers `findFiles` for our spaces through the
service's node search (`AgentDriveServiceCallsService::searchSpace()`: name, family, change date, size, below a folder,
the service's continuation; the kinds go to the service as `families` (`FAMILIES_BY_KIND`: the kind TEXT is the
families TEXT and CODE) and `kinds`, tags and a mix of FILE / FOLDER with family kinds are checked in the client) and,
for an external mount, through `ExternalDriveAgentStoreService::findFiles()` (the provider's name and content search
inside the space's root).

**One request for many spaces** (ddd-agents 2.25.2+, its grouped mount search port, named by `CloudDriveModule::AGENT_DRIVE_GROUPED_MOUNT_SEARCH_LOADER_CLASS` and `CloudDriveAgentDriveMountSearchLoaderService::AGENT_DRIVE_GROUPED_MOUNT_SEARCH_LOADER_CLASS`):
`CloudDriveAgentDriveGroupedMountSearchLoaderService` (namespace `MountSearches\Grouped\`, a service only beside that
port; the plain loader then steps back, `CloudDriveAgentDriveMountSearchLoaderService::getServedStoreName()`) sends the
first page of every space of ours as ONE search across the spaces
(`CloudDriveAgentDriveGroupedMountSearchLoaderService::buildCrossSpaceSearchCall()`: `GET /search` with `spaceIds`)
and splits the answer into one page per space
(`CloudDriveAgentDriveGroupedMountSearchLoaderService::splitCrossSpaceAnswerIntoPages()`; an answer with `isCut` is
not used). The next page is ONE request too (with ddd-agents 2.28.0, which asks `isGroupableContinuation()`; before it every space goes on alone from its own offset): when the joint search has more, every
space of the group gets the SAME continuation (`DriveCrossSpaceContinuation`, text `x<joint>:<space>-<offset>,…`: the
joint `nextContinuation` and the hits each space showed so far;
`CloudDriveAgentDriveGroupedMountSearchLoaderService::splitCrossSpaceAnswerIntoContinuedPages()`), the loader says it
groups it (`CloudDriveAgentDriveGroupedMountSearchLoaderService::isGroupableContinuation()`), and the continued page
goes out as `GET /search` with the joint continuation; its hits are reranked once together
(`CloudDriveAgentDriveFileFinderService::acceptReceivedPagesRankedTogether()`, each page then in the verdict's order by `CloudDriveAgentDriveFileFinderService::orderItemsByPositions()`), not once per mount. A space that goes
on alone (`DriveMountSearchPlan::$crossSpaceContinuation`) searches C3 from its own offset. A page only a person reads
(`DriveMountSearchPlan::$isReadByPersonOnly`) is handed over as received pages without any rerank: before, the
joint pages of a first page went to the prefetch, which such a mount does not read, and every space was searched again
one after another. A grouped request or a space's request the service refused before any work (429 no free slot,
502 / 503 / 504; `CloudDriveAgentDriveMountSearchLoaderService::isRefusedBeforeWork()`) is sent again at once: the
grouped one once through the client, the spaces' ones side by side in windows
(`CloudDriveAgentDriveMountSearchLoaderService::searchPlansSideBySide()`, stage `retry`), not one after another by each
mount's `findFiles`. Before the plans of a search over several mounts are built, the spaces of the call are read side
by side into the client's read memo (`DriveSpacesService::prefetchSpaces()`,
`DriveSpacesService::MAX_SIDE_BY_SIDE_SPACE_READS`): each plan's check of its space no longer costs a round trip of
its own (35 spaces at 60–100 ms: 2–3.5 s before). From 2.24.0 a plan reads its space only to resolve a
folder of `in` (`CloudDriveAgentDriveFileFinderService::buildSearchPlan()`): a search of a whole space names it by the
mount's key, the service applies the caller's rights (C3 answers 404 for a space the caller does not read, the search
across spaces leaves it out), so neither the plan nor the prefetch reads every mounted space before the search (the
stage `prepare` of ddd-agents: 500–700 ms in the field with about 35 spaces). A space with only weak hits answers
`AgentDriveFindResult::$nothingFoundNote` (searched, nothing found) instead of the refusal of older ddd-agents
(`CloudDriveAgentDriveFileFinderService::applySearchNotes()`). Connected mounts carry their provider and connection
(`AgentDriveMount::$connectionProvider`, `$connectionProviderName` by
`ExternalDriveAgentStoreService::buildDriveNameOfProvider()`, `$connectionTitle`); their search stops mirroring hits at
the search's deadline and goes on at the first hit not mirrored (`ExternalDriveAgentStoreService::isFindDeadlinePassed()`).

**A slow drive service** (2.21.1). The search of our spaces sends what is left of the call's deadline as
`deadlineMilliseconds` (drive server 3.16.1: ranked hits in full, passages only while time is left;
`CloudDriveAgentDriveFileFinderService::findServiceDeadlineMilliseconds()`: the rest of
`AgentDriveFindRequest::$searchDeadlineHr` less `CloudDriveAgentDriveFileFinderService::DEADLINE_RETURN_MARGIN_MILLISECONDS`,
at least `CloudDriveAgentDriveFileFinderService::MIN_SERVICE_DEADLINE_MILLISECONDS`; added to the request only,
`CloudDriveAgentDriveMountSearchLoaderService::withServiceDeadline()`, never to the plan). Hits whose passages the
service read too late (`DriveNodeListItem::$passageOmittedReason` `DriveNodeListItem::PASSAGE_OMITTED_REASON_BUDGET`,
`CloudDriveAgentDriveFileFinderService::countHitsWithPassagesNotLoaded()`) stay, never judged weak by a rerank of their
name, and the result says so (`AgentDriveFindResult::$partialReason` `CloudDriveAgentDriveFileFinderService::PARTIAL_REASON_PASSAGES_NOT_LOADED`;
with ddd-agents before 2.26.1 the place line `CloudDriveAgentDriveFileFinderService::PASSAGES_NOT_LOADED_NOTE`). With
ddd-agents 2.26.1+ (its port `AgentDriveTimedOutMountSearchCompleter`, named by
`CloudDriveModule::AGENT_DRIVE_TIMED_OUT_MOUNT_SEARCH_COMPLETER_CLASS` and
`CloudDriveAgentDriveMountSearchLoaderService::AGENT_DRIVE_TIMED_OUT_MOUNT_SEARCH_COMPLETER_CLASS`)
`CloudDriveAgentDriveQuickAnsweringMountSearchLoaderService` (namespace `MountSearches\TimedOut\`; the grouped loader
then steps back) answers a search that did not answer by the deadline (an older server without the deadline) with ONE
search by name over the same spaces (`CloudDriveAgentDriveQuickAnsweringMountSearchLoaderService::buildNamesOnlySearchParameters()`,
one attempt within `CloudDriveAgentDriveQuickAnsweringMountSearchLoaderService::QUICK_ANSWER_SECONDS`,
`DriveServiceClient::requestJsonOnceWithin()`): the place's set carries those hits with `partialReason`
`CloudDriveAgentDriveFileFinderService::PARTIAL_REASON_NAMES_ONLY` and no continuation, never "not searched in time"
with nothing. When that search fails too the place stays timed out (unreachable: its continuation searches it again).

**The total of a place** (with ddd-agents 3.3.0: `AgentDriveFindResult::$totalHitCount` / `$isTotalHitCountAtLeast`,
summed per place; the heading reads "2 of 352 hits, more exist" or "2 of at least 400 hits", else "total unknown").
The first page of a mount asks the service for its place counts (`placeCounts=true`, set by
`CloudDriveAgentDriveFileFinderService::buildSearchPlan()` when there is no continuation); a continued group of spaces
asks too (`CloudDriveAgentDriveGroupedMountSearchLoaderService::buildGroupedMountSearch()`), a space's own continued
page, the stem candidates and the quick search by name do not
(`CloudDriveAgentDriveQuickAnsweringMountSearchLoaderService::buildNamesOnlySearchParameters()`). The count of the
searched place becomes the page's `DriveNodeListPage::$totalHitCount` / `DriveNodeListPage::$isTotalHitCountAtLeast`
(`DriveSearchService::findPlaceCountOfAnswer()`, read in `AgentDriveServiceCallsService::readSearchPage()`: the place
of the answer's `scope`, FOLDER below a folder, else SPACE); a grouped search across spaces counts ALL_SPACES of its
spaces and puts that joint count on the first space's page, 0 on the others
(`CloudDriveAgentDriveGroupedMountSearchLoaderService::splitCrossSpaceAnswerIntoPages()`), so the sum per place is the
joint count. `CloudDriveAgentDriveFileFinderService::buildFindResultOfPlan()` sets it on the result
(`CloudDriveAgentDriveFileFinderService::applyTotalHitCount()`, only when the installed ddd-agents declares the fields:
3.0–3.2 get nothing, no error) unless the hits are filtered here beyond the service's count
(`CloudDriveAgentDriveFileFinderService::isHitCountOfService()`: tags, `*.<extension>` words, kinds the service did not
filter) or stem matches were merged in. A content search counts the hits above the cut with up to 400 candidates
(`isAtLeast` when reached), a name search exactly. **Cost:** on a single-space search (C3) the service counts the
space and every readable space (one more counting run over all spaces); on a search across spaces (`GET /search`) the
page's own ranking of up to 400 candidates serves the count. The counts run inside the service's enrichment budget
(`search.enrichmentBudgetMilliseconds`, 1500) and the request's `deadlineMilliseconds`; past either the answer names
`PLACE_COUNTS` in `skippedStages` and the total stays null (unknown), never 0. Connected drives (Google) answer no
total: Google's search gives no count, their results leave it null.

**The roots of one connection, one provider search** (ddd-agents 2.26+, its grouped finder port, named by
`CloudDriveModule::AGENT_DRIVE_GROUPED_FILE_FINDER_CLASS` and `CloudDriveAgentDriveFileFinderService::AGENT_DRIVE_GROUPED_FILE_FINDER_CLASS`):
ddd-agents answers `findFiles` place by place (our drive one set, each connected root its own set with its own
continuation). Beside that port `ExternalDriveAgentDriveGroupedFileFinderService` (namespace `External\GroupedFinders\`)
is the finder of the external mounts; `CloudDriveAgentDriveFileFinderService::searchesMount()` then leaves them to it
(a direct `findFiles()` of an external mount still answers). The first pages of the folder roots of ONE connection and
reach (`ExternalDriveAgentStoreService::findFindGroupKeyOfMount()`, key `ExternalDriveAgentStoreService::FIND_GROUP_KEY_PREFIX`) go out as ONE query
over the connection (`ExternalDriveAgentStoreService::findFilesOfMountsInOneSearch()`, ddd-agents'
`searchInsideRootsOfConnection()`, `ExternalDriveAgentStoreService::SEARCH_INSIDE_ROOTS_OF_CONNECTION_METHOD`): Google cannot search a folder tree
recursively, so the hits are assigned to the roots by their ancestry, the mirror's known folders first
(`ExternalDriveFindPlan::$knownInsideItemIds` per root), the rest read in the same parallel rounds under the deadline;
a hit under no released root is dropped before anything else; a small root whose hits come on a later page is paged on
within the deadline, else named "not searched completely" with its "more". A root that is a shared drive (the
connection's root entry has `AgentConnectionDriveRoot::KIND_SHARED_DRIVE`), a rule root, a continued page and a folder
named with `in` are searched per mount (a shared drive in one `corpora=drive` request). Every mount still gets its own
result and continuation. The plan of a mount's search is `ExternalDriveAgentStoreService::buildFindPlan()`
(`ExternalDriveFindPlan`: space, reach, root, words, filters, unapplied filters, known folders), the result from the
provider's hits `ExternalDriveAgentStoreService::buildFindResultOfFoundItems()` (mirroring, kinds, `*.ext`, deadline).

**Side by side through Argus** (ddd-agents' `findFiles` over several places, port `AgentDriveMountSearchLoader`):
`CloudDriveAgentDriveMountSearchLoaderService` (a service only beside a ddd-agents
with the port, `CloudDriveModule::AGENT_DRIVE_MOUNT_SEARCH_LOADER_CLASS`) prepares the C3 call of a mount of ours as one
request: the finder's plan (`CloudDriveAgentDriveFileFinderService::buildSearchPlan()` → `DriveMountSearchPlan`), the
request with the credential, a fresh call context, the client's extra headers, timeout and a gateway's client
certificate (`DriveServiceClient::prepareJsonRequest()` → `DrivePreparedRequest`, counted against the request budget).
ddd-agents sends it through Argus; an external mount gets no request (searched in this process). The answers
(`DriveServiceClient::buildJsonResponseOfAttemptAnswer()`) become pages of the finder: a first search by words over
every mount is ranked together once (`CloudDriveAgentDriveMountSearchLoaderService::areRankedTogether()`,
`CloudDriveAgentDriveFileFinderService::acceptJointlyRankedPages()`), any other page per mount
(`CloudDriveAgentDriveFileFinderService::acceptReceivedPages()`); the mount's `findFiles()` takes its page (`findSearchPageOfPlan()`), and a failed answer is
searched again the client's way (retries, its exception), as in `requestJsonSideBySide()`.
`CloudDriveAgentDriveFileFinderService::buildFindResultOfPlan()` builds the result from a page;
`CloudDriveAgentDriveFileFinderService::buildPlaceLineOfMount()` is the place line. The filters `createdSince` / `createdUntil`, `uploadedBy` (`me` = the
acting account, `CloudDriveAgentDriveFileFinderService::ACCOUNT_PRINCIPAL_KEY_PREFIX`) and `origins` go to C3 as `createdFrom`, `createdTo`, `uploadedBy`,
`origin`; `inContent` false searches names only.

**Connected drives** in `findFiles`: their mounts carry `AgentDriveMount::$isConnectedDrive` (kept out of the source
`own`); the kinds are checked with our file families (`ExternalDriveAgentStoreService::matchesKindsOfItem()`: TEXT is
TEXT and CODE, an SVG is VECTOR, a native Google Doc is a DOCUMENT); `uploadedBy` and `origins` are named as not applied
(`ExternalDriveAgentStoreService::findRequestedOwnDriveOnlyFilters()`); the created window goes to the provider where
it takes it; with a deadline (`AgentDriveFindRequest::$searchDeadlineHr`) the walk over the provider stops there and the
result says so (`AgentDriveFindResult::$isCutByDeadline`). With ddd-agents 2.26+ the first pages of the folder roots of
one connection are one provider search over the connection, hits assigned to their roots by ancestry, a shared-drive
root searched alone, nothing outside the released roots answered (see "The roots of one connection, one provider
search" above); with an older ddd-agents each root is one connection-wide query of its own.

**System folders** (`work/`: the sandbox's scratch of every conversation, expires, not malware-scanned; `.agent/`: the
agent's hidden material such as saved web pages, scanned; the service's `systemFolders` with `expiryDays`
and `scan` decide the lifetime and the scan, never a number in a text: see "Storage facts"; a file moved out of one becomes an ordinary file, and what was never scanned is scanned first, pending
until then): `findFiles` over a whole mount or below an
ordinary folder never answers them; with `in` naming a folder inside one (`work/<conversation>`, `.agent/web`) it
searches there (`CloudDriveAgentDriveFileFinderService::includesSystemNodesBelow()`). The choice is always sent as
`includeSystem` (a service from 0.5.0 would otherwise show them to a caller with MANAGE). Choice: the agent does not
find its own scratch by a plain search, because a whole-drive search would list the scratch of every conversation and
the shell already sees its own folder (cwd `work/<conversation>/`); it finds it by naming that folder. `listFiles`
follows the same rule (`includesSystemNodesBelow()` of the listed folder): the root of every mount, the own drive and a
mounted space alike, hides them (since 0.15.0; before, a mounted space showed them), and the inside of a system folder
named by path or reference is listed. The listing's `totalCount` is the folder's `childCount`, except at a space's
root that hides its system folders (`childCount` counts them, the service answers no count without them): there it is
the entries of the page when the page is the only one, else null (unknown; `nextCursor` says more follow), so no
"+N more" promises entries no page answers (`CloudDriveAgentDriveStoreService::buildListingTotalCount()`). A service before 0.5.0 never searches system nodes, `in` = a system folder then
finds nothing. System nodes are a matter of visibility, not a right: the service answers them to any reader that asks
with `includeSystem` true (not given: only to a caller with MANAGE); the agent asks only below a system folder it
names, and `readDocument` / `listFiles` reach a system file by its path or reference as before. Other agent paths
(`listFiles` at a mount's root, the cross-mount search of ddd-agents, which calls `findFiles` per mount without `in`)
never show them.

**`in`:** a path (`drivespaces/sales/Offers`, a folder of the own drive) is searched below that folder of the mount it
names; a folder of another space is "no folder of this drive". A reference (`drive/<id>`, e.g. a folder the owner
attached) arrives with the own drive's mount and is searched in the mount of the folder's space: the finder takes the
node with `CloudDriveAgentDriveStoreService::findNodeOfReference()` and its mount with `requireMountOfNodeOfCall()`,
the resolution `listFiles`, `readDocument` and the copies use (the mounts of `findMountsOfCall()`, so a host store
that mounts further drives, e.g. the caller's personal drive, is searched there too); the read right is then checked
on that folder's space, not on the own drive. An unknown, unreadable or unmounted reference is not found
(`NotFoundException`, reported as a note of the own drive); a file reference is refused ("is a file; `in` names a
folder"). Whether `in` is a reference decides `CloudDriveAgentDriveFileFinderService::isReference()`, with the rule of
ddd-agents' `resolveDrivePath()`: `drive/` and ONE segment of letters, digits, `_` or `-`. A multi-part path below a
folder named `drive` (`drive/Offers/2027`) is a path of the mount (since 0.14.2; before, it was read as a broken
reference); a one-part `drive/<name>` is always a reference, so a direct child of a folder `drive` cannot be named as
`in` by its path (name its parent folder, or the child by its reference).

**Extension words:** `*.pdf` words in the query are an extension search, several allowed (`offer *.pdf *.docx`):
`DriveNameQuery::extractExtensions()` answers a `DriveExtensionQuery` (`nameQuery`, the rest of the words;
`extensions`); one extension alone narrows the service's name search to `.pdf`, and every hit's exact ending is checked
(`DriveNameQuery::hasOneOfExtensions()`), in our spaces and in connected drives. A search without words but with kinds
or other filters lists the space or folder under them (no words and no kinds: every file and folder) instead of
finding nothing.

**Stem search in our spaces:** when the first page has fewer hits than the limit and a query word is long enough,
one more query takes stem candidates (`DriveNameQuery`, `findStemCandidates()`, `mergeStemHits()`). A word of at least
`DriveNameQuery::MINIMUM_STEM_LENGTH` (5) letters also matches a name word with the same start when each side then
ends, ends in an inflection ending (`INFLECTION_ENDINGS`) or goes on into a compound part of at least
`MINIMUM_COMPOUND_PART_LENGTH` (4) letters. Example: "invoices" finds `invoice-03.pdf`; "contract" does not find
"contribution". Exact words score higher (`SCORE_EXACT_WORD` 2 vs `SCORE_STEM_WORD` 1) and sort first. Names only,
never content.

## Imports for the agent

`importFilesOfOtherSources()` (protected, override point of `CloudDriveAgentDriveStoreService`) builds the import:
`hasOwnerConsent` = the mount's effective write mode is `WRITE_WITH_CONSENT` (the tool already asked), `isOwnDrive` = the mount is the
agent space's own drive, `workingCopyKey` = the sandbox's own working copy of the call (marked for a pull, so the
script sees the files at its next call; the key only picks the working copy, the write carries none). A refused import
becomes refused lines of the tool's answer.

A Drive→Drive copy into the own drive (`saveDriveFiles()`, F7) is written without a working copy key
(`CloudDriveAgentDriveStoreService::buildCopyWriteFields()`): the change feed of a working copy leaves out its own
writes, and the sandbox never held a copy the drive wrote. After the copies the call's working copy (its key, else the
own drive's newest; none is created) is marked for a pull (`requestPullOfOwnWorkingCopyOfCall()`), so `drive get` and
the shell see the copy in the same turn.

Sources and shown files of the own drive with a saved, uncommitted change (the sandbox wrote them) are committed
before `showFiles` shows them and before `copyFiles` copies them:
`CloudDriveAgentDriveStoreService::commitUncommittedSources()` (protected, called by `findDriveFiles()` and
`saveDriveFiles()`) flushes the live sandbox once (`DriveWorkingCopiesService::findCurrentEntries()`) and commits every
named path with a saved change in ONE `DriveWorkingCopiesService::commitChanges()`, per working copy, not one flush
and one commit per file. The commit does not wait for the virus check (the service's ingest runs after it, `asyncIngest`
on, always in multi-tenant mode): the card shows the file at once with `pending scan`, and its state follows through
the file state and the drive's change signal; nothing serves the bytes before the check releases the version. A path
whose commit conflicts or is refused gets its line (`CloudDriveAgentDriveStoreService::findCommitFailureLineOfPath()`)
as the copy's refusal; `showFiles` then shows what the drive holds. The per-path
`CloudDriveAgentDriveStoreService::commitUncommittedSource()` is deprecated.

The Drive→Drive copies of one `copyFiles` are checked one after the other (source, released version, stale base) and
then sent as a batch: `CloudDriveAgentDriveStoreService::copySourcesSideBySide()` (protected) sends the F7 calls
through `DriveServiceClient::requestJsonSideBySide()` (`DriveServiceCall`, `DriveServiceCalls`; each first attempt of a
window goes out before any answer is read, an answer of 300 and above takes the full way of
`DriveServiceClient::requestJson()` once more under the same operation key) and reads the versions of all records in
one call. At most `CloudDrive.settings.agentCopies.maxSideBySideCopies` run at once
(`CloudDriveAgentDriveStoreService::getMaxSideBySideCopies()`, default
`CloudDriveAgentDriveStoreService::DEFAULT_SIDE_BY_SIDE_COPIES` = 4, at most
`CloudDriveAgentDriveStoreService::MAX_SIDE_BY_SIDE_COPIES`), each holding a write slot of the agent file sink (one
waited for, further ones only when free: `CloudDriveAgentFileSinkService::acquireFreeWriteSlot()`,
`CloudDriveAgentFileSinkService::isWriteSlotLimitActive()`). The default 4 needs a drive service that locks the folder for
writes into it (one older than that deadlocks on parallel writes into one folder and answers 500 for the losing copy):
after a first attempt answered `DriveServiceClient::SIDE_BY_SIDE_DEGRADE_STATUS_CODE` (500) the losing copy is sent again
alone and the rest of the call goes one at a time; set 1 to never send copies side by side. Two sources of one name
are never in one batch (the second is checked after the first was written). A failure that is no refusal is thrown
after the copies that went through are recorded. `AgentDriveServiceCallsService::buildCopyFileCall()` builds one copy's
call (`DriveCopyOfSource`, `DriveCopiesOfSources`).

`CloudDriveAgentDriveSavePrecheckService` (port `AgentDriveSavePrecheck`): before `copyFiles` asks the owner for a
consent mount, `DriveImportsService::findImportRefusals()` runs (write right, facts, flow rule; no byte read), so a
copy the rule refuses is never put to the owner.

## File changes of a call

`CloudDriveAgentFileChangesService` records what the drive tools changed, for ddd-agents' conversation file changes
(`AIConversationFileChangesService`; registered only beside it, `CloudDriveModule::AGENT_FILE_CHANGES_CLASS`;
`isAvailable()` first): `recordSavedFile()` (node, written and replaced version, the two texts up to the recorder's
limit, read through `DriveVersionsService::readVersionContent()` under the acting account's rights, released content
only) and `recordNodeChange()` (moved, renamed, trashed, restored, created). A failing record is logged and skipped;
it never fails the tool.

The same record decides what the conversation made itself (0.17.6):
`CloudDriveAgentFileChangesService::isNodeMadeInConversationOfCall()` is true when a change of the conversation's
delegation tree (all rows of its root conversation) names the node with a type of
`CloudDriveAgentFileChangesService::OWN_MATERIAL_CHANGE_TYPES` (ADDED, DIRECTORY_CREATED and
`CloudDriveAgentFileChangesService::CHANGE_DOWNLOADED`, a type the record of ddd-agents does not write yet: a browser
download into a space is recorded as ADDED by `recordSavedFile()`). False without a conversation, without the recorder
or for a node without an id. A restore is recorded as ADDED, so a file the conversation restored counts as its own.

The listings say it, too: `CloudDriveAgentDriveStoreService::markOwnMaterialOfCall()` runs over every page of
`listFiles` and `findFiles`, over the one file of `getDriveFile` and over the files `copyFiles` saved
(`CloudDriveAgentDriveStoreService::saveDriveFiles()`, after their change is recorded), and turns `written by a third party` (`CloudDriveAgentDriveStoreService::WRITTEN_BY_THIRD_PARTY_STATE`)
into the own state of a file the conversation made: `your web download of this conversation (content from the web)`
for a change of source `WEB` (`CloudDriveAgentDriveStoreService::WEB_CHANGE_SOURCE`), else `yours, made in this
conversation (content written by a third party)` (`CloudDriveAgentDriveStoreService::buildOwnMaterialState()`: the
ddd-agents constants where they exist, else `CloudDriveAgentDriveStoreService::OWN_WEB_DOWNLOAD_STATE` /
`CloudDriveAgentDriveStoreService::OWN_THIRD_PARTY_CONTENT_STATE`). Only `drive/<id>` references name a node
(`CloudDriveAgentDriveStoreService::findNodeIdOfReference()`); the record is read once per page, only when the page
holds content of a third party (`CloudDriveAgentFileChangesService::findOwnMaterialSourcesOfConversationOfCall()`:
node id → source of the change that made it).
Only the state text changes: the content stays untrusted (`DriveNode::$isContentUntrusted` is untouched, both own
labels say where the content came from), and a file the record of the calling conversation's tree (its root
conversation) does not name keeps `written by a third party`, also a file another conversation downloaded.
`isNodeMadeInConversationOfCall()` reads the same map, so the trash rule and the label agree.

## Storage facts (`describeStorage`)

`CloudDriveStorageFactsProviderService` implements the port `AgentStorageFactsProvider` of ddd-agents 0.45.0 (tag
`ai.agent_storage_facts_provider`, autoconfigured): `describeStorage` lists its places and a storing tool names the
lifetime of its folder. It registers only when the port exists: the namespace `…\Services\AI\Storage\` is gated by
`CloudDriveModule::AGENT_STORAGE_FACTS_PROVIDER_CLASS` in `getNamespacesRequiringClasses()`; beside an older
ddd-agents the class is neither a service nor loaded. Everything is read LIVE from the drive service's settings
(`DriveServiceSettingsService::getSettings()`, cached `CACHE_SECONDS`), never a number in code or a skill text:

- the own drive's normal folders: kept until someone deletes them, scanned; a deleted file goes to the trash;
- one place per entry of `systemFolders` (`work/`, `.agent/`, any the service adds): hidden, scanned as `scan` says
  (`getUnscannedSystemFolderNames()`), trashed `expiryDays` after the last change; without `expiryDays` it is said to
  be kept until someone deletes it, cleaned up by nobody;
- the trash (`trashRetentionDays`) and older versions (`keptVersions`, `versionRetentionDays`) of the own drive's space
  kind (`findSpaceKindSetting(DriveSpace::OWN_DRIVE_SPACE_KIND, …)`, falling back to `default`);
- the mounted spaces `drivespaces/<name>/`, and the connected drives `external/<id>` only while AgentConnections is
  switched on.

A drive service that does not answer its settings gives one place whose lifetime says "unknown right now" with the
reason: stated, never left out and never failing the tool. The reason is the HTTP status the service answered
(`HTTP 503`) or the exception's class name, never its message (`buildSettingsFailureReason()`, 1.0.2): ddd-agents
from 1.1.2 trusts the `describeStorage` result and no longer screens it, and a message may carry the service's text. A host changes the wording by a subclass (the constants
`SYSTEM`, `OTHER_DRIVES_SYSTEM`, `DRIVE_MAINTENANCE`, `SYSTEM_FOLDER_CONTENTS` and the protected `build…()` methods).
The skill text `CloudDrive.Management` names no lifetime; it points at `describeStorage` (only when that tool is
offered).

## Files of a conversation (workspace view)

For ddd-agents' conversation view "what the agent does in the workspace" (`…\ConversationFiles\`, ddd-agents 0.46.0, the
floor of the package since 0.18.0: Composer `conflict` `<0.46.0`):

- `CloudDriveAgentConversationFilesRecorderService` implements `AgentConversationFilesRecorder`: the files one slice
  of a download stored become `DOWNLOADED` rows of source `WEB` (no diff; `sourceUrl`, `agentBackgroundJobId`,
  `fileRole`, size, sha256, type) in ONE write through `AIConversationFileChangesService::recordFileChangesOfOrigin()`.
  No mount name = the own drive of the origin's agent space (`OWN_DRIVE`, never created here), a mount name = the space
  the operator reads under it (`SHARED_DRIVE`). Space and node are read as the operator (the origin's account); a file
  whose space or node cannot be read keeps its path only, it is never dropped.
- `CloudDriveAgentConversationFileStatesProviderService` implements `AgentConversationFileStatesProvider`: the scan
  states for the signed-in READER (USER context of the reader, also when row rights are lifted; no reader = nothing
  visible). Per page: the readable spaces in one call (B2), one node list per readable space by node ids (C1), a path
  lookup only for a reference without node id (at most 50). Newest version decides: released → `RELEASED`;
  uploading, pending or a repeated failed scan → `PENDING_SCAN`; infected → `QUARANTINED`; type policy or scan limit →
  `BLOCKED` (reason = `latestVersionStateReason`); trashed, gone, purging → `MISSING`; folders `RELEASED`. A space
  outside the reader's rights: `isVisibleToReader` false, no state. Connected and scratch drives keep no state. Never
  throws. With `$withStateOutsideReaderRights` (ddd-agents switch `AI.conversationFiles.scanStateForEveryReader`,
  default true) the files the reader's pass left unanswered get a state-only system read
  (`collectStatesOutsideReaderRights()`, `runAsSystem('agent-conversation-file-states')`): only the state, not visible,
  no node, space or reason (no link, preview or download).
- The Management write tools report an outcome through `AgentToolCallProvenance::reportOutcome()` (the model's text is
  unchanged): `files.moved` / `files.renamed` / `files.described` (organize), `files.trashed`, `files.restored`,
  `files.folderCreated`, `files.saved` (commit). Target FILE or FOLDER when one item changed, counts in `files` and
  `folders`, file references of the files left in place (none for a trash); a commit's conflicts (`CONFLICT`),
  refused paths (`REFUSED`) and committed versions the drive does not release (the blob's reason code) are issues.
- The outcome builders are public statics of `CloudDriveManagementMCPPackage` (a host subclass overrides them):
  `buildNodesOutcome($actionKey, DriveChangedNodes $changedNodes, $externalPaths = [], $withFileReferences = true)`
  (nodes of our drive; `DriveChangedNodes` is the set of `DriveChangedNode`, each `DriveChangedNode::of($agentDriveMount,
  $driveNode, $nodePath)`, keyed by object so the same node changed twice counts twice; `$externalPaths` are the paths of
  connected-drive items), `CloudDriveManagementMCPPackage::buildExternalItemOutcome()` (one item of a connected drive), `CloudDriveManagementMCPPackage::buildCommitOutcome()` (a
  commit: status DONE, PARTIAL, FAILED or NOTHING by committed files and issues), `CloudDriveManagementMCPPackage::findOrganizeActionKey()` (which
  `files.*` key an organize call reports: rename, move or description). Counts use
  `CloudDriveManagementMCPPackage::OUTCOME_UNIT_FILES` and `CloudDriveManagementMCPPackage::OUTCOME_UNIT_FOLDERS`.
  `CloudDriveManagementMCPPackage::isOutcomeReportingAvailable()` checks `ToolCallOutcome` and `reportOutcome()`; with the 0.46.0 floor it is always
  true, it stays as a guard for a host that patches ddd-agents down.
- What a reader of the view gets: an outcome names the workspace path, node id and node reference of what the call
  changed in the call's own mounts (the same paths the conversation's tool answers name); whether a reader may open,
  preview or download a file is decided only by the file states provider under the reader's rights; a file outside
  them carries only its scan state, never node, space or reason. The recorder's source address is shortened (no query)
  by ddd-agents when it writes the row.

## External drives for the agent

- **Copying a connected drive's files into our drive** (`copyFiles` with `external/<id>` sources): each file is one
  `ExternalDriveAgentStoreService::copyItemIntoDrive()` (`ExternalDriveAdminService::importItemIntoDrive()`): the item
  proved inside the roots at the provider, its download (`ExternalDriveContentService::fetchContentForCopy()`, no
  intake of the connected space), then the drive's import (`DriveImportsService::importFileContentOfOrigin()`: one
  upload, no scan wait; the scan runs after the call, or none when the provider's verdict stands:
  [external-drives-and-search.md](external-drives-and-search.md) › Copy into our spaces). Per file that is one
  provider download, one upload and at most one scan in the drive service's queue (before: two uploads, one download
  from the service, two scans and a scan wait, the 6–7 s per file of a large copy). ddd-agents (with this release) copies a large copy in a background job in slices of a few files, several
  slices side by side, each a `saveDriveFiles()` call of its own process; each connected-drive file is copied inside
  one of the host's write slots (`CloudDriveAgentDriveStoreService::copyExternalItemIntoDriveInWriteSlot()`,
  `CloudDrive.settings.agentFileSink.maxConcurrentWrites`), so all slices together stay within the drive service's
  write budget. The slot changes nothing else of the per-file flow above.
- **Copying into a connected drive** (`transferIntoMount()`, from another connection or from our drive): the snapshot
  passes the target space's intake and waits for the verdict (`ExternalDriveBlobsService::ingestBlobWaitingForVerdict()`
  / `ExternalDriveBlobsService::storeThroughIntakeWaitingForVerdict()`, from 2.32.0; before, a multi-tenant drive
  service answered PENDING at once and the step failed); a scan still queued after the wait fails the step ("the drive
  did not release the copy (pending)"): [external-drives-and-search.md](external-drives-and-search.md) › Content while
  the scan runs.
- `ExternalDriveAgentStoreService`: one mount per external space the acting account reaches (mount key
  `external/<space id>`, references `external/<mirror item id>`, `SPACE_KEY_PREFIX`). Every list and read checks the
  reach again and goes to the provider through `ExternalDriveContentService`.
- **Mode by the level of the place** (ddd-agents 0.36.0, `AgentConnectionDriveRoot::$filesLevel`): the connection's
  FILES level for the call, lowered by the strictest place level over the roots that hold the space's root
  (`ExternalDriveAgentStoreService::findEffectiveFilesLevelOfSpace()`, `ExternalDriveAgentStoreService::findPlaceFilesLevelOfSpace()`,
  `ExternalDriveAgentStoreService::findStrictestPlaceFilesLevel()`, strictness `ExternalDriveAgentStoreService::PLACE_STRICTNESS_BY_LEVEL`),
  becomes the mode (`ExternalDriveAgentStoreService::buildMountModeOfFilesLevel()`): below WRITE_WITH_APPROVAL
  `READ_ONLY`, WRITE_WITH_APPROVAL `WRITE_WITH_CONSENT`, SEND_BY_RULE `READ_WRITE` (with
  `isOutwardWriteConsentRequired = false`); the mount's audience text follows it
  (`ExternalDriveAgentStoreService::buildAudienceDescriptionOfMode()`). The place line and each file's state line say
  which (`external, read-only` only for a read-only mount). Without the place levels
  (`ExternalDriveAgentStoreService::arePlaceFilesLevelsAvailable()` false: ddd-agents' service
  `ExternalDriveAgentStoreService::PLACE_FILES_LEVELS_SERVICE_CLASS` missing, the column not there yet, a failing
  check) every connected drive stays read-only, without an error.
- **Writes through the mount** are each ONE outward step of the connection (`runMountWriteStep()` →
  `AgentConnectionOperationsService::runOutwardStep()`, capability FILES, the operation of the step kind), naming the
  item and the folder so the gate applies the place's level, asks the owner or refuses:
  `ExternalDriveAgentStoreService::createFolderInMount()` (CREATE_FOLDER, `parentFolderId`),
  `ExternalDriveAgentStoreService::renameItemInMount()` (RENAME, `itemId`),
  `ExternalDriveAgentStoreService::moveItemInMount()` (MOVE, `itemId` + target `parentFolderId`, same space only),
  `ExternalDriveAgentStoreService::trashItemInMount()` (TRASH = DELETE, `itemId`; never the top folder).
  The Management tools `organizeDriveFiles` (rename or `moveTo`, no tags or description), `createDriveFolder` and
  `trashDriveFiles` route an external path there (`requireWritableExternalPath()`: a read-only mount keeps the old
  refusal); `copyFiles` into the mount is `transferIntoMount()` (below); an upload of new bytes is `copyFiles` too
  (`saveDriveFiles` refuses an external target with that pointer). Consent and refusals of the gate propagate
  unchanged.
- In a conversation others read, the account's own connections set "Only for me" do not mount; each one that holds a
  place is named in the mount list as an omission note (`addOmissionNotesOfOwnConnections()`,
  `ExternalDriveSpacesService::findOwnConnectionsLeftOutOfConversation()`; ddd-agents 0.21.6 `AgentDriveMounts::$omissionNotes`),
  so the agent says why the drive is missing and what helps instead of answering "no such file".
- The place line (`buildPlaceLine()`) names path, drive root, connection and account and says, by the mode: read-only
  for the shell (create, rename, move, trash through `Agent.Connections.Files`), or that writes go through the
  connection with the owner's approval, or under the connection's rules.
- It also resolves references for the connection tools: `resolveConnectionItemReference()` (an `external/<id>`) and
  `findConnectionItemsOfProviderItem()` (port `AgentConnectionProviderItemResolver`): a bare provider item id maps to
  the mirror items of the mounted spaces with their connection, without asking the provider.
- `copyItemIntoDrive()`: an external file into one of our spaces via the drive's import (typed origin, scan;
  [copy-origin.md](copy-origin.md)); a folder is refused (`a folder is copied by its files`): the caller names its files.
- `transferIntoMount()`: a whole transfer INTO an external mount as one gated step
  (`AgentConnectionDriveStepsService::STEP_COPY_BATCH`, one approval naming account, connection, drive and target); a
  source of the same connection goes as a provider copy with its revision checked, every other source as a snapshot
  of its bytes. The plan is a `DriveExternalCopyParts` set of `DriveExternalCopyPart` (a provider item with the
  revision read at planning, or a snapshot `contentReference` in the target's space); a source of our drive is a
  `DriveTransferSource` (name and released bytes); `DriveExternalTargetFolder` is the deepest folder of the target path
  the mirror knows plus the rest of the path the step creates. The plan's `emptyFolderPaths` (empty folders below a
  copied folder) go as folder parts (`DriveExternalCopyPart::ofFolder()`, `isFolder`) of the same step; the answer
  names them as `createdFolderPaths`.
- `copyFiles` into our spaces (from a connected drive or another mount): `CloudDriveAgentDriveStoreService` implements
  ddd-agents' `AgentDriveFolderTarget::ensureDriveFolder()` (creates the empty folders of a copied folder in our
  space; the write right is checked), so both directions keep empty folders.
- The mirror follows rename, move and trash of the connection tools (`ExternalDriveMirrorFollowService`,
  [external-drives-and-search.md](external-drives-and-search.md)).
- They mount also for a call without an agent space (an old conversation, a run without a space).
- The sandbox runner does not mount external drives.

## The bytes of a connection step

`ExternalDriveStepContentSourceService` (port `AgentConnectionStepContentSource`) opens a step's `contentReference`
`driveBlob/<id>` for an upload or content replacement at the provider: only a RELEASED blob of an external space bound
to the operation's connection; a blob of our own spaces, of another connection, or one that waits for or failed its
scan is refused. The bytes stream from the drive service into a temporary stream (memory up to `SPOOL_MEMORY_BYTES`, then a
temp file).

## The skill `CloudDrive.Management`

Tools `cloudDrive.management` (`CloudDriveManagementMCPPackage`), widgets `DriveFiles`, `DriveFolder`, `DriveLocation`; right
`CloudDriveAccountRights::USE_DRIVE` names the right only — nothing in the package checks it: the host gates the skill
with it in `config/app/AI/skillRequirements.php` of ddd-agents. Binding: `'CloudDrive.Management' => [CloudDriveManagementMCPPackage::class,
'agent.files']`. It manages our drive (facts, versions, history, commit, organize, folders, trash and restore, quota,
write lock, a failed scan again, a folder beside the chat); finding, listing, reading, copying and showing files are
`Agent.Files`. An `external/<id>` item or a path below an external mount is refused with a pointer to the read tools
and `Agent.Connections.Files` (`CloudDriveManagementMCPPackage::buildExternalItemRefusal()`) unless the mount is writable (`organizeDriveFiles`,
`createDriveFolder`, `trashDriveFiles` then write through the mount, see "External drives for the agent"); the refusal
names only the connection's write tools its FILES level allows for the call (`ExternalDriveAgentStoreService::findFilesLevelOfMount()`,
`ExternalDriveSpacesService::findFilesLevelOfSpace()`); below the write level it says the drive is read-only here.

Owner consent of the write tools: `organizeDriveFiles`, `createDriveFolder`, `trashDriveFiles` and `restoreDriveFiles`
(from 0.15.5; before, a restore refused only a read-only mount and asked nobody) run through `requireWriteAllowed()`:
READ_ONLY refuses, an effective `WRITE_WITH_CONSENT` asks the owner (marked `MCPToolRequiresOwnerConfirmation`; the
target names the path or, for a restore, `<name> (drive/<id>)` from
`CloudDriveManagementMCPPackage::buildRestoreTargetPath()`), READ_WRITE writes.

One exception (0.17.6): `trashDriveFiles` trashes a FILE the conversation made itself
(`isNodeMadeInConversationOfCall()`, "File changes of a call") without the consent step, also in a `WRITE_WITH_CONSENT`
space, and its answer line says `(made in this conversation)`. Its limits: a folder never counts (it may hold files of
others), a file of others or of another conversation keeps the step, a connected drive's item goes through its
connection as before, a READ_ONLY mount still refuses, and the file goes to the space's trash like any other
(restorable with `restoreDriveFiles`, the trash is never emptied). Without the file-changes recorder (an older
ddd-agents, a call without a conversation) nothing is own and every trash asks as before. The agent skill
`CloudDrive.Management` tells the agent to remove its own intermediate material once nothing depends on it.
`setDriveSpaceSettings` always asks (a settings change, not a file write: the outward-write setting does not apply).

`trashDriveFiles` checks every path of a call before the first trash (1.0.2): an unknown path (`NotFoundException`), a
path in a read-only mount (ours or a connected drive's) and, in an eval run, a path outside the scratch drive refuse
the whole call, and the paths before it stay where they are. The owner's consent is not part of that first pass: it is
asked path by path right before each trash (a reservation is taken only for the write that follows it), so a call
whose second path waits for the owner has trashed its first one already, and the answer of the refusal is the consent
step. Up to 1.0.1 every refusal came in the middle of the call.

A file whose newest version still waits for its malware scan is organized like any other: `organizeDriveFiles` (and
the drive service's move route C10) changes the node only (name, folder, tags, description); the version and its blob
keep their state, nothing reads the content, and the scan's release or block applies to the file under its new name
and place. Neither the client nor the service refuses it (checked against the service in
`CloudDriveManagementToolsIntegrationTest::testAFileWaitingForItsScanIsRenamedAndMovedAndTheScanStillDecidesIt()`).
A move into or out of a system folder decides the scan of the blob anew (the service's system-folder rules).

What the owner sees and how a step is keyed (0.15.7):

| | `organizeDriveFiles` | `trashDriveFiles` | `restoreDriveFiles` |
|---|---|---|---|
| target line | the node's workspace path (also for a `drive/<id>` argument) + ` in <space>` | same | `<name> (drive/<id>) in <space>` |
| consequence line | destination and new name, then who sees it (`CloudDriveManagementMCPPackage::buildOrganizeConsentConsequenceLine()`, text keys of `DriveOrganizeConsentStepTexts`); tags or description only: the mount's line | the mount's line | the mount's line |
| target key | `organizeDriveFiles\|<space id>:<node id>\|<kind>` | `trashDriveFiles\|<space id>:<node id>` | `restoreDriveFiles\|<space id>:<node id>` |

`CloudDriveManagementMCPPackage::buildNodeTargetKey()` builds the key from the resolved node, so a path and a
`drive/<id>` reference of one file are one target: ddd-agents supersedes an open step of the same tool and key (inside
a bundle from ddd-agents 0.28.1). A node without ids keeps the old form `<tool>|<argument>`; `createDriveFolder` keys
by `<parent path>/<name>` (no node yet). The organize kind (`CloudDriveManagementMCPPackage::findOrganizeChangeKind()`:
`move`, `rename`, `metadata`, joined by `+`; constants `CloudDriveManagementMCPPackage::ORGANIZE_CHANGE_MOVE`,
`CloudDriveManagementMCPPackage::ORGANIZE_CHANGE_RENAME`, `CloudDriveManagementMCPPackage::ORGANIZE_CHANGE_METADATA`) keeps a rename and a move of one file in two calls apart: two steps, both
visible, while a second move replaces the first. One call with `rename` and `moveTo` is one step, and the tool
description asks for that: on the click the steps run in order, and a second call that names the file by its old path
no longer finds it. The destination is `CloudDriveManagementMCPPackage::buildWorkspacePathOfNode()` of the target folder. Steps stored before 0.15.7
read differently (key, lines) and fail closed on the click; the owner is asked again.

Names on the card (0.15.8): a `rename` of `organizeDriveFiles` and the `name` of `createDriveFolder` meet the drive
service's name rule before `requireWriteAllowed()` (`CloudDriveManagementMCPPackage::requireValidNewNodeName()`): a
control, text-direction or invisible character (`DriveNode::findUnsafeNameCharactersReason()`, the list
`DriveNode::UNSAFE_NAME_CHARACTERS_PATTERN` of the service's `NAME_UNSAFE_CHARACTERS`, clouddrive-server 0.5.3: controls,
text-direction controls, U+2028 / U+2029, U+200B, U+2060, U+FEFF, U+180E, the tag characters U+E0000–U+E007F; a name
of joiners and blanks only, `DriveNode::JOINERS_ONLY_NAME_PATTERN`; the joiners U+200C / U+200D inside a name and the
emoji variation selectors U+FE0E / U+FE0F are allowed), then
empty, `.`, `..`, a slash or more than 255 characters (`DriveNode::findInvalidNameReason()`). The tool answers with the
refusal and asks no consent: the owner never sees `Invoice<U+202E>fdp.exe` rendered as `Invoiceexe.pdf`. Names stored
before (paths in the target line, a destination folder, a restore's `<name> (drive/<id>)`, a space title) are written
visibly as `<U+202E>` in the target and consequence lines (`CloudDriveManagementMCPPackage::buildDisplaySafeConsentLine()`,
`DriveNode::escapeUnsafeNameCharacters()` over `DriveNode::ESCAPED_NAME_CHARACTERS_PATTERN`: the refused characters
and the joiners, so a card line of a name stored with a joiner reads, and hashes, as before the joiners were allowed;
a text key escapes its values, its template stays). A line without such
characters is unchanged, and so is its lines hash; a step stored before 0.15.8 on a name that holds one reads
differently now and fails closed on the click (asked again). The target key is the node and does not change.

Names in connected drives (0.15.9): every name the agent's copy INTO a connected drive would create meets the same rule
before the card (`ExternalDriveAgentStoreService::transferIntoMount()`, `ExternalDriveAgentStoreService::findUnsafeNewPathReason()`): a missing folder
of the target path refuses the whole copy (400 `DriveUnsafeNodeNameException`, `reasonCode` `NAME_UNSAFE_CHARACTERS`,
`DriveNode::UNSAFE_NAME_CHARACTERS_REASON_CODE`); a file whose copy would carry such a name (its stored name, a
rendition's name, a source folder below the target) and an empty folder of the plan are refused lines ("not copied" /
"not made"), checked before a snapshot is made or a provider file is read; the source keeps its name. The card's
summary and content line (`approvalSummary`, `approvalContent`) and every refused line write names as `<U+202E>`; a
clean line keeps its bytes and its hash. What the model reads of a connected drive shows them visibly too: the mirror's
filesystem name of a name the rule refuses (`ExternalDriveContentService::buildUniqueFilesystemName()`: the paths of
`listFiles`, `findFiles`, `readFile` and the names the agent gives back), the mount title, the place line and the
omission notes. Not covered here: the "Where:" target line and the consent lines ddd-agents adds to a connection step
(`AgentConnectionOperationsService::buildFileTargetLine()`, `applyFileConsentLines()`), and the names of the
`Agent.Connections.Files` tools (create, rename) — both are ddd-agents'.

One card per turn and space (0.15.6, ddd-agents 0.28.0 "Bundles" of the owner-consent reference): `requireWriteAllowed()`
puts the bundle key of the mount's space on every consent request of these four tools
(`CloudDriveManagementMCPPackage::applyWriteConsentBundleKey()`, the key from
`CloudDriveManagementMCPPackage::buildWriteConsentBundleKey()` = `AgentDriveMount::buildWriteBundleKey()`,
`drive-write|clouddrive|<space id>`). With the click to confirm, ten `createDriveFolder` calls of one turn into one
consent space are one card with ten steps; the owner's click runs every step, a discard runs none. The key is not part
of a step's lines hash: each step keeps its own target and consequence line, and the click runs each stored step only
as it was shown (another target fails closed, as a bulk restore's further targets do since 0.15.5). Writes into
another space, or in a new turn, start another card. `setDriveSpaceSettings` carries no key on purpose: a change of who
may write or of the quota is its own card, never one line among file writes. With a ddd-agents before 0.28.0 (no
`buildWriteBundleKey()` / `withBundleKey()`) the request carries no key: one card per step, as before. A same-path
subclass decides per mount by overriding the public static `buildWriteConsentBundleKey()` (null = no bundle).
`commitDriveChanges` writes only the own drive. A conflict (someone changed the drive's version after the copy) is
answered with what to do: read the drive's version first (the side file `drive status` names, or the file in the
drive), because `mine` replaces it (its changes the copy lacks survive only in the history). A host that wants a stop sets
`CloudDrive.settings.agentCommits.holdMineUntilConfirmed` (`CloudDriveManagementMCPPackage::SETTING_HOLD_MINE_UNTIL_CONFIRMED`,
default false): a `mine` is then held back (that path stays a conflict, its conflict line (`DriveCommitResult::CONFLICT_LINE_PREFIX`) becomes
`CloudDriveManagementMCPPackage::MINE_HELD_BACK_LINE`, `CloudDriveManagementMCPPackage::buildCommitAnswerLines()`; a
held `mine` of a path without conflict is committed normally; paths compared without a leading slash,
`CloudDriveManagementMCPPackage::normalizeResolvePath()`) until the call names its path in `confirmMine`
(`CloudDriveManagementMCPPackage::findUnconfirmedMineResolutions()`, `CloudDriveManagementMCPPackage::isMineHeldUntilConfirmed()`).
`rescanDriveFileVersion` asks none: it re-runs a failed scan and changes
no content, place or audience; the service checks the write right. It takes the file (`path` or `drive/<id>`, resolved
like every file tool: a mounted space, the read right) and the version NUMBER (`DriveFileVersionRescanRequestDto`, none:
the newest) and finds the version ONLY among that file's versions (D1, `CloudDriveManagementMCPPackage::findVersionOfFile()`);
an earlier `versionId` counts only when it is one of them, any other id or number is refused without a word about the
version it may name elsewhere. The answer names the file and `vN`. The call's mounts come from the running tool call
(`CloudDriveManagementMCPPackage::findRunningToolCallProvenance()`; none: refused). getDriveFile's version lines and the rescan answer
use one wording (`CloudDriveManagementMCPPackage::buildVersionStateText()`): the newest unreleased version reads like
the head line (pending scan, blocked or quarantined by the scan, the scan-limit sentence), a failed scan says
`scan failed: rescanDriveFileVersion runs it again`; at most `CloudDriveManagementMCPPackage::LISTED_VERSIONS_OF_FILE`
versions are listed.

The agent side of file sources (references in the drive tools, `viewImages`, `AI.fileSources.findTools`): the tools
skill of ddd-agents, reference `file-sources-in-the-drive-tools.md`.

## The composed-node schema part

`showDriveFolder` writes the `DriveFolder` block of a folder of our drive (`driveNodeId`, `reference` `drive/<id>`)
or of a connected drive (`drivespaces/<name>/…`, `external/<id>`: `externalItemId`, `reference` `external/<id>`, the
external space as `driveSpaceId`; `ExternalDriveAgentStoreService::buildFolderWidgetOfPath()`). The card's facts are
read once from the first listing page (`DriveFolderConversationWidget::MAX_LISTED_ENTRIES` 50, one more to know there
are more): `DriveFolderConversationWidget::$fileCount`, `DriveFolderConversationWidget::$folderCount`,
`DriveFolderConversationWidget::$filesSizeBytes`, `DriveFolderConversationWidget::$hasMoreEntries` (the counts are a
lower bound) and `DriveFolderConversationWidget::$thumbnails` (`DriveFolderThumbnails` of `DriveFolderThumbnail`: at
most `DriveFolderConversationWidget::MAX_THUMBNAILS` 4, pictures first; only a released picture of our drive is
`isPicture`), set by `DriveFolderConversationWidget::applyFolderContents()` through
`DriveFolderConversationWidget::applyFolderContentsOfDriveNodes()` / `DriveFolderConversationWidget::applyFolderContentsOfExternalItems()`.
The folder is named by `DriveFolderConversationWidget::$reference` and, for a connected drive,
`DriveFolderConversationWidget::$externalItemId`.
The block stores references, never thumbnail URLs (they expire); a failed listing leaves the facts out. A block written
before has none of these fields and `driveNodeId` always.

The widget types of this package (`DriveFolder`, `DriveLocation`; `src/Domain/CloudDrive/Entities/AI/Conversations/Widgets/`,
owned through `CloudDriveModule::OWNED_NAMESPACES`) are not in ddd-agents' `composed-node-schema.json`: the package
ships its own part, `web/src/composed-node-schema-part.json` (`ComposedViewNodeSchemaFilePaths::PACKAGE_SCHEMA_PART_FILE_RELATIVE_PATH`
of ddd-agents), built by `ComposedViewNodeSchemaParts::buildPackageSchemaPart(CloudDriveModule::class)`: `version`,
`generatedBy`, and the five type sections (`nodeTypes`, `embeddableWidgets`, `widgetTypes`, `dataSources`,
`entityTypes`).

- **Pinned by** `tests/Unit/Agents/ComposedNodeSchemaTest.php` (a `ComposedNodeSchemaTestCase` of ddd-agents; the
  suite boots no kernel, so the test reads this package's and ddd-agents' source directories, `buildPackageSourceRoots()`).
  It fails on any difference.
- **Regenerate** after a widget class of the package changed or was added:
  `REGENERATE_COMPOSED_NODE_SCHEMA=1 vendor/bin/phpunit --filter ComposedNodeSchemaTest` (in place inside a host's
  vendor: the host's `vendor/bin/phpunit -c phpunit.xml.dist`), then commit the file.
- **In a host** `app:agent:export-composed-view-node-schema` (also `--check`) compares the installed part and never
  writes it: "… of mgamadeus/ddd-clouddrive matches the registered classes."; a missing or differing part fails the run
  and names this package.
- The frontend registers the part with ddd-agents' `registerComposedNodeSchemaPart(part)` (`registerCloudDriveCanvases()` does it; needs `@mgamadeus/ddd-agents` ≥ 0.17.0).

## Traps

- An agent that should rename a file of a connected drive uses `renameFile` / `moveItem` of the connection tools,
  never the Management tools (refused) and never the shell (read-only mount).
- An eval case whose `listFiles` answers "Drive space … not found" (or whose `findFiles` finds nothing) while the eval
  owner holds no unrestricted rights: the scratch drive lacks a scope key the owner's context grants. Since 0.12.3 it
  gets the own drive's keys and the owner's own-drive key; a host with its own grants overrides
  `buildScratchSpaceScopeKeys()`.
- An eval case's copy into a host space fails as read-only: every further mount is read-only during a case unless the
  case names it in `writableMounts` (ddd-agents ≥ 0.21.2); a library mount or a space write-locked for the agent's
  audience stays read-only even then.
- A conversation without an agent space mounted no drive before 0.12.4; since then its external drives mount (no own
  drive there).
- Stem search runs only on the first page and only in our spaces; external search is the provider's.
