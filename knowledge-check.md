# Knowledge check 2.2.0

Version: 2.2.0
Since: v2.1.0

## Changelog entries

- **fix: a busy drive is waited for, and its refusal reads as "busy, retry in N s", not as an internal error.** A wave of an agent's tool runs storing pictures (12 at once) beside the person's tile reads used up the drive service's slots; the agent's shell then failed three times as "an internal error occurred … will most likely fail again", the model gave up, and `app:clouddrive:feed:consume` logged CRITICAL for two minutes. - `DriveServiceClient` waits for a busy or restarting service past `maxAttempts` (429 no free slot, 502, 503 but `TENANT_UNAVAILABLE`, 504: `DriveServiceClient::WAIT_BUDGET_STATUS_CODES`, `isWaitedForPastMaxAttempts()`) with the doubled pause, at least the service's `Retry-After`, ±20 % jitter (`computeTransientRefusalDelayMilliseconds()`), up to `service.transientRefusalWaitSeconds` (20) in a worker or command and `transientRefusalWaitSecondsInWebRequest` (2) in a web request (`getTransientRefusalWaitBudgetMilliseconds()`). A seekable stream body is sent again from where it started (`findRewindPositionOfContent()`): the agent file sink's PUT is retried now; an iterable still is not. - A transient refusal (`isTransientRefusalAnswer()`, `isGatewayRefusalAnswer()`) always carries a retry hint (`DriveServiceUnavailableException::$retryAfterSeconds`; the service's `Retry-After`, else `service.transientRefusalRetryAfterSeconds`, 5; also when the service is not reachable) and says so to its caller: "The drive is busy right now (no free slot for this call, still after waiting 20 s); nothing was changed. Retry this call in about 5 s." (`describeTransientRefusalForCaller()`); a 502/504/other 503 keeps the service's text and gets the hint. `DriveServiceUnavailableException::isTransientRefusal()` tells it from a refusal that needs a fix (not configured, transfer credential, 401, 411, 415: no hint). The host's routes answer it as 503 with `Retry-After`; ddd-agents answers a tool call that ends in it as a temporary refusal with that hint (ddd-agents' own change). - Every call names its class for the service's gateway: `X-Drive-Call-Class: interactive` from a web request, `background` from a worker or command (`DriveServiceClient::HEADER_CALL_CLASS`, `findCallClass()`); with ddd-clouddrive-server 3.3.0+ each class keeps a reserve of the slots the other class cannot take, so tool runs and the person's tile reads never starve each other. An older server ignores the header. - The agent file sink takes one of the host's write slots before it writes (`agentFileSink.maxConcurrentWrites`, 4; waits up to `agentFileSink.writeSlotWaitSeconds`, 60, then writes without one; cache locks across the host's processes: `CloudDriveAgentFileSinkService::acquireWriteSlot()`, `releaseWriteSlot()`, `DriveAgentFileSinkWriteSlot`). The slot covers only the write's short calls: the complete no longer waits for the scan inside the call (which held a service slot for up to `scanWaitSeconds`); the sink reads the scan state afterwards, outside the slot, every second up to `scanWaitSeconds` (`waitForScanOfStoredFile()`), so a slot turns over in seconds. Waiting stores look again after a growing pause (250 ms more per look, at most 1 s). Sized and tested for a host with dozens of turn workers: a wave of 34 concurrent writer processes all get a slot within the default wait, never more than 4 at once; 20 concurrent callers get through a drive that takes 4 calls at once within the client's wait budget (`tests/Unit/Concurrency/DriveWritesUnderLoadTest.php`). - `app:clouddrive:feed:consume`: a busy service is a warning, no uncaught exception (the console logged CRITICAL): a single run fails and says so, a worker says so once and waits with a growing pause (`DriveFeedConsume::computeBusyServicePauseSeconds()`, `MIN_BUSY_SERVICE_SLEEP_SECONDS`, `MAX_BUSY_SERVICE_SLEEP_SECONDS`). An event whose handler meets a busy drive counts no attempt and is never dead-lettered for it. - web: a folder card's thumbnail that failed to load is tried again after 2, 5 and 10 s, its file type shown meanwhile (`THUMBNAIL_RETRY_DELAYS_MS`, `thumbnailRetryDelayMsOf()`). — README › client retries (wait budget, refusal text, `isTransientRefusal()`, the call class header and its constants) and Setup › Settings (new `service.*` keys, `agentFileSink`); skill `ddd-module-clouddrive-specialist` troubleshooting rows "calls fail with `DriveServiceUnavailableException` 429 or 408", "the feed stays at one cursor", new rows "thumbnails of the chat folder card …" and "`app:clouddrive:feed:consume` logs CRITICAL"; `references/agent-file-sink.md` › "Write slots" (slots, wait, scan outside the slot); `references/web-screen-and-places.md` › chat widgets (thumbnail retry 2/5/10 s); `config/app/CloudDrive/settings.php` comments.
- **Host / operator:** - Steps: none. New settings in `config/app/CloudDrive/settings.php` (a host whose settings file replaces the module's keeps their defaults unless it sets them): `service.transientRefusalWaitSeconds` (20; 0 restores the old retries, `maxAttempts` only), `service.transientRefusalWaitSecondsInWebRequest` (2), `service.transientRefusalRetryAfterSeconds` (5), `agentFileSink.maxConcurrentWrites` (4, 0 = no limit; keep it well below the service's background slots) and `agentFileSink.writeSlotWaitSeconds` (60). The write slots need a cache that holds locks (Redis, else APCu); without one there is no limit. - New request header `X-Drive-Call-Class: interactive|background` on every call to the drive service. A gateway or proxy in front of the service must pass it through. ddd-clouddrive-server 3.3.0+ keeps a slot reserve per class; an older server ignores the header and works as before (no reserves, every other change of this release applies). - Busy refusals reach the host's routes as 503 with `Retry-After`; the feed consumer logs a warning, not CRITICAL. — CHANGELOG host section; README › Setup › Settings (every new key with its default); skill troubleshooting row 429/408 (`X-Drive-Call-Class`, server 3.3.0+ reserves, older server ignores the header); `references/agent-file-sink.md` › "Write slots" (cache locks Redis/APCu, no limit without one).

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `CloudDriveAgentFileSinkService::DEFAULT_MAX_CONCURRENT_WRITES` | src/Domain/CloudDrive/Services/AI/FileSink/CloudDriveAgentFileSinkService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-file-sink.md |
| `CloudDriveAgentFileSinkService::DEFAULT_WRITE_SLOT_WAIT_SECONDS` | src/Domain/CloudDrive/Services/AI/FileSink/CloudDriveAgentFileSinkService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-file-sink.md |
| `CloudDriveAgentFileSinkService::MAX_WRITE_SLOT_POLL_MILLISECONDS` | src/Domain/CloudDrive/Services/AI/FileSink/CloudDriveAgentFileSinkService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-file-sink.md |
| `CloudDriveAgentFileSinkService::SCAN_POLL_MILLISECONDS` | src/Domain/CloudDrive/Services/AI/FileSink/CloudDriveAgentFileSinkService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-file-sink.md |
| `CloudDriveAgentFileSinkService::WRITE_SLOT_LOCK_KEY_PREFIX` | src/Domain/CloudDrive/Services/AI/FileSink/CloudDriveAgentFileSinkService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-file-sink.md |
| `CloudDriveAgentFileSinkService::WRITE_SLOT_LOCK_SECONDS` | src/Domain/CloudDrive/Services/AI/FileSink/CloudDriveAgentFileSinkService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-file-sink.md |
| `CloudDriveAgentFileSinkService::WRITE_SLOT_POLL_MILLISECONDS` | src/Domain/CloudDrive/Services/AI/FileSink/CloudDriveAgentFileSinkService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-file-sink.md |
| `CloudDriveAgentFileSinkService::acquireWriteSlot()` | src/Domain/CloudDrive/Services/AI/FileSink/CloudDriveAgentFileSinkService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-file-sink.md |
| `CloudDriveAgentFileSinkService::getMaxConcurrentWrites()` | src/Domain/CloudDrive/Services/AI/FileSink/CloudDriveAgentFileSinkService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-file-sink.md |
| `CloudDriveAgentFileSinkService::getWriteSlotWaitMilliseconds()` | src/Domain/CloudDrive/Services/AI/FileSink/CloudDriveAgentFileSinkService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-file-sink.md |
| `CloudDriveAgentFileSinkService::releaseWriteSlot()` | src/Domain/CloudDrive/Services/AI/FileSink/CloudDriveAgentFileSinkService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-file-sink.md |
| `DriveAgentFileSinkWriteSlot` | src/Domain/CloudDrive/Entities/AI/FileSink/DriveAgentFileSinkWriteSlot.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-file-sink.md |
| `DriveServiceClient::CALL_CLASS_BACKGROUND` | src/Domain/CloudDrive/Services/Remote/DriveServiceClient.php | README.md |
| `DriveServiceClient::CALL_CLASS_INTERACTIVE` | src/Domain/CloudDrive/Services/Remote/DriveServiceClient.php | README.md |
| `DriveServiceClient::DEFAULT_TRANSIENT_REFUSAL_RETRY_AFTER_SECONDS` | src/Domain/CloudDrive/Services/Remote/DriveServiceClient.php | README.md |
| `DriveServiceClient::DEFAULT_TRANSIENT_REFUSAL_WAIT_SECONDS` | src/Domain/CloudDrive/Services/Remote/DriveServiceClient.php | README.md |
| `DriveServiceClient::DEFAULT_TRANSIENT_REFUSAL_WAIT_SECONDS_IN_WEB_REQUEST` | src/Domain/CloudDrive/Services/Remote/DriveServiceClient.php | README.md |
| `DriveServiceClient::HEADER_CALL_CLASS` | src/Domain/CloudDrive/Services/Remote/DriveServiceClient.php | README.md |
| `DriveServiceClient::REASON_GATEWAY_UNAVAILABLE` | src/Domain/CloudDrive/Services/Remote/DriveServiceClient.php | README.md |
| `DriveServiceClient::REASON_TOO_MANY_REQUESTS` | src/Domain/CloudDrive/Services/Remote/DriveServiceClient.php | README.md |
| `DriveServiceClient::WAIT_BUDGET_STATUS_CODES` | src/Domain/CloudDrive/Services/Remote/DriveServiceClient.php | README.md |
| `DriveServiceClient::computeTransientRefusalDelayMilliseconds()` | src/Domain/CloudDrive/Services/Remote/DriveServiceClient.php | README.md |
| `DriveServiceClient::findCallClass()` | src/Domain/CloudDrive/Services/Remote/DriveServiceClient.php | README.md |
| `DriveServiceClient::findRewindPositionOfContent()` | src/Domain/CloudDrive/Services/Remote/DriveServiceClient.php | README.md |
| `DriveServiceClient::getTransientRefusalRetryAfterSeconds()` | src/Domain/CloudDrive/Services/Remote/DriveServiceClient.php | README.md |
| `DriveServiceClient::getTransientRefusalWaitBudgetMilliseconds()` | src/Domain/CloudDrive/Services/Remote/DriveServiceClient.php | README.md |
| `DriveServiceClient::isGatewayRefusalAnswer()` | src/Domain/CloudDrive/Services/Remote/DriveServiceClient.php | README.md |
| `DriveServiceClient::isTransientRefusalAnswer()` | src/Domain/CloudDrive/Services/Remote/DriveServiceClient.php | README.md |
| `DriveServiceClient::isWaitedForPastMaxAttempts()` | src/Domain/CloudDrive/Services/Remote/DriveServiceClient.php | README.md |
| `DriveServiceUnavailableException::isTransientRefusal()` | src/Domain/CloudDrive/Exceptions/DriveServiceUnavailableException.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |

## Knowledge pass (a fresh session, not the one that built the change)

Checked by a session that did not build the change, over `git diff v2.1.0..HEAD` (fee2800, 04266e8), `## Unreleased`,
README, the skill, its references and `config/app/CloudDrive/settings.php`.

- **Code against docs (checked):** `DriveServiceClient` defaults 20 / 2 / 5 s and `WAIT_BUDGET_STATUS_CODES`
  [429, 502, 503, 504] match README and settings; `HEADER_CALL_CLASS` `X-Drive-Call-Class` with `interactive` /
  `background`; sink defaults 4 slots, 60 s wait, poll 250 ms up to 1 s, lock key prefix as documented; the feed
  command warns on `isTransientRefusal()` and pauses between `MIN_BUSY_SERVICE_SLEEP_SECONDS` and
  `MAX_BUSY_SERVICE_SLEEP_SECONDS`; web `THUMBNAIL_RETRY_DELAYS_MS` [2000, 5000, 10000] (internal, not exported).
  Unit suite green (725 tests, 80 skipped: integration and peer-dependent cases), web `npm test` 310 pass, `tsc` clean.
- **ddd-standards / untrusted input:** no own token, HMAC or secret; no env variable for a setting (the new keys are
  config settings); the write slots use Core's cache locks (`acquireLock` / `releaseLock`), no own lock format.
- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-specialist` — description gains "or busy"
  beside "a drive call answers 4xx/503" (shortened "no drive outcomes in the conversation view" to stay at 1,006
  characters); two new troubleshooting rows (thumbnails during a picture wave, feed consumer CRITICAL). No new skill.
- References and READMEs updated: `references/web-screen-and-places.md` (thumbnail retry, added in this pass),
  `references/agent-file-sink.md` "Write slots" (with the feature), README client retries and Settings (with the
  feature), CHANGELOG host / operator section (rewritten in this pass: settings, header, older-server compatibility).
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): the README sentence
  "never a streamed body" was replaced with the feature (a seekable stream is retried now, an iterable is not); the 429
  troubleshooting row no longer says a streamed upload is never retried. Nothing renamed or removed.
- Version fields of the release: `composer.json`, `web/package.json`, `web/i18n-keys.json`, SKILL.md
  `metadata.version`.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "The drive answers no free slot (429) and the agent's shell fails with 'busy, retry in N s'." →
    `ddd-module-clouddrive-specialist` (row "calls fail with `DriveServiceUnavailableException` 429 or 408"; README
    client retries); the server side in `ddd-clouddrive-server`'s gateway docs (slot reserves).
  - "Thumbnails answer 503 during a picture wave and the folder card shows only file types." →
    `ddd-module-clouddrive-specialist` (row "thumbnails of the chat folder card …", `web-screen-and-places.md`,
    `agent-file-sink.md` "Write slots" for `agentFileSink.maxConcurrentWrites`).
  - "The feed consumer logs CRITICAL while the drive is busy." → `ddd-module-clouddrive-specialist` (row
    "`app:clouddrive:feed:consume` logs CRITICAL").
  - "How many agent picture stores write at once, and what if a wave of dozens of tool runs stores together?" →
    `agent-file-sink.md` "Write slots".
