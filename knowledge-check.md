# Knowledge check 2.19.0

Version: 2.19.0
Since: v2.18.0

## Changelog entries

- **feat: `CloudDrive.settings.search.queryTranslation.reasoningEffort`** (default null): the reasoning effort of the query translation's model (`none`, `minimal`, `low`, `medium`, `high`, `xhigh`; `ArgusDriveQueryTranslation::REASONING_EFFORT_SETTING_PATH`). Null keeps the model's default; an unknown value is logged once and ignored, never failing the search. Read through the effort hook of `mgamadeus/ddd-ai` 4.6.0 (suggested version raised to ^4.6); with an older ddd-ai the setting has no effect. — skill `ddd-module-clouddrive-specialist` › references/external-drives-and-search.md › "Query translation by the host" (with the feature); SKILL.md troubleshooting row "the query translation on a reasoning model … is slow or costly" (new in this pass); `config/app/CloudDrive/settings.php` (commented default); `composer.json` suggest (ddd-ai ^4.6)
- Nothing changes by default. A host that translates with a reasoning model sets e.g. `'model' => 'OPENAI.GPT6_LUNA'` and `'reasoningEffort' => 'none'` under `search.queryTranslation` in its `config/app/CloudDrive/settings.php` (or a stage file), and updates `mgamadeus/ddd-ai` to 4.6.0 or later. No code, no subclass. — same reference and troubleshooting row (host config, ddd-ai 4.6.0 or later); the mechanism itself: ddd-ai skill `ddd-module-ai-specialist` › "Effort as a host setting"

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `ArgusDriveQueryTranslation::REASONING_EFFORT_SETTING_PATH` | src/Domain/CloudDrive/Repo/Argus/Search/QueryTranslation/ArgusDriveQueryTranslation.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |

## Knowledge pass (a fresh session, not the one that built the change)

Checked by a session that did not build the change, over `git show 53a37af` (the only commit since v2.18.0 at the
time of the pass), `## Unreleased`, the skill, its reference, the README and `config/app/CloudDrive/settings.php`.

- **Code against docs (checked):** `ArgusDriveQueryTranslation` overrides ddd-ai's protected
  `getReasoningEffortSettingPath()` with `REASONING_EFFORT_SETTING_PATH`
  (`CloudDrive.settings.search.queryTranslation.reasoningEffort`); the default in `settings.php` is null, so nothing
  changes by default. With ddd-ai below 4.6.0 the method is an unused extra (the trait never calls it) and the model's
  default applies, as the changelog and the reference say. Validation, normalisation and the log-once of an unknown
  value live in ddd-ai (`resolveReasoningEffort()`, its 4.6.0 pass). `DriveSearchQueryTranslationService`'s class
  doc names the key. Matches the reference and changelog.
- **ddd-standards:** a setting in config (`Config::getSetting()` through ddd-ai, stage files apply), no env variable,
  no token or secret.
- **Code rules:** no `private` / `final`; no new array surface.
- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-specialist` — reference
  "Query translation by the host" (with the feature) and a new troubleshooting row in SKILL.md (this pass). The
  description already routes "file search (query translation …)"; at 1,015 characters it has no room for more and
  needs none.
- References and READMEs updated: references/external-drives-and-search.md, SKILL.md (troubleshooting), CHANGELOG.md.
  The README teaches no query-translation settings (the reference does); web/README.md only the rest time, unchanged.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): none. ddd-ai 4.6.0's
  skill names "the drive's query translation in `mgamadeus/ddd-clouddrive`" as a user of the hook: consistent.
- Server messages: unchanged (93 messages, 0 problems).
- Version fields of the release: `composer.json` and `web/package.json` `version`.

## Trigger questions

| Question | Skill picked |
|---|---|
| "The drive search translates queries with a reasoning model and the translated hits come late; can we lower the model's reasoning effort?" | `ddd-module-clouddrive-specialist` ("file search (query translation …)" → troubleshooting row → references/external-drives-and-search.md › "Query translation by the host": `search.queryTranslation.reasoningEffort`, ddd-ai 4.6.0 or later) |
| "We set `reasoningEffort` for the drive's query translation but the request still carries no effort; why?" | `ddd-module-clouddrive-specialist` (same row: ddd-ai below 4.6.0 ignores it, an unknown value is logged once and ignored, the effort goes only to a model with `isReasoningModel`) |
