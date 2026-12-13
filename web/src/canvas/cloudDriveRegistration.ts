// What `registerCloudDriveCanvases` and its parts register, the pure part: which canvas kinds, chat widgets and store
// opener a call asks for, whether the host's api suffices for them, and the rule that a registration of the host is
// never overwritten. No React and no runtime import of `@mgamadeus/ddd-agents` (the registry calls are injected), so the
// tests run without a DOM.
import { CLOUD_DRIVE_CHAT_WIDGET_NAMES, type CloudDriveChatWidgetName } from './cloudDriveFileCanvas.ts';

/** The two canvases of the drive: `folder` (`cloudDriveFolder`) and `file` (`cloudDriveFile`). */
export type CloudDriveCanvasKindName = 'folder' | 'file';

export const CLOUD_DRIVE_CANVAS_KIND_NAMES: readonly CloudDriveCanvasKindName[] = ['folder', 'file'];

/**
 * The reference sources the store opener of the drive serves besides its store name (`drive/812`, `external/412`):
 * the files of the owner's own message find the opener by their reference (`registerDriveFileCanvasOpener(store,
 * opener, { referenceSources })`, ddd-agents ≥ 0.38.2; an older ddd-agents ignores the third argument).
 */
export const CLOUD_DRIVE_OPENER_REFERENCE_SOURCES: readonly string[] = ['drive', 'external'];

/** What one registration call did: the names it registered and the names it left to the host's earlier registration. */
export interface CloudDriveRegistrationReport {
  /** `canvas:<canvasId>`, `widget:<name>`, `storeOpener:<store>` registered (or registered again) by this call. */
  registered: string[];
  /** The same names already registered by the host (or, for a widget, by an earlier call): kept, not overwritten. */
  kept: string[];
}

/** The parts `registerCloudDriveCanvases` asks for. */
export interface CloudDriveRegistrationSelection {
  /** The canvases to register; default every canvas the options can build (the file canvas needs `api`). */
  kinds?: readonly CloudDriveCanvasKindName[];
  /** The chat widgets `DriveFolder` and `DriveLocation`: `true` (default) both, `false` none, or a list of names. */
  widgets?: boolean | readonly CloudDriveChatWidgetName[];
  /** The canvas opener of the drive's store for the rows of `DriveFiles` blocks; default `true`. */
  storeOpener?: boolean;
  /**
   * The `FileSearchResults` widget of ddd-agents (the hits of `findFiles`, opened in this drive's canvases): `true`
   * (default) registers it through ddd-agents' `registerFileSearchResultsWidget` where that ddd-agents has it.
   */
  fileSearchResults?: boolean;
}

/** The resolved parts of one call. */
export interface CloudDriveRegistrationPlan {
  kinds: CloudDriveCanvasKindName[];
  widgets: CloudDriveChatWidgetName[];
  storeOpener: boolean;
  fileSearchResults: boolean;
}

/**
 * Resolves the parts of a call. Without `kinds` the canvases the options can build: `folder` with an api or the host's
 * `folderCanvasBody`, `file` with an api; a kind asked for by name that cannot be built throws (a host's mistake shows at
 * start-up, not as an empty canvas).
 *
 * @throws Error when `kinds` names the file canvas without `api`, or the folder canvas without `api` and without
 *   `folderCanvasBody`
 */
export const resolveCloudDriveRegistrationPlan = (
  selection: CloudDriveRegistrationSelection,
  { hasApi, hasFolderCanvasBody }: { hasApi: boolean; hasFolderCanvasBody: boolean }
): CloudDriveRegistrationPlan => {
  const canBuild = (kind: CloudDriveCanvasKindName): boolean => hasApi || (kind === 'folder' && hasFolderCanvasBody);
  const kinds = selection.kinds === undefined ? CLOUD_DRIVE_CANVAS_KIND_NAMES.filter(canBuild) : CLOUD_DRIVE_CANVAS_KIND_NAMES.filter(kind => selection.kinds?.includes(kind));
  for (const kind of kinds) {
    if (!canBuild(kind)) {
      throw new Error(
        kind === 'file'
          ? 'registerCloudDriveCanvases: the file canvas needs `api` (createCloudDriveApi(…)).'
          : 'registerCloudDriveCanvases: the folder canvas needs `api` (createCloudDriveApi(…)) or the host\'s `folderCanvasBody`.'
      );
    }
  }
  const widgets =
    selection.widgets === undefined || selection.widgets === true
      ? [...CLOUD_DRIVE_CHAT_WIDGET_NAMES]
      : selection.widgets === false
        ? []
        : CLOUD_DRIVE_CHAT_WIDGET_NAMES.filter(name => (selection.widgets as readonly CloudDriveChatWidgetName[]).includes(name));
  return { kinds, widgets, storeOpener: selection.storeOpener !== false, fileSearchResults: selection.fileSearchResults !== false };
};

/** The wire name of ddd-agents' file search widget (`FileSearchResults`, the hits of `findFiles`). */
export const FILE_SEARCH_RESULTS_WIDGET_NAME = 'FileSearchResults';

/** The registering function of ddd-agents' file search widget (`./admin/chat-widgets`, ddd-agents ≥ 2.25.0). */
export type RegisterFileSearchResultsWidget = () => void;

/**
 * `registerFileSearchResultsWidget` of a loaded `@mgamadeus/ddd-agents/admin/chat-widgets` module; null for a ddd-agents
 * without it (read by name, so an older ddd-agents builds and runs: the widget is left out).
 */
export const findRegisterFileSearchResultsWidget = (chatWidgetsModule: object): RegisterFileSearchResultsWidget | null => {
  const candidate = (chatWidgetsModule as Record<string, unknown>)['registerFileSearchResultsWidget'];
  return typeof candidate === 'function' ? (candidate as RegisterFileSearchResultsWidget) : null;
};

/**
 * Registers ddd-agents' file search widget once into `report`: kept when the widget registry already holds the name
 * (the host's own, or an earlier call), left out without a word when the ddd-agents has no such function.
 */
export const registerFileSearchResultsWidgetInto = (
  report: CloudDriveRegistrationReport,
  registerFileSearchResultsWidget: RegisterFileSearchResultsWidget | null,
  isWidgetNameRegistered: (name: string) => boolean
): void => {
  if (registerFileSearchResultsWidget === null) return;
  const name = `widget:${FILE_SEARCH_RESULTS_WIDGET_NAME}`;
  if (isWidgetNameRegistered(FILE_SEARCH_RESULTS_WIDGET_NAME)) {
    report.kept.push(name);
    return;
  }
  registerFileSearchResultsWidget();
  report.registered.push(name);
};

/** The canvas bodies and store openers this package registered: an entry of the registry that is none of them is the host's. */
const registeredByPackage = new WeakSet<object>();

/** Notes a canvas body or store opener the package registers, so a later call (a hot reload) may replace it again. */
export const markRegisteredByPackage = <TValue extends object>(value: TValue): TValue => {
  registeredByPackage.add(value);
  return value;
};

/**
 * Whether the registry's current entry (a canvas body by `canvasBodies[canvasId]`, a store opener by
 * `readDriveFileCanvasOpener(store)`) is the host's own: present and not registered by this package. Such an entry is
 * kept; the package's own entry is replaced (a hot reload calls again).
 */
export const isRegisteredByHost = (current: unknown): boolean =>
  current !== null && current !== undefined && !((typeof current === 'object' || typeof current === 'function') && registeredByPackage.has(current));

/** An empty report to add to. */
export const createCloudDriveRegistrationReport = (): CloudDriveRegistrationReport => ({ registered: [], kept: [] });
