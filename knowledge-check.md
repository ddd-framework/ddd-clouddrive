# Knowledge check 0.14.0

Version: 0.14.0
Since: v0.13.1

## Changelog entries

- **Breaking: content URLs are purpose JWTs of Core's `JWTPayload`** (`DriveContentTokensService::PURPOSE_CONTENT`, `PURPOSE_EXTERNAL`, `PURPOSE_ARCHIVE`; `CLOUDDRIVE_CONTENT_TOKEN_SECRET` gone, base key `JWT_HASH_KEY`, route requirement of `{contentToken}` widened to three segments) — host steps in the CHANGELOG (Core 3.59.0, `JWT_HASH_KEY` at least 16 characters, the same on every pod, a secret and no public key, remove the old env, open links fail once); README › Configuration (env table row `JWT_HASH_KEY`) and › Downloads (`TOKEN_EXPIRED` vs `TOKEN_INVALID`), README › Upgrade from 0.9 step 6, AGENTS.md › Bytes, skill `ddd-module-clouddrive-specialist` › Host duties step 2 and two troubleshooting rows, docs/client-scope-ledger.md. The standard itself is Core's: skill `ddd-standards` › references/signed-tokens.md

## New symbols

| Symbol | Where its knowledge lives |
|---|---|
| `DriveContentTokensService::PURPOSE_CONTENT` | CHANGELOG 0.14.0; README › Configuration; skill `ddd-module-clouddrive-specialist` › Host duties (as `clouddrive.content`) |
| `DriveContentTokensService::PURPOSE_EXTERNAL` | CHANGELOG 0.14.0; README › Configuration; skill › Host duties (as `clouddrive.external`) |
| `DriveContentTokensService::PURPOSE_ARCHIVE` | CHANGELOG 0.14.0; README › Configuration; skill › Host duties (as `clouddrive.archive`) |
| removed: `DriveContentTokensService::SECRET_ENV_NAME`, `KEY_CONTEXT`, `MIN_SECRET_LENGTH` | CHANGELOG 0.14.0 (named as removed); no other doc names them |

## Knowledge pass (a fresh session, not the one that built the change)

- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-specialist` (Host duties step 2: `JWT_HASH_KEY` a secret, never a public key, the same on every pod; troubleshooting: the key error also names a public key). The description needs no new trigger: "a download fails" already routes a broken content URL here; the token standard routes through Core's `ddd-standards`
- References and READMEs updated: README env table (secret, no public key, rotation ends open links), README › Downloads (an expired link answers `TOKEN_EXPIRED`, anything else `TOKEN_INVALID`, a link minted before 0.14.0 included); CHANGELOG "Unreleased" rewritten as numbered host steps
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): no doc names `CLOUDDRIVE_CONTENT_TOKEN_SECRET` any more except as the replaced name (CHANGELOG, README › Upgrade from 0.9, client-scope ledger); the old URL form `<payload>.<signature>` is gone from the README. Packages that sign drive content: ddd-agent-sandbox reads drive bytes through the service (`X-Drive-Token`, a protocol between deployments, not this token) and needs no change
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "After the clouddrive 0.14.0 update every drive picture answers 403 `TOKEN_INVALID` on one of two pods" picks `ddd-module-clouddrive-specialist` (troubleshooting: `JWT_HASH_KEY` differs between pods)
  - "Content URLs throw 'Purpose JWTs derive their keys from JWT_HASH_KEY, which holds a public key'" picks `ddd-module-clouddrive-specialist` (troubleshooting) and Core's `ddd-standards` (signed-tokens.md)
  - "I need a signed download link for a new feature, do I add a `*_TOKEN_SECRET`?" picks Core's `ddd-standards` (no: `JWTPayload` with a purpose)

## Open points

- Integration suite (drive server 0.4.0, PostgreSQL 18): 67 of 70 pass, every content, picture-facts and presentation test of the token switch included. Three tests are stale and unrelated to the switch: `AgentDriveFinderEvalAndFileSourceIntegrationTest::testAnEvalCaseGetsASeededScratchDriveThatIsErasedAtItsEnd` builds `AgentEvalScope` without its owner account, which `buildScratchSpaceScopeKeys()` reads since 0.12.3; `CloudDriveControllerTraitIntegrationTest::testSpacesAreListedWithTheHostsLabelsAndOneSpaceAnswersItsItem` calls `listDriveSpaces()` without the request DTO it takes now; `DriveFeedAndOutboxIntegrationTest::testAConsumerStartedInTheMiddleReadsEveryLaterEventOnceOverSeveralPages` expects a two-part epoch, the server 0.4.0 sends three parts (`<system identifier>.<timeline>.<restore generation>`).
- `DriveContentStreamsService::createContentStreamResponse()` turns a missing, short or public `JWT_HASH_KEY` into an `InternalErrorException` (500) on every content fetch; documented, but a health check of the key (e.g. in `app:agent:check-installation`) would surface it before the first download.
- The drive service (mgamadeus/ddd-clouddrive-server) still signs its own delivery and upload tokens with an own HMAC format and `CLOUDDRIVE_SERVER_TOKEN_SECRET` (its `DriveContentTokensService`, minted and checked by the service itself). Against `ddd-standards` that is the pattern to migrate; it supports a comma list of secrets for rotation, which `JWTPayload` lacks, so the migration needs that raised with Core first. Not part of this release.
- Core: the class comment of `JWTPayload` still says a PEM key of an asymmetric `JWT_HASH_METHOD` works as base key, while `getPurposeSigningKey()` refuses a public key or certificate. A Core docs fix, not a clouddrive one.
- Docblocks in `src/` name the server version as "before 0.13" (the client's version); the server that sends the fields is 0.4.0. Wording only (carried over from 0.13.0).
- The origin filter is not offered by the npm screen's filter bar yet; `DriveListFilters.origins` is sent by `children` and `search` only (carried over from 0.13.0).
