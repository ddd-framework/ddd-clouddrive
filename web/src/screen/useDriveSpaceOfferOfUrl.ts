'use client';

import { useEffect, useMemo, useRef } from 'react';

import { useTranslate } from '@mgamadeus/ddd-admin-ui/i18n';
import { notify } from '@mgamadeus/ddd-admin-ui/logic';
import type { UrlStateAdapter } from '@mgamadeus/ddd-admin-ui/logic/pure';
import type { CloudDriveApi } from '../api.ts';
import type { DriveSpaceListItem, DriveSpaceOfferListItem } from '../types.ts';
import { driveSpaceOfferUrlActionOf } from './driveSpaceOffers.ts';

/** The api of a host without `useOpenDriveSpaceOfferMutation`: an offered space cannot be opened. */
const NO_SPACE_OFFER_CALL = () =>
  [() => ({ unwrap: () => Promise.reject(new Error('The drive cannot open offered spaces.')), abort: () => undefined }), { isLoading: false }] as const;

export interface UseDriveSpaceOfferOfUrlOptions {
  api: CloudDriveApi;
  /** The URL state that holds the open space. */
  urlStateAdapter: UrlStateAdapter;
  /** The URL key of the open space (`space`, a partner screen's `area`). */
  urlKey: string;
  /** The listed spaces (`items`); `undefined` while they load. */
  spaces: readonly DriveSpaceListItem[] | undefined;
  /** The offers of the same list (`offeredSpaces`). */
  offers: readonly DriveSpaceOfferListItem[] | null | undefined;
  /** Reads the space list again (the list's `refetch`): the new space is listed before the URL names it. */
  refetchSpaces?: (() => { unwrap: () => Promise<unknown> } | void) | undefined;
}

/**
 * The URL names an offered space (`offer:<key>`): the existing one opens by id, an offer is created once (the first
 * open, `POST …/spaceOffers/{offerKey}/open`), then the URL names it by id; an unknown offer is forgotten (a toast when
 * the open fails). Answers whether the screen still waits on it (show a skeleton). One place for every screen that
 * lists offers: the drive screen and a host's own screen on `cloudDriveNavigatorOf`.
 */
export const useDriveSpaceOfferOfUrl = ({ api, urlStateAdapter, urlKey, spaces, offers, refetchSpaces }: UseDriveSpaceOfferOfUrlOptions): boolean => {
  const { t } = useTranslate();
  const rawUrlSpace = urlStateAdapter.get(urlKey);
  const offerUrlAction = useMemo(() => driveSpaceOfferUrlActionOf(rawUrlSpace, spaces, offers), [rawUrlSpace, spaces, offers]);
  const useOpenSpaceOffer = api.useOpenDriveSpaceOfferMutation ?? NO_SPACE_OFFER_CALL;
  const [openSpaceOffer] = useOpenSpaceOffer();
  const openingOfferKeyRef = useRef<string | null>(null);
  useEffect(() => {
    if (offerUrlAction.kind === 'existing') {
      urlStateAdapter.replace({ [urlKey]: String(offerUrlAction.driveSpaceId) });
      return;
    }
    if (offerUrlAction.kind === 'unknown') {
      urlStateAdapter.replace({ [urlKey]: null });
      return;
    }
    if (offerUrlAction.kind !== 'open' || openingOfferKeyRef.current === offerUrlAction.offerKey) return;
    const { offerKey } = offerUrlAction;
    openingOfferKeyRef.current = offerKey;
    openSpaceOffer({ offerKey })
      .unwrap()
      .then(async answer => {
        // the list names the new space before the address does, so the screen never waits on a space it does not know
        await refetchSpaces?.()?.unwrap();
        urlStateAdapter.replace({ [urlKey]: String(answer.driveSpace.id) });
      })
      .catch(() => {
        notify.error(t('The space could not be opened.', { context: 'drive-places' }));
        urlStateAdapter.replace({ [urlKey]: null });
      })
      .finally(() => {
        openingOfferKeyRef.current = null;
      });
  }, [offerUrlAction, openSpaceOffer, refetchSpaces, urlStateAdapter, urlKey, t]);
  return offerUrlAction.kind !== 'none';
};
