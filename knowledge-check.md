# Knowledge check 2.7.0

Version: 2.7.0
Since: v2.6.0

## Changelog entries

- **feat: fewer drive calls per agent step.** One step of an agent conversation (the mounts of its context, a listing, a read, the cards of three files, a copy, the file states of the results) made 55–59 drive calls; it makes 27 now, 35 in the step that creates the conversation's working copy (`tests/Unit/Agents/AgentStepDriveCallsTest.php`, `DRIVE_STEP_REPORT=1` prints the table per step): - **Read memo of the client:** `DriveServiceClient` answers a repeated read of `GET /spaces/{id}`, `POST /spaces/query` and `GET /system/spaces/keys/{key}` (a missing key too: the fact is kept, every hit throws a fresh exception for its caller) from the process for 10 s, `GET /nodes/{id}` and `GET /spaces/{id}/resolve` for 3 s (`DriveServiceClient::DEFAULT_READ_MEMO_SECONDS_BY_ROUTE`). Working copies are never kept (`DriveServiceClient::NEVER_MEMOIZED_ROUTE_PREFIXES`, whatever the settings say: the sandbox runner changes them directly). The key holds the tenant (URL and credential), the database scope and the call context's claims (principal, audience, grants): an answer is never reused for another caller. Every write of the client (anything but GET, HEAD and the query POSTs of `DriveServiceClient::READ_ONLY_POST_ROUTES`) empties it; the find-or-create of a working copy (`DriveServiceClient::WORKING_COPY_ENSURE_ROUTE`) only when it answers a working copy this process has not seen (`DriveServiceClient::MAX_SEEN_WORKING_COPIES`). A new worker job (`WorkerStateResetterInterface`), a new request of a long-running runtime and every consumed message (`kernel.reset`) and a switch of the database scope (`ScopeBoundServiceStateInterface`) empty it too. - **Emptied when the agent's tools may have written elsewhere** (ddd-agents 2.19.0+, `CloudDriveProcessReadCachesInvalidatorService`): at the start of every step of a turn and after the parallel tool calls of a step joined from their child processes, so the model never reads its own write stale. - **Paths of the file states by C6 alone** (`DriveNodesService::findNodeIdByPath()`): the states come from the one C1 batch by node ids after it, no `GET /nodes/{id}` per path. - **A read commits its uncommitted source with one read of the entries** (`commitUncommittedSources()`, as the cards and copies do), not two. — .claude/skills/ddd-module-clouddrive-specialist/SKILL.md (troubleshooting row "too many drive calls per agent step": the read memo, its routes and seconds, keys, what empties it, `DriveNodesService::findNodeIdByPath()`, `AgentStepDriveCallsTest`); README › settings `service` (`readMemoEnabled`, `readMemoSecondsByRoute`)
- **feat: the drive's calls are counted by route:** `DriveServiceClient::findCallCountsOfProcess()` (`DriveRouteCallCounts`: sent attempts and memo hits per route since the process started). With ddd-agents 2.19.0 or later the turn's `turnEnd` event carries them as `outboundCalls.clouddrive` (`CloudDriveOutboundCallCountsProviderService`), printed per turn by `app:agent:inspect <id> --outbound-calls`. — .claude/skills/ddd-module-clouddrive-specialist/SKILL.md (same row: `findCallCountsOfProcess()`, `DriveRouteCallCounts`, the provider and `CloudDriveModule::AGENT_OUTBOUND_CALL_COUNTS_PROVIDER_CLASS`); ddd-agents › observability skill › trace-and-turn-events.md ("The outbound calls of a turn") for the event side; version named (2.19.0) in this pass
- **The read memo is on by default.** A read of the same caller within its seconds no longer reaches the service: a space, a node or a path another party changed is seen after at most 10 s (spaces), 3 s (nodes, paths), or at once after any write of this process. Settings (`CloudDrive.settings.service`): `readMemoEnabled` (true; false switches it off) and `readMemoSecondsByRoute` (route template → seconds; 0 removes a route). A host that knows of a change made elsewhere calls `DriveServiceClient::forgetReadMemo()`. Beside ddd-agents 2.19.0 the memo is emptied at every step start and after each fork join, so the parallel tool calls a step ran in child processes are read fresh; with ddd-agents 2.18.x (no such hook) a file a child moved, renamed or deleted can still resolve to its old node in the turn worker until the next write of this process or for up to 3 s: set `readMemoEnabled` false there, or move ddd-agents along. — .claude/skills/ddd-module-clouddrive-specialist/SKILL.md (same row) and README › settings; CHANGELOG › Host / operator (fork-join children of ddd-agents count as "elsewhere": added in this pass)
- **Rights in the read memo:** a grant or right revoked by another process (another pod, the admin screen of another host process, the service itself) can still answer from the memo for up to 3 s (nodes, paths) or 10 s (spaces, space queries, space keys), at most until the next step start of an agent turn, and only to the same principal with the same audience and grants it was read for: the memo never answers another principal, tenant or database scope. A revoke made through this process empties the memo at once. A host that needs every read checked against the service's current rights sets `CloudDrive.settings.service.readMemoEnabled` to `false` (the strict mode); `readMemoSecondsByRoute` shortens single routes. — .claude/skills/ddd-module-clouddrive-specialist/SKILL.md (same row: rights effect, strict mode; a write of another process, also a fork-join child, does not empty it: added in this pass)
- **Process state reset on a scope switch and per job:** a worker that switches database scopes (Core's `EntityManagerFactory::setActiveScope()`) now empties the drive caches keyed by ids of the scope database or of the tenant's drive (own drives by agent space, operator contexts and mount names by account, scan wait budgets, upload reservations, the call contexts and the operator behind an agent, the drive service's settings, space labels and offers, the agent's prefetched pages and remembered mounts); before, they could answer the next tenant's job with the same ids. The same caches are emptied per Messenger job: the client's read memo, the call contexts, the own drives, upload reservations, mount names and space labels before a consumed job whose handler resets the worker state (`WorkerStateResetterInterface`; Core's default, an `AppMessageHandler` with `RESET_WORKER_STATE_BEFORE_JOB` false keeps them), the agent's prefetched pages, remembered mounts, operator contexts and scan wait budgets after every consumed message (Symfony's `kernel.reset`). Classified in `config/process-state-classification.php`, enforced by `tests/ProcessStateInventoryTest.php`. — .claude/skills/ddd-module-clouddrive-specialist/SKILL.md (same row: `ScopeBoundServiceStateInterface`, `config/process-state-classification.php`, `ProcessStateInventoryTest`); Core › `ddd-service-specialist` › references/database-scopes.md (the interface, the resetter pass, the inventory); CHANGELOG › Host / operator (which caches reset before a job and which after a message: made precise in this pass)
- **No floor on ddd-agents:** the provider registers only where ddd-agents' `AgentOutboundCallCountsProvider` exists (`CloudDriveModule::AGENT_OUTBOUND_CALL_COUNTS_PROVIDER_CLASS`, below `Services\AI\CallCounts\`), the read memo's invalidator only where `AgentProcessReadCachesInvalidator` exists (`CloudDriveModule::AGENT_PROCESS_READ_CACHES_INVALIDATOR_CLASS`, below `Services\AI\ReadCaches\`); with ddd-agents 2.18.x (or without it) the classes are neither services nor loaded. `require` and `conflict` stay. — CHANGELOG › Host / operator (written in this pass, checked: the suite with ddd-agents 2.18.1 installed skips the provider test and passes; with ddd-agents HEAD it runs and passes)
- **No public or protected signature changed** (`git diff v2.6.0..HEAD -- src web`: additions only). Eleven services gained interfaces (`ScopeBoundServiceStateInterface`, and `WorkerStateResetterInterface` or Symfony's `ResetInterface`): a host subclass of one of them that declares its own `reset()`, `resetStateForScopeChange()` or `resetWorkerStateForNewJob()` now has it called on a scope switch or per job; keep it idempotent and call the parent. — CHANGELOG › Host / operator (written in this pass, checked with `git diff v2.6.0..HEAD -- src web`)
- **Route template of a working copy by key:** `DriveServiceClient::buildRouteTemplate()` names `PUT /spaces/{id}/workingCopies/<key>` as `PUT /spaces/{id}/workingCopies/{key}` (the request budget's message and the counts). — .claude/skills/ddd-module-clouddrive-specialist/SKILL.md (request budget row: `DriveServiceClient::buildRouteTemplate()`); CHANGELOG › Host / operator
- **Narrow `previewState` / `previewKinds` when spreading generated rows into `DriveNodeListItem`:** a host whose generated API types give a drive row's `previewState` as `string` and `previewKinds` as `string[]` cannot spread such a row into the package's `DriveNodeListItem` as is, which types them as the unions `DrivePreviewState` and `DrivePreviewKind[]`. Map both fields to the union values (and drop unknown ones) before the spread. — CHANGELOG › Host / operator (checked against web/src/types.ts: `DrivePreviewState` is the union `PENDING | RUNNING | READY | FAILED | NOT_APPLICABLE`, `previewKinds?: DrivePreviewKind[]`); a host-side typing note, no package change

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `CloudDriveModule::AGENT_OUTBOUND_CALL_COUNTS_PROVIDER_CLASS` | src/Modules/CloudDrive/CloudDriveModule.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `CloudDriveModule::AGENT_PROCESS_READ_CACHES_INVALIDATOR_CLASS` | src/Modules/CloudDrive/CloudDriveModule.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `CloudDriveOutboundCallCountsProviderService` | src/Domain/CloudDrive/Services/AI/CallCounts/CloudDriveOutboundCallCountsProviderService.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `CloudDriveProcessReadCachesInvalidatorService` | src/Domain/CloudDrive/Services/AI/ReadCaches/CloudDriveProcessReadCachesInvalidatorService.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveNodesService::findNodeIdByPath()` | src/Domain/CloudDrive/Services/DriveNodesService.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveRouteCallCount` | src/Domain/CloudDrive/Entities/Remote/DriveRouteCallCount.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveRouteCallCounts` | src/Domain/CloudDrive/Entities/Remote/DriveRouteCallCounts.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveServiceClient::DEFAULT_READ_MEMO_SECONDS_BY_ROUTE` | src/Domain/CloudDrive/Services/Remote/DriveServiceClient.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveServiceClient::MAX_READ_MEMO_ENTRIES` | src/Domain/CloudDrive/Services/Remote/DriveServiceClient.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveServiceClient::MAX_SEEN_WORKING_COPIES` | src/Domain/CloudDrive/Services/Remote/DriveServiceClient.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveServiceClient::NEVER_MEMOIZED_ROUTE_PREFIXES` | src/Domain/CloudDrive/Services/Remote/DriveServiceClient.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveServiceClient::READ_MEMO_NOT_FOUND_ROUTES` | src/Domain/CloudDrive/Services/Remote/DriveServiceClient.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveServiceClient::READ_ONLY_POST_ROUTES` | src/Domain/CloudDrive/Services/Remote/DriveServiceClient.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveServiceClient::WORKING_COPY_ENSURE_ROUTE` | src/Domain/CloudDrive/Services/Remote/DriveServiceClient.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveServiceClient::findCallCountsOfProcess()` | src/Domain/CloudDrive/Services/Remote/DriveServiceClient.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveServiceClient::findReadMemoSeconds()` | src/Domain/CloudDrive/Services/Remote/DriveServiceClient.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveServiceClient::forgetReadMemo()` | src/Domain/CloudDrive/Services/Remote/DriveServiceClient.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveServiceReadMemoEntry` | src/Domain/CloudDrive/Services/Remote/DriveServiceReadMemoEntry.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |

## Knowledge pass (a fresh session, not the one that built the change)

Checked by a session that did not build the change, over `git diff v2.6.0..HEAD` (cdfe73d), `## Unreleased`, the
clouddrive skill and README, Core's `ddd-service-specialist` › database-scopes.md, against `DriveServiceClient`,
`DriveServiceReadMemoEntry`, `DriveNodesService`, the eleven services that gained reset interfaces,
`CloudDriveModule`, `config/process-state-classification.php` and the new tests; the wiring was checked in a container
compiled from ddd-agents' test kernel with `CloudDriveModule` added (Core 4.6.0, ddd-agents HEAD).

- Skills new or updated, their `description` triggers: no new skill. `ddd-module-clouddrive-specialist` description
  gained the trigger "stale reads" (1019 of 1024 characters) so a question about a drive read that lags a change
  reaches the read memo row; the rest routes through "a drive call answers 4xx/503, busy or 429 rate" and "wiring
  agent". All 16 new public symbols are named in SKILL.md.
- References and READMEs updated: SKILL.md troubleshooting row and README › settings (in the change); SKILL.md (a
  write of another process, fork-join children included, does not empty the memo), the description trigger, the
  CHANGELOG Host / operator part (ddd-agents version 2.19.0 named, no floor, signature check, the reset moments per
  service, fork-join staleness) in this pass.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): no symbol renamed or
  removed. "Beside the next ddd-agents release" replaced by 2.19.0; "the same caches are emptied before each Messenger
  job" was too broad (four services reset after each consumed message through `kernel.reset`, the others before a job
  whose handler resets the worker state), rewritten. The comments of `CloudDriveModule::AGENT_OUTBOUND_CALL_COUNTS_PROVIDER_CLASS`
  and its namespace entry still say "its next release" (code, left for the builders). The `DriveSpacesService` comment
  that a host's job reset calls `resetWorkerStateForNewJob()` was already corrected in the change. `ddd-standards`:
  nothing concerned (the memo hashes the credential into an in-process key only; no token, link or setting moved to env).
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "The agent moved a file but the next step still resolves the old path for a few seconds; why?" →
    `ddd-module-clouddrive-specialist` (trigger "stale reads") › troubleshooting row: read memo, 3 s for paths, not
    emptied by a write of another process (fork-join child), `readMemoEnabled` / `forgetReadMemo()`.
  - "A multi-tenant worker switches database scopes; can the drive answer tenant B from tenant A's caches?" →
    `ddd-module-clouddrive-specialist` (same row: scope switch empties every drive cache, the classification file) and
    Core's `ddd-service-specialist` › database-scopes.md.
- Review of the change (code, not knowledge), findings for the builders:
  - Tenant isolation holds. The memo key carries the service URL and credential (hashed), the scope memo identity
    (scope key with generation and close revision), the call context's claims (mode, principal, audience,
    on-behalf-of, unrestricted rights, scope grants), method, service path, sorted query and body; only answers under
    300 are kept (the send path throws for every other status) plus the 404 of a space key; a scope switch, a new job,
    `setSettings()` and every write through `send()` / `startJsonAttempt()` (uploads by `sendBytes()`, forwarded admin
    writes, side-by-side batches) empty it. No drive call bypasses the client. In the compiled container the ten
    services of a build without ddd-agent-browser are in `ScopeBoundServiceStatesResetter` (the browser sink needs
    ddd-agent-browser), the four `ResetInterface` services carry `kernel.reset` with method `reset`, and the
    `WorkerStateResetterInterface` ones carry `ddd.worker_state_resetter`.
  - Staleness across processes: a write in a ddd-agents fork-join child (parallel tool calls of one step run in child
    console processes by default) does not empty the turn worker's memo; a moved, renamed or deleted node can still
    resolve from it for up to 3 s, a space for 10 s. Documented in this pass; a child could report its writes, or the
    parent could forget the memo after joining a batch with writes.
  - `PUT /spaces/{id}/workingCopies/{key}` is memoized and neutral, but it may create a working copy, which can change
    the answer of the memoized `GET /spaces/{id}/newestWorkingCopy` for up to 10 s; and the runner, which talks to the
    service directly, can close a working copy the memo still hands out.
  - The kept 404 of a space key stores the exception instance and rethrows the same object: a second caller gets the
    first call's trace, message audience (`applyAnswerAudience()`) and its issues-log mark (`IssuesLogService::markLogged()`).
  - The read memo is reset per job only for handlers that reset the worker state, and never by `kernel.reset`: in a
    long-running HTTP runtime (worker mode) it lives across requests for its seconds (same principal only).
  - The provider stays optional: the suite passes with ddd-agents 2.18.1 (820 tests, 86 skipped, the provider test
    among them) and with ddd-agents HEAD (820 tests, 85 skipped).

## Fixes after the knowledge pass (before the release, by the builders)

Every finding of the pass above that concerns the read memo is fixed before the release; the entries above, the
symbol table, SKILL.md (troubleshooting row "too many drive calls per agent step"), README › settings and the CHANGELOG
were updated with the fixes.

- FIXED: staleness across processes. Beside ddd-agents 2.19.0 the memo is emptied at every step start and after each
  fork join (`CloudDriveProcessReadCachesInvalidatorService` implements ddd-agents' `AgentProcessReadCachesInvalidator`,
  registered only beside it: `CloudDriveModule::AGENT_PROCESS_READ_CACHES_INVALIDATOR_CLASS`). Test:
  `tests/Unit/Agents/CloudDriveProcessReadCachesInvalidatorTest.php` (a child's rename read stale without the hook,
  fresh after it). With ddd-agents 2.18.x the limit stays as documented (strict mode `readMemoEnabled` false).
- FIXED: working copies. No working-copy route is kept any more (`DriveServiceClient::NEVER_MEMOIZED_ROUTE_PREFIXES`,
  even when `readMemoSecondsByRoute` names one); `READ_MEMO_ENSURE_ROUTES`, `READ_MEMO_NEUTRAL_WRITE_ROUTES` and
  `isReadMemoEnsureRoute()` are removed (never released). The find-or-create (`DriveServiceClient::WORKING_COPY_ENSURE_ROUTE`)
  empties the memo when it answers a working copy the process has not seen (created, or a new one after the runner
  closed the old; `DriveServiceClient::MAX_SEEN_WORKING_COPIES`). Test: `DriveServiceReadMemoTest::testWorkingCopiesAreNeverKeptAndTheirCreationEmptiesTheMemo`.
- FIXED: the kept 404 of a space key keeps the facts (message, reason, release, epoch), not the exception: every hit
  throws a fresh `DriveServiceNotFoundException` with the caller's answer audience. Test:
  `DriveServiceReadMemoTest::testAMissingSpaceKeyIsKeptUntilTheKeyIsCreatedAndEveryHitThrowsAFreshException`.
- FIXED: `kernel.reset`. `DriveServiceClient` implements Symfony's `ResetInterface` (`reset()` empties the memo): no
  kept answer carries across requests of a long-running runtime or messages of a worker. Test:
  `DriveServiceReadMemoTest::testKernelResetEmptiesTheMemo`.
- FIXED: the comments of `CloudDriveModule` name ddd-agents 2.19.0.
- Per-step calls after the fixes (`DRIVE_STEP_REPORT=1`): 35 in the step that creates the conversation's working copy,
  27 in every further step (memo emptied at its start); before the change 59 / 55.
