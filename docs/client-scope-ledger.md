# Client scope ledger (0.10.0)

Every route, port, MCP tool, command and setting of 0.9 with its status in this client. The column "Service" names the
route ids of the drive service's API (docs/api.md of `mgamadeus/ddd-clouddrive-server`). Status words:

- **done**: the client forwards to the named service route; covered by an integration test against the real server
  (`tests/Integration/**`) unless the note says otherwise.
- **client ready, caller at host**: the client offers the method or port; the caller lives in the host application or
  in another package and switches over there (the host application, ddd-agent-sandbox, ddd-agent-browser).
- **server**: moved into `mgamadeus/ddd-clouddrive-server`; nothing left in the client.
- **open**: not built or not verified; the note says why.

## Routes of `CloudDriveControllerTrait` (32)

| # | Route | Service | Status | Note |
|---|---|---|---|---|
| 1 | `GET /spaces/list` | B1 | done | labels and groups from L2 kinds plus the host's `DriveSpacesService` hooks |
| 2 | `GET /spaces/{id}` | B2 | done | |
| 3 | `GET /spaces/{id}/children` | C1 | done | thumbnail URLs by `DriveHostUrlsService` |
| 4 | `GET /nodes/{id}` | C7 | done | copy origin from a connected drive through `ExternalDriveAdminService` |
| 5 | `POST /spaces/{id}/folders` | C8 | done | |
| 6 | `POST /spaces/{id}/uploads` | F1 | done | the answer to the browser carries no upload token, upload URL or part prefix |
| 7 | `POST /uploads/{blobId}/parts` | F2 | done | as 6 |
| 8 | `PUT /uploads/{blobId}/content` | F3 | done | host streams the body with credential + fresh F2 token (`DriveUploadBytesService`) |
| 9 | `PUT /uploads/{blobId}/parts/{n}` | F4 | done | as 8 |
| 10 | `POST /uploads/{blobId}/complete` | F5 | done | agent conversation note kept |
| 11 | `GET /nodes/{id}/content` | E1 | done | host content URL; delivery `stream` (E3+E4, Range/ETag/206/304) and `x-accel` tested |
| 12 | `GET /nodes/{id}/rendition` | E2 | done | |
| 13 | `POST /cards` | C16 | done | |
| 14 | `POST /nodes/{id}/move` | C10 | done | |
| 15 | `POST /nodes/{id}/metadata` | C11 | done | |
| 16 | `POST /nodes/{id}/trash` | C12 | done | |
| 17 | `POST /nodes/{id}/restore` | C13 | done | |
| 18 | `GET /spaces/{id}/search` | C3 | done | |
| 19 | `GET /search` | C4 | done | |
| 20 | `GET /spaces/{id}/trash` | C5 | done | |
| 21 | `GET /spaces/{id}/folders` | C2 | done | |
| 22 | `GET /spaces/{id}/resolve` | C6 | done | |
| 23 | `GET /nodes/{id}/versions` | D1 | done | SHARED audience end-to-end with a partner mount not verified |
| 24 | `POST /nodes/{id}/versions/{vid}/restore` | D2 | done | |
| 25 | `GET /nodes/{id}/events` | C14 | done | names fall back to principal keys when the host fills none |
| 26 | `POST /spaces/{id}/nodes/move` | G1 | done | |
| 27 | `POST /spaces/{id}/nodes/trash` | G2 | done | |
| 28 | `POST /spaces/{id}/nodes/restore` | G3 | done | |
| 29 | `POST /spaces/{id}/nodes/purge` | G4 | done | link rows follow through the feed consumer (`PURGED`) |
| 30 | `POST /spaces/{id}/trash/empty` | G5 | done | as 29 |
| 31 | `POST /spaces/{id}/nodes/transfer/preview` | H1 | done | |
| 32 | `POST /spaces/{id}/nodes/transfer` | H2, H4 | done | asynchronous path through `TRANSFER_PREPARED` of the feed |

Public content route `GET /drive/content/{contentToken}` (`CloudDriveContentControllerTrait`): **done**; own tokens
E3, external tokens provider check + K13; `stream` and `x-accel` (no Cache-Control/Referrer-Policy/nosniff from the
host). Not verified behind a real nginx; HEAD not tested.

## Routes of `CloudDriveExternalControllerTrait` (17)

| # | Route | Service | Status | Note |
|---|---|---|---|---|
| 1 | `GET /spaces/list` | K5 | done | |
| 2 | `GET /spaces/{id}` | K5 | done | |
| 3 | `GET /spaces/{id}/children` | – | done | host mirror and provider |
| 4 | `GET /spaces/{id}/folders` | – | done | host mirror |
| 5 | `GET /spaces/{id}/search` | – | done | provider search |
| 6 | `GET /items/{id}` | – | done | host mirror |
| 7 | `POST /items/{id}/content` | K9, F3, K11, K13 | done | |
| 8 | `GET /items/{id}/rendition` | K14 | done | |
| 9 | `POST /spaces/{id}/folders` | – | done | |
| 10 | `POST /spaces/{id}/uploads` | K9 | done | |
| 11 | `POST /uploads/{blobId}/parts` | K17 | done | |
| 12 | `PUT /uploads/{blobId}/content` | F3 | done | host holds the upload token |
| 13 | `PUT /uploads/{blobId}/parts/{n}` | F4 | done | |
| 14 | `POST /uploads/{blobId}/complete` | K11, K12, K16 | done | |
| 15 | `POST /items/{id}/move` | – | done | |
| 16 | `POST /items/{id}/trash` | – | done | |
| 17 | `POST /items/{id}/copyToDrive` | F1, F3/F4, F5 | done | import fields of `DriveFileWriteFields` (typed copy origin) |

npm client `@mgamadeus/ddd-clouddrive`: **done**; host upload paths kept, principal keys in the types.

A host's own routes beside them (its imports, upload folders, links from its records to spaces, attachment copies):
**client ready, caller at host**; the client offers K1, C1 `driveNodeIds`, C9, C15 through the outbox,
B3, B4.

## Methods called by the host

All **client ready, caller at host**. Methods of 0.9 that no longer exist and their replacement:

| 0.9 method | 0.10 replacement |
|---|---|
| findOrCreateAnchoredSpaceId() | `DriveSpacesService::findOrCreateSpaceByKey()` (K1) |
| raw DBDriveNodes query on `expiresAt` | `DriveMaintenanceService::findNodesExpiringBefore()` (K6) |
| commitContents() (DriveContentsCommitService) | working-copy methods of `DriveWorkingCopiesService` (I1, I8, I16–I18, I10) |
| `getObjectContent(storageKey)`, saveObjectToFile() | `DriveVersionsService::readVersionContent()` (D4) |
| writeServerFile() | `writeFileContent()` (F1/F3/F5) |
| `findRenditionRoutingProblem()`, `getSettings()` for health | `DriveServiceStatusService::findStatus()` (L1), `DriveServiceSettingsService` (L2) |
| `findSpaceByScratchKey()` | `findSpaceByKey('evalScratch:<key>')` (K2) |
| the host's rights extension, AgentOwnDriveSpaceRightsExtensionService | a host `DriveCallContextProvider` (same-path override of `DriveCallContextProviderService`) |
| host DriveActivityEventsService table checks | gone (service tables) |
| a host's own folder lookups and space display names | host methods (not in the client) |

The scanner, SVG sanitiser and ClamAV self test: **server** for drive files; a host that scans files of its own keeps its own scanner.

## Ports for ddd-agents

| Port | Status | Note |
|---|---|---|
| `AgentDriveStore` | done | own drive `agentSpace:<id>`; F7 for drive → drive (released versions only) |
| `AgentDriveFileContentReader` | done | D4 |
| `AgentDriveTransferTarget` | done | `DriveTransferSource` carries node and version ids |
| `AgentDriveFileFinder` | done | C3; tags filtered in the client; C4 not used |
| `AgentDriveSavePrecheck` | done | |
| reference resolvers (`external/<id>`) | done | host mirror |
| connection listeners (drive item written, roots changed) | done | K1/K8 for EXTERNAL spaces |
| `AgentConnectionStepContentSource` | done | K12 |
| `AgentEvalWorkspaceParticipant` | done | `evalScratch:<key>`, seeds with origin `MIGRATED`, K8 erase |
| installation check, feature table condition | done | L1 |
| Core `FileSource` | done | C1 `driveNodeIds`, D4 |

## ddd-agent-sandbox (working copies, migration, seeds)

**client ready, caller at host** (changes in ddd-agent-sandbox, not made here): own drive K1/K2 through the mount
resolver (names kept); working copies I1–I15 (`DriveWorkingCopiesService`, method names kept, staged upload and
restore URLs absolute on `service.runnerBaseUrl`, default `CLOUDDRIVE_SERVER_BASE_URL`); `findSpaceByScratchKey` → K2; `spaceKind` query → K5;
`createSpace` → K1; blob state polling and abortMultipartUpload → D5 / I16; `runAsOperator` builds a USER context and
`runAsSystem` inside it now goes out SYSTEM. Runner (Go): unchanged byte calls to I16/I17/I19 with credential and
token. Not verified with the real sandbox runner.

## ddd-agent-browser

`BrowserFileSink` (`CloudDriveBrowserFileSinkService`): **done** — F6, F1/F3/F4/F5 (untrusted, bulk), F8 on a failed
send, C11 tags, D5 state, I15 pull; USER as the operator (`buildOperatorContext()`, the innermost context, so it holds even where the browser
package's slice switched row rights off; an operator that does not resolve is refused), SYSTEM only on eval scratch
drives.

## Internal of 0.9 (ingest, scan, release, renditions, transfer job, maintenance, sweeps, backfill, SVG, text merge, type policies, activity)

**server**.

## MCP tools `CloudDrive.Management` (13)

| Tool | Routes | Status |
|---|---|---|
| `driveStatus` | I2/I7 | done |
| `commitDriveChanges` | I10 | done |
| `getDriveFile` | C7, D1 | done |
| `organizeDriveFiles` | C10, C11 | done |
| `trashDriveFiles` | C12 | done |
| `restoreDriveFiles` | C13 | done |
| `showDriveLocation` | C7 | done |
| `showDriveFolder` | C6, B2 | done |
| `getDriveSpace` | B2, B4, C1 | done (no usage split: B4 does not answer `withUsage`) |
| `listDriveFileEvents` | C14 | done |
| `createDriveFolder` | C6, C8 | done |
| `rescanDriveFileVersion` | D3 | done |
| `setDriveSpaceSettings` | B3 (+ C15) | done |

Other tools (`Agent.Files` through the ports; a host's own file tools, exports and eval harness tools): **client
ready, caller at host**.

## Commands

| Command | Status |
|---|---|
| app:drive:maintain, app:drive:spaces:create, app:drive:backfill-content-types | server |
| a host's own purge and cleanup commands, app:agent-sandbox:seed, app:agent-sandbox:migrate-to-drive | client ready, caller at host |
| new `app:clouddrive:feed:consume`, `app:clouddrive:outbox:send` | done (host crons, every minute) |
| Messenger drive transports and workers | server |

## Configuration

| Key | Status |
|---|---|
| storage, ingest, scanner, renditions, system folders, excluded names, transfer keys | server (the client reads kinds, system folders and excluded names from L2) |
| `transfer.tokenLifetimeSeconds`, `transfer.contentUrlPrefix`, `adminLinkTemplate`, `personalFolders`, `maxImportBytes` | done (client) |
| `CloudDrive.content.deliveryMode`, `accelInternalPrefix` | done as `CloudDrive.settings.content.*` (the service API names the block `CloudDrive.content`), env `CLOUDDRIVE_DELIVERY_MODE`, `CLOUDDRIVE_ACCEL_INTERNAL_PREFIX` |
| `spaceKinds.php`, `typePolicies.php` | server (labels from L2) |
| `CLOUDDRIVE_CONTENT_TOKEN_SECRET` | replaced in 0.14.0: purpose JWTs keyed from `JWT_HASH_KEY` (Core `JWTPayload`), no fallback |
| service credential, signing key, service URL | done: `CLOUDDRIVE_SERVER_BASE_URL`, `CLOUDDRIVE_SERVER_CREDENTIAL`, `CLOUDDRIVE_HOST_ID`, `CLOUDDRIVE_CONTEXT_KEY_ID`, `CLOUDDRIVE_CONTEXT_SIGNING_KEY` |
| `services.yaml` aliases, `messenger.yaml`, `workers.yaml` | caller at host / server |
