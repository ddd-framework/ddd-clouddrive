import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import {
  CLOUD_DRIVE_OPENER_REFERENCE_SOURCES,
  createCloudDriveRegistrationReport,
  findRegisterFileSearchResultsWidget,
  isRegisteredByHost,
  markRegisteredByPackage,
  registerFileSearchResultsWidgetInto,
  resolveCloudDriveRegistrationPlan,
} from './cloudDriveRegistration.ts';

describe('what registerCloudDriveCanvases registers', () => {
  it('registers everything it can build when the host names nothing, as before', () => {
    assert.deepEqual(resolveCloudDriveRegistrationPlan({}, { hasApi: true, hasFolderCanvasBody: false }), {
      kinds: ['folder', 'file'],
      widgets: ['DriveFolder', 'DriveLocation'],
      storeOpener: true,
      fileSearchResults: true,
    });
  });

  it('needs no api for a host that gives its own folder body: the file canvas is left out', () => {
    assert.deepEqual(resolveCloudDriveRegistrationPlan({}, { hasApi: false, hasFolderCanvasBody: true }).kinds, ['folder']);
    assert.deepEqual(resolveCloudDriveRegistrationPlan({ kinds: ['folder'] }, { hasApi: false, hasFolderCanvasBody: true }).kinds, ['folder']);
    // no api and no body: no canvas, the widgets and the opener still
    assert.deepEqual(resolveCloudDriveRegistrationPlan({}, { hasApi: false, hasFolderCanvasBody: false }), {
      kinds: [],
      widgets: ['DriveFolder', 'DriveLocation'],
      storeOpener: true,
      fileSearchResults: true,
    });
  });

  it('registers only the parts the host names', () => {
    const plan = resolveCloudDriveRegistrationPlan({ kinds: ['folder'], widgets: false, storeOpener: false, fileSearchResults: false }, { hasApi: true, hasFolderCanvasBody: false });
    assert.deepEqual(plan, { kinds: ['folder'], widgets: [], storeOpener: false, fileSearchResults: false });
    assert.deepEqual(resolveCloudDriveRegistrationPlan({ widgets: ['DriveLocation'] }, { hasApi: true, hasFolderCanvasBody: false }).widgets, ['DriveLocation']);
    assert.deepEqual(resolveCloudDriveRegistrationPlan({ kinds: [] }, { hasApi: true, hasFolderCanvasBody: false }).kinds, []);
  });

  it('refuses at start-up a canvas named without what it needs', () => {
    assert.throws(() => resolveCloudDriveRegistrationPlan({ kinds: ['file'] }, { hasApi: false, hasFolderCanvasBody: true }), /file canvas needs `api`/);
    assert.throws(() => resolveCloudDriveRegistrationPlan({ kinds: ['folder'] }, { hasApi: false, hasFolderCanvasBody: false }), /folderCanvasBody/);
  });

  it('keeps what the host registered and replaces only its own registrations', () => {
    const hostBody = () => null;
    const packageBody = markRegisteredByPackage(() => null);
    assert.equal(isRegisteredByHost(undefined), false);
    assert.equal(isRegisteredByHost(null), false);
    assert.equal(isRegisteredByHost(hostBody), true);
    // a hot reload calls again: the package's own entry is replaced
    assert.equal(isRegisteredByHost(packageBody), false);
  });

  it('names the reference sources of the store opener: our drive and connected drives', () => {
    assert.deepEqual(CLOUD_DRIVE_OPENER_REFERENCE_SOURCES, ['drive', 'external']);
  });
});

describe('the FileSearchResults widget of ddd-agents', () => {
  it('is registered once without the host doing anything, and kept when the registry already has it', () => {
    let calls = 0;
    const registeredNames = new Set<string>();
    const register = () => {
      calls += 1;
      registeredNames.add('FileSearchResults');
    };
    const firstReport = createCloudDriveRegistrationReport();
    registerFileSearchResultsWidgetInto(firstReport, register, name => registeredNames.has(name));
    assert.deepEqual(firstReport, { registered: ['widget:FileSearchResults'], kept: [] });
    const secondReport = createCloudDriveRegistrationReport();
    registerFileSearchResultsWidgetInto(secondReport, register, name => registeredNames.has(name));
    assert.deepEqual(secondReport, { registered: [], kept: ['widget:FileSearchResults'] });
    assert.equal(calls, 1);
  });

  it('is left out with a ddd-agents that has no such function', () => {
    assert.equal(findRegisterFileSearchResultsWidget({ registerScheduleOrderApprovalWidget: () => undefined }), null);
    const register = () => undefined;
    assert.equal(findRegisterFileSearchResultsWidget({ registerFileSearchResultsWidget: register }), register);
    const report = createCloudDriveRegistrationReport();
    registerFileSearchResultsWidgetInto(report, null, () => false);
    assert.deepEqual(report, { registered: [], kept: [] });
  });
});
