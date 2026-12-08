# Knowledge check 0.17.0

Version: 0.17.0
Since: v0.16.1

## Changelog entries

- **The `DriveFolder` card is styled by the package** (CSS module `DriveFolderConversationWidget.module.css`, shipped as `./styles.css`; `sideEffects` now names `**/*.css`): no hard-coded colour, every colour a role (`--clouddrive-folder-card-open-ring`, `--clouddrive-folder-thumbnail-fill`, `--clouddrive-folder-thumbnail-fg`, `--clouddrive-folder-counts-fg`, with `-card-radius`, `-thumbnail-radius`, `-thumbnail-size`) over the chat's `--agents-*` roles over a mix of the text colour. The `data-slot` attributes are the documented styling API (`drive-folder-card` with `data-open`, `drive-folder-details` new, `drive-folder-thumbnails`, `drive-folder-thumbnail` new, `drive-folder-more` new, `drive-folder-counts`, `drive-folder-glyph`). — references/web-screen-and-places.md ("The chat widgets `DriveFolder` and `DriveLocation`"); references/web-exports.md (`./styles.css` row); web/README.md ("Styles of the chat card", the `./styles.css` row, the Tailwind note); SKILL.md (host duty 8, troubleshooting row "the `DriveFolder` card in the chat shows unstyled"); README.md (npm paragraph); host step 1 of CHANGELOG.md. `driveFolderStyles.test.ts` holds every `data-slot` and role in web/README.md.
- **`registerCloudDriveCanvases` registers only what the host asks for:** options `kinds` (`'folder'`, `'file'`), `widgets` (boolean or names), `storeOpener`; `api` is optional whenever no part needs it (a host's `folderCanvasBody` alone registers the folder canvas, the file canvas is then left out); a kind named without what it needs throws at start-up. The parts as functions of their own; each checks the ddd-agents registry first (`canvasBodies`, `conversationWidgetRegistry`, `readDriveFileCanvasOpener`) and keeps the host's entry, and every call answers a `CloudDriveRegistrationReport` (`registered`, `kept`) instead of nothing. — references/web-screen-and-places.md ("Only some parts"); references/web-exports.md ("Canvas registration, the folder card's fallback and styles"); web/README.md ("Only some parts (hosts with their own routes)"); SKILL.md (map row of the npm screen, host duty 8, troubleshooting row on a duplicate `DriveFolder` / `DriveLocation`); host step 2.
- **An old `DriveFolder` block shows its folder's facts:** a block without counts reads them once per folder through the host's `loadFolderFacts` (`DriveFolderFactsLoader`, `loadDriveFolderFactsOnce()`), else through `api` (the first listing page, `includeSystem=false`; for a connected drive its item, then its children), counted like the tool (`driveFolderFactsOfDriveNodes()`, `driveFolderFactsOfExternalItems()`, `parseDriveFolderWidgetFacts()`). Without both the card stays the bare launcher. — references/web-screen-and-places.md (same section); references/web-exports.md; web/README.md (block `DriveFolder`); SKILL.md (troubleshooting row "an old `DriveFolder` card … shows only the launcher"); host step 3.
- **The store opener serves the references of the owner's own message:** `registerCloudDriveStoreOpener` passes `{ referenceSources: ['drive', 'external'] }` (`CLOUD_DRIVE_OPENER_REFERENCE_SOURCES`) as the third argument of ddd-agents' `registerDriveFileCanvasOpener`, so a file of the owner's message (`drive/812`, `external/412`) opens in the drive's canvas with ddd-agents ≥ 0.38.2. An older ddd-agents ignores the argument (its types name two parameters; the package calls it through a local type with the optional third). — references/web-screen-and-places.md ("Only some parts", last sentences); references/web-exports.md (`CLOUD_DRIVE_OPENER_REFERENCE_SOURCES`); web/README.md (the canvas opener of the store `clouddrive`). The ddd-agents side (`readDriveFileCanvasOpenerOfReference`, `referenceSources`) is documented in ddd-agents 0.38.2.
- **`createDriveLocationConversationWidget`** takes `api` as optional (without it the row names the block's title or folder, else "Drive"). — references/web-screen-and-places.md (exports of `./canvas`); web/README.md (block `DriveLocation`).

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `CLOUD_DRIVE_CANVAS_KIND_NAMES` | web/src/canvas/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-exports.md |
| `CLOUD_DRIVE_OPENER_REFERENCE_SOURCES` | web/src/canvas/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-exports.md |
| `CloudDriveCanvasKindName` | web/src/canvas/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-exports.md |
| `CloudDriveRegistrationReport` | web/src/canvas/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-exports.md |
| `CloudDriveRegistrationSelection` | web/src/canvas/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-exports.md |
| `DRIVE_FOLDER_FACTS_LISTED_ENTRIES` | web/src/canvas/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-exports.md |
| `DRIVE_FOLDER_PICTURE_CONTENT_TYPES` | web/src/canvas/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-exports.md |
| `DriveFolderFactsLoader` | web/src/canvas/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-exports.md |
| `RegisterCloudDriveChatWidgetsOptions` | web/src/canvas/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-exports.md |
| `RegisterCloudDriveFolderCanvasOptions` | web/src/canvas/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-exports.md |
| `driveFolderFactsOfDriveNodes` | web/src/canvas/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-exports.md |
| `driveFolderFactsOfExternalItems` | web/src/canvas/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-exports.md |
| `loadDriveFolderFactsOnce` | web/src/canvas/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-exports.md |
| `parseDriveFolderWidgetFacts` | web/src/canvas/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-exports.md |
| `registerCloudDriveChatWidgets` | web/src/canvas/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-exports.md |
| `registerCloudDriveFileCanvas` | web/src/canvas/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-exports.md |
| `registerCloudDriveFolderCanvas` | web/src/canvas/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-exports.md |
| `registerCloudDriveStoreOpener` | web/src/canvas/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-exports.md |

## Knowledge pass (a fresh session, not the one that built the change)

Done by a session that did not build the change, over `git diff v0.16.1..HEAD` and `## Unreleased`.

- **Skill description:** `ddd-module-clouddrive-specialist` named "chat folder card, canvas" and "a host's own folder
  canvas"; this pass makes the trigger "own canvas parts, an unstyled chat card" and shortens "(writable by place
  level, …)" to "(place levels, …)" to stay within the limit (1,022 characters, limit 1,024, no `#`). No new skill:
  the web package is documented in this skill's references and `web/README.md`.
- **References and READMEs updated by the change:** references/web-screen-and-places.md, references/web-exports.md,
  SKILL.md (map row, host duty 8, three troubleshooting rows), README.md (npm paragraph), web/README.md (entry table,
  Tailwind note, `registerCloudDriveCanvases` section, "Only some parts", "Styles of the chat card").
- **Stale knowledge removed:** the 0.16.1 texts "registers both renderers once", `createDriveLocationConversationWidget({ api, screenRoute })`
  with a required `api`, `registerCloudDriveCanvases({ api, … })` with a required `api` and "a block without facts
  renders as before" were rewritten by the change; a grep over `.claude`, README.md, web/README.md and `web/src` finds
  no text left that says the `DriveFolder` card uses Tailwind (the troubleshooting row names it as history before
  0.17.0) or that `api` is required for the canvas registration (`api: CloudDriveApi` stays required, rightly, in the
  canvas bodies' own options and the screen). This pass corrects one overstatement: web/README.md and the CHANGELOG
  read as if only the screen still needed Tailwind; the canvas bodies (`CloudDriveFileCanvasBody`,
  `CloudDriveFolderCanvasBody`) and the `DriveLocation` row still use Tailwind classes, so the `@source` line stays
  for them. The linked ddd-agents behaviour (`registerDriveFileCanvasOpener(store, opener, { referenceSources })`,
  ddd-agents 0.38.2; `canvasBodies`, `conversationWidgetRegistry`, `readDriveFileCanvasOpener` exported since 0.17.0,
  the web peer floor) exists as described.
- **ddd-standards check:** no token, HMAC, link format, secret or setting. The fallback reads go through the host's
  RTK api under the viewer's rights (no URL of the service in the browser, `includeSystem=false`); a host loader's
  answer is parsed, not trusted (`parseDriveFolderWidgetFacts()`), names of a connected drive are shown with `<U+…>`
  for unsafe characters (`escapeUnsafeNameCharacters`, the pattern of `DriveNode::ESCAPED_NAME_CHARACTERS_PATTERN`);
  thumbnails load with `referrerPolicy="no-referrer"` as before. The stylesheet holds no colour literal (test).
- **Trigger questions** (fresh-session choice: `ddd-module-clouddrive-specialist`, routed to
  references/web-screen-and-places.md and web/README.md):
  - "After the update the DriveFolder card in the agent chat looks unstyled — no thumbnail tiles, no ring." (import
    `@mgamadeus/ddd-clouddrive/styles.css`)
  - "Our app has its own drive routes; how do I register only the folder canvas with our own body and no file
    canvas?" (`registerCloudDriveCanvases({ folderCanvasBody, kinds: ['folder'] })` or
    `registerCloudDriveFolderCanvas({ folderCanvasBody })`, no `api` needed)
  - "`registerConversationWidgets` throws a duplicate widget name `DriveFolder` at start-up." (register the host's
    widget first, the package keeps it, or pass `widgets: ['DriveLocation']`)
  - "An old DriveFolder card from last month shows only the launcher, no counts." (`api` or `loadFolderFacts`)
- **Checks:** `php -l` over src, config, tests clean; `vendor/bin/phpunit` 628 tests OK (76 skipped, server-backed and
  version-bound); `ddd-server-messages build --check` 89 messages, 0 problems; `web/`: `pnpm typecheck` clean,
  `pnpm test` 292 tests OK, `pnpm i18n:check` 227 keys OK, `pnpm build` OK (every exports target, `./styles.css`
  included); `pnpm pack`: the tarball holds `dist/styles.css`, `scripts/check-package.mjs` over the extracted package
  passes, and `@mgamadeus/ddd-clouddrive/styles.css`, `/canvas`, `/pure`, `/i18n-keys.json` resolve through
  `exports` (the npm consumer install of the release workflow needs the network and was not run);
  `ddd-knowledge-check release --since v0.16.1`: 18 of 18 new symbols named, 0 findings besides the version before
  the bump.

## Review findings

Fixed in this pass (documentation only, no code defect found):

- CHANGELOG host step 1 now says the required `styles.css` import is why 0.17.0 is a minor, and that the canvas bodies
  and the `DriveLocation` row still use Tailwind (the `@source` line stays); web/README.md says the same.

Checked, no defect:

- **A call without the new options:** `resolveCloudDriveRegistrationPlan({}, { hasApi: true })` registers both kinds,
  both widgets and the opener, as before (test); a second call replaces the package's own canvas bodies and opener
  (marked by `markRegisteredByPackage()`, the host's `folderCanvasBody` wrapped so it is never marked) and keeps its
  widgets, as the old `areWidgetsRegistered` flag did. Only change for such a host: a canvas body or opener it
  registered BEFORE the call is now kept instead of overwritten (intended, documented), and the card needs the
  stylesheet.
- **Return type void → `CloudDriveRegistrationReport`:** a caller that ignored the result compiles and behaves as
  before; no caller can have depended on `undefined`.
- **Fallback facts:** a loader is asked once per folder reference and loader (`WeakMap` → `Map` of promises, shared by
  concurrent cards); a throw or a wrong shape becomes `null` and is kept, so it is not retried per render; the api path
  is cached by RTK Query per folder; nothing loads for a block with facts, and nothing without a loader or an api
  (the hook is only called when `api !== null`, constant for the widget's life). A stale answer after the folder
  changed is dropped (`isCurrent`, reference compare).
- **`package.json`:** `"./styles.css": "./dist/styles.css"` (a plain string target, resolved by Node and bundlers);
  `sideEffects: ["**/*.css"]` keeps the JavaScript tree-shakable and stops a bundler from dropping a CSS import. The
  built JavaScript does not import the CSS itself (esbuild writes `dist/canvas/index.css` beside the entry, gathered
  into `dist/styles.css`), so the host's import is the only way in, as documented.
- **`referenceSources` with an older ddd-agents:** its `registerDriveFileCanvasOpener` is `(store, opener) => …` (0.17.0
  checked) and ignores a third argument; the local type only widens the call. `readDriveFileCanvasOpener`,
  `canvasBodies` and `conversationWidgetRegistry` exist from 0.17.0, the peer floor.

Open (not fixed here):

- The tarball also carries `dist/canvas/index.css` (+ map), the per-entry copy that `styles.css` gathers; harmless (no
  export names it), could be removed by `copy-styles.mjs` later.
