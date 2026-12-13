# The agent's file sink (files the agent's tools make, into the own drive)

`CloudDriveAgentFileSinkService` implements `AgentFileSink` of mgamadeus/ddd-agents (registered only while that
interface exists, `CloudDriveModule::AGENT_FILE_SINK_CLASS`, namespace gate `DDD\Domain\CloudDrive\Services\AI\FileSink\`;
the first sink of the tag `ai.agent_file_sink` wins, a host overrides this class at the same path). Its first user is
ddd-agents' image tools (`Agent.ImageGeneration`); the tools, their settings and the folder name
(`AI.agentImageGeneration.folderName`) are documented in that package's skill. This file is the drive side.

## Where files land

The own drive of the call's agent space (`AgentFileSinkContext::$agentSpaceId`, found or created by the mount
resolver), an eval case's scratch drive in an eval (`AgentFileSinkContext::$workspaceKey`). A context without either is
refused before any drive call. The folder is the one the file names: VISIBLE and permanent (no hidden segment, no
`.`/`..`, no empty segment: `isSafeFolder()`, `FOLDER_SEGMENT_PATTERN`; created when missing), never `.agent/`. The
name is made safe (`buildSafeFileName()`, `FILE_NAME_PATTERN`) and free in the folder (`name (2).png`): an existing file
is never overwritten.

## Who writes

USER as the operator of the context (`AgentFileSinkContext::$accountId`, the context the host's provider builds for
that account); an operator that does not resolve is refused (`buildOperatorContext()`, `ForbiddenException`): the sink
never writes as nobody. Only an eval case's scratch drive runs SYSTEM `system:agent-file-sink`
(`CloudDriveAgentFileSinkService::SYSTEM_JOB`).

## The sandbox sees it in the same turn

A written file (stored or still in its scan, after the scan wait) marks the working copy of the context's workspace
(`AgentFileSinkContext::$workspaceKey`, else the space's newest) for a pull
(`CloudDriveAgentFileSinkService::requestPullOfWorkingCopy()`, `DriveWorkingCopiesService::requestPull()`): the shell's
next call of the same turn pulls it, also into a folder the sink created. Without the mark only the next turn pulled
(a single `generateImages` with `folder` whose pictures a build script of the same turn referred to failed with
"missing picture"). A failed mark is logged, never fails the store.

## Write slots

Waves of tool runs (ddd-agents' `AI.concurrency.maxConcurrentToolRuns`, 12 per conversation tree, beside 5 model
sub-agents; many trees and operators on a host with dozens of turn workers) storing at once would hold most of the
drive service's slots. A store therefore takes one of the host's
`CloudDrive.settings.agentFileSink.maxConcurrentWrites` write slots first (default
`CloudDriveAgentFileSinkService::DEFAULT_MAX_CONCURRENT_WRITES`, 4; 0 = no limit): cache locks
`CloudDriveAgentFileSinkService::WRITE_SLOT_LOCK_KEY_PREFIX<index>` across the host's processes (Redis, else APCu),
living `CloudDriveAgentFileSinkService::WRITE_SLOT_LOCK_SECONDS` (`CloudDriveAgentFileSinkService::acquireWriteSlot()`,
`CloudDriveAgentFileSinkService::releaseWriteSlot()`, `DriveAgentFileSinkWriteSlot`; the settings as read:
`CloudDriveAgentFileSinkService::getMaxConcurrentWrites()`, `CloudDriveAgentFileSinkService::getWriteSlotWaitMilliseconds()`;
a look for a free slot after a growing pause, `CloudDriveAgentFileSinkService::WRITE_SLOT_POLL_MILLISECONDS` more per
look up to `CloudDriveAgentFileSinkService::MAX_WRITE_SLOT_POLL_MILLISECONDS`, with jitter: a long queue asks the
cache less often). The slot covers only the write's short calls (reserve, bytes, complete WITHOUT a scan wait, tags);
the scan is waited for afterwards, outside the slot, by reads of the blob state: the first after
`CloudDriveAgentFileSinkService::FIRST_SCAN_POLL_MILLISECONDS` (100 ms), each pause twice the one before up to
`CloudDriveAgentFileSinkService::SCAN_POLL_MILLISECONDS` (100, 200, 400, 800, 1000, 1000 … ms), up to the file's
`scanWaitSeconds`, a busy read tried again, the written node read without a path lookup (`waitForScanOfStoredFile()`). So a slot turns over in one to three seconds: 4 slots carry about two stores a second,
a wave of 34 writers waits a few seconds, and the default wait of 60 s covers a queue of over a hundred stores — within
the image tools' time limit (200 s for the provider call, the write and the scan). It
waits up to `agentFileSink.writeSlotWaitSeconds` (`CloudDriveAgentFileSinkService::DEFAULT_WRITE_SLOT_WAIT_SECONDS`, 60) for one, then writes without a slot (warning); without a cache
that holds locks there is no limit. Keep it well below the service's background slots (14 per pod − 3 kept for
interactive reads): the agent's shell needs slots too. A store that still meets a busy drive waits inside the client
(`service.transientRefusalWaitSeconds`); when that runs out the tool gets the refusal with its retry hint.

## The write

Reserve, one PUT of the bytes (unless the space holds them released already), complete with origin AGENT, the file's
untrusted flag (false for what the platform's own model call made) and the scan waited for inside the complete up to
the file's `scanWaitSeconds` (`writeFile()`, with the whole answer `CloudDriveAgentFileSinkService::writeFileWithAnswer()`); a failed send gives the
upload up. Then the description and the tags are set. The version comment is the file's provenance (an AI picture's
operation, model and whole prompt), up to `CloudDriveAgentFileSinkService::MAX_COMMENT_CHARACTERS` (2000): the drive
keeps it with the version and its search does not read it, while the description (what the picture shows) and the tags
are searched. The answer's state comes from the list item the metadata answer (else the complete answer) carries
(`DriveNodeWriteAnswer::$item`, `DriveNodesService::updateMetadataWithWriteAnswer()`,
`CloudDriveAgentFileSinkService::buildBlobOfWriteAnswer()`), from the blob of the newest version only when that item
cannot tell (blocked or failed: the reason; an older service without the item; `findLatestBlobOfNode()`), then
`buildStateOfBlob()`: released = stored, pending = in its scan, blocked by malware = quarantined, blocked or failed =
refused.

Calls per file: a wave of pictures goes into one folder, so the process keeps the folder's node id
(`CloudDriveAgentFileSinkService::findFreeNameInFolder()` with a folder node of only its id,
`CloudDriveAgentFileSinkService::buildFolderNodeOfId()`; kept by `CloudDriveAgentFileSinkService::buildFolderKey()`,
read by `CloudDriveAgentFileSinkService::findMemoizedFolderNodeId()`, `CloudDriveAgentFileSinkService::FOLDER_MEMO_SECONDS`; learnt from the lookup or from the first
written file's parent; a kept folder gone meanwhile is looked up again, a lost name forgets it) and whether the workspace
key has an eval scratch drive (`CloudDriveAgentFileSinkService::SCRATCH_SPACE_MEMO_SECONDS`); both are emptied on a scope switch and per job
(`CloudDriveAgentFileSinkService::forgetProcessMemos()`, `kernel.reset`). The first file of a folder costs eight calls, every further one seven:
free name, reserve, bytes, complete, tags, find the working copy, pull mark (before: ten). The write hands the written
node to the scan wait (`DriveAgentFileSinkWrite`). The service offers no
single call for reserve, bytes and complete, and its complete takes no tags; a combined upload route that also sets
the description and tags and answers the state would leave four. A file the drive
refuses (type policy, quota, largest file, a conflict) is a refused answer; a drive that fails throws.

The AI mark is the bytes' own: XMP the ingest reads into `DriveNode::$aiImageKind`. Not yet supported: reading a C2PA
manifest at ingest — a picture that carries one (OpenAI's) keeps it, its `aiImageKind` stays null, its tags
(`ai-image`, `ai-generated` / `ai-edited`) and its version comment (the provenance) mark it; the description holds only what the picture shows. The writes are not recorded as the conversation's
file changes (the port carries no provenance or mount).
