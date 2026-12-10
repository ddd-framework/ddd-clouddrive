# Knowledge check 1.0.3

Version: 1.0.3
Since: v1.0.2

## Changelog entries

- fix(web): the optional peer range of `@mgamadeus/ddd-agents` admits the 1.x line (`>=0.17.0 <2`); with ddd-agents 1.x installed, npm refused the old `<1` range. Host steps: none. — README "Install" (the npm side takes `@mgamadeus/ddd-agents` 0.17 or newer up to 1.x); `ddd-module-clouddrive-specialist` SKILL.md step 8 (Frontend: for `./canvas` 0.17 up to 1.x); web/README.md and `references/web-screen-and-places.md` name the floor 0.17.0, which stays.

## New symbols

None: no public symbol is new since v1.0.2.

## Knowledge pass (a fresh session, not the one that built the change)

Done by a session that did not build the change, over `git diff v1.0.2..HEAD` and `## Unreleased`.

- **The widened range is true:** every name the web code imports from `@mgamadeus/ddd-agents` exists in the public
  API of 1.1.4 (`web/public-api.json` of ddd-agents, values and types; 30 names): `.` `registerCanvasKind`,
  `registerConversationWidgets`, `registerDriveFileCanvasOpener`, the types `ConversationWidgetEntry`,
  `DriveFileCanvasOpener`, `DriveFileCard`, `DriveFileCardsSource`, `DriveFileContent`, `DriveFilesRequest`;
  `./renderer` `canvasBodies`, `canvasInstanceIdForReference`, `conversationWidgetRegistry`, `messageAnchor`,
  `referenceOfCanvasInstanceId`, `registerComposedNodeSchemaPart`, `sameCanvasIdentity`, `useCanvasLabel`,
  `useCanvasTitleSlot`, `useConversationWidgetContext`, the types `CanvasBodyProps`, `PayloadConversationWidgetProps`;
  `./provider` `AgentsLink`, `DEFAULT_AGENTS_TEXTS`, `getWidgetSelfHydrationKeyFieldName`, `useAgentsTexts`;
  `./widgets` `CanvasLauncherWidget`, `WidgetListRow`, `WidgetSurface`, `readDriveFileCanvasOpener`,
  `safeDriveFileOpenLink`. Signatures checked by the typecheck against 1.1.4 (below).
- **Changes in this pass (own commits):**
  - `chore(web)`: the devDependency `@mgamadeus/ddd-agents` moved from `^0.17.0` to `^1.1.4` (lockfile and the
    package's `minimumReleaseAgeExclude` entry updated), so typecheck and tests run against the line the range now
    admits. The peer floor stays `>=0.17.0`.
  - docs: README "Install" read as if the npm side were held at ddd-agents 0.17; it now names 0.17 up to 1.x and
    the peer range. SKILL.md step 8 the same.
- **Gates:** web typecheck green and web tests green (309 tests) against `@mgamadeus/ddd-agents` 1.1.4;
  `ddd-knowledge-check release --since v1.0.2` green with the four version fields (`composer.json`, `web/package.json`,
  `web/i18n-keys.json`, SKILL.md `metadata.version`) set to 1.0.3 for the run and restored afterwards; `pnpm -s
  i18n:check` green with the same temporary versions. No PHP change, the PHP suites were not run.
- **Skills new or updated, their `description` triggers:** `ddd-module-clouddrive-specialist` updated (step 8 only);
  its description already carries "npm screen", "canvas" and "wiring agent", which route a peer-range question. No
  new skill.
- **References and READMEs updated:** README "Install". web/README.md and `references/web-screen-and-places.md`
  state floors (≥ 0.17.0) that still hold; no change.
- **Stale knowledge removed:** the README's "keeps `@mgamadeus/ddd-agents` 0.17". Nothing renamed or removed.
- **ddd-standards:** no concern of a standard touched (a manifest range only).
- **Trigger questions:**
  - "npm refuses to install `@mgamadeus/ddd-clouddrive` beside `@mgamadeus/ddd-agents` 1.1 (peer conflict)." →
    `ddd-module-clouddrive-specialist` (step 8 Frontend): from 1.0.3 the peer admits 0.17 up to 1.x.
  - "Which ddd-agents npm versions does the clouddrive canvas work with?" → `ddd-module-clouddrive-specialist` › step 8
    and `references/web-screen-and-places.md` (floor 0.17, `registerComposedNodeSchemaPart()`), README "Install".
