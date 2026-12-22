# Knowledge check 2.31.0

Version: 2.31.0
Since: v2.30.0

## Changelog entries

- **feat(agents): `app:clouddrive:external:repair-stale-bindings [--connection=<id>] [--dryRun]`**
  (`DriveRepairStaleExternalBindings`, `ExternalDriveSpacesService::findStaleBindingsOfConnection()`,
  `ExternalDriveSpacesService::findConnectionIdsWithBindings()`) → README › Commands (the command, its options, what
  it syncs, that a sync otherwise runs only when a connection's roots change, `--dryRun` writes nothing);
  `.claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md` › "A binding stands only
  for its own space" (when to run it: stale bindings of a connection whose roots stay as they are; `--dryRun` first,
  then without; both service methods named). The skill's `SKILL.md` is unchanged: its map row "Connected drives as
  places" and the section "Connected drives (with AgentConnections) — short" lead to that reference.

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `ExternalDriveSpacesService::findConnectionIdsWithBindings()` | src/Domain/CloudDrive/Services/AI/External/ExternalDriveSpacesService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `ExternalDriveSpacesService::findStaleBindingsOfConnection()` | src/Domain/CloudDrive/Services/AI/External/ExternalDriveSpacesService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md, README.md |

The command class `DriveRepairStaleExternalBindings` and its name are named in README › Commands and in the
changelog entry.

## Knowledge pass (a fresh session, not the one that built the change)

- Skills new or updated, their `description` triggers: no skill is new; `ddd-module-clouddrive-specialist` is updated
  through its reference only. Its description triggers on "connected drives" (generic), so the question below picks
  the skill, but it names neither a missing place of a connected drive nor a new drive database, and the
  Troubleshooting table has no row for it (also none for the 2.30.0 stale-binding fix). The reference paragraph is
  reached through the map row "Connected drives as places". Recommended for the next release, not blocking: a
  Troubleshooting row "a connected drive's place is missing from the list after the drive service moved to a new
  database → `app:clouddrive:external:repair-stale-bindings --dryRun`, then without" with a link to the reference.
  The description is at 1,021 of 1,024 characters: a trigger such as "a connected drive's place is missing" needs
  room cut elsewhere first (limits of `ddd-skill-creator`).
- References and READMEs updated: README › Commands (new bullet);
  `references/external-drives-and-search.md` › "A binding stands only for its own space" (new sentences). One
  wording to correct with the next docs change: README and the changelog say "no erase" for the run. That holds for
  the stale bindings and for every connection that is not REVOKED. On a REVOKED connection the run is a full
  `syncSpacesOfConnection()`: its stale bindings lose only their host rows, but its other bindings, whose spaces are
  still its own, are revoked (`revokeSpace()`, erase through the outbox), as a revoke would have done
  (`ExternalDriveSpacesLifecycleTest::testABindingWhoseIdNowNamesAnotherSpaceNeverErasesOrRenamesIt` shows the
  erases of 102 and 104). A usable connection's sync also renames its own spaces to the current titles and creates
  spaces for released roots without one; neither touches a foreign space.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): no symbol is renamed
  or removed. The 2.30.0 text "the sync deletes the binding …" stays true; the new sentence adds when the sync runs and
  does not contradict it. No package links to these symbols (`ddd-knowledge-check` consistency: 0 findings). The
  sentence "Other host rows that keep drive ids from before a new service database (file changes of conversations,
  outbox entries) are not checked by this" still holds for the command.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "After our drive service moved to a new database, a connected Google Drive's place is missing from the list of
     drives. How do I get it back?" → `ddd-module-clouddrive-specialist` (description: "connected drives"), map row
     "Connected drives as places" → `references/external-drives-and-search.md` › "A binding stands only for its own
     space" → `app:clouddrive:external:repair-stale-bindings --dryRun`, then without. Found, but only through the map
     row, not through a Troubleshooting row (see above).
  2. "Which connected drives still have a binding to a space that is not theirs, without changing anything?" →
     same skill and reference → `--dryRun` (or `ExternalDriveSpacesService::findStaleBindingsOfConnection()` in code).
- `ddd-standards`: no signed token or link, no HMAC, no new secret, no env variable, no new setting; the command reads
  no foreign input beyond its own options. Nothing to send back.

- Fixed after this pass: a REVOKED connection is not synced by the command (only its stale bindings lose their host rows, its own spaces are left to the revoke; test `testARevokedConnectionLosesOnlyTheHostRowsOfItsStaleBinding`); the check of a connection runs inside the per-connection catch; `--connection` refuses a non-numeric value (`Command::INVALID`, test); README and the command docblock name what a sync also does (titles, missing spaces); the skill's Troubleshooting table has a row for a missing place / stale binding.
