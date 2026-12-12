# Knowledge check 2.0.0

Version: 2.0.0
Since: v1.1.0

## Changelog entries

- **fix(client)!: `DriveServiceUnavailableException` is a 503, not a 500** (extends Core's `ServiceUnavailableException`
  instead of `InternalErrorException`; `mgamadeus/ddd` `^4.3.1`) — README "Calling the drive service" (new paragraph
  after the exception list); skill `ddd-module-clouddrive-specialist` section "A multi-tenant drive service" (403
  `TRANSFER_CREDENTIAL` now 503 without `Retry-After`) and troubleshooting row `SERVICE_NOT_CONFIGURED` (new); skill
  description trigger "a drive call answers 4xx/503, SERVICE_NOT_CONFIGURED".
- **Every unavailable case answers 503; `Retry-After` passed on from a service's 429 / 503**
  (`DriveServiceUnavailableException::$retryAfterSeconds`, moved up from `DriveTenantUnavailableException`) — README
  "Calling the drive service", "A multi-tenant drive service" (`TENANT_UNAVAILABLE` and `TRANSFER_CREDENTIAL` bullets);
  skill row `SERVICE_NOT_CONFIGURED`. Core side: skill `ddd-endpoint-specialist` "Exception Classes" (`Retry-After`
  of a `ServiceUnavailableException`).
- **A missing configuration logged once per process and message at WARNING, marked as logged**
  (`DriveServiceUnavailableException::isServiceNotConfigured()`, protected `DriveServiceClient::buildServiceNotConfiguredException()`)
  — README "Calling the drive service"; skill troubleshooting row "the admin drive routes answer 503 with reason
  `SERVICE_NOT_CONFIGURED`".
- **Host step: catch `DriveServiceUnavailableException` / `ServiceUnavailableException`, not `InternalErrorException`;
  a host's own "not configured" check in `throwForbiddenUnlessCloudDriveAccessAllowed()` can go** — CHANGELOG entry
  (host step), README "Calling the drive service" ("A host's access hook needs no own 'not configured' check"), skill
  row `SERVICE_NOT_CONFIGURED` ("catch it or `ServiceUnavailableException`, not `InternalErrorException`").
- **docs(web): lucide-react `>=1.57.0 <2` for the `FolderUser` icon** — `web/README.md` entry table (peer
  `lucide-react` ≥ 1.57.0), `web/package.json` peer range; skill troubleshooting row `"FolderUser" is not exported by
  lucide-react` (unchanged, already present).

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `DriveServiceUnavailableException::isServiceNotConfigured()` | src/Domain/CloudDrive/Exceptions/DriveServiceUnavailableException.php | README.md |

`DriveServiceUnavailableException::$retryAfterSeconds` moved up from the subclass (README, CHANGELOG). No npm export
added.

## Knowledge pass (a fresh session, not the one that built the change)

Checked by a session that did not build the change, over `git diff v1.1.0..HEAD`, `## Unreleased`, README,
`web/README.md` and the skill.

- **Code against docs (checked):** `DriveServiceUnavailableException extends ServiceUnavailableException` (status 503 by
  `$defaultCode`); the public `$retryAfterSeconds` redeclares Core's protected property, so Core's
  `getResponseHeaders()` sends it as `Retry-After`. `DriveServiceClient::buildExceptionOfAnswer()` sets it only for a
  429 or 503 answer; the not-configured and `TRANSFER_CREDENTIAL` paths set none. All six not-configured throws go
  through `buildServiceNotConfiguredException()` (WARNING once per message per process, `IssuesLogService::markLogged()`
  every time, a failing issues log swallowed). `DriveTenantUnavailableException` lost its own `$defaultCode` and
  property, inherits both. Docs match. Unit suite green (704 tests).
- **Callers in the module family:** no `catch (InternalErrorException …)` around a drive call in this package; the
  sandbox's store listing is adjusted in its own release (catches `ServiceUnavailableException` too). The upload
  queue of the screen retries any status ≥ 500, so a 503 behaves as the 500 did.
- **Skill description:** "a drive call answers 4xx" → "4xx/503" (a host that sees 503 finds the skill);
  "search and trash" → "search, trash" to stay at 1,019 characters (limit 1,024, no unquoted `#`).
- **ddd-standards:** no own token, HMAC format or secret; no new setting or env variable; errors go through
  `IssuesLogService` (the standard). The process-wide static `$loggedNotConfiguredMessages` is a log-once cache of
  fixed sentences, harmless across database scopes.
- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-specialist` (multi-tenant section,
  new troubleshooting row, description trigger). No new skill.
- References and READMEs updated: README.md ("Calling the drive service", "A multi-tenant drive service"),
  CHANGELOG.md.
- Stale knowledge removed: "500 on the host's routes" for `TRANSFER_CREDENTIAL` replaced in README and skill; no
  other text names `DriveServiceUnavailableException` as a 500 or an `InternalErrorException`. Nothing renamed or
  removed.
- Version fields of the release: `composer.json`, `web/package.json`, `web/i18n-keys.json`, SKILL.md
  `metadata.version`.
- Trigger questions (1 per change, a fresh session picks the right skill):
  - "Since the drive update our drive routes answer 503 instead of 500 and our `catch (InternalErrorException)` around
    drive calls no longer fires. What do we catch now?" → `ddd-module-clouddrive-specialist` (row
    `SERVICE_NOT_CONFIGURED`), README "Calling the drive service".
  - "The drive service is overloaded and answers 429 with Retry-After; does our host route pass the delay on to the
    browser?" → `ddd-module-clouddrive-specialist` (row `SERVICE_NOT_CONFIGURED`, `Retry-After`), Core
    `ddd-endpoint-specialist` "Exception Classes".
  - "Our dev environment has no CLOUDDRIVE_SERVER_URL and the issues log fills with CRITICAL drive errors on every
    request. How do we stop that?" → `ddd-module-clouddrive-specialist` (row `SERVICE_NOT_CONFIGURED`: one WARNING per
    process since 2.0.0).
  - "Our access hook throws its own 'drive not configured' error before the drive routes run; do we still need it?" →
    `ddd-module-clouddrive-specialist` / README "Calling the drive service" (the routes answer 503
    `SERVICE_NOT_CONFIGURED` themselves).
  - "The host build fails with `\"FolderUser\" is not exported by lucide-react` after updating the drive screen." →
    `ddd-module-clouddrive-specialist` (row `FolderUser`), `web/README.md`.
