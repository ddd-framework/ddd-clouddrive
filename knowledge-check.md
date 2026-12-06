# Knowledge check 0.14.1

Version: 0.14.1
Since: v0.14.0

## Changelog entries

- **Changed: the drive screen takes pasted files and whole folders** through `FileManager` of
  `@mgamadeus/ddd-admin-ui` 0.15.0 (paste with ⌘ / Ctrl+V, a dropped folder with its subfolders, "Upload folder");
  no code of this package changes, folders go through the adapter's existing `createFolder`, files through the
  existing upload — CHANGELOG.md; web/README.md › Drive screen (new bullet); skill `ddd-module-clouddrive-specialist`
  › references/web-screen-and-places.md (bullet "Pasted files and folders")
- **Changed: `@mgamadeus/ddd-admin-ui` floor** (`web/package.json` peer `>=0.15.0 <1`, was `>=0.14.0 <1`;
  devDependency `^0.15.0`, was `^0.14.0`; `web/pnpm-workspace.yaml` release-age exclusion adds 0.15.0) — CHANGELOG.md;
  web/README.md entry table (`./screen` and `./canvas` peers ≥ 0.15.0); SKILL.md Host duties step 8 (admin-ui 0.15);
  references/web-screen-and-places.md (Version floors 0.15)
- **Tests:** three integration tests follow current APIs (eval scope with its owner account, the request DTO of
  `listDriveSpaces()`, the three-part feed epoch) — CHANGELOG.md; no doc needed (test code only)

## New symbols

None.

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a session that did not build the change, reading `git diff v0.14.0..HEAD` (CHANGELOG.md, three
  integration tests, web/package.json, web/pnpm-lock.yaml, web/pnpm-workspace.yaml) and grepping the repository
  outside vendor/ and node_modules/ (README.md, web/README.md, AGENTS.md, `.claude/skills/` with its references, the
  agent skill files under `config/app/AI/Skills/`, docs/) for the admin-ui floor and for paste / folder intake.
- CHANGELOG against the diff: the two web entries match `web/package.json`; the integration-test fixes had no entry,
  one added under `## Unreleased` ("Tests").
- Stale knowledge: four fixed — SKILL.md step 8 and references/web-screen-and-places.md named the admin-ui floor 0.13;
  web/README.md named no floor for `./screen` and ≥ 0.11.0 for `./canvas`; all now say 0.15. The paste and folder
  intake was documented in the CHANGELOG only; web/README.md › Drive screen and references/web-screen-and-places.md
  now describe it (folders through `createFolder` / `useCreateDriveFolderMutation`, files through the upload, folders
  refused in a link tab, in a filtered list and beyond `maxFolderDepth`, as admin-ui 0.15.0 documents). Left as is on
  purpose: web/README.md's "`FileViewer` … (≥ 0.13.0)" (the feature's own floor) and the CHANGELOG history.
- Verified: admin-ui 0.15.0 changes nothing for an adapter (its CHANGELOG: folders use `createFolder`, uploads
  `upload`); the installed web dependencies are admin-ui 0.15.0 and ddd-agents 0.17.0. ddd-agents 0.23.0 adds the web
  icon name `folder` (breaking only for an `Icon` replacement that maps every `AgentsIconName` exhaustively): `web/src`
  imports no `AgentsIconName`, `AGENTS_ICON_NAMES` or `Icon` of `@mgamadeus/ddd-agents` and keeps no
  `Record<AgentsIconName, …>`; it uses `AgentsLink`, the renderer and widget helpers and the `DriveFileCard` types, so
  the peer range `>=0.17.0 <1` stays correct beside 0.23.
- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-specialist` (step 8 floor, reference
  bullet); no new trigger needed, "upload" and the drive screen already route here.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "Pasting a screenshot into the drive screen does nothing" picks `ddd-module-clouddrive-specialist`
    (references/web-screen-and-places.md: needs admin-ui 0.15.0 and clouddrive 0.14.1)
  - "Can I drop a whole folder with subfolders into the drive?" picks `ddd-module-clouddrive-specialist` (yes, from
    0.14.1 with admin-ui 0.15.0; folders through `createFolder`)
  - "pnpm reports an unmet peer @mgamadeus/ddd-admin-ui after the clouddrive update" picks
    `ddd-module-clouddrive-specialist` (step 8: admin-ui 0.15)

## Open points

- The integration suite was not run in this pass (drive server and database needed); the three test fixes address
  the stale tests named as open in the 0.14.0 pass.
- `DriveContentStreamsService::createContentStreamResponse()` turns a missing, short or public `JWT_HASH_KEY` into an
  `InternalErrorException` (500) on every content fetch; a health check of the key would surface it before the first
  download (carried over from 0.14.0).
- The drive service (mgamadeus/ddd-clouddrive-server) still signs its own delivery and upload tokens with its own HMAC
  format (carried over from 0.14.0).
- The origin filter is not offered by the npm screen's filter bar yet; `DriveListFilters.origins` is sent by
  `children` and `search` only (carried over from 0.13.0).
