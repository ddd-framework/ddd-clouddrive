# Knowledge check 1.0.7

Version: 1.0.7
Since: v1.0.6

## Changelog entries

- **Compatibility:** works beside `mgamadeus/ddd-agents` 2.0 (Composer dev range `^1.0 || ^2.0`, npm peer range of
  `@mgamadeus/ddd-agents` `>=0.17.0 <3`, still optional) — README.md (requirements paragraph: "the npm side takes
  `@mgamadeus/ddd-agents` 0.17 or newer up to 2.x, an optional peer `>=0.17.0 <3`");
  `.claude/skills/ddd-module-clouddrive-specialist/SKILL.md` › Installation step 8 (Frontend: `./canvas` needs
  `@mgamadeus/ddd-agents` 0.17 up to 2.x); `web/package.json` `peerDependencies`; `composer.json` `require-dev`.
  The Composer `conflict` (`<0.46.0`) has no upper bound and stays.
- **docs:** the ranges above in README and skill.

## New symbols

None: no PHP or TypeScript symbol changed since v1.0.6 (only `composer.json`, `web/package.json`, `CHANGELOG.md` and
Markdown).

## Knowledge pass (a fresh session, not the one that built the change)

Checked by a session that did not build the change, over `git diff v1.0.6..HEAD` (`composer.json`,
`web/package.json`, CHANGELOG) and every place the knowledge names an agents range.

- **Review:** README said the npm side takes ddd-agents "up to 1.x, an optional peer `>=0.17.0 <2`" and the skill's
  installation step 8 "0.17 up to 1.x": both contradicted the new peer range; now 2.x / `<3`. Other mentions name
  floors only (0.17.0, 0.22.0, 0.46.0 in `web/README.md`, `references/agent-part.md`,
  `references/web-screen-and-places.md`, the Composer `suggest` text) and still hold. The devDependency
  `@mgamadeus/ddd-agents` `^1.1.4` (build and tests) is unchanged; that the drive uses nothing 2.0 removed is the
  changelog's claim, not re-run here against 2.0.
- **Version fields of the release:** `composer.json`, `web/package.json`, `web/i18n-keys.json`, SKILL.md
  `metadata.version`.
- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-specialist` updated (step 8); description
  unchanged; no new skill.
- References and READMEs updated: README.md; CHANGELOG.md.
- Stale knowledge removed: the npm range "up to 1.x" / `<2`; nothing renamed or removed.
- **ddd-standards:** no concern of a standard touched (dependency ranges only).
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "Does `@mgamadeus/ddd-clouddrive/canvas` work with `@mgamadeus/ddd-agents` 2.x, or does npm report a peer
    conflict?" → `ddd-module-clouddrive-specialist` (installation step 8), README requirements.
  - "Can the host move to ddd-agents 2.0 while keeping ddd-clouddrive 1.0?" → `ddd-module-clouddrive-specialist`
    (installation), CHANGELOG 1.0.7.
