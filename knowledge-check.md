# Knowledge check 0.15.1

Version: 0.15.1
Since: v0.15.0

## Changelog entries

- **Fixed: the admin search over every space and the admin lists always send `includeSystem`** (`GET /search`,
  `…/children`, `…/familyCounts`, `…/folders` of `CloudDriveControllerTrait`, false when not given, like
  `…/spaces/{id}/search`; the web request builders `search`, `crossSpaceSearch`, `children`, `familyCounts`, `folders`
  and `uploaders` send `includeSystem=false` when the caller gives none); what a caller must change is named (a
  manager who wants system nodes passes true) — CHANGELOG.md; README.md (admin routes, the search paragraph and the
  lists); SKILL.md Troubleshooting (row "`work/` scratch or `.agent/` files turn up in a search or `findFiles`"); the
  parameter descriptions of `DriveChildrenGetRequestDto`, `DriveFoldersGetRequestDto`, `DriveUploadersGetRequestDto`,
  `DriveArchiveCreateRequestDto`; the doc comments of the `includeSystem` fields in web/src/types.ts
- **Docs: two seams for a further drive a host mounts for the call** (`addSpaceMountsOfCall()`: listed and searched
  without `in`; `findMountsOfReference()`: read only when a reference names it, the choice for personal drives in a
  shared space; both build the mount with `buildSpaceMountOfCall()`, rights unchanged) — CHANGELOG.md;
  references/agent-part.md (the agent space part, "A further drive for the call"); the class documentation of both
  seams in `CloudDriveAgentDriveStoreService`
- **Changed (Composer):** require-dev ddd-agents `^0.24.0` (a `MY_DRIVE` rule root fans out through the existing
  rule-root path; comment in `ExternalDriveSpacesService`) — CHANGELOG.md

## New symbols

- None. The changed symbols are existing ones: `CloudDriveControllerTrait::searchDriveNodesAcrossSpaces()`,
  `listDriveChildren()`, `getDriveFamilyCounts()`, `listDriveFolders()` (now send `includeSystem`), the web request
  builders `search`, `crossSpaceSearch`, `children`, `familyCounts`, `folders` and `uploaders` of
  `buildCloudDriveRequests()` (always send it), the doc comments of `addSpaceMountsOfCall()` and `findMountsOfReference()` (protected seams, unchanged
  signatures) — CHANGELOG.md; README.md; references/agent-part.md
- The test classes below `tests/` (`DriveSearchRoutesIncludeSystemUnitTest`, `CloudDriveFurtherMountsOfCallTest`, the
  support stores `FurtherSpaceMountingAgentDriveStoreService` and `ReferenceOnlyMountingAgentDriveStoreService`) are no
  public surface.

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a session that did not build the change, reading `git diff v0.15.0..HEAD` (CHANGELOG.md, README.md,
  SKILL.md, references/agent-part.md, `CloudDriveControllerTrait`, `CloudDriveAgentDriveStoreService`,
  `ExternalDriveSpacesService`, web/src/requests.ts and types.ts, the new unit tests), every forward to the drive
  service that takes `includeSystem` (admin routes, `DriveNodesService`, `DriveSearchService`, `DriveArchivesService`,
  `AgentDriveServiceCallsService`, the finder and the agent store's `listFiles`, the management tools), the web
  request builders and the screen's calls, and ddd-agents' `AgentDriveStoresService::resolveDrivePath()`,
  `AgentDriveFindService::findSearchedMounts()` and `AgentDriveMount::getPathPrefix()`.
- CHANGELOG against the diff: the entries match the code. Sharpened: the docs entry presents `addSpaceMountsOfCall()` and
  `findMountsOfReference()` as two valid choices (listed and searched vs read only when named) instead of one right and
  one wrong hook.
- Forwards checked: every internal call sends a bool (`findChildren()`, `searchNodesByName()`, `findNodeListPage()` /
  `findNodesByListQuery()`, `findFoldersOfSpace()`, `isFolderTreeTruncated()`, `findUploaderPage()`,
  `findUploaderOrder()` true on purpose for the name order, `prepareNodeArchive()`, `DriveSearchService`, the
  transfer's node lookup true on purpose); the agent's `findFiles` and `listFiles` send
  `includesSystemNodesBelow()`; the management tool lists the root with false. The admin routes `…/search`,
  `GET /search`, `…/uploaders` and `…/archives` sent false when not given; `…/children`, `…/familyCounts` and
  `…/folders` forwarded it only when given, and the web builders `children`, `familyCounts`, `folders` and
  `uploaders` sent it only when given (the screen sent false everywhere). Fixed in this release after the pass (see
  below); the trash overview's folder read (fallback path, only to
  name the folders of trashed items) sends none, which is harmless there.
- The seams: a mount added in `findMountsOfReference()` is used only by `requireMountOfNodeOfCall()` for a path that
  is a reference; the node is read before under the call's audience (`findNodeOfReference()`, any space the audience
  may read), so the hook narrows which readable spaces count as mounted and adds no right; `buildSpaceMountOfCall()`
  keeps the mode rules; calling the parent first sets the call's audience. A path below such a mount
  (`drivespaces/<name>/…`, the prefix of every answer from it) resolves in a later call only when
  `findNamedDriveSpaceMountOfCall()` answers the name; the references always do — documented in agent-part.md.
- Gaps filled: references/agent-part.md (two seams, rights, the path caveat), the class documentation of both seams,
  CHANGELOG.md (docs entry reworded), README.md and SKILL.md Troubleshooting (the lists and builders). Added a unit test of the
  reference-only seam (`CloudDriveFurtherMountsOfCallTest::testAReferenceOnlyDriveIsReadByReferenceAndNeverSearchedUnscoped`).
- Fix after the pass (same release): the admin lists `…/children`, `…/familyCounts`, `…/folders` send
  `includeSystem` false when not given, the web builders `children`, `familyCounts`, `folders` and `uploaders` always
  send it; the stale parameter descriptions ("not given, a manager of the space sees them") of the children, folders,
  uploaders and archive DTOs now say hidden (`…/uploaders` and `…/archives` already sent false). Unit test
  `DriveSearchRoutesIncludeSystemUnitTest` covers the three routes (not given: false, given: forwarded); web tests
  cover the four builders (not given: false, true forwarded) and the changed URLs of the existing tests.
- Verified: `vendor/bin/phpunit` with the integration suite against the drive service (port 18189, PostgreSQL 5436):
  537 tests green, none skipped; `web/`: typecheck and 261 tests green.
- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-specialist` (agent-part.md, one
  Troubleshooting row); no new trigger needed, "agent part", the drive mounts and the drive search already route here.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "A manager's search over every drive space or a children call through the API lists work/ folders" picks
    `ddd-module-clouddrive-specialist` (Troubleshooting: `GET /search` and the lists before 0.15.1 forwarded no
    `includeSystem`)
  - "How do I mount the person's own drive for the agent so that the team space's searches don't reach it?" picks
    `ddd-module-clouddrive-specialist` (agent-part.md: `findMountsOfReference()`, read only when named)

## Open points

- `includeSystem` true is answered to any reader of a space, not only to a manager; system nodes are hidden, not
  protected; a host that treats them as private restricts the parameter itself (carried over from 0.15.0).
- A drive kept readable by reference only (`findMountsOfReference()`) answers paths `drivespaces/<name>/…` that do not
  resolve in a later call unless `findNamedDriveSpaceMountOfCall()` answers the name; the agent keeps working with the
  references.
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
