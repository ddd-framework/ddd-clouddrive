// `@mgamadeus/ddd-clouddrive`: the API client of the cloud drive routes (`CloudDriveControllerTrait` of the Composer
// package mgamadeus/ddd-clouddrive) on the host's RTK Query api, on one prefix or on a prefix per scope
// (`apiPrefixOf`), and the payload types. The drive screen is `./screen`, the source of the agents' `DriveFiles` cards
// `./agents`, the request builders and the upload sender without React or admin-ui `./pure`.
export {
  buildCloudDriveRequests,
  CLOUD_DRIVE_TAG,
  cloudDriveEndpointDefinitions,
  createCloudDriveApi,
  createStaticCloudDriveApi,
  defaultExternalApiPrefixOf,
  DRIVE_EXTERNAL_SPACE_KIND,
} from './api.ts';
export type {
  CloudDriveApi,
  CloudDriveRequest,
  CloudDriveRequests,
  CreateCloudDriveApiOptions,
  CreateScopedCloudDriveApiOptions,
  ScopedCloudDriveApi,
  StaticCloudDriveData,
} from './api.ts';
export type * from './types.ts';
