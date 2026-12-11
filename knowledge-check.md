# Knowledge check 1.0.4

Version: 1.0.4
Since: v1.0.3

## Changelog entries

- fix(client): direct calls retry the refusals of the drive server's web gateway (1.1.0): 429 (over a limit, no free slot) and 408 (a body too slow), like 502/503/504, with `service.maxAttempts` and `Retry-After` in seconds (at most 10 s, `DriveServiceClient::MAX_RETRY_DELAY_MILLISECONDS`); `DriveServiceClient::RETRYABLE_STATUS_CODES`. Only calls that may be sent again: GET, HEAD, a call with an operation key, a PUT of a body in memory. A streamed body (a resource or an iterable) is never sent again, also not on 502–504 when the call carries an operation key. The browser file sink sends a part again on 429 and 408 too (`CloudDriveBrowserFileSinkService::RETRYABLE_GATEWAY_STATUSES`). A 403 with the gateway's `X-Drive-Refusal: 429` / `503` counts as that status (`DriveServiceClient::HEADER_REFUSAL`, `findEffectiveStatusCode()`); the server's nginx maps it, so a caller sees it only past that nginx. — README "What the client is" (retry paragraph: statuses, which calls, `Retry-After` cap, `X-Drive-Refusal`); `ddd-module-clouddrive-specialist` SKILL.md "Rules that bite" › Retries and the troubleshooting row "calls fail with `DriveServiceUnavailableException` 429 or 408"; `references/browser-file-sink.md` (parts sent again on 429 / 408, stream rewound); `config/app/CloudDrive/settings.php` comment (bytes in memory only).
- fix(outbox): a 4xx that no retry changes gives the entry up at once and reports it to the issue log: every 4xx other than 401, 408, 409 `OPERATION_IN_PROGRESS`, 425 and 429 (`DriveOutboxService::RETRYABLE_CLIENT_ERROR_STATUSES`, `isPermanentClientErrorStatus()`). **Behaviour change:** up to 1.0.3 a 410, 411, 415, 422 (every 4xx the client raises as `DriveServiceUnavailableException`, i.e. without an exception of its own) was retried for 24 hours; from 1.0.4 such an entry is `GAVE_UP` on its first attempt and logged at once. 400, 403, 404 and a 409 of another reason gave up at once already. Still backed off for up to 24 hours: no answer, 5xx, 429, 408, 425, 409 `OPERATION_IN_PROGRESS`, an unknown route or method (a release skew), and 401 (the host's credential or context key refused: a configuration fix or a finished key rotation ends it, so a revoke's erase is not lost). Host steps: none; a host that watched for entries failing over 24 h sees a permanent 4xx in the issue log right away. — README "Outbox" (backoff list incl. 401 and the release skew, the 4xx given up at once); SKILL.md › Retries (states the 1.0.4 change) and the troubleshooting row "outbox entries given up at once with 411, 415 or 422".
- fix(client): a huge or infinite `Retry-After` (`1e400`, twenty digits) waits the 10 s cap; up to the candidate it wrapped around in the cast to int and the retry was sent at once (`DriveServiceClient::computeRetryDelayMilliseconds()`). — README "What the client is" (at most `MAX_RETRY_DELAY_MILLISECONDS`); the method's docblock.

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `CloudDriveBrowserFileSinkService::RETRYABLE_GATEWAY_STATUSES` | src/Domain/CloudDrive/Services/AI/Browser/CloudDriveBrowserFileSinkService.php | README.md |
| `DriveOutboxService::RETRYABLE_CLIENT_ERROR_STATUSES` | src/Domain/CloudDrive/Services/Outbox/DriveOutboxService.php | README.md |
| `DriveOutboxService::isPermanentClientErrorStatus()` | src/Domain/CloudDrive/Services/Outbox/DriveOutboxService.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveServiceClient::HEADER_REFUSAL` | src/Domain/CloudDrive/Services/Remote/DriveServiceClient.php | README.md |
| `DriveServiceClient::MAX_RETRY_DELAY_MILLISECONDS` | src/Domain/CloudDrive/Services/Remote/DriveServiceClient.php | README.md |
| `DriveServiceClient::RETRYABLE_STATUS_CODES` | src/Domain/CloudDrive/Services/Remote/DriveServiceClient.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveServiceClient::computeRetryDelayMilliseconds()` | src/Domain/CloudDrive/Services/Remote/DriveServiceClient.php | README.md |
| `DriveServiceClient::findEffectiveStatusCode()` | src/Domain/CloudDrive/Services/Remote/DriveServiceClient.php | README.md |

## Knowledge pass (a fresh session, not the one that built the change)

Done by a session that did not build the change, over `git diff v1.0.3..HEAD` and `## Unreleased`.

- **Review of the candidate (b731588):**
  - Direct calls retry only when the body can be sent again (`null` or a string) and the call is a GET, HEAD, a PUT or
    carries an operation key; a POST / DELETE without a key goes out once; a resource or iterable body goes out once,
    also with an operation key (a fix over 1.0.3, which resent a consumed stream on 502–504). Tests cover each case.
  - The browser file sink retries its own part: the part is a `php://temp` stream, the single-part body the source
    file (`rb`) or a `php://temp` stream, both seekable; `rewind()` runs before every attempt and the 429 / 408 of the
    gateway come before the body was read, so a resend of the same part replaces nothing that was taken.
  - The outbox: an unknown route (404 without the service's JSON, `ROUTE_NOT_FOUND`) and a 405 stay
    `DriveServiceProtocolException` and keep backing off; 409 `OPERATION_IN_PROGRESS` keeps backing off. A node's 404
    (`DriveServiceNotFoundException`) gave up at once already in 1.0.3; none of the package's outbox users sends a
    DELETE, and for a POST/PUT on a gone node no retry helps; giving up and reporting it stays.
- **Changes in this pass (own commit `fix:`):**
  - 401 is backed off again in the outbox (`RETRYABLE_CLIENT_ERROR_STATUSES` gains 401). The candidate gave it up at
    once: a credential or context key mismatch (a rotation half done, a deploy with a wrong secret) refuses every entry,
    so one run of `app:clouddrive:outbox:send` would have given up all pending entries, a revoke's space erase
    included. 1.0.3 retried it for 24 h; the bound stays.
  - `computeRetryDelayMilliseconds()` capped after the cast to int: a `Retry-After` beyond the int range (`1e400`,
    `99999999999999999999`, `9223372036854775`) wrapped to 0 or a negative value and the retry went out at once. Now
    capped as a float (10 s); NaN cannot come from `is_numeric()` input but answers the cap. Tests added.
  - CHANGELOG: the outbox entry names the behaviour change in bold (which 4xx waited 24 h up to 1.0.3, which give up on
    the first attempt now, which already did, which still back off). README, SKILL.md and the settings comment follow.
- **Gates:** `vendor/bin/phpunit` green (688 tests, 80 skipped: integration suites without a drive service);
  `ddd-knowledge-check release --since v1.0.3` green with the four version fields (`composer.json`, `web/package.json`,
  `web/i18n-keys.json`, SKILL.md `metadata.version`) set to 1.0.4 for the run and restored afterwards. No web change.
- **Skills new or updated, their `description` triggers:** `ddd-module-clouddrive-specialist` updated (Retries rule,
  two troubleshooting rows). Its description already routes "a drive call answers 4xx" and "outbox"; no new skill.
- **References and READMEs updated:** README "What the client is" and "Outbox"; `references/browser-file-sink.md`;
  `config/app/CloudDrive/settings.php` comment.
- **Stale knowledge removed:** README "Retries on 502, 503, 504" (now the full list); SKILL.md row that sent a 401
  outbox failure to "enqueue again"; the settings comment "a PUT of bytes" (now: in memory, never a streamed body).
  Nothing renamed or removed.
- **ddd-standards:** no concern of a standard touched (retry policy of an HTTP client; no token, secret or foreign
  input handling changed).
- **Trigger questions:**
  - "Our drive calls fail with `DriveServiceUnavailableException` 429 after the drive server's update; does the client
    retry?" → `ddd-module-clouddrive-specialist` (Retries rule, troubleshooting row 429 / 408).
  - "Outbox entries are given up right after the first attempt with 415; up to now they waited a day — why?" →
    `ddd-module-clouddrive-specialist` (Retries rule: from 1.0.4 a permanent 4xx gives up at once; troubleshooting
    row), README "Outbox".
  - "Does the browser sink resend an upload part when the gateway answers 408?" → `ddd-module-clouddrive-specialist`
    › `references/browser-file-sink.md`.
