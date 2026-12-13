# Knowledge check 2.11.1

Version: 2.11.1
Since: v2.11.0

## Changelog entries

- **fix: query translation after the response never started (2.11.0).** The cache answers a missing key with `false`, which the in-flight check read as "another request asks the model": every new query stayed `queryTranslationPending`, the model was never asked and each search waited `deadlineMilliseconds`. `DriveSearchQueryTranslationService` now reads a miss as null (new protected seam `readValueFromCache()`); the test double answers a miss with `false` like the real cache. — `references/external-drives-and-search.md` › "Query translation by the host" (seams list: `readValueFromCache()` = the cache's own answer, `readCachedValue()` turns a miss into null, an override answers a miss with `false`; the 2.11.0 symptom); SKILL.md troubleshooting row "every new query stays `queryTranslationPending`" (this pass)

## New symbols

None public: `readValueFromCache()` is protected (named in the seams list anyway).

## Knowledge pass (a fresh session, not the one that built the change)

- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-specialist` updated (one troubleshooting
  row, the seams list); the description already names "file search (query translation, …)" and stays unchanged.
- References and READMEs updated: `references/external-drives-and-search.md` (seams list). README.md and web/README.md
  do not describe the cache read; no change needed.
- Stale knowledge removed: nothing in the skill or reference contradicts the fix; the 2.11.0 description of the pending
  translation and the in-flight mark holds as written (it now works as documented).
- ddd-standards: no new setting, env variable, token or secret; the cache is the framework `Cache`.

## Trigger questions

| Question | Skill picked |
|---|---|
| "After updating to ddd-clouddrive 2.11.0 every new drive search answers `queryTranslationPending: true`, the AI log shows no translation call and translated hits never come: why?" | `ddd-module-clouddrive-specialist` ("query translation" → SKILL.md troubleshooting row → fixed in 2.11.1; `references/external-drives-and-search.md` › Query translation by the host) |
