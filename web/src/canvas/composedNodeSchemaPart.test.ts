import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import composedNodeSchemaPart from '../composed-node-schema-part.json' with { type: 'json' };
import { CLOUD_DRIVE_CHAT_WIDGET_NAMES, DRIVE_FOLDER_WIDGET_NAME, DRIVE_LOCATION_WIDGET_NAME } from './cloudDriveFileCanvas.ts';

describe('the package part of the ComposedView node schema', () => {
  it('names every chat widget the package registers, so a Widget node of it is drawn', () => {
    // a widget registered without its schema entry would be dropped inside a ComposedView: regenerate the part
    for (const widgetName of CLOUD_DRIVE_CHAT_WIDGET_NAMES) {
      assert.ok(composedNodeSchemaPart.widgetTypes.includes(widgetName), widgetName);
    }
    assert.deepEqual([...CLOUD_DRIVE_CHAT_WIDGET_NAMES].sort(), [DRIVE_FOLDER_WIDGET_NAME, DRIVE_LOCATION_WIDGET_NAME].sort());
  });

  it('names no widget the package does not register, so every schema entry has its renderer', () => {
    // `registerCloudDriveCanvases` registers exactly CLOUD_DRIVE_CHAT_WIDGET_NAMES (its entries are keyed by them)
    const registeredNames: readonly string[] = CLOUD_DRIVE_CHAT_WIDGET_NAMES;
    for (const widgetName of composedNodeSchemaPart.widgetTypes) {
      assert.ok(registeredNames.includes(widgetName), widgetName);
    }
  });
});
