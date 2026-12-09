# Knowledge check 0.17.5

Version: 0.17.5
Since: v0.17.4

## Changelog entries

- **feat(storage): the drive states its places for `describeStorage`** (beside ddd-agents 0.45.0 and later,
  `CloudDriveStorageFactsProviderService`, live from the drive service's settings: normal folders, each system folder
  of `systemFolders` with `expiryDays` and `scan`, `.agent` without expiry kept and cleaned up by nobody, trash and older
  versions of the own drive's space kind, mounted spaces, connected drives; a service that does not answer is stated as
  unknown). — references/agent-part.md (new section "Storage facts (`describeStorage`)": port and tag, the namespace
  gate `CloudDriveModule::AGENT_STORAGE_FACTS_PROVIDER_CLASS`, the places and the settings each reads, the unknown
  case, subclass points; added in this pass); SKILL.md ("The agent part — short" names the provider, the gate and the
  minimum ddd-agents; description trigger "how long the agent's files are kept"; added in this pass); composer.json
  `suggest` (^0.45.0).
- **docs(skill): `CloudDrive.Management` no longer names `work/`'s 7 days; it names `.agent/` and `describeStorage`.** —
  the agent skill text itself (config/app/AI/Skills/CloudDrive/Management.md); the `describeStorage` pointer sits in an
  `ifToolOffered` block, so an older ddd-agents without the tool reads no dangling name.
- **Chore:** develops against ddd-agents 0.45.0 (require-dev). — composer.json only; nothing to teach.

## New symbols

- `CloudDriveStorageFactsProviderService` — references/agent-part.md "Storage facts", SKILL.md.
- `CloudDriveModule::AGENT_STORAGE_FACTS_PROVIDER_CLASS` — references/agent-part.md "Storage facts", SKILL.md.

## Knowledge pass (a fresh session, not the one that built the change)

Done by a session that did not build the change, over `git diff v0.17.4..HEAD` and `## Unreleased`.

- **Developer skill:** the change touched only the agent skill text; the developer skill
  `ddd-module-clouddrive-specialist` did not name the provider, its gate or when it registers. Added in this pass
  (registers only while the port class of ddd-agents 0.45.0 exists; otherwise neither a service nor loaded).
- **Skill description:** trigger "how long the agent's files are kept" added; a few phrases tightened to stay within
  1,024 characters (1,022 now, no `#`). No new skill.
- **Stale knowledge removed:** references/agent-part.md "System folders" said `work/` lasts 7 days and `.agent/` has no
  expiry; both are settings of the drive service (`systemFolders`), now stated as such with a pointer to "Storage
  facts". No other fixed lifetime in the skill, its references, README or AGENTS.md.
- **ddd-standards check:** no token, link, secret or env variable added; the numbers come from the drive service's
  settings through the existing `DriveServiceSettingsService` (cached read), none is hard-coded or read from env.
- **Trigger questions** (fresh-session choice: `ddd-module-clouddrive-specialist`, routed to references/agent-part.md
  "Storage facts"):
  - "The agent tells the owner that `work/` files are kept 7 days, but our drive service expires them after 3. Where
    does the agent get the number?" (`describeStorage` → `CloudDriveStorageFactsProviderService`, read from
    `systemFolders.expiryDays`; an older clouddrive or ddd-agents before 0.45.0 has no provider)
  - "Why does `describeStorage` show no drive places in our installation?" (ddd-agents before 0.45.0: the namespace gate
    `CloudDriveModule::AGENT_STORAGE_FACTS_PROVIDER_CLASS` keeps the provider out; a drive service that does not
    answer shows one place with lifetime "unknown right now")

## Review findings

- The provider makes no write and at most the cached settings read, as the port asks; a failed read is one stated
  place, never an exception out of `describeStorage`.
- Connected drives are listed only while `AgentConnectionsConfiguration` exists and is enabled.
- No blocking finding.

## Checks

- `vendor/bin/phpunit`: 641 tests OK (76 skipped, server-backed and version-bound); the provider's 3 tests run against
  ddd-agents 0.45.0.
- `web/`: not touched.
- `vendor/bin/ddd-knowledge-check release --since v0.17.4 --dir .` (composer.json version set to 0.17.5 for the run,
  restored after): 2 new symbols, 2 named, 856 symbols and 21 links checked, 0 findings, OK.
