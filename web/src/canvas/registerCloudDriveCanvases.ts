import {
  type ConversationWidgetEntry,
  type DriveFileCanvasOpener,
  registerCanvasKind,
  registerConversationWidgets,
  registerDriveFileCanvasOpener,
} from '@mgamadeus/ddd-agents';
import { type ComponentType, createElement } from 'react';
import {
  type CanvasBodyProps,
  canvasBodies,
  canvasInstanceIdForReference,
  conversationWidgetRegistry,
  registerComposedNodeSchemaPart,
} from '@mgamadeus/ddd-agents/renderer';
import { readDriveFileCanvasOpener } from '@mgamadeus/ddd-agents/widgets';
// read as a namespace: `registerFileSearchResultsWidget` is there from ddd-agents 2.25.0 on, an older one builds without it
import * as agentsChatWidgets from '@mgamadeus/ddd-agents/admin/chat-widgets';
import type { CloudDriveApi } from '../api.ts';
import composedNodeSchemaPart from '../composed-node-schema-part.json' with { type: 'json' };
import {
  CLOUD_DRIVE_CHAT_WIDGET_NAMES,
  CLOUD_DRIVE_FILE_CANVAS_ID,
  CLOUD_DRIVE_FOLDER_CANVAS_ID,
  CLOUD_DRIVE_STORE_NAME,
  cloudDriveFileCanvasReferenceAt,
  cloudDriveFileCanvasReferenceOf,
  cloudDriveFileLocationOf,
  cloudDriveFolderCanvasReferenceOf,
  DRIVE_FOLDER_WIDGET_NAME,
  DRIVE_LOCATION_WIDGET_NAME,
  type CloudDriveChatWidgetName,
} from './cloudDriveFileCanvas.ts';
import {
  CLOUD_DRIVE_OPENER_REFERENCE_SOURCES,
  type CloudDriveRegistrationReport,
  type CloudDriveRegistrationSelection,
  createCloudDriveRegistrationReport,
  findRegisterFileSearchResultsWidget,
  isRegisteredByHost,
  markRegisteredByPackage,
  registerFileSearchResultsWidgetInto,
  resolveCloudDriveRegistrationPlan,
} from './cloudDriveRegistration.ts';
import { type CloudDriveFileCanvasOptions, createCloudDriveFileCanvasBody } from './CloudDriveFileCanvasBody.tsx';
import { type CloudDriveFolderCanvasOptions, createCloudDriveFolderCanvasBody } from './CloudDriveFolderCanvasBody.tsx';
import type { DriveFolderCardTranslate } from './driveFolderCardTexts.ts';
import type { DriveFolderFactsLoader } from './driveFolderFactsFallback.ts';
import { createDriveFolderConversationWidget, type DriveFolderConversationWidgetOptions } from './DriveFolderConversationWidget.tsx';
import { createDriveLocationConversationWidget } from './DriveLocationConversationWidget.tsx';

/**
 * `registerDriveFileCanvasOpener` with the optional third argument of ddd-agents ≥ 0.38.2 (`referenceSources`); the
 * types of an older ddd-agents name two parameters, and its function ignores the third at run time.
 */
type RegisterDriveFileCanvasOpenerWithReferenceSources = (
  store: string,
  opener: DriveFileCanvasOpener,
  options?: { referenceSources?: readonly string[] }
) => void;

const CANVAS_BEHAVIOUR = { lifetime: 'pinned', layout: 'split', widthPercent: 50, narrowViewport: 'overlay', fullBleed: false } as const;

/** Registers one canvas kind unless the host registered a body of that id itself (`canvasBodies`). */
const registerCanvasKindUnlessHostOwns = (
  canvasId: string,
  buildKind: () => Omit<Parameters<typeof registerCanvasKind>[0], 'canvasId'>,
  report: CloudDriveRegistrationReport
): void => {
  const name = `canvas:${canvasId}`;
  if (isRegisteredByHost(canvasBodies[canvasId])) {
    report.kept.push(name);
    return;
  }
  const kind = buildKind();
  markRegisteredByPackage(kind.body);
  registerCanvasKind({ canvasId, ...kind });
  report.registered.push(name);
};

export interface RegisterCloudDriveFolderCanvasOptions extends Omit<CloudDriveFolderCanvasOptions, 'api'> {
  /** `createCloudDriveApi(…)` of the host; needed for the package's body, optional with `folderCanvasBody`. */
  api?: CloudDriveApi | null;
  /**
   * The host's own body of the folder canvas `cloudDriveFolder` in place of the package's compact file manager. The
   * package still registers the canvas kind (its behaviour, the `DriveFiles` and `DriveFolder` openers), so the host
   * registers no canvas kind of its own; the body reads the folder's reference from `canvas.instanceId`
   * (`referenceOfCanvasInstanceId`: `drive/<nodeId>` or `external/<itemId>`).
   */
  folderCanvasBody?: ComponentType<CanvasBodyProps>;
}

/**
 * Registers the folder canvas `cloudDriveFolder` alone: the package's compact file manager (needs `api`) or the host's
 * `folderCanvasBody` (no `api` needed). A canvas body the host registered under that id itself is kept.
 *
 * @throws Error without `api` and without `folderCanvasBody`
 */
export const registerCloudDriveFolderCanvas = ({ api = null, folderCanvasBody, ...options }: RegisterCloudDriveFolderCanvasOptions): CloudDriveRegistrationReport => {
  resolveCloudDriveRegistrationPlan({ kinds: ['folder'] }, { hasApi: api !== null, hasFolderCanvasBody: folderCanvasBody !== undefined });
  const report = createCloudDriveRegistrationReport();
  registerCanvasKindUnlessHostOwns(
    CLOUD_DRIVE_FOLDER_CANVAS_ID,
    () => ({
      behaviour: CANVAS_BEHAVIOUR,
      // a fresh component per call when the package builds it; the host's body is wrapped, so marking it never marks the host's own function
      body: folderCanvasBody !== undefined ? wrapHostCanvasBody(folderCanvasBody) : createCloudDriveFolderCanvasBody({ ...options, api: api as CloudDriveApi }),
      openedByWidgets: ['DriveFiles', DRIVE_FOLDER_WIDGET_NAME],
    }),
    report
  );
  return report;
};

/** The host's folder body under a component of the package (so the registry entry is the package's to replace). */
const wrapHostCanvasBody = (HostCanvasBody: ComponentType<CanvasBodyProps>): ComponentType<CanvasBodyProps> => {
  const CloudDriveHostFolderCanvasBody = (props: CanvasBodyProps) => createElement(HostCanvasBody, props);
  return CloudDriveHostFolderCanvasBody;
};

/**
 * Registers the file canvas `cloudDriveFile` alone: one file in the viewer of `@mgamadeus/ddd-admin-ui/files`. A canvas
 * body the host registered under that id itself is kept.
 */
export const registerCloudDriveFileCanvas = (options: CloudDriveFileCanvasOptions): CloudDriveRegistrationReport => {
  const report = createCloudDriveRegistrationReport();
  registerCanvasKindUnlessHostOwns(
    CLOUD_DRIVE_FILE_CANVAS_ID,
    () => ({
      // the viewer's head (name, facts, Download) sits in the close button's row, not as a second row pressed under it
      behaviour: { ...CANVAS_BEHAVIOUR, titleBesideCloseButton: true },
      body: createCloudDriveFileCanvasBody(options),
      openedByWidgets: ['DriveFiles'],
    }),
    report
  );
  return report;
};

export interface RegisterCloudDriveChatWidgetsOptions {
  /**
   * `createCloudDriveApi(…)` of the host, optional: the `DriveFolder` card reads its pictures and, for a block without
   * counts, its folder's first page through it; the `DriveLocation` row its space's name.
   */
  api?: CloudDriveApi | null;
  /** The route the host mounted the drive screen at (`DriveLocation`'s link; default `/drive`); `null` = none. */
  screenRoute?: string | null;
  /** The host's own thumbnail row of the `DriveFolder` card (`DriveFolderConversationWidgetOptions.renderThumbnailRow`). */
  renderFolderThumbnailRow?: DriveFolderConversationWidgetOptions['renderThumbnailRow'];
  /** The host's reader of a folder's facts for a `DriveFolder` block without counts; wins over `api` for them. */
  loadFolderFacts?: DriveFolderFactsLoader;
  /** The host's translation function of the `DriveFolder` card's texts (`DriveFolderConversationWidgetOptions.translate`). */
  translateFolderCard?: DriveFolderCardTranslate;
  /** The widgets to register; default both (`CLOUD_DRIVE_CHAT_WIDGET_NAMES`). */
  widgets?: readonly CloudDriveChatWidgetName[];
}

/**
 * Registers the chat widgets `DriveFolder` and `DriveLocation` (or those of `widgets`) and the package's part of the
 * ComposedView node schema. A name already in the widget registry (`conversationWidgetRegistry`: the host's own, or an
 * earlier call) is kept, never registered twice (the registry throws on a duplicate).
 */
export const registerCloudDriveChatWidgets = ({
  api = null,
  screenRoute,
  renderFolderThumbnailRow,
  loadFolderFacts,
  translateFolderCard,
  widgets = CLOUD_DRIVE_CHAT_WIDGET_NAMES,
}: RegisterCloudDriveChatWidgetsOptions = {}): CloudDriveRegistrationReport => {
  const report = createCloudDriveRegistrationReport();
  const buildEntry: Record<CloudDriveChatWidgetName, () => Omit<ConversationWidgetEntry, 'name'>> = {
    [DRIVE_FOLDER_WIDGET_NAME]: () => ({
      component: createDriveFolderConversationWidget({
        api,
        renderThumbnailRow: renderFolderThumbnailRow,
        loadFolderFacts,
        translate: translateFolderCard ?? null,
      }),
      opensCanvases: [CLOUD_DRIVE_FOLDER_CANVAS_ID],
    }),
    [DRIVE_LOCATION_WIDGET_NAME]: () => ({ component: createDriveLocationConversationWidget({ api, screenRoute }) }),
  };
  const entries: ConversationWidgetEntry[] = [];
  for (const name of CLOUD_DRIVE_CHAT_WIDGET_NAMES.filter(widgetName => widgets.includes(widgetName))) {
    if (conversationWidgetRegistry.widgets.some(entry => entry.name === name)) {
      report.kept.push(`widget:${name}`);
      continue;
    }
    entries.push({ name, ...buildEntry[name]() });
    report.registered.push(`widget:${name}`);
  }
  if (entries.length > 0) registerConversationWidgets(entries);
  // the same part again changes nothing (a hot reload calls this again)
  registerComposedNodeSchemaPart(composedNodeSchemaPart);
  return report;
};

/**
 * Registers the canvas opener of the drive's store (`store`, default `clouddrive`), so the rows of a `DriveFiles` block
 * open a folder in `cloudDriveFolder` and a previewable file in `cloudDriveFile` (a canvas that is not registered leaves
 * the row's former actions). With ddd-agents ≥ 0.38.2 the opener also serves the reference sources
`CLOUD_DRIVE_OPENER_REFERENCE_SOURCES` (`drive`, `external`), so the files of the owner's own message open there. An
opener the host registered for that store itself (`readDriveFileCanvasOpener`) is kept.
 */
export const registerCloudDriveStoreOpener = ({ store = CLOUD_DRIVE_STORE_NAME }: { store?: string } = {}): CloudDriveRegistrationReport => {
  const report = createCloudDriveRegistrationReport();
  const name = `storeOpener:${store}`;
  if (isRegisteredByHost(readDriveFileCanvasOpener(store))) {
    report.kept.push(name);
    return report;
  }
  (registerDriveFileCanvasOpener as RegisterDriveFileCanvasOpenerWithReferenceSources)(
    store,
    markRegisteredByPackage<DriveFileCanvasOpener>(card => {
      const folderReference = cloudDriveFolderCanvasReferenceOf(card);
      if (folderReference !== null) {
        return { canvasId: CLOUD_DRIVE_FOLDER_CANVAS_ID, instanceId: canvasInstanceIdForReference(CLOUD_DRIVE_FOLDER_CANVAS_ID, folderReference) };
      }
      const fileReference = cloudDriveFileCanvasReferenceOf(card);
      // a search hit's place (`openAtLocation`, ddd-agents ≥ 2.25.0) goes into the reference: the viewer opens there
      const location = cloudDriveFileLocationOf((card as { openAtLocation?: unknown }).openAtLocation);
      return fileReference === null
        ? null
        : {
            canvasId: CLOUD_DRIVE_FILE_CANVAS_ID,
            instanceId: canvasInstanceIdForReference(CLOUD_DRIVE_FILE_CANVAS_ID, cloudDriveFileCanvasReferenceAt(fileReference, location)),
          };
    }),
    // the files of the owner's own message (`drive/812`, `external/412`) find this opener too (ddd-agents ≥ 0.38.2)
    { referenceSources: CLOUD_DRIVE_OPENER_REFERENCE_SOURCES }
  );
  report.registered.push(name);
  return report;
};

/**
 * Registers ddd-agents' `FileSearchResults` widget (the hits of `findFiles`, `registerFileSearchResultsWidget` of
 * `@mgamadeus/ddd-agents/admin/chat-widgets`, ddd-agents ≥ 2.25.0; rows of `@mgamadeus/ddd-admin-ui` ≥ 0.21.0): its rows
 * open the drive's files in this package's canvases, at the page or line of the hit. A widget of that name already in
 * the registry is kept; with an older ddd-agents nothing is registered.
 */
export const registerCloudDriveFileSearchResults = (): CloudDriveRegistrationReport => {
  const report = createCloudDriveRegistrationReport();
  registerFileSearchResultsWidgetInto(
    report,
    findRegisterFileSearchResultsWidget(agentsChatWidgets),
    name => conversationWidgetRegistry.widgets.some(entry => entry.name === name)
  );
  return report;
};

export interface RegisterCloudDriveCanvasesOptions extends Omit<CloudDriveFileCanvasOptions, 'api'>, CloudDriveRegistrationSelection {
  /**
   * `createCloudDriveApi(…)` of the host. Needed for the package's file canvas and folder body; optional when the host
   * gives `folderCanvasBody` and registers no file canvas (`kinds: ['folder']`, or no api: the file canvas is left out).
   */
  api?: CloudDriveApi | null;
  /** The store name the drive carries in `DriveFiles` blocks; default `clouddrive`. */
  store?: string;
  /** The host's own body of the folder canvas (`RegisterCloudDriveFolderCanvasOptions.folderCanvasBody`). */
  folderCanvasBody?: ComponentType<CanvasBodyProps>;
  /** The host's own thumbnail row of the `DriveFolder` card (`DriveFolderConversationWidgetOptions.renderThumbnailRow`). */
  renderFolderThumbnailRow?: DriveFolderConversationWidgetOptions['renderThumbnailRow'];
  /** The host's reader of a folder's facts for a `DriveFolder` block without counts (`DriveFolderFactsLoader`). */
  loadFolderFacts?: DriveFolderFactsLoader;
  /** The host's translation function of the `DriveFolder` card's texts (`DriveFolderConversationWidgetOptions.translate`). */
  translateFolderCard?: DriveFolderCardTranslate;
}

/**
 * Opens the drive beside the agent chat. Registers, each unless the host registered it itself first:
 *  - the canvas kind `cloudDriveFile` (`kinds` `file`, needs `api`): one file in the viewer of
 *    `@mgamadeus/ddd-admin-ui/files` (preview, versions, download, "Edit" for a text file in a space the viewer may write),
 *  - the canvas kind `cloudDriveFolder` (`kinds` `folder`): one folder in the compact file manager (walk, open in place,
 *    and by the viewer's rights upload, new folder, rename, move, trash), a folder of a connected drive in that drive's
 *    manager; a host gives its own body with `folderCanvasBody` (then no `api` is needed),
 *  - the `DriveFolder` block of `showDriveFolder` and the `DriveLocation` block of `showDriveLocation` (`widgets`),
 *  - the canvas opener of the drive's store (`storeOpener`), so the rows of a `DriveFiles` block open there,
 *  - ddd-agents' `FileSearchResults` widget of `findFiles` hits (`fileSearchResults`; ddd-agents ≥ 2.25.0), and
 *  - the package's part of the ComposedView node schema (`composed-node-schema-part.json`), so a `Widget` node
 *    `DriveFolder` or `DriveLocation` inside a `ComposedView` is drawn instead of dropped.
 * Without `kinds`, `widgets` and `storeOpener` it registers everything it can build, as before. A canvas body or store
 * opener the host registered first is kept (`canvasBodies`, `readDriveFileCanvasOpener`); a widget name already in the
 * registry is kept (the registry throws on a duplicate). So a host with its own parts registers them FIRST, then calls
 * this; the answer names what was registered and what was kept. The package's own registrations are replaced by a
 * second call (a hot reload). Call it once, outside React, before the first chat, next to `registerDriveFileCardsSource`.
 * The parts one by one: `registerCloudDriveFolderCanvas`, `registerCloudDriveFileCanvas`, `registerCloudDriveChatWidgets`,
 * `registerCloudDriveStoreOpener`, `registerCloudDriveFileSearchResults`.
 *
 * @throws Error when `kinds` names a canvas the options cannot build (the file canvas without `api`, the folder canvas
 *   without `api` and `folderCanvasBody`)
 */
export const registerCloudDriveCanvases = ({
  store = CLOUD_DRIVE_STORE_NAME,
  api = null,
  folderCanvasBody,
  renderFolderThumbnailRow,
  loadFolderFacts,
  translateFolderCard,
  kinds,
  widgets,
  storeOpener,
  fileSearchResults,
  ...options
}: RegisterCloudDriveCanvasesOptions = {}): CloudDriveRegistrationReport => {
  const plan = resolveCloudDriveRegistrationPlan({ kinds, widgets, storeOpener, fileSearchResults }, { hasApi: api !== null, hasFolderCanvasBody: folderCanvasBody !== undefined });
  const reports: CloudDriveRegistrationReport[] = [];
  if (plan.kinds.includes('file')) reports.push(registerCloudDriveFileCanvas({ ...options, api: api as CloudDriveApi }));
  if (plan.kinds.includes('folder')) reports.push(registerCloudDriveFolderCanvas({ ...options, api, folderCanvasBody }));
  reports.push(registerCloudDriveChatWidgets({
      api,
      screenRoute: options.screenRoute,
      renderFolderThumbnailRow,
      loadFolderFacts,
      translateFolderCard,
      widgets: plan.widgets,
    }));
  if (plan.storeOpener) reports.push(registerCloudDriveStoreOpener({ store }));
  if (plan.fileSearchResults) reports.push(registerCloudDriveFileSearchResults());
  return {
    registered: reports.flatMap(report => report.registered),
    kept: reports.flatMap(report => report.kept),
  };
};
