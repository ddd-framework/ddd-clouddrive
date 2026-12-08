# Knowledge check 0.16.1

Version: 0.16.1
Since: v0.16.0

## Changelog entries

- **A place of a connected drive set to READ is read only in the file manager** (lowered `level`,
  `DriveExternalSpaceFacts::$isPlaceReadOnly`, `DriveExternalNodeListItem::$isPlaceReadOnly`,
  `ExternalDriveAdminService::findReadOnlyPlaceOfPerson()`, the space's own place, a stricter place inside, a place
  above the root) — references/external-drives-and-search.md ("A place set to READ for a person"); SKILL.md
  ("Connected drives — short", troubleshooting row `PLACE_READ_ONLY`); README.md ("A place set to READ").
- **Writes into such a place refuse before any work** (new folder, rename, move, trash, upload, copy inside, copy from
  our drive; `ExternalDriveAdminService::requireLevelFor()`, `ExternalDriveAdminService::requirePlaceAllowsPersonWrite()`)
  — references/external-drives-and-search.md (same section, and the `copyFromDrive` paragraph); README.md.
- **A bulk move or trash row refused by such a place answers `PLACE_READ_ONLY`**
  (`DriveExternalBulkItemResult::REASON_PLACE_READ_ONLY`, added in this pass) — references/external-drives-and-search.md
  (route table, move / trash row); README.md (bulk result codes).
- **Web** (`drivePlaceReadOnlyText()`, `externalDriveRightsOf()` never above `level`, `externalDriveSpaceRightsOf()`,
  `externalDriveReadOnlyNoticeOf()`, the item refusal by `isPlaceReadOnly`, the nested-place limitation of the upload
  button) — references/web-screen-and-places.md ("A place set to read only"); references/web-exports.md.
- Host steps 1–3 of `## Unreleased` (ddd-agents ^0.38.0 for development, the new optional trailing parameters of
  `findLevel()` / `requireLevelFor()` for subclasses, two text keys) — CHANGELOG.md; references/external-drives-and-search.md
  ("Override points"); web/i18n-keys.json and web/i18n/hints.json.

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `DriveExternalBulkItemResult::REASON_PLACE_READ_ONLY` | src/Domain/CloudDrive/Entities/External/DriveExternalBulkItemResult.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveExternalNodeListItem::$isPlaceReadOnly` | src/Domain/CloudDrive/Entities/External/DriveExternalNodeListItem.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveExternalSpaceFacts::$isPlaceReadOnly` | src/Domain/CloudDrive/Entities/External/DriveExternalSpaceFacts.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `ExternalDriveAdminService::PLACE_READ_ONLY_EXCEPTION_CLASS` | src/Domain/CloudDrive/Services/AI/External/ExternalDriveAdminService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `ExternalDriveAdminService::PLACE_READ_ONLY_FOR_PERSON_CONSTANT` | src/Domain/CloudDrive/Services/AI/External/ExternalDriveAdminService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `ExternalDriveAdminService::ROOT_ANCESTORS_CACHE_KEY_PREFIX` | src/Domain/CloudDrive/Services/AI/External/ExternalDriveAdminService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `ExternalDriveAdminService::arePersonPlaceLevelsAvailable()` | src/Domain/CloudDrive/Services/AI/External/ExternalDriveAdminService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `ExternalDriveAgentStoreService::findReadOnlyPlaceItemIds()` | src/Domain/CloudDrive/Services/AI/External/ExternalDriveAgentStoreService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `ExternalDriveAgentStoreService::findReadOnlyPlaceItemIdsOfSpace()` | src/Domain/CloudDrive/Services/AI/External/ExternalDriveAgentStoreService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `drivePlaceReadOnlyText` | web/src/screen/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-exports.md |
| `externalDriveReadOnlyNoticeOf` | web/src/screen/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-exports.md |
| `externalDriveSpaceRightsOf` | web/src/screen/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-exports.md |

## Knowledge pass (a fresh session, not the one that built the change)

Done by a session that did not build the change, over `git diff v0.16.0..HEAD` and `## Unreleased`.

- **Skill description:** `ddd-module-clouddrive-specialist` already carries the trigger "a write answers
  PLACE_READ_ONLY" (1,018 characters, limit 1,024, no `#`); no further change.
- **References and READMEs updated by the change:** references/external-drives-and-search.md (new section "A place set
  to READ for a person", `copyFromDrive` paragraph), references/web-screen-and-places.md, references/web-exports.md,
  SKILL.md (connected drives short, troubleshooting row), README.md. This pass adds the bulk row code to README.md and
  the route table, and the nested-place limitation to the CHANGELOG (it was documented in web-screen-and-places.md only).
- **Stale knowledge removed in this pass:** SKILL.md troubleshooting row "the agent's write into a connected drive
  answers read-only" said "A person's own writes in the screen follow the connection's level" — now "lowered only by a
  place set to READ". The 0.16.0 statement "a person's step … the FILES level of a place does not apply" in
  external-drives-and-search.md was already rewritten by the change; the 0.16.0 CHANGELOG entry and the 0.16.0
  knowledge check's design point stay as history (this release builds that design point). The linked ddd-agents
  reference ("The level of a place" in `ddd-module-agents-tools-specialist`, ddd-agents 0.38.0) exists and matches
  (`AgentConnectionOperationsService::PLACE_READ_ONLY_FOR_PERSON`, `AgentConnectionPlaceReadOnlyException`).
- **ddd-standards check:** no own token, HMAC, link format or secret. The refusal is ddd-agents' own exception and
  text, its place name escaped by `DriveNode::escapeUnsafeNameCharacters()`; the provider path of a root is kept in
  Core's `Cache` under `ROOT_ANCESTORS_CACHE_KEY_PREFIX` with a hashed item id (no foreign string as a key); no
  foreign input is interpreted. Rights stay with ddd-agents' gate (checked again at the provider call); the host only
  refuses earlier.
- **Trigger questions** (fresh-session choice: `ddd-module-clouddrive-specialist`; it routes the level of a place to
  `ddd-module-agents-tools-specialist`):
  - "An upload into a Google Drive folder answers 403 PLACE_READ_ONLY — why, and where does the owner change it?"
  - "The upload button shows in a read-only folder of a connected drive — is that a bug?" (a nested place: admin-ui has
    no write flag per folder; the request is refused with the place's text)
  - "A bulk trash of a connected drive skips every row with 'The provider does not allow it.' although the provider
    allows it" (before this pass: the row of a READ place answered FORBIDDEN)
- **Checks:** `php -l` over src, config, tests clean; `vendor/bin/phpunit` 628 tests OK (76 skipped: 75 server-backed,
  1 runs only against ddd-agents before 0.38.0); `ddd-server-messages build --check` 89 messages, 0 problems; `web/`:
  `pnpm typecheck` clean, `pnpm test` 279 tests OK, `pnpm i18n:check` 227 keys OK, `pnpm build` OK;
  `ddd-knowledge-check release --since v0.16.0`: 12 of 12 new symbols named, 807 symbols and 21 links, 0 findings;
  only the version complaint before the bump.

## Review findings

Fixed in this pass:

- `fix(external)`: a bulk move or trash row refused by a place set to READ answered `reasonCode` `FORBIDDEN` (the
  place refusal is a `ForbiddenException`), which the screen reads as "The provider does not allow it."; the changelog
  promised the place's text for a bulk row. Now `DriveExternalBulkItemResult::REASON_PLACE_READ_ONLY` (test added).

Checked, no defect:

- **Provider calls only with a READ place:** `arePersonPlaceLevelsAvailable()` and both place lookups
  (`findPlaceFilesLevelOfSpace()`, `findReadOnlyPlaceItemIdsOfSpace()`) read the roots only; the space facts never read
  the provider (`lowerLevelBySpacePlaceOfPerson()`); the folders above a root (`findAncestorIdsOfRoot()`, cached) and
  `findPlaceFilesLevelOfItem()` run only while the connection has a root set to READ other than the space's own, the
  latter only when such a place lies on the path. A READ root of an unrelated space of the same connection costs one
  cached ancestor read per space.
- **Every write refused before storing or scanning:** createFolder, moveItem (item and target), trashItem, moveItems /
  trashItems (through the single calls), copyItems and copyDriveNodesIntoFolder (target folder after `runPlaceRead()`,
  before a file is read), reserveUpload / requireUpload (space's place, before a byte is stored), completeUpload
  (target folder before `ingestUpload()`; a replace goes through the same folder check). A place nested inside a
  writable space cannot be known at the reservation (no folder yet): its bytes are stored but not scanned or sent —
  as the test asserts and the reference says.
- **Signature change** of `findLevel()` / `requireLevelFor()` is named in the CHANGELOG (host step 2) and the reference
  ("Override points").
- **Nested-place upload button:** documented in references/web-screen-and-places.md; now in the CHANGELOG too.
- **Older ddd-agents (0.36/0.37):** `arePersonPlaceLevelsAvailable()` is false without `personCeilingOfPlaceFilesLevel()`,
  the exception class or `findPlaceFilesLevelOfItem()`; then `findReadOnlyPlaceOfPerson()` answers null, levels are not
  lowered, `buildListItems()` reads no place ids, `isPlaceReadOnly` stays false and the writes pass as in 0.16.0
  (`testWithAnOlderDddAgentsEverythingStaysAsBefore`, `testWithoutTheColumnOfPlaceLevelsEverythingStaysAsBefore`). The
  classes named by string constants are never loaded. Web: `externalDriveRightsOf()` adds the level check, which agrees
  with the server's `canWrite` / `canTrash` at every level (same rank table), so nothing changes there either.

Open (not fixed here):

- `README.md` bulk result codes list `NAME_UNSAFE_CHARACTERS` only in the reference, not in the README (pre-existing).
