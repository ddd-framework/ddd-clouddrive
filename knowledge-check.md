# Knowledge check 0.15.5

Version: 0.15.5
Since: v0.15.4

## Changelog entries

- **Fixed: ddd-agents' setting `AI.drives.outwardWritesNeedConsent` takes effect for shared spaces**
  (`CloudDriveAgentDriveStoreService::buildMount()` keeps the granted mode with `isOutwardVisible`; ddd-agents decides
  through `AgentDriveMount::getEffectiveWriteMode()`; reference mounts of `findMountsOfReference()` stay undecided =
  consent) — CHANGELOG.md; SKILL.md (agent part, troubleshooting row); references/agent-part.md (drive store and mounts:
  "Writes into a shared space (0.15.5)", imports for the agent); the class documentation of `buildMount()`,
  `buildSpaceMountOfCall()`, `findMountsOfReference()` and `DriveSpaceMount`
- **Changed: the consequence line of a drive write step is a text key**
  (`CloudDriveManagementMCPPackage::buildWriteConsentConsequenceLine()`) — CHANGELOG.md; SKILL.md (agent part);
  references/agent-part.md; the method's documentation
- **Security: restore asked no consent on a WRITE_WITH_CONSENT mount (since 0.1.0)** (`restoreDriveFiles` through
  `requireWriteAllowed()`, `#[MCPToolRequiresOwnerConfirmation]`, new last optional argument `OwnerConsentsService`; the decision on
  `rescanDriveFileVersion`, `setDriveSpaceSettings`, `commitDriveChanges`) — CHANGELOG.md; references/agent-part.md
  (the skill `CloudDrive.Management`: owner consent of the write tools); the documentation of both tools
- composer.json: the `suggest` text of ddd-agents names ^0.27.2; `require-dev` ddd-agents ^0.27.2

## New symbols

- `CloudDriveManagementMCPPackage::buildWriteConsentConsequenceLine()` (public static) — references/agent-part.md,
  SKILL.md.
- `CloudDriveManagementMCPPackage::buildRestoreTargetPath()` (public static) — references/agent-part.md, CHANGELOG.md. The test classes below `tests/` (`SharedSpaceOutwardWriteConsentTest`, `RestoreDriveFilesConsentTest`, their
  support classes) are no public surface.

## Knowledge pass (a fresh session, not the one that built the change)

- Pending.

## Open points

- With the setting false, a copy whose flow rule asks for consent is refused (`needsOwnerConsent`) and no card asks
  for it; a host that wants the card for those files keeps the setting true or decides per space in the hook.
- A shared space reached only through `findMountsOfReference()` still asks for consent with the setting false (the
  store builds those mounts without the registry); the write tools take their target mount from the registry, so no
  write runs through such a mount today.
- The trait's class documentation says "the console application exits on SIGTERM / SIGINT right away"; it does so on
  SIGQUIT too (wording only; carried over from 0.15.4).
- README Install step 5 says a supervisor must forward SIGTERM; a supervisor that forwards SIGQUIT works as well
  (wording only; carried over from 0.15.4).
- A host whose CLI has APCu on and no `redis` cache group passes `canHoldLocks()` with a per-host lock: two pods can
  each run a consumer or sender (the troubleshooting row names `apc.enable_cli=1` for a single host only).
- A signal that arrives before the lock is taken still lets the run handle one page or entry before it stops.
- The 120 s outbox lock is not a hard bound on one entry while `maxDurationSeconds` is 0; the overlap is made safe by
  the operation key, not by the lock.
- `ExternalDriveSpacesService` refuses an unusable connection with the sentence "(disconnected, expired or paused)",
  which does not name a revoked grant (wording only; the 403 is right).
- `GRANT_REVOKED` shares the reason code `CONNECTION_EXPIRED` (no distinct code, so screens before 0.15.2 keep
  locking the place); a screen that must tell the two apart reads the place's `status`.
- `includeSystem` true is answered to any reader of a space, not only to a manager; system nodes are hidden, not
  protected; a host that treats them as private restricts the parameter itself (carried over from 0.15.0).
- A drive kept readable by reference only (`findMountsOfReference()`) answers paths `drivespaces/<name>/…` that do not
  resolve in a later call unless `findNamedDriveSpaceMountOfCall()` answers the name; the agent keeps working with the
  references (carried over from 0.15.1).
- With this client on a drive service before 0.5.0, `findFiles` with `in` = a system folder answers no hits and no
  note (carried over from 0.15.0).
- The text manifest script has no automated test in this package (carried over from 0.15.0).
- `DriveContentStreamsService::createContentStreamResponse()` turns a missing, short or public `JWT_HASH_KEY` into an
  `InternalErrorException` (500) on every content fetch (carried over from 0.14.0).
- The drive service (mgamadeus/ddd-clouddrive-server) still signs its own delivery and upload tokens with its own HMAC
  format (carried over from 0.14.0).
- The origin filter is not offered by the npm screen's filter bar yet (carried over from 0.13.0).
- The browser sink's refusal of an unscanned system folder is per file; the scan rule is enforced by the client only;
  with a service before 0.5.0 `.agent` counts as scanned; a process whose first settings read fails refuses only `work`
  for 30 s (carried over from 0.15.0).
- `listFiles` at a root that hides system folders gives no count when the folder spans several pages (carried over
  from 0.15.0).
