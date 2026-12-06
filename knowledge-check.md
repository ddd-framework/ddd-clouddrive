# Knowledge check 0.15.0

Version: 0.15.0
Since: v0.14.2

## Changelog entries

- **Changed (breaking for a host that relies on it): `DriveNodesService::findChildren()` hides system nodes by
  default** (`$includeSystem` false, was true); what a host must change is named (an own whole-drive walk passes
  `true`) — CHANGELOG.md; SKILL.md Troubleshooting (row "`work/` scratch or `.agent/` files turn up in a search or
  `findFiles`")
- **Added: `includeSystem` on the searches** (`DriveSearchRequest::$includeSystem`, `DriveSearchGetRequestDto`,
  `DriveCrossSpaceSearchGetRequestDto`, forwarded by `GET /search` and `…/spaces/{id}/search`; `searchNodesByName()`
  and `findNodeListPage()` always send their choice) — CHANGELOG.md; README.md (admin routes, the search paragraph);
  SKILL.md Troubleshooting; references/agent-part.md ("System folders")
- **Changed: the agent never finds system folders unless it names one** (`findFiles` sends `includeSystem` from
  `CloudDriveAgentDriveFileFinderService::includesSystemNodesBelow()`; `listFiles` lists the inside of a named system
  folder of the own drive) — CHANGELOG.md; references/agent-part.md ("System folders", with the visibility rule and
  the agent paths); SKILL.md (agent part list)
- **Changed: the drive screen's search over our spaces sends `includeSystem: false`** (web `DriveSearchArg`,
  `DriveCrossSpaceSearchArg`) — CHANGELOG.md; README.md (the screen sends false)
- **Fixed: the browser sink keeps folders below a dot folder** (`FOLDER_SEGMENT_PATTERN` takes a leading dot,
  `isSafeFolder()` still refuses `.`, `..` and empty segments, `buildTargetFolder()` ignores a trailing slash) —
  CHANGELOG.md; references/browser-file-sink.md (dot segments, the scan rule, what the sink does not refuse); SKILL.md
  Troubleshooting (row "browser downloads land flat in `.agent/web/<domain>`")
- **Fixed: the text manifest reads a `t()` nested in another call's options** (`web/scripts/build-i18n-manifest.mjs`,
  the reader of `@mgamadeus/ddd-admin-ui` 0.15.2; `--check` fails on an unreadable call; host step: re-run the text
  export) — CHANGELOG.md; web/README.md (Texts); references/web-screen-and-places.md (Host wiring checklist, item 3);
  SKILL.md Troubleshooting (row "a text of the drive screen stays untranslated")
- **Upgrade order:** this client on every host before drive service 0.5.0; with this client on an older service
  `findFiles` with `in` = a system folder finds nothing — CHANGELOG.md; references/agent-part.md;
  references/scan-and-malware-scanners.md (system folders: `scan` and `expiryDays` per folder, a move out of one)

## New symbols

- `CloudDriveAgentDriveFileFinderService::includesSystemNodesBelow()` (public static; whether a search below a folder
  takes system nodes in) — CHANGELOG.md; references/agent-part.md ("System folders"); the finder's class documentation
- `DriveSearchRequest::$includeSystem`, `DriveSearchGetRequestDto::$includeSystem`,
  `DriveCrossSpaceSearchGetRequestDto::$includeSystem` (public properties of existing classes) — CHANGELOG.md;
  README.md (admin routes); SKILL.md Troubleshooting
- web: `includeSystem` on `DriveSearchArg` and `DriveCrossSpaceSearchArg` (optional fields of existing types) —
  CHANGELOG.md
- Changed, not new: `CloudDriveBrowserFileSinkService::FOLDER_SEGMENT_PATTERN` (a leading dot allowed) and the default
  of `DriveNodesService::findChildren()` — CHANGELOG.md; references/browser-file-sink.md
- No new class (the knowledge check counts 0 new symbols; the method and properties above belong to existing
  classes). The test classes below `tests/` and the build script below `web/scripts/` are no public surface.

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
- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-specialist` (agent-part.md,
  browser-file-sink.md, scan-and-malware-scanners.md, web-screen-and-places.md, two Troubleshooting rows from the
  change and one from the pass); no new trigger needed, "agent part", the drive search, the browser sink and the
  drive screen's texts already route here.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "The agent's findFiles lists work/ scratch of other conversations" picks `ddd-module-clouddrive-specialist`
    (Troubleshooting: a client before 0.15.0 or a host call without `includeSystem`; agent-part.md › System folders)
  - "findChildren() no longer lists the work folder after the update" picks `ddd-module-clouddrive-specialist`
    (CHANGELOG and Troubleshooting: the default is false since 0.15.0, pass `true`)
  - "Browser downloads land flat in .agent/web/example.com instead of the pages folder" picks
    `ddd-module-clouddrive-specialist` (Troubleshooting; browser-file-sink.md: the dot segment, since 0.15.0)
  - "A drive screen text nested in a plural sentence is never translated" picks `ddd-module-clouddrive-specialist`
    (Troubleshooting; web-screen-and-places.md: the manifest reader, re-run the text export)

## Open points

- The browser sink does not refuse a target below a system folder whose `scan` is off: `isSafeFolder()` checks the
  shape only (`CloudDriveBrowserFileSinkService.php:420`), and the agent's `folder` argument of ddd-agent-browser's
  download tools takes `work/<x>` (its `readFolder()` refuses only empty, `.` and `..` segments). Web bytes there are
  released unscanned (drive service 0.5.0: `work` `scan` false). Pre-existing for `work/`; the docs now name it. A
  fix would refuse (or fall back from) a target whose first segment is a system folder name with `scan` off
  (`DriveNodesService::isSystemFolderName()` plus the service's settings).
- `includeSystem` true is answered to any reader of a space, not only to a manager: the admin routes forward the
  caller's value (`DriveSearchGetRequestDto.php:125`, `DriveCrossSpaceSearchGetRequestDto.php:57`), as the lists
  (`children`, `folders`, `uploaders`) already did. System nodes are hidden, not protected; a host that treats them as
  private restricts the parameter itself.
- `DriveSearchService::searchReadableSpaces()` sends `includeSystem` only when the request sets it
  (`DriveSearchService.php:58`): a host's own `DriveSearchRequest` left at null shows system nodes to a manager on
  service 0.5.0 (documented in the Troubleshooting row).
- The agent's two tools differ in a mounted space: `listFiles` shows its system folders
  (`CloudDriveAgentDriveStoreService.php:230`), `findFiles` over the same mount hides them unless `in` names one
  (`CloudDriveAgentDriveFileFinderService.php:133`); documented as the rule.
- With this client on a drive service before 0.5.0, `findFiles` with `in` = a system folder answers no hits and no
  note (`CloudDriveAgentDriveFileFinderService.php:133`); the upgrade order makes the window short.
- `FOLDER_SEGMENT_PATTERN` accepts a trailing dot or space in a segment (`CloudDriveBrowserFileSinkService.php:81`),
  ddd-agent-browser's root-folder pattern does not; pre-existing for segments after the first character.
- The text manifest script has no automated test in this package (the `web/` tests cover `src/` only); the fix was
  verified on a scratch fixture, admin-ui's suite covers the same reader.
- `DriveContentStreamsService::createContentStreamResponse()` turns a missing, short or public `JWT_HASH_KEY` into an
  `InternalErrorException` (500) on every content fetch; a health check of the key would surface it before the first
  download (carried over from 0.14.0).
- The drive service (mgamadeus/ddd-clouddrive-server) still signs its own delivery and upload tokens with its own HMAC
  format (carried over from 0.14.0).
- The origin filter is not offered by the npm screen's filter bar yet; `DriveListFilters.origins` is sent by
  `children` and `search` only (carried over from 0.13.0).
