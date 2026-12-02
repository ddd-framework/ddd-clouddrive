# Knowledge check 0.10.0

Version: 0.10.0
Since: v0.9.0

## Changelog entries

- **Breaking: the client of the drive service** (no drive tables, workers, object store or scanner in the host;
  `mgamadeus/ddd` 3.53.0, `ext-sodium`, `symfony/http-client`; host tables and crons; destructive step for mirror
  tables of 0.9 connected drives) — README intro, "What moved to the server", "What the client keeps", "Install",
  "Upgrade from 0.9 for a host" (steps 1–8, step 5 the mirror-table step); AGENTS.md; SKILL.md (intro, Host duties
  1–4); `docs/client-scope-ledger.md`; pointers `references/scan-and-malware-scanners.md`,
  `references/ingest-and-bulk-transport.md`
- feat(remote) `DriveServiceClient`, remote repositories, `CLOUDDRIVE_*` environment — README › "What the client is",
  "Types of the client", "Install" 2–3; SKILL.md › Host duties 2, Map; AGENTS.md › "Talking to the service"
- feat(rights) `DriveCallContextProvider`, `DriveCallContextsService`, contract test case; rights extensions removed —
  README › "What the client is" (call contexts, default provider), "Hooks of the host", Upgrade step 2–3; SKILL.md ›
  Host duties 3, "Call contexts: SYSTEM vs USER", Rules
- refactor(core) client services over the service routes, settings and status from the service — README › "What the
  client is" (settings, status), "Routes", "What moved to the server"; ledger
- feat(content) bytes always pass the host (content URL, `stream` / `x-accel`, uploads, working-copy byte paths,
  `CLOUDDRIVE_CONTENT_TOKEN_SECRET`) — README › "Bytes through the host", "Host requirements"; SKILL.md › Host duties
  2, 6, Rules, Troubleshooting; AGENTS.md › Bytes
- refactor(agents) agent store, finder, sink, eval participant, file source and tools over the service; own drive by
  `agentSpace:<id>` — README › "Agent part"; `references/agent-part.md`; `references/browser-file-sink.md`; SKILL.md ›
  "The agent part — short"
- feat(external) mirror tables without foreign keys, bytes in the service under `external:<…>`, outbox and feed —
  README › "External drives in the file manager"; `references/external-drives-and-search.md`; SKILL.md › "Connected
  drives — short"
- feat(web) types with principal keys, `spaceKey`, `ownerPrincipalKey`, `changeSeq` — README › Upgrade step 7;
  `web/README.md` › Drive screen (0.10 paragraph, added by this pass)
- fix(remote) `#[Exclude]` on `DriveCallContextSigner` / `DriveServiceResponse` — internal wiring fix, nothing for a
  host to do; both types named in README › "Types of the client"
- fix(feed) one bad event no longer stops the feed (savepoints, `failingEventCursor`, `failedAttempts`,
  `MAX_EVENT_ATTEMPTS`, purge listeners in savepoints, cursor only forward) — README › "Change feed and outbox";
  SKILL.md › Rules, Troubleshooting
- feat(feed) feed epoch, halt, `app:clouddrive:feed:reset-cursor` — README › "Epoch and halt", "Restore drill";
  SKILL.md › Host duties 4, Troubleshooting; description ("the feed halts after a service restore",
  "feed:reset-cursor")
- feat(remote) 409 reasons as `DriveServiceConflictException::REASON_*` — SKILL.md › Troubleshooting
- fix(remote) unknown route / method = `DriveServiceProtocolException` — README › Restore drill (last paragraph);
  SKILL.md › Troubleshooting
- feat(remote) `serviceRelease` on every refusal — README › Restore drill (last paragraph); SKILL.md › Troubleshooting
- refactor(host transactions) `runInTransaction()` / `runInSavepoint()` forward `mixed ...$arguments` — README ›
  "Change feed and outbox" (added by this pass)
- fix(transfers) re-links in one host transaction, a throw keeps the transfer PREPARED — README › Routes, Bulk (added
  by this pass); SKILL.md › Rules
- fix(remote) no URL or query in an error — README › "Bytes through the host" (working copies); SKILL.md › Rules;
  outbox `lastError` in README › Outbox
- fix(remote) URLs resolve to the service path again (`resolveServicePath()`) — README › working copies; SKILL.md ›
  Troubleshooting
- feat(remote) `runnerBaseUrl`, `extraHeaders`, client certificate — README › Install 2–3, working copies; SKILL.md ›
  Host duties 2, Troubleshooting
- fix(locks) feed and outbox refresh their lock — README › Feed, Outbox; SKILL.md › Host duties 4
- fix(outbox) entries of one path keep their order (`heldBackCount`) — README › Outbox; SKILL.md › Rules
- fix(rights) a provider's SHARED audience is never lifted — README › "What the client is" (audience); SKILL.md ›
  Rules "A partner stays a partner" (both added by this pass)
- fix(rights) impersonation reaches context, outbox, history and content tokens (`g`, `actingAccountId`,
  `ANONYMOUS_PRINCIPAL_KEY`) — README › audience bullet and Downloads (added by this pass); "Hooks of the host"
- fix(agents) the browser sink refuses an unresolved operator — `references/browser-file-sink.md` (added by this
  pass); ledger › ddd-agent-browser
- test: unit suite without a server, integration suite against the real server — README › Tests; SKILL.md ›
  Troubleshooting
- feat(remote) `REASON_UPLOAD_COMPLETED` / fix(content) 409 on a PUT after the completion — README › Uploads;
  SKILL.md › Troubleshooting (both added by this pass)
- fix(content) `x-accel` answers as `application/octet-stream` (`ACCEL_CONTENT_TYPE`) — README › Downloads table;
  SKILL.md › Troubleshooting (both added by this pass)
- test: the bootstrap removes `CLOUDDRIVE_*` — README › Tests (added by this pass)
- refactor(working copies) `completeStagedBlob()` takes `ObjectStorageUploadedParts` — README › working copies
  (added by this pass)
- refactor: tuples became value objects (`DriveUploadPartRange(s)`, `DriveUploadTarget`, `DriveFilePath`,
  `DriveSpaceAnswer` / `DriveSpacesAnswer`, `DriveNodeWriteAnswer`, `DriveReleasedBlob`, `DriveNodeListPage`,
  `DriveServiceRequestParts`) — README › "Types of the client"
- refactor: no closures in regular methods (`runAsSystem()` / `runSystemRoute()` forward arguments; shared helpers of
  `DriveServiceClient`) — internal; README › call contexts names `runAsSystem($job, $callback)`, the forwarding is in
  the method docblocks

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `AgentDriveServiceCallsService` | src/Domain/CloudDrive/Services/AI/AgentDriveServiceCallsService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `DBDriveFeedConsumerCursor` | src/Domain/CloudDrive/Repo/DB/Feed/DBDriveFeedConsumerCursor.php | left out: DB* |
| `DBDriveFeedConsumerCursors` | src/Domain/CloudDrive/Repo/DB/Feed/DBDriveFeedConsumerCursors.php | left out: DB* |
| `DBDriveOutboxEntries` | src/Domain/CloudDrive/Repo/DB/Outbox/DBDriveOutboxEntries.php | left out: DB* |
| `DBDriveOutboxEntry` | src/Domain/CloudDrive/Repo/DB/Outbox/DBDriveOutboxEntry.php | left out: DB* |
| `DriveCallContext` | src/Domain/CloudDrive/Entities/Contexts/DriveCallContext.php | README.md |
| `DriveCallContextProvider` | src/Domain/CloudDrive/Services/DriveCallContextProvider.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveCallContextProviderContractTestCase` | src/Domain/CloudDrive/Testing/DriveCallContextProviderContractTestCase.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveCallContextProviderService` | src/Domain/CloudDrive/Services/DriveCallContextProviderService.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveCallContextSigner` | src/Domain/CloudDrive/Services/Remote/DriveCallContextSigner.php | README.md |
| `DriveCallContextsService` | src/Domain/CloudDrive/Services/DriveCallContextsService.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveChangeEventPayload` | src/Domain/CloudDrive/Entities/Changes/DriveChangeEventPayload.php | README.md |
| `DriveExternalContentDelivery` | src/Domain/CloudDrive/Entities/External/DriveExternalContentDelivery.php | README.md |
| `DriveExternalUpload` | src/Domain/CloudDrive/Entities/External/DriveExternalUpload.php | README.md |
| `DriveFeedConsumeResult` | src/Domain/CloudDrive/Entities/Feed/DriveFeedConsumeResult.php | README.md |
| `DriveFeedConsumerCursor` | src/Domain/CloudDrive/Entities/Feed/DriveFeedConsumerCursor.php | README.md |
| `DriveFeedConsumerCursors` | src/Domain/CloudDrive/Entities/Feed/DriveFeedConsumerCursors.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveFeedConsumerService` | src/Domain/CloudDrive/Services/Feed/DriveFeedConsumerService.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveFeedEventUnit` | src/Domain/CloudDrive/Entities/Feed/DriveFeedEventUnit.php | README.md |
| `DriveFilePath` | src/Domain/CloudDrive/Entities/Nodes/DriveFilePath.php | README.md |
| `DriveFileVersionState` | src/Domain/CloudDrive/Entities/Versions/DriveFileVersionState.php | README.md |
| `DriveFileVersionStates` | src/Domain/CloudDrive/Entities/Versions/DriveFileVersionStates.php | README.md |
| `DriveFileWriteFields` | src/Domain/CloudDrive/Entities/Versions/DriveFileWriteFields.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveHostTransactionsService` | src/Domain/CloudDrive/Services/Outbox/DriveHostTransactionsService.php | AGENTS.md |
| `DriveHostUrlsService` | src/Domain/CloudDrive/Services/Content/DriveHostUrlsService.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveNodeDetails` | src/Domain/CloudDrive/Entities/Nodes/DriveNodeDetails.php | README.md |
| `DriveNodeListPage` | src/Domain/CloudDrive/Entities/Nodes/DriveNodeListPage.php | README.md |
| `DriveNodeWriteAnswer` | src/Domain/CloudDrive/Entities/Versions/DriveNodeWriteAnswer.php | README.md |
| `DriveOutboxEntries` | src/Domain/CloudDrive/Entities/Outbox/DriveOutboxEntries.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveOutboxEntry` | src/Domain/CloudDrive/Entities/Outbox/DriveOutboxEntry.php | README.md |
| `DriveOutboxSendResult` | src/Domain/CloudDrive/Entities/Outbox/DriveOutboxSendResult.php | README.md |
| `DriveOutboxService` | src/Domain/CloudDrive/Services/Outbox/DriveOutboxService.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveReleasedBlob` | src/Domain/CloudDrive/Entities/Blobs/DriveReleasedBlob.php | README.md |
| `DriveRemoteEntity` | src/Domain/CloudDrive/Repo/Remote/DriveRemoteEntity.php | README.md |
| `DriveRemoteEntitySet` | src/Domain/CloudDrive/Repo/Remote/DriveRemoteEntitySet.php | README.md |
| `DriveRemoteRepo` | src/Domain/CloudDrive/Repo/Remote/DriveRemoteRepo.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveRestoreGrant` | src/Domain/CloudDrive/Entities/Content/DriveRestoreGrant.php | README.md |
| `DriveScopeGrant` | src/Domain/CloudDrive/Entities/Contexts/DriveScopeGrant.php | README.md |
| `DriveScopeGrants` | src/Domain/CloudDrive/Entities/Contexts/DriveScopeGrants.php | README.md |
| `DriveServiceBadRequestException` | src/Domain/CloudDrive/Exceptions/DriveServiceBadRequestException.php | README.md |
| `DriveServiceBodyStream` | src/Domain/CloudDrive/Services/Remote/DriveServiceBodyStream.php | README.md |
| `DriveServiceCallsTrait` | src/Domain/CloudDrive/Services/Remote/DriveServiceCallsTrait.php | README.md |
| `DriveServiceClient` | src/Domain/CloudDrive/Services/Remote/DriveServiceClient.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveServiceConflictException` | src/Domain/CloudDrive/Exceptions/DriveServiceConflictException.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveServiceDelivery` | src/Domain/CloudDrive/Entities/Content/DriveServiceDelivery.php | README.md |
| `DriveServiceErrorTrait` | src/Domain/CloudDrive/Exceptions/DriveServiceErrorTrait.php | README.md |
| `DriveServiceForbiddenException` | src/Domain/CloudDrive/Exceptions/DriveServiceForbiddenException.php | README.md |
| `DriveServiceNotFoundException` | src/Domain/CloudDrive/Exceptions/DriveServiceNotFoundException.php | README.md |
| `DriveServiceProtocolException` | src/Domain/CloudDrive/Exceptions/DriveServiceProtocolException.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveServiceRequestParts` | src/Domain/CloudDrive/Entities/Remote/DriveServiceRequestParts.php | README.md |
| `DriveServiceResponse` | src/Domain/CloudDrive/Services/Remote/DriveServiceResponse.php | README.md |
| `DriveServiceSettings` | src/Domain/CloudDrive/Entities/Settings/DriveServiceSettings.php | README.md |
| `DriveServiceSettingsService` | src/Domain/CloudDrive/Services/DriveServiceSettingsService.php | README.md |
| `DriveServiceStatus` | src/Domain/CloudDrive/Entities/Settings/DriveServiceStatus.php | README.md |
| `DriveServiceStatusService` | src/Domain/CloudDrive/Services/DriveServiceStatusService.php | .claude/skills/ddd-module-clouddrive-specialist/references/scan-and-malware-scanners.md |
| `DriveServiceUnavailableException` | src/Domain/CloudDrive/Exceptions/DriveServiceUnavailableException.php | README.md |
| `DriveSinkWriteResult` | src/Domain/CloudDrive/Entities/AI/Browser/DriveSinkWriteResult.php | README.md |
| `DriveSpaceAnswer` | src/Domain/CloudDrive/Entities/Spaces/DriveSpaceAnswer.php | README.md |
| `DriveSpaceKindSettings` | src/Domain/CloudDrive/Entities/Settings/DriveSpaceKindSettings.php | README.md |
| `DriveSpaceKindSettingsList` | src/Domain/CloudDrive/Entities/Settings/DriveSpaceKindSettingsList.php | README.md |
| `DriveSpacesAnswer` | src/Domain/CloudDrive/Entities/Spaces/DriveSpacesAnswer.php | README.md |
| `DriveStagedBlobUpload` | src/Domain/CloudDrive/Entities/Uploads/DriveStagedBlobUpload.php | README.md |
| `DriveSystemFolderSettings` | src/Domain/CloudDrive/Entities/Settings/DriveSystemFolderSettings.php | README.md |
| `DriveSystemFolderSettingsList` | src/Domain/CloudDrive/Entities/Settings/DriveSystemFolderSettingsList.php | README.md |
| `DriveUploadBytesService` | src/Domain/CloudDrive/Services/Content/DriveUploadBytesService.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveUploadPartRange` | src/Domain/CloudDrive/Entities/Uploads/DriveUploadPartRange.php | README.md |
| `DriveUploadPartRanges` | src/Domain/CloudDrive/Entities/Uploads/DriveUploadPartRanges.php | README.md |
| `DriveUploadTarget` | src/Domain/CloudDrive/Entities/Uploads/DriveUploadTarget.php | README.md |
| `ExternalDriveBlobsService` | src/Domain/CloudDrive/Services/AI/External/ExternalDriveBlobsService.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `RemoteDriveActivityEvent` | src/Domain/CloudDrive/Repo/Remote/Activities/RemoteDriveActivityEvent.php | left out: RemoteDrive* |
| `RemoteDriveActivityEvents` | src/Domain/CloudDrive/Repo/Remote/Activities/RemoteDriveActivityEvents.php | left out: RemoteDrive* |
| `RemoteDriveBlob` | src/Domain/CloudDrive/Repo/Remote/Blobs/RemoteDriveBlob.php | left out: RemoteDrive* |
| `RemoteDriveBlobs` | src/Domain/CloudDrive/Repo/Remote/Blobs/RemoteDriveBlobs.php | left out: RemoteDrive* |
| `RemoteDriveChangeEvent` | src/Domain/CloudDrive/Repo/Remote/Changes/RemoteDriveChangeEvent.php | left out: RemoteDrive* |
| `RemoteDriveChangeEvents` | src/Domain/CloudDrive/Repo/Remote/Changes/RemoteDriveChangeEvents.php | left out: RemoteDrive* |
| `RemoteDriveFileVersion` | src/Domain/CloudDrive/Repo/Remote/Versions/RemoteDriveFileVersion.php | left out: RemoteDrive* |
| `RemoteDriveFileVersions` | src/Domain/CloudDrive/Repo/Remote/Versions/RemoteDriveFileVersions.php | left out: RemoteDrive* |
| `RemoteDriveNode` | src/Domain/CloudDrive/Repo/Remote/Nodes/RemoteDriveNode.php | README.md |
| `RemoteDriveNodes` | src/Domain/CloudDrive/Repo/Remote/Nodes/RemoteDriveNodes.php | left out: RemoteDrive* |
| `RemoteDriveSpace` | src/Domain/CloudDrive/Repo/Remote/Spaces/RemoteDriveSpace.php | left out: RemoteDrive* |
| `RemoteDriveSpaces` | src/Domain/CloudDrive/Repo/Remote/Spaces/RemoteDriveSpaces.php | left out: RemoteDrive* |
| `RemoteDriveWorkingCopies` | src/Domain/CloudDrive/Repo/Remote/WorkingCopies/RemoteDriveWorkingCopies.php | left out: RemoteDrive* |
| `RemoteDriveWorkingCopy` | src/Domain/CloudDrive/Repo/Remote/WorkingCopies/RemoteDriveWorkingCopy.php | left out: RemoteDrive* |
| `RemoteDriveWorkingCopyEntries` | src/Domain/CloudDrive/Repo/Remote/WorkingCopies/RemoteDriveWorkingCopyEntries.php | left out: RemoteDrive* |
| `RemoteDriveWorkingCopyEntry` | src/Domain/CloudDrive/Repo/Remote/WorkingCopies/RemoteDriveWorkingCopyEntry.php | left out: RemoteDrive* |

The three new console commands (`app:clouddrive:feed:consume`, `app:clouddrive:outbox:send`,
`app:clouddrive:feed:reset-cursor`; the report's table does not list them) are
named in README › "Change feed and outbox", "Restore drill" and SKILL.md › Host duties 4. The `RemoteDrive*`
repositories are left out with the reason in `knowledge-check.json` (each only names entity class, read route and
answer property); `RemoteDriveNode` is the README's example. The web package adds no export (`web/src/types.ts` fields
only).

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build 0.10; read `git log` / `git diff --stat v0.9.0..HEAD`, the
  `## Unreleased` changelog, README, AGENTS.md, SKILL.md and its eight references, `web/README.md`,
  `docs/client-scope-ledger.md`, and checked named members against `src/` (signatures of the import, copy-origin,
  name-hook and transaction methods; `DriveContentToken`, `DriveCallContext::ANONYMOUS_PRINCIPAL_KEY`,
  `DriveContentStreamsService::ACCEL_CONTENT_TYPE`, `DriveCallContextsService::resolveAudience()`,
  `CloudDriveBrowserFileSinkService::buildOperatorContext()`, `tests/bootstrap.php`), the server's `docs/api.md`
  (route ids B–L used by the changelog and the ledger) and the sibling packages ddd-agents, ddd-agent-sandbox,
  ddd-agent-browser.
- Skills new or updated, their `description` triggers: no new skill. `ddd-module-clouddrive-specialist` (metadata
  version 0.10.0, already rewritten for the client model): this pass added "feed:reset-cursor", "upgrading a host
  from 0.9", "a drive call answers … 409", "a gateway in front of the service", "the feed halts after a service
  restore", "a file stays BLOCKED" (routes to the scan pointer), and shortened to 1017 characters (was 1024), no `#`,
  double-quoted.
- References and READMEs updated by this pass: README (partner audience never lifted, impersonation and content token
  `g`, `x-accel` content type, 409 `UPLOAD_COMPLETED`, `completeStagedBlob()` with `ObjectStorageUploadedParts`,
  transaction runners with `...$arguments`, synchronous transfer re-links, test bootstrap, upgrade step 8 for the
  agent packages); SKILL.md (rule "A partner stays a partner", 409 `UPLOAD_COMPLETED` and the `x-accel` charset in
  Troubleshooting); `references/browser-file-sink.md` (unresolved operator refused); `web/README.md` (principal keys
  and new `DriveSpace` fields of 0.10; no URL or token of the drive service reaches the browser).
- Stale knowledge removed: `docs/client-scope-ledger.md` named a host application's own routes, folder lookups, file
  tools, exports and commands and referred to a contract section and a numbered decision; now neutral, with the
  column "Service" explained as the route ids of the server's `docs/api.md`. Its ddd-agent-browser note said the
  browser download still switched rights off and needed a change there; the browser package resolves the operator
  and the sink writes under the operator's context (`buildOperatorContext()`, innermost). Staged upload and restore
  URLs are absolute on `service.runnerBaseUrl` (default the service URL), not always on `CLOUDDRIVE_SERVER_BASE_URL`.
  SKILL.md and AGENTS.md referred to "the contract"; now the service API (docs/api.md, docs/openapi.yaml of the
  server package). The 0.9 names that remain (DriveSpaceRightsExtension, DriveSpaceRightsContractTestCase, DBDriveSpace,
  AgentSpaceDriveSpaces, app:drive:*, the drive transports) appear only as plain text in "What moved to the server" and
  the upgrade steps, as what a host removes.
- Packages that link here (read only, findings for their maintainers): ddd-agent-sandbox `README.md` still says the
  drive store needs `mgamadeus/ddd-clouddrive` "^0.3.1 or ^0.4" in its feature list, while its composer.json and the
  "Drive store" section require ^0.10; ddd-agents `config/app/AI/Skills/Agent/Connections/Files.md` names "World
  files", an application's term, in a public skill text. ddd-agent-browser's web-downloads reference matches 0.10
  (operator's USER context).
- Source findings left for the maintainer: `DriveBlobsService::completeStagedBlob()` still takes `?array $partEtags`
  (the struct-shaped rows the changelog says became `ObjectStorageUploadedParts` on `DriveWorkingCopiesService`); the
  docblock of `DriveCallContextsService::runAsSystem()` gives a host's job name as its example.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "We are on ddd-clouddrive 0.9 — what must the host change to move to 0.10?" → `ddd-module-clouddrive-specialist`
     (description: "upgrading a host from 0.9"); README › Upgrade from 0.9, the mirror-table step 5.
  2. "Every drive call answers 401 after the deploy" → same skill ("a drive call answers 401"); Troubleshooting,
     Host duties 2 (credential, host id, context key).
  3. "How do I give a partner team access to one space without letting them write a locked one?" → same skill
     ("granting a team or partner access"); README › call contexts (SHARED never lifted), Routes (partner controller).
  4. "Downloads through nginx arrive with a wrong content type / how do I set up x-accel?" → same skill ("setting up
     x-accel"); README › Downloads table, Host requirements; SKILL.md › Troubleshooting.
  5. "The feed consumer ends with CURSOR_FROM_OTHER_EPOCH after the drive database was restored" → same skill ("the
     feed halts after a service restore", "feed:reset-cursor"); README › Restore drill.
  6. "The outbox does not send, a connected drive stays after a revoke" → same skill ("the outbox lags"); README ›
     Outbox; SKILL.md › Troubleshooting.
  7. "Our API gateway in front of the drive service needs a header or a client certificate" → same skill ("a gateway
     in front of the service"); README › Install 2.
  8. "A file is BLOCKED / where is clamd configured now?" → same skill ("a file stays BLOCKED") → the scan pointer
     reference → the server's skill `ddd-module-clouddrive-server-specialist`.
  9. "A PUT of the browser's upload answers 409 UPLOAD_COMPLETED" → same skill ("answers … 409"); README › Uploads.
