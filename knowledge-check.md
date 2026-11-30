# Knowledge check 0.9.0

Version: 0.9.0
Since: v0.8.0

## Changelog entries

- **Card head for the file canvas** (`./canvas`, `registerCloudDriveCanvases({ fileHeaderVariant: 'title' })`) — `references/web-screen-and-places.md` › "The file canvas head in the pane's title row"; SKILL.md › Host duties 7; `web/README.md` › "Files and folders in the canvas beside the agent chat" (example, option, head look) and the exports table
- **Where the file lies, above its name** (eyebrow `File · %location%`, `fileLocationOfDriveNode()`) — `references/web-screen-and-places.md` (same section: text key, root folder left out, nothing until loaded, internal helper); `web/README.md` (same section)
- **The drive canvases name themselves** (ddd-agents `useCanvasLabel()`, `canvasLabelOfDriveNode()`) — `references/web-screen-and-places.md` (same section and the version floors: `@mgamadeus/ddd-admin-ui` 0.11, `@mgamadeus/ddd-agents` 0.14); `web/README.md` (paragraph after the canvas list, peers in the exports table); SKILL.md › Host duties 7
- docs: the skill covers 0.7.0 and 0.8.0 (scanners and clamd, reason codes, ingest and the bulk transport, connected drives and the search over every space, copy origin, browser file sink, screen and places, web exports, agent part; README rendition hook sentence removed) — SKILL.md (routing table, Host duties 5–7, Schema (0.8), Settings, Troubleshooting) and `references/scan-and-malware-scanners.md`, `ingest-and-bulk-transport.md`, `external-drives-and-search.md`, `copy-origin.md`, `browser-file-sink.md`, `web-screen-and-places.md`, `web-exports.md`, `agent-part.md`; README › Office renditions

## New symbols

None counted by the gate: the three new functions of `web/src/canvas/cloudDriveFileCanvas.ts` (`canvasLabelOfDriveNode`, `fileLocationOfDriveNode`, the changed `titleSlotForRowWidth`) are internal, not exported from `./canvas`; the new public surface is the option `fileHeaderVariant` of `CloudDriveFileCanvasOptions` / `RegisterCloudDriveCanvasesOptions`, named by the knowledge above. No PHP file added below `src/`.

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build these changes; read `git diff v0.8.0..HEAD` (feature commit and docs)
  and verified SKILL.md, the eight references and `web/README.md` against `src/`, `config/app/CloudDrive/settings.php`,
  `composer.json`, `web/src/` (canvas, screen, agents, api, the `index.ts` of each subpath) and the peer packages
  (admin-ui 0.11.0 has `FileViewer` `headerVariant` / `eyebrow`; ddd-agents web has `useCanvasLabel`, not in 0.13.0).
- Skills new or updated, their `description` triggers: no new skill. `ddd-module-clouddrive-specialist`: the 0.8 rewrite
  of the description had dropped the triggers of the earlier one (partner access to a space, copying media or
  attachments into a drive, folders with personal data, renditions that do not start, imports); this pass restored
  them and added "the npm screen and canvas (places, fileHeaderVariant card head)" and "styling the file canvas beside
  the agent chat" (1020 chars, no `#`); skill metadata version 0.9.0.
- References and READMEs updated: `web/README.md` (option `fileHeaderVariant`, card head and eyebrow, canvas label,
  peers `@mgamadeus/ddd-agents` ≥ 0.14.0 and `@mgamadeus/ddd-admin-ui` ≥ 0.11.0 for `./canvas`, previously ≥ 0.3.14 /
  ≥ 0.8.0); the references below.
- Stale knowledge removed: version floors admin-ui 0.10 / ddd-agents 0.13 for the canvas (SKILL.md Host duties 7,
  `web-screen-and-places.md`, `web/README.md`) and the sentence "an older admin-ui ignores the prop" (the canvas
  imports `useCanvasLabel`, an older ddd-agents breaks the `./canvas` import); README's removed rendition hook.
- Findings and fixes of this pass:
  1. `copy-origin.md`: `importSourceReference` of a connected-drive copy is the id of the mirror row
     (`DriveExternalItem`), not the provider's item id. Corrected. (The docblock of `DriveFileVersion::$importSourceReference`
     in `src/` says the same wrong thing — source, left for the maintainer.)
  2. `scan-and-malware-scanners.md`, `ingest-and-bulk-transport.md`, SKILL.md › Schema: they told the host to apply "the
     data update of the schema change" for old BLOCKED rows; the package ships none. Now: the host writes it; until
     then old scan-limit blocks show INFECTED and are not rescanned, type-policy blocks still show BLOCKED.
  3. `ingest-and-bulk-transport.md`: a missing `drive_ingest_bulk` breaks bulk browser files only while `asyncIngest`
     is true. Corrected; added the trap "message routed to no transport = ingest and scan in the cron process".
  4. `scan-and-malware-scanners.md`: added the trap "scan-limit rescans need a scanner with a limit" (`none` or a host
     scanner without `DriveSizeLimitedMalwareScanner` never rescans `SCAN_TOO_LARGE`; back to clamscan raises the limit).
  5. `external-drives-and-search.md`: upload routes listed as POST — content and part uploads are `PUT`; "older
     parameter names stay valid" held per route only (now listed per route).
  6. `browser-file-sink.md`: `PART_MEMORY_BYTES` is the in-memory buffer of a part, not the single-part size (parts
     follow the reservation's multipart upload, size `DriveBlobsService::findPartSizeBytes()`). Corrected.
  7. `agent-part.md`: `copyItemIntoDrive()` refuses a folder (it is not expanded); the skill `CloudDrive.Management`
     has three widget types (`DriveFiles` too); `CloudDriveAccountRights::USE_DRIVE` is enforced by nothing in the
     package — the host gates the skill in `skillRequirements.php`; library spaces are mounted read-only by default.
  8. `web-exports.md`: `externalDrivePurposeOf()` answers `INLINE` for everything `drivePurposeOf()` does not call
     `DOWNLOAD` (thumbnail, sanitised image, inline disposition too). Corrected.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "How do I make the drive file viewer beside the agent chat look like a card with the file name large?" →
     `ddd-module-clouddrive-specialist` (description: "fileHeaderVariant card head", "styling the file canvas beside
     the agent chat"); answer in `references/web-screen-and-places.md` › canvas head and `web/README.md`.
  2. "Can the file canvas show which space and folder the file is in?" → same skill; the `title` head's eyebrow
     (`web-screen-and-places.md`, `web/README.md`): only with `fileHeaderVariant: 'title'`.
  3. "My chat frame shows tabs — where does the drive canvas get its tab title?" → same skill; `useCanvasLabel()` in
     `web-screen-and-places.md` / `web/README.md` (needs ddd-agents ≥ 0.14).
  4. "After the update the `./canvas` import fails at build time" → same skill; version floors in
     `web-screen-and-places.md` and the `web/README.md` exports table (admin-ui 0.11, ddd-agents 0.14).
  5. "Every file above 25 MB is BLOCKED since we switched to clamd" → same skill (description: "setting up clamd", "a
     file is BLOCKED"); Troubleshooting → `scan-and-malware-scanners.md`.
  6. "Where did this file in our drive come from?" → same skill (description: "where a copy came from");
     `copy-origin.md`.
