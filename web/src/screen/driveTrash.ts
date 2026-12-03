// The trash over every space (`GET /trash`) and the version trash as the file manager reads them: entries and areas
// as views, restore and delete for good per space (files and folders in one call, versions by their own routes).
import type { FileEntriesResult, FileSkippedEntry, FileTrashAreaView, FileTrashEntryView } from '@mgamadeus/ddd-admin-ui/files';
import { trashEntriesByArea } from '@mgamadeus/ddd-admin-ui/files';
import type { DriveNodeBulkResult, DriveTrashArea, DriveTrashEntry } from '../types.ts';
import { driveFamilyOf } from './driveFileMapping.ts';
import { driveReasonTextOf } from './driveReasonTexts.ts';

/** One entry of the drive's trash as the file manager lists it (`file-12`, `folder-14`, `version-901`). */
export const driveTrashEntryViewOf = (entry: DriveTrashEntry): FileTrashEntryView => {
  const kind = entry.kind === 'VERSION' ? 'version' : entry.nodeType === 'FOLDER' ? 'folder' : 'file';
  return {
    key: `${kind}-${entry.id}`,
    kind,
    id: entry.id,
    fileId: entry.driveNodeId,
    areaKey: entry.driveSpaceId,
    areaName: entry.spaceDisplayName || `#${entry.driveSpaceId}`,
    name: entry.name,
    extension: entry.extension || null,
    family: kind === 'folder' ? null : driveFamilyOf({ family: entry.family ?? null, extension: entry.extension, contentType: entry.contentType ?? null, name: entry.name }),
    sizeBytes: kind === 'folder' ? null : (entry.sizeBytes ?? null),
    versionNumber: entry.versionNumber ?? null,
    versionCreatedAt: entry.versionCreatedAt ?? null,
    originFolderId: entry.originFolderNodeId ?? null,
    originPath: entry.originPath,
    isOriginFolderGone: entry.isOriginFolderGone,
    deletedAt: entry.trashedAt ?? null,
    deletedBy: entry.trashedByName ?? null,
    purgeAfter: entry.purgeAfter ?? null,
    canRestore: entry.canRestore,
    canPurge: entry.canPurge,
  };
};

/** One space of the drive's trash as the file manager's area filter and "Empty" read it. */
export const driveTrashAreaViewOf = (area: DriveTrashArea): FileTrashAreaView => ({
  areaKey: area.driveSpaceId,
  name: area.displayName || `#${area.driveSpaceId}`,
  group: area.displayGroup ?? null,
  entryCount: area.entryCount,
  isCut: area.isCut,
  canRestore: area.canRestore,
  canEmpty: area.canEmpty,
  retentionDays: area.trashRetentionDays,
});

/** What the trash entries need of the drive: the bulk node routes and the version routes. */
export interface DriveTrashEntryTriggers {
  restoreNodes: (spaceId: number, nodeIds: number[]) => Promise<DriveNodeBulkResult>;
  purgeNodes: (spaceId: number, nodeIds: number[]) => Promise<DriveNodeBulkResult>;
  restoreVersion: (fileId: number, versionId: number) => Promise<unknown>;
  purgeVersions: (spaceId: number, versionIds: number[]) => Promise<DriveNodeBulkResult>;
}

const skippedOf = (result: DriveNodeBulkResult): FileSkippedEntry[] =>
  (result.skipped?.elements ?? []).map(skipped => ({ id: String(skipped.driveNodeId), reason: driveReasonTextOf(skipped.reasonCode, skipped.reason) }));

/** Restores trash entries of any spaces: files and folders per space in one call, versions one by one into their file. */
export const restoreDriveTrashEntries = async (triggers: DriveTrashEntryTriggers, entries: readonly FileTrashEntryView[]): Promise<FileEntriesResult> => {
  let doneCount = 0;
  const skipped: FileSkippedEntry[] = [];
  for (const [areaKey, group] of trashEntriesByArea(entries)) {
    const nodeIds = group.filter(entry => entry.kind !== 'version').map(entry => Number(entry.id));
    if (nodeIds.length > 0) {
      const result = await triggers.restoreNodes(Number(areaKey), nodeIds);
      doneCount += result.processedCount;
      skipped.push(...skippedOf(result));
    }
    for (const version of group.filter(entry => entry.kind === 'version')) {
      await triggers.restoreVersion(Number(version.fileId), Number(version.id));
      doneCount += 1;
    }
  }
  return { doneCount, skipped };
};

/** Deletes trash entries of any spaces for good: files and folders, then versions, one call each per space. */
export const purgeDriveTrashEntries = async (triggers: DriveTrashEntryTriggers, entries: readonly FileTrashEntryView[]): Promise<FileEntriesResult> => {
  let doneCount = 0;
  const skipped: FileSkippedEntry[] = [];
  for (const [areaKey, group] of trashEntriesByArea(entries)) {
    const nodeIds = group.filter(entry => entry.kind !== 'version').map(entry => Number(entry.id));
    if (nodeIds.length > 0) {
      const result = await triggers.purgeNodes(Number(areaKey), nodeIds);
      doneCount += result.processedCount;
      skipped.push(...skippedOf(result));
    }
    const versionIds = group.filter(entry => entry.kind === 'version').map(entry => Number(entry.id));
    if (versionIds.length > 0) {
      const result = await triggers.purgeVersions(Number(areaKey), versionIds);
      doneCount += result.versionCount ?? result.processedCount;
      skipped.push(...skippedOf(result));
    }
  }
  return { doneCount, skipped };
};
