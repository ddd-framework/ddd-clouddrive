# Knowledge check 2.3.0

Version: 2.3.0
Since: v2.2.0

## Changelog entries

- **fix: the minute's request budget is told apart from no free slot, and one process cannot burn it in a loop.** A sandbox claim that read a blob and a grant per file sent about 20 calls a second for minutes and used up the tenant's `requestsPerMinute` (1,200 per pod) for every process of the host; its refusals read as "no free slot" and were retried for 20 s, which cannot help within the minute. Now a 429 with `X-Drive-Refusal: rate` or `REQUEST_RATE_EXCEEDED` (ddd-clouddrive-server 3.4+, `DriveServiceClient::isRequestRateAnswer()`) says "The drive's request budget for this minute is used up; nothing was changed. Retry in about N s" with the server's `Retry-After` (`DriveServiceUnavailableException::REASON_REQUEST_RATE_EXCEEDED`, `DriveServiceUnavailableException::isRequestRateRefusal()`) and is waited for once only when the minute ends within the wait budget. A process sends at most `service.requestBudgetPerMinute` calls per minute (600, 0 = none); the next is refused before it is sent with `DriveServiceUnavailableException::REASON_REQUEST_BUDGET_EXCEEDED`, naming its most frequent routes ("GET /system/blobs/{id} ×412 …"); an operation caps itself with `DriveServiceClient::runWithRequestCeiling()`. Both are transient refusals with a retry hint, so ddd-agents answers the tool call "busy, retry in N s". — skill `ddd-module-clouddrive-specialist` troubleshooting row "calls fail with \"The drive's request budget for this minute is used up\"" (every new symbol) and the busy row (slots vs rate); README › settings (`requestBudgetPerMinute` 600); `config/app/CloudDrive/settings.php` comment.
- **feat: restore grants of many blobs in one call** (`DriveContentGrantsService::createWorkspaceRestoreGrants()`, `DriveRestoreGrants`; I14B of ddd-clouddrive-server 3.4+, up to 1000 blobs per call; against an older server one I14 call per blob, remembered per process). The sandbox's drive store uses it for claims, pulls and `drive get`. — skill `ddd-module-clouddrive-specialist` same troubleshooting row (`createWorkspaceRestoreGrants()`, `MAX_RESTORE_GRANTS_PER_CALL`, `DriveRestoreGrants::findByDriveBlobId()`, older server: I14 per blob); the server's I14B in ddd-clouddrive-server docs/api.md; the sandbox's use in ddd-agent-sandbox's skill (3.2.0).
- **Host / operator:** - New setting `service.requestBudgetPerMinute` in `config/app/CloudDrive/settings.php` (600; 0 = none): the drive calls one process may send per minute. A host whose settings file replaces the module's keeps the default unless it sets it. Raise it for a process that legitimately sends more (a bulk import command); keep it below the tenant's `limits.requestsPerMinute` on the service (per pod; a tenant without it has no limit) so one process cannot use up the minute for every process of the host. - With ddd-clouddrive-server 3.4.0+: a rate refusal (`X-Drive-Refusal: rate`) is told apart from no free slot and not retried within the minute; claims and pulls of a sandbox use I14B (one call per 1,000 blobs). Against an older server: I14B is an unknown route, the client falls back to one I14 call per blob (remembered per process), and a rate refusal still looks like no free slot (waited for within `transientRefusalWaitSeconds`). Update the server first for the full effect; the order is free. - The server's own nginx configuration must carry the `rate` branch (server 3.4.0 › Rollout / Upgrade), else a rate refusal arrives as 403. — CHANGELOG host / operator section (added in this pass); README › settings; skill troubleshooting rows; the server side in ddd-clouddrive-server docs/operations.md › Rollout / Upgrade › 3.4.0.

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `DriveContentGrantsService::MAX_RESTORE_GRANTS_PER_CALL` | src/Domain/CloudDrive/Services/DriveContentGrantsService.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveContentGrantsService::createWorkspaceRestoreGrants()` | src/Domain/CloudDrive/Services/DriveContentGrantsService.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveRequestCeiling` | src/Domain/CloudDrive/Services/Remote/DriveRequestCeiling.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveRestoreGrants` | src/Domain/CloudDrive/Entities/Content/DriveRestoreGrants.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveServiceClient::DEFAULT_REQUEST_BUDGET_PER_MINUTE` | src/Domain/CloudDrive/Services/Remote/DriveServiceClient.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveServiceClient::MAX_ROUTES_IN_BUDGET_MESSAGE` | src/Domain/CloudDrive/Services/Remote/DriveServiceClient.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveServiceClient::REFUSAL_NO_SLOT` | src/Domain/CloudDrive/Services/Remote/DriveServiceClient.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveServiceClient::REFUSAL_REQUEST_RATE` | src/Domain/CloudDrive/Services/Remote/DriveServiceClient.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveServiceClient::buildRouteTemplate()` | src/Domain/CloudDrive/Services/Remote/DriveServiceClient.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveServiceClient::countRequestAgainstBudget()` | src/Domain/CloudDrive/Services/Remote/DriveServiceClient.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveServiceClient::countRequestsOfCurrentMinute()` | src/Domain/CloudDrive/Services/Remote/DriveServiceClient.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveServiceClient::isRequestRateAnswer()` | src/Domain/CloudDrive/Services/Remote/DriveServiceClient.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveServiceClient::runWithRequestCeiling()` | src/Domain/CloudDrive/Services/Remote/DriveServiceClient.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveServiceUnavailableException::REASON_REQUEST_BUDGET_EXCEEDED` | src/Domain/CloudDrive/Exceptions/DriveServiceUnavailableException.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveServiceUnavailableException::REASON_REQUEST_RATE_EXCEEDED` | src/Domain/CloudDrive/Exceptions/DriveServiceUnavailableException.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveServiceUnavailableException::isRequestRateRefusal()` | src/Domain/CloudDrive/Exceptions/DriveServiceUnavailableException.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |

## Knowledge pass (a fresh session, not the one that built the change)

Checked by a session that did not build the change, over `git diff v2.2.0..HEAD` (63a37fc), `## Unreleased`, README,
`config/app/CloudDrive/settings.php`, the skill and its references.

- **Code against docs (checked):** `DriveServiceClient::countRequestAgainstBudget()` runs before each attempt is sent
  (minute = `time()` / 60, counts by route template `buildRouteTemplate()`: numbers → `{id}`, `keys` / `releasedBlobs`
  → `{key}`); past `requestBudgetPerMinute` (600, 0 = none) or an open `runWithRequestCeiling()` ceiling it throws
  `REASON_REQUEST_BUDGET_EXCEEDED` naming at most `MAX_ROUTES_IN_BUDGET_MESSAGE` (4) routes, `Retry-After` the seconds
  to the next minute (budget) or `transientRefusalRetryAfterSeconds` (ceiling). `isRequestRateAnswer()`: 429 with
  `REQUEST_RATE_EXCEEDED` or `X-Drive-Refusal: rate`; waited for once on the first attempt only when the server's
  `Retry-After` (60 without one) fits the wait budget, else the "request budget for this minute is used up" refusal
  with `retryAfterSeconds`. `createWorkspaceRestoreGrants()` sends chunks of 1,000 to I14B, falls back to I14 per blob
  on `REASON_ROUTE_NOT_FOUND` / `REASON_METHOD_NOT_ALLOWED` and remembers it in the service (per process). Full suite
  green (734 tests, 81 skipped).
- **Fixed in this pass:** the two entries had been written into the released `## 2.2.0` section; moved under
  `## Unreleased` with a host / operator section (setting, older server fallback, own nginx of the server). The
  setting's text no longer implies a default of the server's `requestsPerMinute` (the server has none; a tenant without
  the limit is not limited).
- **ddd-standards:** `requestBudgetPerMinute` is a setting in the package config (`Config::getSetting()` via the
  client's `getSetting()`), no env variable, no secret.
- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-specialist` — "a drive call answers
  4xx/503 or busy" became "… 4xx/503, busy or 429 rate" (1,016 characters). No new skill.
- References and READMEs updated: README › settings (with the feature); in this pass the skill's busy row (slots vs
  rate) and the CHANGELOG. The references need no change: `agent-file-sink.md` describes the busy wait, which is
  unchanged.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): nothing renamed or
  removed. Server 3.4.0 (`X-Drive-Refusal: rate|slots`, I14B) and sandbox 3.2.0 (uses `createWorkspaceRestoreGrants()`)
  name this release; consistent.
- Version fields of the release: `composer.json` `version`, `web/package.json` `version`, `web/i18n-keys.json`
  `version`, SKILL.md `metadata.version`.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "The drive answers 429 rate." → `ddd-module-clouddrive-specialist` (description "429 rate", troubleshooting row
    "request budget for this minute is used up"); server side `ddd-module-clouddrive-server-specialist`.
  - "Drive calls fail with REQUEST_BUDGET_EXCEEDED naming GET /system/blobs/{id} ×412." → same row: a loop per file,
    `runWithRequestCeiling()`, `requestBudgetPerMinute`.
  - "One shell start takes minutes in a big space." → sandbox skill (lazy files); here the batch grants of the same row.
