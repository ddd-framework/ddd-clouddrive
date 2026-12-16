# Knowledge check 2.24.1

Version: 2.24.1
Since: v2.24.0

## Changelog entries

- **fix(web): the npm package admits `@mgamadeus/ddd-agents` 3.x.** The optional peer is now `>=0.17.0 <4` (was `<3`), so a host on ddd-agents 3.0.0 installs the drive's web package without a peer conflict. The PHP side already admitted 3.x (`conflict` `<2.19.0`); `require-dev` names `^3.0` beside `^2.26`. ddd-agents 3.0.0 removes the optimisation goals; the drive used none of what it removes: the PHP suite, the web typecheck, tests and build pass against it. Host: nothing to change; update ddd-agents (Composer and npm) and the drive in one step. — web/package.json (`peerDependencies`), composer.json (`require-dev`); README.md › the requirements paragraph ("beside the agent `mgamadeus/ddd-agents` 2.19.0 or newer (2.x and 3.x)", npm peer `>=0.17.0 <4`)

## New symbols

None: no public symbol is new since v2.24.0.

## Knowledge pass (a fresh session, not the one that built the change)

Checked over `git diff v2.24.0..HEAD`, `## Unreleased`, README.md, web/README.md and the skill
`ddd-module-clouddrive-specialist` with its references, against ddd-agents `main` (3.0.0: optimisation goals removed).

- **Version:** 2.24.1, a patch: the npm peer range and the dev constraint admit ddd-agents 3.x; no code and no public
  symbol change, no breaking change for a host.
- **Compatibility checked:** the PHP suite (938 tests, the skipped ones need a drive service or an older ddd-agents)
  passes with ddd-agents `main` in `vendor/`; the web typecheck, the 374 web tests and the build pass with the web
  package of ddd-agents `main` in place of `@mgamadeus/ddd-agents`. The drive imports `.`, `./renderer`, `./widgets` and
  `./admin/chat-widgets` of it, none of which lost an export; no PHP or TypeScript file names a symbol ddd-agents 3.0.0
  removes.
- **Skills new or updated, their `description` triggers:** none needed; the skill names ddd-agents versions only as
  floors of single features ("2.25.2+", "2.26+"), which stay true for 3.x.
- **References and READMEs updated:** README.md (the ddd-agents range of the PHP and the npm side; the stale
  "0.46.0" floor now reads 2.19.0 as `conflict` says). web/README.md names only the floor `≥ 0.17.0`: unchanged.
- **Stale knowledge removed:** no text names the old peer `<3` or "up to 2.x" any more (outside the changelog).
- **Standards (`ddd-standards`):** no token, secret or setting change.
- **Trigger questions (1–2 per feature, a fresh session picks the right skill):**
  - "pnpm warns about an unmet peer `@mgamadeus/ddd-agents` after we moved to 3.0 — which drive version takes it?" →
    `ddd-module-clouddrive-specialist` (README requirements; 2.24.1 admits `<4`).
  - "Does the drive need changes for ddd-agents 3.0.0 (goals removed)?" → `ddd-module-clouddrive-specialist`
    (nothing to change; this knowledge pass and the changelog say so).
