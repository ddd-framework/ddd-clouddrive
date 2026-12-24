import {
  type ApiMutationHook,
  type ApiQueryHook,
  type InjectableBaseApi,
  type InjectedEndpointDefinition,
  injectEndpointsOnce,
  type StaticQueryFailure,
  staticMutationHook,
  staticQueryHook,
} from '@mgamadeus/ddd-admin-ui/logic/pure';
import { buildCloudDriveRequests, type CloudDriveRequests, defaultExternalApiPrefixOf, trimDriveApiPrefix } from './requests.ts';
import type {
  DriveChangeEventListItem,
  DriveChildrenArg,
  DriveContentArg,
  DriveEventsArg,
  DriveFileVersionListItem,
  DriveFoldersArg,
  DriveFoldersResponse,
  DriveListItemsResponse,
  DriveNodeBulkResponse,
  DriveNodeMetadataArg,
  DriveNodesBulkArg,
  DriveNodesBulkMoveArg,
  DriveNodesCopyArg,
  DriveNodesCopyResponse,
  DriveSpaceIdArg,
  DriveSpaceOfferOpenArg,
  DriveSpaceResponse,
  DriveTrashArg,
  DriveVersionRestoreArg,
  DriveTrashOverviewArg,
  DriveTrashOverviewResponse,
  DriveVersionsPurgeArg,
  DriveContentGrantResponse,
  DriveRenditionArg,
  DriveRenditionResponse,
  DriveFileCardsArg,
  DriveFileCardsResponse,
  DriveFolderCreateArg,
  DriveNodeIdArg,
  DriveNodeMoveArg,
  DriveNodeResponse,
  DriveNodesResponse,
  DriveSearchArg,
  DriveSpacesArg,
  DriveFamilyCountsArg,
  DriveFamilyCountsResponse,
  DriveUploadersArg,
  DriveUploadersResponse,
  DriveSpacesResponse,
  DriveUploadBytesResponse,
  DriveUploadCompleteArg,
  DriveUploadContentArg,
  DriveUploadNameCheckArg,
  DriveUploadNameChecksResponse,
  DriveUploadPartArg,
  DriveUploadStateArg,
  DriveUploadReservationResponse,
  DriveUploadReserveArg,
  CloudDriveAudience,
  DriveLocationResolveArg,
  DriveLocationResolveResponse,
  DriveExternalChildrenArg,
  DriveExternalChildrenResponse,
  DriveExternalContentArg,
  DriveExternalContentResponse,
  DriveExternalCopyToDriveArg,
  DriveExternalCopyToDriveResponse,
  DriveExternalFolderCreateArg,
  DriveExternalFoldersResponse,
  DriveExternalItemIdArg,
  DriveExternalItemMoveArg,
  DriveExternalItemResponse,
  DriveExternalSearchArg,
  DriveExternalSearchResponse,
  DriveExternalSpaceResponse,
  DriveExternalSpacesResponse,
  DriveExternalTrashResponse,
  DriveArchiveCreateArg,
  DriveArchiveResponse,
  DriveExternalArchiveCreateArg,
  DriveExternalItemsBulkArg,
  DriveExternalItemsBulkResponse,
  DriveExternalItemsCopyArg,
  DriveExternalItemsCopyResponse,
  DriveExternalCopyFromDriveArg,
  DriveExternalUploadCompleteArg,
  DriveCrossSpaceSearchArg,
  DriveCrossSpaceSearchResponse,
} from './types.ts';

export { buildCloudDriveRequests, defaultExternalApiPrefixOf } from './requests.ts';
export type { CloudDriveRequest, CloudDriveRequests } from './requests.ts';

/** The cache tag type of the cloud drive operations (ids `SPACES`, `NODES`, `EXTERNAL_ITEMS`). */
export const CLOUD_DRIVE_TAG = 'AdminUiCloudDrive';

/** The kind of a space that is a connected drive of another provider (`DriveSpace::EXTERNAL_SPACE_KIND`). */
export const DRIVE_EXTERNAL_SPACE_KIND = 'externalDrive';

/** The hooks `createCloudDriveApi` returns; the drive screen takes them as its `api`. */
export interface CloudDriveApi {
  /** `GET /spaces/list`: the spaces the viewer may read. */
  useDriveSpacesQuery: ApiQueryHook<DriveSpacesArg | void, DriveSpacesResponse>;
  /**
   * `POST /spaceOffers/{offerKey}/open`: an offered space (`offeredSpaces` of the list) on its first open; the server
   * creates it (idempotent) and answers it like `GET /spaces/{id}`. Absent on an api built without it.
   */
  useOpenDriveSpaceOfferMutation?: ApiMutationHook<DriveSpaceOfferOpenArg, DriveSpaceResponse>;
  /** `GET /spaces/{id}/children?folderNodeId&cursor&limit&includeSystem`: one page of a folder. */
  useDriveChildrenQuery: ApiQueryHook<DriveChildrenArg, DriveNodesResponse>;
  /** `GET /spaces/{id}/search?query&limit`: names containing the query. */
  useDriveSearchQuery: ApiQueryHook<DriveSearchArg, DriveNodesResponse>;
  /** `GET /spaces/{id}/uploaders?folderNodeId&recursive`: who uploaded files there (the "Uploaded by" filter). */
  useDriveUploadersQuery: ApiQueryHook<DriveUploadersArg, DriveUploadersResponse>;
  /** `GET /spaces/{id}/familyCounts`: files per family of the list under its other filters, for a type filter's numbers (ddd-clouddrive ≥ 0.11). */
  useDriveFamilyCountsQuery: ApiQueryHook<DriveFamilyCountsArg, DriveFamilyCountsResponse>;
  /** `GET /nodes/{id}`: one file or folder with its path and versions. */
  useDriveNodeQuery: ApiQueryHook<DriveNodeIdArg, DriveNodeResponse>;
  /** `POST /spaces/{id}/folders`. */
  useCreateDriveFolderMutation: ApiMutationHook<DriveFolderCreateArg, DriveNodeResponse>;
  /** `POST /spaces/{id}/uploads`: the bytes go in one request or in parts (see `sendDriveUpload`). */
  useReserveDriveUploadMutation: ApiMutationHook<DriveUploadReserveArg, DriveUploadReservationResponse>;
  /**
   * `POST /spaces/{id}/uploads/nameCheck`: the names of a batch checked in their folder before any byte is sent (taken,
   * the "keep both" name, whether a new version may be written). A read, never cached.
   */
  useCheckDriveUploadNamesMutation: ApiMutationHook<DriveUploadNameCheckArg, DriveUploadNameChecksResponse>;
  /** `PUT /uploads/{blobId}/content`: the whole content of a single-part upload (streamed by the backend). */
  usePutDriveUploadContentMutation: ApiMutationHook<DriveUploadContentArg, DriveUploadBytesResponse>;
  /** `PUT /uploads/{blobId}/parts/{partNumber}`: one part of a multipart upload; sending it again replaces it. */
  usePutDriveUploadPartMutation: ApiMutationHook<DriveUploadPartArg, DriveUploadBytesResponse>;
  /** `POST /uploads/{blobId}/parts`: the state of a running upload (`uploadedPartNumbers`), to resume it. */
  useDriveUploadStateMutation: ApiMutationHook<DriveUploadStateArg, DriveUploadReservationResponse>;
  /** `POST /uploads/{blobId}/complete`: the file (a conflict answers `isConflict`). */
  useCompleteDriveUploadMutation: ApiMutationHook<DriveUploadCompleteArg, DriveNodeResponse>;
  /** `GET /nodes/{id}/content?purpose&versionId`: a short-lived content URL (not cached). */
  useDriveContentMutation: ApiMutationHook<DriveContentArg, DriveContentGrantResponse>;
  /** `GET /nodes/{id}/rendition?versionId`: the PDF the server renders of a document, or its state (not cached). */
  useDriveRenditionMutation: ApiMutationHook<DriveRenditionArg, DriveRenditionResponse>;
  /** `POST /nodes/{id}/move`. */
  useMoveDriveNodeMutation: ApiMutationHook<DriveNodeMoveArg, DriveNodeResponse>;
  /** `POST /nodes/{id}/trash`. */
  useTrashDriveNodeMutation: ApiMutationHook<DriveNodeIdArg, DriveNodeResponse>;
  /** `POST /nodes/{id}/restore`. */
  useRestoreDriveNodeMutation: ApiMutationHook<DriveNodeIdArg, DriveNodeResponse>;
  /** `POST /cards`: file cards with open, download and thumbnail URLs (the `DriveFiles` widget). */
  useDriveFileCardsQuery: ApiQueryHook<DriveFileCardsArg, DriveFileCardsResponse>;
  /** `GET /spaces/{id}`: one space with display name, quota and the viewer's rights. */
  useDriveSpaceQuery: ApiQueryHook<DriveSpaceIdArg, DriveSpaceResponse>;
  /** `GET /spaces/{id}/trash?cursor&limit`: the trashed top-level nodes, newest first. */
  useDriveTrashQuery: ApiQueryHook<DriveTrashArg, DriveNodesResponse>;
  /** `GET /spaces/{id}/folders?includeSystem`: every live folder of the space (root included), flat. */
  useDriveFoldersQuery: ApiQueryHook<DriveFoldersArg, DriveFoldersResponse>;
  /** `GET /nodes/{id}/versions`: the versions of a file, newest first. */
  useDriveVersionsQuery: ApiQueryHook<DriveNodeIdArg, DriveListItemsResponse<DriveFileVersionListItem>>;
  /** `GET /nodes/{id}/events?limit`: the newest changes of a node. */
  useDriveEventsQuery: ApiQueryHook<DriveEventsArg, DriveListItemsResponse<DriveChangeEventListItem>>;
  /** `POST /nodes/{id}/versions/{versionId}/restore`: a new current version with an older version's content. */
  useRestoreDriveVersionMutation: ApiMutationHook<DriveVersionRestoreArg, DriveNodeResponse>;
  /** `POST /nodes/{id}/metadata`: description and tags. */
  useUpdateDriveNodeMetadataMutation: ApiMutationHook<DriveNodeMetadataArg, DriveNodeResponse>;
  /** `POST /spaces/{id}/nodes/move`: up to 200 nodes into one folder (omitted = the root). */
  useMoveDriveNodesMutation: ApiMutationHook<DriveNodesBulkMoveArg, DriveNodeBulkResponse>;
  /**
   * `POST /spaces/{id}/nodes/copy`: up to 500 nodes (folders with their subtree) into a folder of this or another
   * space, a result per node; copies into another space wait for their scan there (`isPending`).
   */
  useCopyDriveNodesMutation: ApiMutationHook<DriveNodesCopyArg, DriveNodesCopyResponse>;
  /** `POST /spaces/{id}/nodes/trash`. */
  useTrashDriveNodesMutation: ApiMutationHook<DriveNodesBulkArg, DriveNodeBulkResponse>;
  /** `POST /spaces/{id}/nodes/restore`. */
  useRestoreDriveNodesMutation: ApiMutationHook<DriveNodesBulkArg, DriveNodeBulkResponse>;
  /** `POST /spaces/{id}/nodes/purge` (manage right): deletes trashed nodes for good. */
  usePurgeDriveNodesMutation: ApiMutationHook<DriveNodesBulkArg, DriveNodeBulkResponse>;
  /** `POST /spaces/{id}/trash/empty` (manage right): one batch; `hasMore` asks for another call. */
  useEmptyDriveTrashMutation: ApiMutationHook<DriveSpaceIdArg, DriveNodeBulkResponse>;
  /** `GET /trash`: the trash over every space (one page, the area filter), each entry with its original place, the counts and rights per space. */
  useDriveTrashOverviewQuery: ApiQueryHook<DriveTrashOverviewArg | void, DriveTrashOverviewResponse>;
  /** `POST /nodes/{id}/versions/{versionId}/trash`: an older version into the trash; answers the versions without it. */
  useTrashDriveVersionMutation: ApiMutationHook<DriveVersionRestoreArg, DriveListItemsResponse<DriveFileVersionListItem>>;
  /** `POST /nodes/{id}/versions/{versionId}/trash/restore`: a trashed version back into the versions (not as the current one). */
  useRestoreTrashedDriveVersionMutation: ApiMutationHook<DriveVersionRestoreArg, DriveListItemsResponse<DriveFileVersionListItem>>;
  /** `POST /spaces/{id}/versions/purge` (manage right): trashed versions for good; their bytes leave the quota at once. */
  usePurgeDriveVersionsMutation: ApiMutationHook<DriveVersionsPurgeArg, DriveNodeBulkResponse>;
  /** `GET /spaces/{id}/resolve?path=`: where a path, `drive/<id>` or a workspace path leads (not cached; 404 = a miss). */
  useResolveDriveLocationMutation: ApiMutationHook<DriveLocationResolveArg, DriveLocationResolveResponse>;
  /** `GET {external}/spaces/list`: the connected drives the viewer reaches, by display name. */
  useExternalDriveSpacesQuery: ApiQueryHook<void, DriveExternalSpacesResponse>;
  /** `GET {external}/spaces/{id}`: one connected drive with its connection, root and the viewer's rights. */
  useExternalDriveSpaceQuery: ApiQueryHook<DriveSpaceIdArg, DriveExternalSpaceResponse>;
  /** `GET {external}/spaces/{id}/children?parentItemId&cursor&limit`: one page of a folder (folders first, then by name). */
  useExternalDriveChildrenQuery: ApiQueryHook<DriveExternalChildrenArg, DriveExternalChildrenResponse>;
  /** `GET {external}/spaces/{id}/folders`: every folder known so far (the root included), flat; it grows as folders are listed. */
  useExternalDriveFoldersQuery: ApiQueryHook<DriveSpaceIdArg, DriveExternalFoldersResponse>;
  /** `GET {external}/spaces/{id}/search?query&continuation&limit`: one page of the provider's search inside the root. */
  useExternalDriveSearchQuery: ApiQueryHook<DriveExternalSearchArg, DriveExternalSearchResponse>;
  /** `GET {external}/items/{id}`: one item, read fresh from the provider, with its path and the folders above it. */
  useExternalDriveItemQuery: ApiQueryHook<DriveExternalItemIdArg, DriveExternalItemResponse>;
  /** `POST {external}/items/{id}/content`: a short-lived content URL (not cached). */
  useExternalDriveContentMutation: ApiMutationHook<DriveExternalContentArg, DriveExternalContentResponse>;
  /** `GET {external}/items/{id}/rendition`: the PDF of an Office or native document, or its state (not cached). */
  useExternalDriveRenditionMutation: ApiMutationHook<DriveExternalItemIdArg, DriveRenditionResponse>;
  /** `POST {external}/spaces/{id}/folders`. */
  useCreateExternalDriveFolderMutation: ApiMutationHook<DriveExternalFolderCreateArg, DriveExternalItemResponse>;
  /** `POST {external}/spaces/{id}/uploads`: the bytes go in one request or in parts (see `sendDriveUpload`). */
  useReserveExternalDriveUploadMutation: ApiMutationHook<DriveUploadReserveArg, DriveUploadReservationResponse>;
  /** `PUT {external}/uploads/{blobId}/content`. */
  usePutExternalDriveUploadContentMutation: ApiMutationHook<DriveUploadContentArg, DriveUploadBytesResponse>;
  /** `PUT {external}/uploads/{blobId}/parts/{partNumber}`. */
  usePutExternalDriveUploadPartMutation: ApiMutationHook<DriveUploadPartArg, DriveUploadBytesResponse>;
  /** `POST {external}/uploads/{blobId}/parts`: the state of a running upload, to resume it. */
  useExternalDriveUploadStateMutation: ApiMutationHook<DriveUploadStateArg, DriveUploadReservationResponse>;
  /**
   * `POST {external}/uploads/{blobId}/complete`: the file at the provider (a file of that name answers `isConflict`,
   * nothing written; a malware check that still runs answers `uploadState` PENDING with `retryAfterSeconds`: send the
   * same completion again, ddd-clouddrive ≥ 2.32.0).
   */
  useCompleteExternalDriveUploadMutation: ApiMutationHook<DriveExternalUploadCompleteArg, DriveExternalItemResponse>;
  /** `POST {external}/items/{id}/move`: rename and / or move inside the space. */
  useMoveExternalDriveItemMutation: ApiMutationHook<DriveExternalItemMoveArg, DriveExternalItemResponse>;
  /** `POST {external}/items/{id}/trash`: into the provider's trash. */
  useTrashExternalDriveItemMutation: ApiMutationHook<DriveExternalItemIdArg, DriveExternalTrashResponse>;
  /** `POST {external}/items/{id}/copyToDrive`: a copy as a file of our drive. */
  useCopyExternalDriveItemToDriveMutation: ApiMutationHook<DriveExternalCopyToDriveArg, DriveExternalCopyToDriveResponse>;
  /** `POST /spaces/{id}/archives`: a ZIP of files and folders; open `archive.downloadUrl` (not cached). */
  useCreateDriveArchiveMutation: ApiMutationHook<DriveArchiveCreateArg, DriveArchiveResponse>;
  /** `POST {external}/spaces/{id}/archives`: a ZIP of a connected drive's items (Google Docs as PDF). */
  useCreateExternalDriveArchiveMutation: ApiMutationHook<DriveExternalArchiveCreateArg, DriveArchiveResponse>;
  /** `POST {external}/spaces/{id}/items/move`: up to 200 items into one folder, a result per item. */
  useMoveExternalDriveItemsMutation: ApiMutationHook<DriveExternalItemsBulkArg, DriveExternalItemsBulkResponse>;
  /** `POST {external}/spaces/{id}/items/copy`: up to 200 items into a folder of the same drive, a result per item. */
  useCopyExternalDriveItemsMutation: ApiMutationHook<DriveExternalItemsCopyArg, DriveExternalItemsCopyResponse>;
  /** `POST {external}/spaces/{id}/items/copyFromDrive`: up to 200 files of our drive into a folder of a connected drive, a result per file. */
  useCopyDriveNodesIntoExternalDriveMutation: ApiMutationHook<DriveExternalCopyFromDriveArg, DriveExternalItemsCopyResponse>;
  /** `POST {external}/spaces/{id}/items/trash`: up to 200 items to the provider's trash, a result per item. */
  useTrashExternalDriveItemsMutation: ApiMutationHook<DriveExternalItemsBulkArg, DriveExternalItemsBulkResponse>;
  /**
   * `GET /search`: one page of a search over our spaces (not cached; a started call is aborted when the words change).
   * The search over every place calls it once for all our spaces. Absent on an api built without it.
   */
  useFetchDriveCrossSpaceSearchMutation?: ApiMutationHook<DriveCrossSpaceSearchArg, DriveCrossSpaceSearchResponse>;
  /** `GET {external}/spaces/{id}/search`, as a call (not cached): the search over every place asks each connected drive with it. */
  useFetchExternalDriveSearchMutation?: ApiMutationHook<DriveExternalSearchArg, DriveExternalSearchResponse>;
  /** Who the drive answers as (`createCloudDriveApi({ audience })`); absent = staff. */
  audience?: CloudDriveAudience;
  /** The host mounts the external drive routes (`createCloudDriveApi({ externalApiPrefix })`): the screen lists connected drives. */
  hasExternalDrives?: boolean;
}

export interface CreateCloudDriveApiOptions {
  /** The host's RTK Query api (`createApi` with the React hooks module). */
  baseApi: InjectableBaseApi;
  /** Where the host mounts `CloudDriveControllerTrait`, without a trailing slash (`/api/admin/common/cloudDrive`). */
  apiPrefix: string;
  /**
   * `shared`: the prefix is a partner mount (`getDriveAudience()` SHARED): the screen shows no staff-only control
   * (purge, empty trash, space settings and maintenance). Default `internal`.
   */
  audience?: CloudDriveAudience;
  /**
   * Where the host mounts `CloudDriveExternalControllerTrait` (connected drives of AgentConnections), without a
   * trailing slash (`/api/admin/common/cloudDrive/external`). Set: the drive screen lists the connected drives beside
   * the spaces. Absent: no request goes to those routes (their hooks exist, on `{apiPrefix}/external`).
   */
  externalApiPrefix?: string;
  /** Not with `apiPrefix`: a resolver makes a scoped api (`CreateScopedCloudDriveApiOptions`). */
  apiPrefixOf?: never;
}

/**
 * A cloud drive api whose prefix depends on a scope: one injection into the host's api serves every scope (every
 * location of `/cloudDrive/locations/{locationId}`), so the host keeps one RTK store for all of them.
 */
export interface CreateScopedCloudDriveApiOptions<TScope> {
  /** The host's RTK Query api (`createApi` with the React hooks module). */
  baseApi: InjectableBaseApi;
  /**
   * The prefix of one scope, without a trailing slash (`scope => `/api/cloudDrive/locations/${scope.locationId}``).
   * Called once per `forScope(scope)`; the resolved prefix is part of every request's argument, so it keys the cache.
   */
  apiPrefixOf: (scope: TScope) => string;
  /**
   * The prefix of the external drive routes of one scope. Set: the screen lists connected drives (`hasExternalDrives`);
   * absent: no request goes to them (their hooks exist, on `{apiPrefixOf(scope)}/external`).
   */
  externalApiPrefixOf?: (scope: TScope) => string;
  /** As `CreateCloudDriveApiOptions.audience`, for every scope. */
  audience?: CloudDriveAudience;
  /** Not with `apiPrefixOf`. */
  apiPrefix?: never;
}

/** What `createCloudDriveApi({ apiPrefixOf })` returns: the `CloudDriveApi` of each scope, on one injection. */
export interface ScopedCloudDriveApi<TScope> {
  /**
   * The api of one scope, for the screen (`<CloudDriveScreen api={scopedApi.forScope({ locationId })} />`), the canvas or
   * the host's own hooks. The same resolved prefixes answer the same object, so its hooks stay stable across renders.
   */
  forScope: (scope: TScope) => CloudDriveApi;
}

const SPACES = { type: CLOUD_DRIVE_TAG, id: 'SPACES' } as const;
const NODES = { type: CLOUD_DRIVE_TAG, id: 'NODES' } as const;
/** The lists of connected drives: their own id, so a write in our drive never asks a provider again. */
const EXTERNAL_ITEMS = { type: CLOUD_DRIVE_TAG, id: 'EXTERNAL_ITEMS' } as const;

/**
 * The operations on a set of request builders. Every write invalidates `NODES` and `SPACES` (counters); content URLs
 * are never cached. A write in a connected drive invalidates `EXTERNAL_ITEMS` only; a copy into our drive `NODES` and
 * `SPACES`.
 */
const endpointDefinitionsOf = (requests: CloudDriveRequests) => ({
    adminUiDriveSpaces: { kind: 'query', request: requests.spaces, providesTags: [SPACES] },
    adminUiDriveChildren: { kind: 'query', request: requests.children, providesTags: [NODES] },
    adminUiDriveSearch: { kind: 'query', request: requests.search, providesTags: [NODES] },
    adminUiDriveUploaders: { kind: 'query', request: requests.uploaders, providesTags: [NODES] },
    adminUiDriveFamilyCounts: { kind: 'query', request: requests.familyCounts, providesTags: [NODES] },
    adminUiDriveNode: { kind: 'query', request: requests.node, providesTags: [NODES] },
    adminUiDriveFileCards: { kind: 'query', request: requests.cards, providesTags: [NODES] },
    adminUiDriveFolderCreate: { kind: 'mutation', request: requests.createFolder, invalidatesTags: [NODES, SPACES] },
    adminUiDriveUploadReserve: { kind: 'mutation', request: requests.reserveUpload },
    adminUiDriveUploadNameCheck: { kind: 'mutation', request: requests.checkUploadNames },
    adminUiDriveUploadContent: { kind: 'mutation', request: requests.putUploadContent },
    adminUiDriveUploadPart: { kind: 'mutation', request: requests.putUploadPart },
    adminUiDriveUploadState: { kind: 'mutation', request: requests.uploadState },
    adminUiDriveUploadComplete: { kind: 'mutation', request: requests.completeUpload, invalidatesTags: [NODES, SPACES] },
    adminUiDriveContent: { kind: 'mutation', request: requests.content },
    adminUiDriveRendition: { kind: 'mutation', request: requests.rendition },
    adminUiDriveNodeMove: { kind: 'mutation', request: requests.move, invalidatesTags: [NODES] },
    adminUiDriveNodeTrash: { kind: 'mutation', request: requests.trash, invalidatesTags: [NODES, SPACES] },
    adminUiDriveNodeRestore: { kind: 'mutation', request: requests.restore, invalidatesTags: [NODES, SPACES] },
    adminUiDriveSpace: { kind: 'query', request: requests.space, providesTags: [SPACES] },
    adminUiDriveSpaceOfferOpen: { kind: 'mutation', request: requests.openSpaceOffer, invalidatesTags: [SPACES] },
    adminUiDriveTrash: { kind: 'query', request: requests.trashList, providesTags: [NODES] },
    adminUiDriveFolders: { kind: 'query', request: requests.folders, providesTags: [NODES] },
    adminUiDriveVersions: { kind: 'query', request: requests.versions, providesTags: [NODES] },
    adminUiDriveEvents: { kind: 'query', request: requests.events, providesTags: [NODES] },
    adminUiDriveVersionRestore: { kind: 'mutation', request: requests.restoreVersion, invalidatesTags: [NODES, SPACES] },
    adminUiDriveNodeMetadata: { kind: 'mutation', request: requests.metadata, invalidatesTags: [NODES] },
    adminUiDriveNodesMove: { kind: 'mutation', request: requests.bulkMove, invalidatesTags: [NODES, SPACES] },
    adminUiDriveNodesCopy: { kind: 'mutation', request: requests.bulkCopy, invalidatesTags: [NODES, SPACES] },
    adminUiDriveNodesTrash: { kind: 'mutation', request: requests.bulkTrash, invalidatesTags: [NODES, SPACES] },
    adminUiDriveNodesRestore: { kind: 'mutation', request: requests.bulkRestore, invalidatesTags: [NODES, SPACES] },
    adminUiDriveNodesPurge: { kind: 'mutation', request: requests.bulkPurge, invalidatesTags: [NODES, SPACES] },
    adminUiDriveTrashEmpty: { kind: 'mutation', request: requests.emptyTrash, invalidatesTags: [NODES, SPACES] },
    adminUiDriveTrashOverview: { kind: 'query', request: requests.trashOverview, providesTags: [NODES] },
    adminUiDriveVersionTrash: { kind: 'mutation', request: requests.trashVersion, invalidatesTags: [NODES, SPACES] },
    adminUiDriveVersionTrashRestore: { kind: 'mutation', request: requests.restoreTrashedVersion, invalidatesTags: [NODES, SPACES] },
    adminUiDriveVersionsPurge: { kind: 'mutation', request: requests.purgeVersions, invalidatesTags: [NODES, SPACES] },
    adminUiDriveResolve: { kind: 'mutation', request: requests.resolve },
    adminUiDriveExternalSpaces: { kind: 'query', request: requests.externalSpaces, providesTags: [SPACES] },
    adminUiDriveExternalSpace: { kind: 'query', request: requests.externalSpace, providesTags: [SPACES] },
    adminUiDriveExternalChildren: { kind: 'query', request: requests.externalChildren, providesTags: [EXTERNAL_ITEMS] },
    adminUiDriveExternalFolders: { kind: 'query', request: requests.externalFolders, providesTags: [EXTERNAL_ITEMS] },
    adminUiDriveExternalSearch: { kind: 'query', request: requests.externalSearch, providesTags: [EXTERNAL_ITEMS] },
    // the search over every place: calls, so one hook asks many places at once (GET, nothing invalidated)
    adminUiDriveCrossSpaceSearchFetch: { kind: 'mutation', request: requests.crossSpaceSearch },
    adminUiDriveExternalSearchFetch: { kind: 'mutation', request: requests.externalSearch },
    adminUiDriveExternalItem: { kind: 'query', request: requests.externalItem, providesTags: [EXTERNAL_ITEMS] },
    adminUiDriveExternalContent: { kind: 'mutation', request: requests.externalContent },
    adminUiDriveExternalRendition: { kind: 'mutation', request: requests.externalRendition },
    adminUiDriveExternalFolderCreate: { kind: 'mutation', request: requests.externalCreateFolder, invalidatesTags: [EXTERNAL_ITEMS] },
    adminUiDriveExternalUploadReserve: { kind: 'mutation', request: requests.externalReserveUpload },
    adminUiDriveExternalUploadContent: { kind: 'mutation', request: requests.externalPutUploadContent },
    adminUiDriveExternalUploadPart: { kind: 'mutation', request: requests.externalPutUploadPart },
    adminUiDriveExternalUploadState: { kind: 'mutation', request: requests.externalUploadState },
    adminUiDriveExternalUploadComplete: { kind: 'mutation', request: requests.externalCompleteUpload, invalidatesTags: [EXTERNAL_ITEMS] },
    adminUiDriveExternalItemMove: { kind: 'mutation', request: requests.externalMove, invalidatesTags: [EXTERNAL_ITEMS] },
    adminUiDriveExternalItemTrash: { kind: 'mutation', request: requests.externalTrash, invalidatesTags: [EXTERNAL_ITEMS] },
    adminUiDriveExternalCopyToDrive: { kind: 'mutation', request: requests.externalCopyToDrive, invalidatesTags: [NODES, SPACES] },
    adminUiDriveArchive: { kind: 'mutation', request: requests.archive },
    adminUiDriveExternalArchive: { kind: 'mutation', request: requests.externalArchive },
    adminUiDriveExternalItemsMove: { kind: 'mutation', request: requests.externalBulkMove, invalidatesTags: [EXTERNAL_ITEMS] },
    adminUiDriveExternalItemsCopy: { kind: 'mutation', request: requests.externalBulkCopy, invalidatesTags: [EXTERNAL_ITEMS] },
    adminUiDriveExternalItemsTrash: { kind: 'mutation', request: requests.externalBulkTrash, invalidatesTags: [EXTERNAL_ITEMS] },
    adminUiDriveExternalCopyFromDrive: { kind: 'mutation', request: requests.externalCopyFromDrive, invalidatesTags: [EXTERNAL_ITEMS] },
}) as const satisfies Record<string, InjectedEndpointDefinition<never>>;

/** The operations as injected, on `apiPrefix` (the external drive routes on `externalApiPrefix`). */
export const cloudDriveEndpointDefinitions = (apiPrefix: string, externalApiPrefix?: string) =>
  endpointDefinitionsOf(buildCloudDriveRequests(apiPrefix, externalApiPrefix));

/** The endpoint names of the injected operations (`adminUiDriveSpaces`, …). */
type CloudDriveEndpointName = keyof ReturnType<typeof cloudDriveEndpointDefinitions>;

/** The hooks of a `CloudDriveApi` (without its flags `audience`, `hasExternalDrives`). */
type CloudDriveHooks = Omit<Required<CloudDriveApi>, 'audience' | 'hasExternalDrives'>;

/** The endpoint behind every hook of the api. */
const CLOUD_DRIVE_HOOK_ENDPOINTS = {
  useDriveSpacesQuery: 'adminUiDriveSpaces',
  useDriveChildrenQuery: 'adminUiDriveChildren',
  useDriveSearchQuery: 'adminUiDriveSearch',
  useDriveUploadersQuery: 'adminUiDriveUploaders',
  useDriveFamilyCountsQuery: 'adminUiDriveFamilyCounts',
  useDriveNodeQuery: 'adminUiDriveNode',
  useDriveFileCardsQuery: 'adminUiDriveFileCards',
  useCreateDriveFolderMutation: 'adminUiDriveFolderCreate',
  useReserveDriveUploadMutation: 'adminUiDriveUploadReserve',
  useCheckDriveUploadNamesMutation: 'adminUiDriveUploadNameCheck',
  usePutDriveUploadContentMutation: 'adminUiDriveUploadContent',
  usePutDriveUploadPartMutation: 'adminUiDriveUploadPart',
  useDriveUploadStateMutation: 'adminUiDriveUploadState',
  useCompleteDriveUploadMutation: 'adminUiDriveUploadComplete',
  useDriveContentMutation: 'adminUiDriveContent',
  useDriveRenditionMutation: 'adminUiDriveRendition',
  useMoveDriveNodeMutation: 'adminUiDriveNodeMove',
  useTrashDriveNodeMutation: 'adminUiDriveNodeTrash',
  useRestoreDriveNodeMutation: 'adminUiDriveNodeRestore',
  useDriveSpaceQuery: 'adminUiDriveSpace',
  useOpenDriveSpaceOfferMutation: 'adminUiDriveSpaceOfferOpen',
  useDriveTrashQuery: 'adminUiDriveTrash',
  useDriveFoldersQuery: 'adminUiDriveFolders',
  useDriveVersionsQuery: 'adminUiDriveVersions',
  useDriveEventsQuery: 'adminUiDriveEvents',
  useRestoreDriveVersionMutation: 'adminUiDriveVersionRestore',
  useUpdateDriveNodeMetadataMutation: 'adminUiDriveNodeMetadata',
  useMoveDriveNodesMutation: 'adminUiDriveNodesMove',
  useCopyDriveNodesMutation: 'adminUiDriveNodesCopy',
  useTrashDriveNodesMutation: 'adminUiDriveNodesTrash',
  useRestoreDriveNodesMutation: 'adminUiDriveNodesRestore',
  usePurgeDriveNodesMutation: 'adminUiDriveNodesPurge',
  useEmptyDriveTrashMutation: 'adminUiDriveTrashEmpty',
  useDriveTrashOverviewQuery: 'adminUiDriveTrashOverview',
  useTrashDriveVersionMutation: 'adminUiDriveVersionTrash',
  useRestoreTrashedDriveVersionMutation: 'adminUiDriveVersionTrashRestore',
  usePurgeDriveVersionsMutation: 'adminUiDriveVersionsPurge',
  useResolveDriveLocationMutation: 'adminUiDriveResolve',
  useExternalDriveSpacesQuery: 'adminUiDriveExternalSpaces',
  useExternalDriveSpaceQuery: 'adminUiDriveExternalSpace',
  useExternalDriveChildrenQuery: 'adminUiDriveExternalChildren',
  useExternalDriveFoldersQuery: 'adminUiDriveExternalFolders',
  useExternalDriveSearchQuery: 'adminUiDriveExternalSearch',
  useFetchDriveCrossSpaceSearchMutation: 'adminUiDriveCrossSpaceSearchFetch',
  useFetchExternalDriveSearchMutation: 'adminUiDriveExternalSearchFetch',
  useExternalDriveItemQuery: 'adminUiDriveExternalItem',
  useExternalDriveContentMutation: 'adminUiDriveExternalContent',
  useExternalDriveRenditionMutation: 'adminUiDriveExternalRendition',
  useCreateExternalDriveFolderMutation: 'adminUiDriveExternalFolderCreate',
  useReserveExternalDriveUploadMutation: 'adminUiDriveExternalUploadReserve',
  usePutExternalDriveUploadContentMutation: 'adminUiDriveExternalUploadContent',
  usePutExternalDriveUploadPartMutation: 'adminUiDriveExternalUploadPart',
  useExternalDriveUploadStateMutation: 'adminUiDriveExternalUploadState',
  useCompleteExternalDriveUploadMutation: 'adminUiDriveExternalUploadComplete',
  useMoveExternalDriveItemMutation: 'adminUiDriveExternalItemMove',
  useTrashExternalDriveItemMutation: 'adminUiDriveExternalItemTrash',
  useCopyExternalDriveItemToDriveMutation: 'adminUiDriveExternalCopyToDrive',
  useCreateDriveArchiveMutation: 'adminUiDriveArchive',
  useCreateExternalDriveArchiveMutation: 'adminUiDriveExternalArchive',
  useMoveExternalDriveItemsMutation: 'adminUiDriveExternalItemsMove',
  useCopyExternalDriveItemsMutation: 'adminUiDriveExternalItemsCopy',
  useTrashExternalDriveItemsMutation: 'adminUiDriveExternalItemsTrash',
  useCopyDriveNodesIntoExternalDriveMutation: 'adminUiDriveExternalCopyFromDrive',
} as const satisfies Record<keyof CloudDriveHooks, CloudDriveEndpointName>;

const CLOUD_DRIVE_HOOK_NAMES = Object.keys(CLOUD_DRIVE_HOOK_ENDPOINTS) as (keyof CloudDriveHooks)[];

/**
 * Injects the cloud drive operations into the host's RTK Query api and returns their hooks. Call it once at module
 * scope: `export const cloudDriveApi = createCloudDriveApi({ baseApi: adminApi, apiPrefix: '/api/admin/common/cloudDrive' });`
 *
 * With `apiPrefixOf` instead of `apiPrefix` (a prefix that holds a path parameter, `/cloudDrive/locations/{locationId}`)
 * one injection serves every scope: the result's `forScope(scope)` is the `CloudDriveApi` of one scope, its requests on
 * `apiPrefixOf(scope)` and its cache entries keyed by that prefix.
 */
export function createCloudDriveApi(options: CreateCloudDriveApiOptions): CloudDriveApi;
export function createCloudDriveApi<TScope>(options: CreateScopedCloudDriveApiOptions<TScope>): ScopedCloudDriveApi<TScope>;
export function createCloudDriveApi<TScope>(
  options: CreateCloudDriveApiOptions | CreateScopedCloudDriveApiOptions<TScope>,
): CloudDriveApi | ScopedCloudDriveApi<TScope> {
  if ('apiPrefixOf' in options && typeof options.apiPrefixOf === 'function') return createScopedCloudDriveApi(options);
  const { baseApi, apiPrefix, audience, externalApiPrefix } = options as CreateCloudDriveApiOptions;
  const hooks = injectCloudDriveEndpoints(baseApi, apiPrefix, externalApiPrefix);
  return withCloudDriveFlags(hooks, audience, externalApiPrefix !== undefined);
}

/** The hooks with the api's flags; the hooks themselves when there is none. */
const withCloudDriveFlags = (hooks: CloudDriveApi, audience: CloudDriveAudience | undefined, hasExternalDrives: boolean): CloudDriveApi => {
  if (!audience && !hasExternalDrives) return hooks;
  return { ...hooks, ...(audience ? { audience } : {}), ...(hasExternalDrives ? { hasExternalDrives: true } : {}) };
};

/**
 * The memo key of an injection: the drive's prefix and the RESOLVED external one, so a caller without
 * `externalApiPrefix` (the cards source) and one naming the default share one injection; two keys on one api would
 * inject the same endpoint names twice (RTK warns per endpoint "without overrideExisting").
 */
const cloudDriveMemoKeyOf = (apiPrefix: string, externalApiPrefix?: string): string =>
  `clouddrive:${trimDriveApiPrefix(apiPrefix)}|${trimDriveApiPrefix(externalApiPrefix ?? defaultExternalApiPrefixOf(apiPrefix))}`;

const injectCloudDriveEndpoints = (baseApi: InjectableBaseApi, apiPrefix: string, externalApiPrefix?: string): CloudDriveApi =>
  injectEndpointsOnce(baseApi, cloudDriveMemoKeyOf(apiPrefix, externalApiPrefix), [CLOUD_DRIVE_TAG], cloudDriveEndpointDefinitions(apiPrefix, externalApiPrefix), hookOf =>
    Object.fromEntries(CLOUD_DRIVE_HOOK_NAMES.map(hookName => [hookName, hookOf(CLOUD_DRIVE_HOOK_ENDPOINTS[hookName])])) as unknown as CloudDriveApi);

/** The resolved prefixes a scoped request carries: part of the argument, so part of RTK Query's cache key. */
export interface CloudDriveScopePrefixes {
  apiPrefix: string;
  externalApiPrefix: string;
}

/** The argument of a scoped operation: the scope's resolved prefixes and the operation's own argument. */
export interface CloudDriveScopedArg<TArg> {
  cloudDriveScope: CloudDriveScopePrefixes;
  arg: TArg;
}

/** The argument a scoped hook hands to the injected operation. */
export const scopedCloudDriveArgOf = <TArg>(prefixes: CloudDriveScopePrefixes, arg: TArg): CloudDriveScopedArg<TArg> => ({
  cloudDriveScope: prefixes,
  arg,
});

/** The endpoint name of a scoped operation: its own names, so a fixed and a scoped api live on one base api. */
const scopedEndpointNameOf = (endpointName: string): string => `${endpointName}Scoped`;

/** The request builders of a scoped injection: each reads the prefixes from its argument. */
const scopedCloudDriveRequests = (): CloudDriveRequests => {
  const operationNames = Object.keys(buildCloudDriveRequests('')) as (keyof CloudDriveRequests)[];
  return Object.fromEntries(
    operationNames.map(operationName => [
      operationName,
      ({ cloudDriveScope, arg }: CloudDriveScopedArg<never>) =>
        (buildCloudDriveRequests(cloudDriveScope.apiPrefix, cloudDriveScope.externalApiPrefix)[operationName] as (arg: unknown) => unknown)(arg),
    ]),
  ) as unknown as CloudDriveRequests;
};

/** The injected hooks of the scoped operations (their arguments are `CloudDriveScopedArg`), by hook name. */
type ScopedCloudDriveHooks = Record<keyof CloudDriveHooks, (...args: unknown[]) => unknown>;

const SCOPED_MEMO_KEY = 'clouddrive:scoped';

const injectScopedCloudDriveEndpoints = (baseApi: InjectableBaseApi): ScopedCloudDriveHooks => {
  const definitions = Object.fromEntries(
    Object.entries(endpointDefinitionsOf(scopedCloudDriveRequests())).map(([endpointName, definition]) => [scopedEndpointNameOf(endpointName), definition]),
  ) as Record<string, InjectedEndpointDefinition<never>>;
  return injectEndpointsOnce(baseApi, SCOPED_MEMO_KEY, [CLOUD_DRIVE_TAG], definitions, hookOf =>
    Object.fromEntries(CLOUD_DRIVE_HOOK_NAMES.map(hookName => [hookName, hookOf(scopedEndpointNameOf(CLOUD_DRIVE_HOOK_ENDPOINTS[hookName]))])) as ScopedCloudDriveHooks);
};

type MutationTrigger = (arg: unknown) => unknown;

/**
 * The hooks of one scope over the scoped injection: a query hook passes `{ cloudDriveScope, arg }` and its options; a
 * mutation hook answers a trigger that wraps the argument the same way. A trigger is wrapped once (RTK's trigger is
 * stable per component), so the wrapped one is stable too.
 */
const cloudDriveHooksOfScope = (scopedHooks: ScopedCloudDriveHooks, prefixes: CloudDriveScopePrefixes): CloudDriveApi => {
  const wrappedTriggers = new WeakMap<MutationTrigger, MutationTrigger>();
  const wrapTrigger = (trigger: MutationTrigger): MutationTrigger => {
    let wrapped = wrappedTriggers.get(trigger);
    if (!wrapped) {
      wrapped = (arg: unknown) => trigger(scopedCloudDriveArgOf(prefixes, arg));
      wrappedTriggers.set(trigger, wrapped);
    }
    return wrapped;
  };
  const hooks = CLOUD_DRIVE_HOOK_NAMES.map(hookName => {
    const scopedHook = scopedHooks[hookName];
    if (hookName.endsWith('Mutation')) {
      return [hookName, () => {
        const [trigger, state] = scopedHook() as [MutationTrigger, unknown];
        return [wrapTrigger(trigger), state] as const;
      }];
    }
    return [hookName, (arg: unknown, options?: unknown) => scopedHook(scopedCloudDriveArgOf(prefixes, arg), options)];
  });
  return Object.fromEntries(hooks) as unknown as CloudDriveApi;
};

const createScopedCloudDriveApi = <TScope>({ baseApi, apiPrefixOf, externalApiPrefixOf, audience }: CreateScopedCloudDriveApiOptions<TScope>): ScopedCloudDriveApi<TScope> => {
  const scopedHooks = injectScopedCloudDriveEndpoints(baseApi);
  const apisByPrefixes = new Map<string, CloudDriveApi>();
  return {
    forScope: scope => {
      const apiPrefix = trimDriveApiPrefix(apiPrefixOf(scope));
      const externalApiPrefix = trimDriveApiPrefix(externalApiPrefixOf ? externalApiPrefixOf(scope) : defaultExternalApiPrefixOf(apiPrefix));
      const key = `${apiPrefix}|${externalApiPrefix}`;
      const known = apisByPrefixes.get(key);
      if (known) return known;
      const api = withCloudDriveFlags(cloudDriveHooksOfScope(scopedHooks, { apiPrefix, externalApiPrefix }), audience, externalApiPrefixOf !== undefined);
      apisByPrefixes.set(key, api);
      return api;
    },
  };
};

/** Fixed answers of a `createStaticCloudDriveApi`; a query without one stays loading. */
export interface StaticCloudDriveData {
  spaces?: DriveSpacesResponse | StaticQueryFailure;
  children?: (arg: DriveChildrenArg) => DriveNodesResponse | StaticQueryFailure | undefined;
  search?: (arg: DriveSearchArg) => DriveNodesResponse | StaticQueryFailure | undefined;
  uploaders?: (arg: DriveUploadersArg) => DriveUploadersResponse | StaticQueryFailure | undefined;
  familyCounts?: (arg: DriveFamilyCountsArg) => DriveFamilyCountsResponse | StaticQueryFailure | undefined;
  node?: (arg: DriveNodeIdArg) => DriveNodeResponse | StaticQueryFailure | undefined;
  cards?: (arg: DriveFileCardsArg) => DriveFileCardsResponse | StaticQueryFailure | undefined;
  space?: (arg: DriveSpaceIdArg) => DriveSpaceResponse | StaticQueryFailure | undefined;
  trash?: (arg: DriveTrashArg) => DriveNodesResponse | StaticQueryFailure | undefined;
  /** The trash over every space; absent = stays loading. */
  trashOverview?: DriveTrashOverviewResponse | StaticQueryFailure;
  folders?: (arg: DriveFoldersArg) => DriveFoldersResponse | StaticQueryFailure | undefined;
  versions?: (arg: DriveNodeIdArg) => DriveListItemsResponse<DriveFileVersionListItem> | StaticQueryFailure | undefined;
  events?: (arg: DriveEventsArg) => DriveListItemsResponse<DriveChangeEventListItem> | StaticQueryFailure | undefined;
  /** The answer of a path lookup; `undefined` = not found. */
  resolve?: (arg: DriveLocationResolveArg) => DriveLocationResolveResponse | undefined;
  /** The connected drives; given: the static api reports `hasExternalDrives`. */
  externalSpaces?: DriveExternalSpacesResponse | StaticQueryFailure;
  externalSpace?: (arg: DriveSpaceIdArg) => DriveExternalSpaceResponse | StaticQueryFailure | undefined;
  externalChildren?: (arg: DriveExternalChildrenArg) => DriveExternalChildrenResponse | StaticQueryFailure | undefined;
  externalFolders?: (arg: DriveSpaceIdArg) => DriveExternalFoldersResponse | StaticQueryFailure | undefined;
  externalSearch?: (arg: DriveExternalSearchArg) => DriveExternalSearchResponse | StaticQueryFailure | undefined;
  externalItem?: (arg: DriveExternalItemIdArg) => DriveExternalItemResponse | StaticQueryFailure | undefined;
  /** The search over our spaces (`/search`); absent = no hit. */
  crossSpaceSearch?: (arg: DriveCrossSpaceSearchArg) => DriveCrossSpaceSearchResponse;
  /** The search over a connected drive as a call; default `externalSearch`. */
  externalSearchFetch?: (arg: DriveExternalSearchArg) => DriveExternalSearchResponse;
  /** The audience the static api answers as. */
  audience?: CloudDriveAudience;
}

const NOT_AVAILABLE = (): never => {
  throw { status: 403, data: { error: 'Not available in this preview' } };
};

/** A `CloudDriveApi` answering fixed payloads, without a store or a request; writes are refused. */
export const createStaticCloudDriveApi = (data: StaticCloudDriveData): CloudDriveApi => ({
  useDriveSpacesQuery: staticQueryHook(() => data.spaces),
  useDriveChildrenQuery: staticQueryHook(arg => data.children?.(arg)),
  useDriveSearchQuery: staticQueryHook(arg => data.search?.(arg)),
  useDriveUploadersQuery: staticQueryHook(arg => data.uploaders?.(arg)),
  useDriveFamilyCountsQuery: staticQueryHook(arg => data.familyCounts?.(arg)),
  useDriveNodeQuery: staticQueryHook(arg => data.node?.(arg)),
  useDriveFileCardsQuery: staticQueryHook(arg => data.cards?.(arg)),
  useCreateDriveFolderMutation: staticMutationHook(NOT_AVAILABLE),
  useReserveDriveUploadMutation: staticMutationHook(NOT_AVAILABLE),
  useCheckDriveUploadNamesMutation: staticMutationHook(NOT_AVAILABLE),
  usePutDriveUploadContentMutation: staticMutationHook(NOT_AVAILABLE),
  usePutDriveUploadPartMutation: staticMutationHook(NOT_AVAILABLE),
  useDriveUploadStateMutation: staticMutationHook(NOT_AVAILABLE),
  useCompleteDriveUploadMutation: staticMutationHook(NOT_AVAILABLE),
  useDriveContentMutation: staticMutationHook(NOT_AVAILABLE),
  useDriveRenditionMutation: staticMutationHook(NOT_AVAILABLE),
  useMoveDriveNodeMutation: staticMutationHook(NOT_AVAILABLE),
  useTrashDriveNodeMutation: staticMutationHook(NOT_AVAILABLE),
  useRestoreDriveNodeMutation: staticMutationHook(NOT_AVAILABLE),
  useDriveSpaceQuery: staticQueryHook(arg => data.space?.(arg)),
  useOpenDriveSpaceOfferMutation: staticMutationHook(NOT_AVAILABLE),
  useDriveTrashQuery: staticQueryHook(arg => data.trash?.(arg)),
  useDriveFoldersQuery: staticQueryHook(arg => data.folders?.(arg)),
  useDriveVersionsQuery: staticQueryHook(arg => data.versions?.(arg)),
  useDriveEventsQuery: staticQueryHook(arg => data.events?.(arg)),
  useRestoreDriveVersionMutation: staticMutationHook(NOT_AVAILABLE),
  useUpdateDriveNodeMetadataMutation: staticMutationHook(NOT_AVAILABLE),
  useMoveDriveNodesMutation: staticMutationHook(NOT_AVAILABLE),
  useCopyDriveNodesMutation: staticMutationHook(NOT_AVAILABLE),
  useTrashDriveNodesMutation: staticMutationHook(NOT_AVAILABLE),
  useRestoreDriveNodesMutation: staticMutationHook(NOT_AVAILABLE),
  usePurgeDriveNodesMutation: staticMutationHook(NOT_AVAILABLE),
  useEmptyDriveTrashMutation: staticMutationHook(NOT_AVAILABLE),
  useDriveTrashOverviewQuery: staticQueryHook(() => data.trashOverview),
  useTrashDriveVersionMutation: staticMutationHook(NOT_AVAILABLE),
  useRestoreTrashedDriveVersionMutation: staticMutationHook(NOT_AVAILABLE),
  usePurgeDriveVersionsMutation: staticMutationHook(NOT_AVAILABLE),
  useResolveDriveLocationMutation: staticMutationHook((arg: DriveLocationResolveArg) => {
    const answer = data.resolve?.(arg);
    if (!answer) throw { status: 404, data: { error: 'Not found', missingSegment: arg.path } };
    return answer;
  }),
  useExternalDriveSpacesQuery: staticQueryHook(() => data.externalSpaces),
  useExternalDriveSpaceQuery: staticQueryHook(arg => data.externalSpace?.(arg)),
  useExternalDriveChildrenQuery: staticQueryHook(arg => data.externalChildren?.(arg)),
  useExternalDriveFoldersQuery: staticQueryHook(arg => data.externalFolders?.(arg)),
  useExternalDriveSearchQuery: staticQueryHook(arg => data.externalSearch?.(arg)),
  useExternalDriveItemQuery: staticQueryHook(arg => data.externalItem?.(arg)),
  useExternalDriveContentMutation: staticMutationHook(NOT_AVAILABLE),
  useExternalDriveRenditionMutation: staticMutationHook(NOT_AVAILABLE),
  useCreateExternalDriveFolderMutation: staticMutationHook(NOT_AVAILABLE),
  useReserveExternalDriveUploadMutation: staticMutationHook(NOT_AVAILABLE),
  usePutExternalDriveUploadContentMutation: staticMutationHook(NOT_AVAILABLE),
  usePutExternalDriveUploadPartMutation: staticMutationHook(NOT_AVAILABLE),
  useExternalDriveUploadStateMutation: staticMutationHook(NOT_AVAILABLE),
  useCompleteExternalDriveUploadMutation: staticMutationHook(NOT_AVAILABLE),
  useMoveExternalDriveItemMutation: staticMutationHook(NOT_AVAILABLE),
  useTrashExternalDriveItemMutation: staticMutationHook(NOT_AVAILABLE),
  useCopyExternalDriveItemToDriveMutation: staticMutationHook(NOT_AVAILABLE),
  useCreateDriveArchiveMutation: staticMutationHook(NOT_AVAILABLE),
  useCreateExternalDriveArchiveMutation: staticMutationHook(NOT_AVAILABLE),
  useMoveExternalDriveItemsMutation: staticMutationHook(NOT_AVAILABLE),
  useCopyExternalDriveItemsMutation: staticMutationHook(NOT_AVAILABLE),
  useCopyDriveNodesIntoExternalDriveMutation: staticMutationHook(NOT_AVAILABLE),
  useTrashExternalDriveItemsMutation: staticMutationHook(NOT_AVAILABLE),
  useFetchDriveCrossSpaceSearchMutation: staticMutationHook(arg => data.crossSpaceSearch?.(arg) ?? { items: { elements: [] } }),
  useFetchExternalDriveSearchMutation: staticMutationHook(arg => {
    const answer = data.externalSearchFetch?.(arg) ?? data.externalSearch?.(arg);
    if (answer === undefined) return { items: { elements: [] } };
    // a static failure of the query answer is the call's error
    if (!('items' in answer)) throw (answer as StaticQueryFailure).error;
    return answer;
  }),
  ...(data.audience ? { audience: data.audience } : {}),
  ...(data.externalSpaces ? { hasExternalDrives: true } : {}),
});
