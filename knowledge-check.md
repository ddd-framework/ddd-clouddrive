# Knowledge check 2.15.0

Version: 2.15.0
Since: v2.14.1

## Changelog entries

- The screen hook passes the search answer's `originalQueryHadNoHits`, `orderedBy`, `bestMeaningSimilarity` / `meaningSimilarityAtRank5`, and each hit's `translatedTerm` and `meaningSimilarity` (the file manager draws "Showing results for X · Search for Y instead", "Newest first" and "via translation: eye" from admin-ui 0.22.0). — `references/web-screen-and-places.md` file search bullet (build commit: each hit carries `translatedTerm` and `meaningSimilarity`, each answer `originalQueryHadNoHits`, `orderedBy` and the similarities; this pass: the paragraph on the raw answers no longer says "types only" and names admin-ui 0.22.0 as the screen that draws them); web/README.md file search paragraph (this pass)
- `literalQuery` on the request ("Search for X instead") sends `literalQuery` without `recognizeFilters` and with `autoCorrect=false`. — `references/web-screen-and-places.md` file search bullet (build commit); web/README.md file search paragraph (this pass); the request side (`DriveSearchRequest::$literalQuery`) already in `references/external-drives-and-search.md`
- Counts the service skipped under load (`skippedStages` PLACE_COUNTS / FACETS) are never shown; the hook asks them once more quietly (one hit) and lays them over the answer (`driveSearchSkipped()`, `driveSearchSkippedCounts()`, `driveFileSearchCountsArgOf()`, `driveFileSearchCountsOverlayOf()`). A lower bound of another place is now a counter with `countIsAtLeast` (`50+`). — `references/web-screen-and-places.md` file search bullet (build commit: the four helpers, "a lower bound is a counter with `countIsAtLeast`" replacing "a lower bound is no counter"); web/README.md (this pass); `skippedStages` itself already in SKILL.md troubleshooting and `references/external-drives-and-search.md`
- A type or time filter without words is asked on the connected drives too (`query=`); before, that tab never answered. — `references/web-screen-and-places.md` file search bullet (build commit: "a filter without words is asked in every place, connected drives included"); web/README.md (this pass)
- A failed search's text goes to `errorDetail` (shown only behind an admin's "Details"), no longer to `note`. — `references/web-screen-and-places.md` file search bullet (build commit; this pass: the place sentence "a failing drive … its note and Retry stand at the list" now names `errorDetail`); web/README.md (this pass)
- **Addendum** `DriveTextRange::$start`, `DriveTextRange::$length` and `DriveSearchPassage::$passage` carry `#[Required]` (a generated SDK types them as required). — `references/external-drives-and-search.md` highlights row and "Further answer fields" (this addendum); web/README.md file search paragraph (this addendum)
- **Addendum** `DriveNodeListItem::$isReadByOcr` is `?bool`, null by default; false only when the service read the text. — `references/external-drives-and-search.md` "Read by OCR" paragraph (build commit: null = not known, past the passage limit); web/README.md file search paragraph (this addendum: only false means "no scan"); `web/src/types.ts` was `boolean | null` already
- **Addendum** (no changelog entry, `chore(web)`) the peer range of `@mgamadeus/ddd-admin-ui` is `>=0.22.0 <1`. — SKILL.md setup step 8 (build commit: 0.22); this addendum: SKILL.md topic row, `references/web-screen-and-places.md` version floors and file search bullet, web/README.md export table (`./screen`, `./canvas`) and file search paragraph no longer name 0.15 / 0.21 as the floor nor "an older admin-ui keeps the search"

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `driveFileSearchCountsArgOf` | web/src/screen/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-screen-and-places.md |
| `driveFileSearchCountsOverlayOf` | web/src/screen/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-screen-and-places.md |
| `driveSearchSkipped` | web/src/screen/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-screen-and-places.md |
| `driveSearchSkippedCounts` | web/src/screen/index.ts | .claude/skills/ddd-module-clouddrive-specialist/references/web-screen-and-places.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-specialist` (reference
  `web-screen-and-places.md`). No new capability area: the description already names the file search and sits at the
  length limit; the SKILL.md topic row of the npm screen already routes the file search hook to the reference.
  Unchanged.
- References and READMEs updated: `references/web-screen-and-places.md` (build commit: the file search bullet; this
  pass: failing drive's text as `errorDetail`, the raw-answer paragraph no longer "types only", from 2.15.0 the hook
  passes the fields and admin-ui 0.22.0 draws them); web/README.md file search paragraph (this pass: the 2.15.0
  behaviour in one sentence). README.md (PHP side) and the other references: no change, the backend routes did not
  change.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): no symbol renamed or
  removed (`hasOnlyFilters` is now exported from `cloudDriveFileSearch.ts` but not from `./screen`). Searched the
  skill, its references, README.md, web/README.md and AGENTS.md for `lower bound`, `isAtLeast`, `note`, `types only`,
  `without words`, `literalQuery`, `skippedStages`, `orderedBy`, `translatedTerm`: "a lower bound is no counter"
  (replaced in the build commit), "its note and Retry stand at the list" and "types only, a screen may say so" /
  "types only, for tuning" (replaced in this pass) were the contradictions. The admin-ui version floor (0.15 in the
  reference and SKILL.md setup step 8, `>=0.15.0 <1` in `web/package.json`) stays: admin-ui 0.22.0 is not on npm at
  this pass, the range raise follows separately; an older admin-ui ignores the new fields.
- Addendum (commits after `2ba0fdb`: isReadByOcr null, admin-ui ^0.22.0, `#[Required]` search parts): searched the
  skill, references, README.md, web/README.md for `isReadByOcr`, `0.15`, `0.21`, `older admin-ui`, `DriveTextRange`,
  `DriveSearchPassage`. Stale and fixed: the admin-ui floors 0.15 / 0.21.0+ (web/README.md export table and file
  search paragraph, `web-screen-and-places.md` floors and file search bullet, SKILL.md topic row) and "an older
  admin-ui ignores `search`" (impossible under the new peer range). The 0.15 floor note of the earlier pass above is
  superseded. Version notes of single features (`≥ 0.13.0`, `≥ 0.15.0` paste, `≥ 0.21.0` canvas) stay as history.
  No place called `isReadByOcr` a plain bool or false past the limit after the build commit.
- ddd-standards: no setting, env variable, token, link or secret; nothing to send back.

## Trigger questions

- "The file manager's search shows 'Showing results for X' but no 'Search for Y instead', and the other places'
  counters are missing when the drive is under load — what does the clouddrive search hook pass?" ->
  `ddd-module-clouddrive-specialist` (`references/web-screen-and-places.md` file search bullet:
  `driveSearchSkippedCounts()`, `driveFileSearchCountsOverlayOf()`, `literalQuery`, admin-ui 0.22.0).
- "A type filter without words on the connected drive tab never answers, and a failed search shows the raw error text
  to every user — where is that handled?" -> `ddd-module-clouddrive-specialist` (file search bullet: a filter without
  words is asked in every place; a failure's text goes to `errorDetail`).
- "The generated TypeScript SDK types `start` / `length` of a search highlight as optional and the drive screen needs a
  mapper — which fields are required?" -> `ddd-module-clouddrive-specialist` (`references/external-drives-and-search.md`
  highlights row: `DriveTextRange` `#[Required]`, `DriveSearchPassage::$passage`).
- "A scanned PDF found by its OCR words shows `isReadByOcr: null` instead of true — is it no scan?" ->
  `ddd-module-clouddrive-specialist` (`references/external-drives-and-search.md` "Read by OCR": null is not known,
  e.g. past the passage limit; false only when the text was read).
