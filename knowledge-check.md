# Knowledge check 0.12.5

Version: 0.12.5
Since: v0.12.4

## Changelog entries

- **Fixed: the npm peer range of `lucide-react` started at 0.550.0, but the screen imports `FolderUser`** (exported from lucide-react 1.57.0 on; checked against the 1.56.0 and 1.57.0 tarballs): the range is now `>=1.57.0 <2` — `web/package.json` `peerDependencies`; `web/README.md` entries table (`/screen` and `/canvas` peers `lucide-react` ≥ 1.57.0); SKILL.md troubleshooting row "`FolderUser` is not exported by lucide-react"
- **Added: `DriveSpacesService::findSpacesByScopeKeys()`** — the spaces that carry one of these scope keys (SYSTEM calls only, K5; B4 answers 400), so an erasure finds the drive of a record whose host row is gone (`enqueueSpaceErase()`); needs clouddrive-server 0.3.2, an older server answers 400 — README.md "Install" (server 0.3.2 for this method) and "Anchored spaces" › commands (erasing a record whose space holds files); SKILL.md description ("erasing a deleted record's drive"), task row "Anchored spaces" and troubleshooting row (400 from an older server); references/anchored-spaces.md step 9 (SYSTEM call, server 0.3.2, `enqueueSpaceErase()` or `DriveMaintenanceService::eraseSpace()`, whole-key match ignoring case and accents, a USER call answers 400); the method's docblock

## New symbols

| Symbol | Where its knowledge lives |
|---|---|
| `DriveSpacesService::findSpacesByScopeKeys()` | README.md "Install" and "Anchored spaces"; SKILL.md description, task row "Anchored spaces" and troubleshooting; references/anchored-spaces.md step 9; its docblock |

## Knowledge pass (a fresh session, not the one that built the change)

- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-specialist` — description gains "erasing a deleted record's drive" (the duplicate trigger "trash over every space" in the Use-when list dropped; it stays in the capability list; 1007 characters); task row "Anchored spaces" names `findSpacesByScopeKeys()`; two troubleshooting rows (lucide-react `FolderUser` build error; 400 from a server older than 0.3.2)
- References and READMEs updated: references/anchored-spaces.md step 9 (server version corrected from 0.4.0 to 0.3.2, erase paths, match semantics, SYSTEM only); README.md "Install" (server 0.3.2 for the method) and the commands list of "Anchored spaces" (a gone record with files); `web/README.md` came with the change (peers ≥ 1.57.0); references/web-screen-and-places.md carries no peer range (checked)
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): CHANGELOG.md and references/anchored-spaces.md named clouddrive-server 0.4.0 — corrected to 0.3.2 (the server release that adds `scopeKeys` to K5); the method's docblock corrected before the tag; no symbol renamed or removed
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "A location was deleted; its drive still holds files and purge-orphans keeps it — how do we find and erase the drive with scope key `agentDrive:location:42`?" picks `ddd-module-clouddrive-specialist`
  - "After updating `@mgamadeus/ddd-clouddrive`, our Vite build fails: `\"FolderUser\" is not exported by lucide-react`" picks `ddd-module-clouddrive-specialist`

## Open points

- A scope key matches under the service's `ddd_ci_ai` collation (case and accents ignored): `agentDrive:Location:42` finds the space of `agentdrive:location:42`; an erasure by key can reach a space of a differently-cased key. Documented, not enforced.
- The method is covered by a unit test of the request body only; no test runs it against a server (the server's integration test covers K5 and the 400 of B4).
