# Knowledge check 0.18.2

Version: 0.18.2
Since: v0.18.1

## Changelog entries

- fix(agent): own material reads the same in every tool. `getDriveFile` and the result of `copyFiles` (a copy into a space of this store, `CloudDriveAgentDriveStoreService::saveDriveFiles()`) now mark the conversation's own download or copy like `listFiles` and `findFiles` (`CloudDriveAgentDriveStoreService::markOwnMaterialOfCall()`). Before, `getDriveFile` said `written by a third party` for the agent's own web download, and a copy said `written by a third party` in its own result but `yours, made in this conversation …` in the next listing. — `ddd-module-clouddrive-specialist` › references/agent-part.md, "File changes of a call" (the paragraph "The listings say it, too", now naming `getDriveFile` and `copyFiles`).

## New symbols

None: no public symbol is new since v0.18.1.

## Knowledge pass (a fresh session, not the one that built the change)

Done by a session that did not build the change, over `git diff v0.18.1` and the `## Unreleased` entry.

- Skills new or updated, their `description` triggers: no new skill, no description change; `ddd-module-clouddrive-specialist`
  already routes the agent part (own material, file states).
- References and READMEs updated: agent-part.md (with the change). Nothing else: the ddd-agents reference
  (agent-files-and-connected-drives.md, the state table) says "a store that knows the conversation's own material
  replaces `written by a third party`" without naming tools, and still holds.
- Stale knowledge removed: none found; no text said `getDriveFile` or a copy shows `written by a third party` for own
  material.
- `ddd-standards` / untrusted input: no token, link, secret, env variable or setting; no new sink.
- Trigger questions:
  - "`getDriveFile` on the agent's own web download says `written by a third party` but `listFiles` says `your web
    download of this conversation`; which is right?" → `ddd-module-clouddrive-specialist` (agent-part.md, "File
    changes of a call").
  - "Does `copyFiles` show the copy it just made as the conversation's own?" → same.

## Review findings

- (d) The untrusted-content signal is intact: `markOwnMaterialOfCall()` only replaces the state text
  `written by a third party` of a file the calling conversation made; both own states name the outside content and are
  in ddd-agents' `AgentDriveFile::STATES_WITH_THIRD_PARTY_CONTENT`; `DriveNode::$isContentUntrusted` and the copy's
  `isContentUntrusted` write field (`buildCopyWriteFields()`) are unchanged. Folders and other states are skipped.
- Cost: `getDriveFile` reads the conversation's file-change record once for one file, only when that file is
  `written by a third party`; `copyFiles` once per call over its saved files.
- (e) No object list on the public surface: `getDriveFile` wraps its one file in the set `AgentDriveFiles`.
- No test covers the two new call sites (the marking itself is covered since 0.18.1).
