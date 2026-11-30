---
name: ddd-module-clouddrive-specialist
description: "Installs, wires, operates and extends mgamadeus/ddd-clouddrive, the file drive: spaces, rights, partner audience, versions, ingest, malware scan (clamscan, clamd, stateReasonCode, rescans by app:drive:maintain), drive_ingest and drive_ingest_bulk, working copies, renditions, imports (DriveImportsService, personalFolders), copy origin, connected drives as places (CloudDriveExternalControllerTrait), search over every space, the browser file sink, the npm screen and canvas (places, fileHeaderVariant card head) and the agent part (findFiles, external mounts). Use when adding the drive, granting a team or partner access to a space, setting up clamd, a file is BLOCKED or stays in its scan, scan messages pile up, copying media or attachments into a drive, deciding which folders hold personal data, renditions do not start, showing a connected Google Drive in the file manager, searching every space, where a copy came from, styling the file canvas beside the agent chat, or wiring the drive for the agent or browser."
metadata:
  author: mgamadeus
  version: 0.9.0
  framework: mgamadeus/ddd-clouddrive >= 0.8.0
---

# DDD CloudDrive Specialist

The file drive of a DDD application. The README is the full manual; this skill is the map, the rules that bite, and
the parts that connect the drive to the rest of the system (file sources, imports, the agent).

## Map: where each topic is documented

| Topic | README section / code |
|---|---|
| Spaces, rights (`DriveSpaceRightsExtension`), audiences INTERNAL / SHARED, type policies, activity, transfers | "What it does"; `Services/DriveSpacesService.php`, `DriveSpaceRightsExtensionsService.php`, `DriveTypePoliciesService.php` |
| Folders, files, versions, blobs, trash, change feed | "What it does" › Files; `DriveNodesService`, `DriveVersionsService`, `DriveChangesService` |
| Bytes through the backend: uploads (single / parts), downloads, previews, content grants, inline rules, SVG copies | "What it does" › Bytes, "Host requirements"; `DriveBlobsService`, `DriveContentGrantsService`, `DriveContentStreamsService` |
| Blob states, `stateReasonCode`, scanners (clamscan, clamd, a host's own), scan limit, rescans | [references/scan-and-malware-scanners.md](references/scan-and-malware-scanners.md); `DriveBlobsService`, `DriveMalwareScannersService`, `ClamdDriveMalwareScannerService` |
| Ingest messages, `drive_ingest` / `drive_ingest_bulk`, no repeated messages, `app:drive:maintain`, rollout order | [references/ingest-and-bulk-transport.md](references/ingest-and-bulk-transport.md); `DriveVersionsService::ingestVersion()`, `DriveMaintenanceService` |
| Working copies of a sandbox (stage, commit with compare and swap, pull, conflicts) | "What it does" › Working copies; `DriveWorkingCopiesService`, `DriveTextMergeService` |
| Office renditions (PDF preview), the switch for derived objects | "Office renditions"; `DriveOfficeRenditionsService` |
| Files of other sources: the source `drive`, imports | "Files of other sources"; `Services/Files/CloudDriveFileSourceService.php`, `DriveImportsService` |
| Where a copy came from (`copyOrigin`, typed import fields) | [references/copy-origin.md](references/copy-origin.md); `DriveCopyOriginsService` |
| Connected drives in the file manager (routes, reason codes, mirror), one search over our spaces | [references/external-drives-and-search.md](references/external-drives-and-search.md); `CloudDriveExternalControllerTrait`, `ExternalDriveAdminService`, `DriveSearchService` |
| Agent part (store, mounts, `findFiles` with stem search, file changes, external mounts, Management skill) | [references/agent-part.md](references/agent-part.md); `Services/AI/` |
| Files from the agent's browser (sink, states, `web-download` tag) | [references/browser-file-sink.md](references/browser-file-sink.md); `CloudDriveBrowserFileSinkService` |
| npm screen: places navigator, overview, search over every place, reconnect, canvas head | [references/web-screen-and-places.md](references/web-screen-and-places.md); `web/README.md` |
| npm exports one by one: connected-drive adapter, copy dialogs, mapping helpers, navigator and search types | [references/web-exports.md](references/web-exports.md) |
| Installation, config files, transports | "Install"; `config/app/CloudDrive/settings.php`, `spaceKinds.php`, `typePolicies.php` |

## Host duties (installation in short)

1. `composer require mgamadeus/ddd-clouddrive`, config files under `config/app/CloudDrive/` (`settings.php`,
   `spaceKinds.php`, `typePolicies.php`), the store in `Common.ObjectStorage`, the Messenger transports (README "Install").
2. **Rights for spaces:** a `DriveSpaceRightsExtension` service (tag `clouddrive.space_rights_extension`) that answers
   which spaces the running account reads and writes; without one only admins see anything.
3. **Personal folders:** name the root folders that hold people's own data in `CloudDrive.settings.personalFolders`
   (default none), e.g. `['customer-files']`.
4. **Routes:** one admin controller with `CloudDriveControllerTrait` (`#[Route('/common/cloudDrive')]`, access hook
   `throwForbiddenUnlessCloudDriveAccessAllowed()`, `getDriveAudience()` INTERNAL; a second controller with SHARED
   mounts the same actions for partners: reads, writes where the space is not write-locked, no manage actions), and
   one public controller with `CloudDriveContentControllerTrait` (`#[Route('/drive/content')]`, streams bytes for
   short-lived signed content tokens). The file route of Core (`FileSourcesControllerTrait`) serves `drive/<id>` too.
   With AgentConnections, a third admin controller with `CloudDriveExternalControllerTrait`
   (`#[Route('/common/cloudDrive/external')]`) shows connected drives as places
   ([references/external-drives-and-search.md](references/external-drives-and-search.md)).
5. **Transports and the cron:** route `DriveIngestVersionMessage` to `drive_ingest` and give it a consumer (also with
   `asyncIngest: false`, the maintenance always dispatches); `drive_ingest_bulk` with its own consumer before
   `bulkIngestTransport` goes on; `drive_render` for Office renditions; `app:drive:maintain` every 15 minutes or hourly
   ([references/ingest-and-bulk-transport.md](references/ingest-and-bulk-transport.md)).
6. **Malware scanner:** `malwareScanner` `clamscan` (default) or `clamd` with its block; fails closed
   ([references/scan-and-malware-scanners.md](references/scan-and-malware-scanners.md)).
7. **Frontend** (npm `@mgamadeus/ddd-clouddrive`, same version; needs `@mgamadeus/ddd-admin-ui` 0.11 and for `./canvas` `@mgamadeus/ddd-agents` 0.14): `.` the RTK
   Query client (`createCloudDriveApi({ …, externalApiPrefix })`), `./screen` the drive screen (`CloudDriveScreen` with
   `placeNavigator`, `buildReconnectHref`, `connectDriveHref`; `CloudDriveSpacePicker`; on the file manager of
   `@mgamadeus/ddd-admin-ui/files`), `./canvas` the viewer beside the agent chat (`registerCloudDriveCanvases()` once
   before the first chat: canvas kinds `cloudDriveFile` and `cloudDriveFolder`, the `DriveFolder` block, the canvas
   opener for `DriveFiles` rows; `fileHeaderVariant: 'title'` for the file viewer's card head with the file's place
   above its name; both canvases name themselves through `useCanvasLabel()`), `./agents` the source of the `DriveFiles` cards (`createCloudDriveCardsSource` for
   `registerDriveFileCardsSource` of ddd-agents). Details: [references/web-screen-and-places.md](references/web-screen-and-places.md).
8. Nothing else of the files concept: the source `drive` and the import register themselves.

Admin endpoints of `CloudDriveControllerTrait` (prefix of the host's controller): spaces (`/spaces/list`,
`/spaces/{id}`, children, folders, search, trash, resolve), `GET /search` over every space of ours
(`searchDriveNodesAcrossSpaces`), uploads (`/spaces/{id}/uploads`, `/uploads/{blobId}/parts`, `/content`,
`/complete`), nodes (`/nodes/{id}` with `copyOrigin`, content, rendition, move, metadata, trash, restore, versions and
their restore, events), bulk (`/spaces/{id}/nodes/move|trash|restore|purge`, transfer preview and transfer) and `/cards`.

### Schema (0.8)

New columns; apply the schema diff BEFORE the new code runs: `DriveBlobs` `stateReasonCode`, `scanLimitBytes`,
`ingestDispatchedAt`, `ingestHandledAt`; `DriveFileVersions` `importSourceName`, `importSourceReference`,
`importAgentConnectionId`, `importProvider`; `DriveExternalItems` `modifiedByName`. Old BLOCKED rows get their code
only from the host's own data update (the package ships none; the code never parses `stateReason`). Version floors:
mgamadeus/ddd 3.49.3, ddd-agents 0.13, ddd-agent-browser 0.7 (conflicts below).

### Settings (`config/app/CloudDrive/settings.php`)

The host's file replaces the module's; copy the keys you keep. Keys of the module file: `objectStorageName`,
`transfer.*`, `uploadUrlLifetimeSeconds`, `multipartThresholdBytes`, `unfinishedUploadExpiryHours`, `asyncIngest`,
`asyncTransfer`, `accessEventDedupSeconds`, `accessEventRetentionDays`, `adminLinkTemplate`, `staleIngestMinutes`,
`ingestDispatchLockMinutes`, `ingestLostMessageHours`, `bulkIngestTransport`, `malwareScanner`, `clamscan.*`,
`clamd.*`, `officeRenditions.*`, `systemFolders`, `personalFolders`, `maxImportBytes`, `workingCopyExcludedNames`.
Read but not in the module file: `ingest.localScratchBytes`.

## Rules that bite

- **Never subclass `DriveSpace`, `DBDriveSpace` or `DBDriveSpaceModel`.** A second model on the spaces table breaks
  the module's relations. Rights go into a `DriveSpaceRightsExtension` service (tag
  `clouddrive.space_rights_extension`); labels, quota, mount names into a same-path subclass of `DriveSpacesService`;
  a host's link from a space to its records into a table of the host holding `driveSpaceId`.
- **Rights are decided in one place**, `DBDriveSpace::applyRightsToSpaceQuery()`. Default: admins everything, everyone
  else nothing. One extension answering `isCallerUnrestricted() === false` wins; a throwing extension grants nothing.
  Run `DriveSpaceRightsContractTestCase` against the host's rules.
- **No URL of the store ever reaches a browser.** Bytes go through the backend under short-lived signed URLs of the
  application; the bucket needs no CORS and no lifecycle rule.
- **People read only released content.** A blob waiting for its scan, refused by it, or in the trash has no content
  for anyone (download, preview, the file source, the agent).
- **A write never overwrites a newer version** it did not read: working-copy commits, the agent's save and the browser
  sink write with compare and swap; a conflict is a refused line or a kept conflict, never a silent overwrite.

## The file source `drive`

`CloudDriveFileSourceService` implements Core's `FileSource` (skill `ddd-files-specialist`): reference
`drive/<nodeId>`, facts and bytes of a file node under the reader's rights, only its released current version, read
with the checks of a download. It reads node → version → blob, never a key, so objects of the bucket that belong to
no drive file are out of reach. At most 200 ids per facts call.

`CloudDriveFileSourceService::findAudienceOfPath(DriveSpace $driveSpace, string $path): string` decides the audience
per file, by the FIRST segment of its path in the space (`getPersonalFolders()` reads the setting):

| Where | Audience |
|---|---|
| below a root folder named in `CloudDrive.settings.personalFolders` | PERSONAL |
| in a shared space | SHARED |
| anywhere else | INTERNAL |

`personalFolders` is empty by default. A host that keeps people's own data (customer files, applicants' documents)
in root folders names them: `'personalFolders' => ['customer-files']`. Files there are never copied into another store
by Core's flow rule and never kept durably for a model.

## Imports from other sources

`DriveImportsService::importFiles(FileReferences $fileReferences, DriveSpace $driveSpace, string $folderPath,
?DriveImportOptions $driveImportOptions = null): DriveImportResult` copies files of any registered source into a
folder (created when missing). 1–50 files (`MAX_FILES_PER_IMPORT`). Per file:

1. write right on the space (403 for the whole call), the path stays inside the space (400);
2. the source's facts under the caller's rights (unreadable = a refused line);
3. the flow rule with `FileFlowTarget::forStore('drive', <audience of the target folder>, …)`: a refusal is a refused
   line; `requiresOwnerConsent` without `$hasOwnerConsent` stops the file and sets `needsOwnerConsent`;
4. the bytes within `CloudDrive.settings.maxImportBytes` (default 50 MB) and the space's largest file;
5. image metadata removed when the decision says `stripsMetadata`;
6. the drive's own write: a version of the file of the same name (same bytes = no new version, `isUnchanged`),
   origin `IMPORT`, comment `imported from <container> (<reference>)`, the typed origin (`importSourceName`,
   `importSourceReference`), history event `IMPORTED`, ingest and scan; the
   call waits up to `scanWaitSeconds` (default 20) for the scan; `expiresAfterDays` of the decision sets the expiry.

`findImportRefusals()` (same arguments) runs only the checks before the bytes — write right, facts, flow rule,
consent — and answers the refused files without writing anything.

`importFileContentOfOrigin(FileContent $fileContent, DriveSpace $driveSpace, string $folderPath, ?DriveImportOptions
$driveImportOptions = null)` imports bytes the caller already holds (the copy from a connected drive uses it) with the
same checks and the same result.

| Type | Fields |
|---|---|
| `DriveImportOptions` | `hasOwnerConsent`, `isOwnDrive`, `workingCopyKey` (the caller's own working copy: it is marked for a pull together with the space's newest one, so it sees the files at its next call), `scanWaitSeconds`, `importAgentConnectionId` / `importProvider` (the typed origin of a copy from a connected drive, [copy-origin.md](references/copy-origin.md)) |
| `DriveImportResult` | `importedFiles` (`DriveImportedFiles`), `refusedLines` (one sentence per file not copied), `refusedFileReferences`, `needsOwnerConsent`; `hasImportedFiles()` |
| `DriveImportedFile` | `sourceFileReference`, `driveNode`, `path`, `isUnchanged`, `isMetadataRemoved`, `contentState` |

The chain per file: `FileSourcesService::requireFileFacts()` → `FileFlowPolicyService::decideFileFlow(facts,
FileFlowTarget::forStore('drive', findAudienceOfPath(space, folder), <space label>, isOwnDrive, folder))` →
`FileSourcesService::readFileContent(ref, min(getMaxImportBytes(), space limit))` → metadata removed if the decision
says so (the strip may write another format: a HEIC picture becomes a JPEG, and name extension and content type
follow the bytes, `adaptNameAndTypeToBytes()`) → `importFileContent()` (name `buildFileName()`: the source's name made safe for a node, else
`<source>-<id>`; comment from `buildSourceLabel()`: `Media library (media/901)`) → ingest and scan wait →
`applyExpiry()` → a `DriveImportedFile`.

Answers (examples):

| Case | Result |
|---|---|
| allowed, copied | `importedFiles` has the file (its own reference `drive/<nodeId>`), `refusedLines` empty |
| same bytes already there | `isUnchanged = true`, no new version |
| a PERSONAL file into a shared space | a refused line with the rule's `refusalReason`; nothing copied |
| the rule asks for consent, `hasOwnerConsent` false | `needsOwnerConsent = true`, a refused line; a caller that holds the owner's yes calls again with `hasOwnerConsent` (the agent cannot: its consent comes only from a `WRITE_WITH_CONSENT` mount) |
| the space is read-only for the caller | `ForbiddenException` for the whole call |
| over the size cap | a refused line ("larger than …") |

A file whose scan blocks it is a refused line ("copied to …, but the drive did not release its content"). One refused
file never stops the others; the space's working copies are asked to pull afterwards.

## The switch for derived objects

`DriveBlobsService::isDerivedObjectWriteAllowed()` decides whether reading a file may write objects derived from it
(office renditions, sanitised SVG copies). Where it answers false (a read-only environment, a replica), the rendition
route serves a stored PDF or `FAILED`, an SVG stays an attachment unless its copy exists. A host overrides it in a
same-path subclass of `DriveBlobsService`. Renditions also need their message routed to a worker; the
installation check `driveRenditions` of ddd-agents reports it.

## The agent part (with mgamadeus/ddd-agents) — short

- `CloudDriveAgentDriveStoreService` is the drive store behind `Agent.Files` (`agent.files`); `importFilesOfOtherSources()`
  (protected) builds the agent's imports; `CloudDriveAgentDriveSavePrecheckService` runs `findImportRefusals()` before
  `copyFiles` asks the owner; mounts by `DriveSpaceMountResolverService` (own drive per agent space).
- `CloudDriveAgentDriveFileFinderService` answers `findFiles` in our spaces (with stem search, `DriveNameQuery`) and in
  external mounts; `CloudDriveAgentFileChangesService` records the file changes of a call.
- External spaces are read-only mounts `external/<space id>` (`ExternalDriveAgentStoreService`); create, rename, move,
  trash go through `Agent.Connections.Files`; the mirror follows those writes (`ExternalDriveMirrorFollowService`).
- Skill `CloudDrive.Management` (`CloudDriveManagementMCPPackage`, right `CloudDriveAccountRights::USE_DRIVE`) manages
  our drive only and refuses `external/<id>`.

Details, override points and traps: [references/agent-part.md](references/agent-part.md).

## External drives (with AgentConnections of ddd-agents) — short

A released root of a drive connection is a space of kind `externalDrive` (`DriveSpace::EXTERNAL_SPACE_KIND`) bound by
`DriveExternalSpace`; who sees and changes it is the connection's answer alone, never the drive's space rights. The
admin routes are `CloudDriveExternalControllerTrait`; an unusable place answers 403
`DriveExternalSpaceUnavailableException` with a `reasonCode`. Details:
[references/external-drives-and-search.md](references/external-drives-and-search.md).

## Troubleshooting

| Symptom | Check / read |
|---|---|
| a space or file is invisible for a caller | the rights extensions (`isCallerUnrestricted()`, `buildSpaceRightsCondition()`); the caller's audience |
| a file has no content / "not found" for the source `drive` | not released yet (scan), blocked, trashed, or no read right |
| why is a file BLOCKED / INFECTED / FAILED | `DriveBlob::$stateReasonCode`: [scan-and-malware-scanners.md](references/scan-and-malware-scanners.md) |
| a file stays in its scan (PENDING, SCAN_FAILED) | the ingest worker, the scanner (clamd reachable, signatures), the maintenance cron: [ingest-and-bulk-transport.md](references/ingest-and-bulk-transport.md) |
| every file above 25 MB is BLOCKED with clamd | the clamd limits (smallest of three): [scan-and-malware-scanners.md](references/scan-and-malware-scanners.md) |
| ingest messages pile up, uploads wait behind rescans | `bulkIngestTransport` and `drive_ingest_bulk` with its consumer: [ingest-and-bulk-transport.md](references/ingest-and-bulk-transport.md) |
| a dispatch fails after switching `bulkIngestTransport` on | the transport `drive_ingest_bulk` is not defined |
| `SCAN_NO_LOCAL_ROOM` | worker disk vs `ingest.localScratchBytes`; clamd needs no local room |
| a connected drive answers 403 with `reasonCode` | `CONNECTION_EXPIRED` / `PAUSED` / `ERROR`, `ROOT_GONE`: [external-drives-and-search.md](references/external-drives-and-search.md) |
| a connected drive is not listed in the screen | `externalApiPrefix` not set, the external controller not mounted, the account does not reach the connection |
| a search over every place misses a connected drive | `GET …/search` covers our spaces only; the screen asks each usable connected drive itself |
| where did this file come from | `copyOrigin` / `copySourceName`: [copy-origin.md](references/copy-origin.md) (no origin for copies older than 0.8) |
| a browser download stays `scanPending` / `locked` | the scan; `locked` = above the scan limit: [browser-file-sink.md](references/browser-file-sink.md) |
| an import is refused | the refused line names the cause: flow rule (audience, PERSONAL), cap, scan, conflict |
| files in a customer folder are copied freely | `personalFolders` is not set for that root folder |
| renditions answer FAILED | `isDerivedObjectWriteAllowed()` false here, or the message is routed to no worker |

## Cross-reference

File sources, references, the flow rule: Core skill `ddd-files-specialist` · foreign bytes: `ddd-untrusted-input-specialist`
· transports and workers: `ddd-message-handler-specialist` · agent tools, connected-drive tools: `ddd-module-agents-tools-specialist`
· web downloads: `ddd-module-agent-browser-specialist` · the sandbox's drive store: `ddd-module-agent-sandbox-specialist`.
