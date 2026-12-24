# ddd-clouddrive

The host's side of the cloud drive for [mgamadeus/ddd](https://github.com/ddd-framework/ddd): the client of the drive
service `mgamadeus/ddd-clouddrive-server`. Spaces, folders, versioned files, scans and working copies live in that
service (its own database, its own object store, its own workers). This package calls it over HTTP under a call
context the host signs per call, keeps the host's routes (every byte passes the host's backend), its names, labels and
URLs, the imports from other file sources, the mirror of connected drives, the change-feed consumer and the outbox,
and beside [mgamadeus/ddd-agents](https://github.com/ddd-framework/ddd-agents) the agent's drive mount and tools.

Since 0.10.0 (a break): before, this package was the whole drive (own tables, object store, scanner, workers). What
a host changes: [Upgrade from 0.9](#upgrade-from-09-for-a-host).

## What the client is

- **Service client** (`DriveServiceClient`): every JSON call to `/api/drive/*` carries the host's credential
  (`Authorization: Bearer`) and a call context signed for exactly this call (`X-Drive-Context`, an EdDSA JWS with the
  call binding `cb`; a header line from 6 KiB is registered first and sent as `X-Drive-Context-Id`). Mutating calls
  carry `X-Drive-Operation-Key`, stable across the retries of one logical call (`newOperationKey()`,
  `OPERATION_KEY_AUTO`). Retries (`maxAttempts`, waiting `Retry-After` in seconds or the doubled
  `retryBaseDelayMilliseconds`, `DriveServiceClient::computeRetryDelayMilliseconds()`, at most
  `DriveServiceClient::MAX_RETRY_DELAY_MILLISECONDS`, 10 s) on `DriveServiceClient::RETRYABLE_STATUS_CODES` — 429 and 408
  of the service's web gateway (a rate or admission refusal, a body too slow), 502, 503, 504 — and on 409
  `OPERATION_IN_PROGRESS`, only for a call that may be sent again: GET, HEAD, a call with an operation key, a PUT of a
  body in memory or in a seekable stream (sent again from where it started, `DriveServiceClient::findRewindPositionOfContent()`);
  a refusal of the web gateway before the service read the call (`DriveServiceClient::isGatewayRefusalAnswer()`: 429 no
  free slot or over the minute's budget, 503 `GATEWAY_UNAVAILABLE`) is retried and waited for on EVERY call whose body
  can be sent again, a POST without operation key included (the delivery issue E3 of a grid tile; it changed nothing);
  never an iterable body (read once: it fails at its first refusal; the browser file sink sends its parts again on 429,
  408, 5xx and no answer, `CloudDriveBrowserFileSinkService::RETRYABLE_GATEWAY_STATUSES`). A busy or restarting service
  (`DriveServiceClient::WAIT_BUDGET_STATUS_CODES`: 429, 502, 503 but `TENANT_UNAVAILABLE`, 504) is waited for past
  `maxAttempts` with the doubled pause and jitter (`DriveServiceClient::computeTransientRefusalDelayMilliseconds()`) up
  to `transientRefusalWaitSeconds` (20) in a worker or command, `transientRefusalWaitSecondsInWebRequest` (2) in a web
  request (`DriveServiceClient::getTransientRefusalWaitBudgetMilliseconds()`); then the refusal says "busy, nothing was
  changed, retry in N s" and carries the hint (`DriveServiceUnavailableException::isTransientRefusal()`). Which refusals:
  `DriveServiceClient::isWaitedForPastMaxAttempts()`, `DriveServiceClient::isTransientRefusalAnswer()` (also 408),
  `DriveServiceClient::isGatewayRefusalAnswer()` (429 and 503 `DriveServiceClient::REASON_GATEWAY_UNAVAILABLE`: nothing
  was changed; `DriveServiceClient::REASON_TOO_MANY_REQUESTS` is the gateway's 429). Defaults:
  `DriveServiceClient::DEFAULT_TRANSIENT_REFUSAL_WAIT_SECONDS`,
  `DriveServiceClient::DEFAULT_TRANSIENT_REFUSAL_WAIT_SECONDS_IN_WEB_REQUEST`,
  `DriveServiceClient::DEFAULT_TRANSIENT_REFUSAL_RETRY_AFTER_SECONDS` (the hint when the service sent none,
  `DriveServiceClient::getTransientRefusalRetryAfterSeconds()`). Every call names its class for the gateway's slot
  reserves: `DriveServiceClient::HEADER_CALL_CLASS` (`X-Drive-Call-Class`), `DriveServiceClient::CALL_CLASS_INTERACTIVE`
  from a web request, `DriveServiceClient::CALL_CLASS_BACKGROUND` from a worker or command
  (`DriveServiceClient::findCallClass()`); the deliveries of previews (THUMBNAIL, TILE, PREVIEW, a thumbnail read)
  go as `DriveServiceClient::CALL_CLASS_PREVIEW` (`DriveContentStreamsService::findCallClassOfToken()`: on the
  delivery request, the streamed read and, in x-accel mode, as the response header `X-Drive-Call-Class` for nginx,
  copied in the rewrite phase in the internal location: `set $drive_call_class $upstream_http_x_drive_call_class;` and
  `proxy_set_header X-Drive-Call-Class $drive_call_class;` (the one-line form `proxy_set_header X-Drive-Call-Class
  $upstream_http_x_drive_call_class;` sends nothing); a thumbnail read of a connected drive's item too,
  `DriveContentStreamsService::findCallClassOfExternalToken()`). A drive service from 3.15.0 puts the lane into the
  delivery path (`/drive-content/deliveries/preview`), which the X-Accel-Redirect keeps, so the header is only its
  fallback. A service
  that does not know `preview` takes it as interactive; its 503 keeps its `Retry-After`. Every
  other 4xx (401, 403, 411, 413, 415, …) is never retried. A 403 carrying the gateway's `X-Drive-Refusal: 429` / `503`
  (`DriveServiceClient::HEADER_REFUSAL`, mapped by the service's nginx; seen only past it) counts as that status
  (`DriveServiceClient::findEffectiveStatusCode()`). Refusals come back as
  `DriveServiceBadRequestException`, `DriveServiceForbiddenException`, `DriveServiceNotFoundException`,
  `DriveServiceConflictException`, `DriveServiceUnavailableException`, each with `reasonCode`
  (`DriveServiceErrorTrait`); a 404 of a location walk is `DriveLocationNotFoundException`.
  `DriveServiceUnavailableException` (no answer, 5xx, a gateway's 429 / 408, 401, a 403 `TRANSFER_CREDENTIAL`, a
  missing configuration of this host) is a Core `ServiceUnavailableException`: the host's routes answer it as **503**
  (not 500), with `Retry-After` when the service sent one with a 429 or 503
  (`DriveServiceUnavailableException::$retryAfterSeconds`); a missing configuration
  (`DriveServiceUnavailableException::REASON_SERVICE_NOT_CONFIGURED`, `DriveServiceUnavailableException::isServiceNotConfigured()`:
  `CLOUDDRIVE_SERVER_URL`, `CLOUDDRIVE_SERVER_API_KEY`, `CLOUDDRIVE_CONTEXT_PRIVATE_KEY` or the extra headers not set) is a
  setup step: written to the issues log once per process and message at WARNING, never as a CRITICAL issue per
  request. A host's access hook needs no own "not configured" check for it. Their error answer shows
  the service's internals (its release, `serviceStatus`, `serviceRelease`, ids in its sentence) only to an administrator
  (by default SUPERADMIN or ADMIN, as for the rights below) in the INTERNAL audience (`DriveCallContextsService::mayExposeServiceInternals()`, host hook
  `DriveCallContextProviderService::maySeeServiceInternals()`); a partner or a person of a client API gets the sentence
  without release and ids (`DriveServiceClient::applyAnswerAudience()`); the logs keep everything. The service's
  `objectType` values name its derived classes; `DriveServiceClient::mapObjectTypes()` maps them to this package's
  entities. Bytes move only through `requestBytes()` (a bounded body), `openByteStream()` (a streamed download) and
  `sendBytes()` (an upload with the token in `X-Drive-Token`).
- **Call contexts** (`DriveCallContextsService::buildCurrentCallContext()`), fresh for every call:
  - **USER**: the signed-in account through the host's `DriveCallContextProvider` (rights as `unrestrictedRights` and
    `scopeGrants`, rights `DriveScopeGrant::RIGHT_READ`, `RIGHT_WRITE`, `RIGHT_MANAGE`; a right implies the lower ones),
    with the audience of the current mount and the operator behind an agent (`onBehalfOfPrincipalKey`).
  - **SYSTEM** (`system:<job>`, rights not applied by the service): inside `runAsSystem($job, $callback)`, or wherever
    the host switched the entity rights off (`DDDService::deactivateEntityRightsRestrictions()`, job `host`).
    `runWithContext($context, $callback)` runs under a context the host built (an operator's, a test's). With nested
    calls the innermost of `runAsSystem()` / `runWithContext()` wins. Only SYSTEM may create or find spaces by key, set
    scope keys, read the feed, reach connected drives, query across spaces, purge without trash and erase a space;
    a USER call there answers 403 `SYSTEM_ONLY`.
  - Audience: `runWithAudience()` / `setCurrentAudience()` (`DriveCallContext::AUDIENCE_SHARED` for the partner
    mount; the controller trait sets it from `getDriveAudience()`). A SHARED audience the provider gives an account
    (a partner login) is never lifted: no mount, `setCurrentAudience()`, `runAsSystem()`, rights switch, outbox entry
    or content token turns it into INTERNAL, so the service applies a space's write lock to every call of that
    account (`DriveCallContextsService::resolveAudience()`). Operator: `setOnBehalfOfPrincipalKey()`, or a same-path
    override of `findOnBehalfOfPrincipalKey()`; the provider's impersonation (a staff member acting for an account,
    `onBehalfOfPrincipalKey`) reaches the call context, the outbox claims, the history and the content tokens.
    Nobody signed in is `DriveCallContext::ANONYMOUS_PRINCIPAL_KEY`. A worker calls `reset()` between two jobs.
- **Rights are the service's.** It answers 404 when the context cannot read a space or node and 403 when it reads but
  lacks WRITE or MANAGE. A space has a unique `spaceKey` and scope keys; a grant matches a scope key (a key ending in
  `:*` by prefix). The host decides that a space exists (`DriveSpacesService::findOrCreateSpaceByKey()`, SYSTEM) and
  which keys it carries (`replaceScopeKeys()`, SYSTEM).
- **The default provider** (`DriveCallContextProviderService`): an administrator of every resource
  (`Account::isAdminWithAccessToAllResources()`: SUPERADMIN, or ADMIN; not a tenant's own admin role) holds READ, WRITE
  and MANAGE on every space; any other account READ and WRITE on its own drive's scope key
  (`buildOwnDriveScopeKey()`, `agentDrive:account:<id>`); nobody signed in holds nothing. A host overrides the service
  at the same path (`App\Domain\CloudDrive\Services\DriveCallContextProviderService`) and runs a subclass of
  `DriveCallContextProviderContractTestCase` against it (no database, no service needed). Emptying the trash and
  purging trashed entries need MANAGE; a host lets a writer do it without MANAGE with the grant
  `DriveScopeGrant::create([$scopeKey], [DriveScopeGrant::RIGHT_WRITE], canEmptyTrash: true)` (or
  `DriveScopeGrant::RIGHT_EMPTY_TRASH` in the rights), per scope key: it travels as `canEmptyTrash` in the context and
  opens nothing else of MANAGE (space settings, limits, `includeSystem`'s default). The space item answers it as
  `canEmptyTrash` (`DriveSpaceListItem::canEmptyTrash()` also true with `canManage`). Needs clouddrive-server
  0.4.0; an older service ignores the key and keeps needing MANAGE.
- **Remote repositories.** The drive's entities bind `LazyLoadRepo` with `DriveRemoteRepo::TYPE` (`'REMOTE'`, equal to
  Core's REMOTE type of mgamadeus/ddd 3.53.0) and a repository below `Repo\Remote\` (`DriveRemoteEntity`,
  `DriveRemoteEntitySet`, e.g. `RemoteDriveNode`). Loading by id and lazy relations go through Core's normal path to
  the service's read route; a 404 is null. Writes never go through a repository: the client services call the
  mutating routes. No Doctrine model, no table and no foreign key of the drive's entities exists in a host; a host
  table holding `driveSpaceId` or `driveNodeId` keeps the id without a foreign key.
- **The service's settings** a client needs (space kinds with labels and limits, system folders, working-copy
  exclusions, transfer sizes) come from `GET /settings` (`DriveServiceSettingsService`, cached
  `DriveServiceSettingsService::CACHE_SECONDS`); its health from `GET /system/status`
  (`DriveServiceStatusService::findStatus()`, SYSTEM).

### Types of the client

| Type | What it is |
|---|---|
| `DriveCallContext`, `DriveScopeGrant`, `DriveScopeGrants` | the claims of one call (mode, principal, audience, `unrestrictedRights`, `scopeGrants`) |
| `DriveCallContextSigner` | signs a context as a compact JWS (EdDSA with ext-sodium, `kid`, `iss`, `aud` `clouddrive-service`, at most 60 s, `cb`) |
| `DriveServiceResponse` | one answer: status, headers, the decoded body (types already mapped) or the bytes of a byte route |
| `DriveServiceCallsTrait` | for client services: `readFromService()`, `writeToService()` (an operation key stable across retries), `runAsSystem()` |
| `DriveServiceSettings`, `DriveSpaceKindSettings` / `DriveSpaceKindSettingsList`, `DriveSystemFolderSettings` / `DriveSystemFolderSettingsList` | the service's settings (`GET /settings`) |
| `DriveServiceStatus` | the service's health; `isReachable` false with `problem` when it did not answer |
| `DriveNodeDetails`, `DriveNodeListPage` | one node as the service answers it (path, ancestors, versions, copy origin, `isConflict`); one page of a node list with its cursor or continuation |
| `DriveFileVersionState` / `DriveFileVersionStates` | a version with its blob's state, what a caller polls (blobs themselves are SYSTEM only) |
| `DriveServiceDelivery` | a 60-second internal delivery path of the service; never a browser's URL |
| `DriveRestoreGrant`, `DriveStagedBlobUpload` | the byte paths and working-copy tokens a sandbox runner uses (restore read; staged upload) |
| `DriveChangeEventPayload` | the payload of `TRANSFER_PREPARED` and `SPACE_ERASED` in the feed |
| `DriveFeedConsumeResult`, `DriveOutboxSendResult` | what one run of the feed consumer or the outbox sender did |
| `DriveExternalUpload`, `DriveExternalContentDelivery` | an upload into a connected drive's blob (the token stays with the host); what the content route serves for an external item |
| `DriveSinkWriteResult` | what one write of the browser's file sink did (file, version, or the lost compare and set) |
| `DriveSpaceAnswer`, `DriveSpacesAnswer` | one space or several as the service answered them: the space(s) and their list items (names, usage); null when not readable |
| `DriveNodeWriteAnswer` | the answer of a file write (complete, copy): the written node, or the current one when the compare and set was lost |
| `DriveReleasedBlob` | a released blob of a space with a hash, and the live files whose current version holds it |
| `DriveUploadTarget`, `DriveUploadPartRange` / `DriveUploadPartRanges` | where the host streams an upload's bytes (the service's byte path and its upload token); the parts of an upload sent in parts, each with its byte range |
| `DriveFilePath` | a file path split into its folder path and the file name |
| `DriveServiceRequestParts`, `DriveServiceBodyStream` | a host request split into the query and the body fields for the service; the body of a byte answer passed on to the reader chunk by chunk |
| `DriveFeedEventUnit` | one unit of a feed page the consumer handles in its own savepoint (a `TRANSFER_PREPARED` event or a run of `PURGED` events) |

The remote repositories (`RemoteDrive*` below `Repo\Remote\`, one per entity and set) carry only the entity class,
the read route and the answer's property.

### What moved to the server

Ingest, hashing, type detection, malware scan (clamscan, clamd, `stateReasonCode`, rescans), the transports
`drive_ingest`, `drive_ingest_bulk`, `drive_render`, `drive_transfer` and their handlers, Office renditions,
SVG copies, the text merge of working copies, type policies, space kinds and system folders, retention and sweeps,
access events, the object store and its credentials, the drive's tables and the commands app:drive:maintain,
app:drive:spaces:create, app:drive:backfill-content-types, app:drive:reconcile and app:drive:schema:apply. Config
there: `config/app/CloudDrive/Server/` (`settings.php`, `spaceKinds.php`, `typePolicies.php`, key
`CloudDrive.Server.*`). Read the server package's `README.md`, `AGENTS.md` and `docs/operations.md` (environment,
keys and credentials, workers, monitoring, commands) and its skill `ddd-module-clouddrive-server-specialist`.

### What the client keeps

- The routes of the drive screen, the partner mount, connected drives and the content URL (forwarding traits: same
  paths and DTOs as 0.9, the service checks the rights), names beside principal keys (`DriveActorNamesService`), the
  host's URLs (`DriveHostUrlsService`), labels and order of spaces, mount names.
- The file source `drive` and imports from other sources (`CloudDriveFileSourceService`, `DriveImportsService`).
- Connected drives: the binding, mirror and rendition tables (`Repo\DB\External\`) and every provider call.
- The change-feed consumer and the outbox with their tables and commands.
- The agent part (store, mounts, tools, widgets, browser sink, eval scratch drives).

### A multi-tenant drive service

The drive service (from `mgamadeus/ddd-clouddrive-server` 3.0) can serve several hosts, each a tenant with its own
database and bucket; the service credential selects the tenant. **No host step and no new setting:** the same
environment (`CLOUDDRIVE_SERVER_URL`, `CLOUDDRIVE_SERVER_API_KEY`, the context key) points at the shared service with
the credential the platform issued for the tenant; the client works against a single-tenant service 2.x unchanged.
What the client handles:

- **503 `TENANT_UNAVAILABLE`** (the tenant's database unreachable, its breaker open, its secrets changing): the
  exception `DriveTenantUnavailableException` (a subclass of `DriveServiceUnavailableException`, so every catch of
  that class still catches it; `reasonCode` `TENANT_UNAVAILABLE`, `retryAfterSeconds` from `Retry-After`, the host's
  own routes answer it as 503 with that `Retry-After`). Transient, but never sent again inside the call
  (`DriveServiceClient::isRetriedWithinTheCall()`, `DriveServiceClient::isTenantUnavailableAnswer()`,
  `DriveServiceClient::parseRetryAfterSeconds()`): the service keeps the tenant out for
  at least half a minute and probes it itself. The outbox ends its run after the first such answer (that entry waits
  for its backoff or `Retry-After`, the longer; `DriveOutboxSendResult::$isTenantUnavailable`; a worker pauses at
  least `RETRY_BASE_SECONDS`); the feed consumer reads nothing, a cron run ends with failure naming
  `TENANT_UNAVAILABLE`, a worker says so once and waits (`DriveFeedConsume::computeTenantUnavailablePauseSeconds()`,
  at least `MIN_TENANT_UNAVAILABLE_SLEEP_SECONDS`). Not the same as `SERVICE_NOT_CONFIGURED`
  (`DriveServiceUnavailableException::REASON_SERVICE_NOT_CONFIGURED`: this host's configuration is missing, nothing was
  sent; `DriveServiceUnavailableException::REASON_SERVICE_UNREACHABLE` = no answer) nor a 503 of the web gateway without that reason (another pod takes the retry at once: retried as before).
  The context registration (A1, a large call context) is a call of its own: its 503 `TENANT_UNAVAILABLE` keeps its
  `Retry-After` too, and the call itself is not sent.
- **403 `TRANSFER_CREDENTIAL`** (`DriveServiceClient::isTransferCredentialAnswer()`): `CLOUDDRIVE_SERVER_API_KEY` holds
  a credential of kind `TRANSFER`, the one made for the sandbox broker's transfer role (it reaches only the working-copy
  byte routes). A configuration error of the host, not a right the caller lacks: `DriveServiceUnavailableException`
  with `DriveServiceUnavailableException::REASON_TRANSFER_CREDENTIAL` (503 on the host's routes, no `Retry-After`: it needs a fix, not time; never sent again); the
  message names the variable; outbox entries wait for the fix as on a 401 (an erase is never given up for it). Put
  the host's own credential there; the `TRANSFER` one belongs into the broker's tenant
  file only.
- **Scan verdicts are the outcome only:** a multi-tenant service answers `stateReasonCode` (`SCAN_INFECTED`,
  `SCAN_TOO_LARGE`, `SCAN_FAILED`, …) and the scan status, never the scanner's finding (signature name) or its words:
  `stateReason`, `DriveNodeListItem::$latestVersionStateReason` and `DriveFileVersionListItem::$scanDetail` may be
  empty. People read `DriveBlob::findReadableStateReason()` / `DriveBlob::buildReadableStateReason()` (the reason text where a single-tenant service still sends
  one, else `DriveBlob::STATE_REASON_TEXTS_BY_CODE`; the browser sink's quarantine line
  `CloudDriveBrowserFileSinkService::describeFindingOfBlob()` says "malware"); code reads the code only.
- **Rescans are queued:** D3 answers once the scan is queued as an ingest job; a PENDING answer (or `isQueued` true
  beside a state the job has not changed yet) is PENDING for the caller (`DriveBlob::findStateOfRescanAnswer()`), so
  `rescanDriveFileVersion` says the scan runs again and the result comes later, never "failed again". The intake of an upload
  INTO a connected drive (our scan before the bytes go to the provider) waits for the verdict (20 s,
  `DriveImportsService::DEFAULT_SCAN_WAIT_SECONDS`; `ExternalDriveBlobsService::ingestBlobWaitingForVerdict()`); a scan still
  queued then answers the completion with `uploadState` PENDING (`reasonCode` SCAN_PENDING, `retryAfterSeconds`) and
  keeps the upload: the same completion sent again writes it once the scan released it (since 2.32.0; before, the
  upload was refused and purged). A copy from our drive into a connected one still refuses such a file (copy it
  again). Every write into our drive answers before its scan (PENDING until released).
- **Tokens stay opaque:** delivery, upload and working-copy tokens the service mints (per tenant, with its claim `tn`)
  are passed through unread; the host's own content URLs are its purpose JWTs as before. The sandbox's transfer
  proxy reaches the working-copy routes with a credential of kind `TRANSFER` of the same tenant (broker tenant file,
  `drive.credentialFile`), never with the host's credential.

## Install

```bash
composer require mgamadeus/ddd-clouddrive
```

Needs PHP 8.3 with `ext-sodium`, `mgamadeus/ddd` 4.0, `symfony/http-client`; beside the agent
`mgamadeus/ddd-agents` 2.19.0 or newer (2.x and 3.x) and `mgamadeus/ddd-agent-browser` 0.7 (`conflict` in
`composer.json`; the npm side takes `@mgamadeus/ddd-agents` 0.17 or newer up to 3.x, an optional peer `>=0.17.0 <4`). The drive service
must be `mgamadeus/ddd-clouddrive-server` 0.2.0 or newer (the list parameters with C18, the family counts C19, the
archive routes E5–E7 and K18, the copy G6), 0.3.2 for `DriveSpacesService::findSpacesByScopeKeys()`, 0.4.0 for
picture facts, file origins and the `origin` filter, `canEmptyTrash` and a card's `parentNodeId` / `aiImageKind` (an
older one leaves them null and keeps needing MANAGE to empty the trash); its lists sort names with its `drive_natural`
collation.

1. **The drive service runs** (package `mgamadeus/ddd-clouddrive-server`, deployed on its own). It hands the host a
   credential, registers the host's context public key under its key id and knows the host's id.
2. **Environment** (secrets and platform values, read from the environment only, never from the config file;
   formats in the server's operations sheet › Keys and credentials):

   | Variable | Value |
   |---|---|
   | `CLOUDDRIVE_SERVER_URL` | the service's internal address, e.g. `http://clouddrive-server.<namespace>.svc.cluster.local:8080` |
   | `CLOUDDRIVE_SERVER_API_KEY` | the host's credential, base64url, 43 characters (the host's nginx reads the same variable in `x-accel` mode) |
   | `CLOUDDRIVE_CONTEXT_KEY_ID` | the `kid` of the context key, `[A-Za-z0-9._-]{1,64}` (replaced together with the key) |
   | `CLOUDDRIVE_CONTEXT_PRIVATE_KEY` | the Ed25519 seed: 32 raw bytes in standard base64 (44 characters), no PEM; the service holds the public key in `CLOUDDRIVE_CONTEXT_PUBLIC_KEYS` |
   | `CLOUDDRIVE_RUNNER_URL` | optional: the URL the sandbox runner reaches the service at (staged uploads, restore grants); default the service URL |
   | `CLOUDDRIVE_SERVER_CLIENT_CERT_FILE` / `CLOUDDRIVE_SERVER_CLIENT_KEY_FILE` | optional: PEM paths of a client certificate for a gateway in front of the service (`local_cert` / `local_pk`) |
   | `APP_SECURITY_JWT_SIGNING_KEY` | Core's JWT base key (already set for logins); the host's content URLs are JWTs signed with a key derived from it per purpose (`clouddrive.content`, `clouddrive.external`, `clouddrive.archive`). At least 16 characters and a secret (an HMAC secret or the private key, never a public key or certificate: Core refuses one), no fallback to `APP_SECRET`: without it minting or reading a content URL fails. Every pod that mints or serves content URLs needs the same value; rotating it invalidates open content URLs with the logins |

   `DriveServiceClient::ENVIRONMENT_VARIABLES` names the variables. **Settings** (`config/app/CloudDrive/settings.php`,
   never read from the environment): `service.hostId` (the host deployment's id, the `iss` of every context, e.g.
   `myapp`), timeouts and retries, `service.extraHeaders` (headers on every call for a gateway in front of the service,
   name → value; values are never logged), `service.extraHeaderEnvironmentVariables` (name → the environment variable
   that holds a secret header value, e.g. a gateway token), `content.deliveryMode` (`stream`, the default, or
   `x-accel`) and `content.accelInternalPrefix` (the internal nginx location for `x-accel`, default `/internal/drive`).
   The service API names the `content` block `CloudDrive.content`; in this package it lives in
   `CloudDrive.settings.content`.
3. **Settings** (`config/app/CloudDrive/settings.php`; the host's file replaces the module's, copy the keys you keep):
   `service` (`url`, `credential`, `hostId`, `contextKeyId`, `contextSigningKey`, `timeoutSeconds` 30 (idle and
   connect timeout of one call), `maxDurationSeconds` 0 (total time of one call, 0 = unlimited), `maxAttempts`
   3, `retryBaseDelayMilliseconds` 200, `transientRefusalWaitSeconds` 20, `transientRefusalWaitSecondsInWebRequest` 2,
   `transientRefusalRetryAfterSeconds` 5, `requestBudgetPerMinute` 600 (0 = none), `readMemoEnabled` true (repeated
   reads of the same caller answered from the process for a few seconds, emptied by every write and, beside ddd-agents
   2.19.0, at every agent step start and fork join; never working copies; false = the strict mode),
   `readMemoSecondsByRoute` (route template → seconds, 0 removes a route; defaults
   `DriveServiceClient::DEFAULT_READ_MEMO_SECONDS_BY_ROUTE`), `contextLifetimeSeconds` 30, at most 60, `runnerBaseUrl`, `extraHeaders`,
   `clientCertificatePath`, `clientKeyPath`), `agentFileSink` (`maxConcurrentWrites` 4, `writeSlotWaitSeconds` 60),
   `content` (`deliveryMode`,
   `accelInternalPrefix`, `previewUrlWindowSeconds` 3600), `transfer` (`tokenLifetimeSeconds` 600, `streamChunkBytes` 1 MB, `contentUrlPrefix`
   `/api/public/drive/content`), `adminLinkTemplate`, `personalFolders`, `maxImportBytes`, `maxImportSourcePixels`. Everything else of the 0.9
   file is the service's configuration now.
4. **Host tables:** `DriveOutboxEntries` and `DriveFeedConsumerCursors` (always); with AgentConnections of ddd-agents
   the mirror tables `DriveExternalSpaces`, `DriveExternalItems`, `DriveExternalRenditions` (their `driveSpaceId` and
   `driveBlobId` without foreign keys). Generate the models (`app:generate-doctrine-models-for-entities`) and apply the
   schema diff.
5. **Two crons**, every minute (or each as a worker with `--loopSeconds`): `app:clouddrive:outbox:send` and
   `app:clouddrive:feed:consume` ([Feed and outbox](#change-feed-and-outbox)). No worker, transport or cron of the
   drive itself runs in the host. Both hand their lock over on SIGTERM / SIGQUIT / SIGINT / SIGHUP (a rollout), so the next
   pod's run starts at once. A cache that cannot hold locks in the process (Core 3.61+ `canHoldLocks()` false: no
   `redis` cache group and APCu off on the CLI) ends either run with failure. The hand-over needs the signal to reach
   the PHP process (the command is the container's process, or its supervisor forwards SIGTERM) and a grace period
   before SIGKILL (`terminationGracePeriodSeconds`) longer than one page or entry; otherwise the lock expires by its
   TTL. Run by Core's cron tick, a stopped tick gives the command only a few seconds.
6. **Rights:** the default provider, or the host's same-path override of `DriveCallContextProviderService` with its
   contract test. The host's link from a space to its records stays a table of the host holding `driveSpaceId`, or the
   space's `spaceKey` and scope keys.
7. **Routes** ([Routes](#routes)): one admin controller with `CloudDriveControllerTrait`, optionally a partner one,
   the public content controller with `CloudDriveContentControllerTrait`, with AgentConnections one with
   `CloudDriveExternalControllerTrait`.
8. **Listeners** (autoconfigured by tag): `DriveSpaceTransferListener` (the host's links on a move between spaces),
   `DriveNodeLifecycleListener` (the host's rows of purged nodes; called by the feed consumer, may come later and more
   than once: idempotent), `DriveWorkingCopyListener` (a live sandbox: flush before a read, follow after a commit).
9. **With ddd-agents:** bind the skill in `config/app/AI/skillPackages.php`:
   `'CloudDrive.Management' => [CloudDriveManagementMCPPackage::class, 'agent.files']`, gate it with
   `CloudDriveAccountRights::USE_DRIVE`. `php bin/console app:agent:check-installation` reports **`driveRenditions`**
   (`DriveRenditionsInstallationCheckService`, read from the service's status: renditions on but routed to no worker
   there, or the service not reachable at all, both BLOCKING) and **`missingTables`** for the mirror tables, required
   only while the service URL is set and AgentConnections are on (`DriveFeatureTableConditionProviderService`).
10. **With mgamadeus/ddd-ai: register the drive's AI usage envelope scopes.** The drive's model calls outside an agent
    turn (the caption run `app:clouddrive:captions:generate`, the query translation of the screen's search, also the one
    after the response, and the rerank of content hits) run inside an envelope of their own when none is open
    (`DriveAIUsageEnvelopesService::runInEnvelopeUnlessOneIsOpen()`); inside an open envelope (an agent turn, a request
    or job whose envelope the host opened) they stay in that one. A host whose `AIModelCallGateService` refuses calls
    without an envelope, or whose usage log knows its scopes, lists them in its scope registry:
    `DriveAIUsageScope::ENVELOPE_SCOPES` = `ENVELOPE.CLOUDDRIVE.CAPTIONS`
    (`DriveAIUsageScope::ENVELOPE_CLOUDDRIVE_CAPTIONS`), `ENVELOPE.CLOUDDRIVE.SEARCH.QUERY_TRANSLATION`
    (`DriveAIUsageScope::ENVELOPE_CLOUDDRIVE_SEARCH_QUERY_TRANSLATION`), `ENVELOPE.CLOUDDRIVE.SEARCH.RERANK`
    (`DriveAIUsageScope::ENVELOPE_CLOUDDRIVE_SEARCH_RERANK`); the model scope of the translation is
    `DriveAIUsageScope::CLOUDDRIVE_SEARCH_QUERY_TRANSLATION`. The envelopes bill no account (tenant-wide
    infrastructure); a host that bills them overrides `findBilledAccountIdOfEnvelope()` in a same-path subclass of
    `DriveAIUsageEnvelopesService`.

Untrusted input: every file in a drive is foreign. The client never decodes, converts or executes one; downloads carry
the service's headers (`nosniff`, attachment unless an inline-safe type, `DriveContentGrantsService::resolveInlineContentType()`
for a host route that serves bytes it read); see the Core skill `ddd-untrusted-input-specialist`.

## Bytes through the host

No browser ever talks to the service and no URL or token of the service reaches a browser (a rule of the
service). The service's byte routes `/drive-content/*` are internal and take the host's credential plus the token of
their purpose.

**Downloads.** A grant, file card or list item carries the host's content URL
(`<contentUrlPrefix>/<jwt>`, `DriveContentTokensService`, lifetime `transfer.tokenLifetimeSeconds`, a purpose JWT of
Core's `JWTPayload` with a key derived from `APP_SECURITY_JWT_SIGNING_KEY`; minted by `DriveHostUrlsService::mintContentUrl()`;
a list's URLs by `DriveHostUrlsService::applyToListItems()` / `applyToFileCards()`, which resolve who the tokens are for —
account, audience, on behalf of, acting account: three builds of the host's call context — once for the list,
`buildContentTokenPrincipals()`, not once per URL; a host class that adds or restricts claims overrides
`DriveHostUrlsService::buildContentTokenWithPrincipals()`, an override of `buildContentToken()` is still honoured for
every token, lists included, at the old per-URL cost). It needs no cookie
or `Authorization`, so it works in `<img>`, `<video>` and links. On **every** request, every range request included,
`DriveContentStreamsService::createContentStreamResponse()` reads the token, builds the token account's current call
context and asks the service for a fresh 60-second delivery (a right withdrawn since the URL was made refuses the next
fetch). A correctly signed but expired token answers 403 `TOKEN_EXPIRED`, anything else (forged, altered, of another
purpose, minted with another `APP_SECURITY_JWT_SIGNING_KEY` or before 0.14.0) 403 `TOKEN_INVALID`; then `createDeliveryResponse()`:

| `deliveryMode` | What the host does |
|---|---|
| `stream` (default) | calls the delivery with its credential, passes `Range`, `If-Range`, `If-None-Match`, `If-Modified-Since` (`FORWARDED_REQUEST_HEADERS`) and streams 200 / 206 / 304 / 416 with the service's headers in chunks (`streamChunkBytes`), never buffered whole |
| `x-accel` | an empty answer with `X-Accel-Redirect: <accelInternalPrefix>/deliveries?token=…` (a preview's delivery of a drive service from 3.15.0: `<accelInternalPrefix>/deliveries/preview?token=…`, the path after `/drive-content` kept), `Content-Type: application/octet-stream` (`DriveContentStreamsService::ACCEL_CONTENT_TYPE`; the kernel's default `text/html; charset=UTF-8` would keep its charset through nginx's internal redirect) and **no** `Cache-Control`, `Referrer-Policy` or cookie of its own (the service's headers are the ones that arrive); the host's nginx proxies its `internal` location to the service's `/drive-content/` and sets the credential |

**Previews of pictures** (ddd-clouddrive-server with previews). A list item of a released picture carries
`DriveNodeListItem::$previewState` (PENDING, RUNNING, READY — `DriveHostUrlsService::PREVIEW_STATE_READY` —, FAILED,
NOT_APPLICABLE), `DriveNodeListItem::$previewKinds`, `DriveNodeListItem::$previewVersionId`,
`DriveNodeListItem::$previewPlaceholder` (a 16-pixel `data:image/webp` picture) and `DriveNodeListItem::$previewWidth` /
`DriveNodeListItem::$previewHeight`. With READY previews `DriveHostUrlsService::applyPreviewUrlsToListItem()` sets
`thumbnailUrl` (320 px WebP; for JPEG, PNG, GIF and WebP only, since a screen opens a file with a thumbnail inline),
`DriveNodeListItem::$tileUrl` (960 px) and `DriveNodeListItem::$previewUrl` (2048 px; also for HEIC and SVG) for the
READY kinds: content URLs whose token carries the kind (`DriveContentToken::$derivativeKind`, claim `d`,
`DriveContentToken::DERIVATIVE_KINDS`: `DriveContentToken::DERIVATIVE_THUMBNAIL`, `DriveContentToken::DERIVATIVE_TILE`,
`DriveContentToken::DERIVATIVE_PREVIEW`) and the version, minted by `DriveHostUrlsService::mintPreviewUrl()`. Their
window is `content.previewUrlWindowSeconds` (`DriveHostUrlsService::getPreviewUrlWindowSeconds()`,
`DriveHostUrlsService::DEFAULT_PREVIEW_URL_WINDOW_SECONDS`, at least `DriveHostUrlsService::MIN_PREVIEW_URL_WINDOW_SECONDS`): the URL
stays the same for half the window and is valid for at least the window (`DriveHostUrlsService::findPreviewUrlExpiresAt()`),
so a second visit is served from the browser's cache and a tile scrolled to later still loads. The fetch asks E3 for
the preview with `cacheUntil` = the token's end; the service answers `private, max-age, immutable`, which the stream
passes on. Every other item (no previews yet, FAILED, an older service) keeps the thumbnail of the original as before.
File cards carry the same fields (`DriveFileCard::$previewState`, `DriveFileCard::$previewKinds`,
`DriveFileCard::$previewVersionId`, `DriveFileCard::$previewPlaceholder`, `DriveFileCard::$previewWidth`,
`DriveFileCard::$previewHeight`) and get `DriveFileCard::$tileUrl` / `DriveFileCard::$previewUrl` the same way
(`DriveHostUrlsService::applyPreviewUrlsToFileCard()`); `inlineUrl` and `downloadUrl` stay the original. The web parts
pass `tileUrl` / `previewUrl` on: the drive screen's file views, the agents' `DriveFiles` cards, the folder card's
thumbnail row (thumbnail, else tile picture) and the file canvas (a HEIC picture with a preview opens). An Office
document gets these pictures like a PDF where the service has Office renditions on (page 1 of its rendition). A text,
code, CSV or Markdown file gets no picture but `DriveNodeListItem::$previewExcerpt` / `DriveFileCard::$previewExcerpt`:
its first lines as plain text (foreign: shown as text, never as markup), passed on to the web parts as
`previewExcerpt`.

The nginx block for `x-accel` (internal location, credential from the host's secret, redacted log format, error log at
`crit`, buffering off) is in the service API (docs/api.md of mgamadeus/ddd-clouddrive-server) and the server's operations sheet; copy it from there. nginx resolves the
service's name at start: the service exists before the host's nginx starts. No 302 and no `returnUrl`: an invalid
host token answers 403 `TOKEN_INVALID`, an expired one 403 `TOKEN_EXPIRED`; the service's 403 and 404 pass through.
A content URL minted while a staff member acts for an account carries the acting account (token key `g`,
`DriveContentToken::$actingAccountId`); its fetch acts as that principal on behalf of the token's account.
A content URL of a connected drive's item resolves the external blob first
(`ExternalDriveAdminService::resolveContentDelivery()`, the connection's reach checked again).

**Uploads.** The browser PUTs to the host's upload routes, unchanged since 0.9 (`PUT …/uploads/{driveBlobId}/content`,
`PUT …/uploads/{driveBlobId}/parts/{partNumber}`); the host streams the body to the service with a fresh upload token
(`DriveUploadBytesService::sendRequestBody()`, the one place upload bytes leave the host). A reservation answer to a
browser never carries `uploadToken`, `uploadUrl` or `partUploadUrlPrefix` (`DriveUploadBytesService::stripHostOnlyFields()`).
The body is the file's bytes whatever `Content-Type` arrives (`DriveUploadContentPutRequestDto` and
`DriveUploadPartPutRequestDto` carry Core's `#[RawRequestBody]`: a JSON-looking body is never parsed, never overrides
`driveBlobId` / `partNumber`). `Content-Length` is required. The part size comes from the service's settings. A PUT on an upload that is already
completed (or given up) answers 409 `UPLOAD_COMPLETED` (`DriveServiceConflictException::REASON_UPLOAD_COMPLETED`; the
host reads the state first): read the blob, do not send the bytes again.

**Working copies.** The service answers byte paths; the client makes them absolute with
`DriveServiceClient::buildRunnerUrl()` for staged uploads and restore grants, at `service.runnerBaseUrl`
(`CLOUDDRIVE_RUNNER_URL`; default the service URL). The sandbox runner calls them through its transfer proxy,
which sets the host's credential; the runner sends only its working-copy token in `X-Drive-Token`. A URL sent back
through the client (absolute at either base, or a path) resolves to the service path again
(`DriveServiceClient::resolveServicePath()`), so a base URL with a path is put before it once.
`DriveWorkingCopiesService::completeStagedBlob()` takes the parts of a staged multipart upload as Core's
`ObjectStorageUploadedParts` (sent sorted by part number). No exception,
issue-log entry or outbox error carries a URL or a query (`DriveServiceClient::removeUrlsFromMessage()`).

The change feed of a working copy (`DriveWorkingCopiesService::findChangesSince()`) leaves out what that working copy
wrote itself: its runner holds those files already. A write the drive makes for the agent outside the sandbox (the
browser file sink, an import, a `copyFiles` copy) therefore carries no working copy key, and marks the sandbox's working
copy for a pull (`requestPull()`), so the shell sees the file in the same turn
(`CloudDriveAgentDriveStoreService::requestPullOfOwnWorkingCopyOfCall()`).

### Host requirements

- **Body limits** — every upload request carries one part: keep the service's part size below nginx's
  `client_max_body_size`, PHP's `post_max_size` and `upload_max_filesize`; the body is streamed, never held in memory.
- **Timeouts** — `fastcgi_read_timeout` and the proxy's read timeout cover one part's upload to the service; in
  `stream` mode `max_execution_time` 0 (FPM default) or above the longest download, `fastcgi_buffering off` on the
  content route and no gzip there (the host sends `X-Accel-Buffering: no` and flushes per chunk); a reverse proxy's
  write timeout 0 or above the longest download.
- **Origins** — content URLs are relative to `transfer.contentUrlPrefix`; a frontend on another origin than the API
  gets an absolute prefix.

## Routes

**Admin** (`use CloudDriveControllerTrait;`, e.g. `#[Route('/common/cloudDrive')]`; the access hook
`throwForbiddenUnlessCloudDriveAccessAllowed()` runs first in every action; `getDriveAudience()` INTERNAL). Each route
forwards to the service route of the same shape under the caller's context and adds what only the host knows.

- Spaces: `GET /spaces/list` (`includeHiddenSpaces=true` for a caller of `mayListHiddenSpaces()`), `GET /spaces/{id}`
  (quota block; `displayName`, `groupLabel`, `displayGroup`, nesting `parentGroupKey`, `parentLabel`, `roleKey`,
  `roleLabel`, `sortRank`), `POST /spaces/{id}/title` (rename a space whose name no record sets, MANAGE; 400 for an
  anchored kind, see [Anchored spaces](#anchored-spaces-labels-stored-titles-clean-up)),
  `…/children`, `…/folders` (tree), `…/search`, `…/trash`, `…/resolve?path=` (a path, `drive/<id>`,
  `drivespaces/<mount>/…`, `/workspace/drive/…`; 404 with `missingSegment`, `path`, `deepestFolder`), `GET /search`
  over every space of ours (`searchDriveNodesAcrossSpaces`, `DriveSearchService`; both searches take `includeSystem`:
  true shows the system folders `work/`, `.agent/` (service 0.5.0), false or not given hides them, and the route always
  sends its choice to the service, since 0.15.1 also `GET /search`; `DriveSearchRequest::$includeSystem`, default false; the screen and the web request builders `search` / `crossSpaceSearch` send false when the caller gives none; since 0.15.1 the lists `…/children`, `…/familyCounts` and `…/folders` send it the same way, false when not given, and the web builders `children`, `familyCounts`, `folders` and `uploaders` always send it; a manager who wants the system folders passes `includeSystem=true`), `…/uploaders` (who created the
  files, by name: the choice list of `uploadedBy`; SHARED gets names only; an account whose name no longer resolves
  is `isDeletedAccount`, named by `DriveNodesService::buildDeletedUploaderLabel()` ("Deleted account") and listed after
  the named creators, never by its `account:<id>`). `GET /spaces/list` also answers `offeredSpaces` (`DriveSpaceOfferListItems` of `DriveSpaceOfferListItem`: spaces offered
  before they exist, see "Hooks of the host"); `POST /spaceOffers/{offerKey}/open` creates one on its first open
  (idempotent) and answers it like `GET /spaces/{id}`; 404 for a key the caller is not offered.
- Lists (`…/children`, `…/search`): `orderBy` `name` (natural, case and accents ignored), `created`, `updated`, `size`,
  `kind`, `extension`, `status`, `uploader` (the host sends the service the creators in the order of their names);
  `families` (comma list of `DriveFileFamily::FAMILIES`: PDF, SPREADSHEET, DOCUMENT, PRESENTATION, CODE, TEXT, IMAGE,
  VECTOR, VIDEO, AUDIO, ARCHIVE, OTHER; `family` stays; source and data files such as `.json`, `.xml`, `.yaml` are CODE
  since 0.11, not TEXT; `text/plain` with a family's extension takes that family; between TEXT and CODE the extension
  decides (`DriveFileFamily::TEXTUAL_FAMILIES`): `notes.md` sniffed as `text/html` is TEXT, `app.py` as `text/markdown`
  CODE, a type of another family keeps it), `updatedFrom` / `updatedTo`,
  `uploadedBy` (a principal key of `…/uploaders`), `origin` (comma list of UPLOAD, AGENT, COPY, IMPORT, MIGRATED,
  matched against the file's node origin; 400 on an unknown value; a recursive list then holds files only, a folder
  listing keeps its folders; no `approximateTotalCount`, as with every filter; `DriveNodeListQuery::$origins`).
  Folders first, stable pages (the id ends every order). Every file item carries `origin` (how the file came into
  being, set by its first write) and `currentVersionOrigin` (the origin of the version it shows); null for folders,
  links and connected drives, and from a service of 0.3.2 or older.
  `GET /spaces/{id}/familyCounts` takes the parameters of `…/children` and answers per family how many files the list
  holds under every filter except the families (`items` in the families' order, 0 included, `fileCount`, `folderCount`): the
  numbers of a type filter. The search kind `TEXT` (`DriveSearchRequest::FAMILIES_BY_KIND`, now lists) takes the
  families TEXT and CODE. `recursive=true` with `folderNodeId` (`…/children`, `…/familyCounts`) reads the folder's
  subtree; without `folderNodeId` the whole space.
- ZIP: `POST /spaces/{id}/archives` (`driveNodeIds`, `fileName`, `includeSystem`) answers `archive` with the host's
  `downloadUrl` (`DriveArchivesService`): folders with their subtree, unreleased files left out and listed in
  `_not-included.txt` inside the ZIP, `name (2).ext` on collisions; the service streams it from the store, the host
  passes it like a file (its own token, a fresh delivery per request, `stream` or `x-accel`). 400
  `ARCHIVE_LIMIT_EXCEEDED` / `ARCHIVE_EMPTY` with the service's sentence.
- Uploads: `POST /spaces/{id}/uploads` (reserve), `PUT /uploads/{driveBlobId}/content` or
  `PUT /uploads/{driveBlobId}/parts/{partNumber}`, `POST /uploads/{driveBlobId}/parts` (resume),
  `POST /uploads/{driveBlobId}/complete` (`folderPath`, `fileWrite` as `DriveFileWriteFields`, `expiresAt`,
  `agentConversationId`; a client's `scanWaitSeconds` is dropped: the scan runs after the call; a conflict answers `isConflict`). The browser's upload is recorded as
  `UPLOAD` whatever `fileWrite.origin` it names (`CloudDriveControllerTrait::findOriginOfPersonUpload()`): AGENT,
  COPY, IMPORT and MIGRATED come only from server-side writers.
- Nodes: `GET /nodes/{id}` (`ancestors`, `copyOrigin`, `aiDescription`: a picture's machine caption from drive service
  3.17.0, `DriveNodeAiDescription`), `…/content` (`purpose` DOWNLOAD, INLINE, THUMBNAIL; byte
  answers carry `etag`), `…/rendition` (READY, PENDING, FAILED), `…/move`, `…/metadata`, `…/trash`, `…/restore`,
  `…/versions`, `…/versions/{versionId}/restore`, `…/events`; `POST /spaces/{id}/folders`; `POST /cards` (a POST that
  only reads; `drive/<id>` through the drive service, a connected drive's `external/<id>` by the host under the
  viewer's reach — with `agentSpaceId` the release to that agent space; see the clouddrive skill's
  external-drives-and-search reference).
- Copy: `POST /spaces/{id}/nodes/copy` (`driveNodeIds` ≤ 500, `targetDriveSpaceId`, `targetFolderNodeId`; the
  service's G6): folders with their subtree, only released files, one item per node asked for (`DriveNodeCopyResult`:
  `items` with the copy or `reasonCode`, `skippedInside`). A name taken in the target folder gets the copy name of the
  host's language: `DriveSpacesService::buildCopyNameTemplates()` translates `LABEL_COPY_NAME` (`%name% (copy)`) and
  `LABEL_COPY_NAME_NUMBERED` (`%name% (copy %number%)`) through `translate()`; whatever the browser sends there is
  replaced. In the same space the copy shares the released blob; into another space the service copies it in the store
  within the target's quota and scans it (`isPending`).
- Upload name question: `POST /spaces/{id}/uploads/nameCheck` (≤ 100 names, a read): per name taken or free, the
  "keep both" name, a folder of that name, the existing file and its newest version where the caller may write the
  upload as its next version (`DriveUploadNameChecksService`).
- Trash over every space: `GET /trash` (`DriveTrashOverviewService`): the trashed files, folders and (with a service
  that trashes versions, `DriveServiceSettings::$versionTrashEnabled`) older versions of every space the caller reads,
  each with its original place (`originPath`, `isOriginFolderGone`), who and when, a trashed file's `origin` /
  `currentVersionOrigin`, and per space `canRestore` / `canEmpty` (MANAGE, or WRITE with the grant `canEmptyTrash`); newest first, `driveSpaceId` (one space, the areas stay all), `limit` (≤ 1000) and `cursor` →
  `nextCursor`. One call to the service's `GET /trash` (C20) when it says `$trashAcrossSpacesEnabled`, else one call
  per space.
- Version trash: `POST /nodes/{id}/versions/{versionId}/trash` and `…/trash/restore` (the write right, like trashing
  the file; never the current or newest version: `DriveFileVersionListItem::$isTrashable`, `$trashRefusalCode`),
  `POST /spaces/{id}/versions/purge` (MANAGE or the grant `canEmptyTrash`, like the final delete of files). A trashed version leaves the history,
  keeps counting in the quota until it is purged (by hand, by emptying the trash, or after the space's trash retention).
- Bulk: `POST /spaces/{id}/nodes/move|trash|restore`, `…/nodes/purge` and `…/trash/empty` (MANAGE, or WRITE with the
  grant `canEmptyTrash`),
  `…/nodes/transfer/preview` and `…/nodes/transfer` (two steps in the service, `DriveSpaceTransfersService`; the
  synchronous transfer runs every `DriveSpaceTransferListener::onNodesTransferred()` in one host transaction: a
  listener that throws rolls the re-links back, the finalize is not sent, the transfer stays PREPARED and the error
  reaches the caller). Every skipped node is a `DriveNodeBulkSkip` with `reason` and, from a service that sends one,
  `reasonCode` (`DriveNodeBulkSkip::REASON_*`: `NOT_FOUND`, `TRASHED`, `NOT_TRASHED`, `TRASHED_WITH_FOLDER`,
  `INTO_ITSELF`, `NAME_TAKEN`, `ROOT_FOLDER`, `LOCKED`, `HOLDS_LIVE_NODE`, `NOT_RELEASED`, `BLOCKED`,
  `CONTENT_MISSING`, `QUOTA_EXCEEDED`, `TOO_LARGE`, `TYPE_POLICY`, `TOO_MANY`, `INVALID`; null from an older service).
  A client decides by the code, the sentence is the fallback.

A partner controller mounts the same trait with `getDriveAudience()` SHARED and its own access hook: reads, writes
where the space is not write-locked for SHARED (`DriveSpacesService::isWriteAllowedForAudience()`), no manage
actions; principal keys are removed from its answers after the names are set.

**Content** (`use CloudDriveContentControllerTrait;` on a path **without** authentication, e.g. public
`#[Route('/drive/content')]` answering on `/api/public/drive/content`; `transfer.contentUrlPrefix` names it).

**Connected drives** (`use CloudDriveExternalControllerTrait;`, `#[Route('/common/cloudDrive/external')]`, admin
audience only): [External drives](#external-drives-in-the-file-manager-with-agentconnections).

Grants (`DriveContentGrant`), file cards and list items carry the host's URLs, never the service's; `adminLink` comes from
`CloudDrive.settings.adminLinkTemplate` (placeholders `{spaceId}`, `{nodeId}`, `{folderNodeId}`, `{path}`), also on
file cards, the `DriveLocation` widget and resolved locations. One rule fills every template,
`DriveHostUrlsService::fillAdminLinkTemplate()` (`buildAdminLinkOfNode()` for a node; `DriveNodesService::fillAdminLinkTemplate()`
delegates): a folder fills `{nodeId}` empty and is reached by `{path}` / `{folderNodeId}` (a folder in `{nodeId}` would
open the screen's file drawer "not found"); a file fills all four.

## Hooks of the host

Answers carry principal keys (`account:<id>`, `system:<job>`) instead of account ids; the client fills every name
beside them in one batch per answer.

| Hook (same-path override) | Default |
|---|---|
| `DriveCallContextProviderService::buildCallContext()`, `buildOwnDriveScopeKey()` | admin all rights; others their own drive (`agentDrive:account:<id>`) |
| `DriveCallContextsService::findOnBehalfOfPrincipalKey()` | what `setOnBehalfOfPrincipalKey()` set (impersonation: the staff member acts, the impersonated account is acted for) |
| `DriveActorNamesService::buildActorDisplayName(?string $actorPrincipalKey, ?string $onBehalfOfPrincipalKey, string $audience, array $accountDisplayNames)` | the account's name; a host shows its staff under the company's name to partners |
| `DriveNodesService::findAccountDisplayNames()` | none (the host names its accounts) |
| `DriveNodesService::buildDeletedUploaderLabel(DriveUploader $driveUploader): string` | `LABEL_DELETED_UPLOADER` ("Deleted account", translated by the npm screen) for an uploader whose account no longer resolves; a host returns its own label (an empty one keeps the default) |
| `DriveSpaceAnchorsService` (`Services/Anchors/`): `resolveAnchor()`, `findSpaceKeysOfAnchor()`, `mayAnchorNameSpaces()`, `getRenamableAnchorKinds()`, `getAnchoredSpaceKinds()`, `getSpaceKindsWithSystemTitle()`, `getStoredTitleLanguageCode()`, `getAnchorKindLabel()`, `getDeletedLabelTemplate()` | no anchor: every space keeps the package's labels; [Anchored spaces](#anchored-spaces-labels-stored-titles-clean-up) |
| `DriveSpaceAnchorsService::findSpaceOffers(string $audience): DriveSpaceOffers`, `createOfferedSpace(DriveSpaceOffer $driveSpaceOffer): DriveSpace` | none offered. Spaces offered before they exist (e.g. a club's own space before anything is stored in it): the list answers them as `offeredSpaces`, `POST …/spaceOffers/{offerKey}/open` creates the space on its first open (`createOfferedSpace()` is idempotent; the default answers 404). Listing never creates |
| `DriveSpaceAnchorsService::findSpaceOfferOfKey(string $audience, string $offerKey): ?DriveSpaceOffer` | null. An offer outside the list (e.g. the space of an ended record opened from its own page), opened by its key |
| `DriveSpaceAnchorsService::findScopeKeysOfAnchoredSpace(DriveSpace $driveSpace): ?array`, `findAudienceWriteLockOfAnchoredSpace(DriveSpace $driveSpace): ?bool` | null (leave the space as it is). Applied by `DriveSpaceTitlesService::alignAccessOfSpaces()`: at once when the host calls `alignAccessOfAnchor(kind, id)` in the save of a record that moved, and again with the asynchronous title refresh after a label-column change; a host that keeps access private calls `alignAccessOfAnchor()` in the save |
| `DriveSpacesService::translate()` | the English label text with its `%placeholders%` filled (a host plugs in its translations) |
| `DriveSpacesService::getGroupLabels()`, `getSpaceDisplayGroupRank()`, `compareSpaceListItems()`, `buildUnanchoredSpaceLabel()` | package groups `UNASSIGNED`, `TESTS`, `PERSON`, `SHARED_AUDIENCE` labelled, other codes take the kind's label from the service's settings; ordered by kind (then `UNASSIGNED`, `TESTS`), the nesting entry, its rank, the name |
| `DriveSpacesService::isSpaceHiddenInList()`, `mayListHiddenSpaces()` | eval scratch spaces hidden; nobody may list them |
| `DriveSpacesService::findReadableSpaceByMountName()` | the host's mount names of `drivespaces/<mount>` |
| `DriveSpacesService::isWriteAllowedForAudience()` | SHARED writes only where the space is not `isAudienceWriteLocked` |
| `DriveSpaceMountResolverService` (with ddd-agents) | [Agent part](#agent-part-with-mgamadeusddd-agents) |
| `CloudDriveControllerTrait::findOriginOfPersonUpload(?string $requestedOrigin): string` | `UPLOAD` for every browser upload; a host whose browser route must keep another origin overrides it in its controller |
| `CloudDriveAgentDriveStoreService::findNamedDriveSpaceMountOfCall($callProvenance, $agentSpace, $mountName): ?DriveSpaceMount` (with ddd-agents) | null: a space the agent names by `drivespaces/<name>/` without a mount stays refused; [Agent part](#agent-part-with-mgamadeusddd-agents) |

`DriveChangesService::findActingAccountIdOfCurrentCaller()` and `findOnBehalfOfAccountIdOfCurrentCaller()` only read
the context now; override the provider or the context service instead. `DriveChangesService::recordHostEvent()`
records the application's own event on a node (`HOST_EVENT_TYPE_PATTERN`); inside a host transaction use
`DriveOutboxService::enqueueHostEvent()`.

## Anchored spaces: labels, stored titles, clean-up

Most spaces of a host stand for one of its records (an anchor): a person's own space, the space an audience shares, a
World, a restaurant, a campaign. The host says which record in one hook, `DriveSpaceAnchorsService::resolveAnchor()`
(same-path subclass aliased in services.yaml), answering a `DriveSpaceAnchor` value object; the package builds the
rest:

| Built by the package | From the anchor |
|---|---|
| list item `displayName`, `displayGroup`, `groupLabel` | `DriveSpaceAnchor::withLabel(kind, id, 'Restaurant · %name%', ['name' => …], 'RESTAURANTS')`; the group defaults to the anchor kind |
| nesting under one entry of the group (`parentGroupKey`, `parentLabel`, `roleKey`, `roleLabel`, `sortRank`) | `->nestUnder('restaurant:4', 'Zur Linde', 'KITCHEN', 'Kitchen', [], 1)`; a role template that is one bare placeholder (`%name%`) is a record's name, not translated |
| "Deleted <kind> · <stored title>" in group `UNASSIGNED` | `DriveSpaceAnchor::gone(kind, id, 'RESTAURANT_DELETED')`; `getDeletedLabelTemplate(kind)` per kind (a `DriveDeletedLabelTemplate::create(template, placeholders)`) for languages whose adjective follows the noun |
| the stored title in group `UNASSIGNED` (the caller may not read the record) | `DriveSpaceAnchor::unreadable(kind, id)`; an empty title answers "Drive space <id>" |
| the title stored on the space, in `getStoredTitleLanguageCode()` (the space stays understandable once the record is gone) | the label with rights off: `DriveSpacesService::buildStoredTitleOfSpaceKey()` at creation (the own drive of an agent space by `DriveSpaceMountResolverService::buildOwnDriveSpaceTitle()`; a host's own kinds call it when they create the space) |
| renames follow | the host's service of the record reads the label columns before a save (`DriveSpaceTitlesService::readLabelColumnsOfRecord()`, quoted for MariaDB and PostgreSQL; a JSON value such as a Translatable name is compared by content, `buildComparableLabelColumns()`) and calls `dispatchTitleRefreshIfLabelColumnsChanged()` after it, or `dispatchTitleRefresh(kind, id)`; `RefreshDriveSpaceTitlesMessage` (delay 10 s, on `messenger.default_bus`) refreshes the spaces of `findSpaceKeysOfAnchor()`; `mayAnchorNameSpaces()` spares the message for records that name nothing, `getRenamableAnchorKinds()` drops others |
| which spaces an operator renames (`POST …/spaces/{id}/title`) | every kind but `getSpaceKindsWithSystemTitle()` (own drives of agent spaces, eval scratch, connected drives, the host's anchored kinds); 1–120 characters, white space collapsed |

Without an anchor (`resolveAnchor()` null) a space keeps the package's labels: a library (`LIBRARY`, "Library" while
it has the default title), an eval scratch space (`TESTS`, "Eval · <case> #<repetition> (<run>)", hidden in lists), any
other kind in upper case with its title (`buildUnanchoredSpaceLabel()`). The texts are English with `%placeholders%`
(`LABEL_*` of `DriveSpacesService` and `DriveSpaceAnchorsService`, the anchors' templates); the host translates them in
`DriveSpacesService::translate()` (`$labelLanguageCode` is set while a stored title is built). Labels are cached per
space and request, cleared by `reset()` and `resetWorkerStateForNewJob()`.

The host routes the message to a transport of small background jobs:

```yaml
# messenger.yaml
'DDD\Domain\CloudDrive\MessageHandlers\Anchors\RefreshDriveSpaceTitlesMessage': <small jobs transport>
```

Commands (both default to the CLI account of `getDefaultAccountForCliOperations()`):

- `app:clouddrive:spaces:backfill-titles [--dryRun]`: every space of `getAnchoredSpaceKinds()` gets its stored title
  (outcomes UPDATED, WOULD_UPDATE, UNCHANGED, NO_ANCHOR); the roots of connected drives stored with a generic name
  ("Drive") or without a kind are read at the provider again and their spaces' titles follow (with ddd-agents).
- `app:clouddrive:spaces:purge-orphans [--dryRun] [--evalScratchMinAgeHours=24]` (`DriveOrphanSpacesService`): erases
  (K8 as SYSTEM) empty spaces whose anchor is gone and eval scratch spaces older than the age; a gone space with files
  is only listed (KEEP_HAS_CONTENT), a space whose record exists or that has no anchor is not listed; one failing erase
  never stops the others (ERROR, exit 1).
- `app:clouddrive:external:repair-stale-bindings [--connection=<id>] [--dryRun]` (`DriveRepairStaleExternalBindings`,
  with ddd-agents' connections): every connection whose binding names a space that is not its own (erased, or its id
  given to another space after the drive service moved to a new database;
  `ExternalDriveSpacesService::findStaleBindingsOfConnection()`) is synced: the stale binding and its host mirror rows
  go (no erase), each root still released gets its own space again (and, as in any sync, the titles of its own spaces
  follow and released roots without a space get one). A REVOKED connection is not synced: only its stale bindings lose
  their host rows. A sync otherwise runs only when a connection's roots change. Connections without a stale binding
  are left alone; `--dryRun` lists them and writes nothing; `--connection` takes an id (digits).

A record erased while its space still holds files: find its drives with
`DriveSpacesService::findSpacesByScopeKeys(['agentDrive:location:42'])` in a SYSTEM call (K5 only; a USER call answers
400; clouddrive-server 0.3.2) and erase each (`DriveOutboxService::enqueueSpaceErase()`).

Minimal host (a person's own space per agent space; the agent space's operator is the record):

```php
namespace App\Domain\CloudDrive\Services\Anchors;

class DriveSpaceAnchorsService extends \DDD\Domain\CloudDrive\Services\Anchors\DriveSpaceAnchorsService
{
    public function resolveAnchor(DriveSpace $driveSpace): ?DriveSpaceAnchor
    {
        $agentSpaceId = DriveSpaceMountResolverService::parseAgentSpaceIdOfSpaceKey($driveSpace->spaceKey ?? null);
        if (($driveSpace->spaceKind ?? null) !== DriveSpace::OWN_DRIVE_SPACE_KIND || $agentSpaceId === null) {
            return null;
        }
        $account = $this->findOperatorOfAgentSpace($agentSpaceId); // the host's lookup, under the caller's rights
        return $account !== null
            ? DriveSpaceAnchor::withLabel(DriveSpaceAnchor::KIND_PERSON, (int)$account->id, 'Personal · %name%', ['name' => $account->getDisplayName()])
            : DriveSpaceAnchor::gone(DriveSpaceAnchor::KIND_PERSON, null, 'AGENT_SPACE_DELETED');
    }

    public function findSpaceKeysOfAnchor(string $anchorKind, int $anchorId): array
    {
        $agentSpaceId = $anchorKind === DriveSpaceAnchor::KIND_PERSON ? $this->findAgentSpaceIdOfOperator($anchorId) : null;
        return $agentSpaceId !== null ? [DriveSpaceMountResolverService::buildOwnDriveSpaceKey($agentSpaceId)] : [];
    }
}
```

```yaml
# services.yaml
DDD\Domain\CloudDrive\Services\Anchors\DriveSpaceAnchorsService:
    alias: App\Domain\CloudDrive\Services\Anchors\DriveSpaceAnchorsService
    public: true
```

After a save of the operator's name: `DriveSpaceTitlesService::dispatchTitleRefresh(DriveSpaceAnchor::KIND_PERSON, $accountId)`.
A host with a record the caller may not read answers `unreadable()`, one whose record was deleted `gone()` (it tells
the two apart with rights off). An unknown agent space key answers `unreadable()` (never gone: the clean-up keeps it).

## Change feed and outbox

**Feed** (`DriveFeedConsumerService`, command `app:clouddrive:feed:consume`, options `--consumer`, `--pageSize` (at most
5000), `--maxPages`, `--loopSeconds`, `--sleepSeconds`, `--haltedSleepSeconds`; one run per consumer and database scope, a cache lock (`LOCK_SECONDS`, 300 s; the active scope hashed into its key, nothing without one) refreshed after every page,
a lost lock stops the run; on SIGTERM, SIGQUIT, SIGINT or SIGHUP the run finishes its page, reads no further one, releases its
lock with its own token and exits with `128 + signal`, so the next pod's run takes over at once instead of after the
TTL; pauses of a worker are capped at half the TTL): reads the service's change
feed as SYSTEM from its cursor row (`DriveFeedConsumerCursor`, table `DriveFeedConsumerCursors`, one row per consumer
name) and acts on `PURGED` (the `DriveNodeLifecycleListener` port), `SPACE_ERASED` (the same port for every node of
the space, and a connected drive's mirror rows of that space) and `TRANSFER_PREPARED` (`DriveSpaceTransferListener`
re-links the host's rows, then the transfer's finalize goes into the outbox). A page's effects and the cursor after it
commit in one host transaction (`DriveHostTransactionsService`; `runInTransaction()` and `runInSavepoint()` pass
`mixed ...$arguments` to the callback, so callers hand a method with its arguments, and an override keeps that
parameter); a crash repeats the page, so every handler is
idempotent. Every event (a run of `PURGED`: one unit) runs in its own savepoint (`runInSavepoint()`), and the purge
port runs each listener in its own savepoint (on PostgreSQL a caught database error would abort the whole page
otherwise). A failing event keeps the events before it: the cursor stays right before it with an error count
(`failingEventCursor`, `failedAttempts`), the run throws, the next run reads from it; after `MAX_EVENT_ATTEMPTS` (5)
it goes to the issue log and is passed over (`deadLetteredEvents`). The cursor only moves forward.

**Epoch and halt.** Every page carries the feed's `epoch` (`"<system identifier>.<timeline>.<restore generation>"`); the cursor
row keeps it (`epoch`) and sends it with every page. A row without one (the first page after the update, or after a
reset) takes the page's. A 409 `CURSOR_FROM_OTHER_EPOCH` (another epoch, or a cursor in the future of a set-back
database; the body names the current `epoch`) or a page of another epoch halts the consumer: one issue-log entry at
CRITICAL (stored and current epoch, the service's release), `haltReasonCode` on its row, nothing read; cursor and epoch
are never reused or moved silently. A single run (a cron) ends with failure. A worker (`--loopSeconds`) stays up: it
says so once, looks again every `--haltedSleepSeconds` (60) and reads on as soon as `app:clouddrive:feed:reset-cursor`
cleared the halt — a process manager sees no exit and no crash loop. A multi-tenant service's 503 `TENANT_UNAVAILABLE`
is handled alike without a halt: a cron run fails naming it, a worker waits and reads on
([A multi-tenant drive service](#a-multi-tenant-drive-service)).

### Restore drill

When the drive service's database was restored in place (or rebuilt), failed over to a replica, recovered to a point
in time, moved to another cluster or filled by an import:

1. **Service:** after a restore in place the service's command app:drive:feed:new-epoch starts a new restore
   generation; a failover, a point-in-time recovery, another cluster and an import change the epoch by themselves
   (timeline, system identifier, the import's generation). Every host's cursor is then refused with
   409 `CURSOR_FROM_OTHER_EPOCH` instead of answering empty pages for good (see the service API (docs/api.md of mgamadeus/ddd-clouddrive-server)).
2. **Host:** `app:clouddrive:feed:consume` halts and logs CRITICAL once. A cron run ends with failure every minute
   until the reset; a worker (`--loopSeconds`) stays up and waits, nothing to restart. Check the issue log (stored and
   current epoch), then run `app:clouddrive:feed:reset-cursor --consumer=host --to-start` (without `--to-start` it only shows cursor,
   epoch and halt). Cursor and epoch go, halt and error count are cleared.
3. **Host:** the next cron run, or a waiting worker within `--haltedSleepSeconds` (60), reads the feed from its start
   and takes the new epoch. The handlers
   are idempotent: purges of rows already gone, re-links to the same target, outbox entries of the same key.

Errors of the service carry its release (`X-App-Release`) in the exception (`serviceRelease`, also in the message) and
in the issue-log context; an unknown route or method answers `DriveServiceProtocolException` (a release skew or a
wrong base URL), never a node's "not found". A 400 with `validationErrors` names the refused fields and the
validator's sentences in the message (`DriveServiceClient::summarizeValidationErrors()`, at most
`MAX_VALIDATION_ERRORS_IN_MESSAGE` fields, never the received values).

**Outbox** (`DriveOutboxService`, command `app:clouddrive:outbox:send`, options `--limit`, `--loopSeconds`,
`--sleepSeconds`; one sender at a time per database scope (the lock `DriveOutboxSend::LOCK_KEY` carries the active scope of
`mgamadeus/ddd` hashed, nothing without one), its lock (`LOCK_SECONDS`, 120 s: longer than one entry's attempts) refreshed
after every entry; on SIGTERM, SIGQUIT, SIGINT or SIGHUP it finishes its entry, sends no further one and releases its lock with
its own token; a sender killed without a signal blocks the next one for at most 120 s; `timeoutSeconds` is an idle
timeout, so an entry answered slowly can outlive the lock unless `maxDurationSeconds` bounds it, and the next sender
then sends it once more with the same operation key, which the service replays): what the host must tell the service after a change of its own is written as a
`DriveOutboxEntry` (table `DriveOutboxEntries`) in the host's transaction, with its operation key fixed at enqueue,
and sent with that same key until the service took it (a repeated call is replayed by the service, never done twice).
Backoff `RETRY_BASE_SECONDS` up to `RETRY_MAX_SECONDS` on no answer, 5xx, 429, 408, 425, 409 `OPERATION_IN_PROGRESS`,
401 (the host's credential or context key: a configuration fix or a key rotation ends it) and an unknown route or
method (a release skew); every other 4xx (`DriveOutboxService::RETRYABLE_CLIENT_ERROR_STATUSES`,
`DriveOutboxService::isPermanentClientErrorStatus()`: 400, 403 without
the gateway's refusal or `TRANSFER_CREDENTIAL`, 404, 410, 411, 413, 415, 422, …) gives the entry up at once, as do 24 hours (`GIVE_UP_AFTER_SECONDS`); a 403 `TRANSFER_CREDENTIAL` waits like a 401 (a configuration fix ends it);
a given-up entry is reported to the issue log. A 503 `TENANT_UNAVAILABLE` ends the run after that entry (one call per run
while the tenant is out). Entries of the same path keep their
order: one waits while an older entry of its path is pending (`heldBackCount`), so an `UNLINKED` never overtakes a
`LINKED` that waits for its retry. `lastError` carries no URL or query. Users: `enqueueSpaceEraseOfKey()` (revoke of
a connected drive: the erase names the space's key), `enqueueSpaceErase()`, `enqueueHostEvent()`, `enqueueScopeKeys()`, `enqueueTransferFinalize()`.

## Files of other sources: the source `drive` and imports

Needs `mgamadeus/ddd` with the `FileSource` port (Core skill `ddd-files-specialist`).

**The drive is the file source `drive`** (`CloudDriveFileSourceService`, reference `drive/<nodeId>`): facts and bytes
of a file node under the reader's context; only the released current version (a file in its scan, blocked or in the
trash has no content). Its pictures (THUMBNAIL, TILE, PREVIEW) are the service's READY derivatives of that version (Core's
`ReadyImagePreviewFileSourceInterface`, ddd ≥ 4.6): Core's file route serves them instead of rendering the original;
while a derivative is pending, Core renders. At most 200 ids per facts call. Audience per file, by the first segment of its path
(`findAudienceOfPath()`):

| Where the file lies | Audience |
|---|---|
| below a root folder named in `CloudDrive.settings.personalFolders` | `PERSONAL` (never kept for a model; copied into another store only where the application's flow rule allows it — Core's default allows it from ddd 3.55.0, its audience rule `decideFileFlowWithinItsAudience()` does not) |
| in a shared space | `SHARED` |
| anywhere else | `INTERNAL` |

`personalFolders` is empty by default (`'personalFolders' => ['customer-files']`); `customer-files-old/x` is not below
`customer-files`.

**Picture facts.** The facts of a picture carry `width`, `height` and `aiImageKind` from the node (`DriveNode::$imageWidth`,
`$imageHeight`, `$aiImageKind`: measured by the drive service at the ingest, the AI mark from pictures up to 25 MB),
while the node's newest version is the released one (`isNewestVersionShown()`; a newer version still in its scan leaves
them unknown). So a reader's pixel cap (`FileSourcesService::readFileContent(…, $maxSourcePixels)`,
`requireSourcePixelsWithinCap()`) refuses a huge picture before its bytes are read. Files written before the service
measured stay null: Core then lets the read pass and its decoder measures after it. List items carry `aiImageKind` for
the AI badge of a Files screen.

**`DriveImportsService::importFiles(FileReferences $fileReferences, DriveSpace $driveSpace, string $folderPath,
?DriveImportOptions $driveImportOptions = null): DriveImportResult`** copies 1 to 50 files (`MAX_FILES_PER_IMPORT`) of
any source into a folder (created when missing). Per file: the write right (else 403 for the whole call) and a path
inside the space (else 400); the source's facts under the caller's rights; the flow rule
(`FileFlowPolicyService::decideFileFlow()`, the audience of the target folder above; `requiresOwnerConsent` without
`DriveImportOptions::$hasOwnerConsent` stops the file and sets `DriveImportResult::$needsOwnerConsent`); the bytes,
capped by `maxImportBytes` (default 50 MB) and the space's largest file, and — when the decision strips metadata, so the
picture is decoded — by `maxImportSourcePixels` (default 50 megapixels, `getMaxImportSourcePixels()`) from the source's
facts before the read; image metadata removed when the decision says
so (a HEIC becomes a JPEG, name and type follow the bytes, `adaptNameAndTypeToBytes()`); then an upload into the
service (reserve, bytes, complete with the import fields of `DriveFileWriteFields`): a new file or a new version at its
name (same bytes = `isUnchanged`), origin `IMPORT`, history event `IMPORTED`; the service's ingest and scan run after
the call (no wait; the file is PENDING until released, a refusal arrives through the feed); `expiresAfterDays` of the decision sets the expiry. A refused file
never stops the others; the space's working copies are asked to pull.

`findImportRefusals()` runs only the checks before the bytes; `importFileContentOfOrigin()` imports bytes the caller
already holds (the copy from a connected drive). Types: `DriveImportOptions` (`hasOwnerConsent`, `isOwnDrive`,
`workingCopyKey`, `scanWaitSeconds` (ignored: an import never waits for the scan), `importAgentConnectionId`,
`importProvider`, `providerMalwareScanMaxBytes`), `DriveImportResult`
(`importedFiles`, `refusedLines`, `refusedFileReferences`, `needsOwnerConsent`), `DriveImportedFile`
(`sourceFileReference`, `driveNode`, `path`, `isUnchanged`, `isMetadataRemoved`, `contentState`).

The typed origin (`importSourceName`, `importProvider` of `DriveFileVersion`) is checked by the drive service by its
form only (`DriveFileVersion::IMPORT_NAME_PATTERN`), not against a list: the service knows neither the host's file
sources nor the providers. A service with a client older than 0.10.1 refused every import from a host file source with
400 "Request contains invalid data"; update the service.

## External drives in the file manager (with AgentConnections)

A released root of a drive connection is a space of kind `externalDrive` (`DriveSpace::EXTERNAL_SPACE_KIND`) in the
service under the key `external:<agentConnectionId>:<rootProviderItemId>`, bound in the host by a `DriveExternalSpace`
row. The service reaches such a space only in SYSTEM, after the host checked the connection's reach
(`ExternalDriveSpacesService::requireReachOfSpace()` / `requireReachOfSpaceForPerson()`); `ExternalDriveBlobsService`
is the one place the host talks to the service about them. Who sees and changes what is the connection's answer
alone, never the drive's space rights. A revoked connection's binding and mirror rows go in the host's transaction and
the space's erase goes into the outbox.

`CloudDriveExternalControllerTrait` (admin audience only): `GET /spaces/list` (`items` and `connections`: every drive
connection the account reaches, also one without a released root or expired, no provider call), `GET /spaces/{id}`,
`…/children`, `…/folders`, `…/search`, `GET /items/{id}`, content, rendition, create a folder, uploads, move, trash and
`copyToDrive` into one of our spaces (through the import, typed origin), `POST /spaces/{id}/items/copyFromDrive`
(`driveNodeIds`, `targetParentItemId`: files of our drive into a folder of the connected drive, each read under the
person's rights, through the intake, one upload step of the person, a free copy name; folders are skipped); several
items at once:
`POST /spaces/{id}/items/move` (`driveExternalItemIds`, `targetParentItemId`), `…/items/copy` (same body; at the
provider, Google `files.copy` for native documents too; a folder with the files below it, at most 500 files, through
ddd-agents' `COPY_BATCH` step, 50 per step; level CREATE; the host's copy name for a taken name; per item
`copiedFileCount` and `refusedLines`, summed in the answer) and `…/items/trash`, a result per item
(`isOk`, or `reasonCode` `NOT_FOUND`, `FORBIDDEN`, `PLACE_READ_ONLY`, `INVALID`, `PROVIDER_ERROR` with `reason`; one never stops the
others), and a ZIP `POST /spaces/{id}/archives` (`driveExternalItemIds`): each file fetched as for a single download (a
Google Doc, Sheet or Slides as its PDF export) and scanned, then the service's K18 builds the ZIP of the released blobs
(`ExternalDriveAdminService::prepareArchive()`, limits `CloudDrive.settings.archives.externalMaxFiles` 500 /
`externalMaxBytes` 2 GiB; what cannot be fetched is listed with `EXPORT_FAILED` or `LIMIT`). An unusable place answers 403
`DriveExternalSpaceUnavailableException` with `reasonCode` `CONNECTION_EXPIRED`, `CONNECTION_PAUSED`,
`CONNECTION_ERROR` or `ROOT_GONE` before any provider call. `CONNECTION_EXPIRED` stands for every state in which the
owner must connect again: the grant expired (`EXPIRED`) or, with ddd-agents 0.25, the provider refused its refresh
(`GRANT_REVOKED`; the sentence says the access was revoked, the place's `status` names the state;
`ExternalDriveAdminService::doesConnectionNeedReconnect()`).

**Refusals of a place's reads** (`…/children`, `…/folders`, `…/search`, `…/items/{id}`;
`ExternalDriveAdminService::runPlaceRead()`): one shape `{"error", "reasonCode", "agentConnectionId", "driveSpaceId",
"driveExternalItemId"}` (`DriveExternalRefusalTrait`), decided by the provider's typed status (ddd-agents
`getProviderStatus()`), never by its sentence:

| Status | `reasonCode` | When |
|---|---|---|
| 404 | `FOLDER_NOT_FOUND_AT_PROVIDER`, `ITEM_NOT_FOUND_AT_PROVIDER` | gone at the provider (404 / 410) or unknown to the mirror (`DriveExternalNotFoundAtProviderException`) |
| 403 | `ACCESS_DENIED_AT_PROVIDER` | the provider refuses the connected account (401 / 403; `DriveExternalAccessDeniedAtProviderException`) |
| 403 | `CONNECTION_EXPIRED`, `CONNECTION_PAUSED`, `CONNECTION_ERROR`, `ROOT_GONE` | before the call, or the call expired or revoked the connection (`DriveExternalSpaceUnavailableException`; a revoked grant answers `CONNECTION_EXPIRED`) |
| 502 | `PROVIDER_UNAVAILABLE` | the provider failed or did not answer (`DriveExternalProviderUnavailableException`) |

A guard's refusal (level, limits) keeps its own answer.

**Viewing a connected drive's file without our malware scan** (setting `CloudDrive.settings.connectedDriveViewing`):
with `skipMalwareScan` true (the default) the content route (preview and download) and the rendition route show a file
of at most `skipMalwareScanUpToBytes` (104857600, 100 MB: the size up to which Google Drive scans a file itself) after
the type policy only, without our scan and without the wait for it
(`ExternalDriveContentService::findOrStartViewMaterialization()`, intake K11 with `isScanned` false through
`ExternalDriveBlobsService::storeThroughIntakeWithoutMalwareScan()`; drive service 3.18.0, an older one scans as
before). Those bytes are kept apart (`DriveExternalRendition::UNSCANNED_VIEW_FORMATS`) and only shown: a larger file,
every read of the agent and the sandbox, a ZIP and a copy or import into our drive read bytes our scan released. Bytes
our scan already blocked stay blocked. A host that wants every view scanned sets `skipMalwareScan` to false in its
`config/app/CloudDrive/settings.php`.

**The first preview of a large file answers at once** (setting `connectedDriveViewing.deferFetchAboveBytes`, default
8388608, 8 MB; 0 = off): the rendition route fetches the bytes of a file larger than that (its size from the provider)
after the response (`kernel.terminate`) and answers `state` PENDING with `reasonCode` FETCH_PENDING and
`retryAfterSeconds` (and `Retry-After`) at once; before, the first answer of a 45 MB presentation came only after the
whole download and intake (about 13 s). The next calls read the bytes' state as before: SCAN_PENDING above the scan
skip limit, the conversion's PENDING, READY, or a refusal; a fetch still running is not started twice (a mark in the
cache), and a fetch that failed is run once more inside the next request, which answers its error
(`ExternalDriveAdminService::requestRenditionDeferringFetch()`, `ExternalDriveContentService::findOrDeferViewMaterialization()`).
A native document (no size from the provider), a smaller file and a process without a cache fetch in the request.

**A place set to READ** (ddd-agents 0.38.0): the owner of a connection sets a place (a root) to read only, and a
person's writes there are refused too, the owner's included. The file manager shows such a place read only — the
space facts and lists carry the lowered `level` (`READ`), `canWrite` / `canEdit` / `canTrash` false and
`isPlaceReadOnly` (a stricter place inside a space, or one above its root, on the lists of its folders) — and new
folder, rename, move, trash, upload, copy inside the drive and copy from our drive answer 403 with `reasonCode`
`PLACE_READ_ONLY` and `agentConnectionDriveRootId` before anything is read, stored or scanned
(`ExternalDriveAdminService::requireLevelFor()`, `ExternalDriveAdminService::findReadOnlyPlaceOfPerson()`). The
screen hides those writes and says the refusal in the person's language. With ddd-agents before 0.38.0, or before the
column of place levels exists, nothing changes. Details: the skill reference `external-drives-and-search.md`.

**One request shape for every search** (`DriveSearchRequest`: `query`, `families`, `kinds`, `changedSince`,
`changedUntil`, `minSizeBytes`, `maxSizeBytes`, `inContent`, `continuation`, `limit`) on both per-space search routes
and `GET /search`; answers name `unsupportedFilters` and `isCut`. The type filter is `families` on every route from
2.14.0 (`family` adds one; an unknown family answers 400; across spaces from drive service 3.15.0; a connected drive
applies the families that are kinds and names the others in `unsupportedFilters`); `kinds` stays accepted. `query` is optional with at least one filter (every match, newest change
first: `orderedBy` `MODIFIED` from drive service 3.13.1); no words and no filter answers 400. `inContent=true` searches the content of our spaces on a drive service
with the content index: answers carry `isContentSearchAvailable` and `isMeaningSearchAvailable`, each hit `passage`,
`page` and `matchedBy` (`MEANING`, `WORDS`, `NAME`), from drive service 3.15.0 also the raw meaning similarities
(`meaningSimilarity` per hit, `bestMeaningSimilarity` and `meaningSimilarityAtRank5` on the answer, for tuning; null
from older services), from drive service 3.8 also `rankClass`, `searchScore`, name and
passage highlights (UTF-16 ranges), `pageKind`, `line`, and the answer `isQualityCutApplied`, `belowCutCount` and
`scope` (weak hits are left out and counted; `includeBelowCut=true` answers them after the others). The file manager's
routes keep the service's order (setting `CloudDrive.settings.search.rerankScreenContentHits`, default false); the
agent's search reranks the page with mgamadeus/ddd-ai's passage rerank when installed (setting
`CloudDrive.settings.search.rerankContentHits`, default true; within
`CloudDrive.settings.search.rerankDeadlineMilliseconds`, default 3000, else the fused order stays); a service without the
index names `inContent` in `unsupportedFilters`. `GET /search` never covers connected drives (the screen asks each
usable one itself). The screen shows a content hit's passage (with its page) under the file; the agent's `findFiles`
sends `inContent` with words, too, reranks with the same rerank (once per call, below) and shows the passage on the hit's line
(`CloudDriveAgentDriveFileFinderService::applyContentMatches()`, ddd-agents with `AgentDriveFile::$matchedPassage`; an answer with items only gets its nodes from them, `CloudDriveAgentDriveFileFinderService::fillNodesOfItems()`).
For ddd-agents' file search widget each hit also carries why and where it matched
(`CloudDriveAgentDriveFileFinderService::applySearchRanking()`, ddd-agents with `AgentDriveFile::$rankClass`: rank
class and score, matched part, page kind and line, the marked ranges of name and passage, `isBelowCut`, the caption
part of a picture), and the place's answer its count of weaker hits and what it covered
(`DriveNodeListPage::$belowCutCount`, `DriveNodeListPage::$scopeKind`, passed on as `AgentDriveFindResult::$belowCutCount`
and `$scope`).
For the agent the spaces are searched side by side and reranked once per call, weak hits are left out and counted
(content hits the rerank judged below `CloudDrive.settings.search.agentMinRerankScore`, default 0.5; never a name hit,
never a hit without a rerank score),
passage hits come before name hits and hits found by their description alone, and a skipped meaning search is named
(skill reference `external-drives-and-search.md`, "The agent's `findFiles` over a content search").
From 2.21.1 a slow drive service no longer costs the agent its hits: the search of our spaces sends what is left of the
call's deadline as `deadlineMilliseconds` (`DriveSearchRequest::$deadlineMilliseconds`; drive server 3.16.1 then
answers in time with the ranked hits and the passages that came, an older server ignores it). A hit whose passage came
too late (`DriveNodeListItem::$passageOmittedReason` `BUDGET`) stays, is never left out as weak, and the place says
"content passages not loaded in time". With mgamadeus/ddd-agents 2.26.1 a search that still passes the deadline is
answered by ONE search by name over the same spaces (one attempt within 2 s): its hits come marked "content not
searched in time" instead of "not searched in time" with nothing (skill reference `agent-part.md`, "A slow drive
service"). Hosts: update to ddd-agents 2.26.1 for that fallback; nothing to configure.

## Agent part (with mgamadeus/ddd-agents)

Classes below `Services\AI\`, `Entities\AI\` and `Presentation\Mcp\Client\CloudDrive\` register only beside ddd-agents
(`CloudDriveModule::getNamespacesRequiringClasses()`).

- **Store and mounts:** `CloudDriveAgentDriveStoreService` is the drive store behind `agent.files` and the content
  reader of the document tools. `DriveSpaceMountResolverService` (a host overrides it at the same path): one own drive
  per agent space at `spaceKey` `agentSpace:<agentSpaceId>` (kind `agentSpace`, owner `account:<id>` of the agent
  space, scope key `DriveCallContextProvider::buildOwnDriveScopeKey()` of that account), created on first use as
  SYSTEM; every library space the caller reads is mounted read-only. `findAgentAudienceOfCall()` and
  `findWorkingCopyKeyOfCall()` are the further override points. `AgentSpaceDriveSpacesService` reads the agent space
  from the space key. `AgentDriveServiceCallsService` holds the agent side's direct route calls. A call without an
  agent space (an old conversation, a run without a space) gets no own drive and no space mounts, only the external
  drives of the acting account; the space part is the protected seam
  `CloudDriveAgentDriveStoreService::addSpaceMountsOfCall()`.
- **Named mounts:** a call that names `drivespaces/<name>/` the agent space does not mount reaches
  `findNamedMountOfCall()` (ddd-agents 0.22.0 `AgentDriveNamedMountFinder`; an older ddd-agents never asks). It asks the host
  hook `findNamedDriveSpaceMountOfCall($callProvenance, $agentSpace, $mountName): ?DriveSpaceMount` (null by default:
  nothing opens); the host checks its rights and opens the space (e.g. `DriveSpacesService::openOfferedSpace()`), the
  mode rules of every space mount apply on top (`buildSpaceMountOfCall()`). A connected drive never opens by name. A
  host subclass that overrides `AgentDriveStoresService::resolveDrivePath()` adds its third parameter
  `?AgentToolCallProvenance $callProvenance = null` (ddd-agents 0.22.0): the drive tools pass the call.
- **Connected drives in a shared conversation:** the account's own drive connections set "Only for me" that a
  conversation others read leaves out are named to the agent as omission notes
  (`ExternalDriveSpacesService::findOwnConnectionsLeftOutOfConversation()`; ddd-agents 0.21.6), so it tells the owner
  why the drive is missing. A drive management tool refused for an item of a connected drive names only the write
  tools the connection's FILES level allows (`ExternalDriveAgentStoreService::findFilesLevelOfMount()`).
- **Tools** `cloudDrive.management` (`CloudDriveManagementMCPPackage`, skill `CloudDrive.Management`, right
  `CloudDriveAccountRights::USE_DRIVE`): `driveStatus`, `commitDriveChanges`, `getDriveFile`, `listDriveFileEvents`,
  `getDriveSpace`, `organizeDriveFiles`, `createDriveFolder`, `trashDriveFiles`, `restoreDriveFiles`,
  `rescanDriveFileVersion`, `setDriveSpaceSettings`, `showDriveFolder`, `showDriveLocation`; widgets `DriveFolder` and
  `DriveLocation`. `showDriveFolder` opens folders of connected drives too and writes the card's facts (counts, up to
  four thumbnails, more than the first page).
- **Conversation workspace view** (ddd-agents 0.46.0): the write tools report an outcome through
  `AgentToolCallProvenance::reportOutcome()` (`files.moved`, `files.renamed`, `files.described`, `files.trashed`,
  `files.restored`, `files.folderCreated`, `files.saved`); `CloudDriveAgentConversationFilesRecorderService` records a
  download's files, `CloudDriveAgentConversationFileStatesProviderService` answers their scan states under the
  reader's drive rights (gate `CloudDriveModule::AGENT_CONVERSATION_FILES_CLASS`;
  [agent-part.md](.claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md) "Files of a conversation").
- **Connected drives writable by place** (ddd-agents 0.36.0): a connected drive mounts read-only, with consent or
  writable by the effective FILES level of its place; create folder, rename, move and trash through the mount, and
  `copyFiles` into it, are each one outward step of the connection. An older ddd-agents keeps them read-only.
- **People and the agent write the same files:** a version a person saves beside a conversation
  (`agentConversationId` of `…/complete`) is noted there as `DRIVE_FILE_CHANGED_BY_PERSON`
  (`CloudDriveConversationSignalSource`, `DriveAgentConversationNotesService`); the agent's save and the browser sink
  write on top of the newest version they read (`CloudDriveAgentDriveStoreService::findStaleBaseRefusal()`).
- **Browser file sink** (with ddd-agent-browser): `CloudDriveBrowserFileSinkService` writes as the operator through the
  service's upload routes (bulk ingest, untrusted); SYSTEM only on an eval scratch drive.
- **Agent file sink** (with ddd-agents ≥ 2.7.0, the `AgentFileSink` port): `CloudDriveAgentFileSinkService` keeps the
  files the agent's tools make (the image tools' pictures) in the own drive of the call's agent space, in the visible
  folder the file names, under a free name (never overwriting), origin AGENT, scanned, with description and tags; as
  the operator, SYSTEM only on an eval scratch drive. Older ddd-agents: not registered
  ([agent-file-sink.md](.claude/skills/ddd-module-clouddrive-specialist/references/agent-file-sink.md)).
- **Evals:** every case gets a throwaway own drive `evalScratch:<workspaceKey>` seeded from its `scratchFiles`
  (`CloudDriveEvalWorkspaceParticipantService`, SYSTEM); further mounts are read-only during the case, except those
  the case names in `writableMounts` (ddd-agents ≥ 0.21.2; mount name or space key, `*` as wildcard; seam
  `CloudDriveAgentDriveStoreService::isMountWritableInEvalCase()`; the audience's write lock still applies; external
  drives mount by the level of their place as outside an eval, and only FAKE connections mount); the space is erased at the end (`--keepWorkspace` keeps it).
  The space gets the scope keys of the agent space's own drive
  (`DriveSpaceMountResolverService::findOwnDriveScopeKeysOfAgentSpace()`) and the eval owner's own-drive key (seam
  `buildScratchSpaceScopeKeys()`): the agent's tools call it as the conversation's account, without unrestricted
  rights.

## Tests

- **Unit** (`tests/`, no server): the client against recorded answers, the default provider's contract
  (`DefaultDriveCallContextProviderContractTest`), signing, the feed and the outbox, and the module checks
  `ModuleNamespacesTest` (`CloudDriveModule::OWNED_NAMESPACES`; the server owns `…\Entities\Server\`,
  `…\Repo\DB\Server\`, `…\Services\Server\`, `…\MessageHandlers\`), `ShippedDoctrineModelsTest`, `UntrustedSinkScanTest`.
- **Integration** (`tests/Integration/`, against the real server): `DriveServerTestCase` starts the server's reference
  kernel once per process with `php -S` (`DriveTestServer`) in its own database `ddd_clouddrive_client_test_<port>` on
  the server's test PostgreSQL (port 5436), with a credential and a context key made for the process (ingest in the
  request, no scanner, bytes on the local filesystem). Switched on by `DDD_CLOUDDRIVE_SERVER_TEST_DB=1`;
  `DDD_CLOUDDRIVE_SERVER_PATH` (the server package), `DDD_CLOUDDRIVE_SERVER_TEST_PG_PORT`,
  `DDD_CLOUDDRIVE_CLIENT_TEST_PORT` (18089). Inside a host's `vendor/` the suite uses the host's autoloader and hides
  the host's `App\` overrides. The bootstrap removes every `CLOUDDRIVE_*` variable from the process environment, so
  real values of a host's pod never override the suite's own settings.

```bash
php -d memory_limit=2G vendor/bin/phpunit                                       # unit
DDD_CLOUDDRIVE_SERVER_TEST_DB=1 php -d memory_limit=2G vendor/bin/phpunit tests/Integration
```

## Upgrade from 0.9 for a host

1. **Deploy the drive service first** and move the data (a cut-over of the drive's tables and bucket into the
   service; the service keeps the table names). Set the environment above; a host in `x-accel` mode adds the nginx
   location described in the service API (docs/api.md of mgamadeus/ddd-clouddrive-server).
2. **Rights:** remove every DriveSpaceRightsExtension service (tag `clouddrive.space_rights_extension` is gone) and the
   rights test DriveSpaceRightsContractTestCase. Put the rules into a same-path override of
   `DriveCallContextProviderService` (unrestricted rights per right, scope grants per scope key) and test it with
   `DriveCallContextProviderContractTestCase`. Spaces get their scope keys from the host (`replaceScopeKeys()`, or
   `enqueueScopeKeys()` after an anchor moved). Rights constants: `DriveScopeGrant::RIGHT_*` replace those of
   DBDriveSpace.
3. **Overrides take principal keys:** `buildActorDisplayName()` and the other name hooks get `account:<id>` keys; the
   acting / on-behalf hooks of `DriveChangesService` became `DriveCallContextsService::findOnBehalfOfPrincipalKey()` and
   the provider. A same-path subclass of an entity, of DBDriveSpace, of the type policies, of the scanner, of the SVG
   sanitiser or of the rendition service has no place in the host any more; remove it (the service has its own).
4. **No drive tables, workers or crons in the host:** drop the drive's Doctrine models and leave its tables to the
   service; remove the transports `drive_ingest`, `drive_ingest_bulk`, `drive_render` and the transfer transport from
   `messenger.yaml`, their consumers from the worker list, the crons of app:drive:maintain and the object store
   `clouddrive` with its credentials. The link table AgentSpaceDriveSpaces is gone (the own drive is found by its
   space key).
5. **New host tables** `DriveOutboxEntries` and `DriveFeedConsumerCursors` (schema diff), and **two crons**
   `app:clouddrive:outbox:send` and `app:clouddrive:feed:consume`. The mirror tables of connected drives stay, without
   foreign keys; `DriveExternalRenditions` lost `storageKey` and keeps `driveBlobId`.
   **A host that had connected drives with 0.9:** DriveExternalSpaces, DriveExternalItems and DriveExternalRenditions
   lose their foreign key to DriveSpaces, and DriveExternalRenditions also drops the column and index `storageKey`. Run
   this destructive step in the host with the schema-diff tools right after the code deploy, before a connected drive
   is used, and before the host removes rows from or drops its old DriveSpaces table. The package ships no SQL. Until
   the step has run, a mirror row with a space id of the service that the old table lacks fails on the old foreign
   key, and a delete in the old table cascades away the mirror rows whose space id it happens to hold. A missing
   `storageKey` does no harm: the 0.9 column allows NULL.
6. **Config:** keep only the client keys in `config/app/CloudDrive/settings.php` (above); `spaceKinds.php` and
   `typePolicies.php` move to the service. The content URL key must be set (no `APP_SECRET` fallback): since 0.14.0
   `APP_SECURITY_JWT_SIGNING_KEY`, before `CLOUDDRIVE_CONTENT_TOKEN_SECRET`.
7. **Frontend:** `@mgamadeus/ddd-clouddrive` of the same version (answers carry principal keys, `DriveSpace` gains
   `spaceKey`, `ownerPrincipalKey`, `changeSeq`; upload and download paths unchanged).
8. **Beside the agent packages:** ddd-agent-sandbox in its release for ddd-clouddrive 0.10 (its own upgrade steps:
   runner image, the transfer proxy pointed at the drive service, `CLOUDDRIVE_RUNNER_URL` (`CLOUDDRIVE_RUNNER_BASE_URL` before 1.0.0) where the runner
   reaches the service at another address); ddd-agent-browser's downloads write as the job's operator, whose rights
   the service checks.

## Frontend

The npm package `@mgamadeus/ddd-clouddrive` lives in `web/` and is released with the same tag and version: the RTK Query
client (`.`), the drive screen (`./screen`, on the file manager of `@mgamadeus/ddd-admin-ui`), the canvas beside the
agent chat (`./canvas`) and the source of the `DriveFiles` cards of `@mgamadeus/ddd-agents` (`./agents`). The chat
card `DriveFolder` brings its own stylesheet (`@mgamadeus/ddd-clouddrive/styles.css`, no Tailwind; its `data-slot`
attributes are the styling API); a host with its own routes registers only the canvas parts it wants (`kinds`,
`widgets`, `storeOpener`, or `registerCloudDriveFolderCanvas` and the other parts one by one; its own registrations
first, the package keeps them). The card's counts are ICU plural keys of `web/i18n-keys.json` (context
`drive-folder-card`); inside a chat with texts (`AgentsEnvironment.texts`) the card translates through the chat's own
text function like its launcher (keys `%count% file` / `%count% folder` with `one` / `other`), no host step; else
admin-ui's store; the host's `translateFolderCard` overrides both. Its fallback loader
`loadFolderFacts` gets one object with the block's folder, its agent space (`agentSpaceKey`, e.g. a `locationId`) and
the folder's id. See [web/README.md](web/README.md).

## Server messages (text export)

`i18n/server-messages.json` lists the messages this package's endpoints answer with, each with a hint for translators.
A host merges it into its text export with `vendor/bin/ddd-server-messages collect` (mgamadeus/ddd >= 3.42) and never
prunes a key a package lists. After changing a message: `php vendor/bin/ddd-server-messages build`, write the hint of
a new key (at least 40 characters); CI runs `build --check`.

## License

MIT
