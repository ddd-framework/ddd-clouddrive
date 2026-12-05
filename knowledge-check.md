# Knowledge check 0.12.1

Version: 0.12.1
Since: v0.12.0

## Changelog entries

- **Fixed: renaming a record that names drive spaces threw after the save** (`DriveSpaceTitlesService::dispatchTitleRefresh()` dispatches on `messenger.default_bus`, `DriveSpaceTitlesService::MESSAGE_BUS_SERVICE_ID`, seam `getMessageBus()`; a host's public `MessageBusInterface` alias can go) — references/anchored-spaces.md step 6 (the bus and `MESSAGE_BUS_SERVICE_ID`); README.md "Anchored spaces", row "renames follow" (`RefreshDriveSpaceTitlesMessage` on `messenger.default_bus`); SKILL.md troubleshooting row "saving a renamed record throws `ServiceNotFoundException`" and the description trigger "a rename throws ServiceNotFoundException"
- **Fixed: a save that only wrote a Translatable name back in another key order counted as a rename** (`readLabelColumnsOfRecord()` compares JSON values by content, `buildComparableLabelColumns()`) — references/anchored-spaces.md step 6 (JSON column compared by content); README.md "Anchored spaces", row "renames follow"; SKILL.md troubleshooting row (a status change that sends a refresh)

## New symbols

| Symbol | Where its knowledge lives |
|---|---|
| `DriveSpaceTitlesService::MESSAGE_BUS_SERVICE_ID` (constant) | references/anchored-spaces.md step 6; SKILL.md troubleshooting; README.md "Anchored spaces" (`messenger.default_bus`) |
| `DriveSpaceTitlesService::buildComparableLabelColumns()` (static method) | references/anchored-spaces.md step 6; README.md "Anchored spaces", row "renames follow"; SKILL.md troubleshooting |
| `DriveSpaceTitlesService::getMessageBus()` (protected seam) | SKILL.md troubleshooting |

## Knowledge pass (a fresh session, not the one that built the change)

- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-specialist` — description adds "a rename throws ServiceNotFoundException" (990 characters, quoted, no `#`); new troubleshooting row for the `ServiceNotFoundException` after a rename and the JSON comparison; the imports table row for PERSONAL files now says the flow rule decides (Core's audience rule refuses, Core's default allows from ddd 3.55.0)
- References and READMEs updated: references/anchored-spaces.md step 6 (bus, `MESSAGE_BUS_SERVICE_ID`, `buildComparableLabelColumns()`); README.md "Anchored spaces" row "renames follow"; README.md "File source" audience table (a PERSONAL file is copied where the application's flow rule allows it, `decideFileFlowWithinItsAudience()` does not)
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): no text told hosts to fetch `MessageBusInterface` through `getService()`, none said the label columns are compared as raw text; SKILL.md imports table "a PERSONAL file into a shared space → a refused line" contradicted Core's permissive default from ddd 3.55.0 and now names the rule that refuses it; README "never copied into another store" was already corrected by the docs commit
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "Saving a renamed World stores it but answers 500 with `ServiceNotFoundException` for `MessageBusInterface` from `DriveSpaceTitlesService`" picks `ddd-module-clouddrive-specialist`
  - "Every status change of a campaign sends a drive space title refresh although its name did not change" picks `ddd-module-clouddrive-specialist`
