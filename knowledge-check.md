# Knowledge check 1.0.0

Version: 1.0.0
Since: v0.18.0

## Changelog entries

- **Renamed env variables** (`CLOUDDRIVE_SERVER_URL`, `CLOUDDRIVE_SERVER_API_KEY`, `CLOUDDRIVE_CONTEXT_PRIVATE_KEY`,
  `CLOUDDRIVE_RUNNER_URL`, `CLOUDDRIVE_SERVER_CLIENT_CERT_FILE`, `CLOUDDRIVE_SERVER_CLIENT_KEY_FILE`; unchanged
  `CLOUDDRIVE_CONTEXT_KEY_ID`) — SKILL.md › Host duties step 2 (and the rename tool, added in this pass) and the
  troubleshooting rows (401, `ROUTE_NOT_FOUND`, runner URL, gateway, `x-accel` nginx); README › Installation step 2
  (variable table), "Content URLs", sandbox wiring; `config/app/CloudDrive/settings.php` header comment;
  `docs/client-scope-ledger.md`; `references/scan-and-malware-scanners.md` (the service's names);
  `renames.json` (six `envVar` entries, validated by `ddd-renames validate`: 9 renames, 0 problems).
- **Env only, the config keys are gone** (`url`, `credential`, `contextKeyId`, `contextSigningKey`, `runnerBaseUrl`,
  `clientCertificatePath`, `clientKeyPath`; `DriveServiceClient::getSetting()`, `DriveServiceClient::setSettings()`) —
  README › Installation step 2 ("read from the environment only, never from the config file",
  `DriveServiceClient::ENVIRONMENT_VARIABLES`); SKILL.md step 2; settings.php comment; the `SERVICE_NOT_CONFIGURED`
  troubleshooting row added in this pass names a value left in the config file.
- **Settings only, the env overrides are gone** (`service.hostId`, `service.extraHeaders`, `content.deliveryMode`,
  `content.accelInternalPrefix`; the two delivery env constants of `DriveContentStreamsService` and two entries of
  `ENVIRONMENT_VARIABLES` removed) — README › Installation step 2 "Settings"; SKILL.md step 2 "Settings" and the 401 /
  gateway rows; client-scope-ledger ("settings only since 1.0.0"). No knowledge names the removed constants.
- **Added `CloudDrive.settings.service.extraHeaderEnvironmentVariables`** — README step 2; SKILL.md step 2 and the
  gateway row; settings.php (key with an example); `SERVICE_NOT_CONFIGURED` row (added in this pass).
- **Tests** (no `LAZYLOAD_DEFAULT_REPO_TYPE`, harness with the service's 1.0 names and `APP_STAGE=test`) — internal;
  `tests/Integration/Support/DriveTestServer.php` docblock and the server's `docs/operations.md` (stages of the
  suites). No skill change needed.

## New symbols

None: no public symbol is new since v0.18.0 (`extraHeaderEnvironmentVariables` is a config key).

## Knowledge pass (a fresh session, not the one that built the change)

Done by a session that did not build the change, over `git diff v0.18.0..HEAD` and `## Unreleased`.

- **Verification:** no old name is read anywhere (PHP, config, tests, web, docs; the one README mention is the
  "before 1.0.0" hint of the runner URL). The env readers are `DriveServiceClient::getSetting()` (one variable per
  name, an empty value = not set, no fallback) and `buildHttpClientOptions()` (the variable a header names); no reader
  chains two names, no `Config::getSetting()` with a legacy env variable. `renames.json` covers all six renames; the
  four env → setting moves cannot be an `envVar` rename (the target is a config key) and are host step 3 of the
  CHANGELOG. Unit suite 664 tests green; with the service's integration database and the server worktree
  (`DDD_CLOUDDRIVE_SERVER_TEST_DB=1`) also the 75 integration tests green (against the unreleased Core
  branch the service needs `PLATFORM_DB_PRODUCTION_HOSTS` / `_PORTS` set, which the harness does not pass on; a
  released Core does not ask); web: typecheck and tests green.
- **Skills new or updated, their `description` triggers:** `ddd-module-clouddrive-specialist` — trigger
  "a drive call answers 4xx or SERVICE_NOT_CONFIGURED" added; room made by "own canvas parts" (canvas stays a named
  capability), "as places" and a shorter "client of the drive server". 1,014 characters, quoted, no `#`.
  `metadata.version` 1.0.0. Step 2 names the rename map and `vendor/bin/ddd-renames`. No new skill.
- **References and READMEs updated:** README variable table fixed (the `APP_SECURITY_JWT_SIGNING_KEY` row had three
  cells in a two-column table after the rename); SKILL.md troubleshooting row `SERVICE_NOT_CONFIGURED`.
- **Stale knowledge removed:** none left; the feature commit had rewritten the README table, SKILL.md step 2 and
  troubleshooting, the settings file, the ledger and the scanner reference. Searched the env-cut branches of
  ddd-agents, ddd-agent-sandbox, ddd-agent-browser and ddd-design-studio for the client's and the service's old names:
  none.
- **ddd-standards:** secrets and platform values from env only, every setting from config; a secret header value
  comes from an env variable the config names (no secret in a config file). No own token or link format.
- **Trigger questions:**
  - "After moving our host to ddd-clouddrive 1.0 every drive call fails with SERVICE_NOT_CONFIGURED naming
    CLOUDDRIVE_SERVER_URL — what changed?" → `ddd-module-clouddrive-specialist` (troubleshooting row, step 2).
  - "Our gateway in front of the drive service needs a secret token header; where do I configure it?" →
    `ddd-module-clouddrive-specialist` (step 2, `service.extraHeaderEnvironmentVariables`).

## Merge of main

`main`'s releases up to v0.18.1 were merged into this branch; its knowledge pass is in its own release commit. The merged code was checked for the env names this release renames or removes.

## Merged from main

The 1.0.0 line contains the releases of main up to v0.18.2 (merged into env-cut; their own knowledge passes are in their release commits).
