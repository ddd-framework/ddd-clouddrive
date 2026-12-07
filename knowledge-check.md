# Knowledge check 0.15.6

Version: 0.15.6
Since: v0.15.5

## Changelog entries

- **Added: the gated drive writes of one turn into one space share one owner card** (`requireWriteAllowed()` puts the
  mount's bundle key on the consent request of `organizeDriveFiles`, `createDriveFolder`, `trashDriveFiles`,
  `restoreDriveFiles`; `setDriveSpaceSettings` unbundled; older ddd-agents without a key) — CHANGELOG.md; SKILL.md
  (agent part); references/agent-part.md (the skill `CloudDrive.Management`: "One card per turn and space"); the
  documentation of `applyWriteConsentBundleKey()` and the comment in `setDriveSpaceSettings`
- composer.json: `require-dev` ddd-agents ^0.28.0; the `suggest` text of ddd-agents names ^0.28.0

## New symbols

- `CloudDriveManagementMCPPackage::applyWriteConsentBundleKey()` (public static) — references/agent-part.md,
  CHANGELOG.md, SKILL.md.
- `CloudDriveManagementMCPPackage::buildWriteConsentBundleKey()` (public static) — references/agent-part.md,
  CHANGELOG.md.
- `CloudDriveManagementMCPPackage::canMountBuildBundleKey()`, `canRequestCarryBundleKey()` (protected static: the
  version checks of the installed ddd-agents, an override point of a test or a same-path subclass) — the method
  documentation. The test classes below `tests/` (`DriveWriteConsentBundleTest`, `StepCardsOwnerConsentsService`,
  `FolderCreatingManagementMCPPackage`, `OlderAgentsFolderCreatingManagementMCPPackage`,
  `FolderTargetAgentDriveStoreService`, `FixedSpaceDriveSpacesService`, `RecordingFoldersDriveNodesService`) are no
  public surface.

## Knowledge pass (a fresh session, not the one that built the change)

- Changelog entries against the code: `requireWriteAllowed()` builds the same `OwnerConsentRequest::forAction()` as in
  0.15.5 and passes it through `applyWriteConsentBundleKey()`; the key is `AgentDriveMount::buildWriteBundleKey()`
  (`drive-write|clouddrive|<space id>`, the store builds every mount with `spaceKey` = the space's id), set only when
  the installed ddd-agents has both `buildWriteBundleKey()` and `withBundleKey()`. `organizeDriveFiles`,
  `createDriveFolder`, `trashDriveFiles` and `restoreDriveFiles` reach it; `setDriveSpaceSettings` builds its request
  itself and carries no key. `require-dev` and the `suggest` text name ^0.28.0. Matches.
- Keys per space: two spaces never share a key (the space id is in it); an internal READ_WRITE mount asks no one, so it
  gets no step. Two mounts of one space (the registry's READ_WRITE outward-visible mount, an explicit
  WRITE_WITH_CONSENT mount) share the key and so a card; each step keeps its own target and consequence line, and the
  bundle read (`findStepsOfBundle()`) hands every step with its own lines to the screen. The Agent.Files write tools of
  ddd-agents put the same key on writes into a drive space of this store, so their steps join the same card.
- Real join rule: a scratch test (not committed) ran the requests the real `requireWriteAllowed()` builds through the
  real `AgentStepConfirmationsService::openForStep()` of ddd-agents 0.28.0, with only its four store methods held in
  memory (`findOpenOfConversation()`, `findOpenStepsOfConversation()`, `supersedeOpenOfTarget()`, `persist()`): writes
  into spaces 77 and 78 in one turn made two cards, a write of the next turn a third; a trash through a
  WRITE_WITH_CONSENT mount of space 77 joined the card of the READ_WRITE mount of space 77; the 26th step started a new
  card; every stored lines hash equals `computeLinesHash()` of its request. The full `OwnerConsentsService` gate
  (settings, messages, decision model, widget) has no database-free path; its click check is real in the suite
  (`StepCardsOwnerConsentsService` defers to the parent for a click).
- Stand-in `StepCardsOwnerConsentsService`: same key, same turn, newest head first, head counted, at most
  `MAXIMUM_STEPS_PER_BUNDLE`, the "added to step #N" text from ddd-agents' own verdict. It does not model: no bundle
  without a turn, reuse of an open step with the same content hash, superseding, open or expired state of the head.
  None of the suite's assertions depends on those.
- Lines hashes: target key, target line and consequence line are built as in 0.15.5 and the bundle key is not hashed
  (`computeLinesHash()`), so steps stored before the update still run. Older ddd-agents (0.17.0 to 0.27.x): the request
  stays without a key, tested through the `canMountBuildBundleKey()` override.
- Bulk restore: a click on the stored call still covers only the first consent target
  (`testAClickOnABulkRestoreStillCoversOnlyTheTargetTheOwnerSawWithBundleKeys`); the second target reads differently
  and fails closed.
- New symbols: both public statics are named in references/agent-part.md and CHANGELOG.md; the protected version checks
  are documented on the methods. The agent skill `CloudDrive.Management` needs no change (the "added to step #N" answer
  comes from ddd-agents).
- Tests: 573 tests, 2646 assertions, 75 skipped (`php -d apc.enable_cli=0 vendor/bin/phpunit`); `ddd-knowledge-check
  release --since v0.15.5`: 2 new symbols, 2 named, 706 symbols and 19 links consistent, only the version of
  composer.json (0.15.5 until the release) open.
- No gaps that block the release; the points below are recorded.

## Open points

- `StepCardsOwnerConsentsService` models ddd-agents' bundle join (same key, same turn, at most 25 steps) without its
  store; the claim of all steps, the bundle hash and the discard are ddd-agents' and tested there
  (`AgentStepConfirmationBundlesDatabaseTest`). The tests here prove the keys the tools set and that each stored step
  runs through ddd-agents' own lines-hash check.
- A bulk `trashDriveFiles` / `restoreDriveFiles` call is one stored step (the whole call); a click on it covers only the
  consent target the owner saw, further targets of the same call fail closed (unchanged since 0.15.5). Bundling joins
  separate calls, it does not split one call into steps.

- Inside a bundle ddd-agents supersedes no older step (`supersedeOpenOfTarget()` skips steps with a bundle key). Two
  `organizeDriveFiles` calls of one turn for the same file with other arguments (a corrected `moveTo` or `rename`)
  stay open on one card with identical lines (the target line names only `path`), and the click runs both in order.
  Before 0.15.6 only the newer one could run. A fix belongs in ddd-agents (supersede within a bundle) or here (the
  target line names `moveTo` / `rename`).
- `testADiscardedCardRunsNoStep` asserts only that nothing ran before the click; the discard itself is ddd-agents'.
  No test in this suite puts two spaces into one turn; the scratch run above covered it.

Carried over from 0.15.5:

- A bulk `restoreDriveFiles` that names references in several mounts restores those before the first consent target
  in the held try; the owner's click runs the stored call again, so these are restored once more (the service's
  restore of a live node) before the consent target.
- `rescanDriveFileVersion` asks no consent and checks no mount mode (a version id under the call's read right, the
  write right checked by the service): it changes no content, name, place or audience; a clean result releases bytes
  that were written through a gated write.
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
