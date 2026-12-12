# Knowledge check 1.1.0

Version: 1.1.0
Since: v1.0.7

## Changelog entries

- **feat(client): multi-tenant drive service** (clouddrive-server 3.0; no host step, no new setting) — README "A
  multi-tenant drive service" (new); skill `ddd-module-clouddrive-specialist` section "A multi-tenant drive service"
  (new) and description trigger `TENANT_UNAVAILABLE` / `TRANSFER_CREDENTIAL`.
- **503 `TENANT_UNAVAILABLE` → `DriveTenantUnavailableException`** (`retryAfterSeconds`, 503 on the host's routes,
  never retried inside the call, outbox ends its run, feed cron fails / worker waits) — README "A multi-tenant drive
  service" first bullet, "Change feed" (halt paragraph), "Outbox" (backoff paragraph); skill troubleshooting row
  `DriveTenantUnavailableException`.
- **`DriveServiceUnavailableException::REASON_SERVICE_NOT_CONFIGURED` / `REASON_SERVICE_UNREACHABLE`** name existing
  codes — README "A multi-tenant drive service" first bullet; skill row `SERVICE_NOT_CONFIGURED` (unchanged meaning).
- **Context registration (A1) keeps `Retry-After` of its 503 `TENANT_UNAVAILABLE`, reads a gateway refusal behind a
  403** — README "A multi-tenant drive service" first bullet (last sentence).
- **403 `TRANSFER_CREDENTIAL` → `DriveServiceUnavailableException::REASON_TRANSFER_CREDENTIAL`** (500, message names
  `CLOUDDRIVE_SERVER_API_KEY`) — README second bullet; skill section and troubleshooting row "every drive call fails
  with … `TRANSFER_CREDENTIAL`".
- **Outcome-only scan verdicts** (`DriveBlob::findReadableStateReason()`, `DriveBlob::buildReadableStateReason()`,
  `DriveBlob::STATE_REASON_TEXTS_BY_CODE`, `CloudDriveBrowserFileSinkService::describeFindingOfBlob()`) — README fourth
  bullet; `references/scan-and-malware-scanners.md`; skill troubleshooting row "names no finding"; npm type comment on
  `DriveFileVersionListItem.scanDetail`.
- **fix(outbox): a 403 `TRANSFER_CREDENTIAL` is retried like a 401** — README "Outbox" (backoff paragraph) and "A
  multi-tenant drive service" second bullet; skill troubleshooting row `TRANSFER_CREDENTIAL`.
- **Queued rescan reads as PENDING** (`DriveBlob::findStateOfRescanAnswer()`) — README "Rescans are queued";
  `references/scan-and-malware-scanners.md`; skill troubleshooting row `rescanDriveFileVersion`.

## New symbols

14 since v1.0.7, all named by the knowledge (`ddd-knowledge-check report`): `DriveTenantUnavailableException`;
`DriveServiceUnavailableException::REASON_TRANSFER_CREDENTIAL`, `::REASON_SERVICE_NOT_CONFIGURED`,
`::REASON_SERVICE_UNREACHABLE`; `DriveServiceClient::isRetriedWithinTheCall()`, `::isTenantUnavailableAnswer()`,
`::isTransferCredentialAnswer()`, `::parseRetryAfterSeconds()`; `DriveOutboxSendResult::$isTenantUnavailable`;
`DriveBlob::findReadableStateReason()`, `::buildReadableStateReason()`, `::findStateOfRescanAnswer()`,
`::STATE_REASON_TEXTS_BY_CODE`; `CloudDriveBrowserFileSinkService::describeFindingOfBlob()`. No npm export added (one
doc comment in `web/src/types.ts`).

## Knowledge pass (a fresh session, not the one that built the change)

Checked by a session that did not build the change, over `git diff v1.0.7..HEAD`, `## Unreleased`, README, the skill
and its scan reference.

- **Code against docs (checked):** `DriveServiceClient::buildException()` maps 403 `TRANSFER_CREDENTIAL` before the
  generic 403 and 503 `TENANT_UNAVAILABLE` before the default; `buildExceptionOfAnswer()` sets `retryAfterSeconds`
  (whole seconds, capped at a day); the retry loop and the A1 registration both go through it. Outbox: stop after the
  first `TENANT_UNAVAILABLE`, delay `max(backoff, min(RETRY_MAX_SECONDS, Retry-After))`. Docs match.
- **Fixed:** README listed "tokens stay opaque" twice in the multi-tenant section (one bullet removed); the docblock of
  `DriveServiceClient::buildException()` sat above the new `buildExceptionOfAnswer()` (moved back; no code change).
- **Skill description:** added `TRANSFER_CREDENTIAL` beside `TENANT_UNAVAILABLE`; to stay under 1,024 characters
  (1,016) "version trash" left the capability list (the body's Pieces table still names it).
- **Version fields of the release:** `composer.json`, `web/package.json`, `web/i18n-keys.json`, SKILL.md
  `metadata.version`.
- **ddd-standards:** no own token or HMAC format (service tokens passed through unread, host content URLs stay purpose
  JWTs); no new setting or env variable; the credential stays the secret `CLOUDDRIVE_SERVER_API_KEY`.
- **Outbox and `TRANSFER_CREDENTIAL` (found in this pass, fixed):** the outbox treated the 403 as a permanent 4xx
  and gave up its due entries (connected-drive erases included) at once, while a 401 of the same kind of configuration
  error waits. Now `DriveOutboxService::isRetryable()` retries it like a 401 (test
  `testATransferCredentialAnswerWaitsLikeA401AndKeepsTheErase`); CHANGELOG `fix(outbox)`, README "Outbox" and "A
  multi-tenant drive service", skill row `TRANSFER_CREDENTIAL`.
- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-specialist` (new section, four
  troubleshooting rows, description); `references/scan-and-malware-scanners.md`. No new skill.
- References and READMEs updated: README.md, CHANGELOG.md, `web/src/types.ts` (doc comment).
- Stale knowledge removed: nothing renamed or removed; `scanDetail` / `stateReason` no longer described as always
  filled.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "Our host's drive calls fail with `TENANT_UNAVAILABLE` since we moved to the shared drive service; the outbox
    stops after one entry. Do we need to fix something?" → `ddd-module-clouddrive-specialist` (troubleshooting row
    `DriveTenantUnavailableException`), README "A multi-tenant drive service".
  - "Every drive call throws `DriveServiceUnavailableException` with reason `TRANSFER_CREDENTIAL`. What is wrong?" →
    `ddd-module-clouddrive-specialist` (troubleshooting row `TRANSFER_CREDENTIAL`).
  - "A blocked file shows only 'malware found by the scan' and no signature name. How do we show the reason?" →
    `ddd-module-clouddrive-specialist` (row "names no finding", `references/scan-and-malware-scanners.md`).
