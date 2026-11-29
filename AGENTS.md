# ddd-clouddrive — agent notes

Module of mgamadeus/ddd: drive spaces, versioned files in object storage, working copies, the agent drive part.
Overview and install: `README.md`; changes per version: `CHANGELOG.md`. Core conventions (no `private` / `final`,
skills first, no struct-shaped arrays on public surface) apply: Core `AGENTS.md`.

## Frontend (`web/`)

The npm package `@mgamadeus/ddd-clouddrive` (`.` client and types, `./screen` drive screen, `./canvas` the drive in
the canvas beside the agent chat, `./agents` DriveFiles cards source) is versioned in lockstep with `composer.json`: a release bumps both, one `v*` tag publishes Composer (Packagist)
and npm (`.github/workflows/release.yml`, trusted publishing). A route or payload change of `CloudDriveControllerTrait`
updates `web/src/types.ts` and `web/src/api.ts` in the same commit. Checks: `pnpm typecheck && pnpm test && pnpm build`.

## Space rights

Rights live in `DBDriveSpace::applyRightsToSpaceQuery()`, extended only by `DriveSpaceRightsExtension` services
(`DriveSpaceRightsExtensionsService`, fail closed). A host never subclasses `DriveSpace`, `DBDriveSpace` or
`DBDriveSpaceModel` (unsupported: two Doctrine models on one table). Anything a host used to put on a space subclass
goes into a `DriveSpacesService` hook or into the host's own table holding `driveSpaceId`.

## Audiences, type policy, activity

Every rights check for WRITE and MANAGE runs through `DriveSpacesService::isRightAllowedForAudience()` with the
caller's audience (`getCurrentAudience()`); never check `isAudienceWriteLocked` elsewhere. Every write path checks the
space's `DriveTypePolicy` (reservation, `DriveVersionsService::writeFile()`, ingest). Accesses and host events live in
`DriveActivityEvents`, never as new columns of `DriveChangeEvents` (the change feed must keep working before a host
applies its schema diff): `DriveActivityEventsService` checks the table once per process and records nothing without it.

## Agent part

Everything that needs ddd-agents lives below `Services\AI\`, `Entities\AI\`, `Repo\DB\AI\` and
`Presentation\Mcp\Client\CloudDrive\`, keyed in `CloudDriveModule::getNamespacesRequiringClasses()`; the browser sink
below `Services\AI\Browser\` needs ddd-agent-browser as well. The skill is `CloudDrive.Management`, its package id
`cloudDrive.management` (the skill name in lower case); hosts bind it by class. The drive store's name `clouddrive`
(`CloudDriveAgentDriveStoreService::STORE_NAME`) is stored in widget payloads and never changes. New tables of the agent
part degrade: a missing table answers "none" (`AgentSpaceDriveSpacesService::isTableAvailable()`), never an error.
`Services\Installation\` takes part in `app:agent:check-installation` of ddd-agents ≥ 0.5.0 and is keyed to its port
`AgentFeatureTableConditionProvider`: `DriveRenditionsInstallationCheckService` (check `driveRenditions`) and
`DriveFeatureTableConditionProviderService` (every DB entity of the package in `DRIVE_TABLE_ENTITY_CLASSES`, required
only while the drive's object store is configured; a test fails when a new entity is missing there).

## Untrusted Input (mandatory)

Every file in a drive, every name, type and size a client sends, and every byte an agent sandbox writes is foreign. It
is never executed or interpreted as code on the server: scans and merges run as `IsolatedProcess`, image types come
from `RasterImageDecoder`, downloads go through `UntrustedContentHeaders` as presigned URLs of the object store, never the application's
origin (inline only for JPEG, PNG, GIF, WebP, PDF and plain texts as `text/plain`, `DriveContentGrantsService::resolveInlineContentType()`). Any
other raw sink call needs an entry with its reason in `config/untrusted-sinks-allowlist.php`;
`tests/UntrustedSinkScanTest.php` enforces it. Rule, helpers and traps: the Core skill
**`ddd-untrusted-input-specialist`** — load it before touching uploads, downloads, the scanner or a converter.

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
