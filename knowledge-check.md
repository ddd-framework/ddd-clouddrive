# Knowledge check 0.17.1

Version: 0.17.1
Since: v0.17.0

## Changelog entries

- **Fix: the `DriveFolder` card's counts stayed English in a translated chat.** The card is drawn among ddd-agents' widgets, which translate through `AgentsEnvironment.texts.translate`, while its count texts went only through admin-ui's translation store (`useTranslate`) with no hook for the host; a chat that does not fill that store in the viewer's language showed "7 files" in English beside a translated launcher. Every word of the card now comes from `buildDriveFolderCardCountsText()` through one translation function (the card's `translate`, default admin-ui's store), each with a key of `i18n-keys.json` (the counts as ICU plurals, the form of the package's other plural keys); a test holds it. The hints of the two plural keys now name them as ICU plurals with every plural form of the language. — references/web-exports.md (`buildDriveFolderCardCountsText` row); web/README.md (block `DriveFolder`, "Texts"); README.md (npm paragraph); SKILL.md (troubleshooting row "the `DriveFolder` card's counts … stay English"); `driveFolderCardTexts.test.ts`.
- **The `DriveFolder` card's default translation is the chat's own text function.** Inside a chat whose `AgentsEnvironment.texts` is set (`useAgentsTexts()` other than ddd-agents' default) the card translates through it, the source of its launcher part, so a translated chat needs no host option; otherwise admin-ui's store as before; a host's `translate` / `translateFolderCard` wins over both. The chat's shape (`translate(key, replacements, context)`, plural category as context, no ICU) is adapted in one place, `buildDriveFolderCardTranslateOfChatTexts()` (type `DriveFolderCardChatTexts`): the count texts become `%count% file` / `%count% folder` with `one` / `other`, and a host function that answers the bare key for `other` gets the English plural. — references/web-exports.md (`buildDriveFolderCardTranslateOfChatTexts` row, default named in the `buildDriveFolderCardCountsText` row); references/web-screen-and-places.md (host wiring checklist step 3: the chat keys); web/README.md (block `DriveFolder`, "Texts"); README.md (npm paragraph); SKILL.md (troubleshooting row); CHANGELOG host step 1 (no step needed with chat texts, re-run the export).
- **`DriveFolderFactsLoader` gets the block's agent space:** one argument object, `DriveFolderFactsLoaderInput` — the block's `DriveFolderWidgetFields` plus `agentSpaceKey` (the block field the host declares as `widgetSelfHydrationKeyFieldName`, e.g. `locationId`; the prop, else the payload field, `driveFolderAgentSpaceKeyOf()`) and `folderId`; `loadDriveFolderFactsOnce()` caches per folder, agent space and loader, and still takes a bare folder (then `agentSpaceKey: null`). New exports of `./canvas`: `buildDriveFolderCardCountsText`, `DRIVE_FOLDER_CARD_TEXT_CONTEXT`, `DRIVE_FOLDER_CARD_PART_SEPARATOR`, `buildDriveFolderFactsLoaderInput`, `driveFolderAgentSpaceKeyOf`, types `DriveFolderCardTranslate`, `DriveFolderCardTranslateOptions`, `DriveFolderCardCountsOptions`, `DriveFolderFactsLoaderInput`; options `translate` / `translateFolderCard`. — references/web-exports.md (`DriveFolderFactsLoader` and `DriveFolderFactsLoaderInput` rows); web/README.md (block `DriveFolder`); README.md (npm paragraph); CHANGELOG host step 2.

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `DRIVE_FOLDER_CARD_PART_SEPARATOR` | web/src/canvas/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-exports.md |
| `DRIVE_FOLDER_CARD_TEXT_CONTEXT` | web/src/canvas/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-exports.md |
| `DriveFolderCardChatTexts` | web/src/canvas/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-exports.md |
| `DriveFolderCardCountsOptions` | web/src/canvas/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-exports.md |
| `DriveFolderCardTranslate` | web/src/canvas/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-exports.md |
| `DriveFolderCardTranslateOptions` | web/src/canvas/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-exports.md |
| `DriveFolderFactsLoaderInput` | web/src/canvas/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-exports.md |
| `buildDriveFolderCardCountsText` | web/src/canvas/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-exports.md |
| `buildDriveFolderCardTranslateOfChatTexts` | web/src/canvas/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-exports.md |
| `buildDriveFolderFactsLoaderInput` | web/src/canvas/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-exports.md |
| `driveFolderAgentSpaceKeyOf` | web/src/canvas/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-exports.md |

## Knowledge pass (a fresh session, not the one that built the change)

Done by a session that did not build the change, over `git diff v0.17.0..HEAD` and `## Unreleased`.

- **Design fix in this pass (`fix(web)` commit):** the built change made admin-ui's store the default and asked a chat
  that sets only `AgentsEnvironment.texts` to pass `translateFolderCard` — the reported bug stayed for every such host
  until it changed its wiring. The card now reads the chat's texts the way its launcher part does (`useAgentsTexts()`
  of `@mgamadeus/ddd-agents/provider`, the source of the default `Text` component): when they are not ddd-agents'
  `DEFAULT_AGENTS_TEXTS`, the card translates through them; else admin-ui's store; a host's `translate` /
  `translateFolderCard` wins over both (`selectDriveFolderCardTranslate()`, module-internal). The chat's shape differs
  (`translate(key, replacements, context)`, no `count`, no ICU; the context is the plural category `one` / `other`,
  ddd-agents README "Texts and translations"), so one adapter, `buildDriveFolderCardTranslateOfChatTexts()`, maps the
  two ICU count texts to `%count% file` (the key ddd-agents itself asks, with an English plural in its
  `english-plural-texts.json`) and `%count% folder`, each with `one` / `other`; a bare-key answer for `other` gets the
  English plural; the other texts keep `drive-folder-card`. The four chat keys are in `i18n-keys.json` with hints.
  Limit, documented by ddd-agents' convention, not by this package: the chat path has two plural categories, so a
  language with more (Romanian `few`) is as good as the host's chat function makes it; admin-ui's store keeps the
  full ICU forms. Tests: Romanian chat texts without a host option, the override winning, the store outside a chat
  with texts, English plurals from a bare-key function, the chat keys in the manifest, the widget's wiring.
- **Skill description:** unchanged (1,022 characters, limit 1,024, no `#`); it already names the npm screen and the
  agent part, and the symptom sits in the troubleshooting row. No new skill.
- **References and READMEs updated:** references/web-exports.md (two rows), references/web-screen-and-places.md
  (wiring step 3), SKILL.md (troubleshooting row rewritten: no host step from 0.17.1), README.md, web/README.md (block
  `DriveFolder`, "Texts"), CHANGELOG (host step 1 rewritten, new entry, first entry's default corrected).
- **Stale knowledge removed:** "default admin-ui's store", "a chat whose texts are only in `AgentsEnvironment.texts` …
  passes its own, else the counts stay English", "replaces the default, admin-ui's store, for a chat that does not
  load it" and "takes the same keys through the host's `translateFolderCard` when the chat does not load admin-ui's
  store" were rewritten in README.md, web/README.md, web-exports.md, SKILL.md and the CHANGELOG; a grep over `.claude`,
  README.md, web/README.md and `web/src` finds none left. No symbol was renamed or removed.
- **ddd-standards check:** no token, link, secret or setting. Texts only; a host loader's answer is still parsed
  (`parseDriveFolderWidgetFacts()`), the agent-space key read from props or payload is only a cache key and loader
  argument, never a URL or a right.
- **Trigger questions** (fresh-session choice: `ddd-module-clouddrive-specialist`, routed to references/web-exports.md
  and web/README.md):
  - "Our chat is in Romanian but the drive folder card in it says '7 files'. What do we have to wire?" (nothing with
    `AgentsEnvironment.texts` set from 0.17.1; translate `%count% file` / `%count% folder` with `one` / `other` and
    re-run the export)
  - "How do I force the folder card to use our own translator instead of the chat's?" (`registerCloudDriveCanvases({
    translateFolderCard })` / `createDriveFolderConversationWidget({ translate })`)
  - "One `loadFolderFacts` for all our locations: how does it know which location a card belongs to?"
    (`DriveFolderFactsLoaderInput.agentSpaceKey` under `widgetSelfHydrationKeyFieldName`, plus `folderId`)

## Review findings

Fixed in this pass:

- **Default translation (A):** see the design fix above.
- **CHANGELOG:** the first entry named admin-ui's store as the default; corrected to point at the new order.

Checked, no defect (B):

- **Cache key:** `<reference>|<agentSpaceKey or empty>` in both `loadDriveFolderFactsOnce()` and the widget's
  `loadKey`; the reference carries the store (`drive/…` vs `external/…`), so ids of the two stores never collide; a
  markdown attribute (string `"7"`) and a payload number `7` give the same key, the same space; `null` and no field both
  key as empty. Per loader through the `WeakMap`, so two hosts' loaders never share answers.
- **Prop, then payload:** `driveFolderAgentSpaceKeyOf()` reads the prop under `getWidgetSelfHydrationKeyFieldName()`
  first (markdown attributes are spread as props, per ddd-agents' `BaseConversationWidgetProps`), then the payload
  field; blank strings, non-finite numbers, objects and broken JSON give `null` (tests).
- **Old-style loaders:** the input extends `DriveFolderWidgetFields`, so a 0.17 loader reading `reference`,
  `driveNodeId`, … works unchanged; a 0.17 caller of `loadDriveFolderFactsOnce(loader, folder)` with a bare folder is
  built into an input with `agentSpaceKey: null` (test). `folderId` falls back to 0 only for a folder naming neither
  id, which `parseDriveFolderWidgetPayload()` never yields.

Open (not fixed here):

- The chat path has two plural categories (ddd-agents' convention); a ddd-agents text function with a `count` or ICU
  support would let the card pass full plurals there too.

## Checks

- `php -l` over src, config, tests: clean; `vendor/bin/phpunit`: 628 tests OK (76 skipped, server-backed and
  version-bound); `php vendor/bin/ddd-server-messages build --check`: 89 messages, 0 problems.
- `web/`: `pnpm typecheck` clean; `pnpm test` 309 tests OK; `pnpm i18n:check` 231 keys OK (0 without a hint);
  `pnpm build` OK.
- `vendor/bin/ddd-knowledge-check release --since v0.17.0 --dir .`: 11 of 11 new symbols named, 839 symbols and 21
  links checked, 0 findings; the only complaint is the version (`composer.json` still 0.17.0 before the bump).
