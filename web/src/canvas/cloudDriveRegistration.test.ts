import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import { CLOUD_DRIVE_OPENER_REFERENCE_SOURCES, isRegisteredByHost, markRegisteredByPackage, resolveCloudDriveRegistrationPlan } from './cloudDriveRegistration.ts';

describe('what registerCloudDriveCanvases registers', () => {
  it('registers everything it can build when the host names nothing, as before', () => {
    assert.deepEqual(resolveCloudDriveRegistrationPlan({}, { hasApi: true, hasFolderCanvasBody: false }), {
      kinds: ['folder', 'file'],
      widgets: ['DriveFolder', 'DriveLocation'],
      storeOpener: true,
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
    });
  });

  it('registers only the parts the host names', () => {
    const plan = resolveCloudDriveRegistrationPlan({ kinds: ['folder'], widgets: false, storeOpener: false }, { hasApi: true, hasFolderCanvasBody: false });
    assert.deepEqual(plan, { kinds: ['folder'], widgets: [], storeOpener: false });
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
