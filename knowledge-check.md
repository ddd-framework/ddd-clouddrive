# Knowledge check 2.6.0

Version: 2.6.0
Since: v2.5.1

## Changelog entries

- **The drive's previews for Core's file route:** the file source `drive` implements Core's `ReadyImagePreviewFileSourceInterface` (needs `mgamadeus/ddd` ^4.6, the floor is raised). `variant=THUMBNAIL`, `TILE` and `PREVIEW` of `/{source}/{id}/content` now answer the service's READY WebP derivative of the file's current released version (read through E3 and the delivery as call class `preview`, same rights and release checks as the bytes) instead of a picture Core renders from the original on every request; while a derivative is pending or absent, Core renders as before. `DriveContentStreamsService::readDerivativeContent()`. Nothing to do for a host beyond `composer update`. — `ddd-module-clouddrive-specialist` › SKILL.md, paragraph "Ready pictures" below the file source facts (`findReadyImagePreview()`, `DriveContentStreamsService::readDerivativeContent()`, `CloudDriveFileSourceService::READY_PREVIEW_MAX_BYTES`, `CloudDriveFileSourceService::READY_PREVIEW_CACHE_SECONDS`, the file route variants); README › "The drive is the file source `drive`" (pictures are the READY derivatives, Core renders while pending) and README › call classes (previews go as `CALL_CLASS_PREVIEW`, an older service takes it as interactive); Core's side: `ddd-files-specialist` (ready pictures of a source via `ReadyImagePreviewFileSourceInterface`, ddd 4.6); CHANGELOG › Unreleased › "Host / operator" (ddd 4.6 required, chat pictures from the derivatives, call class `preview` needs drive server 3.5.1 for its own lane, nothing breaks)

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `CloudDriveFileSourceService::READY_PREVIEW_CACHE_SECONDS` | src/Domain/CloudDrive/Services/Files/CloudDriveFileSourceService.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `CloudDriveFileSourceService::READY_PREVIEW_MAX_BYTES` | src/Domain/CloudDrive/Services/Files/CloudDriveFileSourceService.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveContentStreamsService::readDerivativeContent()` | src/Domain/CloudDrive/Services/DriveContentStreamsService.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Skills new or updated, their `description` triggers: no new skill. `ddd-module-clouddrive-specialist` gained the
  "Ready pictures" paragraph; its `description` is unchanged and already names "picture facts and previews", which
  routes questions about the pictures of drive files. The Core side (the interface, the drop rules, the file route)
  is taught by Core's `ddd-files-specialist`, whose description names "ready pictures of a source via
  ReadyImagePreviewFileSourceInterface".
- References and READMEs updated: README › file source `drive` (pictures = READY derivatives, Core renders while
  pending) in the change; CHANGELOG "Host / operator" added in this pass. The README's call-class paragraph already
  said that preview deliveries go as `preview` and that a service without it takes them as interactive: still true.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): none found. No symbol
  renamed or removed since v2.5.1. `readFileContent()` now shares `requireReadableFileNode()` /
  `requireReadableSpaceOfNode()` with the new method; its behaviour (404 for an unknown or unreadable file) is
  unchanged and the README text on it still holds. `ddd-standards`: nothing concerned (no token format, link, secret
  or setting of its own; the delivery goes through the existing E3 flow).
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "The chat gallery shows drive pictures slowly; does the host render them from the original every time?" →
    `ddd-module-clouddrive-specialist` ("Ready pictures": the READY derivative is served, Core renders only while it is
    pending, absent or over 4 MB).
  - "How do I make my own file source answer pictures its store already rendered?" → `ddd-files-specialist`
    (`ReadyImagePreviewFileSourceInterface`), with the drive source as the worked example in
    `ddd-module-clouddrive-specialist`.
- Review of the change (code, not knowledge): the read right and the release checks (`requireReadableFileNode()`:
  live file with a released current version; `requireReadableSpaceOfNode()`: read right on the space) run before any
  call to the service; the derivative is asked for `currentVersionId` (the released one), never `latestVersionId`, so a
  newer version waiting for its scan is never served (covered by the test with current 7 / latest 8); the 4 MB cap is
  enforced while streaming (the read is cancelled as soon as the buffer passes the cap, at most one chunk over),
  not after an unbounded read, and Core caps the answer again at its own 8 MB. No bug found. Two small observations:
  no unit test covers the over-cap path, and a 403 or 503 of the service propagates instead of falling back to Core's
  own render (the original would be refused the same way, so no picture is lost).
