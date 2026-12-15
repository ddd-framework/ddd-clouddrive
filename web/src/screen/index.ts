// `@mgamadeus/ddd-clouddrive/screen`: the drive screen on the endpoints of `createCloudDriveApi` — the file manager of
// `@mgamadeus/ddd-admin-ui/files` bound to the drive (`useCloudDriveFileAdapter`), the space picker, the direct upload
// to the store, the file actions and the mapping of the drive's payloads onto the file manager's views.
export { CLOUD_DRIVE_NODE_KEY, CLOUD_DRIVE_URL_KEYS, CloudDriveScreen } from './CloudDriveScreen.tsx';
export type { CloudDriveFolderStep, CloudDrivePlaceNavigatorOptions, CloudDriveScreenProps } from './CloudDriveScreen.tsx';
export { CloudDriveSpacePicker } from './CloudDriveSpacePicker.tsx';
export type { CloudDriveSpacePickerProps } from './CloudDriveSpacePicker.tsx';
export {
  CLOUD_DRIVE_FILE_CAPABILITIES,
  createCloudDriveFileAdapter,
  DRIVE_ACTIVITY_LIMIT,
  useCloudDriveFileAdapter,
} from './useCloudDriveFileAdapter.ts';
export type { UseCloudDriveFileAdapterOptions } from './useCloudDriveFileAdapter.ts';
export { buildCloudDriveFileActions, drivePurposeOf } from './driveFileActions.ts';
export { driveAiDescriptionViewOf, type CloudDriveFileAiDescriptionView, type CloudDriveFileDetailView } from './driveAiDescription.ts';
export { DRIVE_COPY_SOURCE_EXTERNAL, driveCopyChipLabelOf, driveCopyOriginViewOf, type DriveCopyOriginContext } from './driveCopyOrigin.ts';
export {
  DRIVE_EMPTY_TRASH_MAX_CALLS,
  DRIVE_EVENT_LABELS,
  DRIVE_LIST_MAX_LIMIT,
  DRIVE_LIST_PAGE_SIZE,
  driveAreaRefOf,
  driveAreaViewOf,
  driveChildrenArgOf,
  driveContentSearchArgOf,
  driveEventViewOf,
  driveFamilyOf,
  driveFileItemsOf,
  driveFileViewOf,
  driveTileSourcesOf,
  DRIVE_PREVIEW_LONG_EDGES,
  driveFolderIdOf,
  driveFolderViewsOf,
  driveLocationMissOf,
  driveLocationResolutionOf,
  driveScanStatusOf,
  driveVersionNoteOf,
  driveVersionViewOf,
  DRIVE_USAGE_PART_LABELS,
  effectiveQuotaOf,
  driveUsagePartsOf,
  emptyDriveTrashFully,
  groupDriveSpaces,
  nextDriveListLimit,
} from './driveFileMapping.ts';
export type { DriveEmptyTrashOutcome, DriveSpaceGroup, DriveTileSource } from './driveFileMapping.ts';
// Spaces offered before they exist (the viewer's own space): area key `offer:<key>`, created on the first open.
export {
  DRIVE_SPACE_OFFER_AREA_KEY_PREFIX,
  driveSpaceAreaKeyOf,
  driveSpaceItemOfOffer,
  driveSpaceItemsWithOffers,
  driveSpaceOfferAreaKeyOf,
  driveSpaceOfferKeyOfAreaKey,
  driveSpaceOfferUrlActionOf,
} from './driveSpaceOffers.ts';
export type { DriveSpaceOfferUrlAction } from './driveSpaceOffers.ts';
export { useDriveSpaceOfferOfUrl } from './useDriveSpaceOfferOfUrl.ts';
export type { UseDriveSpaceOfferOfUrlOptions } from './useDriveSpaceOfferOfUrl.ts';
export { formatDriveSize, parseDriveTime, sendDriveUpload } from './upload.ts';
export type { DriveUploadProgress } from './upload.ts';
// A connected drive of another provider (`createCloudDriveApi({ externalApiPrefix })`) in the file manager.
export {
  createExternalDriveFileAdapter,
  EXTERNAL_DRIVE_FILE_CAPABILITIES,
  useExternalDriveFileAdapter,
} from './useExternalDriveFileAdapter.tsx';
export type { ExternalDriveFileAdapterContext, UseExternalDriveFileAdapterOptions } from './useExternalDriveFileAdapter.tsx';
export { ExternalDriveProviderIcon, ExternalDriveSpaceBanner } from './ExternalDriveSpaceBanner.tsx';
export type {
  ExternalDriveConnectionHrefBuilder,
  ExternalDriveProviderIconProps,
  ExternalDriveReconnectHrefBuilder,
  ExternalDriveSpaceBannerProps,
} from './ExternalDriveSpaceBanner.tsx';
// The places as a navigator, the overview, the locked place and the search over every place (`placeNavigator`).
export {
  CLOUD_DRIVE_CONNECTED_SECTION_KEY,
  CLOUD_DRIVE_DEFAULT_DISPLAY_GROUP_ICONS,
  CLOUD_DRIVE_DEFAULT_ROLE_ICONS,
  CLOUD_DRIVE_HIDDEN_SPACE_BADGE,
  CLOUD_DRIVE_MORE_PARENTS_LABEL,
  CLOUD_DRIVE_OWN_AFTER_SECTION_KEY,
  CLOUD_DRIVE_PARENT_VISIBLE_LIMIT,
  orderCloudDriveParents,
  CLOUD_DRIVE_OWN_SECTION_KEY,
  cloudDriveConnectionGroupKeyOf,
  cloudDriveNavigatorOf,
  cloudDriveParentSectionKeyOf,
  cloudDriveParentsOf,
  cloudDrivePlacesOf,
  externalDriveRootIconKindOf,
  externalDriveConnectionStatusLabelOf,
  externalDriveConnectionStatusOf,
  externalDriveRootKindLabelOf,
  isExternalDrivePlaceUsable,
} from './cloudDriveNavigator.ts';
export type {
  CloudDriveConnectionView,
  CloudDriveNavigatorOptions,
  CloudDriveNavigatorView,
  CloudDriveOwnGroupView,
  CloudDriveParentView,
  CloudDrivePlacesView,
} from './cloudDriveNavigator.ts';
export {
  parseRecentDriveSpaceIds,
  RECENT_DRIVE_SPACES_LIMIT,
  RECENT_DRIVE_SPACES_STORAGE_ID,
  startDriveSpaceIdOf,
  withRecentDriveSpace,
} from './recentDriveSpaces.ts';
export type { DriveStartSpaceOptions } from './recentDriveSpaces.ts';
export { CloudDriveOverview, ExternalDrivePlaceLock } from './CloudDriveOverview.tsx';
export type { CloudDriveOverviewProps, ExternalDrivePlaceLockProps } from './CloudDriveOverview.tsx';
export {
  CLOUD_DRIVE_AREA_SEARCH_PAGE_SIZE,
  CLOUD_DRIVE_OWN_SEARCH_KEY,
  CLOUD_DRIVE_SEARCH_SCOPE_LABELS,
  CLOUD_DRIVE_SEARCH_SCOPES,
  CLOUD_DRIVE_CONNECTED_SEARCH_PAGE_SIZE,
  cloudDriveSearchGroupsOf,
  cloudDriveSearchPlanOf,
  driveSearchFiltersOf,
  externalDriveHitFolderOf,
  externalDriveNotSearchedReasonOf,
  searchFailureTextOf,
} from './cloudDriveAreaSearch.ts';
export type { CloudDriveSearchGroupContext, CloudDriveSearchHit, CloudDriveSearchPlan } from './cloudDriveAreaSearch.ts';
export { createCloudDriveAreaSearchHook } from './useCloudDriveAreaSearch.ts';
export type { CloudDriveAreaSearchContext } from './useCloudDriveAreaSearch.ts';
export {
  CLOUD_DRIVE_FILE_SEARCH_PAGE_SIZE,
  driveCrossSpaceFileSearchArgOf,
  driveFileSearchAnswerOf,
  driveFileSearchArgOf,
  driveFileSearchHitOf,
  driveFolderNamesOf,
  driveSpaceNameOf,
  driveTextRangesOf,
  driveFileSearchCountsArgOf,
  driveFileSearchCountsOverlayOf,
  driveSearchSkipped,
  driveSearchSkippedCounts,
  externalDriveFileSearchArgOf,
  externalDriveFileSearchHitOf,
  sortCloudDriveFileSearchHits,
} from './cloudDriveFileSearch.ts';
export type {
  CloudDriveFileSearchHit,
  CloudDriveFileSearchPassage,
  CloudDriveFileSearchPlace,
  CloudDriveFileSearchPlaceResult,
  CloudDriveFileSearchRecognizedFilter,
  CloudDriveFileSearchRequest,
  CloudDriveFileSearchState,
  CloudDriveFileSearchTextRange,
} from './cloudDriveFileSearch.ts';
export { createCloudDriveFileSearchHook } from './useCloudDriveFileSearch.ts';
export type { CloudDriveFileSearchContext } from './useCloudDriveFileSearch.ts';
export { ExternalDriveCopyDialog, ExternalDriveOpenDialog } from './ExternalDriveDialogs.tsx';
export type { ExternalDriveCopyDialogProps, ExternalDriveOpenDialogProps } from './ExternalDriveDialogs.tsx';
export { copyExternalDriveItems } from './externalDriveCopy.ts';
export { externalDriveListFailureOf, externalDriveReasonCodeOf, isExternalDriveItemGone, isExternalDrivePlaceReason } from './externalDriveFailures.ts';
export type { ExternalDriveReadReasonCode } from './externalDriveFailures.ts';
export { drivePlaceReadOnlyText, driveReasonTextOf, driveRefusalTextOf, withDriveRefusalText } from './driveReasonTexts.ts';
export type {
  ExternalDriveCopy,
  ExternalDriveCopyConsentRequest,
  ExternalDriveCopyFailure,
  ExternalDriveCopyOutcome,
  ExternalDriveCopySource,
  ExternalDriveCopyTarget,
} from './externalDriveCopy.ts';
export { buildExternalDriveFileActions, externalDriveDeleteConfirmOf, externalDrivePurposeOf, externalDriveRefusalOf } from './externalDriveActions.ts';
export type { ExternalDriveFileActionContext, ExternalDriveFileActionTriggers, ExternalDriveSpaceRights } from './externalDriveActions.ts';
export {
  driveAreaRefsOf,
  EXTERNAL_DRIVE_ACCESS_NOTES,
  EXTERNAL_DRIVE_CHILDREN_PAGE_SIZE,
  EXTERNAL_DRIVE_GROUP_LABEL,
  EXTERNAL_DRIVE_RIGHTS_LABELS,
  EXTERNAL_DRIVE_RIGHTS_TONES,
  EXTERNAL_DRIVE_SEARCH_PAGE_SIZE,
  externalDriveAreaViewOf,
  externalDriveConnectionLabelOf,
  externalDriveFileDetailsOf,
  externalDriveFileViewOf,
  externalDriveFolderViewsOf,
  externalDriveNativeTypeNameOf,
  externalDriveProviderNameOf,
  externalDriveReadOnlyNoticeOf,
  externalDriveRightsOf,
  externalDriveSpaceDetailOf,
  externalDriveSpaceRightsOf,
  externalDriveStatusNoticeOf,
  hasExternalDocumentView,
  isExternalDriveSpace,
  isNativeExternalDocument,
  mergeDriveSpaceItems,
  safeExternalLinkOf,
} from './externalDriveMapping.ts';
export type { ExternalDriveFileDetailsContext, ExternalDriveItemFact, ExternalDriveRights } from './externalDriveMapping.ts';
export type { DriveFileExportDialogProps, DriveFileExportTarget, DriveFileTransferCapabilities } from './fileExportsContract.ts';
// The head of an open space and its settings: the host's texts per group and
// role (`CloudDriveScreen spaceHead`), the title route and the lock of a bound title (`spaceSettings`).
export {
  cloudDriveHeadTextOf,
  cloudDriveHeadTitleOf,
  cloudDriveSiblingSpacesOf,
  externalDriveConnectionChipLabelOf,
  fillCloudDriveHeadText,
} from './cloudDriveHeadTexts.ts';
export type { CloudDriveSpaceHeadOptions, CloudDriveSpaceHeadText } from './cloudDriveHeadTexts.ts';
export { useCloudDriveAreaHead } from './cloudDriveAreaHead.tsx';
export type { UseCloudDriveAreaHeadOptions } from './cloudDriveAreaHead.tsx';
export { CloudDriveSpaceSettingsDialog } from './CloudDriveSpaceSettingsDialog.tsx';
export type { CloudDriveSpaceSettingsDialogProps, CloudDriveSpaceSettingsOptions } from './CloudDriveSpaceSettingsDialog.tsx';
