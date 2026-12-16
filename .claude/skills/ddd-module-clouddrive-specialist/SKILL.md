---
name: ddd-module-clouddrive-specialist
description: "Installs mgamadeus/ddd-clouddrive: DriveServiceClient, CLOUDDRIVE_* env, call contexts, imports, picture facts, previews, vision captions, personalFolders, anchored/offered spaces, ZIP, copy to, connected drives, file search (query translation, hit widget), trash across spaces, feed, outbox, npm screen, chat card, canvas, agent part. Use when adding the drive to a host, partner access, a drive call answers 4xx/503/429, slow lists, SERVICE_NOT_CONFIGURED, TENANT_UNAVAILABLE, TRANSFER_CREDENTIAL, a download fails, stale reads, a space shows a raw title, a rename throws ServiceNotFoundException, an upload asks on a taken name, an uploader shows account:<id>, the feed halts after restore, a file stays BLOCKED or above the scan limit, erasing a record drive, pictures not found by what they show, captions off, the agent names an unmounted space or cannot write a connected drive, PLACE_READ_ONLY, saving to Google Drive, unstyled or endless chat cards, agent file lifetimes, wiring agent, browser, image sink."
metadata:
  author: mgamadeus
  version: 2.4.0
  framework: mgamadeus/ddd-clouddrive >= 0.10.0
---

# DDD CloudDrive Specialist

The host's side of the cloud drive. Since 0.10 the drive is a service of its own (`mgamadeus/ddd-clouddrive-server`);
this package is its client. The README is the full manual; this skill is the map, the rules that bite, and the parts
that connect the drive to the rest of the system (file sources, imports, connected drives, the agent).

**Moved to the server** (skill `ddd-module-clouddrive-server-specialist`, the server's `docs/operations.md`): ingest,
scanners and clamd, `stateReasonCode`, rescans, the ingest and render transports and their workers, Office renditions,
type policies, space kinds, retention, the object store, the drive's tables and the app:drive:* commands
(maintain, spaces:create, backfill-content-types, reconcile, schema:apply). Pointers:
[references/scan-and-malware-scanners.md](references/scan-and-malware-scanners.md),
[references/ingest-and-bulk-transport.md](references/ingest-and-bulk-transport.md).

## Map: where each topic is documented

| Topic | README section / code |
|---|---|
| The client, call contexts, SYSTEM vs USER, remote repositories | "What the client is"; `Services/Remote/DriveServiceClient.php`, `DriveCallContextsService`, `DriveCallContextProviderService`, `Repo/Remote/` |
| Environment and settings | "Install" 2–3; `config/app/CloudDrive/settings.php` |
| Bytes through the host: content URL, `stream` / `x-accel`, uploads, working-copy byte paths | "Bytes through the host"; `DriveContentStreamsService`, `DriveContentTokensService`, `Services/Content/DriveUploadBytesService.php`, `DriveHostUrlsService` |
| Previews of pictures (also PDFs and Office documents), a text file's excerpt: `previewState`, `previewExcerpt`, thumbnail / tile / preview URLs of a list item, their cacheable window | README "Previews of pictures"; `DriveNodeListItem::$previewExcerpt`, `DriveFileCard::$previewExcerpt`, `DriveHostUrlsService::applyPreviewUrlsToListItem()`, `DriveHostUrlsService::mintPreviewUrl()`, `DriveContentToken::$derivativeKind`, setting `content.previewUrlWindowSeconds` |
| Routes and the hooks of the host (names, labels, mounts, audience) | "Routes", "Hooks of the host"; `CloudDriveControllerTrait`, `DriveSpacesService`, `DriveActorNamesService` |
| Anchored spaces: labels, groups and nesting from the host's records, space offers (`DriveSpaceOffer`, `findSpaceOffers()`, `createOfferedSpace()`, access following a moved record), "Deleted <kind> · …", stored titles that follow renames, the rename route, backfill and orphan clean-up commands, a gone record's drives by scope key (`findSpacesByScopeKeys()`) | [references/anchored-spaces.md](references/anchored-spaces.md); README "Anchored spaces"; `Services/Anchors/`, `DriveSpaceAnchor` |
| Change feed and outbox, host tables, crons | "Change feed and outbox"; `DriveFeedConsumerService`, `DriveOutboxService` |
| Files of other sources: the source `drive`, imports | "Files of other sources"; `Services/Files/CloudDriveFileSourceService.php`, `DriveImportsService` |
| Lists (sort, families, uploader filter, origin filter, `…/uploaders`, counts per family `…/familyCounts`) and ZIP downloads | README "Routes"; items' `DriveNodeListItem::$origin` / `$currentVersionOrigin`, `DriveNodeListQuery::$origins` (`ORIGINS`); the browser upload route always records `UPLOAD` (`CloudDriveControllerTrait::findOriginOfPersonUpload()`, a host hook); `DriveNodesService::findNodeListPage()` / `findUploaderPage()` (a `DriveUploadersPage`: `DriveUploaders` of `DriveUploader`, `isTruncated`; a deleted account is `isDeletedAccount` under the host hook `buildDeletedUploaderLabel()`, after the named creators), the family rule `DriveFileFamily::findFamily()` (`TEXTUAL_FAMILIES`: between TEXT and CODE the extension decides), `CloudDriveControllerTrait::getDriveFamilyCounts()` (`DriveFamilyCounts` of `DriveFamilyCount`), `DriveArchivesService` (`DriveArchiveBlobEntries` of `DriveArchiveBlobEntry`, `DriveArchiveSkippedItems` of `DriveArchiveSkippedItem`), `DriveArchiveContentToken` |
| Copy to (`…/nodes/copy`, connected drives `…/items/copy`, our files into a connected drive `…/items/copyFromDrive`), copy names in the host's language | README "Routes" and "External drives"; `CloudDriveControllerTrait::copyDriveNodes()` (`DriveNodeCopyItems` of `DriveNodeCopyItem`, `DriveNodeCopySkips` of `DriveNodeCopySkip`), `ExternalDriveAdminService::copyItems()`, `DriveSpacesService::buildCopyNameTemplates()` (a `DriveCopyNameTemplates`) |
| Name searches with `*.<extension>` words | `DriveNameQuery::extractExtensions()` (a `DriveExtensionQuery`: `nameQuery`, `extensions`), used by `findFiles` in our spaces and in connected drives |
| Error answers: internals only for administrators; codes of a connected drive's reads | README "What the client is", "External drives"; `DriveServiceClient::applyAnswerAudience()`, `DriveCallContextsService::mayExposeServiceInternals()`, `ExternalDriveAdminService::runPlaceRead()` |
| Where a copy came from | [references/copy-origin.md](references/copy-origin.md); `DriveCopyOriginsService` |
| Connected drives as places (root kinds, bulk move / trash / copy, ZIP, read refusals by `reasonCode`), one search over our spaces, content search of our spaces (`passage`, `page`, `matchedBy`; ranked answer fields `rankClass`, highlights in UTF-16 units, `isBelowCut`, `belowCutCount`, `scope`; search release 2 of drive service 3.10+: recognised filters, did-you-mean and `correctedQuery`, `placeCounts`, facets, the unreadable split, translated hits; query translation by the host with ddd-ai, `DriveSearchQueryTranslationService`, setting `search.queryTranslation.model`, off while null; a new query is answered at once with `queryTranslationPending` and asks no model; only the screen's request with `translateQuery=true`, sent after `queryTranslationRestMilliseconds` (setting `search.queryTranslation.restMilliseconds`) when the typing rested on the query, starts the call after the response, the screen asks once more after 1.5 s; a query under `search.queryTranslation.minQueryLetters` letters is never translated; file-name-like queries are not translated; the screen keeps the service's order unless `search.rerankScreenContentHits`; rerank of content hits with ddd-ai, settings `search.rerankContentHits`, `search.rerankDeadlineMilliseconds`; the agent's `findFiles` searches the content too, `CloudDriveAgentDriveFileFinderService::applyContentMatches()`: spaces side by side and one rerank per call, weak hits left out by `search.agentMinRerankScore`, passage hits first, `meaningSkipped` named; `skippedStages` and `searchTimings` on the search answers; filter-only searches without words in every scope, `orderedBy` `MODIFIED`; the type filter `families` on every search route; raw meaning similarities `meaningSimilarity`, `bestMeaningSimilarity`, `meaningSimilarityAtRank5` for tuning) | [references/external-drives-and-search.md](references/external-drives-and-search.md); `CloudDriveExternalControllerTrait`, `ExternalDriveAdminService`, `ExternalDriveBlobsService`, `DriveSearchService` |
| Agent part (store, mounts, named mounts by the host hook `findNamedDriveSpaceMountOfCall()`, `findFiles`, one request for many spaces (`CloudDriveAgentDriveGroupedMountSearchLoaderService`), a slow drive service (the call's rest as `deadlineMilliseconds`, passages not loaded in time named, a timed-out search answered by name: `CloudDriveAgentDriveQuickAnsweringMountSearchLoaderService`, ddd-agents 2.26.1), provider and connection of connected mounts (`sources: ["google"]`), a connected drive's search ending at the deadline, the folder roots of one connection in one provider search (`ExternalDriveAgentDriveGroupedFileFinderService`, ddd-agents 2.26+), file changes, external mounts and their omission notes, Management skill) | [references/agent-part.md](references/agent-part.md); `Services/AI/` |
| Machine captions of pictures (on by default with a vision model, off switches, cron `app:clouddrive:captions:generate`, `DriveCaptionsService`), OCR hits (`isReadByOcr`), `meaningMatchText`, `unreadableFileCount`, the drawer's AI description (`aiDescription`, 2.22.0) | [references/external-drives-and-search.md](references/external-drives-and-search.md) › "Machine captions of pictures"; drawer: [references/web-screen-and-places.md](references/web-screen-and-places.md) |
| Files from the agent's browser | [references/browser-file-sink.md](references/browser-file-sink.md); `CloudDriveBrowserFileSinkService` |
| Files the agent's tools make (AI images), the `AgentFileSink` of ddd-agents | [references/agent-file-sink.md](references/agent-file-sink.md); `CloudDriveAgentFileSinkService`, `CloudDriveModule::AGENT_FILE_SINK_CLASS` |
| npm screen: places navigator (parents, roles, hidden spaces, area head and settings), overview, search over every place, the file search hook (`createCloudDriveFileSearchHook`, `FileManagerProps.search` of admin-ui, floor 0.22; each connected drive its own result set with admin-ui 0.24+), lists, ZIP, copy and bulk in the file adapters, reason texts, canvas head, the chat widgets `DriveFolder` and `DriveLocation` (tool-only; link rule: `adminLink` as a plain anchor, else and for a search the screen route with the folder's path, never `file`), registering only some parts (`kinds`, `widgets`, `storeOpener`, `fileSearchResults`; host registrations first and kept), ddd-agents' `FileSearchResults` widget registered with the canvases, a hit opened at its page / slide / line (`openAtLocation`, `cloudDriveFileCanvasReferenceAt()`), the card's fallback facts for old blocks (`loadFolderFacts`, else the first page through `api`) and its stylesheet (`styles.css`, `--clouddrive-folder-*` roles, `data-slot` API) | [references/web-screen-and-places.md](references/web-screen-and-places.md); `web/README.md` |
| Upload name question (`DriveUploadNameChecksService`: `DriveUploadNameChecks` of `DriveUploadNameCheck`), trash over every space (`DriveTrashOverviewService::compareEntries()`: `DriveTrashEntries` of `DriveTrashEntry` with a file's `origin`, `DriveTrashAreas` of `DriveTrashArea`, `canEmpty` from `DriveSpaceListItem::canEmptyTrash()`; `DriveServiceSettings::$trashAcrossSpacesEnabled`, else one call per space), version trash (`DriveFileVersion::$trashedAt`, `DriveTrashedVersions` of `DriveTrashedVersion`, `$versionTrashEnabled`, `DriveFileVersionListItem::$isTrashable`) | README "Routes"; [references/web-screen-and-places.md](references/web-screen-and-places.md); `CloudDriveControllerTrait` |
| npm exports one by one | [references/web-exports.md](references/web-exports.md) |
| Tests and the integration harness | "Tests"; `tests/Integration/Support/DriveServerTestCase.php` |
| Upgrade of a host from 0.9 | "Upgrade from 0.9 for a host" |

## Host duties (installation in short)

1. `composer require mgamadeus/ddd-clouddrive` (PHP 8.3, `ext-sodium`, mgamadeus/ddd 4.0). The drive service
   runs and knows the host (credential, host id, context public key).
2. **Environment** (secrets and platform values only, never read from config): `CLOUDDRIVE_SERVER_URL`,
   `CLOUDDRIVE_SERVER_API_KEY` (base64url, 43 characters), `CLOUDDRIVE_CONTEXT_KEY_ID` (`[A-Za-z0-9._-]{1,64}`),
   `CLOUDDRIVE_CONTEXT_PRIVATE_KEY` (Ed25519 seed, 32 bytes standard base64, 44 characters),
   `APP_SECURITY_JWT_SIGNING_KEY` (Core's JWT base key, at least 16 characters, a secret and never a public key, the
   same on every pod; the host's content URLs are purpose JWTs `clouddrive.content` / `clouddrive.external` /
   `clouddrive.archive` keyed from it; no `APP_SECRET` fallback). Optional: `CLOUDDRIVE_RUNNER_URL` (the sandbox
   runner's URL of the service, default the service URL; `DriveServiceClient::buildRunnerUrl()`),
   `CLOUDDRIVE_SERVER_CLIENT_CERT_FILE` / `CLOUDDRIVE_SERVER_CLIENT_KEY_FILE` (client certificate, `local_cert` /
   `local_pk`). **Settings** (`CloudDrive.settings`, never env): `service.hostId`, `service.extraHeaders` (headers for
   a gateway in front of the service; values never logged), `service.extraHeaderEnvironmentVariables` (header name →
   the env variable of a secret header value), `content.deliveryMode` (`stream` | `x-accel`),
   `content.accelInternalPrefix` (the service API calls the block `CloudDrive.content`). Names of 1.0.0, no old
   name is read beside them: `renames.json` (kind `envVar`) and `vendor/bin/ddd-renames` rewrite an application.
3. **Rights:** the default `DriveCallContextProviderService` (an administrator of every resource,
   `Account::isAdminWithAccessToAllResources()` — SUPERADMIN or ADMIN, not a tenant's own admin role: READ, WRITE,
   MANAGE everywhere; other accounts their own drive `agentDrive:account:<id>`; a host whose own admins carry another
   role overrides `isAdminAccount()`), or a same-path override proven by a subclass of
   `DriveCallContextProviderContractTestCase`. Emptying the trash without MANAGE: a grant with `canEmptyTrash`
   beside WRITE (`DriveScopeGrant::create($scopeKeys, [WRITE], canEmptyTrash: true)`, `RIGHT_EMPTY_TRASH`; README
   "Call contexts").
4. **Host tables** `DriveOutboxEntries`, `DriveFeedConsumerCursors` (+ the three `DriveExternal*` mirror tables with
   AgentConnections), schema diff; **two crons** every minute: `app:clouddrive:outbox:send`,
   `app:clouddrive:feed:consume` (or `--loopSeconds` workers; both refresh their lock per page / entry and release it on SIGTERM / SIGQUIT / SIGINT / SIGHUP
   after the current page / entry, `StopsOnShutdownSignalTrait`: a rollout hands over at once). No drive
   worker, transport or cron in the host. `app:clouddrive:feed:reset-cursor` is the operator's way out of a halt.
   The locks (`DriveOutboxSend::LOCK_KEY`, `DriveFeedConsume::LOCK_KEY_PREFIX` + consumer), the completion lock of an
   external upload and the cached root path / ancestors carry the active database scope of `mgamadeus/ddd`
   (`EntityManagerFactory::getActiveScopeCacheKeyPrefix()`, hashed; nothing without a scope): one sender and one
   consumer per tenant database, never a cache clear between tenants.
5. **Routes:** admin controller with `CloudDriveControllerTrait` (`#[Route('/common/cloudDrive')]`, access hook
   `throwForbiddenUnlessCloudDriveAccessAllowed()`, `getDriveAudience()` INTERNAL; a partner controller with SHARED);
   the public content controller with `CloudDriveContentControllerTrait` (`#[Route('/drive/content')]`, no
   authentication, `transfer.contentUrlPrefix`); with AgentConnections `CloudDriveExternalControllerTrait`
   (`#[Route('/common/cloudDrive/external')]`).
6. **x-accel only:** the internal nginx location described in the service API (docs/api.md of mgamadeus/ddd-clouddrive-server) and the server's operations sheet: it proxies
   to the service's `/drive-content/`, sets the credential, redacts the token in its log, and passes the call class
   copied in the rewrite phase: `set $drive_call_class $upstream_http_x_drive_call_class;` then
   `proxy_set_header X-Drive-Call-Class $drive_call_class;` (the one-line form sends nothing; troubleshooting row
   "thumbnails of a folder page answer 429").
7. **Personal folders:** `CloudDrive.settings.personalFolders` names the root folders with people's own data.
8. **Frontend** (npm `@mgamadeus/ddd-clouddrive`, same version; `@mgamadeus/ddd-admin-ui` 0.22, for `./canvas`
   `@mgamadeus/ddd-agents` 0.17 up to 2.x): `.` `createCloudDriveApi({ …, externalApiPrefix })`, `./screen` `CloudDriveScreen`,
   `./canvas` `registerCloudDriveCanvases()` (with ddd-agents' `FileSearchResults` widget; or only some parts: `kinds`, `widgets`, `storeOpener`, `fileSearchResults`, the `register…`
   functions one by one; the host's own registrations first, they are kept), `./styles.css` (the chat card's
   styles, no Tailwind), `./agents` `createCloudDriveCardsSource` (`buildCardOpenLink`, `texts`,
   `translate`, `useStoreDispatch`: else cards wait 10 s and fail where no store was bound) and `CLOUD_DRIVE_SIGNAL_SOURCES_THAT_OWE_NO_WORK` (register it in the chat app), `./pure` the request
   builders without React; routes under a path parameter: `createCloudDriveApi({ baseApi, apiPrefixOf })` and
   `forScope(scope)` ([references/web-screen-and-places.md](references/web-screen-and-places.md),
   [references/web-exports.md](references/web-exports.md)).
9. **With ddd-agents** (0.46.0 or newer since 0.18.0, Composer `conflict` `<0.46.0`; update both in one step):
   `'CloudDrive.Management' => [CloudDriveManagementMCPPackage::class, 'agent.files']` in
   `config/app/AI/skillPackages.php`; `app:agent:check-installation` reports `driveRenditions` (service status) and the
   mirror tables.

## A multi-tenant drive service

From clouddrive-server 3.0 one service can serve several hosts (tenants); the credential selects the tenant. No host
step, no new setting; single-tenant services 2.x keep working. The client handles 503 `TENANT_UNAVAILABLE`
(`DriveTenantUnavailableException`, never retried inside the call, outbox and feed wait), 403 `TRANSFER_CREDENTIAL`
(the host holds the broker's `TRANSFER` credential: `DriveServiceUnavailableException::REASON_TRANSFER_CREDENTIAL`,
503 without `Retry-After`, a configuration error), outcome-only scan verdicts
(`DriveBlob::findReadableStateReason()`) and queued rescans (`DriveBlob::findStateOfRescanAnswer()`); service tokens
(with the tenant claim `tn`) stay opaque. README "A multi-tenant drive service".

## Call contexts: SYSTEM vs USER

| Situation | Context |
|---|---|
| a request or tool call of a signed-in account | USER from the provider, audience of the mount, `onBehalfOfPrincipalKey` of the operator |
| inside `DriveCallContextsService::runAsSystem('<job>', fn)` | SYSTEM `system:<job>` |
| entity rights switched off (`deactivateEntityRightsRestrictions()`) | SYSTEM `system:host` |
| inside `runWithContext($context, fn)` | exactly that context (the innermost of nested calls wins) |

SYSTEM-only on the service: create or find a space by `spaceKey` (a space it creates gets the template's `quotaBytes`,
`maxFileSizeBytes` and `isAudienceWriteLocked` in the same call), set scope keys and limits, the feed, connected
drives, queries over all spaces, purge without trash, erase a space, the status. A USER call answers 403
`SYSTEM_ONLY`. A worker calls `DriveCallContextsService::reset()` between jobs.

## Rules that bite

- **Rights are the service's.** 404 = the context cannot read it, 403 = it reads but lacks WRITE, MANAGE or EMPTY_TRASH. A host
  grants through its provider (unrestricted rights, scope grants on scope keys) and the spaces' scope keys
  (`DriveSpacesService::replaceScopeKeys()`), never by checking rights in its own code around the client.
- **A partner stays a partner.** A SHARED audience the provider gives an account is never lifted to INTERNAL (no
  mount, `runAsSystem()`, rights switch, outbox entry or content token does it): the service applies a space's write
  lock to every call of that account.
- **Never build a SYSTEM context for a person's action.** SYSTEM ignores the space rights; send it only where 0.9
  switched the rights off or for a named job.
- **No URL or token of the service ever reaches a browser.** Downloads use the host's content URL and ask for a fresh
  delivery on every request; uploads stream through the host's routes. In `x-accel` mode the host answer sets no
  `Cache-Control`, `Referrer-Policy` or cookie (the service's headers arrive).
- **No drive tables in the host.** Drive entities bind `DriveRemoteRepo::TYPE`; a host table keeps `driveSpaceId` /
  `driveNodeId` without a foreign key, and learns of purges through the feed (`DriveNodeLifecycleListener`, idempotent).
- **A host change the service must learn of goes into the outbox** in the host's transaction
  (`DriveOutboxService::enqueue*()`), never as a call after the commit. Entries of one path keep their order.
- **Retries:** a direct call is retried on 429 / 408 (the service's web gateway), 502–504 and 409
  `OPERATION_IN_PROGRESS` only when it may be sent again (GET, HEAD, operation key, a PUT of a body in memory; never a
  streamed body; a refusal of the gateway itself — 429, 503 `GATEWAY_UNAVAILABLE`, `isGatewayRefusalAnswer()` — also on
  a POST without operation key, since nothing reached the service), honouring `Retry-After` up to 10 s (`DriveServiceClient::RETRYABLE_STATUS_CODES`). The outbox
  backs off on those, on 425 and on 401 (a credential fix ends it, for up to 24 h) and gives up at once on every other
  4xx (`DriveOutboxService::isPermanentClientErrorStatus()`: 400, 403, 404, 411, 413, 415, 422, …), reported to the
  issue log. From 1.0.4 a 410, 411, 415 or 422 no longer waits 24 h.
- **No listener failure is swallowed.** Transfer re-links run in one host transaction: a throw means no H4, the
  transfer stays PREPARED. Feed events and purge listeners run in savepoints; a failing event is retried and after 5
  attempts reported to the issue log and passed over.
- **No URL or query in an error** (exceptions, issue log, outbox `lastError`): token URLs hold the token there.
- **People read only released content.** A file waiting for its scan, refused by it, or in the trash has no content
  for anyone (download, preview, the file source, the agent).
- **A write never overwrites a newer version** it did not read: commits, the agent's save and the browser sink write
  with compare and swap; a conflict is a refused line or a kept conflict.

## The file source `drive` and imports

`CloudDriveFileSourceService` implements Core's file source (skill `ddd-files-specialist`): reference `drive/<nodeId>`,
facts and bytes under the reader's context, only the released current version, at most 200 ids per facts call.
`findAudienceOfPath(DriveSpace $driveSpace, string $path): string` by the first path segment: below a root folder of
`personalFolders` PERSONAL, in a shared space SHARED, else INTERNAL. Picture facts: `width`, `height`, `aiImageKind`
come from the node (`DriveNode::$imageWidth`, `$imageHeight`, `$aiImageKind`, measured by the service at the ingest;
list items carry `aiImageKind`) while its newest version is the released one (`isNewestVersionShown()`), so Core's pixel
cap refuses a huge picture before the read; null for files written before the service measured.

Ready pictures (Core's `ReadyImagePreviewFileSourceInterface`, ddd ≥ 4.6): `findReadyImagePreview($id, $previewVariant,
$maxEdgePixels)` answers the READY derivative (THUMBNAIL, TILE, PREVIEW: WebP rendered once by the service, metadata
stripped there) of the node's CURRENT released version, so a new version never shows the old picture; same read right
and release checks as the bytes. Read by `DriveContentStreamsService::readDerivativeContent($driveNode,
$driveFileVersionId, $derivativeKind, $maxBytes)`: E3 with `derivative` and the delivery, both call class `preview`;
null while pending or absent (404 at E3 or the delivery) and over `CloudDriveFileSourceService::READY_PREVIEW_MAX_BYTES`
(4 MB) — Core then renders from the original. `CloudDriveFileSourceService::READY_PREVIEW_CACHE_SECONDS` (30 days)
goes out as `cacheMaxAgeSeconds`; Core's file route caps it (one day by default) and sends an ETag of the bytes, so a
new version's derivative, other bytes, has another ETag. Core's admin file route
(`/{source}/{id}/content?variant=THUMBNAIL|TILE|PREVIEW`) thus serves the drive's derivatives.

`DriveImportsService::importFiles(FileReferences $fileReferences, DriveSpace $driveSpace, string $folderPath,
?DriveImportOptions $driveImportOptions = null): DriveImportResult`, 1–50 files (`MAX_FILES_PER_IMPORT`): write right
(403 for the call), path inside the space (400); facts under the caller's rights; the flow rule with the target
folder's audience (`requiresOwnerConsent` without `hasOwnerConsent` → `needsOwnerConsent`); bytes within
`maxImportBytes` (50 MB) and the space's largest file, a decoded picture (metadata stripped) by `maxImportSourcePixels`
(`getMaxImportSourcePixels()`, default 50 megapixels) from the facts before the read; metadata stripped when the rule says so
(`adaptNameAndTypeToBytes()`); then an upload into the service with the import fields (`DriveFileWriteFields`), origin
`IMPORT`, event `IMPORTED`, the service's scan inside the call for at most `scanWaitSeconds` (20). Same bytes =
`isUnchanged`. One refused file never stops the others. `findImportRefusals()` runs only the checks before the bytes;
`importFileContentOfOrigin()` takes bytes the caller holds.

| Case | Result |
|---|---|
| allowed, copied | `importedFiles` has the file (`drive/<nodeId>`), `refusedLines` empty |
| the flow rule refuses the file (a PERSONAL file into a shared space under Core's audience rule `decideFileFlowWithinItsAudience()`; Core's default allows it from ddd 3.55.0) | a refused line with the rule's reason |
| the rule asks for consent, no `hasOwnerConsent` | `needsOwnerConsent = true`, a refused line |
| the space is read-only for the caller | `ForbiddenException` for the whole call |
| the scan blocks the copy | a refused line ("copied to …, but the drive did not release its content") |

## Connected drives (with AgentConnections) — short

A released root of a drive connection is a space of kind `externalDrive` (`DriveSpace::EXTERNAL_SPACE_KIND`) in the
service under `external:<agentConnectionId>:<rootProviderItemId>`, reached only as SYSTEM after the host checked the
connection's reach (`ExternalDriveBlobsService`, the one seam). The host keeps binding, mirror and renditions
(`Repo\DB\External\`); a revoke deletes the mirror rows and puts the space's erase into the outbox. Unusable places
answer 403 `DriveExternalSpaceUnavailableException` with `reasonCode`. A place set to READ by the connection's owner
(ddd-agents 0.38.0) is read only for a person too: the file manager reports `level` READ and `isPlaceReadOnly`, hides
the writes and refuses them with 403 `PLACE_READ_ONLY` before any work (`ExternalDriveAdminService::requireLevelFor()`,
`ExternalDriveAdminService::findReadOnlyPlaceOfPerson()`; the place levels: skill `ddd-module-agents-tools-specialist`
› "The level of a place"). Details: [references/external-drives-and-search.md](references/external-drives-and-search.md).

## The agent part — short

- `CloudDriveAgentDriveStoreService` is the drive store behind `agent.files`; the own drive is the space
  `agentSpace:<agentSpaceId>` with the provider's own-drive scope key (`DriveSpaceMountResolverService`, created as
  SYSTEM on first use; library spaces mounted read-only). No link table and no rights extension any more.
- Evals: every case gets a scratch drive `evalScratch:<workspaceKey>` (`CloudDriveEvalWorkspaceParticipantService`,
  SYSTEM) with the scope keys of the agent space's own drive and the eval owner's own-drive key
  (`buildScratchSpaceScopeKeys()`), so the agent's tools reach it as the conversation's account. Further mounts are
  read-only there unless the case names them in `writableMounts` (ddd-agents ≥ 0.21.2, `isMountWritableInEvalCase()`).
  `trashDriveFiles` in an eval run trashes in the scratch drive only, never in another drive, writable or not
  (`CloudDriveManagementMCPPackage::isTrashAllowedInEvalRun()`; the eval harness's own calls excepted).
- `CloudDriveAgentDriveFileFinderService` answers `findFiles` (stem search in our spaces; system folders `work/`,
  `.agent/` only when `in` names a folder inside one; with a ddd-agents that has `AgentDriveFile::$rankClass` each hit
  also carries why it matched for the file search widget: `CloudDriveAgentDriveFileFinderService::applySearchRanking()`,
  `DriveNodeListPage::$belowCutCount`, `DriveNodeListPage::$scopeKind`; README › agent part), `CloudDriveAgentFileChangesService`
  records a call's file changes (and from them `isNodeMadeInConversationOfCall()`: `trashDriveFiles` trashes a FILE
  the conversation made without the consent step, never a folder, never in a read-only mount, always restorable;
  [references/agent-part.md](references/agent-part.md) "The skill `CloudDrive.Management`"), `CloudDriveAgentDriveSavePrecheckService` runs the import precheck,
  `CloudDriveStorageFactsProviderService` states the drive's places and their lifetimes for `describeStorage`, live from
  the service's settings (ddd-agents ≥ 0.45.0, gated by `CloudDriveModule::AGENT_STORAGE_FACTS_PROVIDER_CLASS`;
  [references/agent-part.md](references/agent-part.md) "Storage facts").
- Conversation workspace view (ddd-agents 0.46.0): the Management write tools report a `ToolCallOutcome` through
  `AgentToolCallProvenance::reportOutcome()` (`files.moved`, `files.renamed`, `files.described`, `files.trashed`,
  `files.restored`, `files.folderCreated`, `files.saved`; builders `CloudDriveManagementMCPPackage::buildNodesOutcome()`
  over `DriveChangedNodes` / `DriveChangedNode`, `buildCommitOutcome()`, `buildExternalItemOutcome()`);
  `CloudDriveAgentConversationFilesRecorderService` records a download's files as `DOWNLOADED`,
  `CloudDriveAgentConversationFileStatesProviderService` answers their scan states under the READER's rights (outside
  them: state only, no node, space or reason; `STATE_ONLY_SYSTEM_JOB`), both gated by
  `CloudDriveModule::AGENT_CONVERSATION_FILES_CLASS` ([references/agent-part.md](references/agent-part.md) "Files of a
  conversation").
- External spaces mount as `external/<space id>`, also for a call without an agent space (the space part is the seam
  `addSpaceMountsOfCall()`). The mode follows the effective FILES level of the place (ddd-agents 0.36.0): READ →
  read-only, WRITE_WITH_APPROVAL → consent, SEND_BY_RULE → writes; every write through the mount is one
  `runOutwardStep()` naming `itemId` / `parentFolderId`; an older ddd-agents keeps them read-only
  ([references/agent-part.md](references/agent-part.md) "External drives for the agent").
- A writable shared space is mounted `READ_WRITE` and outward-visible: ddd-agents decides the consent of its writes
  (`getEffectiveWriteMode()`, setting `AI.drives.outwardWritesNeedConsent`, ddd-agents 0.27.2; default and older
  ddd-agents: consent), the step's consequence line is its text key (`buildWriteConsentConsequenceLine()`).
- The gated file writes of one turn into one space share one owner card (ddd-agents 0.28.0 bundles): the write tools
  put the mount's `buildWriteBundleKey()` on their consent request (`applyWriteConsentBundleKey()`); each step keeps
  its own lines and runs as stored; `setDriveSpaceSettings` stays a card of its own; older ddd-agents: one card per
  step.
- An organize step shows the destination and the new name (`buildOrganizeConsentConsequenceLine()`); organize, trash
  and restore key by the resolved node (`buildNodeTargetKey()`: `<tool>|<space id>:<node id>`, organize plus its kind
  `|move`, `|rename`, `|metadata`), so a path and `drive/<id>` of one file are one target, a rename and a move two steps.
- Names: `rename` and a new folder's `name` meet the drive service's name rule before the write gate
  (`CloudDriveManagementMCPPackage::requireValidNewNodeName()`: control, text-direction, line-separator, tag and
  invisible characters of `DriveNode::UNSAFE_NAME_CHARACTERS_PATTERN`, a name of joiners only, then
  `findInvalidNameReason()`; the joiners U+200C / U+200D inside a name are allowed), so a refused name never reaches a
  card; stored names that hold such characters, and the joiners, are written as `<U+202E>` in every card line
  (`buildDisplaySafeConsentLine()`, `DriveNode::ESCAPED_NAME_CHARACTERS_PATTERN`). Connected drives (0.15.9): the
  agent's copy into one refuses new names by the same rule before its card (a missing target folder: the whole call,
  400 `DriveUnsafeNodeNameException`, `NAME_UNSAFE_CHARACTERS`; a file or empty folder: a refused line) and writes the
  card's names as `<U+202E>`; the person's new folder, rename, upload and copy refuse them too
  (`ExternalDriveAdminService::requireValidName()`, `requireNameWithoutUnsafeCharacters()`); the agent's paths of a
  connected drive show such names visibly (the mirror's filesystem name).
- Skill `CloudDrive.Management` (`CloudDriveManagementMCPPackage`, right `CloudDriveAccountRights::USE_DRIVE`).

Details: [references/agent-part.md](references/agent-part.md).

## Troubleshooting

| Symptom | Check / read |
|---|---|
| the file drawer shows no "Description (AI)" for a captioned picture | needs drive server 3.17.0 (`aiDescription` on the node read), this package 2.22.0 on both sides (Composer `DriveNodeGetResponseDto::$aiDescription`, npm `driveAiDescriptionViewOf()`) and `@mgamadeus/ddd-admin-ui` 0.25.0; a new version has no caption until `app:clouddrive:captions:generate` ran again ([references/web-screen-and-places.md](references/web-screen-and-places.md)) |
| the drawer's preview of a connected drive's Office file shows a static "This file is still being checked for malware. Try again in a moment." and never opens by itself | before 2.22.1 the rendition route (`GET …/external/items/{id}/rendition`) answered a running scan with 400 `SCAN_PENDING`; from 2.22.1 it answers `state` PENDING with `reasonCode` SCAN_PENDING and `retryAfterSeconds`, the npm adapter asks again (`requestExternalDriveRendition()`) and admin-ui 0.25.1 shows the spinner with "Being checked – the preview opens by itself" (`FilePreviewWaiting`); move the Composer and npm package together ([references/external-drives-and-search.md](references/external-drives-and-search.md) › Content while the scan runs) |
| the drawer's Download of a connected drive's file shows no spinner while the malware check runs | needs this npm package 2.22.0 and admin-ui 0.25.0 (`FileDownloadOptions.onWaiting`, `externalContentCheckAnnouncerWithWaiting()`); an older file manager shows the loading notice only; from 2.22.2 the notice comes only without `onWaiting` ([references/external-drives-and-search.md](references/external-drives-and-search.md)) |
| the preview of a connected drive's file opens at once although the drive's malware scan queues (or a host wants every view scanned) | a file of at most `connectedDriveViewing.skipMalwareScanUpToBytes` (100 MB, the size the provider scans) is shown without our scan while `connectedDriveViewing.skipMalwareScan` is true (default); the agent, the sandbox, ZIPs and copies still read scanned bytes. `skipMalwareScan` false brings the wait back for every view ([external-drives-and-search.md](references/external-drives-and-search.md) › Content while the scan runs) |
| the first open of a connected drive's file shows `"X.pdf" was not released by the intake (PENDING)`, the same open 25 s later works | before 2.20.2 the content route threw while the drive's queued malware scan ran and fetched the file again on every open; from 2.20.2 it answers `state` PENDING with `retryAfterSeconds`, keeps the rendition of the pending blob and the screen waits with "Being checked …" ([external-drives-and-search.md](references/external-drives-and-search.md) › Content while the scan runs); a blocked file answers `reasonCode` CONTENT_INFECTED, CONTENT_BLOCKED or CONTENT_SCAN_FAILED |
| the admin drive routes answer 503 with reason `SERVICE_NOT_CONFIGURED` (one WARNING line per process in the issues log) | this host's client configuration is missing (`CLOUDDRIVE_SERVER_URL`, `CLOUDDRIVE_SERVER_API_KEY`, `CLOUDDRIVE_CONTEXT_PRIVATE_KEY`, an extra header's variable): set it; a setup step, no issue. `DriveServiceUnavailableException` is a Core `ServiceUnavailableException` (503, `Retry-After` from a service's 429 / 503): catch it or `ServiceUnavailableException`, not `InternalErrorException`: README "Calling the drive service" |
| every drive call fails with `DriveServiceUnavailableException` reason `TRANSFER_CREDENTIAL` (service status 403) | `CLOUDDRIVE_SERVER_API_KEY` holds the credential of kind `TRANSFER` that the drive's operators made for the sandbox broker; give the host its own (`NORMAL`) credential of the tenant (outbox entries wait meanwhile, as on a 401): README "A multi-tenant drive service" |
| a drive call fails with `DriveTenantUnavailableException` (503 `TENANT_UNAVAILABLE`), the outbox stops after one entry, the feed cron fails naming it | a multi-tenant drive service (clouddrive-server 3.0) has this host's tenant out for a while (database unreachable, breaker open, secrets changing): nothing to fix in the host; not retried inside the call, the outbox and a feed worker wait (`Retry-After`) and go on by themselves. Not `SERVICE_NOT_CONFIGURED` (the host's own configuration). Persisting: the service's operators (tenant entry, secrets): README "A multi-tenant drive service" |
| a refused or blocked file names no finding, only "malware found by the scan" / `SCAN_INFECTED`; `scanDetail` empty | intended with a multi-tenant drive service: the outcome only, the finding stays in the platform's log; read `DriveBlob::findReadableStateReason()`, never parse the reason text |
| `rescanDriveFileVersion` says the scan was queued, not its result | a multi-tenant drive service scans in its queue (`DriveBlob::findStateOfRescanAnswer()`: PENDING); the version is released or blocked when the job ran |
| a drive call fails with `SERVICE_NOT_CONFIGURED` naming a variable | that env variable is unset or empty (an empty value counts as not set), still under its name before 1.0.0, or only in `config/app/CloudDrive/settings.php` (`url`, `credential`, `contextSigningKey`, … are no longer read there); a named `service.extraHeaderEnvironmentVariables` variable without a value fails the same way |
| every drive call 401 | credential or context key: `CLOUDDRIVE_SERVER_API_KEY`, `service.hostId` equal to the credential's host, `CLOUDDRIVE_CONTEXT_KEY_ID` registered at the service, the seed's format; reasons `CONTEXT_*` / `CREDENTIAL_*`: server skill |
| a space or file is invisible (404) | the context: the provider's grants vs the space's scope keys; the audience (SHARED) |
| an admin sees only its own drive (from 0.12.2) | the default provider opens every drive only to `Account::isAdminWithAccessToAllResources()` (SUPERADMIN, ADMIN); a tenant's own admin role (an agency's, a partner's) gets its own drive. A host whose administrators carry another role overrides `isAdminAccount()` at the same path |
| an eval case's `listFiles` answers "Drive space … not found" / `findFiles` finds nothing (eval owner without unrestricted rights) | the scratch drive's scope keys vs the owner's grants: since 0.12.3 it gets the own drive's keys and the owner's own-drive key (`CloudDriveEvalWorkspaceParticipantService::buildScratchSpaceScopeKeys()`); a host with other grants overrides it or `buildOwnDriveScopeKeys()`: [agent-part.md](references/agent-part.md) |
| `findFiles` with words takes tens of seconds over several mounts | before 2.5.0 every mount searched and reranked on its own, the rerank without a deadline; from 2.5.0 one side-by-side search and one rerank per call, the rerank within `search.rerankDeadlineMilliseconds`: [external-drives-and-search.md](references/external-drives-and-search.md) |
| `findFiles` over our spaces is slow although the drive service answers in 1–2 s, or where its time goes | the stages of each place (`plan`, `search` or `prefetch`, `rerank`, `jointRerank`, `retry`, `nodeReads`, `files`) in `DriveNodeListPage::$searchTimings`, with ddd-agents 2.27.1 in the call's `searchTimings` as `search-place<n>-<stage>` (logged with `AI.drives.findFiles.logTimings`); from 2.22.2 the paths of the hits are read side by side (`DriveNodesService::prefetchNodeDetails()`), and the widget's "Search again" / next page of a place skips the model rerank (`AgentDriveFindRequest::$isReadByPersonOnly`); the next page of our drive is one request (`DriveCrossSpaceContinuation`), refused searches go again side by side, the spaces are read side by side (`DriveSpacesService::prefetchSpaces()`): [external-drives-and-search.md](references/external-drives-and-search.md), [agent-part.md](references/agent-part.md) |
| `findFiles` over our spaces answers "not searched in time" with 0 hits while the drive service is slow (its log shows long `content-passages`) | before 2.21.1 the search waited for every passage of the page; from 2.21.1 it sends the call's rest as `deadlineMilliseconds` (drive server 3.16.1 answers in time, hits without their passage named "content passages not loaded in time"), and with ddd-agents 2.26.1 a search still past the deadline is answered by name only (NAMES_ONLY, one attempt within 2 s): [agent-part.md](references/agent-part.md) › "A slow drive service" |
| `findFiles` answers "nothing found (N weak hits left out)" (with ddd-agents 2.25.2+ "searched, nothing found (…)", a searched place; before, a refused one) | the rerank judged every content hit of the page below `search.agentMinRerankScore` (name hits and hits without a rerank score are never left out): intended; 0 keeps every hit: [external-drives-and-search.md](references/external-drives-and-search.md) |
| a short query ("auge") finds no translated hits although `search.queryTranslation.model` is set; the AI usage log shows translation calls that never pay off | before 2.11.0 the model call was cut at `deadlineMilliseconds` (300 ms) and no model answered within it, so nothing was translated or cached; from 2.11.0 the first search answers `queryTranslationPending` and the call runs after the response with `modelTimeoutMilliseconds` (8000): the second search (the screen asks after 1.5 s) has the translated hits. From 2.18.0 the screen's call starts only on the request with `translateQuery=true` after the rest time (next row). A host that raised `deadlineMilliseconds` as a workaround may set it back. Not translated on purpose: file-name-like queries (`report_2024`, `notes.md`, two or more hyphens). A failed answer is not retried for `failureCacheTtlSeconds`: [external-drives-and-search.md](references/external-drives-and-search.md) › Query translation by the host |
| every new query stays `queryTranslationPending`, the AI usage log shows no translation call and each search waits `deadlineMilliseconds` (2.11.0) | the in-flight check read the cache's miss (`false`) as a call made by another request, so the model was never asked; fixed in 2.11.1: update. A host override of the cache seams answers a miss like the cache: [external-drives-and-search.md](references/external-drives-and-search.md) › Query translation by the host |
| a real word is searched as a similar word ("zahn" as "zahl") although its translation would find files, or a misspelt query shows the translated hits of a correction it did not ask for | before 2.12.0 the first search corrected before the translation was known, and the correction's (or a `didYouMean`'s) translation was cached under the typed query. From 2.12.0 a request with a pending translation goes without `autoCorrect` (`didYouMean` only), only an applied `correctedQuery` is translated, under its own key, and the cache key version (`CACHE_VERSION` v2) drops older answers: update. Translation on, `literalQuery` off: [external-drives-and-search.md](references/external-drives-and-search.md) › Query translation by the host |
| a screen search is slow and it is unclear where the time goes | from 2.12.0 a search of `DriveSearchService::SLOW_SCREEN_SEARCH_MILLISECONDS` (1000) or more logs `[CloudDrive] screen search … took … ms: translate=… service=… rank=… hostSteps=…`; `service` is the drive service (its `Server-Timing` header and log): [external-drives-and-search.md](references/external-drives-and-search.md) › "Slow searches" |
| a misspelt query ("lernkartne") shows translated hits but stays uncorrected, or a filter word ("Bild") is searched as a translation ("image") | before 2.13.0 the translation prompt also gave the query's own correct spelling, searched as a translation. From 2.13.0 the prompt asks for the other languages only (an app's prompt override takes the new rule); drive service 3.13.0 searches a translated term within two edits as `correctedQuery` and drops filter words from the translations: [external-drives-and-search.md](references/external-drives-and-search.md) › Query translation by the host |
| a search with a filter and no words answers 400 Property "query" is missing (one space, a folder, a connected drive), or an empty search answers 400 "A search needs words or a filter: …" | before 2.13.1 `query` was required on the per-space search routes; from 2.13.1 it is optional with at least one filter (`DriveSearchGetRequestDto::requireWordsOrFilter()`; the answer is every match, newest change first, `orderedBy` `MODIFIED` from drive service 3.13.1). No words and no filter stays a 400 on purpose (`DriveSearchRequest::WORDS_OR_FILTER_REQUIRED_MESSAGE`): [external-drives-and-search.md](references/external-drives-and-search.md) › "One request shape for every search" |
| `GET /search` (all areas) with `families=PDF` and no words answers 400 "A search needs words or a filter", or ignores the type filter; a connected drive answers `families` in `unsupportedFilters` | before 2.14.0 only the space route took `families`; from 2.14.0 every search route does (`DriveSearchRequest::$families`, `family` adds one, an unknown family answers 400 naming it; across spaces the drive service applies it from 3.15.0). A connected drive applies only the families that are kinds (PDF, DOCUMENT, SPREADSHEET, PRESENTATION, IMAGE, TEXT); CODE, VIDEO, AUDIO, ARCHIVE, VECTOR, OTHER come back in `unsupportedFilters` on purpose: [external-drives-and-search.md](references/external-drives-and-search.md) |
| `meaningSimilarity`, `bestMeaningSimilarity` or `meaningSimilarityAtRank5` is always null | a drive service before 3.15.0, a search without meaning (no words, `inContent` off, meaning skipped) or a hit meaning did not find; `searchScore` is the fused rank score, not a similarity: [external-drives-and-search.md](references/external-drives-and-search.md) |
| a search answer lacks some parts (no meaning hits, no facets or place counts) or its stage times are needed | read `skippedStages` (`DriveSearchResult::$skippedStages`: `MEANING`, `FURTHER_MATCHES`, `MEANING_SENTENCES`, `PLACE_COUNTS`, `FACETS`; `CONTENT` with `meaningSkippedReason` `INDEX_UNAVAILABLE` = the content index did not answer, names only, drive service 3.15.2) and `searchTimings` (`Server-Timing` form, host stages then `service-…`) on the answer, from 2.13.0 with drive service 3.13.0: [external-drives-and-search.md](references/external-drives-and-search.md) › "Slow searches" |
| a file found right after its upload ranks low by meaning | its passages still wait for their meaning vectors (a backlog): the answer's `meaningPendingFileCount` and the hit's `isMeaningPending` say so (from 2.16.0 with drive service 3.15.2; null from older services); a screen may say "N files are still being read": [external-drives-and-search.md](references/external-drives-and-search.md) |
| a file uploaded a minute ago is not found at all (not even low in the list) | its index work is still owed: the answer's `contentIndexPendingFileCount` counts the files of the searched places still waiting (words or meaning), `contentWordsPendingFileCount` those whose words are not indexed yet, so it is told also when the file is not among the hits (from 2.17.0 with drive service 3.15.3; null from older services); a screen may say "N files are still being indexed": [external-drives-and-search.md](references/external-drives-and-search.md) |
| fresh uploads wait long for their content index while a caption backfill runs | every written caption queues its files at the drive service's CHANGE priority (the uploads' lane); run `app:clouddrive:captions:generate` backfills off-hours or at `--concurrency` 1–2. Compare two models on the full text with `--output=json`: [external-drives-and-search.md](references/external-drives-and-search.md) › Machine captions of pictures (host side) |
| after the 2.18.0 update typing in the drive screen starts no translation call at all; or "au", "aug" no longer reach the model; or a one- or two-letter query (also the agent's) is no longer translated | intended from 2.18.0: the screen's searches ask the model only for a query the typing rested on. The first request of a new query answers `queryTranslationPending` with `queryTranslationRestMilliseconds` and sends nothing; the screen (web package 2.18.0) asks again with `translateQuery=true` when the query is unchanged after that rest time. An older web screen never sends the flag, so typing triggers no model call: update the npm package with the Composer package. A known translation applies at once. Fewer letters than `search.queryTranslation.minQueryLetters` (3; digits and signs not counted) are translated by no caller; 0 restores the old behaviour. `DriveSearchQueryTranslationService::translateQuery()` keeps its signature; the screen's decision is in the protected `DriveSearchQueryTranslationService::translateQueryWithModelCallDecision()`: [external-drives-and-search.md](references/external-drives-and-search.md) › Query translation by the host |
| the query translation on a reasoning model (e.g. GPT-6 Luna) is slow or costly, the screen waits long for translated hits | set `search.queryTranslation.reasoningEffort` (from 2.19.0; `none` … `xhigh`, null = the model's default) in the host's `config/app/CloudDrive/settings.php`, e.g. `none`; read only with `mgamadeus/ddd-ai` 4.6.0 or later (before, the model's default applies), an unknown value is logged once and ignored: [external-drives-and-search.md](references/external-drives-and-search.md) › Query translation by the host |
| one query is translated twice (two model calls in the AI usage log) | the in-flight mark lives in the cache: the host's web workers must share it (APCu per pod or Redis), else another worker does not see it: [external-drives-and-search.md](references/external-drives-and-search.md) › Query translation by the host |
| a tool refuses `drivespaces/<place>/1310` with "A file known by its number is `drive/1310`" | the path names no file; the model meant the file by number: `drive/1310`. Never resolved automatically: [agent-part.md](references/agent-part.md) |
| `findFiles` with `in` = an attached folder (`drive/<id>`) answers "no folder of this drive" or finds nothing, while `listFiles` lists it | before 0.14.2 the reference was searched in the own drive; from 0.14.2 it is searched in the mount of the folder's space (`findNodeOfReference()`, `requireMountOfNodeOfCall()`); "not in a mounted drive" = the folder's space is no mount of the call: [agent-part.md](references/agent-part.md) |
| an eval case's copy or save into a host space fails as read-only | further mounts are read-only during a case; name them in the case's `writableMounts` (mount name or space key, `*`; ddd-agents ≥ 0.21.2); a library mount or a write-locked space stays read-only: [agent-part.md](references/agent-part.md) |
| an eval case's `trashDriveFiles` answers "… is not in the scratch drive of this evaluation … Nothing was trashed." | intended after 1.0.1: in an eval run the agent trashes in the case's scratch drive only, also a `writableMounts` mount or a connected drive refuses; the eval harness's own steps keep the mount's rules: [agent-part.md](references/agent-part.md) "Eval scratch drives" |
| the agent will not rename or move a file that waits for its scan | neither the client nor the drive service refuses it: the move changes the node only, the scan decides the same version afterwards. A refusal seen elsewhere comes from another layer (a lock of the node by a transfer: 409 `NODE_LOCKED_BY_TRANSFER`); the tool and the agent skill say a pending file is organized like any other: [agent-part.md](references/agent-part.md) |
| 403 on a write | the right is missing (WRITE / MANAGE) or the space is write-locked for SHARED |
| a write into a shared space still asks the owner although `AI.drives.outwardWritesNeedConsent` is false | clouddrive before 0.15.5 mounted shared spaces as explicit `WRITE_WITH_CONSENT`; ddd-agents before 0.27.2 has no setting; a host that grants `WRITE_WITH_CONSENT` itself keeps it; a reference mount of `findMountsOfReference()` is not decided by the registry (consent) |
| a writer may not empty the trash or purge (403, no "Empty") | emptying needs MANAGE, or WRITE with the grant `canEmptyTrash` from the host's provider (and clouddrive-server 0.4.0) |
| 403 `SYSTEM_ONLY` | a SYSTEM route called in USER mode: wrap it in `runAsSystem()` where the host decides |
| content URLs fail with an error naming `APP_SECURITY_JWT_SIGNING_KEY` | Core's JWT base key is missing, shorter than 16 characters or a public key / certificate (a host that only verifies RS256 logins); set a secret (no `APP_SECRET` fallback) |
| the content URL answers 403 `TOKEN_INVALID` for every file | `APP_SECURITY_JWT_SIGNING_KEY` differs between the pods that mint and serve it, or the URL was minted before 0.14.0 (old token format) |
| an `x-accel` download arrives as `image/png; charset=UTF-8` | the host's answer lost `Content-Type: application/octet-stream` (`DriveContentStreamsService::ACCEL_CONTENT_TYPE`, e.g. in an override of `createDeliveryResponse()`); nginx keeps the charset of the kernel's `text/html` default |
| a download works but seeking a video fails | `x-accel`: the nginx location does not pass `Range`; `stream`: buffering on the content route |
| 401 at the service in `x-accel` mode | the nginx location does not set `Authorization` from `CLOUDDRIVE_SERVER_API_KEY` |
| two `Cache-Control` lines in the browser | the host's `X-Accel-Redirect` answer carries its own header |
| a file has no content / stays in its scan / is BLOCKED | the service's scan: server skill, [scan pointer](references/scan-and-malware-scanners.md) |
| the agent reads a file as `pending scan` for good and keeps waiting, though the scan blocked or quarantined it | clouddrive before 0.17.4 or ddd-agents before 0.40.0 (no `AgentDriveFile::STATE_*`): every unreleased newest version is `pending scan`; from 0.17.4 a blob BLOCKED by type policy or scan limit is `blocked`, a malware finding `quarantined` ("… by the scan, will not be available"); a scan-state lookup that failed keeps `pending scan` and logs "[CloudDrive] the scan states of unreleased versions were not read": [agent-part.md](references/agent-part.md) |
| renditions answer FAILED | the service's rendition worker; `driveRenditions` of `app:agent:check-installation` |
| after a rollout the feed or outbox says "runs elsewhere; nothing done" for minutes | the old pod was killed without SIGTERM (SIGKILL, OOM): its lock expires after `LOCK_SECONDS` (feed 300 s, outbox 120 s). Since 0.15.3 a SIGTERM / SIGQUIT / SIGINT / SIGHUP releases it after the current page / entry; without pcntl in the image, with a shell in front of PHP that does not forward the signal (the PHP images stop with SIGQUIT, handled since 0.15.4), or with a grace period (`terminationGracePeriodSeconds`) shorter than one page / entry, the TTL still applies |
| the feed or outbox ends with failure "cannot hold locks" | Core 3.61+ `canHoldLocks()` is false in the CLI: configure the `redis` cache group (or `apc.enable_cli=1` on a single host) |
| purged files stay linked in the host | `app:clouddrive:feed:consume` not running; `DriveNodeLifecycleListener` registered? A listener failing 5 times: issue log ("passed over") |
| the feed consumer ends with failure (a cron) or its worker waits, "halted (CURSOR_FROM_OTHER_EPOCH)" | the service's epoch `<system identifier>.<timeline>.<restore generation>` changed (a restore in place with its command app:drive:feed:new-epoch, a failover, a point-in-time recovery, another cluster, an import): README › Restore drill, then `app:clouddrive:feed:reset-cursor --consumer=host --to-start`; a worker reads on within `--haltedSleepSeconds` (`DriveFeedConsume::DEFAULT_HALTED_SLEEP_SECONDS`, 60), no restart |
| an import or copy into a drive ends with 400 "Request contains invalid data: importSourceName: The value you selected is not a valid choice." (or `importProvider`) | the drive service runs a client older than 0.10.1, which checked the import origin against its own file sources; update the service. Since 0.10.1 the origin is checked by its form (`DriveFileVersion::IMPORT_NAME_PATTERN`) and every 400 names its refused fields (`DriveServiceClient::summarizeValidationErrors()`, at most `MAX_VALIDATION_ERRORS_IN_MESSAGE`): [copy-origin.md](references/copy-origin.md) |
| `DriveServiceProtocolException` `ROUTE_NOT_FOUND` / `METHOD_NOT_ALLOWED` | host and service of different releases (compare `serviceRelease`, `X-App-Release`) or a wrong `CLOUDDRIVE_SERVER_URL`; not a missing node |
| 409 `FOLDER_TRASHED` / `BLOB_PURGED` / `NODE_LOCKED_BY_TRANSFER` / `UPLOAD_COMPLETED` | `DriveServiceConflictException::REASON_*`: target folder in the trash; reserve the upload again; wait for the transfer's finalize; the upload was already completed (read the blob, do not PUT again) |
| the feed stays at one cursor and throws each run | an event fails (`failingEventCursor`, `failedAttempts` on the cursor row); after 5 attempts it is passed over. A busy drive counts no attempt; the command warns ("busy right now") and a worker waits (`DriveFeedConsume::computeBusyServicePauseSeconds()`) |
| staged uploads or restore URLs carry the service base path twice / the runner cannot reach them | `runnerBaseUrl` (`CLOUDDRIVE_RUNNER_URL`); URLs sent back resolve through `resolveServicePath()` |
| a gateway in front of the service answers 401/403 | `service.extraHeaders` / `service.extraHeaderEnvironmentVariables` or the client certificate (`CLOUDDRIVE_SERVER_CLIENT_CERT_FILE`/`_KEY_FILE`) |
| a connected drive stays after a revoke / host events missing | `app:clouddrive:outbox:send` not running; given-up entries are in the issue log |
| too many drive calls per agent step, or which routes a turn used | `app:agent:inspect <id> --no-transcript --outbound-calls` (a ddd-agents version with the outbound call counts port: the `turnEnd` payload `outboundCalls.clouddrive`, from `CloudDriveOutboundCallCountsProviderService`); in code `DriveServiceClient::findCallCountsOfProcess()` (`DriveRouteCallCounts`, `DriveRouteCallCount`: sent attempts and memo hits per route since the process started). Repeated reads of one caller are answered by the client's read memo (`service.readMemoEnabled`, `service.readMemoSecondsByRoute`, defaults `DriveServiceClient::DEFAULT_READ_MEMO_SECONDS_BY_ROUTE`; keyed by tenant, scope and call-context claims; emptied by every write, `DriveServiceClient::forgetReadMemo()`, a new job and a scope switch; a missing space key of `DriveServiceClient::READ_MEMO_NOT_FOUND_ROUTES` is kept too; the seconds of a route: `DriveServiceClient::findReadMemoSeconds()`; writes are every method but GET and HEAD except the query POSTs of `DriveServiceClient::READ_ONLY_POST_ROUTES`; working copies are never kept (`DriveServiceClient::NEVER_MEMOIZED_ROUTE_PREFIXES`; the sandbox runner changes them directly), and their find-or-create (`DriveServiceClient::WORKING_COPY_ENSURE_ROUTE`) empties the memo when it answers a working copy the process has not seen (at most `DriveServiceClient::MAX_SEEN_WORKING_COPIES` remembered); a kept space-key 404 is a fact, every hit throws a fresh exception; `kernel.reset` empties it too; one entry is a `DriveServiceReadMemoEntry`, at most `DriveServiceClient::MAX_READ_MEMO_ENTRIES`). The provider registers only beside ddd-agents' port (`CloudDriveModule::AGENT_OUTBOUND_CALL_COUNTS_PROVIDER_CLASS`). Rights effect: a grant revoked by another process can still answer from the memo for up to 3 s (nodes, paths) or 10 s (spaces, keys), for the same principal, audience and grants only; a revoke through this process empties it at once; a write of another process does not. Beside ddd-agents 2.19.0 the memo is emptied at every step start and after each fork join (`CloudDriveProcessReadCachesInvalidatorService`, registered only beside the port: `CloudDriveModule::AGENT_PROCESS_READ_CACHES_INVALIDATOR_CLASS`), so a parallel tool call's write in a child process is read fresh; with 2.18.x it can stay stale for 3 s (set `readMemoEnabled` false there). Strict mode: `service.readMemoEnabled` `false`. A worker that switches database scopes gets every drive cache emptied (`ScopeBoundServiceStateInterface`; classified in `config/process-state-classification.php`, enforced by `tests/ProcessStateInventoryTest.php`). A path to a node id without the node: `DriveNodesService::findNodeIdByPath()` (C6 only). The per-step count of a typical step: `tests/Unit/Agents/AgentStepDriveCallsTest.php` (`DRIVE_STEP_REPORT=1`) |
| calls fail with "The drive's request budget for this minute is used up" (`DriveServiceUnavailableException::REASON_REQUEST_RATE_EXCEEDED`) | the tenant's `requestsPerMinute` of the service's pod is gone (server 3.4+: 429 with `X-Drive-Refusal: rate`, `DriveServiceClient::REFUSAL_REQUEST_RATE`, told apart from `DriveServiceClient::REFUSAL_NO_SLOT` by `DriveServiceClient::isRequestRateAnswer()`). A retry within the minute is refused again: the client waits once only when the minute ends within its wait budget, else it refuses with the seconds until the next minute (`DriveServiceUnavailableException::isRequestRateRefusal()`). Find the loop: one process's calls are capped by `service.requestBudgetPerMinute` (600; `DriveServiceClient::DEFAULT_REQUEST_BUDGET_PER_MINUTE`), whose refusal `DriveServiceUnavailableException::REASON_REQUEST_BUDGET_EXCEEDED` names the routes (`DriveServiceClient::buildRouteTemplate()`, `DriveServiceClient::MAX_ROUTES_IN_BUDGET_MESSAGE`); an operation caps itself with `DriveServiceClient::runWithRequestCeiling()` (`DriveRequestCeiling`), the process's count: `DriveServiceClient::countRequestsOfCurrentMinute()`, counted by `DriveServiceClient::countRequestAgainstBudget()`. Restores of many blobs: `DriveContentGrantsService::createWorkspaceRestoreGrants()` (I14B, one call per `DriveContentGrantsService::MAX_RESTORE_GRANTS_PER_CALL`, `DriveRestoreGrants::findByDriveBlobId()`; an older server: one I14 call per blob) |
| calls fail with `DriveServiceUnavailableException` 429 or 408 ("The drive is busy right now …") | the service's web gateway refused them: over the caller's limit or no free slot (429; server 3.4+ adds `X-Drive-Refusal: slots`, a used-up minute is the row above), a body slower than 64 KiB/s (408). Reads, calls with an operation key, PUTs of a string or seekable stream and (for a refusal of the gateway: 429, 503 `GATEWAY_UNAVAILABLE`) every call with a body in memory were already retried (`service.maxAttempts`) and a busy service waited for (`service.transientRefusalWaitSeconds` 20 in workers, `transientRefusalWaitSecondsInWebRequest` 2 in web requests); a 408 or 5xx of a POST without operation key and an iterable upload are not. The refusal carries a retry hint (`DriveServiceUnavailableException::isTransientRefusal()`). Lower the parallelism (`agentFileSink.maxConcurrentWrites`, ddd-agents' `AI.concurrency.maxConcurrentToolRuns`), or raise the service's slots / pods; with server 3.3.0+ interactive and background calls (`X-Drive-Call-Class`) each keep a reserve |
| the children list (or search, trash, cards) is slow with many files, the service answers fast | the host's call context provider: a list resolves who its URLs are for once (`DriveHostUrlsService::buildContentTokenPrincipals()`, 3 builds of `DriveCallContextProvider::buildCallContext()`) plus the call's own; a subclass that loops `mintContentUrl()` / `applyToListItem()` per item, or overrides `buildContentToken()` (lists then keep building each token through it), pays 3 builds per URL — use `applyToListItems()` / `applyToFileCards()` and override `buildContentTokenWithPrincipals()` instead. Time the provider (roles, grants) and the names (`DriveActorNamesService`, one batch per list) |
| thumbnails of the chat folder card stay empty or show the file type during a wave of the agent's pictures (the host's thumbnail route answers 503) | the drive had no free slot; the card tries each thumbnail again after 2, 5 and 10 s ([web-screen-and-places.md](references/web-screen-and-places.md)). Web requests wait only `transientRefusalWaitSecondsInWebRequest` (2 s); with server 3.3.0+ the `interactive` class keeps its reserve against the agent's background writes; lower `agentFileSink.maxConcurrentWrites` or add slots / pods |
| thumbnails of a folder page answer 429 `slots` in x-accel mode while the service's preview lane is free | the host's nginx forwards no `X-Drive-Call-Class`: the one-line `proxy_set_header X-Drive-Call-Class $upstream_http_x_drive_call_class;` sends nothing. Copy it first in the internal location: `set $drive_call_class $upstream_http_x_drive_call_class;` then `proxy_set_header X-Drive-Call-Class $drive_call_class;` (README). A drive service from 3.15.0 names the lane in the delivery path (`/drive-content/deliveries/preview`, kept by the X-Accel-Redirect), so the header is only the fallback; previews are `DriveContentStreamsService::findCallClassOfToken()` and `DriveContentStreamsService::findCallClassOfExternalToken()` |
| `app:clouddrive:feed:consume` logs CRITICAL / "drive is busy" | before 2.2.0 a busy service was an uncaught exception; now a warning: a single run fails and says so, a worker waits (`DriveFeedConsume::computeBusyServicePauseSeconds()`, `DriveFeedConsume::MIN_BUSY_SERVICE_SLEEP_SECONDS`..`DriveFeedConsume::MAX_BUSY_SERVICE_SLEEP_SECONDS`); a busy drive counts no attempt and never dead-letters an event. A lasting CRITICAL is another error: read it |
| outbox entries given up at once with 411, 415 or 422 | a 4xx no retry changes: a request the gateway or the service refuses (411 chunked, 415 form body); fix it, then enqueue again. A 401 (credential, context key) is backed off for up to 24 h, then given up |
| the agent's write into a connected drive answers "read-only" (or a file line says `external, read-only`) | the mount follows the FILES level of its place: ddd-agents before 0.36.0 or its `filesLevel` column missing (`ExternalDriveAgentStoreService::arePlaceFilesLevelsAvailable()` false) keeps every connected drive read-only; else the place or the connection reads only (the drives drawer's "Files here"). A person's own writes in the screen follow the connection's level, lowered only by a place set to READ (ddd-agents 0.38.0, row `PLACE_READ_ONLY` below): [agent-part.md](references/agent-part.md) |
| a connected drive answers 403 with `reasonCode` | [external-drives-and-search.md](references/external-drives-and-search.md) |
| a write into a connected drive answers 403 `PLACE_READ_ONLY`, the screen shows the place read only although the connection allows writes | the owner set the place (or a place above or around the folder) to READ: intended from ddd-agents 0.38.0, for the owner too; change the level of the place in the connection's drive settings. With ddd-agents before 0.38.0 the screen offers the write and ddd-agents does not refuse it: [external-drives-and-search.md](references/external-drives-and-search.md) |
| partners still see a moved record's space | the host's save does not call `DriveSpaceTitlesService::alignAccessOfAnchor()` for the column that moves the record (the asynchronous title refresh aligns only later), or `findScopeKeysOfAnchoredSpace()` answers null |
| the host's build fails with `"FolderUser" is not exported by lucide-react` | the host's `lucide-react` is older than 1.57.0, the peer floor of `@mgamadeus/ddd-clouddrive` from 0.12.5 (`web/README.md`); raise it within `<2` |
| `findSpacesByScopeKeys()` answers 400 "Name driveSpaceIds, spaceKeys or spaceKind." | the drive service is older than 0.3.2 (B4 / K5 without `scopeKeys`); update the service: [anchored-spaces.md](references/anchored-spaces.md) |
| saving a renamed record throws `ServiceNotFoundException` for `MessageBusInterface` (the record is stored) | clouddrive 0.12.0 fetched the private alias; from 0.12.1 the title refresh is dispatched on `messenger.default_bus` (`DriveSpaceTitlesService::MESSAGE_BUS_SERVICE_ID`, seam `getMessageBus()`); a public alias added as a workaround can go. A status change that sends a refresh: compare with `buildComparableLabelColumns()` (JSON by content): [anchored-spaces.md](references/anchored-spaces.md) |
| an offered space never opens (404) | the host's `createOfferedSpace()` throws, or the key is not in `findSpaceOffers()` for that audience (and `findSpaceOfferOfKey()` answers null) |
| a drive picture's facts have no `width` / `height` / `aiImageKind`, the pixel cap does not refuse before the read | the file was written before the service measured pictures (no backfill), a newer version waits for its scan, or the drive service is older than clouddrive-server 0.4.0 |
| files in a customer folder are copied freely | `personalFolders` is not set for that root folder |
| `work/` scratch or `.agent/` files turn up in a search or `findFiles` | below drive service 0.5.0: the folder lacked `isSystem` (its maintenance marks it); from 0.5.0: a caller that sends no `includeSystem` and has MANAGE sees them. Client 0.15.0 sends it from the agent and the screen; a host's own `searchNodesByName()`, `DriveSearchRequest` (default false, always sent since 0.15.0) and `DriveNodesService::findChildren()` hide them unless asked. The list calls (`findNodeListPage()` / `findNodesByListQuery()` on the children route, `findFoldersOfSpace()`, `isFolderTreeTruncated()`, `findUploaderPage()`, `DriveArchivesService::prepareNodeArchive()`) send `includeSystem=false` explicitly since 0.15.0 (before: nothing, so a MANAGE caller got them, the screen's uploader filter included); the admin routes `GET /search`, `…/children`, `…/familyCounts` and `…/folders` send false when not given only since 0.15.1 (0.15.0 forwarded nothing, so a manager's call without the flag found `work/` folders and their files; `…/spaces/{id}/search`, `…/uploaders` and `…/archives` were right), the web request builders `search`, `crossSpaceSearch`, `children`, `familyCounts`, `folders` and `uploaders` always send it since 0.15.1; a client before 0.15.1 or a host's own service call without the parameter still shows them to a manager: [agent-part.md](references/agent-part.md) |
| a browser download into `work/…` is refused ("released without a malware scan") | intended since 0.15.0: the sink never writes foreign web files into a system folder whose `scan` is off (`work`, a service setting); name a folder outside it, move a downloads root out of `work/`: [browser-file-sink.md](references/browser-file-sink.md) |
| the browser's save answers name only a path, no `drive/<id>`, and the logo contact sheet shows no gallery | the sink sets `BrowserStoredFile::$reference` from 0.17.3, only for `stored` / `scanPending` files and only when the browser's stored file has that property (ddd-agent-browser 0.10.0; 0.9.x gets none): [browser-file-sink.md](references/browser-file-sink.md) |
| browser downloads land flat in `.agent/web/<domain>` | a client before 0.15.0 refused the dot segment of `AI.Browser.downloads.rootFolder`: [browser-file-sink.md](references/browser-file-sink.md) |
| the `DriveFolder` card's counts ("7 files") stay English in the chat while the rest of the chat is translated | before 0.17.1 the card translated only through admin-ui's store; from 0.17.1 it uses the chat's own texts (`AgentsEnvironment.texts`, like its launcher) with no host step: re-run the text export so `%count% file` / `%count% folder` (contexts `one` / `other`) are translated; without chat texts the ICU keys of context `drive-folder-card` in admin-ui's store; `registerCloudDriveCanvases({ translateFolderCard })` overrides both: [web-exports.md](references/web-exports.md) |
| an English chat shows "2 folder" / "2 file" on the `DriveFolder` card | before 0.17.2 the manifest's `%count% file__other` / `%count% folder__other` carried the singular as `text`, the English value of a host export; from 0.17.2 they carry "%count% files" / "%count% folders" (`web/i18n/english-texts.json`, build-only): re-run the export and correct the English value it already stored (an export that only adds missing keys keeps the old one): [web-screen-and-places.md](references/web-screen-and-places.md) |
| a text of the drive screen stays untranslated, its key is missing from the export | a `t()` nested in another call's `replacements` was not in `i18n-keys.json` before 0.15.0; update and re-run the host's text export; `pnpm i18n:check` in `web/` names calls it cannot read: [web-screen-and-places.md](references/web-screen-and-places.md) |
| the agent's rename or new folder answers "`rename` refused, nothing was changed" naming `<U+202E>` (or another code point) | the name holds a control, text-direction or invisible character (it would show reversed or hidden, `Invoice<U+202E>fdp.exe` as `Invoiceexe.pdf`): refused before the consent card from 0.15.8, by the drive service from clouddrive-server 0.5.3 (400 `NAME_UNSAFE_CHARACTERS`); stored names keep working and show as `<U+…>` on cards: [agent-part.md](references/agent-part.md) |
| a copy into a connected drive answers "not copied, \"…<U+202E>…\": a name cannot contain …" or 400 `NAME_UNSAFE_CHARACTERS`, a bulk copy skips an item with that code | the copy would create a name with a control, text-direction or invisible character at the provider (refused from 0.15.9, as the drive service refuses it for our spaces); rename the source first. A stored name keeps working for moves and content replaces: [external-drives-and-search.md](references/external-drives-and-search.md) |
| the `DriveFolder` card in the chat shows unstyled (no thumbnail tiles, no ring) | before 0.17.0 it used Tailwind classes; from 0.17.0 import `@mgamadeus/ddd-clouddrive/styles.css` once in the chat app (no Tailwind needed); colours via `--clouddrive-folder-*`, more via its `data-slot` attributes: [web-screen-and-places.md](references/web-screen-and-places.md) |
| `registerConversationWidgets` throws a duplicate `DriveFolder` / `DriveLocation`, or the host's own canvas body or store opener is replaced | the host registered its own after `registerCloudDriveCanvases`; from 0.17.0 register the host's parts first (the package keeps them) or pass `kinds` / `widgets` / `storeOpener`; `api` is optional with `folderCanvasBody`: [web-screen-and-places.md](references/web-screen-and-places.md) |
| an old `DriveFolder` card (before 0.16.0) shows only the launcher | it carries no counts; from 0.17.0 the card reads the folder's first page through `api` (or the host's `loadFolderFacts`); with neither it stays the launcher |
| integration tests are skipped | `DDD_CLOUDDRIVE_SERVER_TEST_DB=1` not set, or the server path / its PostgreSQL (5436) missing |

## Cross-reference

The drive service: `ddd-module-clouddrive-server-specialist` · file sources, the flow rule: Core skill
`ddd-files-specialist` · foreign bytes: `ddd-untrusted-input-specialist` · agent tools, connected-drive tools:
`ddd-module-agents-tools-specialist` · web downloads: `ddd-module-agent-browser-specialist` · the sandbox's drive store:
`ddd-module-agent-sandbox-specialist`.
