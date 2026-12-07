# Knowledge check 0.15.7

Version: 0.15.7
Since: v0.15.6

## Changelog entries

- **Fixed: the owner's card of `organizeDriveFiles` shows the destination and the new name** (consequence line from
  `CloudDriveManagementMCPPackage::buildOrganizeConsentConsequenceLine()`, text keys of `DriveOrganizeConsentStepTexts`
  in `i18n/server-messages.json`; the target line names the node's path also for a `drive/<id>` argument, organize and
  trash) — CHANGELOG.md; SKILL.md (agent part); references/agent-part.md ("What the owner sees and how a step is
  keyed"); the class documentation of `DriveOrganizeConsentStepTexts`
- **Fixed: one file named two ways was two consent targets** (target key `<tool>|<space id>:<node id>` for organize,
  trash, restore; `CloudDriveManagementMCPPackage::buildNodeTargetKey()`; old form for a node without ids) — CHANGELOG.md;
  SKILL.md; references/agent-part.md; the method documentation
- **Changed: a rename and a move of one file in two calls are two steps** (the organize key carries the kind,
  `CloudDriveManagementMCPPackage::findOrganizeChangeKind()`; the tool description asks for one call) — CHANGELOG.md;
  references/agent-part.md; the description of `organizeDriveFiles`
- Host step: stored organize, trash and restore steps fail closed after the update and are asked again; a host that
  pins its agent surface regenerates it (description of `organizeDriveFiles`) — CHANGELOG.md, references/agent-part.md

## New symbols

- `DriveOrganizeConsentStepTexts` (class, six `…_CONSEQUENCE_LINE_MESSAGE` constants) — references/agent-part.md,
  CHANGELOG.md, i18n/server-messages.json (with hints).
- `CloudDriveManagementMCPPackage::buildNodeTargetKey()`, `findOrganizeChangeKind()`,
  `buildOrganizeConsentConsequenceLine()`, `buildWorkspacePathOfNode()` (public static) — references/agent-part.md,
  CHANGELOG.md, SKILL.md.
- `CloudDriveManagementMCPPackage::ORGANIZE_CHANGE_MOVE`, `ORGANIZE_CHANGE_RENAME`, `ORGANIZE_CHANGE_METADATA` —
  references/agent-part.md.
- `requireWriteAllowed()` (protected) takes two new optional last arguments (`$consequenceLine`, `$targetKey`); callers
  without them build the request as before — the method documentation.
- Test classes below `tests/` (`OrganizeDriveFilesConsentTest`, `OrganizingManagementMCPPackage`,
  `OrganizedNodesDriveNodesService`; `StepCardsOwnerConsentsService` models the 0.28.1 replacement when the installed
  ddd-agents has `AgentStepConfirmationsService::REPLACED_IN_BUNDLE_TEXT`) are no public surface.

## Knowledge pass (a fresh session, not the one that built the change)

Done by a session that did not build the change, against ddd-agents 0.28.1 from Packagist (`require-dev` raised to
^0.28.1, `suggest` names ^0.28.1): full suite 582 tests, 75 skipped (the bundle-replacement test
`testAPathAndAReferenceReplaceEachOtherInABundle` runs and passes); `ddd-knowledge-check release --since v0.15.6`.

- Card = execution: the destination line is `buildWorkspacePathOfNode()` of the same resolved `$targetFolderNode`
  that `moveNode()` receives, the new name is the same trimmed `$newName`; the target line is the resolved node's
  path. The drive service stores the name as sent (no suffix, no normalisation; a taken name is refused, not renamed).
- Lines hash: ddd-agents hashes the target key and the two English lines (`AgentStepConfirmation::computeLinesHash()`,
  `OwnerConsentLine::render()` with `strtr`, one pass); the click rebuilds the request from the stored arguments
  through the same resolution, so a changed folder, name or key fails closed. Organize, trash and restore steps stored
  by 0.15.6 carry another key, so their hash differs and they fail closed (`testAStepStoredWithTheOldLinesFailsClosed`).
- Keys: `<space id>:<node id>` is unique per node; the kind order is fixed (move, rename, metadata), independent of the
  argument order; a second move replaces the first, a move and a rename stay two steps.
- Rights and existence: the key and the lines use only the nodes `requireNodeOfArgument()` already resolved (an
  unresolvable reference answers NotFound before any consent request, as in 0.15.6); `buildPath()` is a read of a
  node the call already reads; no write, no rights bypass.
- Card text: every line goes through `ModelText` (escaped, not translated as markup); the package's default
  placeholder fill is one regex pass, so a name holding `%audience%` is not filled twice.
- Server messages: the six constants of `DriveOrganizeConsentStepTexts` each have one entry with a hint in
  `i18n/server-messages.json`.

## Open points

- `require-dev` is ddd-agents ^0.28.1 and `suggest` names it (raised in the knowledge pass); the changelog entry does
  not name the raise yet (to add at the release).
- A `rename` is checked (`DriveNode::findInvalidNameReason()`: `/`, control characters, more than 255 characters) only
  in `moveNode()`, after the consent request: an invalid name reaches the card and fails on the click (nothing runs).
- Unicode format characters (bidi overrides U+202A–U+202E, U+2066–U+2069, zero-width characters) are valid in a name
  and shown as they are: `Invoice<U+202E>fdp.exe` reads `Invoiceexe.pdf` on the card while the file is named as stored.
  The card matches what runs; the rendering can mislead. The same holds for paths in target lines since earlier
  versions. Candidate follow-up: refuse format characters in names (client and service) and check the name before
  the consent request.
- A destination folder whose name contains ` under the new name ` renders like another destination and name; the
  lines hash still differs by the key or the arguments, only the owner's reading is ambiguous (contrived).
- Rename and move of one file in two calls are two steps on one card; the click runs them in order. When the second
  call named the file by its old path, its step fails on the click (the path no longer exists); with `drive/<id>` both
  run. The tool description asks for one call with `rename` and `moveTo`.
- `createDriveFolder` keeps the key `<tool>|<parent path>/<name>`: two spellings of the parent path are two targets
  (no node exists to key by).
- The destination is the target folder's workspace path at the time of the held try; the click rebuilds it, so a
  folder renamed in between fails closed as a changed step.

Carried over from 0.15.6:

- `StepCardsOwnerConsentsService` models ddd-agents' bundle join (same key, same turn, at most 25 steps) and, with
  0.28.1, the replacement of the same target, without its store; the claim of all steps, the bundle hash and the
  discard are ddd-agents' and tested there (`AgentStepConfirmationBundlesDatabaseTest`).
- A bulk `trashDriveFiles` / `restoreDriveFiles` call is one stored step (the whole call); a click on it covers only the
  consent target the owner saw, further targets of the same call fail closed. Bundling joins separate calls, it does
  not split one call into steps.
- `testADiscardedCardRunsNoStep` asserts only that nothing ran before the click; the discard itself is ddd-agents'.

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
