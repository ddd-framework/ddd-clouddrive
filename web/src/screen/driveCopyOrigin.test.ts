import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import { driveCopyChipLabelOf, driveCopyOriginViewOf } from './driveCopyOrigin.ts';
import type { DriveFileCopyOrigin } from '../types.ts';

const context = {
  translate: (text: string, options?: { replacements?: Record<string, string | number> }) =>
    Object.entries(options?.replacements ?? {}).reduce((result, [name, value]) => result.replaceAll(`%${name}%`, String(value)), text),
  formatDateTime: (value: string | null | undefined) => `at ${value}`,
};

const reachableOrigin: DriveFileCopyOrigin = {
  sourceName: 'external',
  provider: 'GOOGLE',
  driveFileVersionId: 9001,
  versionNumber: 1,
  copiedAt: '2026-11-29T10:00:00+00:00',
  isConnectionReachable: true,
  agentConnectionId: 41,
  connectionName: 'Marius · Google Workspace',
  accountLabel: 'm@example.com',
  originalName: 'Angebot.docx',
  originalPath: 'Marketing/Kampagnen 2027/Angebot.docx',
  webViewLink: 'https://docs.google.com/document/d/abc',
};

describe('driveCopyOriginViewOf', () => {
  it('names connection, account, original name, path and link while the connection is reachable', () => {
    const view = driveCopyOriginViewOf(reachableOrigin, context);
    assert.deepEqual(view?.facts.map(fact => fact.id), ['provider', 'account', 'connection', 'original-name', 'path', 'copied']);
    assert.equal(view?.facts[0]?.value, 'Google Drive');
    assert.equal(view?.facts[2]?.value, 'Marius · Google Workspace');
    assert.equal(view?.facts[5]?.value, 'at 2026-11-29T10:00:00+00:00');
    assert.deepEqual(view?.links, [{ label: 'Open in Google Drive', href: 'https://docs.google.com/document/d/abc' }]);
    assert.match(view?.note ?? '', /own versions here/);
  });

  it('shows only the provider when the connection is gone or no longer released', () => {
    const view = driveCopyOriginViewOf(
      { sourceName: 'external', provider: 'GOOGLE', driveFileVersionId: 9001, copiedAt: null, isConnectionReachable: false, connectionName: 'stale', webViewLink: 'https://x.example' },
      context
    );
    assert.deepEqual(view?.facts.map(fact => [fact.id, fact.value]), [['provider', 'Google Drive']]);
    assert.equal(view?.links, undefined);
    assert.match(view?.note ?? '', /no longer available to you/);
  });

  it('has no card without a typed origin or for another file source, and never offers a non-https link', () => {
    assert.equal(driveCopyOriginViewOf(null, context), null);
    assert.equal(driveCopyOriginViewOf(undefined, context), null);
    assert.equal(driveCopyOriginViewOf({ ...reachableOrigin, sourceName: 'support-attachment' }, context), null);
    assert.equal(driveCopyOriginViewOf({ ...reachableOrigin, webViewLink: 'javascript:alert(1)' }, context)?.links, undefined);
  });
});

describe('driveCopyChipLabelOf', () => {
  it('labels a copy from a connected drive and nothing else', () => {
    assert.equal(driveCopyChipLabelOf('external', 'GOOGLE', context.translate), 'Copy from Google Drive');
    assert.equal(driveCopyChipLabelOf('external', null, context.translate), 'Copy from Google Drive');
    assert.equal(driveCopyChipLabelOf('drive', 'GOOGLE', context.translate), null);
    assert.equal(driveCopyChipLabelOf(null, null, context.translate), null);
  });
});
