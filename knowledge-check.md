# Knowledge check 0.12.3

Version: 0.12.3
Since: v0.12.2

## Changelog entries

- **Fixed: an eval case's scratch drive was unreachable for an eval owner without unrestricted rights** (the scratch space `evalScratch:<workspaceKey>` now gets the scope keys of the agent space's own drive, `DriveSpaceMountResolverService::findOwnDriveScopeKeysOfAgentSpace()`, and the eval owner's own-drive key; seam `CloudDriveEvalWorkspaceParticipantService::buildScratchSpaceScopeKeys()`) — README.md "Agent part" › "Evals"; SKILL.md "The agent part — short" (Evals bullet) and troubleshooting row "an eval case's `listFiles` answers Drive space … not found"; references/agent-part.md "Eval scratch drives", the mount resolver's override points and traps; docblocks of `CloudDriveEvalWorkspaceParticipantService` (class and seam) and `DriveSpaceMountResolverService::findOwnDriveScopeKeysOfAgentSpace()`

## New symbols

| Symbol | Where its knowledge lives |
|---|---|
| `DriveSpaceMountResolverService::findOwnDriveScopeKeysOfAgentSpace()` | README.md "Evals"; references/agent-part.md "Drive store and mounts" and "Eval scratch drives"; its docblock |
| `CloudDriveEvalWorkspaceParticipantService::buildScratchSpaceScopeKeys()` (protected seam) | README.md "Evals"; SKILL.md agent part and troubleshooting; references/agent-part.md "Eval scratch drives" and traps; its docblock |

## Knowledge pass (a fresh session, not the one that built the change)

- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-specialist` — the description's last trigger now reads "wiring the drive for the agent, browser or evals" (990 → 997 characters); "The agent part — short" gains an Evals bullet; new troubleshooting row for the eval symptom
- References and READMEs updated: references/agent-part.md (new section "Eval scratch drives", contents line, `findOwnDriveScopeKeysOfAgentSpace()` among the mount resolver's methods, a trap for the eval symptom); README.md "Evals" already named both symbols (checked); references/browser-file-sink.md names the scratch drive only as the sink's target in an eval (SYSTEM), unaffected (checked); references/anchored-spaces.md names eval scratch spaces only as hidden spaces (checked); `web/README.md` carries no eval rule (checked)
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): no doc said the scratch space had no scope keys; no symbol renamed or removed; the docblock of `buildOwnDriveScopeKeys()` ("A host … overrides this") now also governs the scratch drive, named in agent-part.md
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "In our agent evals listFiles says 'Drive space … not found' for the scratch drive, but only when a non-admin runs the eval" picks `ddd-module-clouddrive-specialist`
  - "Our own drives belong to a team, not an account; which scope keys does an eval case's scratch drive get?" picks `ddd-module-clouddrive-specialist`

## Open points

- `findOrCreateSpaceByKey()` sends the scope keys on every ensure; whether the service applies them to an EXISTING space (a scratch space kept with `--keepWorkspace` from before 0.12.3 and reused under the same workspace key) or only to a space it creates is checked in the client only, not against the server. If only on creation, such a kept space stays unreachable until erased.
- The unit test covers the default provider's keys only; a host override of `buildOwnDriveScopeKeys()` reaching the scratch drive is covered by the code path (the public method calls the protected one), not by a test.
