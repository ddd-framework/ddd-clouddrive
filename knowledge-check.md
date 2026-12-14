# Knowledge check 2.20.0

Version: 2.20.0
Since: v2.19.0

## Changelog entries

- **feat: the search of a mount of ours goes out through Argus beside the other places** when ddd-agents' `findFiles` searches several places (ddd-agents with the port `AgentDriveMountSearchLoader`): `CloudDriveAgentDriveMountSearchLoaderService` prepares the C3 call (`DriveServiceClient::prepareJsonRequest()`, `DrivePreparedRequest`: credential, a fresh call context, extra headers, timeout, client certificate) and reads the answer back (`buildJsonResponseOfAttemptAnswer()`); the pages of a first search by words over every mount are ranked together once, a failed answer is searched again the client's way. The finder is split into a plan and a result (`CloudDriveAgentDriveFileFinderService::buildSearchPlan()`, `DriveMountSearchPlan`, `buildFindResultOfPlan()`). — `ddd-module-clouddrive-specialist` › references/agent-part.md › "Side by side through Argus" (loader, prepared request, plan / page / result, joint ranking, retry the client's way); `CloudDriveModule::AGENT_DRIVE_MOUNT_SEARCH_LOADER_CLASS`
- **feat: `findFiles` filters by created window, uploader and origin** (`createdSince`/`createdUntil` → `createdFrom`/ `createdTo`, `uploadedBy` `me` = the acting account's `account:<id>`, `origins` → `origin`) and searches names only with `inContent` false. — `ddd-module-clouddrive-specialist` › references/agent-part.md › "Side by side through Argus" (filter mapping, `ACCOUNT_PRINCIPAL_KEY_PREFIX`, `inContent` false); i18n/server-messages.json (the refusal of `uploadedBy` `me` without an account, with hint)
- **fix: `kinds` applies on a connected drive with our file families** (`ExternalDriveAgentStoreService::matchesKindsOfItem()`): `TEXT` no longer answers SVG pictures (family VECTOR) of a Google Drive; a native Google Doc counts as a DOCUMENT. A connected drive names `uploadedBy` and `origins` as not applied, passes the created window to the provider, marks its mounts `isConnectedDrive` and stops its walk at the deadline of a search over several places (the answer names the place as not searched completely). — `ddd-module-clouddrive-specialist` › references/agent-part.md › "Connected drives" in `findFiles` (`matchesKindsOfItem()`, `findRequestedOwnDriveOnlyFilters()`, `isConnectedDrive`, deadline)
- **feat: the cross-space `GET /search` takes `createdFrom`, `createdTo`, `uploadedBy`, `createdByMe` and `origin`** (passed to the drive server; one with the created window, uploader and origin in its cross-space and content search applies them). — `ddd-module-clouddrive-specialist` › references/external-drives-and-search.md › one search over our spaces (the filters of `DriveCrossSpaceSearchGetRequestDto`, older servers)
- **feat(web): the drive screen's file search filters by source, space, uploader, created range and origin.** With an admin-ui that has `FileSearchOptions.filters` (0.23.0 or later; an older one ignores them) the screen turns them on: own drive, each connected drive or all; one, several or every space; "Uploaded by" (the space's uploaders) and "Me"; created; origin. Only the chosen sources are asked (side by side; one source is one request); a connected drive gets only the created window and the line above the list names what a source did not apply (`createCloudDriveUploadersHook()`, `driveFileSearchFilterArgsOf()`, `driveCrossSpaceIdsOf()`, `driveFileSearchUnappliedFiltersOf()`, `EXTERNAL_DRIVE_UNSUPPORTED_FILTERS`). New i18n key `Own drive`. — web/README.md › the filters of the file search (`createCloudDriveUploadersHook()`, `driveFileSearchFilterArgsOf()`, `driveCrossSpaceIdsOf()`, `driveFileSearchUnappliedFiltersOf()`, `EXTERNAL_DRIVE_UNSUPPORTED_FILTERS`); web/i18n-keys.json + web/i18n/hints.json (`Own drive`)
- Host notes: no new setting here; the agent's settings are in ddd-agents (`AI.drives.findFiles.defaultSources`, `AI.drives.findFiles.mountDeadlineSeconds`). A content hit's line now comes with the line of the found word (ddd-agents reads `matchedLine` and the passage's marks, which this client already passes on). — host note only; the settings are taught by ddd-agents (tools reference agent-files-and-connected-drives.md, config-map.md)
- Host notes: the full filter set needs the drive server ≥ 3.16.0 (created window, uploader and origin in its cross-space and content search; an older one names them in `unsupportedFilters` or ignores them), ddd-agents ≥ 2.25.0 (the side-by-side `findFiles` with `sources`, `spaces` and the filters; with an older one the drive is searched in process as before) and `@mgamadeus/ddd-admin-ui` ≥ 0.23.0 (the screen's filter buttons; an older one shows none). — host note only (versions of the peers); web/README.md names admin-ui 0.23.0

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `CloudDriveAgentDriveFileFinderService::ACCOUNT_PRINCIPAL_KEY_PREFIX` | src/Domain/CloudDrive/Services/AI/CloudDriveAgentDriveFileFinderService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `CloudDriveAgentDriveFileFinderService::acceptJointlyRankedPages()` | src/Domain/CloudDrive/Services/AI/CloudDriveAgentDriveFileFinderService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `CloudDriveAgentDriveFileFinderService::acceptReceivedPages()` | src/Domain/CloudDrive/Services/AI/CloudDriveAgentDriveFileFinderService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `CloudDriveAgentDriveFileFinderService::buildFindResultOfPlan()` | src/Domain/CloudDrive/Services/AI/CloudDriveAgentDriveFileFinderService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `CloudDriveAgentDriveFileFinderService::buildPlaceLineOfMount()` | src/Domain/CloudDrive/Services/AI/CloudDriveAgentDriveFileFinderService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `CloudDriveAgentDriveFileFinderService::buildSearchPlan()` | src/Domain/CloudDrive/Services/AI/CloudDriveAgentDriveFileFinderService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `CloudDriveAgentDriveMountSearchLoaderService` | src/Domain/CloudDrive/Services/AI/MountSearches/CloudDriveAgentDriveMountSearchLoaderService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `CloudDriveModule::AGENT_DRIVE_MOUNT_SEARCH_LOADER_CLASS` | src/Modules/CloudDrive/CloudDriveModule.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `DriveCrossSpaceSearchGetRequestDto::$createdByMe` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveCrossSpaceSearchGetRequestDto.php | left out: *RequestDto |
| `DriveCrossSpaceSearchGetRequestDto::$createdFrom` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveCrossSpaceSearchGetRequestDto.php | left out: *RequestDto |
| `DriveCrossSpaceSearchGetRequestDto::$createdTo` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveCrossSpaceSearchGetRequestDto.php | left out: *RequestDto |
| `DriveCrossSpaceSearchGetRequestDto::$origin` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveCrossSpaceSearchGetRequestDto.php | left out: *RequestDto |
| `DriveCrossSpaceSearchGetRequestDto::$uploadedBy` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveCrossSpaceSearchGetRequestDto.php | left out: *RequestDto |
| `DriveMountSearchPlan` | src/Domain/CloudDrive/Entities/AI/Search/DriveMountSearchPlan.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `DrivePreparedRequest` | src/Domain/CloudDrive/Entities/Remote/DrivePreparedRequest.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `DriveServiceClient::buildJsonResponseOfAttemptAnswer()` | src/Domain/CloudDrive/Services/Remote/DriveServiceClient.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `DriveServiceClient::prepareJsonRequest()` | src/Domain/CloudDrive/Services/Remote/DriveServiceClient.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `ExternalDriveAgentStoreService::findRequestedOwnDriveOnlyFilters()` | src/Domain/CloudDrive/Services/AI/External/ExternalDriveAgentStoreService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `ExternalDriveAgentStoreService::matchesKindsOfItem()` | src/Domain/CloudDrive/Services/AI/External/ExternalDriveAgentStoreService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |

## Knowledge pass (a fresh session, not the one that built the change)

Checked by a session that did not build the change, over `git diff v2.19.0..HEAD` (9c5b038, 06fe12c), `## Unreleased`,
the skill `ddd-module-clouddrive-specialist` (references/agent-part.md, references/external-drives-and-search.md) and
web/README.md, against `CloudDriveAgentDriveMountSearchLoaderService`, `CloudDriveAgentDriveFileFinderService`,
`ExternalDriveAgentStoreService`, `DriveServiceClient`, `DriveCrossSpaceSearchGetRequestDto`, the web search hook
(`useCloudDriveFileSearch.ts`, `cloudDriveFileSearch.ts`) and ddd-agents 2.25.0 (`AgentDriveMountSearchLoader`).

- **Version:** 2.20.0 (minor: a new optional service beside ddd-agents with the port, new optional query parameters,
  web filters that need the host's admin-ui to offer them). No breaking change; without the port, an older drive server
  or an older admin-ui everything works as before.
- Skills new or updated, their `description` triggers: no new skill. The skill's description already names file search
  and the agent part; its body routes the agent part and `findFiles` to agent-part.md and the cross-space search to
  external-drives-and-search.md.
- References and READMEs updated with the change: agent-part.md ("Side by side through Argus", "Connected drives" in
  `findFiles`); external-drives-and-search.md (filters of the cross-space search, `spaceIds` narrows, never widens);
  web/README.md (the screen's search filters). In this pass: the CHANGELOG and web/README.md name admin-ui 0.23.0
  instead of "the release after 0.22.1", and a host note names the versions the full filter set needs (drive server
  ≥ 3.16.0, ddd-agents ≥ 2.25.0, admin-ui ≥ 0.23.0).
- Stale knowledge removed: none found; "the release after 0.22.1" replaced (above).
- Standards: no token, signed link, secret or own HMAC format; the prepared request reuses the client's credential,
  call context and client certificate (`DriveServiceClient::prepareJsonRequest()`), no second way to authenticate. The
  new process state of the finder and the loader is classified in `config/process-state-classification.php`.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "findFiles over our drive and a Google Drive waits for the Google walk before our hits come" →
    `ddd-module-clouddrive-specialist` (agent-part.md › Side by side through Argus; ddd-agents
    `AI.drives.findFiles.mountDeadlineSeconds`).
  - "The agent's `kinds: TEXT` search on Google Drive returns SVG files" → same skill (agent-part.md › Connected drives,
    `matchesKindsOfItem()`).
  - "How do I get the source and uploader filters on the drive screen's search?" → same skill (web/README.md, admin-ui
    0.23.0, drive server 3.16.0).
- Review findings: none blocking. The consistency check flagged `AgentDriveMountSearchLoader` (named in agent-part.md)
  as declared by no code: it is the port of ddd-agents 2.25.0 and the dev dependency installs an older ddd-agents; this
  pass adds it to `consistencyExceptions` in `knowledge-check.json`, beside the other ddd-agents ports. The web peer range of `@mgamadeus/ddd-admin-ui` (`>=0.22.0 <1`) stays as it is in
  this pass; an older admin-ui ignores the filters.
- Gates (versions bumped to 2.20.0 for the run, then restored): `ddd-knowledge-check release` OK; `ddd-server-messages
  build --check` 0 problems; web `typecheck` OK, `test` 351 pass, 0 fail.
