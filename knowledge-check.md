# Knowledge check 0.14.2

Version: 0.14.2
Since: v0.14.1

## Changelog entries

- **Fixed: `findFiles` with `in` = a folder reference (`drive/<id>`) searches the folder's own space** (its mount
  among the mounts of the call, its read right, its paths and place line); an unknown, unreadable or unmounted
  reference is not found, a file reference is refused as no folder; a multi-part path below a folder named `drive` is
  now a path — CHANGELOG.md; skill `ddd-module-clouddrive-specialist` › references/agent-part.md (section "`findFiles`
  in the drive", paragraph "`in`"); SKILL.md Troubleshooting (new row "`findFiles` with `in` = an attached folder")

## New symbols

- `CloudDriveAgentDriveStoreService::findNodeOfReference()` (public method; the live node of a `drive/<id>` reference)
  — CHANGELOG.md; references/agent-part.md › `in`; SKILL.md Troubleshooting
- `CloudDriveAgentDriveStoreService::requireMountOfNodeOfCall()` (public method; the mount of a node among the mounts
  of the call, used by `listFiles`, `readDocument`, the copies and `findFiles` `in`) — CHANGELOG.md;
  references/agent-part.md › `in`; SKILL.md Troubleshooting
- `CloudDriveAgentDriveFileFinderService::isReference()` (public static; whether `in` arrived as a reference) —
  CHANGELOG.md; references/agent-part.md › `in`
- No new class (the knowledge check counts 0 new symbols; the three are methods of existing classes). The test
  support classes below `tests/` are no public surface.

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a session that did not build the change, reading `git diff v0.14.1..HEAD` (CHANGELOG.md, the finder and
  the store service, references/agent-part.md, `FindFilesInReferenceTest` and its three support classes) and the
  ddd-agents side it relies on (`AgentDriveStoresService::resolveDrivePath()`, `AgentFilesMCPPackage` findFiles,
  `AgentDriveFindService::findAcrossMounts()`), and grepping the repository outside vendor/ and node_modules/ for the
  new method names.
- CHANGELOG against the diff: the entry matches the code. Sharpened: the one-part `drive/<name>` rule and
  `isReference()` named; the note that `requireMountOfNodeOfCall()` delegates to `requireMountOfNode()` (an override
  of the latter still applies everywhere).
- Stale knowledge: none found. Gaps filled: references/agent-part.md now names `isReference()` and its rule (the
  ddd-agents regex), the read right on the folder's space, how a refusal reaches the model (a note of the own drive),
  and that a direct child of a folder `drive` cannot be named as `in` by its path; SKILL.md got a Troubleshooting row.
- Verified: the four switched call sites (`listFiles`, `findDriveFiles()`, the copy source of `saveDriveFiles()`, `readDocument`) call
  `requireMountOfNodeOfCall()`, which is exactly the former `requireMountOfNode($this->findMountsOfReference(…), …)`:
  no behaviour change. The read right of the found space is checked (`requireSpace()` with READ on the resolved
  mount's space). `isReference()` matches ddd-agents' reference regex in `resolveDrivePath()` character for character.
  `vendor/bin/phpunit`: 511 tests green (70 skipped, integration).
- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-specialist` (reference paragraph,
  Troubleshooting row); no new trigger needed, "agent part" and the drive search already route here.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "findFiles with in set to the folder the owner attached says it is no folder of this drive" picks
    `ddd-module-clouddrive-specialist` (Troubleshooting: fixed in 0.14.2, the reference is searched in its space's
    mount)
  - "findFiles in drive/900 answers 'is not in a mounted drive'" picks `ddd-module-clouddrive-specialist`
    (references/agent-part.md: the folder's space is no mount of the call; a host store mounts further drives through
    `findMountsOfCall()`)
  - "Why is drive/Offers not treated as my folder named drive?" picks `ddd-module-clouddrive-specialist`
    (references/agent-part.md: a one-part `drive/<name>` is always a reference, `isReference()`)

## Open points

- `in` reaches the finder as one string (`AgentDriveFindRequest::$pathInMount` = reference or path), so a path
  `drive/<x>` inside a NAMED mount (`drivespaces/sales/drive/5`) is read as the reference `drive/5`
  (`CloudDriveAgentDriveFileFinderService.php:72`); before 0.14.2 it was refused unless node 5 lay in that space, now
  it searches node 5's own space (read right and mount still checked, no rights leak). A separate reference field in
  ddd-agents' `AgentDriveFindRequest` would remove the guess.
- The refusals of a reference are distinguishable: "does not exist (or you may not read it)" (unknown, trashed or
  refused by the drive service), "is not in a mounted drive" (readable, space not mounted), "No read right on drive
  space N" (mounted, read right missing). The first message covers unreadable nodes only as far as the drive service
  answers `GET /nodes/<id>` with 404 for them; the other two name nodes the caller can read. The same messages hold for
  `listFiles` and `readDocument` (unchanged).
- The provider-only early return (`kinds` only of provider documents, `CloudDriveAgentDriveFileFinderService.php:88`)
  answers before the read right of the resolved space is checked (line 92); it returns no hits, only the place line
  of a mount of the call (pre-existing for paths).
- The integration suite was not run in this pass (drive server and database needed).
- `DriveContentStreamsService::createContentStreamResponse()` turns a missing, short or public `JWT_HASH_KEY` into an
  `InternalErrorException` (500) on every content fetch; a health check of the key would surface it before the first
  download (carried over from 0.14.0).
- The drive service (mgamadeus/ddd-clouddrive-server) still signs its own delivery and upload tokens with its own HMAC
  format (carried over from 0.14.0).
- The origin filter is not offered by the npm screen's filter bar yet; `DriveListFilters.origins` is sent by
  `children` and `search` only (carried over from 0.13.0).
