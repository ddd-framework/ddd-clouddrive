# Knowledge check 0.15.3

Version: 0.15.3
Since: v0.15.2

## Changelog entries

- **Fixed: the feed consumer and the outbox sender hand their lock over on shutdown** (`DriveFeedConsume`,
  `DriveOutboxSend` implement `SignalableCommandInterface` through `StopsOnShutdownSignalTrait`: SIGTERM, SIGINT,
  SIGHUP; first signal finishes the current page / entry, second releases at once) — CHANGELOG.md; README.md (Install
  step 5, Change feed and outbox: feed and outbox); SKILL.md (host duties step 4, two troubleshooting rows); the class
  documentation of both commands and of the trait
- **Changed: the outbox sender's lock lives 120 s** (`DriveOutboxSend::LOCK_SECONDS`), pauses capped at half the
  lock (`getMaxPauseSeconds()`), the feed keeps 300 s — CHANGELOG.md; README.md (Change feed and outbox); SKILL.md
  (troubleshooting row)
- **Changed: a cache that cannot hold locks ends either run with failure** (`canHoldLocks()` behind `method_exists()`,
  `DriveFeedConsume::buildLockUnavailableMessage()`) — CHANGELOG.md; README.md (Install step 5); SKILL.md
  (troubleshooting row)

## New symbols

- `StopsOnShutdownSignalTrait` (`getSubscribedSignals()`, `handleSignal()`, `isShutdownRequested()`,
  `getShutdownExitCode()`, `releaseHeldLock()`, `$receivedShutdownSignal`) — CHANGELOG.md; SKILL.md; README.md
- `DriveFeedConsume::getLockCache()`, `canHoldConsumerLock()`, `buildLockUnavailableMessage()`, `releaseHeldLock()`,
  `continueAfterPage()`, `getMaxPauseSeconds()` — CHANGELOG.md; the class documentation
- `DriveOutboxSend::getDriveOutboxService()`, `getLockCache()`, `canHoldSenderLock()`, `acquireSenderLock()`,
  `releaseSenderLock()`, `releaseHeldLock()`, `continueAfterEntry()`, `getMaxPauseSeconds()` — CHANGELOG.md; the class
  documentation
- Test fakes below `tests/` (`InMemoryLockCache`, `PagedDriveFeedConsumerService`, `LockedDriveFeedConsumeCommand`,
  `EntryByEntryDriveOutboxService`, `LockedDriveOutboxSendCommand`) and the tests `DriveFeedConsumeShutdownTest`,
  `DriveOutboxSendShutdownTest` are no public surface.

## Knowledge pass (a fresh session, not the one that built the change)

- Pending.

## Open points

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
