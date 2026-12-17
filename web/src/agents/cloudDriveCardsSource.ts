import type { DriveFileCard as AgentDriveFileCard, DriveFileCardsSource, DriveFileContent, DriveFilesRequest } from '@mgamadeus/ddd-agents';
import { translateText } from '@mgamadeus/ddd-admin-ui/i18n';
import type { InjectableBaseApi } from '@mgamadeus/ddd-admin-ui/logic/pure';
import { createCloudDriveApi } from '../api.ts';
import { requestExternalDriveContentGrant } from '../screen/externalDriveContent.ts';
import type { DriveContentGrantResponse, DriveExternalContentArg, DriveExternalContentResponse, DriveFileCard, DriveFileCardsResponse } from '../types.ts';
import { buildDriveScreenHref, nodeIdOfDriveReference } from './driveScreenHref.ts';

/** The store's dispatch: the RTK store the host's api is mounted in. */
export type CloudDriveCardsDispatch = (action: unknown) => unknown;

export interface CreateCloudDriveCardsSourceOptions {
  /** The host's RTK Query api (the same one `createCloudDriveApi` is given). */
  baseApi: InjectableBaseApi;
  /** The prefix of the cloud drive routes, e.g. `/api/admin/common/cloudDrive`. */
  apiPrefix: string;
  /**
   * The drive screen link of a card that carries no open link (`buildCardOpenLink`, default `adminLink`): by default
   * `buildDriveScreenHref` under `screenRoute` (space + node); `null` shows no "show in the drive" action.
   */
  buildDriveScreenHref?: ((card: AgentDriveFileCard) => string | null) | null;
  /** The route the host mounted the drive screen at, for the default link; default `/drive`. */
  screenRoute?: string;
  /**
   * The card's own link (`openLink`, "show in the drive" before `buildDriveScreenHref`), built from the drive's card
   * (`reference`, `driveSpaceId`, `path`, `isFolder`, the server's `adminLink`); `null` = none, so the agents fall back to
   * `buildDriveScreenHref`. Default: the server's `adminLink` (`CloudDrive.settings.adminLinkTemplate`).
   */
  buildCardOpenLink?: (card: DriveFileCard) => string | null;
  /** The host's own texts; a text left out is the package's (translated with `translate`). */
  texts?: Partial<CloudDriveCardTexts>;
  /**
   * The host's hook that answers its store's dispatch (`useAppDispatch`, react-redux's `useDispatch`). Given, the
   * source binds the store itself wherever the agents read through it (`useSourceBinding`: the chat, a canvas, the
   * read-only view of a conversation), so no screen has to call `bindDispatch` on its own.
   */
  useStoreDispatch?: () => CloudDriveCardsDispatch;
  /**
   * How long a read waits for a bound store before it fails with {@link CLOUD_DRIVE_CARDS_STORE_NOT_BOUND}; default
   * {@link CLOUD_DRIVE_CARDS_BIND_WAIT_MS}.
   */
  bindWaitMs?: number;
  /**
   * Translates the package's English texts (the state lines, with the context `drive-card-state`); default
   * `translateText` of `@mgamadeus/ddd-admin-ui/i18n`. A text given in `texts` is used as it is.
   */
  translate?: CloudDriveCardTranslate;
}

/** The texts of the cards source a host may replace (`CreateCloudDriveCardsSourceOptions.texts`). */
export interface CloudDriveCardTexts {
  /** The state line of a file the scanner has not released yet (state `pending scan`); default "Being checked". */
  pendingScan: string;
  /** The state line of a file the scanner blocked (state `blocked`); default "Blocked". */
  blocked: string;
  /** The state line of a file written by a third party (state `written by a third party`); default "Written by a third party". */
  writtenByThirdParty: string;
  /** The error of a card whose URLs expired and which the server no longer answers; default "The file is no longer readable." */
  fileNoLongerReadable: string;
  /** The error of a card without a content URL and without a node id; default "The file has no content URL." */
  fileHasNoContentUrl: string;
}

/** How long a read waits for a bound store by default before it fails. */
export const CLOUD_DRIVE_CARDS_BIND_WAIT_MS = 10_000;

/** The error of a read that found no store bound in time (no `useStoreDispatch`, no `bindDispatch` on this page). */
export const CLOUD_DRIVE_CARDS_STORE_NOT_BOUND =
  'The drive cards have no store bound on this page: pass useStoreDispatch to createCloudDriveCardsSource, or call bindDispatch where the store is known.';

/** A translation function in the shape of admin-ui's `translateText(text, { context })`. */
export type CloudDriveCardTranslate = (text: string, options: { context: string }) => string;

/** The source of the `DriveFiles` cards on the cloud drive routes, plus the binding to the host's store. */
export interface CloudDriveCardsSource extends DriveFileCardsSource {
  /**
   * Binds the store's dispatch (the store the host's api is mounted in); returns the unbind. A read started before the
   * first bind waits for it (at most `bindWaitMs`). Call it where the store is known:
   * `cardsSource.bindDispatch(store.dispatch)` at start-up; with `useStoreDispatch` the source binds itself.
   */
  bindDispatch: (dispatch: CloudDriveCardsDispatch) => () => void;
  /**
   * The hook the agents call wherever they read through the source (ddd-agents' `DriveFileCardsSource.useSourceBinding`):
   * binds the store of `useStoreDispatch` on its first render (once per dispatch); does nothing without that option.
   */
  useSourceBinding: () => void;
}

/**
 * A card as the agents draw it: the drive's card with its screen link as `openLink`; the content URLs ride along, and a
 * connected drive's file carries its place, its provider and the provider's link (ddd-agents 3.3.0 draws them).
 */
type DriveCardOfAgents = AgentDriveFileCard & Pick<DriveFileCard, 'inlineUrl' | 'downloadUrl' | 'placeLabel' | 'providerName' | 'providerOpenLink'>;

/** The mirror item a connected drive's reference names (`external/412` → 412), or `null` for anything else. */
export const externalItemIdOfReference = (reference: string): number | null => {
  const match = /^external\/([1-9][0-9]{0,15})$/.exec(reference.trim());
  return match ? Number(match[1]) : null;
};

/**
 * The state line of a card in the owner's language: the drive answers the model-facing English words ('pending scan',
 * 'blocked', 'written by a third party'); the host's `texts` win, else the package's text through `t` (default
 * admin-ui's `translateText`). An unknown state is shown as it came.
 */
export const translateDriveCardState = (
  state: string | null | undefined,
  texts: Partial<CloudDriveCardTexts> = {},
  t: CloudDriveCardTranslate = translateText,
): string | null => {
  switch (state) {
    case null:
    case undefined:
    case '':
      return null;
    case 'pending scan':
      return texts.pendingScan ?? t('Being checked', { context: 'drive-card-state' });
    case 'blocked':
      return texts.blocked ?? t('Blocked', { context: 'drive-card-state' });
    case 'written by a third party':
      return texts.writtenByThirdParty ?? t('Written by a third party', { context: 'drive-card-state' });
    default:
      return state;
  }
};

/** The card as the agents draw it, with the state line and the open link the host chose. */
const toAgentCard = (
  card: DriveFileCard,
  stateTextOf: (state: string | null | undefined) => string | null,
  openLinkOf: (card: DriveFileCard) => string | null,
): DriveCardOfAgents => ({
  reference: card.reference,
  name: card.name,
  path: card.path,
  isFolder: card.isFolder,
  sizeBytes: card.sizeBytes ?? null,
  contentType: card.contentType ?? null,
  modifiedAt: card.modifiedAt ?? null,
  childCount: card.childCount ?? null,
  state: stateTextOf(card.state),
  thumbnailUrl: card.thumbnailUrl ?? null,
  urlsExpireAt: card.urlsExpireAt ?? null,
  openLink: openLinkOf(card),
  driveSpaceId: card.driveSpaceId,
  inlineUrl: card.inlineUrl ?? null,
  downloadUrl: card.downloadUrl ?? null,
  ...(card.hasPdfRendition === true ? { hasPdfRendition: true } : {}),
  ...(card.hasSanitizedImage === true ? { hasSanitizedImage: true } : {}),
  // the service's pictures of a picture (ddd-agents with tileUrl / previewUrl draws them; an older one ignores them)
  ...(card.tileUrl ? { tileUrl: card.tileUrl } : {}),
  ...(card.previewUrl ? { previewUrl: card.previewUrl } : {}),
  // a connected drive's file: where it lies and the provider's own link (ddd-agents 3.3.0 shows "Open in <provider>")
  ...(card.placeLabel ? { placeLabel: card.placeLabel } : {}),
  ...(card.providerName ? { providerName: card.providerName } : {}),
  ...(card.providerOpenLink ? { providerOpenLink: card.providerOpenLink } : {}),
});

/** How long before `urlsExpireAt` a URL counts as expired: the click, the redirect and the bucket's clock. */
const URL_EXPIRY_MARGIN_MS = 30_000;

const expiresAtMs = (value: string | null | undefined): number | null => {
  const match = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})(?::(\d{2}))?$/.exec((value ?? '').trim());
  if (!match) return null;
  const [, year, month, day, hour, minute, second] = match;
  return Date.UTC(Number(year), Number(month) - 1, Number(day), Number(hour), Number(minute), Number(second ?? 0));
};

const isExpired = (card: { urlsExpireAt?: string | null }, nowMs: number): boolean => {
  const at = expiresAtMs(card.urlsExpireAt);
  return at === null || at - URL_EXPIRY_MARGIN_MS <= nowMs;
};

interface InitiatedRequest<TData> {
  unwrap: () => Promise<TData>;
  abort?: () => void;
}

interface InjectedEndpoints {
  endpoints: Record<string, { initiate: (arg: unknown, options?: unknown) => (dispatch: never, getState: never) => unknown }>;
}

/**
 * The `DriveFileCardsSource` of `@mgamadeus/ddd-agents` on the cloud drive routes: the cards of a block through
 * `POST {apiPrefix}/cards` (the viewer's rights; a reference the server does not answer is left out), a card's
 * content through the card's short-lived URLs (read again when they expired) or `GET {apiPrefix}/nodes/{id}/content`.
 * Register it once: `registerDriveFileCardsSource(cardsSource)`, and bind the store (`bindDispatch`).
 */
export const createCloudDriveCardsSource = (options: CreateCloudDriveCardsSourceOptions): CloudDriveCardsSource => {
  const { baseApi, apiPrefix, screenRoute = '/drive', texts = {}, translate = translateText } = options;
  const stateTextOf = (state: string | null | undefined) => translateDriveCardState(state, texts, translate);
  const openLinkOf = options.buildCardOpenLink ?? ((card: DriveFileCard) => card.adminLink ?? null);
  // the endpoints are injected once per api and prefix (the same injection `createCloudDriveApi` does)
  createCloudDriveApi({ baseApi, apiPrefix });
  const endpoints = (baseApi as unknown as InjectedEndpoints).endpoints;

  let boundDispatch: CloudDriveCardsDispatch | null = null;
  let announce: ((dispatch: CloudDriveCardsDispatch) => void) | null = null;
  let bound = new Promise<CloudDriveCardsDispatch>(resolve => {
    announce = resolve;
  });
  const bindWaitMs = options.bindWaitMs ?? CLOUD_DRIVE_CARDS_BIND_WAIT_MS;
  // a read never waits for ever: no store bound within bindWaitMs (a page that binds none) or an abort ends it
  const readDispatch = (signal?: AbortSignal): Promise<CloudDriveCardsDispatch> => {
    if (boundDispatch) return Promise.resolve(boundDispatch);
    return new Promise<CloudDriveCardsDispatch>((resolve, reject) => {
      const timer = setTimeout(() => {
        signal?.removeEventListener('abort', onAbort);
        reject(new Error(CLOUD_DRIVE_CARDS_STORE_NOT_BOUND));
      }, bindWaitMs);
      const onAbort = () => {
        clearTimeout(timer);
        reject(signal?.reason instanceof Error ? signal.reason : new Error('The read was aborted.'));
      };
      signal?.addEventListener('abort', onAbort, { once: true });
      void bound.then(dispatch => {
        clearTimeout(timer);
        signal?.removeEventListener('abort', onAbort);
        resolve(dispatch);
      });
    });
  };

  const run = async <TData>(endpointName: string, arg: unknown, initiateOptions: unknown, signal?: AbortSignal): Promise<TData> => {
    const dispatch = await readDispatch(signal);
    const endpoint = endpoints[endpointName];
    if (!endpoint) throw new Error(`The cloud drive endpoint ${endpointName} is not injected.`);
    const request = dispatch(endpoint.initiate(arg, initiateOptions)) as InitiatedRequest<TData>;
    const abort = () => request.abort?.();
    signal?.addEventListener('abort', abort, { once: true });
    try {
      return await request.unwrap();
    } finally {
      signal?.removeEventListener('abort', abort);
    }
  };

  const fetchCards = async (references: string[], agentSpaceId: number | null, signal?: AbortSignal): Promise<DriveCardOfAgents[]> => {
    // the block's agent space: a connected drive's file is read under the release to the conversation's space
    const arg = agentSpaceId !== null ? { references, agentSpaceId } : { references };
    const response = await run<DriveFileCardsResponse>('adminUiDriveFileCards', arg, { subscribe: false, forceRefetch: true }, signal);
    const position = (card: DriveFileCard) => references.indexOf(card.reference);
    return (response.cards.elements ?? [])
      .filter(card => position(card) >= 0)
      .sort((first, second) => position(first) - position(second))
      .map(card => toAgentCard(card, stateTextOf, openLinkOf));
  };

  const bindDispatch = (dispatch: CloudDriveCardsDispatch): (() => void) => {
    boundDispatch = dispatch;
    announce?.(dispatch);
    return () => {
      if (boundDispatch !== dispatch) return;
      boundDispatch = null;
      bound = new Promise<CloudDriveCardsDispatch>(resolve => {
        announce = resolve;
      });
    };
  };
  const { useStoreDispatch } = options;
  let dispatchBoundByHook: CloudDriveCardsDispatch | null = null;

  const defaultHref = (card: AgentDriveFileCard): string | null => {
    // a connected drive's item is no node of the drive screen: its card opens at the provider instead
    const node = externalItemIdOfReference(card.reference) === null ? nodeIdOfDriveReference(card.reference) : null;
    if (node === null) return null;
    return buildDriveScreenHref({ space: card.driveSpaceId ?? null, node }, screenRoute);
  };

  return {
    readFileCards: (request: DriveFilesRequest, signal: AbortSignal) => fetchCards(request.references, request.widgetSelfHydrationKey ?? null, signal),

    readFileContent: async (card, disposition): Promise<DriveFileContent> => {
      const externalItemId = externalItemIdOfReference(card.reference);
      if (externalItemId !== null) {
        // a connected drive's file: the content route fetches and scans it (asked again while the scan runs)
        const grant = await requestExternalDriveContentGrant({
          request: arg => run<DriveExternalContentResponse>('adminUiDriveExternalContent', arg satisfies DriveExternalContentArg, undefined),
          arg: { driveExternalItemId: externalItemId, purpose: disposition === 'inline' ? 'INLINE' : 'DOWNLOAD' },
          fileName: card.name,
        });
        return { url: grant.url, fileName: grant.fileName || card.name };
      }
      let current = card as DriveCardOfAgents;
      if (isExpired(current, Date.now())) {
        const [fresh] = await fetchCards([card.reference], null);
        if (!fresh) throw new Error(texts.fileNoLongerReadable ?? 'The file is no longer readable.');
        current = fresh;
      }
      const url = disposition === 'inline' ? current.inlineUrl : current.downloadUrl;
      if (url) return { url, fileName: current.name };
      const nodeId = Number(nodeIdOfDriveReference(current.reference));
      if (!Number.isInteger(nodeId) || nodeId <= 0) throw new Error(texts.fileHasNoContentUrl ?? 'The file has no content URL.');
      const response = await run<DriveContentGrantResponse>('adminUiDriveContent', {
        driveNodeId: nodeId,
        purpose: disposition === 'inline' ? 'INLINE' : 'DOWNLOAD',
      }, undefined);
      return { url: response.grant.url, fileName: response.grant.fileName || current.name };
    },

    buildDriveScreenHref: options.buildDriveScreenHref === null ? undefined : (options.buildDriveScreenHref ?? defaultHref),

    bindDispatch,

    useSourceBinding: useStoreDispatch === undefined
      ? () => {}
      : () => {
          // bound during the render, once per dispatch: `./agents` loads no react (no effect hook); the store's
          // dispatch stays valid after the view unmounts, so it is never unbound here
          const dispatch = useStoreDispatch();
          if (dispatch !== dispatchBoundByHook) {
            dispatchBoundByHook = dispatch;
            bindDispatch(dispatch);
          }
        },
  };
};
