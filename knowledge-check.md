# Knowledge check 2.30.0

Version: 2.30.0
Since: v2.29.0

## Changelog entries

- **fix(agents): a connected drive's binding never works on a space that is not its own (data safety).** A space is
  the binding's only when it is EXTERNAL and carries the key `external:<connectionId>:<rootItemId>`
  (`ExternalDriveSpacesService::isSpaceOfBinding()`); the sync, the revoke and the lists read through
  `findSpacesOfBindings()`, reach checks and the provider root of a space through
  `ExternalDriveSpacesService::findBindingOfDriveSpace()`, id-only callers (FILES level, own-drive files, copy sources)
  through `ExternalDriveSpacesService::findCheckedBindingOfSpaceId()`, the mirror follow checks the same; any other
  space is treated like an erased one (binding and mirror rows deleted, no erase; a root still released gets its own
  space again by key, replacing a stale binding that still holds the new id); one place that cannot be drawn no longer
  fails the list of external drives (logged, left out); the revoke's erase names the key
  (`DriveOutboxService::enqueueSpaceEraseOfKey()`, body `expectedSpaceKey`; clouddrive-server 3.21.2 answers 409
  `SPACE_KEY_MISMATCH`, an older server ignores the field). — skill `ddd-module-clouddrive-specialist`,
  `references/external-drives-and-search.md` (the paragraph on the revoke and the paragraph "A binding stands only for
  its own space", which names the three check paths); README.md › outbox section (users of the outbox).
- Host rows outside the mirror that keep drive ids from before a new service database (file changes of conversations,
  outbox entries) are not checked by this release. — the same paragraph of `references/external-drives-and-search.md`
  (its last sentence names the same limit).

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `DriveOutboxService::enqueueSpaceEraseOfKey()` | src/Domain/CloudDrive/Services/Outbox/DriveOutboxService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `ExternalDriveSpacesService::findBindingOfDriveSpace()` | src/Domain/CloudDrive/Services/AI/External/ExternalDriveSpacesService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `ExternalDriveSpacesService::findCheckedBindingOfSpaceId()` | src/Domain/CloudDrive/Services/AI/External/ExternalDriveSpacesService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `ExternalDriveSpacesService::isSpaceOfBinding()` | src/Domain/CloudDrive/Services/AI/External/ExternalDriveSpacesService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |

`ExternalDriveAdminService::logSpaceListItemFailure()` is protected (a host hook), not counted as public surface.

## Knowledge pass (a fresh session, not the one that built the change)

- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-specialist` updated
  (`references/external-drives-and-search.md` only). Description unchanged: it stands at about 1,021 of 1,024
  characters (no room without trimming), and "connected drives" and "outbox" already route this topic to the skill.
  SKILL.md › "Connected drives (with AgentConnections) — short" ("a revoke deletes the mirror rows and puts the space's
  erase into the outbox") stays true; the routing row "Connected drives as places" points to the reference.
- References and READMEs updated: `references/external-drives-and-search.md` (with the change; after this pass it names
  the three check paths). README.md › outbox section (fixed after this pass). `web/README.md` needs no change (no
  revoke, erase or binding text).
- Stale knowledge (grep -R `enqueueSpaceErase` and revoke / erase texts over `.claude/skills`, README.md,
  `web/README.md`):
  - Fixed after this pass: README.md (outbox section) said "Users: `enqueueSpaceErase()` (revoke of a connected
    drive)"; it now names `enqueueSpaceEraseOfKey()` for the revoke and `enqueueSpaceErase()` beside it. The same
    sentence in the class docblock of `DriveOutboxService` and in the docblock of `enqueueSpaceErase()` is fixed too.
  - Fixed after this pass: the reference said "Every use of a binding's space goes through `isSpaceOfBinding()`" while
    the mirror follow and the lookups from a space id to its binding did not check the key. Code and text now agree:
    the mirror follow checks `isSpaceOfBinding()`; the reach checks, `findRootItemIdOfSpace()`,
    `findFilesLevelOfSpace()`, `ExternalDriveAdminService::requireReadableDriveNode()` and
    `ExternalDriveAgentStoreService::buildOwnCopyPart()` use `findBindingOfDriveSpace()` /
    `findCheckedBindingOfSpaceId()`; the reference names these three paths.
  - Fixed after this pass: `bindSpaceOnce()` replaces a stale binding of another connection or root under the new
    space's id (`deleteMirrorOfSpace()`, then bind), so the new binding is written and the old mirror rows under that id
    are gone first; the reference and the changelog say so.
  - Fixed after this pass: the list of external drives catches per place (`logSpaceListItemFailure()`, IssuesLogService
    WARNING), one place that cannot be drawn is left out instead of failing the list; reference and changelog say so.
  - Fixed after this pass (tests): the erase test asserts that the erase entry exists; new cases for an EXTERNAL space
    with another connection's key, a space without a key (old service: the kind alone) and the id collision.
  - README.md (record erase by scope key) and `references/anchored-spaces.md` name `enqueueSpaceErase()` for erasing a
    record's drives: still right (those spaces are found by the call itself, no binding).
  - README.md › connected drives ("A revoked connection's binding and mirror rows go in the host's transaction and the
    space's erase goes into the outbox") stays true.
  - No symbol renamed or removed (`enqueueSpaceErase()` stays for the record erase).
- ddd-standards: conforms. No token, signed link, HMAC format, secret, env variable or setting; the erase guard is a
  plain request field checked by the service; the list failure is logged through `IssuesLogService` (the issues-log
  standard).
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "After the drive service moved to a new database, disconnecting a Google Drive would have erased an agent space's
    own drive — what protects a revoke from erasing a space that is not the connection's?" →
    `ddd-module-clouddrive-specialist` (`references/external-drives-and-search.md` › "A binding stands only for its own
    space"; `isSpaceOfBinding()`, `enqueueSpaceEraseOfKey()`, 409 `SPACE_KEY_MISMATCH`).
  - "The outbox gave up an erase with 409 SPACE_KEY_MISMATCH — what does it mean?" → `ddd-module-clouddrive-specialist`
    (same reference: the service holds another space under that id; nothing was erased; the binding's host rows are
    already gone).
