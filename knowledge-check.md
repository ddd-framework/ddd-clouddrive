# Knowledge check 0.15.0

Version: 0.15.0
Since: v0.14.2

## Changelog entries

- **Changed (breaking for a host that relies on it): `DriveNodesService::findChildren()` hides system nodes by
  default** (`$includeSystem` false, was true); what a host must change is named (an own whole-drive walk passes
  `true`) — CHANGELOG.md; SKILL.md Troubleshooting (row "`work/` scratch or `.agent/` files turn up in a search or
  `findFiles`")
- **Changed (breaking for a host that relies on it): the searches hide system nodes unless asked**
  (`DriveSearchRequest::$includeSystem` a `bool`, default false, always sent by `searchReadableSpaces()`; the routes
  `GET /search` and `…/spaces/{id}/search` send false when not given; `searchNodesByName()` and `findNodeListPage()`
  always send their choice); what a host must change is named (set true, `null` becomes `false`) — CHANGELOG.md;
  README.md (admin routes, the search paragraph); SKILL.md Troubleshooting; references/agent-part.md ("System folders")
- **Changed: the agent never finds system folders unless it names one** (`findFiles` sends `includeSystem` from
  `CloudDriveAgentDriveFileFinderService::includesSystemNodesBelow()`; `listFiles` follows the same rule in every
  mount: a mounted space's root hides them too, a named system folder is listed) — CHANGELOG.md;
  references/agent-part.md ("System folders", with the visibility rule and the agent paths); SKILL.md (agent part list)
- **Security: the browser sink refuses unscanned system folders** (`findUnscannedSystemFolderReason()` in
  `storeFileInSpace()`, before any reservation; `DriveServiceSettingsService::getUnscannedSystemFolderNames()` from the
  settings' `systemFolders[].scan`, fallbacks for a service without `scan` and for unreadable settings) —
  CHANGELOG.md; references/browser-file-sink.md ("Unscanned system folders are refused");
  references/scan-and-malware-scanners.md (system folders); SKILL.md Troubleshooting (row "a browser download into
  `work/…` is refused")
- **Changed: the drive screen's search over our spaces sends `includeSystem: false`** (web `DriveSearchArg`,
  `DriveCrossSpaceSearchArg`) — CHANGELOG.md; README.md (the screen sends false)
- **Fixed: the list calls send `includeSystem=false` explicitly** (`DriveNodesService` children route,
  `findFolderItemsOfSpace()`, `isFolderTreeTruncated()`, `findUploaderPage()`, `DriveArchivesService::prepareNodeArchive()`;
  the screen's uploader filter sends `includeSystem: false`) — CHANGELOG.md; SKILL.md Troubleshooting (row "`work/`
  scratch or `.agent/` files turn up in a search or `findFiles`")
- **Fixed: `listFiles` at a space's root never counts hidden system folders** (`totalCount` the page's entries on a
  single page, else null) — CHANGELOG.md; references/agent-part.md ("System folders")
- **Fixed: the browser sink keeps folders below a dot folder** (`FOLDER_SEGMENT_PATTERN` takes one leading dot, never
  a trailing dot or space, at most 120 characters, the rule of ddd-agent-browser's web root; `isSafeFolder()` still
  refuses `.`, `..` and empty segments, `buildTargetFolder()` ignores a trailing slash) —
  CHANGELOG.md; references/browser-file-sink.md (dot segments, the scan rule, what the sink does not refuse); SKILL.md
  Troubleshooting (row "browser downloads land flat in `.agent/web/<domain>`")
- **Fixed: the text manifest reads a `t()` nested in another call's options** (`web/scripts/build-i18n-manifest.mjs`,
  the reader of `@mgamadeus/ddd-admin-ui` 0.15.2; `--check` fails on an unreadable call; host step: re-run the text
  export) — CHANGELOG.md; web/README.md (Texts); references/web-screen-and-places.md (Host wiring checklist, item 3);
  SKILL.md Troubleshooting (row "a text of the drive screen stays untranslated")
- **Upgrade order:** this client on every host before drive service 0.5.0; with this client on an older service
  `findFiles` with `in` = a system folder finds nothing; the browser sink refuses `work/` on both — CHANGELOG.md;
  references/agent-part.md; references/browser-file-sink.md;
  references/scan-and-malware-scanners.md (system folders: `scan` and `expiryDays` per folder, a move out of one)

## New symbols

- `CloudDriveAgentDriveFileFinderService::includesSystemNodesBelow()` (public static; whether a search below a folder
  takes system nodes in) — CHANGELOG.md; references/agent-part.md ("System folders"); the finder's class documentation
- `DriveSearchRequest::$includeSystem` (`bool`, default false), `DriveSearchGetRequestDto::$includeSystem`,
  `DriveCrossSpaceSearchGetRequestDto::$includeSystem` (public properties of existing classes) — CHANGELOG.md;
  README.md (admin routes); SKILL.md Troubleshooting
- `CloudDriveBrowserFileSinkService::findUnscannedSystemFolderReason()` (public; why the sink does not write to a path)
  — CHANGELOG.md; references/browser-file-sink.md; the sink's class documentation
- `DriveServiceSettingsService::getUnscannedSystemFolderNames()` and its constants `KNOWN_UNSCANNED_SYSTEM_FOLDER_NAMES`,
  `SCANNED_SYSTEM_FOLDER_NAMES_WITHOUT_SCAN_SETTING`, `UNAVAILABLE_RETRY_SECONDS`; `DriveSystemFolderSettings::$scan`
  (`?bool`, null from a service before 0.5.0) — CHANGELOG.md; references/browser-file-sink.md;
  references/scan-and-malware-scanners.md; after a failed refresh the last list read stays in force — CHANGELOG.md;
  references/browser-file-sink.md
- `CloudDriveAgentDriveStoreService::buildListingTotalCount()` (public static; the entry count of a listing without
  hidden system folders) — CHANGELOG.md; references/agent-part.md
- web: `includeSystem` on `DriveSearchArg` and `DriveCrossSpaceSearchArg` (optional fields of existing types) —
  CHANGELOG.md
- Changed, not new: `CloudDriveBrowserFileSinkService::FOLDER_SEGMENT_PATTERN` (one leading dot, no trailing dot or
  space) and the defaults of `DriveNodesService::findChildren()` and `DriveSearchRequest::$includeSystem` —
  CHANGELOG.md; references/browser-file-sink.md
- No new class (the methods, constants and properties above belong to existing classes). The test classes below
  `tests/` and the build script below `web/scripts/` are no public surface.

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a session that did not build the change, reading `git diff v0.14.2..HEAD` (CHANGELOG.md, README.md, the
  finder, the store service, `DriveNodesService`, `DriveSearchService`, the two search DTOs, the browser sink, the web
  requests, types and search hook, SKILL.md and the references agent-part.md and browser-file-sink.md, the new unit and
  integration tests), the drive service side it relies on (ddd-clouddrive-server: `resolveIncludeSystem()`, the
  `isSystem` inheritance of a node below a system folder, the search filter by `includeSystem`), ddd-agents'
  `AgentDriveFindService::findAcrossMounts()` and ddd-agent-browser's `findInvalidWebRootFolderReason()` and the
  `folder` argument of its download tools.
- CHANGELOG against the diff: the entries match the code. Sharpened: the breaking entry now says what a host must
  change; the upgrade entry names the behaviour with this client on an older service (`in` = a system folder finds
  nothing) and that `includeSystem` true is visibility, answered to any reader.
- Stale knowledge: none found. Gaps filled: references/agent-part.md (system nodes are visibility, not a right; which
  agent paths see them); references/browser-file-sink.md (the sink checks the shape of a folder, not its place: a
  target below `work/` is not refused); references/scan-and-malware-scanners.md (the system folders' scan and expiry
  per folder, a move out of one, untrusted bytes never below a folder whose `scan` is off); web/README.md and
  references/web-screen-and-places.md (the manifest script, its check, re-run the text export); SKILL.md got a
  Troubleshooting row for the text manifest.
- Verified: a node below `work/` or `.agent/` carries `isSystem` itself (the service marks the whole subtree), so
  `includesSystemNodesBelow()` holds for `in` = `work/<conversation>` and deeper; the stem stage of a name search reuses
  the parameters with `includeSystem`; `isSafeFolder()` refuses `.`, `..`, `...`, empty segments and a leading slash
  with the new pattern; the regenerated `web/i18n-keys.json` is unchanged (217 keys), a scratch fixture with a nested
  call and a commented call gives the nested key and drops the comment, `--check` fails on a template literal with a
  placeholder. `vendor/bin/phpunit` with the integration suite against the drive service (PostgreSQL 5436): 520 tests
  green, none skipped; `web/`: typecheck, 259 tests, build and `i18n:check` green.
- Review fixes after the pass (built by another session, the same release): the browser sink refuses unscanned system
  folders, `FOLDER_SEGMENT_PATTERN` refuses a trailing dot or space, `listFiles` hides system folders at every mount's
  root, `DriveSearchRequest::$includeSystem` defaults to false and is always sent (also by `…/spaces/{id}/search`).
  Verified: the integration suite against the drive service stores nothing for `work/conversation-1/downloads` (no
  reservation, no node) and keeps `.agent/web/…`; a library mount lists `Docs` at its root and the inside of
  `work/conversation-1` and `.agent/pages` by path; `findFiles` over it hides the scratch unless `in` names it; the
  cross-space search sends `includeSystem=false` when not set. Unit tests cover the settings rules (`scan` false,
  missing, unreadable with one ask per 30 s, `work` scanned by the service) and the segment pattern. `vendor/bin/phpunit`
  with the integration suite (PostgreSQL 5436): 525 tests green, none skipped; `web/`: typecheck and 259 tests green.
- Second pass over `5a89a1a` (a session that built neither the release nor the review fixes; code, the drive
  service's path resolution and system marking at its committed HEAD, ddd-agent-browser's web root, ddd-agents'
  listing output). The sink's refusal holds against the forms tried: case (`Work/`) and look-alike or zero-width names
  are other folders, both sides compare a root name byte-exactly and the service normalizes no names; `./work`,
  `/work`, `work//x` and URL-encoded segments are unsafe and fall back to `web/<domain>`; `work/` is `work`;
  `drive/<id>` is a literal path (the sink sends `folderPath`, the service never resolves a reference there); a rename
  of `work` unmarks and scans its subtree on the service; equal bytes never reuse a blob released unscanned (the
  service's reservation and F6 skip `isScanSkipped`); a downloads root below `work/` is refused file by file. Not
  covered, as the check is the client's: a `scan` change reaches a process after up to 600 s, a refresh that fails
  after expiry answers `work` only, and a folder taken out of `systemFolders` stays system and unscanned while the sink
  allows it. The fallback "unreadable: `work` only" is acceptable because the write needs the same service; refusing
  every system folder except `.agent` is not possible there, the names come from the settings that failed. `listFiles`
  and `findFiles` agree for the own drive and a mounted space (`includesSystemNodesBelow()`); a connected drive goes to
  its provider and has no system nodes. Internal callers of the searches all send a bool; the screen sends false for
  search, cross-space search, children, family counts and folders. Gaps filled: browser-file-sink.md (what the refusal
  does not cover), agent-part.md (`totalCount` counts hidden system folders), SKILL.md Troubleshooting (the list calls
  that send nothing for false). `vendor/bin/phpunit` with the integration suite (port 18189, PostgreSQL 5436) against
  the drive service's working tree: 75 errors, all one server-side cause (an uncommitted change there drops a
  `DriveBlobs` column and the schema step refuses the destructive diff); against an export of its committed HEAD:
  525 tests green. `web/`: typecheck and 259 tests green.
- Fixes after the second pass (built by another session, the same release): the list calls send `includeSystem=false`
  explicitly (unit test of the sent query of the children route, folders, folder-tree truncation, uploaders and the
  archive body; web test of the uploaders and folders URLs), a failed settings refresh keeps the last known list of
  unscanned system folders (unit test: `tmp` with `scan` false stays refused after the refresh fails, one ask per
  30 s), `listFiles` at a root that hides system folders counts only what it shows (unit test of
  `buildListingTotalCount()`, an integration assertion on a mounted space's root). `vendor/bin/phpunit` (unit; the
  integration suite skipped, its drive service is being changed by another session): 528 tests, 75 skipped;
  `web/`: typecheck and 260 tests green.
- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-specialist` (agent-part.md,
  browser-file-sink.md, scan-and-malware-scanners.md, web-screen-and-places.md, two Troubleshooting rows from the
  change and one from the pass); no new trigger needed, "agent part", the drive search, the browser sink and the
  drive screen's texts already route here.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "The agent's findFiles lists work/ scratch of other conversations" picks `ddd-module-clouddrive-specialist`
    (Troubleshooting: a client before 0.15.0 or a host call without `includeSystem`; agent-part.md › System folders)
  - "findChildren() no longer lists the work folder after the update" picks `ddd-module-clouddrive-specialist`
    (CHANGELOG and Troubleshooting: the default is false since 0.15.0, pass `true`)
  - "A browser download into work/ is refused: released without a malware scan" picks
    `ddd-module-clouddrive-specialist` (Troubleshooting; browser-file-sink.md: unscanned system folders are refused)
  - "Browser downloads land flat in .agent/web/example.com instead of the pages folder" picks
    `ddd-module-clouddrive-specialist` (Troubleshooting; browser-file-sink.md: the dot segment, since 0.15.0)
  - "A drive screen text nested in a plural sentence is never translated" picks `ddd-module-clouddrive-specialist`
    (Troubleshooting; web-screen-and-places.md: the manifest reader, re-run the text export)

## Open points

- `includeSystem` true is answered to any reader of a space, not only to a manager: the admin routes forward the
  caller's value (`DriveSearchGetRequestDto::$includeSystem`, `DriveCrossSpaceSearchGetRequestDto::$includeSystem`;
  not given: false), as the lists (`children`, `folders`, `uploaders`) already did. System nodes are hidden, not
  protected; a host that treats them as private restricts the parameter itself.
- With this client on a drive service before 0.5.0, `findFiles` with `in` = a system folder answers no hits and no
  note (`CloudDriveAgentDriveFileFinderService.php:133`); the upgrade order makes the window short.
- The text manifest script has no automated test in this package (the `web/` tests cover `src/` only); the fix was
  verified on a scratch fixture, admin-ui's suite covers the same reader.
- `DriveContentStreamsService::createContentStreamResponse()` turns a missing, short or public `JWT_HASH_KEY` into an
  `InternalErrorException` (500) on every content fetch; a health check of the key would surface it before the first
  download (carried over from 0.14.0).
- The drive service (mgamadeus/ddd-clouddrive-server) still signs its own delivery and upload tokens with its own HMAC
  format (carried over from 0.14.0).
- The origin filter is not offered by the npm screen's filter bar yet; `DriveListFilters.origins` is sent by
  `children` and `search` only (carried over from 0.13.0).
- The browser sink's refusal of an unscanned system folder is per file: ddd-agent-browser's `folder` argument still
  takes `work/<x>` (its `readFolder()` checks the shape only), so a download job there ends with every file refused
  and the reason on each line instead of an early answer of the tool.
- The scan rule of the browser sink is enforced by the client only: the drive service takes an untrusted write
  (`isContentUntrusted`) into a system folder whose `scan` is off. A refusal (or a forced scan) of such writes on the
  service would close the 600 s window after a `scan` change (a failed refresh keeps the last list read, so it lasts
  until the service answers again) and a folder taken out of `systemFolders`.
- With a service before 0.5.0 `.agent` counts as scanned (`DriveServiceSettingsService.php:30`); a host that named
  `.agent` in that service's `systemFolders` had it released unscanned there.
- `listFiles` at a root that hides system folders gives no count when the folder spans several pages (the service
  answers no count without system nodes); ddd-agents then shows no "+N more", `nextCursor` still says more follow.
- A process whose first settings read fails refuses only `work` for 30 s (a further unscanned system folder of the
  host's configuration is not known then); the write itself fails in that case.
