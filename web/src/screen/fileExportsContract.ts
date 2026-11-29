// A structural copy of the file manager's transfer capabilities (`imports` / `exports` of
// `@mgamadeus/ddd-admin-ui/files` ≥ 0.9.0: `FileExportTarget`, `FileExportDialogProps`, `FileImportsCapability`). This
// package compiles against admin-ui ≥ 0.8.1, whose `FileManagerCapabilities` does not name them yet; a file manager
// of 0.9 reads them from the adapter's capabilities, an older one ignores them (no copy target is offered there).
// Keep it in step with admin-ui's `fileManagerAdapter.ts`; drop it once the peer range starts at 0.9.
import type { ReactNode } from 'react';

import type { FileAreaKey, FileView } from '@mgamadeus/ddd-admin-ui/files';

/** What a target's dialog gets: the files to copy out. */
export interface DriveFileExportDialogProps {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  areaKey: FileAreaKey;
  /** Released files the target accepts (at least one). */
  files: readonly FileView[];
  /** The files were handled: the manager clears the selection. */
  onExported: () => void;
}

/** One target of a file's "copy to" action (a row action and a bulk action of the manager). */
export interface DriveFileExportTarget {
  key: string;
  /** The action's label; the manager translates it (`t(label)`). */
  label: string;
  icon?: ReactNode;
  /** Whether a file can go there; absent = every file. Files not released are never offered. */
  accepts?: (file: FileView) => boolean;
  /** The target's dialog. Rendered only while open. */
  renderDialog: (props: DriveFileExportDialogProps) => ReactNode;
}

/** The transfer capabilities an adapter of this package may carry beside admin-ui's `FileManagerCapabilities`. */
export interface DriveFileTransferCapabilities {
  /** Sources files are copied in from; an empty list keeps a host's own sources (`FileTransfersProvider`) out. */
  imports?: { sources: readonly never[] };
  exports?: { targets: readonly DriveFileExportTarget[] };
}
