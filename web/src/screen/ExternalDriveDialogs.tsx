'use client';

// The dialogs of the two file actions of a connected drive (targets of the file manager's "copy to" action): the
// item at the provider as a link the person clicks, and a copy into a space of our drive.
import { ExternalLink } from 'lucide-react';
import { useMemo, useState } from 'react';

import { folderPathText } from '@mgamadeus/ddd-admin-ui/files';
import { useTranslate } from '@mgamadeus/ddd-admin-ui/i18n';
import { notify, useConfirm } from '@mgamadeus/ddd-admin-ui/logic';
import {
  Button,
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
  Label,
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from '@mgamadeus/ddd-admin-ui/primitives';
import type { CloudDriveApi } from '../api.ts';
import { CloudDriveSpacePicker } from './CloudDriveSpacePicker.tsx';
import { driveAreaRefOf, driveFolderViewsOf } from './driveFileMapping.ts';
import { copyExternalDriveItems, type ExternalDriveCopyFailure } from './externalDriveCopy.ts';
import { type ExternalDriveItemFact, isExternalDriveSpace, isNativeExternalDocument, safeExternalLinkOf } from './externalDriveMapping.ts';
import type { DriveFileExportDialogProps } from './fileExportsContract.ts';

const ROOT_FOLDER = 'root';

export interface ExternalDriveOpenDialogProps extends DriveFileExportDialogProps {
  /** The facts of the listed items (their address at the provider). */
  itemFacts: ReadonlyMap<number, ExternalDriveItemFact>;
  /** The provider's product name (`Google Drive`). */
  providerName: string;
}

/**
 * "Open in <provider>": the files as links to the provider. The person clicks a link (a new tab); nothing opens by
 * itself.
 */
export const ExternalDriveOpenDialog = ({ open, onOpenChange, files, itemFacts, providerName }: ExternalDriveOpenDialogProps) => {
  const { t } = useTranslate();
  const links = files.flatMap(file => {
    const link = safeExternalLinkOf(itemFacts.get(Number(file.id))?.webViewLink);
    return link === null ? [] : [{ id: String(file.id), name: file.name, link }];
  });
  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className="sm:max-w-md">
        <DialogHeader>
          <DialogTitle>{t('Open in %provider%', { replacements: { provider: providerName } })}</DialogTitle>
          <DialogDescription>{t('The link opens the file at %provider% in a new tab.', { replacements: { provider: providerName } })}</DialogDescription>
        </DialogHeader>
        <ul className="grid gap-2">
          {links.map(entry => (
            <li key={entry.id}>
              <Button asChild variant="outline" className="h-auto w-full justify-start gap-2 py-2 text-left whitespace-normal">
                <a href={entry.link} target="_blank" rel="noopener noreferrer">
                  <ExternalLink aria-hidden className="shrink-0" />
                  <span className="min-w-0 break-words">{entry.name}</span>
                </a>
              </Button>
            </li>
          ))}
        </ul>
        <DialogFooter>
          <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
            {t('Close', { context: 'action' })}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
};

export interface ExternalDriveCopyDialogProps extends DriveFileExportDialogProps {
  api: CloudDriveApi;
  /** The facts of the listed items (a native document is copied as text). */
  itemFacts: ReadonlyMap<number, ExternalDriveItemFact>;
  /** Shows a node of our drive in the drive screen (the toast's "Show in the drive"); absent: no such button. */
  onOpenDriveNode?: (driveNodeId: number) => void;
}

/**
 * "Copy to the drive": one of our spaces the viewer may write, a folder of it, then one copy per file
 * (`POST …/items/{id}/copyToDrive`). Files the file flow rule wants the owner's yes for are asked about once, with
 * the rule's reason, and sent again after a yes. A file that could not be copied stays listed with the reason.
 */
export const ExternalDriveCopyDialog = ({ open, onOpenChange, files, onExported, api, itemFacts, onOpenDriveNode }: ExternalDriveCopyDialogProps) => {
  const { t } = useTranslate();
  const spacesQuery = api.useDriveSpacesQuery();
  const writableSpaces = useMemo(
    () => (spacesQuery.data?.items?.elements ?? []).filter(space => space.canWrite && !isExternalDriveSpace(space)),
    [spacesQuery.data]
  );
  const areas = useMemo(() => writableSpaces.map(driveAreaRefOf), [writableSpaces]);
  const [chosenSpaceId, setChosenSpaceId] = useState<number | null>(null);
  const targetSpace = writableSpaces.find(space => space.id === chosenSpaceId) ?? writableSpaces[0];
  const targetSpaceId = targetSpace?.id ?? 0;
  const [chosenFolder, setChosenFolder] = useState<{ spaceId: number; folderId: string }>({ spaceId: 0, folderId: ROOT_FOLDER });
  const folderId = chosenFolder.spaceId === targetSpaceId ? chosenFolder.folderId : ROOT_FOLDER;
  const foldersQuery = api.useDriveFoldersQuery({ driveSpaceId: targetSpaceId, includeSystem: false }, { skip: targetSpaceId === 0 });
  const folderOptions = useMemo(() => {
    const items = foldersQuery.currentData?.items.elements ?? [];
    const folders = driveFolderViewsOf(items, targetSpace?.rootNodeId);
    return folders
      .map(folder => ({ value: String(folder.id), path: folderPathText(folders, folder.id) }))
      .sort((left, right) => left.path.localeCompare(right.path, undefined, { sensitivity: 'base' }));
  }, [foldersQuery.currentData, targetSpace?.rootNodeId]);
  const [copyToDrive] = api.useCopyExternalDriveItemToDriveMutation();
  const [isCopying, setCopying] = useState(false);
  const [failures, setFailures] = useState<ExternalDriveCopyFailure[]>([]);
  const confirm = useConfirm();
  const hasNativeDocument = files.some(file => isNativeExternalDocument(itemFacts.get(Number(file.id))?.externalKind));

  const run = async (): Promise<void> => {
    if (!targetSpace || isCopying) return;
    setCopying(true);
    setFailures([]);
    const targetFolderNodeId = folderId === ROOT_FOLDER ? null : Number(folderId);
    const { copies, failures: failed } = await copyExternalDriveItems(
      files.map(file => ({ driveExternalItemId: Number(file.id), name: file.name })),
      { targetDriveSpaceId: targetSpace.id, targetFolderNodeId },
      arg => copyToDrive(arg).unwrap(),
      // the file flow rule wants the owner's yes (a space people outside see too): one question for all such files
      requests =>
        confirm({
          title: t(
            '{count, plural, one {Copy this file to a space that people outside can see too?} other {Copy # files to a space that people outside can see too?}}',
            { count: requests.length }
          ),
          description: [...new Set(requests.map(request => request.reason).filter((reason): reason is string => reason !== null))].join(' ') || undefined,
          confirmLabel: t('Copy', { context: 'action' }),
        })
    );
    setCopying(false);
    if (copies.length > 0) {
      const space = targetSpace.displayName || targetSpace.title || `#${targetSpace.id}`;
      const [first] = copies;
      const shownNodeId = copies.length === 1 && first ? first.driveNodeId : (targetFolderNodeId ?? targetSpace.rootNodeId ?? null);
      notify.success(
        copies.length === 1 && first
          ? first.isUnchanged
            ? t('%path% in %space% already holds this file.', { replacements: { path: first.path, space } })
            : t('Copied to %path% in %space%.', { replacements: { path: first.path, space } })
          : t('{count, plural, one {# file copied to %space%.} other {# files copied to %space%.}}', { count: copies.length, replacements: { space } }),
        onOpenDriveNode && shownNodeId !== null ? { action: { label: t('Show in the drive'), onClick: () => onOpenDriveNode(shownNodeId) } } : undefined
      );
    }
    if (failed.length > 0) {
      setFailures(failed);
      return;
    }
    onExported();
    onOpenChange(false);
  };

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className="sm:max-w-lg">
        <DialogHeader>
          <DialogTitle>{t('Copy to the drive')}</DialogTitle>
          <DialogDescription>
            {t('{count, plural, one {# file is copied into a space of the drive. The original stays where it is.} other {# files are copied into a space of the drive. The originals stay where they are.}}', {
              count: files.length,
            })}
          </DialogDescription>
        </DialogHeader>
        {writableSpaces.length === 0 ? (
          <p className="text-sm text-muted-foreground">{spacesQuery.isLoading ? t('Loading the spaces…') : t('There is no space of the drive you may write to.')}</p>
        ) : (
          <div className="grid gap-4">
            <div className="grid gap-1.5">
              <Label>{t('Space', { context: 'drive-copy-target' })}</Label>
              <CloudDriveSpacePicker
                areas={areas}
                areaKey={targetSpaceId}
                onSelectArea={areaKey => setChosenSpaceId(Number(areaKey))}
                spaces={writableSpaces}
                className="max-w-none"
              />
            </div>
            <div className="grid gap-1.5">
              <Label htmlFor="external-drive-copy-folder">{t('Folder', { context: 'drive-copy-target' })}</Label>
              <Select value={folderId} onValueChange={value => setChosenFolder({ spaceId: targetSpaceId, folderId: value })}>
                <SelectTrigger id="external-drive-copy-folder" className="w-full">
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value={ROOT_FOLDER}>/</SelectItem>
                  {folderOptions.map(option => (
                    <SelectItem key={option.value} value={option.value}>
                      {option.path}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
            {hasNativeDocument && (
              <p className="text-[13px] text-muted-foreground">{t('A document or a presentation of the provider is copied as text (Markdown), a spreadsheet as CSV of its first sheet.')}</p>
            )}
            {failures.length > 0 && (
              <ul className="grid gap-1 text-[13px] text-destructive" role="alert">
                {failures.map(failure => (
                  <li key={failure.name}>
                    <span className="font-semibold">{failure.name}</span>: {failure.message}
                  </li>
                ))}
              </ul>
            )}
          </div>
        )}
        <DialogFooter>
          <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
            {t('Cancel', { context: 'action' })}
          </Button>
          <Button type="button" disabled={!targetSpace || isCopying} onClick={() => void run()}>
            {isCopying ? t('Copying…') : t('Copy', { context: 'action' })}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
};
