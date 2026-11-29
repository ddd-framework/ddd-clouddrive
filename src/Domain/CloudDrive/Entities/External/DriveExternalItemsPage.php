<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\External;

use DDD\Domain\Base\Entities\ValueObject;

/** One page of items of an EXTERNAL space (a folder, the known folders, search hits) and how to ask for the next */
class DriveExternalItemsPage extends ValueObject
{
    public DriveExternalNodeListItems $items;

    /** @var string|null A folder's next page (`cursor`) or a search's (`continuation`); null at the end */
    public ?string $nextCursor = null;

    /** @var bool More entries exist than one call answers (the known folders) */
    public bool $isTruncated = false;

    public function __construct()
    {
        $this->items = new DriveExternalNodeListItems();
        parent::__construct();
    }
}
