<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\External;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItem;

/**
 * A file or folder of an EXTERNAL space as a file manager draws it, in the shape of a node of our own drive
 * ({@see DriveNodeListItem}: `id` is the mirror item, `parentNodeId` the mirror item of its folder, `name` the
 * provider's display name) plus what only an external item has.
 */
class DriveExternalNodeListItem extends DriveNodeListItem
{
    /** @var string FILE, FOLDER, GOOGLE_DOC, GOOGLE_SHEET, GOOGLE_SLIDES or GOOGLE_OTHER */
    public string $externalKind = '';

    /** @var string|null The item at the provider */
    public ?string $webViewLink = null;

    /** @var bool Rename, move and replace are possible (the provider allows it and the account's level does); for a folder also creating inside */
    public bool $canEdit = false;

    public bool $canTrash = false;

    /**
     * @var bool The item lies in a place set to READ, or is such a place (a released folder whose level its owner set
     *     to READ): no write at it or into it ({@see $canEdit} and {@see $canTrash} are false), a write answers 403
     *     `PLACE_READ_ONLY` (ddd-agents 0.38.0; false before)
     */
    public bool $isPlaceReadOnly = false;

    /** @var string|null The provider's revision of the content (sent back to replace exactly this content) */
    public ?string $revision = null;

    /** @var string|null The path the agent reads the item under: `drivespaces/<mount>/<filesystem names below the root>` (native documents as their view, e.g. `Plan.gdoc.md`) */
    public ?string $agentPath = null;

    /** @var string|null Who changed the item last, as the provider names that person; null when the provider does not say */
    public ?string $modifiedByName = null;
}
