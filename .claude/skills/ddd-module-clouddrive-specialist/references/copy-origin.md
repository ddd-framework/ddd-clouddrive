# Where a copy came from (copy origin)

A file of our spaces that was copied in (an import from any file source, a copy from a connected drive) keeps its
origin as typed fields on its import version, stored by the drive service. The readable comment (`imported from …`)
stays, but code never parses it.

## Stored fields (`DriveFileVersion`)

| Field | Set by |
|---|---|
| `importSourceName` | the import: the `FileSource` name of the reference (`media`, `drive`, …) or `DriveFileVersion::IMPORT_SOURCE_NAME_EXTERNAL` (`external`) for a connected drive |
| `importSourceReference` | the file's id in that source (for a connected drive the id of its mirror row `DriveExternalItem`, not the provider's item id; `completeCopyOrigin()` reads it back from `DriveExternalItems`) |
| `importAgentConnectionId` | a copy from a connected drive: the connection it came through (a snapshot; the row may be gone) |
| `importProvider` | its provider (`AgentConnection::PROVIDER_*`), outlives the connection |

The drive service checks `importSourceName` and `importProvider` by their form only
(`DriveFileVersion::IMPORT_NAME_PATTERN`: a letter, then letters, digits, `_`, `.`, `-`, at most 32): it knows neither the
host's file sources nor the providers, so the host decides which source a name stands for. A 400 of the service names
the refused fields in the client exception's message (`DriveServiceClient::summarizeValidationErrors()`, never the
received values).

`DriveImportsService` sends them with the upload's completion (the import fields of `DriveFileWriteFields`), from
the source reference and from `DriveImportOptions`
(`importAgentConnectionId`, `importProvider`, beside `hasOwnerConsent`, `isOwnDrive`, `workingCopyKey`,
`scanWaitSeconds` (ignored: the import never waits for the scan), `providerMalwareScanMaxBytes`). A caller that already holds the bytes uses
`DriveImportsService::importFileContentOfOrigin(FileContent $fileContent, DriveSpace $driveSpace, string $folderPath,
?DriveImportOptions $driveImportOptions = null): DriveImportResult` (same checks as `importFiles()`: write right, flow
rule, size, scan). **No backfill:** versions written before the fields existed have no origin.

## Read side (`DriveCopyOriginsService`)

- The service answers the snapshot (source, provider, version, when, who as `copiedByPrincipalKey`) from the oldest
  version with an import source: in a node's details (`copyOrigin`) and on list items
  (`DriveNodeListItem::$copySourceName` / `$copyProvider`, no connection read).
- `findCopyOriginOfNode(DriveNode $driveNode, ?int $accountId): ?DriveFileCopyOrigin` — that snapshot completed by the
  host (`completeCopyOrigin()`: the name of who copied through `DriveActorNamesService`, the connection's details).
  `GET …/nodes/{id}` (`DriveNodeGetResponseDto::$copyOrigin`) answers it. `buildSnapshotOrigin()` builds one from an
  import version the host already read.
- Only the INTERNAL audience sees an origin (`isOriginShown()`): a partner never sees connected drives.
- For an `external` copy, `ExternalDriveAdminService::completeCopyOrigin()` adds the connection (`isConnectionReachable`,
  `agentConnectionId`, `connectionName`, `accountLabel`) only while the reader still reaches it, and the original
  name, path and `webViewLink` only while the item is mirrored in a place the reader has listed. Otherwise the origin
  keeps the snapshot (`sourceName`, `provider`, `versionNumber`, `copiedAt`, `copiedByPrincipalKey`, `copiedByName`).

## Web

`./screen` exports `driveCopyOriginViewOf()`, `driveCopyChipLabelOf()` and `DRIVE_COPY_SOURCE_EXTERNAL`; the types
`DriveFileCopyOrigin` and `DriveNodeListItem.copySourceName` / `copyProvider` are in the package's `types.ts`.
