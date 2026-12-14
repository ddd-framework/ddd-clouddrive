# Knowledge check 2.20.2

Version: 2.20.2
Since: v2.20.1

## Changelog entries

- **fix: the first open of a connected drive's file is a waiting state, not an error.** With a drive service that scans in its queue, `POST …/external/items/{id}/content` threw 400 `"X.pdf" was not released by the intake (PENDING)` and every later open fetched the file from the provider again. Now the route answers 200 with `DriveExternalContentResponseDto`: `state` READY with `grant`, or PENDING with `reasonCode` SCAN_PENDING and `retryAfterSeconds` (also the `Retry-After` header). The rendition row of the first fetch is kept by item, provider revision and format while its blob is in the scan (`ExternalDriveContentService::findOrStartMaterialization()`, `DriveExternalMaterialization`), so a repeated open reads the blob's state only and never downloads the bytes again. The malware scan itself is unchanged. — ddd-module-clouddrive-specialist › references/external-drives-and-search.md › routes table (`POST /items/{id}/content` → `DriveExternalContentResponseDto`) and "Content while the scan runs" (`findOrStartMaterialization()`, `DriveExternalMaterialization`, no second provider fetch); SKILL.md troubleshooting row "was not released by the intake (PENDING)"
- **fix: a blocked file is refused with a readable reason code.** `DriveExternalContentNotReleasedException` (400, the refusal shape of connected drives plus `stateReasonCode`, `retryAfterSeconds`): `CONTENT_INFECTED`, `CONTENT_BLOCKED`, `CONTENT_SCAN_FAILED` (and `SCAN_PENDING` from `createContentGrant()` and `materializeAs()`, which keep throwing for agent reads, ZIPs and copies); the sentence never names the raw blob state. — ddd-module-clouddrive-specialist › references/external-drives-and-search.md › "Content while the scan runs" (caller table: the content route vs `createContentGrant()` / `materializeAs()`; `DriveExternalContentNotReleasedException` reason codes, `stateReasonCode`, `retryAfterSeconds`); SKILL.md troubleshooting row
- **feat (web): the drive screen waits for the check by itself.** `getDownload` of the connected-drive adapter asks again after `retryAfterSeconds` (bounded to about two minutes, `requestExternalDriveContentGrant()`), shows a loading notice "Being checked – the preview opens by itself" / "Being checked – the download starts by itself", then opens the preview or starts the download; blocked files show their reason in the reader's language. — ddd-module-clouddrive-specialist › references/external-drives-and-search.md › "Content while the scan runs" (web paragraph: `requestExternalDriveContentGrant()`, `EXTERNAL_CONTENT_CHECK_MAX_WAIT_MS`, `announceContentCheck`, `driveReasonTexts.ts`); web/README.md › connected drives, "Adapter" bullet
- Additive API: `ExternalDriveAdminService::requestContentGrant()`, `DriveExternalContentAnswer`, `DriveExternalContentResponseDto` (the route's return type; the OpenAPI schema gains `state`, `reasonCode`, `retryAfterSeconds`, `grant` becomes optional), web type `DriveExternalContentResponse` (the hook `useExternalDriveContentMutation` answers it; code that read `grant` directly checks `state` first), `ExternalDriveFileActionContext::announceContentCheck` / `waitForContentCheck`. — ddd-module-clouddrive-specialist › references/external-drives-and-search.md › routes table and "Content while the scan runs" (`requestContentGrant()`, `DriveExternalContentAnswer`, `DriveExternalContentResponseDto`, `announceContentCheck`); web/README.md › "Adapter" bullet (`DriveExternalContentResponse`, `useExternalDriveContentMutation` checks `state` first)
- **Host notes:** update the Composer and the npm package together (an older screen reads a PENDING answer as a missing link). New text keys to translate (`web/i18n-keys.json`, each with a translator hint): `Being checked – the preview opens by itself__drive-content-check`, `Being checked – the download starts by itself__drive-content-check`, `The check of “%name%” takes longer than usual. Try again in a few minutes.__drive-content-check`, `The drive answered without a content link.__drive-content-check`, and with context `drive-reason`: `This file is still being checked for malware. Try again in a moment.`, `This file cannot be opened: the malware check found malware in it.`, `This file cannot be opened: it was blocked by the malware check or the type rules.`, `This file cannot be opened yet: its malware check could not run. It is checked again later.` New server message texts in `i18n/server-messages.json`. No schema change. — web/README.md › "Adapter" bullet (move the npm package with the Composer package); web/README.md › texts section (`i18n-keys.json` with hints, contexts `drive-content-check`, `drive-reason`); CHANGELOG host notes

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `DriveExternalContentAnswer` | src/Domain/CloudDrive/Entities/External/DriveExternalContentAnswer.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveExternalContentNotReleasedException` | src/Domain/CloudDrive/Exceptions/DriveExternalContentNotReleasedException.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveExternalContentResponseDto` | src/Presentation/Api/Admin/CloudDrive/Dtos/DriveExternalContentResponseDto.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveExternalMaterialization` | src/Domain/CloudDrive/Entities/External/DriveExternalMaterialization.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `ExternalDriveAdminService::requestContentGrant()` | src/Domain/CloudDrive/Services/AI/External/ExternalDriveAdminService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `ExternalDriveContentService::CONTENT_SCAN_RETRY_AFTER_SECONDS` | src/Domain/CloudDrive/Services/AI/External/ExternalDriveContentService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `ExternalDriveContentService::findOrStartMaterialization()` | src/Domain/CloudDrive/Services/AI/External/ExternalDriveContentService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |

## Knowledge pass (a fresh session, not the one that built the change)

Checked by a session that did not build the change, over `git diff v2.20.1..HEAD` (7b1ae69), `## Unreleased`, the
skill `ddd-module-clouddrive-specialist` (SKILL.md, references/external-drives-and-search.md, references/agent-part.md),
README.md and web/README.md, against `ExternalDriveAdminService::requestContentGrant()` / `createContentGrant()`,
`ExternalDriveContentService::findOrStartMaterialization()`, `DriveExternalContentNotReleasedException`,
`CloudDriveExternalControllerTrait::createExternalDriveItemContent()` and `web/src/screen/externalDriveContent.ts`.

- **Version:** 2.20.2 (patch on `release/2.20.x`: a fix with additive API; the content route's answer gains `state`,
  `reasonCode`, `retryAfterSeconds`, `grant` becomes optional). Not breaking for the package's own screen; a host's own
  caller of the content route checks `state` first. The Composer and the npm package move together: an npm package
  before 2.20.2 reads a PENDING answer as a missing link.
- Skills new or updated, their `description` triggers: no new skill, no description change (it names connected drives
  and "a download fails"; the description is at its length limit). The change added the SKILL.md troubleshooting row
  for the first open that fails with "(PENDING)".
- References and READMEs updated: with the change, external-drives-and-search.md (routes table, new section "Content
  while the scan runs", contents line). In this pass: web/README.md › connected drives, "Adapter" bullet (the PENDING
  answer, `DriveExternalContentResponse`, `requestExternalDriveContentGrant()`, the waiting notice, the reason codes,
  the npm/Composer pairing).
- Stale knowledge removed: the web README said only "download and preview through `/content`" (a grant always); now
  names the waiting state. No other text said the content route throws while the scan runs; the agent reads
  (agent-part.md: `PENDING_SCAN`) are unchanged and still hold. `i18n/server-messages.json` names the new origin
  `requestContentGrant`.
- Standards: the content URL stays the existing signed grant (no new token or secret); no setting or env variable
  (`retryAfterSeconds` is a constant with a protected hook, `getContentScanRetryAfterSeconds()`).
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "Opening a Google Drive file in the drive screen fails the first time with 'was not released by the intake
    (PENDING)', 25 s later it works" → `ddd-module-clouddrive-specialist` (SKILL.md troubleshooting row;
    external-drives-and-search.md › Content while the scan runs).
  - "Does every open of a connected drive's file download it from Google again while the scan runs?" → same skill
    (`findOrStartMaterialization()`, the rendition row kept by revision and format).
  - "What do CONTENT_INFECTED, CONTENT_BLOCKED and CONTENT_SCAN_FAILED mean on a connected drive's file?" → same skill
    (`DriveExternalContentNotReleasedException`).
  - "Our own screen calls useExternalDriveContentMutation and now gets no grant; how do I wait for the check?" → same
    skill, web/README.md › Adapter (`state` PENDING, `retryAfterSeconds`, `requestExternalDriveContentGrant()`).
- Host notes: update `mgamadeus/ddd-clouddrive` and `@mgamadeus/ddd-clouddrive` together; translate the 8 new text keys
  of `web/i18n-keys.json` (contexts `drive-content-check`, `drive-reason`); no schema change.
- Review findings: none beyond the web README gap filled above.
- Gates (versions bumped to 2.20.2 for the run, then restored): `ddd-knowledge-check release` OK (7 new symbols,
  7 named, 0 left out, 0 not named; 1506 symbols and 25 links, 0 findings); `ddd-server-messages build --check`
  94 messages, 0 problems; web `tsc -p .` and `i18n:check` clean.
