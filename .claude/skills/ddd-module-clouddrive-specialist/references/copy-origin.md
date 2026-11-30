# Where a copy came from (copy origin)

A file of our spaces that was copied in (an import from any file source, a copy from a connected drive) keeps its
origin as typed fields on its import version. The readable comment (`imported from …`) stays, but code never parses it.

## Stored fields (`DriveFileVersion`)

| Field | Set by |
|---|---|
| `importSourceName` | the import: the `FileSource` name of the reference (`media`, `drive`, …) or `DriveFileVersion::IMPORT_SOURCE_NAME_EXTERNAL` (`external`) for a connected drive |
| `importSourceReference` | the file's id in that source (for a connected drive the id of its mirror row `DriveExternalItem`, not the provider's item id; `completeCopyOrigin()` reads it back from `DriveExternalItems`) |
| `importAgentConnectionId` | a copy from a connected drive: the connection it came through (a snapshot; the row may be gone) |
| `importProvider` | its provider (`AgentConnection::PROVIDER_*`), outlives the connection |

`DriveImportsService` writes them from the source reference and from `DriveImportOptions`
(`importAgentConnectionId`, `importProvider`, beside `hasOwnerConsent`, `isOwnDrive`, `workingCopyKey`,
`scanWaitSeconds`). A caller that already holds the bytes uses
`DriveImportsService::importFileContentOfOrigin(FileContent $fileContent, DriveSpace $driveSpace, string $folderPath,
?DriveImportOptions $driveImportOptions = null): DriveImportResult` (same checks as `importFiles()`: write right, flow
rule, size, scan). **No backfill:** versions written before the fields existed have no origin.

## Read side (`DriveCopyOriginsService`)

- `findCopyOriginOfNode(DriveNode $driveNode, ?int $accountId): ?DriveFileCopyOrigin` — the oldest version with an
  import source is the copy. `GET …/nodes/{id}` (`DriveNodeGetResponseDto::$copyOrigin`) answers it.
- `findSnapshotOriginsOfNodes(array $driveNodeIds): DriveFileCopyOrigins` — for lists, source and provider only, no
  connection read; `DriveNodeListItem::$copySourceName` / `$copyProvider` carry it
  (`DriveFileCopyOrigins::findByDriveNodeId()`).
- Only the INTERNAL audience sees an origin (`isOriginShown()`): a partner never sees connected drives.
- For an `external` copy, `ExternalDriveAdminService::completeCopyOrigin()` adds the connection (`isConnectionReachable`,
  `agentConnectionId`, `connectionName`, `accountLabel`) only while the reader still reaches it, and the original
  name, path and `webViewLink` only while the item is mirrored in a place the reader has listed. Otherwise the origin
  keeps the snapshot (`sourceName`, `provider`, `versionNumber`, `copiedAt`, `copiedByAccountId`).

## Web

`./screen` exports `driveCopyOriginViewOf()`, `driveCopyChipLabelOf()` and `DRIVE_COPY_SOURCE_EXTERNAL`; the types
`DriveFileCopyOrigin` and `DriveNodeListItem.copySourceName` / `copyProvider` are in the package's `types.ts`.
