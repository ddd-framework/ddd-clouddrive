# External drives (connected drives) in the file manager, and the search over every place

Contents: what an external space is · a place set to READ for a person · mounting the admin routes · the routes ·
connections in the list · an unusable place · the copy into our spaces · the mirror and how it follows the agent ·
content while the scan runs · the search request shape · `GET …/search` over our spaces · traps.

Needs mgamadeus/ddd-agents with AgentConnections (the classes below `…\External\` register only while
`CloudDriveModule::AGENT_CONNECTIONS_CLASS` exists) and `AI.agentConnections.enabled`.

## What an external space is

A released root of a drive connection (capability FILES; e.g. a Google Drive folder, one shared drive, a rule root of
"all shared drives") is a `DriveSpace` of kind `externalDrive` (`DriveSpace::EXTERNAL_SPACE_KIND`, `isExternal()`),
bound in the host by a `DriveExternalSpace` row (connection, provider root; unique `driveSpaceId`). The space itself
lives in the drive service under the key `external:<agentConnectionId>:<rootProviderItemId>`
(`ExternalDriveBlobsService::buildSpaceKey()`). `ExternalDriveSpacesService::syncSpacesOfConnection()` keeps one space
per active root; the space of a root that went stays dormant and comes back unchanged when the root is released again.
Root kinds of the facts: `DriveExternalSpaceFacts::ROOT_KIND_MY_DRIVE` (the account's own drive),
`ROOT_KIND_SHARED_DRIVE`, `ROOT_KIND_SHARED_FOLDER` (a folder someone shared with the account, from ddd-agents'
`ownedByMe`) and `ROOT_KIND_FOLDER` (a folder of the account's own drive); `rootPath` only for the two folder kinds.
The kind is a synthetic root type on the root's mirror row (no DDL); a root without current facts is read at the
provider once more. A connection with several roots names every place after its root (the space title "connection ·
root"; the screen shows the root's own name with an icon of its kind).

**SYSTEM only, one seam.** The service reaches an external space only in SYSTEM (`system:external-drive`).
`ExternalDriveBlobsService` is the only place the host talks to the service about connected drives (the space by its
key, its title, the intake of bytes, a blob's facts and bytes, deliveries, the PDF rendition, a copy into another
space, a blob's purge, which answers 409 `BLOB_IN_USE` while a version uses it); it checks no right, so every caller
checks the connection's reach first.

Registered only beside AgentConnections (prefixes `Services\AI\External`, `Services\External`, `Entities\External`,
`Repo\DB\External`); every read path answers nothing while `AI.agentConnections.enabled` is off. The host tables
`DriveExternalItems`, `DriveExternalRenditions`, `DriveExternalSpaces` keep `driveSpaceId` / `driveBlobId` without
foreign keys (the drive's entities live in the service); a rendition keeps `driveBlobId`, no store key. The
installation check requires them only while the drive (its service URL) AND AgentConnections are enabled. A REVOKED
connection's spaces are revoked (`revokeSpace()`): binding, mirror and renditions go in the host's transaction, the
space with its blobs by its erase through the outbox (`DriveOutboxService::enqueueSpaceEraseOfKey()`: the erase names
the key `external:<connectionId>:<rootItemId>`, a drive service of 3.21.2 or later refuses a space of another key with
409 `SPACE_KEY_MISMATCH`).

**A binding stands only for its own space.** A binding keeps the space's id; a drive service on a new database gives
ids anew, so an old id can name another space (an agent space's own drive). A space counts for a binding only through
`ExternalDriveSpacesService::isSpaceOfBinding()` (EXTERNAL kind and the binding's key; a service that sends no key: the
kind alone): `findSpacesOfBindings()` (sync, revoke, lists), `ExternalDriveSpacesService::findBindingOfDriveSpace()`
(reach checks, the provider root of a space) and `ExternalDriveSpacesService::findCheckedBindingOfSpaceId()` (an id
only: the FILES level, own-drive files, copy sources), and the mirror follow. A space that is not the binding's is
treated like an erased one: never renamed, listed, read or erased; the sync deletes the binding and its mirror rows
(`deleteMirrorOfSpace()`, host rows only, no erase), and a root still released gets its own space again by key; a new
space whose id a stale binding of another connection or root still holds replaces that binding. A revoke of such a
binding deletes only its host rows. A sync runs when a connection's roots change; stale bindings of a connection whose
roots stay as they are are repaired by `app:clouddrive:external:repair-stale-bindings --dryRun` (lists them,
`ExternalDriveSpacesService::findStaleBindingsOfConnection()`, `ExternalDriveSpacesService::findConnectionIdsWithBindings()`),
then without `--dryRun` (syncs those connections only; `--connection=<id>` for one). One place that cannot be drawn never fails the list of external drives (logged,
left out). Other host rows that keep drive ids from before a new service database (file changes of
conversations, outbox entries) are not checked by this.

**Who sees and changes what is the connection's answer alone** (owner, or a release to an agent space the account is
a member of; the roots and the FILES level of that reach). The drive's space rights never reach an external space.
Every provider call runs through the AgentConnections gate (reads: level READ, roots, audit; writes: the operation's
level, roots, stage guard, audit; the person's click is the yes). The check is
`ExternalDriveSpacesService::requireReachOfSpace()` (agent calls) / `requireReachOfSpaceForPerson()` (the admin
routes); the drive's own rights never reach an external space (the service refuses a USER call on one, even for an
unrestricted caller), and the external services run as SYSTEM after that check.

## A place set to READ for a person (ddd-agents 0.38.0)

The owner of a connection gives each place (a root, `AgentConnectionDriveRoot::$filesLevel`) a FILES level of its own
(ddd-agents skill `ddd-module-agents-tools-specialist` › `references/agent-files-and-connected-drives.md` › "The level
of a place"). From ddd-agents 0.38.0 a place set to READ binds a PERSON too: the gate of a person's step
(`AgentConnectionOperationsService::runPersonStep()`) refuses every write into it with 403
`AgentConnectionPlaceReadOnlyException` (`reasonCode` `PLACE_READ_ONLY`, `agentConnectionDriveRootId`), the
connection's owner included; WRITE_WITH_APPROVAL and SEND_BY_RULE take nothing from a person (the click is the yes).
The file manager follows it, so the screen never offers what the gate refuses:

- **The level a person sees** is the connection's level lowered by the place:
  `AgentConnectionPermission::lowerLevel($level, AgentConnectionDriveRoot::personCeilingOfPlaceFilesLevel($placeLevel))`
  (`ExternalDriveAdminService::findLevel()` with the space, `ExternalDriveAdminService::lowerLevelByPlaceOfPerson()`).
  The place is `ExternalDriveAdminService::findReadOnlyPlaceOfPerson()`: the space's own place
  (`ExternalDriveAgentStoreService::findPlaceFilesLevelOfSpace()`, the roots only), else a place set to READ on the
  path of the folder or item — the item, its folders in the mirror up to the space's root, and the folders above that
  root at the provider (`ExternalDriveAdminService::findAncestorIdsOfRoot()`, cached `ROOT_PATH_CACHE_SECONDS` under
  `ExternalDriveAdminService::ROOT_ANCESTORS_CACHE_KEY_PREFIX`, per database scope) —
  read then as the gate reads it (`AgentConnectionDrivePlaceLevelsService::findPlaceFilesLevelOfItem()`, the strictest
  place with its row and name). The candidates are `ExternalDriveAgentStoreService::findReadOnlyPlaceItemIdsOfSpace()`
  (active roots set to READ or to a value no level knows; a rule root by what it stands for; the rule itself is
  `ExternalDriveAgentStoreService::findReadOnlyPlaceItemIds()`): while the connection has none, nothing is read at the
  provider.
- **What the answers carry:** the space facts (`DriveExternalSpaceFacts::$level`, `canWrite`, `canTrash`, and
  `DriveExternalSpaceFacts::$isPlaceReadOnly`) take the space's own place only (`lowerLevelBySpacePlaceOfPerson()`, no
  provider read per listed space); the lists and details of a folder take the place of that folder (children, details;
  known folders and the search at the root), so `canEdit` / `canTrash` are false inside a place set to READ and
  `DriveExternalNodeListItem::$isPlaceReadOnly` marks its items. A folder that is itself such a place is marked on its
  own row in every list (`buildListItems()`), so "add inside", rename, move and trash of it are refused before a request.
- **Writes refuse before any work** (`ExternalDriveAdminService::requireLevelFor()` with the space, the item and a move's
  target folder; `ExternalDriveAdminService::requirePlaceAllowsPersonWrite()` once a folder is read): new folder,
  rename, move (the item's place and the target's), trash, upload (`reserveUpload()` / `requireUpload()` by the
  space's place before any byte is stored; `completeUpload()` by the target folder's place before the intake scans the
  bytes), copy inside the drive (`copyItems()`) and copy from our drive (`copyDriveNodesIntoFolder()`, before a file is
  read). The refusal is ddd-agents' own exception with its text
  (`ExternalDriveAdminService::PLACE_READ_ONLY_EXCEPTION_CLASS`,
  `ExternalDriveAdminService::PLACE_READ_ONLY_FOR_PERSON_CONSTANT`); the gate checks again at the provider call.
- **Older ddd-agents, no column:** `ExternalDriveAdminService::arePersonPlaceLevelsAvailable()` is false with
  ddd-agents before 0.38.0 (no `personCeilingOfPlaceFilesLevel()`, no place refusal, no `findPlaceFilesLevelOfItem()`)
  and while the column of place levels is missing: levels, flags and writes are exactly as before, without an error.
- **Override points:** `findLevel()` and `requireLevelFor()` take optional trailing parameters (the space, the item,
  the target folder): a subclass that overrides them declares them too.
- Web: the 403 says `PLACE_READ_ONLY` in the person's language; the writes follow the reported level
  ([web-screen-and-places.md](web-screen-and-places.md)).

## Mounting the admin routes

```php
#[Route('/common/cloudDrive/external')]
class AdminCloudDriveExternalController extends AdminController
{
    use CloudDriveExternalControllerTrait;
}
```

Beside the controller of `CloudDriveControllerTrait`, with the same access hook
`throwForbiddenUnlessCloudDriveAccessAllowed()`; admin audience only (partners never get it). Override points of the
trait: `getDriveAudience()` (audience of a copy into our spaces, default INTERNAL) and
`mayManageSystemConnectionsOfExternalDrives()` (default: the right `manageSystemAgentConnections`; such an account,
like the owner, sees the path above a released folder root, `external.rootPath`). The service behind it is
`ExternalDriveAdminService`.

## Routes of `CloudDriveExternalControllerTrait`

| Route | Action |
|---|---|
| `GET /spaces/list` | `listExternalDriveSpaces`: `items` (`DriveExternalSpaceListItems`, each with `external`: `DriveExternalSpaceFacts`) and `connections` (`DriveExternalConnectionListItems`) |
| `GET /spaces/{id}` | one space with its facts (`statusSince`, `canReconnect`, `agentMountName`, `rootPath`, `canWrite`, `canTrash`, …) |
| `GET /spaces/{id}/children`, `/folders`, `/search` | items as `DriveExternalNodeListItem` (`agentPath`, `modifiedByName`) |
| `GET /items/{id}` | details (`DriveExternalItemDetails`) |
| `GET /items/{id}/rendition` | `getExternalDriveItemRendition` → `DriveRenditionResponseDto::fromRendition()` (`ExternalDriveAdminService::requestRenditionDeferringFetch()`, else as `ExternalDriveAdminService::requestRendition()`): `state` READY with `grant`, PENDING while the drive service converts an Office file, PENDING with `reasonCode` FETCH_PENDING while the bytes of a large file are fetched after the response (see "The first view of a large file"), or PENDING with `reasonCode` SCAN_PENDING, `retryAfterSeconds` and the `Retry-After` header while the malware scan of the fetched bytes runs (from 2.22.1; before, a 400); FAILED with `reason`; a blocked file is a 400 `DriveExternalContentNotReleasedException` (see "Content while the scan runs") |
| `POST /items/{id}/content` | `createExternalDriveItemContent` → `DriveExternalContentResponseDto` (`ExternalDriveAdminService::requestContentGrant()`): `state` READY with `grant`, or PENDING (`reasonCode` SCAN_PENDING, `retryAfterSeconds` and the `Retry-After` header) while the drive's malware scan of the fetched bytes runs; a blocked file is a 400 `DriveExternalContentNotReleasedException` (see "Content while the scan runs") |
| `POST /spaces/{id}/folders`, uploads (`POST /spaces/{id}/uploads`, `POST /uploads/{driveBlobId}/parts`, `PUT /uploads/{driveBlobId}/content`, `PUT /uploads/{driveBlobId}/parts/{partNumber}`, `POST …/complete`) | create at the provider (bytes pass the drive's intake first; a completion whose scan outlasts the wait answers `uploadState` PENDING and is sent again, see "Content while the scan runs") |
| `POST /items/{id}/move`, `POST /items/{id}/trash` | rename and move, trash |
| `POST /spaces/{id}/items/move`, `POST /spaces/{id}/items/trash` | `moveExternalDriveItems`, `trashExternalDriveItems`: up to 200 items, `ExternalDriveAdminService::moveItems()` / `trashItems()`, a `DriveExternalBulkItemResult` per item (`isOk` or `reasonCode` NOT_FOUND, FORBIDDEN, PLACE_READ_ONLY (`DriveExternalBulkItemResult::REASON_PLACE_READ_ONLY`: the item lies in a place set to READ), INVALID, NAME_UNSAFE_CHARACTERS, PROVIDER_ERROR) |
| `POST /spaces/{id}/items/copy` | `copyExternalDriveItems`: `ExternalDriveAdminService::copyItems()` at the provider (a folder: STEP_CREATE_FOLDER, then its files as `COPY_BATCH` parts with their folder path, 50 per step, ≤ `MAX_COPY_FILES` 500, ≤ 30 levels; empty folders below a copied folder as folder parts `isFolder` of the same batch), level CREATE, copy name `DriveSpacesService::findFreeCopyName()`; per item `copiedFileCount`, `refusedLines`; a copy whose name would hold a control, text-direction or invisible character is skipped (`DriveExternalBulkItemResult::REASON_NAME_UNSAFE_CHARACTERS`), such a file or folder below a copied folder is a refused line `<path with <U+202E>>: not copied, …` |
| `POST /spaces/{id}/archives` | `createExternalDriveArchive`: a ZIP (`prepareArchive()`: folders walked, each file `materializeAs()` as for a download, Google Docs as PDF, then the service's K18; `DriveArchive` with the host's `downloadUrl`; limits `CloudDrive.settings.archives.externalMaxFiles` / `externalMaxBytes`) |
| `POST /items/{id}/copyToDrive` | `copyExternalDriveItemToDrive`: into one of our spaces (see below) |
| `POST /spaces/{id}/items/copyFromDrive` | `CloudDriveExternalControllerTrait::copyDriveNodesIntoExternalDrive()`: files of OUR drive into a folder of this connected drive (see below) |

Items answer in the shape of the node routes (`DriveNodeListItem` with a few fields more), so one file-manager mapping
draws both. `agentPath` is `drivespaces/<agentMountName>/<filesystem names below the root>`; a native document has
its view name (`Plan.gdoc.md`, `.gsheet.csv`, `.gslides.md`). `modifiedByName` (column
`DriveExternalItems.modifiedByName`) is the provider's last editor, null while the adapter does not deliver it.

## Value objects of the routes

- `DriveExternalItemsPage`: one page of items of an external space (a folder, the known folders, search hits) and how
  to ask for the next (`ExternalDriveAdminService::listChildren()` and the search answer one).
- `DriveExternalNodeListItems`: the set of `DriveExternalNodeListItem` the list routes answer (`{"elements": [...]}`).
- `DriveExternalContentToken`: what a content URL of an external item grants, signed like our content tokens
  (`DriveContentTokensService`): one materialised form of one mirror item at the provider revision it was fetched at,
  for one purpose and the account that asked, until `expiresAt`. Every fetch checks again the account's reach through
  the connection, the item's place inside the released roots and the revision.
- `DriveExternalBulkItemResults`: the answer of the bulk routes (move, trash, copy), one `DriveExternalBulkItemResult`
  per item; `countOk()`.
- Values of the bulk copy and the ZIP inside `ExternalDriveAdminService` (never answered): `DriveExternalCopyRun` (the
  target folder, the names taken there, the files copied so far, the copy name templates; passed to each item's
  `copyBulkItem()`), `DriveExternalCopyPlan` (one item's `DriveExternalCopyParts` and refused lines, from
  `buildCopyPlan()`), `DriveExternalArchiveFiles` of `DriveExternalArchiveFile` (a file with its folder path in the
  ZIP, from `collectArchiveFiles()`). The per-item work of `moveItems()`, `copyItems()`, `trashItems()` is a protected
  method each (`moveBulkItem()`, `copyBulkItem()`, `trashBulkItem()`) that `runBulkItem($id, $method, ...$arguments)`
  calls; place reads run as `runPlaceRead(…, $read, ...$arguments)` the same way. A host overrides those methods.

## Connections in the list

`GET /spaces/list` › `connections` lists every drive connection the account reaches
(`ExternalDriveAdminService::findConnectionListItemsOfAccount()`, built on ddd-agents'
`AgentConnectionsService::findListedConnectionsOfAccount()`): also one without a released root, expired, with a grant
revoked at the provider (`GRANT_REVOKED`, ddd-agents 0.25) or in ERROR,
with `status`, `statusSince`, `visibility`, `ownerLabel`, `isOwn`, `canReconnect`, `canManage`, `placeCount`. No
provider call; another account's private connection never appears, whatever the caller's role.

## An unusable place is refused before any provider call

Content and write routes answer 403 `DriveExternalSpaceUnavailableException` (`reasonCode`, `agentConnectionId`,
`driveSpaceId`, `error`):

| `reasonCode` | Cause |
|---|---|
| `CONNECTION_EXPIRED` | the owner must connect again: the grant expired (`EXPIRED`) or the provider refused its refresh (`GRANT_REVOKED`, ddd-agents 0.25; the sentence says revoked) |
| `CONNECTION_PAUSED` | paused by its owner |
| `CONNECTION_ERROR` | the connection is in ERROR |
| `ROOT_GONE` | the root's row is LOST: the provider no longer has it |

`ExternalDriveAdminService::findUnavailableReasonCode()` decides it; `doesConnectionNeedReconnect()` (ddd-agents'
`needsReconnect()`, before 0.25 `EXPIRED` only) and `isConnectionGrantRevoked()` (false before 0.25) are the status
checks, public static and called through `static::`, so a host's subclass of the service overrides them. The lists
take `GRANT_REVOKED` from ddd-agents' `AgentConnectionsService::USABLE_LIST_STATUSES` (0.25), no change here. Only an
account that reaches the connection gets the reason; anyone else the plain refusal. List and space routes still answer the facts.

## Refusals of a place's reads

`…/children`, `…/folders`, `…/search` and `…/items/{id}` run through `ExternalDriveAdminService::runPlaceRead()`: every
refusal answers the one shape of `DriveExternalRefusalTrait` (`error`, `reasonCode`, `agentConnectionId`,
`driveSpaceId`, `driveExternalItemId`), the status from the class:

| Status | `reasonCode` | Class | When |
|---|---|---|---|
| 404 | `FOLDER_NOT_FOUND_AT_PROVIDER`, `ITEM_NOT_FOUND_AT_PROVIDER` | `DriveExternalNotFoundAtProviderException` | provider 404 / 410, or the id is unknown to the mirror |
| 403 | `ACCESS_DENIED_AT_PROVIDER` | `DriveExternalAccessDeniedAtProviderException` | provider 401 / 403 |
| 403 | `CONNECTION_EXPIRED` … `ROOT_GONE` | `DriveExternalSpaceUnavailableException` | before the call, or the gate expired or revoked the connection during it (checked first; `AgentConnectionGrantRevokedException` answers `CONNECTION_EXPIRED`) |
| 502 | `PROVIDER_UNAVAILABLE` | `DriveExternalProviderUnavailableException` | any other provider failure, no answer |

The status is the typed one of ddd-agents (`AgentConnectionRefusedException::findProviderStatusOf()`, through the
gate's wrapping), never the sentence (`translateProviderFailure()`, `findProviderStatus()`). A guard's refusal (level,
limits) passes unchanged. A screen decides by `reasonCode` only.

## Names created in a connected drive

New folder, rename, upload and copy check the name by the drive service's rule of new names before any provider call
(`ExternalDriveAdminService::requireValidName($name, $storedName)`: empty, `.`, `..`, a slash, more than 255
characters; then `ExternalDriveAdminService::requireNameWithoutUnsafeCharacters()`: a control, text-direction or invisible character of
`DriveNode::UNSAFE_NAME_CHARACTERS_PATTERN` answers 400 `DriveUnsafeNodeNameException` with `reasonCode`
`NAME_UNSAFE_CHARACTERS`, the characters written as `<U+202E>`). A name equal to the stored one is no new name: a move
that keeps it and the replace of a file's content under it (an upload onto the existing name) work. The mirror's
filesystem name, and so `agentPath`, writes a name the rule refuses visibly as `<U+202E>`; `name` of a list item stays
the provider's. Refusal sentences naming a stored item (`… does not let this connection change "…"`, `"…" is no
folder`, the size and missing-content refusals of a copy into our spaces) write it the same way.

## Copy into our spaces

`copyToDrive` (`ExternalDriveAdminService::copyItemToDrive()`): the caller's write right on the target space, the
bytes fetched from the provider through the gate (`ExternalDriveContentService::fetchContentForCopy()`: reach, roots;
no intake of the connected drive's space), type and SHA-256 measured from them
(`ExternalDriveAdminService::measureContentTypeOfCopy()`), then the drive's import
(`DriveImportsService::importFileContentOfOrigin()`: flow rule, origin). Nothing waits for a scan: the copy answers at
once, its file PENDING until the drive's ingest released it; a refusal reaches the owner and the agent later through
the feed. A refusal of the copy itself is a 400 with the refused line; a rule that asks for consent answers
`needsOwnerConsent` and `refusalReason`, and the client repeats with `hasOwnerConsent`. The copy keeps its typed origin
([copy-origin.md](copy-origin.md)).

**The provider's verdict instead of our scan** (default, no host switch; drive service with L2
`providerScanVerdictEnabled`, an older one scans every copy): a provider adapter that declares its own malware check
(`DriveProviderMalwareScanDeclaringAdapterInterface::findProviderMalwareScan()` → `DriveProviderMalwareScan`:
`maxFileBytes`, `isDownloadedWithoutAbuseAcknowledgement`, `areNativeDocumentExportsChecked`; for ddd-agents' Google
adapter, which cannot carry the interface yet, `ExternalDriveProviderMalwareScansService::DECLARATIONS_BY_ADAPTER_CLASS`:
100 MB, exact class) makes the copy claim it (`DriveImportOptions::$providerMalwareScanMaxBytes` → F5
`providerMalwareScanMaxBytes`, `DriveFileWrite::$providerMalwareScanMaxBytes`, `DriveFileWriteFields::$providerMalwareScanMaxBytes`).
`ExternalDriveProviderMalwareScansService::findProviderMalwareScanMaxBytesOfCopy()` claims only when the provider's
size AND the bytes read are within the smaller of the declaration and the service's
`providerScanVerdictMaxFileBytes`, the file is no archive by name or type (`ExternalDriveProviderMalwareScansService::isArchiveFile()`),
and the declaration holds (`DriveProviderMalwareScan::isValid()`: a declaration whose downloads may send
`acknowledgeAbuse` is none, logged). Google's exports of native documents count as checked. An adapter without a
declaration (FAKE in evaluations, a provider added later, a subclass of the Google adapter) gets no exemption. The
service decides again from the bytes (size, archive) and releases with `scanVerdictOrigin` `PROVIDER`
(`DriveFileVersionState::$scanVerdictOrigin`, `DriveImportedFile::$isProviderMalwareScanClaimed`). The type policy
runs for every file. This package's tests assert on the Google adapter's requests that no download sends
`acknowledgeAbuse`. No setting switches the verdict off (security note for hosts: such copies skip our scan); a host that
wants our scan for every copy overrides `ExternalDriveProviderMalwareScansService::findProviderMalwareScanOfAdapter()`
to answer null.

## Copy from our spaces into a connected drive

`copyFromDrive` (`ExternalDriveAdminService::copyDriveNodesIntoFolder()`, body `driveNodeIds` ≤ 200 and
`targetParentItemId`, DTO `DriveExternalCopyFromDriveRequestDto`, answer `DriveExternalItemsBulkResponseDto`): level
CREATE of the connection and the provider's edit right on the target folder for the whole call; then file by file:
the node read under the person's own context (`requireReadableDriveNode()`, its READ right; 404 → `NOT_FOUND`), its
released current version only (`readDriveNodeContent()`), the space's file size limit, the intake of the target's
external space (type policy, scan; waits for the verdict, a scan still queued after the wait skips the file as `INVALID`, see
"Content while the scan runs"), then ONE person's step `UPLOAD` (`drive.copyFromDrive`) under a free copy name
(`DriveSpacesService::findFreeCopyName()`), the mirror and the rendition of the new revision. A result per file
(`DriveExternalBulkItemResult::okForNode()` / `DriveExternalBulkItemResult::skippedForNode()`: `DriveExternalBulkItemResult::$driveNodeId`, `driveExternalItemId` 0, the copy as
`item`). Skipped: a folder (`INVALID`: select its files), a file without released content (`INVALID`), a copy name with
a control, text-direction or invisible character (`NAME_UNSAFE_CHARACTERS`). A person's step is no agent write: a
place set to WRITE_WITH_APPROVAL asks nothing, but a place set to READ refuses it before a file is read (403
`PLACE_READ_ONLY`, ddd-agents 0.38.0; see "A place set to READ for a person"). The agent's way
into a connected drive is `copyFiles` (`transferIntoMount()`), under the place's level. Web:
`useCopyDriveNodesIntoExternalDriveMutation` (`DriveExternalCopyFromDriveArg`).

## File cards of a connected drive's files (`POST /cards`)

The `DriveFiles` card of a conversation names its files by reference; a connected drive's file is `external/<mirror
item id>`. `CloudDriveControllerTrait::findDriveFileCards()` sends only the other references to the drive service
(which knows `drive/<id>` alone) and answers `external/<id>` itself through `ExternalDriveAdminService::findFileCards()`
(`CloudDriveControllerTrait::findExternalDriveFileCards()`, the signed-in account); the cards come in the order asked
(`DriveFileCards::fromCardSetsInOrderOfReferences()`, pattern `DriveFileCards::EXTERNAL_REFERENCE_PATTERN`).

- **Reach:** each item is read fresh at the provider and proved inside the released roots
  (`ExternalDriveContentService::requireItemInsideRoots()`). With `DriveFileCardsRequestDto::$agentSpaceId` (the
  widget's `agentSpaceId`, sent by the web cards source) the reach is the one of that agent space
  (`ExternalDriveSpacesService::requireReachOfSpaceForPersonInAgentSpace()`: the account's own connection, or the
  release to THAT space, of which the account must be a member): a folder restricted to agent spaces
  (`restrictedToAgentSpaces`) is read under the release of the conversation's space, never under another one. Without
  it the person's reach across the account's spaces. An item the viewer may not read, that left the roots or whose
  provider refuses is left out like an unknown id; the reason goes to the log only.
- **What the card carries** (`DriveFileCard`): name, path, type, size (none for a native document), modified date,
  `hasPdfRendition`, `DriveFileCard::$placeLabel` (the space's title: connection and released folder),
  `DriveFileCard::$providerName` (`Google Drive`), `DriveFileCard::$providerOpenLink` (the provider's link, only a plain
  https URL of at most `ExternalDriveAdminService::MAX_PROVIDER_OPEN_LINK_LENGTH` characters:
  `ExternalDriveAdminService::findSafeProviderOpenLink()`). At most `ExternalDriveAdminService::MAX_FILE_CARDS` (100)
  references per read. Names are foreign: a control, text-direction or
  invisible character is written `<U+XXXX>`. No content URL: the web cards source opens and downloads through
  `POST …/external/items/{id}/content` (INLINE / DOWNLOAD, waiting while the scan runs), so the scan, the reach and the
  revision are checked on every open. No thumbnail of a connected drive's file (the card shows the type tile).
- **The agent:** `CloudDriveAgentDriveStoreService::findFileCards()` answers both kinds the same way (the conversation's
  agent space as `$widgetSelfHydrationKey`); ddd-agents 3.3.0's `showFiles` reads these cards before it writes a file
  widget and names a file without a card instead of claiming it shown.
- Before this, every `external/<id>` of a card went to the drive service and came back unanswered: the card said
  "no file to show" while the tool had reported the files as shown.

## The mirror and how it follows

`ExternalDriveContentService` keeps a metadata mirror per space (`DriveExternalItems`: unique filesystem names per
folder, native views) and materialises bytes through the drive's intake (`DriveExternalRenditions` for PDFs).
`ExternalDriveMirrorFollowService` implements ddd-agents' `AgentConnectionDriveItemWrittenListener` (autoconfigured
tag): after a rename, move or trash a connection tool made (`renameFile`, `moveItem`, `trashDriveItem`), each space
bound to that connection that knows the item takes the new name, folder and path from the provider's answer without a
further provider call; a renamed or moved folder drops what the mirror held below it; an item moved into an unknown
folder or trashed leaves the mirror. The root of a space keeps our name.

## Content while the scan runs

The first open of a file fetches its bytes from the provider and hands them to the drive's intake (type policy,
malware scan; unchanged). A drive service that scans in its queue answers the blob PENDING at once, so
`ExternalDriveContentService::findOrStartMaterialization()` writes the item's `DriveExternalRendition` row at once
(item, provider revision, format) whatever the intake answered and answers a `DriveExternalMaterialization`
(`DriveExternalMaterialization::STATE_RELEASED`, `STATE_SCAN_PENDING`, `STATE_REFUSED`; the row and the blob). A later
call reads that blob's state (K10) and never fetches the bytes again; a blob the service no longer has, whose upload
failed (`FAILED`) or that is being purged is dropped and fetched once more
(`DriveExternalMaterialization::isBlobKeptAsRendition()`).

| Caller | Pending scan | Blocked or not scanned |
|---|---|---|
| content route (`requestContentGrant()` → `DriveExternalContentAnswer`: `DriveExternalContentAnswer::ready()` / `DriveExternalContentAnswer::scanPending()`) | 200 `state` PENDING, `reasonCode` SCAN_PENDING, `retryAfterSeconds` (`ExternalDriveContentService::CONTENT_SCAN_RETRY_AFTER_SECONDS`, hook `getContentScanRetryAfterSeconds()`) | 400 `DriveExternalContentNotReleasedException` |
| rendition route (`requestRendition()` → `DriveOfficeRendition`: `DriveOfficeRendition::scanPending()` sets `DriveOfficeRendition::$reasonCode` and `DriveOfficeRendition::$retryAfterSeconds`; 2.22.1) | 200 `state` PENDING, `reasonCode` SCAN_PENDING, `retryAfterSeconds` (same hook), `Retry-After` header; no conversion is asked for before the bytes are released | 400 `DriveExternalContentNotReleasedException` |
| `createContentGrant()`, `materializeAs()` / `materialize()` (agent reads, ZIP, copies between two connections; a copy into our spaces passes no intake here, see "Copy into our spaces") | 400 `DriveExternalContentNotReleasedException` `SCAN_PENDING` with `retryAfterSeconds` | the same exception |
| a person's upload into the connected drive (`POST …/uploads/{driveBlobId}/complete` → `ExternalDriveAdminService::completeUpload()`; 2.32.0) | 200 `DriveExternalItemGetResponseDto` with `uploadState` PENDING (`DriveExternalItemDetails::UPLOAD_STATE_PENDING`), `reasonCode` SCAN_PENDING, `retryAfterSeconds` (same hook; from `DriveExternalItemDetails::$uploadState`, `DriveExternalItemDetails::$reasonCode`, `DriveExternalItemDetails::$retryAfterSeconds`, all null on every other answer); `item` is the target folder, or the file it replaces. Nothing reaches the provider, the upload is kept; the client sends the SAME completion again after `retryAfterSeconds`: it reads the blob's state (no second scan is queued) and writes once it is RELEASED | 400 with the intake's reason; the upload is purged |

**Writes into a connected drive wait for the verdict** (2.32.0): our scan runs before the bytes go to the provider,
and a multi-tenant drive service scans in its queue (K11 without a wait answers PENDING at once). Every intake that
needs the verdict goes through `ExternalDriveBlobsService::ingestBlobWaitingForVerdict()` (K11 asked to wait, the
service caps one call at 10 s, then `ExternalDriveBlobsService::waitForVerdictOfBlob()` for the rest of the wait:
a PENDING blob is read again by K10 every `ExternalDriveBlobsService::VERDICT_POLL_MICROSECONDS` (0.5 s, no second
scan is queued), a SCAN_FAILED one (scanner starting, busy) is ingested again every
`ExternalDriveBlobsService::SCAN_RETRY_MICROSECONDS` (2 s)); bytes the host holds use
`ExternalDriveBlobsService::storeThroughIntakeWaitingForVerdict()`. The whole wait is
`DriveImportsService::DEFAULT_SCAN_WAIT_SECONDS` (20 s) for a person's upload and copy, and
`ExternalDriveBlobsService::VERDICT_WAIT_SECONDS` (20 s) by default otherwise. Who uses it and what a scan that
outlasts the wait does:

| Writer | Scan still PENDING after the wait |
|---|---|
| a person's upload (`completeUpload()`) | kept, 200 `uploadState` PENDING (table above); the same completion sent again only reads the blob (`waitForVerdictOfBlob()`) |
| a person's copy from our drive (`copyDriveNodesIntoFolder()`) | that file is skipped (`INVALID`, "the malware scan did not end within the wait") and its upload purged; copy it again |
| the agent's copy into a connected drive (`ExternalDriveAgentStoreService`, from another connection or from our drive) | the step fails ("the drive did not release the copy (pending)") |

`ExternalDriveAdminService::SCAN_RETRY_MICROSECONDS` is deprecated since 2.32.0 (unused; the retry lives in
`ExternalDriveBlobsService`).

The table holds for every file our scan checks. **Views without our scan** (setting
`CloudDrive.settings.connectedDriveViewing.skipMalwareScan`, `ExternalDriveContentService::SETTING_SKIP_MALWARE_SCAN_FOR_VIEWING`,
default true; `skipMalwareScanUpToBytes`, `ExternalDriveContentService::SETTING_SKIP_MALWARE_SCAN_FOR_VIEWING_UP_TO_BYTES`,
default `ExternalDriveContentService::DEFAULT_SKIP_MALWARE_SCAN_FOR_VIEWING_UP_TO_BYTES` = 104857600): the content and
rendition routes call `ExternalDriveContentService::findOrStartViewMaterialization()`, not
`findOrStartMaterialization()`. A file within the limit (the provider scans files up to 100 MB) passes the intake's
type policy only: `ExternalDriveBlobsService::storeThroughIntakeWithoutMalwareScan()` → K11 with `isScanned` false
(`ExternalDriveBlobsService::ingestBlobWithoutMalwareScan()`, waiting `ExternalDriveContentService::UNSCANNED_VIEW_INGEST_WAIT_SECONDS`
for a queued type check, hook `getUnscannedViewIngestWaitSeconds()`); drive service 3.18.0 (`mgamadeus/ddd-clouddrive-server`) releases the blob without a
scan record, an older one ignores the field and scans. The row is kept under the unscanned view format
(`DriveExternalRendition::buildUnscannedViewFormat()`: `VIEW_ORIGINAL`, `VIEW_PDF`, `VIEW_CSV`, `VIEW_MARKDOWN`, all in
`DriveExternalRendition::UNSCANNED_VIEW_FORMATS` with the prefix `DriveExternalRendition::UNSCANNED_VIEW_FORMAT_PREFIX`;
`DriveExternalRendition::STORED_FORMATS` is every format a row holds, `DriveExternalRendition::isUnscannedViewFormat()`,
`DriveExternalRendition::findBaseFormat()` for the name of a delivery). Only the two view routes read those rows:
`materialize()` / `materializeAs()` (the agent, the sandbox, ZIP, copies and imports into our drive) read the plain
formats and fetch and scan their own bytes; the drive service never reuses unscanned bytes for another write and
scans a copy of them (K15) in its target. Order of a view: bytes our scan already decided in that format keep the
verdict (released: served; blocked: refused); else the unscanned view row; else a fetch. A file above the limit (its
size from the provider; a native document's export measured after the fetch) and every view with the setting false go
the scanned way of the table, PENDING included (`ExternalDriveContentService::isMalwareScanSkippedForViewing()`,
`ExternalDriveContentService::findMalwareScanSkippedForViewingUpToBytes()`,
`ExternalDriveContentService::isMalwareScanSkippedForViewingOfSize()`). The type policy (executable types refused)
applies to every view.

**The first view of a large file** (rendition route only): the fetch from the provider and the intake of a file larger
than `CloudDrive.settings.connectedDriveViewing.deferFetchAboveBytes` (`ExternalDriveContentService::SETTING_DEFER_VIEW_FETCH_ABOVE_BYTES`,
default `ExternalDriveContentService::DEFAULT_DEFER_VIEW_FETCH_ABOVE_BYTES` = 8388608; 0 = off; the size from the
provider, so a native document is never deferred) run AFTER the response:
`ExternalDriveAdminService::requestRenditionDeferringFetch()` → `ExternalDriveContentService::findOrDeferViewMaterialization()`
answers null when a fetch is needed, registers `ExternalDriveContentService::runDeferredViewFetch()` on `kernel.terminate`
and the route answers `DriveOfficeRendition::fetchPending()` (`state` PENDING, `reasonCode`
`DriveOfficeRendition::REASON_FETCH_PENDING`, `retryAfterSeconds` `ExternalDriveContentService::DEFERRED_VIEW_FETCH_RETRY_AFTER_SECONDS`,
hook `getDeferredFetchRetryAfterSeconds()`). A mark in the cache (`ExternalDriveContentService::DEFERRED_VIEW_FETCH_CACHE_KEY_PREFIX`
+ item, revision, format; `ExternalDriveContentService::DEFERRED_VIEW_FETCH_RUNNING` for
`ExternalDriveContentService::DEFERRED_VIEW_FETCH_SECONDS`) keeps a second call from fetching again; a fetch that
failed leaves `ExternalDriveContentService::DEFERRED_VIEW_FETCH_FAILED`, and the next call fetches inside its own
request so its error reaches the client. Without a cache, below the limit (`ExternalDriveContentService::isViewFetchDeferredOfSize()`)
and in `requestRendition()` the fetch stays in the request. Once fetched, every rule above holds unchanged (the scan
skip limit, SCAN_PENDING, conversion). Measured before: the first answer for a 45 MB PPTX after 13.4 s (download and
intake inside the request); the provider's download time itself is unchanged, only no longer waited for. The web adapter
treats FETCH_PENDING like a conversion (the file manager's own poll, no malware-check line; `DriveRenditionResponse.reasonCode`
names both codes from 2.24.0; admin-ui 0.25.2 shows its waiting box).

The screen reaches an unreleased blob only through these two routes: connected-drive items have no thumbnail or
preview-picture route (the drawer previews a picture or PDF through the content route `INLINE`, an Office or native
document through the rendition route). The ZIP skips a file still in its scan with its sentence (`EXPORT_FAILED`), a
copy into our spaces fetches its own bytes from the provider and waits for nothing (above); both are actions, not views that wait.

`DriveExternalContentNotReleasedException` carries the refusal shape (`reasonCode`, `agentConnectionId`,
`driveSpaceId`, `driveExternalItemId`) plus `stateReasonCode` (the blob's `DriveBlob::STATE_REASON_CODES`) and
`retryAfterSeconds`; `reasonCode` is `DriveExternalContentNotReleasedException::REASON_SCAN_PENDING`,
`REASON_CONTENT_INFECTED` (the scan found malware), `REASON_CONTENT_BLOCKED` (type policy, too large for the scan) or
`REASON_CONTENT_SCAN_FAILED` (the scan could not run; the maintenance scans again). The sentence never names the raw
blob state. Web: `getDownload` of the connected-drive adapter asks again after `retryAfterSeconds` (1–15 s, at most
`EXTERNAL_CONTENT_CHECK_MAX_WAIT_MS`, 2 minutes; `requestExternalDriveContentGrant()`), shows a loading notice with
"Being checked – the preview opens by itself" / "… the download starts by itself" (context `drive-content-check`,
`ExternalDriveFileActionContext::announceContentCheck`), then opens the preview or starts the download; the four reason
codes show their own text (`driveReasonTexts.ts`, context `drive-reason`). From 2.22.0 the wait also reaches the file
manager: `getDownload` calls the manager's `FileDownloadOptions.onWaiting` at the first PENDING answer and ends it with
the answer (`externalContentCheckAnnouncerWithWaiting()`, `ExternalDriveDownloadOptions`), so admin-ui 0.25.0 disables
the drawer's Download with a spinner until the download starts. From 2.22.1 the preview of an Office or native document
waits the same way: `getDownload` with `PDF_RENDITION` asks the rendition route through `requestExternalDriveRendition()`
(the same pause, limit and line, `isExternalRenditionScanPending()`), calls `onWaiting` (admin-ui 0.25.1 then shows
`FilePreviewWaiting` in the preview box: spinner and "Being checked – the preview opens by itself") and opens the PDF
by itself; a conversion that runs afterwards (PENDING without `reasonCode`) is handed to the file manager's own poll,
past the limit the "takes longer than usual" sentence shows. "Try again in a moment" (the `SCAN_PENDING` reason text)
only appears for a 400 of a server before 2.22.1.
From 2.22.2 the loading notice (`announceContentCheck`) is raised only when nobody listens to the wait: with
`onWaiting` the preview box or the drawer's Download shows the line, and a second notice of the same sentence would
cover the drawer's head; a host or file manager without `onWaiting` keeps the notice.
From 2.32.0 the upload into a connected drive waits the same way: the file manager's upload completes through
`completeExternalDriveUploadAfterCheck()` (`isExternalUploadScanPending()`: `uploadState` PENDING), which sends the
SAME completion again after `retryAfterSeconds` (same pause and limit, the conflict's second completion too) with the
notice "Being checked – the upload finishes by itself" (`announceContentCheck`, `ExternalContentCheckNotice.purpose`
`UPLOAD`, `driveExternalItemId` the target folder or the replaced file); a host announcer that switches over the
purpose handles the third value. A client of its own reads `DriveExternalItemResponse.uploadState`: a 200 with
PENDING is not a written file.

## One request shape for every search (`DriveSearchRequest`)

`query`, `families` (the type filter: comma list of `DriveFileFamily::FAMILIES`, `DriveSearchRequest::$families`,
`DriveSearchRequest::parseFamilies()`; an unknown family answers 400 naming it), `kinds` (comma list of
`DriveSearchRequest::KINDS`: `FILE`, `FOLDER`, `GOOGLE_DOC`, `GOOGLE_SHEET`, `GOOGLE_SLIDES`, `PDF`, `DOCUMENT`,
`SPREADSHEET`, `PRESENTATION`, `IMAGE`, `TEXT`; for folders and the kinds of connected drives), `changedSince`,
`changedUntil` (`Y-m-d`), `minSizeBytes`, `maxSizeBytes`, `inContent`, `continuation`, `limit`; on `GET
/spaces/{id}/search` of both controllers and on `GET /search`. `families` is the type filter of every search route
from 2.14.0 (before, `GET /search` ignored it and answered `families=PDF` alone with the 400 below): our spaces send it
to the drive service (across spaces from drive service 3.15.0); a connected drive applies the families that are kinds
(PDF, DOCUMENT, SPREADSHEET, PRESENTATION, IMAGE, TEXT) as those kinds and answers the others in `unsupportedFilters`.
`kinds` stays accepted on every route. Each route keeps its own older names: `GET /spaces/{id}/search` of our spaces
`family` (adds one family, also on `GET /search`), `cursor`, `modifiedFrom`, `modifiedTo`; the external search
`types`, `modifiedFrom`, `modifiedTo`; `GET /search` none besides `family`. `query` is
optional on all three routes (from 2.13.1 on the per-space ones too; before, a filter without words answered 400
"Property "query" is missing" there): a search with at least one filter and no words lists every match, newest change
first (`orderedBy` `MODIFIED` from drive service 3.13.1; a connected drive keeps the provider's order) and is never
translated; no words and no filter answers 400 with `DriveSearchRequest::WORDS_OR_FILTER_REQUIRED_MESSAGE`. Every answer names `unsupportedFilters` (set but not applied, never dropped silently) and `isCut`. An
external search hands `inContent` to the provider's search; our spaces search the content on a drive service with the
content index (see "Content search of our spaces" below), a service without it answers `inContent=true` in
`unsupportedFilters`. `PROVIDER_ONLY_KINDS` (the Google kinds) find nothing in our spaces.

The client side: `DriveSearchService::buildListQuery()` (`DriveNodeListQuery::$kinds`) and `findUnsupportedFilters()`;
the service applies the filters.

## `GET /search` over our spaces

`CloudDriveControllerTrait::searchDriveNodesAcrossSpaces()` → `DriveSearchService::searchReadableSpaces()`: every space
of ours the caller reads (space rights and audience; at most `DriveSearchService::MAX_SPACES` = 500, more set
`isCut`), optionally only `spaceIds` (narrows, never widens), in one call of the service's search, offset pages (`DEFAULT_LIMIT` 50,
`MAX_LIMIT` 200); the client fills the people's names. External spaces never: the screen searches each usable connected drive through
its own route (`connectedDrivesToSearchOf()`, side by side) and, from 2.21.0, shows each as its own result set with
admin-ui 0.24.0+ ([web-screen-and-places.md](web-screen-and-places.md)); the agent's `findFiles` searches the folder roots
of one connection in one provider search ([agent-part.md](agent-part.md), "The roots of one connection, one provider search"). No words and no filter is a 400. The service answers a `DriveSearchResult` (hits as the file manager draws them, how to go on, what the search applied,
which set filters it did not). Answer: `items` (each with `driveSpaceId`), `nextContinuation`,
`supportedSearchFilters`, `unsupportedFilters`, `isCut`, `isContentSearchAvailable`, `isMeaningSearchAvailable`.
The filters of one space's search also apply here (`DriveCrossSpaceSearchGetRequestDto`): `createdFrom`, `createdTo`,
`uploadedBy` (a principal key), `createdByMe`, `origin` (UPLOAD, AGENT, COPY, IMPORT, MIGRATED), passed to the service
(a drive server with the created window, uploader and origin in its cross-space and content search; an older one
names them in `unsupportedFilters` or ignores them).

## Content search of our spaces (`inContent=true`)

A drive service with the content index searches the files' text for `inContent=true` on `GET /spaces/{id}/search` (C3)
and `GET /search` (C4). The answer is additive (an older service sends none of it and keeps `inContent` in
`unsupportedFilters`):

| Field | Meaning |
|---|---|
| `DriveNodeListItem::$passage` | the text around the hit, up to about 600 characters; foreign text of the file (shown as text, never interpreted) |
| `DriveNodeListItem::$page` | 1-based page of the passage in the document; null when unknown |
| `DriveNodeListItem::$matchedBy` | the strongest way it matched: `DriveNodeListItem::MATCHED_BY_MEANING`, `DriveNodeListItem::MATCHED_BY_WORDS`, `DriveNodeListItem::MATCHED_BY_NAME` (all in `DriveNodeListItem::MATCHED_BY_VALUES`) |
| `DriveNodeListItem::$matchedPart` | which part of the file a content hit matched: `DriveNodeListItem::MATCHED_PART_PASSAGE` (its text) or `DriveNodeListItem::MATCHED_PART_DESCRIPTION` (name, path, description, tags); null for name hits and older services |
| `DriveSearchResult::$isContentSearchAvailable`, `DriveNodeListPage::$isContentSearchAvailable` (and the admin answers `DriveCrossSpaceSearchGetResponseDto`, `DriveNodesGetResponseDto`) | the service searched the content for this request |
| `DriveSearchResult::$isMeaningSearchAvailable`, `DriveNodeListPage::$isMeaningSearchAvailable` (and the admin answers) | the meaning (dense) part answered; false = words and names only (e.g. the embedder is down) |
| `DriveSearchResult::$isMeaningSkipped`, `DriveNodeListPage::$isMeaningSkipped` | the service skipped the meaning part for this request (its `meaningSkipped`, e.g. past its own deadline for the query's embedding; read by `DriveSearchService::isMeaningSkippedInAnswer()`); false from a service that does not send it |
| `DriveSearchResult::$meaningSkippedReason` | why: `DriveSearchResult::MEANING_SKIPPED_REASON_DEADLINE`, `DriveSearchResult::MEANING_SKIPPED_REASON_EMBEDDER_UNAVAILABLE` or `DriveSearchResult::MEANING_SKIPPED_REASON_INDEX_UNAVAILABLE` (the content index did not answer: names only, `skippedStages` holds `DriveSearchResult::SKIPPED_STAGE_CONTENT`; drive service 3.15.2) (the service's `meaningSkippedReason`, kept only when the meaning part was skipped); null otherwise |
| `DriveNodesGetResponseDto::$meaningSkipped`, `DriveNodesGetResponseDto::$meaningSkippedReason`, `DriveCrossSpaceSearchGetResponseDto::$meaningSkipped`, `DriveCrossSpaceSearchGetResponseDto::$meaningSkippedReason` | the same flag and reason on a drive service's answers (wire names `meaningSkipped`, `meaningSkippedReason`); optional, false / null from an older service |
| `DriveSearchRequest::$deadlineMilliseconds`, `DriveNodeListItem::$passageOmittedReason` (`DriveNodeListItem::PASSAGE_OMITTED_REASON_BUDGET`, `DriveNodeListItem::PASSAGE_OMITTED_REASON_READ_CAP`, `DriveNodeListItem::PASSAGE_OMITTED_REASON_PAGE_LIMIT`), `DriveSearchResult::SKIPPED_STAGE_PASSAGES` | drive server 3.16.1: the time the caller still waits (sent as `deadlineMilliseconds`: the ranking in full, passages while time is left, enrichments skipped past it; an older server ignores it); a content hit without its passage says why (its text was read too late, it lies past the part of a long text the service reads, or the hit is past the page's passages); `PASSAGES` in `skippedStages` when the time cut passages. A hit is never dropped for it |
| `DriveSearchResult::$skippedStages` (`DriveSearchResult::SKIPPED_STAGE_MEANING`, `DriveSearchResult::SKIPPED_STAGE_FURTHER_MATCHES`, `DriveSearchResult::SKIPPED_STAGE_MEANING_SENTENCES`, `DriveSearchResult::SKIPPED_STAGE_PLACE_COUNTS`, `DriveSearchResult::SKIPPED_STAGE_FACETS`, `DriveSearchResult::SKIPPED_STAGE_CONTENT`), `DriveNodesGetResponseDto::$skippedStages`, `DriveCrossSpaceSearchGetResponseDto::$skippedStages` | what the service left out of the answer to stay fast, or because a part did not answer (`CONTENT`: the content index failed or timed out, the hits are by name only, reason `INDEX_UNAVAILABLE`; drive service 3.15.2); the ranking and the quality cut always run; empty for a complete answer |
| `DriveSearchResult::$meaningPendingFileCount`, `DriveNodesGetResponseDto::$meaningPendingFileCount`, `DriveCrossSpaceSearchGetResponseDto::$meaningPendingFileCount`; per hit `DriveNodeListItem::$isMeaningPending` | hits of the page whose text passages still wait for their meaning vectors (a backlog after an upload: found by meaning through name and facts only, they may rank lower than they will); a screen may say "N files are still being read"; null from a service before 3.15.2 or when it cannot tell |
| `DriveSearchResult::$contentIndexPendingFileCount`, `DriveSearchResult::$contentWordsPendingFileCount`, `DriveNodesGetResponseDto::$contentIndexPendingFileCount`, `DriveNodesGetResponseDto::$contentWordsPendingFileCount`, `DriveCrossSpaceSearchGetResponseDto::$contentIndexPendingFileCount`, `DriveCrossSpaceSearchGetResponseDto::$contentWordsPendingFileCount` | files of the searched places whose index work is still owed (words or meaning), and of them those whose words are not indexed yet: a fresh upload not found yet is explained, also when it is not among the hits; null from a service before 3.15.3 |
| `DriveSearchResult::$searchTimings`, `DriveNodesGetResponseDto::$searchTimings`, `DriveCrossSpaceSearchGetResponseDto::$searchTimings` | the search's stages in `Server-Timing` form, the host's first, the service's prefixed `service-` (`CloudDriveControllerTrait::buildSearchTimings()`; read from the answer's `searchTimings`, else its `Server-Timing` header, `DriveSearchService::findServiceSearchTimingsOfAnswer()`); for admin screens and measurements. The service's stage names: "Stages" of the agent's search below |
| `DriveSearchResult::$orderedBy` (`DriveSearchResult::ORDERED_BY_MODIFIED`), `DriveNodesGetResponseDto::$orderedBy`, `DriveCrossSpaceSearchGetResponseDto::$orderedBy` | `MODIFIED` for a search without words (filters only: every match, newest change first); null for a ranked search |
| `DriveNodeListItem::$meaningSimilarity`, `DriveSearchResult::$bestMeaningSimilarity`, `DriveSearchResult::$meaningSimilarityAtRank5` (on `DriveNodesGetResponseDto` and `DriveCrossSpaceSearchGetResponseDto` too) | the raw cosine similarity of the meaning search (0 to 1): per hit found by meaning, and the best and fifth best over the search's candidates, for tuning the meaning thresholds (`searchScore` is the fused rank score `1/(60+rank)`, not comparable across searches); drive service 3.15.0 |
| `DriveSearchRequest::$families` (`DriveSearchRequest::FILTER_FAMILIES`, `DriveSearchRequest::parseFamilies()`) | the type filter by file family, the name every search route takes (`families`, `family` adds one; one space, all areas, a connected drive); the docs and the web requests use it. `kinds` stays accepted everywhere (folders, Google kinds). A connected drive applies the families that are kinds, the others come back in `unsupportedFilters`; an unknown family answers 400 naming it |
| `DriveSearchGetRequestDto::requireWordsOrFilter()`, `DriveExternalSearchGetRequestDto::requireWordsOrFilter()`, `DriveSearchRequest::WORDS_OR_FILTER_REQUIRED_MESSAGE` | `query` is optional with at least one filter; without words and filters the search routes answer 400 with this sentence |

### Ranked answer fields (drive service 3.8 and later)

Every content search looks at names, words and meaning; the scope only says where. A screen builds on these fields
(all optional on the wire: null, false or 0 from an older service). **Final** in this release:

| Field | Meaning |
|---|---|
| `DriveNodeListItem::$rankClass` | the hit's class, best first (`DriveNodeListItem::RANK_CLASSES`): `DriveNodeListItem::RANK_CLASS_EXACT_NAME` (the name, with or without extension, is the query), `DriveNodeListItem::RANK_CLASS_NAME_PREFIX`, `DriveNodeListItem::RANK_CLASS_PHRASE` (the words as one phrase in name, description or tags), `DriveNodeListItem::RANK_CLASS_ALL_WORDS` (every content word of the query), `DriveNodeListItem::RANK_CLASS_TRANSLATED_WORDS`, `DriveNodeListItem::RANK_CLASS_DESCRIPTION_WORDS` (release 2, below), `DriveNodeListItem::RANK_CLASS_MEANING`, `DriveNodeListItem::RANK_CLASS_SOME_WORDS`. The answer is ordered by class, then by score |
| `DriveNodeListItem::$searchScore` | the score inside the class (fusion of name, words and meaning); comparable within one answer only |
| `DriveNodeListItem::$nameHighlights`, `DriveNodeListItem::$passageHighlights` | `DriveTextRanges` of `DriveTextRange` (`start`, `length`; both `#[Required]`, so a generated SDK types them as required) in UTF-16 code units (`text.slice(start, start + length)` in JavaScript): the whole words holding a query word (a name also inside words: `Lernkarten` for `karten`). Built by `DriveTextRanges::findWordRanges()` |
| `DriveNodeListItem::$pageKind`, `DriveNodeListItem::$line` | what `page` counts (`DriveNodeListItem::PAGE_KIND_PAGE`, `DriveNodeListItem::PAGE_KIND_SLIDE`, `DriveNodeListItem::PAGE_KIND_SHEET`); the 1-based line of a passage in a text without pages |
| `DriveNodeListItem::$isBelowCut` | the hit is below the quality cut: answered only with `includeBelowCut=true` (`DriveSearchRequest::$includeBelowCut`, the request DTOs' `includeBelowCut`), after the others |
| `DriveSearchResult::$isQualityCutApplied`, `DriveSearchResult::$belowCutCount` (and the admin answers) | the cut ran; how many hits it left out |
| `DriveSearchResult::$scope` (and the admin answers' `scope`) | `DriveSearchScope`: `kind` `DriveSearchScope::KIND_FOLDER` (with subfolders, `inFolderId`), `DriveSearchScope::KIND_SPACE`, `DriveSearchScope::KIND_ALL_SPACES` (`spaceCount`), `DriveSearchScope::KIND_CONNECTED_DRIVE`; `driveSpaceId`, `folderNodeId`, `includesSubfolders` |
| passage | cut at word boundaries by the service |

**Read by OCR, matched captions, unreadable files** (filled by drive services with OCR and captions; an older service
leaves them at their defaults): `DriveNodeListItem::$isReadByOcr` (the passage comes from a scanned page the service
read by OCR; `page` is that page; false: its text was read and was no OCR; null: not known, e.g. a hit past the
service's passage limit, whose text the service did not read), `DriveNodeListItem::$meaningMatchText` (a MEANING hit of a picture: the part of its
machine caption that matched), `DriveSearchResult::$unreadableFileCount` (files of the scope the index cannot read:
scans OCR could not read, damaged or locked documents; null when the service does not count).

### Release 2 of the search (drive service 3.10 and later)

Asked per request (the request DTOs `DriveSearchGetRequestDto` and `DriveCrossSpaceSearchGetRequestDto` through
`DriveSearchUnderstandingDtoTrait`, `DriveSearchRequest` in PHP, forwarded by `DriveSearchService::searchReadableSpaces()`
and the admin routes); an older service ignores them and answers its defaults (null, false):

| Request | Answer |
|---|---|
| `DriveSearchRequest::$recognizeFilters` | type words of the tenant languages and English (`pdf`, `bilder`), patterns (`*.pdf`, `.pdf`) and time words (`letzte Woche`, `heute`) become filters, their words leave the text: `DriveSearchResult::$recognizedFilters` (`DriveSearchRecognizedFilter`, built by `DriveSearchRecognizedFilter::create()`: `filterName` `kinds` or `DriveSearchRecognizedFilter::FILTER_CHANGED`, `value`, `queryText`, `DriveSearchRecognizedFilter::$recognizedAs` `DriveSearchRecognizedFilter::RECOGNIZED_AS_TYPE_WORD` / `DriveSearchRecognizedFilter::RECOGNIZED_AS_WILDCARD` / `DriveSearchRecognizedFilter::RECOGNIZED_AS_TIME_WORD`). A pattern alone (`*.pdf`) lists the type, newest change first |
| `DriveSearchRequest::$declinedRecognizedFilters` (`filterName:value`, comma list; `DriveSearchRecognizedFilter::buildDeclineKey()`, `DriveSearchRequest::parseDeclinedRecognizedFilters()`) | the declined filter's words search as text again |
| `DriveSearchRequest::$autoCorrect`, `DriveSearchRequest::$literalQuery` | words that find nothing literally (no hit, or only meaning / some-words / description hits) get `DriveSearchResult::$didYouMean` (a close name word, pg_trgm on names); with `autoCorrect` the answer is searched corrected only when the query and its translations found no file by a word (meaning hits only, or none) and the correction finds something: `DriveSearchResult::$correctedQuery`, `DriveSearchResult::$originalQueryHadNoHits`; else the correction is `didYouMean` only. `literalQuery` switches recognition, spelling and translation off |
| `DriveSearchRequest::$placeCounts` | `DriveSearchResult::$placeCounts` (`DriveSearchPlaceCounts` of `DriveSearchPlaceCount`: `kind` FOLDER / SPACE / ALL_SPACES, `count`, `isAtLeast` when the candidate limit was reached; `DriveSearchPlaceCounts::findPlaceCountOfKind()`): the hits above the cut of the other places without their hits; connected drives are not counted (null). Also `DriveSearchResult::$unreadableFiles` |
| `DriveSearchRequest::$facets`, `DriveSearchRequest::$timeZone` (`DriveSearchRequest::parseTimeZone()`) | `DriveSearchResult::$facets`: `families` (the `DriveFileFamily` names) and `DriveSearchFacets::$recentPeriods` (`DriveSearchFacets::RECENT_PERIODS`: `DriveSearchFacets::PERIOD_TODAY`, `DriveSearchFacets::PERIOD_LAST_7_DAYS`, `DriveSearchFacets::PERIOD_LAST_30_DAYS`, `DriveSearchFacets::PERIOD_THIS_YEAR`, days in the reader's zone); a family count respects the time filter and a period count the type filter |
| `DriveSearchRequest::$unreadable` (SCANNED_PDF, PICTURE_WITHOUT_DESCRIPTION: `DriveSearchUnreadableFiles::KINDS`) | only those files: the way to list what the content search cannot read. `DriveSearchResult::$unreadableFiles` (`DriveSearchUnreadableFiles`: `totalCount`, `scannedPdfCount`, `pictureWithoutDescriptionCount`) splits `unreadableFileCount` |
| `DriveSearchRequest::$translatedTerms` (`|`-separated on the wire, `DriveSearchRequest::parseTranslatedTerms()`: at most 6, 60 characters each) | the host's translations of the query, searched as words of a lower class: `DriveNodeListItem::RANK_CLASS_TRANSLATED_WORDS`, `DriveNodeListItem::MATCHED_BY_TRANSLATION`, `DriveNodeListItem::$translatedTerm` (the „auge" ≈ „eye" of the row) |

Further answer fields: `DriveNodeListItem::$folderNames` (the folders from the space's root down to the hit's folder),
`DriveNodeListItem::$furtherMatches` (`DriveSearchPassages` of `DriveSearchPassage`: further passages of the same
file, with page and highlights; `DriveSearchPassage::$passage` is `#[Required]`), `DriveNodeListItem::$meaningMatchText` with `DriveNodeListItem::$meaningMatchRange`
(the sentence of the passage closest to the query, its range in UTF-16 code units),
`DriveSearchResult::$isMeaningUncertain` (only meaning hits, too close together to tell a match from noise: all lie
below the cut, `belowCutCount` names them: "nothing certain found, show N weak hits") and
`DriveSearchResult::$queryTranslationSkippedReason` (`DriveSearchResult::QUERY_TRANSLATION_SKIPPED_FAILED`: the host
should have translated and could not; `DriveSearchResult::QUERY_TRANSLATION_SKIPPED_DEADLINE` only from releases before
the pending translation) and `DriveSearchResult::$queryTranslationPending` (the translation is still owed: being made after this answer, or,
from 2.18.0 with `queryTranslationRestMilliseconds` on the admin answers, waiting for a request with
`translateQuery=true`; see "Query translation by the host").

Two more rank classes: `DriveNodeListItem::RANK_CLASS_TRANSLATED_WORDS` (below the literal classes, above meaning) and
`DriveNodeListItem::RANK_CLASS_DESCRIPTION_WORDS` (the words only in the description or tags, not in the name, the
text or a machine caption, e.g. the generation prompt an older AI picture keeps in its description: below translated words, under the cut when the search has
name or text hits, and always under it when the words stand there only inside compounds such as `hand-drawn`; a long
description counts less). `DriveSearchResult::$facets` `spaces` and `periods` stay reserved (null).

**Speed.** One request answers the list of its place, the other places' counts and the facets (measured on the
reference server, 40 files, fake embedder: 91 ms plain, 116 ms with `placeCounts` and `facets`, 133 ms with every
release 2 parameter). A screen that wants the list first asks without `placeCounts` / `facets` and asks them in a
second call with `limit=1`.

### Query translation by the host

The drive service has no language model; the host translates. `DriveSearchQueryTranslationService` (setting
`CloudDrive.settings.search.queryTranslation`, `DriveSearchQueryTranslationService::SETTINGS_PATH`: `model` = an AI
model name of ddd-ai, null = off and nothing is sent anywhere; `reasoningEffort` = the model's reasoning effort
(`none`, `minimal`, `low`, `medium`, `high`, `xhigh`; null = the model's default; an unknown value is logged once and
ignored; `ArgusDriveQueryTranslation::REASONING_EFFORT_SETTING_PATH`, read by ddd-ai 4.6 or later through the trait's
`getReasoningEffortSettingPath()`, before that the model's default applies); `languages` (`DriveSearchQueryTranslationService::DEFAULT_LANGUAGES`:
de, en); `maxQueryWords` 3; `minQueryLetters` 3 (`DriveSearchQueryTranslationService::DEFAULT_MIN_QUERY_LETTERS`: a
query with fewer letters, digits and signs not counted, `DriveSearchQueryTranslationService::countLetters()`, is never
translated, by no caller); `restMilliseconds` 1200 (`DriveSearchQueryTranslationService::DEFAULT_REST_MILLISECONDS`:
how long the screen waits before it says the typing rested, see below); `deadlineMilliseconds` 300 (how long a search waits for a call ANOTHER request started);
`modelTimeoutMilliseconds` 8000 (the model call's own timeout, `DriveSearchQueryTranslationService::DEFAULT_MODEL_TIMEOUT_MILLISECONDS`);
`cacheTtlSeconds` 30 days; `failureCacheTtlSeconds` 300, `DriveSearchQueryTranslationService::DEFAULT_FAILURE_CACHE_TTL_SECONDS`)
translates a content query of at most three words (a filter-only search, no words, is never translated) into the index languages and sets `translatedTerms`
(`DriveSearchQueryTranslationService::applyToRequest()`, `DriveSearchQueryTranslationService::applyQueryTranslationToRequest()`,
`DriveSearchQueryTranslationService::translateQuery()` → `DriveSearchQueryTranslation`: `terms`, `skippedReason`,
`isCached`, `DriveSearchQueryTranslation::$isPending`, `DriveSearchQueryTranslation::$isInFlightElsewhere`,
`DriveSearchQueryTranslation::$isAwaitingRestedQuery`).

No model answers within what a search may wait (field: Gemini Flash Lite 0.74-1.61 s, gpt-oss-120b 0.55-1.66 s for a
new word; a 300 ms deadline missed every call and, aborting it, cached nothing). So a web search never waits for the
model: a query met for the first time is searched at once without translations and answers `queryTranslationPending`
true; the model call (on the screen's routes from 2.18.0 only for a request with `translateQuery=true`, below) runs after the response (`DriveSearchQueryTranslationService::deferTranslation()` on
`kernel.terminate`, then `DriveSearchQueryTranslationService::translateAfterResponse()`; the in-flight mark
`DriveSearchQueryTranslationService::IN_FLIGHT_KEY_SUFFIX` keeps other requests from asking again; they look into the cache every `DriveSearchQueryTranslationService::IN_FLIGHT_POLL_MILLISECONDS`) and fills the
cache; the screen asks once more after about 1.5 s and gets the translated hits. Names and words show at once. A failed
or empty answer is cached as `DriveSearchQueryTranslationService::CACHED_FAILURE` for `failureCacheTtlSeconds`; a call
the host's AI model call gate refused (2.25.0: no envelope or scope, the budget) is not cached, the next search asks
again ("AI usage envelopes of the drive's model calls" below).
The in-flight mark and the terms live in the framework cache: the host's web workers must share it (APCu per pod or
Redis), else a query may be translated twice. Needs ddd-clouddrive-server 3.11.0 for the whole-word matching of the
translated terms and their cuts; an older service ignores nothing new.
**Only a query the typing rested on reaches the model.** A person typing "auge" with pauses would otherwise send "au",
"aug" and "auge" to the model, each cached for 30 days, and so would the prefixes of a person's or customer's name. The
admin search routes translate through `DriveSearchQueryTranslationService::translateTypedQuery()`: a known (cached)
translation applies at once; a call in flight elsewhere is awaited as before; a NEW query starts the model call only on
a request with `translateQuery=true` (`DriveSearchUnderstandingDtoTrait::$translateQuery`, read by the host only:
`CloudDriveControllerTrait::HOST_ONLY_SEARCH_PARAMETER_NAMES`, never sent to the drive service). Without the flag the
answer is `queryTranslationPending` true with `queryTranslationRestMilliseconds` (the setting `restMilliseconds`,
`DriveSearchQueryTranslationService::findRestMilliseconds()`), nothing is marked in flight, cached or sent. The screen
asks again after that rest time with `translateQuery=true` when the query is still the
same; that request answers pending (the call runs after it) and the screen asks once more after about 1.5 s for the
translated hits. A client that never sends the flag (an older screen) gets no model call from typing at all, by
design. `translateQuery()` (unchanged signature), `applyToRequest()` and the agent's
`findFiles` are not typed by a person: they translate at once as before (but `minQueryLetters` applies to them too:
a one- or two-letter query is no longer translated on the agent's path; `minQueryLetters` 0 restores it).
Both `translateQuery()` and `translateTypedQuery()` run the protected `DriveSearchQueryTranslationService::translateQueryWithModelCallDecision()`
(`$mayStartModelCall`: false only for a typed query without the flag); an override of `translateQuery()` stays
valid. A host that overrides
`CloudDriveControllerTrait::applyQueryTranslationToSearchRequestDto()` calls `translateTypedQuery()` with the request's
`translateQuery`.
Both admin search routes do this (`CloudDriveControllerTrait::applyQueryTranslationToSearchRequestDto()`,
`CloudDriveControllerTrait::applyQueryTranslationToSearchResponseDto()`) when the caller sent `inContent=true`, no
`translatedTerms` of its own and no `literalQuery`. **Corrections:** while the translation is pending the request goes
without `autoCorrect` (the service offers `didYouMean` only: "zahn" is a real word whose translation "tooth" may hit,
"zahl" is not its answer); the screen's second request corrects when it must. Only a correction the service APPLIED
(`correctedQuery`: the typed query and its translations found nothing by a word) is translated, under its own key
(`DriveSearchQueryTranslationService::deferTranslationOfCorrection()`); never a `didYouMean`, never under the typed
query. The cache key carries `DriveSearchQueryTranslationService::CACHE_VERSION` (answers cached under older rules are
not read), and cached terms pass `DriveSearchQueryTranslationService::filterTranslatedTerms()` again when read.
**Other languages only (from 2.13.0):** the prompt asks for the OTHER languages of the request only, never the query's
own spelling or a synonym in its own language ("lernkartne" -> "lernkarten" made the typo a translation hit). A host
that overrides `config/app/AI/Prompts/CloudDrive/Search/QueryTranslation.md` takes this rule into its copy. A drive
service from 3.13.0 also treats a translated term within two edits of the query as the spelling and searches it as
`correctedQuery`, and leaves out of the translations a word it recognised as a filter ("Auge Bild": "image" is not
searched).
`DriveSearchService::searchReadableSpaces()` (the agent's path) makes the call at once with its own timeout.
A correction the service applied (`correctedQuery`) is translated without the flag: it follows a query whose own
translation was known, so the typing had rested on it.

Not translated: a query that looks like a file name (`DriveSearchQueryTranslationService::looksLikeFileName()`: a word
with `_`, `.` or a digit, or two or more hyphens; one hyphen is a word, "e-bike"). Dropped: a term equal to the query but
for case, spaces and hyphens (`DriveSearchQueryTranslationService::foldTermWithoutSeparators()`). The drive service
puts translation hits below the cut beside a name hit and caps them without a word hit.

- The model call is `ArgusDriveQueryTranslation` (prompt `CloudDrive.Search.QueryTranslation`,
  `config/app/AI/Prompts/CloudDrive/Search/QueryTranslation.md`; usage scope `CLOUDDRIVE.SEARCH.QUERY_TRANSLATION` in
  the AI usage log, never capped by an account's budget, routed to the fastest provider) through
  `DriveSearchQueryTranslationModelService::translateQueryWithinDeadline()`, with `modelTimeoutMilliseconds` as its timeout. Both are
  registered only beside ddd-ai (`CloudDriveModule::AI_LANGUAGE_MODEL_ATTRIBUTE_CLASS`).
- A cached answer costs no call; a failed call answers `FAILED` and is not retried for `failureCacheTtlSeconds` (a
  refusal by ddd-ai's gate answers `FAILED` too but is not cached, from 2.25.0).
- Seams: `CloudDriveControllerTrait::getDriveSearchQueryTranslationService()` (the routes' service), `requestTranslatedTerms()`, `runAfterResponse()`, `readCachedValue()`, `readValueFromCache()`,
  `storeCachedValue()`, `deleteCachedValue()`, `readSetting()` (protected). `readValueFromCache()` is the cache's own
  answer (`false` for a missing key); `readCachedValue()` turns a miss into null. An override or test double of
  `readValueFromCache()` answers a miss with `false` like the real cache (from 2.11.1; 2.11.0 read that `false` as a
  call in flight elsewhere, so the translation never started).
- `DriveSearchQueryTranslationService::deferTranslation()` and `DriveSearchQueryTranslationService::translateAfterResponse()`
  translate the typed query itself (from 2.12.0). Their second parameter `$translatedQuery` is deprecated and ignored,
  kept only so existing overrides still match; a correction goes through `deferTranslationOfCorrection()`.
  `DriveSearchQueryTranslationService::CACHE_KEY_PREFIX` carries `CACHE_VERSION` (`clouddrive.searchQueryTranslation.v2.`):
  a host that reads or clears the cache by key uses the constant, never the literal.

A picture per hit is the existing `thumbnailUrl` / `tileUrl`.

**The screen keeps the service's order.** Both admin search routes call `DriveSearchService::rankScreenContentHits()`:
no rerank unless `CloudDrive.settings.search.rerankScreenContentHits`
(`DriveSearchService::SETTING_RERANK_SCREEN_CONTENT_HITS`, default false) is on — the service's classes and cut stand
and the screen pays no model call. The agent's search keeps the rerank below.

**Slow searches.** A screen search of `DriveSearchService::SLOW_SCREEN_SEARCH_MILLISECONDS` (1000) or more logs its
stages as a warning (`[CloudDrive] screen search /search took … ms: translate=… service=… rank=… hostSteps=…`); the
`service` stage is the drive service, which answers its own stages as the header `Server-Timing` and logs them past
1 s (ddd-clouddrive-server 3.12.0, its `operations.md` › Content index › Search latency; an older service sends no
header and the host's log line stands alone). From 2.13.0 both admin search routes also put the stages into the
answer: `searchTimings` (`CloudDriveControllerTrait::buildSearchTimings()`: `translate`, `service`, `rank`,
`hostSteps`, `total`, then the service's own stages prefixed `service-`, from drive service 3.13.0; an answer whose
body lacks the field takes them from its `Server-Timing` header, `CloudDriveControllerTrait::hydrateDriveResponseDto()`),
so the host's route need not pass the `Server-Timing` header on; `skippedStages` names what the service left out to stay fast
(`MEANING`: no query vector in time, words and names only; `FURTHER_MATCHES`, `MEANING_SENTENCES`, `PLACE_COUNTS`,
`FACETS`: past the service's enrichment budget; `CONTENT`: the content index did not answer, names only, from drive
service 3.15.2). The ranking and the quality cut always run.

The rerank (agent path, or the screen with the setting on) takes the WHOLE
page: `DriveSearchService::rerankContentHitsWhenDue()` (called by `searchReadableSpaces()` and, through
`rankScreenContentHits()`, by both admin search routes; the per-space route orders `driveNodes` like the items with `DriveSearchService::orderNodesLikeItems()`) reranks when the request
had `inContent=true`, the answer `isContentSearchAvailable`, at least 2 hits and words, and the setting
`CloudDrive.settings.search.rerankContentHits` (`DriveSearchService::SETTING_RERANK_CONTENT_HITS`, default true) is
on. The rerank is ddd-ai's `AIPassageRerankService::rerankPassageIndices()` (mgamadeus/ddd-ai from 4.4, only
suggested: `DriveSearchService::PASSAGE_RERANK_SERVICE_CLASS` is checked with `class_exists` and fetched from the
container); each hit is passed as its name, a newline and its passage (the name alone without passage). Hits the
verdict leaves out follow the ranked ones in their fused order: no hit is lost on the screen. Without ddd-ai, with the
setting off or on any failure the fused order stays; the path never throws.

**Deadline.** The rerank runs within `CloudDrive.settings.search.rerankDeadlineMilliseconds`
(`DriveSearchService::SETTING_RERANK_DEADLINE_MILLISECONDS`, default `DriveSearchService::DEFAULT_RERANK_DEADLINE_MILLISECONDS`
= 3000; 0 = none). Beside ddd-ai the client registers `DriveSearchPassageRerankService` (an `AIPassageRerankService`
whose model call gets the deadline as its timeout and which answers null for a failed or timed-out call;
`DriveSearchService::DEADLINE_PASSAGE_RERANK_SERVICE_CLASS`, gated by `CloudDriveModule::PASSAGE_RERANK_SERVICE_CLASS`).
Past the deadline the fused order stays and nothing is said.

**Scores.** A verdict sets `DriveNodeListItem::$rerankScore` on every judged hit: `DriveSearchService::RERANK_SCORE_KEPT`
(1.0) for a kept one, `DriveSearchService::RERANK_SCORE_LEFT_OUT` (0.0) for one the rerank left out; null for a hit
beyond the rerank's candidates (ddd-ai's `MAX_RERANK_CANDIDATES`) or without a rerank. Never serialized. The screen
keeps every hit; the agent's `findFiles` drops the weak ones (below).

Host hooks (protected on `DriveSearchService`): `rerankContentHits()` (the whole step), `buildRerankPassageText()`,
`findRerankedPassageIndices()`, `getPassageRerankService()`, `isContentHitRerankEnabled()`, `findRerankJudgedPassageCount()`,
`getRerankDeadlineMilliseconds()`. A host with a reranker that gives real scores overrides `rerankContentHits()` and
sets them; the agent's threshold applies to them.

### The agent's `findFiles` over a content search

`CloudDriveAgentDriveFileFinderService` cuts a content search to what matches before the model reads it:

- **One search over every space.** ddd-agents asks the finder once per mount. When the call searches every mount by
  words (no `in`, no place taken out of the words, the first page: `CloudDriveAgentDriveFileFinderService::isSearchOfEveryMount()`),
  the first mount's call sends the searches of every space of ours the call mounts side by side
  (`AgentDriveServiceCallsService::buildSearchSpaceCall()`, `AgentDriveServiceCallsService::requestSearchCallsSideBySide()`,
  at most `AgentDriveServiceCallsService::MAX_SIDE_BY_SIDE_SEARCHES` at once, answers read by
  `AgentDriveServiceCallsService::readSearchPage()`) and reranks the hits of all spaces ONCE (joined by turns, so the
  rerank's candidates hold the head of every space). Each later mount of the call takes its page from there
  (`CloudDriveAgentDriveFileFinderService::buildPrefetchKey()`), cut to the limit it asks for in the service's order,
  the continuation then starting after its kept hits. The mounts come from `CloudDriveAgentDriveStoreService::findRememberedMountsOfCall()`
  (what `findMountsOfCall()` answered for the same provenance object): no extra call. A failed space searches on its own.
  With ddd-agents 2.25.2+ the first page of the spaces goes out as ONE cross-space request instead
  (`CloudDriveAgentDriveGroupedMountSearchLoaderService`, `GET /search` with `spaceIds`), split into one page per
  space: [agent-part.md](agent-part.md), "One request for many spaces".
- **Weak hits are left out and counted** (`CloudDriveAgentDriveFileFinderService::isWeakContentHit()`): only a content
  or description hit (WORDS, MEANING) the rerank judged below `CloudDrive.settings.search.agentMinRerankScore`
  (`CloudDriveAgentDriveFileFinderService::SETTING_MIN_RERANK_SCORE`, default
  `CloudDriveAgentDriveFileFinderService::DEFAULT_MIN_RERANK_SCORE` = 0.5: every hit ddd-ai's verdict left out).
  A NAME hit is never left out (a low score only orders it lower). A hit whose passage the service did not send
  (`DriveNodeListItem::$passageOmittedReason`, drive server 3.16.1) is never left out either: the rerank judged its
  name only (2.21.1). A hit without a rerank score is never left out:
  no ddd-ai, the rerank off or past its deadline, a page of one hit, a hit beyond the rerank's candidates. The service
  matched it through its stemmer, accent folding and the folder path ("Häuser" finds "Haus", "Muller" finds
  "Müller", a file found by its path has no passage), so a literal word check in the client would drop real hits.
- **The paths of the hits are read together** (2.22.2): every hit kept for the answer needs its path (the card, the
  open link); `CloudDriveAgentDriveFileFinderService::buildFindResultOfPlan()` reads them side by side first
  (`DriveNodesService::prefetchNodeDetails()`, at most `DriveNodesService::MAX_SIDE_BY_SIDE_NODE_READS` at once), and
  the files are then built from the client's read memo: a window of node reads instead of one round trip per hit
  (20 hits at 60 ms: about 0.3 s instead of 1.3 s). `DriveServiceClient::requestJsonSideBySide()` answers a GET of a
  memo route from the read memo and keeps its answer there; with `readMemoEnabled` false the reads stay one by one.
  From 2.24.0 no read at all where the answer carries the breadcrumb of each hit (`folderNames`, drive
  service 3.10+; `DriveSearchService::isFolderNamesInAnswer()` → `DriveNodeListPage::$hasFolderNames`): the path is the
  breadcrumb and the name (`DriveNodeListItem::findPathInSpaceOfSearchHit()`,
  `CloudDriveAgentDriveFileFinderService::findPathsInSpaceOfSearchHits()`), the file is built with it
  (`CloudDriveAgentDriveStoreService::buildAgentDriveFileAtPathInSpace()`, also for the card's open link), and only the
  hits without one are read (an older service; a breadcrumb of `DriveNodeListItem::MAX_TRUSTED_FOLDER_NAMES` folders,
  as deep as the service reads it; stem hits of the name search). `nodeReads` then stays near 0 ms (field: 850–950 ms
  for 20 hits of a continued page). The entries of a folder `listFiles` lists take their path from the folder's in
  the same way (one read of each entry for its open link before).
- **A page only a person's screen shows** (ddd-agents 2.27.1+ `AgentDriveFindRequest::$isReadByPersonOnly`: the file
  search widget's next page of a place, "Search again"; `CloudDriveAgentDriveFileFinderService::isReadByPersonOnly()`)
  gets no model rerank and no joint prefetch: it keeps the service's order, as the drive screen does, and no hit is
  left out as weak (no score). The agent's own pages are reranked as before.
- **Stages** of a mount's search (`plan`, `search` or `prefetch`, `rerank`, `nodeReads` (the reads of the paths the
  answer did not give), `files`; on the first page of
  a group also `jointRerank`, the one rerank of every space's hits, and `retry`, a search sent again after a refusal
  before work) go into
  `DriveNodeListPage::$searchTimings` (`DriveNodeListPage::addSearchTiming()`) and, with ddd-agents 2.27.1+, into `AgentDriveFindResult::$searchTimings`: the
  call's `searchTimings` kept with the stored search name them `search-place<n>-<stage>`.
- **The drive service's own stages** of the search join them from 2.26.0, prefixed `service-`
  (`DriveNodeListPage::SERVICE_SEARCH_TIMING_PREFIX`, `DriveNodeListPage::addServiceSearchTimings()`), read from the
  answer's `searchTimings`, else its `Server-Timing` header (`DriveSearchService::findServiceSearchTimingsOfAnswer()`),
  for a single-space search (`AgentDriveServiceCallsService::readSearchPage()`, `DriveNodesService::buildListPageOfAnswer()`)
  and a grouped one (`CloudDriveAgentDriveGroupedMountSearchLoaderService::splitCrossSpaceAnswerIntoPages()`: the one
  joint search's stages on the first place only). The stored call then names them
  `search-place<n>-service-<stage>`, e.g. `search-place1-service-content-passages`; no ddd-agents change is needed.
  The service's stages (drive server 3.13.0+): `understand`, `spaces`, `run`, `spelling`, `folders`, `placeCounts`,
  `facets`, `total`, and the content run's `content-names`, `content-embed`, `content-index`, `content-translated`,
  `content-accept`, `content-rank`, `content-passages`, `content-further`, `content-sentences`. A service that answers
  none adds nothing. They stand in front of the host's stages of the page (added when the answer is read). Drive server
  3.20.1 makes `content-further` cheap; a long `service-content-further` points to an older drive server.
- **Order:** passage hits, then name hits, then hits found by their facts alone (path, name, description, tags; no
  passage, `DriveNodeListItem::isFactsOnlyHit()`): `CloudDriveAgentDriveFileFinderService::findFoundFileTier()`,
  `CloudDriveAgentDriveFileFinderService::orderFoundFiles()`.
- **Descriptions** of found files are cut to `CloudDriveAgentDriveFileFinderService::MAX_FOUND_DESCRIPTION_CHARACTERS`
  (a picture's caption, or an older AI picture's generation prompt, is never printed whole); a facts-only hit's reads
  `matched by its description: "…"` (`CloudDriveAgentDriveFileFinderService::FACTS_MATCH_TEXT`,
  `CloudDriveAgentDriveFileFinderService::applyFoundDescription()`).
- **`matchedBy`** is passed on as one of the known values, case ignored (`DriveNodeListItem::findKnownMatchedBy()`,
  `DriveNodeListItem::hasPassage()`): a MEANING hit reads `matched by meaning`, a WORDS hit `words found`.
- **Notes** (`CloudDriveAgentDriveFileFinderService::buildSearchNotes()`, `CloudDriveAgentDriveFileFinderService::applySearchNotes()`):
  `N weak hits left out` and, when the service skipped its meaning part,
  `CloudDriveAgentDriveFileFinderService::MEANING_SKIPPED_NOTE`. With hits they end the place's line. Without a hit,
  with ddd-agents 2.25.2+ the notes go into `AgentDriveFindResult::$nothingFoundNote`: the place counts as searched
  and reads "searched, nothing found (N weak hits left out)", never as refused, and its continuation stays on the
  result. With an older ddd-agents the mount ends with a `NotFoundException` "nothing found (…)", which ddd-agents
  names as a refused place; it drops the continuation of a mount that ends so, so when the mount has more results the
  message carries a findFiles continuation of that mount alone: "N weak hits left out; more results: <continuation> (pass it as continuation)"
  (`CloudDriveAgentDriveFileFinderService::MORE_RESULTS_NOTE`, `CloudDriveAgentDriveFileFinderService::buildPagingContinuationOfMount()`,
  encoded like ddd-agents' `AgentDriveFindService::encodeContinuation()`,
  `CloudDriveAgentDriveFileFinderService::AGENT_DRIVE_FIND_SERVICE_CLASS`), so the agent pages on in that place.

## Traps

- A caller with unrestricted rights (the default provider: SUPERADMIN or ADMIN) still sees only the external spaces
  its connections reach.
- The sandbox runner does not mount external drives; the agent reads them through the file tools and writes through
  the connection tools or, where the place's level allows, through the mount (create folder, rename, move, trash,
  `copyFiles`).
- `modifiedByName` stays null until the adapter of ddd-agents delivers it (Google: `lastModifyingUser`).

### Machine captions of pictures (host side)

Pictures without a description are found by what they show: the host captions them with its vision model and the
drive service indexes the caption with the file's facts (a MEANING hit names the matched part in `meaningMatchText`).
From 2.22.0 (drive service 3.17.0) the node read answers the caption of the picture a file shows now as
`aiDescription` (`DriveNodeAiDescription` on `DriveNodeGetResponseDto::$aiDescription` / `DriveNodeDetails::$aiDescription`),
never on lists; the drawer shows it as "Description (AI)" with admin-ui 0.25.0
([web-screen-and-places.md](web-screen-and-places.md)). A new version has no caption until the next run.

> **Privacy: pictures go to the configured vision provider.** Decide per tenant before the first run; start with
> `--dryRun` (lists, sends nothing).

**On by default wherever a vision model resolves.** Every picture without a description is then sent (its TILE, about
960 px) to the provider of the configured vision model (mgamadeus/ddd-ai: `AI.imageCaption.model`, else
`AI.vision.defaultModel`; no model = no captions, the reason is named). Off switches, no release needed: the host
`CloudDrive.settings.captions.enabled` false (`DriveCaptionsService::SETTING_ENABLED`), a tenant at the drive service
`contentIndex.captions.enabled` false in its tenant file.

`DriveCaptionsService::generateCaptions($limit, $isDryRun, $modelName, $inputKind, $driveNodeIds, $sampleSize)` →
`DriveCaptionRun` (`offReason`, `model`, `inputKind`, `entries`: `DriveCaptionRunEntries` of `DriveCaptionRunEntry`
with outcome `DriveCaptionRunEntry::OUTCOME_CAPTIONED` / `OUTCOME_WOULD_CAPTION` / `OUTCOME_FAILED` / `OUTCOME_CHANGED`,
tokens, cost; `countByOutcome()`, `sumCostInUSD()`):

1. K19 `GET /system/captions/candidates` under a SYSTEM context (`DriveCaptionsService::SYSTEM_JOB`) lists the pictures
   (`DriveCaptionCandidatesPage`: `captionsEnabled`, `captionsOffReason`, `candidates` as `DriveCaptionCandidates` of
   `DriveCaptionCandidate`, `nextAfterNodeId`; an existing caption as `DriveCaption`). A tenant switched off answers
   `captionsEnabled` false: the run stops with that reason, no model call.
2. The TILE (or PREVIEW) is read through E3 (`DriveContentStreamsService::readDerivativeContent()`), at most
   `DriveCaptionsService::MAX_PICTURE_BYTES`.
3. ddd-ai's image caption service (its `generateImageCaption()`) answers caption, English keywords, visible text; every
   call is booked in the AI usage logs under `AI.IMAGE.CAPTION.<INPUT KIND>` (model, tokens, cost). The language:
   `captions.languageCode`, else `DriveCaptionsService::findCaptionLanguageCode()` (the host's title language, else
   `DriveCaptionsService::FALLBACK_LANGUAGE_CODE`). With `captions.secondPassWithPreviewWhenTextVisible` a TILE that
   showed text is read once more from the PREVIEW and that caption kept (`DriveCaptionRunEntry::$isSecondPass`).
4. K20 `PUT /system/nodes/{id}/caption` writes it for the blob it was made from; a new version meanwhile answers 409
   `DriveServiceConflictException::REASON_CAPTION_BLOB_CHANGED` (outcome CHANGED, the next run takes the new one), a
   tenant switched off meanwhile `DriveServiceConflictException::REASON_CAPTIONS_OFF`. The model's text is cleaned and
   capped by the service; it is foreign text.

Command `app:clouddrive:captions:generate` (`DriveCaptionsGenerate`): `--limit` (default `captions.limit`, 100),
`--dryRun` (lists, no model call), `--model`, `--input=TILE|PREVIEW`, `--nodes=1,2,3` (these files, captioned ones
again), `--sample=N` (a stable sample: the same N pictures on every run, captioned ones again — for comparing models
and inputs; a re-run replaces the caption), `--output=json` (`DriveCaptionsGenerate::buildJson()`: the whole run as one
JSON object with the FULL caption, model, input kind, second pass, tokens and cost per picture — the table cuts the
caption at `DriveCaptionsGenerate::TABLE_CAPTION_LENGTH`, 120; formats `DriveCaptionsGenerate::OUTPUT_TABLE` /
`DriveCaptionsGenerate::OUTPUT_JSON`), `--concurrency=N` (1 to `DriveCaptionsGenerate::MAX_CONCURRENCY`, 8; default
1: the pictures of the run are listed first, then split over N processes of the same command, each `--nodes=…
--output=json`, split by `DriveCaptionsGenerate::splitNodeIdsIntoGroups()`, read back by
`DriveCaptionsGenerate::addEntriesFromJson()`; a process that fails gives its pictures FAILED with its error output). **A large backfill fills the
CHANGE lane:** every written caption queues its files at the drive service's change priority of the content index
(the lane of fresh uploads and edits), so a backfill of thousands of pictures at a high concurrency makes new uploads
wait for their index; run it off-hours or at concurrency 1–2. **Trigger for new pictures:** run it as a cron every few minutes (a picture
appears in K19 once its TILE is READY); multi-tenant hosts run it per tenant like their other drive commands.

Gated by `CloudDriveModule::AI_IMAGE_CAPTION_SERVICE_CLASS` (ddd-ai 4.5.0+; the drive service 3.9.0+ for K19/K20): without it neither the
service nor the command exists. Settings `CloudDrive.settings.captions` (`DriveCaptionsService::SETTING_INPUT_KIND`,
`SETTING_SECOND_PASS`, `SETTING_LANGUAGE_CODE`, `SETTING_LIMIT`). Seams for hosts and tests (protected):
`findCandidatesPage()`, `readPictureOfCandidate()`, `writeCaption()`, `captionCandidate()`, `captionPictureOfCandidate()`.

### AI usage envelopes of the drive's model calls

A host's `AIModelCallGateService::refuseModelCallWithoutUsageScopeOrEnvelope()` (mgamadeus/ddd-ai) may refuse every
model call without an open usage envelope. Inside an agent turn the turn's envelope is open; the drive's other model
calls open their own through `DriveAIUsageEnvelopesService::runInEnvelopeUnlessOneIsOpen($envelopeScope, $work)`
(ddd-ai's `AIUsageEnvelopesService`: `hasActiveEnvelope()`, else `openEnvelope()` and `closeEnvelope()` in a
`finally`; gated by `CloudDriveModule::AI_USAGE_ENVELOPES_SERVICE_CLASS`). Inside an open envelope no new one is
opened: the call is booked under the open one.

| Model call | Envelope scope (`DriveAIUsageScope`) | Where |
|---|---|---|
| a caption run (not a dry run): one envelope for all pictures of the run | `ENVELOPE.CLOUDDRIVE.CAPTIONS` (`ENVELOPE_CLOUDDRIVE_CAPTIONS`) | `DriveCaptionsService::generateCaptions()` |
| a query translation: the screen's search, the call after the response, a command | `ENVELOPE.CLOUDDRIVE.SEARCH.QUERY_TRANSLATION` (`ENVELOPE_CLOUDDRIVE_SEARCH_QUERY_TRANSLATION`) | `DriveSearchQueryTranslationModelService::translateQueryWithinDeadline()` |
| the rerank of a page of content hits | `ENVELOPE.CLOUDDRIVE.SEARCH.RERANK` (`ENVELOPE_CLOUDDRIVE_SEARCH_RERANK`) | `DriveSearchPassageRerankService::rerankPassageIndicesWithinDeadline()` |

- **Host duty:** list `DriveAIUsageScope::ENVELOPE_SCOPES` in the scope registry the gate or usage log reads. The
  model scope of the translation is `DriveAIUsageScope::CLOUDDRIVE_SEARCH_QUERY_TRANSLATION`
  (`ArgusDriveQueryTranslation::AI_USAGE_SCOPE`); the captions book under ddd-ai's `AI.IMAGE.CAPTION.<INPUT KIND>`, the
  rerank under ddd-ai's `AI.SEARCH.RERANK.RELEVANCE`.
- **Seams:** each of the three callers fetches the helper through its own getter, which a host or a test replaces:
  `DriveCaptionsService::getDriveAIUsageEnvelopesService()`,
  `DriveSearchQueryTranslationModelService::getDriveAIUsageEnvelopesService()`,
  `DriveSearchPassageRerankService::getDriveAIUsageEnvelopesService()`; the helper's own
  `DriveAIUsageEnvelopesService::getAIUsageEnvelopesService()` answers ddd-ai's service.
- **Billed account:** none (null): tenant-wide infrastructure. A host that bills an account overrides
  `findBilledAccountIdOfEnvelope()`; the initiator is CLI in a console process, else SYSTEM (overridable).
- **A refusal is not a failed translation.** A throw of ddd-ai's gate
  (`DriveSearchQueryTranslationService::MODEL_CALL_REFUSAL_EXCEPTION_CLASSES`: no envelope or scope, an ineligible
  billed scope, the budget) is not cached as `CACHED_FAILURE`; the search runs untranslated and the next one asks
  again (the refusal costs no model call). A host whose gate throws its own exceptions extends
  `isModelCallRefusal()`.
