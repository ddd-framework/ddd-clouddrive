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

## Write slots

A wave of tool runs (ddd-agents' `AI.concurrency.maxConcurrentToolRuns`, 12) storing at once would hold most of the
drive service's slots: the complete waits for the scan inside the call. A store therefore takes one of the host's
`CloudDrive.settings.agentFileSink.maxConcurrentWrites` write slots first (default
`CloudDriveAgentFileSinkService::DEFAULT_MAX_CONCURRENT_WRITES`, 4; 0 = no limit): cache locks
`CloudDriveAgentFileSinkService::WRITE_SLOT_LOCK_KEY_PREFIX<index>` across the host's processes (Redis, else APCu),
living the scan wait plus two minutes (`CloudDriveAgentFileSinkService::acquireWriteSlot()`,
`CloudDriveAgentFileSinkService::releaseWriteSlot()`, `DriveAgentFileSinkWriteSlot`; the settings as read:
`CloudDriveAgentFileSinkService::getMaxConcurrentWrites()`, `CloudDriveAgentFileSinkService::getWriteSlotWaitMilliseconds()`;
a look for a free slot every `CloudDriveAgentFileSinkService::WRITE_SLOT_POLL_MILLISECONDS` with jitter). It
waits up to `agentFileSink.writeSlotWaitSeconds` (`CloudDriveAgentFileSinkService::DEFAULT_WRITE_SLOT_WAIT_SECONDS`, 60) for one, then writes without a slot (warning); without a cache
that holds locks there is no limit. Keep it well below the service's background slots (14 per pod − 3 kept for
interactive reads): the agent's shell needs slots too. A store that still meets a busy drive waits inside the client
(`service.transientRefusalWaitSeconds`); when that runs out the tool gets the refusal with its retry hint.

## The write

Reserve, one PUT of the bytes (unless the space holds them released already), complete with origin AGENT, the file's
untrusted flag (false for what the platform's own model call made) and the scan waited for inside the complete up to
the file's `scanWaitSeconds` (`writeFile()`); a failed send gives the upload up. Then the description and the tags are
set. The answer's state comes from the blob of the newest version (`findLatestBlobOfNode()`, `buildStateOfBlob()`):
released = stored, pending = in its scan, blocked by malware = quarantined, blocked or failed = refused. A file the drive
refuses (type policy, quota, largest file, a conflict) is a refused answer; a drive that fails throws.

The AI mark is the bytes' own: XMP the ingest reads into `DriveNode::$aiImageKind`. Not yet supported: reading a C2PA
manifest at ingest — a picture that carries one (OpenAI's) keeps it, its `aiImageKind` stays null, its tags
(`ai-image`, `ai-generated` / `ai-edited`) and description mark it. The writes are not recorded as the conversation's
file changes (the port carries no provenance or mount).
