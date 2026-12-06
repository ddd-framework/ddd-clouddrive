# Anchored spaces: labels, stored titles, clean-up

A space usually stands for a record of the host (its anchor). The host answers one hook; the package builds the
labels, the stored titles, the follow-up of renames, the rename rule and the clean-up. Full text: README "Anchored
spaces".

## Connect a host

1. Subclass `DDD\Domain\CloudDrive\Services\Anchors\DriveSpaceAnchorsService` at the same path under `App\` and alias
   it in services.yaml (`public: true`).
2. `resolveAnchor(DriveSpace)`: `null` (no anchor, package labels), `DriveSpaceAnchor::withLabel(kind, id, template,
   placeholders, group)` (optionally `->nestUnder(parentKey, parentLabel, roleKey, roleTemplate, placeholders, rank)`),
   `DriveSpaceAnchor::unreadable(kind, id)` (exists, the caller may not read it), `DriveSpaceAnchor::gone(kind, id,
   reason)`. Read the records under the caller's rights; the package switches them off for stored titles and the
   clean-up, so tell unreadable from gone with rights off.
3. `findSpaceKeysOfAnchor(kind, id)`: the space keys whose title follows a rename of the record.
4. `getAnchoredSpaceKinds()` (backfill and clean-up look at them), `getSpaceKindsWithSystemTitle()` (add the host's
   anchored kinds: no operator rename), `getStoredTitleLanguageCode()`, `getRenamableAnchorKinds()`,
   `mayAnchorNameSpaces()` (cheap pre-check before a message), `getDeletedLabelTemplate()` (own texts per kind).
5. `DriveSpacesService::translate()` in the host's same-path subclass: the English texts (`LABEL_*`, the templates)
   in the caller's language, or in `$labelLanguageCode` while a stored title is built. `getGroupLabels()` and
   `getSpaceDisplayGroupRank()` for the host's group codes and order; `mayListHiddenSpaces()` for who may ask
   `includeHiddenSpaces=true` (eval scratch spaces); `buildUnanchoredSpaceLabel()` for kinds without anchor.
6. Renames: in the record's service, `readLabelColumnsOfRecord(table, id, columns)` before the save,
   `dispatchTitleRefreshIfLabelColumnsChanged(kind, id, before, table, columns)` after it (or
   `dispatchTitleRefresh(kind, id)`). Route `DDD\Domain\CloudDrive\MessageHandlers\Anchors\RefreshDriveSpaceTitlesMessage`
   to a transport of small jobs; it is dispatched on `messenger.default_bus` (`MESSAGE_BUS_SERVICE_ID`; 0.12.0 asked
   for the private `MessageBusInterface` alias and threw `ServiceNotFoundException` after the save). The comparison
   reads a JSON column (a Translatable name) by content, so a save that writes it back in another key order is no
   rename (`buildComparableLabelColumns()`).
7. New spaces of the host's own kinds take `DriveSpacesService::buildStoredTitleOfSpaceKey(kind, key)` as title; own
   drives of agent spaces get it from `DriveSpaceMountResolverService::buildOwnDriveSpaceTitle()`.
8. After connecting: `app:clouddrive:spaces:backfill-titles --dryRun`, then without; `app:clouddrive:spaces:purge-orphans
   --dryRun`, then without.
9. Erasing a record (an account, a location): find its drives by scope key in a SYSTEM call —
   `DriveSpacesService::findSpacesByScopeKeys(['agentDrive:location:42'])` (clouddrive-server 0.3.2; an older one answers 400) — and erase each
   (`DriveOutboxService::enqueueSpaceErase()`, or at once `DriveMaintenanceService::eraseSpace()`). This works when the
   host's own row of the scope is already gone; the orphan purge would keep such a space while it holds files
   (KEEP_HAS_CONTENT). A key matches a stored key whole (no `:*` prefix) under the service's text collation, so case
   and accents are ignored; a USER call answers 400 (scope keys are never told to a USER).

## Values the package builds

| Value | Built by | Holds |
|---|---|---|
| `DriveSpaceLabel` (`Entities/Spaces/`) | `DriveSpacesService::findSpaceLabel()` / `buildSpaceLabel()`, `buildUnanchoredSpaceLabel()` (once per space and request) | `displayGroup`, `displayName`, `groupLabel`, `nesting` |
| `DriveSpaceNesting` (`Entities/Spaces/`) | from `DriveSpaceAnchor::nestUnder()` | `parentGroupKey`, `parentLabel`, `roleKey`, `roleLabel` (translated), `sortRank` |
| `DriveDeletedLabelTemplate` (`Entities/Spaces/Anchors/`) | `DriveSpaceAnchorsService::getDeletedLabelTemplate()` (a host override returns one) | `template` with `%name%`, `placeholders` (English texts, translated by the package) |
| `DriveSpaceTitleChanges` of `DriveSpaceTitleChange` | `DriveSpaceTitlesService::refreshTitlesOfAnchor()`, `backfillTitles()`, `backfillExternalDriveTitles()`; one by `refreshTitleOfSpace()` | `driveSpaceId`, `spaceKind`, `titleBefore`, `titleAfter`, `outcome` (`OUTCOME_*`) |
| `DriveOrphanSpaceDecisions` of `DriveOrphanSpaceDecision` | `DriveOrphanSpacesService::purgeOrphanSpaces()`; one by `decideAboutSpace()`, whose `eraseSpace()` sets `ERASED` or `ERROR` | the space's facts, `action` (`ACTION_*`), `reason` |

`RefreshDriveSpaceTitlesHandler` consumes `RefreshDriveSpaceTitlesMessage` and logs every `UPDATED` title change.

## Symptoms

| Symptom | Cause |
|---|---|
| A space shows its raw title or "Agent space 12" | `resolveAnchor()` answers null for its kind, or the alias of the subclass is missing |
| "Deleted … · …" for a live record | the host answered `gone()` for a record the caller only may not read: check existence with rights off |
| A rename of the record does not reach the title | the message is not routed (runs inline) or not consumed, `findSpaceKeysOfAnchor()` misses the key, or `getRenamableAnchorKinds()` drops the kind |
| `POST …/spaces/{id}/title` answers 400 | the kind is in `getSpaceKindsWithSystemTitle()`: its name follows its record |
| The clean-up does not erase an empty space | its anchor is not `gone()`, its kind is not in `getAnchoredSpaceKinds()`, or it holds files (KEEP_HAS_CONTENT) |
| The label language flips between German and English | the host's translation cache holds a miss; the label is built in the caller's language, the stored title in `getStoredTitleLanguageCode()` |
