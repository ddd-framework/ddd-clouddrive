// `@mgamadeus/ddd-clouddrive/canvas`: the drive in the canvas beside the agent chat of `@mgamadeus/ddd-agents`
// (≥ 0.3.14) — `registerCloudDriveCanvases` opens the files and folders of `DriveFiles` blocks and the `DriveFolder`
// block in the file viewer and the compact file manager of `@mgamadeus/ddd-admin-ui/files`, and draws the
// `DriveLocation` block as a link into the drive screen; each part alone with `registerCloudDriveFolderCanvas`,
// `registerCloudDriveFileCanvas`, `registerCloudDriveChatWidgets`, `registerCloudDriveStoreOpener`,
// `registerCloudDriveFileSearchResults` (ddd-agents' `FileSearchResults` widget of `findFiles` hits). The card's styles
// are in `@mgamadeus/ddd-clouddrive/styles.css`. Loads the screen's adapter
// and `@mgamadeus/ddd-agents` at runtime (the entry `./agents` loads neither).
export {
  CLOUD_DRIVE_CHAT_WIDGET_NAMES,
  CLOUD_DRIVE_FILE_CANVAS_ID,
  CLOUD_DRIVE_FOLDER_CANVAS_ID,
  CLOUD_DRIVE_STORE_NAME,
  cloudDriveFileCanvasReferenceAt,
  cloudDriveFileCanvasReferenceOf,
  cloudDriveFileLocationOf,
  cloudDriveFolderCanvasReferenceOf,
  DRIVE_FOLDER_WIDGET_NAME,
  DRIVE_LOCATION_WIDGET_NAME,
  driveLocationLinkOf,
  driveNodeIdOfCanvasReference,
  externalItemIdOfCanvasReference,
  hiddenDriveFolderEntryCountOf,
  MAX_DRIVE_FOLDER_THUMBNAILS,
  parseDriveFolderWidgetFacts,
  parseDriveFolderWidgetPayload,
  parseDriveLocationWidgetPayload,
  splitCloudDriveFileCanvasReference,
} from './cloudDriveFileCanvas.ts';
export type {
  CloudDriveChatWidgetName,
  CloudDriveFileLocation,
  DriveFolderWidgetFacts,
  DriveFolderWidgetFields,
  DriveFolderWidgetThumbnail,
  DriveLocationWidgetFields,
} from './cloudDriveFileCanvas.ts';
export { CloudDriveFileCanvas, createCloudDriveFileCanvasBody } from './CloudDriveFileCanvasBody.tsx';
export type { CloudDriveFileCanvasOptions } from './CloudDriveFileCanvasBody.tsx';
export { CloudDriveFolderCanvas, createCloudDriveFolderCanvasBody } from './CloudDriveFolderCanvasBody.tsx';
export type { CloudDriveFolderCanvasOptions } from './CloudDriveFolderCanvasBody.tsx';
export { createDriveFolderConversationWidget, DriveFolderConversationWidget } from './DriveFolderConversationWidget.tsx';
export type { DriveFolderConversationWidgetOptions, DriveFolderThumbnailRowProps } from './DriveFolderConversationWidget.tsx';
export { createDriveLocationConversationWidget } from './DriveLocationConversationWidget.tsx';
export type { DriveLocationConversationWidgetOptions } from './DriveLocationConversationWidget.tsx';
export {
  DRIVE_FOLDER_FACTS_LISTED_ENTRIES,
  DRIVE_FOLDER_PICTURE_CONTENT_TYPES,
  buildDriveFolderFactsLoaderInput,
  driveFolderAgentSpaceKeyOf,
  driveFolderFactsOfDriveNodes,
  driveFolderFactsOfExternalItems,
  loadDriveFolderFactsOnce,
} from './driveFolderFactsFallback.ts';
export type { DriveFolderFactsLoader, DriveFolderFactsLoaderInput } from './driveFolderFactsFallback.ts';
export {
  buildDriveFolderCardCountsText,
  buildDriveFolderCardTranslateOfChatTexts,
  DRIVE_FOLDER_CARD_PART_SEPARATOR,
  DRIVE_FOLDER_CARD_TEXT_CONTEXT,
} from './driveFolderCardTexts.ts';
export type {
  DriveFolderCardChatTexts,
  DriveFolderCardCountsOptions,
  DriveFolderCardTranslate,
  DriveFolderCardTranslateOptions,
} from './driveFolderCardTexts.ts';
export { CLOUD_DRIVE_CANVAS_KIND_NAMES, CLOUD_DRIVE_OPENER_REFERENCE_SOURCES, FILE_SEARCH_RESULTS_WIDGET_NAME } from './cloudDriveRegistration.ts';
export type { CloudDriveCanvasKindName, CloudDriveRegistrationReport, CloudDriveRegistrationSelection } from './cloudDriveRegistration.ts';
export {
  registerCloudDriveCanvases,
  registerCloudDriveChatWidgets,
  registerCloudDriveFileCanvas,
  registerCloudDriveFileSearchResults,
  registerCloudDriveFolderCanvas,
  registerCloudDriveStoreOpener,
} from './registerCloudDriveCanvases.ts';
export type {
  RegisterCloudDriveCanvasesOptions,
  RegisterCloudDriveChatWidgetsOptions,
  RegisterCloudDriveFolderCanvasOptions,
} from './registerCloudDriveCanvases.ts';
