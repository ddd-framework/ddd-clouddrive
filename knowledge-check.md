# Knowledge check 2.1.0

Version: 2.1.0
Since: v2.0.0

## Changelog entries

- **feat: the drive's sink of files the agent's tools make** (`CloudDriveAgentFileSinkService`, ddd-agents' `AgentFileSink`, registered only beside that port: `CloudDriveModule::AGENT_FILE_SINK_CLASS`). The file lands in the own drive of the call's agent space (an eval case's scratch drive) in the visible folder it names, under a free name, origin AGENT, the drive's scan waited for up to `scanWaitSeconds`, description and tags set; hidden folders and `..` are refused. USER as the operator, SYSTEM `system:agent-file-sink` for a scratch drive. First user: ddd-agents' image tools (`Agent.ImageGeneration`, needs the ddd-agents release with the `AgentFileSink` port); with an older ddd-agents the sink is not registered and nothing changes. — skill `ddd-module-clouddrive-specialist` (routing row "Files the agent's tools make", new reference `references/agent-file-sink.md`: where files land, who writes, the write and its states), README "Agent part" (new bullet "Agent file sink"), composer.json `suggest` (ddd-agents ^2.7.0).
- Host steps: none for the drive; the image tools' own steps (skill binding, right `useImageGeneration`, folder setting `AI.agentImageGeneration.folderName`, default `AI images`) are in ddd-agents' changelog. — CHANGELOG (host steps), `references/agent-file-sink.md` (the tools, settings and folder name are documented in ddd-agents' skill, not here).
- Not yet supported: the AI mark of a picture that carries a provider's C2PA manifest (the ingest reads XMP, not C2PA: `aiImageKind` stays null for OpenAI's PNGs; tags and description mark them), recording these writes as the conversation's file changes. — `references/agent-file-sink.md`, last paragraph (C2PA not read at ingest, tags and description mark the picture; writes not recorded as file changes).
- docs: knowledge check exception for `AgentsLink` (a component of `@mgamadeus/ddd-agents`). — `knowledge-check.json` `consistencyExceptions` (no skill: a peer component name).

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `CloudDriveAgentFileSinkService` | src/Domain/CloudDrive/Services/AI/FileSink/CloudDriveAgentFileSinkService.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `CloudDriveModule::AGENT_FILE_SINK_CLASS` | src/Modules/CloudDrive/CloudDriveModule.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |

## Knowledge pass (a fresh session, not the one that built the change)

Checked by a session that did not build the change, over `git diff v2.0.0..HEAD`, `## Unreleased`, README, the skill
and the new reference, against the port in the ddd-agents image-generation branch (`AgentFileSink`,
`AgentFileSinkContext`, `AgentFileToStore`, `AgentStoredFile`).

- **Code against docs (checked):** the class sits below `Services\AI\FileSink\`, gated by
  `getNamespacesRequiringClasses()` on `CloudDriveModule::AGENT_FILE_SINK_CLASS`; the port's `#[AutoconfigureTag]`
  (`ai.agent_file_sink`) reaches it. A context without agent space and workspace key, a non-visible folder (leading dot,
  `.`/`..`, empty segment) and empty bytes are refused before any drive call; the name goes through
  `buildSafeFileName()` and `DriveNodesService::findFreeName()` (no overwrite); complete with origin AGENT, the file's
  untrusted flag and `scanWaitSeconds`; a send failure cancels the upload; a refusal of the drive (400/403) is a refused
  answer, an unresolvable operator a `ForbiddenException`. Docs match. Unit suite green (710 tests; the 6 sink tests
  skip here: the dev vendor holds ddd-agents 2.0.0 without the port — they run once ddd-agents 2.7.0 is installed).
- **ddd-standards / untrusted input:** no own token, HMAC or secret; no new env variable or setting (the folder setting
  is ddd-agents'); bytes go only to the drive service's upload routes and its scan; names shown back pass the drive's
  own name rule, folder segments are an allow-list pattern.
- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-specialist` (routing row, reference
  `agent-file-sink.md`; description trigger "image sink", kept at 1,023 characters by two shortenings). No new skill.
- References and READMEs updated: `references/agent-file-sink.md` (new), README "Agent part" (bullet "Agent file
  sink"), composer.json `suggest` of ddd-agents (^2.7.0).
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): none; nothing renamed
  or removed. The consistency exceptions `AgentFileSink` / `AgentFileSinkContext` stay until ddd-agents 2.7.0 is the
  dev vendor here; they can go then.
- Version fields of the release: `composer.json`, `web/package.json`, `web/i18n-keys.json`, SKILL.md
  `metadata.version`.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "The agent generated an image; where in the drive does it land and can it overwrite an existing file?" →
    `ddd-module-clouddrive-specialist` (row "Files the agent's tools make", `references/agent-file-sink.md`); the
    tool side in ddd-agents' image generation skill.
  - "An image the agent made is answered as refused / scan pending, or the folder `.images` is refused." →
    `ddd-module-clouddrive-specialist` › `agent-file-sink.md` ("The write", "Where files land").
  - "Why does an OpenAI picture in the drive show no AI mark?" → `agent-file-sink.md` (C2PA not read at ingest; tags
    and description mark it).
