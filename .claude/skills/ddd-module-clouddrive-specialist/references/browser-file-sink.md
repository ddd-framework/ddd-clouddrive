# The browser's file sink (files from the agent's browser into the own drive)

`CloudDriveBrowserFileSinkService` implements `BrowserFileSink` of mgamadeus/ddd-agent-browser (registered only while
that interface exists, `CloudDriveModule::BROWSER_FILE_SINK_CLASS`; the first sink of the tag wins, a host overrides
this class at the same path). The downloads themselves (`saveWebPage`, `saveWebSite`, `saveWebFile`, jobs, the
worker) are documented in the browser module's skill; this file is the drive side.

## Where files land

The own drive of the call's agent space (an eval case's scratch drive in an eval). Every call runs USER as the
operator of the context (`BrowserFileSinkContext::$accountId`, the context the host's provider builds for that account,
e.g. the own-drive grant `agentDrive:account:<id>`); only an eval case's scratch drive runs SYSTEM
`system:browser-sink`. An operator that does not resolve to an account is refused (`ForbiddenException`,
`CloudDriveBrowserFileSinkService::buildOperatorContext()`): the sink never writes as nobody. The own drive is found or created by the mount resolver. Folders: `web/<domain>` with `assets/`, `files/` and `pages/<slug>/`, or a folder of the own drive the operator
named. A folder that is not safe (`isSafeFolder()`: plain segments, no `.`, `..` or empty segment, `FOLDER_SEGMENT_PATTERN`, at most
`MAX_FOLDER_CHARACTERS`) falls back to `web/<domain>`; names follow `FILE_NAME_PATTERN`. A segment may start with one dot
(since 0.15.0), so the browser's downloads root `AI.Browser.downloads.rootFolder` = `.agent/web` keeps its
`.agent/web/<domain>/pages/<page>/` folders (a trailing slash is ignored); before, the dot segment was refused and every
file fell back flat into the domain folder. A segment never ends with a dot or a space and has at most 120 characters
(since 0.15.0, the rule of ddd-agent-browser's web root folder: `example.com.` falls back like any unsafe folder).

**Unscanned system folders are refused** (since 0.15.0): a path whose first segment is a system folder the drive
releases without a malware scan is refused with a reason (`findUnscannedSystemFolderReason()`, state `refused`, the
path in the answer, nothing reserved or written), whether the browser named it (ddd-agent-browser's `folder` argument
takes `work/<x>`) or the fallback `web/<domain>` lands there (a downloads root below `work/`). The browser turns the
refusal into the file's failure line with the reason; no other folder is tried. Which folders:
`DriveServiceSettingsService::getUnscannedSystemFolderNames()` from the service's settings (`GET /settings`, cached
`CACHE_SECONDS` = 600 s): every system folder with `scan` false; one without `scan` (a service before 0.5.0) unless it is
`.agent` (`SCANNED_SYSTEM_FOLDER_NAMES_WITHOUT_SCAN_SETTING`; `.agent` is no system folder there, its files are scanned
like any other); always `work` (`KNOWN_UNSCANNED_SYSTEM_FOLDER_NAMES`) unless the service names `scan` true for it.
Settings that cannot be read (a refresh after the cache expired included): the last list this process read, or `work`
only when it never read one; asked again after `UNAVAILABLE_RETRY_SECONDS` (30 s). Names compare exactly,
as the drive compares a root folder's name (`Work/`, `research/work/` are ordinary folders).

What the refusal does not cover (the check is the client's; the drive itself takes an untrusted write into a folder
whose `scan` is off):
- The target is always a path of the own drive: `drive/123` is a folder `drive` with a subfolder `123`, never a
  reference. `./work`, `/work`, `work//x`, `%77ork` are unsafe and fall back to `web/<domain>`; `work/` is `work`.
- A change of `scan` on the service reaches a client process after at most `CACHE_SECONDS` (600 s); until then the old
  list decides; a refresh that fails keeps it (a process that never read the settings knows only `work`).
- A system folder taken out of the service's `systemFolders` keeps its nodes as system nodes, released unscanned
  (service 0.5.0: a system node below no configured folder is not scanned), while the sink no longer refuses it.
- A downloads root `AI.Browser.downloads.rootFolder` below `work/` is refused for every file (the browser module does
  not check the root's place).

`.agent` is a system folder of the service from 0.5.0: hidden from the owner's lists, and its files ARE
malware-scanned on ingest like any download: the service scans a system folder by its own `scan` option
(`systemFolders.<name>.scan`: `.agent` true, `work` false).

## Store everything, run nothing

- **No type refusals:** HTML, SVG as it came, PDF, Office files, archives and programs are stored; the type is read
  from the bytes. The drive delivers such files only through the backend as a download (attachment, nosniff), never
  inline; nothing runs them.
- The bytes go to the drive service like an upload (reserve, the bytes to its byte routes, complete with origin
  AGENT — an agent run saved it, whatever account it acts for; a failed send gives the upload up at once), a file on disk is sent from disk,
  in parts when the reservation opened a multipart upload (part size `DriveBlobsService::findPartSizeBytes()`; up to `PART_MEMORY_BYTES` of a part are buffered in memory, the rest in a temporary file; retries `PART_RETRY_DELAYS_SECONDS` on no answer, 5xx and the gateway's `RETRYABLE_GATEWAY_STATUSES` 429 / 408, the stream rewound; any other 4xx ends the write); equal bytes
  share the blob the space holds.
- The ingest runs as a **bulk ingest** (`isBulk: true`): the service ingests it on its bulk transport
  ([ingest-and-bulk-transport.md](ingest-and-bulk-transport.md)), so a person's uploads do not wait behind it.
- The node is marked untrusted (`DriveNode::$isContentUntrusted`), its source is in the version comment, and it gets
  the tag `web-download`.
- The sink never waits for the scan, also not for the files the agent uses at once (`KINDS_WAITING_FOR_SCAN`: design
  tokens, logo; the list and `SCAN_WAIT_SECONDS_PER_CALL` stay for callers that read them): the answer is the state
  right after the write, `scanPending` until the drive released the file; a refusal reaches the agent's conversation
  through the feed.
- The working copy of the call's sandbox is marked for a pull, so the shell sees the file in the same turn.

## File states (`buildStateOfBlob()`)

| State (`BrowserStoredFile::STATE_*`) | Blob |
|---|---|
| `stored` | RELEASED |
| `scanPending` | not decided yet, or SCAN_FAILED (the service's maintenance scans again): locked until released |
| `locked` | BLOCKED with `SCAN_TOO_LARGE`: stored, above the scan limit, nobody can read it until a higher limit releases it |
| `quarantined` | BLOCKED by a finding: nobody can read it |
| `failed` | another refusal of the drive (type policy, quota, FAILED, PURGING) with its reason |

## Drive reference (`BrowserStoredFile::$reference`)

Every stored file that is `stored` or `scanPending` names its node as `drive/<id>` (`DriveNode::buildReference()`, the
form the Agent.Files tools take), set by `applyDriveReference()` in all three port methods; `locked`, `quarantined`,
`failed` and refused files name none. ddd-agent-browser 0.10.0 names it beside the path in its answers (`drive/812
(web/example.com/logo.png)`) and shows the logo contact sheet as an ImageGallery only when it is set. A browser whose
`BrowserStoredFile` has no `reference` (0.9.x) gets nothing (`property_exists` guard). Pixel sizes of pictures are not
asked of the sink: the browser takes them from the renderer's capture.

## Port methods

- `findStoredFiles(BrowserFilesToStore, BrowserFileSinkContext): BrowserStoredFiles` — files whose hash the space
  already holds released (`findNodeOfReleasedContent()`; `findPathOfReleasedContent()` names its path): the browser
  skips fetching them (dedupe without download).
- `storeFile(BrowserFileToStore, BrowserFileSinkContext): BrowserStoredFile`.
- `findFileStates(BrowserStoredFiles, BrowserFileSinkContext): BrowserStoredFiles` — the later state of files that
  were `scanPending` (a job's file list, `getWebDownload`).
