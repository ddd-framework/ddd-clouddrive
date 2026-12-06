// `@mgamadeus/ddd-clouddrive/agents`: the cloud drive behind the `DriveFiles` cards of `@mgamadeus/ddd-agents`
// (optional peer): `createCloudDriveCardsSource` for `registerDriveFileCardsSource`, and the drive screen link. Loads
// neither the screen nor `@mgamadeus/ddd-agents` at runtime; the canvas beside the chat is the entry `./canvas`.
export { createCloudDriveCardsSource } from './cloudDriveCardsSource.ts';
export type {
  CloudDriveCardsDispatch,
  CloudDriveCardsSource,
  CloudDriveCardTexts,
  CloudDriveCardTranslate,
  CreateCloudDriveCardsSourceOptions,
} from './cloudDriveCardsSource.ts';
export { buildDriveScreenHref, nodeIdOfDriveReference } from './driveScreenHref.ts';
export { CLOUD_DRIVE_SIGNAL_SOURCES_THAT_OWE_NO_WORK } from './signalSources.ts';
export type { DriveScreenPlace } from './driveScreenHref.ts';
