// The request of every cloud drive operation, as plain data (path with query string, method, body), and nothing else:
// no React, no RTK, no `@mgamadeus/ddd-admin-ui`. `createCloudDriveApi` injects these builders into the host's RTK Query
// api; the UI-free entry `./pure` hands them out to a host that sends the requests itself (a worker, server code, a
// test, its own client).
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
  DriveExternalCopyFromDriveArg,
  DriveExternalUploadCompleteArg,
  DriveCrossSpaceSearchArg,
  DriveCrossSpaceSearchResponse,
} from './types.ts';

/**
 * A request as the host's base query receives it: the path with its query string, the method, the JSON (or byte) body.
 * The shape of `InjectedRequest` of `@mgamadeus/ddd-admin-ui/logic/pure`, declared here so this file loads without it.
 */
export interface CloudDriveRequest {
  url: string;
  method?: 'GET' | 'POST' | 'PATCH' | 'PUT' | 'DELETE';
  body?: unknown;
}

/** The prefix without trailing slashes (`/api/drive/` → `/api/drive`); the rule of admin-ui's `trimApiPrefix`. */
export const trimDriveApiPrefix = (apiPrefix: string): string => apiPrefix.replace(/\/+$/, '');

/** A query string of the defined, non-empty parameters in their order, or `''`; the rule of admin-ui's `toQueryString`. */
const driveQueryStringOf = (parameters: Readonly<Record<string, string | number | boolean | null | undefined>>): string => {
  const parts: string[] = [];
  for (const [name, value] of Object.entries(parameters)) {
    if (value === undefined || value === null || value === '') continue;
    parts.push(`${encodeURIComponent(name)}=${encodeURIComponent(String(value))}`);
  }
  return parts.length > 0 ? `?${parts.join('&')}` : '';
};

const idOf = (id: number): string => encodeURIComponent(String(id));

/** A JSON body without its `null` and `undefined` values (the external routes read an absent field as "not given"). */
const withoutEmptyValues = <TBody extends object>(body: TBody): Partial<TBody> =>
  Object.fromEntries(Object.entries(body).filter(([, value]) => value !== null && value !== undefined)) as Partial<TBody>;

/** `PDF,IMAGE` (the `families` parameter); none = absent. */
/** A list parameter as the comma list the drive takes (`families`, `origin`); absent when empty. */
const familiesParamOf = (families: readonly string[] | undefined): string | undefined => (families && families.length > 0 ? families.join(',') : undefined);

/** Where the external drive routes are mounted when the host names no prefix. */
export const defaultExternalApiPrefixOf = (apiPrefix: string): string => `${trimDriveApiPrefix(apiPrefix)}/external`;

/** The request of every operation, on `apiPrefix` (the external drive routes on `externalApiPrefix`). Pure: no RTK runtime. */
export const buildCloudDriveRequests = (apiPrefix: string, externalApiPrefix?: string) => {
  const prefix = trimDriveApiPrefix(apiPrefix);
  const external = trimDriveApiPrefix(externalApiPrefix ?? defaultExternalApiPrefixOf(apiPrefix));
  return {
    spaces: (arg?: DriveSpacesArg | void): CloudDriveRequest => ({
      url: `${prefix}/spaces/list${driveQueryStringOf({ includeHiddenSpaces: arg && arg.includeHiddenSpaces ? true : undefined })}`,
    }),
    children: ({ driveSpaceId, folderNodeId, cursor, limit, includeSystem, recursive, query, family, families, createdFrom, createdTo, createdByMe, updatedFrom, updatedTo, uploadedBy, origins, orderBy, orderDirection }: DriveChildrenArg): CloudDriveRequest => ({
      url: `${prefix}/spaces/${idOf(driveSpaceId)}/children${driveQueryStringOf({
        // always sent: the service shows system nodes to a manager when it is absent
        folderNodeId, cursor, limit, includeSystem: includeSystem ?? false, recursive, query, family, families: familiesParamOf(families), createdFrom, createdTo, createdByMe,
        updatedFrom, updatedTo, uploadedBy, origin: familiesParamOf(origins), orderBy, orderDirection,
      })}`,
    }),
    search: ({ driveSpaceId, query, cursor, limit, includeSystem, family, families, createdFrom, createdTo, createdByMe, updatedFrom, updatedTo, uploadedBy, origins, orderBy, orderDirection, inContent, inFolderId, includeBelowCut, ...understanding }: DriveSearchArg): CloudDriveRequest => ({
      url: `${prefix}/spaces/${idOf(driveSpaceId)}/search${driveQueryStringOf({
        // always sent: the service shows system nodes to a manager when it is absent
        query, cursor, limit, includeSystem: includeSystem ?? false, family, families: familiesParamOf(families), createdFrom, createdTo, createdByMe, updatedFrom, updatedTo, uploadedBy, origin: familiesParamOf(origins), orderBy, orderDirection,
        inContent, inFolderId, includeBelowCut, ...understanding,
      })}`,
    }),
    uploaders: ({ driveSpaceId, folderNodeId, recursive, includeSystem }: DriveUploadersArg): CloudDriveRequest => ({
      url: `${prefix}/spaces/${idOf(driveSpaceId)}/uploaders${driveQueryStringOf({ folderNodeId, recursive, includeSystem: includeSystem ?? false })}`,
    }),
    familyCounts: ({ driveSpaceId, folderNodeId, includeSystem, recursive, query, createdFrom, createdTo, createdByMe, updatedFrom, updatedTo, uploadedBy }: DriveFamilyCountsArg): CloudDriveRequest => ({
      url: `${prefix}/spaces/${idOf(driveSpaceId)}/familyCounts${driveQueryStringOf({
        folderNodeId, includeSystem: includeSystem ?? false, recursive, query, createdFrom, createdTo, createdByMe, updatedFrom, updatedTo, uploadedBy,
      })}`,
    }),
    space: ({ driveSpaceId }: DriveSpaceIdArg): CloudDriveRequest => ({ url: `${prefix}/spaces/${idOf(driveSpaceId)}` }),
    openSpaceOffer: ({ offerKey }: DriveSpaceOfferOpenArg): CloudDriveRequest => ({
      url: `${prefix}/spaceOffers/${encodeURIComponent(offerKey)}/open`, method: 'POST', body: {},
    }),
    trashList: ({ driveSpaceId, cursor, limit }: DriveTrashArg): CloudDriveRequest => ({
      url: `${prefix}/spaces/${idOf(driveSpaceId)}/trash${driveQueryStringOf({ cursor, limit })}`,
    }),
    folders: ({ driveSpaceId, includeSystem }: DriveFoldersArg): CloudDriveRequest => ({
      url: `${prefix}/spaces/${idOf(driveSpaceId)}/folders${driveQueryStringOf({ includeSystem: includeSystem ?? false })}`,
    }),
    versions: ({ driveNodeId }: DriveNodeIdArg): CloudDriveRequest => ({ url: `${prefix}/nodes/${idOf(driveNodeId)}/versions` }),
    events: ({ driveNodeId, limit, eventGroup, eventTypes }: DriveEventsArg): CloudDriveRequest => ({
      url: `${prefix}/nodes/${idOf(driveNodeId)}/events${driveQueryStringOf({ limit, eventGroup, eventTypes })}`,
    }),
    resolve: ({ driveSpaceId, path }: DriveLocationResolveArg): CloudDriveRequest => ({
      url: `${prefix}/spaces/${idOf(driveSpaceId)}/resolve${driveQueryStringOf({ path })}`,
    }),
    restoreVersion: ({ driveNodeId, driveFileVersionId }: DriveVersionRestoreArg): CloudDriveRequest => ({
      url: `${prefix}/nodes/${idOf(driveNodeId)}/versions/${idOf(driveFileVersionId)}/restore`, method: 'POST',
    }),
    metadata: ({ driveNodeId, ...body }: DriveNodeMetadataArg): CloudDriveRequest => ({ url: `${prefix}/nodes/${idOf(driveNodeId)}/metadata`, method: 'POST', body }),
    bulkMove: ({ driveSpaceId, ...body }: DriveNodesBulkMoveArg): CloudDriveRequest => ({ url: `${prefix}/spaces/${idOf(driveSpaceId)}/nodes/move`, method: 'POST', body }),
    bulkCopy: ({ driveSpaceId, ...body }: DriveNodesCopyArg): CloudDriveRequest => ({
      url: `${prefix}/spaces/${idOf(driveSpaceId)}/nodes/copy`, method: 'POST', body: withoutEmptyValues(body),
    }),
    bulkTrash: ({ driveSpaceId, ...body }: DriveNodesBulkArg): CloudDriveRequest => ({ url: `${prefix}/spaces/${idOf(driveSpaceId)}/nodes/trash`, method: 'POST', body }),
    bulkRestore: ({ driveSpaceId, ...body }: DriveNodesBulkArg): CloudDriveRequest => ({ url: `${prefix}/spaces/${idOf(driveSpaceId)}/nodes/restore`, method: 'POST', body }),
    bulkPurge: ({ driveSpaceId, ...body }: DriveNodesBulkArg): CloudDriveRequest => ({ url: `${prefix}/spaces/${idOf(driveSpaceId)}/nodes/purge`, method: 'POST', body }),
    emptyTrash: ({ driveSpaceId }: DriveSpaceIdArg): CloudDriveRequest => ({ url: `${prefix}/spaces/${idOf(driveSpaceId)}/trash/empty`, method: 'POST' }),
    trashOverview: (arg?: DriveTrashOverviewArg | void): CloudDriveRequest => ({
      url: `${prefix}/trash${driveQueryStringOf(arg ? { driveSpaceId: arg.driveSpaceId ?? undefined, limit: arg.limit, cursor: arg.cursor ?? undefined, limitPerSpace: arg.limitPerSpace } : {})}`,
    }),
    trashVersion: ({ driveNodeId, driveFileVersionId }: DriveVersionRestoreArg): CloudDriveRequest => ({
      url: `${prefix}/nodes/${idOf(driveNodeId)}/versions/${idOf(driveFileVersionId)}/trash`, method: 'POST',
    }),
    restoreTrashedVersion: ({ driveNodeId, driveFileVersionId }: DriveVersionRestoreArg): CloudDriveRequest => ({
      url: `${prefix}/nodes/${idOf(driveNodeId)}/versions/${idOf(driveFileVersionId)}/trash/restore`, method: 'POST',
    }),
    purgeVersions: ({ driveSpaceId, ...body }: DriveVersionsPurgeArg): CloudDriveRequest => ({ url: `${prefix}/spaces/${idOf(driveSpaceId)}/versions/purge`, method: 'POST', body }),
    node: ({ driveNodeId }: DriveNodeIdArg): CloudDriveRequest => ({ url: `${prefix}/nodes/${idOf(driveNodeId)}` }),
    createFolder: ({ driveSpaceId, ...body }: DriveFolderCreateArg): CloudDriveRequest => ({
      url: `${prefix}/spaces/${idOf(driveSpaceId)}/folders`, method: 'POST', body,
    }),
    reserveUpload: ({ driveSpaceId, ...body }: DriveUploadReserveArg): CloudDriveRequest => ({
      url: `${prefix}/spaces/${idOf(driveSpaceId)}/uploads`, method: 'POST', body,
    }),
    checkUploadNames: ({ driveSpaceId, ...body }: DriveUploadNameCheckArg): CloudDriveRequest => ({
      url: `${prefix}/spaces/${idOf(driveSpaceId)}/uploads/nameCheck`, method: 'POST', body,
    }),
    putUploadContent: ({ driveBlobId, body }: DriveUploadContentArg): CloudDriveRequest => ({
      url: `${prefix}/uploads/${idOf(driveBlobId)}/content`, method: 'PUT', body,
    }),
    putUploadPart: ({ driveBlobId, partNumber, body }: DriveUploadPartArg): CloudDriveRequest => ({
      url: `${prefix}/uploads/${idOf(driveBlobId)}/parts/${idOf(partNumber)}`, method: 'PUT', body,
    }),
    uploadState: ({ driveBlobId }: DriveUploadStateArg): CloudDriveRequest => ({
      url: `${prefix}/uploads/${idOf(driveBlobId)}/parts`, method: 'POST', body: {},
    }),
    completeUpload: ({ driveBlobId, ...body }: DriveUploadCompleteArg): CloudDriveRequest => ({
      url: `${prefix}/uploads/${idOf(driveBlobId)}/complete`, method: 'POST', body,
    }),
    content: ({ driveNodeId, purpose, versionId }: DriveContentArg): CloudDriveRequest => ({
      url: `${prefix}/nodes/${idOf(driveNodeId)}/content${driveQueryStringOf({ purpose, versionId })}`,
    }),
    rendition: ({ driveNodeId, versionId }: DriveRenditionArg): CloudDriveRequest => ({
      url: `${prefix}/nodes/${idOf(driveNodeId)}/rendition${driveQueryStringOf({ versionId })}`,
    }),
    move: ({ driveNodeId, ...body }: DriveNodeMoveArg): CloudDriveRequest => ({ url: `${prefix}/nodes/${idOf(driveNodeId)}/move`, method: 'POST', body }),
    trash: ({ driveNodeId }: DriveNodeIdArg): CloudDriveRequest => ({ url: `${prefix}/nodes/${idOf(driveNodeId)}/trash`, method: 'POST' }),
    restore: ({ driveNodeId }: DriveNodeIdArg): CloudDriveRequest => ({ url: `${prefix}/nodes/${idOf(driveNodeId)}/restore`, method: 'POST' }),
    cards: (body: DriveFileCardsArg): CloudDriveRequest => ({ url: `${prefix}/cards`, method: 'POST', body }),
    externalSpaces: (): CloudDriveRequest => ({ url: `${external}/spaces/list` }),
    externalSpace: ({ driveSpaceId }: DriveSpaceIdArg): CloudDriveRequest => ({ url: `${external}/spaces/${idOf(driveSpaceId)}` }),
    externalChildren: ({ driveSpaceId, parentItemId, cursor, limit }: DriveExternalChildrenArg): CloudDriveRequest => ({
      url: `${external}/spaces/${idOf(driveSpaceId)}/children${driveQueryStringOf({ parentItemId, cursor, limit })}`,
    }),
    externalFolders: ({ driveSpaceId }: DriveSpaceIdArg): CloudDriveRequest => ({ url: `${external}/spaces/${idOf(driveSpaceId)}/folders` }),
    // includeSystem always sent (absent = false): the service shows system nodes to a manager when it is absent
    crossSpaceSearch: ({ query, continuation, limit, includeSystem, families, ...filters }: DriveCrossSpaceSearchArg): CloudDriveRequest => ({
      url: `${prefix}/search${driveQueryStringOf({ query, continuation, limit, families: familiesParamOf(families), ...filters, includeSystem: includeSystem ?? false })}`,
    }),
    externalSearch: ({ driveSpaceId, query, continuation, limit, families, ...filters }: DriveExternalSearchArg): CloudDriveRequest => ({
      url: `${external}/spaces/${idOf(driveSpaceId)}/search${driveQueryStringOf({ query, continuation, limit, families: familiesParamOf(families), ...filters })}`,
    }),
    externalItem: ({ driveExternalItemId }: DriveExternalItemIdArg): CloudDriveRequest => ({ url: `${external}/items/${idOf(driveExternalItemId)}` }),
    externalContent: ({ driveExternalItemId, ...body }: DriveExternalContentArg): CloudDriveRequest => ({
      url: `${external}/items/${idOf(driveExternalItemId)}/content`, method: 'POST', body: withoutEmptyValues(body),
    }),
    externalRendition: ({ driveExternalItemId }: DriveExternalItemIdArg): CloudDriveRequest => ({ url: `${external}/items/${idOf(driveExternalItemId)}/rendition` }),
    externalCreateFolder: ({ driveSpaceId, ...body }: DriveExternalFolderCreateArg): CloudDriveRequest => ({
      url: `${external}/spaces/${idOf(driveSpaceId)}/folders`, method: 'POST', body: withoutEmptyValues(body),
    }),
    externalReserveUpload: ({ driveSpaceId, ...body }: DriveUploadReserveArg): CloudDriveRequest => ({
      url: `${external}/spaces/${idOf(driveSpaceId)}/uploads`, method: 'POST', body: withoutEmptyValues(body),
    }),
    externalPutUploadContent: ({ driveBlobId, body }: DriveUploadContentArg): CloudDriveRequest => ({
      url: `${external}/uploads/${idOf(driveBlobId)}/content`, method: 'PUT', body,
    }),
    externalPutUploadPart: ({ driveBlobId, partNumber, body }: DriveUploadPartArg): CloudDriveRequest => ({
      url: `${external}/uploads/${idOf(driveBlobId)}/parts/${idOf(partNumber)}`, method: 'PUT', body,
    }),
    externalUploadState: ({ driveBlobId }: DriveUploadStateArg): CloudDriveRequest => ({
      url: `${external}/uploads/${idOf(driveBlobId)}/parts`, method: 'POST', body: {},
    }),
    externalCompleteUpload: ({ driveBlobId, ...body }: DriveExternalUploadCompleteArg): CloudDriveRequest => ({
      url: `${external}/uploads/${idOf(driveBlobId)}/complete`, method: 'POST', body: withoutEmptyValues(body),
    }),
    externalMove: ({ driveExternalItemId, ...body }: DriveExternalItemMoveArg): CloudDriveRequest => ({
      url: `${external}/items/${idOf(driveExternalItemId)}/move`, method: 'POST', body: withoutEmptyValues(body),
    }),
    externalTrash: ({ driveExternalItemId }: DriveExternalItemIdArg): CloudDriveRequest => ({ url: `${external}/items/${idOf(driveExternalItemId)}/trash`, method: 'POST' }),
    externalCopyToDrive: ({ driveExternalItemId, ...body }: DriveExternalCopyToDriveArg): CloudDriveRequest => ({
      url: `${external}/items/${idOf(driveExternalItemId)}/copyToDrive`, method: 'POST', body: withoutEmptyValues(body),
    }),
    archive: ({ driveSpaceId, ...body }: DriveArchiveCreateArg): CloudDriveRequest => ({
      url: `${prefix}/spaces/${idOf(driveSpaceId)}/archives`, method: 'POST', body: withoutEmptyValues(body),
    }),
    externalArchive: ({ driveSpaceId, ...body }: DriveExternalArchiveCreateArg): CloudDriveRequest => ({
      url: `${external}/spaces/${idOf(driveSpaceId)}/archives`, method: 'POST', body: withoutEmptyValues(body),
    }),
    externalBulkMove: ({ driveSpaceId, ...body }: DriveExternalItemsBulkArg): CloudDriveRequest => ({
      url: `${external}/spaces/${idOf(driveSpaceId)}/items/move`, method: 'POST', body: withoutEmptyValues(body),
    }),
    externalBulkCopy: ({ driveSpaceId, ...body }: DriveExternalItemsCopyArg): CloudDriveRequest => ({
      url: `${external}/spaces/${idOf(driveSpaceId)}/items/copy`, method: 'POST', body,
    }),
    externalCopyFromDrive: ({ driveSpaceId, ...body }: DriveExternalCopyFromDriveArg): CloudDriveRequest => ({
      url: `${external}/spaces/${idOf(driveSpaceId)}/items/copyFromDrive`, method: 'POST', body,
    }),
    externalBulkTrash: ({ driveSpaceId, driveExternalItemIds }: DriveExternalItemsBulkArg): CloudDriveRequest => ({
      url: `${external}/spaces/${idOf(driveSpaceId)}/items/trash`, method: 'POST', body: { driveExternalItemIds },
    }),
  };
};

/** The request builders of every operation, by operation (`buildCloudDriveRequests`). */
export type CloudDriveRequests = ReturnType<typeof buildCloudDriveRequests>;
