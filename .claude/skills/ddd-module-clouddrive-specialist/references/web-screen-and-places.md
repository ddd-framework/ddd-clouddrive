# Web: the drive screen, its places and the canvas head

The npm package `@mgamadeus/ddd-clouddrive` (same version as the Composer package; `web/README.md` is the manual).
This file covers the places navigator, the search over every place, connected drives in the screen and the file
canvas head. Version floors: `@mgamadeus/ddd-admin-ui` 0.11 (the file manager's `navigator`, `renderOverview`,
`renderAreaHeader`, `renderAreaLock`, `areaSearch`, the viewer's `headerContainer`, `hasNoSize`; since 0.10, and the
viewer's `headerVariant` and `eyebrow` since 0.11) and `@mgamadeus/ddd-agents` 0.14 (`useCanvasTitleSlot()` since
0.13, `useCanvasLabel()` since 0.14: the canvas imports it, an older ddd-agents breaks the `./canvas` import).

## API client

`createCloudDriveApi({ baseApi, apiPrefix, audience?, externalApiPrefix? })`. With `externalApiPrefix` set (the mount of
`CloudDriveExternalControllerTrait`) the screen lists connected drives (`api.hasExternalDrives`); without it it never
asks them, and a partner never does. Hooks of 0.8:
`useFetchDriveCrossSpaceSearchMutation` (`GET …/search`) and `useFetchExternalDriveSearchMutation` (one connected
drive's search). Types: `DriveExternalConnectionListItem`, `DriveExternalUnavailableReason`, `DriveSearchFilters`,
`DriveCrossSpaceSearchArg`, `DriveCrossSpaceSearchResponse`, `DriveFileCopyOrigin`.

## `CloudDriveScreen` props for the places

| Prop | Effect |
|---|---|
| `placeNavigator?: CloudDrivePlaceNavigatorOptions` | the places as a navigator (from `md`; below it the grouped picker): an overview while the URL names no space, the open place's head, a locked state for an unreadable place, one search over every place. Options: `ownSectionLabel`, `pinnedDisplayGroups`, `displayGroupIcons`. Without it the screen keeps the grouped picker |
| `buildReconnectHref?: (agentConnectionId) => string` | the host's reconnect flow: "Reconnect" in the banner, the navigator and the lock, shown only to whoever may (`canReconnect`) |
| `connectDriveHref?: string` | the host's page to connect another drive: the navigator's last row and the overview's empty state |

```tsx
<CloudDriveScreen
  api={cloudDriveApi}
  placeNavigator={{ pinnedDisplayGroups: ['library'] }}
  buildReconnectHref={(agentConnectionId) => `/connections?connection=${agentConnectionId}&reconnect=1`}
  connectDriveHref="/connections"
/>
```

The reconnect link may use the deep link of ddd-agents' connections panel (`?connection=<id>&reconnect=1`).

## What the places show

- **Overview** (`CloudDriveOverview`): our spaces as cards (pinned, grouped) and the connected drives by connection
  with state, visibility, the reader's rights per place, "Reconnect", the empty and error states.
- **Navigator** (`cloudDriveNavigatorOf()`, pure; `cloudDrivePlacesOf()`): our spaces pinned, flat or in collapsed
  groups; each connection a node with its places and state (also without places;
  `externalDriveConnectionStatusOf()`: CONNECTED ok, EXPIRED / PAUSED warning, else error); "Connect a drive".
- **Banner** of the open place (`ExternalDriveSpaceBanner`): state with `statusSince`, "Reconnect"; "Manage connection"
  only with the prop `buildConnectionHref` and, in the overview, `canManage`.
- **Lock** (`ExternalDrivePlaceLock`): a place that cannot be read (`isExternalDrivePlaceUsable()` false) is not asked
  at all.
- **Search over every place** (`createCloudDriveAreaSearchHook(api, contextRef)`): our spaces in one `GET …/search`,
  each usable connected drive in its own request, at once; each place shows as it answers; a place not searched names
  why and its next step (`externalDriveNotSearchedReasonOf()`). Helpers `cloudDriveSearchPlanOf()`,
  `cloudDriveSearchGroupsOf()`, `driveSearchFiltersOf()`.
- **Details drawer** of a connected-drive file (`externalDriveFileDetailsOf()`): origin, the reader's access, the agent
  path. A native document (Google Doc, Sheet, Slides) has no size: `externalDriveFileViewOf()` sets `hasNoSize`.
- **Copy origin** of our files: `driveCopyOriginViewOf()`, `driveCopyChipLabelOf()` ([copy-origin.md](copy-origin.md)).

## The file canvas head in the pane's title row

`./canvas` portals the file viewer's head (admin-ui `FileViewer` `headerContainer`) into the canvas pane's title row
(ddd-agents `useCanvasTitleSlot()`) once the row is at least `CANVAS_TITLE_ROW_MIN_WIDTH_PX` (640 px; module constant,
not exported) wide; below it the head stays in the viewer, so a phone overlay or a narrow pane never stretches the
close button over a wrapped head. The card head (`headerVariant: 'title'`) takes any measured row
(`titleSlotForRowWidth()`).

The host picks the look with `registerCloudDriveCanvases({ …, fileHeaderVariant })`: `row` (default, the head of
before with labelled buttons) or `title` (admin-ui `FileViewer` card head: large name, facts line, Edit and Download as
icon buttons with a tooltip, ⋯ menu with the version choice). With `title` "Show in the drive" is an icon button with
a tooltip too, so it never wraps. The `title` head also gets an eyebrow above the name, „File · ‹space› › ‹folder›“
(`FileViewer` `eyebrow`, `fileLocationOfDriveNode()`): the space's display name, the parent folder unless it is the
space's root, no eyebrow while the space's name (in a subfolder also the folder's name) is not loaded; the text key
is `File · %location%`. The folder's name is read through the node route the canvas already uses. The file and folder canvases report the node's name to a host frame through ddd-agents
`useCanvasLabel()` (`canvasLabelOfDriveNode()`: only the loaded node of the expected kind), e.g. as the tab title.
`titleSlotForRowWidth()`, `fileLocationOfDriveNode()` and `canvasLabelOfDriveNode()` are internal helpers of
`web/src/canvas/cloudDriveFileCanvas.ts`, not exports.

## Every export

The connected-drive, navigator and search exports one by one (types, constants, builders, helpers):
[web-exports.md](web-exports.md).

## Host wiring checklist

1. `createCloudDriveApi({ …, externalApiPrefix })` once the external controller is mounted.
2. `placeNavigator`, `buildReconnectHref`, `connectDriveHref` on the screen.
3. The texts are keys of admin-ui's translation store (`i18n-keys.json` of the package); export them with the host's
   other package keys.
