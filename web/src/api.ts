import {
  type ApiMutationHook,
  type ApiQueryHook,
  type InjectableBaseApi,
  type InjectedEndpointDefinition,
  type InjectedRequest,
  injectEndpointsOnce,
  type StaticQueryFailure,
  staticMutationHook,
  staticQueryHook,
  toQueryString,
  trimApiPrefix,
} from '@mgamadeus/ddd-admin-ui/logic/pure';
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
  DriveExternalUploadCompleteArg,
  DriveCrossSpaceSearchArg,
  DriveCrossSpaceSearchResponse,
} from './types.ts';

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
  useExternalDriveContentMutation: ApiMutationHook<DriveExternalContentArg, DriveContentGrantResponse>;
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
  /** `POST {external}/uploads/{blobId}/complete`: the file at the provider (a file of that name answers `isConflict`, nothing written). */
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
}

const idOf = (id: number): string => encodeURIComponent(String(id));

/** A JSON body without its `null` and `undefined` values (the external routes read an absent field as "not given"). */
const withoutEmptyValues = <TBody extends object>(body: TBody): Partial<TBody> =>
  Object.fromEntries(Object.entries(body).filter(([, value]) => value !== null && value !== undefined)) as Partial<TBody>;

/** `PDF,IMAGE` (the `families` parameter); none = absent. */
const familiesParamOf = (families: readonly string[] | undefined): string | undefined => (families && families.length > 0 ? families.join(',') : undefined);

/** Where the external drive routes are mounted when the host names no prefix. */
export const defaultExternalApiPrefixOf = (apiPrefix: string): string => `${trimApiPrefix(apiPrefix)}/external`;

/** The request of every operation, on `apiPrefix` (the external drive routes on `externalApiPrefix`). Pure: no RTK runtime. */
export const buildCloudDriveRequests = (apiPrefix: string, externalApiPrefix?: string) => {
  const prefix = trimApiPrefix(apiPrefix);
  const external = trimApiPrefix(externalApiPrefix ?? defaultExternalApiPrefixOf(apiPrefix));
  return {
    spaces: (arg?: DriveSpacesArg | void): InjectedRequest => ({
      url: `${prefix}/spaces/list${toQueryString({ includeHiddenSpaces: arg && arg.includeHiddenSpaces ? true : undefined })}`,
    }),
    children: ({ driveSpaceId, folderNodeId, cursor, limit, includeSystem, recursive, query, family, families, createdFrom, createdTo, createdByMe, updatedFrom, updatedTo, uploadedBy, orderBy, orderDirection }: DriveChildrenArg): InjectedRequest => ({
      url: `${prefix}/spaces/${idOf(driveSpaceId)}/children${toQueryString({
        folderNodeId, cursor, limit, includeSystem, recursive, query, family, families: familiesParamOf(families), createdFrom, createdTo, createdByMe,
        updatedFrom, updatedTo, uploadedBy, orderBy, orderDirection,
      })}`,
    }),
    search: ({ driveSpaceId, query, cursor, limit, family, families, createdFrom, createdTo, createdByMe, updatedFrom, updatedTo, uploadedBy, orderBy, orderDirection }: DriveSearchArg): InjectedRequest => ({
      url: `${prefix}/spaces/${idOf(driveSpaceId)}/search${toQueryString({
        query, cursor, limit, family, families: familiesParamOf(families), createdFrom, createdTo, createdByMe, updatedFrom, updatedTo, uploadedBy, orderBy, orderDirection,
      })}`,
    }),
    uploaders: ({ driveSpaceId, folderNodeId, recursive, includeSystem }: DriveUploadersArg): InjectedRequest => ({
      url: `${prefix}/spaces/${idOf(driveSpaceId)}/uploaders${toQueryString({ folderNodeId, recursive, includeSystem })}`,
    }),
    familyCounts: ({ driveSpaceId, folderNodeId, includeSystem, recursive, query, createdFrom, createdTo, createdByMe, updatedFrom, updatedTo, uploadedBy }: DriveFamilyCountsArg): InjectedRequest => ({
      url: `${prefix}/spaces/${idOf(driveSpaceId)}/familyCounts${toQueryString({
        folderNodeId, includeSystem, recursive, query, createdFrom, createdTo, createdByMe, updatedFrom, updatedTo, uploadedBy,
      })}`,
    }),
    space: ({ driveSpaceId }: DriveSpaceIdArg): InjectedRequest => ({ url: `${prefix}/spaces/${idOf(driveSpaceId)}` }),
    openSpaceOffer: ({ offerKey }: DriveSpaceOfferOpenArg): InjectedRequest => ({
      url: `${prefix}/spaceOffers/${encodeURIComponent(offerKey)}/open`, method: 'POST', body: {},
    }),
    trashList: ({ driveSpaceId, cursor, limit }: DriveTrashArg): InjectedRequest => ({
      url: `${prefix}/spaces/${idOf(driveSpaceId)}/trash${toQueryString({ cursor, limit })}`,
    }),
    folders: ({ driveSpaceId, includeSystem }: DriveFoldersArg): InjectedRequest => ({
      url: `${prefix}/spaces/${idOf(driveSpaceId)}/folders${toQueryString({ includeSystem })}`,
    }),
    versions: ({ driveNodeId }: DriveNodeIdArg): InjectedRequest => ({ url: `${prefix}/nodes/${idOf(driveNodeId)}/versions` }),
    events: ({ driveNodeId, limit, eventGroup, eventTypes }: DriveEventsArg): InjectedRequest => ({
      url: `${prefix}/nodes/${idOf(driveNodeId)}/events${toQueryString({ limit, eventGroup, eventTypes })}`,
    }),
    resolve: ({ driveSpaceId, path }: DriveLocationResolveArg): InjectedRequest => ({
      url: `${prefix}/spaces/${idOf(driveSpaceId)}/resolve${toQueryString({ path })}`,
    }),
    restoreVersion: ({ driveNodeId, driveFileVersionId }: DriveVersionRestoreArg): InjectedRequest => ({
      url: `${prefix}/nodes/${idOf(driveNodeId)}/versions/${idOf(driveFileVersionId)}/restore`, method: 'POST',
    }),
    metadata: ({ driveNodeId, ...body }: DriveNodeMetadataArg): InjectedRequest => ({ url: `${prefix}/nodes/${idOf(driveNodeId)}/metadata`, method: 'POST', body }),
    bulkMove: ({ driveSpaceId, ...body }: DriveNodesBulkMoveArg): InjectedRequest => ({ url: `${prefix}/spaces/${idOf(driveSpaceId)}/nodes/move`, method: 'POST', body }),
    bulkCopy: ({ driveSpaceId, ...body }: DriveNodesCopyArg): InjectedRequest => ({
      url: `${prefix}/spaces/${idOf(driveSpaceId)}/nodes/copy`, method: 'POST', body: withoutEmptyValues(body),
    }),
    bulkTrash: ({ driveSpaceId, ...body }: DriveNodesBulkArg): InjectedRequest => ({ url: `${prefix}/spaces/${idOf(driveSpaceId)}/nodes/trash`, method: 'POST', body }),
    bulkRestore: ({ driveSpaceId, ...body }: DriveNodesBulkArg): InjectedRequest => ({ url: `${prefix}/spaces/${idOf(driveSpaceId)}/nodes/restore`, method: 'POST', body }),
    bulkPurge: ({ driveSpaceId, ...body }: DriveNodesBulkArg): InjectedRequest => ({ url: `${prefix}/spaces/${idOf(driveSpaceId)}/nodes/purge`, method: 'POST', body }),
    emptyTrash: ({ driveSpaceId }: DriveSpaceIdArg): InjectedRequest => ({ url: `${prefix}/spaces/${idOf(driveSpaceId)}/trash/empty`, method: 'POST' }),
    trashOverview: (arg?: DriveTrashOverviewArg | void): InjectedRequest => ({
      url: `${prefix}/trash${toQueryString(arg ? { driveSpaceId: arg.driveSpaceId ?? undefined, limit: arg.limit, cursor: arg.cursor ?? undefined, limitPerSpace: arg.limitPerSpace } : {})}`,
    }),
    trashVersion: ({ driveNodeId, driveFileVersionId }: DriveVersionRestoreArg): InjectedRequest => ({
      url: `${prefix}/nodes/${idOf(driveNodeId)}/versions/${idOf(driveFileVersionId)}/trash`, method: 'POST',
    }),
    restoreTrashedVersion: ({ driveNodeId, driveFileVersionId }: DriveVersionRestoreArg): InjectedRequest => ({
      url: `${prefix}/nodes/${idOf(driveNodeId)}/versions/${idOf(driveFileVersionId)}/trash/restore`, method: 'POST',
    }),
    purgeVersions: ({ driveSpaceId, ...body }: DriveVersionsPurgeArg): InjectedRequest => ({ url: `${prefix}/spaces/${idOf(driveSpaceId)}/versions/purge`, method: 'POST', body }),
    node: ({ driveNodeId }: DriveNodeIdArg): InjectedRequest => ({ url: `${prefix}/nodes/${idOf(driveNodeId)}` }),
    createFolder: ({ driveSpaceId, ...body }: DriveFolderCreateArg): InjectedRequest => ({
      url: `${prefix}/spaces/${idOf(driveSpaceId)}/folders`, method: 'POST', body,
    }),
    reserveUpload: ({ driveSpaceId, ...body }: DriveUploadReserveArg): InjectedRequest => ({
      url: `${prefix}/spaces/${idOf(driveSpaceId)}/uploads`, method: 'POST', body,
    }),
    checkUploadNames: ({ driveSpaceId, ...body }: DriveUploadNameCheckArg): InjectedRequest => ({
      url: `${prefix}/spaces/${idOf(driveSpaceId)}/uploads/nameCheck`, method: 'POST', body,
    }),
    putUploadContent: ({ driveBlobId, body }: DriveUploadContentArg): InjectedRequest => ({
      url: `${prefix}/uploads/${idOf(driveBlobId)}/content`, method: 'PUT', body,
    }),
    putUploadPart: ({ driveBlobId, partNumber, body }: DriveUploadPartArg): InjectedRequest => ({
      url: `${prefix}/uploads/${idOf(driveBlobId)}/parts/${idOf(partNumber)}`, method: 'PUT', body,
    }),
    uploadState: ({ driveBlobId }: DriveUploadStateArg): InjectedRequest => ({
      url: `${prefix}/uploads/${idOf(driveBlobId)}/parts`, method: 'POST', body: {},
    }),
    completeUpload: ({ driveBlobId, ...body }: DriveUploadCompleteArg): InjectedRequest => ({
      url: `${prefix}/uploads/${idOf(driveBlobId)}/complete`, method: 'POST', body,
    }),
    content: ({ driveNodeId, purpose, versionId }: DriveContentArg): InjectedRequest => ({
      url: `${prefix}/nodes/${idOf(driveNodeId)}/content${toQueryString({ purpose, versionId })}`,
    }),
    rendition: ({ driveNodeId, versionId }: DriveRenditionArg): InjectedRequest => ({
      url: `${prefix}/nodes/${idOf(driveNodeId)}/rendition${toQueryString({ versionId })}`,
    }),
    move: ({ driveNodeId, ...body }: DriveNodeMoveArg): InjectedRequest => ({ url: `${prefix}/nodes/${idOf(driveNodeId)}/move`, method: 'POST', body }),
    trash: ({ driveNodeId }: DriveNodeIdArg): InjectedRequest => ({ url: `${prefix}/nodes/${idOf(driveNodeId)}/trash`, method: 'POST' }),
    restore: ({ driveNodeId }: DriveNodeIdArg): InjectedRequest => ({ url: `${prefix}/nodes/${idOf(driveNodeId)}/restore`, method: 'POST' }),
    cards: (body: DriveFileCardsArg): InjectedRequest => ({ url: `${prefix}/cards`, method: 'POST', body }),
    externalSpaces: (): InjectedRequest => ({ url: `${external}/spaces/list` }),
    externalSpace: ({ driveSpaceId }: DriveSpaceIdArg): InjectedRequest => ({ url: `${external}/spaces/${idOf(driveSpaceId)}` }),
    externalChildren: ({ driveSpaceId, parentItemId, cursor, limit }: DriveExternalChildrenArg): InjectedRequest => ({
      url: `${external}/spaces/${idOf(driveSpaceId)}/children${toQueryString({ parentItemId, cursor, limit })}`,
    }),
    externalFolders: ({ driveSpaceId }: DriveSpaceIdArg): InjectedRequest => ({ url: `${external}/spaces/${idOf(driveSpaceId)}/folders` }),
    crossSpaceSearch: ({ query, continuation, limit, ...filters }: DriveCrossSpaceSearchArg): InjectedRequest => ({
      url: `${prefix}/search${toQueryString({ query, continuation, limit, ...filters })}`,
    }),
    externalSearch: ({ driveSpaceId, query, continuation, limit, ...filters }: DriveExternalSearchArg): InjectedRequest => ({
      url: `${external}/spaces/${idOf(driveSpaceId)}/search${toQueryString({ query, continuation, limit, ...filters })}`,
    }),
    externalItem: ({ driveExternalItemId }: DriveExternalItemIdArg): InjectedRequest => ({ url: `${external}/items/${idOf(driveExternalItemId)}` }),
    externalContent: ({ driveExternalItemId, ...body }: DriveExternalContentArg): InjectedRequest => ({
      url: `${external}/items/${idOf(driveExternalItemId)}/content`, method: 'POST', body: withoutEmptyValues(body),
    }),
    externalRendition: ({ driveExternalItemId }: DriveExternalItemIdArg): InjectedRequest => ({ url: `${external}/items/${idOf(driveExternalItemId)}/rendition` }),
    externalCreateFolder: ({ driveSpaceId, ...body }: DriveExternalFolderCreateArg): InjectedRequest => ({
      url: `${external}/spaces/${idOf(driveSpaceId)}/folders`, method: 'POST', body: withoutEmptyValues(body),
    }),
    externalReserveUpload: ({ driveSpaceId, ...body }: DriveUploadReserveArg): InjectedRequest => ({
      url: `${external}/spaces/${idOf(driveSpaceId)}/uploads`, method: 'POST', body: withoutEmptyValues(body),
    }),
    externalPutUploadContent: ({ driveBlobId, body }: DriveUploadContentArg): InjectedRequest => ({
      url: `${external}/uploads/${idOf(driveBlobId)}/content`, method: 'PUT', body,
    }),
    externalPutUploadPart: ({ driveBlobId, partNumber, body }: DriveUploadPartArg): InjectedRequest => ({
      url: `${external}/uploads/${idOf(driveBlobId)}/parts/${idOf(partNumber)}`, method: 'PUT', body,
    }),
    externalUploadState: ({ driveBlobId }: DriveUploadStateArg): InjectedRequest => ({
      url: `${external}/uploads/${idOf(driveBlobId)}/parts`, method: 'POST', body: {},
    }),
    externalCompleteUpload: ({ driveBlobId, ...body }: DriveExternalUploadCompleteArg): InjectedRequest => ({
      url: `${external}/uploads/${idOf(driveBlobId)}/complete`, method: 'POST', body: withoutEmptyValues(body),
    }),
    externalMove: ({ driveExternalItemId, ...body }: DriveExternalItemMoveArg): InjectedRequest => ({
      url: `${external}/items/${idOf(driveExternalItemId)}/move`, method: 'POST', body: withoutEmptyValues(body),
    }),
    externalTrash: ({ driveExternalItemId }: DriveExternalItemIdArg): InjectedRequest => ({ url: `${external}/items/${idOf(driveExternalItemId)}/trash`, method: 'POST' }),
    externalCopyToDrive: ({ driveExternalItemId, ...body }: DriveExternalCopyToDriveArg): InjectedRequest => ({
      url: `${external}/items/${idOf(driveExternalItemId)}/copyToDrive`, method: 'POST', body: withoutEmptyValues(body),
    }),
    archive: ({ driveSpaceId, ...body }: DriveArchiveCreateArg): InjectedRequest => ({
      url: `${prefix}/spaces/${idOf(driveSpaceId)}/archives`, method: 'POST', body: withoutEmptyValues(body),
    }),
    externalArchive: ({ driveSpaceId, ...body }: DriveExternalArchiveCreateArg): InjectedRequest => ({
      url: `${external}/spaces/${idOf(driveSpaceId)}/archives`, method: 'POST', body: withoutEmptyValues(body),
    }),
    externalBulkMove: ({ driveSpaceId, ...body }: DriveExternalItemsBulkArg): InjectedRequest => ({
      url: `${external}/spaces/${idOf(driveSpaceId)}/items/move`, method: 'POST', body: withoutEmptyValues(body),
    }),
    externalBulkCopy: ({ driveSpaceId, ...body }: DriveExternalItemsCopyArg): InjectedRequest => ({
      url: `${external}/spaces/${idOf(driveSpaceId)}/items/copy`, method: 'POST', body,
    }),
    externalBulkTrash: ({ driveSpaceId, driveExternalItemIds }: DriveExternalItemsBulkArg): InjectedRequest => ({
      url: `${external}/spaces/${idOf(driveSpaceId)}/items/trash`, method: 'POST', body: { driveExternalItemIds },
    }),
  };
};

const SPACES = { type: CLOUD_DRIVE_TAG, id: 'SPACES' } as const;
const NODES = { type: CLOUD_DRIVE_TAG, id: 'NODES' } as const;
/** The lists of connected drives: their own id, so a write in our drive never asks a provider again. */
const EXTERNAL_ITEMS = { type: CLOUD_DRIVE_TAG, id: 'EXTERNAL_ITEMS' } as const;

/**
 * The operations as injected. Every write invalidates `NODES` and `SPACES` (counters); content URLs are never cached.
 * A write in a connected drive invalidates `EXTERNAL_ITEMS` only; a copy into our drive `NODES` and `SPACES`.
 */
export const cloudDriveEndpointDefinitions = (apiPrefix: string, externalApiPrefix?: string) => {
  const requests = buildCloudDriveRequests(apiPrefix, externalApiPrefix);
  return {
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
  } as const satisfies Record<string, InjectedEndpointDefinition<never>>;
};

/**
 * Injects the cloud drive operations into the host's RTK Query api and returns their hooks. Call it once at module
 * scope: `export const cloudDriveApi = createCloudDriveApi({ baseApi: adminApi, apiPrefix: '/api/admin/common/cloudDrive' });`
 */
export const createCloudDriveApi = ({ baseApi, apiPrefix, audience, externalApiPrefix }: CreateCloudDriveApiOptions): CloudDriveApi => {
  const hooks = injectCloudDriveEndpoints(baseApi, apiPrefix, externalApiPrefix);
  if (!audience && externalApiPrefix === undefined) return hooks;
  return { ...hooks, ...(audience ? { audience } : {}), ...(externalApiPrefix === undefined ? {} : { hasExternalDrives: true }) };
};

/**
 * The memo key of an injection: the drive's prefix and the RESOLVED external one, so a caller without
 * `externalApiPrefix` (the cards source) and one naming the default share one injection; two keys on one api would
 * inject the same endpoint names twice (RTK warns per endpoint "without overrideExisting").
 */
const cloudDriveMemoKeyOf = (apiPrefix: string, externalApiPrefix?: string): string =>
  `clouddrive:${trimApiPrefix(apiPrefix)}|${trimApiPrefix(externalApiPrefix ?? defaultExternalApiPrefixOf(apiPrefix))}`;

const injectCloudDriveEndpoints = (baseApi: InjectableBaseApi, apiPrefix: string, externalApiPrefix?: string): CloudDriveApi =>
  injectEndpointsOnce(baseApi, cloudDriveMemoKeyOf(apiPrefix, externalApiPrefix), [CLOUD_DRIVE_TAG], cloudDriveEndpointDefinitions(apiPrefix, externalApiPrefix), hookOf => ({
    useDriveSpacesQuery: hookOf('adminUiDriveSpaces') as CloudDriveApi['useDriveSpacesQuery'],
    useDriveChildrenQuery: hookOf('adminUiDriveChildren') as CloudDriveApi['useDriveChildrenQuery'],
    useDriveSearchQuery: hookOf('adminUiDriveSearch') as CloudDriveApi['useDriveSearchQuery'],
    useDriveUploadersQuery: hookOf('adminUiDriveUploaders') as CloudDriveApi['useDriveUploadersQuery'],
    useDriveFamilyCountsQuery: hookOf('adminUiDriveFamilyCounts') as CloudDriveApi['useDriveFamilyCountsQuery'],
    useDriveNodeQuery: hookOf('adminUiDriveNode') as CloudDriveApi['useDriveNodeQuery'],
    useDriveFileCardsQuery: hookOf('adminUiDriveFileCards') as CloudDriveApi['useDriveFileCardsQuery'],
    useCreateDriveFolderMutation: hookOf('adminUiDriveFolderCreate') as CloudDriveApi['useCreateDriveFolderMutation'],
    useReserveDriveUploadMutation: hookOf('adminUiDriveUploadReserve') as CloudDriveApi['useReserveDriveUploadMutation'],
    useCheckDriveUploadNamesMutation: hookOf('adminUiDriveUploadNameCheck') as CloudDriveApi['useCheckDriveUploadNamesMutation'],
    usePutDriveUploadContentMutation: hookOf('adminUiDriveUploadContent') as CloudDriveApi['usePutDriveUploadContentMutation'],
    usePutDriveUploadPartMutation: hookOf('adminUiDriveUploadPart') as CloudDriveApi['usePutDriveUploadPartMutation'],
    useDriveUploadStateMutation: hookOf('adminUiDriveUploadState') as CloudDriveApi['useDriveUploadStateMutation'],
    useCompleteDriveUploadMutation: hookOf('adminUiDriveUploadComplete') as CloudDriveApi['useCompleteDriveUploadMutation'],
    useDriveContentMutation: hookOf('adminUiDriveContent') as CloudDriveApi['useDriveContentMutation'],
    useDriveRenditionMutation: hookOf('adminUiDriveRendition') as CloudDriveApi['useDriveRenditionMutation'],
    useMoveDriveNodeMutation: hookOf('adminUiDriveNodeMove') as CloudDriveApi['useMoveDriveNodeMutation'],
    useTrashDriveNodeMutation: hookOf('adminUiDriveNodeTrash') as CloudDriveApi['useTrashDriveNodeMutation'],
    useRestoreDriveNodeMutation: hookOf('adminUiDriveNodeRestore') as CloudDriveApi['useRestoreDriveNodeMutation'],
    useDriveSpaceQuery: hookOf('adminUiDriveSpace') as CloudDriveApi['useDriveSpaceQuery'],
    useOpenDriveSpaceOfferMutation: hookOf('adminUiDriveSpaceOfferOpen') as NonNullable<CloudDriveApi['useOpenDriveSpaceOfferMutation']>,
    useDriveTrashQuery: hookOf('adminUiDriveTrash') as CloudDriveApi['useDriveTrashQuery'],
    useDriveFoldersQuery: hookOf('adminUiDriveFolders') as CloudDriveApi['useDriveFoldersQuery'],
    useDriveVersionsQuery: hookOf('adminUiDriveVersions') as CloudDriveApi['useDriveVersionsQuery'],
    useDriveEventsQuery: hookOf('adminUiDriveEvents') as CloudDriveApi['useDriveEventsQuery'],
    useRestoreDriveVersionMutation: hookOf('adminUiDriveVersionRestore') as CloudDriveApi['useRestoreDriveVersionMutation'],
    useUpdateDriveNodeMetadataMutation: hookOf('adminUiDriveNodeMetadata') as CloudDriveApi['useUpdateDriveNodeMetadataMutation'],
    useMoveDriveNodesMutation: hookOf('adminUiDriveNodesMove') as CloudDriveApi['useMoveDriveNodesMutation'],
    useCopyDriveNodesMutation: hookOf('adminUiDriveNodesCopy') as CloudDriveApi['useCopyDriveNodesMutation'],
    useTrashDriveNodesMutation: hookOf('adminUiDriveNodesTrash') as CloudDriveApi['useTrashDriveNodesMutation'],
    useRestoreDriveNodesMutation: hookOf('adminUiDriveNodesRestore') as CloudDriveApi['useRestoreDriveNodesMutation'],
    usePurgeDriveNodesMutation: hookOf('adminUiDriveNodesPurge') as CloudDriveApi['usePurgeDriveNodesMutation'],
    useEmptyDriveTrashMutation: hookOf('adminUiDriveTrashEmpty') as CloudDriveApi['useEmptyDriveTrashMutation'],
    useDriveTrashOverviewQuery: hookOf('adminUiDriveTrashOverview') as CloudDriveApi['useDriveTrashOverviewQuery'],
    useTrashDriveVersionMutation: hookOf('adminUiDriveVersionTrash') as CloudDriveApi['useTrashDriveVersionMutation'],
    useRestoreTrashedDriveVersionMutation: hookOf('adminUiDriveVersionTrashRestore') as CloudDriveApi['useRestoreTrashedDriveVersionMutation'],
    usePurgeDriveVersionsMutation: hookOf('adminUiDriveVersionsPurge') as CloudDriveApi['usePurgeDriveVersionsMutation'],
    useResolveDriveLocationMutation: hookOf('adminUiDriveResolve') as CloudDriveApi['useResolveDriveLocationMutation'],
    useExternalDriveSpacesQuery: hookOf('adminUiDriveExternalSpaces') as CloudDriveApi['useExternalDriveSpacesQuery'],
    useExternalDriveSpaceQuery: hookOf('adminUiDriveExternalSpace') as CloudDriveApi['useExternalDriveSpaceQuery'],
    useExternalDriveChildrenQuery: hookOf('adminUiDriveExternalChildren') as CloudDriveApi['useExternalDriveChildrenQuery'],
    useExternalDriveFoldersQuery: hookOf('adminUiDriveExternalFolders') as CloudDriveApi['useExternalDriveFoldersQuery'],
    useExternalDriveSearchQuery: hookOf('adminUiDriveExternalSearch') as CloudDriveApi['useExternalDriveSearchQuery'],
    useFetchDriveCrossSpaceSearchMutation: hookOf('adminUiDriveCrossSpaceSearchFetch') as NonNullable<CloudDriveApi['useFetchDriveCrossSpaceSearchMutation']>,
    useFetchExternalDriveSearchMutation: hookOf('adminUiDriveExternalSearchFetch') as NonNullable<CloudDriveApi['useFetchExternalDriveSearchMutation']>,
    useExternalDriveItemQuery: hookOf('adminUiDriveExternalItem') as CloudDriveApi['useExternalDriveItemQuery'],
    useExternalDriveContentMutation: hookOf('adminUiDriveExternalContent') as CloudDriveApi['useExternalDriveContentMutation'],
    useExternalDriveRenditionMutation: hookOf('adminUiDriveExternalRendition') as CloudDriveApi['useExternalDriveRenditionMutation'],
    useCreateExternalDriveFolderMutation: hookOf('adminUiDriveExternalFolderCreate') as CloudDriveApi['useCreateExternalDriveFolderMutation'],
    useReserveExternalDriveUploadMutation: hookOf('adminUiDriveExternalUploadReserve') as CloudDriveApi['useReserveExternalDriveUploadMutation'],
    usePutExternalDriveUploadContentMutation: hookOf('adminUiDriveExternalUploadContent') as CloudDriveApi['usePutExternalDriveUploadContentMutation'],
    usePutExternalDriveUploadPartMutation: hookOf('adminUiDriveExternalUploadPart') as CloudDriveApi['usePutExternalDriveUploadPartMutation'],
    useExternalDriveUploadStateMutation: hookOf('adminUiDriveExternalUploadState') as CloudDriveApi['useExternalDriveUploadStateMutation'],
    useCompleteExternalDriveUploadMutation: hookOf('adminUiDriveExternalUploadComplete') as CloudDriveApi['useCompleteExternalDriveUploadMutation'],
    useMoveExternalDriveItemMutation: hookOf('adminUiDriveExternalItemMove') as CloudDriveApi['useMoveExternalDriveItemMutation'],
    useTrashExternalDriveItemMutation: hookOf('adminUiDriveExternalItemTrash') as CloudDriveApi['useTrashExternalDriveItemMutation'],
    useCopyExternalDriveItemToDriveMutation: hookOf('adminUiDriveExternalCopyToDrive') as CloudDriveApi['useCopyExternalDriveItemToDriveMutation'],
    useCreateDriveArchiveMutation: hookOf('adminUiDriveArchive') as CloudDriveApi['useCreateDriveArchiveMutation'],
    useCreateExternalDriveArchiveMutation: hookOf('adminUiDriveExternalArchive') as CloudDriveApi['useCreateExternalDriveArchiveMutation'],
    useMoveExternalDriveItemsMutation: hookOf('adminUiDriveExternalItemsMove') as CloudDriveApi['useMoveExternalDriveItemsMutation'],
    useCopyExternalDriveItemsMutation: hookOf('adminUiDriveExternalItemsCopy') as CloudDriveApi['useCopyExternalDriveItemsMutation'],
    useTrashExternalDriveItemsMutation: hookOf('adminUiDriveExternalItemsTrash') as CloudDriveApi['useTrashExternalDriveItemsMutation'],
  }));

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
