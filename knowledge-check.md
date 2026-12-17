# Knowledge check 2.28.0

Version: 2.28.0
Since: v2.27.0

## Changelog entries

- **feat(agents): a connected-drive file is copied into our drive inside a host write slot (pairs with ddd-agents' background `copyFiles` with parallel slices, same Unreleased).** ddd-agents now copies a large `copyFiles` in a background job, several slices of files side by side, each slice one `saveDriveFiles()` call in a process of its own. Each `external/<id>` source is now copied inside one of the host's write slots (`CloudDriveAgentDriveStoreService::copyExternalItemIntoDriveInWriteSlot()`, `CloudDrive.settings.agentFileSink.maxConcurrentWrites`, default 4; the slot is given back also after a refusal), so the slices together stay within the drive service's write budget; without a slot limit (0, or no cache that holds locks) nothing changes. The per-file flow and the scan are unchanged by the slot (the entry below changes the flow and the scan). Where a large copy spends its time: skill reference `agent-part.md`, "External drives for the agent". **Hosts:** nothing to change for the slot. — skill `ddd-module-clouddrive-specialist`, `references/agent-part.md` › "External drives for the agent" (`CloudDriveAgentDriveStoreService::copyExternalItemIntoDriveInWriteSlot()`, `CloudDrive.settings.agentFileSink.maxConcurrentWrites`, the background slices of ddd-agents), `references/agent-file-sink.md` (the write slot)
- **feat(scan): the malware scan is asynchronous on every path into the drive, and a copy from a connected drive whose provider checks files itself is no longer scanned by the drive (security change).** No write waits for the scan any more: the browser upload (the host's route drops a client's `scanWaitSeconds`), the agent's save and copy, imports from file sources (`DriveImportsService` waited up to 20 s per file; `DriveImportOptions::$scanWaitSeconds` is ignored), copies from a connected drive (they no longer go through the connected drive's intake), the browser sink (the logo and design tokens waited up to 45 s) and files of tools (`AgentFileToStore::$scanWaitSeconds` is ignored). A file is PENDING (being checked, no content for anyone) until released. A refusal is reported afterwards: to the agent conversation that wrote it (as before) and, new, to the host's `DriveRefusedFileListenerInterface`s (tag `clouddrive.refused_file_listener`, a `DriveRefusedFile` with the owner to tell). What is no longer scanned and why: a copy from a connected drive whose provider adapter declares its own malware check (`DriveProviderMalwareScanDeclaringAdapterInterface`; ddd-agents' Google Drive adapter: files up to 100 MB, downloaded without `acknowledgeAbuse`, so Google refuses every file it flagged) is released on the provider's verdict, default and without a host switch, when the provider's size and the bytes read are within the limit and the file is no archive (zip, 7z, rar, tar, gz, …); Google's exports of native documents count as checked. Larger files, archives, adapters without a declaration (FAKE, a provider added later) and every other write keep our scan; the type policy runs for every file. The drive service decides it again from the bytes and answers D5 `scanVerdictOrigin` `PROVIDER` / `OWN_SCAN` (`DriveFileVersionState::$scanVerdictOrigin`). Needs the drive service release with L2 `providerScanVerdictEnabled` (roll it out first); against an older service nothing is claimed and every copy is scanned as before. This changes the earlier rule that a copy from a connected drive into our drive is always scanned. A copy of a connected-drive file now costs one provider download, one upload and at most one queued scan (the entry above named two uploads, a download from the service and two scans: the flow before this change). **Pairing and rollout:** `mgamadeus/ddd-clouddrive-server` 3.21.0 first (it announces the verdict in L2), then this release together with `mgamadeus/ddd-agents` 3.4.0. **Hosts:** to tell an owner about a file the scan refused after the write, implement `DriveRefusedFileListenerInterface` (autoconfigured by its tag `clouddrive.refused_file_listener`, `onFileRefused(DriveRefusedFile)`, at least once: key on the version id); without one, only the writing agent's conversation hears of it. A client that sent `scanWaitSeconds` to the host's upload route gets PENDING at once and shows "being checked". **Security note:** copies from a connected drive whose provider checks files (Google Drive, up to 100 MB, no archive) skip our own scan; an audit finds them by D5 `scanVerdictOrigin` `PROVIDER` (server: `stateReasonCode` `PROVIDER_SCANNED`). No setting turns it off; a host that wants our scan for every copy overrides `ExternalDriveProviderMalwareScansService::findProviderMalwareScanOfAdapter()` to answer null (an adapter without the declaration keeps our scan anyway). — skill `ddd-module-clouddrive-specialist` (SKILL.md: imports without a scan wait, the trap "the scan blocks the copy"), `references/scan-and-malware-scanners.md` (asynchronous scan on every path, `DriveRefusedFileListenerInterface` / `DriveRefusedFile`, L2 `DriveServiceSettings::$providerScanVerdictEnabled`), `references/external-drives-and-search.md` › Copy into our spaces (`ExternalDriveContentService::fetchContentForCopy()`, `DriveProviderMalwareScanDeclaringAdapterInterface`, `ExternalDriveProviderMalwareScansService`, D5 `scanVerdictOrigin`), `references/copy-origin.md`, `references/agent-file-sink.md`, `references/browser-file-sink.md`, README (feed, imports)

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `DriveFeedConsumerService::buildRefusedFile()` | src/Domain/CloudDrive/Services/Feed/DriveFeedConsumerService.php | .claude/skills/ddd-module-clouddrive-specialist/references/scan-and-malware-scanners.md |
| `DriveFeedConsumerService::setRefusedFileListeners()` | src/Domain/CloudDrive/Services/Feed/DriveFeedConsumerService.php | .claude/skills/ddd-module-clouddrive-specialist/references/scan-and-malware-scanners.md |
| `DriveFileVersionState::$scanVerdictOrigin` | src/Domain/CloudDrive/Entities/Versions/DriveFileVersionState.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveFileWrite::$providerMalwareScanMaxBytes` | src/Domain/CloudDrive/Entities/Versions/DriveFileWrite.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveFileWriteFields::$providerMalwareScanMaxBytes` | src/Domain/CloudDrive/Entities/Versions/DriveFileWriteFields.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveImportOptions::$providerMalwareScanMaxBytes` | src/Domain/CloudDrive/Entities/Imports/DriveImportOptions.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveImportedFile::$isProviderMalwareScanClaimed` | src/Domain/CloudDrive/Entities/Imports/DriveImportedFile.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveProviderMalwareScan` | src/Domain/CloudDrive/Entities/External/DriveProviderMalwareScan.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveProviderMalwareScanDeclaringAdapterInterface` | src/Domain/CloudDrive/Services/AI/External/DriveProviderMalwareScanDeclaringAdapterInterface.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `DriveRefusedFile` | src/Domain/CloudDrive/Entities/Feed/DriveRefusedFile.php | .claude/skills/ddd-module-clouddrive-specialist/references/scan-and-malware-scanners.md |
| `DriveRefusedFileListenerInterface` | src/Domain/CloudDrive/Services/DriveRefusedFileListenerInterface.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |
| `DriveServiceSettings::$providerScanVerdictEnabled` | src/Domain/CloudDrive/Entities/Settings/DriveServiceSettings.php | .claude/skills/ddd-module-clouddrive-specialist/references/scan-and-malware-scanners.md |
| `DriveServiceSettings::$providerScanVerdictMaxFileBytes` | src/Domain/CloudDrive/Entities/Settings/DriveServiceSettings.php | .claude/skills/ddd-module-clouddrive-specialist/references/scan-and-malware-scanners.md |
| `DriveServiceSettingsService::findProviderScanVerdictMaxFileBytes()` | src/Domain/CloudDrive/Services/DriveServiceSettingsService.php | .claude/skills/ddd-module-clouddrive-specialist/references/scan-and-malware-scanners.md |
| `ExternalDriveAdminService::measureContentTypeOfCopy()` | src/Domain/CloudDrive/Services/AI/External/ExternalDriveAdminService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |
| `ExternalDriveContentService::fetchContentForCopy()` | src/Domain/CloudDrive/Services/AI/External/ExternalDriveContentService.php | .claude/skills/ddd-module-clouddrive-specialist/references/agent-part.md |
| `ExternalDriveProviderMalwareScansService` | src/Domain/CloudDrive/Services/AI/External/ExternalDriveProviderMalwareScansService.php | .claude/skills/ddd-module-clouddrive-specialist/references/external-drives-and-search.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-specialist` updated (SKILL.md and the
  references above). Description unchanged: it stands at 1,023 of 1,024 characters; "a file stays BLOCKED", "connected
  drives", "imports" and "wiring agent, browser, sinks" already route scan, copy and refusal questions here.
- References and READMEs updated by the knowledge pass: the changelog's second entry now names the pairing and rollout
  order (`mgamadeus/ddd-clouddrive-server` 3.21.0 first, then this release with `mgamadeus/ddd-agents` 3.4.0), the host
  step (`DriveRefusedFileListenerInterface`, its tag, at-least-once delivery), the security note (provider-checked copies up to
  100 MB, no archive, skip our scan; audit by `scanVerdictOrigin`) and the way to keep our scan for every copy (override
  `ExternalDriveProviderMalwareScansService::findProviderMalwareScanOfAdapter()`), also added to
  `references/external-drives-and-search.md`; the first entry no longer says the scan is unchanged.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here):
  `references/agent-part.md` ended "The per-file flow and the scan are unchanged" after describing the new flow: now
  the slot changes nothing else. The table of `references/external-drives-and-search.md` › Content while the scan runs
  listed "copies" under `materialize()`: now copies between two connections only, a copy into our spaces passes no
  intake. README › Rescans said "the ingest of a connected drive's upload waits at most `scanWaitSeconds`" without
  saying which way: now the intake of an upload INTO a connected drive (still waits), every write into our drive
  answers before its scan. `scanWaitSeconds` of `DriveImportOptions` is marked ignored in the README and
  `references/copy-origin.md` (with the new `providerMalwareScanMaxBytes`). Docblocks that still described a scan wait:
  `CloudDriveAgentFileSinkService` (class: "the drive's scan waited for inside the complete", "the scan is waited for
  afterwards ... by short reads"; `writeFileInSpace()`), `CloudDriveAgentDriveStoreService::copyExternalItemIntoDriveInWriteSlot()`
  ("the intake", "the scan is unchanged") and `ExternalDriveAgentStoreService::copyItemIntoDrive()` ("materialised").
  No symbol renamed or removed; ddd-agents names `copyItemIntoDrive()` / `saveDriveFiles()` only, both unchanged.
- ddd-standards: no own token, signed link, HMAC format, secret or env variable. The provider claim is not a setting
  from the environment: the declaration is code (`DriveProviderMalwareScanDeclaringAdapterInterface`,
  `ExternalDriveProviderMalwareScansService::DECLARATIONS_BY_ADAPTER_CLASS`), the limit comes from the service's L2
  answer, and the drive service measures the bytes again (foreign input is not trusted). The write slot reuses the
  Core cache lock (`Cache::acquireLock()`) and the existing setting `CloudDrive.settings.agentFileSink.maxConcurrentWrites`.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "Copies from a user's Google Drive into our drive come back PENDING and the agent no longer waits for the scan —
    how do we learn that a copy was refused, and how do we tell the file's owner?" → `ddd-module-clouddrive-specialist`
    (`references/scan-and-malware-scanners.md`: feed `BLOCKED`, `DriveRefusedFileListenerInterface`, `DriveRefusedFile::findOwnerPrincipalKey()`).
  - "Why is a file copied from Google Drive released without our ClamAV scan, and can we force our scan?" →
    `ddd-module-clouddrive-specialist` (`references/external-drives-and-search.md` › Copy into our spaces: provider
    verdict, limits, override of `findProviderMalwareScanOfAdapter()`).
  - "A background copyFiles of 300 Drive files runs in several slices at once — what keeps them from flooding the drive
    service?" → `ddd-module-clouddrive-specialist` (`references/agent-part.md` › External drives for the agent: write
    slots, `CloudDrive.settings.agentFileSink.maxConcurrentWrites`).
