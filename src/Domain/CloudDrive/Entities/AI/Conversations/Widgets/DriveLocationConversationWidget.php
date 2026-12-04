<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\AI\Conversations\Widgets;

use DDD\Domain\AI\Entities\Conversations\Widgets\ConversationWidget;

/**
 * A deep link into the drive screen: a space, a folder of it or a search. Written by `showDriveLocation` only, never by
 * the model ({@see IS_WRITTEN_BY_TOOLS_ONLY}): title and path are display only, the node and `adminLink` decide where
 * the link leads, and only the tool resolves both from the same folder. The renderer opens `adminLink` when the host
 * set `CloudDrive.settings.adminLinkTemplate` (a folder's link opens no file), else its own drive route with these
 * fields; it reads the space under the viewer's rights.
 */
class DriveLocationConversationWidget extends ConversationWidget
{
    public const string WIDGET_TYPE = 'DriveLocation';

    public const string SUMMARY = 'A link that opens a drive folder or a drive search in the drive screen.';

    public const string WHEN_TO_USE = 'Written by showDriveLocation only: the owner wants a link to a place in the drive (a folder, a space, a search); single files as cards are showFiles. Never write a URL.';

    public const string OWNER_CONTROL = 'one link';

    public const bool READS_WIDGET_SELF_HYDRATION_KEY = true;

    public const bool IS_WRITTEN_BY_TOOLS_ONLY = true;

    /** @var int The drive space */
    public int $driveSpaceId = 0;

    /** @var int|null The folder; null = the space's root or a search */
    public ?int $driveNodeId = null;

    /** @var string|null The folder's path in the space, for the link text */
    public ?string $path = null;

    /** @var string|null A search in the space instead of a folder */
    public ?string $query = null;

    /** @var string|null The link text (at most 160 characters) */
    public ?string $title = null;

    /** @var string|null The host's deep link to the folder (`CloudDrive.settings.adminLinkTemplate`); null without a template */
    public ?string $adminLink = null;

    protected function getWidgetFields(): array
    {
        return static::withoutNullWidgetFields([
            'driveSpaceId' => $this->driveSpaceId,
            'driveNodeId' => $this->driveNodeId,
            'path' => $this->path,
            'query' => $this->query,
            'title' => $this->title,
            'adminLink' => $this->adminLink,
        ]);
    }
}
