# Knowledge check 0.12.4

Version: 0.12.4
Since: v0.12.3

## Changelog entries

- **Added: an eval case keeps the mounts it names writable** (the case key `writableMounts` of ddd-agents 0.21.2, mount name or space key with `*` wildcard; `CloudDriveAgentDriveStoreService::isMountWritableInEvalCase()` over `AgentToolCallProvenance::isMountWritableInEvalWorkspace()`, `false` on an older ddd-agents; the audience's write lock still applies; external drives stay read-only and FAKE-only in an eval) — README.md "Agent part" › "Evals"; SKILL.md "The agent part — short" (Evals bullet) and troubleshooting row "an eval case's copy or save into a host space fails as read-only"; references/agent-part.md "Eval scratch drives" and traps; the method's docblock; composer.json `suggest` names ^0.21.2
- **Fixed: a conversation without an agent space mounted no drive at all** (`findMountsOfCall()` now mounts the external drives of the acting account without an agent space; the space part is the protected seam `addSpaceMountsOfCall()`) — README.md "Agent part" › "Store and mounts"; SKILL.md "The agent part — short" (external bullet); references/agent-part.md "Drive store and mounts" (`findMountsOfCall()` bullet), "External drives for the agent" and traps; the seam's docblock

## New symbols

| Symbol | Where its knowledge lives |
|---|---|
| `CloudDriveAgentDriveStoreService::addSpaceMountsOfCall()` (protected seam) | README.md "Store and mounts"; SKILL.md agent part; references/agent-part.md "Drive store and mounts"; its docblock |
| `CloudDriveAgentDriveStoreService::isMountWritableInEvalCase()` (protected seam) | README.md "Evals"; SKILL.md agent part and troubleshooting; references/agent-part.md "Eval scratch drives" and traps; its docblock |

## Knowledge pass (a fresh session, not the one that built the change)

- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-specialist` — description unchanged (its last trigger "wiring the drive for the agent, browser or evals" already covers both entries); "The agent part — short" gains the `writableMounts` sentence in the Evals bullet and the no-agent-space note in the external bullet; new troubleshooting row for an eval case's read-only copy
- References and READMEs updated: references/agent-part.md (eval section names `writableMounts`, the ddd-agents method, the mode kept per mount, FAKE-only external drives and that writes stay after the case; new `findMountsOfCall()` bullet; external drives mount without an agent space; two traps); README.md "Store and mounts" (call without an agent space, seam) and "Evals" (reflowed, external drives in an eval); references/external-drives-and-search.md names the agent mounts only as read-only, unaffected (checked); references/browser-file-sink.md and anchored-spaces.md carry no mount-mode rule (checked); `web/README.md` carries no eval or mount rule (checked)
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): "further mounts are read-only during the case" without exception is now qualified in README.md, SKILL.md and agent-part.md; no doc claimed a call without an agent space mounts nothing; no symbol renamed or removed
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "Our agent eval copies a file into the campaign drive and gets 'read-only'; how does the case allow that write?" picks `ddd-module-clouddrive-specialist`
  - "An old agent conversation without an agent space sees none of the connected Google Drive folders; which drive class builds those mounts?" picks `ddd-module-clouddrive-specialist`

## Open points

- `writableMounts` writes land in the real host space and are not reverted at the case's end (only the scratch space is erased); a case author must pick a space the eval world owns. Documented in agent-part.md, not enforced.
- `require-dev` is raised to ddd-agents ^0.21.2, while `conflict` stays `<0.17.0`; on 0.17–0.21.1 the method_exists fallback keeps every further mount read-only in an eval (no test runs against an older ddd-agents).
- The mount-mode loop of `addSpaceMountsOfCall()` (writable mount, then the audience's write lock) is covered through `isMountWritableInEvalCase()` only; the combined mode decision has no unit test.
