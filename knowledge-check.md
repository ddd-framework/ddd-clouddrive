# Knowledge check 0.13.1

Version: 0.13.1
Since: v0.13.0

## Changelog entries

- **Fixed: a debug kernel mounts the drive again** (`CloudDriveAgentDriveStoreService::addSpaceMountsOfCall()` hands `ObjectSet::add()` a variable; the source test `ObjectSetAddTakesVariablesTest`) — no host step, no behaviour change in production kernels; the rule itself (the by-reference set methods take variables) is Core's: Core skill `ddd-database-schema-diff-specialist` troubleshooting row "Only variables can be passed by reference", Core skill `ddd-issues-log-specialist` references/admin-error-detail.md (`add()` takes a variable). The clouddrive skill needs no entry: it documents the package's hooks and contracts, not Core's set API; the symptom "(no drive mounted)" in a debug kernel is named by the CHANGELOG

## New symbols

| Symbol | Where its knowledge lives |
|---|---|
| none (a fix inside an existing method and a source test; no public symbol added, renamed or removed) | CHANGELOG 0.13.1 |

## Knowledge pass (a fresh session, not the one that built the change)

- Skills new or updated, their `description` triggers: none. `ddd-module-clouddrive-specialist` is unchanged; a convention note there would repeat a Core rule that applies to every package, not to the drive
- References and READMEs updated: none; CHANGELOG "Unreleased" names the symptom, the cause and the source test
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): none. No symbol renamed or removed; the README and the skill describe `addSpaceMountsOfCall()` / `buildSpaceMountOfCall()` by behaviour, which is unchanged
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "Since clouddrive 0.13.0 the agent says '(no drive mounted)' on the dev workspace, production mounts the drive fine" picks `ddd-module-clouddrive-specialist` (references/agent-part.md; the CHANGELOG 0.13.1 entry names the cause)
  - "`Only variables should be passed by reference` from `$set->add($this->build…())`" picks `ddd-entity-specialist` / `ddd-database-schema-diff-specialist` (Core: assign to a variable first)

## Open points

- `ObjectSetAddTakesVariablesTest` checks one source line at a time and only `->add(`: it misses a call on a property chain (`$this->service->build()`), a nullsafe call, a call on a named class (`Foo::create()`), a closure call (`$factory()`), `clone`, `??` / ternary expressions, any argument after the first, a call that breaks its arguments onto the next line, and the other by-reference methods (`remove()`, `replace()`, `contains()`, `containsOneOf()`, `updateByUniqueKey()`, `mergeFromOtherSet()`, `addChildren()`, `setParent()`). It would flag `DateTime::add(new DateInterval(…))` and commented-out code. A token-based scan closes all of these; today `src/` has no such call (checked token-based), so this is hardening, not a bug.
- Core: the rule lives only in a schema-diff troubleshooting row, which points to an AGENTS.md section ("by-ref `add()` pattern") that does not exist; `ddd-entity-specialist` does not state it. A Core docs fix, not a clouddrive one.
- Docblocks in `src/` name the server version as "before 0.13" (the client's version); the server that sends the fields is 0.4.0. Wording only, no behaviour (carried over from 0.13.0).
- The origin filter is not offered by the npm screen's filter bar yet; `DriveListFilters.origins` is sent by `children` and `search` only (carried over from 0.13.0).
