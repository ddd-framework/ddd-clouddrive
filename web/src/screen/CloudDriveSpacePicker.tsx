'use client';

import { Check, ChevronsUpDown, HardDrive, TriangleAlert } from 'lucide-react';
import { useMemo, useState } from 'react';

import { type FileAreaKey, type FileAreaRefView, formatBytes } from '@mgamadeus/ddd-admin-ui/files';
import { useTranslate } from '@mgamadeus/ddd-admin-ui/i18n';
import { Button } from '@mgamadeus/ddd-admin-ui/primitives';
import { cn } from '@mgamadeus/ddd-admin-ui/primitives';
import { Command, CommandEmpty, CommandGroup, CommandInput, CommandItem, CommandList } from '@mgamadeus/ddd-admin-ui/primitives';
import { Popover, PopoverContent, PopoverTrigger } from '@mgamadeus/ddd-admin-ui/primitives';
import { driveSpaceGroupLabelBesideNameOf, groupDriveSpaces } from './driveFileMapping.ts';
import { ExternalDriveProviderIcon } from './ExternalDriveSpaceBanner.tsx';
import { externalDriveSpaceDetailOf, isExternalDriveSpace } from './externalDriveMapping.ts';
import type { DriveExternalSpaceFacts, DriveSpaceListItem } from '../types.ts';

export interface CloudDriveSpacePickerProps {
  /** The spaces (`driveAreaRefOf` of the space list): name and group. */
  areas: readonly FileAreaRefView[];
  areaKey: FileAreaKey;
  onSelectArea: (areaKey: FileAreaKey) => void;
  /** The space list items: each entry then shows its file count and used size on a second line. */
  spaces?: readonly DriveSpaceListItem[];
  className?: string;
}

/** The space picker of the drive screen: one button, a searchable list grouped by the space's group. */
export const CloudDriveSpacePicker = ({ areas, areaKey, onSelectArea, spaces, className }: CloudDriveSpacePickerProps) => {
  const { t } = useTranslate();
  const [open, setOpen] = useState(false);
  const groups = useMemo(() => groupDriveSpaces(areas), [areas]);
  const current = areas.find(area => String(area.key) === String(areaKey));
  const currentGroupLabel = driveSpaceGroupLabelBesideNameOf(current?.name, current?.groupLabel);
  const spaceOf = (key: FileAreaKey | undefined): DriveSpaceListItem | undefined => spaces?.find(item => String(item.id) === String(key));
  const detailOf = (key: FileAreaKey): string | null => {
    const space = spaceOf(key);
    if (!space) return null;
    // a connected drive: what its name leaves out of connection, address and root (its numbers count our cached
    // copies only)
    if (isExternalDriveSpace(space)) return externalDriveSpaceDetailOf(space) || null;
    return `${t('{count, plural, one {# file} other {# files}}', { count: space.quota.fileCount })} · ${formatBytes(space.quota.usedBytes)}`;
  };
  const externalOf = (key: FileAreaKey | undefined): DriveExternalSpaceFacts | null => {
    const space = spaceOf(key);
    return isExternalDriveSpace(space) ? space.external : null;
  };
  const currentExternal = externalOf(current?.key);
  const currentExternalDetail = currentExternal && current ? detailOf(current.key) : null;

  return (
    <Popover open={open} onOpenChange={setOpen}>
      <PopoverTrigger asChild>
        <Button variant="outline" role="combobox" aria-expanded={open} className={cn('w-full max-w-sm justify-between gap-2', className)}>
          <span className="flex min-w-0 items-center gap-2">
            {currentExternal ? (
              <ExternalDriveProviderIcon provider={currentExternal.provider} className="text-muted-foreground" />
            ) : (
              <HardDrive className="size-4 shrink-0 text-muted-foreground" aria-hidden />
            )}
            <span className="max-w-full shrink-0 truncate">{current?.name ?? t('Choose a space')}</span>
            {currentExternal ? (
              currentExternalDetail && <span className="min-w-0 truncate text-xs text-muted-foreground">· {currentExternalDetail}</span>
            ) : (
              currentGroupLabel && <span className="min-w-0 truncate text-xs text-muted-foreground">· {currentGroupLabel}</span>
            )}
          </span>
          <ChevronsUpDown className="size-4 shrink-0 opacity-50" aria-hidden />
        </Button>
      </PopoverTrigger>
      <PopoverContent className="w-(--radix-popover-trigger-width) min-w-72 p-0" align="start">
        <Command>
          <CommandInput placeholder={t('Search spaces…')} />
          <CommandList>
            <CommandEmpty>{t('No space matches.')}</CommandEmpty>
            {groups.map(group => (
              <CommandGroup key={group.label || '__ungrouped__'} heading={group.label || undefined}>
                {group.areas.map(area => (
                  <CommandItem
                    key={String(area.key)}
                    value={`${area.name} ${area.groupLabel ?? ''} ${externalOf(area.key) ? (detailOf(area.key) ?? '') : ''} ${String(area.key)}`}
                    onSelect={() => {
                      onSelectArea(area.key);
                      setOpen(false);
                    }}
                  >
                    <Check className={cn('size-4 shrink-0', String(area.key) === String(areaKey) ? 'opacity-100' : 'opacity-0')} aria-hidden />
                    {externalOf(area.key) && <ExternalDriveProviderIcon provider={externalOf(area.key)?.provider} className="text-muted-foreground" />}
                    <span className="flex min-w-0 flex-col">
                      <span className="truncate">{area.name}</span>
                      {detailOf(area.key) && <span className="truncate text-xs text-muted-foreground tabular-nums">{detailOf(area.key)}</span>}
                    </span>
                    {externalOf(area.key) && externalOf(area.key)?.status !== 'CONNECTED' && (
                      <TriangleAlert className="ml-auto size-4 shrink-0 text-warning" aria-label={t('The connection cannot be used right now.')} />
                    )}
                  </CommandItem>
                ))}
              </CommandGroup>
            ))}
          </CommandList>
        </Command>
      </PopoverContent>
    </Popover>
  );
};
