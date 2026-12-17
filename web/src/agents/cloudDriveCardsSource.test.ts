import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import { configureStore } from '@reduxjs/toolkit';
import { createApi } from '@reduxjs/toolkit/query/react';
import { createElement } from 'react';
import { renderToString } from 'react-dom/server';
import {
  CLOUD_DRIVE_CARDS_STORE_NOT_BOUND,
  type CreateCloudDriveCardsSourceOptions,
  createCloudDriveCardsSource,
  externalItemIdOfReference,
  translateDriveCardState,
} from './cloudDriveCardsSource.ts';
import { buildDriveScreenHref, nodeIdOfDriveReference } from './driveScreenHref.ts';

/** A host api on RTK Query whose base query answers the cards and content routes from fixtures. */
const setup = (sourceOptions: Partial<CreateCloudDriveCardsSourceOptions> = {}) => {
  const requests: { url: string; method?: string; body?: unknown }[] = [];
  const baseApi = createApi({
    reducerPath: 'api',
    baseQuery: async (request: { url: string; method?: string; body?: unknown }) => {
      requests.push(request);
      if (request.url === '/api/drive/cards') {
        const references = (request.body as { references: string[] }).references;
        const externalCards = references
          .filter(reference => reference.startsWith('external/'))
          .map(reference => ({
            reference,
            driveSpaceId: 9,
            name: 'Certificate.pdf',
            path: '/Certificates/Certificate.pdf',
            isFolder: false,
            contentType: 'application/pdf',
            placeLabel: 'Team drive · Certificates',
            providerName: 'Google Drive',
            providerOpenLink: 'https://drive.example/file/d/29/view',
          }));
        const cards = references
          .filter(reference => reference !== 'drive/404' && !reference.startsWith('external/'))
          .map(reference => ({
            reference,
            driveSpaceId: 3,
            name: `${reference.replace('drive/', 'file-')}.pdf`,
            path: `out/${reference.replace('drive/', 'file-')}.pdf`,
            isFolder: false,
            contentType: 'application/pdf',
            inlineUrl: `https://store.example/${reference}?inline`,
            downloadUrl: null,
            urlsExpireAt: '2099-01-01 00:00:00',
            adminLink: reference === 'drive/1' ? '/admin/drive?space=3&file=1' : null,
            state: reference === 'drive/7' ? 'pending scan' : null,
          }))
          .reverse();
        return { data: { cards: { elements: [...cards, ...externalCards] } } };
      }
      if (request.url === '/api/drive/external/items/29/content') {
        return { data: { state: 'READY', grant: { purpose: 'INLINE', url: 'https://host.example/external-content?token=t', fileName: 'Certificate.pdf' } } };
      }
      if (request.url.startsWith('/api/drive/nodes/')) {
        return { data: { grant: { purpose: 'DOWNLOAD', url: `https://store.example${request.url}`, fileName: 'file.pdf' } } };
      }
      return { error: { status: 404 } };
    },
    endpoints: () => ({}),
  });
  const store = configureStore({
    reducer: { [baseApi.reducerPath]: baseApi.reducer },
    middleware: getDefault => getDefault().concat(baseApi.middleware),
  });
  const source = createCloudDriveCardsSource({ baseApi, apiPrefix: '/api/drive', ...sourceOptions });
  return { store, source, requests };
};

describe('createCloudDriveCardsSource', () => {
  it('reads the cards in the block order, leaves out unanswered references and maps the screen link', async () => {
    const { store, source } = setup();
    source.bindDispatch(store.dispatch);
    const request = { store: 'drive', references: ['drive/1', 'drive/404', 'drive/2'], title: null, widgetSelfHydrationKey: null };
    const cards = await source.readFileCards(request, new AbortController().signal);
    assert.deepEqual(cards.map(card => card.reference), ['drive/1', 'drive/2']);
    assert.equal(cards[0]?.openLink, '/admin/drive?space=3&file=1');
    assert.equal(cards[1]?.openLink, null);
    assert.equal(source.buildDriveScreenHref?.(cards[1]!), '/drive?space=3&node=2');
  });

  it('waits for the store before the first read', async () => {
    const { store, source } = setup();
    const reading = source.readFileCards({ store: 'drive', references: ['drive/2'], title: null, widgetSelfHydrationKey: null }, new AbortController().signal);
    source.bindDispatch(store.dispatch);
    assert.equal((await reading).length, 1);
  });

  it('fails a read with a clear error when no store is bound in time, instead of waiting for ever', async () => {
    const { source } = setup({ bindWaitMs: 20 });
    await assert.rejects(
      source.readFileCards({ store: 'drive', references: ['drive/2'], title: null, widgetSelfHydrationKey: null }, new AbortController().signal),
      { message: CLOUD_DRIVE_CARDS_STORE_NOT_BOUND },
    );
  });

  it('ends a read that waits for the store when its signal aborts', async () => {
    const { source } = setup();
    const controller = new AbortController();
    const reading = source.readFileCards({ store: 'drive', references: ['drive/2'], title: null, widgetSelfHydrationKey: null }, controller.signal);
    controller.abort(new Error('left the page'));
    await assert.rejects(reading, { message: 'left the page' });
  });

  it('reads the store dispatch through the host hook where the agents bind the source', () => {
    const { store, source } = setup({ useStoreDispatch: () => store.dispatch });
    let hookCalls = 0;
    const { source: countingSource } = setup({
      useStoreDispatch: () => {
        hookCalls += 1;
        return store.dispatch;
      },
    });
    const Binding = () => {
      countingSource.useSourceBinding();
      source.useSourceBinding();
      return null;
    };
    renderToString(createElement(Binding));
    assert.equal(hookCalls, 1);
    // without the option the hook does nothing
    const { source: plainSource } = setup();
    const PlainBinding = () => {
      plainSource.useSourceBinding();
      return null;
    };
    assert.equal(renderToString(createElement(PlainBinding)), '');
  });

  it('opens through the card URL and downloads through the content route when the card has no URL', async () => {
    const { store, source, requests } = setup();
    source.bindDispatch(store.dispatch);
    const [card] = await source.readFileCards({ store: 'drive', references: ['drive/2'], title: null, widgetSelfHydrationKey: null }, new AbortController().signal);
    assert.ok(card);
    assert.deepEqual(await source.readFileContent(card, 'inline'), { url: 'https://store.example/drive/2?inline', fileName: 'file-2.pdf' });
    const download = await source.readFileContent(card, 'attachment');
    assert.equal(download.url, 'https://store.example/api/drive/nodes/2/content?purpose=DOWNLOAD');
    assert.ok(requests.some(request => request.url === '/api/drive/nodes/2/content?purpose=DOWNLOAD'));
  });

  it('reads an expired card again before handing out its URL', async () => {
    const { store, source, requests } = setup();
    source.bindDispatch(store.dispatch);
    const expired = { reference: 'drive/2', name: 'file-2.pdf', urlsExpireAt: '2000-01-01 00:00:00' };
    await source.readFileContent(expired, 'inline');
    assert.equal(requests.filter(request => request.url === '/api/drive/cards').length, 1);
  });
});

describe('createCloudDriveCardsSource with host links and texts', () => {
  const blockOf = (references: string[]) => ({ store: 'drive', references, title: null, widgetSelfHydrationKey: null });

  it('builds the open link with the host builder instead of the server adminLink', async () => {
    const seen: { reference: string; adminLink: string | null | undefined; driveSpaceId: number }[] = [];
    const { store, source } = setup({
      buildCardOpenLink: card => {
        seen.push({ reference: card.reference, adminLink: card.adminLink, driveSpaceId: card.driveSpaceId });
        return card.reference === 'drive/2' ? null : `/locations/9/files?node=${card.reference.replace('drive/', '')}`;
      },
    });
    source.bindDispatch(store.dispatch);
    const cards = await source.readFileCards(blockOf(['drive/1', 'drive/2']), new AbortController().signal);
    assert.equal(cards[0]?.openLink, '/locations/9/files?node=1');
    assert.equal(cards[1]?.openLink, null);
    // the builder sees the drive's card, the server's adminLink included
    assert.deepEqual(seen.find(entry => entry.reference === 'drive/1'), { reference: 'drive/1', adminLink: '/admin/drive?space=3&file=1', driveSpaceId: 3 });
    // the screen link fallback is untouched
    assert.equal(source.buildDriveScreenHref?.(cards[1]!), '/drive?space=3&node=2');
  });

  it('keeps the default screen route and the server link when the host passes nothing', async () => {
    const { store, source } = setup();
    source.bindDispatch(store.dispatch);
    const cards = await source.readFileCards(blockOf(['drive/1', 'drive/2']), new AbortController().signal);
    assert.equal(cards[0]?.openLink, '/admin/drive?space=3&file=1');
    assert.equal(source.buildDriveScreenHref?.(cards[1]!), '/drive?space=3&node=2');
  });

  it('shows the host text of a state, else the host translation, else the package text', async () => {
    const withTexts = setup({ texts: { pendingScan: 'Wird geprüft' } });
    withTexts.source.bindDispatch(withTexts.store.dispatch);
    const [checked] = await withTexts.source.readFileCards(blockOf(['drive/7']), new AbortController().signal);
    assert.equal(checked?.state, 'Wird geprüft');

    const calls: { text: string; context: string }[] = [];
    const withTranslate = setup({ translate: (text, { context }) => { calls.push({ text, context }); return `[${text}]`; } });
    withTranslate.source.bindDispatch(withTranslate.store.dispatch);
    const [translated] = await withTranslate.source.readFileCards(blockOf(['drive/7']), new AbortController().signal);
    assert.equal(translated?.state, '[Being checked]');
    assert.deepEqual(calls, [{ text: 'Being checked', context: 'drive-card-state' }]);

    const plain = setup();
    plain.source.bindDispatch(plain.store.dispatch);
    const [packaged] = await plain.source.readFileCards(blockOf(['drive/7']), new AbortController().signal);
    assert.equal(packaged?.state, 'Being checked');
  });

  it('throws the host error texts', async () => {
    const { store, source } = setup({ texts: { fileNoLongerReadable: 'Gone.', fileHasNoContentUrl: 'No URL.' } });
    source.bindDispatch(store.dispatch);
    await assert.rejects(source.readFileContent({ reference: 'drive/404', name: 'x', urlsExpireAt: null }, 'inline'), /^Error: Gone\.$/);
    await assert.rejects(
      source.readFileContent({ reference: 'other/x', name: 'x', urlsExpireAt: '2099-01-01 00:00:00' }, 'attachment'),
      /^Error: No URL\.$/,
    );
  });

  it('throws the package error texts by default', async () => {
    const { store, source } = setup();
    source.bindDispatch(store.dispatch);
    await assert.rejects(source.readFileContent({ reference: 'drive/404', name: 'x', urlsExpireAt: null }, 'inline'), /The file is no longer readable\./);
  });
});

describe('drive screen link', () => {
  it('builds the route with the non-empty parts of the place', () => {
    assert.equal(buildDriveScreenHref({}), '/drive');
    assert.equal(buildDriveScreenHref({ space: 31, node: '812' }), '/drive?space=31&node=812');
    assert.equal(buildDriveScreenHref({ space: 3, path: '/out/2026', file: 9 }, '/admin/drive'), '/admin/drive?space=3&path=%2Fout%2F2026&file=9');
  });

  it('carries a search as the list search of the screen', () => {
    assert.equal(buildDriveScreenHref({ space: 31, node: 40, search: ' Logo & Co ' }), '/drive?space=31&node=40&q=Logo+%26+Co');
    assert.equal(buildDriveScreenHref({ space: 31, search: '  ' }), '/drive?space=31');
  });

  it('reads the node of a drive reference', () => {
    assert.equal(nodeIdOfDriveReference('drive/812'), '812');
    assert.equal(nodeIdOfDriveReference('drivespaces/library/Logo.svg'), null);
  });
});

describe('drive card state', () => {
  it('shows the model-facing state words as texts of the package and keeps an unknown state', () => {
    assert.equal(translateDriveCardState('pending scan'), 'Being checked');
    assert.equal(translateDriveCardState('blocked'), 'Blocked');
    assert.equal(translateDriveCardState('written by a third party'), 'Written by a third party');
    assert.equal(translateDriveCardState('archived'), 'archived');
    assert.equal(translateDriveCardState(null), null);
    assert.equal(translateDriveCardState(''), null);
  });

  it('takes the host texts and translation', () => {
    assert.equal(translateDriveCardState('blocked', { blocked: 'Gesperrt' }), 'Gesperrt');
    assert.equal(translateDriveCardState('written by a third party', {}, text => text.toUpperCase()), 'WRITTEN BY A THIRD PARTY');
    assert.equal(translateDriveCardState('archived', { blocked: 'Gesperrt' }, () => 'never'), 'archived');
  });
});

describe('connected-drive cards', () => {
  it('sends the block\'s agent space with the references and passes place, provider and provider link through', async () => {
    const { store, source, requests } = setup();
    source.bindDispatch(store.dispatch);
    const cards = await source.readFileCards({ store: 'clouddrive', references: ['external/29', 'drive/2'], title: null, widgetSelfHydrationKey: 2 }, new AbortController().signal);
    assert.deepEqual(requests.find(request => request.url === '/api/drive/cards')?.body, { references: ['external/29', 'drive/2'], agentSpaceId: 2 });
    assert.deepEqual(cards.map(card => card.reference), ['external/29', 'drive/2']);
    const certificate = cards[0] as (typeof cards)[number] & { placeLabel?: string; providerName?: string; providerOpenLink?: string };
    assert.equal(certificate.placeLabel, 'Team drive · Certificates');
    assert.equal(certificate.providerName, 'Google Drive');
    assert.equal(certificate.providerOpenLink, 'https://drive.example/file/d/29/view');
    assert.equal(source.buildDriveScreenHref?.(certificate), null, 'no drive screen link for a connected drive\'s file');
  });

  it('sends no agent space when the block names none', async () => {
    const { store, source, requests } = setup();
    source.bindDispatch(store.dispatch);
    await source.readFileCards({ store: 'clouddrive', references: ['external/29'], title: null, widgetSelfHydrationKey: null }, new AbortController().signal);
    assert.deepEqual(requests.find(request => request.url === '/api/drive/cards')?.body, { references: ['external/29'] });
  });

  it('opens a connected drive\'s file through the external content route, never by reading the cards again', async () => {
    const { store, source, requests } = setup();
    source.bindDispatch(store.dispatch);
    const content = await source.readFileContent({ reference: 'external/29', name: 'Certificate.pdf' }, 'inline');
    assert.equal(content.url, 'https://host.example/external-content?token=t');
    const contentRequest = requests.find(request => request.url === '/api/drive/external/items/29/content');
    assert.deepEqual(contentRequest?.body, { purpose: 'INLINE' });
    assert.equal(requests.some(request => request.url === '/api/drive/cards'), false);
  });

  it('reads the item of a connected drive\'s reference', () => {
    assert.equal(externalItemIdOfReference('external/412'), 412);
    assert.equal(externalItemIdOfReference(' external/7 '), 7);
    assert.equal(externalItemIdOfReference('drive/412'), null);
    assert.equal(externalItemIdOfReference('external/0'), null);
    assert.equal(externalItemIdOfReference('external/../1'), null);
  });
});
