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
export { DRIVE_COPY_SOURCE_EXTERNAL, driveCopyChipLabelOf, driveCopyOriginViewOf, type DriveCopyOriginContext } from './driveCopyOrigin.ts';
export {
  DRIVE_EMPTY_TRASH_MAX_CALLS,
  DRIVE_EVENT_LABELS,
  DRIVE_LIST_MAX_LIMIT,
  DRIVE_LIST_PAGE_SIZE,
  driveAreaRefOf,
  driveAreaViewOf,
  driveChildrenArgOf,
  driveEventViewOf,
  driveFamilyOf,
  driveFileItemsOf,
  driveFileViewOf,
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
export type { DriveEmptyTrashOutcome, DriveSpaceGroup } from './driveFileMapping.ts';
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
  CLOUD_DRIVE_OWN_SECTION_KEY,
  cloudDriveConnectionGroupKeyOf,
  cloudDriveNavigatorOf,
  cloudDrivePlacesOf,
  externalDriveConnectionStatusLabelOf,
  externalDriveConnectionStatusOf,
  externalDriveRootKindLabelOf,
  isExternalDrivePlaceUsable,
} from './cloudDriveNavigator.ts';
export type { CloudDriveConnectionView, CloudDriveNavigatorOptions, CloudDriveNavigatorView, CloudDriveOwnGroupView, CloudDrivePlacesView } from './cloudDriveNavigator.ts';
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
export { ExternalDriveCopyDialog, ExternalDriveOpenDialog } from './ExternalDriveDialogs.tsx';
export type { ExternalDriveCopyDialogProps, ExternalDriveOpenDialogProps } from './ExternalDriveDialogs.tsx';
export { copyExternalDriveItems } from './externalDriveCopy.ts';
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
  externalDriveRightsOf,
  externalDriveSpaceDetailOf,
  externalDriveStatusNoticeOf,
  hasExternalDocumentView,
  isExternalDriveSpace,
  isNativeExternalDocument,
  mergeDriveSpaceItems,
  safeExternalLinkOf,
} from './externalDriveMapping.ts';
export type { ExternalDriveFileDetailsContext, ExternalDriveItemFact, ExternalDriveRights } from './externalDriveMapping.ts';
export type { DriveFileExportDialogProps, DriveFileExportTarget, DriveFileTransferCapabilities } from './fileExportsContract.ts';
