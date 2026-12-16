# Knowledge check 2.25.0

Version: 2.25.0
Since: v2.24.1

## Changelog entries

- **fix(ai): the drive's model calls outside an agent turn run in an AI usage envelope of their own.** A host whose `AIModelCallGateService::refuseModelCallWithoutUsageScopeOrEnvelope()` (mgamadeus/ddd-ai) refuses calls without an open envelope failed every picture of `app:clouddrive:captions:generate` ("requires an envelope context") and searched the screen's queries untranslated (the refusal was cached as a failed translation). The caption run, the query translation (screen search, the call after the response, commands) and the rerank of content hits now open an envelope through ddd-ai's `AIUsageEnvelopesService` when none is open (`DriveAIUsageEnvelopesService::runInEnvelopeUnlessOneIsOpen()`); inside an open envelope (an agent turn) they keep using it. Scopes, public constants of `DriveAIUsageScope`: `ENVELOPE.CLOUDDRIVE.CAPTIONS`, `ENVELOPE.CLOUDDRIVE.SEARCH.QUERY_TRANSLATION`, `ENVELOPE.CLOUDDRIVE.SEARCH.RERANK` (`ENVELOPE_SCOPES`), plus the model scope `CLOUDDRIVE.SEARCH.QUERY_TRANSLATION`. The envelopes bill no account (tenant-wide infrastructure; overridable: `findBilledAccountIdOfEnvelope()`). A refusal by ddd-ai's gate is no longer cached as a failed translation (`DriveSearchQueryTranslationService::MODEL_CALL_REFUSAL_EXCEPTION_CLASSES`, `isModelCallRefusal()`): the next search asks again. **Host:** register `DriveAIUsageScope::ENVELOPE_SCOPES` where the gate or the usage log checks scopes (README "Install" 10). No ddd-ai floor change: the envelope API (`AIUsageEnvelopesService`, the gate's exceptions) exists since ddd-ai 3.2.0; the suggested `^4.6` stays. The npm side is unchanged. — `ddd-module-clouddrive-specialist` › SKILL.md (row "AI usage envelopes of the drive's model calls", install step 10, troubleshooting row "requires an envelope context" added in this pass, description trigger "captions off or refused for no AI envelope"); references/external-drives-and-search.md › "AI usage envelopes of the drive's model calls" (scopes table, host duty, seams, billed account, refusal not cached) and the query-translation sections (refusal not cached; this pass); README › Install step 10; docblocks of `DriveAIUsageEnvelopesService`, `DriveAIUsageScope`, `DriveCaptionsService`, `DriveSearchQueryTranslationService`

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `CloudDriveModule::AI_USAGE_ENVELOPES_SERVICE_CLASS` | src/Modules/CloudDrive/CloudDriveModule.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveAIUsageEnvelopesService` | src/Domain/CloudDrive/Services/Usage/DriveAIUsageEnvelopesService.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveAIUsageScope` | src/Domain/CloudDrive/Entities/Usage/DriveAIUsageScope.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveCaptionsService::getDriveAIUsageEnvelopesService()` | src/Domain/CloudDrive/Services/AI/Captions/DriveCaptionsService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchPassageRerankService::getDriveAIUsageEnvelopesService()` | src/Domain/CloudDrive/Services/Search/Rerank/DriveSearchPassageRerankService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchQueryTranslationModelService::getDriveAIUsageEnvelopesService()` | src/Domain/CloudDrive/Services/Search/QueryTranslation/DriveSearchQueryTranslationModelService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveSearchQueryTranslationService::MODEL_CALL_REFUSAL_EXCEPTION_CLASSES` | src/Domain/CloudDrive/Services/Search/DriveSearchQueryTranslationService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build the change. `git log v2.24.1..HEAD`: `307244b` fix(ai). Read the
  `## Unreleased` entry and the net diff (services, module, tests, skill, reference, README); web/ unchanged.
- Verified against code: `runInEnvelopeUnlessOneIsOpen()` runs the work directly when ddd-ai's
  `AIUsageEnvelopesService::hasActiveEnvelope()` is true, else `openEnvelope(findBilledAccountIdOfEnvelope() = null,
  scope, CLI or SYSTEM)` and `closeEnvelope()` in `finally`. The caption run wraps all pictures in one envelope, a dry
  run opens none. The translation's `isModelCallRefusal()` matches the four ddd-ai gate exceptions of
  `MODEL_CALL_REFUSAL_EXCEPTION_CLASSES` (all four exist in ddd-ai 4.6.0) and returns `FAILED` without writing the
  cache. `DriveAIUsageEnvelopesService` is in the public `DDD\Domain\CloudDrive\Services\` namespace and registers only
  beside ddd-ai (`getNamespacesRequiringClasses()` with `CloudDriveModule::AI_USAGE_ENVELOPES_SERVICE_CLASS`). The
  envelope API exists since ddd-ai 3.2.0; the changelog now says so instead of "4.6".
- Signatures (`git diff v2.24.1 -- src`): only additions (2 classes, 1 module constant, 3 public getters, 1 public
  constant, 1 protected method); `generateCaptions()` keeps its signature.
- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-specialist` updated by the change (row,
  install step, description trigger "refused for no AI envelope"; 1,023 characters, limit 1,024, no hash character).
  Gap fixed in this pass: a troubleshooting row for the symptom hosts see ("requires an envelope context", searches
  untranslated).
- References and READMEs updated: references/external-drives-and-search.md (new section by the change; two older
  sentences about caching failed translations now name the uncached refusal, this pass); README › Install step 10.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): "a failed or empty
  answer is cached" and "a failed call … is not retried for `failureCacheTtlSeconds`" no longer hold for a gate refusal;
  both amended. No symbol renamed or removed. ddd-ai's skills describe the gate and envelopes generically and need no
  change.
- Standards (`ddd-standards`): no token, signed link, HMAC, secret, setting or env variable added; the envelope scopes
  are constants a host registers, not settings.
- Server messages: no new client-facing message (the refusal is logged at info, not thrown to a client).

## Trigger questions

A session given only the skill descriptions; the skill it picked:

| Question | Picked | Expected |
|---|---|---|
| Since our host's AI gate refuses calls without an envelope, `app:clouddrive:captions:generate` fails every picture with "requires an envelope context". What must the host do? | ddd-module-clouddrive-specialist | ddd-module-clouddrive-specialist |
| Which AI usage scopes does the drive open on its own, and who is billed for the query translation of the file search? | ddd-module-clouddrive-specialist | ddd-module-clouddrive-specialist |
