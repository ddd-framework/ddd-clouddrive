# The browser's file sink (files from the agent's browser into the own drive)

`CloudDriveBrowserFileSinkService` implements `BrowserFileSink` of mgamadeus/ddd-agent-browser (registered only while
that interface exists, `CloudDriveModule::BROWSER_FILE_SINK_CLASS`; the first sink of the tag wins, a host overrides
this class at the same path). The downloads themselves (`saveWebPage`, `saveWebSite`, `saveWebFile`, jobs, the
worker) are documented in the browser module's skill; this file is the drive side.

## Where files land

The own drive of the call's agent space (an eval case's scratch drive in an eval), as the signed-in account of the
tool call: `web/<domain>` with `assets/`, `files/` and `pages/<slug>/`, or a folder of the own drive the operator
named. A folder that is not safe (`isSafeFolder()`: plain segments, no `..`, `FOLDER_SEGMENT_PATTERN`, at most
`MAX_FOLDER_CHARACTERS`) falls back to `web/<domain>`; names follow `FILE_NAME_PATTERN`.

## Store everything, run nothing

- **No type refusals:** HTML, SVG as it came, PDF, Office files, archives and programs are stored; the type is read
  from the bytes. The drive delivers such files only through the backend as a download (attachment, nosniff), never
  inline; nothing runs them.
- The bytes go in like a person's upload (reserve, store, complete; origin UPLOAD), a file on disk is sent from disk,
  in parts when the reservation opened a multipart upload (part size `DriveBlobsService::findPartSizeBytes()`; up to `PART_MEMORY_BYTES` of a part are buffered in memory, the rest in a temporary file; retries `PART_RETRY_DELAYS_SECONDS`); equal bytes
  share the blob the space holds.
- The ingest runs as a **bulk ingest** (`isBulk: true`): with `bulkIngestTransport` on it waits on
  `drive_ingest_bulk` ([ingest-and-bulk-transport.md](ingest-and-bulk-transport.md)).
- The node is marked untrusted (`DriveNode::$isContentUntrusted`), its source is in the version comment, and it gets
  the tag `web-download`.
- For files the agent uses at once (`KINDS_WAITING_FOR_SCAN`: design tokens, logo) the sink waits for the scan within
  a budget (`SCAN_WAIT_SECONDS_PER_CALL` 45 s per call).
- The working copy of the call's sandbox is marked for a pull, so the shell sees the file in the same turn.

## File states (`buildStateOfBlob()`)

| State (`BrowserStoredFile::STATE_*`) | Blob |
|---|---|
| `stored` | RELEASED |
| `scanPending` | not decided yet, or SCAN_FAILED (the maintenance scans again): locked until released |
| `locked` | BLOCKED with `SCAN_TOO_LARGE`: stored, above the scan limit, nobody can read it until a higher limit releases it |
| `quarantined` | BLOCKED by a finding: nobody can read it |
| `failed` | another refusal of the drive (type policy, quota, FAILED, PURGING) with its reason |

## Port methods

- `findStoredFiles(BrowserFilesToStore, BrowserFileSinkContext): BrowserStoredFiles` — files whose hash the space
  already holds released (`findPathOfReleasedContent()`): the browser skips fetching them (dedupe without download).
- `storeFile(BrowserFileToStore, BrowserFileSinkContext): BrowserStoredFile`.
- `findFileStates(BrowserStoredFiles, BrowserFileSinkContext): BrowserStoredFiles` — the later state of files that
  were `scanPending` (a job's file list, `getWebDownload`).
