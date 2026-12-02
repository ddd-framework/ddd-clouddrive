# Ingest and the bulk transport: moved to the drive service

Since 0.10 the ingest (hash, type from the bytes, type policy, dedup, scan, release) and its transports run in the
drive service `mgamadeus/ddd-clouddrive-server`: `drive_ingest`, `drive_ingest_bulk`, `drive_render` and
`drive_transfer` on its Doctrine transport, its workers and its maintenance loop (app:drive:maintain). A host defines
none of these transports, routes no drive message and runs no drive worker or drive cron. Read the server's skill
`ddd-module-clouddrive-server-specialist` and its `docs/operations.md` (› Workers, › Commands).

What the host still does:

- A write says whether it is bulk (`DriveFileWriteFields::$isBulk` of the upload's completion); the browser sink sets
  it, so the service ingests those files on its bulk transport.
- Its own two crons: `app:clouddrive:outbox:send` and `app:clouddrive:feed:consume` (README › Change feed and outbox).
- An installation check: `driveRenditions` of `app:agent:check-installation` reads the service's status.
