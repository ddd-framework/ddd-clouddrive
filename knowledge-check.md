# Knowledge check 0.11.4

Version: 0.11.4
Since: v0.11.3

## Changelog entries

- **Changed: `CloudDrive.Management` decision criteria** are one line of at most 200 characters (a test holds the limit). Kept: file facts and versions, also of a file named only by its number, folders, trash, quota, a failed scan, a folder opened beside the chat, and the pointer of a connected Google Drive (`drivespaces/<name>`) to `Agent.Connections.Files`; commit, organize, history and write lock stay in the skill's description. — config/app/AI/Skills/CloudDrive/Management.md (frontmatter); references/agent-part.md "The skill `CloudDrive.Management`" describes what the skill manages, not the criteria line, and stays true

## New symbols

None: no public symbol is new since v0.11.3.

## Knowledge pass (a fresh session, not the one that built the change)

- Skills new or updated, their `description` triggers: none; `ddd-module-clouddrive-specialist` names no criteria wording, its description triggers are unchanged
- References and READMEs updated: none needed; README and references/agent-part.md list the tools and scope of `CloudDrive.Management` (commit, organize, history, write lock), which the agent skill's description still carries; neither quotes the old criteria
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): none found; no doc quotes the old criteria text
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "The agent does not pick CloudDrive.Management for a file's version history; where is its decision criteria line and how long may it be?" picks `ddd-module-clouddrive-specialist`
