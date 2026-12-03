# Knowledge check 0.11.3

Version: 0.11.3
Since: v0.11.2

## Changelog entries

- **Added:** the upload's name question before any byte is sent. `POST …/spaces/{id}/uploads/nameCheck` (`DriveUploadNameChecksService`, `DriveUploadNameCheck`, `DriveUploadNameChecks`, at most 100 names, a read) answers per name whether it is taken, the "keep both" name, a folder of that name and the existing file with its newest version where the caller may write the upload as its next version; the npm screen asks "New version" / "Keep both" / "Skip". — README "Routes", skill Map row "Upload name question", references/web-screen-and-places.md
- **Added:** older versions into the trash on their own: `DriveFileVersion::$trashedAt`, `$trashedByPrincipalKey`, `DriveTrashedVersion`, `DriveTrashedVersions`, `DriveFileVersionListItem::$isTrashable` and `$trashRefusalCode`, `DriveServiceSettings::$versionTrashEnabled`, the change events `EVENT_VERSION_TRASHED`, `EVENT_VERSION_RESTORED`, `EVENT_VERSION_PURGED`, `DriveNodeBulkResult::$versionCount`; routes `POST …/nodes/{id}/versions/{versionId}/trash`, `…/trash/restore`, `POST …/spaces/{id}/versions/purge`. — README "Routes", skill Map row, references/web-screen-and-places.md
- **Added:** one trash over every space, `GET …/trash` (`DriveTrashOverviewService`, `compareEntries()`, `DriveTrashEntry`, `DriveTrashEntries`, `DriveTrashArea`, `DriveTrashAreas`), paging `driveSpaceId` / `limit` / `cursor`, one service call when `DriveServiceSettings::$trashAcrossSpacesEnabled` (C20), else one call per space. — README "Routes", skill Map row, references/web-screen-and-places.md
- **Added:** `DriveSpaceTitlesService::alignAccessOfAnchor()` for a host's save of a record that moved between scopes. — README "Hooks of the host", skill troubleshooting
- **Added (npm):** `useCheckDriveUploadNamesMutation`, `useDriveTrashOverviewQuery`, `useTrashDriveVersionMutation`, `useRestoreTrashedDriveVersionMutation`, `usePurgeDriveVersionsMutation`, `screen/driveTrash.ts`; needs @mgamadeus/ddd-admin-ui 0.14.0. — references/web-screen-and-places.md

## New symbols

- `DriveUploadNameChecksService`, `DriveUploadNameCheck`, `DriveUploadNameChecks`
- `DriveTrashOverviewService`, `DriveTrashOverviewService::compareEntries()`, `DriveTrashEntry`, `DriveTrashEntries`, `DriveTrashArea`, `DriveTrashAreas`
- `DriveTrashedVersion`, `DriveTrashedVersions`, `DriveFileVersion::$trashedAt`, `DriveFileVersion::$trashedByPrincipalKey`
- `DriveFileVersionListItem::$isTrashable`, `DriveFileVersionListItem::$trashRefusalCode`
- `DriveServiceSettings::$trashAcrossSpacesEnabled`, `DriveServiceSettings::$versionTrashEnabled`
- `DriveSpaceTitlesService::alignAccessOfAnchor()`
- `useCheckDriveUploadNamesMutation`, `useDriveTrashOverviewQuery`, `useTrashDriveVersionMutation`, `useRestoreTrashedDriveVersionMutation`, `usePurgeDriveVersionsMutation`, `useTrashOverview`, `trashVersion`, `driveTrashEntryViewOf`, `driveTrashAreaViewOf`, `restoreDriveTrashEntries`, `purgeDriveTrashEntries`, `DriveTrashEntryTriggers`

## Knowledge pass (a fresh session, not the one that built the change)

- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-specialist`: description gains "name check before an upload", "trash over every space", "version trash", "an upload asks when a name is taken", "delete an old version"; new Map row for the three features; troubleshooting row for a moved record's space names `alignAccessOfAnchor()`
- References and READMEs updated: README "Routes" (name check, `GET /trash`, version trash) and "Hooks of the host"; references/web-screen-and-places.md (trash over every space and version trash, name question before an upload); web/README.md makes no statement on these hooks, no change
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): none found; docblocks and comments of the change carry neutral examples only
- Trigger questions (1-2 per feature, a fresh session picks the right skill):
  - "An upload should ask what to do when the name is taken: new version, keep both or skip; which route and which hook?" picks `ddd-module-clouddrive-specialist`
  - "Show the trash of every space in one list, with paging; how does the host route behave on an older service?" picks `ddd-module-clouddrive-specialist`
  - "How do we delete an old version of a file without touching the current one, and why is the action missing?" picks `ddd-module-clouddrive-specialist`
