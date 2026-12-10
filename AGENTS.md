# ddd-clouddrive — agent notes

The client of the drive service `mgamadeus/ddd-clouddrive-server` (its API: docs/api.md of that package): the host's routes, call contexts,
names and URLs, imports, connected drives, the change-feed consumer, the outbox and the agent drive part. The drive
itself (tables, object store, ingest, scanner, renditions, workers, `app:drive:*` commands) lives in the server
package; never add it back here. Overview and install: `README.md`; changes per version: `CHANGELOG.md`. Core
conventions (no `private` / `final`, skills first, no struct-shaped arrays on public surface) apply: Core `AGENTS.md`.

## Frontend (`web/`)

The npm package `@mgamadeus/ddd-clouddrive` (`.` client and types, `./screen` drive screen, `./canvas` the drive in
the canvas beside the agent chat, `./agents` DriveFiles cards source) is versioned in lockstep with `composer.json`: a release bumps both, one `v*` tag publishes Composer (Packagist)
and npm (`.github/workflows/release.yml`, trusted publishing). A route or payload change of `CloudDriveControllerTrait`
updates `web/src/types.ts` and `web/src/api.ts` in the same commit. Checks: `pnpm typecheck && pnpm test && pnpm build`.

## Talking to the service

- Every call goes through `DriveServiceClient` (`Services\Remote\`): credential, a call context per call, an operation
  key on every mutating call, retries, refusals as `DriveService*Exception` with `reasonCode`. Bytes only through
  `requestBytes()`, `openByteStream()` and `sendBytes()`; no other HTTP client and no object store in this package.
- The context comes from `DriveCallContextsService::buildCurrentCallContext()`, never built by hand in a service:
  SYSTEM only inside `runAsSystem()` or where the rights are switched off (the places that switched them off in 0.9), USER otherwise through the host's `DriveCallContextProvider`. A new SYSTEM job gets its own
  `SYSTEM_JOB` constant (`system:<job>`).
- Rights are the service's (404 unreadable, 403 missing right). Do not re-check rights in the client beyond what a
  route needs before a provider call (connected drives: `ExternalDriveSpacesService::requireReachOfSpace()` first,
  then `ExternalDriveBlobsService` as SYSTEM).
- Entities bind `DriveRemoteRepo::TYPE` repositories (`Repo\Remote\`); writes go through the client services' route
  calls, never a repository. Host tables are only `Repo\DB\External\` (mirror), `Repo\DB\Feed\` and `Repo\DB\Outbox\`,
  without foreign keys to drive entities. `CloudDriveModule::OWNED_NAMESPACES` lists the client's namespaces; the
  server owns `…\Entities\Server\`, `…\Repo\DB\Server\`, `…\Services\Server\`, `…\MessageHandlers\`; no class lies in
  both (`ModuleNamespacesTest`).
- Answers carry principal keys; names are filled by `DriveActorNamesService`, URLs by `DriveHostUrlsService` (the
  service answers no URL). A change of an answer's shape follows the service API (docs/api.md and docs/openapi.yaml of the server package).

## Bytes

Downloads: the host's content URL (`DriveContentTokensService`, purpose JWTs of Core's `JWTPayload` keyed from
`APP_SECURITY_JWT_SIGNING_KEY`, no `APP_SECRET` fallback), a fresh delivery per request, then `DriveContentStreamsService::createDeliveryResponse()` (`stream` or
`x-accel`). Uploads: `DriveUploadBytesService::sendRequestBody()`; a reservation answer to a browser never carries
`uploadToken`, `uploadUrl`, `partUploadUrlPrefix`. No URL or token of the service reaches a browser.

## Host side of connected drives, feed and outbox

A host change that the service must learn of goes into the outbox (`DriveOutboxService`) in the same host transaction
(`DriveHostTransactionsService`), never as a direct call after the commit. Feed handlers
(`DriveFeedConsumerService`) are idempotent: a page repeats after a crash.

## Agent part

Everything that needs ddd-agents lives below `Services\AI\`, `Entities\AI\` and `Presentation\Mcp\Client\CloudDrive\`,
keyed in `CloudDriveModule::getNamespacesRequiringClasses()`; the browser sink below `Services\AI\Browser\` needs
ddd-agent-browser as well, `…\External\` AgentConnections. The skill is `CloudDrive.Management`, its package id
`cloudDrive.management`; hosts bind it by class. The drive store's name `clouddrive`
(`CloudDriveAgentDriveStoreService::STORE_NAME`) is stored in widget payloads and never changes. Own drives are found
by their space key `agentSpace:<id>` (`DriveSpaceMountResolverService`), eval scratch drives by `evalScratch:<key>`.
`Services\Installation\` takes part in `app:agent:check-installation` of ddd-agents ≥ 0.5.0:
`DriveRenditionsInstallationCheckService` (check `driveRenditions`, from the service's status) and
`DriveFeatureTableConditionProviderService` (the mirror tables).

## Tests

Unit tests run without a server. The integration suite (`tests/Integration/`, `DriveServerTestCase`) starts the
server's reference kernel; switch it on with `DDD_CLOUDDRIVE_SERVER_TEST_DB=1` (README › Tests). A change that touches
a route runs both.

## Untrusted Input (mandatory)

Every file in a drive, every name, type and size a client sends, and every byte an agent sandbox writes is foreign. The
client never decodes, converts or executes it; scans, renditions and merges run in the service. Downloads carry the
service's headers (`UntrustedContentHeaders` rules; inline only for safe pictures, PDF and plain texts as `text/plain`,
`DriveContentGrantsService::resolveInlineContentType()`). Any other raw sink call needs an entry with its reason in
`config/untrusted-sinks-allowlist.php`; `tests/UntrustedSinkScanTest.php` enforces it. Rule, helpers and traps: the
Core skill **`ddd-untrusted-input-specialist`** — load it before touching uploads, downloads or the byte path.

## Contributing: versions and commit messages

- **A pull request never sets a version.** Leave `version` in `composer.json` and in `package.json` as it is, and add
  no version heading to `CHANGELOG.md`. Write the changelog entry under `## Unreleased` at the top of the changelog
  (add the heading when it is missing).
- **The maintainer assigns the version at release:** bumps `composer.json` / `package.json`, renames `## Unreleased` to
  the new version and tags it. Versions are regular only (no pre-release suffixes).
- **Commit messages follow [Conventional Commits](https://www.conventionalcommits.org/):** `feat: …`, `fix: …`,
  `docs: …`, `refactor: …`, `test: …`, `chore: …`, optionally with a scope (`fix(chat): …`); a breaking change carries
  `!` after the type or a `BREAKING CHANGE:` footer.
- **Merging a pull request that still carries a version:** keep the version fields of `main`, move its changelog entry
  under `## Unreleased`, then release as usual.
- **Rebase on the current `main` before the merge,** so that only real code conflicts remain.
- **A breaking change is named.** Its changelog entry says what an application must change. The release makes it a
  major version (a package at 1.0 or above) or a minor version (a package still at 0.x).
- **No application terms in a package:** no application's name, and no logic that only one application has (its own
  posts, its own media screens, its own country rules). A package offers hooks; the application individualises
  through them. Review checks this.
- **Tags are never moved or deleted.** A mistake in a release is fixed by a new patch version.
