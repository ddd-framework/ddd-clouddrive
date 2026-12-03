# Knowledge check 0.11.2

Version: 0.11.2
Since: v0.11.1

## Changelog entries

- **Added:** space offers — spaces listed before they exist and created on their first open. Host hooks `DriveSpaceAnchorsService::findSpaceOffers(string $audience): DriveSpaceOffers` (default none) and `createOfferedSpace(DriveSpaceOffer $driveSpaceOffer): DriveSpace` (idempotent; default 404). New value objects `DriveSpaceOffer` (`create()`, `nestUnder()`), `DriveSpaceOffers`, `DriveSpaceOfferListItem`, `DriveSpaceOfferListItems`. `GET …/spaces/list` answers `DriveSpacesGetResponseDto::$offeredSpaces` and names an existing space of an offer by the offer (`DriveSpaceListItem::$offerKey`); route `POST …/spaceOffers/{offerKey}/open` (`DriveSpacesService::openOfferedSpace()`, 404 for a key the caller is not offered); `DriveSpacesService::findSpaceOffers()`, `applySpaceOfferToItem()`, `buildOfferedSpaceListItems()`. Listing never creates. — skill `ddd-module-clouddrive-specialist` (Map row "Anchored spaces", troubleshooting), README "Routes" and "Hooks of the host"
- **Added:** `DriveSpaceAnchorsService::findSpaceOfferOfKey(string $audience, string $offerKey): ?DriveSpaceOffer` (default null): one offer the list leaves out, opened by its key. — README "Hooks of the host", skill troubleshooting
- **Added:** access of a moved record's spaces follows the record: `DriveSpaceAnchorsService::findScopeKeysOfAnchoredSpace()` and `findAudienceWriteLockOfAnchoredSpace()` (default null = leave as is), applied by `DriveSpaceTitlesService::alignAccessOfSpaces()` after a title refresh. — README "Hooks of the host", skill troubleshooting
- **Added (npm):** `useOpenDriveSpaceOfferMutation`; the navigator lists offers (area key `offer:<key>`), `useDriveSpaceOfferOfUrl`, `driveSpaceItemsWithOffers`, `driveSpaceAreaKeyOf`, and the option `parentAreaRoleKeys` (needs @mgamadeus/ddd-admin-ui 0.13.2). — references/web-screen-and-places.md "What the places show"

## New symbols

- `DriveSpaceOffer`, `DriveSpaceOffers`, `DriveSpaceOfferListItem`, `DriveSpaceOfferListItems`
- `DriveSpaceAnchorsService::findSpaceOffers()`, `createOfferedSpace()`, `findSpaceOfferOfKey()`, `findScopeKeysOfAnchoredSpace()`, `findAudienceWriteLockOfAnchoredSpace()`
- `DriveSpacesService::findSpaceOffers()`, `openOfferedSpace()`, `applySpaceOfferToItem()`, `buildOfferedSpaceListItems()`
- `DriveSpaceTitlesService::alignAccessOfSpaces()`, `alignAccessOfAnchor()`
- `DriveSpaceListItem::$offerKey`, `DriveSpacesGetResponseDto::$offeredSpaces`
- `useOpenDriveSpaceOfferMutation`, `useDriveSpaceOfferOfUrl`, `driveSpaceItemsWithOffers`, `driveSpaceAreaKeyOf`, `parentAreaRoleKeys`, `UseDriveSpaceOfferOfUrlOptions`, `DriveSpaceOfferUrlAction`, `driveSpaceItemOfOffer`, `driveSpaceOfferAreaKeyOf`, `driveSpaceOfferKeyOfAreaKey`, `driveSpaceOfferUrlActionOf`

## Knowledge pass (a fresh session, not the one that built the change)

- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-specialist`: description gains "a space should show before anything is stored in it" and "offered spaces"; Map row "Anchored spaces" names the offer symbols; two troubleshooting rows (a moved record's space still seen by partners, an offered space that never opens)
- References and READMEs updated: README "Routes" and "Hooks of the host" (three rows); references/web-screen-and-places.md (offered spaces, `parentAreaRoleKeys`); web/README.md makes no statement on the navigator, no change
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): none found
- Trigger questions (1-2 per feature, a fresh session picks the right skill):
  - "A club's own space should show in the file list before any file is stored; how do we offer it and create it on first open?" picks `ddd-module-clouddrive-specialist`
  - "Clicking an offered space answers 404 and never opens; what do we check?" picks `ddd-module-clouddrive-specialist`
  - "A project moved to another team but partners still see its space" picks `ddd-module-clouddrive-specialist`
