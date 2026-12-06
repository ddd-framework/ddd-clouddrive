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
`MAX_FOLDER_CHARACTERS`) falls back to `web/<domain>`; names follow `FILE_NAME_PATTERN`. A segment may start with a dot
(since 0.15.0), so the browser's downloads root `AI.Browser.downloads.rootFolder` = `.agent/web` keeps its
`.agent/web/<domain>/pages/<page>/` folders (a trailing slash is ignored); before, the dot segment was refused and every
file fell back flat into the domain folder. `.agent` is a system folder of the service: hidden from the owner's lists,
and its files ARE malware-scanned on ingest like any download: the service scans a system folder by its own `scan`
option (`systemFolders.<name>.scan`, drive service 0.5.0: `.agent` true, `work` false). Never point the downloads root
into `work/`: files there are released unscanned. A service before 0.5.0 scans no system folder, `.agent` included. The
sink checks the shape of a folder, not its place: it does not refuse a target below `work/` (nor below any other
system folder whose `scan` is off), and a folder the agent names (ddd-agent-browser's `folder` argument) reaches it as
named. Keeping web files out of unscanned folders is the configuration's job (`AI.Browser.downloads.rootFolder`, the
service's `systemFolders`).

## Store everything, run nothing

- **No type refusals:** HTML, SVG as it came, PDF, Office files, archives and programs are stored; the type is read
  from the bytes. The drive delivers such files only through the backend as a download (attachment, nosniff), never
  inline; nothing runs them.
- The bytes go to the drive service like an upload (reserve, the bytes to its byte routes, complete with origin
  AGENT — an agent run saved it, whatever account it acts for; a failed send gives the upload up at once), a file on disk is sent from disk,
  in parts when the reservation opened a multipart upload (part size `DriveBlobsService::findPartSizeBytes()`; up to `PART_MEMORY_BYTES` of a part are buffered in memory, the rest in a temporary file; retries `PART_RETRY_DELAYS_SECONDS`); equal bytes
  share the blob the space holds.
- The ingest runs as a **bulk ingest** (`isBulk: true`): the service ingests it on its bulk transport
  ([ingest-and-bulk-transport.md](ingest-and-bulk-transport.md)), so a person's uploads do not wait behind it.
- The node is marked untrusted (`DriveNode::$isContentUntrusted`), its source is in the version comment, and it gets
  the tag `web-download`.
- For files the agent uses at once (`KINDS_WAITING_FOR_SCAN`: design tokens, logo) the sink waits for the scan within
  a budget (`SCAN_WAIT_SECONDS_PER_CALL` 45 s per call).
- The working copy of the call's sandbox is marked for a pull, so the shell sees the file in the same turn.

## File states (`buildStateOfBlob()`)

| State (`BrowserStoredFile::STATE_*`) | Blob |
|---|---|
| `stored` | RELEASED |
| `scanPending` | not decided yet, or SCAN_FAILED (the service's maintenance scans again): locked until released |
| `locked` | BLOCKED with `SCAN_TOO_LARGE`: stored, above the scan limit, nobody can read it until a higher limit releases it |
| `quarantined` | BLOCKED by a finding: nobody can read it |
| `failed` | another refusal of the drive (type policy, quota, FAILED, PURGING) with its reason |

## Port methods

- `findStoredFiles(BrowserFilesToStore, BrowserFileSinkContext): BrowserStoredFiles` — files whose hash the space
  already holds released (`findPathOfReleasedContent()`): the browser skips fetching them (dedupe without download).
- `storeFile(BrowserFileToStore, BrowserFileSinkContext): BrowserStoredFile`.
- `findFileStates(BrowserStoredFiles, BrowserFileSinkContext): BrowserStoredFiles` — the later state of files that
  were `scanPending` (a job's file list, `getWebDownload`).
