# Knowledge check 0.12.0

Version: 0.12.0
Since: v0.11.4

## Changelog entries

- **Floors:** `mgamadeus/ddd` ^3.54.0, `mgamadeus/ddd-agents` 0.17.0 (`conflict` `<0.17.0`, web peer `>=0.17.0`), `app:mcp:clear-cache --onlyPackageCaches` after the deploy — README.md "Install"; SKILL.md install step 8 (`@mgamadeus/ddd-agents` 0.17); web/README.md `./canvas` row and "Files and folders in the canvas beside the agent chat" (≥ 0.17.0, `registerComposedNodeSchemaPart`); references/web-screen-and-places.md "Version floors"; references/agent-part.md "The composed-node schema part" (needs ≥ 0.17.0)
- **Fixed:** upload byte routes read a body as JSON; `DriveUploadContentPutRequestDto` and `DriveUploadPartPutRequestDto` carry `#[RawRequestBody]` — README.md "Uploads" (the body is the file's bytes whatever `Content-Type` arrives); the routes in README "Routes" and references/external-drives-and-search.md are unchanged
- **Fixed:** the chat widget `DriveLocation` had no renderer; new `./canvas` exports — web/README.md "the block `DriveLocation`" (row, link rule, parser, component, widget name, types); references/web-screen-and-places.md "The chat widgets `DriveFolder` and `DriveLocation`" (link rule and every export); SKILL.md routing table row "npm screen"
- **Changed:** `DriveLocation` is written by `showDriveLocation` only (`IS_WRITTEN_BY_TOOLS_ONLY`) — references/web-screen-and-places.md "The chat widgets …"; web/README.md "the block `DriveLocation`" and the schema-part bullet
- **Fixed:** folder deep links opened the file drawer "not found"; one rule `DriveHostUrlsService::fillAdminLinkTemplate()`, new `DriveHostUrlsService::buildAdminLinkOfNode()`, `DriveNodesService::fillAdminLinkTemplate()` delegates — README.md "Routes" (`adminLinkTemplate` paragraph: a folder fills `{nodeId}` empty); references/web-screen-and-places.md "The chat widgets …" (web route by the folder's whole path, never `file`); SKILL.md routing table row "npm screen"
- **Fixed:** `?node=<folder>` could open the space's root — web/README.md "Drive screen" (URL state: skeleton until the node is read and the address carries the place, foreign space drops the link); references/web-screen-and-places.md end of "The chat widgets …" (`driveDeepLink.ts`, internal)
- **Changed:** `showDriveLocation` is the tool for a link to a place — config/app/AI/Skills/CloudDrive/Management.md "Showing"; README.md tool list of `cloudDrive.management`
- **Added:** `buildDriveScreenHref({ …, search })` writes `q` — web/README.md "DriveFiles cards in the agent chat"; references/web-screen-and-places.md "The chat widgets …"
- **Added:** the package's part of the `ComposedView` node schema (`web/src/composed-node-schema-part.json`, `tests/Unit/Agents/ComposedNodeSchemaTest.php`, `registerComposedNodeSchemaPart()` in `registerCloudDriveCanvases()`, `CLOUD_DRIVE_CHAT_WIDGET_NAMES`) — references/agent-part.md "The composed-node schema part" (pin, regenerate, host `--check`, frontend registration); web/README.md "the package's part of the ComposedView node schema"

## New symbols

| Symbol | Where its knowledge lives |
|---|---|
| `createDriveLocationConversationWidget` | web/README.md "the block `DriveLocation`"; references/web-screen-and-places.md |
| `parseDriveLocationWidgetPayload` | web/README.md; references/web-screen-and-places.md |
| `driveLocationLinkOf` | web/README.md; references/web-screen-and-places.md |
| `DRIVE_LOCATION_WIDGET_NAME` | web/README.md; references/web-screen-and-places.md |
| `CLOUD_DRIVE_CHAT_WIDGET_NAMES` | web/README.md (schema-part bullet); references/web-screen-and-places.md |
| `DriveLocationWidgetFields` (type) | web/README.md; references/web-screen-and-places.md |
| `DriveLocationConversationWidgetOptions` (type) | web/README.md; references/web-screen-and-places.md |
| `CloudDriveChatWidgetName` (type) | web/README.md; references/web-screen-and-places.md |
| `DriveHostUrlsService::fillAdminLinkTemplate()`, `::buildAdminLinkOfNode()` (methods) | README.md "Routes" (`adminLinkTemplate`); references/web-screen-and-places.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-specialist` (routing row "npm screen" names the chat widgets and the link rule; install step 8 floor 0.17); description unchanged (1011 characters, no unquoted `#`); agent skill `CloudDrive.Management` "Showing" names `showDriveLocation` for a place, `decisionCriteria` unchanged (197 characters, one line)
- References and READMEs updated: README.md (Install floors ddd 3.54.0 / ddd-agents 0.17, the `adminLinkTemplate` folder rule, raw upload bodies); web/README.md (`./canvas` floor ≥ 0.17.0, `registerComposedNodeSchemaPart`, the `DriveLocation` exports and types, `?node=` behaviour); references/web-screen-and-places.md (floors, `./canvas` exports of the widget, `?node=` deep link); references/agent-part.md (frontend registration of the schema part, no longer "follows with the web step")
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): ddd-agents floors 0.15 in README.md, SKILL.md, web/README.md and references/web-screen-and-places.md raised to 0.17; `mgamadeus/ddd` 3.53.0 in README.md raised to 3.54.0; "(follows with the web step)" in references/agent-part.md and "floor set by the maintainer" in the CHANGELOG entries replaced by the actual floors
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "The agent's `showDriveLocation` link shows nothing in the chat / opens the base path twice; how is the `DriveLocation` widget registered and linked?" picks `ddd-module-clouddrive-specialist`
  - "A drive link to a folder opens the file drawer with 'not found'; which rule fills `adminLinkTemplate`?" picks `ddd-module-clouddrive-specialist`
  - "`app:agent:export-composed-view-node-schema --check` fails on `DriveFolder`; how do I regenerate the drive's schema part?" picks `ddd-module-clouddrive-specialist`
  - "A file upload whose content is `true` answers 500 on `PUT …/uploads/{id}/content`" picks `ddd-module-clouddrive-specialist` (and `ddd-endpoint-specialist` for `#[RawRequestBody]`)
  - "`?node=<folder>` opens the space's root instead of the folder" picks `ddd-module-clouddrive-specialist`
