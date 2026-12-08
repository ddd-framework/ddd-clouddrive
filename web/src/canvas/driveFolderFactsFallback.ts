// The fallback facts of a `DriveFolder` card, the pure part: a block written before ddd-clouddrive 0.16.0 carries no
// counts and no thumbnails, so the card reads the folder's first listing page itself (through the host's api or a
// loader the host gives) and builds the same facts the tool `showDriveFolder` writes since 0.16.0
// (`DriveFolderConversationWidget::applyFolderContentsOfDriveNodes()` / `…OfExternalItems()`). No React and no runtime
// import of `@mgamadeus/ddd-agents`, so the tests run without a DOM.
import type { DriveExternalItem, DriveNode } from '../types.ts';
import {
  type DriveFolderWidgetFacts,
  type DriveFolderWidgetFields,
  type DriveFolderWidgetThumbnail,
  MAX_DRIVE_FOLDER_THUMBNAILS,
  parseDriveFolderWidgetFacts,
} from './cloudDriveFileCanvas.ts';

/** How many entries of the folder the fallback reads (one listing page; more = `hasMoreEntries`), as the tool does. */
export const DRIVE_FOLDER_FACTS_LISTED_ENTRIES = 50;

/** The picture types whose thumbnail the cards route answers (`DriveFolderThumbnail::PICTURE_CONTENT_TYPES`). */
export const DRIVE_FOLDER_PICTURE_CONTENT_TYPES: readonly string[] = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

/**
 * A host's own reader of a folder's facts for a `DriveFolder` block without them (a block written before 0.16.0): the
 * folder as the block names it in, its facts (or `null` when it has none to show) out. Read under the viewer's rights;
 * called at most once per folder reference and loader (`loadDriveFolderFactsOnce`).
 */
export type DriveFolderFactsLoader = (folder: DriveFolderWidgetFields) => Promise<DriveFolderWidgetFacts | null>;

const MAX_THUMBNAIL_NAME_LENGTH = 160;

/** Control, text-direction and invisible characters (`DriveNode::ESCAPED_NAME_CHARACTERS_PATTERN`). */
// eslint-disable-next-line no-control-regex
const ESCAPED_NAME_CHARACTERS = /[\u0000-\u001F\u007F-\u009F\u061C\u180E\u200B-\u200F\u2028-\u202E\u2060\u2066-\u2069\uFEFF]|\uDB40[\uDC00-\uDC7F]/g;

/** A name of a connected drive as the tool writes it: such characters as `<U+202E>`. */
export const escapeUnsafeNameCharacters = (name: string): string =>
  name.replace(ESCAPED_NAME_CHARACTERS, character => `<U+${(character.codePointAt(0) ?? 0).toString(16).toUpperCase().padStart(4, '0')}>`);

const isPictureContentType = (contentType: string | null | undefined): boolean =>
  DRIVE_FOLDER_PICTURE_CONTENT_TYPES.includes((contentType ?? '').trim().toLowerCase());

interface ListedEntry {
  isFolder: boolean;
  sizeBytes: number;
  thumbnail: DriveFolderWidgetThumbnail;
}

/** The facts of one listing page's entries, in the listing's order (`applyFolderContents()`: pictures first). */
const factsOfListedEntries = (entries: readonly ListedEntry[], hasNextPage: boolean): DriveFolderWidgetFacts => {
  const counted = entries.slice(0, DRIVE_FOLDER_FACTS_LISTED_ENTRIES);
  const files = counted.filter(entry => !entry.isFolder);
  const candidates = files.map(entry => entry.thumbnail);
  return {
    fileCount: files.length,
    folderCount: counted.length - files.length,
    filesSizeBytes: files.reduce((total, entry) => total + entry.sizeBytes, 0),
    hasMoreEntries: hasNextPage || entries.length > DRIVE_FOLDER_FACTS_LISTED_ENTRIES,
    thumbnails: [...candidates.filter(thumbnail => thumbnail.isPicture), ...candidates.filter(thumbnail => !thumbnail.isPicture)].slice(
      0,
      MAX_DRIVE_FOLDER_THUMBNAILS
    ),
  };
};

const sizeOf = (sizeBytes: number | null | undefined): number => (typeof sizeBytes === 'number' && Number.isFinite(sizeBytes) && sizeBytes > 0 ? sizeBytes : 0);

/**
 * The facts of the first listing page of a folder of our drive (`GET …/children`, its `driveNodes`); `hasNextPage` when
 * the listing answered a next cursor. Only a released file (`currentVersionId`) of a picture type is a picture.
 */
export const driveFolderFactsOfDriveNodes = (driveNodes: readonly DriveNode[], hasNextPage: boolean): DriveFolderWidgetFacts =>
  factsOfListedEntries(
    driveNodes.map(driveNode => ({
      isFolder: driveNode.nodeType === 'FOLDER',
      sizeBytes: sizeOf(driveNode.sizeBytes),
      thumbnail: {
        reference: `drive/${driveNode.id}`,
        name: (driveNode.name ?? '').slice(0, MAX_THUMBNAIL_NAME_LENGTH),
        contentType: driveNode.contentType ?? null,
        isPicture: driveNode.currentVersionId !== null && driveNode.currentVersionId !== undefined && isPictureContentType(driveNode.contentType),
      },
    })),
    hasNextPage
  );

/**
 * The facts of the first listing page of a folder of a connected drive (`GET …/external/spaces/{id}/children`): drawn
 * as their file type (the cards route answers no picture of a connected drive), names with `<U+…>` for unsafe
 * characters.
 */
export const driveFolderFactsOfExternalItems = (items: readonly DriveExternalItem[], hasNextPage: boolean): DriveFolderWidgetFacts =>
  factsOfListedEntries(
    items.map(item => ({
      isFolder: item.nodeType === 'FOLDER',
      sizeBytes: sizeOf(item.sizeBytes),
      thumbnail: {
        reference: `external/${item.id}`,
        name: escapeUnsafeNameCharacters(item.name ?? '').slice(0, MAX_THUMBNAIL_NAME_LENGTH),
        contentType: item.contentType ?? null,
        isPicture: false,
      },
    })),
    hasNextPage
  );

const factsByReferenceOfLoader = new WeakMap<DriveFolderFactsLoader, Map<string, Promise<DriveFolderWidgetFacts | null>>>();

/**
 * The host loader's facts of one folder, read once per folder reference and loader: later cards of the same folder get
 * the same promise. A loader that throws or answers something of another shape gives `null` (the card stays the bare
 * launcher), and that answer is kept too, so a failing loader is not asked again on every render.
 */
export const loadDriveFolderFactsOnce = (loader: DriveFolderFactsLoader, folder: DriveFolderWidgetFields): Promise<DriveFolderWidgetFacts | null> => {
  let factsByReference = factsByReferenceOfLoader.get(loader);
  if (factsByReference === undefined) {
    factsByReference = new Map();
    factsByReferenceOfLoader.set(loader, factsByReference);
  }
  const known = factsByReference.get(folder.reference);
  if (known !== undefined) return known;
  const loading = Promise.resolve()
    .then(() => loader(folder))
    .then(
      facts => parseDriveFolderWidgetFacts(facts),
      () => null
    );
  factsByReference.set(folder.reference, loading);
  return loading;
};
