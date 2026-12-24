// Payloads of the cloud drive endpoints (`CloudDriveControllerTrait` of mgamadeus/ddd-clouddrive).

export type DriveNodeType = 'FOLDER' | 'FILE' | 'LINK';
export type DriveSpaceAudience = 'INTERNAL' | 'SHARED';
/**
 * What a content URL is for (ddd-clouddrive ≥ rc.11 records `INLINE` as "viewed" and `DOWNLOAD` as "downloaded";
 * `THUMBNAIL` is never recorded).
 */
export type DriveContentPurpose = 'DOWNLOAD' | 'INLINE' | 'THUMBNAIL';

/** The state of a PDF the server renders of a document (ddd-clouddrive ≥ 0.3.5). */
export type DriveRenditionState = 'READY' | 'PENDING' | 'FAILED';

/** Who the drive answers as: staff (`internal`, default) or a partner audience (`shared`, ddd-clouddrive ≥ rc.11). */
export type CloudDriveAudience = 'internal' | 'shared';

export interface DriveSpace {
  id: number;
  title?: string | null;
  spaceKind?: string | null;
  audience?: DriveSpaceAudience | null;
  rootNodeId?: number | null;
  usedBytes?: number | null;
  quotaBytes?: number | null;
  fileCount?: number | null;
  folderCount?: number | null;
  /** The space's unique key (`agentSpace:12`, `area:3`, `evalScratch:<key>`; ddd-clouddrive ≥ 0.10.0, replaces `scratchKey`). */
  spaceKey?: string | null;
  /** The owner as a principal key (`account:12`; ddd-clouddrive ≥ 0.10.0, replaces `accountId`). */
  ownerPrincipalKey?: string | null;
  /** The space's change sequence (ddd-clouddrive ≥ 0.10.0). */
  changeSeq?: number | null;
}

export interface DriveNode {
  id: number;
  driveSpaceId: number;
  parentNodeId?: number | null;
  nodeType: DriveNodeType;
  name: string;
  sizeBytes?: number | null;
  contentType?: string | null;
  sha256?: string | null;
  /**
   * The newest version's picture size in pixels, measured by the drive service from the bytes of a raster picture
   * (ddd-clouddrive-server with picture facts); absent for other files and files written before it measured.
   */
  imageWidth?: number | null;
  imageHeight?: number | null;
  /** The AI mark of the newest version's picture (see `DriveNodeListItem.aiImageKind`). */
  aiImageKind?: DriveAIImageKind | null;
  versionNumber?: number | null;
  currentVersionId?: number | null;
  latestVersionId?: number | null;
  tags?: string | null;
  description?: string | null;
  isSystem?: boolean | null;
  isContentUntrusted?: boolean | null;
  childCount?: number | null;
  trashedAt?: string | null;
  /** Who created the node, as a principal key (`account:12`; ddd-clouddrive ≥ 0.10.0, replaces `createdByAccountId`). */
  createdByPrincipalKey?: string | null;
  /** How the file came into being, set by its first write and never changed by later versions (`DriveNodeOrigin`). */
  origin?: DriveNodeOrigin | string | null;
  /** Who trashed the node, as a principal key (ddd-clouddrive ≥ 0.10.0, replaces `trashedByAccountId`). */
  trashedByPrincipalKey?: string | null;
  /** The transfer that holds the node while it is prepared (ddd-clouddrive ≥ 0.10.0); null otherwise. */
  lockedByDriveTransferId?: number | null;
  changeHistory?: { createdTime?: string | null; modifiedTime?: string | null } | null;
}

export interface DriveFileVersion {
  id: number;
  versionNumber: number;
  sizeBytes?: number | null;
  comment?: string | null;
  origin?: string | null;
  /** The author as a principal key (ddd-clouddrive ≥ 0.10.0, replaces `authorAccountId`). */
  authorPrincipalKey?: string | null;
  /** The principal the author acted for (ddd-clouddrive ≥ 0.10.0, replaces `onBehalfOfAccountId`). */
  onBehalfOfPrincipalKey?: string | null;
  changeHistory?: { createdTime?: string | null } | null;
}

/**
 * A reserved upload: the bytes go to the backend — in one request (`PUT …/uploads/{driveBlobId}/content`) or in
 * parts of `partSizeBytes` (`PUT …/uploads/{driveBlobId}/parts/{partNumber}`); a resumed upload skips
 * `uploadedPartNumbers`. No URL of the object store or the drive service, and no upload token, ever reaches the
 * browser: the host streams the bytes on to the drive service (ddd-clouddrive ≥ 0.10.0).
 */
export interface DriveUploadReservation {
  driveBlobId: number;
  sizeBytes: number;
  isMultipart?: boolean;
  partSizeBytes?: number;
  partCount?: number;
  /** Parts the store holds already (a resumed upload sends only the others). */
  uploadedPartNumbers?: number[];
  isContentKnown?: boolean;
}

/** The bytes of an upload (or of one part) arrived. */
export interface DriveUploadBytesResponse {
  driveBlobId: number;
  partNumber?: number | null;
  sizeBytes: number;
}

export interface DriveUploadContentArg {
  driveBlobId: number;
  /** The bytes, typed `application/octet-stream` (the backend streams such a body without reading it into memory). */
  body: Blob;
}

export interface DriveUploadPartArg {
  driveBlobId: number;
  partNumber: number;
  body: Blob;
}

export interface DriveUploadStateArg {
  driveBlobId: number;
}

export interface DriveContentGrant {
  purpose: string;
  url: string;
  expiresAt?: string | null;
  fileName: string;
  sizeBytes?: number | null;
  contentType?: string | null;
  /** The URL serves the inline variant (a preview); false = an attachment (e.g. an SVG without a sanitised copy). */
  isInline?: boolean;
}

export interface DriveFileCard {
  reference: string;
  driveSpaceId: number;
  name: string;
  path: string;
  isFolder: boolean;
  sizeBytes?: number | null;
  contentType?: string | null;
  modifiedAt?: string | null;
  versionNumber?: number | null;
  childCount?: number | null;
  state?: string | null;
  inlineUrl?: string | null;
  downloadUrl?: string | null;
  thumbnailUrl?: string | null;
  /** The 960 px WebP preview of a picture (a tile), when READY; also for HEIC and SVG. */
  tileUrl?: string | null;
  /** The 2048 px WebP preview of a picture (a large view), when READY; also for HEIC and SVG. */
  previewUrl?: string | null;
  /** The previews of a released picture, as on `DriveNodeListItem`. */
  previewState?: DrivePreviewState | null;
  previewKinds?: DrivePreviewKind[];
  previewVersionId?: number | null;
  previewPlaceholder?: string | null;
  previewWidth?: number | null;
  previewHeight?: number | null;
  /**
   * The first lines of a released text, code, CSV or Markdown file as plain text (ddd-clouddrive-server with excerpts):
   * the tile of a file without a picture. Foreign text: render it as text (a `<pre>`), never as markup.
   */
  previewExcerpt?: string | null;
  urlsExpireAt?: string | null;
  /** The file's place in the host's drive screen (`CloudDrive.settings.adminLinkTemplate`; ddd-clouddrive ≥ 0.1.0-rc.14). */
  adminLink?: string | null;
  /** The server renders this document as a PDF for the preview (ddd-clouddrive ≥ 0.3.5). */
  hasPdfRendition?: boolean;
  /** `inlineUrl` serves the sanitised copy of this SVG as `image/svg+xml`, for an `<img>` only (ddd-clouddrive ≥ 0.4.1). */
  hasSanitizedImage?: boolean;
  /** The folder the item sits in (the space's root folder for a top-level item); absent from an older server. */
  parentNodeId?: number | null;
  /** The AI mark of a picture; absent when it carries none or the server is older. */
  aiImageKind?: DriveAIImageKind | null;
  /**
   * A connected drive's file (`external/<id>`, ddd-clouddrive with connected-drive cards): where it lies for people
   * (its space's title). Foreign text: show it as text. Absent for our drive.
   */
  placeLabel?: string | null;
  /** A connected drive's file: the provider's drive (`Google Drive`). Absent for our drive. */
  providerName?: string | null;
  /** A connected drive's file: the provider's own https link (open it in a new tab with `noopener`). Absent for our drive. */
  providerOpenLink?: string | null;
}

export interface DriveSpacesResponse {
  driveSpaces: { elements?: DriveSpace[] };
  /** The spaces with display name, group, quota and the viewer's rights (ddd-clouddrive ≥ 0.1.0-rc.10). */
  items?: { elements?: DriveSpaceListItem[] } | null;
  /**
   * The spaces offered to the viewer that do not exist yet (its own space before anything was stored in it): opening
   * one creates it (`useOpenDriveSpaceOfferMutation`). Listing never creates a space. Absent before ddd-clouddrive's
   * space offers.
   */
  offeredSpaces?: { elements?: DriveSpaceOfferListItem[] } | null;
}

/** An offered space that does not exist yet (`DriveSpaceOfferListItem`): its name, group and place in the list. */
export interface DriveSpaceOfferListItem {
  /** The offer's key (`personal`); the navigator's area key is `offer:<offerKey>`. */
  offerKey: string;
  displayName: string;
  groupLabel?: string | null;
  displayGroup?: string | null;
  /** The entry it is nested under, as `DriveSpaceListItem.parentGroupKey` (`world:<id>`); null = listed on its own. */
  parentGroupKey?: string | null;
  parentLabel?: string | null;
  roleKey?: DriveSpaceRoleKey | null;
  roleLabel?: string | null;
  sortRank?: number | null;
  /** The number of listed spaces (`items`) before it in the server's order. */
  listPosition: number;
}

/** `POST /spaceOffers/{offerKey}/open`: creates the offered space on its first open, answers it as `GET /spaces/{id}`. */
export interface DriveSpaceOfferOpenArg {
  offerKey: string;
}

export interface DriveNodesResponse {
  driveNodes: { elements?: DriveNode[] };
  /** The same nodes as list items (ddd-clouddrive ≥ 0.1.0-rc.10). */
  items?: { elements?: DriveNodeListItem[] } | null;
  nextCursor?: string | null;
  /** The continuation of a search (`GET /spaces/{id}/search`); absent at the end. */
  nextContinuation?: string | null;
  /** Filters of a search that were set but not applied (named under the place's hits). */
  unsupportedFilters?: string[] | null;
  /** The content (`inContent`) was searched: the drive service has its content index for this tenant. */
  isContentSearchAvailable?: boolean | null;
  /** The content was searched by meaning, too (the embedder answered); false: by words only. */
  isMeaningSearchAvailable?: boolean | null;
  /** The quality cut ran: weak hits were left out (drive service ≥ 3.8). */
  isQualityCutApplied?: boolean | null;
  /** How many hits the quality cut left out ("N weaker hits hidden"). */
  belowCutCount?: number | null;
  /** Where the search looked. */
  scope?: DriveSearchScope | null;
  /** Reserved: a spelling suggestion ("did you mean"); null in this release. */
  didYouMean?: string | null;
  /** Reserved: hits per type, space and period; null in this release. */
  facets?: DriveSearchFacets | null;
  /** Reserved: filters recognised in the query's text; null in this release. */
  recognizedFilters?: { elements?: DriveSearchRecognizedFilter[] } | null;
  /** Files in the scope whose content cannot be read yet (pictures without description or caption, scans OCR did not read); null when unknown. */
  unreadableFileCount?: number | null;
  /** The split of `unreadableFileCount` (asked with `unreadable` or `placeCounts`); null when unknown. */
  unreadableFiles?: DriveSearchUnreadableFiles | null;
  /** The query the answer was searched with after an auto-correction (`autoCorrect`); null when the words were searched as typed. */
  correctedQuery?: string | null;
  /** The words as typed found nothing; the answer is the one of `correctedQuery`. */
  originalQueryHadNoHits?: boolean | null;
  /** Hits above the cut per place, without their hits (asked with `placeCounts`). */
  placeCounts?: { elements?: DriveSearchPlaceCount[] } | null;
  /** Only meaning hits, too close together to tell a match from noise: every one lies below the cut. */
  isMeaningUncertain?: boolean | null;
  /** What the service left out to stay fast: `MEANING`, `FURTHER_MATCHES`, `MEANING_SENTENCES`, `PLACE_COUNTS`, `FACETS`. The ranking and the cut always run. */
  skippedStages?: ('MEANING' | 'FURTHER_MATCHES' | 'MEANING_SENTENCES' | 'PLACE_COUNTS' | 'FACETS' | 'CONTENT' | string)[] | null;
  /** The search's stages with their milliseconds (`Server-Timing` form; the service's prefixed `service-`), for admin screens. */
  searchTimings?: string | null;
  /** `MODIFIED`: a search without words (filters only) lists every match, newest change first; null for a ranked search. */
  orderedBy?: 'MODIFIED' | string | null;
  /** The best cosine similarity of the query's meaning among the candidates (0 to 1); null without a meaning search. */
  bestMeaningSimilarity?: number | null;
  /** The fifth best such similarity (the last one when fewer): how far the best stands apart. */
  meaningSimilarityAtRank5?: number | null;
  /** Hits of this page whose meaning vectors are partly owed by a backlog (drive service ≥ 3.15.2). */
  meaningPendingFileCount?: number | null;
  /** Files of the searched places whose index work is still owed, words or meaning (drive service ≥ 3.15.3). */
  contentIndexPendingFileCount?: number | null;
  /** Of them, files whose words are not in the index yet (drive service ≥ 3.15.3). */
  contentWordsPendingFileCount?: number | null;
  /** Why the host did not translate the short query (`FAILED`; `DEADLINE` from older hosts); null when it did, is pending or does not translate. */
  queryTranslationSkippedReason?: 'DEADLINE' | 'FAILED' | string | null;
  /** The query's translation is still owed (made after this answer, or waiting for `translateQuery`): searching once more gets the translated hits. */
  queryTranslationPending?: boolean | null;
  /** The model was not asked: search once more after this many ms with `translateQuery` when the query is unchanged. */
  queryTranslationRestMilliseconds?: number | null;
}

/** Where a search looked (`DriveSearchScope`): a folder with its subfolders, a space, every space, a connected drive. */
export interface DriveSearchScope {
  kind: 'FOLDER' | 'SPACE' | 'ALL_SPACES' | 'CONNECTED_DRIVE' | string;
  driveSpaceId?: number | null;
  folderNodeId?: number | null;
  includesSubfolders?: boolean | null;
  spaceCount?: number | null;
}

/** Hits above the cut in one place of a search (`DriveSearchPlaceCount`); null count = not counted (a connected drive). */
export interface DriveSearchPlaceCount {
  kind: 'FOLDER' | 'SPACE' | 'ALL_SPACES' | 'CONNECTED_DRIVE' | string;
  driveSpaceId?: number | null;
  folderNodeId?: number | null;
  count?: number | null;
  /** `count` is a lower bound (the candidate limit was reached). */
  isAtLeast?: boolean | null;
}

/** The files of a scope the content search cannot read yet, by kind (`DriveSearchUnreadableFiles`). */
export interface DriveSearchUnreadableFiles {
  totalCount: number;
  /** PDFs without a text layer that OCR did not read. */
  scannedPdfCount: number;
  /** Pictures without a description or caption. */
  pictureWithoutDescriptionCount: number;
}

/** Hits per value of one facet (`DriveSearchFacetValue`). */
export interface DriveSearchFacetValue {
  value: string;
  count: number;
}

/** Hits per family, space and period of a search (`DriveSearchFacets`; asked with `facets`). */
export interface DriveSearchFacets {
  families?: { elements?: DriveSearchFacetValue[] } | null;
  /** The fixed periods TODAY, LAST_7_DAYS, LAST_30_DAYS, THIS_YEAR (in the request's `timeZone`). */
  recentPeriods?: { elements?: DriveSearchFacetValue[] } | null;
  spaces?: { elements?: DriveSearchFacetValue[] } | null;
  periods?: { elements?: DriveSearchFacetValue[] } | null;
}

/** A filter recognised in the query's text (`DriveSearchRecognizedFilter`): its parameter, value and words. */
export interface DriveSearchRecognizedFilter {
  filterName: string;
  value: string;
  queryText: string;
  /** TYPE_WORD, WILDCARD, TIME_WORD. */
  recognizedAs?: string | null;
}

/** Reserved: a further matched place of a file (`DriveSearchPassage`). */
export interface DriveSearchPassage {
  passage: string;
  page?: number | null;
  pageKind?: 'PAGE' | 'SLIDE' | 'SHEET' | string | null;
  line?: number | null;
  highlights?: { elements?: DriveTextRange[] } | null;
}

/** A highlight in UTF-16 code units: `text.slice(start, start + length)`. */
export interface DriveTextRange {
  start: number;
  length: number;
}

/** The class of a content search hit, best first (`DriveNodeListItem::RANK_CLASSES`). */
export type DriveSearchRankClass = 'EXACT_NAME' | 'NAME_PREFIX' | 'PHRASE' | 'ALL_WORDS' | 'TRANSLATED_WORDS' | 'DESCRIPTION_WORDS' | 'MEANING' | 'SOME_WORDS';

export interface DriveNodeResponse {
  driveNode: DriveNode;
  path: string;
  /** The folders above the node, the root first and its own folder last (mgamadeus/ddd-clouddrive ≥ 0.1.0-rc.3). */
  ancestors?: { elements?: DriveNode[] } | null;
  driveFileVersions?: { elements?: DriveFileVersion[] } | null;
  /** The node as a list item (ddd-clouddrive ≥ 0.1.0-rc.10). */
  item?: DriveNodeListItem | null;
  /** Where a copy came from (a typed import origin, internal audience only; ddd-clouddrive ≥ 0.7.1). */
  copyOrigin?: DriveFileCopyOrigin | null;
  /**
   * What a vision model saw in the picture: its machine caption (drive service 3.17.0, ddd-clouddrive ≥ 2.22.0); absent
   * or null for a folder, a file that is no picture, a picture without caption. Foreign text: show as plain text only.
   */
  aiDescription?: DriveNodeAiDescription | null;
  isConflict?: boolean | null;
  conflictReason?: string | null;
}

/** A picture's AI description on the node answer (`DriveNodeAiDescription`): model output, shown as plain text only. */
export interface DriveNodeAiDescription {
  /** The description in the tenant's language (at most 1000 characters, cleaned by the service). */
  text: string;
  /** When the host made it (`Y-m-d H:i:s`); null when unknown. */
  generatedAt?: string | null;
  /** The model that wrote it, as the host names it; null when unknown. */
  model?: string | null;
  /** Always true: generated by a model. */
  isAiGenerated?: boolean | null;
  /** The language of `text` (`de`, `en`); null when unknown. */
  languageCode?: string | null;
}

/**
 * Where a file of our spaces was copied from (`DriveFileCopyOrigin`): source and provider always; the connection, its
 * account, the original name, path and link only while the reader still reaches the connection.
 */
export interface DriveFileCopyOrigin {
  /** The file source (`external` = a connected drive). */
  sourceName: string;
  /** The provider of the connected drive (`GOOGLE`, …), a snapshot of the copy. */
  provider?: string | null;
  driveFileVersionId: number;
  versionNumber?: number | null;
  copiedAt?: string | null;
  /** Who copied it, as a principal key (`account:12`; ddd-clouddrive ≥ 0.10.0, replaces `copiedByAccountId`). */
  copiedByPrincipalKey?: string | null;
  isConnectionReachable: boolean;
  agentConnectionId?: number | null;
  connectionName?: string | null;
  accountLabel?: string | null;
  originalName?: string | null;
  originalPath?: string | null;
  webViewLink?: string | null;
}

export interface DriveUploadReservationResponse {
  reservation: DriveUploadReservation;
}

export interface DriveContentGrantResponse {
  grant: DriveContentGrant;
}

/** `GET /nodes/{id}/rendition`: the PDF rendition of a document — its content URL once it is `READY`. */
export interface DriveRenditionResponse {
  state: DriveRenditionState;
  /** Why none could be made (`FAILED`), in plain words. */
  reason?: string | null;
  grant?: DriveContentGrant | null;
  /**
   * `PENDING` of a connected drive's file only: `SCAN_PENDING` while the drive's malware check of its bytes still
   * runs (ddd-clouddrive ≥ 2.22.1; before, that answered 400); `FETCH_PENDING` while the bytes of a large file are
   * still being fetched from the provider after the first answer (ddd-clouddrive ≥ 2.24.0, above the setting
   * `connectedDriveViewing.deferFetchAboveBytes`; the next answers say SCAN_PENDING, the conversion's PENDING or READY).
   * Absent while the server converts the document. Another code may come from a newer server.
   */
  reasonCode?: 'SCAN_PENDING' | 'FETCH_PENDING' | (string & {}) | null;
  /** `PENDING` with a `reasonCode` (`SCAN_PENDING`, `FETCH_PENDING`) only: after how many seconds to ask again. */
  retryAfterSeconds?: number | null;
}

export interface DriveRenditionArg {
  driveNodeId: number;
  versionId?: number | null;
}

export interface DriveFileCardsResponse {
  cards: { elements?: DriveFileCard[] };
}

export interface DriveChildrenArg extends DriveListFilters {
  driveSpaceId: number;
  folderNodeId?: number | null;
  cursor?: string | null;
  limit?: number;
  /** System nodes (`work/`, `.agent/`): true shows them, false or absent hides them (the request always sends the flag, false when absent). */
  includeSystem?: boolean;
}

export interface DriveSearchArg extends Omit<DriveListFilters, 'query' | 'recursive'> {
  driveSpaceId: number;
  query: string;
  cursor?: string | null;
  limit?: number;
  /** Search names, words and meaning (a drive service with its content index); ranked by class, weak hits cut. */
  inContent?: boolean;
  /** Only this folder and every folder below it (a content search's "Here"). */
  inFolderId?: number;
  /** Also the hits below the quality cut, marked `isBelowCut`, after the others. */
  includeBelowCut?: boolean;
  /** System nodes (`work/`, `.agent/`): true shows them, false or absent hides them (the request always sends the flag, false when absent). */
  includeSystem?: boolean;
  /** Recognise type, wildcard and time words in the query (`pdf`, `*.pdf`, `letzte Woche`): they become filters. */
  recognizeFilters?: boolean;
  /** Recognised filters the reader declined (`filterName:value`, comma list): their words search as text. */
  declinedRecognizedFilters?: string;
  /** Search a close spelling instead when the words find nothing literally (`correctedQuery`). */
  autoCorrect?: boolean;
  /** Search the words exactly as typed: no recognition, no spelling, no translation. */
  literalQuery?: boolean;
  /** Count the hits of the other places (folder, space, all spaces) without their hits. */
  placeCounts?: boolean;
  /** Hits per family and fixed period. */
  facets?: boolean;
  /** The reader's IANA time zone (the periods' days and time words). */
  timeZone?: string;
  /** Only files the content search cannot read: SCANNED_PDF, PICTURE_WITHOUT_DESCRIPTION (comma list). */
  unreadable?: string;
  /** Translations of the query (`|`-separated; the admin route fills them from the host's model when it translates). */
  translatedTerms?: string;
  /** The typing rested on the query: the host may ask its model for the translations (read by the host only, never sent to the drive service). */
  translateQuery?: boolean;
}

export interface DriveNodeIdArg {
  driveNodeId: number;
}

export interface DriveFolderCreateArg {
  driveSpaceId: number;
  parentNodeId?: number | null;
  name: string;
}

export interface DriveUploadReserveArg {
  driveSpaceId: number;
  sizeBytes: number;
  contentType?: string | null;
  contentMd5?: string | null;
  sha256?: string | null;
  /** The file's name: the space's type policy checks its extension before any byte is sent. */
  fileName?: string | null;
  /** A reserve with a known key answers the open upload (`uploadedPartNumbers`): the client sends the missing parts only. */
  idempotencyKey?: string | null;
}

/** `POST /spaces/{id}/uploads/nameCheck`: the names of a batch of uploads into one folder (1 to 100). */
export interface DriveUploadNameCheckArg {
  driveSpaceId: number;
  /** The target folder; null = the space's root. */
  folderNodeId?: number | null;
  names: string[];
}

/** What an upload under one name meets in its folder (`DriveUploadNameCheck`), before any byte is sent. */
export interface DriveUploadNameCheck {
  name: string;
  isTaken: boolean;
  /** The name "keep both" gives the upload (the service's free name, `Notes (2).md`); the asked name while it is free. */
  keepBothName: string;
  isFolder?: boolean;
  /** The upload may become the existing file's next version (a file of a space the caller writes, no system file). */
  canAddVersion: boolean;
  versionRefusalReason?: string | null;
  /** The base of the new version's compare and swap (`expectedLatestVersionId` of the completion). */
  existingLatestVersionId?: number | null;
  existingItem?: DriveNodeListItem | null;
}

export interface DriveUploadNameChecksResponse {
  items: { elements?: DriveUploadNameCheck[] };
}

export interface DriveUploadCompleteArg {
  driveBlobId: number;
  folderNodeId?: number | null;
  name: string;
  comment?: string | null;
  expectedLatestVersionId?: number | null;
  replaceExisting?: boolean;
  /**
   * The agent conversation this write happens beside (the file is open in its canvas): the server notes the new
   * version there, so the agent's next turn knows the file changed (ddd-clouddrive ≥ 0.3.5; ignored without ddd-agents).
   */
  agentConversationId?: number | null;
}

export interface DriveContentArg {
  driveNodeId: number;
  purpose?: DriveContentPurpose;
  versionId?: number | null;
}

export interface DriveNodeMoveArg {
  driveNodeId: number;
  targetFolderNodeId?: number | null;
  name?: string | null;
}

export interface DriveFileCardsArg {
  references: string[];
  /**
   * The agent space of the conversation the card was written in (the block's `agentSpaceId`): a connected drive's file
   * is read under the release to that space. Omitted: every space the viewer is a member of.
   */
  agentSpaceId?: number | null;
}

// ─── File manager payloads (mgamadeus/ddd-clouddrive ≥ 0.1.0-rc.10) ────────────────────────────────────────────────

/** The file families of the drive (from the content type and the extension). */
/**
 * How a file came into being (`DriveNode::ORIGIN_*`): a person's upload, an agent run's write (file tools, sandbox
 * commit, a saved browser download), a copy, an import (another file source, a connected drive), a migration.
 */
export type DriveNodeOrigin = 'UPLOAD' | 'AGENT' | 'COPY' | 'IMPORT' | 'MIGRATED';

export type DriveFileFamily = 'PDF' | 'SPREADSHEET' | 'DOCUMENT' | 'PRESENTATION' | 'CODE' | 'TEXT' | 'IMAGE' | 'VECTOR' | 'VIDEO' | 'AUDIO' | 'ARCHIVE' | 'OTHER';

/** The scan state a file shows (of its current version, else of its newest one). */
/** `BLOCKED` (ddd-clouddrive ≥ rc.12): refused by the space's type policy; `INFECTED`: malware. */
export type DriveScanStatus = 'UPLOADING' | 'PENDING' | 'CLEAN' | 'INFECTED' | 'BLOCKED' | 'FAILED' | 'PURGING';

/** How AI took part in a picture (Core's `AIImageKind`); the drive answers only the two marked kinds. */
export type DriveAIImageKind = 'GENERATED' | 'EDITED' | 'NOT_AI';

/** The state of the previews of a released picture (`DriveNodeListItem.previewState`). */
export type DrivePreviewState = 'PENDING' | 'RUNNING' | 'READY' | 'FAILED' | 'NOT_APPLICABLE';

/** A preview of a picture: 320, 960 and 2048 px on the long edge, WebP. */
export type DrivePreviewKind = 'THUMBNAIL' | 'TILE' | 'PREVIEW';

/** One file or folder as the lists draw it (`DriveNodeListItem`); null values are left out of the JSON. */
export interface DriveNodeListItem {
  id: number;
  driveSpaceId: number;
  parentNodeId?: number | null;
  nodeType: DriveNodeType;
  name: string;
  /** Lower case without the dot; `''` for folders. */
  extension?: string;
  family?: DriveFileFamily | null;
  contentType?: string | null;
  sizeBytes?: number | null;
  versionNumber?: number | null;
  childCount?: number | null;
  description?: string | null;
  tags?: string[];
  scanStatus?: DriveScanStatus | null;
  hasPendingVersion?: boolean;
  /** The newest version while it is not the current one (ddd-clouddrive ≥ rc.12): number, check state, reason. */
  latestVersionNumber?: number | null;
  latestVersionScanStatus?: DriveScanStatus | null;
  latestVersionStateReason?: string | null;
  /**
   * Why the newest version is not current, typed (`SCAN_TOO_LARGE`, `TYPE_POLICY`, …), when the service sends it; an
   * older service sends only {@link DriveNodeListItem.latestVersionStateReason}.
   */
  latestVersionStateReasonCode?: string | null;
  /** The size limit of the malware check the newest version was above (`SCAN_TOO_LARGE`), in bytes, when sent. */
  latestVersionScanLimitBytes?: number | null;
  hasWorkingCopyChanges?: boolean;
  /**
   * The AI mark of the file's picture, read by the drive service from its bytes (`GENERATED`: made by a generative
   * model, `EDITED`: a real picture edited with one); absent for other files, pictures without a mark, pictures above
   * 25 MB and files written before the service read marks. A screen shows its AI badge from it.
   */
  aiImageKind?: DriveAIImageKind | null;
  isContentUntrusted?: boolean;
  isSystem?: boolean;
  /**
   * Only for released JPEG, PNG, GIF or WebP; with `previewState` READY the 320 px WebP preview, the same URL for half
   * an hour and cacheable by the browser.
   */
  thumbnailUrl?: string | null;
  /**
   * The previews of a released picture: PENDING / RUNNING (being made), READY, FAILED (the file gives no picture),
   * NOT_APPLICABLE; absent for other files and from an older service.
   */
  previewState?: DrivePreviewState | null;
  /** The READY preview kinds. */
  previewKinds?: DrivePreviewKind[];
  /** The version the previews belong to. */
  previewVersionId?: number | null;
  /** A tiny `data:image/webp;base64,…` picture for the tile while the thumbnail loads (blur it up). */
  previewPlaceholder?: string | null;
  /** Size of the largest READY preview: reserve the tile's aspect before it loads. */
  previewWidth?: number | null;
  previewHeight?: number | null;
  /** The first lines of a released text file as plain text (as on `DriveFileCard`); render it as text, never as markup. */
  previewExcerpt?: string | null;
  /** The 960 px WebP preview (a large tile, a retina grid), when READY; also for HEIC and SVG. */
  tileUrl?: string | null;
  /** The 2048 px WebP preview (a lightbox before the original), when READY. */
  previewUrl?: string | null;
  /** The server renders this document as a PDF for the preview (`GET /nodes/{id}/rendition`; ddd-clouddrive ≥ 0.3.5). */
  hasPdfRendition?: boolean;
  /**
   * The server offers this SVG as a picture from its sanitised copy: an INLINE grant answers it as `image/svg+xml`, or
   * an attachment (`isInline` false) when no copy could be made (ddd-clouddrive ≥ 0.4.1).
   */
  hasSanitizedImage?: boolean;
  /** The creator as a principal key (`account:12`; ddd-clouddrive ≥ 0.10.0, replaces `createdByAccountId`). */
  createdByPrincipalKey?: string | null;
  /** The creator's name, filled by the host. */
  createdByName?: string | null;
  /** The principal the creator acted for (impersonation); null otherwise (ddd-clouddrive ≥ 0.10.0, replaces `createdOnBehalfOfAccountId`). */
  createdOnBehalfOfPrincipalKey?: string | null;
  createdOnBehalfOfName?: string | null;
  createdAt?: string | null;
  updatedAt?: string | null;
  trashedAt?: string | null;
  /** A copy (ddd-clouddrive ≥ 0.7.1): its file source (`external` = a connected drive) and provider; else absent. */
  copySourceName?: string | null;
  copyProvider?: string | null;
  /**
   * A file's origin, set by its first write and never changed by later versions; null for folders, links and the
   * files of a connected drive (ddd-clouddrive ≥ 0.13 with a drive service that sends it).
   */
  origin?: DriveNodeOrigin | string | null;
  /** The origin of the version the file shows (the current one, while none is released the newest); null where `origin` is. */
  currentVersionOrigin?: DriveNodeOrigin | string | null;
  /** Who trashed it, as a principal key (ddd-clouddrive ≥ 0.10.0, replaces `trashedByAccountId`). */
  trashedByPrincipalKey?: string | null;
  trashedByName?: string | null;
  purgeAfter?: string | null;
  /**
   * A content search's hit (`inContent`, a drive service with its content index): the passage of the file's text
   * around the hit (foreign text, show it as plain text); null for a name hit and outside a content search.
   */
  passage?: string | null;
  /** The 1-based page of `passage` in a document with pages (PDF); null otherwise. */
  page?: number | null;
  /** How a content search found the file; null outside a content search. */
  matchedBy?: DriveNodeMatchedBy | string | null;
  /** The hit's class in a content search, best first; the answer is ordered by it. */
  rankClass?: DriveSearchRankClass | string | null;
  /** The score inside the class; comparable within one answer. */
  searchScore?: number | null;
  /** The cosine similarity of the query's meaning to the hit (0 to 1), for every hit meaning found; null otherwise. */
  meaningSimilarity?: number | null;
  /** Some passages of the file still wait for their meaning vectors; null when not known. */
  isMeaningPending?: boolean | null;
  /** The words of the name holding a query word. */
  nameHighlights?: { elements?: DriveTextRange[] } | null;
  /** The words of `passage` holding a query word. */
  passageHighlights?: { elements?: DriveTextRange[] } | null;
  /** What `page` counts: PAGE, SLIDE, SHEET. */
  pageKind?: 'PAGE' | 'SLIDE' | 'SHEET' | string | null;
  /** The 1-based line of `passage` in a text without pages. */
  line?: number | null;
  /** Below the quality cut (only with `includeBelowCut`). */
  isBelowCut?: boolean | null;
  /** The part of a picture's machine caption the query matched (foreign text: show as text). */
  meaningMatchText?: string | null;
  /** The passage's page was read by OCR (may hold reading errors); null: not known (a hit past the passage limit). */
  isReadByOcr?: boolean | null;
  /** Which part a content hit matched: PASSAGE or DESCRIPTION (name, path, description, tags); null for name hits. */
  matchedPart?: 'PASSAGE' | 'DESCRIPTION' | string | null;
  /** Further matched places of the same file (a content search's page). */
  furtherMatches?: { elements?: DriveSearchPassage[] } | null;
  /** Where `meaningMatchText` stands in `passage` (UTF-16 code units). */
  meaningMatchRange?: DriveTextRange | null;
  /** The folders from the space's root down to the hit's folder (a search answer); empty at the root. */
  folderNames?: string[] | null;
  /** The translation of the query that found the file (`matchedBy` TRANSLATION: „auge" ≈ „eye"). */
  translatedTerm?: string | null;
}

/** How a content search found a file (`DriveNodeListItem::MATCHED_BY_*`): its meaning, its words, its name. */
export type DriveNodeMatchedBy = "MEANING" | "WORDS" | "NAME" | "TRANSLATION";

/** What a space holds and allows (`DriveSpaceQuota`). */
export interface DriveSpaceQuota {
  usedBytes: number;
  quotaBytes: number;
  maxFileSizeBytes: number;
  fileCount: number;
  folderCount: number;
  trashRetentionDays: number;
  keptVersionCount: number;
  versionRetentionDays: number;
  /** The quota that applies (ddd-clouddrive ≥ rc.12; equals `quotaBytes`). */
  effectiveQuotaBytes?: number | null;
  /** The usage split (ddd-clouddrive ≥ rc.12; absent before): current versions, older versions, trash, uploads being checked. */
  currentVersionBytes?: number | null;
  olderVersionBytes?: number | null;
  trashedBytes?: number | null;
  pendingBytes?: number | null;
}

/** The role of a space under its parent entry (`DriveSpaceListItem.roleKey`); an unknown role is shown by its label. */
export type DriveSpaceRoleKey = 'INTERNAL' | 'SHARED' | 'CAMPAIGN' | (string & {});

/** `GET /spaces/list`: `includeHiddenSpaces` adds the spaces hidden by default (test spaces; superadmins only). */
export interface DriveSpacesArg {
  includeHiddenSpaces?: boolean;
}

/** One space as the picker and the file manager read it (`DriveSpaceListItem`). */
export interface DriveSpaceListItem {
  id: number;
  title?: string | null;
  /** The name to show (the host may set it, e.g. the owning record's name). */
  displayName: string;
  /** The group the picker files the space under; `null` = no group. */
  groupLabel?: string | null;
  /** The group to show (ddd-clouddrive ≥ rc.12; preferred over `groupLabel`). */
  displayGroup?: string | null;
  spaceKind?: string | null;
  audience?: DriveSpaceAudience | null;
  rootNodeId?: number | null;
  /**
   * The entry the space belongs under inside its group (`world:<id>`: the World of a World's internal or shared space
   * or of a campaign); `null` = directly in the group. ddd-clouddrive ≥ 0.10.3 (host hook); absent before.
   */
  parentGroupKey?: string | null;
  /** The name of the `parentGroupKey` entry (the World's name). */
  parentLabel?: string | null;
  /** The space's role under its parent: INTERNAL, SHARED, CAMPAIGN (a host may send others); `null` = none. */
  roleKey?: DriveSpaceRoleKey | null;
  /** The role's name, translated ("Internal", "Shared with partners", a campaign's name). */
  roleLabel?: string | null;
  /** The order under the parent (0 internal, 1 shared, 2 campaigns); the server lists the spaces already in order. */
  sortRank?: number | null;
  quota: DriveSpaceQuota;
  canWrite: boolean;
  canManage: boolean;
  /**
   * The viewer may empty the space's trash and purge its trashed entries: the manage right, or the write right with
   * the grant `canEmptyTrash` (ddd-clouddrive ≥ 0.13; absent from an older service: read `canManage`).
   */
  canEmptyTrash?: boolean;
  /**
   * The offer that names this space for the viewer (`personal`: its own space): name and group are the offer's, the
   * space stands first in its group. Absent for every other space.
   */
  offerKey?: string | null;
  /**
   * Set only by `driveSpaceItemsWithOffers` (never by the server): an offered space that does not exist yet (`id` 0);
   * its area key is `offer:<offerKey>` and opening it creates it.
   */
  isOffered?: boolean;
}

/** One stored version of a file (`DriveFileVersionListItem`), newest first. */
export interface DriveFileVersionListItem {
  id: number;
  driveNodeId: number;
  versionNumber: number;
  sizeBytes?: number | null;
  contentType?: string | null;
  /** Free text; null when the version carries a system note (ddd-clouddrive ≥ rc.19). */
  comment?: string | null;
  /** RESTORED_FROM_VERSION, TRANSFERRED_FROM_SPACE, COPIED_FROM_PATH (ddd-clouddrive ≥ rc.19). */
  commentCode?: string | null;
  commentParameters?: DriveFileVersionCommentParameters | null;
  origin?: string | null;
  /** The author as a principal key (`account:12`; ddd-clouddrive ≥ 0.10.0, replaces `authorAccountId`). */
  authorPrincipalKey?: string | null;
  /** The author's name, filled by the host. */
  authorName?: string | null;
  /** The principal the author acted for (impersonation); null otherwise (ddd-clouddrive ≥ 0.10.0, replaces `onBehalfOfAccountId`). */
  onBehalfOfPrincipalKey?: string | null;
  onBehalfOfName?: string | null;
  createdAt?: string | null;
  scanStatus?: DriveScanStatus | null;
  /** The scanner's finding or why the scan could not run; absent from a multi-tenant drive service (only the outcome in `scanStatus`). */
  scanDetail?: string | null;
  isCurrent: boolean;
  isLatest: boolean;
  isRestorable: boolean;
  /**
   * May go to the trash on its own (an older version; the right that trashes the file); null from a drive service
   * without the version trash (then no "Delete version" is offered).
   */
  isTrashable?: boolean | null;
  /** Why not: VERSION_IS_CURRENT, VERSION_IS_LATEST, VERSION_IS_PENDING, NO_WRITE_RIGHT, NODE_LOCKED_BY_TRANSFER; null when trashable. */
  trashRefusalCode?: string | null;
}

/** The values of a version's system note (`DriveFileVersionCommentParameters`); staff-only values are null for partners. */
export interface DriveFileVersionCommentParameters {
  versionNumber?: number | null;
  sourceSpaceDisplayName?: string | null;
  sourcePath?: string | null;
}

/** One entry of a node's history (`DriveChangeEventListItem`). */
export interface DriveChangeEventListItem {
  id: number;
  eventType: string;
  occurredAt?: string | null;
  /** Who acted, as a principal key (`account:12`; ddd-clouddrive ≥ 0.10.0, replaces `actorAccountId`). */
  actorPrincipalKey?: string | null;
  /** The actor's name, filled by the host. */
  actorName?: string | null;
  path?: string | null;
  previousPath?: string | null;
  driveFileVersionId?: number | null;
  isFromWorkingCopy?: boolean;
  /** `CHANGE` (a change of the node) or `ACTIVITY` (an access or a host event; ddd-clouddrive ≥ rc.11). */
  eventSource?: string | null;
  /** The principal the actor acted for (ddd-clouddrive ≥ 0.10.0, replaces `onBehalfOfAccountId`). */
  onBehalfOfPrincipalKey?: string | null;
  onBehalfOfName?: string | null;
  /** `INTERNAL` or `SHARED` (who acted). */
  audience?: string | null;
  /** What an access opened (`INLINE`, `DOWNLOAD`). */
  contentVariant?: string | null;
  detail?: string | null;
  /** The reader's public address (an access; sent to staff readers only, ddd-clouddrive ≥ rc.13). */
  clientIp?: string | null;
}

/** `GET /spaces/{id}/resolve?path=` (ddd-clouddrive ≥ rc.14): where a path or `drive/<id>` leads. */
export interface DriveLocationResolveResponse {
  /** The space of the location (another one than asked for a mount path or a reference). */
  driveSpaceId: number;
  item?: DriveNodeListItem | null;
  ancestors?: { elements?: DriveNodeListItem[] } | null;
  /** The location inside its space, without a leading slash (`""` = the root). */
  path: string;
  adminLink?: string | null;
}

/** The 404 body of the resolve route. */
export interface DriveLocationNotFoundBody {
  error?: string;
  driveSpaceId?: number | null;
  path?: string | null;
  deepestFolder?: DriveNodeListItem | null;
  missingSegment?: string | null;
}

export interface DriveLocationResolveArg {
  driveSpaceId: number;
  path: string;
}

/** What a bulk action did (`DriveNodeBulkResult`); counts include subtrees. */
export interface DriveNodeBulkResult {
  processedCount: number;
  fileCount: number;
  folderCount: number;
  /** `true`: an empty-trash call stopped at its batch; call again. */
  hasMore: boolean;
  skipped?: { elements?: DriveNodeBulkSkip[] } | null;
  /** Versions deleted for good by the call (empty trash, version purge; drive service ≥ 0.3.0). */
  versionCount?: number;
}

/**
 * Code of a skipped node of a bulk action (move, trash, restore, purge, empty trash, copy, transfer):
 * NOT_FOUND, TRASHED, NOT_TRASHED, TRASHED_WITH_FOLDER, INTO_ITSELF, NAME_TAKEN, ROOT_FOLDER, LOCKED, HOLDS_LIVE_NODE,
 * NOT_RELEASED, BLOCKED, CONTENT_MISSING, QUOTA_EXCEEDED, TOO_LARGE, TYPE_POLICY, TOO_MANY, INVALID.
 */
export type DriveNodeBulkSkipReasonCode = string;

/** A node a bulk action left as it was (`DriveNodeBulkSkip`). */
export interface DriveNodeBulkSkip {
  driveNodeId: number;
  /** Null from a drive service without codes. */
  reasonCode?: DriveNodeBulkSkipReasonCode | null;
  reason: string;
}

export interface DriveListItemsResponse<TItem> {
  items?: { elements?: TItem[] } | null;
}

export interface DriveSpaceResponse {
  driveSpace: DriveSpace;
  item?: DriveSpaceListItem | null;
}

export interface DriveFoldersResponse {
  items: { elements?: DriveNodeListItem[] };
  isTruncated: boolean;
}

export interface DriveNodeBulkResponse {
  result: DriveNodeBulkResult;
}

/** The orders of a list. */
/** The orders of a list (folders always first; `name` natural, without regard to case and accents; `kind`, `extension`, `status`, `uploader` sort by the key in the direction, then by name A–Z). */
export type DriveListOrder = 'name' | 'created' | 'updated' | 'size' | 'kind' | 'extension' | 'status' | 'uploader';

/** The filters of `children` (and `search`); without any the folder answers as before. */
export interface DriveListFilters {
  /** The whole space instead of one folder (search, filters). */
  recursive?: boolean;
  /** A part of the name. */
  query?: string;
  family?: DriveFileFamily;
  /** Several families at once (OR); the list then holds files only, no folders. */
  families?: readonly DriveFileFamily[];
  /** `Y-m-d`. */
  createdFrom?: string;
  /** `Y-m-d`. */
  createdTo?: string;
  /** Only what the caller created: the drive service compares the creator's principal key with the caller's (ddd-clouddrive ≥ 0.10.0). */
  createdByMe?: boolean;
  /** Changed on or after this day (`Y-m-d`, whole days). */
  updatedFrom?: string;
  /** Changed on or before this day (`Y-m-d`, whole days). */
  updatedTo?: string;
  /** Uploaded by this principal (`account:7`; `DriveUploader.principalKey`). */
  uploadedBy?: string;
  /**
   * Only files of these origins (sent as the comma list `origin`; ddd-clouddrive ≥ 0.13): a recursive list then holds
   * files only, a folder listing keeps its folders; the list carries no `approximateTotalCount`.
   */
  origins?: readonly DriveNodeOrigin[];
  orderBy?: DriveListOrder;
  orderDirection?: 'asc' | 'desc';
}

/**
 * `GET /spaces/{id}/familyCounts`: the same parameters as `children` (folder, `recursive`, `query`, dates, `uploadedBy`
 * …); `family`, `families`, order and paging are ignored (ddd-clouddrive ≥ 0.11).
 */
export type DriveFamilyCountsArg = Omit<DriveChildrenArg, 'family' | 'families' | 'origins' | 'orderBy' | 'orderDirection' | 'cursor' | 'limit'>;

/** How many files of one family the list holds. */
export interface DriveFamilyCount {
  family: DriveFileFamily;
  count: number;
}

/**
 * The numbers of a type filter: the file count of every family (in the families' order, 0 included) of the list under
 * every filter except the families, plus its files and folders.
 */
export interface DriveFamilyCountsResponse {
  items: { elements: DriveFamilyCount[] } | null;
  fileCount: number;
  folderCount: number;
}

/** `GET /spaces/{id}/uploaders`: the whole space, a folder's children, or with `recursive` a folder's subtree. */
export interface DriveUploadersArg {
  driveSpaceId: number;
  folderNodeId?: number | null;
  recursive?: boolean;
  /** System nodes (`work/`, `.agent/`): true shows them, false or absent hides them (the request always sends the flag, false when absent). */
  includeSystem?: boolean;
}

/** One creator: the `principalKey` is the value of `uploadedBy` (null for the shared audience: names only). */
export interface DriveUploader {
  principalKey: string | null;
  /** The name the audience sees; "Deleted account" (or the host's label) for an account whose name no longer resolves. */
  name: string | null;
  /** The account no longer resolves: `name` is the fallback label. */
  isDeletedAccount?: boolean;
  nodeCount: number;
  fileCount: number;
}

/** The creators by name (deleted accounts after the named ones, unnamed last), at most 500. */
export interface DriveUploadersResponse {
  items: { elements: DriveUploader[] } | null;
  isTruncated: boolean;
}

export interface DriveTrashArg {
  driveSpaceId: number;
  cursor?: string | null;
  limit?: number;
}

export interface DriveFoldersArg {
  driveSpaceId: number;
  /** System nodes (`work/`, `.agent/`): true shows them, false or absent hides them (the request always sends the flag, false when absent). */
  includeSystem?: boolean;
}

export interface DriveSpaceIdArg {
  driveSpaceId: number;
}

export interface DriveEventsArg {
  driveNodeId: number;
  limit?: number;
  /** `changes` or `accesses` (ddd-clouddrive ≥ rc.11). */
  eventGroup?: 'changes' | 'accesses';
  /** Comma-separated event types. */
  eventTypes?: string;
}

export interface DriveVersionRestoreArg {
  driveNodeId: number;
  driveFileVersionId: number;
}

export interface DriveNodesBulkArg {
  driveSpaceId: number;
  driveNodeIds: number[];
}

export interface DriveNodesBulkMoveArg extends DriveNodesBulkArg {
  /** Omitted = the space's root. */
  targetFolderNodeId?: number | null;
}

/**
 * `POST {prefix}/spaces/{driveSpaceId}/nodes/copy`: files and folders (folders with their subtree) into a folder of the
 * same or another space; read right on the source, write right on the target. Errors of the whole call: 400
 * `COPY_TOO_LARGE` (more than 5000 nodes with the subtrees), 404 / 403 when the target cannot be read or written.
 */
export interface DriveNodesCopyArg extends DriveNodesBulkArg {
  /** Omitted = the source space. */
  targetDriveSpaceId?: number | null;
  /**
   * Omitted = the target space's root. A copy whose name is taken gets "(copy)" in the person's language: the host's
   * route sets the name templates (`copyNameTemplate*` of the request), the client never sends them.
   */
  targetFolderNodeId?: number | null;
}

/**
 * Why a copy left a node out (`DriveNodeCopyResult::REASON_*`): `NOT_FOUND`, `TRASHED`, `NOT_RELEASED`, `BLOCKED`,
 * `CONTENT_MISSING`, `INTO_ITSELF`, `QUOTA_EXCEEDED`, `TOO_LARGE`, `TYPE_POLICY`, `INVALID`.
 */
export type DriveNodeCopyReasonCode = string;

/** What a copy did with one node asked for (`DriveNodeCopyItem`). */
export interface DriveNodeCopyItem {
  sourceDriveNodeId: number;
  /** The copy exists (a folder: with what of its subtree could be copied). */
  isCopied: boolean;
  driveNodeId: number | null;
  /** The copy's name (`… (copy)` when the name was taken in the target folder). */
  name: string | null;
  nodeType?: 'FILE' | 'FOLDER' | null;
  /** A file copied into another space waits for its scan there: not readable until it is released. */
  isPending: boolean;
  reasonCode: DriveNodeCopyReasonCode | null;
  reason: string | null;
}

/** A node inside a copied folder that was left out (`DriveNodeCopySkip`). */
export interface DriveNodeCopySkip {
  driveNodeId: number;
  /** Its path in the source space. */
  path: string;
  reasonCode: DriveNodeCopyReasonCode;
  reason: string;
}

/** What a copy did (`DriveNodeCopyResult`): the counts and `skipped` of every bulk action, one item per node asked for. */
export interface DriveNodeCopyResult extends DriveNodeBulkResult {
  items?: { elements?: DriveNodeCopyItem[] } | null;
  skippedInside?: { elements?: DriveNodeCopySkip[] } | null;
}

export interface DriveNodesCopyResponse {
  result: DriveNodeCopyResult;
}

export interface DriveNodeMetadataArg {
  driveNodeId: number;
  tags?: string[] | null;
  description?: string | null;
}

// ─── External drives (`CloudDriveExternalControllerTrait`: a connected drive of AgentConnections as a space) ─────────

/** The provider of a connected drive (`GOOGLE`; `FAKE` in tests). */
export type DriveExternalProvider = 'GOOGLE' | (string & {});

/** What the released root is at the provider. */
/**
 * The kind of a released root: the account's own drive, a shared drive, a folder someone shared with the account, or
 * another folder. A value the client does not know is read as `FOLDER`.
 */
export type DriveExternalRootKind = 'MY_DRIVE' | 'SHARED_DRIVE' | 'SHARED_FOLDER' | 'FOLDER';

/** The FILES level of the signed-in account for a root (never `OFF`: such a space is not listed). */
export type DriveExternalFilesLevel = 'READ' | 'DRAFT' | 'WRITE_WITH_APPROVAL' | 'DELETE_WITH_APPROVAL' | 'SEND_WITH_APPROVAL' | 'SEND_BY_RULE';

/**
 * The state of the connection behind an external space; not `CONNECTED`: listed, every other route answers 403.
 * `EXPIRED` (the grant ran out) and `GRANT_REVOKED` (the provider refused its refresh; ddd-agents 0.25) both ask the
 * owner to connect again; their reads answer `CONNECTION_EXPIRED`.
 */
export type DriveExternalConnectionStatus = 'CONNECTED' | 'EXPIRED' | 'GRANT_REVOKED' | 'PAUSED' | 'ERROR' | (string & {});

/** Who sees the connection: its owner alone, or everyone in the agent space it is released to. */
export type DriveExternalVisibility = 'OWNER_ONLY' | 'AGENT_SPACE';

/** What an external item is at the provider; `GOOGLE_*` are native documents without bytes of their own. */
export type DriveExternalKind = 'FILE' | 'FOLDER' | 'GOOGLE_DOC' | 'GOOGLE_SHEET' | 'GOOGLE_SLIDES' | 'GOOGLE_OTHER';

/** The connection and the root behind an external space (`ExternalSpaceFacts`). */
export interface DriveExternalSpaceFacts {
  provider: DriveExternalProvider;
  agentConnectionId: number;
  /** The label of the connection. */
  connectionName: string;
  /** The connected address (`anna@example.com`). */
  accountLabel?: string | null;
  /** The id of the released root's row; absent when the root is the connection's own folder boundary. */
  driveRootId?: number | null;
  /** The provider's id of the root. */
  rootItemId: string;
  rootName: string;
  rootKind: DriveExternalRootKind;
  /** A folder root's path in the account (`My Drive/Clients/Reports`); only for the connection's owner or a manager of it. */
  rootPath?: string | null;
  /** The viewer's level here: `READ` in a place set to READ ({@link DriveExternalSpaceFacts.isPlaceReadOnly}). */
  level: DriveExternalFilesLevel;
  /**
   * The owner of the connection set the place of the root to READ: the level is `READ` although the connection allows
   * more, every write answers 403 `PLACE_READ_ONLY` (ddd-clouddrive ≥ 0.16.1 with ddd-agents ≥ 0.38.0).
   */
  isPlaceReadOnly?: boolean | null;
  /** New folder, upload, replace, rename, move (level and a connected connection). */
  canWrite: boolean;
  /** Trash (level and a connected connection). */
  canTrash: boolean;
  status: DriveExternalConnectionStatus;
  visibility?: DriveExternalVisibility | null;
  /** The name of the account that owns the connection. */
  ownerLabel?: string | null;
  /** The root at the provider (absent until the root was read once). */
  webViewLink?: string | null;
  /** Since when the connection is not usable (its last error); `null` while connected or unknown. */
  statusSince?: string | null;
  /** The viewer may connect it again (its owner; for a system connection a manager of system connections). */
  canReconnect?: boolean;
  /** The folder name the agent reads this place under (`/drives/<agentMountName>/…`). */
  agentMountName?: string | null;
}

/**
 * A connection the viewer sees, with or without places (`DriveExternalConnectionListItem`): the navigator's node of
 * its places, also when none is released yet. A private connection of another admin is never listed.
 */
export interface DriveExternalConnectionListItem {
  agentConnectionId: number;
  provider: DriveExternalProvider;
  connectionName: string;
  accountLabel?: string | null;
  status: DriveExternalConnectionStatus;
  statusSince?: string | null;
  visibility?: DriveExternalVisibility | string | null;
  ownerLabel?: string | null;
  isOwn: boolean;
  canReconnect: boolean;
  canManage: boolean;
  /** The places of the connection the viewer sees. */
  placeCount: number;
}

/** Why a read of a connected drive was refused: before the provider was asked (`DriveExternalSpaceUnavailableException`), or by the provider (`ACCESS_DENIED_AT_PROVIDER`, `PROVIDER_UNAVAILABLE`). */
export type DriveExternalUnavailableReason =
  | 'CONNECTION_EXPIRED'
  | 'CONNECTION_PAUSED'
  | 'CONNECTION_ERROR'
  | 'ROOT_GONE'
  /** 403: the provider refuses the connected account there */
  | 'ACCESS_DENIED_AT_PROVIDER'
  /** 502: the provider failed or did not answer; try again later */
  | 'PROVIDER_UNAVAILABLE';

/** An external space as the picker and the file manager read it (`ExternalSpaceItem`): a space list item with `external`. */
export interface DriveExternalSpaceListItem extends DriveSpaceListItem {
  external: DriveExternalSpaceFacts;
}

/**
 * One file or folder of an external space (`ExternalItem`): a node list item (`id` = the mirror item id of the item
 * routes) with the provider's facts. `family` may be `OTHER` (a native type without a view).
 */
export interface DriveExternalItem extends Omit<DriveNodeListItem, 'family'> {
  family?: DriveFileFamily | 'OTHER' | null;
  externalKind: DriveExternalKind;
  /** The item at the provider. */
  webViewLink?: string | null;
  /** Rename, move, replace the content; for a folder also "create inside" (the provider's answer and the space's right). */
  canEdit: boolean;
  /** Move to the provider's trash; always false for the root. */
  canTrash: boolean;
  /** The provider's revision of the content: sent back as `expectedRevision` when replacing it. */
  revision?: string | null;
  /** The path the agent reads the item under (`/drives/<place>/Reports/Plan.pdf`). */
  agentPath?: string | null;
  /** Who changed it last at the provider. */
  modifiedByName?: string | null;
  /**
   * The item lies in a place of the connection set to READ, or is such a place: no write at it or into it (`canEdit`,
   * `canTrash` false); a write answers 403 `PLACE_READ_ONLY` (ddd-clouddrive ≥ 0.16.1 with ddd-agents ≥ 0.38.0).
   */
  isPlaceReadOnly?: boolean | null;
}

export interface DriveExternalSpacesResponse {
  items: { elements?: DriveExternalSpaceListItem[] };
  /** Every connection the viewer sees, also those without places (ddd-clouddrive with the admin storage navigator). */
  connections?: { elements?: DriveExternalConnectionListItem[] } | null;
}

export interface DriveExternalSpaceResponse {
  item: DriveExternalSpaceListItem;
}

/** `GET /spaces/{id}/children`: one page, folders first, then by name. */
export interface DriveExternalChildrenResponse {
  items: { elements?: DriveExternalItem[] };
  nextCursor?: string | null;
}

/** `GET /spaces/{id}/folders`: every folder known so far (the root included), flat; it grows as folders are listed. */
export interface DriveExternalFoldersResponse {
  items: { elements?: DriveExternalItem[] };
  isTruncated: boolean;
}

/** `GET /spaces/{id}/search`: one page of the provider's search inside the space's root. */
export interface DriveExternalSearchResponse {
  items: { elements?: DriveExternalItem[] };
  /** Pass as `continuation` for the next page; absent at the end. */
  nextContinuation?: string | null;
  /** The filters this search applies. */
  supportedSearchFilters?: string[] | null;
  /** Filters of the request that were set but not applied (named under the place's hits). */
  unsupportedFilters?: string[] | null;
  /** The provider stopped early: more hits may exist than it looked at. */
  isCut?: boolean | null;
}

/**
 * The one request shape of every drive search (our spaces across spaces, a connected drive): words, kinds, a changed
 * range, sizes, the content switch, a continuation. Days are `YYYY-MM-DD`, both ends inclusive.
 */
export interface DriveSearchFilters {
  query: string;
  /** The type filter, the name every search route takes (as on one space): files of these families (PDF, SPREADSHEET, DOCUMENT, PRESENTATION, CODE, TEXT, IMAGE, VECTOR, VIDEO, AUDIO, ARCHIVE, OTHER). A connected drive applies those that are kinds. */
  families?: readonly string[];
  /** Comma list: FILE, FOLDER, PDF, DOCUMENT, SPREADSHEET, PRESENTATION, IMAGE, TEXT, GOOGLE_DOC, GOOGLE_SHEET, GOOGLE_SLIDES (folders and the kinds of connected drives). */
  kinds?: string;
  changedSince?: string;
  changedUntil?: string;
  minSizeBytes?: number;
  maxSizeBytes?: number;
  inContent?: boolean;
  continuation?: string | null;
  limit?: number;
}

/** `GET /search`: our spaces the caller reads (or those of `spaceIds`), one request. */
export interface DriveCrossSpaceSearchArg extends DriveSearchFilters {
  /** Comma list of space ids; absent = every readable space. */
  spaceIds?: string;
  /** Also the hits below the quality cut, marked `isBelowCut`, after the others. */
  includeBelowCut?: boolean;
  /** Created (uploaded) on or after / before these days (`YYYY-MM-DD`, inclusive). */
  createdFrom?: string;
  createdTo?: string;
  /** Only what this principal uploaded (a principal key of the uploaders route, `account:7`). */
  uploadedBy?: string;
  /** Only what the reader uploaded. */
  createdByMe?: boolean;
  /** Only files of these origins, comma list: UPLOAD, AGENT, COPY, IMPORT, MIGRATED. */
  origin?: string;
  /** System nodes (`work/`, `.agent/`): true shows them, false or absent hides them (the request always sends the flag, false when absent). */
  includeSystem?: boolean;
  /** Recognise type, wildcard and time words in the query (`pdf`, `*.pdf`, `letzte Woche`): they become filters. */
  recognizeFilters?: boolean;
  /** Recognised filters the reader declined (`filterName:value`, comma list): their words search as text. */
  declinedRecognizedFilters?: string;
  /** Search a close spelling instead when the words find nothing literally (`correctedQuery`). */
  autoCorrect?: boolean;
  /** Search the words exactly as typed: no recognition, no spelling, no translation. */
  literalQuery?: boolean;
  /** Count the hits of the other places (folder, space, all spaces) without their hits. */
  placeCounts?: boolean;
  /** Hits per family and fixed period. */
  facets?: boolean;
  /** The reader's IANA time zone (the periods' days and time words). */
  timeZone?: string;
  /** Only files the content search cannot read: SCANNED_PDF, PICTURE_WITHOUT_DESCRIPTION (comma list). */
  unreadable?: string;
  /** Translations of the query (`|`-separated; the admin route fills them from the host's model when it translates). */
  translatedTerms?: string;
  /** The typing rested on the query: the host may ask its model for the translations (read by the host only, never sent to the drive service). */
  translateQuery?: boolean;
}

/** One page of hits over our spaces, each with its `driveSpaceId`. */
export interface DriveCrossSpaceSearchResponse {
  items: { elements?: DriveNodeListItem[] };
  nextContinuation?: string | null;
  supportedSearchFilters?: string[] | null;
  unsupportedFilters?: string[] | null;
  /** Not every readable space was searched. */
  isCut?: boolean | null;
  /** The content (`inContent`) was searched: the drive service has its content index for this tenant. */
  isContentSearchAvailable?: boolean | null;
  /** The content was searched by meaning, too (the embedder answered); false: by words only. */
  isMeaningSearchAvailable?: boolean | null;
  /** The quality cut ran: weak hits were left out. */
  isQualityCutApplied?: boolean | null;
  /** How many hits the quality cut left out. */
  belowCutCount?: number | null;
  /** Where the search looked. */
  scope?: DriveSearchScope | null;
  /** Reserved: a spelling suggestion ("did you mean"); null in this release. */
  didYouMean?: string | null;
  /** Reserved: hits per type, space and period; null in this release. */
  facets?: DriveSearchFacets | null;
  /** Reserved: filters recognised in the query's text; null in this release. */
  recognizedFilters?: { elements?: DriveSearchRecognizedFilter[] } | null;
  /** Files in the scope whose content cannot be read yet (pictures without description or caption, scans OCR did not read); null when unknown. */
  unreadableFileCount?: number | null;
  /** The split of `unreadableFileCount` (asked with `unreadable` or `placeCounts`); null when unknown. */
  unreadableFiles?: DriveSearchUnreadableFiles | null;
  /** The query the answer was searched with after an auto-correction (`autoCorrect`); null when the words were searched as typed. */
  correctedQuery?: string | null;
  /** The words as typed found nothing; the answer is the one of `correctedQuery`. */
  originalQueryHadNoHits?: boolean | null;
  /** Hits above the cut per place, without their hits (asked with `placeCounts`). */
  placeCounts?: { elements?: DriveSearchPlaceCount[] } | null;
  /** Only meaning hits, too close together to tell a match from noise: every one lies below the cut. */
  isMeaningUncertain?: boolean | null;
  /** What the service left out to stay fast: `MEANING`, `FURTHER_MATCHES`, `MEANING_SENTENCES`, `PLACE_COUNTS`, `FACETS`. The ranking and the cut always run. */
  skippedStages?: ('MEANING' | 'FURTHER_MATCHES' | 'MEANING_SENTENCES' | 'PLACE_COUNTS' | 'FACETS' | 'CONTENT' | string)[] | null;
  /** The search's stages with their milliseconds (`Server-Timing` form; the service's prefixed `service-`), for admin screens. */
  searchTimings?: string | null;
  /** `MODIFIED`: a search without words (filters only) lists every match, newest change first; null for a ranked search. */
  orderedBy?: 'MODIFIED' | string | null;
  /** The best cosine similarity of the query's meaning among the candidates (0 to 1); null without a meaning search. */
  bestMeaningSimilarity?: number | null;
  /** The fifth best such similarity (the last one when fewer): how far the best stands apart. */
  meaningSimilarityAtRank5?: number | null;
  /** Hits of this page whose meaning vectors are partly owed by a backlog (drive service ≥ 3.15.2). */
  meaningPendingFileCount?: number | null;
  /** Files of the searched places whose index work is still owed, words or meaning (drive service ≥ 3.15.3). */
  contentIndexPendingFileCount?: number | null;
  /** Of them, files whose words are not in the index yet (drive service ≥ 3.15.3). */
  contentWordsPendingFileCount?: number | null;
  /** Why the host did not translate the short query (`FAILED`; `DEADLINE` from older hosts); null when it did, is pending or does not translate. */
  queryTranslationSkippedReason?: 'DEADLINE' | 'FAILED' | string | null;
  /** The query's translation is still owed (made after this answer, or waiting for `translateQuery`): searching once more gets the translated hits. */
  queryTranslationPending?: boolean | null;
  /** The model was not asked: search once more after this many ms with `translateQuery` when the query is unchanged. */
  queryTranslationRestMilliseconds?: number | null;
}

/** One item with its path of display names (`/Reports/2026/Plan`; `/` = the root) and the folders above it, root first. */
export interface DriveExternalItemResponse {
  item: DriveExternalItem;
  path: string;
  ancestors?: { elements?: DriveExternalItem[] } | null;
  /** A completed upload met a file of that name (or a changed one): nothing was written, `item` is that file. */
  isConflict?: boolean | null;
  conflictReason?: string | null;
  /**
   * A completed upload whose malware check still runs (ddd-clouddrive ≥ 2.32.0): nothing was written, the upload is
   * kept, `item` is the folder (or the file it replaces). Send the same completion again after `retryAfterSeconds`.
   */
  uploadState?: 'PENDING' | null;
  /** Why the upload is PENDING: `SCAN_PENDING`. */
  reasonCode?: 'SCAN_PENDING' | string | null;
  /** After how many seconds the same completion is sent again. */
  retryAfterSeconds?: number | null;
}

export interface DriveExternalTrashResponse {
  trashedItemId: number;
  parentNodeId?: number | null;
}

/**
 * `POST /items/{id}/copyToDrive`: the copy as a node of our drive. When the file flow rule wants the owner's yes the
 * answer carries `needsOwnerConsent` and the reason instead of a node: ask the person, then call again with
 * `hasOwnerConsent`. Every other refusal is an error answer with the reason.
 */
export interface DriveExternalCopyToDriveResponse {
  driveNode?: DriveNode | null;
  item?: DriveNodeListItem | null;
  path?: string | null;
  isUnchanged?: boolean;
  needsOwnerConsent?: boolean;
  refusalReason?: string | null;
}

export interface DriveExternalChildrenArg {
  driveSpaceId: number;
  /** Omitted = the root. */
  parentItemId?: number | null;
  cursor?: string | null;
  limit?: number;
}

export interface DriveExternalSearchArg {
  driveSpaceId: number;
  query: string;
  continuation?: string | null;
  limit?: number;
  /** Days `YYYY-MM-DD`, both ends inclusive. */
  modifiedFrom?: string;
  modifiedTo?: string;
  createdFrom?: string;
  createdTo?: string;
  /** Comma list of the server's document types (`PDF,GOOGLE_DOC`). */
  types?: string;
  minSizeBytes?: number;
  maxSizeBytes?: number;
  /** A folder of the space (its item id): the search stays below it. */
  inFolderId?: number;
  /** The unified names (`DriveSearchFilters`); the server takes both. */
  kinds?: string;
  /** Families as on our spaces: those that are kinds apply, the others come back in `unsupportedFilters`. */
  families?: readonly string[];
  changedSince?: string;
  changedUntil?: string;
  inContent?: boolean;
}

export interface DriveExternalItemIdArg {
  driveExternalItemId: number;
}

/**
 * `POST …/external/items/{id}/content`: `READY` with the content URL, or `PENDING` while the drive's malware check of
 * the file's bytes still runs (`reasonCode` `SCAN_PENDING`; ask again after `retryAfterSeconds`, the server does not
 * fetch the file from the provider again). A blocked file answers 400 with `reasonCode` `CONTENT_INFECTED`,
 * `CONTENT_BLOCKED` or `CONTENT_SCAN_FAILED`. A server before ddd-clouddrive 2.20.2 sends `grant` only (no `state`).
 */
export interface DriveExternalContentResponse {
  state?: DriveExternalContentState;
  /** `PENDING` only: `SCAN_PENDING`. */
  reasonCode?: string | null;
  /** `PENDING` only: after how many seconds to ask again. */
  retryAfterSeconds?: number | null;
  /** `READY` only. */
  grant?: DriveContentGrant | null;
}

export type DriveExternalContentState = 'READY' | 'PENDING';

export interface DriveExternalContentArg {
  driveExternalItemId: number;
  /** `DOWNLOAD` (default): the original, a native document as its PDF export; `INLINE`: the view a preview shows. */
  purpose?: 'DOWNLOAD' | 'INLINE';
}

export interface DriveExternalFolderCreateArg {
  driveSpaceId: number;
  /** Omitted = the root. */
  parentItemId?: number | null;
  name: string;
}

export interface DriveExternalUploadCompleteArg {
  driveBlobId: number;
  /** Omitted = the root. */
  parentItemId?: number | null;
  name: string;
  /** Replace the file of that name only while it still has this revision. */
  expectedRevision?: string | null;
  /** Replace the file of that name whatever its revision. */
  replaceExisting?: boolean;
}

/** Rename and / or move: at least one of the two. */
export interface DriveExternalItemMoveArg {
  driveExternalItemId: number;
  targetParentItemId?: number | null;
  name?: string | null;
}

export interface DriveExternalCopyToDriveArg {
  driveExternalItemId: number;
  /** A space of our drive the viewer may write. */
  targetDriveSpaceId: number;
  /** One of the two folder fields; none = the space's root. */
  targetFolderNodeId?: number | null;
  /** A path inside the space, created when missing. */
  targetFolderPath?: string | null;
  /** The person said yes to a copy the file flow rule asks the owner about (`needsOwnerConsent` of the answer before). */
  hasOwnerConsent?: boolean;
}

/** `POST /spaces/{id}/archives`: files and folders of a space as one ZIP (folders with everything below them). */
export interface DriveArchiveCreateArg {
  driveSpaceId: number;
  /** At most 500 selected files and folders. */
  driveNodeIds: number[];
  /** The ZIP's name (`.zip` is added); default the one selected item's name, else the space's title. */
  fileName?: string | null;
  includeSystem?: boolean;
}

/** `POST {external}/spaces/{id}/archives`: items of a connected drive as one ZIP (Google Docs, Sheets, Slides as PDF). */
export interface DriveExternalArchiveCreateArg {
  driveSpaceId: number;
  /** At most 200 selected items. */
  driveExternalItemIds: number[];
  fileName?: string | null;
}

/** A selected file the ZIP leaves out; also listed in `_not-included.txt` inside it. */
export interface DriveArchiveSkippedItem {
  path: string;
  /** `PENDING`, `BLOCKED`, `INFECTED`, `FAILED`, `NO_CONTENT`, `NOT_FOUND`, `LINK`; connected drives also `EXPORT_FAILED`, `LIMIT`. */
  reasonCode: string;
  reason: string;
}

/** A prepared ZIP: open `downloadUrl` (no session needed) until `expiresAt`. */
export interface DriveArchive {
  driveArchiveId: number;
  fileName: string;
  fileCount: number;
  folderCount: number;
  totalBytes: number;
  expiresAt: string | null;
  skippedItems: { elements: DriveArchiveSkippedItem[] } | null;
  downloadUrl: string | null;
}

/** Errors: 400 `ARCHIVE_LIMIT_EXCEEDED` (too many files, bytes or selected items), 400 `ARCHIVE_EMPTY` (nothing downloadable). */
export interface DriveArchiveResponse {
  archive: DriveArchive;
}

/** `POST {external}/spaces/{id}/items/move` (with `targetParentItemId`) and `…/items/trash`: at most 200 items, item by item. */
export interface DriveExternalItemsBulkArg {
  driveSpaceId: number;
  driveExternalItemIds: number[];
  /** Move only: a folder of the SAME space. */
  targetParentItemId?: number | null;
}

/** One item of a bulk call: done, or skipped with `reasonCode` (`NOT_FOUND`, `FORBIDDEN`, `INVALID`, `PROVIDER_ERROR`) and `reason`. */
export interface DriveExternalBulkItemResult {
  /** The item of the connected drive; 0 for a copy from our drive (`driveNodeId` names the file). */
  driveExternalItemId: number;
  /** Copy from our drive (`…/items/copyFromDrive`): the file of our drive (ddd-clouddrive ≥ 0.16.0). */
  driveNodeId?: number | null;
  isOk: boolean;
  reasonCode: string | null;
  reason: string | null;
  /** Move: the item as it lies now. */
  item?: DriveExternalItem | null;
  /** Trash: the folder it lay in. */
  parentNodeId?: number | null;
}

export interface DriveExternalItemsBulkResponse {
  results: { elements: DriveExternalBulkItemResult[] } | null;
  okCount: number;
  skippedCount: number;
}

/**
 * `POST {external}/spaces/{id}/items/copy`: at most 200 items into a folder of the SAME drive; folders recursively (up
 * to 500 files per call), Google Docs, Sheets and Slides as they are. Gate: the connection's create level (a draft
 * level asks like an upload). Errors of the whole call come as a list failure (`reasonCode`).
 */
export interface DriveExternalItemsCopyArg {
  driveSpaceId: number;
  driveExternalItemIds: number[];
  targetParentItemId: number;
}

/**
 * A result per item (`item` = the copy), plus how many files were written and what was left out inside copied folders:
 * `refusedLines` (`"<path>: <reason>"`) per item and summed up here.
 */
export interface DriveExternalItemsCopyResponse extends DriveExternalItemsBulkResponse {
  copiedFileCount: number;
  refusedLines?: string[] | null;
}

/**
 * `POST {external}/spaces/{id}/items/copyFromDrive` ("save in Google Drive"): at most 200 files of OUR drive into one
 * folder of a connected drive, file by file (read under the viewer's rights, through the intake, uploaded under a free
 * name). Gate: the connection's create level. A folder of our drive is skipped (`INVALID`): send its files. A result
 * per file (`driveNodeId`, `item` = the copy); ddd-clouddrive ≥ 0.16.0.
 */
export interface DriveExternalCopyFromDriveArg {
  /** The connected drive (its space) the files go into. */
  driveSpaceId: number;
  /** The files of our drive. */
  driveNodeIds: number[];
  /** The target folder: an item of that connected drive (its top folder included). */
  targetParentItemId: number;
}

/** What an entry of the trash over every space is: a trashed file or folder, or an older version trashed on its own. */
export type DriveTrashEntryKind = 'NODE' | 'VERSION';

/** One entry of the trash over every space (`DriveTrashEntry`, `GET /trash`), newest first. */
export interface DriveTrashEntry {
  kind: DriveTrashEntryKind;
  /** The node's id, or the version's. */
  id: number;
  driveSpaceId: number;
  /** The space's name as the host labels it. */
  spaceDisplayName: string;
  /** The node, or the file a version belongs to. */
  driveNodeId: number;
  /** The name, or the file's name for a version. */
  name: string;
  nodeType: DriveNodeType;
  extension: string;
  family?: DriveFileFamily | null;
  contentType?: string | null;
  sizeBytes?: number | null;
  versionNumber?: number | null;
  versionCreatedAt?: string | null;
  /** The folder the node was in (`null` = the root). */
  originFolderNodeId?: number | null;
  /** The original folder's path (`` = the root); a version: its file's path. No leading slash. */
  originPath: string;
  /** The original folder is gone or in the trash itself: a restore puts the node into the space's root. */
  isOriginFolderGone: boolean;
  trashedAt?: string | null;
  trashedByPrincipalKey?: string | null;
  /** Filled by the host; a partner sees staff under the host's name. */
  trashedByName?: string | null;
  purgeAfter?: string | null;
  canRestore: boolean;
  /** Delete for good (the manage right, or the write right with the grant `canEmptyTrash`). */
  canPurge: boolean;
  /** A trashed file's origin (see `DriveNodeListItem.origin`); null for folders and versions (ddd-clouddrive ≥ 0.13). */
  origin?: DriveNodeOrigin | string | null;
  /** The origin of the version the trashed file shows; null where `origin` is. */
  currentVersionOrigin?: DriveNodeOrigin | string | null;
}

/** One space of the trash over every space (`DriveTrashArea`): its count and what the viewer may do there. */
export interface DriveTrashArea {
  driveSpaceId: number;
  displayName: string;
  displayGroup?: string | null;
  entryCount: number;
  /** The space holds more in its trash than the overview lists. */
  isCut: boolean;
  canRestore: boolean;
  /** Delete for good and empty (the manage right, or the write right with the grant `canEmptyTrash`). */
  canEmpty: boolean;
  trashRetentionDays: number;
}

/** `GET /trash`: the trash over every space the viewer reads (connected drives stay out). */
export interface DriveTrashOverviewResponse {
  entries: { elements?: DriveTrashEntry[] } | null;
  areas: { elements?: DriveTrashArea[] } | null;
  /** The drive service trashes single versions (`versionTrashEnabled`); false: files and folders only. */
  includesVersions: boolean;
  /** The next page (`cursor`); null = the last one (always null from a drive service without the trash over spaces). */
  nextCursor?: string | null;
  /** More readable spaces than one answer of the service covers (500): the areas and entries are those of the first. */
  isCut?: boolean;
}

export interface DriveTrashOverviewArg {
  /** The area filter: only this space's entries (the areas and their counts stay every space's). */
  driveSpaceId?: number | null;
  /** Entries of the page (default 100, at most 1000). */
  limit?: number;
  cursor?: string | null;
  /** Entries per space when the drive service has no trash over spaces (default 100, at most 500). */
  limitPerSpace?: number;
}

/** `POST /spaces/{id}/versions/purge` (manage right): trashed versions of the space, for good. */
export interface DriveVersionsPurgeArg {
  driveSpaceId: number;
  driveFileVersionIds: number[];
}
