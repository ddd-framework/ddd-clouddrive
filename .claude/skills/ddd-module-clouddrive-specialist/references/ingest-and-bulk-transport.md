# Ingest, its transports and the maintenance

Contents: the ingest of a version · `drive_ingest` and `drive_ingest_bulk` · no repeated ingest messages · the
maintenance · rollout order · settings · traps.

## The ingest of a version

Every write path (upload, working copy commit, import, transfer, agent save, browser sink) ends in
`DriveVersionsService::ingestVersion(DriveFileVersion $driveFileVersion, bool $isScanned = true, ?string
$workingCopyKey = null, ?bool $async = null, bool $isBulk = false)`:

- async (`$async`, else `CloudDrive.settings.asyncIngest`): it stamps the blob's `ingestDispatchedAt`, dispatches a
  `DriveIngestVersionMessage` and returns (a failed dispatch clears the stamp and throws);
- sync: `ingestAndReleaseVersion()` runs `DriveBlobsService::ingestBlob()` in the request: one read of the stored
  bytes for SHA-256, the type policy and the malware scan
  ([scan-and-malware-scanners.md](scan-and-malware-scanners.md)), equal released content of the space wins (the
  version points at that blob, the new one is purged), then RELEASED / BLOCKED / SCAN_FAILED.

`DriveIngestVersionHandler` consumes both transports (`TRANSPORT` = `drive_ingest`, `BULK_TRANSPORT` =
`drive_ingest_bulk`), runs the ingest with `async: false` and the rights switched off, logs a failure (it never
rethrows, so Messenger does not retry) and stamps `ingestHandledAt` also after a failure. A lost or failed run is
redone by the maintenance.

## Bulk ingests on their own transport

`DriveIngestVersionMessage::$isBulk` marks an ingest nobody waits for: the maintenance's rescans and lost ingests
(`DriveMaintenanceService::dispatchIngestOfVersions()`) and the many files of a browser download job
(`CloudDriveBrowserFileSinkService`). With `CloudDrive.settings.bulkIngestTransport` true,
`DriveIngestVersionMessage::dispatch()` adds a `TransportNamesStamp(['drive_ingest_bulk'])`, so a backlog of rescans
never sits in front of a person's upload. Off (default), every ingest takes the message's routing (`drive_ingest`).

## No repeated ingest messages

`DriveBlob::$ingestDispatchedAt` / `$ingestHandledAt` (database time). `DriveBlob::hasPendingIngestMessage()` and the
query twin `DriveBlobsService::addNoPendingIngestMessageCondition()`: while the last dispatched message is not handled
and younger than `ingestLostMessageHours` (default 6), the maintenance sends no second one. Beside it the cache lock
per version (`ingestDispatchLockMinutes`, default 60) keeps two maintenance runs from dispatching the same version.

## The maintenance (`app:drive:maintain`, cron)

Every 15 minutes or hourly (`--dryRun` lists what it would do). It never scans in its own process: it dispatches bulk
ingests for

- versions whose blob waits (PENDING / STAGED) longer than `staleIngestMinutes` (default 15) and has no pending
  message (`reingestStaleVersions()`),
- `SCAN_FAILED` blobs, and `SCAN_TOO_LARGE` blobs once the scan limit allows them (`rescanBlobsBlockedByScanLimit()`).

So the cron runner needs no scanner and little memory; the `drive_ingest` (and `drive_ingest_bulk`) worker needs the
scanner (clamscan: binary, signatures, about 1.5 GB; clamd: only the network path to clamd). Route
`DriveIngestVersionMessage` to `drive_ingest` and give it a consumer even with `asyncIngest: false`, because the
maintenance always dispatches.

## Rollout order (host)

1. **Schema first:** the blob columns `stateReasonCode`, `scanLimitBytes`, `ingestDispatchedAt`, `ingestHandledAt`
   (and the version and external-item columns of the same release, see SKILL.md › Schema) must exist before the new
   code runs; regenerate the models, apply the schema diff, then the host's own data update that sets the code of old BLOCKED rows (the package ships none;
   [scan-and-malware-scanners.md](scan-and-malware-scanners.md) › Traps).
2. **Transport and consumer before the switch:** define `drive_ingest_bulk` in `messenger.yaml` and give it a consumer
   in the host's worker list (one process is enough; `ddd-message-handler-specialist`) BEFORE `bulkIngestTransport` goes on. A
   stamp for a transport that does not exist fails the dispatch.
3. `cache:clear`, then restart the workers (a `--no-debug` worker keeps its old container).
4. Then switch `bulkIngestTransport` on, and the scanner (`clamd` + its block) where wanted.

```yaml
# messenger.yaml (host)
framework:
  messenger:
    transports:
      drive_ingest: '%env(MESSENGER_TRANSPORT_DSN)%/drive_ingest'
      drive_ingest_bulk: '%env(MESSENGER_TRANSPORT_DSN)%/drive_ingest_bulk'
    routing:
      'DDD\Domain\CloudDrive\MessageHandlers\DriveIngestVersionMessage': drive_ingest
```

The bulk transport needs no routing entry: the stamp sends there.

## Settings (`CloudDrive.settings`)

| Key | Default | Effect |
|---|---|---|
| `asyncIngest` | false | uploads and commits ingest in a worker |
| `bulkIngestTransport` | false | bulk ingests to `drive_ingest_bulk` |
| `ingestLostMessageHours` | 6 | an unhandled message counts as lost after this |
| `ingestDispatchLockMinutes` | 60 | cache lock per dispatched version |
| `staleIngestMinutes` | 15 | a waiting blob older than this is ingested again |
| `ingest.localScratchBytes` | not set | local room a file scanner may fill (`1024M`); free disk space applies too |

## Traps

- `bulkIngestTransport` on without the transport: every maintenance dispatch fails, and so does every bulk browser
  file while `asyncIngest` is true (with `asyncIngest` false the sink ingests in the request and dispatches nothing).
- `DriveIngestVersionMessage` routed to no transport: the maintenance runs each ingest, scan included, in the cron
  process itself (correct, but the scan's memory counts against the cron).
- A bulk transport without a consumer: rescans pile up there forever; `app:workers:check` names a transport without
  a consumer.
- The handler never rethrows: Messenger's failure transport stays empty for ingests; look at the blob's
  `stateReasonCode` and the worker log instead.
