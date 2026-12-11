# Knowledge check 1.0.6

Version: 1.0.6
Since: v1.0.5

## Changelog entries

- **fix(cache):** the client's cache keys and locks of database data carry the active database scope (`EntityManagerFactory::getActiveScopeCacheKeyPrefix()`, 16 hex characters of its hash): the cached root path and root ancestors of an external drive, the completion lock of an external upload, the `clouddrive_outbox_send` lock and the `clouddrive_feed_consume_<consumer>` locks. A process that switches tenant databases never reads another tenant's cached path, and one tenant's sender or consumer no longer blocks another's. Without an active scope every key is byte-identical to before. Requires `mgamadeus/ddd` ^4.1.0. No host step. — `.claude/skills/ddd-module-clouddrive-specialist/SKILL.md` › Installation step 4 (the scoped locks and cached root path / ancestors, one sender and one consumer per tenant database); `references/external-drives-and-search.md` (root ancestors cached per database scope); README.md › "Change feed and outbox" (one run per consumer and database scope; one sender at a time per database scope); docblocks of `ExternalDriveAdminService::buildRootCacheKey()`, `buildCompletionLockKey()`, `DriveOutboxSend::getSenderLockKey()`, `DriveFeedConsume::buildConsumerLockKey()`; CHANGELOG.md (dependency floor).

## New symbols

None: no public symbol is new since v1.0.5.

## Knowledge pass (a fresh session, not the one that built the change)

Checked by a session that did not build the change, over `git diff v1.0.5..HEAD` (`ExternalDriveAdminService`,
`DriveOutboxSend`, `DriveFeedConsume`, `tests/Unit/Feed/DriveScopedCacheKeysTest.php`, skill, reference, CHANGELOG,
`composer.json`) against Core 4.1.0's `ddd-service-specialist` › `references/database-scopes.md`.

- **Review:**
  - Byte-identical without a scope, checked against the v1.0.5 code: root path / ancestors
    `<PREFIX><spaceId>_<sha1(rootItemId)>`, completion lock `<PREFIX><blobId>`, `clouddrive_outbox_send`,
    `clouddrive_feed_consume_<consumer>` — `buildScopeKeyPart()` answers `''`, the outbox key falls back to the bare
    `LOCK_KEY`. The test pins all five. A rolling deploy keeps one lock name for an old and a new unscoped process.
  - With a scope: 16 hex characters of `sha1(<scope>[@<generation>]|)` and `_`, no `@` / `|` in a key; the generation
    is part of it.
  - Coverage: these five are the package's only `Cache` keys and locks (all depend on database rows: the space's
    connection, the blob row, the outbox table, the cursor row). No content, config or URL key exists in the package to
    leave out.
  - Locks: the outbox entries and the feed cursor live in the tenant's database, so one sender and one consumer per
    tenant is the intended unit; a single global lock would let one tenant's `--loopSeconds` sender starve every other
    tenant. Safe: the operation key of an entry is fixed at enqueue and the service replays a repeat, so even an
    overlap would not do a call twice. Without a scope the behaviour is unchanged.
  - Nit, not changed: `DriveOutboxSend` recomputes its key on acquire, refresh and release while `DriveFeedConsume`
    fixes it once per run; both are consistent as long as the scope does not switch inside a run (nothing in the
    package switches it). Three copies of `buildScopeKeyPart()` (one per class) — a Core helper would remove them.
- **Changes in this pass (own commit `docs:`):** SKILL.md — the scope paragraph was inserted inside the sentence
  "No drive worker, transport or cron in the host", splitting it; moved after it. README — "one sender at a time" and
  "one run per consumer" said a global lock; now per database scope.
- **Gates:** `vendor/bin/phpunit` green (691 tests, 80 skipped: integration suites without a drive service);
  `ddd-knowledge-check release --since v1.0.5` green with the four version fields (`composer.json`, `web/package.json`,
  `web/i18n-keys.json`, SKILL.md `metadata.version`) set to 1.0.6 for the run and restored afterwards. No web change.
- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-specialist` updated (installation step 4)
  and its reference `external-drives-and-search.md`. The description routes "feed" and "outbox"; no new skill.
- References and READMEs updated: README "Change feed and outbox"; `references/external-drives-and-search.md`.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): README's global "one
  sender at a time" / "one run per consumer"; nothing renamed or removed.
- **ddd-standards:** no concern of a standard touched (cache keys and locks; no token, secret or foreign input).
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "Our worker switches tenant databases; does one tenant's `app:clouddrive:outbox:send` block the other tenants'?" →
    `ddd-module-clouddrive-specialist` (installation step 4), README "Change feed and outbox".
  - "Can a cached root path of a connected drive leak to another tenant database?" →
    `ddd-module-clouddrive-specialist` › `references/external-drives-and-search.md`; the scope itself:
    `ddd-service-specialist` › database scopes.
