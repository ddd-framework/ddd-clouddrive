# Knowledge check 0.15.4

Version: 0.15.4
Since: v0.15.3

## Changelog entries

- **Fixed: SIGQUIT hands the lock over too** (`StopsOnShutdownSignalTrait::getSubscribedSignals()` adds SIGQUIT, the
  stop signal of the official PHP images; `DriveFeedConsume`, `DriveOutboxSend` treat it like SIGTERM: finish the
  current page / entry, release the lock, exit `128 + 3`) — CHANGELOG.md; README.md (Install step 5, Change feed and
  outbox: feed and outbox); SKILL.md (host duties step 4, troubleshooting row); the class documentation of both
  commands and of the trait

## New symbols

- None. The change adds a signal to `StopsOnShutdownSignalTrait::getSubscribedSignals()`; no class, method, constant
  or property is new. `DriveFeedConsumeShutdownTest` (below `tests/`) is no public surface.

## Knowledge pass (a fresh session, not the one that built the change)

- Read the net diff v0.15.3..HEAD (the trait, both commands' class documentation, the test, CHANGELOG, README, SKILL)
  against Symfony Console 7.4's signal path (`Application::doRunCommand()`, `SignalRegistry`).
- First SIGQUIT checked: SIGQUIT is one of the console's application signals (`SIGINT`, `SIGQUIT`, `SIGTERM`, `SIGUSR1`,
  `SIGUSR2`, `SIGALRM`). With a dispatcher the application's handler dispatches the signal event, then calls
  `handleSignal()` for a subscribed signal and exits only when the result is not false; without a dispatcher only the
  command's handler runs, with the same rule. The trait answers false to the first signal, so the process goes on,
  exactly as for SIGTERM. Before this change SIGQUIT was handled by the application alone and ended the process with
  exit code 0 without running `finally`. Verified live against the installed console (with and without a dispatcher):
  the loop survives the first SIGQUIT, `finally` runs, the exit code is 131.
- Exit code checked: `getShutdownExitCode()` and the second-signal path both answer `128 + signal`, 131 for SIGQUIT.
- Checked: Core's `WorkerMonitoringSubscriber` listens to the console signal event only to report the stop (3 is
  among its `STOP_SIGNALS`); it does not change the exit code.
- Checked: no doc, skill or class documentation of the package lists only SIGTERM, SIGINT and SIGHUP outside the
  0.15.3 changelog entry and the 0.15.3 knowledge record (history, kept as written).

## Open points

- The trait's class documentation says "the console application exits on SIGTERM / SIGINT right away"; it does so on
  SIGQUIT too (wording only).
- README Install step 5 says a supervisor must forward SIGTERM; a supervisor that forwards SIGQUIT works as well
  (wording only).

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
