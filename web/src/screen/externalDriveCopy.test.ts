import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import { copyExternalDriveItems, type ExternalDriveCopyConsentRequest, externalDriveRequestMessageOf } from './externalDriveCopy.ts';
import type { DriveExternalCopyToDriveArg, DriveExternalCopyToDriveResponse, DriveNode } from '../types.ts';

const TARGET = { targetDriveSpaceId: 3, targetFolderNodeId: 44 };
const CONSENT_REASON = 'People outside can see this space: the owner decides.';

const copied = (driveNodeId: number, path: string, isUnchanged = false): DriveExternalCopyToDriveResponse => ({
  driveNode: { id: driveNodeId, driveSpaceId: 3 } as DriveNode,
  path,
  isUnchanged,
  needsOwnerConsent: false,
});
const wantsConsent = (reason: string | null = CONSENT_REASON): DriveExternalCopyToDriveResponse => ({ isUnchanged: false, needsOwnerConsent: true, ...(reason === null ? {} : { refusalReason: reason }) });

/** A fake copy route: the answer per item id and per "with consent". */
const setup = (answer: (arg: DriveExternalCopyToDriveArg) => DriveExternalCopyToDriveResponse | Promise<DriveExternalCopyToDriveResponse>, consentAnswer = true) => {
  const sent: DriveExternalCopyToDriveArg[] = [];
  const questions: (readonly ExternalDriveCopyConsentRequest[])[] = [];
  return {
    sent,
    questions,
    copy: async (arg: DriveExternalCopyToDriveArg) => {
      sent.push(arg);
      return answer(arg);
    },
    askConsent: async (requests: readonly ExternalDriveCopyConsentRequest[]) => {
      questions.push(requests);
      return consentAnswer;
    },
  };
};

const SOURCES = [
  { driveExternalItemId: 812, name: 'Plan.pdf' },
  { driveExternalItemId: 813, name: 'Notes' },
];

describe('copies of files of a connected drive into our drive', () => {
  it('copies each file into the target and asks nothing when no rule wants a yes', async () => {
    const run = setup(arg => copied(arg.driveExternalItemId + 1000, `/Reports/${arg.driveExternalItemId}`, arg.driveExternalItemId === 813));
    const outcome = await copyExternalDriveItems(SOURCES, TARGET, run.copy, run.askConsent);
    assert.deepEqual(run.sent, [
      { driveExternalItemId: 812, targetDriveSpaceId: 3, targetFolderNodeId: 44 },
      { driveExternalItemId: 813, targetDriveSpaceId: 3, targetFolderNodeId: 44 },
    ]);
    assert.equal(run.questions.length, 0);
    assert.deepEqual(outcome, {
      copies: [
        { name: 'Plan.pdf', driveNodeId: 1812, path: '/Reports/812', isUnchanged: false },
        { name: 'Notes', driveNodeId: 1813, path: '/Reports/813', isUnchanged: true },
      ],
      failures: [],
    });
  });

  it('asks once for every file the rule wants the owner\'s yes for, then sends those again with the consent', async () => {
    const run = setup(arg => (arg.hasOwnerConsent ? copied(arg.driveExternalItemId + 1000, '/shared/copy') : wantsConsent()));
    const outcome = await copyExternalDriveItems(SOURCES, TARGET, run.copy, run.askConsent);
    assert.equal(run.questions.length, 1, 'one question for both files');
    assert.deepEqual(run.questions[0], [
      { name: 'Plan.pdf', reason: CONSENT_REASON },
      { name: 'Notes', reason: CONSENT_REASON },
    ]);
    assert.deepEqual(run.sent.map(arg => [arg.driveExternalItemId, arg.hasOwnerConsent ?? false]), [
      [812, false],
      [813, false],
      [812, true],
      [813, true],
    ]);
    assert.equal(outcome.copies.length, 2);
    assert.deepEqual(outcome.failures, []);
  });

  it('asks only about the files that need it and copies the others at once', async () => {
    const run = setup(arg => (arg.driveExternalItemId === 813 && !arg.hasOwnerConsent ? wantsConsent() : copied(arg.driveExternalItemId + 1000, '/copy')));
    const outcome = await copyExternalDriveItems(SOURCES, TARGET, run.copy, run.askConsent);
    assert.deepEqual(run.questions, [[{ name: 'Notes', reason: CONSENT_REASON }]]);
    assert.equal(run.sent.length, 3);
    assert.deepEqual(outcome.copies.map(copy => copy.name), ['Plan.pdf', 'Notes']);
  });

  it('copies nothing the person did not confirm and names the rule\'s reason', async () => {
    const run = setup(arg => (arg.driveExternalItemId === 813 ? wantsConsent() : copied(1812, '/copy')), false);
    const outcome = await copyExternalDriveItems(SOURCES, TARGET, run.copy, run.askConsent);
    assert.equal(run.sent.length, 2, 'no second request after a no');
    assert.deepEqual(outcome.copies.map(copy => copy.name), ['Plan.pdf']);
    assert.deepEqual(outcome.failures, [{ name: 'Notes', message: CONSENT_REASON }]);
  });

  it('never asks a second time: a file still refused after the yes is a failure', async () => {
    const run = setup(() => wantsConsent('Still not allowed.'));
    const outcome = await copyExternalDriveItems([SOURCES[0] as (typeof SOURCES)[number]], TARGET, run.copy, run.askConsent);
    assert.equal(run.questions.length, 1);
    assert.equal(run.sent.length, 2);
    assert.deepEqual(outcome, { copies: [], failures: [{ name: 'Plan.pdf', message: 'Still not allowed.' }] });
  });

  it('lists a refused file with the server\'s reason and copies the others', async () => {
    const run = setup(arg => {
      if (arg.driveExternalItemId === 812) throw { status: 400, data: { error: 'The file is larger than 50 MB.' } };
      return copied(1813, '/Reports/Notes.md');
    });
    const outcome = await copyExternalDriveItems(SOURCES, TARGET, run.copy, run.askConsent);
    assert.deepEqual(outcome.failures, [{ name: 'Plan.pdf', message: 'The file is larger than 50 MB.' }]);
    assert.deepEqual(outcome.copies, [{ name: 'Notes', driveNodeId: 1813, path: '/Reports/Notes.md', isUnchanged: false }]);
  });

  it('has a sentence for an answer without a node and without a reason', async () => {
    const run = setup(arg => (arg.driveExternalItemId === 812 ? { isUnchanged: false, needsOwnerConsent: false } : wantsConsent(null)), false);
    const outcome = await copyExternalDriveItems(SOURCES, TARGET, run.copy, run.askConsent);
    assert.deepEqual(run.questions, [[{ name: 'Notes', reason: null }]]);
    assert.deepEqual(outcome.failures, [
      { name: 'Plan.pdf', message: 'The file was not copied.' },
      { name: 'Notes', message: 'The file was not copied.' },
    ]);
  });

  it('reads the message of a failed request', () => {
    assert.equal(externalDriveRequestMessageOf({ status: 403, data: { error: 'Writes are locked.' } }), 'Writes are locked.');
    assert.equal(externalDriveRequestMessageOf({ data: { message: ' No write right. ' } }), 'No write right.');
    assert.equal(externalDriveRequestMessageOf(new Error('offline')), 'offline');
    assert.equal(externalDriveRequestMessageOf({ status: 500 }), null);
  });
});
