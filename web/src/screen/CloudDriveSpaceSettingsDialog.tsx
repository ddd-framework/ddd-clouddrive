'use client';

import type { ReactNode } from 'react';

import { type FileAreaSettingsFact, FileAreaSettingsDialog, type FileAreaTileKind, formatBytes } from '@mgamadeus/ddd-admin-ui/files';
import { useTranslate } from '@mgamadeus/ddd-admin-ui/i18n';
import { useWriteAccess } from '@mgamadeus/ddd-admin-ui/logic';
import type { DriveSpaceListItem } from '../types.ts';
import { cloudDriveHeadTextOf, cloudDriveHeadTitleOf, type CloudDriveSpaceHeadOptions, fillCloudDriveHeadText } from './cloudDriveHeadTexts.ts';

/** The space settings of the drive screen (`CloudDriveScreenProps.spaceSettings`). */
export interface CloudDriveSpaceSettingsOptions {
  /**
   * Saves a space's title (the host's route, e.g. `POST …/spaces/{id}/title`); rejects with the request error. Absent:
   * no title can be changed.
   */
  saveTitle?: (spaceId: number, title: string) => Promise<unknown>;
  /**
   * Why a space's title cannot be changed here and where it comes from, with a link there (`The name comes from the
   * World “Riverside Club” …  Open the World`); `null` = the title is the space's own. Without it every space under a parent
   * entry is bound.
   */
  titleLockOf?: (space: DriveSpaceListItem) => ReactNode | null;
}

export interface CloudDriveSpaceSettingsDialogProps {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  space: DriveSpaceListItem;
  options: CloudDriveSpaceSettingsOptions;
  /** The head texts (tile, who sees the space). */
  texts?: CloudDriveSpaceHeadOptions;
  /** The tile when the texts name none. */
  fallbackTile?: FileAreaTileKind | null;
  /** Called after a saved title (the screen loads its spaces again). */
  onSaved?: () => void;
}

/**
 * A space's settings: its title (editable for a manager of a space of its own; locked with its source for a space
 * that takes its name from a World, a campaign or a person) and what it is (belongs to, visible to, usage).
 */
export const CloudDriveSpaceSettingsDialog = ({ open, onOpenChange, space, options, texts, fallbackTile, onSaved }: CloudDriveSpaceSettingsDialogProps) => {
  const { t } = useTranslate();
  const writeAccess = useWriteAccess();
  const text = cloudDriveHeadTextOf(space, texts);
  const parent = (space.parentLabel ?? '').trim();
  const lock = options.titleLockOf
    ? options.titleLockOf(space)
    : parent !== ''
      ? t('The name comes from “%name%” and changes with it.', { replacements: { name: parent } })
      : null;
  const saveTitle = options.saveTitle;
  const editable = space.canManage && saveTitle !== undefined && lock === null;
  const facts: FileAreaSettingsFact[] = [
    ...(parent !== '' ? [{ label: t('Belongs to', { context: 'drive-space' }), value: parent }] : []),
    ...(text?.audience ? [{ label: t('Visible to', { context: 'drive-space' }), value: fillCloudDriveHeadText(t(text.audience), space) }] : []),
    ...(space.quota
      ? [
          {
            label: t('Used', { context: 'drive-space' }),
            value: t('%used% of %quota%', { replacements: { used: formatBytes(space.quota.usedBytes), quota: formatBytes(space.quota.quotaBytes) } }),
          },
        ]
      : []),
  ];
  return (
    <FileAreaSettingsDialog
      open={open}
      onOpenChange={onOpenChange}
      tile={{ kind: text?.tile ?? fallbackTile ?? 'area' }}
      title={cloudDriveHeadTitleOf(space, texts?.switchRoles)}
      onSaveTitle={
        editable
          ? async title => {
              await saveTitle(space.id, title);
              onSaved?.();
            }
          : undefined
      }
      titleLock={editable ? undefined : (lock ?? t('You may not change the name of this space.'))}
      facts={facts}
      writesAllowed={writeAccess.allowed}
      writeLockedMessage={writeAccess.reason}
    />
  );
};
