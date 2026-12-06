# Knowledge check 0.13.0

Version: 0.13.0
Since: v0.12.5

## Changelog entries

- **Host steps** (Composer floor `mgamadeus/ddd` `^3.58.0`, clouddrive-server 0.4.0 for the new fields; `canEmptyTrash` in the provider; the named-mount hook; `resolveDrivePath()` overrides take the third parameter; the signal-source registration; browser upload origin; `maxImportSourcePixels`) — CHANGELOG "Host steps"; README "Install" (Core 3.58.0, server 0.4.0), "Call contexts", "Hooks of the host", "Agent part"; SKILL.md host duties 1, 3, 8; references/agent-part.md "Named mounts"; `web/README.md` (signal sources, Prefix per scope)
- **Added: a space the agent names opens through a host hook** (`findNamedMountOfCall()`, hook `findNamedDriveSpaceMountOfCall()`, `buildSpaceMountOfCall()`; ddd-agents 0.22.0) — README "Hooks of the host" and "Agent part" › Named mounts; SKILL.md map row "Agent part", description trigger "the agent names a space it has not mounted"; references/agent-part.md "Named mounts"
- **Changed: a browser upload is always UPLOAD** (`CloudDriveControllerTrait::findOriginOfPersonUpload()`) — README "Routes" › Uploads and "Hooks of the host"; SKILL.md map row "Lists"
- **Added: file origins on list items, and an `origin` filter** (`DriveNodeListItem::$origin` / `$currentVersionOrigin`, `DriveTrashEntry` the same, `DriveNodeListQuery::$origins` / `ORIGINS`; web `DriveNodeOrigin`, `DriveListFilters.origins`) — README "Routes" (lists, trash over every space); SKILL.md description, map rows "Lists" and "trash over every space"; references/web-exports.md "Scoped api, request builders, cards source, payload types"
- **Added: emptying the trash without MANAGE** (`DriveScopeGrant::$canEmptyTrash`, `RIGHT_EMPTY_TRASH`, `grantsEmptyTrash()`, `DriveSpaceListItem::canEmptyTrash()`; web `canEmptyTrash`) — README "Call contexts", "Routes" (trash, version trash, bulk); SKILL.md host duty 3, rule "Rights are the service's", troubleshooting "a writer may not empty the trash"; references/web-screen-and-places.md (purge and "Empty trash"); references/web-exports.md
- **Fixed: a saved browser download is written with the origin AGENT** — references/browser-file-sink.md
- **Added (web): `CLOUD_DRIVE_SIGNAL_SOURCES_THAT_OWE_NO_WORK`** — `web/README.md` (canvas section); references/agent-part.md; references/web-exports.md; SKILL.md host duty 8
- **Added: `DriveFileCard::$parentNodeId` and `$aiImageKind`** (from clouddrive-server 0.4.0) — README "Install" (server 0.4.0); references/web-exports.md (`DriveFileCard.parentNodeId`, `DriveAIImageKind`)
- **Changed: the external-item refusal names only the write tools the FILES level allows** (`findFilesLevelOfMount()`, `findFilesLevelOfSpace()`, `buildExternalItemRefusal()` third argument) — README "Agent part" › Connected drives in a shared conversation; references/agent-part.md
- **Fixed (web): `DriveExternalUnavailableReason` names `ACCESS_DENIED_AT_PROVIDER` and `PROVIDER_UNAVAILABLE`** — references/web-exports.md; references/web-screen-and-places.md (failed reads); README "External drives" (codes)
- **Added (web): `createCloudDriveApi({ baseApi, apiPrefixOf, externalApiPrefixOf?, audience? })`, `forScope(scope)`** (types `CreateScopedCloudDriveApiOptions`, `ScopedCloudDriveApi`) — `web/README.md` entries table and "Prefix per scope"; SKILL.md host duty 8; references/web-exports.md
- **Added (web): the cards source takes `buildCardOpenLink`, `texts`, `translate`** (types `CloudDriveCardTexts`, `CloudDriveCardTranslate`) — `web/README.md` entries table and "DriveFiles cards in the agent chat"; references/web-exports.md
- **Added (web): entry `./pure`** (`buildCloudDriveRequests`, types `CloudDriveRequest`, `CloudDriveRequests`, the upload sender) — `web/README.md` entries table and "Without React (`./pure`)"; references/web-exports.md
- **Added: omission notes for "Only for me" connections** (`findOwnConnectionsLeftOutOfConversation()`, `addOmissionNotesOfOwnConnections()`; ddd-agents 0.21.6) — README "Agent part"; references/agent-part.md
- **Added: picture facts on the drive** (`DriveNode` / `DriveBlob` `imageWidth`, `imageHeight`, `aiImageKind`; `DriveNodeListItem::$aiImageKind`; the file source `drive` hands them to Core; `isNewestVersionShown()`) — README "Files of other sources" › Picture facts; SKILL.md description, "The file source `drive` and imports", troubleshooting row
- **Changed: an import that removes a picture's metadata caps its pixels** (`getMaxImportSourcePixels()`, `CloudDrive.settings.maxImportSourcePixels`) — README "Install" 3 and imports; SKILL.md "The file source `drive` and imports"; `config/app/CloudDrive/settings.php`
- **Changed: needs `mgamadeus/ddd` `^3.58.0`** — README "Install"; SKILL.md host duty 1

## New symbols

| Symbol | Where its knowledge lives |
|---|---|
| `findNamedMountOfCall()`, `findNamedDriveSpaceMountOfCall()`, `buildSpaceMountOfCall()` | README "Hooks of the host", "Agent part"; references/agent-part.md |
| `findOriginOfPersonUpload()` | README "Routes", "Hooks of the host"; SKILL.md map row "Lists" |
| `DriveScopeGrant::RIGHT_EMPTY_TRASH`, `$canEmptyTrash`, `grantsEmptyTrash()`, `DriveSpaceListItem::canEmptyTrash()` | README "Call contexts"; SKILL.md host duty 3 |
| `DriveNodeListQuery::ORIGINS`, `$origins` | README "Routes"; SKILL.md map row "Lists" |
| `findFilesLevelOfMount()`, `findFilesLevelOfSpace()`, `findOwnConnectionsLeftOutOfConversation()` | README "Agent part"; references/agent-part.md |
| `isNewestVersionShown()`, `getMaxImportSourcePixels()` | README "Files of other sources"; SKILL.md |
| `CLOUD_DRIVE_SIGNAL_SOURCES_THAT_OWE_NO_WORK` | `web/README.md`; references/agent-part.md, references/web-exports.md |
| `CreateScopedCloudDriveApiOptions`, `ScopedCloudDriveApi` | `web/README.md` "Prefix per scope"; references/web-exports.md |
| `CloudDriveCardTexts`, `CloudDriveCardTranslate` | `web/README.md` "DriveFiles cards in the agent chat"; references/web-exports.md |
| `CloudDriveRequest`, `CloudDriveRequests` | `web/README.md` "Without React (`./pure`)"; references/web-exports.md |
| `DriveNodeOrigin`, `DriveAIImageKind` | references/web-exports.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-specialist` — description gains "picture facts", "npm screen (prefix per scope)" and the trigger "the agent names a space it has not mounted"; two capability items merged and one duplicate trigger dropped to stay within the limit (1006 characters); host duty 1 names Core 3.58.0, host duty 8 the scoped api, the cards options, the signal sources and `./pure`; map row "Agent part" names the named-mount hook and the omission notes; troubleshooting rows name clouddrive-server 0.4.0
- References and READMEs updated: references/web-exports.md gains "Scoped api, request builders, cards source, payload types" (the five undocumented types, `DriveNodeOrigin`, `DriveAIImageKind`, the reason codes); references/agent-part.md "Named mounts" names ddd-agents 0.22.0 and the `resolveDrivePath()` override; `web/README.md` names the types of the scoped api, the cards source and `./pure`; README "Install" (Core 3.58.0, server 0.4.0 features), "Routes" (upload origin), "Hooks of the host" (`findOriginOfPersonUpload()`, `findNamedDriveSpaceMountOfCall()`), "Agent part" (named mounts, omission notes, refusal by FILES level); CHANGELOG "Host steps"
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): "clouddrive-server after 0.3.2" / "the release after 0.3.2" in CHANGELOG (four), README (`canEmptyTrash`) and SKILL.md (two troubleshooting rows) now say 0.4.0; SKILL.md host duty 1 named Core 3.53.0 and README "Install" 3.54.0 while `composer.json` requires `^3.58.0` — raised. No symbol renamed or removed
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "Our drive routes live under `/api/cloudDrive/locations/{locationId}` — how do we use one RTK api for every location?" picks `ddd-module-clouddrive-specialist` (`web/README.md` › Prefix per scope)
  - "The agent writes to `drivespaces/club-42/` and is told the space is not mounted — how does the host open it?" picks `ddd-module-clouddrive-specialist` (references/agent-part.md › Named mounts)
  - "Team members with write access should empty the trash without being managers" picks `ddd-module-clouddrive-specialist` (README "Call contexts", `canEmptyTrash`)

## Open points

- Docblocks in `src/` name the server version as "before 0.13" (the client's version); the server that sends the fields is 0.4.0. Wording only, no behaviour.
- The origin filter is not offered by the npm screen's filter bar yet; `DriveListFilters.origins` is sent by `children` and `search` only.
