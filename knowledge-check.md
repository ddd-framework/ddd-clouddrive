# Knowledge check 2.14.1

Version: 2.14.1
Since: v2.14.0

## Changelog entries

- **fix: the documented nginx line of x-accel hosts forwarded nothing.** `proxy_set_header X-Drive-Call-Class $upstream_http_x_drive_call_class;` sends an empty header: inside `proxy_set_header` the variable already names the new upstream of the internal location. The value is copied in the rewrite phase first (README, `DriveContentStreamsService::createDeliveryResponse()`); thumbnails then go to the drive service's preview lane instead of its main slots. — README.md "Bytes through the host" call class paragraph (build commit: two-line form, one-line form named as sending nothing); SKILL.md troubleshooting row "thumbnails of a folder page answer 429 `slots` in x-accel mode" (build commit) and setup step 6 "x-accel only" (this pass: the two lines in the internal location); the docblock of `DriveContentStreamsService::createDeliveryResponse()` (build commit); the nginx block itself stays in the drive service's docs/api.md and operations sheet, which already carry the two-line form
- **fix: a connected drive's thumbnail read goes as call class `preview`** (`DriveContentStreamsService::findCallClassOfExternalToken()`); ZIP downloads stay on the process's class. — README.md call class paragraph ("a thumbnail read of a connected drive's item too", build commit); SKILL.md troubleshooting row names `findCallClassOfToken()` and `findCallClassOfExternalToken()` (build commit)
- A drive service from 3.15.0 answers a preview's delivery as `/drive-content/deliveries/preview?token=…`; the X-Accel-Redirect keeps that path, so the lane no longer depends on the header (tested). — README.md call class paragraph (build commit) and the `x-accel` row of the delivery mode table (this pass: `<accelInternalPrefix>/deliveries/preview?token=…`); SKILL.md troubleshooting row (build commit)
- Host notes (replace the one-line form by the two lines in the internal location) — CHANGELOG host notes; SKILL.md setup step 6 and troubleshooting row; README.md call class paragraph

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `DriveContentStreamsService::findCallClassOfExternalToken()` | src/Domain/CloudDrive/Services/DriveContentStreamsService.php | .claude/skills/ddd-module-clouddrive-specialist/SKILL.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-specialist` updated (a troubleshooting
  row in the build commit; setup step 6 in this pass). The description already names "previews" and "a drive call
  answers 4xx/503/429"; no new capability area, unchanged (it sits at the length limit).
- References and READMEs updated: README.md (call class paragraph in the build commit; the `x-accel` row of the
  delivery mode table names the preview path in this pass). No reference under `references/` teaches the call class
  or the x-accel nginx location; web/README.md has no host nginx part: no change.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): no symbol renamed or
  removed. A search of the skill, its references, README.md, web/README.md, AGENTS.md and the PHP docblocks for
  `upstream_http_x_drive_call_class`, `X-Drive-Call-Class`, `call class` and `x-accel` finds the one-line form only
  where it is named as the form that sends nothing (README, SKILL.md row, `createDeliveryResponse()` docblock). Setup
  step 6 of the skill described the internal location without the call class: completed. The delivery mode table
  named only `/deliveries?token=…`: the preview path added. The drive service's docs (docs/api.md, operations sheet),
  to which README and skill point for the nginx block, already carry the two-line form.
- ddd-standards: no new setting, env variable, token, link or secret; nothing to send back.

## Trigger questions

- "In x-accel mode the thumbnails of a folder page answer 429 `slots` although the drive service's preview lane is
  free — what is wrong in our nginx?" -> `ddd-module-clouddrive-specialist` (troubleshooting row, setup step 6, README
  call class paragraph).
- "Thumbnails of a connected drive's items compete with interactive drive calls — which call class do they go with?"
  -> `ddd-module-clouddrive-specialist` (troubleshooting row: `DriveContentStreamsService::findCallClassOfExternalToken()`;
  README call class paragraph).
