# Knowledge check 2.20.1

Version: 2.20.1
Since: v2.20.0

## Changelog entries

- **feat: `findFiles` over many spaces of ours sends ONE request.** With ddd-agents 2.25.2+ (port `AgentDriveGroupedMountSearchLoader`) the new `CloudDriveAgentDriveGroupedMountSearchLoaderService` sends the first page of every space as one search across the spaces (`GET /search` with `spaceIds`) instead of one search per space (36 spaces: one request instead of 36) and splits the answer into the spaces' pages, so each place keeps its hits. An older ddd-agents keeps the per-space requests. — ddd-module-clouddrive-specialist › references/agent-part.md › "One request for many spaces"; references/external-drives-and-search.md › "One search over every space" (points there); SKILL.md routing row "Agent part"
- **fix: a space with only weak hits is searched, not refused.** With ddd-agents 2.25.2+ the finder answers `AgentDriveFindResult::$nothingFoundNote` ("searched, nothing found (1 weak hit left out)") instead of throwing. — ddd-module-clouddrive-specialist › references/agent-part.md › "One request for many spaces"; references/external-drives-and-search.md › "Notes" (2.25.2+ vs older ddd-agents); SKILL.md troubleshooting row "nothing found (N weak hits left out)"
- **fix: a connected drive's search ends at the deadline of `findFiles`.** Mirroring the hits (provider reads of their folders) stops at the search's deadline; the place is named as partial and goes on at the first hit not mirrored (`ExternalDriveAgentStoreService::isFindDeadlinePassed()`, ddd-agents' `AgentConnectionDriveItems::$continuationTokensBeforeItems`). — ddd-module-clouddrive-specialist › references/agent-part.md › "One request for many spaces" (mirroring stops at the deadline, `isFindDeadlinePassed()`); "Connected drives" in `findFiles`
- **feat: connected mounts name their provider and connection** (`AgentDriveMount::$connectionProvider`, `$connectionProviderName`, `$connectionTitle`; `ExternalDriveAgentStoreService::buildDriveNameOfProvider()`), so `sources: ["google"]` reaches every mounted Google Drive root and the model's mount lines say which connection a root belongs to. Host notes: nothing to do; the new behaviour needs ddd-agents 2.25.2. — ddd-module-clouddrive-specialist › references/agent-part.md › "One request for many spaces" (provider and connection of connected mounts, `buildDriveNameOfProvider()`); SKILL.md routing row "Agent part"

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `CloudDriveAgentDriveGroupedMountSearchLoaderService` | src/Domain/CloudDrive/Services/AI/MountSearches/Grouped/CloudDriveAgentDriveGroupedMountSearchLoaderService.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `CloudDriveAgentDriveMountSearchLoaderService::AGENT_DRIVE_GROUPED_MOUNT_SEARCH_LOADER_CLASS` | src/Domain/CloudDrive/Services/AI/MountSearches/CloudDriveAgentDriveMountSearchLoaderService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `CloudDriveModule::AGENT_DRIVE_GROUPED_MOUNT_SEARCH_LOADER_CLASS` | src/Modules/CloudDrive/CloudDriveModule.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `ExternalDriveAgentStoreService::buildDriveNameOfProvider()` | src/Domain/CloudDrive/Services/AI/External/ExternalDriveAgentStoreService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `ExternalDriveAgentStoreService::isFindDeadlinePassed()` | src/Domain/CloudDrive/Services/AI/External/ExternalDriveAgentStoreService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |

## Knowledge pass (a fresh session, not the one that built the change)

Checked by a session that did not build the change, over `git diff v2.20.0..HEAD` (691f90c, 62f050d), `## Unreleased`,
the skill `ddd-module-clouddrive-specialist` (SKILL.md, references/agent-part.md, references/external-drives-and-search.md)
and README.md, against `CloudDriveAgentDriveGroupedMountSearchLoaderService`, `CloudDriveAgentDriveMountSearchLoaderService`,
`CloudDriveAgentDriveFileFinderService::applySearchNotes()`, `ExternalDriveAgentStoreService` and ddd-agents 2.25.2
(`AgentDriveGroupedMountSearchLoader`, `AgentDriveFindResult::$nothingFoundNote`, `AgentDriveMount` connection fields,
`AgentConnectionDriveItems::$continuationTokensBeforeItems`).

- **Version:** 2.20.1 (patch: a new optional service beside ddd-agents 2.25.2+, new members; nothing removed or
  renamed). No breaking change; with an older ddd-agents the per-space requests and the refusal of a place with only
  weak hits stay as before (`property_exists()` / class checks).
- Skills new or updated, their `description` triggers: no new skill, no description change (it already names file
  search and the agent part). Added in this pass: the routing row "Agent part" of SKILL.md names the grouped request,
  the provider and connection of connected mounts (`sources: ["google"]`) and the deadline of a connected drive's
  search; the troubleshooting row of "nothing found (N weak hits left out)" says that with ddd-agents 2.25.2+ the place
  reads "searched, nothing found (…)".
- References and READMEs updated with the change: agent-part.md ("One request for many spaces"). In this pass:
  external-drives-and-search.md › "One search over every space" points to the grouped request for ddd-agents 2.25.2+.
- Stale knowledge removed: external-drives-and-search.md › "Notes" described a place without a hit only as a
  `NotFoundException` whose continuation ddd-agents drops (a refused place); it now gives the 2.25.2+ behaviour first
  (`AgentDriveFindResult::$nothingFoundNote`, searched, continuation kept on the result) and the old path for an older
  ddd-agents. README.md ("side by side and reranked once per call") still holds.
- Standards: no token, signed link, secret, setting or env variable; the grouped request reuses the client's prepared
  request (credential, call context, client certificate). The new process state of the grouped loader
  (`$groupedPlansByMountKey`) is classified in `config/process-state-classification.php`.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "findFiles over our 36 spaces sends 36 search requests to the drive server; can it be one?" →
    `ddd-module-clouddrive-specialist` (agent-part.md › One request for many spaces,
    `CloudDriveAgentDriveGroupedMountSearchLoaderService`).
  - "A space with only weak hits shows as refused in findFiles" → same skill (SKILL.md troubleshooting row;
    external-drives-and-search.md › Notes, `applySearchNotes()`).
  - "A Google Drive search in findFiles overruns its deadline while mirroring the hits" → same skill (agent-part.md,
    `ExternalDriveAgentStoreService::isFindDeadlinePassed()`).
- Review findings: none beyond the stale note fixed above.
- Gates (versions bumped to 2.20.1 for the run, then restored): `ddd-knowledge-check release` OK (5 new symbols,
  5 named, 0 left out, 0 not named; 1490 symbols and 25 links, 0 findings; no `consistencyExceptions` entry needed);
  `ddd-server-messages build --check` 94 messages, 0 problems.
