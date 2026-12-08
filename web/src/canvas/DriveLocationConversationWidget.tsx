'use client';

import { FolderOpen, Search } from 'lucide-react';
import type { ComponentType } from 'react';

import { AgentsLink } from '@mgamadeus/ddd-agents/provider';
import type { PayloadConversationWidgetProps } from '@mgamadeus/ddd-agents/renderer';
import { safeDriveFileOpenLink, WidgetListRow, WidgetSurface } from '@mgamadeus/ddd-agents/widgets';
import { useTranslate } from '@mgamadeus/ddd-admin-ui/i18n';
import { Button, useLinkComponent } from '@mgamadeus/ddd-admin-ui/primitives';
import type { CloudDriveApi } from '../api.ts';
import { driveLocationLinkOf, parseDriveLocationWidgetPayload } from './cloudDriveFileCanvas.ts';

export interface DriveLocationConversationWidgetOptions {
  /**
   * `createCloudDriveApi(…)` of the host: the card reads the space's name through it (under the viewer's rights).
   * Without it the row names the block's title or folder, else "Drive".
   */
  api?: CloudDriveApi | null;
  /** The route the host mounted the drive screen at, without the app's base path (default `/drive`); `null` = none. */
  screenRoute?: string | null;
}

const readOrigin = (): string | null => (typeof window === 'undefined' ? null : window.location.origin);

/**
 * The renderer of the `DriveLocation` block of the agent (`showDriveLocation`): one row with the place (the agent's
 * title, else the folder's name, else the space's name), where it lies, the search when there is one, and "Open". The
 * link is the block's `adminLink` (a browser path with the app's base path: a plain anchor, through the host's
 * `onNavigate`), else the drive screen under `screenRoute` (the host's router link, which adds the base path); a
 * search always takes the screen route, since the template carries none. Every link passes `safeDriveFileOpenLink`
 * (a path of this origin or a URL of it). Without a link that leads where the row says, the row shows no action. A
 * block that names no space draws nothing.
 */
export const createDriveLocationConversationWidget = ({
  api = null,
  screenRoute = '/drive',
}: DriveLocationConversationWidgetOptions = {}): ComponentType<PayloadConversationWidgetProps> => {
  const DriveLocationConversationWidget = ({ payload }: PayloadConversationWidgetProps) => {
    const { t } = useTranslate();
    // the host's router link (`AdminUiProvider.linkComponent`): the route is given without the app's base path
    const LinkComponent = useLinkComponent();
    const location = parseDriveLocationWidgetPayload(payload);
    // the hook of the host's api, or none: an api never changes during the widget's life
    const spaceQuery = api ? api.useDriveSpaceQuery({ driveSpaceId: location?.driveSpaceId ?? 0 }, { skip: location === null }) : null;
    if (location === null) return null;
    const spaceItem = spaceQuery?.data?.item?.id === location.driveSpaceId ? spaceQuery.data.item : null;
    const spaceName = spaceItem ? spaceItem.displayName || spaceItem.title || null : null;
    const title = location.title ?? location.folderName ?? spaceName ?? t('Drive');
    const place = [spaceName, location.path].filter(Boolean).join(' · ');
    const link = driveLocationLinkOf(location, screenRoute);
    const href = link === null ? null : safeDriveFileOpenLink(link.href, readOrigin());
    const openLabel = t('Open “%name%” in the drive', { replacements: { name: title } });
    const openContent = t('Open', { context: 'drive-location' });
    return (
      <WidgetSurface compact testId="drive-location-widget">
        <WidgetListRow
          leading={
            <span className="flex size-9 shrink-0 items-center justify-center rounded-lg bg-tint text-muted-foreground" aria-hidden>
              {location.query === null ? <FolderOpen className="size-5" /> : <Search className="size-5" />}
            </span>
          }
          title={title}
          meta={
            place !== '' || location.query !== null ? (
              <span className="flex flex-col">
                {place !== '' ? <span>{place}</span> : null}
                {location.query !== null ? <span>{t('Search: “%query%”', { replacements: { query: location.query } })}</span> : null}
              </span>
            ) : undefined
          }
          trailing={
            href === null || link === null ? undefined : (
              <Button asChild variant="outline" size="sm">
                {link.kind === 'document' ? (
                  <AgentsLink href={href} aria-label={openLabel} data-testid="drive-location-widget-open">
                    {openContent}
                  </AgentsLink>
                ) : (
                  <LinkComponent href={href} aria-label={openLabel}>
                    {openContent}
                  </LinkComponent>
                )}
              </Button>
            )
          }
        />
      </WidgetSurface>
    );
  };
  return DriveLocationConversationWidget;
};
