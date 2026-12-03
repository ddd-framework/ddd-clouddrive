# Knowledge check 0.11.1

Version: 0.11.1
Since: v0.11.0

## Changelog entries

- **Fixed:** the uploader filter (`GET …/spaces/{id}/uploaders`, `DriveNodesService::findUploaderPage()`, the npm screen's "Uploaded by") showed an account whose name no longer resolves (a deleted account) as its raw `account:<id>`. Such an uploader is now `DriveUploader::$isDeletedAccount` and named by the new host hook `DriveNodesService::buildDeletedUploaderLabel(DriveUploader $driveUploader): string` (default `LABEL_DELETED_UPLOADER`, "Deleted account"; an empty answer keeps the default); the npm screen translates the default label (web i18n key "Deleted account") and never shows a principal key `account:<id>`. Order: named creators by name, then deleted accounts (`compareUploaders()`, `findUploaderRank()`), then unnamed such as system jobs. The SHARED audience now receives every uploader (before, removing the keys left only one in the set). — skill `ddd-module-clouddrive-specialist` (Map row "Lists"), README "Routes" and "Hooks of the host", references/web-screen-and-places.md
- **Fixed:** `DriveFileFamily::findFamily()` put `.md`, `.txt` and other text files whose sniffed content type is a code type (`text/html`, `text/x-shellscript`, `text/x-c`, `application/json` …) into CODE. As in the drive service, between the textual families TEXT and CODE the extension now decides: a content type of TEXT or CODE (exact or by prefix) with an extension of TEXT or CODE gives the extension's family (`DriveFileFamily::TEXTUAL_FAMILIES`, `findTextualContentTypes()`, `findTextualContentTypePrefixes()`, `findTextualExtensions()`). Everything else is unchanged (`notes.md` as `application/pdf` stays PDF, `.json` as `text/plain` stays CODE, no extension: the type decides). — skill `ddd-module-clouddrive-specialist` (Map row "Lists"), README "Routes", references/web-screen-and-places.md
- **Fixed:** the space picker left out a group label that only repeats the space's name (`driveSpaceGroupLabelBesideNameOf()`, web-internal, unit test `driveSpaceGroupLabel.test.ts`). — no knowledge change: the picker's group label is not described in the references; covered by the test

## New symbols

None: no public symbol is new since v0.11.0.

## Knowledge pass (a fresh session, not the one that built the change)

- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-specialist`: description gains "a file lists under the wrong family, an uploader shows as account:<id>"; Map row "Lists" names `isDeletedAccount`, `buildDeletedUploaderLabel()` and `TEXTUAL_FAMILIES`
- References and READMEs updated: README "Routes" (uploaders, families) and "Hooks of the host" (`buildDeletedUploaderLabel()`); references/web-screen-and-places.md (family rule, "Deleted account"); web i18n key "Deleted account" with its hint
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): none found; web/README.md and the other references make no statement on uploader names or the TEXT/CODE rule
- Trigger questions (1-2 per feature, a fresh session picks the right skill):
  - "The uploaded-by filter of our drive shows account:123 for a former employee; how do we name them?" picks `ddd-module-clouddrive-specialist`
  - "Where do deleted uploaders sit in the uploaders list, and how does a host change their label?" picks `ddd-module-clouddrive-specialist`
  - "Our notes.md files appear under Code in the file family filter" picks `ddd-module-clouddrive-specialist`
