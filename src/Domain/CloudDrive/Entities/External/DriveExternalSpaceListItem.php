<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\External;

use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaceListItem;

/**
 * An EXTERNAL space as a space picker draws it: the fields of every space ({@see DriveSpaceListItem}; `rootNodeId` is
 * the mirror item of the root, `canManage` always false) plus the facts of its connection and root.
 */
class DriveExternalSpaceListItem extends DriveSpaceListItem
{
    /** @var string The group code of every external space */
    public const string DISPLAY_GROUP = 'EXTERNAL_DRIVE';

    public const string GROUP_LABEL = 'Connected drives';

    public DriveExternalSpaceFacts $external;
}
