# Knowledge check 0.10.2

Version: 0.10.2
Since: v0.10.1

## Changelog entries

- **Changed: a halted feed worker stays up.** `app:clouddrive:feed:consume --loopSeconds` with a halted consumer
  (`CURSOR_FROM_OTHER_EPOCH`) waits instead of exiting with failure, looks again every `--haltedSleepSeconds`
  (`DriveFeedConsume::DEFAULT_HALTED_SLEEP_SECONDS`, 60) and reads on after `app:clouddrive:feed:reset-cursor`; a single
  run still ends with failure — README › Change feed and outbox (options list; "Epoch and halt"), README › Restore drill
  (steps 2 and 3: cron vs worker, no restart, added by this pass), SKILL.md › Troubleshooting (row "the feed consumer
  ends with failure (a cron) or its worker waits", cause and worker behaviour completed by this pass); doc comment of
  `DriveFeedConsume`

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|

No new class, interface or trait. New public member (the report counts classes only):
`DriveFeedConsume::DEFAULT_HALTED_SLEEP_SECONDS` (src/Symfony/Commands/CloudDriveClient/DriveFeedConsume.php) — named
in the CHANGELOG and SKILL.md › Troubleshooting. New option `--haltedSleepSeconds` — README and SKILL.md. The protected
hooks `getDriveFeedConsumerService()`, `acquireConsumerLock()`, `releaseConsumerLock()`, `sleepWhileHalted()` are seams
for tests and subclasses (used by the test's staged command), not named in the knowledge.

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build 0.10.2; read `git diff v0.10.1..HEAD` (command, test and fakes,
  README, SKILL.md, CHANGELOG), checked `DriveFeedConsumerService` (a halted row returns before any call, so the
  CRITICAL issue-log entry is written once, at the halt), and searched README, AGENTS.md, the skill with its references,
  `docs/` and `web/README.md` for `epoch`, `halt`, `restart`, `crash`, `loopSeconds` and `feed:consume`.
- Skills new or updated, their `description` triggers: no new skill. `ddd-module-clouddrive-specialist`: the
  description already carries "the feed halts after a service restore" (1022 characters, no `#`, double-quoted, not
  changed); the Troubleshooting row names the epoch format, every cause of an epoch change and that a worker reads on
  without a restart.
- References and READMEs updated: README › Restore drill — the intro lists failover, point-in-time recovery, another
  cluster and an import beside a restore in place; step 1 says only the restore in place needs app:drive:feed:new-epoch;
  step 2 says a cron fails every minute while a worker stays up; step 3 says a worker reads on within
  `--haltedSleepSeconds`.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): the doc comment of
  `DriveFeedConsumerCursor::$epoch` gave the old two-part epoch `<system identifier>.<restore generation>`; now
  `<system identifier>.<timeline>.<restore generation>` as in README and the service API. No document said the worker
  crash-loops or must be restarted. The older changelog entry of the epoch (the command ends with failure) describes
  its release and stays.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "After the drive service failed over, our feed worker logs halted (CURSOR_FROM_OTHER_EPOCH) and just sits there —
     do we restart it?" → `ddd-module-clouddrive-specialist` (description "the feed halts after a service restore");
     SKILL.md › Troubleshooting → README › Restore drill: reset the cursor, the worker reads on by itself.
  2. "How long does a halted feed worker wait before it notices the reset?" → same skill; `--haltedSleepSeconds`,
     default 60 (`DriveFeedConsume::DEFAULT_HALTED_SLEEP_SECONDS`).
- `ddd-knowledge-check report --since v0.10.1` / `check`: 0 new symbols, consistency 437 symbols and 18 links,
  0 findings, OK.

## Open points for the maintainer

- The skill description names only "after a service restore"; failover and point-in-time recovery reach the same row
  through the body. Widening the trigger needs room in the 1024-character description.
- A worker whose `--loopSeconds` ends while halted exits with success (its loop ended); a process manager restarts it
  as after any loop, and it halts again without a second CRITICAL entry. Intended, not documented beyond "stays up".
